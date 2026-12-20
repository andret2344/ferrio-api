<?php

namespace App\Service\Agent;

use App\Entity\AgentAccount;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayImportDescription;
use App\Entity\HolidayImportSubmission;
use App\Enum\CorrectionVerdict;
use App\Enum\SubmissionVerdict;
use App\Service\Correction\CorrectionService;
use App\Service\Import\HolidayImportService;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The limits on an agent, all counted from the submissions table rather than a rate limiter:
 *
 * - at most `submissionLimit` accepted submissions (ACCEPTED: "created" and "joined", the ones that
 *   reach a tile) in any rolling WINDOW. Rolling, so a burst cannot straddle a reset. "exists" and
 *   "rejected" cost the admin nothing, so they do not use up the limit;
 * - at most RUNAWAY_FACTOR times that many submissions of any verdict in the same window: a backstop
 *   for an agent looping on duplicates, each of which is still a stored row. A "conflict" verdict and a
 *   description merge count here and nowhere else;
 * - at most `pendingLimit` tiles of its own waiting for review. This one ties the agent's pace to the
 *   admin's: an unreviewed queue stops the agent instead of growing past what anyone will read.
 *
 * Corrections (`/agent/corrections`) are a queue of their own with the same three limits and their own
 * defaults, counted from the corrections table: filed ones ("created", "replaced") against
 * `correctionLimit`, every request against RUNAWAY_FACTOR times that, and corrections with a change
 * still waiting against `correctionPendingLimit`. Neither queue can use up the other's.
 */
