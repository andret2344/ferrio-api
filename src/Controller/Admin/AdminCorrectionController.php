<?php

namespace App\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\Country;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayCorrectionItem;
use App\Enum\Algorithm;
use App\Enum\CorrectionDecision;
use App\Enum\CorrectionField;
use App\Enum\CorrectionItemStatus;
use App\Enum\CorrectionVerdict;
use App\Http\JsonBody;
use App\Service\AlgorithmResolver;
use App\Service\Correction\CorrectionException;
use App\Service\Correction\CorrectionService;
use App\Service\Correction\HolidayState;
use App\Twig\FlagExtension;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Inbox → Corrections: agents' change sets for stored holidays, one card per correction, a decision per
 * change. Every write goes through CorrectionService; this only shows and routes.
 */
#[Route('/admin/corrections', name: 'admin_corrections')]
class AdminCorrectionController extends AbstractController
{
	public const string CSRF_ID = 'holiday_correction';

	/** How many corrections a filter reads before computing their status; the queue is capped anyway. */
	private const int SCAN_LIMIT = 500;

	private const int SHOWN_LIMIT = 100;

	private const array STATUS_FILTERS = ['waiting', 'partly_accepted', 'accepted', 'rejected', 'replaced', 'all'];

	private const array MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

	public function __construct(
		private readonly CorrectionService      $corrections,
		private readonly EntityManagerInterface $entityManager,
		private readonly AlgorithmResolver      $resolver,
	)
	{
	}

	#[Route('', name: '', methods: ['GET'])]
	public function index(Request $request): Response
	{
		$status = (string)$request->query->get('status', 'waiting');
		if (!in_array($status, self::STATUS_FILTERS, true)) {
			$status = 'waiting';
		}
		$agentName = (string)$request->query->get('agent', '');
		$field = CorrectionField::tryFrom((string)$request->query->get('field', ''));
		$only = $request->query->getInt('correction');

		$builder = $this->entityManager->createQueryBuilder()
			->select('c', 'a')
			->from(HolidayCorrection::class, 'c')
			->join('c.agent', 'a')
			->where('c.verdict IN (:filed)')
			->setParameter('filed', [CorrectionVerdict::CREATED->value, CorrectionVerdict::REPLACED->value])
			->orderBy('c.createdAt', 'DESC')
			->addOrderBy('c.id', 'DESC')
			->setMaxResults(self::SCAN_LIMIT);
		if ($only > 0) {
			$builder->andWhere('c.id = :only')->setParameter('only', $only);
			$status = 'all';
		}
		if ($agentName !== '') {
			$builder->andWhere('a.name = :agent')->setParameter('agent', $agentName);
		}
		if ($field !== null) {
			$builder->andWhere('EXISTS (SELECT i.id FROM ' . HolidayCorrectionItem::class . ' i WHERE i.correction = c AND i.field = :field)')
				->setParameter('field', $field->value);
		}
		/** @var list<HolidayCorrection> $found */
		$found = $builder->getQuery()->getResult();
		$holidays = $this->corrections->holidays($found);

		$counts = array_fill_keys(self::STATUS_FILTERS, 0);
		$shown = [];
		foreach ($found as $correction) {
			$correctionStatus = $this->corrections->status($correction, isset($holidays[self::key($correction)]))->value;
			$counts[$correctionStatus] = ($counts[$correctionStatus] ?? 0) + 1;
			$counts['all']++;
			if ($status === 'all' || $status === $correctionStatus) {
				$shown[] = $correction;
			}
		}
		if ($status === 'waiting') {
			// The queue reads oldest first, like the New holidays inbox.
			$shown = array_reverse($shown);
		}
		$shown = array_slice($shown, 0, self::SHOWN_LIMIT);

		return $this->render('admin/corrections/index.html.twig', [
			'cards' => array_map(fn(HolidayCorrection $correction) => $this->card($correction, $holidays), $shown),
			'status' => $status,
			'statuses' => self::STATUS_FILTERS,
			'counts' => $counts,
			'agents' => $this->entityManager->getRepository(AgentAccount::class)->findBy([], ['name' => 'ASC']),
			'agent' => $agentName,
			'field' => $field,
			'fields' => CorrectionField::cases(),
			'only' => $only,
		]);
	}

