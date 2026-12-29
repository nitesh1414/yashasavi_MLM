<?php
/** Included by weekly_payouts_test.php after its disposable database guard and
 * fixtures. Never run these scenarios against an existing installation. */

function w_manual_token($statementId)
{
    $status = q_val('SELECT status FROM weekly_payout_runs WHERE statement_id=?', [$statementId]);
    return weekly_manual_payment_token(weekly_manual_payment_rows($statementId), $status);
}

function w_manual_confirm($statementId)
{
    return confirm_weekly_manual_payments($statementId, 1, weekly_payout_generation_token($statementId),
        weekly_payout_visibility_version($statementId), w_manual_token($statementId));
}

if ($scenario === 'manual_all') {
    [$sat,$old,$within,$newWeek,$nextSat,$nextSunday] = w_dates();
    $below = w_member('Manual below minimum');
    $kyc = w_member('Manual missing KYC');
    $bank = w_member('Manual missing bank');
    $blocked = w_member('Manual blocked');
    foreach ([1,$below,$kyc,$bank,$blocked] as $id) { w_bank($id); }
    q("UPDATE users SET kyc_status='pending' WHERE id=?", [$kyc]);
    q('UPDATE users SET bank_account_no=NULL WHERE id=?', [$bank]);
    q("UPDATE users SET status='blocked' WHERE id=?", [$blocked]);
    $amounts = [1=>1000, $below=>123.45, $kyc=>650, $bank=>700, $blocked=>800];
    foreach ($amounts as $id => $amount) { w_earning($id, 'binary', $amount, $old); }
    w_earning(1, 'binary', 700, $newWeek);
    [$ok,$ts,$stats] = generate_payout_report($sat);
    $sid = (int)$stats['statement_id'];
    w_check($ok && $stats['created'] === 1 && $stats['blocked'] === 4,
        'manual-all fixture includes one reserved and four uncreated report rows');
    $originalRows = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . $sid . ' ORDER BY id');
    [$nextOk,$ts,$next] = generate_payout_report($nextSat, $nextSunday);
    w_check($nextOk && weekly_reserved_amount(1) === 1700.0,
        'a later weekly report reserves separate funds for the same member');
    $review = weekly_payout_visibility_preview($sid);
    $reviewToken = weekly_payout_visibility_token($review);
    $token = w_manual_token($sid);
    $bankHolder = q_val('SELECT bank_holder FROM payout_statement_rows WHERE statement_id=? AND user_id=1', [$sid]);
    q('UPDATE payout_statement_rows SET bank_holder=? WHERE statement_id=? AND user_id=1', ['Changed after review',$sid]);
    w_check(!confirm_weekly_manual_payments($sid,1,0,'0:0',$token)[0],
        'a form reviewed before a beneficiary detail changed is rejected');
    q('UPDATE payout_statement_rows SET bank_holder=? WHERE statement_id=? AND user_id=1', [$bankHolder,$sid]);
    $linkedPayout = (int)q_val('SELECT payout_id FROM payout_statement_rows WHERE statement_id=? AND user_id=1', [$sid]);
    $linkedHolder = q_val('SELECT bank_holder FROM payouts WHERE id=?', [$linkedPayout]);
    q('UPDATE payouts SET bank_holder=? WHERE id=?', ['Changed linked holder',$linkedPayout]);
    $changed = w_visibility_financial_digest();
    [$ready,$readiness] = confirm_weekly_manual_payments($sid,1,0,'0:0',$token,true);
    w_check(!$ready && strpos($readiness,'changed') !== false && w_visibility_financial_digest() === $changed,
        'a changed linked beneficiary invalidates the reviewed token without writing');
    [$ready,$readiness] = confirm_weekly_manual_payments($sid,1,0,'0:0',w_manual_token($sid),true);
    w_check(!$ready && strpos($readiness,'beneficiary differs') !== false && w_visibility_financial_digest() === $changed,
        'a fresh check refuses mismatched report and payout beneficiary details');
    q('UPDATE payouts SET bank_holder=? WHERE id=?', [$linkedHolder,$linkedPayout]);
    $before = w_visibility_financial_digest();
    [$ready,$readiness] = confirm_weekly_manual_payments($sid,1,0,'0:0',$token,true);
    w_check($ready && strpos($readiness,'Funding available') !== false && w_visibility_financial_digest() === $before,
        'the pre-transfer funding check validates all rows without changing financial records');
    [$ready] = confirm_weekly_manual_payments($sid,1,0,'0:0',$token,1);
    w_check($ready && w_visibility_financial_digest() === $before,
        'a truthy preview flag cannot accidentally execute a payment');
    w_check(!confirm_weekly_manual_payments($sid,2,0,'0:0',$token)[0]
        && !confirm_weekly_manual_payments($sid,1,0,'0:0',str_repeat('0',64))[0]
        && !confirm_weekly_manual_payments($sid,1,99,'0:0',$token)[0]
        && !confirm_weekly_manual_payments($sid,1,0,'1:0',$token)[0]
        && w_visibility_financial_digest() === $before,
        'wrong role, stale contents, generation and visibility cannot change financial data');
    [$paid,$message] = w_manual_confirm($sid);
    w_check($paid && strpos($message, 'No bank transfer') !== false,
        'confirmed external payments record every listed member without initiating a transfer');
    w_eq(q_val('SELECT status FROM weekly_payout_runs WHERE statement_id=?', [$sid]), 'paid', 'report is marked paid');
    w_eq(w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . $sid . ' ORDER BY id'), $originalRows,
        'manual confirmation never rewrites the original statement snapshot');
    foreach ($amounts as $id => $amount) {
        $r = w_row($sid, $id);
        $label = payout_statement_status($r)[0];
        w_check($r && (int)$r['payout_done'] === 1 && (int)$r['manual_paid'] === 1
            && $r['payout_status'] === 'paid' && $r['reservation_status'] === 'paid' && $label === 'Paid · Manual',
            'member ' . $id . ' has a paid manual statement and reservation');
        w_eq(q_val('SELECT total_withdrawn FROM users WHERE id=?', [$id]), $amount,
            'member ' . $id . ' has the gross recorded once as withdrawn');
        w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=? AND ref_type='payout' AND ref_id=? AND type='debit'", [$id,$r['payout_id']]), 1,
            'member ' . $id . ' has exactly one corresponding wallet debit');
        w_eq(payout_eligible_amount($id), 0, 'member ' . $id . ' cannot claim that paid entitlement again');
    }
    w_check(weekly_reserved_amount(1) === 700.0 && (float)q_val('SELECT wallet_balance FROM users WHERE id=1') === 700.0,
        'a different week\'s reservation and wallet funds remain intact');
    w_eq(q_val('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE statement_id=?', [$sid]), 5,
        'one audit confirmation is retained for every newly paid row');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='refund'"), 0,
        'recording manual payments never creates refunds');
    $after = w_visibility_financial_digest();
    w_check(!confirm_weekly_manual_payments($sid,1,0,'0:0',$token)[0]
        && !w_manual_confirm($sid)[0] && w_visibility_financial_digest() === $after,
        'stale and repeated manual confirmations cannot debit or record twice');
    w_check(!weekly_payout_hide_statement($sid,1,$reviewToken)[0],
        'a dependency review made before manual confirmation cannot hide changed records');
    $reviewNow = weekly_payout_visibility_preview($sid);
    w_check((int)$reviewNow['rows']['inconsistent_links'] === 0 && (int)$reviewNow['payouts']['paid'] === 5
        && (int)$reviewNow['reservations']['paid'] === 5,
        'dependency review includes manually created paid requests and reservations');
    [$regen,$message,$result] = regenerate_weekly_payout_report($sid,1,0,'0:0');
    $history = (int)($result['generation_token'] ?? 0);
    w_check($regen && $result['statement_id'] === $sid && $result['created'] === 0
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_reservation_archive WHERE regeneration_id=? AND status=\'paid\'', [$history]) === 5,
        'regeneration retains every manual payment and does not create duplicate payout requests');
    $historyRows = payout_statement_history_rows($history);
    w_check(count($historyRows) === 5 && count(array_filter($historyRows, function ($r) {
        return payout_statement_status($r)[0] === 'Paid · Manual' && $r['payout_status_at_regen'] === 'paid';
    })) === 5, 'historical rows retain manual-paid status and the recorded payout at regeneration');
    $mine = member_payout_statements($below);
    $prior = array_values(array_filter($mine, function ($r) use ($sid) { return (int)$r['id'] === $sid; }));
    w_check(count($prior) === 1 && (int)$prior[0]['history_id'] === $history
        && payout_statement_status($prior[0])[0] === 'Paid · Manual',
        'the member panel still resolves a formerly blocked manual payment after regeneration');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'"), 5,
        'regeneration performs no extra wallet debit');
}

