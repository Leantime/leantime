{{--
    Mount point for an HTMX-backed component (Type 2).

    Renders the standard lazy-load wrapper + loading placeholder and fetches the component's content
    via htmx. Works two ways:

      Contract-driven (drift-proof) — pass an HxComponent class; route + refresh events are read
      from the class so emit/listen sides share one event class:
        <x-global::hx :for="\Leantime\Domain\Tickets\Hxcontrollers\Subtasks::class" :id="$ticketId" />

      Attribute-driven (escape hatch for one-offs / plugins) — pass the endpoint + events explicitly:
        <x-global::hx endpoint="comments/reactions/get" :id="$commentId"
                      :listen="[\Leantime\Domain\Tickets\Events\TicketUpdated::class]" />

    Props:
      for          FQCN of an HxComponent (contract-driven mode).
      id           Entity id, appended to the route and used to scope listen events.
      action       Override the mounted action (defaults to the component's $mountAction).
      endpoint     Route segment after /hx/ (attribute-driven mode), e.g. "comments/reactions/get".
      trigger      Initial load trigger. Default "revealed" (loads when scrolled into view).
      listen       Event(s) that should re-fetch the component (attribute-driven mode): EmitsClientEvent
                   classes, HtmxEvent enum cases or raw names.
      target/swap  Standard htmx overrides. swap defaults to the component's $swap, else innerHTML.
      vals         Array serialized into hx-vals.
      loader       loadingText skeleton type. loaderCount  number of skeleton rows.
      near         Load once, 500px before it comes into view, and before printing (app/htmx.js). For
                   rows and cards a page can have many of. Replaces trigger. Put parameters in the
                   endpoint: printing does not send vals.
      tag          The element. Default "div"; "span" for a piece inside a line of text.
      indicator    CSS selector of what shows while it loads; false = only what is inside it.

    The slot, when it has content, is shown until the answer arrives, instead of the skeleton. For
    a placeholder of the final size, so the page doesn't move. loader="none" shows nothing.
--}}
@props([
    'for' => null,
    'id' => null,
    'wrapperId' => null,
    'action' => null,
    'endpoint' => null,
    'trigger' => 'revealed',
    'listen' => [],
    'target' => null,
    'swap' => null,
    'vals' => null,
    'indicator' => '.htmx-indicator',
    'loader' => 'text',
    'loaderCount' => 1,
    'near' => false,
    'tag' => 'div',
])

@php
    $listenEvents = [];
    $resolvedSwap = $swap;

    if ($for && is_string($for) && is_subclass_of($for, \Leantime\Core\Controller\HxComponent::class)) {
        $resolvedAction = \Illuminate\Support\Str::kebab($action ?? $for::$mountAction);
        $path = trim($for::route(), '/').'/'.$resolvedAction.($id !== null ? '/'.$id : '');
        $resolvedSwap = $resolvedSwap ?? $for::$swap;

        foreach ($for::listensTo() as $event) {
            $listenEvents[] = $id !== null
                ? \Leantime\Core\Events\Htmx\HtmxEvents::scoped($event, $id)
                : \Leantime\Core\Events\Htmx\HtmxEvents::name($event);
        }
    } else {
        $path = trim((string) $endpoint, '/');

        foreach ((array) $listen as $event) {
            $listenEvents[] = \Leantime\Core\Events\Htmx\HtmxEvents::name($event);
        }
    }

    $resolvedSwap = $resolvedSwap ?? 'innerHTML';

    $triggerParts = array_merge([$near ? 'intersect once' : $trigger], array_map(fn ($event) => $event.' from:body', $listenEvents));
    $triggerAttr = implode(', ', array_filter($triggerParts));

    $url = rtrim(BASE_URL, '/').'/hx/'.$path;
@endphp

<{{ $tag }}
    @if($wrapperId) id="{{ $wrapperId }}" @endif
    hx-get="{{ $url }}"
    hx-trigger="{{ $triggerAttr }}"{{ $near ? ' data-lt-load-near' : '' }}
    @if($target) hx-target="{{ $target }}" @endif
    hx-swap="{{ $resolvedSwap }}"
    {{-- JSON_HEX_* escapes ' " < & so a value can't break out of the single-quoted attribute. --}}
    @if($vals !== null) hx-vals='{!! json_encode($vals, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) !!}' @endif
    @if($indicator) hx-indicator="{{ $indicator }}" @endif
    {{ $attributes }}
>
    @if (trim((string) $slot) !== '')
        {{ $slot }}
    @elseif ($loader !== 'none')
        <x-global::loadingText :type="$loader" :count="$loaderCount" includeHeadline="false" />
    @endif
</{{ $tag }}>
