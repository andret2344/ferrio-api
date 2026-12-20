<?php

namespace App\Enum;

/**
 * Where a submission stands now, as its submitter sees it. Computed on every read, never stored - the
 * same rule as a tile's status, because the tile may be gone and the holiday added or rejected since.
 */
enum SubmissionFate: string
{
	/** Its tile is still waiting for the admin. */
	case PENDING = 'pending';

	/** The holiday is stored now. */
	case ADDED = 'added';

	/** The name is on the blacklist. */
	case REJECTED = 'rejected';

	/** The tile was dropped without a decision; the holiday is neither stored nor rejected. */
	case REMOVED = 'removed';

	/** A country conflict question; nothing was filed. The answer, if any, is a submission of its own. */
	case CONFLICT = 'conflict';
}
