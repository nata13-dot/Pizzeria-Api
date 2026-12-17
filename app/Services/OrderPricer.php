<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Combo;
use App\Models\ComboItem;
use App\Models\Flavor;
use App\Models\FlavorRecipeItem;
use App\Models\ProductSize;
use App\Models\SizeExtra;
use App\Models\SizeExtraRecipeItem;
use App\Models\SizeRecipeItem;
use App\Support\Dec;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Calcula precios e insumos de un carrito con los datos actuales del
 * catálogo. La app solo dice QUÉ se pidió; el precio lo pone el servidor.
 *
 * Reglas:
 *  - Mitad y mitad: tamaño que lo permite + 2 sabores o más → precio fijo de la
 *    sucursal (igual para cualquier tamaño, como en la v1). Cada sabor gasta su
 *    parte (1/n) de sus ingredientes propios.
 *  - Sin mitad y mitad (ej. alitas): el precio incluye included_flavors sabores
 *    (24 alitas = 3); cada sabor de más cuesta extra_flavor_price.
 *  - Paquetes: precio fijo; cada pieza sigue las reglas de sabores de su tamaño
 *    y cobra aparte lo de arriba (ej. alitas de dos sabores en el tricombo) y sus extras.
 *  - Un producto sin receta completa no se puede vender.
 */
class OrderPricer
{
    /** @var Collection<int, ProductSize> */
    private Collection $sizes;

    /** @var Collection<int, Flavor> */
    private Collection $flavors;

    /** @var Collection<int, SizeExtra> */
    private Collection $sizeExtras;

    /** @var array<int, list<SizeRecipeItem>> */
    private array $baseItems = [];

    /** @var array<string, list<FlavorRecipeItem>> "flavor:size" */
    private array $flavorItems = [];

    /** @var array<int, list<SizeExtraRecipeItem>> */
    private array $extraItems = [];

    public function __construct(private readonly Settings $settings) {}

    /**
     * @param  list<array<string, mixed>>  $items  Ya validados en forma por el controlador.
     * @return array{lines: list<array<string, mixed>>, subtotal: BigDecimal, consumption: array<int, BigDecimal>}
     */
    public function price(int $branchId, array $items, string $businessDate): array
    {
        $this->load($items);
        $halfPrice = Dec::money($this->settings->for($branchId)->half_and_half_price);
        $lines = [];
        $subtotal = BigDecimal::zero();
        $consumption = [];

        foreach ($items as $i => $item) {
            $line = ($item['type'] ?? 'product') === 'combo'
                ? $this->comboLine($i, $item, $businessDate, $halfPrice)
                : $this->productLine($i, $item, $halfPrice, (int) ($item['quantity'] ?? 1), Dec::money($this->size($i, (int) $item['size_id'])->price));
            $subtotal = $subtotal->plus($line['line_total']);
            foreach ($line['all_consumption'] as $ingredientId => $qty) {
                $consumption[$ingredientId] = ($consumption[$ingredientId] ?? BigDecimal::zero())->plus($qty);
            }
            $lines[] = $line;
        }

        return ['lines' => $lines, 'subtotal' => Dec::money($subtotal), 'consumption' => array_map(fn ($q) => Dec::qty($q), $consumption)];
    }

