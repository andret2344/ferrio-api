<?php

namespace App\DTO;

use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportDescription;
use App\Entity\HolidayImportSubmission;
use App\Enum\ImportCandidateStatus;

/**
 * An import tile as the page renders it: the stored row plus its standing against the database now.
 */
readonly class ImportTile
{
	/**
	 * @param HolidayCandidate|null $match the stored holiday it is (DATE_MISMATCH, RESOLVED)
	 * @param list<array{candidate: HolidayCandidate, score: float}> $alternatives close stored names (AMBIGUOUS)
	 * @param list<array{day: int, month: int, count: int}> $conflictingDates source dates the stored one contradicts
	 * @param list<HolidayImportSubmission> $submissions who handed the import this holiday, oldest first
	 * @param list<HolidayImportDescription> $descriptions versions of its merged description, oldest first
	 * @param list<HolidayCandidate> $elsewhere stored holidays of the same name in other countries than the
	 *                                          tile's - different holidays, shown so the admin knows
	 */
	public function __construct(
		public HolidayImportCandidate $candidate,
		public ImportCandidateStatus  $status,
		public ?HolidayCandidate      $match = null,
		public array                  $alternatives = [],
		public array                  $conflictingDates = [],
		public array                  $submissions = [],
		public array                  $descriptions = [],
		public array                  $elsewhere = []
	)
	{
	}

	/**
	 * @param list<HolidayImportSubmission> $submissions
	 * @param list<HolidayImportDescription> $descriptions
	 */
	public function withSubmissions(array $submissions, array $descriptions): self
	{
		return new self($this->candidate, $this->status, $this->match, $this->alternatives, $this->conflictingDates, $submissions, $descriptions, $this->elsewhere);
	}

	public function currentDescription(): ?HolidayImportDescription
	{
		if ($this->descriptions === []) {
			return null;
		}
		return $this->descriptions[count($this->descriptions) - 1];
	}
}
