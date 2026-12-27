<?php

namespace App\Service;

use App\DTO\HolidayCompleteness;
use App\Entity\Category;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayError;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FixedHolidaySuggestion;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayError;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\FloatingHolidaySuggestion;
use App\Entity\Language;
use App\Entity\ReportState;
use App\Enum\Algorithm;
use App\Enum\HolidayKind;
use App\Enum\ReportKind;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

class AdminMetricsService
{
	private const array REPORT_CLASSES = [
		FixedHolidaySuggestion::class,
		FloatingHolidaySuggestion::class,
		FixedHolidayError::class,
		FloatingHolidayError::class,
	];

	private ?array $reportCounts = null;
	private ?array $translationCounts = null;
	private ?array $translationCountsByKind = null;

	public function __construct(private readonly EntityManagerInterface $entityManager)
	{
	}

	public function fixedHolidayCount(): int
	{
		return $this->entityManager->getRepository(FixedHoliday::class)
			->count(['language' => Language::DEFAULT_CODE]);
	}

	public function floatingHolidayCount(): int
	{
		return $this->entityManager->getRepository(FloatingHoliday::class)
			->count(['language' => Language::DEFAULT_CODE]);
	}

	public function tagCount(): int
	{
		return $this->entityManager->getRepository(Category::class)
			->count([]);
	}

	/**
	 * @return array<string, array{reported: int, total: int}> keyed by ReportKind value
	 */
	public function reportCounts(): array
	{
		if ($this->reportCounts !== null) {
			return $this->reportCounts;
		}
		$counts = [];
		foreach (ReportKind::cases() as $kind) {
			$repo = $this->entityManager->getRepository($kind->entityClass());
			$counts[$kind->value] = [
				'reported' => $repo->count(['reportState' => ReportState::REPORTED]),
				'total' => $repo->count([]),
			];
		}
		return $this->reportCounts = $counts;
	}

	public function reportsPendingTotal(): int
	{
		return array_sum(array_column($this->reportCounts(), 'reported'));
	}

	/**
	 * Every stored row, complete or not: what deleting the language would remove.
	 *
	 * @return array<string, int> map of language code => stored holiday names (fixed + floating)
	 */
	public function translationCountsByLanguage(): array
	{
		if ($this->translationCounts !== null) {
			return $this->translationCounts;
		}
		$counts = [];
		foreach ([FixedHoliday::class, FloatingHoliday::class] as $entityClass) {
			$rows = $this->entityManager->createQueryBuilder()
				->select('IDENTITY(h.language) AS code', 'COUNT(h.name) AS cnt')
				->from($entityClass, 'h')
				->groupBy('h.language')
				->getQuery()
				->getResult();
			foreach ($rows as $row) {
				$counts[$row['code']] = ($counts[$row['code']] ?? 0) + (int)$row['cnt'];
			}
		}
		return $this->translationCounts = $counts;
	}

	/**
	 * DQL condition for a complete name row: a name and a description. The one definition of
	 * "translated" behind the lists, the missing pages and the stats.
	 */
	public static function completeRow(string $alias): string
	{
		return sprintf('TRIM(%1$s.name) <> \'\' AND TRIM(%1$s.description) <> \'\'', $alias);
	}

	/**
	 * @return array{fixed: array<string, int>, floating: array<string, int>} per-kind map of language code => completely translated holidays
	 */
	public function translationCountsByLanguageAndKind(): array
	{
		if ($this->translationCountsByKind !== null) {
			return $this->translationCountsByKind;
		}
		$result = ['fixed' => [], 'floating' => []];
		foreach (HolidayKind::cases() as $kind) {
			$rows = $this->entityManager->createQueryBuilder()
				->select('IDENTITY(h.language) AS code', 'COUNT(h.name) AS cnt')
				->from($kind->holidayClass(), 'h')
				->where(self::completeRow('h'))
				->groupBy('h.language')
				->getQuery()
				->getResult();
			foreach ($rows as $row) {
				$result[$kind->value][$row['code']] = (int)$row['cnt'];
			}
		}
		return $this->translationCountsByKind = $result;
	}

	public function targetLanguageCount(): int
	{
		return max(0, $this->languageCount() - 1);
	}

	public function languageCount(): int
	{
		return $this->entityManager->getRepository(Language::class)->count([]);
	}

