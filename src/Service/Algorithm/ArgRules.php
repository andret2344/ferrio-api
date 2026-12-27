<?php

namespace App\Service\Algorithm;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The building blocks of the resolvers' `argsRules()`. Messages follow the quoted key they are about:
 * `"month" must be a whole number from 1 to 12`.
 */
final class ArgRules
{
	private const int LEAP_YEAR = 2028;
	private const int COMMON_YEAR = 2027;

	/**
	 * An object with exactly these keys; any other key is refused, so a typo in an optional one shows too.
	 *
	 * @param array<string, Constraint> $fields
	 */
	public static function keys(array $fields): Constraint
	{
		return new Sequentially([
			new Type(type: 'array', message: 'must be an object'),
			new Collection(
				fields: $fields,
				extraFieldsMessage: 'is not a known key',
				missingFieldsMessage: 'is missing',
			),
		]);
	}

	public static function integer(int $min, int $max): Constraint
	{
		$message = sprintf('must be a whole number from %d to %d', $min, $max);
		return new Sequentially([
			new NotNull(message: $message),
			new Type(type: 'integer', message: $message),
			new Range(notInRangeMessage: $message, min: $min, max: $max),
		]);
	}

	public static function boolean(): Constraint
	{
		return new Sequentially([
			new NotNull(message: 'must be true or false'),
			new Type(type: 'bool', message: 'must be true or false'),
		]);
	}

	public static function nth(): Constraint
	{
		return self::integer(1, 5);
	}

	/** ISO: 1 is Monday, 7 is Sunday. */
	public static function dayOfWeek(): Constraint
	{
		return self::integer(1, 7);
	}

	public static function day(): Constraint
	{
		return self::integer(1, 31);
	}

	public static function month(): Constraint
	{
		return self::integer(1, 12);
	}

	/**
	 * The day under one key exists in the month under another; use after `keys()`. February 29 counts
	 * unless the date is only ever used in common years.
	 */
	public static function dayInMonth(string $dayKey = 'day', string $monthKey = 'month', bool $commonYear = false): Constraint
	{
		$year = self::LEAP_YEAR;
		if ($commonYear) {
			$year = self::COMMON_YEAR;
		}
		return new Callback(static function (array $args, ExecutionContextInterface $context) use ($dayKey, $monthKey, $year): void {
			if (!checkdate($args[$monthKey], $args[$dayKey], $year)) {
				$context->buildViolation('does not exist in that month')->atPath(sprintf('[%s]', $dayKey))->addViolation();
			}
		});
	}
}
