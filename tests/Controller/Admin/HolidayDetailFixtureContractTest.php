<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\Category;
use App\Entity\FixedHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Security\AgentToken;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Vitest tests of the holiday detail page run against tests/assets/holidayDetailFixture.ts, a
 * hand-made copy of the template's markup. This keeps the copy honest: every id and data-role the
 * fixture gives the script must exist in the page the server really renders, or a renamed id would
 * break the page while the frontend tests stayed green.
 */
class HolidayDetailFixtureContractTest extends WebTestCase
{
	private const string FIXTURE = __DIR__ . '/../../assets/holidayDetailFixture.ts';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;
	private int $fixedId;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$fixtures = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$this->fixedId = $fixtures->getReferenceRepository()
			->getReference(FixedHolidayMetadataFixture::METADATA_0314, FixedHolidayMetadata::class)->id;
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		// The tag menu renders only when a tag exists.
		$this->entityManager->persist(new Category('animals'));
		$this->entityManager->flush();
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testEveryIdAndRoleOfTheFixtureIsInTheRenderedPage(): void
	{
		$tileId = $this->tileWithAgentUrl();
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));
		// A fixed holiday in edit mode has the date, Delete and its modal; a new floating one the algorithm
		// fields; a new one from a tile with an agent's URL the "not checked" mark.
		$html = $this->page(sprintf('/admin/holiday/fixed/%d', $this->fixedId))
			. $this->page('/admin/holiday/floating/new')
			. $this->page('/admin/holiday/fixed/new?tile=' . $tileId);
		$fixture = (string)file_get_contents(self::FIXTURE);

		$ids = self::attributeValues($fixture, 'id');
		$roles = self::attributeValues($fixture, 'data-role');
		self::assertGreaterThan(20, count($ids), 'The fixture was read');
		self::assertGreaterThan(10, count($roles), 'The fixture was read');

		self::assertSame([], array_values(array_diff($ids, self::attributeValues($html, 'id'))), 'Ids in the fixture but not in the page');
		self::assertSame([], array_values(array_diff($roles, self::attributeValues($html, 'data-role'))), 'Roles in the fixture but not in the page');
	}

	private function tileWithAgentUrl(): int
	{
		$token = AgentToken::generate();
		$this->entityManager->persist(new AgentAccount('dot', AgentToken::hash($token), new DateTimeImmutable()));
		$this->entityManager->flush();
		$this->client->request('POST', '/agent/proposals', server: [
			'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
			'CONTENT_TYPE' => 'application/json',
		], content: (string)json_encode(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com/kot']));
		self::assertResponseStatusCodeSame(201);
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findOneBy([])->id;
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
