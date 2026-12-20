<?php

namespace App\Entity;

use App\Enum\CorrectionDecision;
use App\Enum\CorrectionField;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change inside a correction: a field (and language, for the per-language ones), the value the
 * holiday had when the correction arrived (`before`, the server's snapshot) and the proposed one
 * (`after`). Only the admin's decision is stored; whether the change is stale - the holiday changed
 * since - or replaced is computed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'holiday_correction_item')]
#[ORM\Index(name: 'idx_correction_item_lookup', columns: ['field', 'language_code'])]
class HolidayCorrectionItem
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\ManyToOne(targetEntity: HolidayCorrection::class, inversedBy: 'items')]
	#[ORM\JoinColumn(name: 'correction_id', nullable: false, onDelete: 'CASCADE')]
	private(set) HolidayCorrection $correction;

	#[ORM\Column(length: 16, enumType: CorrectionField::class)]
	private(set) CorrectionField $field;

	/** Same length as `language.code`; a plain column, so deleting a language keeps the record. */
	#[ORM\Column(length: 31, nullable: true)]
	private(set) ?string $languageCode;

	/** BEFORE is a reserved word in MySQL: the backticks make Doctrine quote the column. */
	#[ORM\Column(name: '`before`', type: 'json', nullable: true)]
	private(set) mixed $before;

	#[ORM\Column(type: 'json', nullable: true)]
	private(set) mixed $after;

	#[ORM\Column(length: 8, nullable: true, enumType: CorrectionDecision::class)]
	private(set) ?CorrectionDecision $decision = null;

	#[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
	private(set) ?DateTimeImmutable $decidedAt = null;

	/** The admin's username, kept as text so deleting the account keeps the record. */
	#[ORM\Column(length: 180, nullable: true)]
	private(set) ?string $decidedBy = null;

	/** Shown to the agent in `GET /agent/corrections`. */
	#[ORM\Column(type: 'text', nullable: true)]
	private(set) ?string $rejectReason = null;

	public function __construct(HolidayCorrection $correction, CorrectionField $field, ?string $languageCode, mixed $before, mixed $after)
	{
		$this->correction = $correction;
		$this->field = $field;
		$this->languageCode = $languageCode;
		$this->before = $before;
		$this->after = $after;
	}

	public function decide(CorrectionDecision $decision, string $admin, ?string $rejectReason, DateTimeImmutable $at): void
	{
		$this->decision = $decision;
		$this->decidedBy = $admin;
		$this->rejectReason = $rejectReason;
		$this->decidedAt = $at;
	}
}
