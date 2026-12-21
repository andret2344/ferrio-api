<?php

namespace App\DTO;

/**
 * The optional part of a proposal, already validated: what an agent may add to name, date and source.
 */
readonly class ProposalDetails
{
	/**
	 * @param list<string> $tags tag slugs, each an existing tag
	 * @param string|null $nameEn the English name, as the agent's source gives it
	 */
	public function __construct(
		public ?string              $countryCode = null,
		public array                $tags = [],
		public ?string              $note = null,
		public ?string              $nameEn = null
	)
	{
	}
}
