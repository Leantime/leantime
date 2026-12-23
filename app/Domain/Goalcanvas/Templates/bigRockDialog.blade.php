<x-global::actions.modal-header>
    <x-slot:title><i class="fa-solid fa-mountain"></i> {{ empty($bigRock['title']) ? __('label.create_new_goalboard') : __('label.goalboard') }} {{ $bigRock['title'] }}</x-slot:title>
</x-global::actions.modal-header>
<form class="formModal" method="post"
    action="{{ BASE_URL }}/goalcanvas/bigRock/{{ !empty($bigRock['id']) ? $bigRock['id'] : '' }}">

    <br />
    <x-global::forms.field for="wikiTitle" :label="__('label.goal_description')">
        <x-global::forms.text-input width="full" name="title" id="wikiTitle" value="{{ $bigRock['title'] }}" />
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

<script>
    jQuery(document).ready(function() {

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
