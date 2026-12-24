<?php

namespace App\Controller\Admin;

use App\Service\Import\HolidayImportService;
use App\Twig\AdminNavRuntime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Every sidebar count at once, for `assets/sidebarCounts.ts` to refresh the badges without a reload.
 */
class AdminNavController extends AbstractController
{
	#[Route('/admin/api/nav-counts', name: 'admin_api_nav_counts', methods: ['GET'])]
	public function counts(Request $request, AdminNavRuntime $nav, HolidayImportService $importService): JsonResponse
	{
		// Every page asks for this in the background; holding the session lock would delay the admin's next click.
		$request->getSession()->save();
		return $this->json([
			'counts' => [
				...$nav->counts(),
				'new_holidays' => $importService->openCount(),
			],
		]);
	}
}
