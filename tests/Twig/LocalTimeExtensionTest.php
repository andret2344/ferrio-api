<?php

namespace App\Tests\Twig;

use App\Twig\LocalTimeExtension;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LocalTimeExtensionTest extends TestCase
{
	public function testRendersTheMomentWithItsOffsetAndAUtcFallback(): void
	{
		$html = LocalTimeExtension::localTime(new DateTimeImmutable('2026-12-20 14:33:00 UTC'), 'date', 'Checked ', 'muted');

		self::assertSame('<time datetime="2026-12-20T14:33:00+00:00" data-local="date" data-local-title-prefix="Checked " class="muted">2026-12-20 UTC</time>', $html);
	}

	public function testRendersNothingForNoMoment(): void
	{
		self::assertSame('', LocalTimeExtension::localTime(null));
	}

	public function testRefusesAnUnknownStyle(): void
	{
		$this->expectException(InvalidArgumentException::class);
		LocalTimeExtension::localTime(new DateTimeImmutable(), 'ago');
	}
}
