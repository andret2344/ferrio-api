<?php

namespace App\Tests\Controller\Agent;

use App\DTO\AgentLimits;
use App\Entity\AgentAccount;
use App\Entity\Category;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayCorrectionItem;
use App\Entity\Language;
use App\Enum\CorrectionField;
use App\Security\AgentToken;
use App\Service\Correction\CorrectionService;
use App\Service\Correction\HolidayState;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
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
 * `/agent/holidays/{kind}/{id}` and `/agent/corrections`, with the admin's side through
 * CorrectionService. The fixed 14.03 holiday is "Dzień Liczby Pi" (pl) / "Pi Day" (en), no country,
 * mature; the floating one uses hardcoded dates {"2025": "14.4", "2026": "15.4"}.
 */
class AgentCorrectionControllerTest extends WebTestCase
{
	private const string SOURCE = 'https://example.com/pi-day';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;
	private AgentAccount $agent;
	private string $token;
	private FixedHolidayMetadata $pi;
	private FloatingHolidayMetadata $floating;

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
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$references = $fixtures->getReferenceRepository();
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$this->pi = $references->getReference(FixedHolidayMetadataFixture::METADATA_0314, FixedHolidayMetadata::class);
		$this->floating = $references->getReference('floating-holiday-metadata', FloatingHolidayMetadata::class);
		$this->entityManager->persist(new Category('science'));
		$this->entityManager->persist(new Language('de', 'Deutsch'));
		$this->token = AgentToken::generate();
		$this->agent = new AgentAccount('dot', AgentToken::hash($this->token), new DateTimeImmutable());
		$this->entityManager->persist($this->agent);
		$this->entityManager->flush();
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testHolidayReadShowsTheRuleAndEveryTranslation(): void
	{
		$body = $this->get('/agent/holidays/floating/' . $this->floating->id);

		self::assertResponseIsSuccessful();
		self::assertSame('hardcoded_dates', $body['algorithm']['algorithm']);
		self::assertSame(['2025' => '14.4', '2026' => '15.4'], $body['algorithm']['args']);
		self::assertNull($body['date']);
		self::assertSame(['en', 'pl'], array_keys($body['translations']));
		self::assertNull($body['your_waiting_correction']);
	}

	public function testUnknownHolidayIsNotFound(): void
	{
		$this->get('/agent/holidays/fixed/99999');
		self::assertResponseStatusCodeSame(404);

		$this->post($this->correction(['date' => ['day' => 15, 'month' => 3]], 99999));
		self::assertResponseStatusCodeSame(404);
	}

	public function testCorrectionIsFiledWithTheServersBeforeAndListed(): void
	{
		$body = $this->post($this->correction([
			'names' => ['en' => 'International Pi Day'],
			'date' => ['day' => 15, 'month' => 3],
			'tags' => ['science'],
		]));

		self::assertResponseStatusCodeSame(201);
		self::assertSame('created', $body['verdict']);
		self::assertCount(3, $body['filed']);
		$items = $this->items();
		self::assertSame('Pi Day', $items[0]->before);
		self::assertSame(['day' => 14, 'month' => 3], $items[1]->before);
		self::assertSame([], $items[2]->before);

		$list = $this->get('/agent/corrections');
		self::assertSame('waiting', $list['corrections'][0]['status']);
		self::assertSame('pending', $list['corrections'][0]['changes'][0]['status']);
		self::assertFalse($list['corrections'][0]['changes'][0]['stale']);
		self::assertSame(1, $list['quota']['pending']);
		self::assertSame($body['id'], $this->get('/agent/holidays/fixed/' . $this->pi->id)['your_waiting_correction']);
	}

	public function testUnchangedValuesAreDroppedAndNothingNewFilesNothing(): void
	{
		$body = $this->post($this->correction(['date' => ['day' => 14, 'month' => 3], 'mature' => true]));

		self::assertResponseIsSuccessful();
		self::assertSame('noop', $body['verdict']);
		self::assertSame(['unchanged', 'unchanged'], array_column($body['dropped'], 'why'));
		self::assertSame([], $this->items());
	}

