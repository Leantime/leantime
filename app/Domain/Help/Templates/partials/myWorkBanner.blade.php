{{-- Intro banner on My Work: first few visits only, "×" hides it for good. --}}
@if($showMyWorkBanner)
    <div class="lt-intro-banner" id="myWorkIntroBanner">
        <p class="lt-intro-banner-text">
            {{ __('text.my_work_banner') }}
            <button type="button" class="lt-intro-banner-link" data-lt-start-menu-tour>{{ __('links.show_me_around') }}</button>
        </p>
        <button type="button" class="lt-intro-banner-close" data-lt-hide-mywork-banner aria-label="{{ __('label.hide') }}">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
    <script>
        jQuery(function () {
            leantime.helperController.initMyWorkBanner();
        });
    </script>
@endif
