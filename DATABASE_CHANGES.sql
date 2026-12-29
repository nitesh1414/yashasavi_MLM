-- ===========================================================================
-- DATABASE CHANGES & DEPLOYMENT NOTES: 1.8.68 MANUAL WEEKLY CONFIRMATIONS
-- Versions 1.8.65 through 1.8.67 added no schema changes. Version 1.8.68
-- adds weekly_payout_manual_confirmations. Existing 1.8.64+ installations
-- need this additive table before deploying 1.8.68; no payout is created by
-- the upgrade. Earlier installations must also follow the applicable steps below.
-- Includes the 1.8.51 weekly payout and 1.8.50 income-rule foundations.
-- Single developer handoff for all database changes in this release.
-- ===========================================================================
-- WARNING: this is financial software with live data. Do not run a fresh
-- installer, seed_database(), DROP/TRUNCATE, the Bulk Members wipe, or any
-- historical recalculation against production as part of testing.
--
-- 1. Rehearse this entire procedure on a restored, access-restricted staging
--    copy first. Verify a transaction-consistent backup AND its restore.
--    A 64-bit PHP runtime is required for the fixed-point BV/payout arithmetic;
--    income and payout writes fail closed on 32-bit builds. Review the
--    projected adjustments, tax/report implications and edge cases with the
--    business/accounting owner before authorizing production use.
-- 2. Schedule a maintenance window. Stop all application workers, payment/
--    payout jobs, order approvals, background jobs, integrations and external
--    writers. The baseline apply locks entire input ranges and can take a long
--    time on a large network; allow for database timeouts and capacity.
-- 3. Select the intended database explicitly, check table engines, and execute
--    the eighteen CREATE statements and the coordination-row INSERT below. They
--    are additive and idempotent; MySQL DDL autocommits. Existing tables with
--    these names must be checked against the definitions below: IF NOT EXISTS
--    will not repair an incompatible one.
--    All of these plus settings, admins, plan_settings, ranks, users, orders,
--    commissions, wallet_transactions, payouts, payout_statements,
--    payout_statement_rows, bv_logs and points_logs must use InnoDB; relevant
--    operations fail closed if required tables are missing or non-transactional.
--    The income preview also checks the installed decimal widths and signed
--    columns required for corrections, including narrower older schemas.
-- 4. Deploy all application files together, clear PHP/opcode and worker caches,
--    and keep writers paused. Do NOT run the generic installer/fresh seed.
--    The generic /install/upgrade.php can create missing tables but also offers
--    content/catalog changes; this SQL avoids those optional changes. After the
--    SQL and code deployment, while all writers remain stopped, verify that
--    config.php/config.local.php selects the intended DB and APP_TIMEZONE. If the
--    weekly baseline has not already been captured, run:
--       php cron/weekly_payout_baseline.php --capture
--    This idempotently records saved Self BV and the current green threshold
--    using the application clock. It changes no wallet or payout, and does NOT
--    establish earlier Self BV qualification. The authenticated web upgrader
--    also performs this observation; do not use the fresh installer. Ensure the
--    application clock is synchronized. If the command fails, investigate before
--    resuming writers; do not fabricate or backdate observations.
-- 5. On a pre-1.8.50 installation the setting income_rules_1850 must be ABSENT
--    until the first reconciliation is reviewed and confirmed. A site already
--    reconciled on 1.8.50 retains its ready marker; upgrading to 1.8.51 does NOT
--    require another reconciliation. Do not insert or manually set the marker
--    to ready. While it is absent, new order approvals, manual
--    Self BV grants, new payout requests and weekly payout generation are
--    paused. Existing pending payouts, wallet adjustments, pending-order
--    checkout/refunds and registrations can still run while coordinated by
--    the mutex, but may change a preview or cause a shortfall. Keep ALL such
--    writers stopped throughout the maintenance and review window. The separate
--    income_lock_1850 row is a coordination mutex, NOT the readiness marker;
--    it must exist even before the first run. Fresh installs initialize both.
--    Financial transactions enable STRICT_TRANS_TABLES for their connection
--    so an out-of-range value fails and rolls back rather than being clipped.
-- 6. For a pre-1.8.50 site requiring its initial baseline, as superadmin open
--    Plan Settings -> Recalculate Income & BV. The preview itself does not apply
--    adjustments. An authenticated superadmin panel GET can independently create
--    due weekly reports and reserve funds on an already-ready site (see below).
--    An already-ready 1.8.50 site should not repeat the baseline just for this
--    upgrade. Review EVERY member, especially the Self BV vs
--    approved-order BV differences, negative adjustments, wallet/ledger
--    differences, already-paid excesses, rank changes and all blockers.
--    Resolve blockers under accounting supervision and refresh the preview;
--    an insufficient wallet/total earned blocks the ENTIRE run (no debt is
--    silently created). Obtain the necessary approval before confirming.
-- 7. If an initial baseline or separate reconciliation is approved, confirm
--    only the reviewed, current preview. The app uses a serializable
--    transaction, rechecks its input fingerprint, and either applies all
--    changes and records the approving admin/run or rolls everything back.
--    Keep the run ID and audit export with the backup. Verify sample member
--    balances, income, points, payout eligibility and both ledgers before
--    resuming writers. A stale preview or a DB error applies nothing.
--
-- DIRECT-SPONSOR FIRST-MATCH DEPLOYMENT (1.8.64)
-- - Stop ALL old workers and writers, take and verify a backup, create the
--   additive income_first_match_evidence InnoDB table below, then deploy all
--   new code together. A direct 1.8.63 upgrade adds this table only; it does
--   not modify existing matching events, commissions, wallets or payouts.
--   CREATE IF NOT EXISTS does not repair a pre-existing incompatible table.
--   First-match processing and reconciliation fail closed without compatible
--   transactional evidence storage. Do not mix this code with old writers:
--   old code ignores eligibility evidence and can pay placement-only bonuses.
-- - New first pairs freeze the parent, direct sponsor, relationship decision
--   and amount at the first pair, including when payment is deferred. Only an
--   immediate parent who is also the direct sponsor can receive the bonus.
--   Later sponsor, placement or rate changes do not automatically rewrite it.
-- - Already-paid records are untouched by the upgrade. Old pending first-match
--   events have no original sponsorship evidence and are held until reviewed;
--   do not infer their original sponsor from today's member profile. Review the
--   plan-page count and the separate historical preview with accounting and
--   external records. The preview is based on CURRENT relationships/rates and
--   can also change sponsor income, BV, matching, points and ranks if applied.
--   It replaces first-match state, including observed and pending decisions,
--   with that projection; before/after values remain in the run audit. Only
--   explicit reviewed confirmation may append wallet/commission credits or
--   debits; payout records and original ledgers are retained. This review is
--   optional for already-ready sites, not an automatic deployment step.
-- - A rollback to older code would ignore the new decisions and held legacy
--   events. Pause all writers, examine evidence and financial consequences with
--   accounting, and prepare a reviewed recovery plan; never simply restart old
--   code against the changed database. Preserve all existing weekly safeguards.
--
-- WEEKLY PAYOUT DEPLOYMENT (1.8.63; builds on 1.8.62, 1.8.61 and 1.8.51)
-- - Stop cron and ALL old application/integration writers before deployment.
--   Older code does not honor hidden statements; pre-1.8.62 code also cannot
--   distinguish same-statement archived rows and reservations. Do not mix old
--   and new writers. Create all weekly InnoDB tables below, including the four
--   1.8.61 evidence tables, four 1.8.62 regeneration/archive tables, and the
--   1.8.63 visibility ledger, even on an already-reconciled DB. A direct 1.8.62
--   weekly feature adds the visibility table and needs no new baseline if
--   already captured. The 1.8.64 first-match table is separate. The additive
--   upgrade does not rewrite existing payouts or statements. Check definitions
--   and transactional engines on staging first.
-- - At each Saturday 23:59:59 in APP_TIMEZONE a member must have a dated Self
--   BV observation proving either at least 3,000 BV or a green ID under the
--   green threshold known for that cutoff. Manual activation is NOT proof.
--   A saved plan updated_at is the lower bound for its initial threshold; later
--   changes are recorded by the app. Without reliable threshold history, only
--   proven 3,000 BV qualifies. Without a dated BV observation the member is
--   excluded (not calculated), and the report records an unverified count.
--   The upgrade/CLI baseline only proves the saved BV from its observation time.
--   Never infer a past cutoff from current BV, a later threshold or activated_at;
--   missing history needs accounting review, not fabricated backdated entries.
--   Earlier unpaid income can carry into a later week once the member qualifies.
-- - From v1.8.53, an authenticated active superadmin panel visit from Monday
--   generates due Sunday–Saturday reports and catches up missed weeks. On an
--   already-ready site this can happen immediately on the first panel GET,
--   including a reconciliation page or login redirect, and reserves eligible
--   funds. Do not open those pages during a write freeze unless this action has
--   been approved. The separate install/upgrade.php page does not trigger it;
--   the missing income-ready marker pauses generation on pre-baseline sites.
--   No cron is required, but no visit means no automatic report; monitor freshness
--   and server logs. The optional CLI fallback follows the same Monday schedule.
--   The first automatic run starts at the latest due Saturday; earlier unpaid
--   income is included without creating artificial historical reports. Later
--   missed weeks are generated oldest first, at most 52 per invocation. Legacy
--   statements for the same week suppress a duplicate without being changed.
-- - A new weekly report starts Unpaid and creates a pending payout PLUS an
--   explicit reservation, without changing the wallet. Purchases, manual
--   debits/withdrawals and reconciliation cannot spend reserved funds. A Paid
--   batch rechecks current eligibility, minimum, cutoff entitlement, verified
--   KYC and unchanged bank details; each eligible gross is debited once, and
--   members who no longer qualify are released without a debit/refund and stay
--   unpaid. Members qualifying only after a cutoff can join a later report,
--   not the closed Saturday even if it is regenerated. Re-uploaded KYC
--   documents become Pending atomically; administrators must refresh stale KYC
--   reviews. TDS/admin amounts are fixed at generation. Blocked/released income
--   carries forward. Report totals are
--   generation snapshots, not paid totals.
--   Paid records the administrator's confirmation; it does NOT transfer funds.
--   Review current eligibility/bank details when arranging payment separately;
--   the app cannot verify an external bank transfer or reverse one.
-- - 1.8.68 Pay All Manually confirms external payments for every remaining
--   current report row, including uncreated requests and amounts below the
--   normal minimum; already-paid rows are skipped. It deliberately does not
--   recheck KYC, account status or bank completeness. Review the displayed
--   net amounts and all external transfers before checking the acknowledgement.
--   A read-only funding check precedes payment but does not hold new funds;
--   coordinate competing activity. Confirmation rechecks availability, matching
--   reservations, unallocated cutoff/current entitlement and snapshot state,
--   including beneficiary details on linked requests. One shortfall or
--   inconsistent row stops the entire batch with no change.
--   Legacy holds require exact debit evidence and are never debited again;
--   rejected/refunded legacy requests require an identifiable original refund
--   and a fresh funded debit. Original row snapshots and prior states remain.
--   Missing/ambiguous evidence or invalid historical net amounts must be
--   reviewed by accounting, not guessed. Hidden/superseded rows cannot be paid.
-- - A superadmin may regenerate an unpaid or paid current statement IN PLACE.
--   Its ID and Weekly Payout Statements list entry stay the same. Only the
--   outstanding cutoff-qualified amounts are rebuilt. Unpaid reservations are
--   released without debit/refund; paid and legacy held requests are retained
--   and subtracted across weeks. Before replacement, the old header, row links,
--   cutoff evidence, batch state/timestamps, actors and each linked request's
--   status at regeneration are retained through the four audit/archive tables.
--   Historical snapshots and exports are not payment instructions. Stale forms
--   are rejected using the statement generation token.
--   Separate revisions created by older releases remain historical; this upgrade
--   neither merges nor deletes them. An In Process report cannot be regenerated:
--   first verify external transfers and mark Paid or explicitly release holds.
--   Regeneration does not reverse or initiate any external bank transfer. Review
--   the report and ALL external transfers before releasing or regenerating it.
--   The release form requires acknowledgment that no external transfer was made
--   for those reservations, including when JavaScript is disabled. Very old
--   statements with non-Saturday cutoffs cannot be regenerated automatically;
--   accounting must review their original dates and payments, not guess a week.
--   Regeneration also stops if any statement for that Saturday has a missing,
--   mismatched or otherwise inconsistent payout link; accounting must reconcile
--   those records before attempting to rebuild the report.
-- - The statement list's Delete control first shows linked requests,
--   reservations, qualification evidence and regeneration history. Confirming
--   hides the entry only; it never deletes, settles or refunds any record.
--   Pending requests/reservations stay active and processable; members retain
--   their statement and receipts. A retained Saturday report or run marker
--   suppresses automatic recreation/reservation for that week. A non-Saturday
--   legacy cutoff is not mapped to a different Saturday; accounting must review
--   its dates instead of assuming a separate week is closed. An explicit manual
--   regeneration requires restoring first, then the normal transfer checks.
--   Hidden Statements retains access and restore; hide/restore actors, times and
--   reviewed dependencies are audited. Reviews coordinate with financial writers
--   and can take longer for large histories. Visibility changes invalidate stale
--   payment/regeneration forms. Authenticated panel GETs can independently
--   generate other due weeks, including after a hide or restore redirect.
-- - Legacy pending requests were ALREADY debited. Individual legacy processing
--   retains the cutoff-qualification guard and the one-time refund path.
--   Manual report confirmation can include a verified legacy hold without a
--   second debit or a new reservation; an identifiable prior refund must be
--   fully funded before a rejected legacy row can be paid. Separate withdrawal
--   requests retain their existing individual behavior. A superadmin can also
--   explicitly release a new unpaid report's remaining reservations; this is
--   not a refund or payment.
-- - NEVER run old financial writers alongside 1.8.68: older code ignores
--   manual-confirmation row links and may treat paid rows as unpaid. After any
--   manual confirmation, do not drop its audit table or roll back code without
--   an accounting-reviewed migration that preserves every subsequent payment.
--   NEVER roll back application code while new weekly reservations are active:
--   older code would spend reserved funds or refund money never debited. Code
--   before 1.8.63 also ignores hidden states and visibility form tokens, making
--   hidden statements visible and allowing unintended actions. Even
--   after reservations are settled/released, code older than 1.8.62 must not
--   run on a database with in-place regeneration history: it cannot distinguish
--   historical rows from current payment instructions. Stop all writers and
--   arrange an accounting-reviewed, transaction-consistent restoration or data
--   transition that includes every subsequent payment and ledger entry. Do not
--   drop the audit tables or delete historical rows as a shortcut. A rollback to
--   pre-1.8.50 code also has the signed-ledger constraints below.
--
-- CALCULATION / ACCOUNTING MODEL
-- - Saved users.self_bv is the authoritative input; it is NEVER overwritten
--   during recalculation. Approved orders are used only for the discrepancy
--   comparison, not replayed or edited. Pending/rejected orders do not count
--   toward the approved-order comparison. Every current placement subtree's
--   saved Self BV contributes to the appropriate left/right team total.
-- - Each member whose saved Self BV meets activation_bv creates one sponsor
--   event for their CURRENT sponsor, independent of placement. Each whole
--   pair of CURRENT pair_unit_bv on both sides pays the CURRENT pair rate;
--   sponsor income is not a prerequisite. Each matched member's CURRENT
--   immediate placement parent gets ONE first-match percentage bonus for that
--   child only if that parent is also the CURRENT direct sponsor. Points and
--   current rank entitlements are also recalculated.
-- - Current blocked/active status is applied to the entire projection. An
--   active member is earning-eligible if manually activated OR saved Self BV
--   meets activation_bv. matching_requires_active=0 permits matching without
--   joining; points, sponsor income and parent bonus still need eligibility.
--   Income deferred by earning eligibility is recorded as pending; a parent
--   who is not the direct sponsor has no first-match bonus. Recalculation can
--   therefore reverse historical income for a currently blocked/ineligible member: the
--   preview exposes every such adjustment before confirmation.
-- - This is NOT a time-ordered order replay. It cannot reconstruct historic
--   placements, sponsors, joining dates, past plan rates or daily/monthly
--   caps from saved Self BV. It applies current settings to the full current
--   snapshot. The pre-existing 1.8.48 engine did NOT enforce daily_cap or
--   monthly_cap; this release likewise does not enforce those legacy fields.
--   If caps are required, do not deploy/apply until the business approves a
--   separately specified cap policy and historical reconstruction method.
-- - Running activity preserves the rate/recipient of pending sponsor and
--   first-match events at qualification; a reviewed historical recalculation
--   intentionally replaces that operational state using CURRENT relationships
--   and rates. Sponsor changes and tree moves do not automatically rewrite
--   historic income. A placement move rebalances saved team BV, records the
--   BV deltas, and processes newly formed eligible pairs on the new ancestor
--   chain; previous matching is not paid twice or automatically reversed.
--   Bulk Self BV grants now propagate BV and may credit earnings immediately;
--   they are not orders and will be flagged in preview. Each bulk-created
--   member and their optional grant commit atomically. The legacy network
--   wipe is blocked whenever financial, BV or reconciliation history exists.
-- - The reconciliation changes only derived users.left_bv, right_bv,
--   matched_pairs, reward_points, rank_id, wallet_balance and total_earned.
--   It adds signed, credited commission adjustment rows (types sponsor,
--   binary, sponsor_matching, rank), with corresponding credit/debit wallet
--   transactions referencing each commission. Corrections are dated on the
--   run date, not backdated; payout calculations include signed corrections.
--   Negative commission amounts are intentional: audit all integrations,
--   exports, accounting and tax workflows that assume commissions are >= 0.
--   Other commission types remain untouched. Existing commission, wallet,
--   BV/points log, order, payout and payout-statement rows are never deleted
--   or rewritten by the reconciliation. New BV/points log deltas are appended.
--   Existing wallet-vs-ledger discrepancies are shown, not silently rebuilt.
--   Payouts already made/held remain intact and offset future eligibility.
--   Weekly payout generation reserves each post-cutoff net-negative audit
--   run against the closed week's entitlement; newer positive income is not
--   advanced to compensate. Later net-positive runs wait for their own week.
--   Each run's audit, adjustments and wallet entries share one run timestamp.
-- - The member entitlement view uses gross eligible income less gross held or
--   paid requests. It does not estimate historical taxes or represent wallet
--   purchases. Period-report deductions are explicitly illustrative at current
--   rates; payout and weekly statement rows retain amounts calculated when they
--   were created. Blocked statement rows are not charged. Statement totals
--   reflect requests created, not proof of payment; current request status may
--   later be paid or rejected. On payouts, TDS rounds first and the admin
--   charge is limited to the remaining gross amount, avoiding a negative net
--   due to paise rounding. New payout/order refunds restore the wallet without
--   counting as new total_earned; existing totals are not rewritten.
-- - The five new tables hold operational matching, sponsor and rank events,
--   plus immutable run/entry audit snapshots. Operational event rows may be
--   replaced on a later reviewed reconciliation; their before/after state is
--   recorded in income_recalc_entries. The run also stores the plan, ranks,
--   input SHA-256 fingerprint, summary, actor and timestamp. Each member entry
--   stores source BV/relationships, before/after values and adjustment IDs.
--   On the first successful historical run, the transaction inserts/sets
--   settings.income_rules_1850='ready'. No such row is inserted by this SQL.
-- - A rollback to older application code after applying signed adjustments is
--   NOT a database rollback. Coordinate an accounting-aware restoration from
--   the verified backup, including every transaction since that backup. Do
--   not delete adjustment rows or manually reset the ready flag as a shortcut.
--
-- TESTING (ONLY a disposable database whose name begins yash_test_):
--   YASH_TEST_DB=yash_test_income YASH_TEST_ALLOW_RESET=1 php tests/income_rules_test.php tree
-- Repeat for historical, pending, shortfall, migration, integrity, custom_plan,
-- rank, payouts, moves, offset, payout_timing, schema_guard and registration.
--   YASH_TEST_DB=yash_test_weekly YASH_TEST_ALLOW_RESET=1 php tests/weekly_payouts_test.php lifecycle
-- Repeat for scheduling, auto_visit, legacy, upgrade, reconciliation, rollback,
-- multiweek, eligibility, kyc, storage, cutoff, plan_history, baseline,
-- regeneration, regeneration_legacy, regeneration_chain, regeneration_rollback,
-- cutoff_settlement, visibility, manual_all, manual_shortfall, manual_released,
-- manual_rollback, manual_legacy and manual_corrupt.
-- With Node.js and PHP CLI + PDO MySQL installed:
--   YASH_TEST_DB=yash_test_weekly_race YASH_TEST_ALLOW_RESET=1 node tests/weekly_payouts_concurrency.mjs
--   YASH_TEST_DB=yash_test_weekly_migration YASH_TEST_ALLOW_RESET=1 node tests/weekly_payouts_migration_test.mjs
-- The migration test also requires mysql2 and a PHP connection configured to
-- the same DB server; it executes this complete SQL and the capture command.
-- The test scripts DROP/RESEED application tables in the selected database.
-- Use separate disposable DBs for simultaneous suites; NEVER point these tests
-- at production or a database whose data must be kept.
-- ===========================================================================

