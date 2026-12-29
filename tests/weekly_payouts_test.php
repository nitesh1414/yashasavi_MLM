<?php
/**
 * Destructive integration tests. ONLY run against a disposable yash_test_* DB.
 *
 * YASH_TEST_DB=yash_test_weekly YASH_TEST_ALLOW_RESET=1 php tests/weekly_payouts_test.php lifecycle
 * Repeat for scheduling, auto_visit, legacy, upgrade, reconciliation, rollback,
 * multiweek, eligibility, kyc, storage, cutoff, plan_history, baseline,
 * regeneration, regeneration_legacy, regeneration_chain, regeneration_rollback,
 * cutoff_settlement, visibility, manual_all, manual_shortfall, manual_released,
 * manual_rollback, manual_legacy, and manual_corrupt.
 * Each scenario drops and reseeds all application tables in its test database.
 */
define('YASH_CLI', true);
if (!defined('DB_NAME')) { define('DB_NAME', (string)getenv('YASH_TEST_DB')); }
$allowReset = defined('YASH_TEST_ALLOW_RESET') ? YASH_TEST_ALLOW_RESET : getenv('YASH_TEST_ALLOW_RESET');
if (!preg_match('/^yash_test_[a-z0-9_]+$/', DB_NAME) || (string)$allowReset !== '1') {
    fwrite(STDERR, "Refusing to run: select a disposable yash_test_* DB and set YASH_TEST_ALLOW_RESET=1.\n");
    exit(1);
}
require __DIR__ . '/../includes/init.php';
require __DIR__ . '/../includes/payout_lib.php';
require __DIR__ . '/../includes/income_recalculation.php';
require __DIR__ . '/../includes/kyc.php';
require __DIR__ . '/../install/seed.php';
$scenario = defined('WEEKLY_TEST_SCENARIO') ? WEEKLY_TEST_SCENARIO : ($argv[1] ?? '');
$scenarios = ['lifecycle', 'scheduling', 'auto_visit', 'legacy', 'upgrade', 'reconciliation', 'rollback', 'multiweek',
    'eligibility', 'kyc', 'storage', 'cutoff', 'plan_history', 'baseline', 'regeneration', 'regeneration_legacy',
    'regeneration_chain', 'regeneration_rollback', 'cutoff_settlement', 'visibility',
    'manual_all', 'manual_shortfall', 'manual_released', 'manual_rollback', 'manual_legacy', 'manual_corrupt'];
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, 'Choose a scenario: ' . implode(', ', $scenarios) . "\n"); exit(1);
}
seed_database(true);
$checks = 0;
function w_check($condition, $message)
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++; echo 'PASS: ' . $message . "\n";
}
function w_eq($actual, $expected, $message)
{
    w_check(is_numeric($actual) && is_numeric($expected) ? abs((float)$actual - (float)$expected) < 0.001 : $actual === $expected,
        $message . ' (got ' . json_encode($actual) . ', expected ' . json_encode($expected) . ')');
}
function w_qualified($id)
{
    // Give old regression fixtures explicit, dated qualification evidence;
    // the cutoff-specific scenarios below deliberately construct other states.
    q("UPDATE users SET created_at='2020-01-01 00:00:00',self_bv=3000 WHERE id=?", [$id]);
    q("INSERT INTO bv_logs (user_id,order_id,kind,bv,balance_after,note,created_at)
       VALUES (?,NULL,'self',3000,3000,'Dated weekly test qualification','2020-01-02 00:00:00')", [$id]);
}
function w_member($name, $qualify = true)
{
    [$ok, $id, $message] = register_distributor(['sponsor' => '1', 'leg' => 'L', 'full_name' => 'Test ' . $name,
        'email' => '', 'mobile' => '9876543210', 'password' => 'TestPassword123', 'dob' => '', 'marital_status' => '',
        'nationality' => 'Indian', 'address' => '', 'city' => '', 'state' => '', 'pincode' => '', 'nominee_name' => '',
        'nominee_relation' => '', 'bank_holder' => '', 'bank_account_no' => '', 'bank_ifsc' => '', 'bank_name' => '',
        'bank_branch' => '', 'aadhaar_no' => '', 'pan_no' => '']);
    if (!$ok) { throw new RuntimeException('Test member registration failed: ' . $message); }
    if ($qualify) { w_qualified($id); }
    else { q("UPDATE users SET created_at='2020-01-01 00:00:00' WHERE id=?", [$id]); }
    return $id;
}
function w_bank($id)
{
    q("UPDATE users SET kyc_status='verified',bank_name='Test Bank',bank_account_no=?,bank_ifsc='TEST0001',bank_holder='Test Holder' WHERE id=?",
        ['123456' . $id, $id]);
}
function w_bv($id, $balance, $at)
{
    $before = (float)q_val('SELECT self_bv FROM users WHERE id=?', [$id]);
    q('UPDATE users SET self_bv=? WHERE id=?', [$balance, $id]);
    q("INSERT INTO bv_logs (user_id,order_id,kind,bv,balance_after,note,created_at) VALUES (?,NULL,'self',?,?,?,?)",
        [$id, round($balance - $before, 2), $balance, 'Dated cutoff test', $at]);
}
function w_plan_at($threshold, $at)
{
    db_tx(function () use ($threshold, $at) {
        income_rules_ready(true);
        $old = q_row('SELECT * FROM plan_settings WHERE id=1 FOR UPDATE');
        $new = $old; $new['activation_bv'] = $threshold;
        weekly_record_plan_change($old, $new, 1, $at);
        q('UPDATE plan_settings SET activation_bv=?,updated_at=? WHERE id=1', [$threshold,$at]);
    });
}
function w_earning($id, $type, $amount, $date)
{
    $GLOBALS['__commission_clock'] = $date;
    try {
        db_tx(function () use ($id, $type, $amount) {
            income_rules_ready(true);
            add_commission($id, null, $type, $amount, 0, null, 'Weekly test income');
        });
    } finally { unset($GLOBALS['__commission_clock']); }
}
function w_dates()
{
    $sat = weekly_latest_completed_saturday();
    $d = new DateTimeImmutable($sat, new DateTimeZone(APP_TIMEZONE));
    return [$sat, $d->modify('-14 days')->format('Y-m-d') . ' 12:00:00',
        $d->modify('-2 days')->format('Y-m-d') . ' 12:00:00',
        $d->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
        $d->modify('+7 days')->format('Y-m-d'), $d->modify('+8 days')->setTime(0, 1)];
}
function w_digest($sql)
{
    return hash('sha256', json_encode(q_all($sql), JSON_UNESCAPED_UNICODE));
}
function w_row($statementId, $userId)
{
    foreach (payout_statement_rows($statementId) as $row) { if ((int)$row['user_id'] === (int)$userId) { return $row; } }
    return null;
}
function w_visibility_financial_digest()
{
    $tables = ['users'=>'id', 'commissions'=>'id', 'wallet_transactions'=>'id', 'payouts'=>'id',
        'payout_statements'=>'id', 'payout_statement_rows'=>'id', 'weekly_payout_runs'=>'period_end',
        'weekly_payout_reservations'=>'payout_id', 'weekly_payout_generations'=>'statement_id',
        'weekly_payout_qualifications'=>'statement_id,user_id', 'weekly_payout_regenerations'=>'id',
        'weekly_payout_regeneration_rows'=>'row_id', 'weekly_payout_regeneration_qualifications'=>'regeneration_id,user_id',
        'weekly_payout_reservation_archive'=>'payout_id', 'weekly_payout_bv_baselines'=>'user_id',
        'weekly_payout_plan_history'=>'id', 'weekly_payout_manual_confirmations'=>'row_id', 'bv_logs'=>'id'];
    $state = [];
    foreach ($tables as $table => $order) { $state[$table] = q_all("SELECT * FROM $table ORDER BY $order"); }
    return hash('sha256', weekly_payout_audit_json($state));
}

w_qualified(1);

if ($scenario === 'lifecycle') {
    [$sat, $old, $within, $newWeek, $nextSat, $nextSunday] = w_dates();
    $a = 1; $b = w_member('Below minimum'); $c = w_member('Missing KYC'); $d = w_member('Missing bank');
    $e = w_member('Blocked'); $f = w_member('KYC changes'); $g = w_member('Second eligible');
    foreach ([$a, $b, $c, $d, $e, $f, $g] as $id) { w_bank($id); }
    q("UPDATE users SET kyc_status='pending' WHERE id=?", [$c]);
    q("UPDATE users SET bank_account_no=NULL WHERE id=?", [$d]);
    q("UPDATE users SET status='blocked' WHERE id=?", [$e]);
    w_earning($a, 'sponsor', 300, $old); w_earning($a, 'binary', 200, $within);
    w_earning($a, 'sponsor_matching', 100, $within); w_earning($a, 'rank', 100, $within);
    w_earning($a, 'binary', 300, $newWeek);
    w_earning($b, 'sponsor', 499.99, $old); w_earning($c, 'binary', 600, $old);
    w_earning($d, 'rank', 650, $old); w_earning($e, 'sponsor', 700, $old);
    w_earning($f, 'binary', 800, $old); w_earning($g, 'sponsor', 500, $within);
    [$ok, $ts, $s] = generate_payout_report(); $statement = $s['statement_id'];
    w_check($ok && $s['outcome'] === 'created', 'the completed week generates a report');
    w_eq($s['period_end'], $sat, 'report ends on the latest completed Saturday');
    w_eq($s['created'], 3, 'only three eligible members receive reservations');
    w_eq($s['blocked'], 4, 'below-minimum, KYC, bank and blocked members remain unpaid');
    w_eq($s['total'], 2000, 'gross includes all eligible income types and earlier carry-forward');
    w_eq($s['net'], 1800, 'TDS and admin deductions use generation-time rates');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 1000, 'generation does not debit the wallet');
    w_eq(weekly_reserved_amount($a), 700, 'completed-week income is reserved, current-week income is not');
    $walletSnapshot = weekly_wallet_snapshot($a);
    w_check((float)$walletSnapshot['wallet_balance'] === 1000.0 && $walletSnapshot['reserved'] === 700.0
        && $walletSnapshot['available'] === 300.0, 'wallet display reads balance, reservation and availability together');
    w_eq(payout_eligible_amount($a), 300, 'reservation offsets entitlement exactly once');
    $aRow = w_row($statement, $a); $fRow = w_row($statement, $f);
    w_eq(payout_statement_status($aRow)[0], 'Unpaid', 'a newly generated report member is Unpaid');
    w_eq(w_row($statement, $b)['gross'], 499.99, 'below-minimum income is visible and carried forward');
    w_check(strpos(w_row($statement, $c)['reason'], 'KYC') !== false, 'missing KYC is reported');
    w_check(strpos(w_row($statement, $d)['reason'], 'bank') !== false, 'missing bank is reported');
    w_check(strpos(w_row($statement, $e)['reason'], 'active') !== false, 'blocked member is reported');
    $snapshot = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . (int)$statement . ' ORDER BY id');
    $txCount = (int)q_val('SELECT COUNT(*) FROM wallet_transactions WHERE user_id=?', [$a]);
    w_check(debit_wallet($a, 301, 'purchase', null, 'Reservation test') === null, 'purchase cannot spend a reservation');
    w_check(debit_wallet($a, 300, 'purchase', null, 'Unreserved funds') !== null, 'unreserved funds may still be spent');
    w_eq(q_val('SELECT COUNT(*) FROM wallet_transactions WHERE user_id=?', [$a]), $txCount + 1, 'failed debit has no wallet ledger entry');
    w_earning($a, 'binary', 600, $newWeek);
    [$manualOk, $manualResult] = request_payout($a, 700);
    w_check(!$manualOk && strpos($manualResult, 'available wallet') !== false, 'manual withdrawal cannot use reserved funds even with sufficient entitlement');
    [$manualOk, $manual] = request_payout($a, 600);
    w_check($manualOk, 'manual withdrawal can use additional unreserved funds');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 700, 'manual request keeps its immediate-debit behavior');
    w_check(!process_payout($aRow['payout_id'], 'paid', 1)[0] && !process_payout($aRow['payout_id'], 'reject', 1)[0], 'weekly requests cannot be paid or refunded individually');
    [$ok2, $ts2, $again] = generate_payout_report();
    w_check($ok2 && $again['outcome'] === 'existing' && $again['statement_id'] === $statement, 'repeated generation returns the same report');
    w_eq(q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?', [$sat]), 1, 'duplicate generation never creates another weekly statement');
    w_check(process_weekly_payout_report($statement, 'in_process', 1)[0], 'superadmin marks the report In Process');
    w_eq(payout_statement_status(w_row($statement, $a))[0], 'In Process', 'member status follows In Process');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 700, 'In Process does not debit a reservation');
    q("UPDATE users SET kyc_status='pending' WHERE id=?", [$f]);
    w_check(process_weekly_payout_report($statement, 'paid', 1)[0], 'the batch marks all still-eligible reservations Paid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 0, 'first eligible wallet is debited exactly once');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$g]), 0, 'second eligible wallet is debited in the same batch');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$f]), 800, 'member whose KYC changed is not debited or refunded');
    w_eq(q_val('SELECT total_withdrawn FROM users WHERE id=?', [$a]), 700, 'total withdrawn increases by paid gross only');
    $walletSnapshot = weekly_wallet_snapshot($a);
    w_check((float)$walletSnapshot['wallet_balance'] === 0.0 && $walletSnapshot['reserved'] === 0.0
        && (float)$walletSnapshot['total_withdrawn'] === 700.0, 'wallet display reflects paid settlement consistently');
    w_eq(q_val('SELECT total_earned FROM users WHERE id=?', [$a]), 1600, 'paid payout does not change lifetime earned');
    w_eq(payout_statement_status(w_row($statement, $a))[0], 'Paid', 'member sees Paid after settlement');
    w_eq(payout_statement_status(w_row($statement, $f))[0], 'Unpaid · released', 'changed KYC remains unpaid and is released');
    w_eq(payout_statement_status(w_row($statement, $b))[0], 'Unpaid', 'a blocked row remains unpaid even when the batch is Paid');
    w_eq(w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . (int)$statement . ' ORDER BY id'), $snapshot, 'report snapshot is unchanged by later status transitions');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id=? AND type='debit'", [$aRow['payout_id']]), 1, 'exactly one wallet debit records the paid reservation');
    w_check(!process_weekly_payout_report($statement, 'paid', 1)[0], 'a repeated Paid action is refused');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 0, 'repeated Paid does not change the wallet');
    w_check(process_payout($manual, 'reject', 1)[0], 'separate held manual payout still refunds on rejection');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$a]), 600, 'legacy-style manual refund restores only the held amount');
    w_eq(q_val('SELECT total_earned FROM users WHERE id=?', [$a]), 1600, 'manual refund does not inflate lifetime earned');
    w_bank($c); w_bank($d); w_bank($f); q("UPDATE users SET status='active' WHERE id=?", [$e]);
    w_earning($b, 'binary', 0.01, $newWeek);
    [$ok3, $ts3, $next] = generate_payout_report($nextSat, $nextSunday);
    w_check($ok3 && $next['created'] === 6, 'next week reserves newly eligible carry-forward members');
    w_eq(w_row($next['statement_id'], $b)['gross'], 500, 'below-minimum income carries forward into next week');
    w_eq(w_row($next['statement_id'], $c)['gross'], 600, 'KYC-blocked income carries forward');
    w_eq(w_row($next['statement_id'], $f)['gross'], 800, 'released income is eligible in a later report');
    w_eq(weekly_reserved_amount($a), 600, 'new report reserves only the available wallet cap');
}

