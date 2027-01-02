# Yashasavi Ayurveda — MLM & E-Commerce Platform

A complete multi-level marketing (MLM) and e-commerce web application for an Ayurvedic
direct-selling business — public website, distributor back-office, CMS admin panel and a
super-admin MLM management console, in one self-contained PHP + MySQL codebase with
**no framework dependencies**.

## Highlights

**Public website**
- Homepage with hero slider, featured products, categories, stats, testimonials & CMS pages
- Product catalogue with category filters, product details, enquiry/contact forms
- Distributor registration with sponsor lookup (AJAX), binary leg (LEFT/RIGHT) placement,
  full KYC/bank/nominee profile
- Legals (certificates) and Promotion (brochure/business-plan downloads) pages

**Distributor panel** (`user/`)
- Dashboard with member details, shareable referral link and local QR, income cards,
  team stats, e-wallet balance, announcements and recent activity
- Binary genealogy tree viewer (re-root into your own downline)
- Team lists (all placement downline / left leg / right leg / personally sponsored members, with search)
- Shop with cart, wallet or bank-transfer checkout, order history & invoice view
- Earnings breakdown (sponsor / matching / first-match / rank), wallet statement
- Payout requests with recorded TDS and admin deductions; current-rate estimates are labelled separately
- Profile (personal / bank / KYC) and password management
- Sponsor and upline identities are hidden in the member panel; superadmins
  retain full relationship visibility
- Member and superadmin panels suppress descriptive copy while keeping labels,
  transaction statuses, validation and important safety confirmations visible

**CMS admin** (`admin/`)
- Pages (CKEditor WYSIWYG, SEO fields, menu ordering), Products (images, MRP/DP/BV,
  benefits/ingredients/usage, stock, featured), Categories, Sliders, Testimonials
- Legal documents & downloads (PDF upload or external URL)
- Enquiry inbox (new → read → replied), site settings (identity, contact, social,
  homepage texts, SEO), staff profile

**Super admin** (`superadmin/`) — the MLM control room
- Live dashboard (registrations chart, BV, commissions, wallet liability)
- Distributor management: search, block/unblock, edit, KYC verify/reject,
  manual activation, full profile + genealogy
- Orders: approve / reject — **approval instantly runs the commission engine**
- Commission ledger with filters + CSV export
- Weekly payout reports automatically generated on superadmin visits from Monday,
  with Saturday green-ID / 3,000-Self-BV qualification, reservation-safe wallets,
  audited regeneration, reversible hiding, CSV export and externally confirmed
  **Pay All Manually** for every funded report row
- E-wallets: full transaction ledger + manual credit/debit adjustments
- MLM plan settings (joining BV, sponsor rate, pair unit and rate, direct-sponsor first-match
  percentage, points, TDS, admin charge and payout minimum)
- Points-based rank ladder and one-time rank rewards, eligible reward deliveries with
  correction history, announcements, staff accounts and business reports
- Reviewed historical income/BV reconciliation with an audit trail and CSV exports

## The MLM engine

| Income stream | Fresh-install default |
|---|---|
| Joining eligibility | 3,000 saved Self BV, or manual earning activation |
| Direct sponsor bonus | ₹300 once per personally sponsored member completing joining BV |
| Binary matching | ₹450 for each eligible 3,000 left + 3,000 right BV pair |
| Direct-sponsor first-match bonus | ₹225 once when the matched member's immediate placement parent is also their direct sponsor |
| Points and ranks | 1 point per eligible pair; one-time rewards at configured rank thresholds |
| Payouts | ₹500 minimum, 5% TDS and 5% admin charge |

Sponsor and placement relationships are independent. The sponsor receives the direct
joining bonus. The first-match bonus is paid only when the immediate placement parent
and direct sponsor are the same member; a deeper direct referral or an immediate child
sponsored by somebody else does not qualify. The decision, parent, sponsor and configured
amount are frozen at the child's **first pair**, even if matching or the parent's earning
eligibility is deferred. Later relationship, rate or placement changes and later pairs do
not automatically alter that decision. First-match totals can also include retained legacy
placement-only credits and separately reviewed reconciliation adjustments. Matching does
not require prior sponsor income. Unmatched BV and ineligible income can carry forward.
The actual thresholds and rates are configurable, and existing installations retain
their own settings. There is no automatic level income. The legacy `daily_cap` and
`monthly_cap` fields are **not enforced** by this engine.

