<?php
/** Eligible matching-point rewards and their superadmin-confirmed deliveries. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/reward_deliveries.php';
$a = require_superadmin();

$ready = reward_delivery_storage_ready();
$view = get_str('view') === 'history' ? 'history' : 'eligible';
$search = get_str('q');
$rewardFilter = max(0, get_int('reward'));
$statusFilter = get_str('status', 'all');
if (!in_array($statusFilter, ['all', 'delivered', 'in_process', 'not_delivered'], true) || !$ready) { $statusFilter = 'all'; }
$page = max(1, get_int('page', 1));
$baseParams = ['view' => $view];
if ($search !== '') { $baseParams['q'] = $search; }
if ($view === 'eligible' && $rewardFilter) { $baseParams['reward'] = $rewardFilter; }
if ($statusFilter !== 'all') { $baseParams['status'] = $statusFilter; }
$urlFor = function ($pageNumber) use ($baseParams) {
    $params = $baseParams;
    if ($pageNumber > 1) { $params['page'] = $pageNumber; }
    return 'reward_deliveries.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
};

if (is_post()) {
    verify_csrf();
    if (post_str('action') !== 'set_delivery') {
        flash('error', 'Unknown reward delivery action.');
    } else {
        try {
            [$ok, $message] = reward_delivery_set_status((int)post_str('user_id'), (int)post_str('reward_id'),
                post_str('delivery_status'), (int)$a['id']);
            flash($ok ? 'success' : 'error', $message);
        } catch (Throwable $ex) {
            error_log('Reward delivery update failed: ' . $ex->getMessage());
            flash('error', 'The reward status could not be saved. No status change was committed.');
        }
    }
    redirect($urlFor($page));
}

$perPage = 50;
$rows = []; $total = 0; $pages = 1;
$rewardOptions = [];
if ($view === 'eligible') {
    $rewardOptions = q_all("SELECT id, reward_title, points FROM award_rewards WHERE status='active' AND points>0 ORDER BY points,sort_order,id");
    $from = " FROM award_rewards r JOIN users u ON u.reward_points >= r.points";
    if ($ready) { $from .= ' LEFT JOIN reward_delivery_status d ON d.reward_id=r.id AND d.user_id=u.id'; }
    $where = " WHERE r.status='active' AND r.points>0";
    $params = [];
    if ($rewardFilter) { $where .= ' AND r.id=?'; $params[] = $rewardFilter; }
    if ($search !== '') {
        $where .= ' AND (u.username LIKE ? OR u.full_name LIKE ? OR r.reward_title LIKE ?)';
        $params[] = '%' . $search . '%'; $params[] = '%' . $search . '%'; $params[] = '%' . $search . '%';
    }
    if ($statusFilter === 'delivered') { $where .= " AND d.status='delivered'"; }
    if ($statusFilter === 'in_process') { $where .= " AND d.status='in_process'"; }
    if ($statusFilter === 'not_delivered') { $where .= " AND (d.status IS NULL OR d.status='not_delivered')"; }
    $total = (int)q_val('SELECT COUNT(*)' . $from . $where, $params);
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;
    $fields = 'u.id AS user_id,u.username,u.full_name,u.status AS account_status,u.reward_points,
               r.id AS reward_id,r.reward_title,r.points,r.reward_type,r.amount';
    $fields .= $ready ? ",COALESCE(d.status,'not_delivered') AS delivery_status,d.updated_at"
                      : ",'unavailable' AS delivery_status,NULL AS updated_at";
    $rows = q_all('SELECT ' . $fields . $from . $where .
        " ORDER BY u.reward_points DESC,u.id ASC,r.points ASC,r.sort_order ASC,r.id ASC LIMIT $perPage OFFSET $offset", $params);
} elseif ($ready) {
    $from = ' FROM reward_delivery_events e LEFT JOIN reward_delivery_status d ON d.last_event_id=e.id';
    $where = ' WHERE 1=1'; $params = [];
    if ($search !== '') {
        $where .= ' AND (e.member_username LIKE ? OR e.member_name LIKE ? OR e.reward_title LIKE ? OR e.admin_username LIKE ?)';
        for ($i = 0; $i < 4; $i++) { $params[] = '%' . $search . '%'; }
    }
    if ($statusFilter !== 'all') { $where .= ' AND e.status=?'; $params[] = $statusFilter; }
    $total = (int)q_val('SELECT COUNT(*)' . $from . $where, $params);
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;
    $rows = q_all('SELECT e.*,d.last_event_id AS current_event_id' . $from . $where .
        " ORDER BY e.id DESC LIMIT $perPage OFFSET $offset", $params);
}

$deliveryBadgeTypes = ['delivered' => 'success', 'in_process' => 'warning', 'not_delivered' => 'danger'];
$activeKey = 'reward-deliveries';
$pageTitle = 'Reward Deliveries';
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

    <?php if (!$rows): ?>
        <div class="empty-state"><?= $view === 'history' && !$ready ? 'Delivery history is unavailable.' : ($view === 'history' ? 'No delivery changes found.' : 'No eligible member rewards found.') ?></div>
    <?php else: ?>
    <p class="form-hint">Showing <?= number_format(($page - 1) * $perPage + 1) ?>–<?= number_format(min($page * $perPage, $total)) ?> of <?= number_format($total) ?> records.</p>
    <div class="table-wrap" style="box-shadow:none">
        <?php if ($view === 'eligible'): ?>
        <table class="table reward-delivery-table" style="width:100%">
            <thead><tr><th>Member ID</th><th>Member</th><th>Reward</th><th>Matching points</th><th>Required</th><th>Delivery</th><th>Last updated</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr data-delivery-user="<?= (int)$row['user_id'] ?>" data-delivery-reward="<?= (int)$row['reward_id'] ?>">
                    <td><a href="user_view.php?id=<?= (int)$row['user_id'] ?>"><?= e($row['username']) ?></a></td>
                    <td><?= e($row['full_name']) ?><?= $row['account_status'] === 'blocked' ? ' ' . badge('Blocked', 'danger') : '' ?></td>
                    <td><?= e($row['reward_title']) ?><?php if ($row['reward_type'] === 'cash' && (float)$row['amount'] > 0): ?><br><small>Fund: <?= e(money_txt($row['amount'])) ?></small><?php endif; ?></td>
                    <td><?= number_format((int)$row['reward_points']) ?> pts</td>
                    <td><?= number_format((int)$row['points']) ?> pts</td>
                    <td><?= badge(reward_delivery_label($row['delivery_status']), $deliveryBadgeTypes[$row['delivery_status']] ?? 'secondary') ?></td>
                    <td><?= e(dmy($row['updated_at'], true)) ?></td>
                    <td>
                    <?php if ($ready && isset($deliveryBadgeTypes[$row['delivery_status']])): ?>
                        <form class="reward-delivery-actions" method="post" action="<?= e($urlFor($page)) ?>" onsubmit="return confirm('Record this delivery status change? This does not make or reverse a payment.')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="set_delivery">
                            <input type="hidden" name="user_id" value="<?= (int)$row['user_id'] ?>">
                            <input type="hidden" name="reward_id" value="<?= (int)$row['reward_id'] ?>">
                            <?php foreach (['delivered' => 'btn-primary', 'in_process' => 'btn-gold', 'not_delivered' => 'btn-light'] as $choice => $style):
                                $actionLabel = 'Mark ' . strtolower(reward_delivery_label($choice)); ?>
                            <button class="btn <?= e($style) ?> btn-sm" type="submit" name="delivery_status" value="<?= e($choice) ?>" aria-label="<?= e($actionLabel . ': ' . $row['username'] . ', ' . $row['reward_title']) ?>"<?= $row['delivery_status'] === $choice ? ' disabled title="Current status"' : '' ?>><?= e($actionLabel) ?></button>
                            <?php endforeach; ?>
                        </form>
                    <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <table class="table reward-delivery-table" style="width:100%">
            <thead><tr><th>Changed at</th><th>Member</th><th>Reward</th><th>Points at change</th><th>Recorded status</th><th>Superadmin</th><th>Correction</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr data-delivery-event="<?= (int)$row['id'] ?>">
                    <td><?= e(dmy($row['created_at'], true)) ?></td>
                    <td><?= e($row['member_username']) ?><br><small><?= e($row['member_name']) ?></small></td>
                    <td><?= e($row['reward_title']) ?> <small>(<?= number_format((int)$row['required_points']) ?> pts required)</small></td>
                    <td><?= number_format((int)$row['member_points']) ?> pts</td>
                    <td><?= badge(reward_delivery_label($row['status']), $deliveryBadgeTypes[$row['status']] ?? 'secondary') ?></td>
                    <td><?= e($row['admin_name']) ?><br><small><?= e($row['admin_username']) ?></small></td>
                    <td>
                    <?php if ($row['current_event_id'] && in_array($row['status'], ['delivered', 'in_process'], true)): ?>
                        <form class="reward-delivery-actions" method="post" action="<?= e($urlFor($page)) ?>" onsubmit="return confirm('Correct this delivery status? This does not make or reverse a payment.')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="set_delivery">
                            <input type="hidden" name="user_id" value="<?= (int)$row['user_id'] ?>">
                            <input type="hidden" name="reward_id" value="<?= (int)$row['reward_id'] ?>">
                            <?php if ($row['status'] === 'delivered'): ?>
                            <button class="btn btn-gold btn-sm" type="submit" name="delivery_status" value="in_process" aria-label="<?= e('Mark in process: ' . $row['member_username'] . ', ' . $row['reward_title']) ?>">Mark in process</button>
                            <?php endif; ?>
                            <button class="btn btn-light btn-sm" type="submit" name="delivery_status" value="not_delivered" aria-label="<?= e('Mark not delivered: ' . $row['member_username'] . ', ' . $row['reward_title']) ?>">Mark not delivered</button>
                        </form>
                    <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="pagination-nav" aria-label="Reward delivery pages">
        <ul class="pagination">
            <?php if ($page > 1): ?><li class="page-item"><a href="<?= e($urlFor($page - 1)) ?>">Previous</a></li><?php endif; ?>
            <li class="page-item"><span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span></li>
            <?php if ($page < $pages): ?><li class="page-item"><a href="<?= e($urlFor($page + 1)) ?>">Next</a></li><?php endif; ?>
        </ul>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
