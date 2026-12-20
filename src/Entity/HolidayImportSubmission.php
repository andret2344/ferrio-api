<?php

namespace App\Entity;

use App\DTO\ConflictAnswer;
use App\DTO\ProposalDetails;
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

	/** ISO code as the agent gave it; a plain column, so deleting a country never touches the history. */
	#[ORM\Column(length: 2, nullable: true)]
	private(set) ?string $countryCode = null;

	/** @var list<string>|null tag slugs as given; a slug deleted since is simply not shown */
	#[ORM\Column(type: 'json', nullable: true)]
	private(set) ?array $tags = null;

	/** A word to the admin - a tag the vocabulary lacks, a doubt about the date. */
	#[ORM\Column(length: 500, nullable: true)]
	private(set) ?string $note = null;

	/** The description as this submission brought it; the tile shows the merged one (HolidayImportDescription). */
	#[ORM\Column(type: 'text', nullable: true)]
	private(set) ?string $descriptionPl = null;

	#[ORM\Column(length: 255, nullable: true)]
	private(set) ?string $nameEn = null;

	#[ORM\Column(type: 'text', nullable: true)]
	private(set) ?string $descriptionEn = null;

	/** The agent's answer to a country conflict: 'same' or 'distinct' (ConflictResolution). */
	#[ORM\Column(length: 8, nullable: true)]
	private(set) ?string $conflictResolution = null;

	#[ORM\Column(length: 1000, nullable: true)]
	private(set) ?string $conflictReason = null;

	/** What the conflict was with, as the agent was shown it: "fixed:12", "floating:3" or "tile:7". */
	#[ORM\Column(length: 300, nullable: true)]
	private(set) ?string $conflictWith = null;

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

	public function attachDetails(ProposalDetails $details): void
	{
		$this->countryCode = $details->countryCode;
		$this->tags = $details->tags;
		if ($details->tags === []) {
			$this->tags = null;
		}
		$this->note = $details->note;
		$this->descriptionPl = $details->description?->descriptionPl;
		$this->nameEn = $details->description?->nameEn;
		$this->descriptionEn = $details->description?->descriptionEn;
	}

	public function attachConflict(?ConflictAnswer $answer, ?string $conflictWith): void
	{
		$this->conflictResolution = $answer?->resolution->value;
		$this->conflictReason = $answer?->reason;
		$this->conflictWith = $conflictWith;
	}

	public function hasDescription(): bool
	{
		return $this->descriptionPl !== null;
	}
}
