<?php
/** Eligible matching-point rewards and their superadmin-confirmed deliveries. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/reward_deliveries.php';
require_once __DIR__ . '/../includes/reward_delivery_table.php';
$a = require_superadmin();

$scalar = function ($value, $default = '') { return is_scalar($value) ? trim((string)$value) : $default; };
$boundedText = function ($value, $length) use ($scalar) {
    $value = $scalar($value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
};
$ready = reward_delivery_storage_ready();
$view = $scalar($_GET['view'] ?? '') === 'history' ? 'history' : 'eligible';
$search = $boundedText($_GET['q'] ?? '', 200);
$rewardFilter = max(0, min(4294967295, (int)$scalar($_GET['reward'] ?? 0)));
$statusFilter = $scalar($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'delivered', 'in_process', 'not_delivered'], true) || !$ready) { $statusFilter = 'all'; }
$columns = reward_delivery_table_columns($view, $ready);
$sortKey = reward_delivery_table_sort_key($columns, $scalar($_GET['sort'] ?? ''));
$direction = strtolower($scalar($_GET['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
$page = max(1, min(42949672, (int)$scalar($_GET['page'] ?? 1)));
$baseParams = ['view' => $view];
if ($search !== '') { $baseParams['q'] = $search; }
if ($view === 'eligible' && $rewardFilter) { $baseParams['reward'] = $rewardFilter; }
if ($statusFilter !== 'all') { $baseParams['status'] = $statusFilter; }
if ($sortKey !== '') { $baseParams['sort'] = $sortKey; $baseParams['dir'] = $direction; }
$urlFor = function ($pageNumber, $overrides = []) use ($baseParams) {
    $params = $baseParams;
    foreach ($overrides as $key => $value) {
        if ($value === null) { unset($params[$key]); } else { $params[$key] = $value; }
    }
    if ($pageNumber > 1) { $params['page'] = $pageNumber; } else { unset($params['page']); }
    return 'reward_deliveries.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
};

$tableRequest = false;
if (is_post()) {
    verify_csrf();
    $action = $scalar($_POST['action'] ?? '');
    if ($action === 'delivery_table_data') {
        // POST avoids triggering the superadmin visit-based payout job on every
        // DataTables redraw. It remains role-protected and CSRF-checked.
        $tableRequest = true;
    } elseif ($action === 'set_delivery') {
        try {
            [$ok, $message] = reward_delivery_set_status((int)$scalar($_POST['user_id'] ?? 0), (int)$scalar($_POST['reward_id'] ?? 0),
                $scalar($_POST['delivery_status'] ?? ''), (int)$a['id']);
            flash($ok ? 'success' : 'error', $message);
        } catch (Throwable $ex) {
            error_log('Reward delivery update failed: ' . $ex->getMessage());
            flash('error', 'The reward status could not be saved. No status change was committed.');
        }
        redirect($urlFor($page));
    } else {
        flash('error', 'Unknown reward delivery action.');
        redirect($urlFor($page));
    }
}

if ($tableRequest) {
    $draw = max(0, min(2147483647, (int)$scalar($_POST['draw'] ?? 0)));
    $offset = max(0, min(2147483647, (int)$scalar($_POST['start'] ?? 0)));
    $length = (int)$scalar($_POST['length'] ?? 50);
    $length = $length < 1 ? 50 : min(100, $length);
    $searchRequest = $_POST['search'] ?? [];
    $globalSearch = is_array($searchRequest) ? $boundedText($searchRequest['value'] ?? '', 160) : '';
    $orderRequest = $_POST['order'] ?? [];
    if (is_array($orderRequest) && isset($orderRequest[0]) && is_array($orderRequest[0])) {
        $index = $scalar($orderRequest[0]['column'] ?? '');
        if (ctype_digit($index) && isset($columns[(int)$index]) && $columns[(int)$index][2] !== null) {
            $sortKey = $columns[(int)$index][0];
            $direction = strtolower($scalar($orderRequest[0]['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $result = reward_delivery_table_query($view, $ready, $search, $rewardFilter, $statusFilter,
            $globalSearch, $sortKey, $direction, $offset, $length);
        $data = [];
        foreach ($result['rows'] as $row) { $data[] = reward_delivery_table_render_row($view, $row, $ready, $urlFor($page)); }
        echo json_encode(['draw' => $draw, 'recordsTotal' => $result['total'], 'recordsFiltered' => $result['filtered'], 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $ex) {
        error_log('Reward delivery table failed: ' . $ex->getMessage());
        http_response_code(500);
        echo json_encode(['draw' => $draw, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => [],
            'error' => 'The reward delivery table could not be loaded.']);
    }
    exit;
}

$perPage = 50;
$result = reward_delivery_table_query($view, $ready, $search, $rewardFilter, $statusFilter, '', $sortKey, $direction,
    ($page - 1) * $perPage, $perPage, true);
$rows = $result['rows']; $total = $result['total'];
$page = intdiv($result['offset'], $perPage) + 1;
$pages = max(1, (int)ceil($total / $perPage));
$rewardOptions = $view === 'eligible'
    ? q_all("SELECT id, reward_title, points FROM award_rewards WHERE status='active' AND points>0 ORDER BY points,sort_order,id") : [];
$initialOrderColumn = -1;
foreach ($columns as $i => $column) { if ($column[0] === $sortKey && $sortKey !== '') { $initialOrderColumn = $i; break; } }
$filterKey = hash('sha256', json_encode([$view, $search, $rewardFilter, $statusFilter, $sortKey, $direction]));
$emptyMessage = $view === 'history' && !$ready ? 'Delivery history is unavailable.'
    : ($view === 'history' ? 'No delivery changes found.' : 'No eligible member rewards found.');

$activeKey = 'reward-deliveries';
$pageTitle = 'Reward Deliveries';
$pageScriptsFiles = [url('assets/js/reward-deliveries.js') . '?v=' . APP_VERSION];
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="card">
    <div class="card-title reward-page-heading">
        <span><i class="fas fa-gift" aria-hidden="true"></i> Reward deliveries</span>
        <a class="btn btn-light btn-sm" href="rewards.php">Manage rewards</a>
    </div>
    <nav class="team-filter-buttons reward-tabs" aria-label="Reward delivery views">
        <a class="btn btn-sm <?= $view === 'eligible' ? 'btn-primary' : 'btn-light' ?>" href="reward_deliveries.php?view=eligible"<?= $view === 'eligible' ? ' aria-current="page"' : '' ?>>Eligible members</a>
        <a class="btn btn-sm <?= $view === 'history' ? 'btn-primary' : 'btn-light' ?>" href="reward_deliveries.php?view=history"<?= $view === 'history' ? ' aria-current="page"' : '' ?>>Delivery history</a>
    </nav>
    <?php if (!$ready): ?>
    <div class="alert alert-warning">Delivery status is unavailable. Check the required tables, foreign keys and status columns. Review DATABASE_CHANGES_1.8.57.md and DATABASE_CHANGES_1.8.58.md after taking a backup. No delivery changes can be made until storage is ready.</div>
    <?php endif; ?>

    <form method="get" class="filter-form">
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <?php if ($sortKey !== ''): ?><input type="hidden" name="sort" value="<?= e($sortKey) ?>"><input type="hidden" name="dir" value="<?= e($direction) ?>"><?php endif; ?>
        <div class="form-group"><label for="delivery-search">Search member or reward</label>
            <input class="form-control" id="delivery-search" name="q" value="<?= e($search) ?>" placeholder="Member ID, name or reward"></div>
        <?php if ($view === 'eligible'): ?>
        <div class="form-group"><label for="delivery-reward">Reward</label>
            <select class="form-control" id="delivery-reward" name="reward">
                <option value="0">All rewards</option>
                <?php foreach ($rewardOptions as $option): ?>
                <option value="<?= (int)$option['id'] ?>"<?= $rewardFilter === (int)$option['id'] ? ' selected' : '' ?>><?= e($option['reward_title']) ?> (<?= number_format((int)$option['points']) ?> pts)</option>
                <?php endforeach; ?>
            </select></div>
        <?php endif; ?>
        <div class="form-group"><label for="delivery-status">Status</label>
            <select class="form-control" id="delivery-status" name="status"<?= $ready ? '' : ' disabled' ?>>
                <option value="all">All statuses</option>
                <option value="not_delivered"<?= $statusFilter === 'not_delivered' ? ' selected' : '' ?>>Not delivered</option>
                <option value="in_process"<?= $statusFilter === 'in_process' ? ' selected' : '' ?>>In process</option>
                <option value="delivered"<?= $statusFilter === 'delivered' ? ' selected' : '' ?>>Delivered</option>
            </select></div>
        <button class="btn btn-primary" type="submit">Search</button>
        <?php if ($search !== '' || $rewardFilter || $statusFilter !== 'all'): ?><a class="btn btn-light" href="reward_deliveries.php?view=<?= e($view) ?>">Clear</a><?php endif; ?>
    </form>

    <div class="alert alert-warning" id="reward-table-error" role="alert" hidden></div>
    <?php if ($rows): ?>
    <p class="form-hint" data-delivery-fallback>Showing <?= number_format(($page - 1) * $perPage + 1) ?>–<?= number_format(min($page * $perPage, $total)) ?> of <?= number_format($total) ?> records.</p>
    <?php endif; ?>
    <div class="table-wrap" style="box-shadow:none">
        <table id="reward-deliveries-<?= e($view) ?>" class="table reward-delivery-table" style="width:100%"
            data-delivery-table data-source="<?= e($urlFor($page)) ?>" data-token="<?= e(csrf_token()) ?>"
            data-filter-key="<?= e($filterKey) ?>" data-start="<?= (int)$result['offset'] ?>"
            data-initial-order-column="<?= (int)$initialOrderColumn ?>" data-initial-order-dir="<?= e($direction) ?>"
            data-empty-message="<?= e($emptyMessage) ?>">
            <thead><tr>
                <?php foreach ($columns as $column):
                    [$key, $label, $order] = $column;
                    $nextDirection = $sortKey === $key && $direction === 'asc' ? 'desc' : 'asc';
                    $sortAria = $sortKey === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : ''; ?>
                <th scope="col" data-column="<?= e($key) ?>" data-orderable="<?= $order !== null ? 'true' : 'false' ?>"<?= $sortAria !== '' ? ' aria-sort="' . e($sortAria) . '"' : '' ?>>
                    <?php if ($order !== null): ?><a class="delivery-sort-link" data-delivery-sort href="<?= e($urlFor(1, ['sort' => $key, 'dir' => $nextDirection])) ?>"><?= e($label) ?></a><?php else: ?><?= e($label) ?><?php endif; ?>
                </th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $rendered = reward_delivery_table_render_row($view, $row, $ready, $urlFor($page)); ?>
                <tr<?php foreach ($rendered['DT_RowAttr'] as $attribute => $value): ?> <?= e($attribute) ?>="<?= e($value) ?>"<?php endforeach; ?>>
                    <?php foreach ($columns as $column): ?><td><?= $rendered[$column[0]] ?></td><?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (!$rows): ?><div class="empty-state" data-delivery-fallback><?= e($emptyMessage) ?></div><?php endif; ?>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="pagination-nav" aria-label="Reward delivery pages" data-delivery-fallback>
        <ul class="pagination">
            <?php if ($page > 1): ?><li class="page-item"><a href="<?= e($urlFor($page - 1)) ?>">Previous</a></li><?php endif; ?>
            <li class="page-item"><span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span></li>
            <?php if ($page < $pages): ?><li class="page-item"><a href="<?= e($urlFor($page + 1)) ?>">Next</a></li><?php endif; ?>
        </ul>
    </nav>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
