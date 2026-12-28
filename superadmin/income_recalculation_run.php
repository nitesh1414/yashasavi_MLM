<?php
/** Read-only record of one applied income reconciliation. */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();
$id = get_int('id');
$run = q_row("SELECT r.*, a.username AS admin_name FROM income_recalc_runs r LEFT JOIN admins a ON a.id = r.admin_id WHERE r.id = ?", [$id]);
if (!$run) { flash('error', 'Reconciliation run not found.'); redirect('income_recalculate.php'); }
$entries = q_all("SELECT e.*, u.username FROM income_recalc_entries e LEFT JOIN users u ON u.id = e.user_id WHERE e.run_id = ? ORDER BY e.user_id", [$id]);
$stats = json_decode($run['summary_json'], true) ?: [];
$recordedPlan = json_decode($run['plan_json'], true) ?: [];
if (get_str('export') === '1') {
    $csv = [];
    foreach ($entries as $entry) {
        $record = json_decode($entry['before_json'], true) ?: [];
        $before = $record['values'] ?? []; $after = json_decode($entry['after_json'], true) ?: [];
        $adjust = json_decode($entry['adjustment_json'], true) ?: []; $amounts = $adjust['amounts'] ?? [];
        $oldMatch = $before['matching_state'] ?? []; $oldEvidence = $before['first_match_evidence'] ?? [];
        $newMatch = $after['matching_state'] ?? []; $newEvidence = $after['first_match_evidence'] ?? [];
        $name = $record['username'] ?? ($entry['username'] ?: ('Member #' . $entry['user_id']));
        if (preg_match('/^[=+\-@]/', $name)) { $name = "'" . $name; }
        $ids = $adjust['commission_ids'] ?? [];
        $csv[] = [$entry['user_id'], $name, $record['self_bv'] ?? 0, $record['approved_bv'] ?? 0,
            $record['sponsor_id'] ?? '', $record['placement_id'] ?? '',
            $before['left_bv'] ?? 0, $after['left_bv'] ?? 0, $before['right_bv'] ?? 0, $after['right_bv'] ?? 0,
            $before['pairs'] ?? 0, $after['pairs'] ?? 0, $before['points'] ?? 0, $after['points'] ?? 0,
            $amounts['sponsor'] ?? 0, $amounts['binary'] ?? 0, $amounts['sponsor_matching'] ?? 0, $amounts['rank'] ?? 0,
            $before['wallet'] ?? 0, $after['wallet'] ?? 0, $adjust['net'] ?? 0, implode(' ', $ids),
            $oldMatch['first_bonus_status'] ?? '', $oldMatch['first_parent_id'] ?? '', $oldMatch['first_bonus_amount'] ?? '',
            $oldEvidence['sponsor_id'] ?? '', $oldEvidence['eligible'] ?? '',
            $oldEvidence['source'] ?? (!empty($oldMatch['first_match_seen']) ? 'unknown' : 'no recorded match'),
            $oldEvidence['recalc_run_id'] ?? '', $oldEvidence['recorded_at'] ?? '',
            $newMatch['first_bonus_status'] ?? '', $newEvidence['placement_parent_id'] ?? '', $newEvidence['sponsor_id'] ?? '',
            $newEvidence['eligible'] ?? '', $newEvidence['source'] ?? '', $newEvidence['recalc_run_id'] ?? '',
            $newEvidence['recorded_at'] ?? '', $newMatch['first_bonus_amount'] ?? ''];
    }
    output_csv('income-reconciliation-' . $id . '.csv', ['Member ID', 'Username', 'Saved Self BV', 'Approved order BV',
        'Sponsor ID', 'Placement parent ID', 'Old left BV', 'New left BV', 'Old right BV', 'New right BV',
        'Old pairs', 'New pairs', 'Old points', 'New points', 'Sponsor adjustment', 'Binary adjustment', 'Child bonus adjustment',
        'Rank adjustment', 'Old wallet', 'New wallet', 'Net adjustment', 'Adjustment commission IDs',
        'Old first-match status', 'Old first-match parent ID', 'Old first-match amount',
        'Recorded first-match sponsor ID', 'Recorded eligible', 'Old evidence source', 'Old evidence run', 'Old evidence recorded at',
        'New first-match status', 'New first-match parent ID', 'New first-match sponsor ID', 'New eligible', 'New evidence source',
        'New evidence run', 'New evidence recorded at', 'New first-match amount'], $csv);
}
$activeKey = 'plan'; $pageTitle = 'Income Reconciliation Audit #' . $id;
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>
<div class="card">
    <div class="card-title">📋 Reconciliation audit #<?= (int)$id ?><span class="right"><a class="btn btn-light btn-sm" href="income_recalculate.php">← Preview &amp; runs</a></span></div>
    <p>Applied <?= e(dmy($run['created_at'], true)) ?> by <?= e($run['admin_name'] ?: ('admin #' . $run['admin_id'])) ?>.
       Original commissions, transactions and payouts remain in their ledgers. Adjustments reference this run in their notes.</p>
    <p><b>Members:</b> <?= (int)($stats['members'] ?? 0) ?> · <b>Credits:</b> <?= money($stats['credits'] ?? 0) ?> ·
       <b>Debits:</b> <?= money($stats['debits'] ?? 0) ?> · <b>Net:</b> <?= money($stats['net'] ?? 0) ?></p>
    <p class="form-hint">Snapshot SHA-256: <code><?= e($run['snapshot_hash']) ?></code> · Algorithm: <?= e($recordedPlan['algorithm'] ?? 'unknown') ?>.
       The complete saved plan, ranks and per-member before/after state are retained in the reconciliation audit tables.</p>
