<?php
/** Payout requests — approve / reject / mark paid */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();

if (is_post()) {
    verify_csrf();
    $action = post_str('action');
    $id = (int)post_str('id');
    $generation = post_str('generation');
    $visibility = post_str('visibility');
    if (in_array($action, ['report_regenerate', 'report_in_process', 'report_paid', 'report_release', 'report_manual_paid'], true)
        && (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $generation)
            || !preg_match('/^(0|[1-9][0-9]{0,9}):[01]$/D', $visibility))) {
        flash('warning', 'Refresh and review the current statement before processing it.');
        redirect('payouts.php?statement=' . $id);
    }
    try {
        if ($action === 'paid' || $action === 'reject') {
            [$ok, $msg] = process_payout($id, $action, $a['id'], post_str('reason'));
            $ok ? flash('success', $msg) : flash('error', $msg);
        }
        if ($action === 'report_regenerate') {
            if (post_str('confirm_regenerate') !== '1') {
                flash('warning', 'Confirm that you reviewed the existing report and any external transfers before regenerating.');
                redirect('payouts.php?statement=' . $id);
            }
            [$ok, $msg, $stats] = regenerate_weekly_payout_report($id, $a['id'], (int)$generation, $visibility);
            $ok ? flash('success', $msg) : flash('warning', $msg);
            redirect('payouts.php?statement=' . ($ok ? (int)$stats['statement_id'] : $id));
        }
        if ($action === 'report_manual_paid') {
            if (post_str('confirm_manual_paid') !== '1' || !preg_match('/^[a-f0-9]{64}$/D', post_str('manual_token'))) {
                flash('warning', 'Confirm the external payments and refresh the report before recording them.');
                redirect('payouts.php?statement=' . $id);
            }
            [$ok, $msg] = confirm_weekly_manual_payments($id, $a['id'], (int)$generation, $visibility, post_str('manual_token'));
            $ok ? flash('success', $msg) : flash('warning', $msg);
            redirect('payouts.php?statement=' . $id);
        }
        if (in_array($action, ['report_in_process', 'report_paid', 'report_release'], true)) {
            if ($action === 'report_release' && post_str('confirm_release') !== '1') {
                flash('warning', 'Confirm that no external transfer was made for these reservations before releasing them.');
                redirect('payouts.php?statement=' . $id);
            }
            $reportAction = substr($action, 7);
            [$ok, $msg] = process_weekly_payout_report($id, $reportAction, $a['id'], (int)$generation, $visibility);
            $ok ? flash('success', $msg) : flash('warning', $msg);
            redirect('payouts.php?statement=' . $id);
        }
        if ($action === 'generate') {
            // Manual catch-up can include the newly completed week on Sunday.
            $results = weekly_payout_run_due();
            $latest = weekly_latest_completed_saturday();
            $run = q_row("SELECT * FROM weekly_payout_runs WHERE period_end=?", [$latest]);
            if (!$results && $run) {
                flash('info', $run['status'] === 'legacy'
                    ? 'A legacy statement already exists for this week; it was left unchanged.'
                    : 'This weekly report has already been generated; no duplicate was created.');
            } elseif ($results) {
                $created = array_sum(array_map(function ($r) { return $r['outcome'] === 'created' ? 1 : 0; }, $results));
                flash('success', $created . ' weekly report(s) generated; existing legacy reports were left unchanged. No bank transfers were initiated.'
                    . (count($results) === 52 && !$run ? ' More weeks remain; run catch-up again.' : ''));
            } else {
                flash('warning', 'No weekly report is due. Check the scheduler history if a completed week is missing.');
            }
            $viewId = (int)($run['statement_id'] ?? 0);
            if (!$viewId && $results) { $viewId = (int)end($results)['statement_id']; }
            redirect('payouts.php' . ($viewId ? '?statement=' . $viewId : ''));
        }
    } catch (Throwable $ex) {
        error_log('Payout operation failed: ' . $ex->getMessage());
        flash('error', $ex instanceof PDOException ? 'Payout operation failed; no changes were saved.' : $ex->getMessage());
    }
    if (strpos($action, 'report_') === 0 && $id > 0) { redirect('payouts.php?statement=' . $id); }
    redirect('payouts.php' . (get_str('status') ? '?status=' . urlencode(get_str('status')) : ''));
}

/* report run view / bank-report CSV download */
$runTs = get_str('run');
$runRows = [];
if ($runTs !== '') {
    $runRows = payout_report_rows($runTs);
}

