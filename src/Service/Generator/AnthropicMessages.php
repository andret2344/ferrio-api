<?php

namespace App\Service\Generator;

use App\Service\AnthropicTimeLimit;
use App\Service\AnthropicUsageLog;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks Claude for the holiday generator and the import "Check": one turn, resumed when the server pauses it (`pause_turn`).
 * Everything that goes wrong comes out as an AnthropicFailure with a sentence for the admin.
 */
class AnthropicMessages
{
	private const string MODEL = 'claude-sonnet-5-6';

	/** Room for the thinking too: it counts towards the limit and cannot be turned off. */
	private const int MAX_TOKENS = 16000;

	/** How many times a turn the server loop paused is resumed before giving up. */
	private const int MAX_CONTINUATIONS = 3;

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly AnthropicUsageLog   $usageLog,
		private readonly LoggerInterface     $logger,
		private readonly string              $anthropicApiKey,
	)
	{
	}

	public function isConfigured(): bool
	{
		return $this->anthropicApiKey !== '';
	}

	/**
	 * @param string $purpose what the usage log files the answer under
	 * @param list<array<string, mixed>> $messages
	 * @param string $effort low, medium, high...
	 * @param int $seconds how long the whole turn may take, resumptions included
	 * @param list<array<string, mixed>> $tools
	 * @param string $model the generator's unless the caller needs another
	 * @return list<array<string, mixed>> the content blocks of the whole turn
	 * @throws AnthropicFailure
	 */
	public function ask(string $purpose, string $system, array $messages, string $effort, int $seconds, array $tools = [], string $model = self::MODEL): array
	{
		$body = [
			'model' => $model,
			'max_tokens' => self::MAX_TOKENS,
			'output_config' => ['effort' => $effort],
			'fallbacks' => 'default',
			// The marker also makes the API cache search results and pages between the steps of this very
			// request, so a second search does not pay for the first one's results again.
			'system' => [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]],
			'messages' => $messages,
		];
		if ($tools !== []) {
			$body['tools'] = $tools;
		}

		$deadline = time() + $seconds;
		$content = [];
		for ($request = 0; $request <= self::MAX_CONTINUATIONS; $request++) {
			$result = $this->send($body, $deadline - time());
			$this->usageLog->record($purpose, $result);
			array_push($content, ...($result['content'] ?? []));

			$stopReason = $result['stop_reason'] ?? null;
			if ($stopReason !== 'pause_turn') {
				self::assertComplete($stopReason);
				return $content;
			}
			// A continuation brings only new blocks, so everything the turn has produced so far goes back,
			// as one assistant message: the roles must alternate.
			$body['messages'] = [...$messages, ['role' => 'assistant', 'content' => $content]];
			if (isset($result['container']['id'])) {
				$body['container'] = $result['container']['id'];
			}
		}
		throw new AnthropicFailure('The model did not finish its search. Try again.');
	}

	/**
	 * The text of an answer: the run of text blocks after the last block of another type. Text before a
	 * search is the model announcing what it is about to look up.
	 *
	 * @param list<array<string, mixed>> $content
	 */
	public static function text(array $content): string
	{
		$text = '';
		foreach ($content as $block) {
			if (($block['type'] ?? null) !== 'text') {
				$text = '';
				continue;
			}
			$text .= $block['text'] ?? '';
		}
		return trim($text);
	}

	/**
	 * The JSON object of an answer. Tolerates a code fence or a sentence around it, which the prompts
	 * forbid but a model occasionally writes anyway.
	 *
	 * @param list<array<string, mixed>> $content
	 * @return array<string, mixed>
	 * @throws AnthropicFailure
	 */
	public static function json(array $content): array
	{
		$text = self::text($content);
		$start = strpos($text, '{');
		$end = strrpos($text, '}');
		if ($start !== false && $end !== false && $end > $start) {
			$decoded = json_decode(substr($text, $start, $end - $start + 1), true, 16);
			if (is_array($decoded)) {
				return $decoded;
			}
		}
		throw new AnthropicFailure('The model returned a malformed answer. Try again.');
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function send(array $body, int $seconds): array
	{
		if ($seconds <= 0) {
			throw new AnthropicFailure('Anthropic did not answer in time. Try again.');
		}
		AnthropicTimeLimit::allow($seconds);
		try {
			$response = $this->httpClient->request('POST', 'https://api.anthropic.com/v1/messages', [
				'headers' => [
					'x-api-key' => $this->anthropicApiKey,
					'anthropic-version' => '2023-06-01',
					// A declined request is re-run on a fallback model chosen by refusal category.
					'anthropic-beta' => 'server-side-fallback-2026-07-01',
					'content-type' => 'application/json',
				],
				'json' => $body,
				// A non-streaming request sends nothing until the model is done.
				'timeout' => $seconds,
			]);
			$result = $response->toArray(false);
			$status = $response->getStatusCode();
		} catch (TimeoutExceptionInterface $exception) {
			$this->logger->error('Anthropic did not answer in time.', ['exception' => $exception]);
			throw new AnthropicFailure('Anthropic did not answer in time. Try again.', previous: $exception);
		} catch (ExceptionInterface $exception) {
			$this->logger->error('The request to Anthropic failed.', ['exception' => $exception]);
			throw new AnthropicFailure('The connection to Anthropic failed. Try again.', previous: $exception);
		}
		if ($status !== 200) {
			throw new AnthropicFailure((string)($result['error']['message'] ?? 'Unknown API error'));
		}
		return $result;
	}

	private static function assertComplete(?string $stopReason): void
	{
		if ($stopReason === 'max_tokens') {
			throw new AnthropicFailure('The model ran out of room and its text is cut off. Try again.');
		}
		if ($stopReason === 'refusal') {
			throw new AnthropicFailure('The model refused to answer.');
		}
	}
}