	/**
	 * What each holiday of a kind still lacks, on the fixed list only those of its month.
	 *
	 * @return array<int, HolidayCompleteness> by metadata id; every holiday with a name in any language
	 */
	public function completeness(HolidayKind $kind, ?int $month = null): array
	{
		$qb = $this->entityManager->createQueryBuilder()
			->select('m.id AS metadataId', 'IDENTITY(h.language) AS code')
			->addSelect("CASE WHEN TRIM(h.name) <> '' THEN 1 ELSE 0 END AS hasName")
			->addSelect("CASE WHEN TRIM(h.description) <> '' THEN 1 ELSE 0 END AS hasDescription")
			->from($kind->holidayClass(), 'h')
			->join('h.metadata', 'm');
		$this->limitToMonth($qb, $month);

		$rows = [];
		foreach ($qb->getQuery()->getResult() as $row) {
			$rows[(int)$row['metadataId']][$row['code']] = [(bool)$row['hasName'], (bool)$row['hasDescription']];
		}
		$targets = $this->targetLanguageCodes();
		return array_map(fn(array $byLanguage) => $this->completenessOf($byLanguage, $targets), $rows);
	}

	/**
	 * @param array<string, array{bool, bool}> $byLanguage language code => has a name, has a description
	 * @param list<string> $targets
	 */
	private function completenessOf(array $byLanguage, array $targets): HolidayCompleteness
	{
		$noName = [];
		$noDescription = [];
		$missing = [];
		foreach ($targets as $code) {
			[$hasName, $hasDescription] = $byLanguage[$code] ?? [false, false];
			if (!$hasName && !$hasDescription) {
				$missing[] = $code;
			} else if (!$hasName) {
				$noName[] = $code;
			} else if (!$hasDescription) {
				$noDescription[] = $code;
			}
		}
		return new HolidayCompleteness($byLanguage[Language::DEFAULT_CODE][1] ?? false, count($targets), $noName, $noDescription, $missing);
	}

	/** @return list<string> every language but the Polish source */
	private function targetLanguageCodes(): array
	{
		return $this->entityManager->createQueryBuilder()
			->select('l.code')
			->from(Language::class, 'l')
			->where('l.code <> :pl')
			->setParameter('pl', Language::DEFAULT_CODE)
			->orderBy('l.code', 'ASC')
			->getQuery()
			->getSingleColumnResult();
	}

	private function limitToMonth(QueryBuilder $qb, ?int $month): void
	{
		if ($month !== null) {
			$qb->andWhere('m.month = :month')
				->setParameter('month', $month);
		}
	}

	/**
	 * @return array<int, int> map of month number (1-12) => number of fixed holidays, every month present
	 */
	public function fixedCountsByMonth(): array
	{
		$rows = $this->entityManager->createQueryBuilder()
			->select('m.month AS month', 'COUNT(m.id) AS cnt')
			->from(FixedHolidayMetadata::class, 'm')
			->groupBy('m.month')
			->getQuery()
			->getResult();

		$counts = array_fill_keys(range(1, 12), 0);
		foreach ($rows as $row) {
			$counts[(int)$row['month']] = (int)$row['cnt'];
		}
		return $counts;
	}

	/**
	 * @return array<string, int> map of algorithm value => number of floating holidays, biggest first
	 */
	public function floatingCountsByAlgorithm(): array
	{
		$rows = $this->entityManager->createQueryBuilder()
			->select('m.algorithm AS algorithm', 'COUNT(m.id) AS cnt')
			->from(FloatingHolidayMetadata::class, 'm')
			->groupBy('m.algorithm')
			->getQuery()
			->getResult();

		$counts = [];
		foreach ($rows as $row) {
			$algorithm = $row['algorithm'];
			if ($algorithm instanceof Algorithm) {
				$algorithm = $algorithm->value;
			}
			$counts[(string)$algorithm] = (int)$row['cnt'];
		}
		arsort($counts);
		return $counts;
	}

	/**
	 * @return array<int, list<string>> metadata id => its tags' Polish names (the slug where there is none)
	 */
	public function tagNames(HolidayKind $kind, ?int $month = null): array
	{
		$qb = $this->entityManager->createQueryBuilder()
			->select('m.id AS metadataId', 'c.slug', 't.name')
			->from($kind->metadataClass(), 'm')
			->join('m.categories', 'c')
			->leftJoin('c.translations', 't', 'WITH', 't.language = :pl')
			->setParameter('pl', Language::DEFAULT_CODE)
			->orderBy('c.slug', 'ASC');
		$this->limitToMonth($qb, $month);

		$names = [];
		foreach ($qb->getQuery()->getResult() as $row) {
			$names[(int)$row['metadataId']][] = $row['name'] ?? $row['slug'];
		}
		return $names;
	}
}
