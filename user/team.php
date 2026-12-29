<?php
/** My team — placement downline by leg, or personally sponsored members. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/member_upline_privacy.php';
$u = require_user();
$uplineUsers = member_upline_users($u);

$type = get_str('type', 'all');
if ($type === 'downline') { $type = 'all'; } // preserve existing links
if (!in_array($type, ['all', 'left', 'right', 'direct'], true)) { $type = 'all'; }
$search = get_str('q');
$children = user_children($u['id']);
$legPaths = ['L' => null, 'R' => null];
foreach (['L', 'R'] as $leg) {
    $path = $children[$leg]['path'] ?? null;
    // A malformed child path must not expose members outside this downline.
    if (is_string($path) && $path !== $u['path'] && strpos($path, $u['path']) === 0) { $legPaths[$leg] = $path; }
}
$likePrefix = function ($path) {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path) . '%';
};
if ($type === 'direct') {
    // Sponsorship and placement are independent; directs can be outside the
    // placement subtree and must not be omitted.
    $where = 'u.sponsor_id = ? AND u.id <> ?';
    $params = [(int)$u['id'], (int)$u['id']];
    $title = 'Direct referrals';
} else {
    $prefix = $type === 'left' ? $legPaths['L'] : ($type === 'right' ? $legPaths['R'] : $u['path']);
    $where = $prefix === null ? '1 = 0' : 'u.id <> ? AND u.path LIKE ?';
    $params = $prefix === null ? [] : [(int)$u['id'], $likePrefix($prefix)];
    $title = $type === 'left' ? 'Left leg' : ($type === 'right' ? 'Right leg' : 'All downline members');
}
if ($search !== '') {
    $where .= ' AND (u.username LIKE ? OR u.full_name LIKE ? OR u.mobile LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
$rows = q_all("SELECT u.id,u.username,u.full_name,u.mobile,u.path,u.is_active,u.status,u.self_bv,u.created_at
               FROM users u WHERE $where ORDER BY u.id DESC", $params);
// A directly sponsored member can also be an upline after a placement or
// sponsor change. Keep that identity out of every member-facing team view.
$rows = array_values(array_filter($rows, function ($row) use ($uplineUsers) {
    return !isset($uplineUsers[(int)$row['id']]);
}));

$activeKey = 'team';
$pageTitle = 'My Team';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="card">
    <div class="card-title team-page-heading">
        <span><i class="fas fa-users" aria-hidden="true"></i> <?= e($title) ?></span>
        <nav class="team-filter-buttons" aria-label="Team filters">
            <?php foreach (['all' => 'All', 'left' => 'Left', 'right' => 'Right', 'direct' => 'Direct'] as $key => $label): ?>
            <a class="btn <?= $type === $key ? 'btn-primary' : 'btn-light' ?> btn-sm" href="team.php?type=<?= e($key) ?>"<?= $type === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

    <form method="get" class="filter-form">
        <input type="hidden" name="type" value="<?= e($type) ?>">
        <div class="form-group">
            <label for="team-search">Search</label>
            <input class="form-control" id="team-search" type="text" name="q" value="<?= e($search) ?>" placeholder="User ID, name or mobile">
        </div>
        <button class="btn btn-primary" type="submit">Search</button>
        <?php if ($search): ?><a class="btn btn-light" href="team.php?type=<?= e($type) ?>">Clear</a><?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <div class="empty-state"><span class="es-ico"><i class="fas fa-users" aria-hidden="true"></i></span>No members found.</div>
    <?php else: ?>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt team-list-table" style="width:100%">
            <thead>
            <tr>
                <th>User</th><th>Name</th><th>Leg relative to you</th>
                <th>Self BV</th><th>Status</th><th>Joined</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
                $relativeLeg = $legPaths['L'] !== null && strpos($r['path'], $legPaths['L']) === 0 ? 'L'
                    : ($legPaths['R'] !== null && strpos($r['path'], $legPaths['R']) === 0 ? 'R' : null);
            ?>
            <tr data-team-member="<?= (int)$r['id'] ?>">
                <td><b><?= e($r['username']) ?></b></td>
                <td><?= e($r['full_name']) ?><br><small style="color:#000"><?= e($r['mobile']) ?></small></td>
                <td><?= $relativeLeg === 'L' ? badge('Left', 'info') : ($relativeLeg === 'R' ? badge('Right', 'warning') : badge('Outside downline', 'secondary')) ?></td>
                <td data-order="<?= (float)$r['self_bv'] ?>"><?= bv($r['self_bv']) ?></td>
                <td>
                    <?= (int)$r['is_active'] ? badge('Active', 'success') : badge('Inactive', 'warning') ?>
                    <?= $r['status'] === 'blocked' ? badge('Blocked', 'danger') : '' ?>
                </td>
                <td data-order="<?= e($r['created_at']) ?>"><?= dmy($r['created_at']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
