<?php

namespace App\Support;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The messages of the API are written for the person ("new HttpException(409, '…')"), but Symfony replaces them with the
 * name of the status ("Unprocessable Content") outside the debug mode. Only exceptions thrown as such by the
 * application: an exception with a cause of the framework (validation…) keeps its usual answer.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION)]
final class ErrorMessageListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof HttpException || !\in_array($exception::class, [HttpException::class], true)
            || !str_starts_with($event->getRequest()->getPathInfo(), '/api/')
            || (null !== $exception->getPrevious() && str_starts_with($exception->getPrevious()::class, 'Symfony\\Component\\Validator\\'))) {
            return;
        }
        $event->setResponse(new JsonResponse(['status' => $exception->getStatusCode(), 'detail' => $exception->getMessage()], $exception->getStatusCode(), $exception->getHeaders()));
    }
}