if ($scenario === 'manual_shortfall') {
    [$sat,$old] = w_dates();
    $below = w_member('Manual shortage');
    w_bank(1); w_bank($below);
    w_earning(1,'binary',700,$old); w_earning($below,'binary',200,$old);
    [$ok,$ts,$stats] = generate_payout_report($sat); $sid = (int)$stats['statement_id'];
    w_check($ok && $stats['created'] === 1 && $stats['blocked'] === 1,
        'shortfall fixture contains a reserved row and a below-minimum row');
    w_check(debit_wallet($below,60,'purchase',null,'Spent after report') !== null,
        'the unreserved member may spend funds after generation');
    $token = w_manual_token($sid); $before = w_visibility_financial_digest();
    [$ready,$readiness] = confirm_weekly_manual_payments($sid,1,0,'0:0',$token,true);
    w_check(!$ready && strpos($readiness,'wallet funds') !== false && w_visibility_financial_digest() === $before,
        'the pre-transfer funding check detects a shortfall without mutating the report');
    [$paid,$message] = w_manual_confirm($sid);
    w_check(!$paid && strpos($message,'wallet funds') !== false && w_visibility_financial_digest() === $before,
        'one unfunded member blocks the entire batch without a partial payout or debit');
    db_tx(function () use ($below) { income_rules_ready(true); credit_wallet($below,60,'admin',null,'Test top-up'); });
    q('UPDATE plan_settings SET payout_min=1 WHERE id=1'); get_plan(true);
    [$requested,$pid] = request_payout($below,200);
    w_check($requested, 'a later separate request can consume the same previously unreserved entitlement');
    db_tx(function () use ($below) { income_rules_ready(true); credit_wallet($below,200,'admin',null,'Test top-up'); });
    $before = w_visibility_financial_digest();
    [$paid,$message] = w_manual_confirm($sid);
    w_check(!$paid && strpos($message,'allocated elsewhere') !== false && w_visibility_financial_digest() === $before,
        'extra wallet funds cannot pay the same already-allocated entitlement twice');
    w_check(process_payout($pid,'reject',1,'Cancelled test request')[0],
        'the separate legacy-style request refunds its own actual debit once');
    $review = weekly_payout_visibility_preview($sid);
    [$hidden,$message,$hideId] = weekly_payout_hide_statement($sid,1,weekly_payout_visibility_token($review));
    $before = w_visibility_financial_digest();
    w_check($hidden && !w_manual_confirm($sid)[0] && w_visibility_financial_digest() === $before,
        'a hidden statement cannot be manually paid until it is restored');
    w_check(weekly_payout_restore_statement($sid,1,$hideId)[0]
        && !confirm_weekly_manual_payments($sid,1,0,'0:0',w_manual_token($sid))[0],
        'a pre-hide form remains stale after the statement is restored');
    [$paid,$message] = w_manual_confirm($sid);
    w_check($paid && (float)q_val('SELECT wallet_balance FROM users WHERE id=?', [$below]) === 200.0
        && (float)q_val('SELECT total_withdrawn FROM users WHERE id=?', [$below]) === 200.0,
        'after accounting resolves the shortage and allocation, the entire report can be recorded');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=? AND ref_type='refund'", [$below]), 1,
        'manual settlement does not add another refund');
}

