<?php

namespace App\DTO;

/**
 * One holiday found by HolidaySearch: what the result row shows, and where the query matched when it
 * was not the Polish name - a match in another language or in a description says why the row is here.
 */
readonly class HolidaySearchResult
{
	/**
	 * @param string $kind 'fixed' | 'floating'
	 * @param string $when "17 February" for a fixed holiday, the algorithm's label for a floating one
	 * @param string|null $matchLanguage language code of the match, null when it is the Polish name or the id
	 * @param string|null $matchField 'name' | 'description', null when it is the Polish name or the id
	 * @param string|null $snippet the matched text, cut around the match
	 */
	public function __construct(
		public string  $kind,
		public int     $id,
		public string  $name,
		public string  $when,
		public ?string $countryCode,
		public ?string $countryName,
		public bool    $mature,
		public ?string $matchLanguage = null,
		public ?string $matchField = null,
		public ?string $snippet = null,
	)
	{
	}
}
