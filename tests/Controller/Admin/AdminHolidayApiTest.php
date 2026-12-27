<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\Category;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Enum\Algorithm;
use App\Service\Import\HolidayImportService;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use App\Tests\Trait\ImportTileTrait;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Creating and saving a holiday from the admin form (AdminApiController): what is stored and what is refused.
 * The source URLs are AdminApiControllerTest's.
 */
class AdminHolidayApiTest extends WebTestCase
{
	use ImportTileTrait;

	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;
	private AbstractDatabaseTool $databaseTool;
	private int $fixedId;
	private int $floatingId;
	private int $tagId;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = static::createClient();
		$this->databaseTool = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get();
		$fixtures = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$references = $fixtures->getReferenceRepository();
		$this->fixedId = $references->getReference(FixedHolidayMetadataFixture::METADATA_0301, FixedHolidayMetadata::class)->id;
		$this->floatingId = $references->getReference('floating-holiday-metadata', FloatingHolidayMetadata::class)->id;
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$tag = new Category('science');
		$this->entityManager->persist($tag);
		$this->entityManager->flush();
		$this->tagId = $tag->id;

		$this->client->loginUser($references->getReference(AdminUserFixture::ADMIN, AdminUser::class));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testCreateFixedStoresTheMetadataTheNamesAndTheTags(): void
	{
		$body = $this->send('/admin/api/holiday/fixed', [
			'source' => ['name' => ' Dzień Kota ', 'description' => 'Opis', 'url' => '', 'ai_generated' => true],
			'translations' => [
				'en' => ['name' => 'Cat Day', 'description' => '', 'url' => ' https://example.org/cat '],
			],
			'metadata' => ['day' => 17, 'month' => 2, 'country' => 'pl', 'mature' => true, 'tags' => [$this->tagId, 0, 'x']],
		]);

		$this->assertResponseIsSuccessful();
		self::assertTrue($body['success']);
		self::assertSame('/admin/holiday/fixed/' . $body['id'], $body['redirect']);
		$metadata = $this->fresh(FixedHolidayMetadata::class, $body['id']);
		self::assertSame([17, 2, 'PL', true], [$metadata->day, $metadata->month, $metadata->country?->isoCode, $metadata->matureContent]);
		self::assertSame([$this->tagId], array_map(fn(Category $c) => $c->id, $metadata->categories->toArray()));
		$polish = $this->row(FixedHoliday::class, $body['id'], 'pl');
		self::assertSame('Dzień Kota', $polish->name);
		self::assertTrue($polish->aiGenerated);
		$english = $this->row(FixedHoliday::class, $body['id'], 'en');
		self::assertSame(['Cat Day', '', 'https://example.org/cat', false], [$english->name, $english->description, $english->url, $english->aiGenerated]);
	}

	public function testCreateSkipsAnEmptyTranslation(): void
	{
		$body = $this->send('/admin/api/holiday/fixed', [
			'source' => ['name' => 'Dzień Kota'],
			'translations' => ['en' => ['name' => ' ', 'description' => '']],
			'metadata' => ['day' => 17, 'month' => 2],
		]);

		$this->assertResponseIsSuccessful();
		self::assertNull($this->row(FixedHoliday::class, $body['id'], 'en'));
	}

	public function testCreateFloatingStoresTheAlgorithmAndItsArgs(): void
	{
		$body = $this->send('/admin/api/holiday/floating', [
			'source' => ['name' => 'Święto Testowe'],
			'metadata' => ['algorithm' => Algorithm::EASTER_OFFSET->value, 'algorithm_args' => ' {"offset": 60} '],
		]);

		$this->assertResponseIsSuccessful();
		$metadata = $this->fresh(FloatingHolidayMetadata::class, $body['id']);
		self::assertSame(Algorithm::EASTER_OFFSET, $metadata->algorithm);
		self::assertSame(['offset' => 60], $metadata->algorithmArgs);
		self::assertSame('Święto Testowe', $this->row(FloatingHoliday::class, $body['id'], 'pl')->name);
	}