	/**
	 * Decides changes of one correction: `accept` and `reject` list item ids, `reason` goes with the
	 * rejections. Deleting a holiday also needs `confirm_delete`. Answers the card as it is now.
	 */
	#[Route('/{id<\d+>}/decide', name: '_decide', methods: ['POST'])]
	public function decide(int $id, Request $request): JsonResponse
	{
		$payload = JsonBody::of($request);
		if ($payload === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string)($payload['_token'] ?? ''))) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		$correction = $this->entityManager->getRepository(HolidayCorrection::class)->find($id);
		if ($correction === null) {
			return $this->json(['error' => 'Correction not found.'], Response::HTTP_NOT_FOUND);
		}
		$items = [];
		foreach ($correction->items as $item) {
			$items[$item->id] = $item;
		}
		$admin = $this->admin()->username;
		$now = new DateTimeImmutable();
		$reason = null;
		if (is_string($payload['reason'] ?? null)) {
			$reason = mb_substr(trim($payload['reason']), 0, 2000);
		}
		$errors = [];
		foreach (self::ids($payload['accept'] ?? []) as $itemId) {
			$item = $items[$itemId] ?? null;
			if ($item === null) {
				continue;
			}
			if ($item->field === CorrectionField::DELETE && ($payload['confirm_delete'] ?? false) !== true) {
				$errors[] = 'Deleting the holiday needs confirmation.';
				continue;
			}
			try {
				$this->corrections->accept($item, $admin, $now);
			} catch (CorrectionException $exception) {
				$errors[] = sprintf('%s: %s', $item->field->label(), $exception->getMessage());
			}
		}
		foreach (self::ids($payload['reject'] ?? []) as $itemId) {
			$item = $items[$itemId] ?? null;
			if ($item === null) {
				continue;
			}
			try {
				$this->corrections->reject($item, $admin, $reason, $now);
			} catch (CorrectionException $exception) {
				$errors[] = sprintf('%s: %s', $item->field->label(), $exception->getMessage());
			}
		}

		$this->entityManager->refresh($correction);
		$holidays = $this->corrections->holidays([$correction]);
		return $this->json([
			'html' => $this->renderView('admin/corrections/_card.html.twig', ['card' => $this->card($correction, $holidays)]),
			'errors' => $errors,
		]);
	}

	/**
	 * @param array<string, FixedHolidayMetadata|FloatingHolidayMetadata> $holidays
	 * @return array<string, mixed>
	 */
	private function card(HolidayCorrection $correction, array $holidays): array
	{
		$metadata = $holidays[self::key($correction)] ?? null;
		$items = [];
		$pending = 0;
		foreach ($correction->items as $item) {
			$status = $this->corrections->itemStatus($item, $metadata !== null);
			if ($status === CorrectionItemStatus::PENDING) {
				$pending++;
			}
			$now = null;
			if ($metadata !== null && $item->field !== CorrectionField::DELETE) {
				$now = HolidayState::value($metadata, $item->field, $item->languageCode);
			}
			$items[] = [
				'item' => $item,
				'status' => $status,
				'stale' => $status === CorrectionItemStatus::PENDING && $this->corrections->isStale($item, $metadata),
				'before' => $this->display($item->field, $item->before),
				'now' => $this->display($item->field, $now),
				'after' => $this->display($item->field, $item->after),
				'resolves' => $this->resolves($item),
			];
		}
		$replaces = $this->entityManager->getRepository(HolidayCorrection::class)->findBy(['replacedById' => $correction->id], ['id' => 'ASC']);
		$replacedBy = null;
		if ($correction->replacedById !== null) {
			$replacedBy = $this->entityManager->getRepository(HolidayCorrection::class)->find($correction->replacedById);
		}
		return [
			'correction' => $correction,
			'status' => $this->corrections->status($correction, $metadata !== null),
			'exists' => $metadata !== null,
			'subtitle' => $this->subtitle($correction, $metadata),
			'items' => $items,
			'pending' => $pending,
			'is_delete' => count($items) === 1 && $items[0]['item']->field === CorrectionField::DELETE,
			'replaces' => array_map(fn(HolidayCorrection $old) => [
				'correction' => $old,
				'kept_accepted' => count(array_filter($old->items->toArray(), fn(HolidayCorrectionItem $item) => $item->decision === CorrectionDecision::ACCEPTED)),
			], $replaces),
			'replaced_by' => $replacedBy,
			'replaced_waiting' => count(array_filter($items, fn(array $row) => $row['status'] === CorrectionItemStatus::REPLACED)),
		];
	}

	private function subtitle(HolidayCorrection $correction, FixedHolidayMetadata|FloatingHolidayMetadata|null $metadata): string
	{
		$parts = ['#' . $correction->metadataId];
		if ($metadata instanceof FixedHolidayMetadata) {
			$parts[] = $metadata->day . ' ' . self::MONTHS[$metadata->month - 1];
		}
		if ($metadata instanceof FloatingHolidayMetadata) {
			$parts[] = $metadata->algorithm->label();
		}
		if ($metadata?->country !== null) {
			$parts[] = FlagExtension::flag($metadata->country->isoCode) . ' ' . $metadata->country->englishName;
		}
		if ($metadata === null) {
			$parts[] = 'deleted';
		}
		return implode(' · ', $parts);
	}

	/**
	 * A value as one line or paragraph of text, the way the side-by-side diff compares it.
	 */
	private function display(CorrectionField $field, mixed $value): string
	{
		if ($value === null) {
			return '';
		}
		return match ($field) {
			CorrectionField::DATE => $value['day'] . ' ' . self::MONTHS[$value['month'] - 1],
			CorrectionField::ALGORITHM => (Algorithm::tryFrom($value['algorithm'])?->label() ?? $value['algorithm'])
				. ' ' . json_encode($value['args'], JSON_UNESCAPED_UNICODE),
			CorrectionField::COUNTRY => $this->countryName((string)$value),
			CorrectionField::TAGS => implode(', ', $value),
			CorrectionField::MATURE => $value ? 'yes' : 'no',
			CorrectionField::DELETE => '',
			default => (string)$value,
		};
	}

	private function countryName(string $code): string
	{
		$country = $this->entityManager->getRepository(Country::class)->find($code);
		if ($country === null) {
			return $code;
		}
		return FlagExtension::flag($code) . ' ' . $country->englishName . ' (' . $code . ')';
	}

	/**
	 * For a proposed algorithm, the dates it gives this year and next - the check the admin would
	 * otherwise do by hand.
	 */
	private function resolves(HolidayCorrectionItem $item): ?string
	{
		if ($item->field !== CorrectionField::ALGORITHM || !is_array($item->after)) {
			return null;
		}
		$algorithm = Algorithm::tryFrom((string)($item->after['algorithm'] ?? ''));
		if ($algorithm === null) {
			return null;
		}
		$year = (int)(new DateTimeImmutable())->format('Y');
		$dates = [];
		foreach ([$year, $year + 1] as $candidate) {
			$date = null;
			try {
				$date = $this->resolver->resolve($algorithm, (array)($item->after['args'] ?? []), $candidate);
			} catch (Throwable) {
				// Shown as "no date", the same answer the agent got when it sent these args.
			}
			$text = 'no date';
			if ($date !== null) {
				$text = $date['day'] . ' ' . self::MONTHS[$date['month'] - 1];
			}
			$dates[] = $candidate . ': ' . $text;
		}
		return implode(', ', $dates);
	}

	/**
	 * @return list<int>
	 */
	private static function ids(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		return array_values(array_filter(array_map(fn(mixed $id) => filter_var($id, FILTER_VALIDATE_INT), $value), fn($id) => is_int($id) && $id > 0));
	}

	private static function key(HolidayCorrection $correction): string
	{
		return $correction->kind . ':' . $correction->metadataId;
	}

	private function admin(): AdminUser
	{
		$user = $this->getUser();
		if (!$user instanceof AdminUser) {
			throw new LogicException('The panel requires an admin account.');
		}
		return $user;
	}
}
