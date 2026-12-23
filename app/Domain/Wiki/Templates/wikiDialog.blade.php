@extends($layout)

@section('content')

@php
    $currentWiki = $wiki ?? null;
@endphp

<x-global::actions.modal-header>
    <x-slot:title><i class="fa fa-book"></i> {!! __('label.wiki') !!} {{ $tpl->escape($currentWiki->title) }}</x-slot:title>
    @if (isset($currentWiki->id) && $currentWiki->id != '' && \Illuminate\Support\Facades\Gate::allows('wiki.delete', $currentWiki->projectId ?? null))
        <x-slot:actions>
            <li><a href="#/wiki/delWiki/{{ $currentWiki->id }}" class="delete" data-lt-permitted><i class="fa fa-trash-can"></i> {!! __('links.delete_wiki') !!}</a></li>
        </x-slot:actions>
    @endif
</x-global::actions.modal-header>{!! $tpl->displayNotification() !!}

@php
    $id = '';
    if (isset($currentWiki->id)) {
        $id = $currentWiki->id;
    }
@endphp

<form class="formModal" method="post" action="{{ BASE_URL }}/wiki/wikiModal/{{ $id }}">

    <x-global::forms.field for="wikiTitle" :label="__('label.wiki_title')">
        <x-global::forms.text-input name="title" id="wikiTitle" value="{{ $tpl->escape($currentWiki->title) }}" placeholder="{{ __('input.placeholders.wiki_title') }}" />
    </x-global::forms.field>

    <br />

    <div class="row">
        <div class="col-md-6">
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" id="saveBtn" />
        </div>
        <div class="col-md-6 align-right padding-top-sm">
        </div>
    </div>

</form>

@once
@push('scripts')
<script>
    jQuery(document).ready(function(){

        @if (isset($_GET['closeModal']))
            // Saved: the window closes and takes the title field with it, so there is nothing left to check.
            jQuery.nmTop().close();
        @else
            // Save works from two characters on, however they get in: typed, pasted or dictated.
            var title = jQuery("#wikiTitle");
            var updateSaveButton = function () {
                jQuery("#saveBtn").prop("disabled", title.val().length < 2);
            };

            title.on("input", updateSaveButton);
            updateSaveButton();
        @endif
    });
</script>
@endpush
@endonce

@endsection
