<?php
/**
 * Automatic weekly payout reports. All mutations share the income mutex.
 * New reports reserve funds without debiting the wallet. Only a confirmed
 * superadmin Paid action settles the eligible reservations. Historical
 * reports and manually requested payouts keep their original accounting.
 */

/** Fail closed if the additive weekly schema or transactional storage is missing. */
function weekly_payout_require_storage()
{
    static $checked = false;
    if ($checked) { return; }
    $tables = ['settings', 'admins', 'plan_settings', 'users', 'commissions', 'wallet_transactions', 'payouts',
        'payout_statements', 'payout_statement_rows', 'income_recalc_runs', 'income_recalc_entries',
        'weekly_payout_runs', 'weekly_payout_reservations', 'bv_logs', 'weekly_payout_bv_baselines',
        'weekly_payout_plan_history', 'weekly_payout_generations', 'weekly_payout_qualifications'];
    $marks = implode(',', array_fill(0, count($tables), '?'));
    $engines = [];
    foreach (q_all("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($marks)", $tables) as $row) {
        $engines[$row['TABLE_NAME']] = strtoupper((string)$row['ENGINE']);
    }
    foreach ($tables as $table) {
        if (($engines[$table] ?? '') !== 'INNODB') {
            throw new RuntimeException('Weekly payout storage is missing or is not InnoDB (' . $table . '). Apply DATABASE_CHANGES.sql during maintenance.');
        }
    }
    $checked = true;
}

/** Reservations remain in wallet_balance but cannot be spent twice. */
function weekly_reserved_amount($userId, $lock = false)
{
    weekly_payout_require_storage();
    if ($lock && !db()->inTransaction()) { throw new RuntimeException('Reservation locking requires a transaction.'); }
    $sql = "SELECT payout_id, amount FROM weekly_payout_reservations WHERE user_id=? AND status='reserved' ORDER BY payout_id";
    if ($lock) { $sql .= ' FOR UPDATE'; }
    $reserved = 0.0;
    foreach (q_all($sql, [(int)$userId]) as $row) { $reserved = round($reserved + (float)$row['amount'], 2); }
    return $reserved;
}

function weekly_available_wallet(array $user, $lock = false)
{
    return max(0.0, round((float)$user['wallet_balance'] - weekly_reserved_amount($user['id'], $lock), 2));
}

/** Display the wallet and its reservations from one consistent DB snapshot. */
function weekly_wallet_snapshot($userId)
{
    weekly_payout_require_storage();
    $row = q_row("SELECT u.wallet_balance, u.total_earned, u.total_withdrawn,
                         (SELECT COALESCE(SUM(r.amount), 0) FROM weekly_payout_reservations r
                          WHERE r.user_id=u.id AND r.status='reserved') AS reserved
                  FROM users u WHERE u.id=?", [(int)$userId]);
    if (!$row) { throw new RuntimeException('Wallet owner not found.'); }
    $row['reserved'] = round((float)$row['reserved'], 2);
    $row['available'] = max(0.0, round((float)$row['wallet_balance'] - $row['reserved'], 2));
    return $row;
}

/** The latest COMPLETED Saturday, in the configured application timezone. */
function weekly_latest_completed_saturday($asOf = null)
{
    $zone = new DateTimeZone(APP_TIMEZONE);
    $local = $asOf instanceof DateTimeInterface
        ? (new DateTimeImmutable('@' . $asOf->getTimestamp()))->setTimezone($zone)
        : new DateTimeImmutable('now', $zone);
    return $local->setTime(0, 0)->modify('last saturday')->format('Y-m-d');
}

function weekly_valid_period($periodEnd, $asOf = null)
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$periodEnd, new DateTimeZone(APP_TIMEZONE));
    return $date && $date->format('Y-m-d') === (string)$periodEnd && $date->format('w') === '6'
        && $periodEnd <= weekly_latest_completed_saturday($asOf);
}

/** A stored observation only proves Self BV from the instant it was made. */
function weekly_capture_bv_baseline(array $user, $at)
{
    q("INSERT IGNORE INTO weekly_payout_bv_baselines (user_id,self_bv,observed_at) VALUES (?,?,?)",
        [(int)$user['id'], $user['self_bv'], $at]);
}

function weekly_valid_timestamp($value)
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) { return false; }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone(APP_TIMEZONE));
    return $date && $date->format('Y-m-d H:i:s') === $value;
}

/** Identical to the tree renderer, including its nonpositive-setting guard. */
function weekly_green_threshold($raw)
{
    $value = (float)$raw;
    return $value > 0 ? $value : 3000.0;
}

