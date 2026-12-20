<?php

namespace App\DTO;

/**
 * A holiday description as an agent writes it: Polish, plus the English name and description. Always the
 * three together - a tile keeps one merged version of the set, never a Polish text from one agent beside
 * an English one from another.
 */
readonly class ProposalDescription
{
	public function __construct(
		public string $descriptionPl,
		public string $nameEn,
		public string $descriptionEn
	)
	{
	}
}
