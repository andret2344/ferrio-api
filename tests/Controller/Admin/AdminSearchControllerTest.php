<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\Language;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use App\Tests\Trait\MysqlCollationTrait;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Stored rows (fixtures): fixed #1 "Dzień Pierwszy Marca" / "March First" (Great Britain), fixed #2
 * "Dzień Liczby Pi" / "Pi Day" (mature, description "Pi approximation day"), floating #1
 * "Święto Ruchome" / "Floating Test Day".
 */
class AdminSearchControllerTest extends WebTestCase
{
	use MysqlCollationTrait;

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;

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
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		self::emulateMysqlCollation($this->entityManager->getConnection());
		$this->client->loginUser($fixtures->getReferenceRepository()->getReference(AdminUserFixture::ADMIN, AdminUser::class));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testSearchRequiresLogin(): void
	{
		$this->client->getCookieJar()->clear();

		$this->client->request('GET', '/admin/search?q=pi');
		self::assertResponseRedirects('/');

		$this->client->request('GET', '/admin/api/search?q=pi');
		self::assertResponseRedirects('/');
	}

	public function testPolishCharactersAndCaseDoNotMatter(): void
	{
		$results = $this->palette('SWIETO');

		self::assertSame([['floating', 1]], $this->keys($results));
		self::assertSame(PolishHolidayFixture::FLOATING_NAME, $results[0]['name']);
		self::assertNull($results[0]['snippet'], 'A Polish name match needs no explanation');
	}

	public function testLFindsTheLetterLWithStroke(): void
	{
		$id = $this->storeFixedHoliday('Dzień Łodzi', 4, 7);

		self::assertSame([['fixed', $id]], $this->keys($this->palette('lodz')));
	}

	public function testDigitsAlsoFindTheIdInBothKinds(): void
	{
		$keys = $this->keys($this->palette('1'));

		self::assertSame(['fixed', 1], $keys[0]);
		self::assertSame(['floating', 1], $keys[1]);
	}

	public function testWildcardsInTheQueryAreLiteral(): void
	{
		self::assertSame([], $this->palette('%%'));
		self::assertSame([], $this->palette('__'));
	}

	public function testTooShortQueryFindsNothing(): void
	{
		self::assertSame([], $this->palette('p'));
	}

	public function testAnotherLanguagesNameIsShownAsTheMatch(): void
	{
		$results = $this->palette('march first');

		self::assertSame([['fixed', 1]], $this->keys($results));
		self::assertSame('Dzień Pierwszy Marca', $results[0]['name']);
		self::assertSame('en', $results[0]['match_language']);
		self::assertSame('name', $results[0]['match_field']);
		self::assertSame('March First', $results[0]['snippet']);
		self::assertSame('GB', $results[0]['country_code']);
		self::assertSame('Great Britain', $results[0]['country_name']);
	}

	public function testDescriptionMatchCarriesASnippet(): void
	{
		$results = $this->palette('approximation');

		self::assertSame([['fixed', 2]], $this->keys($results));
		self::assertSame('description', $results[0]['match_field']);
		self::assertSame('Pi approximation day', $results[0]['snippet']);
		self::assertSame('14 March', $results[0]['when']);
		self::assertStringEndsWith('/admin/holiday/fixed/2', $results[0]['url']);
	}

	public function testPolishNameRanksAboveADescription(): void
	{
		$id = $this->storeFixedHoliday('Dzień Kota', 17, 2, 'Nie mylić z dniem liczby pi.');

		$keys = $this->keys($this->palette('liczby pi'));

		self::assertSame([['fixed', 2], ['fixed', $id]], $keys);
	}

	public function testPageFiltersByKindAndMatureContent(): void
	{
		$this->client->request('GET', '/admin/search?q=day&kind=fixed&mature=hide');

		self::assertResponseIsSuccessful();
		$names = $this->client->getCrawler()->filter('.search-name')->each(fn($node) => $node->text());
		self::assertSame(['Dzień Pierwszy Marca'], $names);
	}

	public function testPageShowsTheCountryFlagWithItsName(): void
	{
		$this->client->request('GET', '/admin/search?q=march');

		self::assertResponseIsSuccessful();
		$flag = $this->client->getCrawler()->filter('.search-flag');
		self::assertSame('Great Britain', $flag->attr('title'));
		self::assertSame("\u{1F1EC}\u{1F1E7}", trim($flag->text()));
	}

	public function testPageWithoutQueryShowsTheHint(): void
	{
		$this->client->request('GET', '/admin/search');

		self::assertResponseIsSuccessful();
		self::assertSelectorTextContains('.manage-content', 'lodz');
		self::assertSelectorNotExists('.search-table');
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function palette(string $query): array
	{
		$this->client->request('GET', '/admin/api/search?q=' . rawurlencode($query));
		self::assertResponseIsSuccessful();
		$body = json_decode((string)$this->client->getResponse()->getContent(), true);
		return $body['results'];
	}

	/**
	 * @param list<array<string, mixed>> $results
	 * @return list<array{0: string, 1: int}>
	 */
	private function keys(array $results): array
	{
		return array_map(fn(array $result) => [$result['kind'], $result['id']], $results);
	}

	private function storeFixedHoliday(string $name, int $day, int $month, ?string $description = null): int
	{
		$language = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$metadata = new FixedHolidayMetadata($month, $day, true, null, [], false);
		$this->entityManager->persist($metadata);
		$this->entityManager->persist(new FixedHoliday($language, $metadata, $name, $description));
		$this->entityManager->flush();
		return (int)$metadata->id;
	}
}