if ($scenario === 'scheduling') {
    $zone = new DateTimeZone(APP_TIMEZONE);
    $justBefore = new DateTimeImmutable('2026-08-08 23:59:59', $zone);
    $justAfter = new DateTimeImmutable('2026-08-09 00:00:00', $zone);
    w_eq(weekly_latest_completed_saturday($justBefore), '2026-08-01', 'Saturday is not complete before local midnight');
    w_eq(weekly_latest_completed_saturday($justAfter), '2026-08-08', 'the completed week changes at Sunday midnight');
    w_eq(weekly_latest_completed_saturday(new DateTimeImmutable('2026-08-08 18:29:59', new DateTimeZone('UTC'))), '2026-08-01', 'UTC input is converted to application timezone before cutoff');
    w_eq(weekly_latest_completed_saturday(new DateTimeImmutable('2026-08-08 18:30:00', new DateTimeZone('UTC'))), '2026-08-08', 'the UTC instant at local Sunday midnight closes the week');
    w_check(!weekly_valid_period('2026-08-08', $justBefore), 'an unfinished Saturday cannot be generated');
    w_check(!weekly_valid_period('2026-08-07', $justAfter) && !weekly_valid_period('2026-02-30', $justAfter), 'invalid dates and non-Saturdays are refused');
    [$ok, $ts, $bad] = generate_payout_report('2026-08-08', $justBefore);
    w_check(!$ok && !empty($bad['error']), 'invalid report generation returns an actionable error');
    w_eq(q_val('SELECT COUNT(*) FROM payout_statements'), 0, 'invalid generation creates no statement');
    $first = weekly_payout_run_due($justBefore);
    w_check(count($first) === 1 && $first[0]['period_end'] === '2026-08-01', 'first scheduler run starts with latest completed week, not artificial history');
    w_check(process_weekly_payout_report($first[0]['statement_id'], 'in_process', 1)[0], 'even an empty report can be marked In Process');
    [$emptyPaid, $emptyMessage] = process_weekly_payout_report($first[0]['statement_id'], 'paid', 1);
    w_check($emptyPaid && strpos($emptyMessage, '0 eligible member') !== false, 'empty report can be finalized without claiming a member payment');
    w_eq(count(weekly_payout_run_due($justBefore)), 0, 'a repeated invocation is a no-op');
    $next = weekly_payout_run_due($justAfter);
    w_check(count($next) === 1 && $next[0]['period_end'] === '2026-08-08', 'first Sunday invocation creates the newly completed week');
    $later = weekly_payout_run_due(new DateTimeImmutable('2026-08-30 00:01:00', $zone));
    w_check(count($later) === 3 && $later[0]['period_end'] === '2026-08-15' && $later[2]['period_end'] === '2026-08-29', 'missed weeks are generated oldest first');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_runs'), 5, 'each completed week is represented once');
    seed_database(true);
    $oldEnd = (new DateTimeImmutable(weekly_latest_completed_saturday(), $zone))->modify('-60 weeks')->format('Y-m-d');
    w_check(generate_payout_report($oldEnd)[0], 'older completed report can seed catch-up');
    $part = weekly_payout_run_due();
    w_eq(count($part), 52, 'one invocation limits catch-up to 52 weeks');
    w_eq(count(weekly_payout_run_due()), 8, 'a later invocation resumes the remaining weeks');
    w_eq(count(weekly_payout_run_due()), 0, 'catch-up completes without duplicates');
}

if ($scenario === 'auto_visit') {
    $zone = new DateTimeZone(APP_TIMEZONE);
    $sunday = new DateTimeImmutable('2026-08-09 23:59:59', $zone);
    $monday = new DateTimeImmutable('2026-08-10 00:00:00', $zone);
    w_eq(weekly_latest_auto_saturday($sunday), '2026-08-01', 'Sunday auto-run excludes the just-closed Saturday');
    w_eq(weekly_latest_auto_saturday($monday), '2026-08-08', 'automatic eligibility changes at Monday midnight');
    w_eq(weekly_latest_auto_saturday(new DateTimeImmutable('2026-08-09 18:29:59', new DateTimeZone('UTC'))), '2026-08-01', 'automatic cutoff uses the application timezone before Monday');
    w_eq(weekly_latest_auto_saturday(new DateTimeImmutable('2026-08-09 18:30:00', new DateTimeZone('UTC'))), '2026-08-08', 'UTC instant at local Monday midnight is eligible');
    w_bank(1); w_earning(1, 'binary', 1000, '2026-07-29 12:00:00');
    $old = weekly_payout_auto_run_due($sunday);
    w_check(count($old) === 1 && $old[0]['period_end'] === '2026-08-01', 'a Sunday visit catches up an older overdue week');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_runs WHERE period_end=?', ['2026-08-08']), 0, 'Sunday visit does not automatically run the newly closed week');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'automatic generation does not debit the wallet');
    w_eq(q_val("SELECT status FROM weekly_payout_runs WHERE period_end='2026-08-01'"), 'unpaid', 'automatic report remains Unpaid');
    w_eq(q_val("SELECT COALESCE(SUM(amount),0) FROM weekly_payout_reservations WHERE status='reserved'"), 1000, 'eligible funds are reserved once');
    w_eq(count(weekly_payout_auto_run_due($sunday)), 0, 'repeated Sunday visits do not duplicate reports');
    $new = weekly_payout_auto_run_due($monday);
    w_check(count($new) === 1 && $new[0]['period_end'] === '2026-08-08', 'first Monday visit generates the due week');
    w_eq(count(weekly_payout_auto_run_due($monday)), 0, 'refreshing on Monday is idempotent');
    $caughtUp = weekly_payout_auto_run_due(new DateTimeImmutable('2026-09-01 11:00:00', $zone));
    w_check(count($caughtUp) === 3 && $caughtUp[0]['period_end'] === '2026-08-15'
        && $caughtUp[2]['period_end'] === '2026-08-29', 'a later Tuesday visit catches up missed Mondays in order');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_runs'), 5, 'one report exists per due week');
    w_eq(q_val("SELECT COUNT(*) FROM weekly_payout_runs WHERE status='paid'"), 0, 'automatic visits never mark reports Paid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'catch-up does not make a payment or debit');
}

if ($scenario === 'legacy') {
    [$sat, $old, $within, $newWeek, $nextSat, $nextSunday] = w_dates();
    w_bank(1); w_earning(1, 'binary', 2000, $old);
    [$ok, $p1] = request_payout(1, 700); [$ok2, $p2] = request_payout(1, 600);
    w_check($ok && $ok2, 'legacy-style manual requests are already held');
    foreach ([$p1, $p2] as $p) {
        q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
           VALUES (?,?,0,0,0,0,1,0,?)", [now(),$sat,now()]);
        $sid = (int)db()->lastInsertId();
        q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
           VALUES (?,1,'YSH100001','Legacy member','9876543210',?,1,?)", [$sid, $p === $p1 ? 700 : 600, $p]);
    }
    $payouts = w_digest('SELECT * FROM payouts ORDER BY id');
    $statements = w_digest('SELECT * FROM payout_statements ORDER BY id');
    $rows = w_digest('SELECT * FROM payout_statement_rows ORDER BY id');
    [$ok3, $ts, $s] = generate_payout_report();
    w_check($ok3 && $s['outcome'] === 'legacy', 'historical duplicate reports suppress a new report for the week');
    w_eq(w_digest('SELECT * FROM payouts ORDER BY id'), $payouts, 'legacy payouts are not rewritten by generation');
    w_eq(w_digest('SELECT * FROM payout_statements ORDER BY id'), $statements, 'duplicate legacy headers are unchanged');
    w_eq(w_digest('SELECT * FROM payout_statement_rows ORDER BY id'), $rows, 'legacy snapshots remain unchanged');
    w_eq(q_val("SELECT status FROM weekly_payout_runs WHERE period_end=?", [$sat]), 'legacy', 'a legacy marker prevents later duplication');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 700, 'legacy report detection does not debit again');
    w_check(process_payout($p1, 'paid', 1)[0], 'old held request can still be individually marked paid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 700, 'marking an old held request paid does not debit it again');
    w_check(process_payout($p2, 'reject', 1)[0] && !process_payout($p2, 'reject', 1)[0], 'old held request is refunded only once');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1300, 'legacy refund returns exactly the held gross');
    w_eq(q_val('SELECT total_earned FROM users WHERE id=1'), 2000, 'legacy refund does not change earned income');
    $next = weekly_payout_run_due($nextSunday);
    w_check(count($next) === 1 && $next[0]['created'] === 1, 'later new report includes remaining eligible legacy income');
    w_eq(weekly_reserved_amount(1), 1300, 'new report reserves only unpaid income after legacy paid/rejected requests');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1300, 'the new reservation remains in the wallet');
}

