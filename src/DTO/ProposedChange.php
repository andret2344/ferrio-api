<?php

namespace App\DTO;

use App\Enum\CorrectionField;

/**
 * One change of an agent's correction, validated in shape: the field, its language for the
 * per-language fields, and the proposed value in the JSON shape CorrectionField documents.
 */
final readonly class ProposedChange
{
	public function __construct(
		public CorrectionField $field,
		public ?string         $languageCode,
		public mixed           $after,
	)
	{
	}
}
