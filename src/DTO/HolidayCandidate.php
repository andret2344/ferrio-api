<?php

namespace App\DTO;

/**
 * A Polish holiday name already in the database, with its match tokens precomputed.
 *
 * The tokens are cached on the object because the diff is an N x M comparison (pasted lines x
 * stored holidays) and re-tokenizing a stored name for every pasted line is the one thing that
 * would make the command slow.
 *
 * `day` / `month` are null for floating holidays, whose date is computed per year. `countryCode` is the
 * holiday's country, null for international ones; the import compares it with an agent's country.
 */
readonly class HolidayCandidate
{
	/**
	 * @param int $metadataId
	 * @param 'fixed'|'floating' $kind
	 * @param string $name
	 * @param string[] $tokens
	 * @param int|null $day
	 * @param int|null $month
	 * @param string|null $countryCode
	 */
	public function __construct(
		public int     $metadataId,
		public string  $kind,
		public string  $name,
		public array   $tokens,
		public ?int    $day = null,
		public ?int    $month = null,
		public ?string $countryCode = null
	)
	{
	}

	/** "fixed:12" - how tiles refer to a stored holiday (links, distinct-from markers). */
	public function key(): string
	{
		return $this->kind . ':' . $this->metadataId;
	}
}
