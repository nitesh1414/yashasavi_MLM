<?php
/**
 * Record externally completed manual payments for the current rows of a
 * payout statement. This does not initiate a transfer. Statement snapshots
 * remain unchanged; confirmations link rows to paid requests and an actor.
 */

/** Current statement rows and the exact payout/reservation state they refer to. */
function weekly_manual_payment_rows($statementId, $lock = false)
{
    if ($lock && !db()->inTransaction()) { throw new RuntimeException('Manual payout locking requires a transaction.'); }
    return q_all("SELECT s.*, m.payout_id AS manual_payout_id, m.statement_id AS manual_statement_id,
                         p.id AS linked_payout_id,p.user_id AS payout_user_id,p.request_no AS payout_request_no,
                         p.status AS payout_status,p.amount AS payout_amount,p.tds_amount AS payout_tds,
                         p.admin_charge AS payout_admin,p.net_amount AS payout_net,p.reject_reason AS payout_reason,
                         p.bank_name AS payout_bank_name,p.bank_account_no AS payout_bank_account_no,
                         p.bank_ifsc AS payout_bank_ifsc,p.bank_holder AS payout_bank_holder,
                         p.paid_at AS payout_paid_at,p.processed_by AS payout_processed_by,
                         r.status AS reservation_status,r.amount AS reservation_amount,
                         r.user_id AS reservation_user_id,r.statement_id AS reservation_statement_id,
                         r.settled_at AS reservation_settled_at
                  FROM payout_statement_rows s
                  LEFT JOIN weekly_payout_regeneration_rows h ON h.row_id=s.id
                  LEFT JOIN weekly_payout_manual_confirmations m ON m.row_id=s.id
                  LEFT JOIN payouts p ON p.id=COALESCE(s.payout_id,m.payout_id)
                  LEFT JOIN weekly_payout_reservations r ON r.payout_id=p.id
                  WHERE s.statement_id=? AND h.row_id IS NULL ORDER BY s.user_id,s.id"
                  . ($lock ? ' FOR UPDATE' : ''), [(int)$statementId]);
}

/** A stale form must not confirm a changed report, its amounts, or statuses. */
function weekly_manual_payment_token(array $rows, $reportStatus)
{
    // Include the header as well as every statement row, beneficiary/bank
    // detail and linked state. No cleartext member information is in the token.
    $header = $rows ? q_row('SELECT * FROM payout_statements WHERE id=?', [(int)$rows[0]['statement_id']]) : null;
    return hash('sha256', weekly_payout_audit_json(['header' => $header, 'status' => $reportStatus, 'rows' => $rows]));
}

function weekly_manual_cents($amount)
{
    return (int)round((float)$amount * 100);
}

/**
 * Legacy requests were debited when created, unlike weekly reservations.
 * Require an exact, unambiguous wallet trail before treating a pending hold
 * as funded or a rejected request as refunded. A purchase refund can share a
 * numeric ref_id, so a refund must also identify this payout request.
 */
