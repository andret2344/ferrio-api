<?php

namespace App\Entity;

use App\Enum\SubmissionVerdict;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One holiday handed to the import by someone: an agent through `/agent/proposals`, or an admin
 * pasting a list. It is the record of who proposed what, and it has to outlive the tile.
 *
 * Tiles come and go - "Remove" deletes one, a paste prunes the resolved ones - so the tile is
 * referenced by a plain `candidate_id` with no foreign key: a missing tile is an answer ("the tile is
 * gone"), not a broken row, and no cascade can take the history with it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'holiday_import_submission')]
#[ORM\Index(name: 'idx_submission_agent_created', columns: ['agent_account_id', 'created_at'])]
#[ORM\Index(name: 'idx_submission_candidate', columns: ['candidate_id'])]
class HolidayImportSubmission
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\Column(nullable: true)]
	private(set) ?int $candidateId;

	#[ORM\ManyToOne(targetEntity: AgentAccount::class)]
	#[ORM\JoinColumn(name: 'agent_account_id', nullable: true)]
	private(set) ?AgentAccount $agent;

	#[ORM\ManyToOne(targetEntity: AdminUser::class)]
	#[ORM\JoinColumn(name: 'admin_user_id', nullable: true, onDelete: 'SET NULL')]
	private(set) ?AdminUser $admin;

	/** The name as submitted, which may differ from the tile's. */
	#[ORM\Column(length: 255)]
	private(set) string $name;

	#[ORM\Column(type: 'smallint')]
	private(set) int $day;

	#[ORM\Column(type: 'smallint')]
	private(set) int $month;

	#[ORM\Column(length: 2048, nullable: true)]
	private(set) ?string $sourceUrl;

	#[ORM\Column(length: 8, enumType: SubmissionVerdict::class)]
	private(set) SubmissionVerdict $verdict;

	#[ORM\Column(type: 'datetimetz_immutable')]
	private(set) DateTimeImmutable $createdAt;

	public function __construct(
		?AgentAccount     $agent,
		?AdminUser        $admin,
		string            $name,
		int               $day,
		int               $month,
		?string           $sourceUrl,
		SubmissionVerdict $verdict,
		?int              $candidateId,
		DateTimeImmutable $createdAt
	)
	{
		$this->agent = $agent;
		$this->admin = $admin;
		$this->name = $name;
		$this->day = $day;
		$this->month = $month;
		$this->sourceUrl = $sourceUrl;
		$this->verdict = $verdict;
		$this->candidateId = $candidateId;
		$this->createdAt = $createdAt;
	}
}