	/**
	 * @return iterable<string, array{string, array<string, mixed>, string}>
	 */
	public static function refusedPayloads(): iterable
	{
		$fixed = ['day' => 1, 'month' => 5];
		yield 'no source' => ['fixed', ['metadata' => $fixed], 'Missing source payload.'];
		yield 'empty name' => ['fixed', ['source' => ['name' => '  '], 'metadata' => $fixed], 'Source name (Polish) cannot be empty.'];
		yield 'month' => ['fixed', ['source' => ['name' => 'X'], 'metadata' => ['day' => 1, 'month' => 13]], 'Month must be between 1 and 12.'];
		yield 'day' => ['fixed', ['source' => ['name' => 'X'], 'metadata' => ['day' => 'x', 'month' => 1]], 'Day must be between 1 and 31.'];
		yield 'algorithm' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'nope']], 'Invalid algorithm.'];
		yield 'args not a string' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'easter_offset', 'algorithm_args' => ['offset' => 1]]], 'Algorithm args must be sent as a raw JSON string.'];
		yield 'args a list' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'easter_offset', 'algorithm_args' => '[1]']], 'Algorithm args must be a JSON object.'];
		yield 'no args' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'easter_offset', 'algorithm_args' => null]], 'Algorithm args are required for this algorithm.'];
		yield 'blank args' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'easter_offset', 'algorithm_args' => '  ']], 'Algorithm args are required for this algorithm.'];
		yield 'empty args' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'easter_offset', 'algorithm_args' => '{}']], 'Algorithm args: "offset" is missing.'];
		yield 'args out of range' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'nth_day_of_week_in_month', 'algorithm_args' => '{"nth": 1, "dayOfWeek": 9, "month": 5}']], 'Algorithm args: "dayOfWeek" must be a whole number from 1 to 7.'];
		yield 'only past dates' => ['floating', ['source' => ['name' => 'X'], 'metadata' => ['algorithm' => 'hardcoded_dates', 'algorithm_args' => '{"1999": "1.1"}']], 'Algorithm args: no date this year or next.'];
		yield 'unknown language' => ['fixed', ['source' => ['name' => 'X'], 'translations' => ['xx' => ['name' => 'Y']], 'metadata' => $fixed], 'Unknown language "xx".'];
		yield 'source language as a translation' => ['fixed', ['source' => ['name' => 'X'], 'translations' => ['pl' => ['name' => 'Y']], 'metadata' => $fixed], 'Invalid language code "pl".'];
		yield 'translation not an object' => ['fixed', ['source' => ['name' => 'X'], 'translations' => ['en' => 'Y'], 'metadata' => $fixed], 'Invalid payload for language "en".'];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	#[DataProvider('refusedPayloads')]
	public function testCreateRefusesAndStoresNothing(string $kind, array $payload, string $error): void
	{
		$before = $this->holidayCount();

		$body = $this->send('/admin/api/holiday/' . $kind, $payload);

		$this->assertResponseStatusCodeSame(400);
		self::assertSame(['success' => false, 'errors' => [$error]], $body);
		self::assertSame($before, $this->holidayCount());
	}

	public function testCreateWithoutTheCsrfTokenIsRefused(): void
	{
		$this->client->request('POST', '/admin/api/holiday/fixed', server: ['CONTENT_TYPE' => 'application/json'], content: (string)json_encode(['source' => ['name' => 'X']]));

		$this->assertResponseStatusCodeSame(400);
		self::assertSame(['Invalid CSRF token.'], $this->json()['errors']);
	}

	public function testInvalidJsonIsRefused(): void
	{
		$this->client->request('POST', '/admin/api/holiday/fixed', server: ['CONTENT_TYPE' => 'application/json'], content: 'nope');

		$this->assertResponseStatusCodeSame(400);
		self::assertSame(['Invalid JSON body.'], $this->json()['errors']);
	}

	public function testSaveUpdatesTheDateAndRemovesAnEmptiedTranslation(): void
	{
		$this->send('/admin/api/holiday/fixed/' . $this->fixedId, [
			'source' => ['name' => 'Nowa nazwa', 'description' => 'Opis'],
			'translations' => ['en' => ['name' => '', 'description' => '']],
			'metadata' => ['day' => 2, 'month' => 4, 'country' => null, 'tags' => [$this->tagId]],
		]);

		$this->assertResponseIsSuccessful();
		$metadata = $this->fresh(FixedHolidayMetadata::class, $this->fixedId);
		self::assertSame([2, 4, null], [$metadata->day, $metadata->month, $metadata->country]);
		self::assertCount(1, $metadata->categories);
		self::assertSame('Nowa nazwa', $this->row(FixedHoliday::class, $this->fixedId, 'pl')->name);
		self::assertNull($this->row(FixedHoliday::class, $this->fixedId, 'en'));
	}

	public function testRenamingDoesNotReopenAnOldProposal(): void
	{
		$name = $this->row(FixedHoliday::class, $this->fixedId, 'pl')->name;
		self::createTile($this->entityManager, $name, 1, 3);

		$this->send('/admin/api/holiday/fixed/' . $this->fixedId, [
			'source' => ['name' => 'Święto Zupełnie Inaczej Nazwane'],
			'metadata' => ['day' => 1, 'month' => 3],
		]);

		$this->assertResponseIsSuccessful();
		self::assertSame(0, static::getContainer()->get(HolidayImportService::class)->openCount());
	}

	public function testSaveWithNoTagsClearsThem(): void
	{
		$this->send('/admin/api/holiday/fixed/' . $this->fixedId, [
			'source' => ['name' => 'X'],
			'metadata' => ['day' => 1, 'month' => 3, 'tags' => [$this->tagId]],
		]);
		$this->send('/admin/api/holiday/fixed/' . $this->fixedId, [
			'source' => ['name' => 'X'],
			'metadata' => ['day' => 1, 'month' => 3, 'tags' => []],
		]);

		$this->assertResponseIsSuccessful();
		self::assertCount(0, $this->fresh(FixedHolidayMetadata::class, $this->fixedId)->categories);
	}

	public function testSaveFloatingClearsBlankArgs(): void
	{
		$this->send('/admin/api/holiday/floating/' . $this->floatingId, [
			'source' => ['name' => 'Święto Ruchome'],
			'metadata' => ['algorithm' => Algorithm::EARTH_HOUR->value, 'algorithm_args' => '  '],
		]);

		$this->assertResponseIsSuccessful();
		$metadata = $this->fresh(FloatingHolidayMetadata::class, $this->floatingId);
		self::assertSame(Algorithm::EARTH_HOUR, $metadata->algorithm);
		self::assertSame([], $metadata->algorithmArgs);
	}

	public function testEarthHourTakesAnEmptyObject(): void
	{
		$body = $this->send('/admin/api/holiday/floating', [
			'source' => ['name' => 'Godzina dla Ziemi'],
			'metadata' => ['algorithm' => Algorithm::EARTH_HOUR->value, 'algorithm_args' => '{}'],
		]);

		$this->assertResponseIsSuccessful();
		self::assertSame([], $this->fresh(FloatingHolidayMetadata::class, $body['id'])->algorithmArgs);
		$crawler = $this->client->request('GET', $body['redirect']);
		self::assertSame('{}', $crawler->filter('#meta-algorithm-args')->text());
	}

	public function testDetailPageOpensForAFloatingHolidayWithoutArgs(): void
	{
		$metadata = $this->fresh(FloatingHolidayMetadata::class, $this->floatingId);
		$metadata->algorithmArgs = null;
		$this->entityManager->flush();

		$crawler = $this->client->request('GET', '/admin/holiday/floating/' . $this->floatingId);

		$this->assertResponseIsSuccessful();
		self::assertSame('', $crawler->filter('#meta-algorithm-args')->text());
	}

	public function testSaveRefusedChangesNothing(): void
	{
		$body = $this->send('/admin/api/holiday/fixed/' . $this->fixedId, [
			'source' => ['name' => 'Nowa nazwa'],
			'metadata' => ['day' => 40, 'month' => 4],
		]);

		$this->assertResponseStatusCodeSame(400);
		self::assertSame(['Day must be between 1 and 31.'], $body['errors']);
		self::assertSame(PolishHolidayFixture::FIXED_0301_NAME, $this->row(FixedHoliday::class, $this->fixedId, 'pl')->name);
		self::assertSame(1, $this->fresh(FixedHolidayMetadata::class, $this->fixedId)->day);
	}

	public function testSaveOfAMissingHolidayIs404(): void
	{
		$body = $this->send('/admin/api/holiday/fixed/999999', ['source' => ['name' => 'X'], 'metadata' => ['day' => 1, 'month' => 1]]);

		$this->assertResponseStatusCodeSame(404);
		self::assertSame(['Holiday not found.'], $body['errors']);
	}

	/**
	 * The token is session-bound, so it is read from a form page this client rendered.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function send(string $url, array $payload): array
	{
		$crawler = $this->client->request('GET', '/admin/holiday/fixed/new');
		$token = $crawler->filter("[data-page='admin-holiday-detail']")->attr('data-csrf-token');
		$this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: (string)json_encode([...$payload, '_token' => $token]));
		return $this->json();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function json(): array
	{
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function fresh(string $class, int $id): object
	{
		$this->entityManager->clear();
		$entity = $this->entityManager->getRepository($class)->find($id);
		self::assertNotNull($entity);
		return $entity;
	}

	/**
	 * @param class-string<FixedHoliday|FloatingHoliday> $class
	 */
	private function row(string $class, int $metadataId, string $language): FixedHoliday|FloatingHoliday|null
	{
		$this->entityManager->clear();
		return $this->entityManager->getRepository($class)->findOneBy(['metadata' => $metadataId, 'language' => $language]);
	}

	private function holidayCount(): int
	{
		$this->entityManager->clear();
		return count($this->entityManager->getRepository(FixedHolidayMetadata::class)->findAll())
			+ count($this->entityManager->getRepository(FloatingHolidayMetadata::class)->findAll());
	}
}
