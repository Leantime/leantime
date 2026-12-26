@props([
    'name' => '',
    'mode' => 'light',
    'look' => 'default',
])

{{--
    Sign-up: a small My Work. Colours come from the accent variables and the font from
    --primary-font-family, so the live previews change it; data-mode and data-look follow the
    light or dark and how-much-on-screen choices (see userInviteSetup).
--}}
<div class="lt-setup-preview" data-mode="{{ $mode }}" data-look="{{ $look }}" aria-hidden="true">
    <div class="lt-setup-preview__top">
        <span class="lt-setup-preview__logo">leantime</span>
        <span>{{ __('setup.preview.my_work') }}</span>
    </div>
    <div class="lt-setup-preview__side"><i></i><i></i><i></i><i></i></div>
    <div class="lt-setup-preview__main">
        <p class="lt-setup-preview__hi">{{ __('setup.preview.hi') }} <span data-setup-name>{{ $name }}</span></p>
        <div class="lt-setup-preview__tiles"><i></i><i></i><i></i></div>
        <div class="lt-setup-preview__box">
            <strong>{{ __('setup.preview.todos') }}</strong>
            @foreach (['todo_1', 'todo_2', 'todo_3'] as $todo)
                <div class="lt-setup-preview__row"><span>{{ __('setup.preview.'.$todo) }}</span><i></i></div>
            @endforeach
        </div>
    </div>
</div>
