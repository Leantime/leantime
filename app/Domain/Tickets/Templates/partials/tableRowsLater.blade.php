{{-- Hxcontrollers\TableRows: complete rows for ticketTableRows.js, and the chips' menus they need. --}}
@php $tpl->useHooksOf('tickets::showAll'); @endphp
<table>
    <tbody>
        @include('tickets::partials.tableRows', ['fullRows' => count($rows)])
    </tbody>
</table>
@stack('chip-menus')