    /** @return array<string, mixed> */
    private function productLine(int $i, array $item, BigDecimal $halfPrice, int $quantity, BigDecimal $basePrice, ?array $comboRules = null): array
    {
        $field = $comboRules ? $comboRules['field'] : "items.{$i}";
        $size = $this->size($i, (int) $item['size_id'], $field);
        $label = $size->product->name.' '.mb_strtolower($size->name);
        $flavorIds = array_values(array_unique(array_map('intval', (array) ($item['flavors'] ?? []))));
        $count = count($flavorIds);

        if ($count < $size->min_flavors || $count > $size->max_flavors) {
            $this->fail(match (true) {
                $size->max_flavors === 0 => "{$label} no lleva sabor.",
                $size->min_flavors === $size->max_flavors => "Elige {$size->min_flavors} ".($size->min_flavors === 1 ? 'sabor' : 'sabores')." para {$label}.",
                default => "Elige de {$size->min_flavors} a {$size->max_flavors} sabores para {$label}.",
            }, "{$field}.flavors");
        }

        $flavors = [];
        foreach ($flavorIds as $flavorId) {
            $flavor = $this->flavors->get($flavorId);
            if (! $flavor || $flavor->product_id !== $size->product_id || ! $flavor->active) {
                $this->fail("Uno de los sabores elegidos ya no está disponible para {$label}.", "{$field}.flavors");
            }
            if ($comboRules && $comboRules['restrict'] && ! in_array($flavorId, $comboRules['allowed'], true)) {
                $this->fail("{$flavor->name} no está incluido en este paquete.", "{$field}.flavors");
            }
            $flavors[] = $flavor;
        }

        $isHalf = $size->allows_half_and_half && $count >= 2;
        $halfAndHalfPrice = $isHalf ? $halfPrice : BigDecimal::zero();
        $included = max(1, (int) $size->included_flavors);
        $extraFlavorsPrice = (! $isHalf && $count > $included)
            ? Dec::money($size->extra_flavor_price)->multipliedBy($count - $included)
            : BigDecimal::zero();
        $fraction = $count > 0 ? Dec::div(1, $count, 4) : BigDecimal::one();

        $extras = [];
        $extrasPrice = BigDecimal::zero();
        $extraIds = array_values(array_unique(array_map('intval', (array) ($item['extras'] ?? []))));
        if ($comboRules && ! $comboRules['allows_extras'] && $extraIds !== []) {
            $this->fail("En este paquete no se pueden agregar extras a {$label}.", "{$field}.extras");
        }
        foreach ($extraIds as $sizeExtraId) {
            $sizeExtra = $this->sizeExtras->get($sizeExtraId);
            if (! $sizeExtra || $sizeExtra->size_id !== $size->id || ! $sizeExtra->active || ! $sizeExtra->extra?->active) {
                $this->fail("Uno de los extras elegidos ya no está disponible para {$label}.", "{$field}.extras");
            }
            $extras[] = $sizeExtra;
            $extrasPrice = $extrasPrice->plus(Dec::money($sizeExtra->price));
        }

        // Receta
        $base = $this->baseItems[$size->id] ?? [];
        $consumption = [];
        $add = function (int $ingredientId, BigDecimal $qty) use (&$consumption): void {
            $consumption[$ingredientId] = ($consumption[$ingredientId] ?? BigDecimal::zero())->plus($qty);
        };
        foreach ($base as $row) {
            $add($row->ingredient_id, Dec::qty($row->quantity));
        }
        if ($flavors === [] && $base === []) {
            $this->fail("{$label} no tiene receta. Un administrador debe completarla en Recetas antes de venderlo.", "{$field}.size_id", 'recipe_missing');
        }
        foreach ($flavors as $flavor) {
            $own = $this->flavorItems[$flavor->id.':'.$size->id] ?? [];
            if ($own === [] && (! $flavor->base_only || $base === [])) {
                $this->fail("{$flavor->name} en tamaño {$size->name} no tiene receta. Un administrador debe completarla en Recetas.", "{$field}.flavors", 'recipe_missing');
            }
            foreach ($own as $row) {
                $add($row->ingredient_id, Dec::qty($row->quantity)->multipliedBy($fraction));
            }
        }
        foreach ($extras as $sizeExtra) {
            foreach ($this->extraItems[$sizeExtra->id] ?? [] as $row) {
                $add($row->ingredient_id, Dec::qty($row->quantity));
            }
        }
        $consumption = array_map(fn (BigDecimal $q) => Dec::qty($q->multipliedBy($quantity)), $consumption);

        $unitTotal = $basePrice->plus($halfAndHalfPrice)->plus($extraFlavorsPrice)->plus($extrasPrice);
        $names = array_map(fn (Flavor $f) => $f->name, $flavors);

        return [
            'line_type' => $comboRules ? 'combo_part' : 'product',
            'size_id' => $size->id,
            'combo_id' => null,
            'combo_item_id' => $comboRules['combo_item_id'] ?? null,
            'name' => $label,
            'description' => $names === [] ? null : implode($isHalf ? ' / ' : ', ', $names),
            'quantity' => $quantity,
            'unit_price' => Dec::money($basePrice),
            'half_and_half_price' => Dec::money($halfAndHalfPrice),
            'extra_flavors_price' => Dec::money($extraFlavorsPrice),
            'extras_price' => Dec::money($extrasPrice),
            'line_total' => Dec::money($unitTotal->multipliedBy($quantity)),
            'notes' => $this->notes($item),
            'flavors' => array_map(fn (Flavor $f) => ['flavor_id' => $f->id, 'name' => $f->name, 'fraction' => (string) $fraction], $flavors),
            'extras' => array_map(fn (SizeExtra $e) => ['size_extra_id' => $e->id, 'name' => $e->extra->name, 'kind' => $e->extra->kind, 'price' => (string) Dec::money($e->price)], $extras),
            'consumption' => $consumption,
            'all_consumption' => $consumption,
            'parts' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function comboLine(int $i, array $item, string $businessDate, BigDecimal $halfPrice): array
    {
        $combo = Combo::query()->with('items.flavors:id')->find((int) ($item['combo_id'] ?? 0));
        if (! $combo || ! $combo->active) {
            $this->fail('Este paquete ya no está disponible.', "items.{$i}.combo_id");
        }
        if (! $this->comboAvailableOn($combo, $businessDate)) {
            $this->fail("{$combo->name} no está disponible hoy.", "items.{$i}.combo_id", 'combo_unavailable');
        }

        $parts = [];
        $extrasTotal = BigDecimal::zero();
        $halfTotal = BigDecimal::zero();
        $extraFlavorsTotal = BigDecimal::zero();
        $consumption = [];
        $given = collect((array) ($item['parts'] ?? []))->groupBy(fn ($p) => (int) ($p['combo_item_id'] ?? 0));
        foreach ($combo->items->sortBy('sort_order') as $comboItem) {
            $pieces = $given->get($comboItem->id, collect())->values();
            if ($pieces->count() !== $comboItem->quantity) {
                $size = $this->size($i, $comboItem->size_id);
                $this->fail("{$combo->name}: elige {$comboItem->quantity} × {$size->product->name} {$size->name}.", "items.{$i}.parts");
            }
            foreach ($pieces as $p => $piece) {
                $part = $this->productLine($i, ['size_id' => $comboItem->size_id] + $piece, $halfPrice, 1, BigDecimal::zero(), [
                    'field' => "items.{$i}.parts.{$p}",
                    'restrict' => $comboItem->restrict_flavors,
                    'allowed' => $comboItem->flavors->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    'allows_extras' => $comboItem->allows_extras,
                    'combo_item_id' => $comboItem->id,
                ]);
                $extrasTotal = $extrasTotal->plus($part['extras_price']);
                $halfTotal = $halfTotal->plus($part['half_and_half_price']);
                $extraFlavorsTotal = $extraFlavorsTotal->plus($part['extra_flavors_price']);
                foreach ($part['consumption'] as $ingredientId => $qty) {
                    $consumption[$ingredientId] = ($consumption[$ingredientId] ?? BigDecimal::zero())->plus($qty);
                }
                $parts[] = $part;
            }
        }
        if ($given->keys()->diff($combo->items->pluck('id'))->isNotEmpty()) {
            $this->fail("{$combo->name} cambió. Vuelve a agregarlo al pedido.", "items.{$i}.parts");
        }

        return [
            'line_type' => 'combo',
            'size_id' => null,
            'combo_id' => $combo->id,
            'combo_item_id' => null,
            'name' => $combo->name,
            'description' => null,
            'quantity' => 1,
            'unit_price' => Dec::money($combo->price),
            'half_and_half_price' => Dec::money($halfTotal),
            'extra_flavors_price' => Dec::money($extraFlavorsTotal),
            'extras_price' => Dec::money($extrasTotal),
            'line_total' => Dec::money(Dec::money($combo->price)->plus($halfTotal)->plus($extraFlavorsTotal)->plus($extrasTotal)),
            'notes' => $this->notes($item),
            'flavors' => [],
            'extras' => [],
            'consumption' => [],
            'all_consumption' => $consumption,
            'parts' => $parts,
        ];
    }

    public function comboAvailableOn(Combo $combo, string $date): bool
    {
        $day = strtolower(CarbonImmutable::parse($date)->format('D'));
        $days = explode(',', (string) $combo->available_days);

        return in_array($day, $days, true)
            && (! $combo->starts_on || $combo->starts_on->toDateString() <= $date)
            && (! $combo->ends_on || $combo->ends_on->toDateString() >= $date);
    }

    /** Carga en bloque todo lo que el carrito necesita (evita consultas por renglón). */
    private function load(array $items): void
    {
        $sizeIds = [];
        $flavorIds = [];
        $extraIds = [];
        foreach ($items as $item) {
            $sizeIds[] = (int) ($item['size_id'] ?? 0);
            array_push($flavorIds, ...array_map('intval', (array) ($item['flavors'] ?? [])));
            array_push($extraIds, ...array_map('intval', (array) ($item['extras'] ?? [])));
            foreach ((array) ($item['parts'] ?? []) as $part) {
                array_push($flavorIds, ...array_map('intval', (array) ($part['flavors'] ?? [])));
                array_push($extraIds, ...array_map('intval', (array) ($part['extras'] ?? [])));
            }
        }
        $comboIds = array_filter(array_map(fn ($it) => (int) ($it['combo_id'] ?? 0), $items));
        if ($comboIds !== []) {
            array_push($sizeIds, ...ComboItem::query()->whereIn('combo_id', $comboIds)->pluck('size_id')->all());
        }
        $sizeIds = array_values(array_unique(array_filter($sizeIds)));

        $this->sizes = ProductSize::query()->with('product')->whereIn('id', $sizeIds)->get()->keyBy('id');
        $this->flavors = Flavor::query()->whereIn('id', array_unique($flavorIds))->get()->keyBy('id');
        $this->sizeExtras = SizeExtra::query()->with('extra')->whereIn('id', array_unique($extraIds))->get()->keyBy('id');
        $this->baseItems = SizeRecipeItem::query()->whereIn('size_id', $sizeIds)->get()->groupBy('size_id')->map->all()->all();
        $this->flavorItems = FlavorRecipeItem::query()->whereIn('size_id', $sizeIds)->whereIn('flavor_id', array_unique($flavorIds) ?: [0])->get()
            ->groupBy(fn ($r) => $r->flavor_id.':'.$r->size_id)->map->all()->all();
        $this->extraItems = SizeExtraRecipeItem::query()->whereIn('size_extra_id', array_unique($extraIds) ?: [0])->get()->groupBy('size_extra_id')->map->all()->all();
    }

    private function size(int $i, int $sizeId, ?string $field = null): ProductSize
    {
        $size = $this->sizes->get($sizeId);
        if (! $size || ! $size->active || ! $size->product?->active) {
            $this->fail('Uno de los productos del pedido ya no está a la venta. Quítalo y vuelve a agregarlo.', ($field ?? "items.{$i}").'.size_id');
        }

        return $size;
    }

    private function notes(array $item): ?string
    {
        $notes = trim((string) ($item['notes'] ?? ''));

        return $notes === '' ? null : mb_substr($notes, 0, 255);
    }

    private function fail(string $message, string $field, string $code = 'invalid_item'): never
    {
        throw new BusinessRuleException($message, $code, 422, [], $field);
    }
}
