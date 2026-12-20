<?php

namespace App\Entity;

use App\Enum\CorrectionVerdict;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * One request of an agent's to `POST /agent/corrections`: a set of changes to one stored holiday, with
 * one source and one reason for all of them. The admin decides each change on its own
 * (HolidayCorrectionItem); the status of the whole is computed from them, never stored.
 *
 * The holiday is referenced by kind and a plain `metadata_id` with no foreign key: deleting a holiday
 * - also because a correction asked for it - must not take the record of what was proposed with it.
 * The Polish name is copied in for the same reason, to show a correction of a holiday that is gone.
 */
#[ORM\Entity]
#[ORM\Table(name: 'holiday_correction')]
#[ORM\Index(name: 'idx_correction_agent_created', columns: ['agent_account_id', 'created_at'])]
#[ORM\Index(name: 'idx_correction_holiday', columns: ['kind', 'metadata_id'])]
class HolidayCorrection
{
	public const array KINDS = ['fixed', 'floating'];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\ManyToOne(targetEntity: AgentAccount::class)]
	#[ORM\JoinColumn(name: 'agent_account_id', nullable: false)]
	private(set) AgentAccount $agent;

	/** 'fixed' or 'floating' */
	#[ORM\Column(length: 8)]
	private(set) string $kind;

	#[ORM\Column]
	private(set) int $metadataId;

	#[ORM\Column(length: 255)]
	private(set) string $holidayName;

	#[ORM\Column(length: 2048)]
	private(set) string $sourceUrl;

	#[ORM\Column(type: 'text')]
	private(set) string $reason;

	#[ORM\Column(length: 8, enumType: CorrectionVerdict::class)]
	private(set) CorrectionVerdict $verdict;

	#[ORM\Column(type: 'datetimetz_immutable')]
	private(set) DateTimeImmutable $createdAt;

	/** Set when the same agent sent a newer correction of the holiday: its pending changes are replaced. */
	#[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
	private(set) ?DateTimeImmutable $replacedAt = null;

	/** The correction that replaced this one; a plain id, like the holiday's. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $replacedById = null;

	/** @var Collection<int, HolidayCorrectionItem> */
	#[ORM\OneToMany(targetEntity: HolidayCorrectionItem::class, mappedBy: 'correction', cascade: ['persist'])]
	#[ORM\OrderBy(['id' => 'ASC'])]
	private(set) Collection $items;

	public function __construct(
		AgentAccount      $agent,
		string            $kind,
		int               $metadataId,
		string            $holidayName,
		string            $sourceUrl,
		string            $reason,
		CorrectionVerdict $verdict,
		DateTimeImmutable $createdAt,
	)
	{
		$this->agent = $agent;
		$this->kind = $kind;
		$this->metadataId = $metadataId;
		$this->holidayName = $holidayName;
		$this->sourceUrl = $sourceUrl;
		$this->reason = $reason;
		$this->verdict = $verdict;
		$this->createdAt = $createdAt;
		$this->items = new ArrayCollection();
	}

	public function addItem(HolidayCorrectionItem $item): void
	{
		$this->items->add($item);
	}

	public function replaceBy(HolidayCorrection $newer, DateTimeImmutable $at): void
	{
		$this->replacedAt = $at;
		$this->replacedById = $newer->id;
	}
}
