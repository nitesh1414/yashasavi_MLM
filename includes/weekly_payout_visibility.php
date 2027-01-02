<?php
/** Reversible superadmin-only removal of a weekly statement from the list.
 * The statement and every financial dependency remain in their original tables.
 * All visibility changes share the income mutex with payout processing. */

/** Return the current hide event, or null if the statement is visible. */
function weekly_payout_statement_hidden($statementId)
{
    return q_row("SELECT id,statement_id,hidden_at,hidden_by FROM weekly_payout_statement_hides
                  WHERE statement_id=? AND active_hide=1", [(int)$statementId]);
}

/** A hide or restore invalidates forms issued before that visibility change.
 * The active flag matters: restoring does not create a new hide-event id. */
function weekly_payout_visibility_version($statementId)
{
    $event = q_row("SELECT id,active_hide FROM weekly_payout_statement_hides
                    WHERE statement_id=? ORDER BY id DESC LIMIT 1", [(int)$statementId]);
    return $event ? (int)$event['id'] . ':' . ((int)$event['active_hide'] === 1 ? '1' : '0') : '0:0';
}

/** Detect changes to linked records even when their aggregate counts happen to
 * remain the same. Only the digest is retained; bank/member data stays in its
 * original tables. Called under the same mutex as the dependency review. */
function weekly_payout_visibility_dependency_fingerprint($statementId)
{
    $id = (int)$statementId;
    $queries = [
        'rows' => ["SELECT r.*,h.regeneration_id,h.payout_status_at_regen,h.payout_paid_at_regen,
                           h.payout_processed_by_regen,h.payout_reason_at_regen
                    FROM payout_statement_rows r LEFT JOIN weekly_payout_regeneration_rows h ON h.row_id=r.id
                    WHERE r.statement_id=? ORDER BY r.id", [$id]],
        'payouts' => ["SELECT linked.payout_id AS linked_id,p.* FROM
                       (SELECT payout_id FROM payout_statement_rows WHERE statement_id=? AND payout_id IS NOT NULL
                        UNION SELECT payout_id FROM weekly_payout_manual_confirmations WHERE statement_id=?
                        UNION SELECT payout_id FROM weekly_payout_reservations WHERE statement_id=?
                        UNION SELECT payout_id FROM weekly_payout_reservation_archive WHERE statement_id=?) linked
                       LEFT JOIN payouts p ON p.id=linked.payout_id ORDER BY linked.payout_id", [$id,$id,$id,$id]],
        'reservations' => ['SELECT * FROM weekly_payout_reservations WHERE statement_id=? ORDER BY payout_id', [$id]],
        'manual_confirmations' => ['SELECT * FROM weekly_payout_manual_confirmations WHERE statement_id=? ORDER BY row_id', [$id]],
        'archive' => ['SELECT * FROM weekly_payout_reservation_archive WHERE statement_id=? ORDER BY payout_id', [$id]],
        'qualifications' => ['SELECT * FROM weekly_payout_qualifications WHERE statement_id=? ORDER BY user_id', [$id]],
        'old_qualifications' => ['SELECT * FROM weekly_payout_regeneration_qualifications WHERE statement_id=? ORDER BY regeneration_id,user_id', [$id]],
        'regenerations' => ['SELECT * FROM weekly_payout_regenerations WHERE statement_id=? ORDER BY id', [$id]],
        'lineage' => ['SELECT * FROM weekly_payout_generations WHERE statement_id=? OR source_statement_id=? ORDER BY statement_id', [$id,$id]],
    ];
    $hash = hash_init('sha256');
    $historicalQualifications = 0;
    foreach ($queries as $label => $query) {
        hash_update($hash, $label . "\n");
        $result = q($query[0], $query[1]);
        while ($row = $result->fetch()) {
            hash_update($hash, weekly_payout_audit_json($row) . "\n");
            if ($label === 'old_qualifications') { $historicalQualifications++; }
        }
    }
    // The historical qualification table has no statement_id index in older
    // installations; count during the fingerprint scan instead of scanning it twice.
    return ['digest' => hash_final($hash), 'historical_qualifications' => $historicalQualifications];
}

/** Read a reviewable dependency summary while holding the income mutex.
 * Counts include both live reservations and older regeneration history. */
function weekly_payout_visibility_snapshot($statementId)
{
    if (!db()->inTransaction()) { throw new RuntimeException('Statement review requires a transaction.'); }
    weekly_payout_require_storage();
    $id = (int)$statementId;
    $statement = q_row("SELECT id,period_date,run_ts,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at
                        FROM payout_statements WHERE id=?", [$id]);
    if (!$statement) { return null; }
    $run = q_row("SELECT period_end,statement_id,status,created_at,in_process_at,in_process_by,paid_at,paid_by
                  FROM weekly_payout_runs WHERE period_end=?", [$statement['period_date']]);
    $rows = q_row("SELECT COUNT(*) AS total,
                          COALESCE(SUM(CASE WHEN h.row_id IS NULL THEN 1 ELSE 0 END),0) AS current_rows,
                          COALESCE(SUM(CASE WHEN h.row_id IS NOT NULL THEN 1 ELSE 0 END),0) AS historical_rows,
                          COALESCE(SUM(CASE WHEN r.payout_done NOT IN (0,1)
                              OR (r.payout_done=0 AND r.payout_id IS NOT NULL)
                              OR (r.payout_done=1 AND r.payout_id IS NULL)
                              OR (m.row_id IS NOT NULL AND (m.statement_id<>r.statement_id
                                  OR (r.payout_id IS NOT NULL AND m.payout_id<>r.payout_id)))
                              OR ((r.payout_done=1 OR m.row_id IS NOT NULL)
                                  AND (p.id IS NULL OR p.user_id<>r.user_id OR p.amount<>r.gross))
                              THEN 1 ELSE 0 END),0) AS inconsistent_links
                   FROM payout_statement_rows r
                   LEFT JOIN weekly_payout_regeneration_rows h ON h.row_id=r.id
                   LEFT JOIN weekly_payout_manual_confirmations m ON m.row_id=r.id
                   LEFT JOIN payouts p ON p.id=COALESCE(r.payout_id,m.payout_id)
                   WHERE r.statement_id=?", [$id]);
    // A legacy request may be linked only through a statement row; a damaged
    // row may still have a reservation. Count each linked request once.
    $payouts = q_row("SELECT COUNT(p.id) AS total,
                             COALESCE(SUM(p.id IS NULL),0) AS missing,
                             COALESCE(SUM(p.status='pending'),0) AS pending,
                             COALESCE(SUM(p.status='paid'),0) AS paid,
                             COALESCE(SUM(p.status='rejected'),0) AS rejected,
                             COALESCE(SUM(CASE WHEN p.status='pending' THEN p.amount ELSE 0 END),0) AS pending_gross
                      FROM (SELECT payout_id FROM payout_statement_rows WHERE statement_id=? AND payout_id IS NOT NULL
                            UNION SELECT payout_id FROM weekly_payout_manual_confirmations WHERE statement_id=?
                            UNION SELECT payout_id FROM weekly_payout_reservations WHERE statement_id=?
                            UNION SELECT payout_id FROM weekly_payout_reservation_archive WHERE statement_id=?) linked
                      LEFT JOIN payouts p ON p.id=linked.payout_id", [$id,$id,$id,$id]);
    $reservations = q_row("SELECT COUNT(*) AS total,COALESCE(SUM(status='reserved'),0) AS reserved,
                                 COALESCE(SUM(status='paid'),0) AS paid,COALESCE(SUM(status='released'),0) AS released,
                                 COALESCE(SUM(CASE WHEN status='reserved' THEN amount ELSE 0 END),0) AS reserved_gross
                          FROM weekly_payout_reservations WHERE statement_id=?", [$id]);
    $archived = q_row("SELECT COUNT(*) AS total,COALESCE(SUM(status='paid'),0) AS paid,
                             COALESCE(SUM(status='released'),0) AS released
                      FROM weekly_payout_reservation_archive WHERE statement_id=?", [$id]);
    $fingerprint = weekly_payout_visibility_dependency_fingerprint($id);
    $qualifications = [
        'current' => (int)q_val('SELECT COUNT(*) FROM weekly_payout_qualifications WHERE statement_id=?', [$id]),
        'historical' => $fingerprint['historical_qualifications'],
    ];
    $regenerations = q_row("SELECT COUNT(*) AS total,COALESCE(MAX(id),0) AS latest_id
                            FROM weekly_payout_regenerations WHERE statement_id=?", [$id]);
    $lineage = [
        'source' => q_val('SELECT source_statement_id FROM weekly_payout_generations WHERE statement_id=?', [$id]),
        'successor' => q_val('SELECT statement_id FROM weekly_payout_generations WHERE source_statement_id=?', [$id]),
    ];
    // Do not include dependency_json here: each event must not recursively
    // contain the snapshots of all earlier hide/restore events.
    $latestHide = q_row("SELECT id,active_hide,hidden_at,hidden_by,restored_at,restored_by
                         FROM weekly_payout_statement_hides WHERE statement_id=? ORDER BY id DESC LIMIT 1", [$id]);
    return ['statement' => $statement, 'run' => $run, 'rows' => $rows, 'payouts' => $payouts,
        'reservations' => $reservations, 'archived_reservations' => $archived,
        'qualifications' => $qualifications, 'regenerations' => $regenerations,
        'lineage' => $lineage, 'latest_hide' => $latestHide,
        'dependency_fingerprint' => $fingerprint['digest']];
}

function weekly_payout_visibility_token(array $snapshot)
{
    return hash('sha256', weekly_payout_audit_json($snapshot));
}

/** Preview the current dependency summary without changing any payout. */
function weekly_payout_visibility_preview($statementId)
{
    return db_tx(function () use ($statementId) {
        income_rules_ready(true); // obtain the permanent mutex even during an income maintenance pause
        return weekly_payout_visibility_snapshot($statementId);
    });
}

/** Hide only after the reviewed dependency summary has been rechecked. */
function weekly_payout_hide_statement($statementId, $adminId, $expectedToken)
{
    return db_tx(function () use ($statementId, $adminId, $expectedToken) {
        income_rules_ready(true);
        weekly_payout_require_storage();
        $admin = q_row("SELECT id FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [(int)$adminId]);
        if (!$admin) { return [false, 'An active superadmin is required.', null]; }
        $statement = q_row('SELECT id FROM payout_statements WHERE id=? FOR UPDATE', [(int)$statementId]);
        if (!$statement) { return [false, 'Statement not found.', null]; }
        if (weekly_payout_statement_hidden($statementId)) { return [false, 'This statement is already hidden.', null]; }
        $snapshot = weekly_payout_visibility_snapshot($statementId);
        if (!is_string($expectedToken) || !preg_match('/^[a-f0-9]{64}$/D', $expectedToken)
            || !hash_equals(weekly_payout_visibility_token($snapshot), $expectedToken)) {
            return [false, 'The statement or its dependencies changed. Refresh and review them before hiding it.', null];
        }
        q("INSERT INTO weekly_payout_statement_hides (statement_id,active_hide,hidden_at,hidden_by,dependency_json)
           VALUES (?,1,?,?,?)", [(int)$statementId,now(),(int)$adminId,weekly_payout_audit_json($snapshot)]);
        return [true, 'Statement #' . (int)$statementId . ' was hidden from the list. All payouts, reservations and history remain unchanged.', (int)db()->lastInsertId()];
    });
}

/** Restoring changes visibility only. Event id prevents a stale restore form
 * from undoing a later, separately confirmed hide. */
function weekly_payout_restore_statement($statementId, $adminId, $expectedHideId)
{
    return db_tx(function () use ($statementId, $adminId, $expectedHideId) {
        income_rules_ready(true);
        weekly_payout_require_storage();
        $admin = q_row("SELECT id FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [(int)$adminId]);
        if (!$admin) { return [false, 'An active superadmin is required.']; }
        $statement = q_row('SELECT id FROM payout_statements WHERE id=? FOR UPDATE', [(int)$statementId]);
        if (!$statement) { return [false, 'Statement not found.']; }
        $event = q_row("SELECT id FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide=1 FOR UPDATE", [(int)$statementId]);
        if (!$event || (int)$expectedHideId <= 0 || (int)$event['id'] !== (int)$expectedHideId) {
            return [false, 'The hidden statement changed. Refresh before restoring it.'];
        }
        if (q("UPDATE weekly_payout_statement_hides SET active_hide=NULL,restored_at=?,restored_by=?
               WHERE id=? AND active_hide=1", [now(),(int)$adminId,(int)$event['id']])->rowCount() !== 1) {
            throw new RuntimeException('The statement could not be restored; no changes were saved.');
        }
        return [true, 'Statement #' . (int)$statementId . ' is visible again. No payout or reservation was changed.'];
    });
}
