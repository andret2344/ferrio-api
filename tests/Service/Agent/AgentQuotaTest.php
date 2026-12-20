<?php

namespace App\Tests\Service\Agent;

use App\DTO\AgentLimits;
use App\DTO\AgentProposal;
use App\Entity\AgentAccount;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\SubmissionVerdict;
use App\Service\Agent\AgentQuota;
use App\Service\Import\HolidayImportService;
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
 * The rolling window is checked with submissions placed at chosen times, against a fixed "now".
 */
class AgentQuotaTest extends KernelTestCase
{
	private AgentQuota $quota;
	private EntityManagerInterface $entityManager;
	private AbstractDatabaseTool $databaseTool;
	private DateTimeImmutable $now;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		self::bootKernel();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$this->databaseTool->loadFixtures([
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$this->quota = static::getContainer()->get(AgentQuota::class);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$this->now = new DateTimeImmutable('2026-12-16 12:00:00');
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testDefaultsApplyWithoutAnOverride(): void
	{
		$agent = $this->agent('dot');

		self::assertSame(AgentQuota::DEFAULT_SUBMISSIONS, $this->quota->submissionLimit($agent));
		self::assertSame(AgentQuota::DEFAULT_PENDING, $this->quota->pendingLimit($agent));
		self::assertSame(AgentQuota::DEFAULT_SUBMISSIONS, $this->quota->submissionsLeft($agent, $this->now));
		self::assertNull($this->quota->retryAfter($agent, $this->now));
	}

	public function testBelowTheLimitThereIsNoWait(): void
	{
		$agent = $this->agent('dot', 3);
		$this->submittedHoursAgo($agent, 5, 1);

		self::assertSame(1, $this->quota->submissionsLeft($agent, $this->now));
		self::assertNull($this->quota->retryAfter($agent, $this->now));
	}

	public function testAtTheLimitTheWaitEndsWhenTheOldestSubmissionLeavesTheWindow(): void
	{
		$agent = $this->agent('dot', 3);
		$this->submittedHoursAgo($agent, 11, 5, 1);

		self::assertSame(0, $this->quota->submissionsLeft($agent, $this->now));
		// The one from 11 hours ago leaves the 12-hour window in one hour.
		self::assertSame(3600, $this->quota->retryAfter($agent, $this->now));
	}

	public function testOverTheLimitTheWaitIsForEnoughToLeaveToGetBelowIt(): void
	{
		// Possible after the limit was lowered: 4 in the window against a limit of 2.
		$agent = $this->agent('dot', 2);
		$this->submittedHoursAgo($agent, 11, 10, 6, 1);

		// One more fits once only one is left in the window: when the 6-hour-old one leaves.
		self::assertSame(6 * 3600, $this->quota->retryAfter($agent, $this->now));
	}

	public function testSubmissionsOlderThanTheWindowDoNotCount(): void
	{
		$agent = $this->agent('dot', 3);
		$this->submittedHoursAgo($agent, 13, 12.5, 12.01);

		self::assertSame(3, $this->quota->submissionsLeft($agent, $this->now));
		self::assertNull($this->quota->retryAfter($agent, $this->now));
	}

	public function testOtherAgentsDoNotCount(): void
	{
		$agent = $this->agent('dot', 2);
		$other = $this->agent('other', 2);
		$this->submittedHoursAgo($other, 3, 2, 1);

		self::assertSame(2, $this->quota->submissionsLeft($agent, $this->now));
	}

	public function testOnlyAcceptedSubmissionsUseUpTheLimit(): void
	{
		$agent = $this->agent('dot', 2);
		$this->submittedWithVerdictHoursAgo($agent, SubmissionVerdict::EXISTS, 3, 2);
		$this->submittedWithVerdictHoursAgo($agent, SubmissionVerdict::REJECTED, 1);
		$this->submittedWithVerdictHoursAgo($agent, SubmissionVerdict::CREATED, 4);

		self::assertSame(1, $this->quota->submissionsLeft($agent, $this->now));
		self::assertNull($this->quota->retryAfter($agent, $this->now));
		self::assertNull($this->quota->runawayRetryAfter($agent, $this->now));
	}

	public function testRunawayBackstopCountsEveryVerdict(): void
	{
		$agent = $this->agent('dot', 1);
		$this->submittedWithVerdictHoursAgo($agent, SubmissionVerdict::EXISTS, 11, 9, 8, 7, 6, 5, 4, 3, 2, 1);

		self::assertSame(1, $this->quota->submissionsLeft($agent, $this->now));
		self::assertSame(AgentQuota::RUNAWAY_FACTOR, $this->quota->runawayLimit($agent));
		// The one from 11 hours ago leaves the window in one hour.
		self::assertSame(3600, $this->quota->runawayRetryAfter($agent, $this->now));
	}

	public function testPendingCountsOnlyTilesStillWaitingForReview(): void
	{
		$agent = $this->agent('dot');
		$import = static::getContainer()->get(HolidayImportService::class);
		$import->submit($agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com/a']));
		$import->submit($agent, AgentProposal::fromPayload(['name' => 'Dzień Psa', 'day' => 1, 'month' => 7, 'source_url' => 'https://example.com/b']));
		// Joining its own tile again adds no second pending tile.
		$import->submit($agent, AgentProposal::fromPayload(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.com/c']));
		// "exists" opens no tile at all.
		$import->submit($agent, AgentProposal::fromPayload(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => 'https://example.com/d']));
		self::assertSame(2, $this->quota->pending($agent));

		// The admin adds "Dzień Psa": its tile resolves and stops counting.
		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		$metadata = new FixedHolidayMetadata(7, 1, false, null, [], false);
		$this->entityManager->persist($metadata);
		$this->entityManager->persist(new FixedHoliday($polish, $metadata, 'Dzień Psa'));
		$this->entityManager->flush();

		self::assertSame(1, $this->quota->pending($agent));
	}

	private function agent(string $name, ?int $submissionLimit = null): AgentAccount
	{
		$agent = new AgentAccount($name, hash('sha256', $name), $this->now);
		$agent->setLimits(new AgentLimits(submissions: $submissionLimit));
		$this->entityManager->persist($agent);
		$this->entityManager->flush();
		return $agent;
	}

	private function submittedHoursAgo(AgentAccount $agent, float ...$hours): void
	{
		$this->submittedWithVerdictHoursAgo($agent, SubmissionVerdict::JOINED, ...$hours);
	}

	private function submittedWithVerdictHoursAgo(AgentAccount $agent, SubmissionVerdict $verdict, float ...$hours): void
	{
		foreach ($hours as $ago) {
			$at = $this->now->modify(sprintf('-%d seconds', (int)round($ago * 3600)));
			$this->entityManager->persist(new HolidayImportSubmission(
				$agent, null, 'Dzień Kota', 17, 2, 'https://example.com', $verdict, null, $at
			));
		}
		$this->entityManager->flush();
	}
}
