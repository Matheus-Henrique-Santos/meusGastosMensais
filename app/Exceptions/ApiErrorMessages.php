<?php

namespace App\Exceptions;

use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The errors raised by the framework itself (no token, missing ability, unknown record, too many
 * requests) reach the API clients in Portuguese, like the validation ones. The framework also
 * names the model class and the id in a 404, which is nobody else's business. Messages written
 * by the app go through untouched.
 */
final class ApiErrorMessages
{
    private const FRAMEWORK_MESSAGES = [
        'Unauthenticated.' => 'Token ausente, inválido ou expirado.',
        'Invalid ability provided.' => 'O token não tem a permissão exigida.',
        'This action is unauthorized.' => 'Você não tem permissão para esta ação.',
        'Too Many Attempts.' => 'Muitas requisições. Aguarde um pouco e tente de novo.',
        'Server Error' => 'Erro interno. Tente de novo em alguns minutos.',
    ];

    public static function translate(Response $response, Throwable $exception): Response
    {
        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = (array) $response->getData(true);
        $original = $payload['message'] ?? null;

        $message = match (true) {
            $exception instanceof NotFoundHttpException => self::notFound($exception),
            $exception instanceof MethodNotAllowedHttpException => 'Método não permitido neste endereço.',
            is_string($original) => self::FRAMEWORK_MESSAGES[$original] ?? null,
            default => null,
        };

        return $message === null ? $response : $response->setData(['message' => $message] + $payload);
    }

    private static function notFound(NotFoundHttpException $exception): ?string
    {
        return match (true) {
            $exception->getMessage() === '', $exception->getPrevious() instanceof RecordsNotFoundException => 'Registro não encontrado.',
            str_starts_with($exception->getMessage(), 'The route ') => 'Endereço não encontrado.',
            default => null,
        };
    }
}
