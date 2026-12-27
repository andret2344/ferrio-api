<?php

namespace App\Tests\Service;

use App\Service\PlainPunctuation;
use PHPUnit\Framework\TestCase;

class PlainPunctuationTest extends TestCase
{
	public function testQuotesBecomeStraight(): void
	{
		self::assertSame('"Dzień Matki" i "Mother\'s Day"', PlainPunctuation::apply('„Dzień Matki” i “Mother’s Day”'));
		self::assertSame("'cytat'", PlainPunctuation::apply('‚cytat’'));
		self::assertSame("'quote'", PlainPunctuation::apply('‘quote’'));
	}

	public function testEveryDashBecomesAHyphen(): void
	{
		self::assertSame('1914-1918 - wojna - koniec - tak - -5', PlainPunctuation::apply('1914–1918 — wojna ‒ koniec ― tak - −5'));
	}

	public function testEllipsisBecomesThreeDots(): void
	{
		self::assertSame('I tak dalej...', PlainPunctuation::apply('I tak dalej…'));
	}

	public function testGuillemetsStay(): void
	{
		self::assertSame('« la fête » et ‹ ceci ›', PlainPunctuation::apply('« la fête » et ‹ ceci ›'));
	}

	public function testEmphasisLosesItsAsterisks(): void
	{
		self::assertSame('Święto Hana Matsuri i film Up.', PlainPunctuation::withoutEmphasis('Święto *Hana Matsuri* i film **Up**.'));
		self::assertSame('2 * 3 * 4, ocena 5*', PlainPunctuation::withoutEmphasis('2 * 3 * 4, ocena 5*'));
	}
}
