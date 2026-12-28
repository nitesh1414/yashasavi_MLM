<?php
/** MLM plan settings + level percentages */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();

if (is_post()) {
    verify_csrf();
    $tab = post_str('tab', 'main');

    if ($tab === 'main') {
        // Validate against the actual v1.8.48 column ranges; zero is a valid
        // commission rate, but the joining/pair units and payout minimum must
        // remain positive. The matching select explicitly posts "0" or "1".
        $fields = [
            'activation_bv' => ['positive', 9999999999.99],
            'sponsor_percent' => ['nonnegative', 9999.99],
            'pair_unit_bv' => ['positive', 9999999999.99],
            'binary_value' => ['nonnegative', 99999999.99],
            'sponsor_matching_percent' => ['nonnegative', 9999.99],
            'tds_percent' => ['nonnegative', 100],
            'admin_charge_percent' => ['nonnegative', 100],
            'payout_min' => ['positive', 9999999999.99],
        ];
        $updates = []; $errors = [];
        foreach ($fields as $key => [$rule, $max]) {
            if (!array_key_exists($key, $_POST)) { continue; }
            $raw = $_POST[$key];
            $val = is_scalar($raw) && is_numeric($raw) ? (float)$raw : NAN;
            $val = round($val, 2);
            if (!is_finite($val) || $val > $max || $val < 0 || ($rule === 'positive' && $val <= 0)) {
                $errors[] = ucfirst(str_replace('_', ' ', $key)) . ' is outside the allowed range.';
            } else { $updates[$key] = $val; }
        }
        if (isset($_POST['binary_type'])) {
            if (!in_array($_POST['binary_type'], ['percent', 'fixed'], true)) { $errors[] = 'Invalid binary income type.'; }
            else { $updates['binary_type'] = $_POST['binary_type']; }
        }
        if (isset($_POST['matching_requires_active'])) {
            $choice = (string)$_POST['matching_requires_active'];
            if (!in_array($choice, ['0', '1'], true)) { $errors[] = 'Invalid matching eligibility option.'; }
            else { $updates['matching_requires_active'] = (int)$choice; }
        }
        if (isset($_POST['points_per_unit'])) {
            $raw = (string)$_POST['points_per_unit'];
            if (!ctype_digit($raw) || (int)$raw > 1000) { $errors[] = 'Points per pair must be between 0 and 1000.'; }
            else { $updates['points_per_unit'] = (int)$raw; }
        }
        if (!$errors) {
            try {
                db_tx(function () use ($updates, $a) {
                    income_rules_ready(true); // same lock order as orders and reconciliation
                    $current = q_row("SELECT * FROM plan_settings WHERE id = 1 FOR UPDATE");
                    if (!$current) { throw new RuntimeException('MLM plan settings are missing.'); }
                    $final = array_merge($current, $updates);
                    if ((float)$final['tds_percent'] + (float)$final['admin_charge_percent'] > 100) {
                        throw new RuntimeException('TDS and admin charges together cannot exceed 100%.');
                    }
                    $savedAt = now();
                    weekly_record_plan_change($current, $final, $a['id'], $savedAt);
                    $sets = []; $params = [];
                    foreach ($updates as $k => $v) { $sets[] = "$k = ?"; $params[] = $v; }
                    $sets[] = 'updated_at = ?'; $params[] = $savedAt; $params[] = 1;
                    q("UPDATE plan_settings SET " . implode(', ', $sets) . " WHERE id = ?", $params);
                });
                flash('success', 'MLM plan settings saved. Historical income and BV have not been recalculated; use the separate Recalculate Income & BV action after saving.');
            } catch (Throwable $ex) {
                error_log('Plan update failed: ' . $ex->getMessage());
                $errors[] = $ex instanceof PDOException ? 'The plan could not be saved; no settings were changed.' : $ex->getMessage();
            }
        }
        foreach ($errors as $er) { flash('error', $er); }
        redirect('plan.php');
    }
}

