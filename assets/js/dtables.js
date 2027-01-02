/* DataTables — client-side sorting, global search and pagination for the
   listing tables (class "table-dt") in the user, admin and superadmin panels.
   Loaded on every panel page via dash_footer. Click a column name to sort. */
(function () {
    if (!window.jQuery || !jQuery.fn.DataTable) { return; }
    jQuery('table.table-dt').each(function () {
        jQuery(this).DataTable({
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            order: [],
            autoWidth: false,
            language: {
                search: 'Search:',
                lengthMenu: 'Show _MENU_ per page',
                info: 'Showing _START_\u2013_END_ of _TOTAL_ records',
                infoEmpty: 'No records found',
                infoFiltered: '(filtered from _MAX_ total)',
                paginate: { first: '\u00AB', previous: '\u2039', next: '\u203A', last: '\u00BB' },
                emptyTable: 'No records found',
                zeroRecords: 'No matching records found'
            }
        });
    });
})();
