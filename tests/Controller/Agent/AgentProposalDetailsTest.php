<?php

namespace App\Tests\Controller\Agent;

use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Country;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\ImportCandidateStatus;
use App\Security\AgentToken;
use App\Service\Import\HolidayImportService;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What an agent may add to a proposal - country, tags, note, English name - and the country conflicts.
 *
 * Stored: fixed 01.03 "Dzień Pierwszy Marca" with country GB, fixed 14.03 "Dzień Liczby Pi" without one.
 * Countries known: GB, PL. Tag known: "animals".
 */
class AgentProposalDetailsTest extends WebTestCase
{
	private const string SOURCE = 'https://example.com/swieta';
	private const string STORED_GB = 'Dzień Pierwszy Marca';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;
	private string $token;
	private string $otherToken;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->databaseTool = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get();
		$this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$tag = new Category('animals');
		$language = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$this->entityManager->persist($tag);
		$this->entityManager->persist(new CategoryTranslation($tag, $language, 'Zwierzęta'));
		$this->entityManager->flush();
		// The tag's translations collection was loaded empty; reload it from the database.
		$this->entityManager->clear();
		$this->token = $this->createAgent('dot');
		$this->otherToken = $this->createAgent('scout');
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testVocabularyListsCountriesTagsAndTheStyleWithoutTheGeneratorContract(): void
	{
		$this->client->request('GET', '/agent/vocabulary', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

		self::assertResponseIsSuccessful();
		$body = (array)json_decode((string)$this->client->getResponse()->getContent(), true);
		self::assertContains(['code' => 'PL', 'name' => 'Poland'], $body['countries']);
		self::assertSame([['slug' => 'animals', 'name' => 'Zwierzęta']], $body['tags']);
		self::assertContains('pl', array_column($body['languages'], 'code'));
		self::assertContains(['value' => 'easter_offset', 'label' => 'Easter offset', 'example_args' => ['offset' => 60]], $body['algorithms']);
		self::assertStringContainsString('"earth_hour","label":"Earth Hour","example_args":{}', (string)$this->client->getResponse()->getContent());
		self::assertStringContainsString('150-250', $body['description_style']['pl']);
		self::assertStringNotContainsString('SOURCE', $body['description_style']['pl']);
		self::assertStringNotContainsString('SOURCE', $body['description_style']['en']);
	}

	public function testDetailsAreStoredAndListed(): void
	{
		$body = $this->submit($this->kota([
			'country' => 'pl',
			'tags' => ['animals'],
			'note' => 'Brakuje tagu "koty".',
			'name_en' => 'Cat Day',
		]));

		self::assertResponseStatusCodeSame(201);
		self::assertIsInt($body['id']);
		$proposal = $this->list()['proposals'][0];
		self::assertSame('PL', $proposal['country']);
		self::assertSame(['animals'], $proposal['tags']);
		self::assertSame('Brakuje tagu "koty".', $proposal['note']);
		self::assertSame('Cat Day', $proposal['name_en']);
	}

	public function testUnknownCountryOrTagIsRefused(): void
	{
		$this->submit($this->kota(['country' => 'US']));
		self::assertResponseStatusCodeSame(422);
		$body = $this->submit($this->kota(['tags' => ['koty']]));
		self::assertResponseStatusCodeSame(422);
		self::assertStringContainsString('note', $body['error']);
		self::assertSame([], $this->tiles());
	}

	public function testDescriptionsAreRefused(): void
	{
		$body = $this->submit($this->kota(['description_pl' => 'Opis.']));
		self::assertResponseStatusCodeSame(422);
		self::assertStringContainsString('no longer accepted', $body['error']);

		$this->submit($this->kota(['name_en' => 'Cat Day', 'description_en' => 'Text.']));
		self::assertResponseStatusCodeSame(422);
		self::assertSame([], $this->tiles());
	}

	public function testEnglishNameComesOnItsOwnWithPlainPunctuation(): void
	{
		$this->submit($this->kota(['name_en' => 'Cat’s Day']));

		self::assertResponseStatusCodeSame(201);
		$submission = $this->entityManager->getRepository(HolidayImportSubmission::class)->findOneBy([]);
		self::assertSame('Cat\'s Day', $submission->nameEn);

		$this->submit($this->kota(['name_en' => "Cat\nDay"]), $this->otherToken);
		self::assertResponseStatusCodeSame(422);
	}

	public function testConflictAnswerNeedsAReason(): void
	{
		$this->submit($this->kota(['conflict_resolution' => 'distinct']));

		self::assertResponseStatusCodeSame(422);
	}

	public function testAnAnswerToNoConflictIsNotKept(): void
	{
		$body = $this->submit($this->kota(['conflict_resolution' => 'distinct', 'conflict_reason' => 'Na zapas.']));

		self::assertSame('created', $body['verdict']);
		$submission = $this->entityManager->getRepository(HolidayImportSubmission::class)->find($body['id']);
		self::assertNull($submission->conflictResolution);
		self::assertNull($submission->conflictReason);
	}

	public function testOtherCountryThanTheStoredHolidayIsAConflict(): void
	{
		$body = $this->submit($this->firstOfMarch('PL'));

		self::assertResponseStatusCodeSame(200);
		self::assertSame('conflict', $body['verdict']);
		self::assertSame('holiday', $body['conflict']['with']);
		self::assertSame(self::STORED_GB, $body['conflict']['name']);
		self::assertSame([['code' => 'GB', 'name' => 'Great Britain']], $body['conflict']['countries']);
		self::assertSame([], $this->tiles());
		self::assertSame(30, $body['quota']['submissions_left'], 'A question costs the admin nothing');
		self::assertSame('conflict', $this->list()['proposals'][0]['status']);
	}

	public function testSameCountryOrNoCountryIsNoConflict(): void
	{
		self::assertSame('exists', $this->submit($this->firstOfMarch('GB'))['verdict']);
		self::assertSame('exists', $this->submit($this->firstOfMarch(null))['verdict']);
	}

	public function testDistinctAnswerOpensATileThatDoesNotResolveAgainstTheStoredHoliday(): void
	{
		$body = $this->submit($this->firstOfMarch('PL', 'distinct'));

		self::assertResponseStatusCodeSame(201);
		$tiles = $this->tiles();
		self::assertCount(1, $tiles);
		self::assertTrue($tiles[0]->isDistinctFrom('fixed:1'));
		$import = static::getContainer()->get(HolidayImportService::class);
		self::assertCount(1, $import->tiles(), 'Still waiting, not resolved against the British holiday');

		// The next agent with the same country is not asked again.
		$again = $this->submit($this->firstOfMarch('PL'), $this->otherToken);
		self::assertSame('joined', $again['verdict']);
		self::assertSame($tiles[0]->id, $this->entityManager->getRepository(HolidayImportSubmission::class)->find($again['id'])->candidateId);
		self::assertIsInt($body['id']);
	}

	public function testATileOfAnotherCountryIsNotMatchedToAStoredHolidayOfThatName(): void
	{
		// A second British "Dzień Pierwszy Marca" on another date, as one name is stored for many countries.
		$this->storeSecondBritishFirstOfMarch();

		$this->submit($this->firstOfMarch('PL', 'distinct'));

		$tiles = static::getContainer()->get(HolidayImportService::class)->tiles();
		self::assertCount(1, $tiles);
		self::assertSame(ImportCandidateStatus::MISSING, $tiles[0]->status, 'Not a date conflict with the other British one');
		self::assertSame(['fixed:2'], array_map(fn($holiday) => $holiday->key(), $tiles[0]->elsewhere));
	}

	public function testOwnCountryHolidayOfTheNameIsTheOneCompared(): void
	{
		$this->storeSecondBritishFirstOfMarch();
		$this->entityManager->getConnection()->executeStatement("UPDATE fixed_holiday_metadata SET country_code = 'PL' WHERE id = 2");

		$body = $this->submit($this->firstOfMarch('PL'));

		self::assertSame('created', $body['verdict'], 'The Polish one exists on 14 March, so no question about the British one');
		$tiles = static::getContainer()->get(HolidayImportService::class)->tiles();
		self::assertSame(ImportCandidateStatus::DATE_MISMATCH, $tiles[0]->status);
		self::assertSame('fixed:2', $tiles[0]->match?->key());
	}

	public function testSameAnswerLinksTheTileToTheStoredHolidayOfAnotherCountry(): void
	{
		$body = $this->submit(['day' => 2] + $this->firstOfMarch('PL', 'same'));

		self::assertSame('created', $body['verdict']);
		$tiles = static::getContainer()->get(HolidayImportService::class)->tiles();
		self::assertSame(ImportCandidateStatus::DATE_MISMATCH, $tiles[0]->status, 'The agent said it is the British holiday on another date');
		self::assertSame('fixed:1', $tiles[0]->match?->key());
	}

	public function testANameStoredForSeveralCountriesIsNoConflictForAThirdOne(): void
	{
		// "Dzień Pierwszy Marca" stored for Great Britain and Poland: a shared name, like "Dzień Niepodległości".
		$this->storeSecondBritishFirstOfMarch();
		$this->entityManager->getConnection()->executeStatement("UPDATE fixed_holiday_metadata SET country_code = 'PL' WHERE id = 2");
		$this->entityManager->persist(new Country('DE', 'Germany'));
		$this->entityManager->flush();

		$body = $this->submit($this->firstOfMarch('DE'));

		self::assertResponseStatusCodeSame(201);
		self::assertSame('created', $body['verdict'], 'No question about whichever of the two the matcher ranked first');
		$tiles = static::getContainer()->get(HolidayImportService::class)->tiles();
		self::assertSame(ImportCandidateStatus::MISSING, $tiles[0]->status);
		self::assertSame(['fixed:1', 'fixed:2'], array_map(fn($holiday) => $holiday->key(), $tiles[0]->elsewhere) |> self::sorted(...));
		self::assertNull($tiles[0]->candidate->distinctFrom, 'Nothing was answered, so nothing is recorded');
	}

	public function testANameStoredForOneCountryAndAnInternationalOneStillAsks(): void
	{
		$this->storeSecondBritishFirstOfMarch();
		$this->entityManager->getConnection()->executeStatement("UPDATE fixed_holiday_metadata SET country_code = NULL WHERE id = 2");

		// The international one could be the agent's holiday, so it is not treated as a new one.
		self::assertContains($this->submit($this->firstOfMarch('PL'))['verdict'], ['exists', 'conflict']);
		self::assertSame([], $this->tiles());
	}

	public function testPastThreeOnlyTheAnsweredSameNameHolidaysStayOutAndEachHasItsFullCountryName(): void
	{
		// The Polish tile was declared different from the British holiday while that was the only one...
		$this->submit($this->firstOfMarch('PL', 'distinct'));
		// ...and the name was stored for three more countries since.
		$this->storeFirstOfMarchFor(['DE' => 'Germany', 'FR' => 'France', 'IT' => 'Italy']);
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));