$cur = get_str('tab', 'main');
$plan = get_plan();
$legacyFirstMatches = null; $firstMatchStorageError = null;
try {
    income_first_match_storage_ready();
    $legacyFirstMatches = (int)q_val("SELECT COUNT(*) FROM income_matching_state m
        LEFT JOIN income_first_match_evidence e ON e.user_id=m.user_id
        WHERE m.first_bonus_status IN ('pending_match','pending_parent') AND e.user_id IS NULL");
} catch (Throwable $ex) {
    error_log('First-match storage check failed: ' . $ex->getMessage());
    $firstMatchStorageError = 'First-match income storage needs the database upgrade before income processing can continue.';
}

$activeKey = 'plan';
$pageTitle = 'MLM Plan Settings';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<div class="card" style="max-width:900px">
    <div class="card-title">
        ⚙️ MLM Plan Settings
        <span class="right">
            <a class="btn <?= $cur === 'main' ? 'btn-primary' : 'btn-light' ?> btn-sm" href="plan.php">Main Settings</a>
            <a class="btn btn-light btn-sm" href="ranks.php">🏅 Ranks (Points)</a>
            <a class="btn btn-light btn-sm" href="rewards.php">🎁 Awards (Points)</a>
        </span>
    </div>
    <p class="form-hint" style="margin-bottom:16px">
        Saving changes affects <b>future</b> activity; historical income and BV are recalculated separately.
        Last updated: <?= dmy($plan['updated_at'], true) ?>.
    </p>

    <?php if ($cur === 'main'): ?>
    <?php if ($firstMatchStorageError): ?><div class="alert alert-danger"><?= e($firstMatchStorageError) ?> See DATABASE_CHANGES.sql.</div><?php endif; ?>
    <?php if ($legacyFirstMatches): ?><div class="alert alert-warning"><b><?= number_format($legacyFirstMatches) ?> older pending first-match bonus(es) are held for review.</b>
        Their sponsor at the first match was not recorded. Check external records and the separate historical preview; no payment or cancellation is automatic.</div><?php endif; ?>
    <section class="card" aria-labelledby="recalculate-heading" style="border:1.5px dashed var(--accent)">
        <h2 class="card-title" id="recalculate-heading"><i class="fas fa-calculator" aria-hidden="true"></i> Recalculate Income &amp; BV</h2>
        <p style="font-size:13px">
            Recalculate every member's derived team BV, pairs, points, ranks and eligible income using the
            <b>saved</b> plan and rank settings, saved Self BV, and current placement and sponsors.
            <b>Save any changes below first</b>; unsaved form values are not used.
        </p>
        <p class="form-hint" style="margin:8px 0 12px">
            The button opens a member-by-member preview. Changes are applied only after review and confirmation;
            wallet adjustments may be credits or debits. Saved Self BV and original financial history are retained.
            A superadmin panel visit may separately generate due weekly payout reports and reserve eligible funds.
        </p>
        <a class="btn btn-primary" href="income_recalculate.php"><i class="fas fa-calculator" aria-hidden="true"></i> Recalculate Income &amp; BV</a>
    </section>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="tab" value="main">

        <h4 style="font-size:14px;margin:6px 0 12px">Joining &amp; Eligibility</h4>
        <div class="form-grid2">
            <div class="form-group">
                <label>Joining BV (Self BV a member must complete to earn commission &amp; points)</label>
                <input class="form-control" type="number" step="0.01" name="activation_bv" value="<?= e($plan['activation_bv']) ?>">
                <div class="form-hint" style="margin-top:6px">A member's Self BV establishes joining eligibility and contributes to their placement ancestors' team BV. Manual earning activation remains an override.</div>
            </div>
            <div class="form-group">
                <label>Matching requires eligible member (completed joining BV)</label>
                <select class="form-control" name="matching_requires_active">
                    <option value="1" <?= (int)$plan['matching_requires_active'] === 1 ? 'selected' : '' ?>>Yes</option>
                    <option value="0" <?= (int)$plan['matching_requires_active'] === 0 ? 'selected' : '' ?>>No</option>
                </select>
            </div>
        </div>

        <h4 style="font-size:14px;margin:16px 0 12px">1 · Direct Sponsor Income (once per qualifying personally sponsored member)</h4>
        <div class="form-grid2">
            <div class="form-group">
                <label>Direct sponsor income — % of joining BV</label>
                <input class="form-control" type="number" step="0.01" name="sponsor_percent" value="<?= e($plan['sponsor_percent']) ?>">
                <div class="form-hint" style="margin-top:6px">At 10% and 3,000 joining BV, the actual sponsor receives <b>₹300 once per qualifying personally sponsored member</b>, regardless of that member's placement. There is no per-leg limit.</div>
            </div>
        </div>

        <h4 style="font-size:14px;margin:16px 0 12px">2 · Matching Pair Income (every eligible pair)</h4>
        <div class="form-grid3">
            <div class="form-group">
                <label>BV per pair unit (1:1 matching unit)</label>
                <input class="form-control" type="number" step="0.01" name="pair_unit_bv" value="<?= e($plan['pair_unit_bv']) ?>">
            </div>
            <div class="form-group">
                <label>Income Type</label>
                <select class="form-control" name="binary_type">
                    <option value="percent" <?= $plan['binary_type'] === 'percent' ? 'selected' : '' ?>>% of matched BV</option>
                    <option value="fixed" <?= $plan['binary_type'] === 'fixed' ? 'selected' : '' ?>>Fixed ₹ per pair</option>
                </select>
            </div>
            <div class="form-group">
                <label>Value (% or ₹)</label>
                <input class="form-control" type="number" step="0.01" name="binary_value" value="<?= e($plan['binary_value']) ?>">
                <div class="form-hint" style="margin-top:6px">At the default settings, every 3,000 BV left + 3,000 BV right pair earns <b>₹450</b>. Sponsor income is not required. The joining eligibility setting above still applies.</div>
            </div>
        </div>

        <h4 style="font-size:14px;margin:16px 0 12px">3 · Direct Sponsor First-Match Bonus (once per personally sponsored immediate child)</h4>
        <div class="form-grid2">
            <div class="form-group">
                <label>Bonus — % of a personally sponsored immediate child's first matching pair income</label>
                <input class="form-control" type="number" step="0.01" name="sponsor_matching_percent" value="<?= e($plan['sponsor_matching_percent']) ?>">
                <div class="form-hint" style="margin-top:6px">At the defaults, 50% × ₹450 = <b>₹225 once</b>, only if the immediate placement parent was also the child's direct sponsor at the first pair. Eligibility is frozen then; a deeper referral or a child sponsored by someone else does not qualify.</div>
            </div>
        </div>

        <h4 style="font-size:14px;margin:16px 0 12px">4 · Points, Ranks &amp; Awards (rank rewards are paid to the wallet and included in payouts)</h4>
        <div class="form-grid2">
            <div class="form-group">
                <label>Points per matched pair unit</label>
                <input class="form-control" type="number" min="0" name="points_per_unit" value="<?= e($plan['points_per_unit']) ?>">
                <div class="form-hint" style="margin-top:6px">Points are awarded per matched pair using the configured unit and point rate. Points require joining eligibility or manual earning activation. Every <a href="ranks.php">rank</a> achievement credits that rank's reward amount to the member's <b>wallet balance</b> (wallet income — included in payouts). <a href="rewards.php">Award milestones</a> are recognition only.</div>
            </div>
        </div>

        <h4 style="font-size:14px;margin:16px 0 12px">Payouts</h4>
        <div class="form-grid3">
            <div class="form-group">
                <label>Minimum payout (₹)</label>
                <input class="form-control" type="number" step="0.01" name="payout_min" value="<?= e($plan['payout_min']) ?>">
            </div>
            <div class="form-group">
                <label>TDS %</label>
                <input class="form-control" type="number" step="0.01" name="tds_percent" value="<?= e($plan['tds_percent']) ?>">
            </div>
            <div class="form-group">
                <label>Admin / processing charge %</label>
                <input class="form-control" type="number" step="0.01" name="admin_charge_percent" value="<?= e($plan['admin_charge_percent']) ?>">
            </div>
        </div>

        <button class="btn btn-primary" type="submit">💾 Save Plan Settings</button>
    </form>

    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
