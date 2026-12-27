<?php

namespace App\DTO;

/**
 * An algorithm change as a correction card shows it: both names, both args as formatted JSON, and what
 * the change does to the dates.
 */
readonly class AlgorithmDiff
{
	/**
	 * @param ?string $leftName null when there is nothing to compare with
	 * @param string $leftArgs empty when there is nothing to compare with
	 * @param array<int, string> $gives the proposed dates of this year and next, by year
	 * @param array<int, array{left: string, right: string}>|null $dateChanges the years up to $lastYear whose
	 *        date changes; null when there is nothing to compare with
	 */
	public function __construct(
		public ?string $leftName,
		public string  $rightName,
		public string  $leftArgs,
		public string  $rightArgs,
		public array   $gives,
		public ?array  $dateChanges,
		public int     $lastYear,
	)
	{
	}
}