Order approval updates BV, commissions and wallets in a transaction. To apply changed
rules to existing members, an active superadmin can:

1. Save the changes in **MLM Plan Settings** (and any changes to rank settings).
   Saving alone does not recalculate historical income or BV.
2. Select **Recalculate Income & BV** on that page. The preview shows the saved rules
   and projects every member's derived team BV, pairs, points, ranks and eligible
   sponsor, matching, direct-sponsor first-match and rank income using their saved Self BV
   and current relationships. It flags differences from approved-order BV; it does
   not replace Self BV or replay historical rates and placements.
3. Review all projections, wallet credits/debits and blockers with the accounting
   owner and verify a backup. Explicitly confirm the reviewed preview to apply it
   atomically. If the inputs change after previewing, start a fresh review. The run
   and per-member adjustments are auditable and exportable; original orders, payout
   records and financial ledgers are retained.

The preview itself applies no income/BV changes, but authenticated superadmin panel
visits can separately generate due weekly payout reports and reserve funds (see below).
Version 1.8.64 adds `income_first_match_evidence`; install the additive table before
starting new code. Existing first-match events are not rewritten or backfilled. In
particular, old pending events lacking first-pair sponsor evidence are **held**, not
paid or cancelled automatically. The plan page shows their count. The separate
historical preview lists recorded evidence versus today's relationships; older unknown
sponsors cannot be reconstructed from current data, so check external records first.
Applying that explicitly confirmed **global** preview can adjust wallets and also
recalculate sponsor income, BV, pairs, points and ranks. It replaces first-match state
with the reviewed current projection, including observed or pending decisions, while
retaining their prior values in the audit. It preserves original payout, commission and
wallet records. Never apply it merely as an upgrade step. Review the backup, migration
and rollback procedure in [DATABASE_CHANGES.sql](DATABASE_CHANGES.sql).

## Member-panel privacy

Member dashboards, profiles, teams, trees and registration confirmations do not
show sponsor or placement-parent identities. Downline and direct-referral views remain
available; when a member is both an upline and a downline after a relationship change,
their tree position is anonymous. The superadmin panel retains the full network
details. Public referral registration still accepts a supplied sponsor ID, but
public/member sponsor lookup only verifies it; identity fields from that lookup are
returned only to an active superadmin. Validation still reveals whether a supplied
identifier belongs to an active account.

Because historic relationships and former names are not fully recorded, arbitrary
commission, wallet, payout, order and KYC notes cannot be reliably redacted. The
member panel therefore shows fixed non-identifying summaries or known system reasons
and directs members to support for other details. Original notes and financial records
are unchanged and remain available to superadmins. Registration success share cards
also omit sponsor details.

Versions 1.8.65 through 1.8.67 add no database migration when upgrading from
1.8.64. Version 1.8.68 adds the `weekly_payout_manual_confirmations` audit table;
create it before deploying this version. Earlier installations also require the
applicable schema upgrades and precautions in [DATABASE_CHANGES.sql](DATABASE_CHANGES.sql).
Deploy the complete code together; do not run older financial writers alongside it.

## Requirements

- 64-bit PHP **7.4+** (8.x ready) with `pdo_mysql` and `mbstring`; `gd` is also required to safely upload rank images
- MySQL **5.7+** / MariaDB 10.3+
- Apache (or any web server) with `mod_rewrite` optional — pretty URLs work both ways

## Installation

1. Upload the repository to your web root.
2. Create an empty MySQL database (or let the installer create it).
3. Browse to **`/install/`** and fill in the database details — tables, reference
   content, MLM plan, ranks and demo media are installed automatically.
4. Delete the `install/` directory (or leave `install/install.lock` in place) when done.

These instructions are for a **new, empty database only**. For an existing installation,
never run the fresh installer or seed on production: rehearse with a restored staging
copy and follow the maintenance, backup, SQL and review steps in
[DATABASE_CHANGES.sql](DATABASE_CHANGES.sql).

## Weekly payout scheduler

No server cron is required. From Monday 00:00 in `APP_TIMEZONE` (default
`Asia/Kolkata`), the first authenticated active superadmin panel page visit after
login or refresh generates the report for the preceding Sunday–Saturday week. If nobody
visits on Monday, the next superadmin visit catches up due reports, even on a later
day. **Without a superadmin visit there is no unattended run**, so reports can be
late. Monitor report freshness and the server log, and keep the clock synchronized.
An automatic failure is reported to the superadmin and retried on a later visit.
On an already-ready installation, the first authenticated superadmin panel GET
after deployment can immediately create a report and reserve funds, including
when visiting its reconciliation pages. Plan and approve that behavior before
opening them. The separate `install/upgrade.php` page does not trigger the run.

