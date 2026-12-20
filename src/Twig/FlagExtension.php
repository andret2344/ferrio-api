<?php

namespace App\Twig;

use Override;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `'PL'|flag` gives the flag emoji: the two letters as regional indicator symbols. Windows ships no
 * flag glyphs, so there the browser shows the letters; anything showing a flag should carry the
 * country's name in a title for that reason.
 */
class FlagExtension extends AbstractExtension
{
	private const int REGIONAL_INDICATOR_A = 0x1F1E6;

	#[Override]
	public function getFilters(): array
	{
		return [
			new TwigFilter('flag', self::flag(...)),
		];
	}

	public static function flag(?string $isoCode): string
	{
		if ($isoCode === null || preg_match('/^[A-Za-z]{2}$/', $isoCode) !== 1) {
			return '';
		}
		$flag = '';
		foreach (str_split(strtoupper($isoCode)) as $letter) {
			$flag .= mb_chr(self::REGIONAL_INDICATOR_A + ord($letter) - ord('A'), 'UTF-8');
		}
		return $flag;
	}
}
