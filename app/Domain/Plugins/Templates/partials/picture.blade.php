{{--
    A plugin's picture: from the marketplace, from its own folder, or a puzzle piece.

    $plugin        InstalledPlugin or MarketplacePlugin
    $size          Width and height in pixels.
    $showPictures  Whether pictures from the marketplace may load (Company Settings > Plugins).
--}}
@php
    $isMarketplacePicture = preg_match('#^https?://#i', (string) $plugin->imageUrl) === 1;
    $picture = $isMarketplacePicture
        ? (($showPictures ?? true) ? $plugin->imageUrl : null)
        : ($plugin instanceof \Leantime\Domain\Plugins\Models\InstalledPlugin ? $plugin->ownPicture() : null);
@endphp
@if ($picture)
    <img src="{{ $picture }}" width="{{ $size }}" height="{{ $size }}" alt="" loading="lazy" class="plugin-picture" />
@else
    <span class="plugin-picture plugin-picture--none" style="--plugin-picture-size: {{ (int) $size }}px" aria-hidden="true"><i class="fa fa-puzzle-piece"></i></span>
@endif
