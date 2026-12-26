{{-- Hxcontrollers\TableRows: complete rows for ticketTableRows.js, and the chips' menus they need. --}}
<table>
    <tbody>
        @include('tickets::partials.tableRows', ['fullRows' => count($rows)])
    </tbody>
</table>
@stack('chip-menus')
