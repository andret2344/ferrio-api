<?php

namespace App\Enum;

/**
 * What was done to an agent account, as its history records it (AgentAccountEvent).
 */
enum AgentAccountAction: string
{
	case CREATED = 'created';

	case ROTATED = 'rotated';

	case DISABLED = 'disabled';

	case ENABLED = 'enabled';

	case LIMITS = 'limits';

	case LLM = 'llm';

	public function label(): string
	{
		return match ($this) {
			self::CREATED => 'created',
			self::ROTATED => 'rotated the token of',
			self::DISABLED => 'disabled',
			self::ENABLED => 'enabled',
			self::LIMITS => 'changed the limits of',
			self::LLM => 'changed the LLM of',
		};
	}
}
