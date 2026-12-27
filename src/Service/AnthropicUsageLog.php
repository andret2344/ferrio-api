<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Records what each answer from Anthropic consumed, to judge whether prompt caching pays off: it does
 * from the second web search on, and costs a little extra for an answer with only one. Writes to its
 * own channel, because in production the main log drops everything below a warning.
 */
final readonly class AnthropicUsageLog
{
	public function __construct(
		#[Target('ai_usage')]
		private LoggerInterface $aiUsageLogger,
	)
	{
	}

	/** @param array<string, mixed> $response the decoded body of a successful Messages API response */
	public function record(string $purpose, array $response): void
	{
		$usage = $response['usage'] ?? [];
		$this->aiUsageLogger->info('Anthropic usage', [
			'purpose' => $purpose,
			'model' => $response['model'] ?? null,
			'stop_reason' => $response['stop_reason'] ?? null,
			'input_tokens' => $usage['input_tokens'] ?? 0,
			'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? 0,
			'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? 0,
			'output_tokens' => $usage['output_tokens'] ?? 0,
			'web_searches' => $usage['server_tool_use']['web_search_requests'] ?? 0,
			'web_fetches' => $usage['server_tool_use']['web_fetch_requests'] ?? 0,
		]);
	}
}