/** Record the first observed saved threshold while holding the income mutex.
 * The saved updated_at is its earliest evidence when valid; otherwise the
 * observation starts now. Never create evidence from get_plan()'s fallback. */
function weekly_capture_plan_baseline(array $plan, $at, $adminId = null)
{
    if (!db()->inTransaction()) { throw new RuntimeException('Plan history requires a transaction.'); }
    weekly_payout_require_storage();
    if (!array_key_exists('updated_at', $plan)) { return false; }
    $last = q_row("SELECT * FROM weekly_payout_plan_history ORDER BY effective_at DESC,id DESC LIMIT 1 FOR UPDATE");
    if ($last) { return false; }
    $from = weekly_valid_timestamp($plan['updated_at']) && $plan['updated_at'] <= $at ? $plan['updated_at'] : $at;
    q("INSERT INTO weekly_payout_plan_history (activation_bv,effective_at,recorded_at,admin_id) VALUES (?,?,?,?)",
        [$plan['activation_bv'], $from, $at, $adminId === null ? null : (int)$adminId]);
    return true;
}

/** Capture existing Self BV and the saved green threshold during maintenance.
 * This does not generate reports, change wallets, or prove an earlier BV.
 * Old/non-cooperating writers must be stopped throughout maintenance. */
function weekly_capture_initial_evidence($adminId = null)
{
    return db_tx(function () use ($adminId) {
        income_rules_ready(true); // coordination is required even before the income baseline is ready
        weekly_payout_require_storage();
        $plan = q_row("SELECT * FROM plan_settings WHERE id=1 FOR UPDATE");
        if (!$plan) { throw new RuntimeException('MLM plan settings are missing; no weekly evidence was captured.'); }
        $at = now();
        $count = q("INSERT IGNORE INTO weekly_payout_bv_baselines (user_id,self_bv,observed_at)
                    SELECT id,self_bv,? FROM users", [$at])->rowCount();
        $planCaptured = weekly_capture_plan_baseline($plan, $at, $adminId);
        return ['observed_at' => $at, 'users' => $count, 'plan_captured' => $planCaptured];
    });
}

/** Called inside the plan-save transaction, before updating plan_settings.
 * An existing updated_at proves the old saved setting only from that date;
 * a missing timestamp never grants retrospective eligibility. */
function weekly_record_plan_change(array $old, array $new, $adminId, $at)
{
    if (!db()->inTransaction()) { throw new RuntimeException('Plan history requires a transaction.'); }
    weekly_payout_require_storage();
    $last = q_row("SELECT * FROM weekly_payout_plan_history ORDER BY effective_at DESC,id DESC LIMIT 1 FOR UPDATE");
    if ($last && ($last['effective_at'] > $at
        || abs((float)$last['activation_bv'] - (float)$old['activation_bv']) >= 0.001)) {
        throw new RuntimeException('The saved joining threshold does not match its recorded history. Review the plan history before saving.');
    }
    if (!$last) { weekly_capture_plan_baseline($old, $at, $adminId); }
    if (abs((float)$old['activation_bv'] - (float)$new['activation_bv']) >= 0.001) {
        q("INSERT INTO weekly_payout_plan_history (activation_bv,effective_at,recorded_at,admin_id) VALUES (?,?,?,?)",
            [$new['activation_bv'], $at, $at, (int)$adminId]);
    }
}

/** Return the green-ID threshold known to apply at this cutoff, or null.
 * Saved plan.updated_at is a lower bound on the current setting, not a
 * license to use today's setting for an earlier week. */
function weekly_threshold_at_cutoff(array $plan, $cut)
{
    $last = q_row("SELECT * FROM weekly_payout_plan_history ORDER BY effective_at DESC,id DESC LIMIT 1");
    if ($last) {
        // A direct, unrecorded change can have happened any time after the
        // last observation. Do not guess which threshold applied then.
        if (abs((float)$last['activation_bv'] - (float)$plan['activation_bv']) >= 0.001 && $cut >= $last['recorded_at']) {
            return ['value' => null, 'source' => 'unrecorded-plan-change'];
        }
        $entry = q_row("SELECT * FROM weekly_payout_plan_history WHERE effective_at<=? ORDER BY effective_at DESC,id DESC LIMIT 1", [$cut]);
        if ($entry) { return ['value' => weekly_green_threshold($entry['activation_bv']), 'source' => 'history#' . (int)$entry['id']]; }
        return ['value' => null, 'source' => 'no-earlier-plan-evidence'];
    }
    $savedAt = $plan['updated_at'] ?? null;
    if (weekly_valid_timestamp($savedAt) && $savedAt <= $cut) {
        return ['value' => weekly_green_threshold($plan['activation_bv']), 'source' => 'plan-saved:' . $savedAt];
    }
    return ['value' => null, 'source' => 'no-earlier-plan-evidence'];
}

/** Establish the member's green-ID or 3,000 Self BV qualification AS OF
 * Saturday, never from is_active/activated_at or a later observation. */
function weekly_qualification_at_cutoff(array $user, $cut, array $threshold)
{
    if (!weekly_valid_timestamp($user['created_at'] ?? null) || $user['created_at'] > $cut) {
        return ['status' => 'ineligible'];
    }
    $log = q_row("SELECT id,balance_after,created_at FROM bv_logs
                  WHERE user_id=? AND kind='self' AND created_at<=?
                  ORDER BY created_at DESC,id DESC LIMIT 1", [(int)$user['id'], $cut]);
    $base = q_row("SELECT self_bv,observed_at FROM weekly_payout_bv_baselines WHERE user_id=? AND observed_at<=?", [(int)$user['id'], $cut]);
    if ($log && (!weekly_valid_timestamp($log['created_at']) || $log['created_at'] < $user['created_at'])) { $log = null; }
    if ($base && (!weekly_valid_timestamp($base['observed_at']) || $base['observed_at'] < $user['created_at'])) { $base = null; }
    if (!$log && !$base) { return ['status' => 'unverified']; }
    if ($log && (!$base || $log['created_at'] > $base['observed_at'])) {
        $bv = (float)$log['balance_after']; $observed = $log['created_at']; $source = 'bv-log'; $logId = (int)$log['id'];
    } elseif ($base && (!$log || $base['observed_at'] > $log['created_at'])) {
        $bv = (float)$base['self_bv']; $observed = $base['observed_at']; $source = 'baseline'; $logId = null;
    } else {
        // Timestamps have second precision; if the order of two different
        // observations is unknowable, use the lower balance, never the higher.
        $bv = min((float)$base['self_bv'], (float)$log['balance_after']);
        $observed = $base['observed_at']; $source = 'same-second-lower'; $logId = (int)$log['id'];
    }
    if ($bv < 0) { return ['status' => 'unverified']; }
    if ($bv >= 3000.0) { $rule = '3000-self-bv'; }
    elseif ($threshold['value'] === null) { return ['status' => 'unverified']; }
    elseif ($bv >= $threshold['value']) { $rule = 'green-id'; }
    else { return ['status' => 'ineligible']; }
    return ['status' => 'qualified', 'self_bv' => $bv, 'observed_at' => $observed,
        'observation_source' => $source, 'bv_log_id' => $logId, 'rule' => $rule];
}

/** Build one new, outstanding-only statement inside the income transaction. */
function weekly_build_statement($periodEnd, array $plan, $runTs, array &$stats, $source = null, $adminId = null, $released = 0)
{
    $cut = $periodEnd . ' 23:59:59';
    // A first observation is useful for later weeks even if no reliable old
    // updated_at exists. Use the real observation time, not a test clock.
    weekly_capture_plan_baseline($plan, now());
    $threshold = weekly_threshold_at_cutoff($plan, $cut);
    $min = (float)$plan['payout_min'];
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,0,0,0,0,0,0,?)", [$runTs, $periodEnd, $runTs]);
    $statementId = (int)db()->lastInsertId();
    $stats['statement_id'] = $statementId;
    $totGross = $totTds = $totAdmin = $totNet = 0.0;
    foreach (q_all("SELECT id FROM users ORDER BY id") as $candidate) {
        $u = q_row("SELECT * FROM users WHERE id=? FOR UPDATE", [(int)$candidate['id']]);
        if (!$u) { continue; }
        // This observation is useful from today onwards only. It cannot make
        // a member qualify for the already-completed Saturday being built.
        weekly_capture_bv_baseline($u, now());
        $qualification = weekly_qualification_at_cutoff($u, $cut, $threshold);
        if ($qualification['status'] !== 'qualified') {
            $key = $qualification['status'] === 'ineligible' ? 'excluded_ineligible' : 'excluded_unverified';
            $stats[$key]++;
            continue; // Do not calculate or include an unqualified member's income.
        }
        // Earlier unpaid income carries forward. All pending/paid requests,
        // including legacy held requests and other weeks, are consumed once.
        $eligible = min(payout_eligible_amount($u['id'], $cut, true), payout_eligible_amount($u['id'], null, true));
        if ($eligible <= 0) { continue; }
        q("INSERT INTO weekly_payout_qualifications
           (statement_id,user_id,self_bv,observed_at,observation_source,bv_log_id,green_threshold,threshold_source,qualification_rule)
           VALUES (?,?,?,?,?,?,?,?,?)", [$statementId,$u['id'],$qualification['self_bv'],$qualification['observed_at'],
            $qualification['observation_source'],$qualification['bv_log_id'],$threshold['value'],$threshold['source'],$qualification['rule']]);
        $available = weekly_available_wallet($u, true);
        $amount = round(min($eligible, $available), 2);
        $kycOk = $u['kyc_status'] === 'verified';
        $bankOk = trim((string)$u['bank_name']) !== '' && trim((string)$u['bank_account_no']) !== ''
            && trim((string)$u['bank_ifsc']) !== '';
        [$tds, $admin, $net] = payout_deductions($amount, $plan);
        $reason = null;
        if ($u['status'] !== 'active') { $reason = 'Account is not active; income remains unpaid.'; }
        elseif ($eligible < $min) { $reason = 'Eligible income is below the payout minimum; it carries forward.'; }
        elseif ($available < $min) { $reason = 'Available wallet balance is below the payout minimum; income remains unpaid.'; }
        elseif (!$kycOk || !$bankOk) { $reason = 'KYC or bank details are incomplete; income remains unpaid.'; }
        if ($reason !== null) {
            [$blockedTds, $blockedAdmin, $blockedNet] = payout_deductions($eligible, $plan);
            $stats['blocked']++;
            q("INSERT INTO payout_statement_rows
               (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,
                kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,payout_id,reason)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,NULL,?)",
              [$statementId,$u['id'],$u['username'],$u['full_name'],$u['mobile'],$u['bank_name'],$u['bank_account_no'],
               $u['bank_ifsc'],$u['bank_holder'],$u['kyc_status'],(int)$bankOk,$eligible,$blockedTds,$blockedAdmin,$blockedNet,$reason]);
            continue;
        }
        $no = 'RPT' . date('ymd', strtotime($periodEnd)) . strtoupper(bin2hex(random_bytes(6)));
        q("INSERT INTO payouts (user_id,request_no,amount,tds_amount,admin_charge,net_amount,status,
           bank_name,bank_account_no,bank_ifsc,bank_holder,created_at) VALUES (?,?,?,?,?,?,'pending',?,?,?,?,?)",
          [$u['id'],$no,$amount,$tds,$admin,$net,$u['bank_name'],$u['bank_account_no'],$u['bank_ifsc'],$u['bank_holder'],$runTs]);
        $pid = (int)db()->lastInsertId();
        q("INSERT INTO weekly_payout_reservations (payout_id,statement_id,user_id,amount,status,created_at)
           VALUES (?,?,?,?,'reserved',?)", [$pid,$statementId,$u['id'],$amount,$runTs]);
        q("INSERT INTO payout_statement_rows
           (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,
            kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,payout_id,reason)
           VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,1,?,NULL)",
          [$statementId,$u['id'],$u['username'],$u['full_name'],$u['mobile'],$u['bank_name'],$u['bank_account_no'],
           $u['bank_ifsc'],$u['bank_holder'],$u['kyc_status'],$amount,$tds,$admin,$net,$pid]);
        $stats['created']++;
        $stats['total'] = round($stats['total'] + $amount, 2);
        $stats['net'] = round($stats['net'] + $net, 2);
        $totGross = round($totGross + $amount, 2); $totTds = round($totTds + $tds, 2);
        $totAdmin = round($totAdmin + $admin, 2); $totNet = round($totNet + $net, 2);
    }
    q("UPDATE payout_statements SET total_gross=?,total_tds=?,total_admin=?,total_net=?,members_done=?,members_blocked=? WHERE id=?",
      [$totGross,$totTds,$totAdmin,$totNet,$stats['created'],$stats['blocked'],$statementId]);
    $sourceJson = null;
    if ($source !== null) {
        $sourceJson = json_encode($source['run'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($sourceJson === false) { throw new RuntimeException('Unable to encode the original report audit.'); }
    }
    q("INSERT INTO weekly_payout_generations
       (statement_id,period_end,source_statement_id,source_status,source_run_json,generated_by,generated_at,
        cutoff_threshold,threshold_source,excluded_ineligible,excluded_unverified,released_count)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)", [$statementId,$periodEnd,$source['statement_id'] ?? null,
        $source['status'] ?? null,$sourceJson,$adminId,$runTs,$threshold['value'],$threshold['source'],
        $stats['excluded_ineligible'],$stats['excluded_unverified'],$released]);
    return $statementId;
}

