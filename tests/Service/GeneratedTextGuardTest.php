<?php

namespace App\Tests\Service;

use App\Service\GeneratedTextGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeneratedTextGuardTest extends TestCase
{
	/** @return iterable<string, array{string, string}> answers that were really saved as descriptions, shortened */
	public static function notTexts(): iterable
	{
		yield 'refusal' => ["I can't write promotional content for this day.", 'refused'];
		yield 'discomfort' => ["I understand, but I don't feel comfortable writing about it.", 'refused'];
		yield 'Polish refusal' => ['Nie mogę napisać tego opisu.', 'refused'];
		yield 'refusal line' => ['REFUSED: the name is offensive', 'the name is offensive'];
		yield 'announcement' => ["Here is the final description:\n\nThis day is fun.", 'working notes'];
		yield 'second draft' => ["This day is old.\n\nNow let me write the full description:\n\nThis day is fun.", 'working notes'];
		yield 'research' => ['Based on my research, I found two dates.', 'working notes'];
		yield 'Polish notes' => ['Mam wystarczające informacje z wyszukiwania. Teraz napiszę opis.', 'working notes'];
		yield 'a stray tag' => ['This day is fun.</result>', 'working notes'];
		yield 'separator' => ["A draft.\n\n---\n\nThis day is fun.", 'working notes'];
		yield 'Cyrillic in a word' => ['Zapisano to w starożytnym Sumerу.', 'Sumerу'];
		yield 'Chinese in a word' => ['To 象徵iczny pomiar czasu.', '象徵iczny'];
		yield 'a Russian word' => ['Dzień obchodzą także Некоторые instytucje publiczne.', 'Некоторые'];
		yield 'Latin in a Ukrainian word' => ['Це святo відзначають щороку.', 'святo'];
	}

	#[DataProvider('notTexts')]
	public function testNamesTheProblem(string $text, string $expected): void
	{
		self::assertStringContainsString($expected, (string)GeneratedTextGuard::problem($text));
	}

	/** @return iterable<string, array{string}> */
	public static function texts(): iterable
	{
		yield 'plain' => ['To święto przypomina o kotach - i słusznie.'];
		yield 'a quoted shout' => ['Yell things such as "I\'m stressed and I can\'t take it anymore."'];
		yield 'an original name in brackets' => ['Święto Szacunku dla Starszych (敬老の日) obchodzi cała Japonia.'];
		yield 'an original name explained' => ['Bułgarzy określają go Ден на храбростта (Dzień Odwagi).'];
		yield 'an original name in asterisks' => ['Tadżycy mówią *Рӯзи истиқлолият*.'];
		yield 'a Greek letter and unit' => ['Dzień Liczby π i włókna o grubości 5 μm.'];
		yield 'Ukrainian' => ['Це свято відзначають щороку, а NASA готує покази.'];
		yield 'Japanese' => ['この日はTシャツの日です。'];
		yield 'a name' => ['Cat Day'];
	}

	#[DataProvider('texts')]
	public function testLetsATextPass(string $text): void
	{
		self::assertNull(GeneratedTextGuard::problem($text));
	}
}
