<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Tamaño de página pedido por la app, entre 1 y 100 (25 por defecto). */
    protected function perPage(Request $request, int $default = 25): int
    {
        return max(1, min(100, (int) $request->integer('per_page', $default)));
    }

    /** Clave de idempotencia: encabezado Idempotency-Key o campo idempotency_key. */
    protected function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) ($request->header('Idempotency-Key') ?? $request->input('idempotency_key', '')));

        return $key === '' ? null : mb_substr($key, 0, 100);
    }
}
