<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Mengubah semua exception pada rute API menjadi format error seragam:
 * { "message": "...", "code": "KODE_STABIL", "errors": { "field": ["..."] } }.
 */
class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        return match (true) {
            $e instanceof BusinessException => $this->respond($e->getMessage(), $e->errorCode, $e->status, $e->errors),
            $e instanceof ValidationException => $this->respond(
                'Data yang dikirim tidak valid.',
                ErrorCode::ValidationFailed,
                $e->status,
                $e->errors(),
            ),
            $e instanceof AuthenticationException => $this->respond('Silakan masuk terlebih dahulu.', ErrorCode::Unauthenticated, 401),
            $e instanceof HttpExceptionInterface => $this->fromHttpException($e),
            default => $this->respond(
                config('app.debug') ? $e->getMessage() : 'Terjadi kesalahan pada server.',
                ErrorCode::ServerError,
                500,
            ),
        };
    }

    private function fromHttpException(HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();

        [$code, $message] = match ($status) {
            401 => [ErrorCode::Unauthenticated, 'Silakan masuk terlebih dahulu.'],
            403 => [ErrorCode::Forbidden, 'Anda tidak memiliki akses untuk tindakan ini.'],
            404 => [ErrorCode::NotFound, 'Data atau alamat tidak ditemukan.'],
            405 => [ErrorCode::MethodNotAllowed, 'Metode HTTP tidak didukung untuk alamat ini.'],
            419 => [ErrorCode::CsrfTokenMismatch, 'Sesi kedaluwarsa. Muat ulang lalu coba lagi.'],
            429 => [ErrorCode::TooManyRequests, 'Terlalu banyak percobaan. Coba lagi nanti.'],
            503 => [ErrorCode::ServiceUnavailable, 'Layanan sedang tidak tersedia.'],
            default => [$status >= 500 ? ErrorCode::ServerError : ErrorCode::HttpError, 'Permintaan tidak dapat diproses.'],
        };

        return $this->respond($message, $code, $status, [], $e->getHeaders());
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @param  array<string, string|list<string>|null>  $headers
     */
    private function respond(string $message, ErrorCode $code, int $status, array $errors = [], array $headers = []): JsonResponse
    {
        $body = ['message' => $message, 'code' => $code->value];

        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return new JsonResponse($body, $status, $headers);
    }
}
