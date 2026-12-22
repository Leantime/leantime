{{--
    Review fixture for the settings layout building blocks: every new piece on one screen, built only from
    components. No page uses these yet. SettingsLayoutComponentsTest renders it; paste the output into any
    page's content box to see it with the app's styles and scripts.
--}}
<x-global::navigation.section-tabs class="settingsPreviewTabs" label="Project settings" layout="menu">
    <x-slot:tabs>
        <x-global::navigation.section-tabs.tab for="previewDetails" icon="fa-leaf">Project details</x-global::navigation.section-tabs.tab>
        <x-global::navigation.section-tabs.tab for="previewTeam" icon="fa-group">Team</x-global::navigation.section-tabs.tab>
        <x-global::navigation.section-tabs.tab for="previewModules" icon="fa-puzzle-piece">Modules</x-global::navigation.section-tabs.tab>
        <x-global::navigation.section-tabs.tab for="previewStatuses" icon="fa-list-ul">To-Do statuses</x-global::navigation.section-tabs.tab>
        <li><a href="#previewPlugin">A plugin tab with no icon</a></li>
    </x-slot:tabs>

    <div id="previewDetails">
        <form method="post" action="#previewDetails">
            <x-global::settings.section title="Status" icon="fa fa-circle-half-stroke" description="Closed projects leave the project list.">
                <x-global::settings.row title="This project is" help="People can still open a closed project.">
                    <x-global::forms.button-group name="projectState" label="Project status">
                        <x-global::forms.button-group.option value="0" checked>Open</x-global::forms.button-group.option>
                        <x-global::forms.button-group.option value="-1">Closed</x-global::forms.button-group.option>
                    </x-global::forms.button-group>
                </x-global::settings.row>
                <x-global::settings.row title="Hour budget" for="previewHours" help="Leave it at 0 for no budget." icon="fa fa-clock" tone="info">
                    <x-global::forms.text-input name="hourBudget" id="previewHours" value="120" aria-describedby="previewHours-help" />
                </x-global::settings.row>
                <x-global::settings.row title="Goal" for="previewGoal" help="What are you trying to accomplish?" stack>
                    <textarea id="previewGoal" name="details" rows="3" aria-describedby="previewGoal-help">Launch the spring menu by March.</textarea>
                </x-global::settings.row>
                <x-slot:footer>
                    <x-global::forms.button tag="button" inputType="submit" contentRole="primary">Save</x-global::forms.button>
                </x-slot:footer>
            </x-global::settings.section>
        </form>
    </div>

    <div id="previewTeam">
        <x-global::settings.section title="Pages in this section" description="ListItem current marks the one you are on.">
            <x-global::elements.list-item lead="tile" icon="fa fa-leaf" tone="success" title="Project details" href="#previewDetails" />
            <x-global::elements.list-item lead="tile" icon="fa fa-group" tone="accent" title="Team" href="#previewTeam" current />
            <x-global::elements.list-item lead="tile" title="A row without an icon" href="#previewModules" />
        </x-global::settings.section>
    </div>

    <div id="previewModules">
        <x-global::settings.section title="Modules" icon="fa fa-puzzle-piece" description="Turn parts of the project on or off.">
            <x-global::settings.row title="To-Dos" for="previewModuleTodos" help="Tasks, boards and lists." icon="fa fa-list-check" tone="accent">
                <x-global::forms.checkbox variant="toggle" name="modules[todos]" id="previewModuleTodos" :checked="true" aria-describedby="previewModuleTodos-help" />
            </x-global::settings.row>
            <x-global::settings.row title="Time tracking" for="previewModuleTime" help="Log hours on to-dos." icon="fa fa-clock" tone="info">
                <x-global::forms.checkbox variant="toggle" name="modules[timesheets]" id="previewModuleTime" aria-describedby="previewModuleTime-help" />
            </x-global::settings.row>
            <x-global::settings.row title="Goals" for="previewModuleGoals" help="Track what success looks like." icon="fa fa-bullseye" tone="warning">
                <x-global::forms.checkbox variant="toggle" name="modules[goals]" id="previewModuleGoals" :checked="true" aria-describedby="previewModuleGoals-help" />
            </x-global::settings.row>
        </x-global::settings.section>
    </div>

    <div id="previewStatuses">
        <x-global::settings.section title="Board columns" icon="fa fa-table-columns" description="Each status is a column on the board." :count="3">
            <x-global::settings.row title="New" statusClass="label-info" help="Counts as">
                <x-global::forms.button-group name="labelType-1" label="New counts as">
                    <x-global::forms.button-group.option value="NEW" checked>New</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="INPROGRESS">In progress</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="DONE">Done</x-global::forms.button-group.option>
                </x-global::forms.button-group>
            </x-global::settings.row>
            <x-global::settings.row title="Blocked" statusClass="label-important" help="Counts as">
                <x-global::forms.button-group name="labelType-2" label="Blocked counts as">
                    <x-global::forms.button-group.option value="NEW">New</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="INPROGRESS" checked>In progress</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="DONE">Done</x-global::forms.button-group.option>
                </x-global::forms.button-group>
            </x-global::settings.row>
            <x-global::settings.row title="Done" statusClass="label-success" help="Counts as">
                <x-global::forms.button-group name="labelType-3" label="Done counts as">
                    <x-global::forms.button-group.option value="NEW">New</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="INPROGRESS">In progress</x-global::forms.button-group.option>
                    <x-global::forms.button-group.option value="DONE" checked>Done</x-global::forms.button-group.option>
                </x-global::forms.button-group>
            </x-global::settings.row>
        </x-global::settings.section>
    </div>

    <div id="previewPlugin">
        <p>A plugin prints its own tab and panel. The menu row gets a plain tile and the chevron.</p>
    </div>
</x-global::navigation.section-tabs>
