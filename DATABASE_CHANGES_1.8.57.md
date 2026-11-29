# Database changes — v1.8.57

This document describes the original two-state release. The current release
also requires [DATABASE_CHANGES_1.8.58.md](DATABASE_CHANGES_1.8.58.md), which
adds an In process state while preserving these records.

This release adds superadmin-confirmed reward delivery tracking. Existing
installations need the earlier income/weekly and v1.8.54 dashboard prerequisites
as well as [DATABASE_CHANGES_1.8.57.sql](DATABASE_CHANGES_1.8.57.sql). No
production database was changed as part of this work.

## What is stored

- `reward_delivery_events` is an append-only application history. Each change
  records the member ID/name, reward title and threshold, member points, status,
  acting superadmin and time as they were when the change was made.
- `reward_delivery_status` holds the latest status for each member/reward pair
  and points to that pair's latest event. Both tables use InnoDB; foreign keys
  protect referenced members, rewards and the current event from deletion.
  Status and history are written in the same transaction. Repeated identical
  submissions do not add events.
- The migration creates **empty** tables. It does not infer past deliveries
  from old award commissions, credit a wallet, make a payment, change points,
  create a payout or transfer money. Verify historic deliveries independently
  before recording them.

A member sees only active rewards with positive thresholds reached by their
saved matching points. Green **Delivered** means a superadmin recorded delivery;
red **Not delivered** means no delivery confirmation is currently recorded. If
storage is unavailable, the member sees a neutral **Status unavailable**
instead of a potentially false status. Only an active superadmin can change a
status; CMS admins and members cannot. A superadmin can correct a mistaken
confirmation, including from Delivery history after points fall or a reward is
made inactive. The correction preserves the earlier event; it does **not**
reverse an actual payment or delivery.

To prevent a recorded delivery from being relabelled as a different reward,
the reward's title, points, type and amount cannot be edited after any delivery
history exists. Create a separate reward for changed terms. Status, description
and sort order can still be edited. Rewards and members with delivery history
cannot be deleted through the panel; mark a reward inactive or block a member
instead. The bulk-member wipe is also blocked when history exists. An inactive
or no-longer-reached reward no longer appears on the member dashboard, but its
history remains available to superadmins.

## Safe deployment

1. Confirm that the earlier schema and any necessary reviewed income migration
   are already in place. Verify a restorable transaction-consistent database
   backup. Check that `users` and `award_rewards` are InnoDB and have compatible
   `INT UNSIGNED` primary keys. Rehearse the full procedure on a restored
   staging copy first.
2. Select the intended database and run the additive SQL in
   [DATABASE_CHANGES_1.8.57.sql](DATABASE_CHANGES_1.8.57.sql). MySQL DDL
   autocommits, and `IF NOT EXISTS` cannot repair an incompatible or partially
   created table. Inspect the documented columns, indexes and foreign keys;
   resolve any mismatch before enabling delivery operations. The application
   disables status writes when it cannot verify its required storage.
3. Deploy the matching application files together. With test accounts, verify
   eligible members, an unconfirmed reward, confirmation and correction, the
   history and role permissions. Compare representative points, commissions,
   wallet balances and payout records before and after. Confirm that members
   with pre-existing delivered rewards are not incorrectly assumed delivered.
4. A superadmin **panel GET** can generate due weekly payout reports and reserve
   eligible funds. If financial writers are frozen, do not visit the panel
   until that behavior is approved. `install/upgrade.php` itself does not trigger
   reports, but its generic upgrader has other schema and optional content
   operations; review them before use. Never run the fresh installer or seed on
   production.

Back up the two new tables together with the rest of the database. Do not drop
or clear them to roll back application code without first preserving and
reconciling the delivery audit trail. Existing weekly-reservation and earlier
migration rollback safeguards still apply.
