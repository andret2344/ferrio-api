<?php

namespace App\Service\Generator;

use App\Service\GeneratedTextGuard;
use App\Service\PlainPunctuation;

/**
 * The second half of a description: writes it from the facts FactFinder confirmed, without any access
 * to the web, then has a separate request compare it with them sentence by sentence. Sentences without
 * cover are given back to the writer once; what still has none is reported to the admin.
 */
final readonly class DescriptionWriter
{
	/**
	 * For each of the at most four requests (write, check, correct, check again), so that together they
	 * stay below the 300 seconds after which the web server cuts the request.
	 */
	private const int SECONDS = 70;

	public function __construct(
		private AnthropicMessages $anthropic,
		private PromptTemplates   $prompts,
	)
	{
	}

	/**
	 * @param string $type description_pl, or description for any other language
	 * @param array<string, string> $vars the holiday's placeholders
	 * @param list<array{claim: string, quote: string, url: string}> $facts
	 * @return array{result: string, unsupported: ?list<array{sentence: string, reason: string}>} unsupported is null when the check failed
	 * @throws AnthropicFailure
	 */
	public function write(string $type, array $vars, array $facts): array
	{
		$list = self::describe($facts);
		$suffix = '';
		if ($type === 'description_pl') {
			$suffix = '_pl';
		}
		$system = $this->prompts->load('description_system' . $suffix);
		$messages = [['role' => 'user', 'content' => $this->prompts->load('description_user' . $suffix, $vars + ['{facts}' => $list])]];

		$content = $this->anthropic->ask($type, $system, $messages, 'medium', self::SECONDS);
		$text = self::usable($content);
		$unsupported = $this->check($text, $list);
		if ($unsupported === null || $unsupported === []) {
			return ['result' => $text, 'unsupported' => $unsupported];
		}

		$messages[] = ['role' => 'assistant', 'content' => $content];
		$messages[] = ['role' => 'user', 'content' => $this->prompts->load('description_correct', ['{sentences}' => self::encode($unsupported)])];
		try {
			$corrected = self::usable($this->anthropic->ask($type, $system, $messages, 'medium', self::SECONDS));
		} catch (AnthropicFailure) {
			// The first text is paid for and its weak sentences are known: better than nothing.
			return ['result' => $text, 'unsupported' => $unsupported];
		}
		return ['result' => $corrected, 'unsupported' => $this->check($corrected, $list)];
	}

	/** @return list<array{sentence: string, reason: string}>|null null when the check itself failed */
	private function check(string $text, string $facts): ?array
	{
		$prompt = $this->prompts->load('check_user', ['{text}' => $text, '{facts}' => $facts]);
		try {
			$content = $this->anthropic->ask('check', $this->prompts->load('check_system'), [['role' => 'user', 'content' => $prompt]], 'low', self::SECONDS);
			$listed = AnthropicMessages::json($content)['unsupported'] ?? null;
		} catch (AnthropicFailure) {
			return null;
		}
		if (!is_array($listed)) {
			return null;
		}
		$unsupported = array_map(self::uncovered(...), array_values($listed));
		if (in_array(null, $unsupported, true)) {
			// Skipping the item would report a sentence the check objected to as covered.
			return null;
		}
		return $unsupported;
	}

	/** @return array{sentence: string, reason: string}|null null when the item names no sentence */
	private static function uncovered(mixed $item): ?array
	{
		if (is_string($item)) {
			$item = ['sentence' => $item];
		}
		if (!is_array($item) || !is_string($item['sentence'] ?? null) || trim($item['sentence']) === '') {
			return null;
		}
		$reason = $item['reason'] ?? null;
		if (!is_string($reason)) {
			$reason = '';
		}
		return ['sentence' => $item['sentence'], 'reason' => $reason];
	}

	/**
	 * @param list<array<string, mixed>> $content
	 * @throws AnthropicFailure when the answer is no text to use
	 */
	private static function usable(array $content): string
	{
		return TaggedAnswer::of(AnthropicMessages::text($content)) |> PlainPunctuation::apply(...) |> self::guarded(...);
	}

	private static function guarded(string $text): string
	{
		if ($text === '') {
			throw new AnthropicFailure('The model returned no text.');
		}
		$problem = GeneratedTextGuard::problem($text);
		if ($problem !== null) {
			throw new AnthropicFailure($problem);
		}
		return PlainPunctuation::withoutEmphasis($text);
	}

	/**
	 * The address goes along so that the writer can tell what only one source mentions.
	 *
	 * @param list<array{claim: string, quote: string, url: string}> $facts
	 */
	private static function describe(array $facts): string
	{
		return array_map(fn(array $fact) => ['claim' => $fact['claim'], 'quote' => $fact['quote'], 'url' => $fact['url']], $facts) |> self::encode(...);
	}

	/** @param list<array<string, string>> $items */
	private static function encode(array $items): string
	{
		return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
	}
}