The first run starts with the latest automatically due week; thereafter missing
weeks are generated in order (up to 52 per visit). Repeated and overlapping visits
are safe. A legacy report for the same week is left unchanged and prevents a
duplicate. The superadmin's **Run Due Reports** button is an optional manual
fallback and can generate a completed week on Sunday. The existing CLI-only
`cron/weekly_payouts.php` remains an optional fallback; it uses the same Monday
eligibility and returns nonzero on failure. A previously configured server cron
is no longer necessary and may be removed by the server operator.

**Saturday qualification:** A member appears in a weekly statement only if dated
Self BV evidence proves that, by Saturday 23:59:59 in `APP_TIMEZONE`, their tree ID
was green under the threshold then in effect **or** their Self BV was at least 3,000.
The tree's threshold is the saved joining BV, with 3,000 as its fallback. Manually
activating a red ID with less than 3,000 Self BV does **not** qualify it. Ineligible
or historically unverified members are excluded before their income is calculated.
Once a member qualifies, earlier unpaid eligible sponsor, matching, placement
first-match and rank income can carry forward through that week's cutoff.

The evidence uses dated Self BV logs or a dated saved-BV observation and recorded
plan-threshold history. It never uses current BV, manual activation, or a later plan
threshold as proof of an earlier Saturday. If the old threshold is unknown, only
proven 3,000 Self BV qualifies; if no dated BV is available, the member is excluded
and counted as unverified. The upgrade's baseline proves the saved BV only from the
time of observation, not for past weeks. Review missing history with the accounting
owner; do not invent or backdate evidence. The superadmin statement shows the
qualification evidence and exclusion counts without listing excluded members.

The minimum, wallet availability, active account, verified KYC and bank details
still apply. Eligible gross amounts are **reserved, not debited** at generation;
those funds cannot be spent or requested again. A report starts **Unpaid**. A
superadmin can mark it **In Process** or **Paid**; Paid rechecks cutoff evidence,
entitlement, current account, minimum, KYC and unchanged bank details, and debits
each still-eligible reservation exactly once. A released or blocked row stays
unpaid. Uploading new KYC documents returns verification to Pending. Deductions are
recorded at generation; marking Paid records confirmation only and **does not send
a bank transfer**. Arrange and verify transfers separately.

**Pay All Manually:** Open a current visible report and review its rows, bank details,
amounts and existing payment statuses. The funding check is read-only and shows
whether all remaining rows can currently be recorded. If it passes, arrange and
verify those payments outside the application, then check the acknowledgement and
select **Pay All Manually**. The checkbox states the number of unpaid members and
sum of their **net** amounts. The application never sends a transfer. Already-paid
rows are skipped; every other current report row is included, including rows without
requests or reservations and amounts below the normal minimum. This action does not
recheck the minimum, account status, KYC or bank completeness: the administrator
must review the external transfer details. Members excluded from the statement at
generation are not added by this action.

Every row must have a valid recorded amount and sufficient unallocated entitlement,
plus available wallet funds or its matching reservation/verified legacy hold. The
saved beneficiary details of a linked request must also match its report row. A
shortfall, conflicting reservation, changed snapshot or inconsistent record stops
**the entire batch** without a debit or status change. The initial funding check is
not a hold: availability may change before confirmation, which rechecks everything.
Coordinate competing wallet activity during external payment; if funding changes
after a transfer, resolve it before the application can record the batch. Do not
make another transfer when retrying. The confirmation records one paid request per
newly paid row, updates wallets and member statuses, and retains an actor/timestamp
and prior-state audit. Header totals remain the original generation totals, not
cumulative paid totals. A hidden or superseded statement cannot be confirmed.

Older reports can also be confirmed when their original cutoff, row amounts and
linked wallet records are unambiguous. An already-debited legacy hold is not debited
again; a previously rejected legacy request requires proof of its refund and a new,
fully funded debit. The former state and evidence are retained. Invalid historical
amounts, missing or ambiguous debits/refunds, and conflicting links must be reviewed
by accounting; the application does not invent a net amount or guess a past transfer.
The original statement date is preserved, including a non-Saturday legacy cutoff.

