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
	private ?array $capturedBody = null;

	/** @var list<array<string, mixed>> */
	private array $capturedBodies = [];

	/** Runs inside the mocked Anthropic call, to look at the request while the model is asked. */
	private ?Closure $onRequest = null;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->capturedBody = null;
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
		], json_encode(['day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis świąteczny.', $data['result']);

		$this->assertSame('claude-sonnet-4-6', $this->capturedBody['model']);
		$this->assertSame(4096, $this->capturedBody['max_tokens']);
		$this->assertSame('web_search', $this->capturedBody['tools'][0]['name']);
		$this->assertStringContainsString('Boże Narodzenie', $this->capturedBody['messages'][0]['content']);
		$this->assertStringContainsString('25.12', $this->capturedBody['messages'][0]['content']);
		$this->assertStringContainsString('Ferrio', $this->capturedBody['system'][0]['text']);
		$this->assertSame(['type' => 'ephemeral'], $this->capturedBody['system'][0]['cache_control']);
	}

	public function testReturnsDescriptionInLanguage(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer('A holiday description.'),
			['http_code' => 200],
		));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 1, 'month' => 1, 'name' => 'Nowy Rok', 'type' => 'description', 'language' => 'German']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('A holiday description.', $data['result']);

		$this->assertSame(4096, $this->capturedBody['max_tokens']);
		$this->assertStringContainsString('German', $this->capturedBody['messages'][0]['content']);
		$this->assertStringContainsString('Nowy Rok', $this->capturedBody['messages'][0]['content']);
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

		$this->assertSame(2048, $this->capturedBody['max_tokens']);
		$this->assertSame('web_search', $this->capturedBody['tools'][0]['name']);
		$this->assertStringContainsString('English', $this->capturedBody['messages'][0]['content']);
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
		], json_encode(['day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie']));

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
		], json_encode(['day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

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
			$this->generate($client, 'description_pl');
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
		], json_encode(['day' => 1, 'month' => 5, 'name' => 'Święto Pracy', 'type' => 'unknown_type']));

		$this->assertResponseIsSuccessful();

		$this->assertStringContainsString('Ferrio', $this->capturedBody['system'][0]['text']);
		$this->assertStringContainsString('polsku', $this->capturedBody['system'][0]['text']);
	}

	public function testRequiresAuthentication(): void
	{
		$client = static::createClient();

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

		// With form_login there is no Basic Auth challenge: the entry point redirects to the login form at `/`.
		$this->assertResponseRedirects('http://localhost/');
	}

	public function testReturnsOnlyTheTextAfterTheLastSearch(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode([
			'stop_reason' => 'end_turn',
			'content' => [
				['type' => 'text', 'text' => 'Let me look this holiday up.'],
				['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Dzień Kota']],
				['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
				['type' => 'text', 'text' => 'To święto '],
				['type' => 'text', 'text' => 'obchodzą miłośnicy kotów.', 'citations' => [['type' => 'web_search_result_location']]],
			],
		]), ['http_code' => 200]));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 17, 'month' => 2, 'name' => 'Dzień Kota']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('To święto obchodzą miłośnicy kotów.', $data['result']);
	}

	public function testResumesAPausedTurn(): void
	{
		$paused = [
			['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Nowy Rok']],
			self::searchResults('https://a.example.org'),
		];
		$client = $this->createAuthenticatedClient(
			new MockResponse(json_encode(['stop_reason' => 'pause_turn', 'content' => $paused]), ['http_code' => 200]),
			new MockResponse(self::answer("Opis.\nSOURCE: https://a.example.org"), ['http_code' => 200]),
		);

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

		$this->assertResponseIsSuccessful();
		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis.', $data['result']);
		// The search ran before the pause, and the resumed turn does not repeat it.
		$this->assertSame([['url' => 'https://a.example.org', 'title' => 'Page', 'recommended' => true]], $data['sources']);
		$this->assertCount(2, $this->capturedBodies);
		$messages = $this->capturedBodies[1]['messages'];
		$this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
		$this->assertSame($paused, $messages[1]['content']);
	}

	public function testReturns502WhenNoTextCameBack(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode([
			'stop_reason' => 'max_tokens',
			'content' => [
				['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Nowy Rok']],
			],
		]), ['http_code' => 200]));

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['day' => 1, 'month' => 1, 'name' => 'Nowy Rok']));

		$this->assertResponseStatusCodeSame(502);
	}

	/**
	 * The search tool filters its results through code execution and the answer carries no
	 * citations, so the sources come from the result blocks and the model's own SOURCE line.
	 */
	public function testOffersTheNamedSourceFirstThenOtherResults(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode([
			'stop_reason' => 'end_turn',
			'content' => [
				self::searchResults('https://a.example.org', 'https://b.example.org', 'https://c.example.org'),
				['type' => 'code_execution_tool_result', 'content' => []],
				self::searchResults('https://b.example.org', 'https://d.example.org', 'https://e.example.org'),
				['type' => 'text', 'text' => "Raz dwa trzy.\nSOURCE: https://c.example.org/"],
			],
		]), ['http_code' => 200]));

		$this->generate($client, 'description_pl');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Raz dwa trzy.', $data['result']);
		$this->assertSame([
			// Named with a trailing slash the search result does not have.
			['url' => 'https://c.example.org', 'title' => 'Page', 'recommended' => true],
			['url' => 'https://a.example.org', 'title' => 'Page', 'recommended' => false],
			['url' => 'https://b.example.org', 'title' => 'Page', 'recommended' => false],
			['url' => 'https://d.example.org', 'title' => 'Page', 'recommended' => false],
		], $data['sources']);
	}

	public function testANamedSourceTheSearchNeverReturnedIsNotRecommended(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode([
			'stop_reason' => 'end_turn',
			'content' => [
				self::searchResults('https://a.example.org'),
				['type' => 'web_search_tool_result', 'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'max_uses_exceeded']],
				['type' => 'text', 'text' => "Opis.\nSOURCE: https://made-up.example.org"],
			],
		]), ['http_code' => 200]));

		$this->generate($client, 'description');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis.', $data['result']);
		$this->assertSame([['url' => 'https://a.example.org', 'title' => 'Page', 'recommended' => false]], $data['sources']);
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
			'name' => 'Święto Dziękczynienia',
			'algorithm' => 'nth_day_of_week_in_month',
			'algorithm_args' => ['nth' => 4, 'dayOfWeek' => 4, 'month' => 11],
		]));

		$this->assertResponseIsSuccessful();
		$prompt = $this->capturedBody['messages'][0]['content'];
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
			'name' => 'Jakieś święto',
			'type' => 'description',
			'algorithm' => 'hardcoded_dates',
			'algorithm_args' => ['1999' => '1.1'],
		]));

		$this->assertResponseIsSuccessful();
		$this->assertMatchesRegularExpression('/by the rule: Hardcoded dates \{"1999":"1\.1"\} \(it gives no date in \d{4}\)/', $this->capturedBody['messages'][0]['content']);
	}

	public function testUnknownAlgorithmIsABadRequest(): void
	{
		$client = $this->createAuthenticatedClient();

		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode(['name' => 'X', 'algorithm' => 'nope', 'algorithm_args' => []]));

		$this->assertResponseStatusCodeSame(400);
	}

	public function testADateDisagreementComesBackAsANoteAndIsCutOffTheText(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer("Opis.\nDATE: Źródła podają 15.04, datę ustanowiła fundacja X.\nSOURCE: none"),
			['http_code' => 200],
		));

		$this->generate($client, 'description_pl');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis.', $data['result']);
		$this->assertSame('Źródła podają 15.04, datę ustanowiła fundacja X.', $data['date_note']);
	}

	public function testAnAgreeingDateGivesNoNote(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer("Opis.\nSOURCE: none\nDATE: OK"), ['http_code' => 200]));

		$this->generate($client, 'description_pl');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis.', $data['result']);
		$this->assertNull($data['date_note']);
	}

	public function testSourceNoneIsCutOffTheText(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer("Opis.\n\nSOURCE: none"), ['http_code' => 200]));

		$this->generate($client, 'description_pl');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Opis.', $data['result']);
		$this->assertSame([], $data['sources']);
	}

	/**
	 * The link belongs to the description, so the pages behind a translated name are not offered.
	 */
	public function testNameGenerationOffersNoSources(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(json_encode([
			'stop_reason' => 'end_turn',
			'content' => [
				self::searchResults('https://a.example.org'),
				['type' => 'text', 'text' => 'Christmas'],
			],
		]), ['http_code' => 200]));

		$this->generate($client, 'name');

		$data = json_decode($client->getResponse()->getContent(), true);
		$this->assertSame('Christmas', $data['result']);
		$this->assertSame([], $data['sources']);
	}

	public function testADescriptionComesBackWithPlainPunctuation(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(
			self::answer("Święto „Dzień Kota” – to coś…\nSOURCE: none"),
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
		yield 'notes before the text' => ['description', "$notes\n\n<result>\nThis day is fun.\n</result>\nSOURCE: none", 'This day is fun.'];
		yield 'notes before a Polish text' => ['description_pl', "$notes\n<result>Opis.</result>\nDATE: ok\nSOURCE: none", 'Opis.'];
		yield 'control lines inside the tags' => ['description_pl', "<result>Opis.\nDATE: ok\nSOURCE: none</result>", 'Opis.'];
		yield 'a draft first' => ['description', "<result>Draft.</result>\nToo short.\n<result>Final.</result>\nSOURCE: none", 'Final.'];
		yield 'no closing tag' => ['description', "$notes\n<result>This day is fun.\nSOURCE: none", 'This day is fun.'];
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
		$this->assertStringContainsString('<result>', $this->capturedBody['system'][0]['text']);
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function unusableAnswers(): iterable
	{
		yield 'refusal' => ['description', "I'm not able to write promotional content for this.", 'end_turn', 'refused'];
		yield 'refusal line' => ['description_pl', 'REFUSED: Nazwa jest wulgarna.', 'end_turn', 'Nazwa jest wulgarna.'];
		yield 'working notes' => ['description', "Now I'll write the full description:\n\nThis day is fun.\nSOURCE: none", 'end_turn', 'working notes'];
		yield 'notes inside the tags' => ['description', "<result>Here is the final description:\n\nThis day is fun.</result>\nSOURCE: none", 'end_turn', 'working notes'];
		yield 'empty tags' => ['description', "<result></result>\nSOURCE: none", 'end_turn', 'no text'];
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
		$prompt = $this->capturedBody['messages'][0]['content'];
		$this->assertStringContainsString('Święto Wojsk Specjalnych', $prompt);
		$this->assertStringContainsString('Święto polskich komandosów.', $prompt);
	}

	public function testWithoutAPolishTextThePromptHasNoTraceOfIt(): void
	{
		$client = $this->createAuthenticatedClient(new MockResponse(self::answer('This day.'), ['http_code' => 200]));

		$this->generate($client, 'description');

		$prompt = $this->capturedBody['messages'][0]['content'];
		$this->assertStringNotContainsString('{source}', $prompt);
		$this->assertStringNotContainsString('polish_description', $prompt);
	}

	/** @param array<string, mixed> $body */
	private function request(KernelBrowser $client, array $body): void
	{
		$client->request('POST', '/admin/api/generate', [], [], [
			'CONTENT_TYPE' => 'application/json',
		], json_encode($body + ['day' => 25, 'month' => 12, 'name' => 'Boże Narodzenie', 'language' => 'English']));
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

	private static function answer(string $text): string
	{
		return json_encode(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]]);
	}

	private function createAuthenticatedClient(MockResponse ...$mockResponses): KernelBrowser
	{
		$client = static::createClient();

		$capturedBody = &$this->capturedBody;
		$capturedBodies = &$this->capturedBodies;
		$onRequest = &$this->onRequest;
		$mock = new MockHttpClient(function (string $method, string $url, array $options) use (&$mockResponses, &$capturedBody, &$capturedBodies, &$onRequest): MockResponse {
			if ($onRequest !== null) {
				$onRequest();
			}
			$capturedBody = json_decode($options['body'], true);
			$capturedBodies[] = $capturedBody;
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
