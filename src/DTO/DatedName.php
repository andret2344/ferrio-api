<?php

namespace App\DTO;

/**
 * A holiday name with the date someone gave it, to compare with the stored holidays (HolidayDiffService).
 */
readonly class DatedName
{
	public function __construct(
		public string $name,
		public int    $day,
		public int    $month
	)
	{
	}
}
