{{--
    layout.title-area — the top of a screen that shows one thing (a project, a to-do): a small line saying where it
    belongs, its title and a row under it (status, a main action).

    Two looks, same parts:
      quiet     light gray, so a white title field stands out as the thing to click.
      gradient  the page header's colors. Only in a window: on a page it would blend into the page background.
    Windows get a title area through actions.modal-header `band`, which adds the menu and the close X.

    Props:
      tone  string  'quiet' (default) | 'gradient'.

    Slots:
      eyebrow  The small line above the title.
      default  The title: a forms.title-field, or a heading for people who can only read.
      below    The row under the title.

    Anything else (id, class, data-*) passes through.
--}}
@props([
    'tone' => 'quiet',
])

<div {{ $attributes->class(['lt-title-area', 'lt-title-area--'.($tone === 'gradient' ? 'gradient' : 'quiet')]) }}>
    @if (trim((string) ($eyebrow ?? '')) !== '')
        <div class="lt-title-area-eyebrow">{{ $eyebrow }}</div>
    @endif
    {{ $slot }}
    @isset($below)
        <div class="lt-title-area-below">{{ $below }}</div>
    @endisset
</div>
