<?php

namespace App\Twig;

use DateTimeInterface;
use InvalidArgumentException;
use Override;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `local_time(at, style)` renders a moment as a `<local-time>` element (`assets/localTime.ts`) that shows it
 * in the browser's time zone: the server runs in UTC and does not know where the admin is. The text inside
 * is the UTC fallback shown until the script runs. Styles: `datetime` (2026-12-20 15:33), `date`
 * (2026-12-20, exact time on hover) and `relative` (5 hours ago, exact time on hover).
 */
class LocalTimeExtension extends AbstractExtension
{
	private const array FALLBACK_FORMATS = [
		'datetime' => 'Y-m-d H:i',
		'date' => 'Y-m-d',
		'relative' => 'Y-m-d H:i',
	];

	#[Override]
	public function getFunctions(): array
	{
		return [
			new TwigFunction('local_time', self::localTime(...), ['is_safe' => ['html']]),
		];
	}

	public static function localTime(?DateTimeInterface $at, string $style = 'datetime', ?string $titlePrefix = null, ?string $class = null): string
	{
		if ($at === null) {
			return '';
		}
		$format = self::FALLBACK_FORMATS[$style] ?? throw new InvalidArgumentException('Unknown local_time style: ' . $style);
		$attributes = [
			'datetime' => $at->format(DateTimeInterface::ATOM),
			'format' => $style,
		];
		if ($titlePrefix !== null) {
			$attributes['title-prefix'] = $titlePrefix;
		}
		if ($class !== null) {
			$attributes['class'] = $class;
		}
		$html = '<local-time';
		foreach ($attributes as $name => $value) {
			$html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML5) . '"';
		}
		return $html . '>' . $at->format($format) . ' UTC</local-time>';
	}
}
