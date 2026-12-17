<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/** Versión del catálogo: cambia con cada edición para invalidar el catálogo del POS. */
class CatalogCache
{
    public function version(): int
    {
        return (int) Cache::rememberForever('catalog:version', fn () => 1);
    }

    public function bump(): void
    {
        Cache::forever('catalog:version', $this->version() + 1);
    }

    public function remember(string $key, \Closure $callback): mixed
    {
        return Cache::remember("catalog:{$this->version()}:{$key}", now()->addHours(12), $callback);
    }
}
