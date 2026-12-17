<?php

namespace App\Services;

use App\Models\Branch;
use Carbon\CarbonImmutable;

/**
 * Hora y "fecha de negocio" de la sucursal. Todo se guarda en UTC; la fecha de
 * negocio se calcula aquí con la zona horaria de la sucursal (v1 mezclaba ambas
 * y por eso fallaban caja y compras).
 */
class BusinessClock
{
    /** @var array<int, string> */
    private array $timezones = [];

    public function timezone(int $branchId): string
    {
        return $this->timezones[$branchId] ??= (string) (Branch::whereKey($branchId)->value('timezone') ?: 'America/Mexico_City');
    }

    public function now(int $branchId): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone($branchId));
    }

    public function today(int $branchId): string
    {
        return $this->now($branchId)->toDateString();
    }

    /** Rango UTC [inicio, fin) de una fecha local de la sucursal. */
    public function utcRangeFor(int $branchId, string $fromDate, ?string $toDate = null): array
    {
        $tz = $this->timezone($branchId);
        $start = CarbonImmutable::parse($fromDate, $tz)->startOfDay()->utc();
        $end = CarbonImmutable::parse($toDate ?? $fromDate, $tz)->addDay()->startOfDay()->utc();

        return [$start, $end];
    }

    /** Convierte una fecha/hora local que manda la app (sin zona) a UTC. */
    public function localToUtc(int $branchId, string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, $this->timezone($branchId))->utc();
    }
}
