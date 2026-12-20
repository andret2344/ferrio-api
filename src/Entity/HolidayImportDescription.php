<?php

namespace App\Entity;

use App\DTO\ProposalDescription;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One version of a tile's merged description. A tile has one description at a time - the highest
 * version - and every agent that later brings its own is shown it and may merge the two into the next
 * version (optimistic: it names the version it merged, a stale one is refused).
 *
 * The tile is referenced by a plain `candidate_id` with no foreign key, like HolidayImportSubmission:
 * the history outlives the tile.
 */
#[ORM\Entity]
#[ORM\Table(name: 'holiday_import_description')]
#[ORM\UniqueConstraint(name: 'uniq_description_candidate_version', columns: ['candidate_id', 'version'])]
#[ORM\Index(name: 'idx_description_agent_created', columns: ['agent_account_id', 'created_at'])]
class HolidayImportDescription
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\Column]
	private(set) int $candidateId;

	#[ORM\Column]
	private(set) int $version;

	#[ORM\ManyToOne(targetEntity: AgentAccount::class)]
	#[ORM\JoinColumn(name: 'agent_account_id', nullable: true)]
	private(set) ?AgentAccount $agent;

	/** The submission that brought this version, or null for a merge sent on its own. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $submissionId;

	#[ORM\Column(type: 'text')]
	private(set) string $descriptionPl;

	#[ORM\Column(length: 255)]
	private(set) string $nameEn;

	#[ORM\Column(type: 'text')]
	private(set) string $descriptionEn;

	#[ORM\Column(type: 'datetimetz_immutable')]
	private(set) DateTimeImmutable $createdAt;

	public function __construct(
		int                 $candidateId,
		int                 $version,
		?AgentAccount       $agent,
		?int                $submissionId,
		ProposalDescription $description,
		DateTimeImmutable   $createdAt
	)
	{
		$this->candidateId = $candidateId;
		$this->version = $version;
		$this->agent = $agent;
		$this->submissionId = $submissionId;
		$this->descriptionPl = $description->descriptionPl;
		$this->nameEn = $description->nameEn;
		$this->descriptionEn = $description->descriptionEn;
		$this->createdAt = $createdAt;
	}

	public function isMerge(): bool
	{
		return $this->submissionId === null;
	}
}
