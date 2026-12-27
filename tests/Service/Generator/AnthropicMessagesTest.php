<?php

namespace App\Tests\Service\Generator;

use App\Service\AnthropicUsageLog;
use App\Service\Generator\AnthropicFailure;
use App\Service\Generator\AnthropicMessages;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class AnthropicMessagesTest extends TestCase
{
	private int $requests = 0;

	public function testATurnThatKeepsPausingIsGivenUp(): void
	{
		$failure = $this->failureOf(60, 0);

		self::assertSame('The model did not finish its search. Try again.', $failure);
		self::assertSame(4, $this->requests);
	}

	/** The budget is for the whole turn: a resumed one gets only what the requests before it left. */
	public function testAPausedTurnIsNotResumedWhenItsTimeIsUp(): void
	{
		$failure = $this->failureOf(1, 1);

		self::assertSame('Anthropic did not answer in time. Try again.', $failure);
		self::assertSame(1, $this->requests);
	}

	/** Asks a model that pauses every time, each answer taking the given time. */
	private function failureOf(int $budget, int $secondsPerAnswer): string
	{
		$client = new MockHttpClient(function () use ($secondsPerAnswer): MockResponse {
			$this->requests++;
			sleep($secondsPerAnswer);
			return new MockResponse(json_encode(['stop_reason' => 'pause_turn', 'content' => [['type' => 'text', 'text' => 'Still looking.']]]));
		});
		$anthropic = new AnthropicMessages($client, new AnthropicUsageLog(new NullLogger()), new NullLogger(), 'test-key');
		try {
			$anthropic->ask('facts', 'system', [['role' => 'user', 'content' => 'question']], 'low', $budget);
		} catch (AnthropicFailure $failure) {
			return $failure->getMessage();
		}
		self::fail('The turn should have been given up.');
	}
}
