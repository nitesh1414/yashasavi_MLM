<?php
/** Review dependencies before hiding a weekly statement; never delete money. */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();
$id = (int)(is_post() ? post_str('id') : get_str('id'));
if ($id <= 0) {
    flash('error', 'Select a weekly payout statement.');
    redirect('payouts.php');
}

if (is_post()) {
    verify_csrf();
    $action = post_str('action');
    try {
        if ($action === 'hide') {
            if (post_str('confirm_hide') !== '1') {
                flash('warning', 'Review the dependencies and confirm that this only hides the statement.');
                redirect('payout_delete.php?id=' . $id);
            }
            [$ok, $message] = weekly_payout_hide_statement($id, $a['id'], post_str('dependency_token'));
            flash($ok ? 'success' : 'warning', $message);
            redirect($ok ? 'payouts.php?hidden=1' : 'payout_delete.php?id=' . $id);
        }
        if ($action === 'restore') {
            $event = post_str('hide_id');
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $event)) {
                flash('warning', 'Refresh the hidden statements before restoring.');
                redirect('payouts.php?hidden=1');
            }
            [$ok, $message] = weekly_payout_restore_statement($id, $a['id'], (int)$event);
            flash($ok ? 'success' : 'warning', $message);
            redirect($ok ? 'payouts.php?statement=' . $id : 'payouts.php?hidden=1');
        }
        flash('warning', 'Unknown statement action.');
    } catch (Throwable $ex) {
        error_log('Statement visibility operation failed: ' . $ex->getMessage());
        flash('error', $ex instanceof PDOException ? 'The statement was not changed. Please try again.' : $ex->getMessage());
    }
    redirect('payout_delete.php?id=' . $id);
}

$snapshot = weekly_payout_visibility_preview($id);
if (!$snapshot) {
    flash('error', 'Statement not found.');
    redirect('payouts.php');
}
$statement = $snapshot['statement'];
$run = $snapshot['run'];
$rows = $snapshot['rows'];
$payouts = $snapshot['payouts'];
$reservations = $snapshot['reservations'];
$archive = $snapshot['archived_reservations'];
$latestHide = $snapshot['latest_hide'];
$isHidden = $latestHide && (int)$latestHide['active_hide'] === 1;
$activeKey = 'payouts';
$pageTitle = 'Remove Weekly Payout Statement';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>
<div class="card" id="statementDeleteReview" style="border:1.5px solid #e4a640">
    <div class="card-title">Review statement #<?= (int)$id ?> before removal</div>
    <p><b><?= e(payout_statement_week_label($statement)) ?></b> · Generated <?= e(dmy($statement['run_ts'], true)) ?></p>
    <div class="alert alert-warning">
        <b>Removal only hides this statement from the superadmin's main list.</b>
        No statement, payout, reservation, wallet entry or audit history is deleted or changed.
        Pending requests and reserved funds remain active and can still be processed.
        <?php if (weekly_valid_period($statement['period_date'])): ?>
            The existing report keeps this Saturday week closed; restore it before regenerating.
        <?php else: ?>
            This legacy cutoff is not a completed Saturday. It is not mapped to a separate automatic Saturday week;
            ask accounting to review the dates before relying on it to suppress another report.
        <?php endif; ?>
        Members can still see their own statement and payment status.
    </div>
    <p>Review the linked records below. They will all remain in place.</p>
    <div class="table-wrap" style="box-shadow:none">
        <table class="kv-table" style="width:100%">
            <tr><td>Weekly run</td><td><?php if (!$run): ?>No run marker<?php elseif ($run['statement_id'] && (int)$run['statement_id'] !== $id): ?>Current statement for this week: #<?= (int)$run['statement_id'] ?> (<?= e($run['status']) ?>)<?php else: ?><?= e(ucfirst(str_replace('_', ' ', $run['status']))) ?><?php endif; ?></td></tr>
            <tr><td>Statement rows</td><td><?= (int)$rows['current_rows'] ?> current · <?= (int)$rows['historical_rows'] ?> historical</td></tr>
            <tr><td>Linked payout requests</td><td><?= (int)$payouts['pending'] ?> pending (<?= money($payouts['pending_gross']) ?> gross) · <?= (int)$payouts['paid'] ?> paid · <?= (int)$payouts['rejected'] ?> rejected</td></tr>
            <tr><td>Current reservations</td><td><?= (int)$reservations['reserved'] ?> reserved (<?= money($reservations['reserved_gross']) ?> gross) · <?= (int)$reservations['paid'] ?> paid · <?= (int)$reservations['released'] ?> released</td></tr>
            <tr><td>Archived reservations</td><td><?= (int)$archive['paid'] ?> paid · <?= (int)$archive['released'] ?> released</td></tr>
            <tr><td>Qualification evidence</td><td><?= (int)$snapshot['qualifications']['current'] ?> current · <?= (int)$snapshot['qualifications']['historical'] ?> historical</td></tr>
            <tr><td>Regeneration history</td><td><?= (int)$snapshot['regenerations']['total'] ?> previous generation(s)</td></tr>
            <tr><td>Linked revision statements</td><td><?php if ($snapshot['lineage']['source']): ?>Earlier #<?= (int)$snapshot['lineage']['source'] ?> <?php endif; ?><?php if ($snapshot['lineage']['successor']): ?>Later #<?= (int)$snapshot['lineage']['successor'] ?><?php endif; ?><?php if (!$snapshot['lineage']['source'] && !$snapshot['lineage']['successor']): ?>None<?php endif; ?></td></tr>
        </table>
    </div>
    <?php if ((int)$rows['inconsistent_links'] || (int)$payouts['missing']): ?>
        <p class="alert alert-danger"><?= (int)$rows['inconsistent_links'] ?> statement row(s) have inconsistent payout links; <?= (int)$payouts['missing'] ?> linked request(s) are missing. Hiding will not repair or remove these records; ask accounting to review them.</p>
    <?php endif; ?>
    <?php if ($isHidden): ?>
        <p>This statement is already hidden. You can restore it without changing its linked records.</p>
        <form method="post" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="hide_id" value="<?= (int)$latestHide['id'] ?>">
            <button type="submit" class="btn btn-outline">Restore Statement</button>
            <a class="btn btn-light" href="payouts.php?hidden=1">Hidden Statements</a>
        </form>
    <?php else: ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="hide"><input type="hidden" name="id" value="<?= (int)$id ?>">
            <input type="hidden" name="dependency_token" value="<?= e(weekly_payout_visibility_token($snapshot)) ?>">
            <label style="display:block;margin:14px 0"><input type="checkbox" name="confirm_hide" value="1" required>
                I reviewed these dependencies and understand that hiding does not cancel payouts or reservations.</label>
            <button type="submit" class="btn btn-danger">Hide Statement</button>
            <a class="btn btn-light" href="payouts.php?statement=<?= (int)$id ?>">Cancel</a>
        </form>
    <?php endif; ?>
    <p class="form-hint" style="margin-top:14px">A superadmin page visit may independently generate other due weekly reports; the hide or restore action itself does not generate or settle a payout.</p>
</div>
<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