if ($scenario === 'manual_released') {
    [$sat,$old] = w_dates();
    $already = w_member('Already paid'); $below = w_member('Below minimum released test');
    foreach ([1,$already,$below] as $id) { w_bank($id); }
    w_earning(1,'binary',1000,$old); w_earning($already,'binary',700,$old); w_earning($below,'binary',123,$old);
    [$ok,$ts,$stats] = generate_payout_report($sat); $sid = (int)$stats['statement_id'];
    w_check($ok && $stats['created'] === 2 && $stats['blocked'] === 1, 'mixed-state report generated');
    q("UPDATE users SET kyc_status='pending' WHERE id=1");
    [$ok,$message] = process_weekly_payout_report($sid,'paid',1);
    $released = w_row($sid,1); $previouslyPaid = w_row($sid,$already);
    w_check($ok && $released['reservation_status'] === 'released' && $released['payout_status'] === 'rejected'
        && $previouslyPaid['payout_status'] === 'paid',
        'a normal batch can leave one released row, one paid row and one uncreated row');
    $previousReason = $released['payout_reason'];
    $paidPayout = q_row('SELECT * FROM payouts WHERE id=?', [$previouslyPaid['payout_id']]);
    [$ok,$message] = w_manual_confirm($sid);
    w_check($ok && strpos($message,'previously paid') !== false,
        'manual payment records remaining funded rows even when the report was already finalized');
    $releasedAfter = w_row($sid,1); $new = w_row($sid,$below);
    $audit = q_row('SELECT * FROM weekly_payout_manual_confirmations WHERE row_id=?', [$releasedAfter['id']]);
    $prior = json_decode((string)$audit['prior_state_json'], true);
    w_check($releasedAfter['payout_id'] === $released['payout_id'] && payout_statement_status($releasedAfter)[0] === 'Paid · Manual'
        && $releasedAfter['payout_reason'] === null && $prior['payout_status'] === 'rejected'
        && $prior['reservation_status'] === 'released' && $prior['payout_reason'] === $previousReason,
        'the never-debited released request can be paid while its prior release state remains auditable');
    w_check(payout_statement_status($new)[0] === 'Paid · Manual'
        && q_row('SELECT * FROM payouts WHERE id=?', [$previouslyPaid['payout_id']]) === $paidPayout
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE payout_id=?', [$previouslyPaid['payout_id']]) === 0,
        'an uncreated below-minimum row becomes paid without changing the previously paid request');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'"), 3,
        'the released, already-paid and initially uncreated rows each have exactly one debit');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='refund'"), 0,
        'a released weekly reservation was never refunded');
    [$ok,$message,$result] = regenerate_weekly_payout_report($sid,1);
    $history = (int)($result['generation_token'] ?? 0);
    w_check($ok && $result['created'] === 0 && count(payout_statement_history_rows($history)) === 3,
        'mixed normal and manual payments remain valid during regeneration');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'"), 3,
        'regenerating mixed payments never pays a member twice');
}

