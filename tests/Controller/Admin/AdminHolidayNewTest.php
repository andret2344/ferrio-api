<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Security\AgentToken;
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
 * The new-holiday form and what fills it: an import tile (?tile=) and another holiday to convert (?from=).
 * The plain ?name=/?url= prefill is AdminImportControllerTest's.
 */
class AdminHolidayNewTest extends WebTestCase
{
	private const string SOURCE = 'https://example.com/kot';

	private KernelBrowser $client;
	private EntityManagerInterface $entityManager;
	private AbstractDatabaseTool $databaseTool;
	private AdminUser $admin;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = static::createClient();
		$this->client->disableReboot();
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
		$this->admin = $fixtures->getReferenceRepository()->getReference(AdminUserFixture::ADMIN, AdminUser::class);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testTileFillsTheDateCountryEnglishNameAndTheAgentsUncheckedUrl(): void
	{
		$tileId = $this->tileFromAgent([
			'name' => 'Dzień Kota',
			'day' => 17,
			'month' => 2,
			'country' => 'PL',
			'name_en' => 'Cat Day',
			'source_url' => self::SOURCE,
		]);

		$this->client->loginUser($this->admin);
		$crawler = $this->client->request('GET', '/admin/holiday/fixed/new?tile=' . $tileId);

		$this->assertResponseIsSuccessful();
		self::assertSame('Dzień Kota', $crawler->filter('#source-name')->text());
		self::assertSame('17', $crawler->filter('#meta-day')->attr('value'));
		self::assertSame('2', $crawler->filter('#meta-month')->attr('value'));
		self::assertSame('PL', $crawler->filter('#meta-country option[selected]')->attr('value'));
		self::assertSame(self::SOURCE, $crawler->filter('#source-url')->attr('value'));
		self::assertStringContainsString('dot', $crawler->filter('#source-url-unverified')->text());
		$translations = json_decode($crawler->filter('#translations-data')->text(), true);
		self::assertSame('Cat Day', $translations['en']['name']);
		self::assertFalse($translations['en']['ai_generated']);
	}

	public function testUnknownTileLeavesTheFormEmpty(): void
	{
		$this->client->loginUser($this->admin);
		$crawler = $this->client->request('GET', '/admin/holiday/fixed/new?tile=999999');

		$this->assertResponseIsSuccessful();
		self::assertSame('', $crawler->filter('#source-name')->text());
		self::assertCount(0, $crawler->filter('#source-url-unverified'));
	}

	public function testConvertingAFloatingHolidayCopiesItsNamesAndCountry(): void
	{
		$floating = $this->entityManager->getRepository(FloatingHolidayMetadata::class)->findOneBy([]);

		$this->client->loginUser($this->admin);
		$crawler = $this->client->request('GET', sprintf('/admin/holiday/fixed/new?from=floating&fromId=%d&name=Ignored', $floating->id));

		$this->assertResponseIsSuccessful();
		self::assertSame(PolishHolidayFixture::FLOATING_NAME, $crawler->filter('#source-name')->text());
		self::assertSame('', $crawler->filter('#meta-day')->attr('value'));
		$expectedCountry = $floating->country?->isoCode ?? 'null';
		self::assertSame($expectedCountry, $crawler->filter('#meta-country option[selected]')->attr('value'));
	}

	public function testConvertingToTheSameKindIsIgnored(): void
	{
		$floating = $this->entityManager->getRepository(FloatingHolidayMetadata::class)->findOneBy([]);

		$this->client->loginUser($this->admin);
		$crawler = $this->client->request('GET', sprintf('/admin/holiday/floating/new?from=floating&fromId=%d', $floating->id));

		$this->assertResponseIsSuccessful();
		self::assertSame('', $crawler->filter('#source-name')->text());
	}

	/**
	 * @param array<string, mixed> $proposal
	 */
	private function tileFromAgent(array $proposal): int
	{
		$token = AgentToken::generate();
		$this->entityManager->persist(new AgentAccount('dot', AgentToken::hash($token), new DateTimeImmutable()));
		$this->entityManager->flush();
		$this->client->request('POST', '/agent/proposals', server: [
			'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
			'CONTENT_TYPE' => 'application/json',
		], content: (string)json_encode($proposal));
		$this->assertResponseStatusCodeSame(201);
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findOneBy([])->id;
	}
}
