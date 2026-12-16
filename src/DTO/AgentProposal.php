<?php

namespace App\DTO;

use InvalidArgumentException;

/**
 * One holiday as an agent submits it, validated as input from a stranger: every field ends up in the
 * admin panel, the name also in the verifier's prompt, and the URL as a clickable link.
 */
readonly class AgentProposal
{
	/** Same cap as the paste parser's: a longer "name" is a sentence, not a holiday. */
	public const int MAX_NAME_LENGTH = 120;

	public const int MAX_URL_LENGTH = 2048;

	private function __construct(
		public string $name,
		public int    $day,
		public int    $month,
		public string $sourceUrl
	)
	{
	}

	/**
	 * @param array<mixed> $payload
	 * @throws InvalidArgumentException with the offending field as its message prefix ("name: ...")
	 */
	public static function fromPayload(array $payload): self
	{
		$name = self::name($payload['name'] ?? null);
		$day = self::number($payload['day'] ?? null, 'day');
		$month = self::number($payload['month'] ?? null, 'month');
		// Checked against a leap year, so 29 February is a date.
		if (!checkdate($month, $day, 2024)) {
			throw new InvalidArgumentException('day: not a date in that month.');
		}
		return new self($name, $day, $month, self::url($payload['source_url'] ?? null));
	}

	private static function name(mixed $value): string
	{
		if (!is_string($value)) {
			throw new InvalidArgumentException('name: required, a string.');
		}
		// Control and invisible format characters have no business in a holiday name, and a newline
		// would let one submission pose as several lines wherever the name is printed.
		if (preg_match('/\p{C}/u', $value) !== 0) {
			throw new InvalidArgumentException('name: must not contain control or invisible characters.');
		}
		$name = trim((string)preg_replace('/\s+/u', ' ', $value));
		if ($name === '' || preg_match('/\p{L}/u', $name) !== 1) {
			throw new InvalidArgumentException('name: required, with at least one letter.');
		}
		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException(sprintf('name: at most %d characters.', self::MAX_NAME_LENGTH));
		}
		return $name;
	}

	private static function number(mixed $value, string $field): int
	{
		if (!is_int($value)) {
			throw new InvalidArgumentException(sprintf('%s: required, an integer.', $field));
		}
		return $value;
	}

	private static function url(mixed $value): string
	{
		if (!is_string($value) || trim($value) === '') {
			throw new InvalidArgumentException('source_url: required - the page the holiday was found on.');
		}
		$url = trim($value);
		if (strlen($url) > self::MAX_URL_LENGTH) {
			throw new InvalidArgumentException(sprintf('source_url: at most %d characters.', self::MAX_URL_LENGTH));
		}
		// Only http(s): anything else (javascript:, data:) would become a live link in the admin panel.
		$parts = parse_url($url);
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		if (filter_var($url, FILTER_VALIDATE_URL) === false
			|| !in_array($scheme, ['http', 'https'], true)
			|| ($parts['host'] ?? '') === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])) {
			throw new InvalidArgumentException('source_url: must be an http(s) URL without credentials.');
		}
		return $url;
	}
}
