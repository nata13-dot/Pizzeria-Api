<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Convierte cualquier error en una respuesta JSON con un mensaje en español
 * que el usuario entienda. Nunca expone detalles técnicos: esos quedan en el log.
 *
 * Formato: { message, code, errors?, details? }
 */
class ApiErrorRenderer
{
    public function render(Throwable $e, Request $request): JsonResponse
    {
        return match (true) {
            $e instanceof BusinessRuleException => $this->json(
                $e->getMessage(), $e->errorCode, $e->status,
                $e->field ? ['errors' => [$e->field => [$e->getMessage()]]] : [],
                $e->details,
            ),
            $e instanceof ValidationException => $this->json(
                'Revisa los datos marcados.', 'validation', 422, ['errors' => $e->errors()],
            ),
            $e instanceof AuthenticationException => $this->json(
                'Tu sesión terminó. Vuelve a iniciar sesión.', 'unauthenticated', 401,
            ),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => $this->json(
                'No tienes permiso para hacer esto. Pide ayuda a un administrador.', 'forbidden', 403,
            ),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => $this->json(
                'No encontramos lo que buscas. Puede que se haya eliminado; actualiza la pantalla.', 'not_found', 404,
            ),
            $e instanceof MethodNotAllowedHttpException => $this->json(
                'Esta acción no está disponible.', 'method_not_allowed', 405,
            ),
            $e instanceof ThrottleRequestsException => $this->json(
                'Demasiados intentos seguidos. Espera un minuto y vuelve a intentar.', 'too_many_attempts', 429,
            ),
            $e instanceof QueryException => $this->database($e),
            $e instanceof HttpExceptionInterface => $this->json(
                $e->getStatusCode() < 500 && $e->getMessage() !== '' ? $e->getMessage() : $this->genericMessage(),
                'http_error', $e->getStatusCode(),
            ),
            default => $this->json($this->genericMessage(), 'server_error', 500),
        };
    }

    private function database(QueryException $e): JsonResponse
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return match ($driverCode) {
            1062 => $this->json('Ya existe un registro con esos datos. Revisa que no esté repetido.', 'duplicate', 409),
            1451 => $this->json('No se puede eliminar porque ya se usa en otros registros. Desactívalo en su lugar.', 'in_use', 409),
            1452 => $this->json('Uno de los datos elegidos ya no existe. Actualiza la pantalla e inténtalo de nuevo.', 'missing_reference', 422),
            4025 => $this->json('Los datos no cumplen las reglas del negocio. Revisa cantidades y precios.', 'constraint', 422),
            1205, 1213 => $this->json('El sistema estaba ocupado con otra operación. Intenta de nuevo.', 'busy', 503),
            default => $this->json($this->genericMessage(), 'server_error', 500),
        };
    }

    private function genericMessage(): string
    {
        return 'Algo salió mal en el servidor. Intenta de nuevo; si vuelve a pasar, avisa al administrador.';
    }

    private function json(string $message, string $code, int $status, array $extra = [], array $details = []): JsonResponse
    {
        $body = ['message' => $message, 'code' => $code] + $extra;
        if ($details !== []) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $status);
    }
}
