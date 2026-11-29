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
- Earnings breakdown (sponsor / matching / placement first-match / rank), wallet statement
- Payout requests with recorded TDS and admin deductions; current-rate estimates are labelled separately
- Profile (personal / bank / KYC) and password management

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
  report-level Unpaid / In Process / Paid, reservation-safe wallets and CSV export;
  manual/legacy requests are handled individually
- E-wallets: full transaction ledger + manual credit/debit adjustments
- MLM plan settings (joining BV, sponsor rate, pair unit and rate, placement first-match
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
| Placement first-match bonus | ₹225 once to the matched member's immediate placement parent |
| Points and ranks | 1 point per eligible pair; one-time rewards at configured rank thresholds |
| Payouts | ₹500 minimum, 5% TDS and 5% admin charge |

Sponsor and placement relationships are independent. The sponsor receives the direct
bonus; the immediate placement parent receives the first-match bonus. Matching does not
require prior sponsor income. Unmatched BV and ineligible income can carry forward.
The actual thresholds and rates are configurable, and existing installations retain
their own settings. There is no automatic level income. The legacy `daily_cap` and
`monthly_cap` fields are **not enforced** by this engine.

Order approval updates BV, commissions and wallets in a transaction. A historical
reconciliation instead projects current settings and relationships using saved Self BV,
flags differences from approved-order BV and appends auditable corrections; it does not
rewrite the original orders, payout records or financial ledgers. Review the safety and
deployment procedure in [DATABASE_CHANGES.sql](DATABASE_CHANGES.sql) before use.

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

Reports include eligible sponsor, matching, placement first-match and rank income
through Saturday, including earlier unpaid income. The minimum, wallet availability,
active status, verified KYC and bank details apply. Eligible gross amounts are
reserved at generation: the displayed wallet balance is unchanged, but those funds
cannot be spent or requested again. Ineligible income carries forward. The report
starts **Unpaid**; a superadmin may mark it **In Process** or **Paid**. Paid rechecks
eligibility and bank details, debits each still-eligible gross reservation exactly
once in one transaction, and leaves ineligible rows unpaid. Members who become
eligible after generation are included in a later report, not added to the existing
reservation batch. Uploading new KYC documents sends verification back to Pending;
a superadmin must review the current documents before verifying them. An empty
report may be finalized as Paid with zero members paid; individual ineligible rows
still show Unpaid. Deductions are recorded at generation and lifetime earned is not
reduced by the payout. This action records payment only: **it does not initiate a
bank transfer**. Arrange and verify the actual bank payment separately. A superadmin
can explicitly release all remaining
reservations on an unpaid report, for example before correcting income; this leaves
members unpaid and makes funds available without a debit or refund. Old pending
payouts and separate manual requests were already debited and retain their original
individual processing/refund behavior.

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
relative to the logged-in member. DataTables retain their global search, sorting
and pagination, without per-column filter text boxes.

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

These tests write temporary fixtures and require `YASH_TEST_DB=yash_test_*`,
`YASH_TEST_ALLOW_WRITES=1`, and a loopback `YASH_TEST_BASE_URL`. The HTTP test
also needs `YASH_TEST_SITE_ROOT`. Seed the test site with member `YSH100002` (with
points and an order) and `YSH100004` (zero points), or set the member/password
environment overrides described in the scripts. Node.js 20+, `mysql2`,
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
