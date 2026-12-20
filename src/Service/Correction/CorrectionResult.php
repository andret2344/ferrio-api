<?php

namespace App\Service\Correction;

use App\Entity\HolidayCorrection;

/**
 * What `CorrectionService::submit` did: the stored request (also when it filed nothing), the changes it
 * left out and why, and the earlier correction it replaced, if any.
 */
final readonly class CorrectionResult
{
	public const string UNCHANGED = 'unchanged';
	public const string REJECTED_BEFORE = 'rejected_before';

	/**
	 * @param list<array{field: string, language: string|null, why: string}> $dropped
	 */
	public function __construct(
		public HolidayCorrection $correction,
		public array             $dropped,
		public ?int              $replacedId,
	)
	{
	}
}
