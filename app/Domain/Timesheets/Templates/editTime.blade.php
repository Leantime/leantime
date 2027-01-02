@php
use Leantime\Core\Support\FromFormat;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;

$entryId = (int) $_GET['id'];
$isGeneralWork = $values['ticket'] == TimesheetRepository::GENERAL_WORK_TICKET_ID;
$entryClientId = collect($allProjects)->firstWhere('id', $values['project'])['clientId'] ?? null;
$entryTodo = $isGeneralWork
    ? __('label.general')
    : collect($ticketChoices['choices'])->firstWhere('id', $values['ticket'])->headline ?? __('input.placeholders.choose_todo');
$searchUrl = ($searchTickets ?? false)
    ? BASE_URL.'/hx/timesheets/ticketChoices/entry?projectId='.(int) $values['project']
    : null;
$dateOf = fn (string $field): string => format(value: $values[$field], fromFormat: FromFormat::DbDate)->date();
@endphp

{!! $tpl->displayNotification() !!}

<x-global::actions.modal-header>
    <x-slot:title><span class="fa-regular fa-clock" aria-hidden="true"></span> {!! __('headlines.edit_time') !!}</x-slot:title>
    <x-slot:actions>
        <li><a href="#/timesheets/delTime/{{ $entryId }}" class="delete"><i class="fa fa-trash-can" aria-hidden="true"></i> {!! __('links.delete') !!}</a></li>
    </x-slot:actions>
</x-global::actions.modal-header>

<form action="{{ BASE_URL }}/timesheets/editTime/{{ $entryId }}" method="post" class="editTimeModal lt-detail-body lt-edit-time" id="editTimeForm">
    <div>
        <input type="hidden" name="saveForm" value="1" />
        <div class="lt-time-when">
            <x-global::forms.field for="hours" :label="__('label.hours')">
                <x-global::forms.text-input id="hours" name="hours" inputmode="decimal" value="{{ $values['hours'] }}" size="7" />
            </x-global::forms.field>
            <x-global::forms.field for="datepicker" :label="__('label.date')">
                <x-global::forms.date-picker id="datepicker" name="date" :value="$dateOf('date')" />
            </x-global::forms.field>
        </div>

        <x-global::forms.field for="description" :label="__('edit_time.note')">
            <x-global::forms.textarea rows="5" width="full" id="description" name="description">{{ $values['description'] }}</x-global::forms.textarea>
        </x-global::forms.field>
    </div>

    <div class="lt-detail-side">
        <x-global::elements.accordion class="lt-time-todo" row size="sm" lead="tile" icon="fa fa-thumbtack">
            <x-slot:title>
                <span class="lt-time-todo-label">{{ __('label.ticket') }}</span>
                <span class="lt-time-todo-name">{{ $entryTodo }}</span>
            </x-slot:title>

            <x-global::forms.field for="tickets" :label="__('edit_time.move_to')">
                <x-global::forms.select enhanced width="full" name="tickets" id="tickets" data-placeholder="{{ __('input.placeholders.choose_todo') }}" :data-lt-search-url="$searchUrl">
                    {{-- Picked when the project or client changes. --}}
                    <option value=""></option>
                    {{-- General work has no to-do: without its own option, saving would move the entry to another one. --}}
                    @if ($isGeneralWork)
                        <option value="{{ TimesheetRepository::GENERAL_WORK_TICKET_ID }}" selected="selected">{{ __('label.general') }}</option>
                    @endif
                    @include('timesheets::partials.ticketChoices', ['choices' => $ticketChoices['choices'], 'more' => $ticketChoices['more'], 'picked' => $values['ticket']])
                </x-global::forms.select>
            </x-global::forms.field>
            <p class="lt-time-todo-missing" role="alert" hidden>{{ __('edit_time.choose_todo') }}</p>
        </x-global::elements.accordion>

        <x-global::elements.card :title="__('label.details')">
            <ul class="lt-list">
                <x-global::settings.row icon="fa fa-building" tone="accent" :title="__('label.client')" for="clients">
                    <x-global::forms.select enhanced name="clients" id="clients">
                        <option value="all">{!! __('headline.all_clients') !!}</option>
                        @foreach ($allClients as $client)
                            <option value="{{ $client['id'] }}" @selected($client['id'] == $entryClientId)>{{ $client['name'] }}</option>
                        @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>

                <x-global::settings.row icon="fa fa-folder" tone="info" :title="__('label.project')" for="projects">
                    <x-global::forms.select enhanced name="projects" id="projects" data-placeholder="{{ __('input.placeholders.choose_project') }}">
                        <option value=""></option>
                        @foreach ($allProjects as $row)
                            <option value="{{ $row['id'] }}" data-client-id="{{ $row['clientId'] }}" @selected($row['id'] == $values['project'])>{{ $row['name'] }}</option>
                        @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>

                <x-global::settings.row icon="fa fa-tag" tone="warning" :title="__('label.kind')" for="kind">
                    <x-global::forms.select enhanced id="kind" name="kind">
                        @foreach ($kind as $key => $row)
                            <option value="{{ $key }}" @selected($key == $values['kind'])>{!! __($row) !!}</option>
                        @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>
            </ul>
        </x-global::elements.card>

        @can('timesheets.manage')
            <x-global::elements.card :title="__('edit_time.billing')">
                <ul class="lt-list">
                    @foreach ([
                        'invoicedEmpl' => ['label.invoiced', 'fa fa-file-invoice'],
                        'invoicedComp' => ['label.invoiced_comp', 'fa fa-check'],
                        'paid' => ['label.paid', 'fa fa-money-bill'],
                    ] as $field => [$label, $icon])
                        <x-global::settings.row class="lt-time-billing" :icon="$icon" tone="muted" :title="__($label)" :for="$field">
                            <x-global::forms.checkbox variant="toggle" :name="$field" :id="$field" value="on" :checked="($values[$field] ?? 0) == 1" />
                            <x-global::forms.date-picker :id="$field.'Date'" :name="$field.'Date'" :value="$dateOf($field.'Date')" :aria-label="__($label).': '.__('label.date')" />
                        </x-global::settings.row>
                    @endforeach
                </ul>
            </x-global::elements.card>
        @endcan
    </div>

    <p class="stdformbutton">
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" />
    </p>
</form>

<script>
    jQuery(document).ready(function () {
        leantime.timesheetsController.initEditTimeForm(document.getElementById('editTimeForm'));
    });
</script>
