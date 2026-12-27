<?php

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Entity\Country;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayImportCandidate;
use App\Entity\Language;
use App\Enum\Algorithm;
use App\Enum\HolidayKind;
use App\Repository\FixedHolidayRepository;
use App\Service\AdminMetricsService;
use App\Service\Correction\CorrectionService;
use App\Service\Import\HolidayImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin', name: 'admin_')]
class AdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly FixedHolidayRepository $fixedHolidayRepository,
		private readonly AdminMetricsService    $metrics,
	)
	{
	}

	#[Route('/', name: 'index')]
	public function index(): Response
	{
		$languages = $this->entityManager->getRepository(Language::class)
			->findBy([], ['code' => 'ASC']);
		$fixedTotal = $this->metrics->fixedHolidayCount();
		$floatingTotal = $this->metrics->floatingHolidayCount();
		return $this->render('admin/index.html.twig', [
			'languages' => $languages,
			'fixedHolidayCount' => $fixedTotal,
			'floatingHolidayCount' => $floatingTotal,
			'tagCount' => $this->metrics->tagCount(),
			'translationCountsByKind' => $this->metrics->translationCountsByLanguageAndKind(),
			'translationTotalsByKind' => ['fixed' => $fixedTotal, 'floating' => $floatingTotal],
			'reportCounts' => $this->metrics->reportCounts(),
		]);
	}

	#[Route('/holiday/{kind<fixed|floating>}/new', name: 'holiday_new')]
	public function holidayNew(HolidayKind $kind, Request $request, HolidayImportService $importService): Response
	{
		$context = [
			...$this->formContext($kind),
			'id' => null,
			'isNew' => true,
			'selectedTagIds' => [],
			'source' => self::EMPTY_ENTRY,
			'translations' => [],
			'countryCode' => null,
			'mature' => false,
			'sourceUrlFromAgent' => null,
		];
		if ($kind === HolidayKind::FIXED) {
			$context = [...$context, ...$this->newFixedDateContext($request)];
		} else {
			$context = [...$context, ...$this->floatingContext(Algorithm::HARDCODED_DATES->value, null)];
		}

		// Each step overrides the one before: ?name=&url= is kept for links built by hand, an import
		// tile (?tile=) knows more, and a conversion (?from=&fromId=) copies a whole holiday.
		$context = $this->withQueryPrefill($context, $request);
		$context = $this->withTilePrefill($context, $kind, $request, $importService);
		$context = $this->withConversion($context, $kind, $request);

		return $this->render('admin/holiday_detail.html.twig', $context);
	}

	#[Route('/holiday/{kind<fixed|floating>}/{id<\d+>}', name: 'holiday_detail')]
	public function holidayDetail(HolidayKind $kind, int $id, CorrectionService $corrections): Response
	{
		$metadata = $this->entityManager->getRepository($kind->metadataClass())
			->find($id);
		if ($metadata === null) {
			throw $this->createNotFoundException();
		}

		$context = [
			...$this->formContext($kind),
			...$this->holidayContext($metadata),
			'id' => $id,
			'isNew' => false,
			'correctionsWaiting' => $corrections->waitingFor($kind->value, $id),
		];
		if ($metadata instanceof FixedHolidayMetadata) {
			$context['day'] = $metadata->day;
			$context['month'] = $metadata->month;
			$context['backUrl'] = $this->generateUrl('admin_create_month', ['month' => $metadata->month]);
			$context['backLabel'] = sprintf('Fixed · %s', date('F', mktime(0, 0, 0, $metadata->month, 1)));
		} else {
			$context = [...$context, ...$this->floatingContext($metadata->algorithm->value, $metadata->algorithmArgs)];
		}

		return $this->render('admin/holiday_detail.html.twig', $context);
	}

	private const array EMPTY_ENTRY = ['name' => '', 'description' => '', 'url' => '', 'ai_generated' => false];

	/**
	 * What every holiday form needs, new or stored: the languages to translate into, countries and tags.
	 *
	 * @return array<string, mixed>
	 */
	private function formContext(HolidayKind $kind): array
	{
		/** @var Language[] $languages */
		$languages = $this->entityManager->getRepository(Language::class)
			->findBy([], ['code' => 'ASC']);
		return [
			'kind' => $kind->value,
			'targets' => array_values(array_filter($languages, fn(Language $l) => $l->code !== Language::DEFAULT_CODE)),
			'countries' => $this->entityManager->getRepository(Country::class)->findAll(),
			'tags' => $this->entityManager->getRepository(Category::class)->findBy([], ['slug' => 'ASC']),
		];
	}

	/**
	 * A stored holiday's names in every language, its country, tags and mature flag.
	 *
	 * @return array<string, mixed>
	 */
	private function holidayContext(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): array
	{
		$source = self::EMPTY_ENTRY;
		$translations = [];
		foreach ($metadata->holidays as $holiday) {
			$entry = ['name' => $holiday->name, 'description' => $holiday->description, 'url' => $holiday->url ?? '', 'ai_generated' => $holiday->aiGenerated];
			if ($holiday->language->code === Language::DEFAULT_CODE) {
				$source = $entry;
			} else {
				$translations[$holiday->language->code] = $entry;
			}
		}
		return [
			'source' => $source,
			'translations' => $translations,
			'countryCode' => $metadata->country?->isoCode,
			'mature' => $metadata->matureContent,
			'selectedTagIds' => array_values(array_map(fn(Category $c) => $c->id, $metadata->categories->toArray())),
		];
	}

	/**
	 * The date a new fixed holiday starts with (?day=&month=, when valid) and the month page to go back to.
	 *
	 * @return array<string, mixed>
	 */
	private function newFixedDateContext(Request $request): array
	{
		$month = filter_var($request->query->get('month'), FILTER_VALIDATE_INT);
		$day = filter_var($request->query->get('day'), FILTER_VALIDATE_INT);
		$context = [
			'day' => '',
			'month' => '',
			'backUrl' => $this->generateUrl('admin_create'),
			'backLabel' => 'Fixed',
		];
		if ($day >= 1 && $day <= 31) {
			$context['day'] = (string)$day;
		}
		if ($month >= 1 && $month <= 12) {
			$context['month'] = (string)$month;
			$context['backUrl'] = $this->generateUrl('admin_create_month', ['month' => $month]);
		}
		return $context;
	}

	/**
	 * @param array<string, mixed>|null $algorithmArgs
	 * @return array<string, mixed>
	 */
	private function floatingContext(string $algorithm, ?array $algorithmArgs): array
	{
		return [
			'algorithm' => $algorithm,
			'algorithmArgs' => $algorithmArgs,
			'algorithms' => array_map(fn(Algorithm $a) => ['value' => $a->value, 'label' => $a->label()], Algorithm::cases()),
			'algorithmExamples' => $this->algorithmExamples(),
			'backUrl' => $this->generateUrl('admin_floating'),
			'backLabel' => 'Floating',
		];
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private function withQueryPrefill(array $context, Request $request): array
	{
		$name = trim((string)$request->query->get('name', ''));
		if ($name !== '') {
			$context['source']['name'] = mb_substr($name, 0, 255);
		}
		$url = trim((string)$request->query->get('url', ''));
		if (preg_match('#^https?://\S+$#i', $url) === 1) {
			$context['source']['url'] = $url;
		}
		return $context;
	}

	/**
	 * "Add" on an import tile: everything the tile knows, for the admin to check before saving. An
	 * agent's URL is marked unchecked; its English name is one a source gives, so not AI-generated.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private function withTilePrefill(array $context, HolidayKind $kind, Request $request, HolidayImportService $importService): array
	{
		$tileId = filter_var($request->query->get('tile'), FILTER_VALIDATE_INT);
		if ($tileId === false || $tileId <= 0) {
			return $context;
		}
		$tile = $this->entityManager->getRepository(HolidayImportCandidate::class)->find($tileId);
		if ($tile === null) {
			return $context;
		}

		$prefill = $importService->prefill($tile);
		$context['source']['name'] = mb_substr($prefill->name, 0, 255);
		if ($kind === HolidayKind::FIXED && $prefill->day !== null && $prefill->month !== null) {
			$context['day'] = (string)$prefill->day;
			$context['month'] = (string)$prefill->month;
			$context['backUrl'] = $this->generateUrl('admin_create_month', ['month' => $prefill->month]);
		}
		if ($prefill->countryCode !== null && $this->entityManager->getRepository(Country::class)->find($prefill->countryCode) !== null) {
			$context['countryCode'] = $prefill->countryCode;
		}
		if ($prefill->tagSlugs !== []) {
			$tags = $this->entityManager->getRepository(Category::class)->findBy(['slug' => $prefill->tagSlugs]);
			$context['selectedTagIds'] = array_values(array_map(fn(Category $c) => $c->id, $tags));
		}
		$targetCodes = array_map(fn(Language $l) => $l->code, $context['targets']);
		if ($prefill->nameEn !== null && in_array('en', $targetCodes, true)) {
			$context['translations']['en'] = [...self::EMPTY_ENTRY, 'name' => $prefill->nameEn];
		}
		if ($prefill->sourceUrl !== null) {
			$context['source']['url'] = $prefill->sourceUrl;
			$context['sourceUrlFromAgent'] = $prefill->sourceUrlFromAgent;
		}
		return $context;
	}

	/**
	 * Converting a holiday to the other kind (?from=&fromId=): its names, country, tags and mature flag.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private function withConversion(array $context, HolidayKind $kind, Request $request): array
	{
		$fromKind = HolidayKind::tryFrom($request->query->getString('from'));
		$fromId = filter_var($request->query->get('fromId'), FILTER_VALIDATE_INT);
		if ($fromKind === null || $fromKind === $kind || $fromId === false || $fromId <= 0) {
			return $context;
		}
		$metadata = $this->entityManager->getRepository($fromKind->metadataClass())->find($fromId);
		if ($metadata === null) {
			return $context;
		}
		return [...$context, ...$this->holidayContext($metadata)];
	}

	/**
	 * @return array<string, string>
	 */
	private function algorithmExamples(): array
	{
		$currentYear = (int)date('Y');
		$hardcodedLines = [];
		for ($y = $currentYear - 2; $y <= $currentYear; $y++) {
			$hardcodedLines[] = sprintf('  "%d": "1.1"', $y);
		}
		$hardcoded = "{\n" . implode(",\n", $hardcodedLines) . "\n}";

		return [
			'nth_day_of_week_in_month' => "{\n  \"nth\": 4,\n  \"dayOfWeek\": 4,\n  \"month\": 11\n}",
			'last_nth_day_of_week_in_month' => "{\n  \"nth\": 1,\n  \"dayOfWeek\": 1,\n  \"month\": 5\n}",
			'first_day_of_week_after_date' => "{\n  \"dayOfWeek\": 6,\n  \"month\": 5,\n  \"day\": 19,\n  \"inclusive\": true\n}",
			'last_day_of_week_before_date' => "{\n  \"dayOfWeek\": 5,\n  \"month\": 3,\n  \"day\": 20,\n  \"inclusive\": true\n}",
			'nearest_day_of_week_to_date' => "{\n  \"dayOfWeek\": 6,\n  \"month\": 6,\n  \"day\": 17\n}",
			'nth_day_then_next_day_of_week' => "{\n  \"nth\": 1,\n  \"dayOfWeek\": 1,\n  \"month\": 7,\n  \"afterDayOfWeek\": 2\n}",
			'leap_year_date' => "{\n  \"leapDay\": 29,\n  \"leapMonth\": 2,\n  \"nonLeapDay\": 1,\n  \"nonLeapMonth\": 3\n}",
			'hardcoded_dates' => $hardcoded,
			'earth_hour' => "{}",
			'easter_offset' => "{\n  \"offset\": 60\n}",
			'fixed_date_with_changes' => "{\n  \"defaultDay\": 6,\n  \"defaultMonth\": 4,\n  \"changes\": [\n    {\n      \"fromYear\": 2023,\n      \"day\": 23,\n      \"month\": 4\n    }\n  ]\n}",
		];
	}

	#[Route('/create', name: 'create')]
	public function create(): Response
	{
		return $this->redirectToRoute('admin_create_month', ['month' => (int)date('m')]);
	}

	#[Route('/create/{month<^([1-9]|1[0-2])$>}', name: 'create_month')]
	public function createMonth(int $month): Response
	{
		$fixedHolidays = $this->fixedHolidayRepository->findAllByLanguage(Language::DEFAULT_CODE, matureContent: true, month: $month);
		return $this->render('admin/create.html.twig', [
			'fixed_holidays' => $fixedHolidays,
			'month' => $month,
			'translationCounts' => $this->metrics->fixedTranslationCountsByMetadata($month),
			'targetLanguageCount' => $this->metrics->targetLanguageCount(),
			'tagCounts' => $this->metrics->fixedTagCountsByMetadata($month),
		]);
	}

	#[Route('/floating', name: 'floating')]
	public function floating(): Response
	{
		$polishHolidays = $this->entityManager->getRepository(FloatingHoliday::class)
			->createQueryBuilder('h')
			->select('h', 'm')
			->join('h.metadata', 'm')
			->leftJoin('m.country', 'c')
			->addSelect('c')
			->where('h.language = :language')
			->setParameter('language', Language::DEFAULT_CODE)
			->orderBy('m.algorithm', 'ASC')
			->addOrderBy('h.name', 'ASC')
			->getQuery()
			->getResult();
		return $this->render('admin/floating.html.twig', [
			'floating_holidays' => $polishHolidays,
			'translationCounts' => $this->metrics->floatingTranslationCountsByMetadata(),
			'targetLanguageCount' => $this->metrics->targetLanguageCount(),
			'tagCounts' => $this->metrics->floatingTagCountsByMetadata(),
		]);
	}

	#[Route('/missing/{kind<fixed|floating>}/{lang}', name: 'missing')]
	public function missing(HolidayKind $kind, string $lang): Response
	{
		$language = $this->entityManager->getRepository(Language::class)
			->find($lang);
		if ($language === null || $language->code === Language::DEFAULT_CODE) {
			throw $this->createNotFoundException();
		}

		$entityClass = $kind->holidayClass();
		$qb = $this->entityManager->getRepository($entityClass)
			->createQueryBuilder('h')
			->select('h', 'm')
			->join('h.metadata', 'm')
			->leftJoin('m.country', 'c')
			->addSelect('c')
			->leftJoin('m.categories', 'cat')
			->addSelect('cat')
			->where('h.language = :pl')
			->andWhere(sprintf(
				'm.id NOT IN (SELECT IDENTITY(t.metadata) FROM %s t WHERE t.language = :lang)',
				$entityClass,
			))
			->setParameter('pl', Language::DEFAULT_CODE)
			->setParameter('lang', $language->code);

		if ($kind === HolidayKind::FIXED) {
			$qb->orderBy('m.month', 'ASC')
				->addOrderBy('m.day', 'ASC')
				->addOrderBy('h.name', 'ASC');
		} else {
			$qb->orderBy('m.algorithm', 'ASC')
				->addOrderBy('h.name', 'ASC');
		}

		$holidays = $qb->getQuery()
			->getResult();

		return $this->render('admin/missing.html.twig', [
			'kind' => $kind->value,
			'language' => $language,
			'holidays' => $holidays,
		]);
	}
}
