<?php
/** Earnings statement — all commissions */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/member_upline_privacy.php';
$u = require_user();

$type = get_str('type');
$where = "c.user_id = ?";
$params = [$u['id']];
if ($type !== '' && in_array($type, ['sponsor', 'binary', 'level', 'rank', 'sponsor_matching', 'car_fund', 'award', 'retail', 'other'], true)) {
    $where .= " AND c.type = ?";
    $params[] = $type;
}
$total = (int)q_val("SELECT COUNT(*) FROM commissions c WHERE $where", $params);
$rows = q_all("SELECT c.*, o.order_no FROM commissions c
               LEFT JOIN orders o ON o.id = c.order_id
               WHERE $where ORDER BY c.id DESC", $params);

$earn = user_earnings_breakdown($u['id']);

$activeKey = 'earnings';
$pageTitle = 'Earnings Statement';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="stat-grid">
    <div class="stat-card"><div class="st-ico"><i class="fas fa-user-plus" aria-hidden="true"></i></div><div><span>Direct Sponsor Income</span><b><?= money($earn['sponsor']) ?></b></div></div>
    <div class="stat-card teal"><div class="st-ico"><i class="fas fa-code-branch" aria-hidden="true"></i></div><div><span>Matching Pair Income</span><b><?= money($earn['binary']) ?></b></div></div>
    <div class="stat-card blue"><div class="st-ico"><i class="fas fa-balance-scale" aria-hidden="true"></i></div><div><span>First-Match Bonus</span><b><?= money($earn['sponsor_matching']) ?></b></div></div>
    <div class="stat-card gold"><div class="st-ico"><i class="fas fa-medal" aria-hidden="true"></i></div><div><span>Rank Rewards (<?= number_format((float)$u['reward_points']) ?> P)</span><b><?= money($earn['rank']) ?></b></div></div>
</div>

<div class="card">
    <div class="card-title">
        💰 Commission Statement (gross income)
        <span class="right">
            <a class="btn <?= $type === '' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="earnings.php">All</a>
            <?php foreach (['sponsor' => 'Direct Sponsor', 'binary' => 'Matching Pair', 'sponsor_matching' => 'Child First-Match', 'rank' => 'Rank Reward'] as $t => $lbl): ?>
                <a class="btn <?= $type === $t ? 'btn-primary' : 'btn-light' ?> btn-sm" href="earnings.php?type=<?= $t ?>"><?= e($lbl) ?></a>
            <?php endforeach; ?>
        </span>
    </div>

    <p class="form-hint" style="margin:6px 0 10px">First-match totals include retained legacy placement-only credits and any reviewed adjustments; see the <a href="plan.php">current plan</a> for today's rule.
        TDS <?= e(get_plan()['tds_percent']) ?>% + Admin <?= e(get_plan()['admin_charge_percent']) ?>% are deducted from the payout amount when a payout is generated — your <a href="wallet.php">wallet balance</a> is before deduction.</p>
    <?php if (!$rows): ?>
        <div class="empty-state"><span class="es-ico">💰</span>No commissions yet. Commissions appear here when orders in your team are approved.</div>
    <?php else: ?>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt">
            <thead>
                <tr><th>Date</th><th>Type</th><th>Order</th><th>Level</th><th>BV</th><th>Amount</th><th>Note</th></tr>
            </thead>
            <tbody>
<?php foreach ($rows as $r): ?>
            <tr>
                <td><?= dmy($r['created_at'], true) ?></td>
                <td><?php $tLabels = ['sponsor' => 'Direct Sponsor', 'binary' => 'Matching', 'level' => 'SP Match', 'rank' => 'Cash Reward', 'sponsor_matching' => 'Child First-Match', 'car_fund' => 'Car Fund', 'award' => 'Award Reward', 'retail' => 'Retail', 'other' => 'Other']; ?>
                    <?= badge($tLabels[$r['type']] ?? ucfirst($r['type']), $r['type'] === 'binary' ? 'info' : ($r['type'] === 'rank' || $r['type'] === 'car_fund' || $r['type'] === 'award' ? 'warning' : 'primary')) ?></td>
                <td><?= e($r['order_no'] ?: '—') ?></td>
                <td><?php
                    if ($r['type'] === 'sponsor' && (int)$r['level'] === 1) { echo 'Left leg'; }
                    elseif ($r['type'] === 'sponsor' && (int)$r['level'] === 2) { echo 'Right leg'; }
                    elseif ($r['level']) { echo 'L' . (int)$r['level']; }
                    else { echo '—'; }
                ?></td>
                <td><?= e($r['bv']) ?></td>
                <td><b style="color:#000"><?= (float)$r['amount'] > 0 ? '+' : '' ?><?= money($r['amount']) ?></b></td>
                <td><small style="color:#000"><?= e(member_private_text($r['note'])) ?></small></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            </table>
    </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
