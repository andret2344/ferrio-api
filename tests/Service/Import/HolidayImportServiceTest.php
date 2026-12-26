<?php

namespace App\Tests\Service\Import;

use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Entity\Language;
use App\Enum\BlacklistReason;
use App\Enum\HolidayKind;
use App\Enum\ImportCandidateStatus;
use App\Service\Import\HolidayImportService;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use App\Tests\Trait\ImportTileTrait;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tiles are made directly (ImportTileTrait); how agents' proposals land on them is AgentProposal*Test's.
 * The stored Polish rows are 01.03 "Dzień Pierwszy Marca", 14.03 "Dzień Liczby Pi" and the floating
 * "Święto Ruchome" (PolishHolidayFixture).
 */
class HolidayImportServiceTest extends KernelTestCase
{
	use ImportTileTrait;

	private HolidayImportService $import;
	private EntityManagerInterface $entityManager;
	private AbstractDatabaseTool $databaseTool;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		self::bootKernel();

		$this->databaseTool = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get();
		$this->databaseTool->loadFixtures([
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);

		$this->import = static::getContainer()->get(HolidayImportService::class);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testOtherReasonNeedsAComment(): void
	{
		$candidate = self::createTile($this->entityManager, 'Dzień Kota', 3, 4);

		$this->expectException(InvalidArgumentException::class);
		$this->import->reject($candidate, BlacklistReason::OTHER, '   ');
	}

	public function testRejectMovesTheNameOntoTheBlacklist(): void
	{
		$candidate = self::createTile($this->entityManager, 'Dzień Kota', 3, 4);

		$entry = $this->import->reject($candidate, BlacklistReason::INVENTED, null);

		self::assertSame('Dzień Kota', $entry->name);
		self::assertSame([], $this->import->tiles());
	}

	public function testIgnoredDateConflictStaysIgnoredUntilANewDateArrives(): void
	{
		$candidate = self::createTile($this->entityManager, 'Dzień Pierwszy Marca', 5, 3);
		$tile = $this->import->tiles()[0];
		self::assertSame(ImportCandidateStatus::DATE_MISMATCH, $tile->status);
		self::assertSame(PolishHolidayFixture::FIXED_0301_NAME, $tile->match?->name);
		self::assertSame([['day' => 5, 'month' => 3, 'count' => 1]], $tile->conflictingDates);

		$this->import->ignoreConflicts($candidate);
		self::assertSame([], $this->import->tiles());

		// The same conflict again: still ignored.
		$candidate->addDate(5, 3);
		$this->entityManager->flush();
		self::assertSame([], $this->import->tiles());

		// A date nobody gave before is new information.
		$candidate->addDate(6, 3);
		$this->entityManager->flush();
		$tiles = $this->import->tiles();
		self::assertCount(1, $tiles);
		self::assertSame([['day' => 6, 'month' => 3, 'count' => 1]], $tiles[0]->conflictingDates);
	}

	public function testCloseNameOffersStoredHolidaysAndALinkSettlesIt(): void
	{
		self::createTile($this->entityManager, 'Dzień Liczby Pi i Matematyki', 14, 3);
		$tile = $this->import->tiles()[0];

		self::assertSame(ImportCandidateStatus::AMBIGUOUS, $tile->status);
		self::assertNotEmpty($tile->alternatives);
		$stored = $tile->alternatives[0]['candidate'];
		self::assertSame(PolishHolidayFixture::FIXED_0314_NAME, $stored->name);

		$this->import->link($tile->candidate, $stored->kind, $stored->metadataId);

		// Same date as the stored holiday, so nothing is left to decide.
		self::assertSame([], $this->import->tiles());
	}

	public function testLinkToAMissingHolidayIsRefused(): void
	{
		$candidate = self::createTile($this->entityManager, 'Dzień Kota', 3, 4);

		$this->expectException(InvalidArgumentException::class);
		$this->import->link($candidate, 'fixed', 999999);
	}

	public function testTileDisappearsOnceItsHolidayIsStored(): void
	{
		self::createTile($this->entityManager, 'Dzień Zupełnie Innego Wydarzenia', 3, 4);
		self::assertCount(1, $this->import->tiles());

		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$metadata = new FixedHolidayMetadata(4, 3, false, null, [], false);
		$this->entityManager->persist($metadata);
		$this->entityManager->persist(new FixedHoliday($polish, $metadata, 'Dzień Zupełnie Innego Wydarzenia'));
		$this->entityManager->flush();

		self::assertSame([], $this->import->tiles());
	}

	public function testASettledTileStaysSettledWhenItsHolidayIsRenamed(): void
	{
		$pi = self::createTile($this->entityManager, PolishHolidayFixture::FIXED_0314_NAME, 14, 3);
		$other = self::createTile($this->entityManager, 'Dzień Pierwszy Marca', 1, 3);
		$row = $this->entityManager->getRepository(FixedHoliday::class)->findOneBy(['name' => PolishHolidayFixture::FIXED_0314_NAME]);

		$this->import->keepSettled(HolidayKind::FIXED, $row->metadata->id);
		$row->name = 'Święto Zupełnie Inaczej Nazwane';
		$this->entityManager->flush();

		self::assertSame([], $this->import->tiles());
		self::assertSame($row->metadata->id, $pi->linkedMetadataId);
		self::assertFalse($other->isLinked(), 'A tile of another holiday is left alone');
	}

	public function testAnOpenDateConflictIsNotSettledByARename(): void
	{
		$tile = self::createTile($this->entityManager, PolishHolidayFixture::FIXED_0314_NAME, 15, 3);
		$row = $this->entityManager->getRepository(FixedHoliday::class)->findOneBy(['name' => PolishHolidayFixture::FIXED_0314_NAME]);

		$this->import->keepSettled(HolidayKind::FIXED, $row->metadata->id);

		self::assertFalse($tile->isLinked());
	}

	public function testRemoveDeletesTheTile(): void
	{
		$candidate = self::createTile($this->entityManager, 'Dzień Kota', 3, 4);

		$this->import->remove($candidate);

		self::assertSame([], $this->entityManager->getRepository(HolidayImportCandidate::class)->findAll());
	}

	public function testTilesAreInCalendarOrder(): void
	{
		self::createTile($this->entityManager, 'Dzień Kota', 20, 12);
		self::createTile($this->entityManager, 'Dzień Psa', 2, 2);
		self::createTile($this->entityManager, 'Dzień Chomika', 2, 2);

		$names = array_map(fn($tile) => $tile->candidate->name, $this->import->tiles());
		self::assertSame(['Dzień Chomika', 'Dzień Psa', 'Dzień Kota'], $names);
	}
}
