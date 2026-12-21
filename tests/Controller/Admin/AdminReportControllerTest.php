<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\FixedHolidaySuggestion;
use App\Entity\Platform;
use App\Entity\ReportState;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayErrorFixture;
use App\Tests\Fixture\FixedHolidaySuggestionFixture;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdminReportControllerTest extends WebTestCase
{
	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;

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
			FixedHolidaySuggestionFixture::class,
			FixedHolidayErrorFixture::class,
		]);

		$em = static::getContainer()->get(EntityManagerInterface::class);
		$em->persist(new FixedHolidaySuggestion('other-user', 'Other', 'Description', 2, 2, null, new DateTimeImmutable(), ReportState::APPLIED, platform: Platform::ANDROID, deviceCountry: 'PL'));
		$em->flush();

		$this->client->loginUser($fixtures->getReferenceRepository()
			->getReference(AdminUserFixture::ADMIN, AdminUser::class));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testStatsCountsEachKindByPlatformStateAndDeviceCountry(): void
	{
		$this->client->request('GET', '/admin/api/reports/stats');

		$this->assertResponseIsSuccessful();
		$stats = json_decode($this->client->getResponse()->getContent(), true);
		$this->assertSame([
			'by_platform' => ['android' => 1, 'unknown' => 1],
			'by_state' => ['APPLIED' => 1, 'REPORTED' => 1],
			'by_device_country' => ['PL' => 1, '_unknown' => 1],
		], $this->sorted($stats['fixed_suggestion']));
		$this->assertSame([], $stats['floating_error']['by_platform']);
	}

	/**
	 * @param array<string, array<string, int>> $stats
	 * @return array<string, array<string, int>>
	 */
	private function sorted(array $stats): array
	{
		foreach ($stats as &$counts) {
			ksort($counts);
		}
		return $stats;
	}
}
