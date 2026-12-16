<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every error under /agent answers as one line of JSON - a mistyped path (404), a wrong method (405)
 * or a crash (500) - never Symfony's HTML error page, which an agent cannot use. Authentication
 * errors never get here: the firewall answers those (AgentAuthenticationResponder).
 *
 * Priority -64: after Symfony's ErrorListener has logged the exception (priority 0), before it would
 * render the HTML page (-128). Setting the response stops propagation, so the order is what keeps the
 * log entry. The message is the bare status text: a crash's details belong in the log, not in front
 * of an outside caller.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, method: 'onKernelException', priority: -64)]
class AgentErrorListener
{
	public function onKernelException(ExceptionEvent $event): void
	{
		if (preg_match('#^/agent(/|$)#', $event->getRequest()->getPathInfo()) !== 1) {
			return;
		}

		$status = Response::HTTP_INTERNAL_SERVER_ERROR;
		$headers = [];
		$exception = $event->getThrowable();
		if ($exception instanceof HttpExceptionInterface) {
			$status = $exception->getStatusCode();
			// Keeps e.g. the Allow header of a 405, which tells the caller what would work.
			$headers = $exception->getHeaders();
		}

		$event->setResponse(new JsonResponse(
			['error' => Response::$statusTexts[$status] ?? 'Error'],
			$status,
			$headers
		));
	}
}
