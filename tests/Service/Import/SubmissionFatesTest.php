<?php

namespace App\Tests\Service\Import;

use App\DTO\AgentProposal;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\BlacklistReason;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use App\Service\Import\HolidayImportService;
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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * HolidayImportService::fates and the submission record it reads. The stored Polish rows are 01.03
 * "Dzień Pierwszy Marca", 14.03 "Dzień Liczby Pi" and the floating "Święto Ruchome".
 */
class SubmissionFatesTest extends KernelTestCase
{
	private HolidayImportService $import;
	private EntityManagerInterface $entityManager;
	private AbstractDatabaseTool $databaseTool;
	private AgentAccount $agent;
	private AdminUser $admin;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		self::bootKernel();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$fixtures = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$this->admin = $fixtures->getReferenceRepository()->getReference(AdminUserFixture::ADMIN, AdminUser::class);
		$this->import = static::getContainer()->get(HolidayImportService::class);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$this->agent = new AgentAccount('dot', hash('sha256', 'dot'), new DateTimeImmutable());
		$this->entityManager->persist($this->agent);
		$this->entityManager->flush();
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testNoSubmissionsNoFates(): void
	{
		self::assertSame([], $this->import->fates([]));
	}

	public function testAWaitingTileIsPending(): void
	{
		$this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com']));

		self::assertSame([SubmissionFate::PENDING], array_values($this->fates()));
	}

	public function testATileResolvedInPlaceIsAdded(): void
	{
		$this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com']));
		$this->store('Dzień Kota', 17, 2);

		self::assertSame([SubmissionFate::ADDED], array_values($this->fates()));
	}

	public function testAStoredHolidayIsAddedEvenAfterItsTileIsPruned(): void
	{
		$this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com']));
		$this->store('Dzień Kota', 17, 2);
		// The next paste prunes resolved tiles; the submission must outlive its tile.
		$this->import->import('3 kwietnia - Dzień Psa', $this->admin);
		self::assertSame(['Dzień Psa'], $this->tileNames());

		self::assertSame([SubmissionFate::ADDED], array_values($this->fates()));
	}

	public function testARejectedTileIsRejected(): void
	{
		$this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com']));
		$this->import->reject($this->tile('Dzień Kota'), BlacklistReason::INVENTED, null);

		self::assertSame([SubmissionFate::REJECTED], array_values($this->fates()));
	}

	public function testARemovedTileIsRemoved(): void
	{
		$this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com']));
		$this->import->remove($this->tile('Dzień Kota'));

		self::assertSame([SubmissionFate::REMOVED], array_values($this->fates()));
	}

	public function testAnAlreadyStoredHolidayIsAddedWithoutATile(): void
	{
		$result = $this->import->submit($this->agent, AgentProposal::fromPayload(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => 'https://example.com']));

		self::assertSame(SubmissionVerdict::EXISTS, $result->verdict);
		self::assertSame([], $this->tileNames());
		self::assertSame([SubmissionFate::ADDED], array_values($this->fates()));
	}

	public function testAPasteIsRecordedAgainstTheAdminForEveryLineThatReachesATile(): void
	{
		$this->import->import("3 kwietnia - Dzień Kota\n14 marca - Dzień Liczby Pi\n3 kwietnia - Dzień Kotów", $this->admin);

		$rows = $this->entityManager->getRepository(HolidayImportSubmission::class)->findBy([], ['id' => 'ASC']);
		// The stored holiday reached no tile, so only the two cat lines are recorded.
		self::assertCount(2, $rows);
		self::assertSame([SubmissionVerdict::CREATED, SubmissionVerdict::JOINED], array_map(fn($row) => $row->verdict, $rows));
		foreach ($rows as $row) {
			self::assertSame($this->admin->id, $row->admin?->id);
			self::assertNull($row->agent);
			self::assertNull($row->sourceUrl);
			self::assertSame($this->tile('Dzień Kota')->id, $row->candidateId);
		}
	}

	/**
	 * @return array<int, SubmissionFate> the agent's fates, oldest submission first
	 */
	private function fates(): array
	{
		$submissions = $this->entityManager->getRepository(HolidayImportSubmission::class)
			->findBy(['agent' => $this->agent], ['id' => 'ASC']);
		$fates = $this->import->fates($submissions);
		$ordered = [];
		foreach ($submissions as $submission) {
			$ordered[$submission->id] = $fates[$submission->id];
		}
		return $ordered;
	}

	private function store(string $name, int $day, int $month): void
	{
		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$metadata = new FixedHolidayMetadata($month, $day, false, null, [], false);
		$this->entityManager->persist($metadata);
		$this->entityManager->persist(new FixedHoliday($polish, $metadata, $name));
		$this->entityManager->flush();
	}

	private function tile(string $name): HolidayImportCandidate
	{
		$tile = $this->entityManager->getRepository(HolidayImportCandidate::class)->findOneBy(['name' => $name]);
		self::assertInstanceOf(HolidayImportCandidate::class, $tile);
		return $tile;
	}

	/**
	 * @return list<string>
	 */
	private function tileNames(): array
	{
		return array_map(
			fn(HolidayImportCandidate $tile) => $tile->name,
			$this->entityManager->getRepository(HolidayImportCandidate::class)->findAll()
		);
	}
}
