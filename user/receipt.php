<?php
/** Weekly payout statement receipt — printable / downloadable by the member. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/member_upline_privacy.php';
$u = require_user();

$statementId = (int)get_str('statement');
$st = payout_statement($statementId);
if (!$st) {
    flash('error', 'Payout statement not found.');
    redirect('payout.php');
}
/* Own current row, or the most recent historical row if this member is no
 * longer included after regeneration. Never expose another member's rows. */
$mine = q_row(
    "SELECT r.*, CASE WHEN m.row_id IS NOT NULL THEN 1 ELSE r.payout_done END AS payout_done,
            COALESCE(r.payout_id,m.payout_id) AS payout_id, (m.row_id IS NOT NULL) AS manual_paid,
            p.status AS payout_status, p.paid_at AS payout_paid_at, p.reject_reason AS payout_reason,
            history.regeneration_id AS history_id, old.statement_json AS history_statement_json,
            CASE WHEN history.row_id IS NOT NULL THEN
                CASE WHEN old.previous_status IN ('unpaid','in_process','paid') THEN old.previous_status END
              ELSE COALESCE(w.status,CASE WHEN successor.source_status IN ('unpaid','in_process','paid') THEN successor.source_status END) END AS report_status,
            COALESCE(wr.status,ar.status) AS reservation_status
     FROM payout_statement_rows r
     LEFT JOIN weekly_payout_manual_confirmations m ON m.row_id=r.id AND m.statement_id=r.statement_id
          AND (r.payout_id IS NULL OR m.payout_id=r.payout_id)
     LEFT JOIN payouts p ON p.id = COALESCE(r.payout_id,m.payout_id) AND p.user_id = r.user_id
     LEFT JOIN weekly_payout_runs w ON w.statement_id=r.statement_id
     LEFT JOIN weekly_payout_generations successor ON successor.source_statement_id=r.statement_id
     LEFT JOIN weekly_payout_regeneration_rows history ON history.row_id=r.id
     LEFT JOIN weekly_payout_regenerations old ON old.id=history.regeneration_id
     LEFT JOIN weekly_payout_reservations wr ON wr.payout_id=COALESCE(r.payout_id,m.payout_id) AND wr.user_id=r.user_id AND wr.statement_id=r.statement_id
     LEFT JOIN weekly_payout_reservation_archive ar ON ar.payout_id=COALESCE(r.payout_id,m.payout_id) AND ar.user_id=r.user_id AND ar.statement_id=r.statement_id
     WHERE r.statement_id = ? AND r.user_id = ?
     ORDER BY (history.row_id IS NULL) DESC,r.id DESC LIMIT 1",
    [$st['id'], $u['id']]
);
if (!$mine) {
    flash('error', 'This payout statement does not belong to your account.');
    redirect('payout.php');
}
$displayRunTs = $st['run_ts'];
if ($mine['history_id']) {
    $oldHeader = json_decode((string)$mine['history_statement_json'], true);
    $displayRunTs = is_array($oldHeader) && weekly_valid_timestamp($oldHeader['run_ts'] ?? null) ? $oldHeader['run_ts'] : null;
}
$earlierPayouts = q_all("SELECT r.id,r.gross,r.tds,r.admin_charge,r.net,
                               CASE WHEN m.row_id IS NOT NULL THEN 1 ELSE r.payout_done END AS payout_done,
                               (m.row_id IS NOT NULL) AS manual_paid,r.reason,
                               p.request_no,p.status AS payout_status,p.paid_at AS payout_paid_at,p.reject_reason AS payout_reason,
                               CASE WHEN h.previous_status IN ('unpaid','in_process','paid') THEN h.previous_status END AS report_status,
                               ar.status AS reservation_status,h.regenerated_at
                        FROM weekly_payout_regeneration_rows link
                        JOIN weekly_payout_regenerations h ON h.id=link.regeneration_id
                        JOIN payout_statement_rows r ON r.id=link.row_id AND r.statement_id=h.statement_id
                        LEFT JOIN weekly_payout_manual_confirmations m ON m.row_id=r.id AND m.statement_id=r.statement_id
                             AND (r.payout_id IS NULL OR m.payout_id=r.payout_id)
                        JOIN payouts p ON p.id=COALESCE(r.payout_id,m.payout_id) AND p.user_id=r.user_id
                        LEFT JOIN weekly_payout_reservation_archive ar ON ar.payout_id=p.id AND ar.regeneration_id=h.id
                        WHERE r.statement_id=? AND r.user_id=? AND r.id<>?
                        ORDER BY h.id DESC,r.id DESC", [$st['id'],$u['id'],$mine['id']]);
$activeKey = 'payout';
$pageTitle = 'Payout Receipt #' . (int)$st['id'];
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<style>
@media print{
    body *{visibility:hidden}
    #receipt, #receipt *{visibility:visible}
    #receipt{position:absolute;left:0;top:0;width:100%;border:none!important;box-shadow:none!important;margin:0!important;padding:0!important}
    #receipt .no-print{display:none!important}
}
</style>

<div class="card" id="receipt" style="max-width:860px;margin:0 auto">
    <div class="no-print" style="text-align:right;margin-bottom:10px">
        <a class="btn btn-outline btn-sm" href="payout.php">← Back to Payouts</a>
        <button class="btn btn-primary btn-sm" type="button" onclick="window.print()">⬇ Download Receipt (Print / PDF)</button>
    </div>

    <div style="text-align:center;border-bottom:2px solid var(--line);padding-bottom:12px;margin-bottom:16px">
        <img src="<?= e(upload_url(setting('site_logo')) ?: url('assets/img/logo.png')) ?>" alt="Logo"
             style="height:72px;object-fit:contain;margin-bottom:8px">
        <h2 style="margin:0;font-size:21px">Yashasavi Veda Herbals Private Limited</h2>
        <div style="font-size:15px;font-weight:700;margin-top:6px;letter-spacing:.5px">WEEKLY PAYOUT STATEMENT</div>
        <div style="font-size:12.5px;color:var(--ink-soft);margin-top:4px">
            Week: <b><?= payout_statement_week_label($st) ?></b>
            &nbsp;·&nbsp; Generated: <b><?= dmy($displayRunTs, true) ?></b>
            &nbsp;·&nbsp; Statement #<?= (int)$st['id'] ?>
            &nbsp;·&nbsp; Receipt of: <b><?= e($u['username']) ?></b>
        </div>
        <?php if ($st['superseded_by']): ?>
            <div><b>Historical / superseded statement</b></div>
        <?php elseif ($mine['history_id']): ?>
            <div><b>Earlier historical payout</b></div>
        <?php elseif ((int)$st['regeneration_count'] > 0): ?>
            <div><b>Regenerated statement</b></div>
        <?php elseif ($st['source_statement_id']): ?>
            <div><b>Outstanding-only revision</b></div>
        <?php endif; ?>
    </div>

    <table class="kv-table" style="width:100%;margin-bottom:16px">
        <tr><td style="width:30%">Member ID</td><td><b><?= e($u['username']) ?></b></td></tr>
        <tr><td>Member Name</td><td><b><?= e($u['full_name']) ?></b></td></tr>
        <tr><td>Mobile</td><td><?= e($u['mobile']) ?></td></tr>
        <tr><td>Bank Account at generation</td><td><?= e($mine['bank_name'] ?: '—') ?> · <?= e($mine['bank_account_no'] ?: '—') ?> · <?= e($mine['bank_ifsc'] ?: '—') ?></td></tr>
        <tr><td>KYC Status</td><td><?= $mine['kyc_status'] === 'verified' ? badge('Completed', 'success') : badge('Not completed', 'danger') ?></td></tr>
        <tr><td>Bank Details</td><td><?= (int)$mine['bank_ok'] ? badge('Completed', 'success') : badge('Not completed', 'danger') ?></td></tr>
    </table>

    <table class="table" style="width:100%">
        <tr><th>Description</th><th style="text-align:right">Amount</th></tr>
        <tr><td>Payout amount (gross available at the cutoff)</td><td style="text-align:right"><b><?= money($mine['gross']) ?></b></td></tr>
        <tr><td>TDS amount recorded at generation</td><td style="text-align:right">− <?= money($mine['tds']) ?></td></tr>
        <tr><td>Admin / processing amount recorded at generation</td><td style="text-align:right">− <?= money($mine['admin_charge']) ?></td></tr>
        <tr style="background:var(--soft,#f6f8f4)"><th>NET AT GENERATION</th><th style="text-align:right"><?= money($mine['net']) ?></th></tr>
    </table>

    <div style="margin-top:16px">
        <?php [$statusLabel, $statusStyle] = payout_statement_status($mine); ?>
        <?= badge($statusLabel, $statusStyle) ?>
        <?php if ($mine['payout_status'] === 'paid' && $mine['payout_paid_at']): ?>
            <div style="margin-top:6px;font-size:13px">Marked paid on <?= e(dmy($mine['payout_paid_at'], true)) ?>.</div>
        <?php elseif (!empty($mine['payout_reason'])): ?>
            <div style="margin-top:6px;font-size:13px"><?= e(member_private_text($mine['payout_reason'])) ?></div>
        <?php elseif (!(int)$mine['payout_done']): ?>
            <div style="margin-top:6px;font-size:13px"><?= e(member_private_text($mine['reason'])) ?></div>
        <?php elseif ($mine['reservation_status'] === 'reserved'): ?>
            <div style="margin-top:6px;font-size:13px">Wallet: Reserved</div>
        <?php endif; ?>
        <div class="panel-description" style="margin-top:6px;font-size:13px">Amounts above are the statement snapshot. The status is current. Marking paid records payment; it does not itself send a bank transfer.</div>
    </div>

    <?php if ($earlierPayouts): ?>
    <div style="margin-top:20px">
        <b>Earlier payouts on this same statement</b>
        <p class="form-hint">Historical requests are retained below; they are not new payments.</p>
        <div class="table-wrap"><table class="table">
            <tr><th>Request</th><th>Gross</th><th>Net</th><th>Current status</th><th>Paid on</th></tr>
            <?php foreach ($earlierPayouts as $past): ?>
            <tr><td><?= e($past['request_no']) ?></td><td><?= money($past['gross']) ?></td><td><?= money($past['net']) ?></td>
                <td><?php [$label,$style] = payout_statement_status($past); ?><?= badge($label,$style) ?></td>
                <td><?= $past['payout_paid_at'] ? e(dmy($past['payout_paid_at'], true)) : '—' ?></td></tr>
            <?php endforeach; ?>
        </table></div>
    </div>
    <?php endif; ?>

    <div class="receipt-signatures" style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:46px">
        <div class="panel-description" style="font-size:12px;color:var(--ink-soft)">Computer generated receipt — no signature required.</div>
        <div style="text-align:center">
            <div style="border-top:1px solid #000;padding-top:6px;min-width:200px;font-size:13px;font-weight:600">For Yashasavi Veda Herbals Private Limited</div>
            <div style="font-size:11.5px;color:var(--ink-soft)">Authorised Signatory</div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
