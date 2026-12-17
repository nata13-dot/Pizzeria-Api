<?php

namespace Tests\Feature;

use App\Services\V1Import;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

class V1ImportTest extends TestCase
{
    private static function items(array $map): array
    {
        return array_map(fn ($q) => BigDecimal::of($q), $map);
    }

    private static function plain(array $map): array
    {
        return array_map(fn (BigDecimal $q) => (string) $q->strippedOfTrailingZeros(), $map);
    }

    public function test_full_recipes_split_into_size_base_and_flavor_additions(): void
    {
        // Insumos: 1 masa, 2 queso, 3 caja, 4 pepperoni, 5 piña
        [$base, $own] = V1Import::splitRecipes([
            10 => self::items([1 => '500', 2 => '200', 3 => '1']),            // Queso: un poco más de queso
            11 => self::items([1 => '500', 2 => '190', 3 => '1', 4 => '35']), // Pepperoni
            12 => self::items([1 => '500', 2 => '190', 3 => '1', 5 => '90']), // Hawaiana
        ]);

        $this->assertSame([1 => '500', 2 => '190', 3 => '1'], self::plain($base));
        $this->assertSame([2 => '10'], self::plain($own[10]));
        $this->assertSame([4 => '35'], self::plain($own[11]));
        $this->assertSame([5 => '90'], self::plain($own[12]));
    }

    public function test_flavor_equal_to_the_base_keeps_nothing_of_its_own(): void
    {
        [$base, $own] = V1Import::splitRecipes([
            1 => self::items([7 => '300', 8 => '3']), // con sal
            2 => self::items([7 => '300']),           // sin sal
        ]);

        $this->assertSame([7 => '300'], self::plain($base));
        $this->assertSame([8 => '3'], self::plain($own[1]));
        $this->assertSame([], $own[2]);
    }

    public function test_no_recipes_gives_nothing(): void
    {
        $this->assertSame([[], []], V1Import::splitRecipes([]));
    }
}
