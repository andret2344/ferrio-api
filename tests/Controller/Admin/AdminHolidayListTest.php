<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\FixedHolidayMetadata;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The list of fixed holidays, one page per month.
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

	public function testUnknownMonthAndTheOldAddressAreNotFound(): void
	{
		foreach (['/admin/fixed/13', '/admin/create', '/admin/create/3'] as $url) {
			$this->client->request('GET', $url);
			$this->assertResponseStatusCodeSame(404, $url);
		}
	}
}
