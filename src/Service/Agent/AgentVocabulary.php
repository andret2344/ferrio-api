<?php

namespace App\Service\Agent;

use App\Entity\Category;
use App\Entity\Country;
use App\Entity\Language;
use App\Enum\Algorithm;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/**
 * The words an agent may use in a proposal - country codes and tag slugs that exist in Ferrio - and the
 * style rules its descriptions follow. One place answers both `GET /agent/vocabulary` and the check that
 * refuses a proposal naming a country or a tag outside it, so the two can never disagree.
 */
class AgentVocabulary
{
	private readonly string $promptDir;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		?string                                 $promptDir = null,
	)
	{
		$this->promptDir = $promptDir ?? dirname(__DIR__, 3) . '/config/prompts';
	}

	/**
	 * @return array<string, mixed> snake_case, as the agent reads it
	 */
	public function toArray(): array
	{
		$countries = [];
		foreach ($this->countries() as $country) {
			$countries[] = ['code' => $country->isoCode, 'name' => $country->englishName];
		}
		$tags = [];
		foreach ($this->tags() as $tag) {
			$tags[] = ['slug' => $tag->slug, 'name' => $tag->nameFor(Language::DEFAULT_CODE) ?? $tag->slug];
		}
		$languages = [];
		foreach ($this->entityManager->getRepository(Language::class)->findBy([], ['code' => 'ASC']) as $language) {
			$languages[] = ['code' => $language->code, 'name' => $language->name];
		}
		$algorithms = array_map(
			// An object even without args: the agent copies the example as it is, and args must be an object.
			fn(Algorithm $algorithm) => ['value' => $algorithm->value, 'label' => $algorithm->label(), 'example_args' => (object)$algorithm->exampleArgs()],
			Algorithm::cases()
		);
		return [
			'countries' => $countries,
			'tags' => $tags,
			'languages' => $languages,
			'algorithms' => $algorithms,
			'description_style' => [
				'pl' => $this->style('description_style_pl'),
				'en' => $this->style('description_style'),
			],
		];
	}

	public function hasCountry(string $code): bool
	{
		return $this->entityManager->getRepository(Country::class)->find($code) !== null;
	}

	/**
	 * @param list<string> $slugs
	 * @return list<string> the slugs no tag has
	 */
	public function unknownTags(array $slugs): array
	{
		if ($slugs === []) {
			return [];
		}
		$known = array_map(
			fn(Category $tag) => $tag->slug,
			$this->entityManager->getRepository(Category::class)->findBy(['slug' => $slugs])
		);
		return array_values(array_diff($slugs, $known));
	}

	/**
	 * @return list<Country>
	 */
	private function countries(): array
	{
		return $this->entityManager->getRepository(Country::class)->findBy([], ['isoCode' => 'ASC']);
	}

	/**
	 * @return list<Category>
	 */
	private function tags(): array
	{
		return $this->entityManager->getRepository(Category::class)->findBy([], ['slug' => 'ASC']);
	}

	private function style(string $name): string
	{
		$path = $this->promptDir . '/' . $name . '.txt';
		$text = file_get_contents($path);
		if ($text === false) {
			throw new RuntimeException(sprintf('Prompt file not found: %s', $path));
		}
		return rtrim($text);
	}
}
