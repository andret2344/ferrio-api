<?php

namespace App\Controller\Admin;

use App\Entity\FixedHoliday;
use App\Entity\FloatingHoliday;
use App\Entity\Language;
use App\Entity\Platform;
use App\Entity\ReportState;
use App\Enum\HolidayKind;
use App\Enum\ReportKind;
use App\Http\JsonBody;
use App\Service\BanService;
use App\Service\FirebaseUserLookup;
use BackedEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Users' suggestions and error reports: the list per kind, moderation, deletion and the stats.
 */
#[Route('/admin', name: 'admin_')]
class AdminReportController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly FirebaseUserLookup     $firebaseUserLookup,
		private readonly BanService             $banService,
	)
	{
	}

	/**
	 * @var array<string, array{kind: ReportKind, label: string, emptyLabel: string}>
	 */
	private const array REPORT_TYPES = [
		'fixed-suggestions' => [
			'kind' => ReportKind::FIXED_SUGGESTION,
			'label' => 'Fixed suggestions',
			'emptyLabel' => 'fixed holiday suggestions',
		],
		'floating-suggestions' => [
			'kind' => ReportKind::FLOATING_SUGGESTION,
			'label' => 'Floating suggestions',
			'emptyLabel' => 'floating holiday suggestions',
		],
		'fixed-errors' => [
			'kind' => ReportKind::FIXED_ERROR,
			'label' => 'Fixed errors',
			'emptyLabel' => 'fixed holiday error reports',
		],
		'floating-errors' => [
			'kind' => ReportKind::FLOATING_ERROR,
			'label' => 'Floating errors',
			'emptyLabel' => 'floating holiday error reports',
		],
	];

	#[Route('/reports', name: 'reports_index')]
	public function reportsIndex(): Response
	{
		return $this->redirectToRoute('admin_reports', ['type' => array_key_first(self::REPORT_TYPES)]);
	}

	#[Route('/reports/{type<fixed-suggestions|floating-suggestions|fixed-errors|floating-errors>}', name: 'reports')]
	public function reports(string $type, Request $request): Response
	{
		$config = self::REPORT_TYPES[$type];
		$kind = $config['kind'];
		$isError = !$kind->isSuggestion();
		$isFloating = $kind->holidayKind() === HolidayKind::FLOATING;

		$filters = $this->parseReportFilters($request);
		$rows = $this->entityManager->getRepository($kind->entityClass())
			->findBy($this->buildReportCriteria($filters), ['datetime' => 'DESC']);

		$userIds = array_map(fn($r) => $r->userId, $rows);
		$users = $this->firebaseUserLookup->lookup($userIds);
		$bans = $this->banService->getBans($userIds);

		// Error reports reference an existing holiday whose name/description we surface in the modal,
		// rendered in the language the user reported in (falling back to the PL source when that
		// translation is missing). Suggestions carry their own name/date/country, so no lookup is
		// needed. Keyed by "metadataId:languageCode".
		$holidaysReferred = [];
		if ($isError) {
			$metadataIds = array_values(array_unique(array_filter(
				array_map(fn($e) => $e->metadata?->id, $rows),
			)));
			if (!empty($metadataIds)) {
				$langCodes = array_values(array_unique(array_map(fn($e) => $e->language->code, $rows)));
				if (!in_array(Language::DEFAULT_CODE, $langCodes, true)) {
					$langCodes[] = Language::DEFAULT_CODE;
				}
				/** @var FixedHoliday[]|FloatingHoliday[] $referredRows */
				$referredRows = $this->entityManager->getRepository($kind->holidayKind()->holidayClass())
					->createQueryBuilder('h')
					->where('h.language IN (:langs)')
					->andWhere('h.metadata IN (:ids)')
					->setParameter('langs', $langCodes)
					->setParameter('ids', $metadataIds)
					->getQuery()
					->getResult();
				foreach ($referredRows as $h) {
					$holidaysReferred[$h->metadata->id . ':' . $h->language->code] = [
						'name' => $h->name,
						'description' => $h->description,
					];
				}
			}
		}

		return $this->render('admin/reports.html.twig', [
			'type' => $type,
			'kind' => $kind->value,
			'isError' => $isError,
			'label' => $config['label'],
			'emptyLabel' => $config['emptyLabel'],
			'rows' => $rows,
			'users' => $users,
			'bans' => $bans,
			'report_states' => array_column(ReportState::cases(), 'value'),
			'platforms' => Platform::values(),
			'filters' => $filters,
			'device_countries' => $this->deviceCountries($kind),
			'defaultLang' => Language::DEFAULT_CODE,
			'fixedHolidays' => $isFloating ? [] : $holidaysReferred,
			'floatingHolidays' => $isFloating ? $holidaysReferred : [],
		]);
	}

	private const string UNKNOWN_COUNTRY = 'unknown';

	/**
	 * Device country is free-form telemetry, not an FK into `country`, so the filter options come
	 * from the rows themselves — otherwise a code with no holiday behind it is unfilterable.
	 *
	 * @return list<string>
	 */
	private function deviceCountries(ReportKind $kind): array
	{
		$rows = $this->entityManager->getRepository($kind->entityClass())
			->createQueryBuilder('r')
			->select('DISTINCT r.deviceCountry AS code')
			->where('r.deviceCountry IS NOT NULL')
			->orderBy('r.deviceCountry', 'ASC')
			->getQuery()
			->getArrayResult();
		return array_column($rows, 'code');
	}

	/**
	 * @return array{platform: ?string, device_country: ?string, state: ?string}
	 */
	private function parseReportFilters(Request $request): array
	{
		$platform = $request->query->get('platform');
		$deviceCountry = $request->query->get('device_country');
		$state = $request->query->get('state');
		return [
			'platform' => in_array($platform, Platform::values(), true) ? $platform : null,
			'device_country' => $this->normalizeDeviceCountryFilter($deviceCountry),
			'state' => ReportState::tryFrom((string)$state)?->value,
		];
	}

	private function normalizeDeviceCountryFilter(mixed $raw): ?string
	{
		if (!is_string($raw) || $raw === '') {
			return null;
		}
		if (strtolower($raw) === self::UNKNOWN_COUNTRY) {
			return self::UNKNOWN_COUNTRY;
		}
		return strtoupper($raw);
	}

	/**
	 * @param array{platform: ?string, device_country: ?string, state: ?string} $filters
	 *
	 * @return array<string, mixed>
	 */
	private function buildReportCriteria(array $filters): array
	{
		$criteria = [];
		if ($filters['platform'] !== null) {
			$criteria['platform'] = Platform::from($filters['platform']);
		}
		if ($filters['device_country'] === self::UNKNOWN_COUNTRY) {
			$criteria['deviceCountry'] = null;
		} else if ($filters['device_country'] !== null) {
			$criteria['deviceCountry'] = $filters['device_country'];
		}
		if ($filters['state'] !== null) {
			$criteria['reportState'] = ReportState::from($filters['state']);
		}
		return $criteria;
	}

	#[Route('/api/reports/stats', name: 'reports_stats', methods: ['GET'])]
	public function reportsStats(): JsonResponse
	{
		$stats = [];
		foreach (ReportKind::cases() as $kind) {
			$stats[$kind->value] = [
				'by_platform' => $this->countBy($kind, 'r.platform', '\'_unknown\''),
				'by_state' => $this->countBy($kind, 'r.reportState'),
				'by_device_country' => $this->countBy($kind, 'r.deviceCountry', '\'_unknown\''),
			];
		}
		return $this->json($stats);
	}

	/**
	 * Report counts of one kind grouped by a field; a null value counts under $nullKey when given.
	 *
	 * @return array<string, int>
	 */
	private function countBy(ReportKind $kind, string $field, ?string $nullKey = null): array
	{
		$key = $field;
		if ($nullKey !== null) {
			$key = sprintf('COALESCE(%s, %s)', $field, $nullKey);
		}
		$rows = $this->entityManager->getRepository($kind->entityClass())
			->createQueryBuilder('r')
			->select(sprintf('%s AS k, COUNT(r.id) AS c', $key))
			->groupBy($field)
			->getQuery()
			->getArrayResult();
		$out = [];
		foreach ($rows as $row) {
			$k = $row['k'];
			if ($k instanceof BackedEnum) {
				$k = $k->value;
			}
			$out[(string)$k] = (int)$row['c'];
		}
		return $out;
	}

	#[Route('/reports/moderate', name: 'reports_moderate', methods: ['POST'])]
	public function moderateReport(Request $request): JsonResponse
	{
		$data = JsonBody::of($request);
		if ($data === null) {
			throw new BadRequestHttpException('Invalid JSON body');
		}

		$kind = ReportKind::tryFrom((string)($data['kind'] ?? ''));
		if (!$kind) {
			throw new BadRequestHttpException('Invalid kind');
		}

		$id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
		if ($id === false) {
			throw new BadRequestHttpException('Invalid id');
		}

		$state = ReportState::tryFrom((string)($data['report_state'] ?? ''));
		if (!$state) {
			throw new BadRequestHttpException('Invalid report_state');
		}

		$comment = $data['comment'] ?? null;
		if ($comment !== null) {
			$comment = trim((string)$comment);
			if ($comment === '') {
				$comment = null;
			}
		}

		$holidayId = null;
		if ($kind->isSuggestion()) {
			$holidayIdRaw = $data['holiday_id'] ?? null;
			if ($holidayIdRaw !== '' && $holidayIdRaw !== null) {
				$holidayId = filter_var($holidayIdRaw, FILTER_VALIDATE_INT);
				if ($holidayId === false || $holidayId <= 0) {
					return $this->json(['error' => 'Invalid holiday id', 'field' => 'holiday_id'], Response::HTTP_BAD_REQUEST);
				}
				if ($this->entityManager->getRepository($kind->metadataClass())
						->find($holidayId) === null) {
					return $this->json(['error' => 'Holiday does not exist', 'field' => 'holiday_id'], Response::HTTP_BAD_REQUEST);
				}
			}
		}

		$update = $this->entityManager->createQueryBuilder()
			->update($kind->entityClass(), 'r')
			->set('r.reportState', ':state')
			->set('r.comment', ':comment')
			->where('r.id = :id')
			->setParameter('state', $state)
			->setParameter('comment', $comment)
			->setParameter('id', $id);
		if ($kind->isSuggestion()) {
			$update->set('r.holiday', ':holiday')
				->setParameter('holiday', $holidayId);
		}
		$affected = $update->getQuery()
			->execute();

		if ($affected === 0) {
			return $this->json(['error' => 'Report not found'], Response::HTTP_NOT_FOUND);
		}

		$response = [
			'id' => $id,
			'report_state' => $state->value,
			'comment' => $comment,
		];
		if ($kind->isSuggestion()) {
			$response['holiday_id'] = $holidayId;
		}
		return $this->json($response);
	}

	#[Route('/reports/delete', name: 'reports_delete', methods: ['POST'])]
	public function deleteReport(Request $request): JsonResponse
	{
		$data = JsonBody::of($request);
		if ($data === null) {
			throw new BadRequestHttpException('Invalid JSON body');
		}

		$kind = ReportKind::tryFrom((string)($data['kind'] ?? ''));
		if (!$kind) {
			throw new BadRequestHttpException('Invalid kind');
		}

		$id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
		if ($id === false) {
			throw new BadRequestHttpException('Invalid id');
		}

		$affected = $this->entityManager->createQueryBuilder()
			->delete($kind->entityClass(), 'r')
			->where('r.id = :id')
			->setParameter('id', $id)
			->getQuery()
			->execute();

		if ($affected === 0) {
			return $this->json(['error' => 'Report not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['id' => $id]);
	}
}
