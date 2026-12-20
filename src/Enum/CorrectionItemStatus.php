<?php

namespace App\Enum;

/**
 * Where one change stands now. Computed on read from the decision, the correction and the holiday, never
 * stored - the same rule as a tile's status.
 */
enum CorrectionItemStatus: string
{
	case PENDING = 'pending';
	case ACCEPTED = 'accepted';
	case REJECTED = 'rejected';

	/** Never decided: the agent sent a newer correction of the holiday first. */
	case REPLACED = 'replaced';

	/** Never decided: the holiday was deleted. */
	case HOLIDAY_DELETED = 'holiday_deleted';
}
