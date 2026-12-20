<?php

declare(strict_types=1);

namespace App\Exception;

use App\Domain\Currency\Exception\InvalidExchangeRateException;
use App\Exception\CbrRates\ParseRatesException;
use App\Exception\CbrRates\PreviousTradingDayNotFoundException;
use App\Exception\CbrRates\RateNotFoundException;
use App\Exception\CbrRates\UpstreamUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Converts any exception into the unified JSON error contract.
 *
 * Messages of 5xx errors are never exposed to the client: they may contain internal details
 * (hosts, SQL, parser output). The original exception is logged instead.
 */
readonly class ExceptionHandler
{
    private const string MESSAGE_INTERNAL_ERROR = 'Internal server error.';
    private const string MESSAGE_UPSTREAM_UNAVAILABLE = 'CBR service is unavailable.';
    private const string MESSAGE_PARSE_ERROR = 'Failed to process CBR response.';
    private const string MESSAGE_NOT_FOUND = 'Resource not found.';
    private const string MESSAGE_METHOD_NOT_ALLOWED = 'Method not allowed.';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function handleApiException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        [$httpStatus, $errorCode, $message] = $this->resolve($exception);

        if ($httpStatus >= 500) {
            $this->logger->error($exception->getMessage(), [
                'exception' => $exception,
                'method' => __METHOD__,
            ]);
        }

        $error = [
            'code' => $errorCode->value,
            'message' => $message,
        ];

        if ($exception instanceof ValidationException) {
            $error['details'] = $exception->getErrors();
        }

        // Keep headers set by HTTP exceptions, e.g. "Allow" for 405.
        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];

        $event->setResponse(new JsonResponse(['error' => $error], $httpStatus, $headers));
    }

    /**
     * Order matters: application exceptions extend Symfony HTTP exceptions
     * (e.g. RateNotFoundException extends NotFoundHttpException), so they are matched first.
     *
     * @return array{int, ErrorCode, string}
     */
    private function resolve(\Throwable $exception): array
    {
        return match (true) {
            $exception instanceof ValidationException => [400, ErrorCode::VALIDATION_ERROR, $exception->getMessage()],
            $exception instanceof RateNotFoundException,
            $exception instanceof PreviousTradingDayNotFoundException => [404, ErrorCode::RATE_NOT_FOUND, $exception->getMessage()],
            $exception instanceof UpstreamUnavailableException => [502, ErrorCode::UPSTREAM_UNAVAILABLE, self::MESSAGE_UPSTREAM_UNAVAILABLE],
            $exception instanceof ParseRatesException,
            $exception instanceof InvalidExchangeRateException => [502, ErrorCode::PARSE_ERROR, self::MESSAGE_PARSE_ERROR],
            $exception instanceof NotFoundHttpException => [404, ErrorCode::NOT_FOUND, self::MESSAGE_NOT_FOUND],
            $exception instanceof MethodNotAllowedHttpException => [405, ErrorCode::METHOD_NOT_ALLOWED, self::MESSAGE_METHOD_NOT_ALLOWED],
            $exception instanceof HttpExceptionInterface => $this->resolveHttpException($exception),
            default => [500, ErrorCode::INTERNAL_ERROR, self::MESSAGE_INTERNAL_ERROR],
        };
    }

    /**
     * Any other Symfony HTTP exception keeps its status; the message is the standard reason phrase.
     *
     * @return array{int, ErrorCode, string}
     */
    private function resolveHttpException(HttpExceptionInterface $exception): array
    {
        $status = $exception->getStatusCode();

        if ($status >= 500) {
            return [$status, ErrorCode::INTERNAL_ERROR, self::MESSAGE_INTERNAL_ERROR];
        }

        return [$status, ErrorCode::HTTP_ERROR, Response::$statusTexts[$status] ?? 'HTTP error.'];
    }
}