if ($scenario === 'manual_rollback') {
    [$sat,$old] = w_dates(); $below = w_member('Rollback'); w_bank(1); w_bank($below);
    w_earning(1,'binary',700,$old); w_earning($below,'binary',100,$old);
    [$ok,$ts,$stats] = generate_payout_report($sat); $sid = (int)$stats['statement_id'];
    $before = w_visibility_financial_digest(); $failed = false;
    db()->exec("CREATE TRIGGER manual_payout_test_failure BEFORE INSERT ON wallet_transactions FOR EACH ROW
        BEGIN IF NEW.user_id=" . (int)$below . " AND NEW.ref_type='payout' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected payout failure'; END IF; END");
    try {
        try { w_manual_confirm($sid); } catch (Throwable $ex) { $failed = true; }
    } finally { db()->exec('DROP TRIGGER manual_payout_test_failure'); }
    w_check($failed && w_visibility_financial_digest() === $before,
        'a failure on a later member rolls back all earlier debits, statuses, confirmations and requests');
    w_check(w_manual_confirm($sid)[0], 'the same report can be confirmed once after the failure is fixed');
    w_eq(q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'"), 2,
        'retry records exactly one debit per member');
}

if ($scenario === 'manual_legacy') {
    [$sat,$old,$within,$newWeek,$nextSat,$nextSunday] = w_dates();
    $below = w_member('Legacy uncreated below minimum');
    foreach ([1,$below] as $id) { w_bank($id); }
    // Create a genuine separate-week reservation, then restore a different
    // held amount to available funds. The legacy action must leave it intact.
    q('UPDATE plan_settings SET payout_min=1 WHERE id=1'); get_plan(true);
    w_earning($below,'binary',125,$old); w_earning($below,'binary',200,$old);
    [$heldTemporarily,$temporaryPayout] = request_payout($below,125);
    [$nextOk,$ts,$next] = generate_payout_report($nextSat,$nextSunday);
    w_check($heldTemporarily && $nextOk && weekly_reserved_amount($below) === 200.0
        && process_payout($temporaryPayout,'reject',1,'Release test hold')[0],
        'fixture has a separate reservation plus independently available legacy funds');
    q('UPDATE plan_settings SET payout_min=500 WHERE id=1'); get_plan(true);

    $rejected = w_member('Legacy refunded'); $paid = w_member('Legacy already paid');
    foreach ([$rejected,$paid] as $id) { w_bank($id); }
    w_earning(1,'binary',700,$old); w_earning($rejected,'binary',600,$old); w_earning($paid,'binary',800,$old);
    [$ok1,$heldPayout] = request_payout(1,700);
    [$ok2,$rejectedPayout] = request_payout($rejected,600);
    [$ok3,$paidPayout] = request_payout($paid,800);
    w_check($ok1 && $ok2 && $ok3 && process_payout($rejectedPayout,'reject',1,'Legacy rejection')[0]
        && process_payout($paidPayout,'paid',1)[0], 'legacy requests have held, refunded and already-paid histories');
    q("UPDATE users SET status='blocked',kyc_status='pending' WHERE id=1");
    q("INSERT INTO payout_statements (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
       VALUES (?,?,2100,105,105,1890,3,1,?)", [now(),$sat,now()]);
    $sid = (int)db()->lastInsertId();
    foreach ([$heldPayout,$rejectedPayout,$paidPayout] as $pid) {
        q("INSERT INTO payout_statement_rows
           (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,
            gross,tds,admin_charge,net,payout_done,payout_id)
           SELECT ?,u.id,u.username,u.full_name,u.mobile,p.bank_name,p.bank_account_no,p.bank_ifsc,p.bank_holder,u.kyc_status,1,
                  p.amount,p.tds_amount,p.admin_charge,p.net_amount,1,p.id FROM payouts p JOIN users u ON u.id=p.user_id WHERE p.id=?", [$sid,$pid]);
    }
    [$tds,$charge,$net] = payout_deductions(125,get_plan());
    q("INSERT INTO payout_statement_rows
       (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,
        gross,tds,admin_charge,net,payout_done,payout_id,reason)
       SELECT ?,id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,1,
              125,?,?,?,0,NULL,'Below minimum' FROM users WHERE id=?", [$sid,$tds,$charge,$net,$below]);
    $snapshot = w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . $sid . ' ORDER BY id');
    $paidRecord = q_row('SELECT * FROM payouts WHERE id=?',[$paidPayout]);
    $initialToken = w_manual_token($sid);
    q('UPDATE payout_statements SET total_gross=total_gross+1 WHERE id=?',[$sid]);
    $changed = w_visibility_financial_digest();
    w_check(!confirm_weekly_manual_payments($sid,1,0,'0:0',$initialToken)[0]
        && w_visibility_financial_digest() === $changed, 'changing a report header invalidates a reviewed manual form');
    q('UPDATE payout_statements SET total_gross=total_gross-1 WHERE id=?',[$sid]);

    $debitId = (int)q_val("SELECT id FROM wallet_transactions WHERE ref_type='payout' AND ref_id=?",[$heldPayout]);
    q('UPDATE wallet_transactions SET amount=amount-1 WHERE id=?',[$debitId]);
    $changed = w_visibility_financial_digest(); [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'cannot be verified') !== false && w_visibility_financial_digest() === $changed,
        'an incorrect legacy hold blocks every payment without a second debit');
    q('UPDATE wallet_transactions SET amount=amount+1 WHERE id=?',[$debitId]);
    $refundId = (int)q_val("SELECT id FROM wallet_transactions WHERE ref_type='refund' AND ref_id=? AND user_id=?",[$rejectedPayout,$rejected]);
    $refundNote = q_val('SELECT note FROM wallet_transactions WHERE id=?',[$refundId]);
    q("UPDATE wallet_transactions SET note='Unidentified refund' WHERE id=?",[$refundId]);
    $changed = w_visibility_financial_digest(); [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'cannot be verified') !== false && w_visibility_financial_digest() === $changed,
        'an ambiguous legacy refund blocks the complete batch');
    q('UPDATE wallet_transactions SET note=? WHERE id=?',[$refundNote,$refundId]);
    q('UPDATE payout_statement_rows SET net=0 WHERE statement_id=? AND user_id=?',[$sid,$below]);
    $changed = w_visibility_financial_digest(); [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'amount is invalid') !== false && w_visibility_financial_digest() === $changed,
        'a legacy row without a valid net amount is not guessed or partially paid');
    q('UPDATE payout_statement_rows SET net=? WHERE statement_id=? AND user_id=?',[$net,$sid,$below]);
    w_check(debit_wallet($below,25,'purchase',null,'Spent available test funds') !== null, 'fixture spends only unreserved funds');
    $changed = w_visibility_financial_digest(); [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'wallet funds') !== false && w_visibility_financial_digest() === $changed,
        'one legacy shortfall stops held, refunded and uncreated rows together');
    db_tx(function () use ($below) { income_rules_ready(true); credit_wallet($below,25,'admin',null,'Restore available funds'); });
    [$generated,$ts,$marker] = generate_payout_report($sat);
    w_check($generated && $marker['outcome'] === 'legacy', 'scheduler records the old week as legacy without replacing its report');
    $paidBefore = w_visibility_financial_digest();
    [$ok,$why] = w_manual_confirm($sid);
    w_check($ok && strpos($why,'previously paid') !== false && strpos($why,'No bank transfer') !== false,
        'all funded legacy rows are confirmed without initiating a transfer or paying an already-paid row again');
    w_eq(w_digest('SELECT * FROM payout_statement_rows WHERE statement_id=' . $sid . ' ORDER BY id'),$snapshot,
        'legacy statement snapshots are not rewritten');
    w_check(q_row('SELECT * FROM payouts WHERE id=?',[$paidPayout]) === $paidRecord
        && (int)q_val('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE payout_id=?',[$paidPayout]) === 0,
        'an already-paid request and its original audit remain unchanged');
    $heldRow = w_row($sid,1); $rejectedRow = w_row($sid,$rejected); $belowRow = w_row($sid,$below);
    foreach ([$heldRow,$rejectedRow,$belowRow] as $r) {
        w_check($r['payout_status'] === 'paid' && $r['reservation_status'] === null
            && payout_statement_status($r)[0] === 'Paid · Manual', 'legacy member sees the manual paid status without a fabricated reservation');
    }
    w_check((float)q_val('SELECT wallet_balance FROM users WHERE id=1') === 0.0
        && (float)q_val('SELECT total_withdrawn FROM users WHERE id=1') === 700.0
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id=?",[$heldPayout]) === 1,
        'a legacy hold is marked paid without a second wallet debit, even for a blocked member');
    $audit = q_row('SELECT * FROM weekly_payout_manual_confirmations WHERE payout_id=?',[$rejectedPayout]);
    $prior = json_decode((string)$audit['prior_state_json'],true);
    w_check((float)q_val('SELECT wallet_balance FROM users WHERE id=?',[$rejected]) === 0.0
        && (float)q_val('SELECT total_withdrawn FROM users WHERE id=?',[$rejected]) === 600.0
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id=?",[$rejectedPayout]) === 2
        && (int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='refund' AND ref_id=? AND user_id=?",[$rejectedPayout,$rejected]) === 1
        && $prior['payout_status'] === 'rejected' && $prior['payout_reason'] === 'Legacy rejection'
        && (int)$prior['legacy_wallet_evidence']['refund_id'] === $refundId,
        'a verified legacy refund is funded and debited once more, with the original rejection and refund retained');
    w_check((float)q_val('SELECT wallet_balance FROM users WHERE id=?',[$below]) === 200.0
        && weekly_reserved_amount($below) === 200.0
        && (float)q_val('SELECT total_withdrawn FROM users WHERE id=?',[$below]) === 125.0,
        'the below-minimum row is paid without spending a different week\'s reservation');
    $review = weekly_payout_visibility_preview($sid);
    w_check((int)$review['payouts']['paid'] === 4 && (int)$review['reservations']['total'] === 0,
        'dependency review finds manually linked legacy payouts even without reservations');
    $after = w_visibility_financial_digest();
    w_check(!w_manual_confirm($sid)[0] && !confirm_weekly_manual_payments($sid,1,0,'0:0',$initialToken)[0]
        && w_visibility_financial_digest() === $after, 'legacy retries and stale confirmations never duplicate a payment');
    [$regenerated,$why,$revision] = regenerate_weekly_payout_report($sid,1,0,'0:0');
    $history = (int)($revision['generation_token'] ?? 0);
    $historyRows = payout_statement_history_rows($history);
    w_check($regenerated && count($historyRows) === 4
        && count(array_filter($historyRows,function ($r) { return payout_statement_status($r)[0] === 'Paid · Manual'; })) === 3,
        'legacy manual confirmations survive regeneration as paid history');
    w_eq((float)q_val('SELECT wallet_balance FROM users WHERE id=?',[$below]),200,
        'regeneration does not debit manually settled legacy payments again');
}

