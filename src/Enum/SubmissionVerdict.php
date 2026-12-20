<?php

namespace App\Enum;

/**
 * What the import did with one submitted holiday, decided once, at the moment it arrived. Unlike a
 * tile's status this is stored: it is the record of what the submitter was told.
 */
enum SubmissionVerdict: string
{
	/** Nothing matched - the submission opened a new tile. */
	case CREATED = 'created';

	/** It landed on a tile that already existed (the same holiday, maybe reworded). */
	case JOINED = 'joined';

	/** The holiday is already stored with that date, or as a floating holiday. No tile was touched. */
	case EXISTS = 'exists';

	/** The name was rejected before, onto the blacklist. No tile was touched. */
	case REJECTED = 'rejected';

	/**
	 * The name matched a holiday - stored or proposed - of another country. No tile was touched: the
	 * agent is asked whether it is the same holiday and answers by sending the proposal again.
	 */
	case CONFLICT = 'conflict';
}
