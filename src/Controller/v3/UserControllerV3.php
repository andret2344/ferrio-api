<?php

namespace App\Controller\v3;

use App\Attribute\FirebaseAuth;
use App\DTO\FixedReportDTO;
use App\DTO\FixedSuggestionDTO;
use App\DTO\FloatingReportDTO;
use App\DTO\FloatingSuggestionDTO;
use App\Handler\HolidayNotFoundException;
use App\Handler\ReportHandlerInterface;
use App\Http\JsonBody;
use App\Service\BanService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/v3/users', name: 'v3_users_')]
class UserControllerV3 extends AbstractController
{
	/** @var ReportHandlerInterface[] */
	private array $handlers;

	/** @var array<string, array<string, class-string>> */
	private array $dtoMap;

	public function __construct(
		private readonly BanService          $banService,
		private readonly SerializerInterface $serializer,
		private readonly ValidatorInterface  $validator,
		#[Target('reports')]
		private readonly LoggerInterface     $reportsLogger,
		ReportHandlerInterface               $floatingSuggestionHandler,
		ReportHandlerInterface               $floatingErrorHandler,
		ReportHandlerInterface               $fixedSuggestionHandler,
		ReportHandlerInterface               $fixedErrorHandler,
	)
	{
		$this->handlers = [
			'suggestion' => [
				'floating' => $floatingSuggestionHandler,
				'fixed' => $fixedSuggestionHandler,
			],
			'error' => [
				'floating' => $floatingErrorHandler,
				'fixed' => $fixedErrorHandler,
			],
		];

		$this->dtoMap = [
			'suggestion' => [
				'floating' => FloatingSuggestionDTO::class,
				'fixed' => FixedSuggestionDTO::class,
			],
			'error' => [
				'floating' => FloatingReportDTO::class,
				'fixed' => FixedReportDTO::class,
			],
		];
	}

	#[FirebaseAuth]
	#[Route('/reports', name: 'reports', methods: ['GET', 'POST'])]
	public function handle(Request $request): JsonResponse
	{
		$userId = $this->getUser()
		               ->getUserIdentifier();
		$banInfo = $this->banService->getBanInfo($userId);
		if ($banInfo) {
			$this->reportsLogger->info('Report rejected: user banned', [
				'user_id' => $userId,
				'report_type' => $request->query->getString('reportType'),
				'holiday_type' => $request->query->getString('holidayType'),
				'reason' => $banInfo->reason
			]);
			return new JsonResponse(['reason' => $banInfo->reason], Response::HTTP_FORBIDDEN);
		}

		$reportType = $request->query->getString('reportType');
		$holidayType = $request->query->getString('holidayType');

		$handler = $this->handlers[$reportType][$holidayType] ?? null;
		if (!$handler) {
			throw new BadRequestHttpException('Invalid reportType or holidayType');
		}

		if ($request->isMethod('GET')) {
			return $this->json($handler->list($userId));
		}

		$dtoClass = $this->dtoMap[$reportType][$holidayType] ?? null;
		if (!$dtoClass) {
			throw new BadRequestHttpException('Invalid reportType or holidayType');
		}
		$data = JsonBody::of($request);
		if ($data === null) {
			return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
		}
		$data['user_id'] = $userId;
		$dto = $this->serializer->denormalize($data, $dtoClass);
		$violations = $this->validator->validate($dto);
		if ($violations->count() > 0) {
			$errors = [];
			foreach ($violations as $violation) {
				$errors[] = [
					'property' => $violation->getPropertyPath(),
					'message' => $violation->getMessage(),
				];
			}
			$this->reportsLogger->info('Report rejected: validation failed', [
				'user_id' => $userId,
				'report_type' => $reportType,
				'holiday_type' => $holidayType,
				'errors' => $errors
			]);
			return new JsonResponse(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$handler->create($userId, $dto);
		} catch (HolidayNotFoundException) {
			// The code, not the bare status, is what tells clients to refresh their cached calendar.
			return new JsonResponse(['error' => 'holiday_not_found'], Response::HTTP_NOT_FOUND);
		}
		return $this->json(null, Response::HTTP_CREATED);
	}
}
