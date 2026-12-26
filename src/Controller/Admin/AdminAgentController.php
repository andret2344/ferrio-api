<?php

namespace App\Controller\Admin;

use App\DTO\AgentLimits;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Enum\AgentLlm;
use App\Http\JsonBody;
use App\Repository\AgentAccountRepository;
use App\Service\Agent\AgentAccountManager;
use App\Service\Agent\AgentQuota;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * People → Agents: the agent accounts, their limits and the history of changes to them.
 *
 * Creating an account and rotating a token mint a credential, so both ask for the admin's password
 * again - a hijacked panel session must not be enough to give someone an agent token. After
 * MAX_REAUTH_FAILURES wrong passwords in a row the session is ended. The token goes back once, in a
 * JSON answer marked no-store, and is never readable again: only its hash is kept.
 */
#[Route('/admin/agents', name: 'admin_agents')]
class AdminAgentController extends AbstractController
{
	public const int MAX_REAUTH_FAILURES = 5;

	private const string CSRF_ID = 'agent_admin';

	private const string FAILURES_KEY = 'agent_reauth_failures';

	public function __construct(
		private readonly AgentAccountRepository $accounts,
		private readonly AgentAccountManager    $manager,
		private readonly AgentQuota             $quota,
	)
	{
	}

	#[Route('', name: '', methods: ['GET'])]
	public function index(): Response
	{
		$now = new DateTimeImmutable();
		$agents = array_map(fn(AgentAccount $agent) => [
			'account' => $agent,
			'used' => $this->quota->submissionLimit($agent) - $this->quota->submissionsLeft($agent, $now),
			'submissionLimit' => $this->quota->submissionLimit($agent),
			'pending' => $this->quota->pending($agent),
			'pendingLimit' => $this->quota->pendingLimit($agent),
			'runawayLimit' => $this->quota->runawayLimit($agent),
			'correctionsUsed' => $this->quota->correctionLimit($agent) - $this->quota->correctionsLeft($agent, $now),
			'correctionLimit' => $this->quota->correctionLimit($agent),
			'correctionsPending' => $this->quota->pendingCorrections($agent),
			'correctionPendingLimit' => $this->quota->correctionPendingLimit($agent),
		], $this->accounts->findBy([], ['name' => 'ASC']));

		return $this->render('admin/agents/index.html.twig', [
			'agents' => $agents,
			'llms' => AgentLlm::cases(),
			'history' => $this->manager->history(),
			'defaults' => [
				'submissions' => AgentQuota::DEFAULT_SUBMISSIONS,
				'pending' => AgentQuota::DEFAULT_PENDING,
				'corrections' => AgentQuota::DEFAULT_CORRECTIONS,
				'corrections_pending' => AgentQuota::DEFAULT_CORRECTIONS_PENDING,
			],
		]);
	}