	public function testInputIsValidated(): void
	{
		$cases = [
			[['delete' => true, 'mature' => false], 'comes alone'],
			[['country' => 'FR'], 'changes.country'],
			[['tags' => ['nope']], 'changes.tags'],
			[['names' => ['xx' => 'Pi']], 'changes.names'],
			[['descriptions' => ['de' => 'Ein Tag.']], 'propose its name'],
			[['algorithm' => ['algorithm' => 'hardcoded_dates', 'args' => []]], 'floating holidays only'],
		];
		foreach ($cases as [$changes, $message]) {
			$body = $this->post($this->correction($changes));
			self::assertResponseStatusCodeSame(422);
			self::assertStringContainsString($message, $body['error']);
		}
		$body = $this->post($this->correction(['algorithm' => ['algorithm' => 'hardcoded_dates', 'args' => ['1999' => '1.1']]], $this->floating->id, 'floating'));
		self::assertResponseStatusCodeSame(422);
		self::assertStringContainsString('no date', $body['error']);
		$body = $this->post($this->correction(['date' => ['day' => 1, 'month' => 4]], $this->floating->id, 'floating'));
		self::assertStringContainsString('fixed holidays only', $body['error']);
	}

	public function testACorrectedNameAndDescriptionGetPlainPunctuation(): void
	{
		$this->post($this->correction([
			'names' => ['pl' => 'Dzień „Pi”'],
			'descriptions' => ['pl' => 'Święto „liczby” pi – i tak dalej…'],
		]));

		self::assertResponseStatusCodeSame(201);
		self::assertSame(['Dzień "Pi"', 'Święto "liczby" pi - i tak dalej...'], array_map(fn($item) => $item->after, $this->items()));
	}

	public function testAcceptingWritesTheValueAndMarksAgentText(): void
	{
		$this->post($this->correction([
			'names' => ['de' => 'Pi-Tag'],
			'descriptions' => ['de' => 'Ein Tag für die Zahl Pi.', 'pl' => 'Święto liczby pi.'],
			'urls' => ['en' => 'https://example.com/en'],
			'country' => 'PL',
			'mature' => false,
		]));
		foreach ($this->items() as $item) {
			$this->service()->accept($item, 'admin', new DateTimeImmutable());
		}

		$this->entityManager->clear();
		$pi = $this->entityManager->getRepository(FixedHolidayMetadata::class)->find($this->pi->id);
		$german = HolidayState::row($pi, 'de');
		self::assertSame('Pi-Tag', $german->name);
		self::assertSame('Ein Tag für die Zahl Pi.', $german->description);
		self::assertTrue($german->aiGenerated);
		self::assertTrue(HolidayState::row($pi, 'pl')->aiGenerated);
		self::assertSame('https://example.com/en', HolidayState::row($pi, 'en')->url);
		self::assertFalse(HolidayState::row($pi, 'en')->aiGenerated);
		self::assertSame('PL', $pi->country->isoCode);
		self::assertFalse($pi->matureContent);
		$listed = $this->get('/agent/corrections')['corrections'][0];
		self::assertSame('accepted', $listed['status']);
		self::assertSame([false], array_values(array_unique(array_column($listed['changes'], 'stale'))), 'An accepted change is not stale');
	}

	public function testAChangeMadeSinceIsStaleButStillAccepted(): void
	{
		$this->post($this->correction(['date' => ['day' => 15, 'month' => 3]]));
		$this->pi->day = 16;
		$this->entityManager->flush();

		$change = $this->get('/agent/corrections')['corrections'][0]['changes'][0];
		self::assertTrue($change['stale']);

		$this->service()->accept($this->items()[0], 'admin', new DateTimeImmutable());
		$this->entityManager->clear();
		self::assertSame(15, $this->entityManager->getRepository(FixedHolidayMetadata::class)->find($this->pi->id)->day);
	}

	public function testANewerCorrectionReplacesOnlyWhatIsStillPending(): void
	{
		$first = $this->post($this->correction(['date' => ['day' => 15, 'month' => 3], 'mature' => false]));
		[$date] = $this->items();
		$this->service()->accept($date, 'admin', new DateTimeImmutable());

		$second = $this->post($this->correction(['country' => 'PL']));

		self::assertResponseStatusCodeSame(201);
		self::assertSame('replaced', $second['verdict']);
		self::assertSame($first['id'], $second['replaced_id']);
		$list = $this->get('/agent/corrections')['corrections'];
		self::assertSame('waiting', $list[0]['status']);
		self::assertSame('partly_accepted', $list[1]['status']);
		self::assertSame(['accepted', 'replaced'], array_column($list[1]['changes'], 'status'));
		self::assertSame($second['id'], $list[1]['replaced_by']);
	}

