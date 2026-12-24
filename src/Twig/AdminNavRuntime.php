<?php

namespace App\Twig;

use App\Entity\Language;
use App\Service\AdminMetricsService;
use App\Service\BanService;
use App\Service\Correction\CorrectionService;
use Twig\Extension\RuntimeExtensionInterface;

class AdminNavRuntime implements RuntimeExtensionInterface
{
	private ?array $data = null;

	public function __construct(
		private readonly AdminMetricsService $metrics,
		private readonly BanService          $banService,
		private readonly CorrectionService   $corrections,
	)
	{
	}

	/**
	 * @return array{reports_pending: int, counts: array<string, int>}
	 */
	public function getData(): array
	{
		return $this->data ??= [
			'reports_pending' => $this->metrics->reportsPendingTotal(),
			'counts' => $this->counts(),
		];
	}

	/**
	 * The sidebar counts by their `data-nav-count` key - the same map for the rendered page and for
	 * `AdminNavController`, which refreshes them. `new_holidays` is only in the latter: counting it
	 * matches every tile against every stored name, too slow for each page render.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array
	{
		$fixedCount = $this->metrics->fixedHolidayCount();
		$floatingCount = $this->metrics->floatingHolidayCount();
		$targetLanguages = $this->metrics->targetLanguageCount();
		$countsByKind = $this->metrics->translationCountsByLanguageAndKind();
		$fixedTranslated = $countsByKind['fixed'] ?? [];
		$floatingTranslated = $countsByKind['floating'] ?? [];
		unset($fixedTranslated[Language::DEFAULT_CODE], $floatingTranslated[Language::DEFAULT_CODE]);
		$fixedMissing = max(0, $targetLanguages * $fixedCount - array_sum($fixedTranslated));
		$floatingMissing = max(0, $targetLanguages * $floatingCount - array_sum($floatingTranslated));
		return [
			'fixed' => $fixedCount,
			'floating' => $floatingCount,
			'tags' => $this->metrics->tagCount(),
			'languages' => $this->metrics->languageCount(),
			'corrections' => count($this->corrections->waiting()),
			...array_map(fn(array $c): int => $c['reported'], $this->metrics->reportCounts()),
			'missing_translations' => $fixedMissing + $floatingMissing,
			'banned' => $this->banService->count(),
		];
	}
}
