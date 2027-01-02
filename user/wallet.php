<?php
/** E-wallet — balance + all transactions */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/member_upline_privacy.php';
$u = require_user();
$wallet = weekly_wallet_snapshot($u['id']);
$u['wallet_balance'] = $wallet['wallet_balance'];
$u['total_earned'] = $wallet['total_earned'];
$u['total_withdrawn'] = $wallet['total_withdrawn'];
$reserved = $wallet['reserved'];
$spendable = $wallet['available'];

$type = get_str('type', '');
$where = "user_id = ?";
$params = [$u['id']];
if ($type === 'credit' || $type === 'debit') {
    $where .= " AND type = ?";
    $params[] = $type;
}
$total = (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE $where", $params);
$rows = q_all("SELECT * FROM wallet_transactions WHERE $where ORDER BY id DESC", $params);

$activeKey = 'wallet';
$pageTitle = 'My Wallet';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="stat-grid">
    <div class="stat-card"><div class="st-ico"><i class="fas fa-wallet" aria-hidden="true"></i></div><div><span>Wallet Balance<br>(includes reserved)</span><b><?= money($u['wallet_balance']) ?></b></div></div>
    <div class="stat-card gold"><div class="st-ico"><i class="fas fa-calendar-alt" aria-hidden="true"></i></div><div><span>Reserved for weekly payouts</span><b><?= money($reserved) ?></b></div></div>
    <div class="stat-card teal"><div class="st-ico"><i class="fas fa-credit-card" aria-hidden="true"></i></div><div><span>Available to spend</span><b><?= money($spendable) ?></b></div></div>
    <div class="stat-card gold"><div class="st-ico"><i class="fas fa-coins" aria-hidden="true"></i></div><div><span>Total Earned (all time)</span><b><?= money($u['total_earned']) ?></b></div></div>
    <div class="stat-card red"><div class="st-ico"><i class="fas fa-university" aria-hidden="true"></i></div><div><span>Total Withdrawn</span><b><?= money($u['total_withdrawn']) ?></b></div></div>
</div>

<div class="card">
    <div class="card-title">
        📜 Wallet Transactions
        <span class="right">
            <a class="btn <?= $type === '' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallet.php">All</a>
            <a class="btn <?= $type === 'credit' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallet.php?type=credit">Credits</a>
            <a class="btn <?= $type === 'debit' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallet.php?type=debit">Debits</a>
        </span>
    </div>

    <?php if (!$rows): ?>
        <div class="empty-state"><span class="es-ico">👛</span>No wallet transactions yet.</div>
    <?php else: ?>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt">
            <thead>
                <tr><th>Date</th><th>Type</th><th>Amount</th><th>Balance After</th><th>Reference</th><th>Note</th></tr>
            </thead>
            <tbody>
<?php foreach ($rows as $r): ?>
            <tr>
                <td><?= dmy($r['created_at'], true) ?></td>
                <td><?= badge(ucfirst($r['type']), $r['type'] === 'credit' ? 'success' : 'danger') ?></td>
                <td style="font-weight:400;color:#000">
                    <?= $r['type'] === 'credit' ? '+' : '−' ?><?= money($r['amount']) ?></td>
                <td><?= money($r['balance_after']) ?></td>
                <td><?= badge(ucfirst($r['ref_type']), 'secondary') ?></td>
                <td><small style="color:#000"><?= e(member_private_text($r['note'])) ?></small></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            </table>
    </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