if ($scenario === 'upgrade') {
    [$sat, $old] = w_dates();
    w_bank(1); w_earning(1, 'binary', 1000, $old);
    [$ok, $payout] = request_payout(1, 600);
    w_check($ok, 'a legacy pending request is already held before the upgrade');
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,600,30,30,540,1,0,?)", [now(),$sat,now()]);
    $sid = (int)db()->lastInsertId();
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
       VALUES (?,1,'YSH100001','Legacy','9876543210',600,1,?)", [$sid,$payout]);
    $payoutHash = w_digest('SELECT * FROM payouts ORDER BY id');
    $statementHash = w_digest('SELECT * FROM payout_statements ORDER BY id');
    $rowHash = w_digest('SELECT * FROM payout_statement_rows ORDER BY id');
    foreach (['weekly_payout_manual_confirmations','weekly_payout_statement_hides','weekly_payout_reservation_archive','weekly_payout_regeneration_qualifications','weekly_payout_regeneration_rows','weekly_payout_regenerations',
              'weekly_payout_qualifications','weekly_payout_generations','weekly_payout_plan_history',
              'weekly_payout_bv_baselines','weekly_payout_reservations','weekly_payout_runs'] as $table) {
        db()->exec('DROP TABLE ' . $table);
    }
    $failed = false;
    try { debit_wallet(1, 100, 'admin', null, 'Missing migration'); } catch (Throwable $ex) { $failed = true; }
    w_check($failed, 'missing reservation storage fails closed');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 400, 'missing storage cannot cause a partial debit');
    $sql = file_get_contents(__DIR__ . '/../DATABASE_CHANGES.sql');
    preg_match_all('/CREATE TABLE IF NOT EXISTS (?:weekly_payout_runs|weekly_payout_reservations|weekly_payout_bv_baselines|weekly_payout_plan_history|weekly_payout_generations|weekly_payout_qualifications|weekly_payout_regenerations|weekly_payout_regeneration_rows|weekly_payout_regeneration_qualifications|weekly_payout_reservation_archive|weekly_payout_statement_hides|weekly_payout_manual_confirmations)\s*\(.*?\) ENGINE=InnoDB[^;]*;/s', $sql, $matches);
    w_eq(count($matches[0]), 12, 'deployment SQL defines weekly storage, evidence, history, visibility and manual confirmation tables');
    foreach ([1, 2] as $attempt) { foreach ($matches[0] as $ddl) { db()->exec($ddl); } }
    w_eq(w_digest('SELECT * FROM payouts ORDER BY id'), $payoutHash, 'additive migration preserves legacy payout records');
    w_eq(w_digest('SELECT * FROM payout_statements ORDER BY id'), $statementHash, 'additive migration preserves legacy statement headers');
    w_eq(w_digest('SELECT * FROM payout_statement_rows ORDER BY id'), $rowHash, 'additive migration preserves legacy snapshots');
    w_eq(q_val("SELECT svalue FROM settings WHERE skey='income_rules_1850'"), 'ready', 'upgrade does not reset an already-reviewed income baseline');
    [$ok2, $ts, $s] = generate_payout_report();
    w_check($ok2 && $s['outcome'] === 'legacy', 'migrated legacy week is detected without re-holding or duplicating');
    w_check(process_payout($payout, 'paid', 1)[0], 'migrated held payout still uses individual processing');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 400, 'legacy payment after migration is not debited twice');
}

if ($scenario === 'reconciliation') {
    [$sat, $old, $within, $newWeek] = w_dates();
    w_bank(1); w_earning(1, 'binary', 1000, $old);
    [$ok, $ts, $s] = generate_payout_report(); $sid = $s['statement_id'];
    $preview = income_preview_reconciliation();
    w_eq($preview['rows'][1]['before']['payout_reserved'], 1000, 'reconciliation preview includes the current reservation');
    w_check(strpos(implode(' ', $preview['errors']), 'reserved for a weekly payout') !== false, 'negative correction cannot spend reserved funds');
    try { income_apply_reconciliation($preview['hash'], 1); w_check(false, 'conflicting reconciliation must not apply'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'blocking issues') !== false, 'conflicting apply is refused'); }
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'blocked reconciliation leaves wallet unchanged');
    $ledger = (int)q_val('SELECT COUNT(*) FROM wallet_transactions');
    w_check(process_weekly_payout_report($sid, 'release', 1)[0], 'superadmin can explicitly release an unpaid reservation');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'release is neither a debit nor a refund');
    w_eq(q_val('SELECT COUNT(*) FROM wallet_transactions'), $ledger, 'release creates no artificial wallet transaction');
    w_eq(weekly_reserved_amount(1), 0, 'released reservation no longer blocks the wallet');
    w_eq(payout_statement_status(w_row($sid, 1))[0], 'Unpaid · released', 'released statement remains visibly unpaid');
    try { income_apply_reconciliation($preview['hash'], 1); w_check(false, 'old preview must not apply after release'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'changed since') !== false, 'reservation release invalidates the old preview'); }
    $fresh = income_preview_reconciliation();
    w_eq(count($fresh['errors']), 0, 'fresh preview can proceed after release');
    income_apply_reconciliation($fresh['hash'], 1);
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 0, 'reviewed correction is appended after releasing the reservation');
    w_eq(q_val("SELECT COUNT(*) FROM commissions WHERE type='binary'"), 2, 'original income and signed correction are preserved');

    seed_database(true);
    w_qualified(1); w_bank(1); w_earning(1, 'binary', 1000, $old);
    db_tx(function () { income_rules_ready(true); credit_wallet(1, 1000, 'admin', null, 'Unreserved funds'); });
    [$ok, $ts, $s] = generate_payout_report(); $sid = $s['statement_id'];
    $p = income_preview_reconciliation();
    w_eq(count($p['errors']), 0, 'a correction funded by unreserved wallet funds is allowed');
    income_apply_reconciliation($p['hash'], 1);
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'correction leaves the reservation fully backed');
    w_earning(1, 'binary', 1000, $newWeek);
    w_eq(payout_entitlement_difference(1), 0, 'new-week income could cover total current entitlement');
    $count = (int)q_val('SELECT COUNT(*) FROM wallet_transactions');
    [$paid, $msg] = process_weekly_payout_report($sid, 'paid', 1);
    w_check($paid && strpos($msg, '0 eligible member') !== false && strpos($msg, 'released unpaid') !== false,
        'reversed closed-week income is released instead of using future income');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 2000, 'ineligible settlement does not debit or refund');
    w_eq(q_val('SELECT COUNT(*) FROM wallet_transactions'), $count, 'ineligible settlement adds no wallet transaction');
    w_eq(payout_eligible_amount(1), 1000, 'new-week income remains available for a later report');
    w_eq(payout_statement_status(w_row($sid, 1))[0], 'Unpaid · released', 'a finalized batch does not claim the ineligible member was paid');
    w_check(!process_weekly_payout_report($sid, 'paid', 1)[0], 'retry after all rows were released is safe');
}

if ($scenario === 'rollback') {
    [$sat, $old] = w_dates();
    $b = w_member('Rollback'); w_bank(1); w_bank($b);
    w_earning(1, 'binary', 600, $old); w_earning($b, 'binary', 600, $old);
    [$ok, $ts, $s] = generate_payout_report(); $sid = $s['statement_id'];
    w_check(!process_weekly_payout_report($sid, 'paid', 2)[0], 'non-superadmin cannot settle a report');
    q("UPDATE admins SET status='blocked' WHERE id=1");
    w_check(!process_weekly_payout_report($sid, 'in_process', 1)[0], 'blocked superadmin cannot change report status');
    q("UPDATE admins SET status='active' WHERE id=1");
    // Simulate an out-of-band corrupt writer; the entire batch must roll back.
    q('UPDATE users SET wallet_balance=0 WHERE id=?', [$b]);
    $txCount = (int)q_val('SELECT COUNT(*) FROM wallet_transactions');
    try { process_weekly_payout_report($sid, 'paid', 1); w_check(false, 'a reservation shortfall must abort'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'insufficient') !== false, 'a reservation shortfall aborts the batch'); }
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 600, 'a previously visited member debit rolled back');
    w_eq(q_val('SELECT total_withdrawn FROM users WHERE id=1'), 0, 'withdrawn counter rolled back');
    w_eq(q_val('SELECT COUNT(*) FROM wallet_transactions'), $txCount, 'failed batch leaves no partial ledger entries');
    w_eq(q_val("SELECT COUNT(*) FROM weekly_payout_reservations WHERE status='reserved'"), 2, 'all reservations remain reserved after rollback');
    w_eq(q_val("SELECT COUNT(*) FROM payouts WHERE status='pending'"), 2, 'all payouts remain pending after rollback');
    w_eq(q_val('SELECT status FROM weekly_payout_runs WHERE statement_id=?', [$sid]), 'unpaid', 'report status also rolls back');
    q('UPDATE users SET wallet_balance=600 WHERE id=?', [$b]);
    w_check(process_weekly_payout_report($sid, 'paid', 1)[0], 'corrected batch can be retried safely');
    w_eq(q_val("SELECT COUNT(*) FROM payouts WHERE status='paid'"), 2, 'both members are paid together after retry');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'"), 2, 'successful retry creates one debit per member');
}