function weekly_empty_stats($periodEnd)
{
    return ['created' => 0, 'blocked' => 0, 'skipped' => 0, 'total' => 0.0, 'net' => 0.0,
        'statement_id' => 0, 'outcome' => '', 'period_end' => $periodEnd,
        'excluded_ineligible' => 0, 'excluded_unverified' => 0, 'released' => 0];
}

/** Create at most one current report per completed week. Legacy reports
 * suppress automatic generation until a superadmin explicitly regenerates. */
function generate_payout_report($periodEnd = null, $asOf = null)
{
    $periodEnd = $periodEnd ?: weekly_latest_completed_saturday($asOf);
    $stats = weekly_empty_stats($periodEnd);
    if (!weekly_valid_period($periodEnd, $asOf)) {
        $stats['error'] = 'A payout report can only be generated for a completed Saturday.';
        return [false, null, $stats];
    }
    $runTs = null;
    db_tx(function () use ($periodEnd, &$stats, &$runTs) {
        if (!income_rules_ready(true)) { $stats['error'] = income_maintenance_message(); return; }
        weekly_payout_require_storage();
        $existing = q_row("SELECT * FROM weekly_payout_runs WHERE period_end=? FOR UPDATE", [$periodEnd]);
        if ($existing) {
            $stats['outcome'] = $existing['status'] === 'legacy' ? 'legacy' : 'existing';
            $stats['statement_id'] = (int)$existing['statement_id'];
            return;
        }
        if ((int)q_val("SELECT COUNT(*) FROM payout_statements WHERE period_date=?", [$periodEnd]) > 0) {
            q("INSERT INTO weekly_payout_runs (period_end,statement_id,status,created_at) VALUES (?,NULL,'legacy',?)", [$periodEnd, now()]);
            $stats['outcome'] = 'legacy';
            return;
        }
        $plan = get_plan(true);
        if (!payout_settings_valid($plan)) { $stats['error'] = 'Payout settings are invalid; check TDS, admin charges and the minimum.'; return; }
        $runTs = now();
        $statementId = weekly_build_statement($periodEnd, $plan, $runTs, $stats);
        q("INSERT INTO weekly_payout_runs (period_end,statement_id,status,created_at) VALUES (?,?,'unpaid',?)", [$periodEnd,$statementId,$runTs]);
        $stats['outcome'] = 'created';
    });
    return [$stats['outcome'] !== '', $runTs, $stats];
}

