<?php

namespace App\DTO;

use App\Enum\SubmissionVerdict;

/**
 * What a submission told its submitter: the verdict, and for "joined" / "exists" the name it was
 * matched to, so the agent sees which holiday the matcher took it for.
 */
readonly class SubmissionResult
{
	public function __construct(
		public SubmissionVerdict $verdict,
		public ?string           $matchedName = null
	)
	{
	}
}
