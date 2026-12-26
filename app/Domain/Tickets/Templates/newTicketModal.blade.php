@php
    $projectData = $projectData ?? [];
    $todoTypeIcons = $ticketTypeIcons ?? [];
@endphp

<div style="min-width:90%">
        <x-global::actions.modal-header icon="fa fa-plus">
            <x-slot:title>{!! __('headlines.new_to_do') !!}</x-slot:title>
        </x-global::actions.modal-header>

        {!! $tpl->displayNotification() !!}

        <x-global::navigation.section-tabs class="ticketTabs" :label="__('tabs.ticketDetails')" remember="query:tab">
            <x-slot:tabs>
                <x-global::navigation.section-tabs.tab for="ticketdetails" icon="fa-star">{!! __('tabs.ticketDetails') !!}</x-global::navigation.section-tabs.tab>
            </x-slot:tabs>

            <div id="ticketdetails">
                {{-- Closed without saving, the title and description come back next time (core/unsavedText.js). --}}
                <form class="formModal" action="{{ BASE_URL }}/tickets/newTicket" method="post"
                    data-lt-unsaved-text="todo:{{ session('userdata.id') }}:{{ session('currentProject') }}"
                    data-lt-saved-marker="/tickets/showTicket/">
                    <p class="lt-field-help tw-pl-m tw-mb-sm" role="status" data-lt-unsaved-notice hidden>
                        {{ __('text.unsaved_text_is_back') }}
                        <a href="javascript:void(0);" role="button" data-lt-unsaved-clear>{{ __('buttons.clear_unsaved_text') }}</a>
                    </p>
                    @include('tickets::submodules.ticketDetails')
                </form>
            </div>

        </x-global::navigation.section-tabs>
</div>
        <br />


<script type="text/javascript">


    jQuery(document).ready(function(){

        @if (isset($_GET['closeModal']))
        jQuery.nmTop().close();
        @endif

        @can('tickets.create')

            leantime.ticketsController.initDueDateTimePickers();
        @else
            leantime.authController.makeInputReadonly(".nyroModalCont");
            @can('comments.create')
                leantime.commentsController.enableCommenterForms();
            @endcan
        @endcan

    });

</script>
