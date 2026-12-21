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

	/** The name is already in the database, whatever its date. */
	public function isStored(): bool
	{
		return match ($this) {
			self::EXACT, self::DATE_MISMATCH, self::FLOATING_MATCH => true,
			self::AMBIGUOUS, self::MISSING => false,
		};
	}
}