function weekly_manual_legacy_wallet_evidence(array $row)
{
    $payoutId = (int)$row['linked_payout_id'];
    $userId = (int)$row['user_id'];
    $entries = q_all("SELECT id,user_id,type,amount,ref_type,note FROM wallet_transactions
                      WHERE (ref_type='payout' AND ref_id=?) OR (ref_type='refund' AND ref_id=? AND user_id=?)
                      ORDER BY id FOR UPDATE", [$payoutId,$payoutId,$userId]);
    $debits = []; $refunds = [];
    foreach ($entries as $entry) {
        if ($entry['ref_type'] === 'payout') { $debits[] = $entry; }
        else { $refunds[] = $entry; }
    }
    $amount = weekly_manual_cents($row['gross']);
    if (count($debits) !== 1 || (int)$debits[0]['user_id'] !== $userId || $debits[0]['type'] !== 'debit'
        || weekly_manual_cents($debits[0]['amount']) !== $amount) { return null; }
    if ($row['payout_status'] !== 'rejected') {
        return $refunds ? null : ['debit_id' => (int)$debits[0]['id'], 'refund_id' => null];
    }
    $prefix = 'Payout request ' . $row['payout_request_no'] . ' rejected';
    if (count($refunds) !== 1 || $refunds[0]['type'] !== 'credit'
        || weekly_manual_cents($refunds[0]['amount']) !== $amount
        || (int)$refunds[0]['id'] <= (int)$debits[0]['id']
        || strpos((string)$refunds[0]['note'], $prefix) !== 0) { return null; }
    return ['debit_id' => (int)$debits[0]['id'], 'refund_id' => (int)$refunds[0]['id']];
}

/**
 * Confirm only after an administrator has completed and checked external
 * transfers for the displayed unpaid rows. Every row must be safe to record;
 * any inconsistency or shortfall blocks the entire operation. KYC, account
 * status and the minimum do not undo a confirmed external payment, but neither
 * another reservation nor already-allocated income can be spent. Legacy holds
 * are not debited again; a verified, refunded legacy request can be funded and
 * paid again, with its previous state and wallet evidence retained in the audit.
 * A read-only preview performs the same checks before any external transfers;
 * availability can change afterwards and is always rechecked on confirmation.
 */
function confirm_weekly_manual_payments($statementId, $adminId, $expectedGeneration, $expectedVisibility, $expectedToken, bool $previewOnly = false)
{
    return db_tx(function () use ($statementId, $adminId, $expectedGeneration, $expectedVisibility, $expectedToken, $previewOnly) {
        if (!income_rules_ready(true)) { return [false, income_maintenance_message()]; }
        weekly_payout_require_storage();
        $admin = q_row("SELECT id FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [(int)$adminId]);
        if (!$admin) { return [false, 'An active superadmin is required.']; }
        $statement = q_row('SELECT * FROM payout_statements WHERE id=? FOR UPDATE', [(int)$statementId]);
        if (!$statement) { return [false, 'Statement not found.']; }
        // Preserve the exact stored cutoff on older reports; never silently
        // reinterpret an arbitrary legacy date as a different Saturday.
        $cut = $statement['period_date'] . ' 23:59:59';
        if (!weekly_valid_timestamp($cut) || $cut > now()) {
            return [false, 'The report cutoff is invalid or not complete. No payments were recorded.'];
        }
        $run = q_row('SELECT * FROM weekly_payout_runs WHERE period_end=? FOR UPDATE', [$statement['period_date']]);
        $legacy = !$run || $run['status'] === 'legacy';
        if (($legacy && $run && $run['statement_id'] !== null)
            || (!$legacy && (!in_array($run['status'], ['unpaid','in_process','paid'], true)
                || (int)$run['statement_id'] !== (int)$statementId))) {
            return [false, 'This report is superseded or its weekly records are inconsistent. No payments were recorded.'];
        }
        $reportStatus = $legacy ? null : $run['status'];
        if ((int)$expectedGeneration < 0 || (int)$expectedGeneration !== weekly_payout_generation_token($statementId)) {
            return [false, 'The statement changed. Refresh and review it before confirming payments.'];
        }
        if (!is_string($expectedVisibility) || !hash_equals(weekly_payout_visibility_version($statementId), $expectedVisibility)
            || weekly_payout_statement_hidden($statementId)) {
            return [false, 'The statement visibility changed or is hidden. Restore and review it first.'];
        }
        if (q_val('SELECT statement_id FROM weekly_payout_generations WHERE source_statement_id=?', [(int)$statementId])) {
            return [false, 'This statement has been superseded. Review the current statement instead.'];
        }
        $rows = weekly_manual_payment_rows($statementId, true);
        if (!is_string($expectedToken) || !hash_equals(weekly_manual_payment_token($rows, $reportStatus), $expectedToken)) {
            return [false, 'The report or its payout statuses changed. Refresh and review it before confirming payments.'];
        }
        if (!$rows) { return [false, 'There are no members in this report to mark paid.']; }
        // Refuse orphan reservations as well as bad links in the displayed
        // rows; finalizing around them would strand another member's funds.
        $reservations = q_all('SELECT payout_id,user_id,amount FROM weekly_payout_reservations WHERE statement_id=? ORDER BY payout_id FOR UPDATE', [(int)$statementId]);
        $referencedReservations = [];
        $seen = []; $toPay = []; $alreadyPaid = 0;
        foreach ($rows as $row) {
            $userId = (int)$row['user_id'];
            if (!$userId || isset($seen[$userId])) {
                return [false, 'The report has duplicate or invalid member rows. No payments were recorded.'];
            }
            $seen[$userId] = true;
            $member = q_row('SELECT * FROM users WHERE id=? FOR UPDATE', [$userId]);
            if (!$member) { return [false, 'A report member is missing. No payments were recorded.']; }
            $gross = weekly_manual_cents($row['gross']);
            $tds = weekly_manual_cents($row['tds']);
            $charge = weekly_manual_cents($row['admin_charge']);
            $net = weekly_manual_cents($row['net']);
            if ($gross <= 0 || $tds < 0 || $charge < 0 || $net < 0 || $gross !== $tds + $charge + $net) {
                return [false, 'A report amount is invalid. No payments were recorded.'];
            }
            if (!in_array((int)$row['payout_done'], [0,1], true)
                || (!(int)$row['payout_done'] && $row['payout_id'] !== null)
                || ((int)$row['payout_done'] && $row['payout_id'] === null)
                || ($row['manual_payout_id'] !== null && ((int)$row['manual_statement_id'] !== (int)$statementId
                    || ($row['payout_id'] !== null && (int)$row['manual_payout_id'] !== (int)$row['payout_id'])))) {
                return [false, 'A report payout link is inconsistent. No payments were recorded.'];
            }
            $linked = $row['payout_id'] !== null || $row['manual_payout_id'] !== null;
            $held = false; $legacyEvidence = null;
            if ($linked) {
                if (!$row['linked_payout_id'] || (int)$row['payout_user_id'] !== $userId
                    || weekly_manual_cents($row['payout_amount']) !== $gross
                    || weekly_manual_cents($row['payout_tds']) !== $tds
                    || weekly_manual_cents($row['payout_admin']) !== $charge
                    || weekly_manual_cents($row['payout_net']) !== $net) {
                    return [false, 'A report payout is inconsistent. No payments were recorded.'];
                }
                foreach (['bank_name','bank_account_no','bank_ifsc','bank_holder'] as $bankField) {
                    if ((string)$row[$bankField] !== (string)$row['payout_' . $bankField]) {
                        return [false, 'A report beneficiary differs from its linked payout. No payments were recorded.'];
                    }
                }
                if ($legacy) {
                    if ($row['reservation_status'] !== null
                        || q_row('SELECT payout_id FROM weekly_payout_reservation_archive WHERE payout_id=? FOR UPDATE', [(int)$row['linked_payout_id']])) {
                        return [false, 'A legacy payout has an unexpected reservation. No payments were recorded.'];
                    }
                    if ($row['payout_status'] === 'paid' && $row['manual_payout_id'] !== null) {
                        $alreadyPaid++;
                        continue;
                    }
                    if (!in_array($row['payout_status'], ['pending','paid','rejected'], true)
                        || ($row['payout_status'] !== 'paid' && ($row['manual_payout_id'] !== null || $row['payout_paid_at'] !== null))) {
                        return [false, 'A legacy payout is in an inconsistent state. No payments were recorded.'];
                    }
                    $legacyEvidence = weekly_manual_legacy_wallet_evidence($row);
                    if (!$legacyEvidence) {
                        return [false, 'A legacy payout debit or refund cannot be verified. No payments were recorded.'];
                    }
                    if ($row['payout_status'] === 'paid') {
                        $alreadyPaid++;
                        continue;
                    }
                    $held = $row['payout_status'] === 'pending';
                } else {
                    if ((int)$row['reservation_user_id'] !== $userId
                        || (int)$row['reservation_statement_id'] !== (int)$statementId
                        || weekly_manual_cents($row['reservation_amount']) !== $gross) {
                        return [false, 'A report reservation is inconsistent. No payments were recorded.'];
                    }
                    $referencedReservations[(int)$row['linked_payout_id']] = true;
                    if ($row['payout_status'] === 'paid' && $row['reservation_status'] === 'paid') {
                        $alreadyPaid++;
                        continue;
                    }
                    $reserved = $row['payout_status'] === 'pending' && $row['reservation_status'] === 'reserved';
                    $released = $row['payout_status'] === 'rejected' && $row['reservation_status'] === 'released';
                    if ((!$reserved && !$released) || $row['manual_payout_id'] !== null
                        || $row['payout_paid_at'] !== null || ($reserved && $run['status'] === 'paid')) {
                        return [false, 'A report payout is in an inconsistent state. No payments were recorded.'];
                    }
                    if ((int)q_val("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id=?", [(int)$row['linked_payout_id']]) !== 0) {
                        return [false, 'A report reservation has an unexpected wallet debit. No payments were recorded.'];
                    }
                }
            } elseif ((int)q_val('SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND user_id=?', [(int)$statementId,$userId]) > 0) {
                return [false, 'An unlinked reservation needs review. No payments were recorded.'];
            }

            $reservedTotal = weekly_manual_cents(weekly_reserved_amount($userId, true));
            $matchingReservation = !$legacy && $linked && $row['reservation_status'] === 'reserved' ? $gross : 0;
            if ($reservedTotal < $matchingReservation) {
                return [false, 'A member reservation is inconsistent. No payments were recorded.'];
            }
            if (!$held) {
                $available = max(0, weekly_manual_cents($member['wallet_balance']) - $reservedTotal + $matchingReservation);
                if ($available < $gross) {
                    return [false, 'Member ' . $row['username'] . ' does not have enough available or matching reserved wallet funds. No payments were recorded.'];
                }
            }
            if ($matchingReservation || $held) {
                // The pending request already consumes entitlement. Later
                // reservations cannot invalidate its original cutoff.
                $cutoffBalance = payout_entitlement_difference($userId, $cut, true, (int)$row['linked_payout_id']);
                $currentBalance = payout_entitlement_difference($userId, null, true);
                if (weekly_manual_cents($cutoffBalance) < 0 || weekly_manual_cents($currentBalance) < 0) {
                    return [false, 'Member ' . $row['username'] . ' has insufficient unallocated entitlement. No payments were recorded.'];
                }
            } elseif (weekly_manual_cents(payout_entitlement_difference($userId, $cut, true)) < $gross
                || weekly_manual_cents(payout_entitlement_difference($userId, null, true)) < $gross) {
                return [false, 'Member ' . $row['username'] . ' has income already allocated elsewhere. No payments were recorded.'];
            }
            $row['_legacy_held'] = $held;
            $row['_legacy_evidence'] = $legacyEvidence;
            $toPay[] = $row;
        }
        foreach ($reservations as $reservation) {
            if (!isset($referencedReservations[(int)$reservation['payout_id']])) {
                return [false, 'An unlinked reservation needs review. No payments were recorded.'];
            }
        }
        if (!$toPay) { return [false, 'All members in this report are already marked paid.']; }
        if ($previewOnly === true) {
            return [true, 'Funding available now; it will be rechecked when payments are recorded.'];
        }

        $at = now();
        foreach ($toPay as $row) {
            $payoutId = (int)$row['linked_payout_id'];
            $priorState = $payoutId ? weekly_payout_audit_json([
                'payout_status' => $row['payout_status'], 'payout_reason' => $row['payout_reason'],
                'payout_paid_at' => $row['payout_paid_at'], 'payout_processed_by' => $row['payout_processed_by'],
                'reservation_status' => $row['reservation_status'], 'reservation_settled_at' => $row['reservation_settled_at'],
                'legacy_wallet_evidence' => $row['_legacy_evidence'],
            ]) : null;
            $oldPayoutStatus = $payoutId ? $row['payout_status'] : 'pending';
            $oldReservationStatus = $payoutId ? $row['reservation_status'] : 'reserved';
            if (!$payoutId) {
                $number = 'MAN' . date('ymd') . strtoupper(bin2hex(random_bytes(6)));
                q("INSERT INTO payouts (user_id,request_no,amount,tds_amount,admin_charge,net_amount,status,
                   bank_name,bank_account_no,bank_ifsc,bank_holder,created_at) VALUES (?,?,?,?,?,?,'pending',?,?,?,?,?)",
                  [(int)$row['user_id'],$number,$row['gross'],$row['tds'],$row['admin_charge'],$row['net'],
                   $row['bank_name'],$row['bank_account_no'],$row['bank_ifsc'],$row['bank_holder'],$at]);
                $payoutId = (int)db()->lastInsertId();
                if (!$legacy) {
                    q("INSERT INTO weekly_payout_reservations (payout_id,statement_id,user_id,amount,status,created_at)
                       VALUES (?,?,?,?,'reserved',?)", [$payoutId,(int)$statementId,(int)$row['user_id'],$row['gross'],$at]);
                }
            }
            q("INSERT INTO weekly_payout_manual_confirmations (row_id,payout_id,statement_id,generation_token,confirmed_by,confirmed_at,prior_state_json)
               VALUES (?,?,?,?,?,?,?)", [(int)$row['id'],$payoutId,(int)$statementId,(int)$expectedGeneration,(int)$adminId,$at,$priorState]);
            if ((!$legacy && q("UPDATE weekly_payout_reservations SET status='paid',settled_at=? WHERE payout_id=? AND status=?", [$at,$payoutId,$oldReservationStatus])->rowCount() !== 1)
                || (!$row['_legacy_held'] && debit_wallet((int)$row['user_id'], (float)$row['gross'], 'payout', $payoutId,
                    'Weekly payout report #' . (int)$statementId . ' marked paid manually') === null)
                || q("UPDATE payouts SET status='paid',paid_at=?,processed_by=?,reject_reason=NULL WHERE id=? AND status=?", [$at,(int)$adminId,$payoutId,$oldPayoutStatus])->rowCount() !== 1) {
                throw new RuntimeException('A manual payout could not be recorded. No payments were recorded.');
            }
            q('UPDATE users SET total_withdrawn=total_withdrawn+? WHERE id=?', [$row['gross'],(int)$row['user_id']]);
        }
        if (!$legacy && $run['status'] !== 'paid') {
            q("UPDATE weekly_payout_runs SET status='paid',paid_at=?,paid_by=? WHERE statement_id=?", [$at,(int)$adminId,(int)$statementId]);
        }
        return [true, count($toPay) . ' external manual payment(s) recorded as Paid.'
            . ($alreadyPaid ? ' ' . $alreadyPaid . ' previously paid member(s) were not paid again.' : '')
            . ' No bank transfer was sent by this application.'];
    });
}
