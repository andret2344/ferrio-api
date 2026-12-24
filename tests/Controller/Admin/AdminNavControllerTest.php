<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\FixedHoliday;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use App\Tests\Trait\ImportTileTrait;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class AdminNavControllerTest extends WebTestCase
{
	use ImportTileTrait;

	private const string URL = '/admin/api/nav-counts';

	private KernelBrowser $client;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		static::getContainer()->get(DatabaseToolCollection::class)->get()->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
	}

	public function testNeedsALogin(): void
	{
		$this->client->request('GET', self::URL);

		self::assertResponseStatusCodeSame(302);
	}

	public function testCountsOnlyTheTilesThatNeedADecision(): void
	{
		$this->logIn();
		self::assertSame(0, $this->counts()['new_holidays']);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		self::createTile($entityManager, 'Dzień Zupełnie Innego Wydarzenia', 3, 4);
		$settled = self::createTile($entityManager, 'Festiwal Latających Dywanów', 5, 6);
		self::assertSame(2, $this->counts()['new_holidays']);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$holiday = $entityManager->getRepository(FixedHoliday::class)->findOneBy(['language' => 'pl'])->metadata;
		$settled = $entityManager->find($settled::class, $settled->id);
		$settled->link('fixed', $holiday->id);
		$settled->ignorePairs([$settled::datePair($holiday->day, $holiday->month, 5, 6)]);
		$entityManager->flush();
		self::assertSame(1, $this->counts()['new_holidays'], 'A settled tile stays stored, but is not counted');
	}

	/**
	 * The script fills the badges by key, so a badge or warning whose key the endpoint lacks would silently never change.
	 */
	public function testEveryBadgeAndWarningOfTheSidebarIsAnswered(): void
	{
		$this->logIn();
		$counts = $this->counts();

		$sidebar = $this->client->request('GET', '/admin/')->filter('.admin-sidebar');

		self::assertResponseIsSuccessful();
		self::assertSame(self::URL, $sidebar->attr('data-counts-url'));
		$badges = $sidebar->filter('[data-nav-count]')->each(fn(Crawler $badge) => (string)$badge->attr('data-nav-count'));
		self::assertEqualsCanonicalizing(array_keys($counts), $badges);
		$sidebar->filter('[data-nav-count]')->each(function (Crawler $badge) use ($counts): void {
			$key = (string)$badge->attr('data-nav-count');
			if ($key !== 'new_holidays') {
				self::assertSame(number_format($counts[$key], 0, '.', ' '), trim($badge->text()), $key);
			}
		});
		self::assertSame(sprintf('Fixed (%d)', $counts['fixed']), $sidebar->filter('[data-nav-title="Fixed"]')->attr('title'));
		$warnings = $sidebar->filter('[data-nav-warning]')->each(fn(Crawler $icon) => explode(' ', (string)$icon->attr('data-nav-warning')));
		self::assertSame([], array_diff(array_merge(...$warnings), array_keys($counts)));
		$inbox = $sidebar->filter('[data-nav-warning]')->first()->closest('.sidebar-group');
		self::assertNotNull($inbox);
		self::assertEqualsCanonicalizing(
			$inbox->filter('[data-nav-count]')->each(fn(Crawler $badge) => (string)$badge->attr('data-nav-count')),
			$warnings[0],
			'The Inbox warning stands for every count in its group'
		);
		self::assertCount(1, $sidebar->filter('[data-nav-count="new_holidays"][hidden]'), 'Unknown until the script asks');
	}

	private function logIn(): void
	{
		$this->client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->getRepository(AdminUser::class)->findOneBy([]));
	}

	/**
	 * @return array<string, int>
	 */
	private function counts(): array
	{
		$this->client->request('GET', self::URL);
		self::assertResponseIsSuccessful();
		return json_decode((string)$this->client->getResponse()->getContent(), true)['counts'];
	}
}
