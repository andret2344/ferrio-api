<?php

namespace App\DTO;

/**
 * What "Add" on an import tile fills into the new holiday form. The admin sees all of it before saving;
 * nothing here is stored on its own.
 */
readonly class ImportPrefill
{
	/**
	 * @param list<string> $tagSlugs most given first
	 * @param string|null $nameEn the English name agents gave most
	 * @param string|null $sourceUrlFromAgent the agent's name when the URL is only its word, unchecked
	 */
	public function __construct(
		public string                    $name,
		public ?int                      $day,
		public ?int                      $month,
		public ?string                   $countryCode,
		public array                     $tagSlugs,
		public ?string                   $nameEn,
		public ?string                   $sourceUrl,
		public ?string                   $sourceUrlFromAgent
	)
	{
	}
}
