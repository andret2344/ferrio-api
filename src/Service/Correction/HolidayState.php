<?php

namespace App\Service\Correction;

use App\Entity\Category;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\Language;
use App\Enum\CorrectionField;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A stored holiday as corrections see it: the agent's full read (`GET /agent/holidays/{kind}/{id}`,
 * with the algorithm and its args that the public v3 does not show) and the current value of one field
 * in the JSON shape a correction item stores (CorrectionField). Comparing values always goes through
 * `same()`, so a reordered args object or tag list is not a change.
 */
class HolidayState
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	public function find(string $kind, int $id): FixedHolidayMetadata|FloatingHolidayMetadata|null
	{
		return match ($kind) {
			'fixed' => $this->entityManager->getRepository(FixedHolidayMetadata::class)->find($id),
			'floating' => $this->entityManager->getRepository(FloatingHolidayMetadata::class)->find($id),
			default => null,
		};
	}

	public static function kindOf(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): string
	{
		if ($metadata instanceof FixedHolidayMetadata) {
			return 'fixed';
		}
		return 'floating';
	}

	public static function row(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, string $languageCode): FixedHoliday|FloatingHoliday|null
	{
		foreach ($metadata->holidays as $holiday) {
			if ($holiday->language->code === $languageCode) {
				return $holiday;
			}
		}
		return null;
	}

	public static function polishName(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): string
	{
		return self::row($metadata, Language::DEFAULT_CODE)?->name ?? '';
	}

	/**
	 * The current value of a field, in the shape CorrectionField documents.
	 */
	public static function value(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, CorrectionField $field, ?string $languageCode): mixed
	{
		return match ($field) {
			CorrectionField::NAME => self::row($metadata, (string)$languageCode)?->name,
			CorrectionField::DESCRIPTION => self::nonEmpty(self::row($metadata, (string)$languageCode)?->description),
			CorrectionField::URL => self::nonEmpty(self::row($metadata, (string)$languageCode)?->url),
			CorrectionField::DATE => self::date($metadata),
			CorrectionField::ALGORITHM => self::algorithm($metadata),
			CorrectionField::COUNTRY => $metadata->country?->isoCode,
			CorrectionField::TAGS => self::tags($metadata),
			CorrectionField::MATURE => $metadata->matureContent,
			CorrectionField::DELETE => null,
		};
	}

	/**
	 * The agent's read of a holiday, snake_case.
	 *
	 * @return array<string, mixed>
	 */
	public static function toArray(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): array
	{
		$translations = [];
		foreach ($metadata->holidays as $holiday) {
			$translations[$holiday->language->code] = [
				'name' => $holiday->name,
				'description' => self::nonEmpty($holiday->description),
				'url' => self::nonEmpty($holiday->url),
			];
		}
		ksort($translations);
		return [
			'kind' => self::kindOf($metadata),
			'id' => $metadata->id,
			'date' => self::date($metadata),
			'algorithm' => self::algorithm($metadata),
			'country' => $metadata->country?->isoCode,
			'tags' => self::tags($metadata),
			'mature' => $metadata->matureContent,
			'translations' => $translations,
		];
	}

	/**
	 * Whether two field values are the same, ignoring key order in objects (algorithm args).
	 */
	public static function same(mixed $a, mixed $b): bool
	{
		return self::normalize($a) === self::normalize($b);
	}

	/**
	 * Objects get their keys sorted; lists keep their order (tags are stored sorted already).
	 */
	public static function normalize(mixed $value): mixed
	{
		if (!is_array($value)) {
			return $value;
		}
		$value = array_map(self::normalize(...), $value);
		if (!array_is_list($value)) {
			ksort($value);
		}
		return $value;
	}

	/**
	 * @return array{day: int, month: int}|null
	 */
	private static function date(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): ?array
	{
		if (!$metadata instanceof FixedHolidayMetadata) {
			return null;
		}
		return ['day' => $metadata->day, 'month' => $metadata->month];
	}

	/**
	 * @return array{algorithm: string, args: array<string, mixed>|null}|null
	 */
	private static function algorithm(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): ?array
	{
		if (!$metadata instanceof FloatingHolidayMetadata) {
			return null;
		}
		$args = null;
		if ($metadata->algorithmArgs !== null && trim($metadata->algorithmArgs) !== '') {
			$decoded = json_decode($metadata->algorithmArgs, true);
			if (is_array($decoded)) {
				$args = self::normalize($decoded);
			}
		}
		return ['algorithm' => $metadata->algorithm->value, 'args' => $args];
	}

	/**
	 * @return list<string>
	 */
	private static function tags(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): array
	{
		$slugs = array_map(fn(Category $tag) => $tag->slug, $metadata->categories->toArray());
		sort($slugs);
		return array_values($slugs);
	}

	private static function nonEmpty(?string $text): ?string
	{
		if ($text === null || trim($text) === '') {
			return null;
		}
		return $text;
	}
}
