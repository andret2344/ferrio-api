<?php

namespace App\Controller;

use App\DTO\HolidaySearchResult;
use App\Entity\Category;
use App\Entity\Country;
use App\Service\HolidaySearch;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Holiday search: the Search page (Content → Search) with its filters, and the JSON the Ctrl+K box in
 * the topbar asks while typing. Both go through HolidaySearch, so they always agree.
 */
class AdminSearchController extends AbstractController
{
	public const int PAGE_LIMIT = 100;

	public const int PALETTE_LIMIT = 8;

	private const array KINDS = ['fixed', 'floating'];

	private const array MATURE = ['hide', 'only'];

	public function __construct(
		private readonly HolidaySearch          $search,
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	#[Route('/admin/search', name: 'admin_search', methods: ['GET'])]
	public function page(Request $request): Response
	{
		$query = trim($request->query->getString('q'));
		$kind = self::oneOf($request->query->getString('kind'), self::KINDS);
		$mature = self::oneOf($request->query->getString('mature'), self::MATURE);
		$countryCode = Country::normalizeCode($request->query->getString('country'));
		$tagId = null;
		$tag = $request->query->getInt('tag');
		if ($tag > 0) {
			$tagId = $tag;
		}

		$results = [];
		if ($query !== '') {
			$results = $this->search->search($query, self::PAGE_LIMIT, $kind, $countryCode, $tagId, $mature);
		}

		return $this->render('admin/search.html.twig', [
			'query' => $query,
			'kind' => $kind,
			'mature' => $mature,
			'countryCode' => $countryCode,
			'tagId' => $tagId,
			'results' => $results,
			'limit' => self::PAGE_LIMIT,
			'countries' => $this->entityManager->getRepository(Country::class)->findBy([], ['englishName' => 'ASC']),
			'tags' => $this->entityManager->getRepository(Category::class)->findBy([], ['slug' => 'ASC']),
			'minLength' => HolidaySearch::MIN_QUERY_LENGTH,
		]);
	}

	#[Route('/admin/api/search', name: 'admin_api_search', methods: ['GET'])]
	public function palette(Request $request): JsonResponse
	{
		$query = $request->query->getString('q');
		$results = $this->search->search($query, self::PALETTE_LIMIT);

		return $this->json([
			'results' => array_map(fn(HolidaySearchResult $result) => [
				'kind' => $result->kind,
				'id' => $result->id,
				'name' => $result->name,
				'when' => $result->when,
				'country_code' => $result->countryCode,
				'country_name' => $result->countryName,
				'mature' => $result->mature,
				'match_language' => $result->matchLanguage,
				'match_field' => $result->matchField,
				'snippet' => $result->snippet,
				'url' => $this->generateUrl('admin_holiday_detail', ['kind' => $result->kind, 'id' => $result->id]),
			], $results),
			'all_url' => $this->generateUrl('admin_search', ['q' => trim($query)]),
		]);
	}

	/**
	 * @param list<string> $allowed
	 */
	private static function oneOf(string $value, array $allowed): ?string
	{
		if (in_array($value, $allowed, true)) {
			return $value;
		}
		return null;
	}
}
