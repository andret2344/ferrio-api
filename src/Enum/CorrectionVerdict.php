<?php

namespace App\Enum;

/**
 * What became of a correction the moment it arrived; stored, as the record of what the agent was told.
 * Every request is kept, also the ones that filed nothing, because the backstop counts them.
 */
enum CorrectionVerdict: string
{
	/** Filed; nothing of this agent's was waiting for the holiday. */
	case CREATED = 'created';

	/** Filed, and the still-pending changes of this agent's earlier correction of the holiday were replaced. */
	case REPLACED = 'replaced';

	/** Every proposed value equals the current one. Nothing filed. */
	case NOOP = 'noop';

	/** Every change that differs was rejected before. Nothing filed. */
	case REJECTED = 'rejected';

	public function filed(): bool
	{
		return $this === self::CREATED || $this === self::REPLACED;
	}
}
