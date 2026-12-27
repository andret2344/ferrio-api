<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\Category;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The lists of stored holidays: fixed, one page per month, and floating.
 */
class AdminHolidayListTest extends WebTestCase
{
	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private int $marchId;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		$this->databaseTool = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get();
		$references = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		])->getReferenceRepository();
		$this->marchId = $references->getReference(FixedHolidayMetadataFixture::METADATA_0314, FixedHolidayMetadata::class)->id;
		$this->client->loginUser($references->getReference(AdminUserFixture::ADMIN, AdminUser::class));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testFixedRedirectsToTheCurrentMonth(): void
	{
		$this->client->request('GET', '/admin/fixed');

		$this->assertResponseRedirects(sprintf('/admin/fixed/%d', (int)date('m')));
	}

	public function testMonthPageListsOnlyItsHolidays(): void
	{
		$row = sprintf("tr[data-href='/admin/holiday/fixed/%d']", $this->marchId);

		$this->client->request('GET', '/admin/fixed/3');
		$this->assertResponseIsSuccessful();
		$this->assertSelectorExists($row);
		$this->assertSelectorExists("a.month-button[href='/admin/fixed/4']");

		$this->client->request('GET', '/admin/fixed/4');
		$this->assertResponseIsSuccessful();
		$this->assertSelectorNotExists($row);
	}

	public function testAFixedRowShowsItsTagsStatusAndMenu(): void
	{
		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$metadata = $entityManager->find(FixedHolidayMetadata::class, $this->marchId);
		foreach (['a', 'b', 'c', 'd'] as $slug) {
			$tag = new Category($slug);
			$entityManager->persist($tag);
			$metadata->categories->add($tag);
		}
		$entityManager->flush();

		$row = $this->client->request('GET', '/admin/fixed/3')
			->filter(sprintf("tr[data-href='/admin/holiday/fixed/%d']", $this->marchId));

		$this->assertSame(['a', 'b', 'c', '+1'], $row->filter('.holiday-tag')->each(fn(Crawler $tag) => $tag->text()));
		// The Polish row of the fixture has no description; English is complete.
		$status = $row->filter('.translation-count-chip-partial');
		$this->assertSame('1 missing', $status->text());
		$this->assertStringContainsString('1/1', $status->attr('title'));
		$this->assertSame('1', $row->filter('[data-holiday-delete]')->attr('data-translations'));
		$this->assertCount(1, $row->filter(sprintf("a[href='/admin/holiday/floating/new?from=fixed&fromId=%d']", $this->marchId)));
	}

	public function testACompleteFloatingHolidayShowsATick(): void
	{
		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$entityManager->getRepository(FloatingHoliday::class)->findOneBy(['language' => 'pl'])->description = 'Opis';
		$entityManager->flush();

		$this->client->request('GET', '/admin/floating');

		$this->assertResponseIsSuccessful();
		$this->assertSelectorExists('.tr-holiday .translation-count-chip-full .bi-check-lg');
		$this->assertSelectorExists('.tr-holiday [data-holiday-delete]');
	}

	public function testATranslationWithoutADescriptionIsMissingEverywhere(): void
	{
		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$entityManager->getRepository(FixedHoliday::class)
			->findOneBy(['language' => 'en', 'metadata' => $this->marchId])->description = '';
		$entityManager->flush();

		$list = $this->client->request('GET', '/admin/fixed/3');
		$status = $list->filter(sprintf("tr[data-href='/admin/holiday/fixed/%d'] .translation-count-chip-partial", $this->marchId));
		$this->assertMatchesRegularExpression('/no description\s+EN/', $status->attr('title'));

		$missing = $this->client->request('GET', '/admin/missing/fixed/en');
		$this->assertCount(1, $missing->filter('.tr-holiday'));

		$stats = $this->client->request('GET', '/admin/stats/holidays');
		$this->assertCount(1, $stats->filter('a[href="/admin/missing/fixed/en"]'));
	}

	public function testUnknownMonthAndTheOldAddressAreNotFound(): void
	{
		foreach (['/admin/fixed/13', '/admin/create', '/admin/create/3'] as $url) {
			$this->client->request('GET', $url);
			$this->assertResponseStatusCodeSame(404, $url);
		}
	}
}
