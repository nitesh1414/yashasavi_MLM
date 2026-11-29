<?php
/** E-wallet overview — balances, ledger and manual adjust */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();

if (is_post() && post_str('action') === 'adjust') {
    verify_csrf();
    $userId = (int)post_str('user_id');
    $amount = round((float)post_str('amount'), 2);
    $direction = post_str('direction');
    $note = post_str('note') ?: 'Manual adjustment by admin';
    $target = q_row("SELECT * FROM users WHERE id = ?", [$userId]);
    if (!$target) {
        flash('error', 'User not found.');
    } elseif (!is_finite($amount) || $amount <= 0) {
        flash('error', 'Amount must be positive and finite.');
    } elseif (!in_array($direction, ['credit', 'debit'], true)) {
        flash('error', 'Choose a valid wallet adjustment direction.');
    } else {
        try {
            db_tx(function () use ($target, $amount, $direction, $note, $userId) {
                income_rules_ready(true); // coordinate wallet edits with historical reconciliation
                if ($direction === 'debit') {
                    $newBal = debit_wallet($userId, $amount, 'admin', null, $note);
                    if ($newBal === null) {
                        throw new RuntimeException('Insufficient available wallet balance; weekly payout reservations cannot be debited.');
                    }
                } else {
                    credit_wallet($userId, $amount, 'admin', null, $note);
                }
            });
            flash('success', 'Wallet ' . ($direction === 'debit' ? 'debited' : 'credited') . ' for ' . $target['username'] . '.');
        } catch (Throwable $tx) {
            error_log('Wallet adjustment failed: ' . $tx->getMessage());
            flash('error', $tx instanceof PDOException ? 'Adjustment failed; no changes were saved.' : ($tx->getMessage() ?: 'Adjustment failed.'));
        }
    }
    redirect('wallets.php');
}

