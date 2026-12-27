<?php

namespace App\Tests\Service\Generator;

use App\Service\Generator\FetchedPages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FetchedPagesTest extends TestCase
{
	private const string URL = 'https://a.example.org';

	/** @return iterable<string, array{string, string, bool}> */
	public static function quotes(): iterable
	{
		$japanese = 'この記念日は、2月22日に[猫の日実行委員会](/wiki/x)によって1987年に制定された。';
		yield 'a Japanese sentence' => [$japanese, 'この記念日は、2月22日に猫の日実行委員会によって1987年に制定された。', true];
		yield 'a part of a Japanese sentence' => [$japanese, '猫の日実行委員会によって1987年に制定', true];
		yield 'a Japanese sentence of another page' => [$japanese, 'この記念日は国王によって1920年に制定された。', false];
		yield 'a too short Japanese quote' => [$japanese, 'この記念日は', false];
		yield 'a Chinese sentence' => ['世界猫日是每年八月八日庆祝的节日。', '世界猫日是每年八月八日庆祝的节日', true];
		yield 'a Thai sentence' => ['วันสงกรานต์เป็นวันขึ้นปีใหม่ไทยตามประเพณี', 'วันสงกรานต์เป็นวันขึ้นปีใหม่ไทย', true];
		yield 'an English sentence' => ['The day was founded in 1920.', 'The day was founded', true];
		yield 'a word cut in half' => ['The day was founded in 1920.', 'he day was founded in', false];
		yield 'a too short English quote' => ['The day was founded in 1920.', 'The day was', false];
	}

	#[DataProvider('quotes')]
	public function testAQuoteIsFoundInAnyScript(string $page, string $quote, bool $found): void
	{
		$pages = FetchedPages::of([self::page(['type' => 'text', 'media_type' => 'text/plain', 'data' => $page])]);

		$expected = null;
		if ($found) {
			$expected = self::URL;
		}
		self::assertSame($expected, $pages->pageOf($quote, self::URL));
	}

	public function testAPdfCountsAsNotOpened(): void
	{
		$text = 'The day was founded in 1920.';
		$pages = FetchedPages::of([
			self::page(['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($text)]),
			self::page(['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $text]),
		]);

		self::assertNull($pages->pageOf($text, self::URL));
		self::assertSame('', $pages->title(self::URL));
	}

	/**
	 * @param array<string, string> $source
	 * @return array<string, mixed>
	 */
	private static function page(array $source): array
	{
		return [
			'type' => 'web_fetch_tool_result',
			'content' => ['type' => 'web_fetch_result', 'url' => self::URL, 'content' => ['type' => 'document', 'source' => $source, 'title' => 'Page']],
		];
	}
}