	public function testARejectedValueIsDroppedWhenSentAgainAndItsReasonShown(): void
	{
		$this->post($this->correction(['names' => ['en' => 'Pie Day']]));
		$this->service()->reject($this->items()[0], 'admin', 'A pun, not the name.', new DateTimeImmutable());
		self::assertSame('A pun, not the name.', $this->get('/agent/corrections')['corrections'][0]['changes'][0]['reject_reason']);

		$body = $this->post($this->correction(['names' => ['en' => 'Pie Day']]));

		self::assertSame('rejected', $body['verdict']);
		self::assertSame('rejected_before', $body['dropped'][0]['why']);
	}

	public function testAcceptedDeleteRemovesTheHolidayAndEndsOtherCorrections(): void
	{
		$this->post($this->correction(['delete' => true]));
		[, $other] = $this->createAgent('scout');
		$this->post($this->correction(['mature' => false]), token: $other);
		$delete = $this->items()[0];
		self::assertSame(CorrectionField::DELETE, $delete->field);

		$this->service()->accept($delete, 'admin', new DateTimeImmutable());

		$this->entityManager->clear();
		self::assertNull($this->entityManager->getRepository(FixedHolidayMetadata::class)->find($this->pi->id));
		self::assertSame('accepted', $this->get('/agent/corrections')['corrections'][0]['status']);
		$theirs = $this->get('/agent/corrections', $other)['corrections'][0];
		self::assertSame('holiday_deleted', $theirs['changes'][0]['status']);
		self::assertSame('replaced', $theirs['status']);
	}

	public function testLimitsAreTheirOwn(): void
	{
		$this->agent->setLimits(new AgentLimits(corrections: 1));
		$this->entityManager->flush();
		$this->post($this->correction(['mature' => false]));
		self::assertResponseStatusCodeSame(201);

		$this->post($this->correction(['country' => 'PL'], $this->floating->id, 'floating'));

		self::assertResponseStatusCodeSame(429);
		self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
	}

	public function testPendingLimitStopsTheAgent(): void
	{
		$this->agent->setLimits(new AgentLimits(correctionsPending: 1));
		$this->entityManager->flush();
		$this->post($this->correction(['mature' => false]));

		$body = $this->post($this->correction(['country' => 'PL'], $this->floating->id, 'floating'));

		self::assertResponseStatusCodeSame(429);
		self::assertStringContainsString('Review queue full', $body['error']);
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return array<string, mixed>
	 */
	private function correction(array $changes, ?int $id = null, string $kind = 'fixed'): array
	{
		return [
			'kind' => $kind,
			'id' => $id ?? $this->pi->id,
			'source_url' => self::SOURCE,
			'reason' => 'The source says so.',
			'changes' => $changes,
		];
	}

	/**
	 * @return array{AgentAccount, string}
	 */
	private function createAgent(string $name): array
	{
		$token = AgentToken::generate();
		$agent = new AgentAccount($name, AgentToken::hash($token), new DateTimeImmutable());
		$this->entityManager->persist($agent);
		$this->entityManager->flush();
		return [$agent, $token];
	}

	/**
	 * @return list<HolidayCorrectionItem> of every correction, oldest first
	 */
	private function items(): array
	{
		return $this->entityManager->getRepository(HolidayCorrectionItem::class)->findBy([], ['id' => 'ASC']);
	}

	private function service(): CorrectionService
	{
		return static::getContainer()->get(CorrectionService::class);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function post(array $payload, ?string $token = null): array
	{
		$this->client->request(
			'POST',
			'/agent/corrections',
			server: ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token), 'CONTENT_TYPE' => 'application/json'],
			content: (string)json_encode($payload)
		);
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function get(string $url, ?string $token = null): array
	{
		$this->client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token)]);
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}
}
