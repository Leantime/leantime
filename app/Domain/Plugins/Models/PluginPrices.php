<?php

namespace Leantime\Domain\Plugins\Models;

/**
 * What a plugin costs for each team size, and which size fits this Leantime.
 *
 * The marketplace leaves out a size it has no single price for. So a price is only shown for the size
 * that fits when the marketplace sent exactly that one: the next bigger size would be a guess.
 */
final class PluginPrices
{
    /** The team sizes the marketplace sells. */
    private const SIZES = [3, 10, 25, 50, 100, 250];

    /**
     * @param  array<int, array{people: int, price: string, fits: bool, tooSmall: bool, url: string}>  $sizes  Smallest first.
     * @param  bool  $isFree  It costs nothing. There is nothing to choose or renew then.
     * @param  bool  $renewsYearly  The price is for a year.
     */
    private function __construct(
        public readonly array $sizes,
        public readonly bool $isFree,
        public readonly bool $renewsYearly,
    ) {}

    /**
     * @param  array<int, mixed>|null  $tiers  As the marketplace sends them: [{price, tier: "tier10", renews: {interval, period} | null}].
     * @param  int  $people  The people in this Leantime that count for a license.
     * @param  string  $storeUrl  The plugin's page in the store.
     */
    public static function fromTiers(?array $tiers, int $people, string $storeUrl): self
    {
        $offered = [];
        foreach ($tiers ?? [] as $tier) {
            if (is_array($tier) && is_numeric($tier['price'] ?? null) && preg_match('/^tier(\\d{1,6})$/', is_string($tier['tier'] ?? null) ? $tier['tier'] : '', $size) === 1) {
                $offered[(int) $size[1]] = $tier;
            }
        }
        ksort($offered);

        $everySize = array_unique([...self::SIZES, ...array_keys($offered)]);
        sort($everySize);
        $fitting = collect($everySize)->first(fn (int $size): bool => $size >= $people);

        $sizes = [];
        foreach ($offered as $size => $tier) {
            $sizes[] = [
                'people' => $size,
                'price' => self::price((float) $tier['price'], $tier['renews'] ?? null),
                'fits' => $size === $fitting,
                'tooSmall' => $size < $people,
                'url' => $storeUrl === '' ? '' : $storeUrl.(str_contains($storeUrl, '?') ? '&' : '?').'attribute_pa_users=tier'.$size,
            ];
        }

        return new self(
            $sizes,
            $offered !== [] && collect($offered)->every(fn (array $tier): bool => (float) $tier['price'] === 0.0),
            $offered !== [] && collect($offered)->every(fn (array $tier): bool => ($tier['renews']['period'] ?? null) === 'year' && (int) ($tier['renews']['interval'] ?? 0) === 1),
        );
    }

    /**
     * The size that fits this Leantime; null when the marketplace has no price for it.
     *
     * @return array{people: int, price: string, fits: bool, tooSmall: bool, url: string}|null
     */
    public function fitting(): ?array
    {
        return collect($this->sizes)->firstWhere('fits', true);
    }

    /** "$79 a year". */
    private static function price(float $amount, mixed $renews): string
    {
        $price = '$'.($amount === floor($amount) ? number_format($amount) : number_format($amount, 2));
        $interval = is_array($renews) ? (int) ($renews['interval'] ?? 0) : 0;
        $period = is_array($renews) ? ($renews['period'] ?? '') : '';

        return match (true) {
            $interval === 1 && $period === 'year' => sprintf(__('text.plugin_price_a_year'), $price),
            $interval === 1 && $period === 'month' => sprintf(__('text.plugin_price_a_month'), $price),
            // Anything else is in the store: "every 2 years" isn't sold today.
            default => $price,
        };
    }
}
