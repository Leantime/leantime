@php
use Leantime\Core\Support\FromFormat;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
@endphp

<script type="text/javascript">

    // Reset the project to "all", then narrow the project list to the picked client. (Reset first:
    // setting an enhanced select's value rewrites its options, which would undo the filter.)
    function filterProjectsByClient() {
        var clientId = document.getElementById('clients').value;
        var projectSelect = document.getElementById('projects');

        leantime.selectController.setValue(projectSelect, 'all');

        Array.prototype.forEach.call(projectSelect.querySelectorAll('option[data-client-id]'), function (option) {
            var belongsToClient = clientId === 'all' || option.getAttribute('data-client-id') === clientId;
            option.style.display = belongsToClient ? '' : 'none';
        });
    }

    jQuery(document).ready(function() {
        leantime.timesheetsController.initProjectTicketSync(
            document.getElementById('projects'),
            document.getElementById('tickets')
        );
    });
</script>

{!! $tpl->displayNotification() !!}

<x-global::actions.modal-header>
    <x-slot:title><span class="fa-regular fa-clock"></span> {!! __('headlines.edit_time') !!}</x-slot:title>
    <x-slot:actions>
        <li><a href="#/timesheets/delTime/{{ (int) $_GET['id'] }}" class="delete"><i class="fa fa-trash-can"></i> {!! __('links.delete') !!}</a></li>
    </x-slot:actions>
</x-global::actions.modal-header>
<form action="{{ BASE_URL }}/timesheets/editTime/{{ (int) $_GET['id'] }}" method="post" class="editTimeModal">

<x-global::forms.field for="clients" :label="__('label.client')">
    <x-global::forms.select enhanced name="clients" id="clients" class="client-select" onchange="filterProjectsByClient();">
        <option value="all">{!! __('headline.all_clients') !!}</option>
        @foreach ($allClients as $client)
            <option value="{{ $client['id'] }}">{{ $client['name'] }}</option>
        @endforeach
    </x-global::forms.select>
</x-global::forms.field>

<x-global::forms.field for="projects" :label="__('label.project')">
    <x-global::forms.select enhanced name="projects" id="projects" class="project-select">
        <option value="all">{!! __('headline.all_projects') !!}</option>

        @foreach ($allProjects as $row)
            <option value="{{ $row['id'] }}" data-client-id="{{ $row['clientId'] }}"
                @if ($row['id'] == $values['project'])
                    selected="selected"
                @endif
            >{{ $row['name'] }}</option>
        @endforeach
    </x-global::forms.select>
</x-global::forms.field>

<x-global::forms.field id="ticketSelect" for="tickets" :label="__('label.ticket')">
    <x-global::forms.select enhanced name="tickets" id="tickets" class="ticket-select" data-placeholder="{{ __('input.placeholders.choose_todo') }}">
        {{-- Shown after picking another project. Saved like this, the entry keeps its to-do. --}}
        <option value=""></option>
        {{-- General work has no to-do: without its own option the first to-do would be picked, and saving would move the entry there. --}}
        @if ($values['ticket'] == TimesheetRepository::GENERAL_WORK_TICKET_ID)
            <option value="{{ TimesheetRepository::GENERAL_WORK_TICKET_ID }}" selected="selected">{{ __('label.general') }}</option>
        @endif
        @foreach ($allTickets as $row)
            <option class="project_{{ $row['projectId'] }}" data-value="{{ $row['projectId'] }}" value="{{ $row['id'] }}"
                @if ($row['id'] == $values['ticket'])
                    selected="selected"
                @endif
            >{{ $row['headline'] }}</option>
        @endforeach
    </x-global::forms.select>
</x-global::forms.field>

<x-global::forms.field for="kind" :label="__('label.kind')">
    <x-global::forms.select id="kind" name="kind">
        @foreach ($kind as $key => $row)
            <option value="{{ $key }}"
                @if ($key == $values['kind'])
                    selected="selected"
                @endif
            >{!! __($row) !!}</option>
        @endforeach
    </x-global::forms.select>
</x-global::forms.field>

<x-global::forms.field for="datepicker" :label="__('label.date')">
    <x-global::forms.date-picker id="datepicker" name="date" :value="format(value: $values['date'], fromFormat: FromFormat::DbDate)->date()" />
</x-global::forms.field>

<x-global::forms.field for="hours" :label="__('label.hours')">
    <x-global::forms.text-input id="hours" name="hours" value="{{ $values['hours'] }}" size="7" />
</x-global::forms.field>

<x-global::forms.field for="description" :label="__('label.description')">
    <x-global::forms.textarea rows="5" cols="50" id="description" name="description">{{ $values['description'] }}</x-global::forms.textarea>
</x-global::forms.field>

    @can('timesheets.manage')
        <x-global::forms.field for="invoicedEmpl" :label="__('label.invoiced')">
            <div class="lt-field-row">
                <x-global::forms.checkbox variant="toggle" name="invoicedEmpl" id="invoicedEmpl" value="on"
                    :checked="isset($values['invoicedEmpl']) && $values['invoicedEmpl'] == '1'" />
                <x-global::forms.label for="invoicedEmplDate">{!! __('label.date') !!}</x-global::forms.label>
                <x-global::forms.date-picker id="invoicedEmplDate" name="invoicedEmplDate" :value="format(value: $values['invoicedEmplDate'], fromFormat: FromFormat::DbDate)->date()" />
            </div>
        </x-global::forms.field>

        <x-global::forms.field for="invoicedComp" :label="__('label.invoiced_comp')">
            <div class="lt-field-row">
                <x-global::forms.checkbox variant="toggle" name="invoicedComp" id="invoicedComp" value="on"
                    :checked="$values['invoicedComp'] == '1'" />
                <x-global::forms.label for="invoicedCompDate">{!! __('label.date') !!}</x-global::forms.label>
                <x-global::forms.date-picker id="invoicedCompDate" name="invoicedCompDate" :value="format(value: $values['invoicedCompDate'], fromFormat: FromFormat::DbDate)->date()" />
            </div>
        </x-global::forms.field>

        <x-global::forms.field for="paid" :label="__('label.paid')">
            <div class="lt-field-row">
                <x-global::forms.checkbox variant="toggle" name="paid" id="paid" value="on"
                    :checked="$values['paid'] == '1'" />
                <x-global::forms.label for="paidDate">{!! __('label.date') !!}</x-global::forms.label>
                <x-global::forms.date-picker id="paidDate" name="paidDate" :value="format(value: $values['paidDate'], fromFormat: FromFormat::DbDate)->date()" />
            </div>
        </x-global::forms.field>
    @endcan

    <input type="hidden" name="saveForm" value="1"/>
    <p class="stdformbutton">
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" />
    </p>
</form>