if ($scenario === 'multiweek') {
    [$sat, $old, $within, $newWeek, $nextSat, $nextSunday] = w_dates();
    w_bank(1); w_earning(1, 'binary', 1000, $old);
    [$ok, $ts, $first] = generate_payout_report();
    w_earning(1, 'binary', 1000, $newWeek);
    [$ok2, $ts2, $second] = generate_payout_report($nextSat, $nextSunday);
    w_check($ok && $ok2 && $second['created'] === 1, 'two different closed weeks can have separate reservations');
    w_eq(weekly_reserved_amount(1), 2000, 'both reservations are protected');
    w_check(process_weekly_payout_report($first['statement_id'], 'paid', 1)[0], 'later reservation does not invalidate earlier cutoff entitlement');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'paying the earlier week leaves the later reservation in the wallet');
    w_eq(weekly_reserved_amount(1), 1000, 'later reservation remains protected after first settlement');
    w_check(debit_wallet(1, 1, 'admin', null, 'Must not spend') === null, 'remaining reservation cannot be spent');
    w_check(process_weekly_payout_report($second['statement_id'], 'paid', 1)[0], 'second report settles its own reservation');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 0, 'both payouts debit once in total');
    w_eq(q_val('SELECT total_earned FROM users WHERE id=1'), 2000, 'multiple payments do not alter lifetime earned');
}

if ($scenario === 'eligibility') {
    [$sat, $old] = w_dates();
    $b = w_member('Minimum changes'); $c = w_member('Remains eligible');
    foreach ([1, $b, $c] as $id) { w_bank($id); }
    w_earning(1, 'binary', 1000, $old); w_earning($b, 'sponsor', 800, $old); w_earning($c, 'rank', 1000, $old);
    [$ok, $ts, $s] = generate_payout_report(); $sid = $s['statement_id'];
    $rootRow = w_row($sid, 1); $bRow = w_row($sid, $b); $cRow = w_row($sid, $c);
    $snapshot = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . (int)$sid . ' ORDER BY id');
    q("UPDATE users SET bank_account_no='987654321' WHERE id=1");
    q('UPDATE plan_settings SET payout_min=900, tds_percent=80, admin_charge_percent=10 WHERE id=1');
    w_check(process_weekly_payout_report($sid, 'paid', 1)[0], 'batch settles members still eligible after settings and bank changes');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'changed bank account releases a reservation without debit');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$b]), 800, 'reservation now below the minimum stays unpaid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$c]), 0, 'still-eligible member is paid');
    w_eq(payout_statement_status(w_row($sid, 1))[0], 'Unpaid · released', 'changed-bank member status is unpaid');
    w_eq(payout_statement_status(w_row($sid, $b))[0], 'Unpaid · released', 'below-current-minimum member status is unpaid');
    w_eq(q_val('SELECT tds_amount FROM payouts WHERE id=?', [$cRow['payout_id']]), 50, 'paid payout retains its original TDS rather than current plan rate');
    w_eq(q_val('SELECT net_amount FROM payouts WHERE id=?', [$cRow['payout_id']]), 900, 'paid net retains the original generation-time split');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id IN (?,?)", [$rootRow['payout_id'],$bRow['payout_id']]), 0,
        'released reservations create neither debit nor refund entries');
    w_eq(w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . (int)$sid . ' ORDER BY id'), $snapshot, 'bank and rate changes do not rewrite the snapshot');
}

if ($scenario === 'kyc') {
    [$sat, $old, $within, $newWeek, $nextSat, $nextSunday] = w_dates();
    w_bank(1);
    q("UPDATE users SET pan_image='kyc/old.png',aadhaar_image='kyc/aadhaar.png' WHERE id=1");
    w_earning(1, 'binary', 1000, $old);
    [$ok, $ts, $s] = generate_payout_report(); $sid = $s['statement_id'];
    w_check($ok && $s['created'] === 1, 'verified member initially has a reservation');
    $oldReview = kyc_review_snapshot(q_row('SELECT * FROM users WHERE id=1'));
    $oldImages = kyc_replace_documents(1, 'kyc/new.png', null);
    $current = q_row('SELECT * FROM users WHERE id=1');
    w_check($oldImages['pan_image'] === 'kyc/old.png' && $current['pan_image'] === 'kyc/new.png'
        && $current['aadhaar_image'] === 'kyc/aadhaar.png' && $current['kyc_status'] === 'pending',
        'replacing a document atomically makes KYC pending and keeps the untouched document');
    try { kyc_review_decide(1, 'kyc_reject', $oldReview, 'Outdated'); w_check(false, 'stale rejection must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'changed since') !== false, 'an old review cannot reject new KYC documents'); }
    $pendingReview = kyc_review_snapshot($current);
    kyc_replace_documents(1, 'kyc/newer.png', null);
    try { kyc_review_decide(1, 'kyc_verify', $pendingReview); w_check(false, 'stale verification must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'changed since') !== false, 'an old review cannot verify newly submitted KYC documents'); }
    try { kyc_replace_documents(1, '', null); w_check(false, 'invalid document path must fail'); }
    catch (InvalidArgumentException $ex) { w_check(q_val('SELECT pan_image FROM users WHERE id=1') === 'kyc/newer.png', 'invalid replacement leaves the current document intact'); }
    w_check(process_weekly_payout_report($sid, 'paid', 1)[0], 'batch can finalize after KYC changes');
    w_eq(payout_statement_status(w_row($sid, 1))[0], 'Unpaid · released', 'changed KYC is released and remains unpaid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 1000, 'unverified member is not debited');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout'"), 0, 'KYC release creates no payout debit');
    $fresh = kyc_review_snapshot(q_row('SELECT * FROM users WHERE id=1'));
    kyc_review_decide(1, 'kyc_verify', $fresh);
    w_eq(q_val('SELECT kyc_status FROM users WHERE id=1'), 'verified', 'a fresh review can verify current documents');
    [$nextOk, $nextTs, $next] = generate_payout_report($nextSat, $nextSunday);
    w_check($nextOk && $next['created'] === 1, 'verified carry-forward can be reserved in a later report');
    w_eq(weekly_reserved_amount(1), 1000, 'later report reserves the original unpaid amount');
}

if ($scenario === 'storage') {
    // The storage guard must fail closed before any debit if a required table
    // lacks transactional semantics. Restore its engine for the next reset.
    db()->exec('ALTER TABLE weekly_payout_reservations ENGINE=MyISAM');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'nontransactional reservation storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'InnoDB') !== false, 'nontransactional reservation storage is refused'); }
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 0, 'storage failure does not change the wallet');
    db()->exec('ALTER TABLE weekly_payout_reservations ENGINE=InnoDB');
    db()->exec('ALTER TABLE weekly_payout_reservation_archive ENGINE=MyISAM');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'nontransactional archive storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_reservation_archive') !== false, 'nontransactional history archive is refused'); }
    db()->exec('ALTER TABLE weekly_payout_reservation_archive ENGINE=InnoDB');
    db()->exec('ALTER TABLE weekly_payout_statement_hides ENGINE=MyISAM');
    try { weekly_payout_visibility_preview(1); w_check(false, 'nontransactional visibility storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_statement_hides') !== false, 'nontransactional visibility history is refused'); }
    db()->exec('ALTER TABLE weekly_payout_statement_hides ENGINE=InnoDB');
    db()->exec('DROP TABLE weekly_payout_statement_hides');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'missing visibility storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_statement_hides') !== false, 'missing visibility history is refused'); }
    foreach (install_schema() as $ddl) {
        if (strpos($ddl, 'CREATE TABLE IF NOT EXISTS weekly_payout_statement_hides') === 0) { db()->exec($ddl); }
    }
    db()->exec('ALTER TABLE weekly_payout_manual_confirmations ENGINE=MyISAM');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'nontransactional manual confirmation storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_manual_confirmations') !== false, 'nontransactional manual confirmation storage is refused'); }
    db()->exec('ALTER TABLE weekly_payout_manual_confirmations ENGINE=InnoDB');
    db()->exec('DROP TABLE weekly_payout_manual_confirmations');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'missing manual confirmation storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_manual_confirmations') !== false, 'missing manual confirmation storage is refused'); }
    foreach (install_schema() as $ddl) {
        if (strpos($ddl, 'CREATE TABLE IF NOT EXISTS weekly_payout_manual_confirmations') === 0) { db()->exec($ddl); }
    }
    db()->exec('DROP TABLE weekly_payout_regeneration_rows');
    try { debit_wallet(1, 1, 'admin', null, 'Test'); w_check(false, 'missing audit storage must fail'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(), 'weekly_payout_regeneration_rows') !== false, 'missing regeneration audit storage is refused'); }
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'), 0, 'missing or nontransactional history cannot cause a partial debit');
}

if ($scenario === 'cutoff') {
    [$sat, $old, $within, $newWeek, $nextSat, $nextSunday] = w_dates();
    $red = w_member('Manually active red', false); $green = w_member('Historically green', false);
    $edge = w_member('Exactly Saturday', false); $late = w_member('After Saturday', false);
    $unknown = w_member('No dated evidence', false);
    foreach ([$red,$green,$edge,$late,$unknown] as $id) { w_bank($id); w_earning($id, 'binary', 800, $old); }
    q("UPDATE plan_settings SET activation_bv=3000,updated_at='2020-01-01 00:00:00' WHERE id=1");
    w_plan_at(2000, $sat . ' 08:00:00');
    w_plan_at(5000, $newWeek); // The current tree may differ from the historical cutoff.
    w_bv($red, 1999.99, $within);
    q("UPDATE users SET is_active=1,activated_at='2020-01-02 00:00:00' WHERE id=?", [$red]);
    w_bv($green, 2000, $within); // Green at cutoff although it never reached 3,000.
    w_bv($edge, 3000, $sat . ' 23:59:59');
    w_bv($late, 1000, $within); w_bv($late, 3000, $newWeek);
    q('UPDATE users SET self_bv=3000,is_active=1 WHERE id=?', [$unknown]); // no dated proof
    // A corrupt post-cutoff audit entry would throw if the red member's
    // income were calculated. The eligibility filter must run first.
    q("INSERT INTO income_recalc_runs (admin_id,snapshot_hash,plan_json,summary_json,created_at) VALUES (1,?,'{}','{}',?)", [str_repeat('a',64),$newWeek]);
    $audit = (int)db()->lastInsertId();
    q("INSERT INTO income_recalc_entries (run_id,user_id,before_json,after_json,adjustment_json) VALUES (?,?,'{}','{}','invalid')", [$audit,$red]);
    [$ok, $ts, $s] = generate_payout_report($sat); $sid = $s['statement_id'];
    w_check($ok && $s['created'] === 2, 'only historically green or 3,000-BV members are calculated and reserved');
    w_check(!w_row($sid,$red) && !w_row($sid,$late) && !w_row($sid,$unknown), 'manual red, later qualification and missing evidence never appear');
    w_check((bool)w_row($sid,$green) && (bool)w_row($sid,$edge), 'green at cutoff and exactly 23:59:59 qualify');
    w_eq(q_val('SELECT qualification_rule FROM weekly_payout_qualifications WHERE statement_id=? AND user_id=?', [$sid,$green]), 'green-id', 'historical green rule is recorded per member');
    w_eq(q_val('SELECT green_threshold FROM weekly_payout_qualifications WHERE statement_id=? AND user_id=?', [$sid,$green]), 2000, 'the plan threshold at cutoff, not today, is recorded');
    w_eq(q_val('SELECT qualification_rule FROM weekly_payout_qualifications WHERE statement_id=? AND user_id=?', [$sid,$edge]), '3000-self-bv', 'exactly 3,000 qualifies independently of the current plan');
    w_check($s['excluded_ineligible'] >= 2 && $s['excluded_unverified'] >= 1, 'excluded and unverified member counts are audited outside the statement');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?', [$red]), 800, 'red income remains in the wallet, not held or debited');
    w_eq(q_val('SELECT COUNT(*) FROM payouts WHERE user_id=?', [$red]), 0, 'no payout exists for a manually activated red member');
    w_check(q_val('SELECT observed_at FROM weekly_payout_bv_baselines WHERE user_id=?', [$unknown]) > $sat . ' 23:59:59', 'a new baseline is not backdated to the closed week');
    q('DELETE FROM income_recalc_entries WHERE run_id=?', [$audit]); q('DELETE FROM income_recalc_runs WHERE id=?', [$audit]);
    // Qualification happens after the first report's actual baseline observation.
    $redQualifiesAt = (new DateTimeImmutable(now(), new DateTimeZone(APP_TIMEZONE)))->modify('+1 second')->format('Y-m-d H:i:s');
    w_bv($red, 3000, $redQualifiesAt);
    [$ok2, $ts2, $later] = generate_payout_report($nextSat, $nextSunday);
    w_check($ok2 && $later['created'] === 3, 'after qualification, earlier unpaid income carries into the next week');
    foreach ([$red,$late,$unknown] as $id) { w_eq(w_row($later['statement_id'],$id)['gross'], 800, 'carry-forward remains available after qualification for member ' . $id); }
    w_eq(weekly_reserved_amount($red), 800, 'red member funds become reserved only in the qualifying week');
    [$regen, $message, $revised] = regenerate_weekly_payout_report($sid, 1);
    w_check($regen && !w_row($revised['statement_id'],$red) && !w_row($revised['statement_id'],$late)
        && !w_row($revised['statement_id'],$unknown), 'regenerating a past Saturday never uses subsequent qualification or a later baseline');
    w_eq(weekly_reserved_amount($red), 800, 'regenerating the earlier week does not disturb a later reservation');
}

