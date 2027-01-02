/* Server-side DataTables for Reward Deliveries. The original links/forms remain
   usable without JavaScript; every redraw is a CSRF-protected read-only POST. */
(function () {
    var element = document.querySelector('[data-delivery-table]');
    if (!element || !window.jQuery || !jQuery.fn.DataTable) { return; }
    var $ = jQuery;
    var $table = $(element);
    var errorBox = document.getElementById('reward-table-error');
    var headers = Array.prototype.slice.call(element.querySelectorAll('thead th'));
    var columns = headers.map(function (header) {
        var orderable = header.getAttribute('data-orderable') === 'true';
        return { data: header.getAttribute('data-column'), orderable: orderable, searchable: orderable };
    });
    var initialColumn = Number(element.getAttribute('data-initial-order-column'));
    var initialDirection = element.getAttribute('data-initial-order-dir') === 'desc' ? 'desc' : 'asc';
    var initialOrder = initialColumn >= 0 && initialColumn < columns.length && columns[initialColumn].orderable
        ? [[initialColumn, initialDirection]] : [];
    var filterKey = element.getAttribute('data-filter-key');
    var pending = 0;
    var latestDraw = 0;
    function finishRequest() {
        pending = Math.max(0, pending - 1);
        if (!pending) { element.setAttribute('aria-busy', 'false'); }
    }

    // Header links are the no-JavaScript fallback. DataTables makes the
    // headers keyboard-focusable, so avoid a duplicate tab stop on each link.
    // Clicking the link still bubbles to the header's sort handler.
    $table.find('thead a[data-delivery-sort]').attr('tabindex', '-1');
    $table.on('click', 'thead a[data-delivery-sort]', function (event) { event.preventDefault(); });
    $table.DataTable({
        serverSide: true,
        processing: true,
        deferRender: true,
        autoWidth: false,
        orderMulti: false,
        order: initialOrder,
        pageLength: 50,
        displayStart: Number(element.getAttribute('data-start')) || 0,
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
        searchDelay: 350,
        columns: columns,
        // Keep sorting, global search and page after a status form submits,
        // without carrying stale state across a different page-specific filter.
        stateSave: true,
        stateDuration: -1,
        stateSaveParams: function (_settings, state) { state.deliveryFilters = filterKey; },
        stateLoadParams: function (_settings, state) { return state.deliveryFilters === filterKey; },
        ajax: function (request, callback) {
            request.action = 'delivery_table_data';
            request._token = element.getAttribute('data-token');
            latestDraw = Math.max(latestDraw, Number(request.draw) || 0);
            pending++;
            element.setAttribute('aria-busy', 'true');
            $.ajax({
                url: element.getAttribute('data-source'),
                type: 'POST',
                data: request,
                dataType: 'json',
                success: function (response) {
                    try {
                        if (errorBox && Number(request.draw) === latestDraw) { errorBox.hidden = true; errorBox.textContent = ''; }
                        callback(response);
                        // A saved page can disappear when a status change removes
                        // the last row from a filtered result. Return to the last
                        // valid page instead of leaving an empty, stranded view.
                        if (Number(request.draw) === latestDraw && Number(request.start) > 0
                            && Number(response.recordsFiltered) <= Number(request.start)) {
                            $table.DataTable().page('last').draw('page');
                        }
                    } finally { finishRequest(); }
                },
                error: function (xhr) {
                    try {
                        if (errorBox && Number(request.draw) === latestDraw) {
                            errorBox.textContent = xhr.status === 419
                                ? 'Your session token expired. Refresh the page and try again.'
                                : 'The delivery table could not be loaded. Refresh the page or sign in again.';
                            errorBox.hidden = false;
                        }
                        callback({ draw: request.draw, recordsTotal: 0, recordsFiltered: 0, data: [] });
                    } finally { finishRequest(); }
                }
            });
        },
        language: {
            search: 'Search:',
            lengthMenu: 'Show _MENU_ per page',
            info: 'Showing _START_–_END_ of _TOTAL_ records',
            infoEmpty: 'No records found',
            infoFiltered: '(filtered from _MAX_ total)',
            paginate: { first: '«', previous: '‹', next: '›', last: '»' },
            emptyTable: element.getAttribute('data-empty-message') || 'No records found',
            zeroRecords: 'No matching records found',
            processing: 'Loading deliveries…'
        }
    });
    $table.closest('.dataTables_wrapper').addClass('reward-delivery-data');
    document.querySelectorAll('[data-delivery-fallback]').forEach(function (item) { item.hidden = true; });
})();
