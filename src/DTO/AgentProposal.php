<?php

namespace App\DTO;

use App\Entity\Country;
use App\Enum\ConflictResolution;
use App\Service\PlainPunctuation;
use InvalidArgumentException;

/**
 * One holiday as an agent submits it, validated as input from a stranger: every field ends up in the
 * admin panel, the name also in the verifier's prompt, and the URL as a clickable link.
 *
 * Only the shape is checked here. Whether the country and the tags exist is the controller's question
 * (AgentVocabulary), since it needs the database.
 */
readonly class AgentProposal
{
	/** Same cap as the paste parser's: a longer "name" is a sentence, not a holiday. */
	public const int MAX_NAME_LENGTH = 120;

	public const int MAX_URL_LENGTH = 2048;

	public const int MAX_NOTE_LENGTH = 500;

	public const int MAX_DESCRIPTION_LENGTH = 4000;

	public const int MAX_REASON_LENGTH = 1000;

	public const int MAX_TAGS = 10;

	private function __construct(
		public string          $name,
		public int             $day,
		public int             $month,
		public string          $sourceUrl,
		public ProposalDetails $details,
		public ?ConflictAnswer $conflictAnswer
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
		$details = new ProposalDetails(
			self::country($payload['country'] ?? null),
			self::tags($payload['tags'] ?? null),
			self::optionalLine($payload['note'] ?? null, 'note', self::MAX_NOTE_LENGTH),
			self::description($payload)
		);
		return new self($name, $day, $month, self::url($payload['source_url'] ?? null), $details, self::conflictAnswer($payload));
	}

	/**
	 * Parses only the description fields - the same rules as in a proposal - for a merge sent on its own.
	 *
	 * @param array<mixed> $payload
	 * @throws InvalidArgumentException
	 */
	public static function descriptionFromPayload(array $payload): ProposalDescription
	{
		$description = self::description($payload);
		if ($description === null) {
			throw new InvalidArgumentException('description_pl: required, with name_en and description_en.');
		}
		return $description;
	}

	/** Also AgentCorrection's. */
	public static function country(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		if (!is_string($value) || preg_match('/^[A-Za-z]{2}$/', $value) !== 1) {
			throw new InvalidArgumentException('country: an ISO 3166-1 alpha-2 code such as "PL", or null.');
		}
		return Country::normalizeCode($value);
	}

	/**
	 * @return list<string>
	 */
	public static function tags(mixed $value): array
	{
		if ($value === null) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidArgumentException('tags: a list of tag slugs from GET /agent/vocabulary.');
		}
		if (count($value) > self::MAX_TAGS) {
			throw new InvalidArgumentException(sprintf('tags: at most %d.', self::MAX_TAGS));
		}
		$tags = [];
		foreach ($value as $tag) {
			if (!is_string($tag) || preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $tag) !== 1) {
				throw new InvalidArgumentException('tags: each a tag slug from GET /agent/vocabulary.');
			}
			$tags[$tag] = $tag;
		}
		return array_values($tags);
	}

	/**
	 * @param array<mixed> $payload
	 */
	private static function description(array $payload): ?ProposalDescription
	{
		$fields = ['description_pl', 'name_en', 'description_en'];
		$given = array_filter($fields, fn(string $field) => ($payload[$field] ?? null) !== null);
		if ($given === []) {
			return null;
		}
		if (count($given) !== count($fields)) {
			throw new InvalidArgumentException('description_pl, name_en, description_en: all three together, or none.');
		}
		$nameEn = self::name($payload['name_en'], 'name_en');
		return new ProposalDescription(
			PlainPunctuation::apply(self::text($payload['description_pl'], 'description_pl')),
			$nameEn,
			PlainPunctuation::apply(self::text($payload['description_en'], 'description_en'))
		);
	}

	/**
	 * @param array<mixed> $payload
	 */
	private static function conflictAnswer(array $payload): ?ConflictAnswer
	{
		$resolution = $payload['conflict_resolution'] ?? null;
		$reason = $payload['conflict_reason'] ?? null;
		if ($resolution === null && $reason === null) {
			return null;
		}
		$parsed = null;
		if (is_string($resolution)) {
			$parsed = ConflictResolution::tryFrom($resolution);
		}
		if ($parsed === null) {
			throw new InvalidArgumentException('conflict_resolution: "same" or "distinct", sent with conflict_reason.');
		}
		$reason = self::optionalLine($reason, 'conflict_reason', self::MAX_REASON_LENGTH);
		if ($reason === null) {
			throw new InvalidArgumentException('conflict_reason: required with conflict_resolution - say what your source shows.');
		}
		return new ConflictAnswer($parsed, $reason);
	}

	/**
	 * A one-line text: no control characters, whitespace collapsed; empty counts as not given.
	 */
	private static function optionalLine(mixed $value, string $field, int $maxLength): ?string
	{
		if ($value === null) {
			return null;
		}
		if (!is_string($value)) {
			throw new InvalidArgumentException(sprintf('%s: a string.', $field));
		}
		if (preg_match('/\p{C}/u', $value) !== 0) {
			throw new InvalidArgumentException(sprintf('%s: one line, without control or invisible characters.', $field));
		}
		$text = trim((string)preg_replace('/\s+/u', ' ', $value));
		if ($text === '') {
			return null;
		}
		if (mb_strlen($text) > $maxLength) {
			throw new InvalidArgumentException(sprintf('%s: at most %d characters.', $field, $maxLength));
		}
		return $text;
	}

	/**
	 * A description: paragraphs allowed (line breaks normalized to "\n"), every other control or
	 * invisible character refused.
	 */
	/** Also AgentCorrection's: a multi-line text, line breaks the only control characters. */
	public static function text(mixed $value, string $field): string
	{
		if (!is_string($value)) {
			throw new InvalidArgumentException(sprintf('%s: a string.', $field));
		}
		$text = str_replace(["\r\n", "\r"], "\n", $value);
		if (preg_match('/[^\P{C}\n]/u', $text) !== 0) {
			throw new InvalidArgumentException(sprintf('%s: no control or invisible characters other than line breaks.', $field));
		}
		$text = trim((string)preg_replace(["/[ \t]+/u", "/\n{3,}/"], [' ', "\n\n"], $text));
		if ($text === '') {
			throw new InvalidArgumentException(sprintf('%s: must not be empty.', $field));
		}
		if (mb_strlen($text) > self::MAX_DESCRIPTION_LENGTH) {
			throw new InvalidArgumentException(sprintf('%s: at most %d characters.', $field, self::MAX_DESCRIPTION_LENGTH));
		}
		return $text;
	}

	/** Also AgentCorrection's: one line, at least one letter, plain punctuation. */
	public static function name(mixed $value, string $field = 'name'): string
	{
		if (!is_string($value)) {
			throw new InvalidArgumentException(sprintf('%s: required, a string.', $field));
		}
		// Control and invisible format characters have no business in a holiday name, and a newline
		// would let one submission pose as several lines wherever the name is printed.
		if (preg_match('/\p{C}/u', $value) !== 0) {
			throw new InvalidArgumentException(sprintf('%s: must not contain control or invisible characters.', $field));
		}
		$name = PlainPunctuation::apply(trim((string)preg_replace('/\s+/u', ' ', $value)));
		if ($name === '' || preg_match('/\p{L}/u', $name) !== 1) {
			throw new InvalidArgumentException(sprintf('%s: required, with at least one letter.', $field));
		}
		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException(sprintf('%s: at most %d characters.', $field, self::MAX_NAME_LENGTH));
		}
		return $name;
	}

	public static function number(mixed $value, string $field): int
	{
		if (!is_int($value)) {
			throw new InvalidArgumentException(sprintf('%s: required, an integer.', $field));
		}
		return $value;
	}

	/** Also AgentCorrection's. */
	public static function url(mixed $value, string $field = 'source_url'): string
	{
		if (!is_string($value) || trim($value) === '') {
			throw new InvalidArgumentException(sprintf('%s: required, an http(s) URL.', $field));
		}
		$url = trim($value);
		if (strlen($url) > self::MAX_URL_LENGTH) {
			throw new InvalidArgumentException(sprintf('%s: at most %d characters.', $field, self::MAX_URL_LENGTH));
		}
		// Only http(s): anything else (javascript:, data:) would become a live link in the admin panel.
		$parts = parse_url($url);
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		if (filter_var($url, FILTER_VALIDATE_URL) === false
			|| !in_array($scheme, ['http', 'https'], true)
			|| ($parts['host'] ?? '') === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])) {
			throw new InvalidArgumentException(sprintf('%s: must be an http(s) URL without credentials.', $field));
		}
		return $url;
	}
}