		$crawler = $this->client->request('GET', '/admin/import');

		$tile = $crawler->filter('[data-import-tile]')->reduce(fn($node) => $node->attr('data-name') === self::STORED_GB);
		$section = $tile->filter('.inbox-section')->first();
		$visible = $section->filter('.inbox-elsewhere')->reduce(fn($node) => $node->closest('details') === null);
		self::assertCount(1, $visible->filter('li'), 'Only the holiday an agent answered about stays out');
		self::assertStringContainsString('GB · Great Britain', $visible->text());
		self::assertStringContainsString('a different holiday', $visible->text());
		$folded = $section->filter('details.inbox-elsewhere-more');
		self::assertCount(1, $folded);
		self::assertNull($folded->attr('open'), 'Folded by default');
		self::assertStringContainsString('3 more of this name in other countries', $folded->filter('summary')->text());
		self::assertCount(3, $folded->filter('li'));
		foreach (['DE · Germany', 'FR · France', 'IT · Italy'] as $country) {
			self::assertStringContainsString($country, $folded->text());
		}
		self::assertCount(4, $section->filter('[data-import-action="link"]'), 'Every one can still be linked');
	}

	public function testUpToThreeSameNameHolidaysAreListedOpen(): void
	{
		$this->storeFirstOfMarchFor(['DE' => 'Germany']);
		$this->submit($this->firstOfMarch('PL'));
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));

		$crawler = $this->client->request('GET', '/admin/import');

		$tile = $crawler->filter('[data-import-tile]')->reduce(fn($node) => $node->attr('data-name') === self::STORED_GB);
		self::assertCount(0, $tile->filter('details.inbox-elsewhere-more'));
		self::assertCount(2, $tile->filter('.inbox-elsewhere li'));
		self::assertStringContainsString('DE · Germany', $tile->filter('.inbox-elsewhere')->text());
	}

	/**
	 * Stores "Dzień Pierwszy Marca" once more for each country, on a day of its own.
	 *
	 * @param array<string, string> $countries code => name
	 */
	private function storeFirstOfMarchFor(array $countries): void
	{
		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$day = 2;
		foreach ($countries as $code => $name) {
			$country = new Country($code, $name);
			$metadata = new FixedHolidayMetadata(3, $day++, true, $country, [], false);
			$this->entityManager->persist($country);
			$this->entityManager->persist($metadata);
			$this->entityManager->persist(new FixedHoliday($polish, $metadata, self::STORED_GB, null, null));
		}
		$this->entityManager->flush();
	}

	/**
	 * @param list<string> $keys
	 * @return list<string>
	 */
	private static function sorted(array $keys): array
	{
		sort($keys);
		return $keys;
	}

	private function storeSecondBritishFirstOfMarch(): void
	{
		$connection = $this->entityManager->getConnection();
		$connection->executeStatement(
			"UPDATE fixed_holiday SET name = ? WHERE language_code = 'pl' AND name = ?",
			[self::STORED_GB, PolishHolidayFixture::FIXED_0314_NAME]
		);
		$connection->executeStatement("UPDATE fixed_holiday_metadata SET country_code = 'GB' WHERE id = 2");
	}

	public function testSameAnswerIsTheStoredHoliday(): void
	{
		self::assertSame('exists', $this->submit($this->firstOfMarch('PL', 'same'))['verdict']);
		self::assertSame([], $this->tiles());
	}

	public function testOtherCountryThanAPendingTileIsAConflict(): void
	{
		$this->submit($this->kota(['country' => 'PL']));

		$body = $this->submit($this->kota(['country' => 'GB']), $this->otherToken);

		self::assertSame('conflict', $body['verdict']);
		self::assertSame(['with' => 'proposal', 'name' => 'Dzień Kota', 'countries' => [['code' => 'PL', 'name' => 'Poland']]], $body['conflict']);
	}

	public function testDistinctAnswerSplitsTheNameIntoTilesPerCountry(): void
	{
		$this->submit($this->kota(['country' => 'PL']));
		self::assertSame('created', $this->submit($this->kota(['country' => 'GB', 'conflict_resolution' => 'distinct', 'conflict_reason' => 'Inne święto.']), $this->otherToken)['verdict']);
		self::assertCount(2, $this->tiles());

		// Later proposals go to the tile of their country, without a question.
		$gb = $this->submit($this->kota(['country' => 'GB']));
		self::assertSame('joined', $gb['verdict']);
		$tile = $this->entityManager->getRepository(HolidayImportSubmission::class)->find($gb['id'])->candidateId;
		self::assertSame($this->tiles()[1]->id, $tile);

		// Without a country, the original.
		$none = $this->submit($this->kota([]), $this->otherToken);
		self::assertSame($this->tiles()[0]->id, $this->entityManager->getRepository(HolidayImportSubmission::class)->find($none['id'])->candidateId);
	}

	public function testInboxShowsWhatAgentsSaidAndAddPrefillsIt(): void
	{
		$this->submit($this->kota([
			'country' => 'PL',
			'tags' => ['animals'],
			'note' => 'Brakuje tagu "koty".',
			'name_en' => 'Cat Day',
		]));
		$this->submit($this->firstOfMarch('PL', 'distinct'));
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));

		$crawler = $this->client->request('GET', '/admin/import');

		self::assertResponseIsSuccessful();
		$kota = $crawler->filter('[data-import-tile]')->reduce(fn($node) => $node->attr('data-name') === 'Dzień Kota');
		self::assertSame('PL · Poland', $kota->filter('.inbox-chip-country')->text());
		self::assertStringContainsString('Zwierzęta', $kota->filter('.inbox-chip-tag')->text());
		self::assertStringContainsString('Brakuje tagu', $kota->filter('.inbox-note')->text());
		self::assertSame('en · Cat Day', $kota->filter('.inbox-name-en')->text());
		$march = $crawler->filter('[data-import-tile]')->reduce(fn($node) => $node->attr('data-name') === self::STORED_GB);
		$listed = $march->filter('.inbox-elsewhere li');
		self::assertCount(1, $listed, 'The British holiday is listed once, with the answer about it');
		self::assertStringContainsString('a different holiday', $listed->filter('.inbox-verdict')->text());
		self::assertStringContainsString('innego kraju', $listed->filter('.inbox-verdict .inbox-conflict-reason')->text());
		self::assertSame('fixed', $listed->filter('[data-import-action="link"]')->attr('data-kind'));
		self::assertCount(0, $march->filter('.inbox-distinct'), 'Not repeated as a declared-different list');
		self::assertStringContainsString('country_conflict', (string)$crawler->filter('[data-import-row]')->last()->attr('data-status'));

		$form = $this->client->request('GET', $kota->filter('[data-import-add]')->attr('href'));
		self::assertResponseIsSuccessful();
		self::assertSame('PL', $form->filter('#meta-country option[selected]')->attr('value'));
		$tagId = $this->entityManager->getRepository(Category::class)->findOneBy(['slug' => 'animals'])->id;
		self::assertSame([$tagId], json_decode((string)$form->filter('[data-selected]')->attr('data-selected'), true));
		self::assertSame('', $form->filter('#source-description')->text());
		$translations = json_decode($form->filter('#translations-data')->text(), true);
		self::assertSame('Cat Day', $translations['en']['name'] ?? null);
		self::assertFalse($translations['en']['ai_generated'] ?? null);
		self::assertSame(self::SOURCE, $form->filter('#source-url')->attr('value'));
		self::assertStringContainsString('dot', $form->filter('#source-url-unverified')->text());
	}

	public function testThisIsItOverrulesAnAgentsDistinctAnswer(): void
	{
		$this->submit(['day' => 2] + $this->firstOfMarch('PL', 'distinct'));
		$tile = $this->tiles()[0];
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));
		$token = $this->client->request('GET', '/admin/import')->filter('[data-import-page]')->attr('data-csrf-token');

		$this->client->request('POST', sprintf('/admin/api/import/%d/link', $tile->id), server: ['CONTENT_TYPE' => 'application/json'],
			content: (string)json_encode(['kind' => 'fixed', 'metadata_id' => 1, '_token' => $token]));

		self::assertResponseIsSuccessful();
		$html = (string)json_decode((string)$this->client->getResponse()->getContent(), true)['html'];
		self::assertStringContainsString('Date conflict', $html, 'The British holiday is on 1 March, the tile on 2 March');
		self::assertNull($this->tiles()[0]->distinctFrom);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function kota(array $extra): array
	{
		return ['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE] + $extra;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function firstOfMarch(?string $country, ?string $resolution = null): array
	{
		$payload = ['name' => self::STORED_GB, 'day' => 1, 'month' => 3, 'source_url' => self::SOURCE, 'country' => $country];
		if ($resolution !== null) {
			$payload['conflict_resolution'] = $resolution;
			$payload['conflict_reason'] = 'Źródło opisuje święto innego kraju.';
		}
		return $payload;
	}

	private function createAgent(string $name): string
	{
		$token = AgentToken::generate();
		$this->entityManager->persist(new AgentAccount($name, AgentToken::hash($token), new DateTimeImmutable()));
		$this->entityManager->flush();
		return $token;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function submit(array $payload, ?string $token = null): array
	{
		$this->client->request(
			'POST',
			'/agent/proposals',
			server: ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token), 'CONTENT_TYPE' => 'application/json'],
			content: (string)json_encode($payload)
		);
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function list(): array
	{
		$this->client->request('GET', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);
		self::assertResponseIsSuccessful();
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @return list<HolidayImportCandidate> oldest first
	 */
	private function tiles(): array
	{
		$this->entityManager->clear();
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findBy([], ['id' => 'ASC']);
	}
}
