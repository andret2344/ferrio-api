<?php

namespace App\Tests\Controller\Admin;

use App\DTO\AgentCorrection;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayCorrectionItem;
use App\Enum\Algorithm;
use App\Enum\CorrectionDecision;
use App\Enum\CorrectionField;
use App\Enum\CorrectionVerdict;
use App\Security\AgentToken;
use App\Service\Correction\CorrectionService;
use App\Service\Import\HolidayImportService;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FixedHolidayMetadataFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use App\Tests\Trait\ImportTileTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Inbox → Corrections: the list, the filters and the decide endpoint. What a decision writes is
 * covered by AgentCorrectionControllerTest through CorrectionService; here, that the page routes to it.
 */
class AdminCorrectionControllerTest extends WebTestCase
{
	use ImportTileTrait;

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;
	private AgentAccount $agent;
	private FixedHolidayMetadata $pi;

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
			FloatingHolidayFixture::class,
		]);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$this->pi = $fixtures->getReferenceRepository()->getReference(FixedHolidayMetadataFixture::METADATA_0314, FixedHolidayMetadata::class);
		$this->agent = new AgentAccount('dot', AgentToken::hash(AgentToken::generate()), new DateTimeImmutable());
		$this->entityManager->persist($this->agent);
		$this->entityManager->flush();
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testWaitingCorrectionIsListedWithItsChangesAndCounted(): void
	{
		$this->file(['names' => ['en' => 'Pi Day!'], 'mature' => false]);

		$crawler = $this->client->request('GET', '/admin/corrections');

		self::assertResponseIsSuccessful();
		self::assertCount(1, $crawler->filter('[data-correction]'));
		self::assertCount(2, $crawler->filter('[data-correction-item]'));
		self::assertStringContainsString('Pi Day!', $crawler->filter('[data-correction]')->html());
		self::assertCount(1, $crawler->filter('[data-correction-bulk="accept-all"]'));
		self::assertSame('1', trim($crawler->filter('a[href="/admin/corrections"] .sidebar-badge')->text()));
		self::assertCount(1, $crawler->filter('[data-sidebar-group="inbox"] [data-nav-warning]:not([hidden])'), 'The folded Inbox shows it too');
	}

	public function testASingleWaitingChangeGetsTheSameBulkBarAndCheckbox(): void
	{
		$this->file(['mature' => false]);

		$crawler = $this->client->request('GET', '/admin/corrections');

		foreach (['accept-all', 'accept-selected', 'reject-all', 'reject-selected'] as $action) {
			self::assertCount(1, $crawler->filter(sprintf('[data-correction-bulk="%s"]', $action)), $action);
		}
		self::assertCount(1, $crawler->filter('[data-correction-select]'));
		self::assertCount(1, $crawler->filter('[data-reject-reason]'), 'One reason field, in the bar');
		self::assertSame('1 waiting · 0 selected', trim($crawler->filter('[data-correction-selection]')->text()));
	}

	public function testADeleteCardKeepsItsOwnButtonsWithoutTheBulkBar(): void
	{
		$this->file(['delete' => true]);

		$crawler = $this->client->request('GET', '/admin/corrections');

		self::assertCount(1, $crawler->filter('[data-correction-delete]'));
		self::assertCount(0, $crawler->filter('[data-correction-bulk]'));
	}

	public function testFiltersByStatusAgentAndField(): void
	{
		$this->file(['mature' => false]);

		self::assertCount(0, $this->client->request('GET', '/admin/corrections?status=accepted')->filter('[data-correction]'));
		self::assertCount(0, $this->client->request('GET', '/admin/corrections?agent=nobody')->filter('[data-correction]'));
		self::assertCount(0, $this->client->request('GET', '/admin/corrections?field=date')->filter('[data-correction]'));
		self::assertCount(1, $this->client->request('GET', '/admin/corrections?agent=dot&field=mature')->filter('[data-correction]'));
	}

	public function testAcceptAndRejectGoThroughTheServiceAndAnswerTheCard(): void
	{
		$correction = $this->file(['names' => ['en' => 'Pi Day!'], 'mature' => false]);
		[$name, $mature] = $correction->items->toArray();

		$answer = $this->decide($correction, ['accept' => [$name->id], 'reject' => [$mature->id], 'reason' => 'It is mature.']);

		self::assertResponseIsSuccessful();
		self::assertSame([], $answer['errors']);
		self::assertStringContainsString('It is mature.', $answer['html']);
		$this->entityManager->clear();
		$items = $this->entityManager->getRepository(HolidayCorrectionItem::class)->findBy([], ['id' => 'ASC']);
		self::assertSame(CorrectionDecision::ACCEPTED, $items[0]->decision);
		self::assertSame(CorrectionDecision::REJECTED, $items[1]->decision);
		self::assertSame('It is mature.', $items[1]->rejectReason);
		self::assertTrue($this->entityManager->find(FixedHolidayMetadata::class, $this->pi->id)->matureContent);
	}

	public function testAcceptingANewPolishNameDoesNotReopenAnOldProposal(): void
	{
		self::createTile($this->entityManager, PolishHolidayFixture::FIXED_0314_NAME, 14, 3);
		$correction = $this->file(['names' => ['pl' => 'Święto Zupełnie Inaczej Nazwane']]);

		$answer = $this->decide($correction, ['accept' => [$correction->items->first()->id]]);

		self::assertSame([], $answer['errors']);
		$this->entityManager->clear();
		self::assertSame(0, static::getContainer()->get(HolidayImportService::class)->openCount());
	}

	public function testAWaitingCorrectionOlderThanManyDecidedOnesIsStillListed(): void
	{
		$waiting = $this->file(['mature' => false]);
		$this->store(501, CorrectionDecision::REJECTED);

		$crawler = $this->client->request('GET', '/admin/corrections');

		self::assertSame([(string)$waiting->id], $crawler->filter('[data-correction]')->extract(['data-correction']));
		self::assertSame('1 waiting', trim($crawler->filter('[data-corrections-count]')->text()));
		self::assertStringContainsString('Rejected (501)', $crawler->filter('option[value="rejected"]')->text());
		self::assertStringContainsString('All (502)', $crawler->filter('option[value="all"]')->text());
	}

	public function testTheCountTellsHowManyWaitBeyondTheShownOnes(): void
	{
		$this->store(101, null);

		$crawler = $this->client->request('GET', '/admin/corrections');

		self::assertCount(100, $crawler->filter('[data-correction]'));
		self::assertSame('100 of 101 waiting', trim($crawler->filter('[data-corrections-count]')->text()));
	}

	public function testDecidedChangesLeaveTheQueueButStayInTheHistory(): void
	{
		$correction = $this->file(['names' => ['en' => 'Pi Day!'], 'mature' => false]);
		[$name, $mature] = $correction->items->toArray();

		$answer = $this->decide($correction, ['accept' => [$name->id], 'pending_only' => true]);
		self::assertStringNotContainsString("data-correction-item='{$name->id}'", $answer['html']);
		self::assertStringContainsString("data-correction-item='{$mature->id}'", $answer['html']);
		self::assertCount(1, $this->client->request('GET', '/admin/corrections')->filter('[data-correction-item]'));
		self::assertCount(2, $this->client->request('GET', '/admin/corrections?status=all')->filter('[data-correction-item]'));

		$answer = $this->decide($correction, ['reject' => [$mature->id], 'pending_only' => true]);
		self::assertSame(['html' => '', 'errors' => []], $answer);
		self::assertCount(1, $this->client->request('GET', '/admin/corrections?status=partly_accepted')->filter('[data-correction]'));
	}

	public function testDeletingTheHolidayNeedsConfirmation(): void
	{
		$correction = $this->file(['delete' => true]);
		$item = $correction->items->first();

		$answer = $this->decide($correction, ['accept' => [$item->id]]);
		self::assertSame(['Deleting the holiday needs confirmation.'], $answer['errors']);
		self::assertNotNull($this->entityManager->find(FixedHolidayMetadata::class, $this->pi->id));

		$this->decide($correction, ['accept' => [$item->id], 'confirm_delete' => true]);
		$this->entityManager->clear();
		self::assertNull($this->entityManager->find(FixedHolidayMetadata::class, $this->pi->id));
	}

	public function testDecideRefusesAMissingToken(): void
	{
		$correction = $this->file(['mature' => false]);

		$this->client->request('POST', "/admin/corrections/{$correction->id}/decide", content: (string)json_encode(['accept' => [1]]));

		self::assertResponseStatusCodeSame(400);
	}

	public function testAnAlgorithmChangeShowsBothArgsAsJsonAndTheDatesItMoves(): void
	{
		$holiday = $this->entityManager->getRepository(FloatingHolidayMetadata::class)->findOneBy([]);
		$year = (int)(new DateTimeImmutable())->format('Y');
		$holiday->algorithmArgs = [(string)$year => '15.4', (string)($year + 1) => '16.4'];
		$this->entityManager->flush();
		$payload = [
			'kind' => 'floating',
			'id' => $holiday->id,
			'source_url' => 'https://example.com/day',
			'reason' => 'The source says so.',
			'changes' => ['algorithm' => [
				'algorithm' => Algorithm::HARDCODED_DATES->value,
				'args' => [(string)$year => '15.4', (string)($year + 1) => '17.4'],
			]],
		];
		static::getContainer()->get(CorrectionService::class)
			->submit($this->agent, AgentCorrection::fromPayload($payload), new DateTimeImmutable());

		$crawler = $this->client->request('GET', '/admin/corrections');

		self::assertResponseIsSuccessful();
		$diff = $crawler->filter('.corr-sbs[data-diff-format="json"]');
		self::assertSame(sprintf("{\n    \"%d\": \"15.4\",\n    \"%d\": \"16.4\"\n}", $year, $year + 1), $diff->attr('data-diff-left'));
		self::assertSame(sprintf("{\n    \"%d\": \"15.4\",\n    \"%d\": \"17.4\"\n}", $year, $year + 1), $diff->attr('data-diff-right'));
		self::assertSame(Algorithm::HARDCODED_DATES->label(), $crawler->filter('.corr-algorithm')->text());
		self::assertStringContainsString(sprintf('%d: 16 April → 17 April', $year + 1), $crawler->filter('[data-date-changes]')->text());
		self::assertCount(1, $crawler->filter('.corr-date'));
	}

	public function testHolidayPageShowsAWaitingCorrection(): void
	{
		$this->file(['mature' => false]);

		$crawler = $this->client->request('GET', "/admin/holiday/fixed/{$this->pi->id}");

		self::assertResponseIsSuccessful();
		self::assertStringContainsString('An agent correction of this holiday waits', $crawler->filter('.manage-content')->text());
	}

	public function testAgentStatsCountWhatBecameOfEachField(): void
	{
		$correction = $this->file(['names' => ['en' => 'Pi Day!'], 'mature' => false]);
		$this->decide($correction, ['reject' => [$correction->items->last()->id]]);

		$crawler = $this->client->request('GET', '/admin/stats/agents?days=0&agent=dot');

		self::assertResponseIsSuccessful();
		$rows = $crawler->filter('table')->reduce(fn($table) => $table->filter('th')->first()->text() === 'Field')->filter('tbody tr')->each(fn($row) => preg_replace('/\s+/', ' ', trim($row->text())));
		self::assertSame(['Name 0 0 1 0', 'Mature content 0 1 0 0'], $rows);
	}

	/**
	 * Stores corrections directly: the service would make each replace the one before.
	 */
	private function store(int $count, ?CorrectionDecision $decision): void
	{
		$now = new DateTimeImmutable('+1 minute');
		for ($i = 0; $i < $count; $i++) {
			$correction = new HolidayCorrection($this->agent, 'fixed', $this->pi->id, 'Pi', 'https://example.com', 'Reason', CorrectionVerdict::CREATED, $now);
			$item = new HolidayCorrectionItem($correction, CorrectionField::MATURE, null, true, false);
			if ($decision !== null) {
				$item->decide($decision, 'admin', null, $now);
			}
			$correction->addItem($item);
			$this->entityManager->persist($correction);
		}
		$this->entityManager->flush();
		$this->entityManager->clear();
		$this->client->loginUser($this->entityManager->getRepository(AdminUser::class)->findOneBy([]));
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	private function file(array $changes): HolidayCorrection
	{
		$payload = [
			'kind' => 'fixed',
			'id' => $this->pi->id,
			'source_url' => 'https://example.com/pi-day',
			'reason' => 'The source says so.',
			'changes' => $changes,
		];
		$result = static::getContainer()->get(CorrectionService::class)
			->submit($this->agent, AgentCorrection::fromPayload($payload), new DateTimeImmutable());
		return $result->correction;
	}

	/**
	 * @param array<string, mixed> $decision
	 * @return array<string, mixed>
	 */
	private function decide(HolidayCorrection $correction, array $decision): array
	{
		// The page's token is read from a rendered page, which also starts the session that holds it.
		$crawler = $this->client->request('GET', '/admin/corrections?status=all');
		$token = (string)$crawler->filter('[data-corrections-page]')->attr('data-csrf-token');
		$this->client->request(
			'POST',
			"/admin/corrections/{$correction->id}/decide",
			server: ['CONTENT_TYPE' => 'application/json'],
			content: (string)json_encode([...$decision, '_token' => $token])
		);
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}
}