if ($scenario === 'manual_corrupt') {
    [$sat,$old] = w_dates(); $other = w_member('Orphan reservation');
    w_bank(1); w_earning(1,'binary',700,$old);
    [$ok,$ts,$stats] = generate_payout_report($sat); $sid = (int)$stats['statement_id'];
    $row = w_row($sid,1); $pid = (int)$row['payout_id'];
    q("INSERT INTO weekly_payout_reservations (payout_id,statement_id,user_id,amount,status,created_at)
       VALUES (999999,?,?,1,'reserved',?)",[$sid,$other,now()]);
    $before = w_visibility_financial_digest(); [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'unlinked reservation') !== false && w_visibility_financial_digest() === $before,
        'an orphan reservation blocks finalization instead of stranding another member\'s funds');
    q('DELETE FROM weekly_payout_reservations WHERE payout_id=999999');
    q("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at)
       VALUES (1,'debit',700,0,'payout',?,'Unexpected test debit',?)",[$pid,now()]);
    $badDebit = (int)db()->lastInsertId(); $before = w_visibility_financial_digest();
    [$ok,$why] = w_manual_confirm($sid);
    w_check(!$ok && strpos($why,'unexpected wallet debit') !== false && w_visibility_financial_digest() === $before,
        'a reservation with evidence of an earlier debit cannot be debited a second time');
    q('DELETE FROM wallet_transactions WHERE id=?',[$badDebit]);
    w_check(w_manual_confirm($sid)[0], 'the batch can be confirmed when the inconsistency is resolved');
}
