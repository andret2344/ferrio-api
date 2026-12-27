<?php

namespace App\Tests\Service;

use App\Service\AnthropicUsageLog;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class AnthropicUsageLogTest extends TestCase
{
	public function testRecordsTokensCacheAndSearches(): void
	{
		$handler = new TestHandler();

		new AnthropicUsageLog(new Logger('ai_usage', [$handler]))->record('description', [
			'model' => 'claude-sonnet-4-6',
			'stop_reason' => 'end_turn',
			'usage' => [
				'input_tokens' => 105,
				'cache_creation_input_tokens' => 7345,
				'cache_read_input_tokens' => 7123,
				'output_tokens' => 603,
				'server_tool_use' => ['web_search_requests' => 2, 'web_fetch_requests' => 3],
			],
		]);

		self::assertSame([
			'purpose' => 'description',
			'model' => 'claude-sonnet-4-6',
			'stop_reason' => 'end_turn',
			'input_tokens' => 105,
			'cache_creation_input_tokens' => 7345,
			'cache_read_input_tokens' => 7123,
			'output_tokens' => 603,
			'web_searches' => 2,
			'web_fetches' => 3,
		], $handler->getRecords()[0]->context);
	}

	public function testAnAnswerWithoutUsageIsRecordedAsZeros(): void
	{
		$handler = new TestHandler();

		new AnthropicUsageLog(new Logger('ai_usage', [$handler]))->record('verify', []);

		self::assertSame(0, $handler->getRecords()[0]->context['input_tokens']);
	}
}
