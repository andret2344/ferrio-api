<?php

namespace App\Enum;

use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\Language;
use InvalidArgumentException;

/**
 * Fixed or floating, and the entity classes of each. The value is what routes, JSON, Twig and the
 * stored columns (HolidayCorrection::$kind, HolidayImportCandidate's link) carry as plain text.
 */
enum HolidayKind: string
{
	case FIXED = 'fixed';
	case FLOATING = 'floating';

	public static function of(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): self
	{
		if ($metadata instanceof FixedHolidayMetadata) {
			return self::FIXED;
		}
		return self::FLOATING;
	}

	/** @return class-string<FixedHolidayMetadata|FloatingHolidayMetadata> */
	public function metadataClass(): string
	{
		return match ($this) {
			self::FIXED => FixedHolidayMetadata::class,
			self::FLOATING => FloatingHolidayMetadata::class,
		};
	}

	/** @return class-string<FixedHoliday|FloatingHoliday> */
	public function holidayClass(): string
	{
		return match ($this) {
			self::FIXED => FixedHoliday::class,
			self::FLOATING => FloatingHoliday::class,
		};
	}

	/**
	 * A new name row of this kind; the metadata must be of this kind too.
	 */
	public function newHoliday(
		Language                                     $language,
		FixedHolidayMetadata|FloatingHolidayMetadata $metadata,
		string                                       $name,
		?string                                      $description,
		?string                                      $url
	): FixedHoliday|FloatingHoliday
	{
		if (self::of($metadata) !== $this) {
			throw new InvalidArgumentException(sprintf('A %s holiday needs %s metadata.', $this->value, $this->value));
		}
		if ($metadata instanceof FixedHolidayMetadata) {
			return new FixedHoliday($language, $metadata, $name, $description, $url);
		}
		return new FloatingHoliday($language, $metadata, $name, $description, $url);
	}

	/** @return list<string> */
	public static function values(): array
	{
		return array_column(self::cases(), 'value');
	}
}
