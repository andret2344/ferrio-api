<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayErrorFixture;
use App\Tests\Fixture\FixedHolidaySuggestionFixture;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Vitest tests of the reports pages run against tests/assets/reportsFixture.ts, a hand-made copy
 * of the markup. Every id and data-role it gives the script must exist in the pages the server really
 * renders, or a renamed id would break moderation while the frontend tests stayed green.
 */
class ReportsFixtureContractTest extends WebTestCase
{
	private const string FIXTURE = __DIR__ . '/../../assets/reportsFixture.ts';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$fixtures = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidaySuggestionFixture::class,
			FixedHolidayErrorFixture::class,
		]);
		$this->client->loginUser($fixtures->getReferenceRepository()->getReference(AdminUserFixture::ADMIN, AdminUser::class));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testEveryIdAndRoleOfTheFixtureIsInTheRenderedPages(): void
	{
		// The suggestion page has the suggestion modal, the error page the error one; both have rows.
		$html = $this->page('/admin/reports/fixed-suggestions') . $this->page('/admin/reports/fixed-errors');
		$fixture = (string)file_get_contents(self::FIXTURE);

		$ids = self::attributeValues($fixture, 'id');
		$roles = self::attributeValues($fixture, 'data-role');
		self::assertGreaterThan(20, count($ids), 'The fixture was read');
		self::assertGreaterThan(5, count($roles), 'The fixture was read');

		self::assertSame([], array_values(array_diff($ids, self::attributeValues($html, 'id'))), 'Ids in the fixture but not in the pages');
		self::assertSame([], array_values(array_diff($roles, self::attributeValues($html, 'data-role'))), 'Roles in the fixture but not in the pages');
	}

	private function page(string $url): string
	{
		$this->client->request('GET', $url);
		self::assertResponseIsSuccessful($url);
		return (string)$this->client->getResponse()->getContent();
	}

	/**
	 * The literal values of an attribute, in single or double quotes; values built with `${...}` are skipped.
	 *
	 * @return list<string>
	 */
	private static function attributeValues(string $source, string $attribute): array
	{
		preg_match_all('/\s' . preg_quote($attribute, '/') . '=([\'"])([^\'"$]+)\1/', $source, $matches);
		return array_values(array_unique($matches[2]));
	}
}
