<?php

namespace App\Enum;

/**
 * What one change of an agent's correction touches. NAME, DESCRIPTION and URL are per language (the
 * item carries the language code); the rest belong to the holiday as a whole. Each value keeps one JSON
 * shape in `before` / `after`, which `HolidayState::value()` reads and `CorrectionService` writes.
 */
enum CorrectionField: string
{
	/** string */
	case NAME = 'name';

	/** string */
	case DESCRIPTION = 'description';

	/** string, an http(s) URL */
	case URL = 'url';

	/** {day, month}; fixed holidays only */
	case DATE = 'date';

	/** {algorithm, args}; floating holidays only */
	case ALGORITHM = 'algorithm';

	/** ISO code or null */
	case COUNTRY = 'country';

	/** sorted list of tag slugs */
	case TAGS = 'tags';

	/** bool */
	case MATURE = 'mature';

	/** before null, after true: delete the whole holiday. Comes alone, never with other changes. */
	case DELETE = 'delete';

	public function perLanguage(): bool
	{
		return match ($this) {
			self::NAME, self::DESCRIPTION, self::URL => true,
			default => false,
		};
	}

	public function label(): string
	{
		return match ($this) {
			self::NAME => 'Name',
			self::DESCRIPTION => 'Description',
			self::URL => 'Source URL',
			self::DATE => 'Date',
			self::ALGORITHM => 'Algorithm',
			self::COUNTRY => 'Country',
			self::TAGS => 'Tags',
			self::MATURE => 'Mature content',
			self::DELETE => 'Delete',
		};
	}
}
