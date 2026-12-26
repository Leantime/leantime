<?php

namespace Unit\app\Domain\Plugins\Models;

use Leantime\Domain\Plugins\Models\PluginPrices;
use Unit\TestCase;

/**
 * The price for this team's size, and never a guess: a size the marketplace left out has no price here.
 */
final class PluginPricesTest extends TestCase
{
    private const YEARLY = ['interval' => 1, 'period' => 'year'];

    private const STORE = 'https://store.example/product/notes/';

    /** @param array<int, int|string> $prices Team size => price. */
    private function prices(array $prices, int $people, string $url = self::STORE, mixed $renews = self::YEARLY): PluginPrices
    {
        $tiers = [];
        foreach ($prices as $size => $price) {
            $tiers[] = ['price' => (string) $price, 'tier' => 'tier'.$size, 'renews' => $renews];
        }

        return PluginPrices::fromTiers($tiers, $people, $url);
    }

    public function test_the_smallest_size_with_room_for_everyone_fits(): void
    {
        $sizes = [250 => 729, 3 => 39, 10 => 79, 25 => 149];

        foreach ([1 => 3, 3 => 3, 4 => 10, 10 => 10, 11 => 25] as $people => $size) {
            $this->assertSame($size, $this->prices($sizes, $people)->fitting()['people'], "$people people");
        }

        $prices = $this->prices($sizes, 4);
        $this->assertSame([3, 10, 25, 250], array_column($prices->sizes, 'people'));
        $this->assertSame([true, false, false, false], array_column($prices->sizes, 'tooSmall'));
        $this->assertSame('$79 a year', $prices->fitting()['price']);
        $this->assertSame(self::STORE.'?attribute_pa_users=tier10', $prices->fitting()['url']);
        $this->assertTrue($prices->renewsYearly);
    }

    public function test_a_size_the_marketplace_left_out_is_never_replaced_by_a_bigger_one(): void
    {
        $prices = $this->prices([3 => 39, 25 => 149], 6);

        $this->assertNull($prices->fitting());
        $this->assertSame([3, 25], array_column($prices->sizes, 'people'));
    }

    public function test_more_people_than_the_biggest_size_fit_nowhere(): void
    {
        $prices = $this->prices([3 => 39, 250 => 729], 300);

        $this->assertNull($prices->fitting());
        $this->assertSame([true, true], array_column($prices->sizes, 'tooSmall'));
    }

    public function test_free_is_only_free_and_no_prices_is_not_free(): void
    {
        $this->assertTrue($this->prices([3 => 0, 10 => '0.00'], 4)->isFree);
        $this->assertFalse($this->prices([3 => 0, 10 => 5], 4)->isFree);

        $none = PluginPrices::fromTiers([], 4, self::STORE);
        $this->assertFalse($none->isFree);
        $this->assertNull($none->fitting());
        $this->assertSame([], PluginPrices::fromTiers(null, 4, self::STORE)->sizes);
    }

    public function test_the_price_says_how_often_it_renews(): void
    {
        foreach ([
            '$19.50 a month' => ['19.5', ['interval' => 1, 'period' => 'month']],
            '$1,200 a year' => ['1200', self::YEARLY],
            '$79' => ['79.00', null],
            '$80' => ['80', ['interval' => 2, 'period' => 'year']],
        ] as $text => [$price, $renews]) {
            $this->assertSame($text, $this->prices([10 => $price], 4, renews: $renews)->fitting()['price']);
        }
    }

    public function test_it_only_renews_yearly_when_every_size_does(): void
    {
        $this->assertTrue($this->prices([3 => 39, 10 => 79], 4)->renewsYearly);
        $this->assertFalse($this->prices([10 => 79], 4, renews: ['interval' => 2, 'period' => 'year'])->renewsYearly);
        $this->assertFalse($this->prices([10 => 79], 4, renews: null)->renewsYearly);

        $mixed = [['price' => '9', 'tier' => 'tier3', 'renews' => ['interval' => 1, 'period' => 'month']], ['price' => '79', 'tier' => 'tier10', 'renews' => self::YEARLY]];
        $this->assertFalse(PluginPrices::fromTiers($mixed, 4, self::STORE)->renewsYearly);
        $this->assertFalse(PluginPrices::fromTiers([], 4, self::STORE)->renewsYearly);
    }

    public function test_values_it_cannot_read_are_left_out(): void
    {
        $prices = PluginPrices::fromTiers(['x', ['price' => 'x', 'tier' => 'tier3'], ['price' => 5, 'tier' => 'tier10"onclick'], ['price' => 5], ['price' => 5, 'tier' => ['tier3']], ['price' => 9, 'tier' => 'tier25']], 4, '');

        $this->assertSame([25], array_column($prices->sizes, 'people'));
        $this->assertSame('', $prices->sizes[0]['url'], 'no store page, no link');
    }
}
