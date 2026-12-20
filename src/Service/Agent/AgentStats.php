<?php

namespace App\Service\Agent;

use App\Entity\AgentAccount;
use App\Entity\HolidayImportSubmission;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use App\Service\Import\HolidayImportService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stats → Agents: what became of the agents' accepted proposals, which sites they come from, and how
 * much of their limits they use. Built from the submissions and their fates (computed on read, as on
 * the agent's own list), so it needs no table of its own.
 */
class AgentStats
{
	public const int TOP_DOMAINS = 25;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayImportService   $importService,
		private readonly AgentQuota             $quota,
	)
	{
	}

	/**
	 * @param AgentAccount|null $agent null for every agent
	 * @param int|null $days the period, null for all time
	 * @return array{
	 *     accepted: int,
	 *     fates: array<string, int>,
	 *     added_rate: float|null,
	 *     waiting: int,
	 *     domains: list<array{domain: string, proposals: int, added: int, rejected: int}>,
	 *     limits: list<array{agent: AgentAccount, used: int, submission_limit: int, pending: int, pending_limit: int}>
	 * }
	 */
	public function summary(?AgentAccount $agent, ?int $days, DateTimeImmutable $now): array
	{
		$since = null;
		if ($days !== null) {
			$since = $now->modify(sprintf('-%d days', $days));
		}
		$all = $this->acceptedSubmissions($agent);
		$fatesById = $this->importService->fates($all);

		$fates = ['added' => 0, 'rejected' => 0, 'removed' => 0, 'pending' => 0];
		$domains = [];
		$waitingTiles = [];
		$accepted = 0;
		foreach ($all as $submission) {
			$fate = $fatesById[$submission->id] ?? SubmissionFate::REMOVED;
			if ($fate === SubmissionFate::PENDING && $submission->candidateId !== null) {
				$waitingTiles[$submission->candidateId] = true;
			}
			if ($since !== null && $submission->createdAt < $since) {
				continue;
			}
			$accepted++;
			if (isset($fates[$fate->value])) {
				$fates[$fate->value]++;
			}
			$domain = self::domain($submission->sourceUrl);
			if ($domain === null) {
				continue;
			}
			$domains[$domain] ??= ['domain' => $domain, 'proposals' => 0, 'added' => 0, 'rejected' => 0];
			$domains[$domain]['proposals']++;
			if ($fate === SubmissionFate::ADDED) {
				$domains[$domain]['added']++;
			}
			if ($fate === SubmissionFate::REJECTED) {
				$domains[$domain]['rejected']++;
			}
		}
		usort($domains, fn(array $left, array $right) => [$right['proposals'], $left['domain']] <=> [$left['proposals'], $right['domain']]);

		$addedRate = null;
		$decided = $fates['added'] + $fates['rejected'];
		if ($decided > 0) {
			$addedRate = $fates['added'] / $decided;
		}

		return [
			'accepted' => $accepted,
			'fates' => $fates,
			'added_rate' => $addedRate,
			'waiting' => count($waitingTiles),
			'domains' => array_slice($domains, 0, self::TOP_DOMAINS),
			'limits' => $this->limits($agent, $now),
		];
	}

	/**
	 * The host without "www.", lower-case; null for a URL without one.
	 */
	public static function domain(?string $url): ?string
	{
		if ($url === null) {
			return null;
		}
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return null;
		}
		$host = strtolower($host);
		if (str_starts_with($host, 'www.')) {
			$host = substr($host, 4);
		}
		return $host;
	}

	/**
	 * @return list<HolidayImportSubmission>
	 */
	private function acceptedSubmissions(?AgentAccount $agent): array
	{
		$query = $this->entityManager->createQueryBuilder()
			->select('s')
			->from(HolidayImportSubmission::class, 's')
			->where('s.agent IS NOT NULL')
			->andWhere('s.verdict IN (:accepted)')
			->setParameter('accepted', [SubmissionVerdict::CREATED->value, SubmissionVerdict::JOINED->value])
			->orderBy('s.id', 'ASC');
		if ($agent !== null) {
			$query->andWhere('s.agent = :agent')->setParameter('agent', $agent);
		}
		return $query->getQuery()->getResult();
	}

	/**
	 * @return list<array{agent: AgentAccount, used: int, submission_limit: int, pending: int, pending_limit: int}>
	 */
	private function limits(?AgentAccount $agent, DateTimeImmutable $now): array
	{
		$agents = [$agent];
		if ($agent === null) {
			$agents = $this->entityManager->getRepository(AgentAccount::class)->findBy([], ['name' => 'ASC']);
		}
		$rows = [];
		foreach ($agents as $account) {
			$limit = $this->quota->submissionLimit($account);
			$rows[] = [
				'agent' => $account,
				'used' => $limit - $this->quota->submissionsLeft($account, $now),
				'submission_limit' => $limit,
				'pending' => $this->quota->pending($account),
				'pending_limit' => $this->quota->pendingLimit($account),
			];
		}
		return $rows;
	}
}