**Regeneration:** An active superadmin may explicitly regenerate an unpaid **or paid**
completed week. This updates the **same statement number and list entry** at the
original Saturday cutoff; it does not create another Weekly Payout Statement. Unpaid
reservations are released without a debit/refund, existing paid or held requests are
subtracted, and only remaining eligible income is reserved. Previous contents, cutoff
evidence, batch status, actors and each request's status at regeneration remain
accessible under the statement's read-only **Regeneration history**, alongside its
current payment status. Historical exports are marked as not payment instructions.
Stale forms must be refreshed before further actions. Any
separate revision statements created by older releases remain historical and are not
merged or deleted.

A member who qualified after that Saturday remains excluded from this week even when
regenerated. An In Process report must first be confirmed Paid or explicitly released.
The release form requires acknowledgment that no external transfer was made for the
released reservations; **check transfers before releasing or regenerating**. The
application cannot detect or reverse an external transfer. Very old statements with
non-Saturday cutoffs cannot be regenerated automatically; accounting must review their
original dates and payments rather than guessing a week. Regeneration also stops if
any statement for that Saturday has an inconsistent payout link; accounting must
reconcile the records first.

**Hide a statement:** In **Weekly Payout Statements**, an active superadmin can select
**Delete**, review the linked requests, reservations, qualification evidence and
history, and confirm **Hide Statement**. This removes it only from the superadmin's
main statement list; the statement, payouts, wallet entries and all audit records
remain. Pending requests and reserved funds are **not cancelled or released** and
can still be processed. Members still see their own statements and receipts. A hidden
statement can be viewed or restored from **Hidden Statements**, with hide/restore
actors, timestamps and the reviewed dependency summary retained. Changes to the
reviewed dependencies require a fresh review; old payment/regeneration forms are
also rejected after a hide or restore. Reviewing and confirming coordinate with
other income/payout writes and may take longer for large statement histories.

A completed Saturday statement or scheduler marker keeps that week closed to
automatic re-creation; hiding does not reserve more money for that week. A legacy
statement with a non-Saturday cutoff does not map to a separate Saturday report;
accounting must review its dates rather than assume that another week is closed.
To explicitly regenerate the same statement later, restore it first and review the
normal regeneration/transfer warnings. A superadmin page visit can still independently
create **other** due weekly reports and reserve their eligible funds, as described
above; hiding or restoring does not itself generate, settle, or refund a payout.

Old legacy pending requests were already debited and are not converted to
reservations or debited again. Individual processing of a legacy weekly request
still requires proven cutoff qualification; the separately acknowledged manual
report action follows the confirmed-external-payment rules above. Separate manual
withdrawal requests retain their existing individual processing behavior.

**Upgrade:** During a backed-up maintenance window, stop all old workers and
external writers, apply the additive tables in `DATABASE_CHANGES.sql` and deploy the
new code. If the weekly baseline has not already been captured, run
`php cron/weekly_payout_baseline.php --capture` against the intended database while
writers remain stopped. The authenticated `install/upgrade.php` also performs this
observation. Both paths are idempotent; neither creates a report or changes a payout,
and neither backdates Self BV. Verify the application clock, `APP_TIMEZONE` and the
saved observations before resuming workers. The 1.8.62 → 1.8.63 weekly upgrade added
`weekly_payout_statement_hides` without rewriting financial data or requiring a new
baseline if one is already captured. A direct 1.8.63 → 1.8.64 upgrade adds the
first-match evidence table, and 1.8.67 → 1.8.68 adds the empty manual-confirmation
table; neither migration changes existing financial records. A superadmin panel visit
can independently generate a due report after the upgrade. Older code does not
honor manual row links or hidden statements and must not run alongside this release.
After manual confirmations or in-place regeneration, older code cannot safely
interpret all current and historical rows; do not roll back by merely dropping audit
tables. See the SQL file for backup, compatibility, rollback and accounting precautions.

## Member dashboard milestones

The referral link opens public registration with the current member's sponsor ID;
registrants select their placement leg. Its QR code is generated locally. Set the
public `APP_URL` correctly so shared links use the intended site and HTTPS origin.
The link exposes the member ID; since the initial password is also the member ID,
sharing it before voluntarily changing the password makes the account easy to access.
The package card sums approved paid purchases through the recorded joining-BV target using
continuous Self BV logs. If the historical target is missing, or manual grants or
missing/inconsistent logs prevent a reliable calculation, it shows the amount as
unavailable rather than inventing it. Before qualification it shows paid approved
purchases so far.