if ($scenario === 'plan_history') {
    [$sat, $old, $within, $newWeek] = w_dates();
    $member = w_member('Green only after plan change', false); $full = w_member('Full BV', false);
    foreach ([$member,$full] as $id) { w_bank($id); w_earning($id,'binary',900,$old); }
    w_bv($member,2500,$within); w_bv($full,3000,$within);
    q("UPDATE plan_settings SET activation_bv=5000,updated_at='2020-01-01 00:00:00' WHERE id=1");
    w_plan_at(2000,$newWeek);
    [$ok,$ts,$s] = generate_payout_report($sat);
    w_check($ok && !w_row($s['statement_id'],$member) && (bool)w_row($s['statement_id'],$full),
        'a lower future green threshold cannot retroactively qualify a member below 3,000');
    w_eq(q_val('SELECT cutoff_threshold FROM weekly_payout_generations WHERE statement_id=?', [$s['statement_id']]),5000,'original higher threshold is audited');
    q('UPDATE plan_settings SET activation_bv=1000 WHERE id=1'); // Simulate a non-cooperating writer.
    $plan = get_plan(true);
    $oldThreshold = weekly_threshold_at_cutoff($plan, $sat . ' 23:59:59');
    $unknownThreshold = weekly_threshold_at_cutoff($plan, $newWeek);
    w_eq($oldThreshold['value'],5000,'an earlier recorded cutoff remains known after an untracked change');
    w_check($unknownThreshold['value'] === null && $unknownThreshold['source'] === 'unrecorded-plan-change', 'an untracked plan change fails closed rather than guessing');
    try { w_plan_at(3000, date('Y-m-d H:i:s', strtotime($newWeek . ' +1 second'))); w_check(false,'unrecorded plan change must block a save'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(),'history') !== false,'a plan save cannot silently erase a history discrepancy'); }
    q('DELETE FROM weekly_payout_plan_history');
    q('UPDATE plan_settings SET activation_bv=1000,updated_at=? WHERE id=1', [$newWeek]);
    $plan = get_plan(true); $threshold = weekly_threshold_at_cutoff($plan, $sat . ' 23:59:59');
    w_check($threshold['value'] === null, 'a current plan last saved after cutoff is not retroactive evidence');
    w_eq(weekly_qualification_at_cutoff(q_row('SELECT * FROM users WHERE id=?',[$member]),$sat.' 23:59:59',$threshold)['status'],
        'unverified','below 3,000 with an unknown old threshold is excluded');
    w_eq(weekly_qualification_at_cutoff(q_row('SELECT * FROM users WHERE id=?',[$full]),$sat.' 23:59:59',$threshold)['status'],
        'qualified','a dated 3,000 Self BV balance qualifies even without historical plan evidence');
    $tie = w_member('Ambiguous second',false); w_bv($tie,3000,$within);
    q('INSERT INTO weekly_payout_bv_baselines (user_id,self_bv,observed_at) VALUES (?,1000,?)',[$tie,$within]);
    w_eq(weekly_qualification_at_cutoff(q_row('SELECT * FROM users WHERE id=?',[$tie]),$sat.' 23:59:59',['value'=>3000.0,'source'=>'test'])['status'],
        'ineligible','contradictory observations in the same second use the lower balance');
}

if ($scenario === 'baseline') {
    [$sat,$old,$within,$newWeek,$nextSat,$nextSunday] = w_dates();
    $green = w_member('Plan observation', false); w_bank($green); w_bv($green, 2500, $within);
    w_earning($green, 'binary', 800, $old);
    q('UPDATE plan_settings SET activation_bv=2000,updated_at=NULL WHERE id=1');
    $before = now();
    [$ok,$ts,$first] = generate_payout_report($sat);
    w_check($ok && !w_row($first['statement_id'],$green), 'a missing plan timestamp cannot prove an earlier green threshold');
    $observed = q_row('SELECT * FROM weekly_payout_plan_history ORDER BY id LIMIT 1');
    w_check($observed && $observed['effective_at'] >= $before && $observed['effective_at'] === $observed['recorded_at']
        && $observed['effective_at'] > $sat . ' 23:59:59', 'first threshold observation is recorded at real time, never backdated');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?',[$green]),800,'unverified historical income remains unpaid');
    $evidence = weekly_capture_initial_evidence();
    w_check(!$evidence['plan_captured'] && $evidence['users'] === 0, 'repeated maintenance capture retains the original observations');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_plan_history'),1,'idempotent capture does not duplicate threshold history');
    [$ok2,$ts2,$later] = generate_payout_report($nextSat,$nextSunday);
    $row = w_row($later['statement_id'],$green);
    w_check($ok2 && $row && (float)$row['gross'] === 800.0, 'prospectively observed green status releases earlier unpaid income in a later week');
    w_eq($row['cutoff_qualification_rule'],'green-id','later report uses the green rule rather than assuming 3,000');
    w_eq($row['cutoff_green_threshold'],2000,'later report records the observed saved threshold');
}

