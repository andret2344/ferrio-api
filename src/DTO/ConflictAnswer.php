<?php

namespace App\DTO;

use App\Enum\ConflictResolution;

/**
 * An agent's answer to a country conflict, sent with the repeated proposal. The reason is required:
 * the admin reads it on the tile, and "distinct" without one is a guess.
 */
readonly class ConflictAnswer
{
	public function __construct(
		public ConflictResolution $resolution,
		public string             $reason
	)
	{
	}
}
