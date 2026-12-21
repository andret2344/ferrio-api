<?php

namespace App\Controller\Agent;

use App\DTO\AgentCorrection;
use App\Entity\AgentAccount;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayCorrectionItem;
use App\Enum\CorrectionItemStatus;
use App\Enum\CorrectionVerdict;
use App\Enum\HolidayKind;
use App\Http\JsonBody;
use App\Service\Agent\AgentQuota;
use App\Service\Correction\CorrectionException;
use App\Service\Correction\CorrectionService;
use App\Service\Correction\HolidayState;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Corrections of stored holidays: an agent reads a holiday in full, sends a set of changes with one
 * source and one reason, and follows what the admin decided about each change. Nothing here writes to
 * a holiday - a correction waits in the panel (Inbox → Corrections) until the admin accepts a change.
 *
 * Behind the same `agent` firewall as AgentProposalController; see `.claude/rules/agent-proposals.md`.
 */
#[Route('/agent', name: 'agent')]
class AgentCorrectionController extends AbstractController
{
	public const int PER_PAGE = 100;

	public function __construct(
		private readonly CorrectionService      $corrections,
		private readonly HolidayState           $state,
		private readonly AgentQuota             $quota,
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	/**
	 * A holiday as a correction sees it, with the date rule the public v3 does not show. No limit: a
	 * read costs the admin nothing.
	 */
	#[Route('/holidays/{kind<fixed|floating>}/{id<\d+>}', name: '_holiday', methods: ['GET'])]
	public function holiday(string $kind, int $id): JsonResponse
	{
		$agent = $this->agent();
		$metadata = $this->state->find($kind, $id);
		if ($metadata === null) {
			return $this->json(['error' => sprintf('No %s holiday has id %d.', $kind, $id)], Response::HTTP_NOT_FOUND);
		}
		$body = HolidayState::toArray($metadata);
		$body['your_waiting_correction'] = $this->ownWaiting($agent, $metadata);
		return $this->json($body);
	}

	#[Route('/corrections', name: '_corrections_submit', methods: ['POST'])]
	public function submit(Request $request): JsonResponse
	{
		$agent = $this->agent();
		$payload = JsonBody::of($request);
		if ($payload === null) {
			return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$correction = AgentCorrection::fromPayload($payload);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$now = new DateTimeImmutable();
		$retryAfter = $this->quota->correctionRetryAfter($agent, $now);
		if ($retryAfter !== null) {
			return $this->tooMany(sprintf('Correction limit reached: %d filed per 12 hours.', $this->quota->correctionLimit($agent)), $retryAfter);
		}
		$runawayRetryAfter = $this->quota->correctionRunawayRetryAfter($agent, $now);
		if ($runawayRetryAfter !== null) {
			return $this->tooMany(
				sprintf('Request limit reached: %d corrections of any verdict per 12 hours.', $this->quota->correctionRunawayLimit($agent)),
				$runawayRetryAfter
			);
		}
		if ($this->quota->pendingCorrections($agent) >= $this->quota->correctionPendingLimit($agent)) {
			return $this->json([
				'error' => sprintf('Review queue full: %d of your corrections are waiting for review. Stop and try again later.', $this->quota->correctionPendingLimit($agent)),
			], Response::HTTP_TOO_MANY_REQUESTS);
		}

		try {
			$result = $this->corrections->submit($agent, $correction, $now);
		} catch (CorrectionException $exception) {
			return $this->json(['error' => $exception->getMessage()], $exception->getCode());
		}

		$stored = $result->correction;
		$body = ['verdict' => $stored->verdict->value, 'id' => $stored->id];
		if ($result->replacedId !== null) {
			$body['replaced_id'] = $result->replacedId;
		}
		$body['filed'] = array_map(fn(HolidayCorrectionItem $item) => [
			'field' => $item->field->value,
			'language' => $item->languageCode,
		], $stored->items->toArray());
		$body['dropped'] = $result->dropped;
		$body['quota'] = $this->quotaView($agent);
		$status = Response::HTTP_OK;
		if ($stored->verdict === CorrectionVerdict::CREATED || $stored->verdict === CorrectionVerdict::REPLACED) {
			$status = Response::HTTP_CREATED;
		}
		return $this->json($body, $status);
	}

	/**
	 * The agent's own corrections only, newest first, with where each change stands.
	 */
	#[Route('/corrections', name: '_corrections_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$agent = $this->agent();
		$page = max(1, $request->query->getInt('page', 1));
		$repository = $this->entityManager->getRepository(HolidayCorrection::class);
		/** @var list<HolidayCorrection> $corrections */
		$corrections = $repository->findBy(
			['agent' => $agent],
			['createdAt' => 'DESC', 'id' => 'DESC'],
			self::PER_PAGE,
			($page - 1) * self::PER_PAGE
		);
		$holidays = $this->corrections->holidays($corrections);

		return $this->json([
			'corrections' => array_map(function (HolidayCorrection $correction) use ($holidays) {
				$metadata = $holidays[$correction->kind . ':' . $correction->metadataId] ?? null;
				return [
					'id' => $correction->id,
					'kind' => $correction->kind,
					'holiday_id' => $correction->metadataId,
					'holiday_name' => $correction->holidayName,
					'source_url' => $correction->sourceUrl,
					'reason' => $correction->reason,
					'verdict' => $correction->verdict->value,
					'status' => $this->corrections->status($correction, $metadata !== null)->value,
					'replaced_by' => $correction->replacedById,
					'submitted_at' => $correction->createdAt->format(DATE_ATOM),
					'changes' => array_map(function (HolidayCorrectionItem $item) use ($metadata) {
						$status = $this->corrections->itemStatus($item, $metadata !== null);
						return [
							'field' => $item->field->value,
							'language' => $item->languageCode,
							'before' => $item->before,
							'after' => $item->after,
							'status' => $status->value,
							// Only a waiting change can go stale; an accepted one differs from "before" by design.
							'stale' => $status === CorrectionItemStatus::PENDING && $this->corrections->isStale($item, $metadata),
							'reject_reason' => $item->rejectReason,
							'decided_at' => $item->decidedAt?->format(DATE_ATOM),
						];
					}, $correction->items->toArray()),
				];
			}, $corrections),
			'page' => $page,
			'per_page' => self::PER_PAGE,
			'total' => $repository->count(['agent' => $agent]),
			'quota' => $this->quotaView($agent),
		]);
	}

	private function ownWaiting(AgentAccount $agent, FixedHolidayMetadata|FloatingHolidayMetadata $metadata): ?int
	{
		foreach ($this->corrections->waiting($agent) as $correction) {
			if ($correction->kind === HolidayKind::of($metadata)->value && $correction->metadataId === $metadata->id) {
				return $correction->id;
			}
		}
		return null;
	}

	/**
	 * @return array<string, int>
	 */
	private function quotaView(AgentAccount $agent): array
	{
		return [
			'corrections_left' => $this->quota->correctionsLeft($agent, new DateTimeImmutable()),
			'correction_limit' => $this->quota->correctionLimit($agent),
			'pending' => $this->quota->pendingCorrections($agent),
			'pending_limit' => $this->quota->correctionPendingLimit($agent),
		];
	}

	private function tooMany(string $error, int $retryAfter): JsonResponse
	{
		$response = $this->json(['error' => $error], Response::HTTP_TOO_MANY_REQUESTS);
		$response->headers->set('Retry-After', (string)$retryAfter);
		return $response;
	}

	private function agent(): AgentAccount
	{
		$user = $this->getUser();
		if (!$user instanceof AgentAccount) {
			// Unreachable while the firewall and access_control hold; refuse rather than guess.
			throw new LogicException('The agent endpoints require an agent account.');
		}
		return $user;
	}
}
