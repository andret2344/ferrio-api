<?php

namespace App\Enum;

/**
 * An agent's answer when its proposal's name matched a holiday of another country - stored or proposed.
 * The matcher compares names only, so whether "Dzień Niepodległości" (UA) is Poland's holiday is a
 * question for the agent, which knows what its source says.
 */
enum ConflictResolution: string
{
	/** The same holiday: the country difference is not a second holiday. */
	case SAME = 'same';

	/** A different holiday that happens to share the name. */
	case DISTINCT = 'distinct';
}