/** Supersede a current statement without editing its snapshot or paid payouts.
 * Old reservations are released (never refunded); paid and legacy held requests
 * remain consumed. A fresh report reserves only remaining cutoff entitlement. */
function regenerate_weekly_payout_report($sourceId, $adminId)
{
    return db_tx(function () use ($sourceId, $adminId) {
        if (!income_rules_ready(true)) { return [false, income_maintenance_message(), null]; }
        weekly_payout_require_storage();
        $admin = q_row("SELECT id FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [(int)$adminId]);
        if (!$admin) { return [false, 'An active superadmin is required.', null]; }
        $source = q_row("SELECT * FROM payout_statements WHERE id=? FOR UPDATE", [(int)$sourceId]);
        if (!$source || !weekly_valid_period($source['period_date'])) {
            return [false, 'Select an existing statement for a completed Saturday.', null];
        }
        $period = $source['period_date'];
        $next = q_row("SELECT statement_id FROM weekly_payout_generations WHERE source_statement_id=? FOR UPDATE", [(int)$sourceId]);
        if ($next) { return [false, 'This statement was already superseded by statement #' . (int)$next['statement_id'] . '.', null]; }
        $run = q_row("SELECT * FROM weekly_payout_runs WHERE period_end=? FOR UPDATE", [$period]);
        if ($run && $run['status'] !== 'legacy' && (int)$run['statement_id'] !== (int)$sourceId) {
            return [false, 'Regenerate the current statement #' . (int)$run['statement_id'] . ' for this week instead.', null];
        }
        if ($run && $run['status'] === 'legacy' && $run['statement_id'] !== null) {
            throw new RuntimeException('The legacy week marker is inconsistent; no statement was changed.');
        }
        if ($run && $run['status'] === 'in_process') {
            return [false, 'This report is In Process. First confirm it Paid or explicitly release its reservations after checking any external transfer.', null];
        }
        $plan = get_plan(true);
        if (!payout_settings_valid($plan)) { return [false, 'Payout settings are invalid; no statement was changed.', null]; }
        $at = now(); $released = 0;
        if ($run && $run['status'] !== 'legacy') {
            $rows = q_all("SELECT r.payout_id,r.user_id,r.amount AS reserved_amount,r.status AS reservation_status,
                                  p.user_id AS payout_user,p.amount,p.status AS payout_status
                           FROM weekly_payout_reservations r LEFT JOIN payouts p ON p.id=r.payout_id
                           WHERE r.statement_id=? ORDER BY r.user_id,r.payout_id FOR UPDATE", [(int)$sourceId]);
            $created = (int)q_val("SELECT COUNT(*) FROM payout_statement_rows WHERE statement_id=? AND payout_done=1", [(int)$sourceId]);
            $linked = (int)q_val("SELECT COUNT(*) FROM payout_statement_rows s JOIN weekly_payout_reservations r
                                 ON r.payout_id=s.payout_id AND r.statement_id=s.statement_id AND r.user_id=s.user_id AND r.amount=s.gross
                                 WHERE s.statement_id=? AND s.payout_done=1", [(int)$sourceId]);
            if ($created !== count($rows) || $linked !== count($rows)) {
                throw new RuntimeException('Weekly statement and reservation records do not match; no statement was changed.');
            }
            foreach ($rows as $row) {
                if ((int)$row['payout_user'] !== (int)$row['user_id']
                    || abs((float)$row['amount'] - (float)$row['reserved_amount']) >= 0.001) {
                    throw new RuntimeException('A weekly reservation is inconsistent; no statement was changed.');
                }
                if ($row['reservation_status'] === 'released' && $row['payout_status'] === 'rejected') { continue; }
                if ($run['status'] === 'paid' && $row['reservation_status'] === 'paid' && $row['payout_status'] === 'paid') { continue; }
                if ($run['status'] !== 'unpaid' || $row['reservation_status'] !== 'reserved' || $row['payout_status'] !== 'pending') {
                    throw new RuntimeException('A weekly reservation state is inconsistent; no statement was changed.');
                }
                $reason = 'Unpaid: reservation released for statement regeneration; no wallet refund or debit.';
                q("UPDATE payouts SET status='rejected',reject_reason=?,processed_by=? WHERE id=?", [$reason,(int)$adminId,$row['payout_id']]);
                q("UPDATE weekly_payout_reservations SET status='released',settled_at=? WHERE payout_id=?", [$at,$row['payout_id']]);
                $released++;
            }
        } elseif ((int)q_val("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=?", [(int)$sourceId]) > 0) {
            throw new RuntimeException('This statement has unlinked weekly reservations; no statement was changed.');
        }
        $stats = weekly_empty_stats($period); $stats['released'] = $released;
        $old = ['statement_id' => (int)$sourceId, 'status' => $run['status'] ?? 'legacy', 'run' => $run];
        $newId = weekly_build_statement($period, $plan, $at, $stats, $old, (int)$adminId, $released);
        if ($run) {
            q("UPDATE weekly_payout_runs SET statement_id=?,status='unpaid',created_at=?,in_process_at=NULL,in_process_by=NULL,paid_at=NULL,paid_by=NULL WHERE period_end=?",
                [$newId,$at,$period]);
        } else {
            q("INSERT INTO weekly_payout_runs (period_end,statement_id,status,created_at) VALUES (?,?,'unpaid',?)", [$period,$newId,$at]);
        }
        $stats['outcome'] = 'regenerated';
        return [true, 'Statement regenerated as #' . $newId . '. Original payments and history were retained; '
            . $released . ' unpaid reservation(s) were released without a debit or refund. The new statement covers only remaining eligible income. No bank transfer was sent.', $stats];
    });
}

/** A Saturday's automatic report becomes due on Monday, not Sunday. On
 * Sunday an older missed report may still be caught up by an admin visit. */
function weekly_latest_auto_saturday($asOf = null)
{
    $zone = new DateTimeZone(APP_TIMEZONE);
    $local = $asOf instanceof DateTimeInterface
        ? (new DateTimeImmutable('@' . $asOf->getTimestamp()))->setTimezone($zone)
        : new DateTimeImmutable('now', $zone);
    $latest = weekly_latest_completed_saturday($asOf);
    return $local->format('N') === '7'
        ? (new DateTimeImmutable($latest, $zone))->modify('-7 days')->format('Y-m-d')
        : $latest;
}

/** Generate through an explicit completed Saturday. The first invocation
 * starts with that week; later invocations catch up in order, at most 52. */
function weekly_payout_run_through($latest, $asOf = null)
{
    if (!weekly_valid_period($latest, $asOf)) {
        throw new InvalidArgumentException('Weekly payout catch-up requires a completed Saturday.');
    }
    weekly_payout_require_storage();
    $last = q_val("SELECT MAX(period_end) FROM weekly_payout_runs");
    $next = $last ? (new DateTimeImmutable($last, new DateTimeZone(APP_TIMEZONE)))->modify('+7 days')->format('Y-m-d') : $latest;
    $results = [];
    while ($next <= $latest && count($results) < 52) {
        [$ok, $ts, $stats] = generate_payout_report($next, $asOf);
        if (!$ok) { throw new RuntimeException($stats['error'] ?? 'Weekly payout generation failed.'); }
        $results[] = $stats;
        $next = (new DateTimeImmutable($next, new DateTimeZone(APP_TIMEZONE)))->modify('+7 days')->format('Y-m-d');
    }
    return $results;
}

/** Explicit manual catch-up can include the most recently completed Saturday. */
function weekly_payout_run_due($asOf = null)
{
    return weekly_payout_run_through(weekly_latest_completed_saturday($asOf), $asOf);
}

/** Automatic superadmin visits and the optional CLI fallback start on Monday. */
function weekly_payout_auto_run_due($asOf = null)
{
    return weekly_payout_run_through(weekly_latest_auto_saturday($asOf), $asOf);
}

/** Status label for a new weekly report header. */
function weekly_report_status($status)
{
    switch ($status) {
        case 'unpaid': return ['Unpaid', 'warning'];
        case 'in_process': return ['In Process', 'info'];
        case 'paid': return ['Paid', 'success'];
        default: return ['Legacy report', 'secondary'];
    }
}

/** Paid is a bookkeeping confirmation, not a bank transfer. All eligible
 * rows settle in one transaction; no row can be debited a second time. */
function process_weekly_payout_report($statementId, $action, $adminId)
{
    return db_tx(function () use ($statementId, $action, $adminId) {
        if (!income_rules_ready(true)) { return [false, income_maintenance_message()]; }
        weekly_payout_require_storage();
        $admin = q_row("SELECT id FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [(int)$adminId]);
        if (!$admin) { return [false, 'An active superadmin is required.']; }
        $run = q_row("SELECT * FROM weekly_payout_runs WHERE statement_id=? FOR UPDATE", [(int)$statementId]);
        if (!$run || $run['status'] === 'legacy') { return [false, 'Only new automatic weekly reports can be processed as a batch.']; }
        if ($run['status'] === 'paid') { return [false, 'This report is already marked paid; no balance was changed.']; }
        if ($action === 'in_process') {
            if ($run['status'] === 'in_process') { return [true, 'Report is already in process.']; }
            q("UPDATE weekly_payout_runs SET status='in_process',in_process_at=?,in_process_by=? WHERE statement_id=?", [now(),$adminId,$statementId]);
            return [true, 'Report marked in process. Member wallets remain reserved, not debited.'];
        }
        if ($action !== 'paid' && $action !== 'release') { return [false, 'Unknown weekly report action.']; }
        $plan = get_plan(true);
        if ($action === 'paid' && !payout_settings_valid($plan)) {
            return [false, 'Payout settings are invalid; no report payments were recorded.'];
        }
        $rows = q_all("SELECT r.payout_id,r.user_id,r.amount AS reserved_amount,r.status AS reservation_status,
                              p.user_id AS payout_user,p.amount,p.status AS payout_status,p.bank_name,p.bank_account_no,p.bank_ifsc,p.bank_holder
                       FROM weekly_payout_reservations r LEFT JOIN payouts p ON p.id=r.payout_id
                       WHERE r.statement_id=? ORDER BY r.user_id,r.payout_id FOR UPDATE", [(int)$statementId]);
        $createdRows = (int)q_val("SELECT COUNT(*) FROM payout_statement_rows WHERE statement_id=? AND payout_done=1", [(int)$statementId]);
        $linkedRows = (int)q_val("SELECT COUNT(*) FROM payout_statement_rows s JOIN weekly_payout_reservations r
                                 ON r.payout_id=s.payout_id AND r.statement_id=s.statement_id AND r.user_id=s.user_id AND r.amount=s.gross
                                 WHERE s.statement_id=? AND s.payout_done=1", [(int)$statementId]);
        if ($createdRows !== count($rows) || $linkedRows !== count($rows)) {
            throw new RuntimeException('Weekly statement and reservation records do not match. No report payments were recorded.');
        }
        $paid = 0; $released = 0; $at = now();
        $cut = $run['period_end'] . ' 23:59:59';
        $threshold = $action === 'paid' ? weekly_threshold_at_cutoff($plan, $cut) : null;
        foreach ($rows as $row) {
            if ((int)$row['payout_user'] !== (int)$row['user_id']
                || abs((float)$row['amount'] - (float)$row['reserved_amount']) >= 0.001) {
                throw new RuntimeException('A weekly reservation is inconsistent. No report payments were recorded.');
            }
            // A previous attempt may have released every ineligible row.
            if ($row['reservation_status'] === 'released' && $row['payout_status'] === 'rejected') { continue; }
            if ($row['reservation_status'] !== 'reserved' || $row['payout_status'] !== 'pending') {
                throw new RuntimeException('A weekly reservation is inconsistent. No report payments were recorded.');
            }
            if ($action === 'release') {
                // Explicit emergency escape hatch, e.g. before an income
                // correction. A reservation was never debited, so no refund.
                $reason = 'Unpaid: reservation released by superadmin; income can carry forward.';
                q("UPDATE payouts SET status='rejected',reject_reason=?,processed_by=? WHERE id=?", [$reason,$adminId,$row['payout_id']]);
                q("UPDATE weekly_payout_reservations SET status='released',settled_at=? WHERE payout_id=?", [$at,$row['payout_id']]);
                $released++;
                continue;
            }
            $u = q_row("SELECT * FROM users WHERE id=? FOR UPDATE", [(int)$row['user_id']]);
            if (!$u) { throw new RuntimeException('A member is missing. No report payments were recorded.'); }
            $bankOk = trim((string)$u['bank_name']) !== '' && trim((string)$u['bank_account_no']) !== '' && trim((string)$u['bank_ifsc']) !== '';
            $sameBank = trim((string)$u['bank_name']) === trim((string)$row['bank_name'])
                && trim((string)$u['bank_account_no']) === trim((string)$row['bank_account_no'])
                && strtoupper(trim((string)$u['bank_ifsc'])) === strtoupper(trim((string)$row['bank_ifsc']))
                && trim((string)$u['bank_holder']) === trim((string)$row['bank_holder']);
            $qualification = weekly_qualification_at_cutoff($u, $cut, $threshold);
            $stillEligible = $qualification['status'] === 'qualified'
                && payout_entitlement_difference($u['id'], $cut, true, $row['payout_id']) >= 0
                && payout_entitlement_difference($u['id'], null, true) >= 0;
            if ($u['status'] !== 'active' || $u['kyc_status'] !== 'verified' || !$bankOk || !$sameBank
                || (float)$row['amount'] < (float)$plan['payout_min'] || !$stillEligible) {
                // No wallet debit was made for this new reservation. Release it
                // without a refund; unpaid income may be included next week.
                $reason = 'Not paid: eligibility, minimum, bank details or income changed; reservation released.';
                q("UPDATE payouts SET status='rejected',reject_reason=?,processed_by=? WHERE id=?", [$reason,$adminId,$row['payout_id']]);
                q("UPDATE weekly_payout_reservations SET status='released',settled_at=? WHERE payout_id=?", [$at,$row['payout_id']]);
                $released++;
                continue;
            }
            // Transition the reservation inside this transaction before the
            // normal debit. Other reservations remain protected. A failure
            // rolls this transition and all preceding payments back together.
            q("UPDATE weekly_payout_reservations SET status='paid',settled_at=? WHERE payout_id=?", [$at,$row['payout_id']]);
            if (debit_wallet($u['id'], (float)$row['amount'], 'payout', (int)$row['payout_id'],
                'Weekly payout report #' . (int)$statementId . ' marked paid') === null) {
                throw new RuntimeException('A reserved wallet balance is insufficient. No report payments were recorded.');
            }
            q("UPDATE payouts SET status='paid',paid_at=?,processed_by=? WHERE id=?", [$at,$adminId,$row['payout_id']]);
            q("UPDATE users SET total_withdrawn=total_withdrawn+? WHERE id=?", [$row['amount'],$u['id']]);
            $paid++;
        }
        if ($action === 'release') {
            if (!$released) { return [false, 'There are no remaining reservations to release.']; }
            q("UPDATE weekly_payout_runs SET status='unpaid' WHERE statement_id=?", [(int)$statementId]);
            return [true, $released . ' reservation(s) released; members remain unpaid and no wallet was debited or refunded.'];
        }
        // Paid is a report-level finalization, including an empty batch; it
        // never changes blocked/released member rows to paid.
        q("UPDATE weekly_payout_runs SET status='paid',paid_at=?,paid_by=? WHERE statement_id=?", [$at,$adminId,$statementId]);
        return [true, 'Report marked Paid: ' . $paid . ' eligible member payout(s) recorded.'
            . ($released ? ' ' . $released . ' ineligible reservation(s) released unpaid without a wallet debit.' : '')
            . ' Other ineligible members remain unpaid. No bank transfer was initiated.'];
    });
}