Superadmins can add named funds in **Dashboard Milestones**, each with one target
and amount. Only active records in `dashboard_milestones` get cards; each card
shows the member's saved matching points against the fund's target (for example,
`50pts/150pts`). The stored fund amount is not shown on the card. The former
hard-coded Car Fund and Tour/Vacation cards no longer appear. Their legacy settings
remain stored in the database but have been removed from the MLM Plan Settings
screen and are not copied into the fund table: add active records there explicitly
if those cards are wanted.

The Rewards section shows active `award_rewards` with a positive threshold at
or below the member's saved matching points, in threshold order; inactive and
upcoming rewards are hidden. Superadmin → Reward Deliveries lets an active
superadmin mark eligible rewards **Delivered**, **In process** or **Not delivered**
and correct earlier statuses. Choose a status in the row's selector and press
**Save**. Both delivery views can be searched and sorted across all matching
pages; the filters, sortable links and status forms also work without JavaScript.
Members see green, amber or red respectively; a neutral status appears if storage
is unavailable. Changes are recorded in an audit history and **do not** make
payments or change wallets. Past deliveries
are not inferred from legacy award credits. See
[DATABASE_CHANGES_1.8.58.md](DATABASE_CHANGES_1.8.58.md) for the current migration
and [DATABASE_CHANGES_1.8.57.md](DATABASE_CHANGES_1.8.57.md) for audit, editing
and deletion safeguards. The delivery-table UI adds no new database migration.

In My Team, **All** means the full placement downline, **Left** and **Right**
mean the respective placement subtrees, and **Direct** means members sponsored
by the logged-in member, including directs placed elsewhere. Leg labels are
relative to the logged-in member. Mobile numbers are not displayed in the team
list; the page's search can still find a member by a known mobile number.
DataTables retain their global search, sorting and pagination, without per-column
filter text boxes.

The Rank card displays the member's saved current rank, with an optional image
uploaded under Superadmin → Ranks. Rank images are decoded and saved as PNG;
PHP GD and a writable, non-executable `uploads/rank-icons/` folder are required.
The Royalty card shows existing credited `level` commissions; no new royalty
income stream is created. Total Income is the credited commission ledger, including
applicable adjustments; the payout balance is eligible gross limited by the
available wallet, before deductions and other payout checks. Earlier prerequisites
for named funds and rank images are in [DATABASE_CHANGES_1.8.54.md](DATABASE_CHANGES_1.8.54.md).
Existing installations also need the v1.8.57 reward-delivery migration and the
v1.8.58 status-enum upgrade described above.

## First-match income regression tests

These destructive integration tests require PHP with PDO MySQL and a separate,
empty `yash_test_*` database. Never run them against live data:

```sh
for scenario in tree historical pending first_match observed_first_match legacy_first_match first_match_storage; do
  YASH_TEST_DB=yash_test_income YASH_TEST_ALLOW_RESET=1 php tests/income_rules_test.php "$scenario" || break
done
# Use a different disposable database for concurrency; every setup reseeds it.
YASH_TEST_DB=yash_test_first_match_race YASH_TEST_ALLOW_RESET=1 node tests/first_match_concurrency.mjs
```

The historical scenarios explicitly apply reconciliations **only to the disposable
DB**. For browser review and confirmation coverage, seed a separate disposable site
and run `tests/income_recalculation_ui_test.mjs` with the same test DB and loopback
site safety flags described below.

## Weekly payout regression tests

These tests **drop/reseed tables and create financial records**. Create separate,
empty `yash_test_*` databases and configure PHP to use the same test DB server;
never run them against a live database or reuse the test site for real users.

```sh
for scenario in lifecycle scheduling auto_visit legacy upgrade reconciliation rollback multiweek \
  eligibility kyc storage cutoff plan_history baseline regeneration regeneration_legacy \
  regeneration_chain regeneration_rollback cutoff_settlement visibility manual_all \
  manual_shortfall manual_released manual_rollback manual_legacy manual_corrupt; do
  YASH_TEST_DB=yash_test_weekly YASH_TEST_ALLOW_RESET=1 php tests/weekly_payouts_test.php "$scenario" || break
done
YASH_TEST_DB=yash_test_weekly_race YASH_TEST_ALLOW_RESET=1 node tests/weekly_payouts_concurrency.mjs
YASH_TEST_DB=yash_test_weekly_migration YASH_TEST_ALLOW_RESET=1 node tests/weekly_payouts_migration_test.mjs
```

