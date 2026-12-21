<?php

namespace App\Controller\Agent;

use App\DTO\AgentProposal;
use App\Entity\AgentAccount;
use App\Entity\HolidayImportSubmission;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use App\Http\JsonBody;
use App\Service\Agent\AgentQuota;
use App\Service\Agent\AgentVocabulary;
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
 * tags, a note and the English name), read the vocabulary those may use, and see what became of its
 * own proposals. Nothing here stores a holiday - a proposal is a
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
		$payload = JsonBody::of($request);
		if ($payload === null) {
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
		$body['quota'] = $this->quotaView($agent);
		$status = Response::HTTP_OK;
		if ($result->verdict === SubmissionVerdict::CREATED) {
			$status = Response::HTTP_CREATED;
		}
		return $this->json($body, $status);
	}

	/**
	 * What a proposal may name - countries, tags - and the style a correction's descriptions follow.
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
				'name_en' => $submission->nameEn,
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