if ($scenario === 'regeneration') {
    [$sat,$old,$within,$newWeek] = w_dates();
    $b = w_member('Regeneration KYC'); w_bank(1); w_bank($b);
    w_earning(1,'binary',1000,$old); w_earning($b,'binary',1000,$old);
    [$ok,$ts,$first] = generate_payout_report($sat); $sid = $first['statement_id'];
    $header = q_row('SELECT * FROM payout_statements WHERE id=?',[$sid]);
    $rows = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . (int)$sid . ' ORDER BY id');
    $ledger = w_digest('SELECT * FROM wallet_transactions ORDER BY id');
    $firstPayout = w_row($sid,1)['payout_id'];
    w_check(!regenerate_weekly_payout_report($sid,2,0)[0], 'non-superadmin cannot regenerate a statement');
    q("UPDATE admins SET status='blocked' WHERE id=1");
    w_check(!regenerate_weekly_payout_report($sid,1,0)[0], 'blocked superadmin cannot regenerate');
    q("UPDATE admins SET status='active' WHERE id=1");
    q("UPDATE users SET kyc_status='pending' WHERE id=?",[$b]);
    [$ok,$message,$second] = regenerate_weekly_payout_report($sid,1,0); $token1 = $second['generation_token'];
    w_check($ok && $second['statement_id'] === $sid && $second['released'] === 2,
        'unpaid regeneration updates the same statement and releases old reservations');
    w_eq(q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$sat]),1,'regeneration never creates another Weekly Payout Statement');
    $history = q_row('SELECT * FROM weekly_payout_regenerations WHERE id=?',[$token1]);
    w_check($history && json_decode($history['statement_json'],true) == $header && (int)$history['regenerated_by'] === 1,
        'the complete original header and regeneration actor remain in audit history');
    w_eq(w_digest('SELECT r.* FROM payout_statement_rows r JOIN weekly_payout_regeneration_rows h ON h.row_id=r.id WHERE h.regeneration_id='.(int)$token1.' ORDER BY r.id'),
        $rows,'the original member rows remain unchanged and linked to the audit');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_regeneration_qualifications WHERE regeneration_id=?',[$token1]),2,'original cutoff qualification evidence is retained');
    w_eq(q_val("SELECT COUNT(*) FROM weekly_payout_reservation_archive WHERE regeneration_id=? AND status='released' AND prior_reservation_status='reserved'",[$token1]),2,
        'old reservations retain their prior and released state in the archive');
    $priorRows = payout_statement_history_rows($token1);
    w_check(count($priorRows) === 2 && $priorRows[0]['payout_status_at_regen'] === 'pending'
        && $priorRows[0]['prior_reservation_status'] === 'reserved' && $priorRows[0]['payout_status'] === 'rejected',
        'history distinguishes the original pending request from the released current status');
    w_eq(w_digest('SELECT * FROM wallet_transactions ORDER BY id'),$ledger,'regeneration neither debits nor refunds wallets');
    w_check($second['created'] === 1 && $second['blocked'] === 1 && strpos(w_row($sid,$b)['reason'],'KYC') !== false,
        'current KYC is rechecked rather than blindly carrying an old reservation forward');
    w_check(!regenerate_weekly_payout_report($sid,1,0)[0] && !process_weekly_payout_report($sid,'paid',1,0)[0],
        'a stale regeneration or Paid action cannot process the changed statement');
    w_check(!process_payout($firstPayout,'reject',1)[0], 'an archived weekly reservation cannot be individually refunded');
    w_check(process_weekly_payout_report($sid,'in_process',1,$token1)[0], 'the refreshed report can enter In Process');
    w_check(!regenerate_weekly_payout_report($sid,1,$token1)[0], 'in-process reports cannot be regenerated while external payment may be pending');
    w_check(process_weekly_payout_report($sid,'release',1,$token1)[0], 'superadmin can explicitly release after checking external payment');
    [$ok,$message,$third] = regenerate_weekly_payout_report($sid,1,$token1); $token2 = $third['generation_token'];
    w_check($ok && $third['statement_id'] === $sid && $third['created'] === 1 && $third['blocked'] === 1,
        'a released report is regenerated safely using the same id');
    $paidId = w_row($sid,1)['payout_id'];
    w_check(process_weekly_payout_report($sid,'paid',1,$token2)[0], 'a qualified original payout is recorded');
    $paidHash = w_digest('SELECT * FROM payouts WHERE id=' . (int)$paidId);
    $paidLedger = w_digest('SELECT * FROM wallet_transactions WHERE ref_type=\'payout\' AND ref_id=' . (int)$paidId);
    w_earning(1,'binary',700,$old); w_earning(1,'binary',500,$newWeek); w_bank($b);
    [$ok,$message,$fourth] = regenerate_weekly_payout_report($sid,1,$token2); $token3 = $fourth['generation_token'];
    w_check($ok && $fourth['statement_id'] === $sid && $fourth['created'] === 2 && $fourth['total'] == 1700,
        'paid regeneration changes the same report and reserves only newly available cutoff income');
    w_eq(w_row($sid,1)['gross'],700,'already paid 1,000 and next-week income are excluded from the current amount');
    w_eq(w_row($sid,$b)['gross'],1000,'previously KYC-blocked cutoff income can now be reserved');
    w_eq(w_digest('SELECT * FROM payouts WHERE id=' . (int)$paidId),$paidHash,'original paid payout is not rewritten');
    w_eq(w_digest('SELECT * FROM wallet_transactions WHERE ref_type=\'payout\' AND ref_id=' . (int)$paidId),$paidLedger,'original paid debit is not rewritten');
    $history = q_row('SELECT * FROM weekly_payout_regenerations WHERE id=?',[$token3]);
    $oldRun = json_decode($history['run_json'],true);
    w_check((int)$history['statement_id'] === (int)$sid && $history['previous_status'] === 'paid'
        && (int)$history['regenerated_by'] === 1 && $oldRun['paid_at'] && (int)$oldRun['paid_by'] === 1,
        'in-place audit retains prior status, paid timestamp, payer and regeneration actor');
    $paidHistoryRows = payout_statement_history_rows($token3); $priorPaid = null;
    foreach ($paidHistoryRows as $historyRow) { if ((int)$historyRow['payout_id'] === (int)$paidId) { $priorPaid = $historyRow; break; } }
    w_check(count($paidHistoryRows) === 2 && q_val('SELECT status FROM weekly_payout_reservation_archive WHERE payout_id=?',[$paidId]) === 'paid'
        && $priorPaid && $priorPaid['payout_status_at_regen'] === 'paid' && $priorPaid['payout_paid_at_regen']
        && (int)$priorPaid['payout_processed_by_regen'] === 1,
        'previous rows, paid reservation and original paid metadata remain accessible in the audit');
    $entry = null;
    foreach (payout_entitlement_ledger(1)['rows'] as $item) { if ($item['id'] === (int)$paidId) { $entry = $item; break; } }
    w_check($entry && strpos($entry['desc'],'WEEKLY PAYOUT') !== false && strpos($entry['desc'],'Paid') !== false && $entry['dr'] === 1000.0,
        'the member entitlement ledger still identifies an archived payment as a paid weekly payout once');
    $memberStatements = member_payout_statements(1);
    w_check(count(array_filter($memberStatements,function ($r) use ($sid) { return (int)$r['id'] === (int)$sid; })) === 1,
        'a member sees only one Weekly Payout Statement for the refreshed report');
    w_check(process_weekly_payout_report($sid,'paid',1,$token3)[0], 'additional reservations can be settled once');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'),500,'future-week income is not debited by an old-week regeneration');
    w_eq(q_val('SELECT total_withdrawn FROM users WHERE id=1'),1700,'paid gross is counted exactly once across regenerations');
    w_eq(q_val('SELECT COUNT(*) FROM wallet_transactions WHERE ref_type=\'payout\' AND type=\'debit\' AND user_id=1'),2,'one debit exists for each distinct paid request');
    [$again,$msg,$fifth] = regenerate_weekly_payout_report($sid,1,$token3); $token4 = $fifth['generation_token'];
    w_check($again && $fifth['statement_id'] === $sid && $fifth['created'] === 0 && $fifth['total'] == 0,
        'repeated paid regeneration cannot duplicate consumed income or create another statement');
    $memberStatements = member_payout_statements(1);
    w_check(count($memberStatements) === 1 && $memberStatements[0]['history_id'] && $memberStatements[0]['payout_status'] === 'paid',
        'if no current amount remains, the member can still see their earlier paid history');
    w_check(!regenerate_weekly_payout_report($sid,1,$token3)[0] && !process_weekly_payout_report($sid,'paid',1,$token3)[0],
        'duplicate submissions from the previous contents are refused');
    w_check(regenerate_weekly_payout_report($sid,1,$token4)[0] && (int)q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$sat]) === 1,
        'a deliberately confirmed fresh retry still updates the same statement');
}

if ($scenario === 'regeneration_legacy') {
    [$sat,$old,$within] = w_dates();
    q("UPDATE plan_settings SET updated_at='2020-01-01 00:00:00' WHERE id=1");
    $red = w_member('Legacy red',false); w_bank(1); w_bank($red); w_bv($red,1000,$within);
    q('UPDATE users SET is_active=1 WHERE id=?',[$red]);
    w_earning(1,'binary',2000,$old); w_earning($red,'binary',800,$old);
    [$a,$pending] = request_payout(1,700); [$b,$paid] = request_payout(1,600); [$c,$redPending] = request_payout($red,600);
    w_check($a && $b && $c && process_payout($paid,'paid',1)[0], 'legacy/manual requests were already debited and one was paid');
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,1900,0,0,1900,3,0,?)",[now(),$sat,now()]);
    $legacy = (int)db()->lastInsertId();
    foreach ([[$pending,1,700],[$paid,1,600],[$redPending,$red,600]] as [$pid,$uid,$amount]) {
        $u=q_row('SELECT * FROM users WHERE id=?',[$uid]);
        q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
           VALUES (?,?,?,?,?,?,1,?)",[$legacy,$uid,$u['username'],$u['full_name'],$u['mobile'],$amount,$pid]);
    }
    // Older installations may have more than one legacy snapshot for a
    // Saturday. Regenerating either makes the other historical as well.
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,0,0,0,0,0,1,?)",[now(),$sat,now()]);
    $otherLegacy = (int)db()->lastInsertId();
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,reason)
       VALUES (?,1,'YSH100001','Earlier duplicate','9876543210',100,0,'No payout created')",[$otherLegacy]);
    $oldRows = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id='.(int)$legacy.' ORDER BY id');
    $otherRows = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id='.(int)$otherLegacy.' ORDER BY id');
    $payouts = w_digest('SELECT * FROM payouts ORDER BY id');
    $wallets = w_digest('SELECT id,wallet_balance,total_withdrawn FROM users ORDER BY id');
    [$generated,$ts,$existing] = generate_payout_report($sat);
    w_check($generated && $existing['outcome'] === 'legacy', 'automatic generation still leaves a legacy week alone');
    [$canPay,$msg] = process_payout($redPending,'paid',1);
    w_check(!$canPay && strpos($msg,'cutoff') !== false, 'a red legacy weekly hold cannot be marked paid');
    w_eq(q_val('SELECT status FROM payouts WHERE id=?',[$redPending]),'pending','refusal retains the original held request');
    // Another old snapshot for this week can contain the only evidence of a
    // past payment. Never regenerate around a broken or ambiguous link.
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
       VALUES (?,?,?, 'Broken test link','9876543210',600,1,NULL)",[$otherLegacy,$red,'BROKEN']);
    $badRow = (int)db()->lastInsertId();
    foreach ([[1,null,600,'missing'],[1,$pending,700,'another member'],[1,$redPending,700,'different amount'],[0,$redPending,600,'unexpected']]
        as [$done,$pid,$gross,$label]) {
        q('UPDATE payout_statement_rows SET payout_done=?,payout_id=?,gross=? WHERE id=?',[$done,$pid,$gross,$badRow]);
        $beforeBad = [w_digest('SELECT * FROM payout_statements ORDER BY id'),w_digest('SELECT * FROM payout_statement_rows ORDER BY id'),
            w_digest('SELECT * FROM payouts ORDER BY id'),w_digest('SELECT * FROM wallet_transactions ORDER BY id'),
            w_digest('SELECT * FROM weekly_payout_runs ORDER BY period_end'),w_digest('SELECT * FROM weekly_payout_reservations ORDER BY payout_id')];
        $refused = false;
        try { regenerate_weekly_payout_report($legacy,1,0); }
        catch (RuntimeException $ex) { $refused = strpos($ex->getMessage(),'inconsistent payout records') !== false; }
        w_check($refused && $beforeBad === [w_digest('SELECT * FROM payout_statements ORDER BY id'),w_digest('SELECT * FROM payout_statement_rows ORDER BY id'),
            w_digest('SELECT * FROM payouts ORDER BY id'),w_digest('SELECT * FROM wallet_transactions ORDER BY id'),
            w_digest('SELECT * FROM weekly_payout_runs ORDER BY period_end'),w_digest('SELECT * FROM weekly_payout_reservations ORDER BY payout_id')]
            && (int)q_val('SELECT COUNT(*) FROM weekly_payout_regenerations') === 0,
            'a ' . $label . ' legacy payout link blocks regeneration without changing financial records');
    }
    q('DELETE FROM payout_statement_rows WHERE id=?',[$badRow]);
    [$ok,$msg,$revision] = regenerate_weekly_payout_report($legacy,1,0); $sid=$revision['statement_id']; $token=$revision['generation_token'];
    w_check($ok && $sid === $legacy && $revision['created'] === 1 && $revision['total'] == 700,
        'legacy regeneration updates the same statement and reserves only remaining cutoff entitlement');
    w_eq(q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$sat]),2,'legacy regeneration does not add to the existing statement count');
    w_eq((int)payout_statement($otherLegacy)['superseded_by'],(int)$sid,'other legacy snapshots for that Saturday are marked historical');
    $memberHistory = member_payout_statements(1); $otherHistory = null;
    foreach ($memberHistory as $historyRow) { if ((int)$historyRow['id'] === $otherLegacy) { $otherHistory = $historyRow; break; } }
    w_check($otherHistory && (int)$otherHistory['superseded_by'] === (int)$sid,'member history also labels a second legacy snapshot historical');
    w_eq(w_digest('SELECT * FROM payout_statement_rows WHERE statement_id='.(int)$otherLegacy.' ORDER BY id'),$otherRows,'other legacy snapshot stays unchanged');
    w_eq(w_digest('SELECT r.* FROM payout_statement_rows r JOIN weekly_payout_regeneration_rows h ON h.row_id=r.id WHERE h.regeneration_id='.(int)$token.' ORDER BY r.id'),$oldRows,
        'legacy snapshot rows remain unchanged in the regeneration audit');
    w_eq(w_digest('SELECT * FROM payouts WHERE id IN ('.(int)$pending.','.(int)$paid.','.(int)$redPending.') ORDER BY id'),$payouts,'legacy paid and held payout records stay unchanged');
    w_eq(w_digest('SELECT id,wallet_balance,total_withdrawn FROM users ORDER BY id'),$wallets,'legacy regeneration never debits or refunds an already-held payout');
    w_check(!w_row($sid,$red) && w_row($sid,1)['gross'] == 700,'red legacy member is excluded and prior paid/held amounts are subtracted');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_reservations WHERE payout_id IN (?,?,?)',[$pending,$paid,$redPending]),0,'legacy holds are not converted to reservations');
    w_check(process_payout($redPending,'reject',1)[0] && !process_payout($redPending,'reject',1)[0], 'explicit rejection refunds a legacy hold once only');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=?',[$red]),800,'legacy rejection returns exactly the old held amount');
    w_check(process_payout($pending,'paid',1)[0] && process_weekly_payout_report($sid,'paid',1,$token)[0], 'qualified old hold and new outstanding reservation can be paid separately');
    $legacyRows = payout_statement_history_rows($token); $savedPending = $savedRed = $savedPaid = null;
    foreach ($legacyRows as $historyRow) {
        if ((int)$historyRow['payout_id'] === (int)$pending) { $savedPending = $historyRow; }
        if ((int)$historyRow['payout_id'] === (int)$redPending) { $savedRed = $historyRow; }
        if ((int)$historyRow['payout_id'] === (int)$paid) { $savedPaid = $historyRow; }
    }
    w_check($savedPending && $savedPending['payout_status_at_regen'] === 'pending' && $savedPending['payout_status'] === 'paid'
        && $savedRed && $savedRed['payout_status_at_regen'] === 'pending' && $savedRed['payout_status'] === 'rejected'
        && $savedPaid && $savedPaid['payout_status_at_regen'] === 'paid' && $savedPaid['payout_paid_at_regen']
        && (int)$savedPaid['payout_processed_by_regen'] === 1,
        'legacy audit retains original held and paid states even after individual settlement or rejection');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'),0,'old holds are not debited a second time');
    w_eq(q_val('SELECT total_withdrawn FROM users WHERE id=1'),2000,'all legacy and revision payments are counted once');
    // Very old statements could use any date (often Monday), not a Saturday.
    // Do not silently reinterpret the old cutoff as a different week.
    $nonSaturday = (new DateTimeImmutable($sat, new DateTimeZone(APP_TIMEZONE)))->modify('-5 days')->format('Y-m-d');
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,0,0,0,0,0,0,?)",[now(),$nonSaturday,now()]);
    $oldCutoff = (int)db()->lastInsertId();
    $before = w_digest('SELECT * FROM payouts ORDER BY id');
    [$allowed,$why] = regenerate_weekly_payout_report($oldCutoff,1);
    w_check(!$allowed && strpos($why,'completed Saturday') !== false,'a legacy non-Saturday cutoff is not silently reinterpreted');
    w_check(strpos(payout_statement_week_label(payout_statement($oldCutoff)),'not a Saturday') !== false,
        'legacy arbitrary dates are not labelled as a Saturday');
    w_eq(w_digest('SELECT * FROM payouts ORDER BY id'),$before,'refusing the ambiguous legacy cutoff changes no payments');
}