class AgentQuota
{
	public const int DEFAULT_SUBMISSIONS = 30;
	public const string WINDOW = 'PT12H';
	public const int DEFAULT_PENDING = 200;
	public const int RUNAWAY_FACTOR = 10;
	public const array ACCEPTED = [SubmissionVerdict::CREATED, SubmissionVerdict::JOINED];
	public const int DEFAULT_CORRECTIONS = 60;
	public const int DEFAULT_CORRECTIONS_PENDING = 300;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayImportService   $importService,
		private readonly CorrectionService      $corrections,
	)
	{
	}

	public function submissionLimit(AgentAccount $agent): int
	{
		return $agent->submissionLimit ?? self::DEFAULT_SUBMISSIONS;
	}

	public function pendingLimit(AgentAccount $agent): int
	{
		return $agent->pendingLimit ?? self::DEFAULT_PENDING;
	}

	public function runawayLimit(AgentAccount $agent): int
	{
		return $this->submissionLimit($agent) * self::RUNAWAY_FACTOR;
	}

	/**
	 * @param list<SubmissionVerdict>|null $verdicts only these verdicts, or every one when null
	 * @return list<DateTimeImmutable> when each submission inside the current window was made, oldest first
	 */
	private function recent(AgentAccount $agent, DateTimeImmutable $now, ?array $verdicts): array
	{
		$dql = 'SELECT s.createdAt AS createdAt FROM ' . HolidayImportSubmission::class . ' s
			WHERE s.agent = :agent AND s.createdAt > :since';
		if ($verdicts !== null) {
			$dql .= ' AND s.verdict IN (:verdicts)';
		}
		$query = $this->entityManager->createQuery($dql . ' ORDER BY s.createdAt ASC')
			->setParameter('agent', $agent)
			->setParameter('since', $now->sub(new DateInterval(self::WINDOW)), 'datetimetz_immutable');
		if ($verdicts !== null) {
			$query->setParameter('verdicts', array_map(fn(SubmissionVerdict $verdict) => $verdict->value, $verdicts));
		}
		return array_map(fn(array $row) => $row['createdAt'], $query->getArrayResult());
	}

	public function submissionsLeft(AgentAccount $agent, DateTimeImmutable $now): int
	{
		return max(0, $this->submissionLimit($agent) - count($this->recent($agent, $now, self::ACCEPTED)));
	}

	/**
	 * @return int|null seconds until one more accepted submission fits the window, or null when one fits now
	 */
	public function retryAfter(AgentAccount $agent, DateTimeImmutable $now): ?int
	{
		return self::wait($this->recent($agent, $now, self::ACCEPTED), $this->submissionLimit($agent), $now);
	}

	/**
	 * @return int|null seconds until one more submission of any verdict fits the runaway backstop, or null
	 */
	public function runawayRetryAfter(AgentAccount $agent, DateTimeImmutable $now): ?int
	{
		$recent = [...$this->recent($agent, $now, null), ...$this->recentMerges($agent, $now)];
		sort($recent);
		return self::wait($recent, $this->runawayLimit($agent), $now);
	}

	/**
	 * Description merges sent on their own: no submission row, but still requests an agent stuck in a
	 * loop would repeat, so they count towards the backstop.
	 *
	 * @return list<DateTimeImmutable>
	 */
	private function recentMerges(AgentAccount $agent, DateTimeImmutable $now): array
	{
		$rows = $this->entityManager->createQuery(
			'SELECT d.createdAt AS createdAt FROM ' . HolidayImportDescription::class . ' d
			WHERE d.agent = :agent AND d.submissionId IS NULL AND d.createdAt > :since'
		)
			->setParameter('agent', $agent)
			->setParameter('since', $now->sub(new DateInterval(self::WINDOW)), 'datetimetz_immutable')
			->getArrayResult();
		return array_map(fn(array $row) => $row['createdAt'], $rows);
	}

	/**
	 * @param list<DateTimeImmutable> $recent
	 */
	private static function wait(array $recent, int $limit, DateTimeImmutable $now): ?int
	{
		if (count($recent) < $limit) {
			return null;
		}
		// The submission whose leaving the window brings the count below the limit.
		$freeing = $recent[count($recent) - $limit];
		$freeAt = $freeing->add(new DateInterval(self::WINDOW));
		return max(1, $freeAt->getTimestamp() - $now->getTimestamp());
	}

	public function pending(AgentAccount $agent): int
	{
		return $this->importService->pendingCount($agent);
	}

	public function correctionLimit(AgentAccount $agent): int
	{
		return $agent->correctionLimit ?? self::DEFAULT_CORRECTIONS;
	}

	public function correctionPendingLimit(AgentAccount $agent): int
	{
		return $agent->correctionPendingLimit ?? self::DEFAULT_CORRECTIONS_PENDING;
	}

	public function correctionRunawayLimit(AgentAccount $agent): int
	{
		return $this->correctionLimit($agent) * self::RUNAWAY_FACTOR;
	}

	public function correctionsLeft(AgentAccount $agent, DateTimeImmutable $now): int
	{
		return max(0, $this->correctionLimit($agent) - count($this->recentCorrections($agent, $now, true)));
	}

	/**
	 * @return int|null seconds until one more filed correction fits the window, or null when one fits now
	 */
	public function correctionRetryAfter(AgentAccount $agent, DateTimeImmutable $now): ?int
	{
		return self::wait($this->recentCorrections($agent, $now, true), $this->correctionLimit($agent), $now);
	}

	/**
	 * @return int|null seconds until one more correction request of any verdict fits the backstop, or null
	 */
	public function correctionRunawayRetryAfter(AgentAccount $agent, DateTimeImmutable $now): ?int
	{
		return self::wait($this->recentCorrections($agent, $now, false), $this->correctionRunawayLimit($agent), $now);
	}

	public function pendingCorrections(AgentAccount $agent): int
	{
		return $this->corrections->pendingCount($agent);
	}

	/**
	 * @return list<DateTimeImmutable> oldest first
	 */
	private function recentCorrections(AgentAccount $agent, DateTimeImmutable $now, bool $filedOnly): array
	{
		$dql = 'SELECT c.createdAt AS createdAt FROM ' . HolidayCorrection::class . ' c
			WHERE c.agent = :agent AND c.createdAt > :since';
		if ($filedOnly) {
			$dql .= ' AND c.verdict IN (:verdicts)';
		}
		$query = $this->entityManager->createQuery($dql . ' ORDER BY c.createdAt ASC')
			->setParameter('agent', $agent)
			->setParameter('since', $now->sub(new DateInterval(self::WINDOW)), 'datetimetz_immutable');
		if ($filedOnly) {
			$query->setParameter('verdicts', [CorrectionVerdict::CREATED->value, CorrectionVerdict::REPLACED->value]);
		}
		return array_map(fn(array $row) => $row['createdAt'], $query->getArrayResult());
	}
}