CREATE TABLE IF NOT EXISTS income_matching_state (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    processed_bv DECIMAL(14,2) NOT NULL DEFAULT 0,
    points_processed_bv DECIMAL(14,2) NOT NULL DEFAULT 0,
    pending_pairs INT UNSIGNED NOT NULL DEFAULT 0,
    pending_bv DECIMAL(14,2) NOT NULL DEFAULT 0,
    pending_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    pending_points INT UNSIGNED NOT NULL DEFAULT 0,
    first_match_seen TINYINT(1) NOT NULL DEFAULT 0,
    first_parent_id INT UNSIGNED NULL,
    first_bonus_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    first_bonus_order_id INT UNSIGNED NULL,
    first_bonus_commission_id INT UNSIGNED NULL,
    first_bonus_status ENUM('none','pending_match','pending_parent','paid') NOT NULL DEFAULT 'none',
    INDEX idx_parent_bonus (first_parent_id, first_bonus_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.8.64: prospectively record the first-pair placement/sponsorship decision.
-- No existing events are inferred or rewritten by this additive table.
CREATE TABLE IF NOT EXISTS income_first_match_evidence (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    placement_parent_id INT UNSIGNED NULL,
    sponsor_id INT UNSIGNED NULL,
    eligible TINYINT(1) NOT NULL,
    source ENUM('observed','reconciled') NOT NULL,
    recalc_run_id INT UNSIGNED NULL,
    recorded_at DATETIME NOT NULL,
    INDEX idx_evidence_parent (placement_parent_id),
    INDEX idx_evidence_sponsor (sponsor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS income_sponsor_events (
    member_id INT UNSIGNED NOT NULL PRIMARY KEY,
    sponsor_id INT UNSIGNED NULL,
    order_id INT UNSIGNED NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    joining_bv DECIMAL(14,2) NOT NULL DEFAULT 0,
    status ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
    commission_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    paid_at DATETIME NULL,
    INDEX idx_sponsor_pending (sponsor_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS income_rank_events (
    user_id INT UNSIGNED NOT NULL,
    rank_id INT UNSIGNED NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, rank_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS income_recalc_runs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id INT UNSIGNED NOT NULL,
    snapshot_hash CHAR(64) NOT NULL,
    plan_json LONGTEXT NOT NULL,
    summary_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS income_recalc_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    before_json LONGTEXT NOT NULL,
    after_json LONGTEXT NOT NULL,
    adjustment_json LONGTEXT NOT NULL,
    INDEX idx_run (run_id),
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New 1.8.51 tables. Their separate identity preserves legacy held payouts.
CREATE TABLE IF NOT EXISTS weekly_payout_runs (
    period_end DATE NOT NULL PRIMARY KEY,
    statement_id INT UNSIGNED NULL,
    status ENUM('unpaid','in_process','paid','legacy') NOT NULL DEFAULT 'unpaid',
    created_at DATETIME NOT NULL,
    in_process_at DATETIME NULL,
    in_process_by INT UNSIGNED NULL,
    paid_at DATETIME NULL,
    paid_by INT UNSIGNED NULL,
    UNIQUE KEY uq_weekly_statement (statement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_reservations (
    payout_id INT UNSIGNED NOT NULL PRIMARY KEY,
    statement_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    status ENUM('reserved','paid','released') NOT NULL DEFAULT 'reserved',
    created_at DATETIME NOT NULL,
    settled_at DATETIME NULL,
    UNIQUE KEY uq_weekly_member (statement_id, user_id),
    INDEX idx_weekly_user_status (user_id, status),
    INDEX idx_weekly_statement (statement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.8.61: prospective qualification evidence and immutable revision links.
CREATE TABLE IF NOT EXISTS weekly_payout_bv_baselines (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    self_bv DECIMAL(14,2) NOT NULL,
    observed_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_plan_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    activation_bv DECIMAL(12,2) NOT NULL,
    effective_at DATETIME NOT NULL,
    recorded_at DATETIME NOT NULL,
    admin_id INT UNSIGNED NULL,
    INDEX idx_weekly_plan_effective (effective_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_generations (
    statement_id INT UNSIGNED NOT NULL PRIMARY KEY,
    period_end DATE NOT NULL,
    source_statement_id INT UNSIGNED NULL,
    source_status VARCHAR(20) NULL,
    source_run_json LONGTEXT NULL,
    generated_by INT UNSIGNED NULL,
    generated_at DATETIME NOT NULL,
    cutoff_threshold DECIMAL(12,2) NULL,
    threshold_source VARCHAR(60) NOT NULL,
    excluded_ineligible INT UNSIGNED NOT NULL DEFAULT 0,
    excluded_unverified INT UNSIGNED NOT NULL DEFAULT 0,
    released_count INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_weekly_revision_source (source_statement_id),
    INDEX idx_weekly_generation_period (period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_qualifications (
    statement_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    self_bv DECIMAL(14,2) NOT NULL,
    observed_at DATETIME NOT NULL,
    observation_source VARCHAR(40) NOT NULL,
    bv_log_id INT UNSIGNED NULL,
    green_threshold DECIMAL(12,2) NULL,
    threshold_source VARCHAR(60) NOT NULL,
    qualification_rule VARCHAR(20) NOT NULL,
    PRIMARY KEY (statement_id, user_id),
    INDEX idx_weekly_qualification_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.8.62: same-statement regeneration audit and archived reservations.
CREATE TABLE IF NOT EXISTS weekly_payout_regenerations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    statement_id INT UNSIGNED NOT NULL,
    previous_token INT UNSIGNED NOT NULL DEFAULT 0,
    regenerated_at DATETIME NOT NULL,
    regenerated_by INT UNSIGNED NOT NULL,
    previous_status VARCHAR(20) NOT NULL,
    statement_json LONGTEXT NOT NULL,
    run_json LONGTEXT NULL,
    generation_json LONGTEXT NULL,
    released_count INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_weekly_regen_previous (statement_id, previous_token),
    INDEX idx_weekly_regen_statement (statement_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_regeneration_rows (
    row_id INT UNSIGNED NOT NULL PRIMARY KEY,
    regeneration_id INT UNSIGNED NOT NULL,
    payout_status_at_regen ENUM('pending','paid','rejected') NULL,
    payout_paid_at_regen DATETIME NULL,
    payout_processed_by_regen INT UNSIGNED NULL,
    payout_reason_at_regen VARCHAR(255) NULL,
    INDEX idx_weekly_regen_rows (regeneration_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_regeneration_qualifications (
    regeneration_id INT UNSIGNED NOT NULL,
    statement_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    self_bv DECIMAL(14,2) NOT NULL,
    observed_at DATETIME NOT NULL,
    observation_source VARCHAR(40) NOT NULL,
    bv_log_id INT UNSIGNED NULL,
    green_threshold DECIMAL(12,2) NULL,
    threshold_source VARCHAR(60) NOT NULL,
    qualification_rule VARCHAR(20) NOT NULL,
    PRIMARY KEY (regeneration_id, user_id),
    INDEX idx_weekly_regen_qualification_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_payout_reservation_archive (
    payout_id INT UNSIGNED NOT NULL PRIMARY KEY,
    regeneration_id INT UNSIGNED NOT NULL,
    statement_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    status ENUM('paid','released') NOT NULL,
    prior_reservation_status ENUM('reserved','paid','released') NOT NULL,
    prior_payout_status ENUM('pending','paid','rejected') NOT NULL,
    created_at DATETIME NOT NULL,
    settled_at DATETIME NULL,
    INDEX idx_weekly_archive_regeneration (regeneration_id),
    INDEX idx_weekly_archive_user (user_id),
    INDEX idx_weekly_archive_statement (statement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.8.63: reversible statement hiding; all financial records stay in place.
CREATE TABLE IF NOT EXISTS weekly_payout_statement_hides (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    statement_id INT UNSIGNED NOT NULL,
    active_hide TINYINT UNSIGNED NULL DEFAULT 1,
    hidden_at DATETIME NOT NULL,
    hidden_by INT UNSIGNED NOT NULL,
    dependency_json LONGTEXT NOT NULL,
    restored_at DATETIME NULL,
    restored_by INT UNSIGNED NULL,
    UNIQUE KEY uq_weekly_hide_active (statement_id, active_hide),
    INDEX idx_weekly_hide_statement (statement_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.8.68: audit externally confirmed manual report payments without changing
-- the original statement rows. Run only the CREATE below on an otherwise
-- up-to-date 1.8.64+ site after taking a backup and stopping older writers.
CREATE TABLE IF NOT EXISTS weekly_payout_manual_confirmations (
    row_id INT UNSIGNED NOT NULL PRIMARY KEY,
    payout_id INT UNSIGNED NOT NULL,
    statement_id INT UNSIGNED NOT NULL,
    generation_token INT UNSIGNED NOT NULL DEFAULT 0,
    confirmed_by INT UNSIGNED NOT NULL,
    confirmed_at DATETIME NOT NULL,
    prior_state_json LONGTEXT NULL,
    UNIQUE KEY uq_weekly_manual_payout (payout_id),
    INDEX idx_weekly_manual_statement (statement_id, generation_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permanent mutex; this does NOT enable income rules or recalculate anything.
-- The existing settings table is part of the v1.8.48 schema.
INSERT IGNORE INTO settings (skey, svalue) VALUES ('income_lock_1850', '1');
