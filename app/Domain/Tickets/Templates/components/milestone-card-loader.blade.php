{{--
    tickets::milestone-card-loader — a milestone card that loads its progress when it comes near the
    screen. Until then it has the size of the real card.

    Props:
      milestoneId  int|string   The milestone.
      title        string|null  Milestone name. With a name the card shows it as a link right away and only
                                the progress loads. Leave it out on boards that can hold a milestone of another
                                project: the name then comes with the card.
--}}
@props([
    'milestoneId',
    'title' => null,
])

@if ($title !== null)
    <div>
        <x-tickets::milestone-card :title="$title" :href="BASE_URL.'/tickets/showKanban?milestone='.$milestoneId">
            <x-slot:progress>
                <x-global::hx near :indicator="false" :endpoint="'tickets/milestones/progress?milestoneId='.$milestoneId">
                    <x-tickets::milestone-progress loading />
                </x-global::hx>
            </x-slot:progress>
        </x-tickets::milestone-card>
    </div>
@else
    <x-global::hx near :indicator="false" :endpoint="'tickets/milestones/showCard?milestoneId='.$milestoneId">
        {{-- Every .ticketBox gets a tab stop (accessibility.js). Not this one, the whole card is replaced: the focus would be lost. --}}
        <x-tickets::milestone-card tabindex="-1" :title="html_entity_decode('&nbsp;')">
            <x-slot:progress><x-tickets::milestone-progress loading /></x-slot:progress>
        </x-tickets::milestone-card>
    </x-global::hx>
@endif