/* payout statement view */
$statementId = (int)get_str('statement');
$statement = $statementId ? payout_statement($statementId) : null;
$statementRows = $statement ? payout_statement_rows($statement['id']) : [];
if ($statement && get_str('download') !== '') {
    $out = [];
    foreach ($statementRows as $r) {
        $out[] = [$statement['superseded_by'] ? 'SUPERSEDED - HISTORICAL' : ((int)$statement['regeneration_count'] ? 'CURRENT - REGENERATED IN PLACE' : ($statement['source_statement_id'] ? 'OUTSTANDING-ONLY REVISION' : 'CURRENT')),
                  $statement['superseded_by'], $statement['source_statement_id'],
                  $r['username'], $r['full_name'], $r['mobile'],
                  $r['bank_name'], $r['bank_account_no'], $r['bank_ifsc'], $r['bank_holder'],
                  $r['kyc_status'], $r['bank_ok'] ? 'Completed' : 'Not completed',
                  $r['cutoff_self_bv'], $r['cutoff_observed_at'], $r['cutoff_observation_source'],
                  $r['cutoff_green_threshold'], $r['cutoff_threshold_source'], $r['cutoff_qualification_rule'],
                  $r['gross'], $r['tds'], $r['admin_charge'], $r['net'], payout_statement_status($r)[0],
                  $r['payout_status'] === 'paid' ? '' : ($r['payout_reason'] ?: $r['reason'])];
    }
    output_csv('payout-statement-' . (int)$statement['id'] . '-' . date('Ymd', strtotime($statement['run_ts'])) . '.csv',
        ['Statement state', 'Superseded by statement', 'Revision of statement', 'User ID', 'Name', 'Mobile', 'Bank Name', 'Account No', 'IFSC', 'Account Holder', 'KYC', 'Bank Details',
         'Self BV at cutoff', 'BV observed at', 'BV evidence', 'Green threshold at cutoff', 'Threshold evidence', 'Qualification',
         'Gross Amount', 'TDS', 'Admin Charge', 'Net at generation', 'Current payout status', 'Reason'], payout_csv_rows($out));
}
$showHidden = get_str('hidden') === '1';
$recentStatements = q_all("SELECT s.*, w.status AS report_status, h.id AS hide_id,h.hidden_at,h.hidden_by,
                                  COALESCE(successor.statement_id,CASE WHEN period_run.status<>'legacy' AND period_run.statement_id<>s.id THEN period_run.statement_id END) AS superseded_by
                           FROM payout_statements s
                           LEFT JOIN weekly_payout_runs w ON w.statement_id=s.id
                           LEFT JOIN weekly_payout_runs period_run ON period_run.period_end=s.period_date
                           LEFT JOIN weekly_payout_generations successor ON successor.source_statement_id=s.id
                           LEFT JOIN weekly_payout_statement_hides h ON h.statement_id=s.id AND h.active_hide=1
                           WHERE h.id IS " . ($showHidden ? 'NOT NULL' : 'NULL') . "
                           ORDER BY s.period_date DESC, s.id DESC");
$periodRun = $statement ? q_row("SELECT * FROM weekly_payout_runs WHERE period_end=?", [$statement['period_date']]) : null;
$hiddenStatement = $statement ? weekly_payout_statement_hidden($statement['id']) : null;
$visibilityVersion = $statement ? weekly_payout_visibility_version($statement['id']) : '0:0';
$visibilityHistory = $statement ? q_all("SELECT id,hidden_at,hidden_by,restored_at,restored_by,dependency_json
                                        FROM weekly_payout_statement_hides WHERE statement_id=? ORDER BY id DESC", [(int)$statement['id']]) : [];
$regenerationHistory = $statement ? q_all("SELECT id,regenerated_at,regenerated_by,previous_status,released_count
                                            FROM weekly_payout_regenerations WHERE statement_id=? ORDER BY id DESC", [(int)$statement['id']]) : [];
$manualHistory = $statement ? q_all("SELECT c.row_id,c.confirmed_by,c.confirmed_at,c.prior_state_json,
                                            r.username,p.amount,p.net_amount
                                     FROM weekly_payout_manual_confirmations c
                                     JOIN payout_statement_rows r ON r.id=c.row_id AND r.statement_id=c.statement_id
                                     JOIN payouts p ON p.id=c.payout_id AND p.user_id=r.user_id
                                     WHERE c.statement_id=? ORDER BY c.confirmed_at DESC,c.row_id DESC", [(int)$statement['id']]) : [];
$canRegenerate = $statement && !$hiddenStatement && !$statement['superseded_by'] && weekly_valid_period($statement['period_date'])
    && (!$periodRun || $periodRun['status'] === 'legacy' || (int)$periodRun['statement_id'] === (int)$statement['id'])
    && (!$periodRun || $periodRun['status'] !== 'in_process');
if (get_str('download') !== '' && $runTs !== '') {
    $out = [];
    foreach ($runRows as $r) {
        $snapshot = $r['superseded_by'] ? 'SUPERSEDED - HISTORICAL'
            : ($r['history_id'] ? 'HISTORICAL - BEFORE REGENERATION'
                : (!$r['weekly_statement_id'] ? 'LEGACY / MANUAL - VERIFY' : ($r['source_statement_id'] ? 'OUTSTANDING-ONLY REVISION' : 'CURRENT WEEKLY')));
        $out[] = [$snapshot, $r['weekly_statement_id'], $r['superseded_by'], $r['request_no'], $r['username'], $r['full_name'], $r['mobile'],
                  $r['bank_name'], $r['bank_account_no'], $r['bank_ifsc'], $r['bank_holder'],
                  $r['amount'], $r['tds_amount'], $r['admin_charge'], $r['net_amount'],
                  payout_record_status($r)[0], $r['created_at'], $r['paid_at']];
    }
    output_csv('payout-report-' . date('Ymd', strtotime($runTs)) . '.csv',
        ['Snapshot (not a payment instruction)', 'Weekly statement', 'Superseded by statement',
         'Request No', 'User ID', 'Name', 'Mobile', 'Bank Name', 'Account No', 'IFSC', 'Account Holder',
         'Gross Amount', 'TDS', 'Admin Charge', 'Net Payable', 'Status', 'Generated On', 'Paid On'], payout_csv_rows($out));
}

$status = get_str('status');
if (!in_array($status, ['', 'pending', 'paid', 'rejected'], true)) { $status = ''; }
$q = get_str('q');
$where = "1=1";
$params = [];
if ($status !== '') { $where .= " AND p.status = ?"; $params[] = $status; }
if ($q !== '') {
    $where .= " AND (p.request_no LIKE ? OR u.username LIKE ? OR u.full_name LIKE ?)";
    array_push($params, "%$q%", "%$q%", "%$q%");
}
$total = (int)q_val("SELECT COUNT(*) FROM payouts p JOIN users u ON u.id = p.user_id WHERE $where", $params);
$sumPending = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM payouts p JOIN users u ON u.id=p.user_id WHERE p.status='pending'" . ($status === 'pending' ? " AND $where" : ''), $status === 'pending' ? $params : []);
$sumPaid = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM payouts WHERE status='paid'");
$rows = q_all("SELECT p.*, u.username, u.full_name, COALESCE(wr.statement_id,ar.statement_id) AS weekly_statement_id,
                      (m.payout_id IS NOT NULL) AS manual_paid,
                      COALESCE(wr.status,ar.status) AS reservation_status, ar.regeneration_id AS history_id, w.status AS report_status
               FROM payouts p JOIN users u ON u.id = p.user_id
               LEFT JOIN weekly_payout_manual_confirmations m ON m.payout_id=p.id
               LEFT JOIN weekly_payout_reservations wr ON wr.payout_id=p.id
               LEFT JOIN weekly_payout_reservation_archive ar ON ar.payout_id=p.id
               LEFT JOIN weekly_payout_runs w ON w.statement_id=COALESCE(wr.statement_id,ar.statement_id)
               WHERE $where ORDER BY FIELD(p.status,'pending','paid','rejected'), p.id DESC", $params);

if (get_str('export') === '1') {
    $expStatus = $status ?: 'pending';
    $all = q_all("SELECT p.*, u.username, u.full_name, (m.payout_id IS NOT NULL) AS manual_paid,
                         COALESCE(wr.status,ar.status) AS reservation_status, w.status AS report_status
                  FROM payouts p JOIN users u ON u.id=p.user_id
                  LEFT JOIN weekly_payout_manual_confirmations m ON m.payout_id=p.id
                  LEFT JOIN weekly_payout_reservations wr ON wr.payout_id=p.id
                  LEFT JOIN weekly_payout_reservation_archive ar ON ar.payout_id=p.id
                  LEFT JOIN weekly_payout_runs w ON w.statement_id=COALESCE(wr.statement_id,ar.statement_id)
                  WHERE p.status=? ORDER BY p.id DESC", [$expStatus]);
    $out = [];
    foreach ($all as $r) {
        $out[] = [$r['request_no'], $r['username'], $r['full_name'], $r['bank_name'], $r['bank_account_no'],
                  $r['bank_ifsc'], $r['amount'], $r['tds_amount'], $r['admin_charge'], $r['net_amount'],
                  payout_record_status($r)[0], $r['created_at'], $r['paid_at']];
    }
    output_csv('payouts-' . $expStatus . '.csv',
        ['Request No', 'User ID', 'Name', 'Bank', 'Account No', 'IFSC', 'Amount', 'TDS', 'Charge', 'Net', 'Status', 'Requested', 'Paid'], payout_csv_rows($out));
}

$manualRows = $statement && !$statement['superseded_by'] ? weekly_manual_payment_rows($statement['id']) : [];
$manualToken = $manualRows ? weekly_manual_payment_token($manualRows, $statement['report_status']) : '';
$manualPending = 0; $manualNet = 0.0;
foreach ($manualRows as $manualRow) {
    $isPaid = $manualRow['payout_status'] === 'paid' && ($manualRow['reservation_status'] === 'paid'
        || ($statement['report_status'] === null && $manualRow['reservation_status'] === null));
    if (!$isPaid) {
        $manualPending++;
        $manualNet = round($manualNet + (float)$manualRow['net'], 2);
    }
}
$manualReady = false; $manualReadiness = '';
if ($statement && !$statement['superseded_by'] && !$hiddenStatement && $manualPending > 0 && $manualToken !== '') {
    try {
        [$manualReady,$manualReadiness] = confirm_weekly_manual_payments($statement['id'], $a['id'],
            (int)$statement['regeneration_token'], $visibilityVersion, $manualToken, true);
    } catch (Throwable $ex) {
        error_log('Manual payout funding check failed: ' . $ex->getMessage());
        $manualReadiness = $ex instanceof PDOException ? 'Funding check failed. No payments were recorded.' : $ex->getMessage();
    }
}

$statementCounts = ['paid' => 0, 'reserved' => 0, 'unpaid' => 0, 'paid_gross' => 0.0, 'paid_net' => 0.0];
foreach ($statementRows as $r) {
    if ($r['payout_status'] === 'paid') {
        $statementCounts['paid']++;
        $statementCounts['paid_gross'] += (float)$r['gross'];
        $statementCounts['paid_net'] += (float)$r['net'];
    } elseif ($r['reservation_status'] === 'reserved' && $r['payout_status'] === 'pending') {
        $statementCounts['reserved']++;
    } else { $statementCounts['unpaid']++; }
}

$activeKey = 'payouts';
$pageTitle = 'Payouts';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="stat-grid">
    <div class="stat-card gold"><div class="st-ico"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div><div><span>Pending Payout Amount</span><b><?= money($sumPending) ?></b></div></div>
    <div class="stat-card"><div class="st-ico"><i class="fas fa-check-circle" aria-hidden="true"></i></div><div><span>Total Paid Till Date</span><b><?= money($sumPaid) ?></b></div></div>
</div>

<?php if ($statement): ?>
<div class="card no-print" style="border:1px solid var(--line)">
    <div class="card-title">Report #<?= (int)$statement['id'] ?> status
        <?php [$reportLabel, $reportStyle] = $statement['superseded_by'] ? ['Superseded', 'secondary'] : weekly_report_status($statement['report_status']); ?>
        <?= badge($reportLabel, $reportStyle) ?>
    </div>
    <?php if ($hiddenStatement): ?>
        <div class="alert alert-warning">This statement is hidden from the main list. Its payouts and reservations remain active, and members can still see their records. Restore it before regenerating this week.</div>
        <form method="post" action="payout_delete.php" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="hide_id" value="<?= (int)$hiddenStatement['id'] ?>">
            <button type="submit" class="btn btn-outline btn-sm">Restore Statement</button>
        </form>
    <?php else: ?>
        <p><a class="btn btn-danger btn-sm" href="payout_delete.php?id=<?= (int)$statement['id'] ?>">Delete Statement</a>
            <small class="panel-description">Reviews dependencies and hides the statement; financial records remain intact.</small></p>
    <?php endif; ?>
    <?php if ($statement['superseded_by']): ?>
        <p class="panel-status">Superseded by <a href="payouts.php?statement=<?= (int)$statement['superseded_by'] ?>">statement #<?= (int)$statement['superseded_by'] ?></a><?php if ($statement['superseded_at']): ?>
            · <?= e(dmy($statement['superseded_at'], true)) ?><?php endif; ?><?php if ($statement['superseded_by_admin']): ?> · superadmin #<?= (int)$statement['superseded_by_admin'] ?><?php endif; ?></p>
    <?php elseif ($statement['report_status'] !== null): ?>
    <p class="panel-status">Paid: <?= (int)$statementCounts['paid'] ?> · Reserved: <?= (int)$statementCounts['reserved'] ?> ·
        Unpaid: <?= (int)$statementCounts['unpaid'] ?> · Paid gross: <?= money($statementCounts['paid_gross']) ?> ·
        Paid net: <?= money($statementCounts['paid_net']) ?></p>
    <?php if ($statement['report_status'] !== 'paid'): ?>
    <?php if ($statementCounts['reserved'] === 0): ?><p class="panel-status">No reserved payouts. Mark Report Paid leaves unpaid members unpaid.</p><?php endif; ?>
    <div class="table-actions">
        <?php if ($statement['report_status'] === 'unpaid'): ?>
        <form method="post" class="inline-form" data-confirm="Mark the report In process? Reserved funds remain in member wallets.">
            <?= csrf_field() ?><input type="hidden" name="action" value="report_in_process"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="generation" value="<?= (int)$statement['regeneration_token'] ?>"><input type="hidden" name="visibility" value="<?= e($visibilityVersion) ?>">
            <button class="btn btn-outline btn-sm" type="submit">Mark In Process</button>
        </form>
        <?php endif; ?>
        <form method="post" class="inline-form" data-confirm="<?= $statementCounts['reserved'] ? 'Confirm payment has been arranged separately? This records Paid and debits all still-eligible reservations once. No bank transfer is sent.' : 'Finalize this report as Paid with no reserved payouts? Ineligible members remain unpaid; no bank transfer is sent.' ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="report_paid"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="generation" value="<?= (int)$statement['regeneration_token'] ?>"><input type="hidden" name="visibility" value="<?= e($visibilityVersion) ?>">
            <button class="btn btn-primary btn-sm" type="submit">Mark Report Paid</button>
        </form>
        <?php if ($statementCounts['reserved'] > 0): ?>
        <form method="post" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="report_release"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="generation" value="<?= (int)$statement['regeneration_token'] ?>"><input type="hidden" name="visibility" value="<?= e($visibilityVersion) ?>">
            <label style="display:block;margin:8px 0"><input type="checkbox" name="confirm_release" value="1" required>
                I verified that no external transfer was made for these reservations.</label>
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Release ALL remaining reservations without paying? Members remain unpaid, and their funds become available. Confirm that no external transfer was made first.">Release Reservations (Unpaid)</button>
        </form>
        <?php endif; ?>
    </div>
    <?php else: ?>
        <p class="form-hint">This batch is final and cannot debit the same reservation again. Marking paid did not initiate a bank transfer.</p>
    <?php endif; ?>
    <?php else: ?>
        <p class="panel-status">Paid: <?= (int)$statementCounts['paid'] ?> · Unpaid: <?= (int)$statementCounts['unpaid'] ?> ·
            Paid gross: <?= money($statementCounts['paid_gross']) ?> · Paid net: <?= money($statementCounts['paid_net']) ?></p>
    <?php endif; ?>
    <?php if (!$statement['superseded_by'] && !$hiddenStatement && $manualPending > 0 && $manualToken !== ''): ?>
    <form method="post" class="manual-report-payment" data-submit-confirm="Record every remaining report row as paid? This does not send a bank transfer.">
        <?= csrf_field() ?><input type="hidden" name="action" value="report_manual_paid"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="generation" value="<?= (int)$statement['regeneration_token'] ?>"><input type="hidden" name="visibility" value="<?= e($visibilityVersion) ?>"><input type="hidden" name="manual_token" value="<?= e($manualToken) ?>">
        <p class="panel-status" role="status"><?= e($manualReadiness) ?></p>
        <label style="display:block;margin:10px 0"><input type="checkbox" name="confirm_manual_paid" value="1" required>
            I confirm that <?= (int)$manualPending ?> unpaid member(s) received <?= money($manualNet) ?> in total outside this application.</label>
        <button class="btn btn-primary btn-sm" type="submit" <?= $manualReady ? '' : 'disabled' ?>>Pay All Manually</button>
    </form>
    <?php endif; ?>
    <?php if ($statement['source_statement_id']): ?>
        <?php $oldRun = json_decode((string)$statement['source_run_json'], true); ?>
        <p class="panel-status">Revision of <a href="payouts.php?statement=<?= (int)$statement['source_statement_id'] ?>">statement #<?= (int)$statement['source_statement_id'] ?></a>
            · Previous status: <?= e($statement['source_status']) ?> · superadmin #<?= (int)$statement['generated_by'] ?>
            <?php if (is_array($oldRun) && !empty($oldRun['paid_at'])): ?>· Original marked paid <?= e(dmy($oldRun['paid_at'], true)) ?> by #<?= (int)$oldRun['paid_by'] ?><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($statement['threshold_source'] !== null): ?>
        <p class="panel-status">Cutoff: <?= (int)$statement['excluded_ineligible'] ?> ineligible · <?= (int)$statement['excluded_unverified'] ?> unverified ·
            Green threshold: <?= $statement['cutoff_threshold'] === null ? 'not verifiable' : e(bv($statement['cutoff_threshold'])) . ' BV' ?>
            (<?= e($statement['threshold_source']) ?>)</p>
    <?php endif; ?>
    <?php if ($regenerationHistory): ?>
        <details style="margin:10px 0">
            <summary>Regeneration history (<?= count($regenerationHistory) ?>)</summary>
            <p class="form-hint">The same statement was updated; these read-only snapshots preserve its earlier contents and are not new payment instructions.</p>
            <ul>
                <?php foreach ($regenerationHistory as $history): ?>
                <li><?= e(dmy($history['regenerated_at'], true)) ?> · superadmin #<?= (int)$history['regenerated_by'] ?> · previous status <?= e($history['previous_status']) ?> · <?= (int)$history['released_count'] ?> reservation(s) released —
                    <a href="payout_history.php?statement=<?= (int)$statement['id'] ?>&amp;history=<?= (int)$history['id'] ?>">View previous contents</a></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <?php if ($manualHistory): ?>
        <details style="margin:10px 0">
            <summary>Manual payment history (<?= count($manualHistory) ?>)</summary>
            <ul>
                <?php foreach ($manualHistory as $event): $prior = json_decode((string)$event['prior_state_json'], true); ?>
                <li><?= e($event['username']) ?> · gross <?= money($event['amount']) ?> · net <?= money($event['net_amount']) ?> ·
                    <?= e(dmy($event['confirmed_at'], true)) ?> · superadmin #<?= (int)$event['confirmed_by'] ?>
                    <?php if (is_array($prior) && ($prior['reservation_status'] ?? null) === 'released'): ?>· previously released<?php endif; ?>
                    <?php if (is_array($prior) && !empty($prior['legacy_wallet_evidence'])): ?>· <?= ($prior['payout_status'] ?? '') === 'rejected' ? 'previously rejected / refunded' : 'previously held' ?><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <?php if ($visibilityHistory): ?>
        <details style="margin:10px 0">
            <summary>Statement visibility history (<?= count($visibilityHistory) ?>)</summary>
            <ul>
                <?php foreach ($visibilityHistory as $event): $reviewed = json_decode((string)$event['dependency_json'], true); ?>
                <li>Hidden <?= e(dmy($event['hidden_at'], true)) ?> by superadmin #<?= (int)$event['hidden_by'] ?>
                    <?php if (is_array($reviewed)): ?>— reviewed <?= (int)($reviewed['payouts']['pending'] ?? 0) ?> pending request(s), <?= (int)($reviewed['payouts']['paid'] ?? 0) ?> paid request(s), and <?= (int)($reviewed['reservations']['reserved'] ?? 0) ?> active reservation(s)<?php endif; ?>.
                    <?php if ($event['restored_at']): ?>Restored <?= e(dmy($event['restored_at'], true)) ?> by superadmin #<?= (int)$event['restored_by'] ?>.<?php else: ?>Currently hidden.<?php endif; ?>
                    <?php if (is_array($reviewed)): ?>
                    <details>
                        <summary>Reviewed dependencies at hide</summary>
                        <p class="form-hint">Historical review, not a current payment instruction.</p>
                        <ul>
                            <li>Weekly run: <?= e($reviewed['run']['status'] ?? 'no run marker') ?></li>
                            <li>Statement rows: <?= (int)($reviewed['rows']['current_rows'] ?? 0) ?> current, <?= (int)($reviewed['rows']['historical_rows'] ?? 0) ?> historical, <?= (int)($reviewed['rows']['inconsistent_links'] ?? 0) ?> inconsistent links</li>
                            <li>Payout requests: <?= (int)($reviewed['payouts']['pending'] ?? 0) ?> pending (<?= money($reviewed['payouts']['pending_gross'] ?? 0) ?> gross), <?= (int)($reviewed['payouts']['paid'] ?? 0) ?> paid, <?= (int)($reviewed['payouts']['rejected'] ?? 0) ?> rejected, <?= (int)($reviewed['payouts']['missing'] ?? 0) ?> missing</li>
                            <li>Reservations: <?= (int)($reviewed['reservations']['reserved'] ?? 0) ?> reserved (<?= money($reviewed['reservations']['reserved_gross'] ?? 0) ?> gross), <?= (int)($reviewed['reservations']['paid'] ?? 0) ?> paid, <?= (int)($reviewed['reservations']['released'] ?? 0) ?> released</li>
                            <li>Archived reservations: <?= (int)($reviewed['archived_reservations']['paid'] ?? 0) ?> paid, <?= (int)($reviewed['archived_reservations']['released'] ?? 0) ?> released</li>
                            <li>Qualification evidence: <?= (int)($reviewed['qualifications']['current'] ?? 0) ?> current, <?= (int)($reviewed['qualifications']['historical'] ?? 0) ?> historical; <?= (int)($reviewed['regenerations']['total'] ?? 0) ?> previous generation(s)</li>
                            <li>Linked revision statements: earlier <?= !empty($reviewed['lineage']['source']) ? '#' . (int)$reviewed['lineage']['source'] : 'none' ?>, later <?= !empty($reviewed['lineage']['successor']) ? '#' . (int)$reviewed['lineage']['successor'] : 'none' ?></li>
                        </ul>
                    </details>
                    <?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <?php if ($canRegenerate): ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="report_regenerate"><input type="hidden" name="id" value="<?= (int)$statement['id'] ?>"><input type="hidden" name="generation" value="<?= (int)$statement['regeneration_token'] ?>"><input type="hidden" name="visibility" value="<?= e($visibilityVersion) ?>">
            <label style="display:block;margin:8px 0"><input type="checkbox" name="confirm_regenerate" value="1" required>
                I reviewed this report and checked any external transfers before regenerating.</label>
            <button class="btn btn-outline btn-sm" type="submit" data-confirm="Regenerate this same statement with outstanding amounts? Unpaid reservations will be released and recalculated. Paid and legacy held requests stay intact and are subtracted. Check for any external transfer first. No wallet debit, refund or bank transfer occurs now.">Regenerate Statement</button>
        </form>
    <?php elseif (!$statement['superseded_by'] && !weekly_valid_period($statement['period_date'])): ?>
        <p class="panel-status">Regeneration unavailable: invalid historical cutoff.</p>
    <?php elseif (!$statement['superseded_by'] && $periodRun && $periodRun['status'] === 'in_process' && (int)$periodRun['statement_id'] === (int)$statement['id']): ?>
        <p class="panel-status">Regeneration unavailable: report In Process.</p>
    <?php elseif (!$statement['superseded_by'] && $periodRun && $periodRun['statement_id'] && (int)$periodRun['statement_id'] !== (int)$statement['id']): ?>
        <p class="panel-status">Current statement: <a href="payouts.php?statement=<?= (int)$periodRun['statement_id'] ?>">#<?= (int)$periodRun['statement_id'] ?></a></p>
    <?php endif; ?>
</div>
<style>
@media screen{
    /* Keep member IDs, bank data and status badges readable; scroll the
       statement rather than breaking a word into single letters. */
    #payoutStatement table{min-width:1100px}
    #payoutStatement td:nth-child(2){min-width:130px}
    #payoutStatement td:nth-child(3){min-width:115px}
    #payoutStatement td:last-child{min-width:170px}
    #payoutStatement .badge{max-width:none;white-space:nowrap;overflow-wrap:normal}
}
@media print{
    /* print ONLY the statement table area */
    body *{visibility:hidden}
    #payoutStatement, #payoutStatement *{visibility:visible}
    #payoutStatement{position:absolute;left:0;top:0;width:100%;border:none!important;box-shadow:none!important;padding:0!important;margin:0!important}
    #payoutStatement .no-print{display:none!important}
    #payoutStatement table{font-size:11px}
}
</style>
<div class="card print-statement" id="payoutStatement" style="border:1.5px solid var(--accent)">
    <div class="card-title no-print">
        📄 Payout Statement #<?= (int)$statement['id'] ?>
        <span class="right">
            <a class="btn btn-outline btn-sm" href="payouts.php?statement=<?= (int)$statement['id'] ?>&download=1">⬇ Download (CSV)</a>
            <button class="btn btn-primary btn-sm" type="button" onclick="window.print()">🖨 Print Statement</button>
        </span>
    </div>
    <div style="text-align:center;border-bottom:2px solid var(--line);padding-bottom:12px;margin-bottom:14px">
        <img src="<?= e(upload_url(setting('site_logo')) ?: url('assets/img/logo.png')) ?>" alt="Logo"
             style="height:64px;object-fit:contain;margin-bottom:8px">
        <h2 style="margin:0;font-size:20px">Yashasavi Veda Herbals Private Limited</h2>
        <div style="font-size:15px;font-weight:700;margin-top:6px">WEEKLY PAYOUT STATEMENT</div>
        <div style="font-size:12.5px;color:var(--ink-soft);margin-top:4px">
            Week: <b><?= payout_statement_week_label($statement) ?></b>
            &nbsp;·&nbsp; Generated: <b><?= dmy($statement['run_ts'], true) ?></b>
            &nbsp;·&nbsp; Statement #<?= (int)$statement['id'] ?>
        </div>
        <?php if ($statement['superseded_by']): ?>
            <div><b>HISTORICAL / SUPERSEDED by statement #<?= (int)$statement['superseded_by'] ?> — not a new payment instruction.</b></div>
        <?php elseif ((int)$statement['regeneration_count'] > 0): ?>
            <div><b>REGENERATED IN PLACE</b></div>
        <?php elseif ($statement['source_statement_id']): ?>
            <div><b>OUTSTANDING-ONLY REVISION of #<?= (int)$statement['source_statement_id'] ?></b></div>
        <?php endif; ?>
    </div>
    <p class="form-hint no-print" style="margin-bottom:8px">Scroll horizontally to see all statement columns.</p>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table">
            <tr>
                <th>#</th><th>Member</th><th>Bank Details</th><th>KYC</th><th>Bank</th><th>Cutoff qualification</th>
                <th>Gross</th><th>TDS</th><th>Admin</th><th>Net Payable</th><th>Payout Status</th>
            </tr>
            <?php $i = 1; foreach ($statementRows as $r): ?>
            <tr>
                <td><?= $i++ ?></td>
                <td><b><?= e($r['username']) ?></b><br><small style="color:#000"><?= e($r['full_name']) ?><br><?= e($r['mobile']) ?></small></td>
                <td><small><?= e($r['bank_name'] ?: '—') ?><br><?= e($r['bank_account_no'] ?: '—') ?><br><?= e($r['bank_ifsc'] ?: '—') ?><br>Holder: <?= e($r['bank_holder'] ?: '—') ?></small></td>
                <td><?= $r['kyc_status'] === 'verified' ? badge('Completed', 'success') : badge('Not completed', 'danger') ?></td>
                <td><?= (int)$r['bank_ok'] ? badge('Completed', 'success') : badge('Not completed', 'danger') ?></td>
                <td><small><?php if ($r['cutoff_qualification_rule']): ?>
                    <?= e($r['cutoff_qualification_rule']) ?> · <?= e(bv($r['cutoff_self_bv'])) ?> BV<br>
                    <?= e($r['cutoff_observation_source']) ?> · <?= e(dmy($r['cutoff_observed_at'], true)) ?>
                    <?php else: ?>Not recorded in this historical snapshot<?php endif; ?></small></td>
                <td><?= money($r['gross']) ?></td>
                <td><?= money($r['tds']) ?></td>
                <td><?= money($r['admin_charge']) ?></td>
                <td><b><?= money($r['net']) ?></b></td>
                <td>
                    <?php [$statusLabel, $statusStyle] = payout_statement_status($r); ?>
                    <?= badge($statusLabel, $statusStyle) ?>
                    <?php if (!empty($r['payout_reason']) || (!(int)$r['payout_done'] && $r['reason'])): ?>
                        <br><small style="color:#000"><?= e($r['payout_reason'] ?: $r['reason']) ?></small>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            <tr style="background:var(--soft,#f6f8f6)">
                <th colspan="6">TOTAL (requests created at generation)</th>
                <th><?= money($statement['total_gross']) ?></th>
                <th><?= money($statement['total_tds']) ?></th>
                <th><?= money($statement['total_admin']) ?></th>
                <th><?= money($statement['total_net']) ?></th>
                <th><?= (int)$statement['members_done'] ?> created · <?= (int)$statement['members_blocked'] ?> not created</th>
            </tr>
        </table>
    </div>
    <p class="form-hint" style="margin-top:10px">
        Totals are the requests/reservations in this generation, not cumulative paid totals. Earlier generations remain in regeneration history; individual statuses above are current.
        New reservations are not wallet debits until marked Paid; blocked or released amounts remain unpaid.
        Deductions on unpaid or released rows are illustrative/planned and have not been applied as payments. No bank transfer is initiated by this page.
    </p>
</div>
<?php endif; ?>

<?php if (!$statement): ?>
<div class="card" id="weeklyStatements">
    <div class="card-title">📄 <?= $showHidden ? 'Hidden Weekly Payout Statements' : 'Weekly Payout Statements' ?></div>
    <p><a class="btn btn-outline btn-sm" href="payouts.php<?= $showHidden ? '' : '?hidden=1' ?>"><?= $showHidden ? '← Visible Statements' : 'Hidden Statements' ?></a></p>
    <p class="form-hint">Deleting from this list reviews dependencies and hides the statement. All payouts, reservations, member records and history remain; pending amounts are not cancelled.</p>
    <?php if (!$recentStatements): ?>
        <div class="empty-state"><?= $showHidden ? 'No hidden weekly statements.' : 'No visible weekly statements.' ?></div>
    <?php else: ?>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt">
            <thead>
                <tr><th title="Statement ID">ID</th><th>Week</th><th>Generated</th><th title="Report status">Status</th><th>Members</th><th title="Gross at generation">Gross (gen.)</th><th title="Net at generation">Net (gen.)</th><th title="Requests not created at generation">Not created (gen.)</th><th>Actions</th></tr>
            </thead>
            <tbody>
<?php foreach ($recentStatements as $st):
    $fullWeek = payout_statement_week_label($st);
    $shortWeek = payout_statement_week_label($st, true);
?>
            <tr>
                <td><b>#<?= (int)$st['id'] ?></b><?php if ($showHidden): ?><br><small>Hidden <?= e(dmy($st['hidden_at'], true)) ?> by #<?= (int)$st['hidden_by'] ?></small><?php endif; ?></td>
                <td data-order="<?= e($st['period_date']) ?>" data-search="<?= e($shortWeek . ' ' . $fullWeek) ?>" title="<?= e($fullWeek) ?>"><?= e($shortWeek) ?></td>
                <td><?= dmy($st['run_ts'], true) ?></td>
                <td><?php [$label, $style] = $st['superseded_by'] ? ['Superseded', 'secondary'] : weekly_report_status($st['report_status']); ?><?= badge($label, $style) ?></td>
                <td><?= (int)$st['members_done'] + (int)$st['members_blocked'] ?></td>
                <td><?= money($st['total_gross']) ?></td>
                <td><b><?= money($st['total_net']) ?></b></td>
                <td><?= (int)$st['members_blocked'] ? badge((int)$st['members_blocked'] . ' not created', 'warning') : '—' ?></td>
                <td><div class="table-actions"><a class="btn btn-outline btn-sm" href="payouts.php?statement=<?= (int)$st['id'] ?>">View Statement →</a>
                    <?php if ($showHidden): ?>
                    <form method="post" action="payout_delete.php" class="inline-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$st['id'] ?>"><input type="hidden" name="hide_id" value="<?= (int)$st['hide_id'] ?>">
                        <button class="btn btn-outline btn-sm" type="submit">Restore</button>
                    </form>
                    <?php else: ?><a class="btn btn-danger btn-sm" href="payout_delete.php?id=<?= (int)$st['id'] ?>">Delete</a><?php endif; ?>
                </div></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            </table>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" id="automaticWeeklyReports" style="border:1.5px dashed var(--accent)">
    <div class="card-title">📅 Automatic Weekly Payout Reports</div>
    <p class="panel-description" style="font-size:13px;color:var(--ink-soft)">
        The <b>Sunday → Saturday</b> week is generated automatically from Monday when an active superadmin logs in
        or refreshes a page (<?= e(APP_TIMEZONE) ?>). If no one visits on Monday, missed reports catch up on the next visit;
        no server cron is required. The button can also run a completed week manually from Sunday.
        Only members whose ID was green or whose Self BV had reached <b>3,000 by Saturday 11:59:59 pm</b>
        are included; manual activation alone does not qualify a red ID. A dated Self BV observation is required;
        if the historical green threshold is unknown, only proven 3,000 Self BV qualifies. Unverified members are excluded,
        not calculated, and earlier unpaid eligible income carries forward once they qualify.
        Qualified members still need an active account, verified KYC, bank details and at least <?= money(get_plan()['payout_min']) ?>;
        eligible funds are <b>reserved, not deducted</b>. Paid deducts the gross once and records payment;
        <b>it does not send a bank transfer</b>. Sponsor, matching, first-match (including retained legacy credits) and rank income qualify.
        Recorded TDS and admin charges use the rates at generation.
    </p>
    <form method="post" class="filter-form" data-confirm="Generate any due weekly reports? Eligible amounts will be reserved without debiting wallets.">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="generate">
        <button class="btn btn-primary" type="submit">📅 Run Due Reports</button>
    </form>
</div>

<?php if ($runRows): ?>
<div class="card" style="border:1.5px solid var(--accent)">
    <div class="card-title">
        📄 Payout history by timestamp — <?= dmy($runTs, true) ?>
        <span class="right"><a class="btn btn-outline btn-sm" href="payouts.php?download=1&run=<?= e(urlencode($runTs)) ?>">⬇ Download History (CSV)</a></span>
    </div>
    <p class="form-hint">A timestamp can contain multiple revisions and historical requests. This is not a bank payment instruction; check the current statement, request status and any external transfers.</p>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt">
            <thead>
                <tr><th>Request</th><th>User</th><th>Bank</th><th>Gross</th><th>TDS</th><th>Admin</th><th>Net Payable</th><th>Status</th></tr>
            </thead>
            <tbody>
<?php foreach ($runRows as $r): ?>
            <tr>
                <td><b><?= e($r['request_no']) ?></b></td>
                <td><b><?= e($r['username']) ?></b><br><small style="color:#000"><?= e($r['full_name']) ?> · <?= e($r['mobile']) ?></small></td>
                <td><small><?= e($r['bank_name'] ?: '—') ?><br><?= e($r['bank_account_no']) ?><br><?= e($r['bank_ifsc'] ?: '') ?></small></td>
                <td><?= money($r['amount']) ?></td>
                <td><?= money($r['tds_amount']) ?></td>
                <td><?= money($r['admin_charge']) ?></td>
                <td><b><?= money($r['net_amount']) ?></b></td>
                <td><?php [$label, $style] = payout_record_status($r); ?><?= badge($label, $style) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            </table>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-title">
        🏦 Payout Requests
        <span class="right">
            <a class="btn <?= $status === '' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="payouts.php">All</a>
            <?php foreach (['pending', 'paid', 'rejected'] as $st): ?>
                <a class="btn <?= $status === $st ? 'btn-primary' : 'btn-light' ?> btn-sm" href="payouts.php?status=<?= $st ?>"><?= ucfirst($st) ?></a>
            <?php endforeach; ?>
            <a class="btn btn-outline btn-sm" href="payouts.php?export=1&<?= e(http_build_query(array_merge($_GET, ['status' => $status ?: 'pending']))) ?>">⬇ Export</a>
        </span>
    </div>

    <p class="form-hint">The Pending filter includes weekly Unpaid and In process reservations. Weekly payouts are processed only as a report; legacy and manual requests remain individually managed.</p>
    <form method="get" class="filter-form">
        <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
        <div class="form-group"><label>Search</label>
            <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Request no, user"></div>
        <button class="btn btn-primary" type="submit">Search</button>
    </form>

    <?php if (!$rows): ?>
        <div class="empty-state"><span class="es-ico">🏦</span>No payout requests found.</div>
    <?php else: ?>
    <div class="table-wrap" style="box-shadow:none">
        <table class="table table-dt">
            <thead>
                <tr><th>Request</th><th>User</th><th>Bank</th><th>Amount</th><th>Deductions</th><th>Net</th><th>Status</th><th>Actions</th></tr>
            </thead>
            <tbody>
<?php foreach ($rows as $r): ?>
            <tr>
                <td><b><?= e($r['request_no']) ?></b><br><small style="color:#000"><?= dmy($r['created_at']) ?></small></td>
                <td><a href="user_view.php?id=<?= (int)$r['user_id'] ?>"><b><?= e($r['username']) ?></b></a><br>
                    <small style="color:#000"><?= e($r['full_name']) ?></small></td>
                <td><small><?= e($r['bank_name'] ?: '—') ?><br><?= e(mask_acct($r['bank_account_no'])) ?><br><?= e($r['bank_ifsc'] ?: '') ?></small></td>
                <td><?= money($r['amount']) ?></td>
                <td><small>TDS <?= money($r['tds_amount']) ?><br>Chg <?= money($r['admin_charge']) ?></small></td>
                <td><b><?= money($r['net_amount']) ?></b></td>
                <td>
                    <?php [$label, $style] = payout_record_status($r); ?><?= badge($label, $style) ?>
                    <?php if ($r['paid_at']): ?><br><small style="color:#000"><?= dmy($r['paid_at']) ?></small><?php endif; ?>
                    <?php if ($r['reject_reason']): ?><br><small style="color:#000"><?= e($r['reject_reason']) ?></small><?php endif; ?>
                </td>
                <td>
                    <?php if ($r['reservation_status'] !== null): ?>
                        <?php if ($r['history_id']): ?>
                            <a class="btn btn-outline btn-sm" href="payout_history.php?statement=<?= (int)$r['weekly_statement_id'] ?>&amp;history=<?= (int)$r['history_id'] ?>">View history</a>
                        <?php else: ?>
                            <a class="btn btn-outline btn-sm" href="payouts.php?statement=<?= (int)$r['weekly_statement_id'] ?>">View report</a>
                        <?php endif; ?>
                    <?php elseif ($r['status'] === 'pending'): ?>
                    <div class="table-actions">
                        <form method="post" class="inline-form" data-confirm="Mark this payout as PAID?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="paid">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="btn btn-primary btn-sm" type="submit">✔ Mark Paid</button>
                        </form>
                        <form method="post" class="inline-form" data-confirm="Reject and refund to wallet?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reject">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="reason" value="Rejected by admin">
                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                        </form>
                    </div>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            </table>
    </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
