<?php

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Entity\Country;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\Language;
use App\Enum\Algorithm;
use App\Enum\HolidayKind;
use App\Handler\CountryLookupTrait;
use App\Http\InvalidPayload;
use App\Http\JsonBody;
use App\Service\AlgorithmResolver;
use App\Service\Correction\HolidayState;
use App\Service\HolidayRemover;
use App\Service\Import\HolidayImportService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/api', name: 'admin_api_')]
class AdminApiController extends AbstractController
{
	use CountryLookupTrait;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayImportService   $importService,
		private readonly AlgorithmResolver      $algorithmResolver,
	)
	{
	}

	#[Route('/holiday/{kind<fixed|floating>}', name: 'holiday_create', methods: ['POST'])]
	public function createHoliday(Request $request, HolidayKind $kind): JsonResponse
	{
		$data = JsonBody::of($request);
		$refused = $this->refuse($data);
		if ($refused !== null) {
			return $refused;
		}
		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		if ($polish === null) {
			return $this->errors(['Polish language row missing.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
		try {
			$form = $this->form($kind, $data);
		} catch (InvalidPayload $invalid) {
			return $this->errors($invalid->errors);
		}

		if ($kind === HolidayKind::FIXED) {
			$metadata = new FixedHolidayMetadata($form['date']['month'], $form['date']['day'], false, null, [], false);
		} else {
			$metadata = new FloatingHolidayMetadata(false, null, [], null, '[]', false, $form['algorithm']['algorithm'], $form['algorithm']['args']);
		}
		$this->write($kind, $metadata, $polish, $form);

		return new JsonResponse([
			'success' => true,
			'id' => $metadata->id,
			'redirect' => $this->generateUrl('admin_holiday_detail', ['kind' => $kind->value, 'id' => $metadata->id]),
		]);
	}

	#[Route('/holiday/{kind<fixed|floating>}/{id<\d+>}', name: 'holiday_save', methods: ['POST'])]
	public function saveHoliday(Request $request, HolidayKind $kind, int $id): JsonResponse
	{
		$data = JsonBody::of($request);
		$refused = $this->refuse($data);
		if ($refused !== null) {
			return $refused;
		}
		$metadata = $this->entityManager->getRepository($kind->metadataClass())->find($id);
		if ($metadata === null) {
			return $this->errors(['Holiday not found.'], Response::HTTP_NOT_FOUND);
		}
		$polish = $this->entityManager->getRepository(Language::class)->find(Language::DEFAULT_CODE);
		if ($polish === null) {
			return $this->errors(['Polish language row missing.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
		try {
			$form = $this->form($kind, $data);
		} catch (InvalidPayload $invalid) {
			return $this->errors($invalid->errors);
		}

		if (self::changesIdentity($metadata, $form)) {
			$this->importService->keepSettled($kind, $id);
		}
		$this->write($kind, $metadata, $polish, $form);

		return new JsonResponse(['success' => true]);
	}

	/**
	 * Whether the form changes what import tiles recognise the holiday by: its Polish name or its country.
	 *
	 * @param array<string, mixed> $form from form()
	 */
	private static function changesIdentity(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, array $form): bool
	{
		return HolidayState::polishName($metadata) !== $form['source']['name']
			|| $metadata->country?->isoCode !== $form['country']?->isoCode;
	}

	/**
	 * A body that is no JSON object, or one without the form's CSRF token.
	 *
	 * @param array<mixed>|null $data
	 */
	private function refuse(?array $data): ?JsonResponse
	{
		if ($data === null) {
			return $this->errors(['Invalid JSON body.']);
		}
		if (!$this->isCsrfTokenValid('holiday_save', (string)($data['_token'] ?? ''))) {
			return $this->errors(['Invalid CSRF token.']);
		}
		return null;
	}

	/**
	 * @param list<string> $errors
	 */
	private function errors(array $errors, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
	{
		return new JsonResponse(['success' => false, 'errors' => $errors], $status);
	}

	/**
	 * The whole form, checked before anything is changed: the Polish source, the date or algorithm,
	 * country, mature flag, tags and the translations.
	 *
	 * @param array<mixed> $data
	 * @return array{source: array{name: string, description: ?string, url: string, ai_generated: bool}, date: array{day: int, month: int}|null, algorithm: array{algorithm: Algorithm, args: array<string, mixed>}|null, country: ?Country, mature: bool, tags: list<Category>, translations: array<string, array{language: Language, name: string, description: ?string, url: string, ai_generated: bool}>}
	 * @throws InvalidPayload
	 */
	private function form(HolidayKind $kind, array $data): array
	{
		$source = $data['source'] ?? null;
		if (!is_array($source)) {
			throw InvalidPayload::because('Missing source payload.');
		}
		$sourceEntry = self::entry($source);
		if ($sourceEntry['name'] === '') {
			throw InvalidPayload::because('Source name (Polish) cannot be empty.');
		}
		$meta = $data['metadata'] ?? [];
		$date = null;
		$algorithm = null;
		if ($kind === HolidayKind::FIXED) {
			$date = self::date($meta);
		} else {
			$algorithm = $this->algorithm($meta);
		}
		return [
			'source' => $sourceEntry,
			'date' => $date,
			'algorithm' => $algorithm,
			'country' => $this->getCountry($meta['country'] ?? null),
			'mature' => !empty($meta['mature']),
			'tags' => $this->tags($meta['tags'] ?? []),
			'translations' => $this->translations($data['translations'] ?? []),
		];
	}

	/**
	 * @param array<mixed> $raw
	 * @return array{name: string, description: ?string, url: string, ai_generated: bool}
	 */
	private static function entry(array $raw): array
	{
		$description = $raw['description'] ?? null;
		if ($description !== null) {
			$description = (string)$description;
		}
		return [
			'name' => trim((string)($raw['name'] ?? '')),
			'description' => $description,
			'url' => trim((string)($raw['url'] ?? '')),
			'ai_generated' => !empty($raw['ai_generated']),
		];
	}

	/**
	 * @param array<mixed> $meta
	 * @return array{day: int, month: int}
	 * @throws InvalidPayload
	 */
	private static function date(array $meta): array
	{
		$month = filter_var($meta['month'] ?? null, FILTER_VALIDATE_INT);
		$day = filter_var($meta['day'] ?? null, FILTER_VALIDATE_INT);
		if ($month === false || $month < 1 || $month > 12) {
			throw InvalidPayload::because('Month must be between 1 and 12.');
		}
		if ($day === false || $day < 1 || $day > 31) {
			throw InvalidPayload::because('Day must be between 1 and 31.');
		}
		return ['day' => $day, 'month' => $month];
	}

	/**
	 * The algorithm and its args, sent as the JSON text the admin typed. They must give a date; blank
	 * ones are empty args for an algorithm that takes none.
	 *
	 * @param array<mixed> $meta
	 * @return array{algorithm: Algorithm, args: array<string, mixed>}
	 * @throws InvalidPayload
	 */
	private function algorithm(array $meta): array
	{
		$algorithm = Algorithm::tryFrom((string)($meta['algorithm'] ?? ''));
		if ($algorithm === null) {
			throw InvalidPayload::because('Invalid algorithm.');
		}
		$rawArgs = $meta['algorithm_args'] ?? null;
		if ($rawArgs === null || (is_string($rawArgs) && trim($rawArgs) === '')) {
			if ($algorithm->takesArgs()) {
				throw InvalidPayload::because('Algorithm args are required for this algorithm.');
			}
			return ['algorithm' => $algorithm, 'args' => []];
		}
		if (!is_string($rawArgs)) {
			throw InvalidPayload::because('Algorithm args must be sent as a raw JSON string.');
		}
		// Decoded to an array, `{}` and `[]` look the same; only the first is an object.
		if (!json_decode($rawArgs) instanceof stdClass) {
			throw InvalidPayload::because('Algorithm args must be a JSON object.');
		}
		$args = json_decode($rawArgs, true);
		$errors = $this->algorithmResolver->argsErrors($algorithm, $args);
		if ($errors !== []) {
			throw new InvalidPayload(array_map(fn(string $error) => sprintf('Algorithm args: %s.', $error), $errors));
		}
		return ['algorithm' => $algorithm, 'args' => $args];
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<Category>
	 */
	private function tags(array $ids): array
	{
		$tagIds = array_map('intval', $ids)
			|> (fn(array $all) => array_filter($all, fn(int $id) => $id > 0))
			|> array_values(...);
		if ($tagIds === []) {
			return [];
		}
		return $this->entityManager->getRepository(Category::class)->findBy(['id' => $tagIds]);
	}

	/**
	 * Every translation keyed by language code; all the bad ones are reported together.
	 *
	 * @return array<string, array{language: Language, name: string, description: ?string, url: string, ai_generated: bool}>
	 * @throws InvalidPayload
	 */
	private function translations(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$languages = $this->entityManager->getRepository(Language::class);
		$translations = [];
		$errors = [];
		foreach ($raw as $code => $entry) {
			if (!is_string($code) || $code === Language::DEFAULT_CODE) {
				$errors[] = sprintf('Invalid language code "%s".', (string)$code);
				continue;
			}
			if (!is_array($entry)) {
				$errors[] = sprintf('Invalid payload for language "%s".', $code);
				continue;
			}
			$language = $languages->find($code);
			if ($language === null) {
				$errors[] = sprintf('Unknown language "%s".', $code);
				continue;
			}
			$translations[$code] = ['language' => $language, ...self::entry($entry)];
		}
		if ($errors !== []) {
			throw new InvalidPayload($errors);
		}
		return $translations;
	}

	/**
	 * Stores a checked form: the metadata, the Polish row, and each translation - one emptied of both
	 * name and description is removed.
	 *
	 * @param array<string, mixed> $form from form()
	 */
	private function write(HolidayKind $kind, FixedHolidayMetadata|FloatingHolidayMetadata $metadata, Language $polish, array $form): void
	{
		if ($metadata instanceof FixedHolidayMetadata) {
			$metadata->day = $form['date']['day'];
			$metadata->month = $form['date']['month'];
		} else {
			$metadata->algorithm = $form['algorithm']['algorithm'];
			$metadata->algorithmArgs = $form['algorithm']['args'];
		}
		$metadata->country = $form['country'];
		$metadata->matureContent = $form['mature'];
		$metadata->categories = new ArrayCollection($form['tags']);
		$this->entityManager->persist($metadata);

		$rows = [];
		foreach ($metadata->holidays as $holiday) {
			$rows[$holiday->language->code] = $holiday;
		}
		$this->writeName($kind, $metadata, $polish, $rows[Language::DEFAULT_CODE] ?? null, $form['source']);
		foreach ($form['translations'] as $code => $entry) {
			$row = $rows[$code] ?? null;
			if ($entry['name'] === '' && (string)$entry['description'] === '') {
				if ($row !== null) {
					$this->entityManager->remove($row);
				}
				continue;
			}
			$this->writeName($kind, $metadata, $entry['language'], $row, $entry);
		}
		$this->entityManager->flush();
	}

	/**
	 * @param array{name: string, description: ?string, url: string, ai_generated: bool} $entry
	 */
	private function writeName(
		HolidayKind                                  $kind,
		FixedHolidayMetadata|FloatingHolidayMetadata $metadata,
		Language                                     $language,
		FixedHoliday|FloatingHoliday|null            $row,
		array                                        $entry
	): void
	{
		if ($row === null) {
			$row = $kind->newHoliday($language, $metadata, $entry['name'], $entry['description'], $entry['url']);
		} else {
			$row->name = $entry['name'];
			$row->description = $entry['description'];
			$row->url = $entry['url'];
		}
		$row->aiGenerated = $entry['ai_generated'];
		$this->entityManager->persist($row);
	}

	#[Route('/holiday/{kind<fixed|floating>}/{id<\d+>}/delete', name: 'holiday_delete', methods: ['POST'])]
	public function deleteHoliday(Request $request, HolidayKind $kind, int $id, HolidayRemover $remover): JsonResponse
	{
		$data = JsonBody::of($request);
		if ($data === null) {
			return new JsonResponse(['success' => false, 'errors' => ['Invalid JSON body.']], Response::HTTP_BAD_REQUEST);
		}
		if (!$this->isCsrfTokenValid('holiday_save', (string)($data['_token'] ?? ''))) {
			return new JsonResponse(['success' => false, 'errors' => ['Invalid CSRF token.']], Response::HTTP_BAD_REQUEST);
		}

		$metadataClass = $kind->metadataClass();
		$metadata = $this->entityManager->getRepository($metadataClass)
			->find($id);
		if ($metadata === null) {
			return new JsonResponse(['success' => false, 'errors' => ['Holiday not found.']], Response::HTTP_NOT_FOUND);
		}

		$remover->remove($metadata);

		return new JsonResponse(['success' => true]);
	}
}