The migration test needs `mysql2` and repeatedly executes the complete standalone SQL
and baseline command, including direct 1.8.61 and 1.8.62 upgrades. For the browser/upgrade test,
configure a separate loopback site to use a fresh disposable DB with the default
`Asia/Kolkata` timezone, then:

```sh
YASH_TEST_DB=yash_test_weekly_ui YASH_TEST_ALLOW_RESET=1 php tests/seed_disposable.php
YASH_TEST_DB=yash_test_weekly_ui YASH_TEST_ALLOW_WRITES=1 \
  YASH_TEST_BASE_URL=http://127.0.0.1:8080 node tests/weekly_payouts_ui_test.mjs
```

The browser test verifies a DB/site marker, temporarily drops the evidence, history
and visibility tables, runs the web upgrader, and exercises permissions, CSRF,
statement hiding/restoration, regeneration and actual test payments. It leaves its
fixtures in the test DB. Reseed a **separate** disposable site/database before running
`tests/weekly_manual_ui_test.mjs` with the same safety flags; it exercises the funding
check, legacy holds, external-payment acknowledgement, all-member settlement and
member-panel status propagation. Browser dependencies and optional test credentials
are described below. Do not run destructive suites in parallel against the same DB.

## Member privacy regression tests

`php tests/member_upline_privacy_test.php` is database-free. The browser test
below writes fixtures, changes their relationships, creates registrations and
payout records, and leaves them in the database. Superadmin visits can also
create due weekly reports. Use only a dedicated disposable test site/database:

```sh
YASH_TEST_DB=yash_test_privacy YASH_TEST_ALLOW_RESET=1 php tests/seed_disposable.php
YASH_TEST_DB=yash_test_privacy YASH_TEST_ALLOW_WRITES=1 \
  YASH_TEST_BASE_URL=http://127.0.0.1:8080 node tests/member_upline_privacy_ui_test.mjs
```

The site and test must use the same database; `DB_HOST`, `DB_PORT`, `DB_USER` and
`DB_PASS` can be set for the Node connection. The test verifies sponsor privacy
across member-panel responses, including changed or missing sponsors, independent
sponsor/placement chains, historical notes, superadmin visibility, registration,
authorization, tree connectors and mobile/no-JavaScript behavior. The first command
drops and reseeds every application table. Do not use a real or shared database.

## Dashboard regression tests

The following PHP tests **drop and reseed every application table** in the named
`yash_test_*` database. Create a disposable database first; never point them at a
live installation:

```sh
YASH_TEST_DB=yash_test_dashboard YASH_TEST_ALLOW_RESET=1 php tests/member_dashboard_test.php
YASH_TEST_DB=yash_test_dashboard YASH_TEST_ALLOW_RESET=1 php tests/dashboard_calculations_test.php
YASH_TEST_DB=yash_test_dashboard YASH_TEST_ALLOW_RESET=1 php tests/dashboard_milestones_test.php
YASH_TEST_DB=yash_test_dashboard YASH_TEST_ALLOW_RESET=1 php tests/dashboard_migration_test.php
YASH_TEST_DB=yash_test_dashboard YASH_TEST_ALLOW_RESET=1 php tests/reward_delivery_test.php
```

`tests/dashboard_admin_http_test.mjs` additionally exercises administrator
permissions, CSRF, fund CRUD, rewards rendering and image uploads against a
separately seeded local **test site** and database. `tests/member_dashboard_ui_test.mjs`
checks the member page in Chromium at desktop and mobile sizes, including long
names, reached/inactive rewards, typography and the empty state.
`tests/panel_theme_ui_test.mjs` checks the shared appearance and interactions
across member, admin and superadmin pages at desktop and phone widths; it also
checks print layouts if the fixture has a weekly statement.
`tests/rewards_team_ui_test.mjs` covers role/CSRF protection, all three delivery
states and corrections, retained legacy plan values, audit safeguards, server-side
search and sorting across pages, team subtrees, direct sponsorship and mobile/
no-JavaScript behavior. It creates
temporary fixtures and temporarily renames a delivery table and narrows a status
enum containing no In process values to simulate incomplete migrations. Its documented demo tree must have
a free root-right position, a member with left/right children and a left grandchild,
and free fixture positions beneath the latter two branches.
`tests/reward_delivery_upgrade_http_test.mjs` temporarily narrows both enums and
runs the generic upgrade against a dedicated seeded test site; it refuses to
narrow a schema containing In process or invalid statuses.

