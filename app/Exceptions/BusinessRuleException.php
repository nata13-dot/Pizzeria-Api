<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Regla de negocio que impide una operación. El mensaje se muestra tal cual al
 * usuario, así que debe decir qué pasó y cómo corregirlo.
 */
class BusinessRuleException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  Datos extra para la app (ej. insumos faltantes).
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'business_rule',
        public readonly int $status = 422,
        public readonly array $details = [],
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