if ($scenario === 'regeneration_chain') {
    [$sat,$old] = w_dates(); w_bank(1); w_earning(1,'binary',1000,$old);
    [$ok,$ts,$first] = generate_payout_report($sat); $source = $first['statement_id'];
    $sourceRow = w_row($source,1); $oldPid = (int)$sourceRow['payout_id'];
    $oldRun = q_row('SELECT * FROM weekly_payout_runs WHERE statement_id=?',[$source]);
    // Reproduce an existing 1.8.61 cross-statement revision, which may already
    // exist when a site upgrades. No production data or old writer is involved.
    q("UPDATE payouts SET status='rejected',reject_reason='Old revision release',processed_by=1 WHERE id=?",[$oldPid]);
    q("UPDATE weekly_payout_reservations SET status='released',settled_at=? WHERE payout_id=?",[now(),$oldPid]);
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       SELECT run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at FROM payout_statements WHERE id=?",[$source]);
    $current = (int)db()->lastInsertId();
    q("INSERT INTO payouts (user_id,request_no,amount,tds_amount,admin_charge,net_amount,status,bank_name,bank_account_no,bank_ifsc,bank_holder,created_at)
       SELECT user_id,'OLD-REVISION-FIXTURE',amount,tds_amount,admin_charge,net_amount,'pending',bank_name,bank_account_no,bank_ifsc,bank_holder,created_at FROM payouts WHERE id=?",[$oldPid]);
    $priorPid = (int)db()->lastInsertId();
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,payout_id,reason)
       SELECT ?,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,?,reason
       FROM payout_statement_rows WHERE statement_id=?",[$current,$priorPid,$source]);
    q("INSERT INTO weekly_payout_reservations (payout_id,statement_id,user_id,amount,status,created_at)
       SELECT ?,?,user_id,amount,'reserved',created_at FROM weekly_payout_reservations WHERE payout_id=?",[$priorPid,$current,$oldPid]);
    q("INSERT INTO weekly_payout_qualifications (statement_id,user_id,self_bv,observed_at,observation_source,bv_log_id,green_threshold,threshold_source,qualification_rule)
       SELECT ?,user_id,self_bv,observed_at,observation_source,bv_log_id,green_threshold,threshold_source,qualification_rule
       FROM weekly_payout_qualifications WHERE statement_id=?",[$current,$source]);
    q("INSERT INTO weekly_payout_generations (statement_id,period_end,source_statement_id,source_status,source_run_json,generated_by,generated_at,cutoff_threshold,threshold_source,excluded_ineligible,excluded_unverified,released_count)
       SELECT ?,period_end,?,'unpaid',?,1,generated_at,cutoff_threshold,threshold_source,excluded_ineligible,excluded_unverified,1
       FROM weekly_payout_generations WHERE statement_id=?",[$current,$source,json_encode($oldRun),$source]);
    q("UPDATE weekly_payout_runs SET statement_id=? WHERE period_end=?",[$current,$sat]);
    $sourceBefore = [w_digest('SELECT * FROM payout_statements WHERE id='.(int)$source),
        w_digest('SELECT * FROM payout_statement_rows WHERE statement_id='.(int)$source),
        w_digest('SELECT * FROM weekly_payout_reservations WHERE payout_id='.(int)$oldPid)];
    w_check((int)payout_statement($source)['superseded_by'] === $current
        && (int)payout_statement($current)['source_statement_id'] === $source,
        'pre-upgrade cross-statement lineage remains identifiable');
    w_check(!regenerate_weekly_payout_report($source,1,0)[0], 'a prior superseded statement cannot replace the current one');
    [$ok,$message,$result] = regenerate_weekly_payout_report($current,1,0); $token = $result['generation_token'];
    w_check($ok && $result['statement_id'] === $current && $result['created'] === 1
        && (int)q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$sat]) === 2,
        'an old revision is refreshed in place without creating a third statement');
    $priorGeneration = json_decode(q_val('SELECT generation_json FROM weekly_payout_regenerations WHERE id=?',[$token]),true);
    w_check((int)payout_statement($current)['source_statement_id'] === $source
        && (int)$priorGeneration['source_statement_id'] === $source,
        'both active lineage and archived pre-upgrade generation metadata are preserved');
    w_check($sourceBefore === [w_digest('SELECT * FROM payout_statements WHERE id='.(int)$source),
        w_digest('SELECT * FROM payout_statement_rows WHERE statement_id='.(int)$source),
        w_digest('SELECT * FROM weekly_payout_reservations WHERE payout_id='.(int)$oldPid)],
        'the previous distinct statement, its rows and terminal reservation remain unchanged');
    $mine = member_payout_statements(1); $ids = array_map(function ($row) { return (int)$row['id']; },$mine);
    w_check(count($mine) === 2 && count(array_unique($ids)) === 2 && in_array($source,$ids,true) && in_array($current,$ids,true),
        'member history shows each already-existing statement once without adding a new one');
    w_check(process_weekly_payout_report($current,'paid',1,$token)[0], 'the current refreshed report can be paid');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'),0,'cross-version regeneration debits the wallet only on payment');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type='payout' AND type='debit'"),1,
        'cross-version history does not duplicate payout debits');
}

if ($scenario === 'regeneration_rollback') {
    [$sat,$old] = w_dates(); $b=w_member('Corrupt reservation'); w_bank(1); w_bank($b);
    w_earning(1,'binary',1000,$old); w_earning($b,'binary',1000,$old);
    [$ok,$ts,$first] = generate_payout_report($sat); $sid=$first['statement_id'];
    $badId = w_row($sid,$b)['payout_id'];
    q('UPDATE payouts SET user_id=1 WHERE id=?',[$badId]); // simulate an out-of-band writer
    $before = w_digest('SELECT * FROM payouts ORDER BY id');
    $resBefore = w_digest('SELECT * FROM weekly_payout_reservations ORDER BY payout_id');
    $ledgerBefore = w_digest('SELECT * FROM wallet_transactions ORDER BY id');
    $headerBefore = w_digest('SELECT * FROM payout_statements ORDER BY id');
    $rowsBefore = w_digest('SELECT * FROM payout_statement_rows ORDER BY id');
    $qualBefore = w_digest('SELECT * FROM weekly_payout_qualifications ORDER BY user_id');
    try { regenerate_weekly_payout_report($sid,1); w_check(false,'inconsistent reservation must abort'); }
    catch (RuntimeException $ex) { w_check(strpos($ex->getMessage(),'inconsistent') !== false,'inconsistent later reservation aborts regeneration'); }
    w_eq(w_digest('SELECT * FROM payouts ORDER BY id'),$before,'earlier released payout status rolls back');
    w_eq(w_digest('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'),$resBefore,'all reservation releases roll back');
    w_eq(w_digest('SELECT * FROM wallet_transactions ORDER BY id'),$ledgerBefore,'failed regeneration leaves wallet ledger unchanged');
    w_eq(w_digest('SELECT * FROM payout_statements ORDER BY id'),$headerBefore,'the old report header is unchanged after rollback');
    w_eq(w_digest('SELECT * FROM payout_statement_rows ORDER BY id'),$rowsBefore,'member rows are unchanged after rollback');
    w_eq(w_digest('SELECT * FROM weekly_payout_qualifications ORDER BY user_id'),$qualBefore,'qualification evidence is unchanged after rollback');
    w_eq(q_val('SELECT COUNT(*) FROM payout_statements'),1,'failed regeneration creates no new statement');
    w_eq(q_val('SELECT statement_id FROM weekly_payout_runs WHERE period_end=?',[$sat]),$sid,'current week pointer is unchanged on rollback');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[$sid]),0,'no partial regeneration audit is left behind');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_reservation_archive'),0,'no partially archived reservation is left behind');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_regeneration_rows'),0,'no partially archived member row is left behind');
}