$q = get_str('q');
$type = get_str('type');
$where = "1=1";
$params = [];
if ($q !== '') {
    $where .= " AND (u.username LIKE ? OR u.full_name LIKE ? OR t.note LIKE ?)";
    array_push($params, "%$q%", "%$q%", "%$q%");
}
if ($type === 'credit' || $type === 'debit') {
    $where .= " AND t.type = ?";
    $params[] = $type;
}
$total = (int)q_val("SELECT COUNT(*) FROM wallet_transactions t JOIN users u ON u.id = t.user_id WHERE $where", $params);
$rows = q_all("SELECT t.*, u.username, u.full_name FROM wallet_transactions t
               JOIN users u ON u.id = t.user_id
               WHERE $where ORDER BY t.id DESC", $params);
$totalBalance = (float)q_val("SELECT COALESCE(SUM(wallet_balance),0) FROM users WHERE wallet_balance > 0");
$sumCredited = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM commissions WHERE status='credited'");
$sumPaidOut = (float)q_val("SELECT COALESCE(SUM(net_amount),0) FROM payouts WHERE status='paid'");

/* distributor wallet list (filters) */
$wq = trim(get_str('wq'));
$minBal = get_str('min');
$wWhere = "1=1";
$wParams = [];
if ($wq !== '') {
    $wWhere .= " AND (username LIKE ? OR full_name LIKE ? OR mobile LIKE ?)";
    array_push($wParams, "%$wq%", "%$wq%", "%$wq%");
}
if ($minBal !== '') {
    $wWhere .= " AND wallet_balance >= ?";
    $wParams[] = (float)$minBal;
}
$wTotal = (int)q_val("SELECT COUNT(*) FROM users WHERE $wWhere", $wParams);
$wallets = q_all("SELECT u.*, COALESCE(r.reserved,0) AS reserved_amount FROM users u
                  LEFT JOIN (SELECT user_id, SUM(amount) AS reserved FROM weekly_payout_reservations
                             WHERE status='reserved' GROUP BY user_id) r ON r.user_id=u.id
                  WHERE $wWhere ORDER BY u.wallet_balance DESC, u.id ASC", $wParams);

$activeKey = 'wallets';
$pageTitle = 'E-Wallets';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="stat-grid">
    <div class="stat-card gold"><div class="st-ico"><i class="fas fa-wallet" aria-hidden="true"></i></div><div><span>Total Wallet Balance Held</span><b><?= money($totalBalance) ?></b></div></div>
    <div class="stat-card"><div class="st-ico"><i class="fas fa-coins" aria-hidden="true"></i></div><div><span>Income Credited Till Date</span><b><?= money($sumCredited) ?></b></div></div>
    <div class="stat-card"><div class="st-ico"><i class="fas fa-university" aria-hidden="true"></i></div><div><span>Paid Out Till Date</span><b><?= money($sumPaidOut) ?></b></div></div>
</div>

<div class="two-col">
    <div class="card">
        <div class="card-title">
            📜 Wallet Transactions
            <span class="right">
                <a class="btn <?= $type === '' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallets.php">All</a>
                <a class="btn <?= $type === 'credit' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallets.php?type=credit">Credits</a>
                <a class="btn <?= $type === 'debit' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="wallets.php?type=debit">Debits</a>
            </span>
        </div>
        <form method="get" class="filter-form">
            <?php if ($type): ?><input type="hidden" name="type" value="<?= e($type) ?>"><?php endif; ?>
            <div class="form-group"><label>Search</label>
                <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="User or note"></div>
            <button class="btn btn-primary btn-sm" type="submit">Search</button>
        </form>
        <?php if (!$rows): ?>
            <div class="empty-state"><span class="es-ico">👛</span>No transactions found.</div>
        <?php else: ?>
        <div class="table-wrap" style="box-shadow:none">
            <table class="table table-dt">
                <thead>
                    <tr><th>ID</th><th>Date</th><th>User</th><th>Type</th><th>Amount</th><th>After</th><th>Note</th></tr>
                </thead>
                <tbody>
<?php foreach ($rows as $r): ?>
                <tr>
                    <td>#<?= (int)$r['id'] ?></td>
                    <td><?= dmy($r['created_at'], true) ?></td>
                    <td><a href="user_view.php?id=<?= (int)$r['user_id'] ?>"><b><?= e($r['username']) ?></b></a></td>
                    <td><?= badge(ucfirst($r['type']), $r['type'] === 'credit' ? 'success' : 'danger') ?></td>
                    <td style="font-weight:400"><?= $r['type'] === 'credit' ? '+' : '−' ?><?= money($r['amount']) ?></td>
                    <td><?= money($r['balance_after']) ?></td>
                    <td><small style="color:#000"><?= e($r['note']) ?></small></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                </table>
        </div>
        <?php endif; ?>
    </div>

    <div>
        <div class="card">
            <div class="card-title">🛠️ Manual Wallet Adjustment</div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="adjust">
                <div class="form-group">
                    <label>User</label>
                    <?php $userOptions = q_all("SELECT id, username, full_name FROM users ORDER BY id LIMIT 500"); ?>
                    <select class="form-control" name="user_id" required>
                        <option value="">— select user —</option>
                        <?php foreach ($userOptions as $uo): ?>
                            <option value="<?= (int)$uo['id'] ?>"><?= e($uo['username'] . ' — ' . $uo['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-grid2">
                    <div class="form-group">
                        <label>Direction</label>
                        <select class="form-control" name="direction">
                            <option value="credit">Credit (add money)</option>
                            <option value="debit">Debit (remove money)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Amount (₹)</label>
                        <input class="form-control" type="number" step="0.01" min="0.01" name="amount" required>
                    </div>
                </div>
                <div class="form-group">
                    <label>Note (visible to user)</label>
                    <input class="form-control" name="note" placeholder="e.g. Promotional bonus">
                </div>
                <button class="btn btn-primary" type="submit" data-confirm="Apply this wallet adjustment?">Apply Adjustment</button>
            </form>
        </div>

        <div class="card">
            <div class="card-title">👛 Distributor Wallets</div>
            <form method="get" class="filter-form">
                <div class="form-group"><label>Search user</label>
                    <input class="form-control" name="wq" value="<?= e($wq) ?>" placeholder="Username, name or mobile"></div>
                <div class="form-group"><label>Balance ≥</label>
                    <input class="form-control" name="min" value="<?= e($minBal) ?>" placeholder="₹ amount"></div>
                <button class="btn btn-primary btn-sm" type="submit">Filter</button>
            </form>
            <?php if (!$wallets): ?>
                <div class="empty-state"><span class="es-ico">👛</span>No distributor wallets found.</div>
            <?php else: ?>
            <div class="table-wrap" style="box-shadow:none">
                <table class="table table-dt">
                    <thead>
                        <tr><th>Distributor</th><th>Rank</th><th>L / R BV</th><th>Balance</th><th>Weekly reserved</th><th>Available</th><th></th></tr>
                    </thead>
                    <tbody>
<?php foreach ($wallets as $w): ?>
                    <tr>
                        <td><a href="user_view.php?id=<?= (int)$w['id'] ?>"><b><?= e($w['username']) ?></b></a><br>
                            <small style="color:#000"><?= e($w['full_name']) ?></small></td>
                        <td><?= $w['rank_id'] ? e(q_val("SELECT name FROM ranks WHERE id = ?", [$w['rank_id']]) ?: '—') : '—' ?></td>
                        <td><b><?= bv($w['left_bv']) ?></b> / <b><?= bv($w['right_bv']) ?></b></td>
                        <td><b class="text-ok"><?= money($w['wallet_balance']) ?></b></td>
                        <td><?= money($w['reserved_amount']) ?></td>
                        <td><?= money(max(0, (float)$w['wallet_balance'] - (float)$w['reserved_amount'])) ?></td>
                        <td><a class="btn btn-light btn-sm" href="commissions.php?q=<?= urlencode($w['username']) ?>">📜</a></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                    </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
