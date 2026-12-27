<?php

namespace App\DTO;

use App\Enum\Algorithm;
use App\Enum\CorrectionField;
use App\Enum\HolidayKind;
use App\Service\PlainPunctuation;
use InvalidArgumentException;

/**
 * One request to `POST /agent/corrections`, validated in shape as input from a stranger: every value
 * ends up in the admin panel and, once accepted, in the holiday the app shows.
 *
 * Whether the holiday, the languages, the country and the tags exist, and whether an algorithm gives a
 * date, is CorrectionService's question, since it needs the database.
 */
final readonly class AgentCorrection
{
	public const int MAX_REASON_LENGTH = 2000;

	private const array CHANGE_KEYS = ['names', 'descriptions', 'urls', 'date', 'algorithm', 'country', 'tags', 'mature', 'delete'];

	/**
	 * @param list<ProposedChange> $changes
	 */
	private function __construct(
		public string $kind,
		public int    $holidayId,
		public string $sourceUrl,
		public string $reason,
		public array  $changes,
	)
	{
	}

	/**
	 * @param array<mixed> $payload
	 * @throws InvalidArgumentException with the offending field as its message prefix
	 */
	public static function fromPayload(array $payload): self
	{
		$kind = $payload['kind'] ?? null;
		if (!is_string($kind) || HolidayKind::tryFrom($kind) === null) {
			throw new InvalidArgumentException('kind: "fixed" or "floating".');
		}
		$id = $payload['id'] ?? null;
		if (!is_int($id) || $id < 1) {
			throw new InvalidArgumentException('id: required, the holiday id from GET /v3/holidays.');
		}
		$sourceUrl = AgentProposal::url($payload['source_url'] ?? null);
		$reason = AgentProposal::text($payload['reason'] ?? null, 'reason');
		if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
			throw new InvalidArgumentException(sprintf('reason: at most %d characters.', self::MAX_REASON_LENGTH));
		}
		$changes = $payload['changes'] ?? null;
		if (!is_array($changes) || $changes === [] || array_is_list($changes)) {
			throw new InvalidArgumentException('changes: required, an object with at least one change.');
		}
		$unknown = array_diff(array_keys($changes), self::CHANGE_KEYS);
		if ($unknown !== []) {
			throw new InvalidArgumentException(sprintf('changes: unknown key "%s"; allowed: %s.', reset($unknown), implode(', ', self::CHANGE_KEYS)));
		}
		return new self($kind, $id, $sourceUrl, $reason, self::changes($kind, $changes));
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return list<ProposedChange>
	 */
	private static function changes(string $kind, array $changes): array
	{
		if (array_key_exists('delete', $changes)) {
			if ($changes['delete'] !== true) {
				throw new InvalidArgumentException('changes.delete: true, or leave it out.');
			}
			if (count($changes) > 1) {
				throw new InvalidArgumentException('changes.delete: comes alone; a holiday to delete needs no other change.');
			}
			return [new ProposedChange(CorrectionField::DELETE, null, true)];
		}

		$result = [];
		foreach ([['names', CorrectionField::NAME], ['descriptions', CorrectionField::DESCRIPTION], ['urls', CorrectionField::URL]] as [$key, $field]) {
			if (!array_key_exists($key, $changes)) {
				continue;
			}
			$perLanguage = $changes[$key];
			if (!is_array($perLanguage) || $perLanguage === [] || array_is_list($perLanguage)) {
				throw new InvalidArgumentException(sprintf('changes.%s: an object of language code to value, e.g. {"en": "..."}.', $key));
			}
			foreach ($perLanguage as $code => $value) {
				$code = (string)$code;
				if (preg_match('/^[A-Za-z0-9_-]{1,31}$/', $code) !== 1) {
					throw new InvalidArgumentException(sprintf('changes.%s: "%s" is not a language code from GET /agent/vocabulary.', $key, $code));
				}
				$label = sprintf('changes.%s.%s', $key, $code);
				$after = match ($field) {
					CorrectionField::NAME => AgentProposal::name($value, $label),
					CorrectionField::DESCRIPTION => PlainPunctuation::apply(AgentProposal::text($value, $label)) |> PlainPunctuation::withoutEmphasis(...),
					default => AgentProposal::url($value, $label),
				};
				$result[] = new ProposedChange($field, $code, $after);
			}
		}
		if (array_key_exists('date', $changes)) {
			if ($kind !== 'fixed') {
				throw new InvalidArgumentException('changes.date: fixed holidays only; a floating one changes its "algorithm".');
			}
			$date = $changes['date'];
			if (!is_array($date)) {
				throw new InvalidArgumentException('changes.date: {"day": D, "month": M}.');
			}
			$day = AgentProposal::number($date['day'] ?? null, 'changes.date.day');
			$month = AgentProposal::number($date['month'] ?? null, 'changes.date.month');
			// Checked against a leap year, so 29 February is a date.
			if (!checkdate($month, $day, 2024)) {
				throw new InvalidArgumentException('changes.date: not a date.');
			}
			$result[] = new ProposedChange(CorrectionField::DATE, null, ['day' => $day, 'month' => $month]);
		}
		if (array_key_exists('algorithm', $changes)) {
			if ($kind !== 'floating') {
				throw new InvalidArgumentException('changes.algorithm: floating holidays only; a fixed one changes its "date".');
			}
			$result[] = new ProposedChange(CorrectionField::ALGORITHM, null, self::algorithm($changes['algorithm']));
		}
		if (array_key_exists('country', $changes)) {
			$result[] = new ProposedChange(CorrectionField::COUNTRY, null, AgentProposal::country($changes['country']));
		}
		if (array_key_exists('tags', $changes)) {
			$tags = AgentProposal::tags($changes['tags']);
			sort($tags);
			$result[] = new ProposedChange(CorrectionField::TAGS, null, $tags);
		}
		if (array_key_exists('mature', $changes)) {
			if (!is_bool($changes['mature'])) {
				throw new InvalidArgumentException('changes.mature: true or false.');
			}
			$result[] = new ProposedChange(CorrectionField::MATURE, null, $changes['mature']);
		}
		return $result;
	}

	/**
	 * @return array{algorithm: string, args: array<string, mixed>}
	 */
	private static function algorithm(mixed $value): array
	{
		if (!is_array($value)) {
			throw new InvalidArgumentException('changes.algorithm: {"algorithm": "<value from GET /agent/vocabulary>", "args": {...}}.');
		}
		$algorithm = Algorithm::tryFrom((string)($value['algorithm'] ?? ''));
		if ($algorithm === null) {
			throw new InvalidArgumentException('changes.algorithm.algorithm: one of the algorithms in GET /agent/vocabulary.');
		}
		$args = $value['args'] ?? null;
		if (!is_array($args) || ($args !== [] && array_is_list($args))) {
			throw new InvalidArgumentException('changes.algorithm.args: a JSON object.');
		}
		return ['algorithm' => $algorithm->value, 'args' => $args];
	}
}
