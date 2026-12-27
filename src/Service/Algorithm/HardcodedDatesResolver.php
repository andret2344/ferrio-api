<?php

namespace App\Service\Algorithm;

use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

readonly class HardcodedDatesResolver implements AlgorithmResolverInterface
{
	#[Override]
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	public function calculate(array $args, int $year): ?array
	{
		$yearStr = (string)$year;

		if (!isset($args[$yearStr])) {
			return null;
		}

		$parts = explode('.', $args[$yearStr]);

		return [
			'day' => (int)$parts[0],
			'month' => (int)$parts[1]
		];
	}

	#[Override]
	public function argsRules(): Constraint
	{
		return new Callback(static function (array $args, ExecutionContextInterface $context): void {
			foreach ($args as $year => $date) {
				$path = sprintf('[%s]', $year);
				if (preg_match('/^\d{4}$/D', (string)$year) !== 1) {
					$context->buildViolation('is not a four-digit year')->atPath($path)->addViolation();
				} else if (!is_string($date) || preg_match('/^(\d{1,2})\.(\d{1,2})$/D', $date, $parts) !== 1) {
					$context->buildViolation('must be a "day.month" text, like "12.9"')->atPath($path)->addViolation();
				} else if (!checkdate((int)$parts[2], (int)$parts[1], (int)$year)) {
					$context->buildViolation('is not a date of that year')->atPath($path)->addViolation();
				}
			}
		});
	}
}
