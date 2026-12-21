<?php

namespace App\DTO;

use App\Enum\SubmissionVerdict;

/**
 * What a submission told its submitter: the verdict, and for "joined" / "exists" the name it was
 * matched to, so the agent sees which holiday the matcher took it for.
 *
 * `conflict` is set for the "conflict" verdict: what the name matched (a stored holiday, or another
 * agent's proposal - then only its name and countries), in the snake_case shape the agent reads. */
readonly class SubmissionResult
{
	/**
	 * @param array<string, mixed>|null $conflict
	 */
	public function __construct(
		public SubmissionVerdict         $verdict,
		public ?string                   $matchedName = null,
		public ?int                      $submissionId = null,
		public ?array                    $conflict = null
	)
	{
	}
}
