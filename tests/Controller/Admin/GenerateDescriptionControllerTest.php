<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Tests\Fixture\AdminUserFixture;
use Closure;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class GenerateDescriptionControllerTest extends WebTestCase
{
	private const array FACTS = [['claim' => 'Święto powstało w 1920 roku.', 'quote' => 'The day was founded in 1920.', 'url' => 'https://a.example.org']];

	/** @var list<array<string, mixed>> */
	private array $capturedBodies = [];

	/** Runs inside the mocked Anthropic call, to look at the request while the model is asked. */
	private ?Closure $onRequest = null;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->capturedBodies = [];
		$this->onRequest = null;
	}

	public function testReturnsDescriptionPl(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('Opis świąteczny.'),
			['http_code' => 200],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis świąteczny.', $data['result']);

		$this->assertSame('claude-sonnet-5-6', $this->capturedBodies[0]['model']);
		$this->assertArrayNotHasKey('tools', $this->capturedBodies[0]);
		$this->assertStringContainsString('The day was founded in 1920.', $this->capturedBodies[0]['messages'][0]['content']);
		$this->assertStringNotContainsString('{facts}', $this->capturedBodies[0]['messages'][0]['content']);
		$this->assertStringContainsString('Boże Narodzenie', $this->capturedBodies[0]['messages'][0]['content']);
		$this->assertStringContainsString('25.12', $this->capturedBodies[0]['messages'][0]['content']);
		$this->assertStringContainsString('Ferrio', $this->capturedBodies[0]['system'][0]['text']);
		$this->assertSame(['type' => 'ephemeral'], $this->capturedBodies[0]['system'][0]['cache_control']);
	}

	public function testReturnsDescriptionInLanguage(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('A holiday description.'),
			['http_code' => 200],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 1, 'month' => 1, 'name' => 'Nowy Rok', 'type' => 'description', 'language' => 'German']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('A holiday description.', $data['result']);

		$this->assertStringContainsString('German', $this->capturedBodies[0]['messages'][0]['content']);
		$this->assertStringContainsString('Nowy Rok', $this->capturedBodies[0]['messages'][0]['content']);
	}

	public function testReturnsTranslatedName(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('Christmas'),
			['http_code' => 200],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie', 'type' => 'name', 'language' => 'English']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Christmas', $data['result']);

		$this->assertSame('web_search', $this->capturedBodies[0]['tools'][0]['name']);
		$this->assertStringContainsString('English', $this->capturedBodies[0]['messages'][0]['content']);
	}

	/**
	 * The file session handler locks the session for as long as it is open, so a generation that
	 * kept it open would stall every other request of the admin's browser until Anthropic answers.
	 */
	public function testSessionIsReleasedWhileTheModelIsAsked(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('Opis.'), ['http_code' => 200]));
		$sessionOpen = null;
		$this->onRequest = function () use (&$sessionOpen): void {
			$sessionOpen = static::getContainer()->get('request_stack')->getMainRequest()->getSession()->isStarted();
		};

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie']));

		$this->assertResponseIsSuccessful();
		$this->assertFalse($sessionOpen);

		// The firewall writes the token back after the session was released; the login must survive it.
		$client->request('GET', '/admin/');
		$this->assertResponseIsSuccessful();
	}

	public function testReturnsBadRequestWhenFieldsMissing(): void
	{
		$client = $this->createAuthenticatedClient();

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 25, 'month' => 12]));

		$this->assertResponseStatusCodeSame(400);
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertArrayHasKey('error', $data);
	}

	public function testReturns502OnApiError(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			json_encode(['error' => ['message' => 'Rate limited']]),
			['http_code' => 429],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

		$this->assertResponseStatusCodeSame(502);
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Rate limited', $data['error']);
	}

	/** @return iterable<string, array{MockResponse, string}> */
	public static function failedConnections(): iterable
	{
		// An empty chunk is how MockResponse simulates an idle timeout.
		yield 'timeout' => [new MockResponse(['', 'late']), 'Anthropic did not answer in time. Try again.'];
		yield 'broken connection' => [new MockResponse('', ['error' => 'Connection reset by peer']), 'The connection to Anthropic failed. Try again.'];
		yield 'not JSON' => [new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]), 'The connection to Anthropic failed. Try again.'];
	}

	#[DataProvider('failedConnections')]
	public function testAFailedConnectionIsReportedWithItsReason(MockResponse $response, string $expected): void
	{
		$client = $this->createAuthenticatedClient($response);

		$this->request($client, []);

		$this->assertResponseStatusCodeSame(502);
		$this->assertSame($expected, json_decode($client->getResponse()->getContent(), true)['error']);
	}

	/** PHP's default of 30 seconds used to end the request while Anthropic was still searching. */
	public function testTheModelGetsMoreTimeThanPhpGivesByDefault(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('Opis.'), ['http_code' => 200]));
		$limit = null;
		$this->onRequest = function () use (&$limit): void {
			$limit = (int)ini_get('max_execution_time');
		};

		set_time_limit(30);
		try {
			$this->generate($client, 'name');
		} finally {
			set_time_limit(0);
		}

		$this->assertResponseIsSuccessful();
		$this->assertSame(210, $limit);
	}

	public function testDefaultTypeFallsToDescriptionPl(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('Opis.'),
			['http_code' => 200],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 1, 'month' => 5, 'name' => 'Święto Pracy', 'type' => 'unknown_type']));

		$this->assertResponseIsSuccessful();

		$this->assertStringContainsString('Ferrio', $this->capturedBodies[0]['system'][0]['text']);
		$this->assertStringContainsString('polsku', $this->capturedBodies[0]['system'][0]['text']);
	}

	public function testRequiresAuthentication(): void
	{
		$client = static::createClient();

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['facts' => self::FACTS, 'day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

		// With form_login there is no Basic Auth challenge: the entry point redirects to the login form at `/`.
		$this->assertResponseRedirects('http://localhost/');
	}

	/**
	 * A floating holiday has no day and month of its own; before the rule was sent, every one of them
	 * went to the model as "1.01".
	 */
	public function testFloatingHolidaySendsItsRuleAndThisYearsDate(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('Opis.'), ['http_code' => 200]));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode([
			'facts' => self::FACTS,
			'name' => 'Święto Dziękczynienia',
			'algorithm' => 'nth_day_of_week_in_month',
			'algorithm_args' => ['nth' => 4, 'dayOfWeek' => 4, 'month' => 11],
		]));

		$this->assertResponseIsSuccessful();
		$prompt = $this->capturedBodies[0]['messages'][0]['content'];
		$this->assertStringContainsString('N-th day of week in month {"nth":4,"dayOfWeek":4,"month":11}', $prompt);
		$this->assertMatchesRegularExpression('/w \d{4} roku \d{1,2}\.11 \(dzień\.miesiąc\)/', $prompt);
		$this->assertStringNotContainsString('{date}', $prompt);
	}

	public function testRuleWithoutADateThisYearStillSendsTheRule(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('Opis.'), ['http_code' => 200]));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode([
			'facts' => self::FACTS,
			'name' => 'Jakieś święto',
			'type' => 'description',
			'algorithm' => 'hardcoded_dates',
			'algorithm_args' => ['1999' => '1.1'],
		]));

		$this->assertResponseIsSuccessful();
		$this->assertMatchesRegularExpression('/by the rule: Hardcoded dates \{"1999":"1\.1"\} \(it gives no date in \d{4}\)/', $this->capturedBodies[0]['messages'][0]['content']);
	}

	public function testUnknownAlgorithmIsABadRequest(): void
	{
		$client = $this->createAuthenticatedClient();

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['name' => 'X', 'algorithm' => 'nope', 'algorithm_args' => []]));

		$this->assertResponseStatusCodeSame(400);
	}

	public function testADescriptionComesBackWithPlainPunctuation(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer("Święto „Dzień Kota” – to coś…"),
			['http_code' => 200],
		));

		$this->generate($client, 'description');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Święto "Dzień Kota" - to coś...', $data['result']);
	}

	public function testANameComesBackWithPlainPunctuation(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('Saint Patrick’s Day'),
			['http_code' => 200],
		));

		$this->generate($client, 'name');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Saint Patrick\'s Day', $data['result']);
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function taggedAnswers(): iterable
	{
		$notes = 'I have enough information. Now I\'ll write the description.';
		yield 'notes before the text' => ['description', "$notes\n\n<result>\nThis day is fun.\n</result>", 'This day is fun.'];
		yield 'notes before a Polish text' => ['description_pl', "$notes\n<result>Opis.</result>", 'Opis.'];
		yield 'a draft first' => ['description', "<result>Draft.</result>\nToo short.\n<result>Final.</result>", 'Final.'];
		yield 'no closing tag' => ['description', "$notes\n<result>This day is fun.", 'This day is fun.'];
		yield 'a name' => ['name', "I have enough information.\n\n<result>Cat Day</result>", 'Cat Day'];
	}

	#[DataProvider('taggedAnswers')]
	public function testOnlyTheTaggedTextIsReturned(string $type, string $answer, string $expected): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer($answer), ['http_code' => 200]));

		$this->generate($client, $type);

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame($expected, $data['result']);
		$this->assertStringContainsString('<result>', $this->capturedBodies[0]['system'][0]['text']);
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function unusableAnswers(): iterable
	{
		yield 'refusal' => ['description', "I'm not able to write promotional content for this.", 'end_turn', 'refused'];
		yield 'refusal line' => ['description_pl', 'REFUSED: Nazwa jest wulgarna.', 'end_turn', 'Nazwa jest wulgarna.'];
		yield 'working notes' => ['description', "Now I'll write the full description:\n\nThis day is fun.", 'end_turn', 'working notes'];
		yield 'notes inside the tags' => ['description', "<result>Here is the final description:\n\nThis day is fun.</result>", 'end_turn', 'working notes'];
		yield 'empty tags' => ['description', "<result></result>", 'end_turn', 'no text'];
		yield 'foreign letters' => ['description_pl', 'Uczy ona о trudnych relациях z rodzicami i nie tylko.', 'end_turn', 'another alphabet'];
		yield 'cut off' => ['description', 'This day is', 'max_tokens', 'cut off'];
		yield 'refused by the API' => ['description', 'This day is', 'refusal', 'refused'];
		yield 'a name with an explanation' => ['name', "Cat Day\n\nIt is the usual name.", 'end_turn', 'more than a name'];
	}

	#[DataProvider('unusableAnswers')]
	public function testAnAnswerThatIsNoTextIsReportedInsteadOfReturned(string $type, string $answer, string $stopReason, string $expected): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			json_encode(['stop_reason' => $stopReason, 'content' => [['type' => 'text', 'text' => $answer]]]),
			['http_code' => 200],
		));

		$this->request($client, ['type' => $type]);

		$this->assertResponseStatusCodeSame(502);
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertArrayNotHasKey('result', $data);
		$this->assertStringContainsString($expected, $data['error']);
	}

	public function testATranslationIsToldWhichPolishHolidayItIsAbout(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('This day.'), ['http_code' => 200]));

		$this->request($client, [
			'type' => 'description',
			'name' => 'Special Forces Day',
			'source_name' => 'Święto Wojsk Specjalnych',
			'source_description' => 'Święto polskich komandosów.',
		]);

		$this->assertResponseIsSuccessful();
		$prompt = $this->capturedBodies[0]['messages'][0]['content'];
		$this->assertStringContainsString('Święto Wojsk Specjalnych', $prompt);
		// Facts come from the list only; the description would be a second, unconfirmed source.
		$this->assertStringNotContainsString('Święto polskich komandosów.', $prompt);
	}

	public function testATranslatedNameIsToldThePolishDescriptionToo(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('Special Forces Day'), ['http_code' => 200]));

		$this->request($client, ['type' => 'name', 'source_description' => 'Święto polskich komandosów.']);

		$this->assertResponseIsSuccessful();
		$this->assertStringContainsString('Święto polskich komandosów.', $this->capturedBodies[0]['messages'][0]['content']);
	}

	public function testADescriptionNeedsFacts(): void
	{
		$client = $this->createAuthenticatedClient();

		$this->request($client, ['facts' => [['claim' => 'Bez cytatu.', 'url' => 'https://a.example.org'], 'x']]);

		$this->assertResponseStatusCodeSame(400);
		$this->assertSame([], $this->capturedBodies);
	}

	public function testACoveredTextIsReturnedAsItIs(): void
	{
		$client = $this->createAuthenticatedClient(
			new MockResponse(self::answer('<result>Opis o *Hana Matsuri*.</result>')),
			new MockResponse(self::answer('{"unsupported": []}')),
		);

		$this->generate($client, 'description_pl');

		$this->assertSame(['result' => 'Opis o Hana Matsuri.', 'unsupported' => []], json_decode($client->getResponse()->getContent(), true));
		$this->assertCount(2, $this->capturedBodies);
		$this->assertStringContainsString('Opis o Hana Matsuri.', $this->capturedBodies[1]['messages'][0]['content']);
		// The writer needs the address to tell what only one source mentions.
		$this->assertStringContainsString('"url": "https://a.example.org"', $this->capturedBodies[0]['messages'][0]['content']);
	}

	public function testUncoveredSentencesAreGivenBackOnceAndWhatStaysIsReported(): void
	{
		$first = json_encode(['unsupported' => [['sentence' => 'Założył je Jan.', 'reason' => 'brak'], ['sentence' => 'Ma hymn.', 'reason' => 'brak']]]);
		$client = $this->createAuthenticatedClient(
			new MockResponse(self::answer('<result>Opis. Założył je Jan. Ma hymn.</result>')),
			new MockResponse(self::answer($first)),
			new MockResponse(self::answer('<result>Opis. Ma hymn.</result>')),
			new MockResponse(self::answer('{"unsupported": [{"sentence": "Ma hymn.", "reason": "brak"}]}')),
		);

		$this->generate($client, 'description_pl');

		$this->assertSame(
			['result' => 'Opis. Ma hymn.', 'unsupported' => [['sentence' => 'Ma hymn.', 'reason' => 'brak']]],
			json_decode($client->getResponse()->getContent(), true)
		);
		$this->assertCount(4, $this->capturedBodies);
		$messages = $this->capturedBodies[2]['messages'];
		$this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
		$this->assertStringContainsString('Założył je Jan.', $messages[2]['content']);
	}

	public function testAFailedCorrectionKeepsTheFirstTextWithItsWeakSentences(): void
	{
		$client = $this->createAuthenticatedClient(
			new MockResponse(self::answer('<result>Opis. Ma hymn.</result>')),
			new MockResponse(self::answer('{"unsupported": [{"sentence": "Ma hymn.", "reason": "brak"}]}')),
			new MockResponse(json_encode(['error' => ['message' => 'Overloaded']]), ['http_code' => 529]),
		);

		$this->generate($client, 'description_pl');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis. Ma hymn.', $data['result']);
		$this->assertCount(1, $data['unsupported']);
	}

	public function testAFailedCheckDoesNotCostTheText(): void
	{
		$client = $this->createAuthenticatedClient(
			new MockResponse(self::answer('<result>Opis.</result>')),
			new MockResponse(json_encode(['error' => ['message' => 'Overloaded']]), ['http_code' => 529]),
		);

		$this->generate($client, 'description_pl');

		$this->assertSame(['result' => 'Opis.', 'unsupported' => null], json_decode($client->getResponse()->getContent(), true));
	}

	/** @return iterable<string, array{string, ?list<array{sentence: string, reason: string}>}> */
	public static function looseCheckAnswers(): iterable
	{
		yield 'a bare sentence' => ['["Ma hymn."]', [['sentence' => 'Ma hymn.', 'reason' => '']]];
		yield 'no reason' => ['[{"sentence": "Ma hymn."}]', [['sentence' => 'Ma hymn.', 'reason' => '']]];
		yield 'an item without a sentence' => ['[{"text": "Ma hymn."}]', null];
		yield 'one good item and one without a sentence' => ['[{"sentence": "Ma hymn.", "reason": "brak"}, 7]', null];
	}

	/** @param ?list<array{sentence: string, reason: string}> $expected */
	#[DataProvider('looseCheckAnswers')]
	public function testAnObjectionInAnotherShapeIsNeverTakenForCover(string $unsupported, ?array $expected): void
	{
		$client = $this->createAuthenticatedClient(
			new MockResponse(self::answer('<result>Opis. Ma hymn.</result>')),
			new MockResponse(self::answer('{"unsupported": ' . $unsupported . '}')),
			// The correction, when there is one, fails: the first check's list is what comes back.
			new MockResponse(json_encode(['error' => ['message' => 'Overloaded']]), ['http_code' => 529]),
		);

		$this->generate($client, 'description_pl');

		$this->assertSame($expected, json_decode($client->getResponse()->getContent(), true)['unsupported']);
	}

	public function testOnlyFactsQuotedFromAnOpenedPageAreReturned(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode(['stop_reason' => 'end_turn', 'content' => [
			['type' => 'text', 'text' => 'Let me look.'],
			// The search spells the first page without the slash it was opened with; it is still one source.
			self::searchResults('https://a.example.org', 'https://b.example.org', 'https://unopened.example.org'),
			self::page('https://a.example.org/', "The day was [founded](/x) in\n1920[3] by the \u{201C}Cat Club\u{201D}. It is marked with parades in every town."),
			self::page('https://b.example.org', 'Children bake fish-shaped cookies for their cats.'),
			['type' => 'text', 'text' => json_encode(['facts' => [
				['claim' => 'Powstało w 1920 roku.', 'quote' => 'The day was founded in 1920 by the "Cat Club".', 'url' => 'https://a.example.org'],
				['claim' => 'Dzieci pieką ciastka.', 'quote' => 'Children bake fish-shaped cookies', 'url' => 'https://a.example.org'],
				['claim' => 'Są parady.', 'quote' => 'It is marked with parades in every town.', 'url' => 'https://a.example.org'],
				['claim' => 'Rok się nie zgadza: 1921.', 'quote' => 'The day was founded in 1920 by the "Cat Club".', 'url' => 'https://a.example.org'],
				['claim' => 'Zmyślone.', 'quote' => 'The king himself declared this day.', 'url' => 'https://a.example.org'],
				['claim' => 'Za krótki cytat.', 'quote' => 'The day was', 'url' => 'https://a.example.org'],
				'not a fact',
			], 'date_note' => 'Źródła podają 15.04.'])],
		]])));

		$this->findFacts($client);

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame(['Powstało w 1920 roku.', 'Dzieci pieką ciastka.', 'Są parady.'], array_column($data['facts'], 'claim'));
		// The second quote stands on another page than the one named.
		$this->assertSame(['https://a.example.org/', 'https://b.example.org', 'https://a.example.org/'], array_column($data['facts'], 'url'));
		$this->assertSame(4, $data['rejected']);
		$this->assertSame('Źródła podają 15.04.', $data['date_note']);
		$this->assertSame([
			['url' => 'https://a.example.org/', 'title' => 'Opened page', 'recommended' => true],
			['url' => 'https://b.example.org', 'title' => 'Opened page', 'recommended' => false],
			['url' => 'https://unopened.example.org', 'title' => 'Page', 'recommended' => false],
		], $data['sources']);

		$this->assertSame(['web_search', 'web_fetch'], array_column($this->capturedBodies[0]['tools'], 'name'));
		// Through code execution, the default, the model would not read the text its quotes are checked against.
		$this->assertSame([['direct'], ['direct']], array_column($this->capturedBodies[0]['tools'], 'allowed_callers'));
	}

	public function testTheSearchStartsFromTheSavedPagesAndRecommendsThem(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode(['stop_reason' => 'end_turn', 'content' => [
			self::page('https://news.example.org', 'Cats have their own day. It is marked with parades in every town.'),
			self::page('https://un.example.org/cats', 'The Assembly proclaimed the day of cats.'),
			['type' => 'text', 'text' => json_encode(['facts' => [
				['claim' => 'Koty mają święto.', 'quote' => 'Cats have their own day.', 'url' => 'https://news.example.org'],
				['claim' => 'Są parady.', 'quote' => 'It is marked with parades', 'url' => 'https://news.example.org'],
				['claim' => 'Ogłosiło je Zgromadzenie.', 'quote' => 'The Assembly proclaimed the day', 'url' => 'https://un.example.org/cats'],
			], 'date_note' => null])],
		]])));

		$this->findFacts($client, ['source_urls' => ['https://un.example.org/cats/', 'https://un.example.org/cats/', 'javascript:alert(1)', 7]]);

		$this->assertResponseIsSuccessful();
		$sources = json_decode($client->getResponse()->getContent(), true)['sources'];
		$this->assertSame(['https://un.example.org/cats', 'https://news.example.org'], array_column($sources, 'url'));
		$this->assertSame([true, false], array_column($sources, 'recommended'));
		$this->assertStringEndsWith("Strony zapisane przy tym święcie:\n- https://un.example.org/cats/\n", $this->capturedBodies[0]['messages'][0]['content']);
	}

	public function testOnlyThreeSavedPagesThatCanBeCheckedAreSent(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('{"facts": []}')));
		$longest = str_pad('https://long.example.org/', 250, 'a');

		$this->findFacts($client, ['source_urls' => [
			$longest . 'a',
			'https://a.example.org/act.PDF?download=1',
			'https://a.example.org/act.pdf',
			$longest,
			'https://b.example.org/pdf',
			'https://c.example.org',
			'https://d.example.org',
		]]);

		$this->assertStringEndsWith(
			"Strony zapisane przy tym święcie:\n- $longest\n- https://b.example.org/pdf\n- https://c.example.org\n",
			$this->capturedBodies[0]['messages'][0]['content']
		);
	}

	public function testASavedPageWithoutAFactIsNotRecommended(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode(['stop_reason' => 'end_turn', 'content' => [
			self::page('https://saved.example.org', 'This page is about dogs.'),
			self::page('https://one.example.org', 'The Assembly proclaimed the day of cats.'),
			self::page('https://two.example.org', 'Cats have their own day. It is marked with parades in every town.'),
			['type' => 'text', 'text' => json_encode(['facts' => [
				['claim' => 'Ogłosiło je Zgromadzenie.', 'quote' => 'The Assembly proclaimed the day', 'url' => 'https://one.example.org'],
				['claim' => 'Koty mają święto.', 'quote' => 'Cats have their own day.', 'url' => 'https://two.example.org'],
				['claim' => 'Są parady.', 'quote' => 'It is marked with parades', 'url' => 'https://two.example.org'],
			], 'date_note' => null])],
		]])));

		$this->findFacts($client, ['source_urls' => ['https://saved.example.org']]);

		$sources = json_decode($client->getResponse()->getContent(), true)['sources'];
		$this->assertSame(['https://two.example.org', 'https://one.example.org'], array_column($sources, 'url'));
		$this->assertSame([true, false], array_column($sources, 'recommended'));
	}

	public function testWithoutASavedPageThePromptHasNoTraceOfOne(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('{"facts": []}')));

		$this->findFacts($client);

		$prompt = $this->capturedBodies[0]['messages'][0]['content'];
		$this->assertStringNotContainsString('{saved}', $prompt);
		$this->assertStringNotContainsString('Strony zapisane', $prompt);
	}

	public function testAPausedSearchIsResumedWithEverythingFoundSoFar(): void
	{
		$first = [self::searchResults('https://a.example.org')];
		$second = [self::page('https://a.example.org', 'Cats have their own day since long ago.')];
		$facts = '{"facts": [{"claim": "Koty mają święto.", "quote": "Cats have their own day", "url": "https://a.example.org"}], "date_note": null}';
		$client = $this->createAuthenticatedClient(
			new MockResponse(json_encode(['stop_reason' => 'pause_turn', 'content' => $first])),
			new MockResponse(json_encode(['stop_reason' => 'pause_turn', 'content' => $second])),
			new MockResponse(self::answer($facts)),
		);

		$this->findFacts($client);

		$this->assertResponseIsSuccessful();
		$this->assertCount(1, json_decode($client->getResponse()->getContent(), true)['facts']);
		$messages = $this->capturedBodies[2]['messages'];
		$this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
		$this->assertSame([...$first, ...$second], $messages[1]['content']);
	}

	/** @return iterable<string, array{string, string}> */
	public static function uselessSearches(): iterable
	{
		yield 'nothing confirmed' => [self::answer('{"facts": [{"claim": "X.", "quote": "Never seen on any page.", "url": "https://a.example.org"}]}'), 'No fact about this holiday could be confirmed'];
		yield 'not JSON' => [self::answer('I found nothing.'), 'malformed'];
		yield 'cut off' => [json_encode(['stop_reason' => 'max_tokens', 'content' => []]), 'cut off'];
	}

	#[DataProvider('uselessSearches')]
	public function testASearchWithoutFactsIsReported(string $answer, string $expected): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse($answer));

		$this->findFacts($client);

		$this->assertResponseStatusCodeSame(502);
		$this->assertStringContainsString($expected, json_decode($client->getResponse()->getContent(), true)['error']);
	}

	public function testWithoutAPolishTextThePromptHasNoTraceOfIt(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('This day.'), ['http_code' => 200]));

		$this->generate($client, 'description');

		$prompt = $this->capturedBodies[0]['messages'][0]['content'];
		$this->assertStringNotContainsString('{source}', $prompt);
		$this->assertStringNotContainsString('polish_description', $prompt);
	}

	/** @param array<string, mixed> $body */
	private function request(KernelBrowser $client, array $body): void
	{
		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode($body + ['facts' => self::FACTS, 'day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie', 'language' => 'English']));
	}

	/** @param array<string, mixed> $extra */
	private function findFacts(KernelBrowser $client, array $extra = []): void
	{
		$client->request('POST', '/admin/api/generate/facts', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode($extra + ['day' => 17, 'month' => 2, 'name' => 'Dzień Kota']));
	}

	private function generate(KernelBrowser $client, string $type): void
	{
		$this->request($client, ['type' => $type]);
		$this->assertResponseIsSuccessful();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function searchResults(string ...$urls): array
	{
		return [
			'type' => 'web_search_tool_result',
			'tool_use_id' => 'srvtoolu_1',
			'content' => array_map(fn(string $url) => ['type' => 'web_search_result', 'url' => $url, 'title' => 'Page'], $urls),
		];
	}

	/** @return array<string, mixed> */
	private static function page(string $url, string $text): array
	{
		return [
			'type' => 'web_fetch_tool_result',
			'tool_use_id' => 'srvtoolu_2',
			'content' => ['type' => 'web_fetch_result', 'url' => $url, 'content' => [
				'type' => 'document',
				'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => $text],
				'title' => 'Opened page',
			]],
		];
	}

	private static function answer(string $text): string
	{
		return json_encode(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]]);
	}

	private function createAuthenticatedClient(MockResponse ...$mockResponses): KernelBrowser
	{
		$client = static::createClient();

		$capturedBodies = &$this->capturedBodies;
		$onRequest = &$this->onRequest;
		$mock = new MockHttpClient(function (string $method, string $url, array $options) use (&$mockResponses, &$capturedBodies, &$onRequest): MockResponse {
			if ($onRequest !== null) {
				$onRequest();
			}
			$capturedBodies[] = json_decode($options['body'], true);
			return array_shift($mockResponses) ?? new MockResponse('{}');
		});

		static::getContainer()->set(HttpClientInterface::class, $mock);

		$fixtures = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get()
			->loadFixtures([AdminUserFixture::class]);
		$client->loginUser($fixtures->getReferenceRepository()
			->getReference(AdminUserFixture::ADMIN, AdminUser::class));

		return $client;
	}
}
