<?php

namespace App\Service\Agent;

use App\Entity\AgentAccount;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayImportSubmission;
use App\Enum\CorrectionField;
use App\Enum\CorrectionVerdict;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use App\Service\Correction\CorrectionService;
use App\Service\Import\HolidayImportService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stats → Agents: what became of the agents' accepted proposals and of their corrections, which sites the
 * proposals come from, and how much of their limits they use. Built from the submissions and their fates (computed on read, as on
 * the agent's own list), so it needs no table of its own.
 */
class AgentStats
{
	public const int TOP_DOMAINS = 25;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayImportService   $importService,
		private readonly AgentQuota             $quota,
		private readonly CorrectionService      $corrections,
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
	 *     limits: list<array{agent: AgentAccount, used: int, submission_limit: int, pending: int, pending_limit: int, corrections_used: int, correction_limit: int, corrections_pending: int, correction_pending_limit: int}>,
	 *     corrections: array{filed: int, fields: list<array{field: CorrectionField, accepted: int, rejected: int, waiting: int, replaced: int}>}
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
			'corrections' => $this->corrections($agent, $since),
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
	 * Filed corrections of the period and what became of each change, per field: a field the admin keeps
	 * rejecting is one to tell the agent to leave alone. A change of a deleted holiday counts nowhere.
	 *
	 * @return array{filed: int, fields: list<array{field: CorrectionField, accepted: int, rejected: int, waiting: int, replaced: int}>}
	 */
	private function corrections(?AgentAccount $agent, ?DateTimeImmutable $since): array
	{
		$query = $this->entityManager->createQueryBuilder()
			->select('c', 'i')
			->from(HolidayCorrection::class, 'c')
			->join('c.items', 'i')
			->where('c.verdict IN (:filed)')
			->setParameter('filed', [CorrectionVerdict::CREATED->value, CorrectionVerdict::REPLACED->value]);
		if ($agent !== null) {
			$query->andWhere('c.agent = :agent')->setParameter('agent', $agent);
		}
		if ($since !== null) {
			$query->andWhere('c.createdAt >= :since')->setParameter('since', $since);
		}
		/** @var list<HolidayCorrection> $found */
		$found = $query->getQuery()->getResult();
		$holidays = $this->corrections->holidays($found);

		$fields = [];
		foreach (CorrectionField::cases() as $field) {
			$fields[$field->value] = ['field' => $field, 'accepted' => 0, 'rejected' => 0, 'waiting' => 0, 'replaced' => 0];
		}
		foreach ($found as $correction) {
			$exists = isset($holidays[$correction->kind . ':' . $correction->metadataId]);
			foreach ($correction->items as $item) {
				$key = match ($this->corrections->itemStatus($item, $exists)->value) {
					'accepted' => 'accepted',
					'rejected' => 'rejected',
					'pending' => 'waiting',
					'replaced' => 'replaced',
					default => null,
				};
				if ($key !== null) {
					$fields[$item->field->value][$key]++;
				}
			}
		}
		$used = array_values(array_filter($fields, fn(array $row) => $row['accepted'] + $row['rejected'] + $row['waiting'] + $row['replaced'] > 0));
		return ['filed' => count($found), 'fields' => $used];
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
				'corrections_used' => $this->quota->correctionLimit($account) - $this->quota->correctionsLeft($account, $now),
				'correction_limit' => $this->quota->correctionLimit($account),
				'corrections_pending' => $this->quota->pendingCorrections($account),
				'correction_pending_limit' => $this->quota->correctionPendingLimit($account),
			];
		}
		return $rows;
	}
}
