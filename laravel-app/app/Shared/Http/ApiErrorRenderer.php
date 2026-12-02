<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

final class ApiErrorRenderer
{
    public static function render(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof ApiException => self::make($e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers),
            $e instanceof ValidationException => self::make(422, 'VALIDATION_ERROR', 'البيانات المرسلة غير صالحة.', $e->errors()),
            $e instanceof AuthenticationException => self::make(401, 'UNAUTHENTICATED', 'يجب تسجيل الدخول (رمز JWT مفقود أو غير صالح أو منتهي).', [], ['WWW-Authenticate' => 'Bearer']),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => self::make(403, 'FORBIDDEN', 'ليست لديك صلاحية لتنفيذ هذه العملية.'),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::make(404, 'NOT_FOUND', 'المورد المطلوب غير موجود.'),
            $e instanceof MethodNotAllowedHttpException => self::make(405, 'METHOD_NOT_ALLOWED', 'طريقة الطلب غير مسموحة لهذا المسار.', [], $e->getHeaders()),
            $e instanceof TooManyRequestsHttpException => self::make(429, 'TOO_MANY_REQUESTS', 'عدد كبير من المحاولات. انتظر قليلاً ثم أعد المحاولة.', [], $e->getHeaders()),
            $e instanceof HttpExceptionInterface => self::make($e->getStatusCode(), 'HTTP_'.$e->getStatusCode(), $e->getMessage() ?: 'خطأ في الطلب.', [], $e->getHeaders()),
            default => self::make(500, 'INTERNAL_ERROR', 'حدث خطأ غير متوقع في الخادم.'),
        };
    }

    private static function make(int $status, string $code, string $message, array $details = [], array $headers = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }
}