if ($scenario === 'cutoff_settlement') {
    [$sat,$old] = w_dates(); w_bank(1); w_earning(1,'binary',1000,$old);
    [$ok,$ts,$first]=generate_payout_report($sat); $sid=$first['statement_id'];
    w_check($ok && $first['created'] === 1,'dated proof initially creates a reservation');
    $audit = w_digest('SELECT * FROM weekly_payout_qualifications WHERE statement_id='.(int)$sid);
    q("DELETE FROM bv_logs WHERE user_id=1 AND kind='self'"); // out-of-band evidence loss
    [$paid,$msg]=process_weekly_payout_report($sid,'paid',1);
    w_check($paid && strpos($msg,'0 eligible member') !== false,'settlement rechecks cutoff evidence and refuses to pay an unverified reservation');
    w_eq(q_val('SELECT wallet_balance FROM users WHERE id=1'),1000,'evidence loss causes no debit or refund');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout'"),0,'no payout ledger entry is created');
    w_eq(w_digest('SELECT * FROM weekly_payout_qualifications WHERE statement_id='.(int)$sid),$audit,'original qualification audit remains intact');
    [$ok,$msg,$revision]=regenerate_weekly_payout_report($sid,1);
    w_check($ok && !w_row($revision['statement_id'],1),'regeneration excludes the member when cutoff evidence is now missing');
}

if ($scenario === 'visibility') {
    [$sat,$old] = w_dates(); w_bank(1); w_earning(1,'binary',1000,$old);
    [$ok,$ts,$first] = generate_payout_report($sat); $sid = $first['statement_id'];
    [$ok,$message,$refreshed] = regenerate_weekly_payout_report($sid,1,0); $generation = $refreshed['generation_token'];
    w_check($ok && $generation > 0, 'visibility fixture contains a current and an archived reservation');
    $business = w_visibility_financial_digest();
    $review = weekly_payout_visibility_preview($sid); $reviewToken = weekly_payout_visibility_token($review);
    w_check((int)$review['rows']['current_rows'] === 1 && (int)$review['rows']['historical_rows'] === 1
        && (int)$review['payouts']['pending'] === 1 && (int)$review['payouts']['rejected'] === 1
        && (float)$review['payouts']['pending_gross'] === 1000.0
        && (int)$review['reservations']['reserved'] === 1 && (float)$review['reservations']['reserved_gross'] === 1000.0
        && (int)$review['archived_reservations']['released'] === 1
        && $review['qualifications']['current'] === 1 && $review['qualifications']['historical'] === 1
        && (int)$review['regenerations']['total'] === 1,
        'dependency review covers current and archived rows, payout statuses, reserved amounts and evidence');
    w_check(weekly_payout_visibility_preview(999999) === null && weekly_payout_visibility_version($sid) === '0:0',
        'a missing statement cannot be reviewed and an untouched statement has its initial visibility version');
    w_check(!weekly_payout_hide_statement($sid,2,$reviewToken)[0]
        && !weekly_payout_hide_statement(999999,1,$reviewToken)[0]
        && !weekly_payout_hide_statement($sid,1,'invalid')[0],
        'a non-superadmin, missing statement or invalid dependency token cannot hide a statement');
    $payoutId = w_row($sid,1)['payout_id'];
    $bankHolder = q_val('SELECT bank_holder FROM payouts WHERE id=?',[$payoutId]);
    q('UPDATE payouts SET bank_holder=? WHERE id=?',['Changed test holder',$payoutId]); // simulate an out-of-band edit with unchanged counts
    $changedReview = weekly_payout_visibility_preview($sid);
    w_check($changedReview['payouts'] === $review['payouts'] && $changedReview['reservations'] === $review['reservations']
        && $changedReview['dependency_fingerprint'] !== $review['dependency_fingerprint']
        && !weekly_payout_hide_statement($sid,1,$reviewToken)[0],
        'a changed linked record invalidates the review even when dependency counts and amounts are unchanged');
    q('UPDATE payouts SET bank_holder=? WHERE id=?',[$bankHolder,$payoutId]);
    q("UPDATE admins SET status='blocked' WHERE id=1");
    w_check(!weekly_payout_hide_statement($sid,1,$reviewToken)[0], 'a blocked superadmin cannot hide');
    q("UPDATE admins SET status='active' WHERE id=1");
    w_eq(w_visibility_financial_digest(),$business,'review and refused hides leave all financial and evidence records intact');
    w_check(process_weekly_payout_report($sid,'in_process',1,$generation)[0], 'a reviewed report can independently enter In Process');
    $inProcess = w_visibility_financial_digest();
    w_check(!weekly_payout_hide_statement($sid,1,$reviewToken)[0]
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides') === 0,
        'a status change invalidates the reviewed dependency summary');
    $review = weekly_payout_visibility_preview($sid);
    w_eq($review['run']['status'],'in_process','the refreshed review shows the current batch status');
    [$hidden,$message,$event] = weekly_payout_hide_statement($sid,1,weekly_payout_visibility_token($review));
    $eventRow = q_row('SELECT * FROM weekly_payout_statement_hides WHERE id=?',[$event]);
    $savedReview = json_decode($eventRow['dependency_json'],true);
    $hiddenVersion = $event . ':1';
    w_check($hidden && (int)$eventRow['hidden_by'] === 1 && (int)$eventRow['active_hide'] === 1
        && (int)$savedReview['payouts']['pending'] === 1 && $savedReview['run']['status'] === 'in_process'
        && weekly_payout_visibility_version($sid) === $hiddenVersion,
        'hide records the actor, reviewed dependencies and active visibility version');
    w_eq(w_visibility_financial_digest(),$inProcess,'hiding changes no statement, run, payout, reservation, wallet, ledger or evidence');
    w_check(!weekly_payout_hide_statement($sid,1,weekly_payout_visibility_token($review))[0]
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=?',[$sid]) === 1,
        'a repeated hide cannot create a second active event');
    [$again,$ts,$same] = generate_payout_report($sat);
    $due = weekly_payout_run_due(); $auto = weekly_payout_auto_run_due();
    w_check($again && $same['outcome'] === 'existing' && (int)$same['statement_id'] === (int)$sid
        && !$due && !$auto && w_visibility_financial_digest() === $inProcess,
        'automatic, manual catch-up and repeated generation do not recreate or reserve for a hidden week');
    $mine = member_payout_statements(1);
    w_check(count(array_filter($mine,function ($row) use ($sid) { return (int)$row['id'] === (int)$sid; })) === 1
        && count(payout_statement_rows($sid)) === 1 && count(payout_statement_history_rows($generation)) === 1,
        'member statement, current row and earlier regeneration history remain accessible while hidden');
    [$stalePay,$staleMessage] = process_weekly_payout_report($sid,'paid',1,$generation,'0:0');
    [$blockedRegen,$blockedMessage] = regenerate_weekly_payout_report($sid,1,$generation,$hiddenVersion);
    w_check(!$stalePay && strpos($staleMessage,'visibility changed') !== false
        && !$blockedRegen && strpos($blockedMessage,'hidden') !== false && w_visibility_financial_digest() === $inProcess,
        'pre-hide payment forms are stale and even a current form cannot regenerate while hidden');
    w_check(process_weekly_payout_report($sid,'paid',1,$generation,$hiddenVersion)[0]
        && (float)q_val('SELECT wallet_balance FROM users WHERE id=1') === 0.0
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'") === 1,
        'an explicitly reviewed hidden report can still be paid once; hiding itself did not pay it');
    $paidState = w_visibility_financial_digest();
    w_check(!weekly_payout_restore_statement($sid,2,$event)[0]
        && !weekly_payout_restore_statement($sid,1,$event+1)[0],
        'non-superadmin and stale restore attempts are rejected');
    [$restored,$message] = weekly_payout_restore_statement($sid,1,$event);
    $restoredVersion = $event . ':0';
    w_check($restored && !weekly_payout_statement_hidden($sid) && weekly_payout_visibility_version($sid) === $restoredVersion
        && w_visibility_financial_digest() === $paidState,
        'restoring records the actor and changes only visibility');
    [$staleAfterRestore,$message] = regenerate_weekly_payout_report($sid,1,$generation,'0:0');
    [$staleHiddenPay,$payMessage] = process_weekly_payout_report($sid,'paid',1,$generation,$hiddenVersion);
    w_check(!$staleAfterRestore && strpos($message,'visibility changed') !== false
        && !$staleHiddenPay && strpos($payMessage,'visibility changed') !== false,
        'forms from before hiding or before restoring cannot act after a visibility transition');
    [$regen,$message,$after] = regenerate_weekly_payout_report($sid,1,$generation,$restoredVersion);
    w_check($regen && $after['statement_id'] === $sid && $after['created'] === 0
        && (int)q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$sat]) === 1
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'") === 1
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='refund'") === 0,
        'after explicit restore, regeneration still updates the same statement without a duplicate debit or refund');
    w_check(!weekly_payout_hide_statement($sid,1,$reviewToken)[0], 'a pre-hide dependency token stays stale after restore and regeneration');
    $review2 = weekly_payout_visibility_preview($sid);
    w_check((int)$review2['payouts']['paid'] === 1 && (int)$review2['payouts']['rejected'] === 1
        && (int)$review2['archived_reservations']['paid'] === 1
        && (int)$review2['archived_reservations']['released'] === 1,
        'later dependency review retains paid and released historical reservations');
    $beforeSecondHide = w_visibility_financial_digest();
    [$hideAgain,$message,$event2] = weekly_payout_hide_statement($sid,1,weekly_payout_visibility_token($review2));
    w_check($hideAgain && $event2 !== $event && !weekly_payout_restore_statement($sid,1,$event)[0]
        && (int)weekly_payout_statement_hidden($sid)['id'] === $event2,
        'an old restore form cannot undo a later hide');
    w_check(weekly_payout_restore_statement($sid,1,$event2)[0]
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide IS NULL AND restored_by=1',[$sid]) === 2
        && w_visibility_financial_digest() === $beforeSecondHide,
        'multiple hide/restore cycles keep separate audit events without touching business records');

    $legacySat = (new DateTimeImmutable($sat))->modify('-7 days')->format('Y-m-d');
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,0,0,0,0,0,1,?)", [$old,$legacySat,$old]);
    $legacy = (int)db()->lastInsertId();
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
       VALUES (?,1,'YSH100001','Broken link','9876543210',9,1,987654321)",[$legacy]);
    $legacyReview = weekly_payout_visibility_preview($legacy);
    w_check($legacyReview['run'] === null && (int)$legacyReview['rows']['inconsistent_links'] === 1
        && (int)$legacyReview['payouts']['missing'] === 1,
        'legacy dependency review identifies a missing linked payout even without a scheduler marker');
    $legacyBusiness = w_visibility_financial_digest();
    w_check(weekly_payout_hide_statement($legacy,1,weekly_payout_visibility_token($legacyReview))[0]
        && w_visibility_financial_digest() === $legacyBusiness
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_runs WHERE period_end=?',[$legacySat]) === 0,
        'hiding a legacy statement with no run marker preserves its broken link and does not fabricate a run');
    [$legacyOk,$ts,$legacyAgain] = generate_payout_report($legacySat);
    w_check($legacyOk && $legacyAgain['outcome'] === 'legacy'
        && (int)q_val('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[$legacySat]) === 1
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=?',[$legacy]) === 0
        && q_val('SELECT status FROM weekly_payout_runs WHERE period_end=?',[$legacySat]) === 'legacy',
        'a later scheduler attempt marks the hidden legacy week covered without a new statement or reservation');
}

require __DIR__ . '/weekly_manual_scenarios.php';

echo "OK: $scenario ($checks checks)\n";