`tests/income_recalculation_ui_test.mjs` is more destructive: it changes the
plan and applies financial and BV corrections to the **entire test database**.
Use a newly seeded, dedicated disposable database and site, not a shared fixture.
For example (configure the test site to use the same empty database first):

```sh
YASH_TEST_DB=yash_test_recalc_ui YASH_TEST_ALLOW_RESET=1 php tests/seed_disposable.php
YASH_TEST_DB=yash_test_recalc_ui YASH_TEST_ALLOW_WRITES=1 \
  YASH_TEST_BASE_URL=http://127.0.0.1:8080 node tests/income_recalculation_ui_test.mjs
```

The first command drops and reseeds every application table in that database.
The second verifies a site/database marker before superadmin login and tests the
separate action, saved versus unsaved rules, preview, safeguards, actual updates,
audit, repeat runs and JavaScript-free operation. It leaves its financial fixtures
and runs in the disposable database; do not reuse it for tests expecting a fresh
seed. Optional `YASH_TEST_ADMIN`, `YASH_TEST_ADMIN_PASSWORD`,
`YASH_TEST_CMS_ADMIN`, `YASH_TEST_CMS_ADMIN_PASSWORD`, `YASH_TEST_MEMBER`,
`YASH_TEST_MEMBER_PASSWORD` and `DB_HOST`/`DB_PORT`/`DB_USER`/`DB_PASS` overrides
must agree with the test site.

The browser tests require `YASH_TEST_DB=yash_test_*`,
`YASH_TEST_ALLOW_WRITES=1`, and a loopback `YASH_TEST_BASE_URL`. The dashboard
admin HTTP and reward-upgrade HTTP tests also need `YASH_TEST_SITE_ROOT`. The
dashboard/reward suites use a demo site with member `YSH100002` (with points and
an order) and `YSH100004` (zero points), or the member/password overrides described
in those scripts; the recalculation test instead needs the fresh seed above.
Node.js 20+, `mysql2`,
`playwright-core` and a Chromium executable (via `YASH_TEST_CHROMIUM` or
`@sparticuz/chromium`) are required for the browser tests. Do not run these tests
in parallel against the same DB. `tests/reward_delivery_concurrency.mjs` instead
requires **two separate test server processes** pointed at the same disposable
database, with loopback `YASH_TEST_BASE_URL` and `YASH_TEST_SECOND_BASE_URL`.
A superadmin login or page visit can automatically generate due weekly payout
reports, even without a form submission. Never run these tests against a live
site or database.

## Member first login

New members can access their dashboard immediately after login; changing the
password is optional. Existing accounts with the old `must_change_password` flag
can also log in without a forced change, and no password or database migration is
performed. The Change Password page remains available in the member panel.

**Security warning:** Public, panel and bulk registration currently use the member
ID as the initial password. Member IDs may be visible or predictable, so accounts
that keep this password are vulnerable to unauthorized access. Before production
use, arrange unique, private credentials for members through a secure process.

## Default installer credentials (replace before production)

| Role | URL | Username | Password |
|---|---|---|---|
| Super Admin (MLM) | `/superadmin/login.php` | `superadmin` | `Super@123` |
| CMS Admin | `/admin/login.php` | `admin` | `Admin@123` |
| Root distributor | `/login.php` | `YSH100001` | `User@123` |

## Project structure

```
├── index.php, products.php, register.php …   # public site
├── user/            # distributor back-office
├── admin/           # CMS (content) panel
├── superadmin/      # MLM management console
├── includes/        # init, db, auth, functions, mlm engine, layouts
├── assets/          # css/js for site + dashboards
├── uploads/         # media (git-ignored, seeded by installer)
└── install/         # web installer, schema, seed data & demo media
```

## Security notes

- CSRF tokens on every form, prepared statements everywhere, bcrypt passwords,
  session-based auth with separate namespaces for the three login areas
- Login throttling, wallet operations guarded by `SELECT … FOR UPDATE` transactions
- Uploads restricted by extension/size and served from `/uploads` with an `.htaccess`
  that disables PHP execution
