# Database changes — v1.8.58

This release adds an **In process** reward-delivery state. Existing delivery
statuses and audit events must be preserved. The Car Fund and Tour fields have
been removed from MLM Plan Settings, but their saved database values are not
removed, copied or changed by this release.

## Status behavior

An active superadmin can mark an eligible reward **Not delivered**, **In process**
or **Delivered**. Members see those states in red, amber and green respectively;
a neutral **Status unavailable** is shown if delivery storage is incomplete.
Only active rewards whose positive threshold is reached appear to members.

Starting processing or marking a reward delivered requires current eligibility,
rechecked under database locks. A previous Delivered status may be corrected to
In process or Not delivered, and In process may be corrected to Not delivered,
even after points fall or the reward becomes inactive. The latest event remains
correctable from Delivery history; earlier events remain intact. Repeated
submissions of the same state do not add events. Status changes are records only:
they do not change points, commissions, wallets, payouts or payments, and a
correction does not undo an actual delivery or payment. See
[DATABASE_CHANGES_1.8.57.md](DATABASE_CHANGES_1.8.57.md) for the existing audit,
identity and deletion safeguards.

## Safe deployment

1. Confirm all earlier schema and reviewed income/weekly prerequisites are in
   place. If delivery tables do not exist yet, apply
   [DATABASE_CHANGES_1.8.57.sql](DATABASE_CHANGES_1.8.57.sql) first, following
   its [guide](DATABASE_CHANGES_1.8.57.md). Take and verify a restorable,
   transaction-consistent backup and rehearse on a restored staging copy.
2. Arrange a maintenance window and stop delivery writes while migrating and
   deploying. Check both delivery tables, their InnoDB engines, keys and foreign
   keys. Each `status` column must be the exact 1.8.57 enum
   `('not_delivered','delivered')` or the exact 1.8.58 enum with
   `'in_process'` appended, `NOT NULL` and without a default. Check for invalid
   empty enum values as well. Do not replace or narrow a customized column.
3. Select the intended database and run
   [DATABASE_CHANGES_1.8.58.sql](DATABASE_CHANGES_1.8.58.sql). It checks both
   columns and their data before applying either change and stops with an
   `ERROR_1858_check_reward_delivery_schema_and_statuses` error if they do not
   match the expected schema or contain invalid values. Investigate and resolve
   the discrepancy with a database administrator; do not force the migration.
   It uses prepared statements and requires permission to read
   `information_schema` and alter the two tables. Rerunning it is safe.
4. MySQL DDL autocommits. If interrupted after one column changes, keep writes
   paused, inspect both columns and data, fix the cause and rerun the migration.
   The new application disables delivery changes and shows status unavailable
   until both columns and the required storage safeguards are present.
5. Deploy the matching application files, then verify the three actions, member
   labels, history, correction and role restrictions with authorized test
   accounts. Compare representative delivery events, points, commissions,
   wallet balances and payout records before and after. Resume operations only
   after the checks pass.

The superadmin-only `install/upgrade.php` can also widen the two known enums and
resume a partial upgrade, but it is a **generic** upgrader with other schema and
reference-content operations. Review those operations and optional checkboxes
before choosing that route; the SQL above is the focused migration. A
superadmin panel GET can generate due weekly payout reports and reserve funds;
`install/upgrade.php` itself does not trigger that generation. Never run the
fresh installer or seed against production.

Back up both delivery tables with the rest of the database. Do not narrow either
enum or delete audit rows to roll back: that could destroy In process records.
Older application versions do not understand the new status; keep the site in
maintenance and plan a data-preserving, audited rollback with a database
administrator before restoring old application code. No production migration
or deployment was performed as part of this change.
