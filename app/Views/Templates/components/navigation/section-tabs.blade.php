{{--
    Section tabs inside a card or dialog (navigation.section-tabs): To-Do, project and client settings, Company
    settings, My Profile, project selector. Each tab is one part of the thing you edit.

    Keeps the ul > li > a[href=#id] + div#id markup because plugins print tabs into these sets through hooks:
    a plugin echoes `<li><a href="#x">…</a></li>` into the `tabs` slot and `<div id="x">…</div>` into the
    panels. `core/sectionTabs.js` makes the ARIA tablist out of it (roving tabindex, Arrow/Home/End) and
    shows one panel at a time. New section tabs that plugins don't extend can use navigation.tabs
    variant="underline" instead; both look the same.

    Props:
      label     string  REQUIRED. aria-label for the tab list.
      remember  string  Where the open tab is kept, so a reload shows it again: 'hash' (URL hash; page-level
                        sets whose forms post back to `…#section`), 'query:{param}' (a query parameter),
                        'local:{key}' (localStorage). The URL hash naming a tab always opens that tab.
      layout    string  Optional. 'menu' shows the tabs as a menu card beside the open section (settings pages):
                        one row per tab with an icon tile and a chevron, the open one marked. Same markup, so
                        plugin tabs get the look too; below 992px it falls back to the scrolling tab row.
                        Leave it out for the default look. Never on the project switcher or the To-Do window.
                        Raw `.tabbedwidget` markup (plugin pages) can add the class `lt-section-tabs--menu`.

    Slots:
      tabs      x-global::navigation.section-tabs.tab items (and the hooks plugins print into).
      actions   Optional buttons for the whole thing you edit (project settings: Copy, Delete). They sit at the
                right end of the tab row, and on their own row above it below 992px, so they never cover a tab.
      default   The panels: one `<div id="…">` per tab, direct children of the box.

    When the tabs don't fit (1200px and below) the row scrolls sideways, and the edge with more tabs past it
    fades out.
--}}
@props([
    'label',
    'remember' => null,
    'layout' => null,
])

@php
    if ($layout === 'menu') {
        $attributes = $attributes->class(['lt-section-tabs--menu']);
    }
@endphp

<div {{ $attributes->merge(['class' => 'tabbedwidget lt-section-tabs']) }}
     data-lt-section-tabs
     @if ($remember) data-tabs-remember="{{ $remember }}" @endif>
    @isset ($actions)
        <div {{ $actions->attributes->merge(['class' => 'lt-section-tabs-actions']) }}>{{ $actions }}</div>
    @endisset
    <ul class="lt-section-tabs-nav" aria-label="{{ $label }}">
        {{ $tabs }}
    </ul>
    {{ $slot }}
    {{-- Open the right section before the first paint. Left to the page's ready event (sectionTabs.js), it
         would wait for the text editor's script, and the page would move when it arrives. In dialogs and
         after a refresh in place the script has no box around it, and sectionTabs.js sets the tabs up. --}}
    <script>
        window.leantime?.sectionTabs?.init(document.currentScript?.closest('[data-lt-section-tabs]'));
    </script>
</div>