</div>
<div class="card">
    <div class="card-title">Member adjustments <span class="right"><a class="btn btn-light btn-sm" href="income_recalculation_run.php?id=<?= (int)$id ?>&amp;export=1">⬇ Download audit CSV</a></span></div>
    <div class="table-wrap"><table class="table table-dt"><thead><tr>
        <th>Member</th><th>Saved / approved Self BV</th><th>Team BV L / R</th><th>Pairs / points</th>
        <th>Sponsor Δ</th><th>Matching Δ</th><th>Child first-match Δ</th><th>Rank Δ</th><th>Wallet</th><th>Commission IDs</th>
    </tr></thead><tbody>
    <?php foreach ($entries as $entry):
        $beforeRecord = json_decode($entry['before_json'], true) ?: [];
        $before = $beforeRecord['values'] ?? [];
        $after = json_decode($entry['after_json'], true) ?: [];
        $adjust = json_decode($entry['adjustment_json'], true) ?: [];
        $d = $adjust['amounts'] ?? []; $ids = $adjust['commission_ids'] ?? [];
    ?>
    <tr>
        <td><b><?= e($beforeRecord['username'] ?? ($entry['username'] ?: ('Member #' . $entry['user_id']))) ?></b></td>
        <td><?= number_format((float)($beforeRecord['self_bv'] ?? 0), 2) ?> / <?= number_format((float)($beforeRecord['approved_bv'] ?? 0), 2) ?></td>
        <td><?= number_format((float)($before['left_bv'] ?? 0), 2) ?> / <?= number_format((float)($before['right_bv'] ?? 0), 2) ?><br>→ <?= number_format((float)($after['left_bv'] ?? 0), 2) ?> / <?= number_format((float)($after['right_bv'] ?? 0), 2) ?></td>
        <td><?= (int)($before['pairs'] ?? 0) ?> / <?= (int)($before['points'] ?? 0) ?><br>→ <?= (int)($after['pairs'] ?? 0) ?> / <?= (int)($after['points'] ?? 0) ?></td>
        <?php foreach (['sponsor', 'binary', 'sponsor_matching', 'rank'] as $type): ?><td><?= money($d[$type] ?? 0) ?></td><?php endforeach; ?>
        <td><?= money($before['wallet'] ?? 0) ?> → <?= money($after['wallet'] ?? 0) ?><br><b>Δ <?= money($adjust['net'] ?? 0) ?></b></td>
        <td><?= $ids ? e(implode(', ', array_map(function ($v) { return '#' . (int)$v; }, $ids))) : '—' ?></td>
    </tr>
    <?php endforeach; ?></tbody></table></div>
</div>
<div class="card" id="first-match-audit">
    <div class="card-title">First-match decision audit</div>
    <p class="form-hint">A reconciled decision uses the relationships in the reviewed snapshot; it is not proof of the historical sponsor.
       Applying a review can replace a previously observed or pending decision. Older audit runs may not contain first-match evidence.</p>
    <div class="table-wrap"><table class="table table-dt"><thead><tr>
        <th>Matched member</th><th>Before event / parent</th><th>Before evidence</th><th>After parent / sponsor</th><th>After decision</th>
    </tr></thead><tbody>
    <?php foreach ($entries as $entry):
        $record = json_decode($entry['before_json'], true) ?: []; $before = $record['values'] ?? [];
        $after = json_decode($entry['after_json'], true) ?: [];
        $old = $before['matching_state'] ?? null; $oldEvidence = $before['first_match_evidence'] ?? null;
        $new = $after['matching_state'] ?? null; $newEvidence = $after['first_match_evidence'] ?? null;
        if ((!$old || empty($old['first_match_seen'])) && (!$new || empty($new['first_match_seen']))) { continue; }
    ?>
    <tr>
        <td><b><?= e($record['username'] ?? ($entry['username'] ?: ('Member #' . $entry['user_id']))) ?></b></td>
        <td><?= e($old['first_bonus_status'] ?? 'none') ?> · parent <?= !empty($old['first_parent_id']) ? '#' . (int)$old['first_parent_id'] : '—' ?></td>
        <td><?php if ($oldEvidence): ?><?= e($oldEvidence['source']) ?> · sponsor <?= !empty($oldEvidence['sponsor_id']) ? '#' . (int)$oldEvidence['sponsor_id'] : '—' ?> ·
            <?= (int)$oldEvidence['eligible'] ? 'Eligible' : 'Not eligible' ?>
            <?php elseif ($old && !empty($old['first_match_seen'])): ?>Unknown — no original sponsor evidence
            <?php else: ?>No prior match recorded<?php endif; ?></td>
        <td><?php if ($newEvidence): ?>Parent <?= !empty($newEvidence['placement_parent_id']) ? '#' . (int)$newEvidence['placement_parent_id'] : '—' ?> /
            sponsor <?= !empty($newEvidence['sponsor_id']) ? '#' . (int)$newEvidence['sponsor_id'] : '—' ?><?php else: ?>—<?php endif; ?></td>
        <td><?php if ($newEvidence): ?><?= (int)$newEvidence['eligible'] ? 'Eligible' : 'Not eligible' ?> · <?= e($new['first_bonus_status'] ?? 'none') ?> ·
            <?= e($newEvidence['source']) ?><?php if (!empty($newEvidence['recalc_run_id'])): ?> #<?= (int)$newEvidence['recalc_run_id'] ?><?php endif; ?>
            <?php else: ?>No recorded decision<?php endif; ?></td>
    </tr>
    <?php endforeach; ?></tbody></table></div>
</div>
<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
