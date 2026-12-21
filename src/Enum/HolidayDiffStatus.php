<?php

namespace App\Enum;

/**
 * The verdict for one name and date compared against the database.
 *
 * Deliberately more than the three buckets a human would name (match / different date / missing):
 * a name can match a *floating* holiday, where "different date" is meaningless. It gets its own bucket
 * instead of being folded into MISSING, because folding it there would invite adding a duplicate.
 */
enum HolidayDiffStatus: string
{
	case EXACT = 'exact';
	case DATE_MISMATCH = 'date_mismatch';
	case FLOATING_MATCH = 'floating_match';
	case AMBIGUOUS = 'ambiguous';
	case MISSING = 'missing';

	public function label(): string
	{
		return match ($this) {
			self::EXACT => 'Already stored, same date',
			self::DATE_MISMATCH => 'Already stored, different date',
			self::FLOATING_MATCH => 'Matches a floating holiday - compare by hand',
			self::AMBIGUOUS => 'Close match - decide by hand',
			self::MISSING => 'Not in the database',
		};
	}
}
