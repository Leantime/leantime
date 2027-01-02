{{-- Right below the board, not with the scripts at the end of the page: by then the rows are on screen,
     and the lower ones would slide down. --}}
<script>leantime.blueprintsController.setRowHeights();</script>

@if(! empty($disclaimer))
    {{-- The licence note is a translation with links and <em> (text.*.disclaimer), never user input. --}}
    <small class="align-center">{!! $disclaimer !!}</small>
@endif

@include('blueprints::modals')

@once @push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function() {

        @if(isset($_GET['closeModal']))
            jQuery.nmTop().close();
        @endif

        leantime.blueprintsController.setCanvasName('{{ $canvasSlug }}');
        leantime.blueprintsController.initFilterBar();

        @canany(['blueprints.create', 'blueprints.edit'])
            leantime.blueprintsController.initCanvasLinks();
        @endcanany
        @cannot('blueprints.edit')
            leantime.authController.makeInputReadonly(".maincontentinner");
        @endcannot

        @if(isset($_GET['showModal']))
            @php
                if ($_GET['showModal'] == '') {
                    $modalUrl = '?type=' . array_key_first($canvasTypes);
                } else {
                    $modalUrl = '/' . (int) $_GET['showModal'];
                }
            @endphp
            window.history.pushState({},document.title, '{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas/');
            // The same dialog as a click on the item opens (core/modals.js).
            window.location.hash = '#/blueprints/{{ $canvasSlug }}/editCanvasItem{{ $modalUrl }}';
        @endif

    });

</script>
@endpush @endonce
