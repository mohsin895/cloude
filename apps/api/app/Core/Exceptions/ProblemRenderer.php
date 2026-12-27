<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Central exception → RFC 9457 problem document mapping.
 *
 *   {
 *     "type": "https://docs.nelsis.cloud/errors/validation.failed",
 *     "title": "Validation failed", "status": 422, "code": "validation.failed",
 *     "detail": "...", "instance": "/api/v1/...", "request_id": "...", "errors": {...}
 *   }
 *
 * Internal details (messages, SQL, traces) are exposed only when APP_DEBUG=true.
 */
final class ProblemRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null; // already a response (e.g. thrown by middleware); let the framework return it
        }
        // The framework wraps some exceptions before render callbacks run; classify by the original.
        if (($e instanceof NotFoundHttpException || $e instanceof AccessDeniedHttpException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 419))
            && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        [$status, $code, $title, $detail, $extra, $headers] = self::map($e);

        $body = array_merge([
            'type' => rtrim((string) config('nelsis.api.error_docs_url', 'https://docs.nelsis.cloud/errors'), '/').'/'.$code,
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'instance' => '/'.ltrim($request->path(), '/'),
            'request_id' => $request->attributes->get('request_id'),
        ], $extra);

        if (config('app.debug') && $status >= 500) {
            $body['debug'] = ['exception' => $e::class, 'message' => $e->getMessage(), 'file' => $e->getFile().':'.$e->getLine()];
        }

        return new JsonResponse($body, $status, array_merge($headers, ['Content-Type' => 'application/problem+json']),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array{0:int,1:string,2:string,3:string,4:array<string,mixed>,5:array<string,string>} */
    private static function map(Throwable $e): array
    {
        return match (true) {
            $e instanceof ApiException => [$e->status, $e->errorCode, $e->title ?? self::titleFor($e->status), $e->getMessage(), $e->extra, []],
            $e instanceof ValidationException => [422, 'validation.failed', 'Validation failed', 'One or more fields are invalid.', ['errors' => $e->errors()], []],
            $e instanceof AuthenticationException => [401, 'auth.unauthenticated', 'Unauthenticated', 'Authentication is required.', [], []],
            $e instanceof AuthorizationException => [403, 'auth.forbidden', 'Forbidden', 'You are not allowed to perform this action.', [], []],
            $e instanceof ModelNotFoundException => [404, 'resource.not_found', 'Not found', 'The requested resource does not exist.', [], []],
            $e instanceof NotFoundHttpException => [404, 'route.not_found', 'Not found', 'No endpoint matches this path.', [], []],
            $e instanceof MethodNotAllowedHttpException => [405, 'route.method_not_allowed', 'Method not allowed', 'This endpoint does not support the request method.', [], $e->getHeaders()],
            $e instanceof ThrottleRequestsException => [429, 'rate_limited', 'Too many requests', 'Too many requests. Wait a minute and try again.', [], $e->getHeaders()],
            $e instanceof TokenMismatchException => [419, 'auth.csrf_mismatch', 'CSRF token mismatch', 'Refresh the CSRF cookie and retry.', [], []],
            $e instanceof QueryException && self::isConstraintViolation($e) => [409, 'resource.conflict', 'Conflict', 'The request conflicts with existing data or an integrity rule.', [], []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http.'.$e->getStatusCode(), self::titleFor($e->getStatusCode()), $e->getMessage() !== '' && $e->getStatusCode() < 500 ? $e->getMessage() : self::titleFor($e->getStatusCode()), [], $e->getHeaders()],
            default => [500, 'server.error', 'Internal server error', 'An unexpected error occurred. Quote the request_id when contacting support.', [], []],
        };
    }

    private static function isConstraintViolation(QueryException $e): bool
    {
        // 23xxx = integrity constraint violation class (unique, FK, check, not-null); P0001 = raised by our triggers.
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return str_starts_with($state, '23');
    }

    private static function titleFor(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }
}
