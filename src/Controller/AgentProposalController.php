<?php

namespace App\Controller;

use App\DTO\AgentProposal;
use App\Entity\AgentAccount;
use App\Entity\HolidayImportDescription;
use App\Entity\HolidayImportSubmission;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use App\Service\Agent\AgentQuota;
use App\Service\Agent\AgentVocabulary;
use App\Service\Import\DescriptionConflictException;
use App\Service\Import\HolidayImportService;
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
 * The whole of what an AI agent can do: propose a fixed holiday for the import page (with country,
 * tags, a note and a description), merge its description into the tile's, read the vocabulary those
 * may use, and see what became of its own proposals. Nothing here stores a holiday - a proposal is a
 * tile for the admin.
 *
 * Reached only through the stateless `agent` firewall (bearer token, AgentTokenHandler), which no
 * other path uses; the panel's session never authenticates here and the token never authenticates
 * there. The answer to a proposal is the check itself (created / joined / exists / rejected /
 * conflict), so an agent needs no read access to the tiles to avoid duplicates.
 */
#[Route('/agent', name: 'agent')]
class AgentProposalController extends AbstractController
{
	public const int PER_PAGE = 100;

	public function __construct(
		private readonly HolidayImportService   $importService,
		private readonly AgentQuota             $quota,
		private readonly AgentVocabulary        $vocabulary,
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	#[Route('/proposals', name: '_proposals_submit', methods: ['POST'])]
	public function submit(Request $request): JsonResponse
	{
		$agent = $this->agent();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$proposal = AgentProposal::fromPayload($payload);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$country = $proposal->details->countryCode;
		if ($country !== null && !$this->vocabulary->hasCountry($country)) {
			return $this->json(['error' => sprintf('country: "%s" is not in GET /agent/vocabulary.', $country)], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$unknownTags = $this->vocabulary->unknownTags($proposal->details->tags);
		if ($unknownTags !== []) {
			return $this->json([
				'error' => sprintf('tags: not in GET /agent/vocabulary: %s. Ask for a missing tag in "note" instead.', implode(', ', $unknownTags)),
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$now = new DateTimeImmutable();
		$retryAfter = $this->quota->retryAfter($agent, $now);
		if ($retryAfter !== null) {
			return $this->tooMany(
				sprintf('Submission limit reached: %d accepted per 12 hours.', $this->quota->submissionLimit($agent)),
				$retryAfter
			);
		}
		$runawayRetryAfter = $this->quota->runawayRetryAfter($agent, $now);
		if ($runawayRetryAfter !== null) {
			return $this->tooMany(
				sprintf('Request limit reached: %d submissions of any verdict per 12 hours.', $this->quota->runawayLimit($agent)),
				$runawayRetryAfter
			);
		}
		if ($this->quota->pending($agent) >= $this->quota->pendingLimit($agent)) {
			return $this->json([
				'error' => sprintf('Review queue full: %d of your proposals are waiting for review. Stop and try again later.', $this->quota->pendingLimit($agent)),
			], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$result = $this->importService->submit($agent, $proposal);

		$body = ['verdict' => $result->verdict->value];
		if ($result->submissionId !== null) {
			$body['id'] = $result->submissionId;
		}
		if ($result->matchedName !== null) {
			$body['matched_name'] = $result->matchedName;
		}
		if ($result->conflict !== null) {
			$body['conflict'] = $result->conflict;
		}
		if ($result->description !== null) {
			$body['description'] = self::descriptionView($result->description);
		}
		$body['quota'] = $this->quotaView($agent);
		$status = Response::HTTP_OK;
		if ($result->verdict === SubmissionVerdict::CREATED) {
			$status = Response::HTTP_CREATED;
		}
		return $this->json($body, $status);
	}

	/**
	 * The agent's merge of its own description into the tile's current one. `base_version` is the
	 * version it merged; when someone merged in between, 409 with the new current version.
	 */
	#[Route('/proposals/{id<\d+>}/description', name: '_proposals_description', methods: ['POST'])]
	public function mergeDescription(int $id, Request $request): JsonResponse
	{
		$agent = $this->agent();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_BAD_REQUEST);
		}
		$baseVersion = $payload['base_version'] ?? null;
		if (!is_int($baseVersion) || $baseVersion < 0) {
			return $this->json(['error' => 'base_version: required, the version you merged (0 when there was none).'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		try {
			$description = AgentProposal::descriptionFromPayload($payload);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$runawayRetryAfter = $this->quota->runawayRetryAfter($agent, new DateTimeImmutable());
		if ($runawayRetryAfter !== null) {
			return $this->tooMany(
				sprintf('Request limit reached: %d submissions of any verdict per 12 hours.', $this->quota->runawayLimit($agent)),
				$runawayRetryAfter
			);
		}
		try {
			$merged = $this->importService->mergeDescription($agent, $id, $baseVersion, $description);
		} catch (DescriptionConflictException $exception) {
			$body = ['error' => $exception->getMessage()];
			if ($exception->current !== null) {
				$body['description'] = self::descriptionView($exception->current);
			}
			return $this->json($body, Response::HTTP_CONFLICT);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}
		return $this->json(['version' => $merged->version], Response::HTTP_CREATED);
	}

	/**
	 * What a proposal may name - countries, tags - and the style its descriptions follow.
	 */
	#[Route('/vocabulary', name: '_vocabulary', methods: ['GET'])]
	public function vocabulary(): JsonResponse
	{
		$this->agent();
		// Keeps an algorithm without args as {} rather than [], since args are an object.
		return $this->json($this->vocabulary->toArray(), context: ['preserve_empty_objects' => true]);
	}

	/**
	 * The agent's own proposals only, newest first, with where each stands now.
	 */
	#[Route('/proposals', name: '_proposals_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$agent = $this->agent();
		$page = max(1, $request->query->getInt('page', 1));
		$repository = $this->entityManager->getRepository(HolidayImportSubmission::class);
		/** @var list<HolidayImportSubmission> $submissions */
		$submissions = $repository->findBy(
			['agent' => $agent],
			['createdAt' => 'DESC', 'id' => 'DESC'],
			self::PER_PAGE,
			($page - 1) * self::PER_PAGE
		);
		$fates = $this->importService->fates($submissions);

		return $this->json([
			'proposals' => array_map(fn(HolidayImportSubmission $submission) => [
				'id' => $submission->id,
				'name' => $submission->name,
				'day' => $submission->day,
				'month' => $submission->month,
				'source_url' => $submission->sourceUrl,
				'country' => $submission->countryCode,
				'tags' => $submission->tags ?? [],
				'note' => $submission->note,
				'has_description' => $submission->hasDescription(),
				'conflict_resolution' => $submission->conflictResolution,
				'verdict' => $submission->verdict->value,
				'status' => ($fates[$submission->id] ?? SubmissionFate::REMOVED)->value,
				'submitted_at' => $submission->createdAt->format(DATE_ATOM),
			], $submissions),
			'page' => $page,
			'per_page' => self::PER_PAGE,
			'total' => $repository->count(['agent' => $agent]),
			'quota' => $this->quotaView($agent),
		]);
	}

	/**
	 * @return array{version: int, description_pl: string, name_en: string, description_en: string}
	 */
	private static function descriptionView(HolidayImportDescription $description): array
	{
		// The text only: who wrote it and from which sources is the admin's to see, not another agent's.
		return [
			'version' => $description->version,
			'description_pl' => $description->descriptionPl,
			'name_en' => $description->nameEn,
			'description_en' => $description->descriptionEn,
		];
	}

	/**
	 * @return array<string, int>
	 */
	private function quotaView(AgentAccount $agent): array
	{
		return [
			'submissions_left' => $this->quota->submissionsLeft($agent, new DateTimeImmutable()),
			'submission_limit' => $this->quota->submissionLimit($agent),
			'pending' => $this->quota->pending($agent),
			'pending_limit' => $this->quota->pendingLimit($agent),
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
