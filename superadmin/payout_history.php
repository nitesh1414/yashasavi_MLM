<?php
/** Read-only audit of the same weekly statement before a regeneration. */
require_once __DIR__ . '/../includes/init.php';
require_superadmin();

$statementId = (int)get_str('statement');
$historyId = (int)get_str('history');
$history = q_row("SELECT h.* FROM weekly_payout_regenerations h
                  JOIN payout_statements s ON s.id=h.statement_id
                  WHERE h.id=? AND h.statement_id=?", [$historyId,$statementId]);
if (!$history) {
    flash('error', 'Statement regeneration history was not found.');
    redirect('payouts.php' . ($statementId ? '?statement=' . $statementId : ''));
}
$header = json_decode((string)$history['statement_json'], true);
if (!is_array($header) || (int)($header['id'] ?? 0) !== $statementId || !isset($header['period_date'], $header['run_ts'])) {
    throw new RuntimeException('The saved statement audit is invalid.');
}
$oldRun = json_decode((string)$history['run_json'], true);
$oldRun = is_array($oldRun) ? $oldRun : [];
$rows = payout_statement_history_rows($historyId);
if (get_str('download') !== '') {
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['HISTORICAL - NOT A PAYMENT INSTRUCTION', $statementId,
            $r['username'], $r['full_name'], $r['mobile'], $r['bank_name'], $r['bank_account_no'], $r['bank_ifsc'],
            $r['kyc_status'], $r['bank_ok'] ? 'Completed' : 'Not completed',
            $r['cutoff_self_bv'], $r['cutoff_observed_at'], $r['cutoff_observation_source'],
            $r['cutoff_green_threshold'], $r['cutoff_threshold_source'], $r['cutoff_qualification_rule'],
            $r['gross'], $r['tds'], $r['admin_charge'], $r['net'],
            $r['payout_status_at_regen'], $r['prior_reservation_status'], $r['payout_paid_at_regen'],
            $r['payout_processed_by_regen'], $r['payout_reason_at_regen'], payout_statement_status($r)[0],
            $r['payout_reason'] ?: $r['reason']];
    }
    output_csv('statement-' . $statementId . '-history-' . $historyId . '-not-for-payment.csv',
        ['Historical only', 'Statement', 'User ID', 'Name', 'Mobile', 'Bank Name', 'Account No', 'IFSC', 'KYC', 'Bank Details',
         'Self BV at cutoff', 'BV observed at', 'BV evidence', 'Green threshold at cutoff', 'Threshold evidence', 'Qualification',
         'Gross Amount', 'TDS', 'Admin Charge', 'Net at generation', 'Payout status at regeneration',
         'Reservation status at regeneration', 'Paid at regeneration', 'Processed by at regeneration', 'Reason at regeneration',
         'Current payout status', 'Current reason'], payout_csv_rows($out));
}
$activeKey = 'payouts';
$pageTitle = 'Statement Regeneration History';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>
<div class="card" id="payoutHistory">
    <div class="card-title">Historical contents of statement #<?= $statementId ?>
        <span class="right"><a class="btn btn-outline btn-sm" href="payouts.php?statement=<?= $statementId ?>">← Current statement</a></span>
    </div>
    <p><b>Historical audit only — not a new statement or payment instruction.</b></p>
    <p class="form-hint">This snapshot was retained when the same statement was regenerated on <?= e(dmy($history['regenerated_at'], true)) ?>
        by superadmin #<?= (int)$history['regenerated_by'] ?>. Its report status was <?= e($history['previous_status']) ?>.
        The table shows both the saved request status at regeneration and its current status.
        Released reservations were never debited or refunded.</p>
    <p>Week: <b><?= e(payout_statement_week_label($header)) ?></b> · Previously generated: <?= e(dmy($header['run_ts'], true)) ?></p>
    <?php if (!empty($oldRun['in_process_at'])): ?>
        <p class="form-hint">Previous batch marked In Process <?= e(dmy($oldRun['in_process_at'], true)) ?> by superadmin #<?= (int)($oldRun['in_process_by'] ?? 0) ?>.</p>
    <?php endif; ?>
    <?php if (!empty($oldRun['paid_at'])): ?>
        <p class="form-hint">Previous batch marked Paid <?= e(dmy($oldRun['paid_at'], true)) ?> by superadmin #<?= (int)($oldRun['paid_by'] ?? 0) ?>. This records a confirmation, not a bank transfer.</p>
    <?php endif; ?>
    <p><a class="btn btn-outline btn-sm" href="payout_history.php?statement=<?= $statementId ?>&amp;history=<?= $historyId ?>&amp;download=1">⬇ Download historical CSV</a></p>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table">
            <tr><th>Member</th><th>Bank details</th><th>Cutoff evidence</th><th>Gross</th><th>TDS</th><th>Admin</th><th>Net at generation</th><th>Status at regeneration</th><th>Current payout status</th></tr>
            <?php foreach ($rows as $r): ?>
            <tr>
                <td><b><?= e($r['username']) ?></b><br><?= e($r['full_name']) ?></td>
                <td><?= e($r['bank_name'] ?: '—') ?><br><?= e($r['bank_account_no'] ?: '—') ?><br><?= e($r['bank_ifsc'] ?: '—') ?></td>
                <td><?php if ($r['cutoff_qualification_rule']): ?><?= e($r['cutoff_qualification_rule']) ?> · <?= e(bv($r['cutoff_self_bv'])) ?> BV<br><?= e(dmy($r['cutoff_observed_at'], true)) ?><?php else: ?>Not recorded<?php endif; ?></td>
                <td><?= money($r['gross']) ?></td><td><?= money($r['tds']) ?></td><td><?= money($r['admin_charge']) ?></td><td><?= money($r['net']) ?></td>
                <td><?= e($r['payout_status_at_regen'] ? ucfirst($r['payout_status_at_regen']) : 'No linked request') ?>
                    <?php if ($r['prior_reservation_status']): ?><br><small>Reservation: <?= e($r['prior_reservation_status']) ?></small><?php endif; ?>
                    <?php if ($r['payout_paid_at_regen']): ?><br><small><?= e(dmy($r['payout_paid_at_regen'], true)) ?></small><?php endif; ?>
                    <?php if ($r['payout_processed_by_regen']): ?><br><small>Processed by #<?= (int)$r['payout_processed_by_regen'] ?></small><?php endif; ?>
                    <?php if ($r['payout_reason_at_regen']): ?><br><small><?= e($r['payout_reason_at_regen']) ?></small><?php endif; ?></td>
                <td><?php [$label,$style] = payout_statement_status($r); ?><?= badge($label,$style) ?>
                    <?php if ($r['payout_reason'] || $r['reason']): ?><br><small><?= e($r['payout_reason'] ?: $r['reason']) ?></small><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
            <tr><th colspan="3">TOTAL AT THAT GENERATION</th><th><?= money($header['total_gross']) ?></th><th><?= money($header['total_tds']) ?></th><th><?= money($header['total_admin']) ?></th><th><?= money($header['total_net']) ?></th><th colspan="2"></th></tr>
        </table>
    </div>
</div>
<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
