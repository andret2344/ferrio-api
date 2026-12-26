<?php

namespace App\Enum;

/**
 * Which LLM is behind an agent account, as the admin declared it - nothing verifies it, so it only
 * picks an icon and must never decide about limits or trust. The provider, not the model version.
 */
enum AgentLlm: string
{
	case CLAUDE = 'claude';

	case CHATGPT = 'chatgpt';

	case GEMINI = 'gemini';

	case GROK = 'grok';

	case LLAMA = 'llama';

	case PERPLEXITY = 'perplexity';

	case OTHER = 'other';

	public function label(): string
	{
		return match ($this) {
			self::CLAUDE => 'Claude',
			self::CHATGPT => 'ChatGPT',
			self::GEMINI => 'Gemini',
			self::GROK => 'Grok',
			self::LLAMA => 'Llama',
			self::PERPLEXITY => 'Perplexity',
			self::OTHER => 'Other',
		};
	}

	/**
	 * The Bootstrap Icons class. The set has no Gemini, Grok or Llama logo: Gemini gets the generic AI
	 * stars, the other two their company's logo.
	 */
	public function icon(): string
	{
		return match ($this) {
			self::CLAUDE => 'bi-claude',
			self::CHATGPT => 'bi-openai',
			self::GEMINI => 'bi-stars',
			self::GROK => 'bi-twitter-x',
			self::LLAMA => 'bi-meta',
			self::PERPLEXITY => 'bi-perplexity',
			self::OTHER => 'bi-robot',
		};
	}
}
