@props([
    'plugin'
])

<div class="col-md-4">
    <x-global::elements.card compact class="ticketBox fixed" style="overflow: hidden; margin-bottom: 25px;">
        <div class="row">
            <div class="col-md-12 tw-overflow-hidden tw-mb-m">
                <div class="tw-mt-base">@include('plugins::partials.picture', ['size' => 75])</div>

                @if($plugin instanceof \Leantime\Domain\Plugins\Models\MarketplacePlugin)
                    <div
                        class="certififed label-default tw-absolute tw-top-[10px] tw-right-[10px] tw-text-primary tw-rounded-full tw-text-sm"
                        data-tippy-content="{{ __('marketplace.certified_tooltip') }}"
                    >
                        <i class="fa fa-certificate"></i>
                        {{ __('label.certified') }}
                    </div>
                @endif
                <div class="clearall"></div>
                <div style="margin-top:10px;">
                    @if (! empty($plugin->name))
                        <strong style="font-size:var(--font-size-l);">{!! $plugin->name !!}</strong> {{ $plugin->version ? "(v".$plugin->version.")" : "" }}<br />
                        <x-global::inlineLinks :links="$plugin->getMetadataLinks()" />
                    @endif
                </div>
            </div>
        </div>
        <div class="row tw-mb-base">
            <div class="col tw-flex tw-flex-col tw-gap-base">

                @if (! empty($desc = $plugin->getCardDesc()))
                    <p>{!! $desc !!}</p>
                @endif
                <div class="tw-flex tw-flex-row tw-gap-base">
                    <div class="plugin-price tw-flex-1 tw-content-center" >
                        <strong>{!! $plugin->getPrice() !!}</strong><br />
                    </div>
                    <div class="tw-border-t tw-border-[var(--main-border-color)] tw-px-base tw-text-right tw-flex-1 tw-justify-items-end">
                        @include('plugins::partials.marketplace.plugincontrols', ['plugin' => $plugin])
                    </div>
                </div>
            </div>
        </div>

    </x-global::elements.card>
</div>
