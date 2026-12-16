<?php

namespace App\Service\Agent;

use App\Entity\AgentAccount;
use App\Entity\HolidayImportSubmission;
use App\Service\Import\HolidayImportService;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The two limits on an agent, both counted from the submissions table rather than a rate limiter,
 * because what they protect is the admin's time to review, not the server:
 *
 * - at most `submissionLimit` submissions in any rolling WINDOW. Rolling, so a burst cannot straddle a
 *   reset; every recorded submission counts, "exists" and "joined" included, or an agent looping on
 *   duplicates would never hit it;
 * - at most `pendingLimit` tiles of its own waiting for review. This one ties the agent's pace to the
 *   admin's: an unreviewed queue stops the agent instead of growing past what anyone will read.
 */
class AgentQuota
{
	public const int DEFAULT_SUBMISSIONS = 30;
	public const string WINDOW = 'PT12H';
	public const int DEFAULT_PENDING = 200;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayImportService   $importService,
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

	/**
	 * @return list<DateTimeImmutable> when each submission inside the current window was made, oldest first
	 */
	private function recent(AgentAccount $agent, DateTimeImmutable $now): array
	{
		return array_map(
			fn(array $row) => $row['createdAt'],
			$this->entityManager->createQuery(
				'SELECT s.createdAt AS createdAt FROM ' . HolidayImportSubmission::class . ' s
				WHERE s.agent = :agent AND s.createdAt > :since
				ORDER BY s.createdAt ASC'
			)
				->setParameter('agent', $agent)
				->setParameter('since', $now->sub(new DateInterval(self::WINDOW)), 'datetimetz_immutable')
				->getArrayResult()
		);
	}

	public function submissionsLeft(AgentAccount $agent, DateTimeImmutable $now): int
	{
		return max(0, $this->submissionLimit($agent) - count($this->recent($agent, $now)));
	}

	/**
	 * @return int|null seconds until one more submission fits the window, or null when one fits now
	 */
	public function retryAfter(AgentAccount $agent, DateTimeImmutable $now): ?int
	{
		$recent = $this->recent($agent, $now);
		$limit = $this->submissionLimit($agent);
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
}
