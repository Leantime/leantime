<?php

namespace Leantime\Domain\Plugins\Models;

use Illuminate\Support\Str;
use Leantime\Domain\Plugins\Contracts\PluginDisplayStrategy;

class MarketplacePlugin implements PluginDisplayStrategy
{
    public ?string $identifier = '';

    public ?string $name = '';

    public ?string $excerpt = '';

    public ?string $description = '';

    public ?string $imageUrl = '';

    public ?string $vendorDisplayName = '';

    public int $vendorId = 0;

    public ?string $vendorEmail = '';

    public ?string $marketplaceUrl = '';

    public ?string $startingPrice = null;

    public ?string $calculatedMonthlyPrice = null;

    public ?array $pricingTiers = null;

    public ?string $license = null;

    public ?string $rating = null;

    public ?int $reviewCount = null;

    public ?string $type = 'marketplace';

    public array $reviews = [];

    public ?string $marketplaceId = '';

    public array $compatibility = [];

    public ?string $version = '';

    public ?string $icon = '';

    public array $categories = [];

    public array $tags = [];

    /** Whether the marketplace lists it for free. Without a price it isn't known, so it isn't said. */
    public function isFree(): bool
    {
        $price = ltrim((string) $this->startingPrice, '$');

        return is_numeric($price) && (float) $price === 0.0;
    }

    public function getCardDesc(): string
    {
        return $this->excerpt;
    }

    public function getMetadataLinks(): array
    {
        $links = [];

        if (! empty($this->vendorDisplayName) && (! empty($this->vendorId) || ! empty($this->vendorEmail))) {
            $vendor = [
                'prefix' => __('text.by'),
                'display' => $this->vendorDisplayName,
            ];

            $vendor['link'] = ! empty($this->vendorId) ? BASE_URL.'/plugins/marketplace?'.http_build_query(['vendor_id' => $this->vendorId]) : "mailto:{$this->vendorEmail}";

            $links[] = $vendor;
        }

        if (! empty($this->rating)) {
            $links[] = [
                'prefix' => __('text.rating'),
                'display' => $this->rating,
            ];
        }

        return $links;
    }

    /**
     * The first sentence of a marketplace text, as plain text.
     */
    public static function firstSentence(string $html): string
    {
        // A space for every tag, so "<p>One.</p><p>Two.</p>" keeps its words apart.
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        // A full stop inside a name or number ("SAML 2.0 and more") doesn't end a sentence.
        return preg_match('/^.+?[.!?](?=\s+\p{Lu})/u', $text, $sentence) === 1
            ? $sentence[0]
            : Str::limit($text, 200, '…', preserveWords: true);
    }

    public function getPrice(): string
    {
        if (! empty($this->startingPrice)) {
            return __('text.starting_at').' '.$this->startingPrice;
        }

        return '';
    }

    public function getCalulatedMonthlyPrice(): string
    {
        if (! empty($this->calculatedMonthlyPrice)) {
            return $this->calculatedMonthlyPrice;
        }

        return '';
    }

    public function getPluginImageData(): string
    {
        static $defaultImage;
        $defaultImage ??= 'data: '
            .mime_content_type($imageUrl = APP_ROOT.'/public/dist/images/svg/undraw_search_app_oso2.svg')
            .';base64,'.base64_encode(file_get_contents($imageUrl));

        return ! empty($this->imageUrl) ? $this->imageUrl : $defaultImage;
    }

    public function getType(): string
    {
        return $this->type = 'marketplace';

    }
}