	#[Route('/create', name: '_create', methods: ['POST'])]
	public function create(Request $request, UserPasswordHasherInterface $hasher, Security $security): JsonResponse
	{
		$payload = $this->payload($request);
		if ($payload === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		$refused = $this->reauthenticate($request, $payload, $hasher, $security);
		if ($refused !== null) {
			return $refused;
		}
		try {
			$name = trim((string)($payload['name'] ?? ''));
			$token = $this->manager->create($name, self::llmFrom($payload), self::limitsFrom($payload), $this->admin()->username);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		return self::tokenResponse($name, $token, Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}/rotate', name: '_rotate', methods: ['POST'])]
	public function rotate(int $id, Request $request, UserPasswordHasherInterface $hasher, Security $security): JsonResponse
	{
		$payload = $this->payload($request);
		$agent = $this->accounts->find($id);
		if ($payload === null || $agent === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		$refused = $this->reauthenticate($request, $payload, $hasher, $security);
		if ($refused !== null) {
			return $refused;
		}
		$token = $this->manager->rotate($agent, $this->admin()->username);
		return self::tokenResponse($agent->name, $token, Response::HTTP_OK);
	}

	#[Route('/{id<\d+>}/disable', name: '_disable', methods: ['POST'])]
	public function disable(int $id, Request $request): JsonResponse
	{
		$agent = $this->accounts->find($id);
		if ($this->payload($request) === null || $agent === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		$this->manager->disable($agent, $this->admin()->username);
		return $this->json(['ok' => true]);
	}

	#[Route('/{id<\d+>}/enable', name: '_enable', methods: ['POST'])]
	public function enable(int $id, Request $request): JsonResponse
	{
		$agent = $this->accounts->find($id);
		if ($this->payload($request) === null || $agent === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		$this->manager->enable($agent, $this->admin()->username);
		return $this->json(['ok' => true]);
	}

	#[Route('/{id<\d+>}/limits', name: '_limits', methods: ['POST'])]
	public function limits(int $id, Request $request): JsonResponse
	{
		$payload = $this->payload($request);
		$agent = $this->accounts->find($id);
		if ($payload === null || $agent === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$this->manager->setLimits($agent, self::limitsFrom($payload), $this->admin()->username);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		return $this->json(['ok' => true]);
	}

	#[Route('/{id<\d+>}/llm', name: '_llm', methods: ['POST'])]
	public function llm(int $id, Request $request): JsonResponse
	{
		$payload = $this->payload($request);
		$agent = $this->accounts->find($id);
		if ($payload === null || $agent === null) {
			return $this->json(['error' => 'Invalid request.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$this->manager->setLlm($agent, self::llmFrom($payload), $this->admin()->username);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		return $this->json(['ok' => true]);
	}

	/**
	 * The JSON body when it carries a valid CSRF token, else null.
	 *
	 * @return array<string, mixed>|null
	 */
	private function payload(Request $request): ?array
	{
		$payload = JsonBody::of($request);
		if ($payload === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string)($payload['_token'] ?? ''))) {
			return null;
		}
		return $payload;
	}

	/**
	 * Null when the password is the signed-in admin's; otherwise the refusal to send. The count of wrong
	 * passwords lives in the session, so it ends with it.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function reauthenticate(Request $request, array $payload, UserPasswordHasherInterface $hasher, Security $security): ?JsonResponse
	{
		$session = $request->getSession();
		$password = $payload['password'] ?? null;
		if (is_string($password) && $password !== '' && $hasher->isPasswordValid($this->admin(), $password)) {
			$session->remove(self::FAILURES_KEY);
			return null;
		}
		$failures = (int)$session->get(self::FAILURES_KEY, 0) + 1;
		if ($failures >= self::MAX_REAUTH_FAILURES) {
			$security->logout(false);
			return $this->json([
				'error' => 'Too many wrong passwords - you have been signed out.',
				'signed_out' => true,
			], Response::HTTP_UNAUTHORIZED);
		}
		$session->set(self::FAILURES_KEY, $failures);
		return $this->json([
			'error' => sprintf('Wrong password. %d more and you are signed out.', self::MAX_REAUTH_FAILURES - $failures),
		], Response::HTTP_FORBIDDEN);
	}

	/**
	 * Must be chosen, "Other" included: a silent default would leave every agent with the same icon.
	 *
	 * @param array<string, mixed> $payload
	 *
	 * @throws InvalidArgumentException
	 */
	private static function llmFrom(array $payload): AgentLlm
	{
		$value = $payload['llm'] ?? null;
		$llm = null;
		if (is_string($value)) {
			$llm = AgentLlm::tryFrom($value);
		}
		if ($llm === null) {
			throw new InvalidArgumentException('Choose the LLM the agent runs on, or "Other".');
		}
		return $llm;
	}

	/**
	 * A limit from the form: empty means the default.
	 *
	 * @throws InvalidArgumentException
	 */
	/**
	 * @param array<string, mixed> $payload
	 */
	private static function limitsFrom(array $payload): AgentLimits
	{
		return new AgentLimits(
			self::limit($payload['submissions'] ?? null),
			self::limit($payload['pending'] ?? null),
			self::limit($payload['corrections'] ?? null),
			self::limit($payload['corrections_pending'] ?? null),
		);
	}

	private static function limit(mixed $value): ?int
	{
		if ($value === null || $value === '') {
			return null;
		}
		$limit = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($limit === false) {
			throw new InvalidArgumentException('A limit must be a positive number, or empty for the default.');
		}
		return $limit;
	}

	private static function tokenResponse(string $name, string $token, int $status): JsonResponse
	{
		$response = new JsonResponse(['name' => $name, 'token' => $token], $status);
		// The only copy of the token: no cache, proxy or back button may keep it.
		$response->headers->set('Cache-Control', 'no-store');
		return $response;
	}

	private function admin(): AdminUser
	{
		$user = $this->getUser();
		if (!$user instanceof AdminUser) {
			throw new LogicException('The agent pages require an admin account.');
		}
		return $user;
	}
}
