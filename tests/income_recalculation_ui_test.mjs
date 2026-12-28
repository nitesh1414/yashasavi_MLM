/*
 * DESTRUCTIVE end-to-end Income & BV recalculation test. Use ONLY a freshly
 * seeded, disposable yash_test_* database and a separate loopback test site.
 * This changes the plan, members and financial ledgers for the whole test DB;
 * it does not restore them. A superadmin GET can generate weekly reports.
 * Requires Node.js 20+, mysql2, playwright-core and a Chromium executable (or
 * @sparticuz/chromium). See README for setup, safety flags and overrides.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const dbName = process.env.YASH_TEST_DB || '';
const base = (process.env.YASH_TEST_BASE_URL || '').replace(/\/$/, '');
const parsed = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(dbName) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !parsed || !['http:', 'https:'].includes(parsed.protocol)
    || !['127.0.0.1', 'localhost', '[::1]'].includes(parsed.hostname)
    || parsed.username || parsed.password || parsed.pathname !== '/' || parsed.search || parsed.hash) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback site root and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1',
  port: Number(process.env.DB_PORT || 3306), user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '', database: dbName });
const marker = 'Income BV Test ' + randomBytes(8).toString('hex');
const prefix = 'RC' + randomBytes(3).toString('hex');
let browser, oldSiteName, markerInstalled = false, blockedAdminId, checks = 0;
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
function check(ok, message) {
  if (!ok) throw new Error('FAIL: ' + message);
  checks++; console.log('PASS: ' + message);
}
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function value(sql, args = []) { return Object.values(await one(sql, args))[0]; }
async function coreState() {
  return [
    await rows('SELECT id,self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM bv_logs ORDER BY id'), await rows('SELECT * FROM points_logs ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'),
  ];
}
async function allRecalcState() {
  return [await coreState(), await rows('SELECT * FROM income_matching_state ORDER BY user_id'),
    await rows('SELECT * FROM income_first_match_evidence ORDER BY user_id'),
    await rows('SELECT * FROM income_sponsor_events ORDER BY member_id'),
    await rows('SELECT * FROM income_rank_events ORDER BY user_id,rank_id'),
    await rows('SELECT * FROM income_recalc_runs ORDER BY id'), await rows('SELECT * FROM income_recalc_entries ORDER BY id')];
}
async function login(page, path, field, username, password, destination) {
  await page.goto(base + path);
  await page.locator(`[name=${field}]`).fill(username);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function newContext(options = {}) {
  const context = await browser.newContext({ serviceWorkers: 'block', ...options });
  // No redirects or linked assets may take a test browser to a non-test host.
  await context.route('**/*', route => {
    const target = new URL(route.request().url());
    return target.origin === parsed.origin ? route.continue() : route.abort();
  });
  return context;
}
async function addMember(name, sponsor, parent, leg) {
  const [result] = await db.query("INSERT INTO users (username,password,full_name,mobile,sponsor_id,placement_id,leg,path,depth,self_bv,is_active,activated_at,status,created_at) VALUES (?,?,?,?,?,?,?,'/',?,3000,1,NOW(),'active',NOW())",
    [prefix + name, 'unused-test-password', 'Recalculation test ' + name, '9876543210', sponsor, parent.id, leg, parent.depth + 1]);
  const member = { id: result.insertId, username: prefix + name, path: parent.path + result.insertId + '/', depth: parent.depth + 1 };
  await db.query('UPDATE users SET path=? WHERE id=?', [member.path, member.id]);
  return member;
}
async function oldCommission(user, type, amount, balance) {
  const [result] = await db.query("INSERT INTO commissions (user_id,type,amount,note,status,created_at) VALUES (?,?,?,'Original test commission','credited',NOW())", [user.id, type, amount]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at) VALUES (?,'credit',?,?,'commission',?,'Original test wallet entry',NOW())", [user.id, amount, balance, result.insertId]);
}
async function previewCredentials(page) {
  return { token: await page.locator('input[name=_token]').last().inputValue(),
    hash: await page.locator('input[name=snapshot]').inputValue() };
}
async function applyWithUI(page) {
  await page.locator('input[name=confirm_reviewed]').check();
  await page.locator('input[name=confirm_word]').fill('RECALCULATE');
  await Promise.all([page.waitForURL('**/superadmin/income_recalculation_run.php?id=*', { timeout: 60000 }),
    page.getByRole('button', { name: 'Apply reviewed Income & BV recalculation' }).click()]);
  return Number(new URL(page.url()).searchParams.get('id'));
}

try {
  const counts = await one(`SELECT (SELECT COUNT(*) FROM users) users_n, (SELECT COUNT(*) FROM orders) orders_n,
    (SELECT COUNT(*) FROM commissions) commissions_n, (SELECT COUNT(*) FROM wallet_transactions) wallet_n,
    (SELECT COUNT(*) FROM payouts) payouts_n, (SELECT COUNT(*) FROM payout_statements) statements_n,
    (SELECT COUNT(*) FROM payout_statement_rows) statement_rows_n, (SELECT COUNT(*) FROM weekly_payout_runs) weekly_n,
    (SELECT COUNT(*) FROM weekly_payout_reservations) reservations_n, (SELECT COUNT(*) FROM bv_logs) bv_n,
    (SELECT COUNT(*) FROM points_logs) points_n, (SELECT COUNT(*) FROM income_matching_state) matching_n,
    (SELECT COUNT(*) FROM income_sponsor_events) sponsors_n, (SELECT COUNT(*) FROM income_rank_events) ranks_n,
    (SELECT COUNT(*) FROM income_recalc_runs) runs_n, (SELECT COUNT(*) FROM income_recalc_entries) entries_n`);
  const rootRow = await one("SELECT id,username,path,depth FROM users WHERE placement_id IS NULL AND sponsor_id IS NULL");
  const plan = await one('SELECT * FROM plan_settings WHERE id=1');
  const superadmin = await one("SELECT id FROM admins WHERE username=? AND role='superadmin' AND status='active'", [process.env.YASH_TEST_ADMIN || 'superadmin']);
  const rootState = rootRow && await one('SELECT user_id FROM income_matching_state WHERE user_id=?', [rootRow.id]);
  const residualData = Object.entries(counts).some(([key, count]) => !['users_n', 'matching_n'].includes(key) && Number(count) !== 0);
  if (!rootRow || !rootState || !superadmin || !plan || Number(counts.users_n) !== 1 || Number(counts.matching_n) !== 1 || residualData
      || Number(plan.activation_bv) !== 3000 || Number(plan.sponsor_percent) !== 10
      || Number(plan.pair_unit_bv) !== 3000 || plan.binary_type !== 'fixed' || Number(plan.binary_value) !== 450) {
    throw new Error('This test requires a freshly seeded, otherwise empty disposable database. See tests/seed_disposable.php.');
  }
  const site = await one("SELECT svalue FROM settings WHERE skey='site_name'");
  if (!site) throw new Error('Missing seeded site_name setting.');
  oldSiteName = site.svalue;
  await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'", [marker]); markerInstalled = true;

  const launch = process.env.YASH_TEST_CHROMIUM
    ? { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] }
    : { executablePath: await (await import('@sparticuz/chromium')).default.executablePath(),
      // Single-process Chromium can leak cookies across isolated contexts.
      args: (await import('@sparticuz/chromium')).default.args.filter(arg => arg !== '--single-process') };
  browser = await playwright.launch({ ...launch, headless: true });
  const guest = await newContext(), admin = await newContext(), member = await newContext();
  const sc = await newContext({ viewport: { width: 1440, height: 900 } });
  const nc = await newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
  const gp = await guest.newPage(), ap = await admin.newPage(), mp = await member.newPage();
  const sp = await sc.newPage(), np = await nc.newPage();
  const pageErrors = [];
  for (const p of [gp, ap, mp, sp, np]) p.on('pageerror', error => pageErrors.push(error.message));
  sp.on('dialog', dialog => dialog.accept());

  // Verify the web site's actual database before logging in or visiting any
  // authenticated superadmin page, which can generate weekly reports.
  const markerResponse = await gp.goto(base + '/superadmin/login.php');
  check(markerResponse.status() === 200 && (await gp.locator('body').innerText()).includes(marker),
    'unauthenticated site marker proves the loopback site uses the selected disposable database');
  for (const path of ['/superadmin/plan.php', '/superadmin/income_recalculate.php']) {
    const response = await guest.request.get(base + path, { maxRedirects: 0 });
    check(response.status() === 302 && (response.headers().location || '').includes('/superadmin/login.php'),
      'guest cannot access ' + path);
  }
  const guestPost = await guest.request.post(base + '/superadmin/income_recalculate.php', { form: {}, maxRedirects: 0 });
  check(guestPost.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
    'guest cannot apply a forged recalculation');

  // An imported legacy-like tree: sponsorship deliberately differs from
  // placement, team BV is stale, and one approved-order total differs from
  // saved Self BV. Old financial entries are retained for correction testing.
  const root = { id: Number(rootRow.id), path: rootRow.path, depth: Number(rootRow.depth) };
  await db.query("UPDATE users SET kyc_status='pending',bank_name=NULL,bank_account_no=NULL,bank_ifsc=NULL WHERE id=?", [root.id]);
  const a = await addMember('A', root.id, root, 'L');
  const b = await addMember('B', root.id, a, 'L');
  const c = await addMember('C', a.id, a, 'R');
  const d = await addMember('D', root.id, b, 'L');
  const e = await addMember('E', a.id, b, 'R');
  for (const m of [a, b, c, d, e]) {
    await db.query("INSERT INTO orders (order_no,user_id,total_bv,payment_mode,payment_status,status,approved_at,created_at) VALUES (?,?,?,'bank_transfer','paid','approved',NOW(),NOW())",
      [prefix + '-ORDER-' + m.username.slice(-1), m.id, m.id === d.id ? 1500 : 3000]);
  }
  await db.query('UPDATE users SET left_bv=111,right_bv=222 WHERE id=?', [a.id]);
  const rank = await one('SELECT id FROM ranks ORDER BY id LIMIT 1');
  await db.query('UPDATE ranks SET min_points=6,reward_amount=100 WHERE id=?', [rank.id]);
  await oldCommission(a, 'sponsor', 300, 300);
  await oldCommission(a, 'binary', 2000, 2300);
  await oldCommission(a, 'sponsor_matching', 225, 2525);
  await oldCommission(b, 'binary', 450, 450);
  await db.query('UPDATE users SET wallet_balance=2525,total_earned=2525 WHERE id=?', [a.id]);
  await db.query('UPDATE users SET wallet_balance=450,total_earned=450 WHERE id=?', [b.id]);
  // A legacy pending first-match event recorded its placement parent but not
  // the original sponsor. B is currently sponsored by the root, not A.
  await db.query("INSERT INTO income_matching_state (user_id,first_match_seen,first_parent_id,first_bonus_amount,first_bonus_status) VALUES (?,1,?,225,'pending_parent')", [b.id, a.id]);

  await login(ap, '/admin/login.php', 'username', process.env.YASH_TEST_CMS_ADMIN || 'admin', process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123', 'admin/index.php');
  await login(mp, '/login.php', 'login', process.env.YASH_TEST_MEMBER || rootRow.username, process.env.YASH_TEST_MEMBER_PASSWORD || 'User@123', 'user/index.php');
  await mp.goto(base + '/user/earnings.php');
  check((await mp.locator('body').innerText()).includes('First-Match Bonus')
    && (await mp.locator('body').innerText()).includes('retained legacy placement-only credits'),
    'member earnings label historical first-match totals without claiming all credits met the new rule');
  await mp.goto(base + '/user/plan.php');
  check((await mp.locator('body').innerText()).includes('First-match bonus earned (including retained legacy credits)')
    && (await mp.locator('body').innerText()).includes('immediate placement child you directly sponsor'),
    'member plan distinguishes the current rule from the historical total');
  for (const [context, role] of [[admin, 'CMS admin'], [member, 'member']]) {
    const get = await context.request.get(base + '/superadmin/income_recalculate.php', { maxRedirects: 0 });
    const post = await context.request.post(base + '/superadmin/income_recalculate.php', { form: { confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
    check(get.status() === 302 && post.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
      role + ' cannot preview or apply recalculation');
  }
  await login(sp, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  await login(np, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  // The visits above may have generated an empty due report in this disposable DB.
  const initialState = await allRecalcState();

  for (const width of [1440, 390, 320]) {
    await sp.setViewportSize({ width, height: 900 });
    const response = await sp.goto(base + '/superadmin/plan.php');
    const link = sp.getByRole('link', { name: 'Recalculate Income & BV', exact: true });
    const dims = await sp.evaluate(() => ({ viewport: innerWidth, document: document.documentElement.scrollWidth }));
    const box = await link.boundingBox();
    check(response.status() === 200 && await link.isVisible() && box && box.x >= 0 && box.x + box.width <= width + 1
      && dims.document <= dims.viewport, width + 'px plan displays the distinct recalculation action without page overflow');
    check(await link.evaluate(el => !el.closest('form')), width + 'px recalculation action is separate from Save Plan Settings');
  }
  await np.goto(base + '/superadmin/plan.php');
  check((await np.locator('body').innerText()).includes('1 older pending first-match bonus(es) are held for review'),
    'plan settings warn about legacy pending first-match events with unknown original sponsorship');
  await Promise.all([np.waitForURL('**/superadmin/income_recalculate.php'), np.getByRole('link', { name: 'Recalculate Income & BV', exact: true }).click()]);
  check(await np.locator('input[name=confirm_reviewed]').count() === 1 && await np.locator('input[name=confirm_word]').count() === 1,
    'the separate action and reviewed confirmation work without JavaScript');
  check(equal(await allRecalcState(), initialState), 'opening either preview does not apply income or BV changes');

  // Unsaved edits are deliberately discarded: the preview must use saved rules.
  await sp.setViewportSize({ width: 1440, height: 900 });
  await sp.goto(base + '/superadmin/plan.php');
  await sp.locator('input[name=sponsor_percent]').fill('99');
  await Promise.all([sp.waitForURL('**/superadmin/income_recalculate.php'), sp.getByRole('link', { name: 'Recalculate Income & BV', exact: true }).click()]);
  check((await sp.locator('#saved-rules-heading').locator('..').innerText()).includes('10.00% of joining BV')
    && Number((await one('SELECT sponsor_percent FROM plan_settings WHERE id=1')).sponsor_percent) === 10,
    'preview uses the saved plan, not an unsaved form value');
  check((await sp.locator('body').innerText()).includes('may independently generate')
    && (await sp.locator('body').innerText()).includes('due weekly payout reports'),
    'preview accurately warns about independent automatic weekly payout generation');
  const firstReview = sp.locator('#first-match-review');
  const legacyRow = firstReview.locator('tr').filter({ hasText: b.username });
  check((await firstReview.innerText()).includes('1 older first-match event(s) lack recorded sponsorship evidence')
    && (await firstReview.innerText()).includes('1 of these are pending and held for review')
    && (await legacyRow.innerText()).includes('Unknown — no original sponsor evidence')
    && (await legacyRow.innerText()).includes('Not eligible') && (await legacyRow.innerText()).includes('pending_parent')
    && (await legacyRow.innerText()).includes('Calculated amount if eligible'),
    'preview distinguishes unknown historical sponsor from current ineligible relationships');
  const newlyProjectedRow = firstReview.locator('tr').filter({ hasText: a.username });
  check((await newlyProjectedRow.innerText()).includes('No prior match recorded')
    && (await sp.locator('body').innerText()).includes('replaces first-match state, including observed or pending decisions'),
    'preview distinguishes a newly projected match and warns that applying replaces recorded decisions');
  check(equal(await allRecalcState(), initialState), 'the legacy relationship review does not rewrite income or pending events');
  const oldPreview = await previewCredentials(sp);
  check(/^[a-f0-9]{64}$/.test(oldPreview.hash), 'preview supplies a snapshot fingerprint');

  await sp.goto(base + '/superadmin/plan.php');
  await sp.locator('input[name=sponsor_percent]').fill('12');
  await sp.locator('input[name=pair_unit_bv]').fill('1500');
  await sp.locator('select[name=binary_type]').selectOption('percent');
  await sp.locator('input[name=binary_value]').fill('20');
  await sp.locator('input[name=sponsor_matching_percent]').fill('25');
  await sp.locator('input[name=points_per_unit]').fill('3');
  await Promise.all([sp.waitForNavigation(), sp.getByRole('button', { name: /Save Plan Settings/ }).click()]);
  const saved = await one('SELECT sponsor_percent,pair_unit_bv,binary_type,binary_value,sponsor_matching_percent,points_per_unit FROM plan_settings WHERE id=1');
  check(Number(saved.sponsor_percent) === 12 && Number(saved.pair_unit_bv) === 1500 && saved.binary_type === 'percent'
    && Number(saved.binary_value) === 20 && Number(saved.sponsor_matching_percent) === 25 && Number(saved.points_per_unit) === 3,
    'new rules are saved through the plan form');
  check((await sp.locator('body').innerText()).includes('Historical income and BV have not been recalculated')
    && equal(await allRecalcState(), initialState), 'saving the plan does not automatically recalculate history');

  let response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: oldPreview.token, snapshot: oldPreview.hash,
    confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
  check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0
    && equal(await allRecalcState(), initialState), 'saving new rules invalidates an earlier preview without applying it');
  await sp.goto(base + '/superadmin/income_recalculate.php');
  check((await sp.locator('body').innerText()).includes('data changed since the preview'), 'stale-plan rejection tells the superadmin to review again');
  const rules = await sp.locator('#saved-rules-heading').locator('..').innerText();
  check(rules.includes('3,000.00 BV') && rules.includes('12.00% of joining BV') && rules.includes('1,500.00 BV per leg')
    && rules.includes('20.00% of pair unit') && rules.includes('₹300.00 per pair') && rules.includes('25.00% of first pair income')
    && rules.includes('Points per pair') && rules.includes('rank thresholds and reward amounts'),
    'preview displays the saved new plan and identifies the current rank rules');
  const aRow = sp.locator('tr').filter({ has: sp.locator(`a[href="user_view.php?id=${a.id}"]`) });
  const cells = await aRow.locator('td').allInnerTexts();
  check(cells[2].includes('111.00 / 222.00') && cells[2].includes('9,000.00 / 3,000.00')
    && cells[3].includes('2 / 6'), 'preview recomputes team BV, pairs and points from saved Self BV and the new pair unit');
  check(cells[4].includes('₹720.00') && cells[5].includes('₹600.00') && cells[6].includes('₹0.00')
    && cells[7].includes('₹100.00') && cells[8].includes('₹1,420.00'),
    'preview excludes first-match bonus for the immediate child with a different direct sponsor');
  check((await sp.locator('tr').filter({ has: sp.locator(`a[href="user_view.php?id=${d.id}"]`) }).innerText()).includes('Difference 1,500.00'),
    'preview flags but does not replace a saved Self BV/order discrepancy');
  check(equal(await allRecalcState(), initialState), 'reviewing the new projection has not applied it');

  const csv = await sc.request.get(base + '/superadmin/income_recalculate.php?export=1');
  const csvText = await csv.text();
  const csvA = csvText.split('\n').find(line => line.includes(',' + a.username + ',')) || '';
  const csvB = csvText.split('\n').find(line => line.includes(',' + b.username + ',')) || '';
  check(csv.status() === 200 && (csv.headers()['content-type'] || '').includes('text/csv')
    && csvA.includes('no recorded match') && csvB.includes(',unknown,'),
    'preview CSV distinguishes a newly projected match from an unknown historical sponsor');
  await sp.goto(base + '/superadmin/income_recalculate.php');
  let currentPreview = await previewCredentials(sp);
  const otherToken = await np.locator('input[name=_token]').last().inputValue();
  response = await nc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: otherToken, snapshot: currentPreview.hash,
    confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
  check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
    'a fingerprint from another session cannot replace that session\'s reviewed preview');
  await db.query('UPDATE ranks SET reward_amount=101 WHERE id=?', [rank.id]);
  try {
    response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: currentPreview.token, snapshot: currentPreview.hash,
      confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
    check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
      'a changed rank rule invalidates the reviewed snapshot');
  } finally { await db.query('UPDATE ranks SET reward_amount=100 WHERE id=?', [rank.id]); }
  check(equal(await allRecalcState(), initialState), 'a stale rank setting applies no partial changes');
  await sp.goto(base + '/superadmin/income_recalculate.php');
  currentPreview = await previewCredentials(sp);
  // A wallet shortfall blocks the whole operation and hides the confirmation.
  await db.query('UPDATE users SET wallet_balance=0 WHERE id=?', [a.id]);
  try {
    await sp.goto(base + '/superadmin/income_recalculate.php');
    check((await sp.locator('body').innerText()).includes('negative wallet') && await sp.locator('input[name=snapshot]').count() === 0,
      'a projected wallet shortfall blocks confirmation for the entire run');
    response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: currentPreview.token, snapshot: currentPreview.hash,
      confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
    check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
      'an earlier preview cannot bypass a newly detected shortfall');
  } finally { await db.query('UPDATE users SET wallet_balance=2525 WHERE id=?', [a.id]); }
  check(equal(await allRecalcState(), initialState), 'blocked shortfall leaves the income and BV records untouched');

  await sp.goto(base + '/superadmin/income_recalculate.php');
  currentPreview = await previewCredentials(sp);
  await db.query('UPDATE users SET self_bv=3100 WHERE id=?', [d.id]);
  try {
    response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: currentPreview.token, snapshot: currentPreview.hash,
      confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
    check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
      'a changed member input invalidates the reviewed snapshot');
  } finally { await db.query('UPDATE users SET self_bv=3000 WHERE id=?', [d.id]); }
  check(equal(await allRecalcState(), initialState), 'stale member input applies no partial changes');
  await sp.goto(base + '/superadmin/income_recalculate.php');
  currentPreview = await previewCredentials(sp);
  const valid = { _token: currentPreview.token, snapshot: currentPreview.hash, confirm_word: 'RECALCULATE', confirm_reviewed: '1' };
  response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { ...valid, _token: 'invalid' }, maxRedirects: 0 });
  check(response.status() === 419, 'recalculation rejects an invalid CSRF token');
  for (const [form, description] of [
    [{ _token: valid._token, snapshot: valid.snapshot, confirm_word: 'RECALCULATE' }, 'missing review checkbox'],
    [{ ...valid, confirm_reviewed: '0' }, 'unchecked review value'],
    [{ ...valid, confirm_word: 'wrong' }, 'incorrect typed confirmation'],
    [{ ...valid, snapshot: '0'.repeat(64) }, 'forged snapshot']]) {
    response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form, maxRedirects: 0 });
    check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 0,
      description + ' cannot apply');
  }
  check(equal(await allRecalcState(), initialState), 'rejected submissions leave all historical calculations unchanged');

  const profiles = await rows('SELECT id,username,password,full_name,sponsor_id,placement_id,leg,path,depth,self_bv,is_active,status FROM users ORDER BY id');
  const originalOrders = await rows('SELECT * FROM orders ORDER BY id');
  const originalPayouts = await rows('SELECT * FROM payouts ORDER BY id');
  const originalCommissions = await rows('SELECT * FROM commissions ORDER BY id');
  const originalWallet = await rows('SELECT * FROM wallet_transactions ORDER BY id');
  const runId = await applyWithUI(sp);
  check(runId > 0 && (await sp.locator('body').innerText()).includes('Reconciliation audit #' + runId),
    'confirmed action applies the reviewed preview and opens its audit');
  const firstAudit = sp.locator('#first-match-audit tr').filter({ hasText: b.username });
  check((await firstAudit.innerText()).includes('Unknown — no original sponsor evidence')
    && (await firstAudit.innerText()).includes('Not eligible') && (await firstAudit.innerText()).includes('reconciled'),
    'audit exposes the unknown old relationship and the reviewed current decision');
  check((await sp.locator('#first-match-audit tr').filter({ hasText: a.username }).innerText()).includes('No prior match recorded'),
    'audit distinguishes a newly projected match from an unverified historical event');
  const aAfter = await one('SELECT self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned FROM users WHERE id=?', [a.id]);
  const bAfter = await one('SELECT left_bv,right_bv,matched_pairs,reward_points,wallet_balance FROM users WHERE id=?', [b.id]);
  const rootAfter = await one('SELECT left_bv,right_bv,wallet_balance FROM users WHERE id=?', [root.id]);
  check(Number(aAfter.self_bv) === 3000 && Number(aAfter.left_bv) === 9000 && Number(aAfter.right_bv) === 3000
    && Number(aAfter.matched_pairs) === 2 && Number(aAfter.reward_points) === 6 && Number(aAfter.rank_id) === Number(rank.id),
    'apply updates actual BV, pairs, points and rank using the saved new plan');
  check(Number(aAfter.wallet_balance) === 1420 && Number(aAfter.total_earned) === 1420
    && Number(bAfter.left_bv) === 3000 && Number(bAfter.right_bv) === 3000
    && Number(bAfter.matched_pairs) === 2 && Number(bAfter.reward_points) === 6 && Number(bAfter.wallet_balance) === 700
    && Number(rootAfter.left_bv) === 15000 && Number(rootAfter.right_bv) === 0 && Number(rootAfter.wallet_balance) === 1155,
    'actual member wallets and placement BV match the projected calculations');
  const earned = Object.fromEntries((await rows("SELECT type,SUM(amount) amount FROM commissions WHERE user_id=? AND status='credited' GROUP BY type", [a.id])).map(x => [x.type, Number(x.amount)]));
  check(earned.sponsor === 720 && earned.binary === 600 && earned.sponsor_matching === 0 && earned.rank === 100,
    'actual income follows independent sponsorship, every pair, first-child bonus and saved rank reward');
  const decision = await one('SELECT * FROM income_first_match_evidence WHERE user_id=?', [b.id]);
  check(decision && decision.source === 'reconciled' && Number(decision.eligible) === 0
    && Number(decision.placement_parent_id) === a.id && Number(decision.sponsor_id) === root.id
    && Number(decision.recalc_run_id) === runId
    && (await one('SELECT first_bonus_status FROM income_matching_state WHERE user_id=?', [b.id])).first_bonus_status === 'none',
    'explicit review records the current nonqualifying relationship and resolves the held event');
  const run = await one('SELECT * FROM income_recalc_runs WHERE id=?', [runId]);
  const entry = await one('SELECT * FROM income_recalc_entries WHERE run_id=? AND user_id=?', [runId, a.id]);
  const recorded = JSON.parse(run.plan_json), before = JSON.parse(entry.before_json), after = JSON.parse(entry.after_json), adjustment = JSON.parse(entry.adjustment_json);
  check(Number(run.admin_id) === Number(superadmin.id) && Number(recorded.plan.sponsor_percent) === 12
    && Number(recorded.plan.pair_unit_bv) === 1500 && Number(recorded.plan.binary_value) === 20
    && Number(before.values.left_bv) === 111 && Number(after.left_bv) === 9000 && Number(adjustment.net) === -1105
    && Number(await value('SELECT COUNT(*) FROM income_recalc_entries WHERE run_id=?', [runId])) === 6,
    'audit retains the actor, saved rules and before/after adjustment for every member');
  const bvDeltas = await rows("SELECT kind,bv,balance_after FROM bv_logs WHERE user_id=? AND note=? ORDER BY kind", [a.id, 'Historical reconciliation #' + runId]);
  check(bvDeltas.length === 2 && bvDeltas[0].kind === 'left' && Number(bvDeltas[0].bv) === 8889
    && bvDeltas[1].kind === 'right' && Number(bvDeltas[1].bv) === 2778, 'BV corrections append signed audit logs');
  check(equal(await rows('SELECT id,username,password,full_name,sponsor_id,placement_id,leg,path,depth,self_bv,is_active,status FROM users ORDER BY id'), profiles)
    && equal(await rows('SELECT * FROM orders ORDER BY id'), originalOrders) && equal(await rows('SELECT * FROM payouts ORDER BY id'), originalPayouts),
    'apply preserves member identity, relationships, Self BV, orders and payouts');
  check(equal(await rows('SELECT * FROM commissions WHERE id<=? ORDER BY id', [originalCommissions.at(-1).id]), originalCommissions)
    && equal(await rows('SELECT * FROM wallet_transactions WHERE id<=? ORDER BY id', [originalWallet.at(-1).id]), originalWallet),
    'apply appends adjustments without rewriting the original financial ledgers');
  const auditCsv = await sc.request.get(base + '/superadmin/income_recalculation_run.php?id=' + runId + '&export=1');
  const auditCsvText = await auditCsv.text();
  const auditA = auditCsvText.split('\n').find(line => line.includes(',' + a.username + ',')) || '';
  const auditB = auditCsvText.split('\n').find(line => line.includes(',' + b.username + ',')) || '';
  check(auditCsv.status() === 200 && (auditCsv.headers()['content-type'] || '').includes('text/csv')
    && auditCsvText.includes('Recorded first-match sponsor ID') && auditCsvText.includes('New evidence source')
    && auditA.includes('no recorded match') && auditB.includes(',unknown,') && auditB.includes(',reconciled,'),
    'the applied run exports the old and new evidence provenance for each match');

  const afterFirst = await coreState();
  response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: valid, maxRedirects: 0 });
  check(response.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 1
    && equal(await coreState(), afterFirst), 'replaying an already-applied confirmation cannot create another run');
  await np.goto(base + '/superadmin/plan.php');
  await Promise.all([np.waitForURL('**/superadmin/income_recalculate.php'), np.getByRole('link', { name: 'Recalculate Income & BV', exact: true }).click()]);
  const repeatId = await applyWithUI(np);
  check(repeatId > runId && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 2
    && equal(await coreState(), afterFirst), 'a repeated reviewed run, including without JavaScript, creates no duplicate financial or BV entries');

  await sp.goto(base + '/superadmin/income_recalculate.php');
  currentPreview = await previewCredentials(sp);
  blockedAdminId = Number(superadmin.id);
  await db.query("UPDATE admins SET status='blocked' WHERE id=?", [blockedAdminId]);
  response = await sc.request.post(base + '/superadmin/income_recalculate.php', { form: { _token: currentPreview.token, snapshot: currentPreview.hash,
    confirm_word: 'RECALCULATE', confirm_reviewed: '1' }, maxRedirects: 0 });
  const deniedPlan = await sc.request.get(base + '/superadmin/plan.php', { maxRedirects: 0 });
  check(response.status() === 302 && (response.headers().location || '').includes('/superadmin/login.php')
    && deniedPlan.status() === 302 && Number(await value('SELECT COUNT(*) FROM income_recalc_runs')) === 2
    && equal(await coreState(), afterFirst), 'a previously authenticated but blocked superadmin cannot apply or open plan settings');

  // An otherwise unused former sponsor may still be named by first-match
  // evidence even after all current relationships have changed.
  await db.query("UPDATE admins SET status='active' WHERE id=?", [blockedAdminId]); blockedAdminId = null;
  await login(sp, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  const former = await addMember('FS', root.id, root, 'R');
  await db.query('UPDATE users SET self_bv=0,is_active=0,activated_at=NULL WHERE id=?', [former.id]);
  await db.query('INSERT INTO income_matching_state (user_id) VALUES (?)', [former.id]);
  const priorEvidence = await one('SELECT * FROM income_first_match_evidence WHERE user_id=?', [b.id]);
  try {
    await db.query('UPDATE income_first_match_evidence SET sponsor_id=? WHERE user_id=?', [former.id, b.id]);
    const otherRefs = await one(`SELECT
      (SELECT COUNT(*) FROM users WHERE sponsor_id=? OR placement_id=?) links,
      (SELECT COUNT(*) FROM orders WHERE user_id=?) orders_n,
      (SELECT COUNT(*) FROM commissions WHERE user_id=?) commissions_n,
      (SELECT COUNT(*) FROM wallet_transactions WHERE user_id=?) wallet_n,
      (SELECT COUNT(*) FROM income_sponsor_events WHERE member_id=? OR sponsor_id=?) sponsors_n,
      (SELECT COUNT(*) FROM income_recalc_entries WHERE user_id=?) audits_n`,
      [former.id, former.id, former.id, former.id, former.id, former.id, former.id, former.id]);
    const deletionPage = await sp.goto(base + '/superadmin/user_delete.php?id=' + former.id);
    check(Object.values(otherRefs).every(count => Number(count) === 0) && deletionPage.status() === 200
      && (await sp.locator('body').innerText()).includes('referenced by an income event or reconciliation audit')
      && await sp.getByRole('button', { name: /Yes, delete/ }).count() === 0,
      'first-match evidence alone blocks deleting an otherwise unused former sponsor');
    await sp.goto(base + '/superadmin/plan.php');
    const deleteToken = await sp.locator('input[name=_token]').last().inputValue();
    const deniedDelete = await sc.request.post(base + '/superadmin/user_delete.php',
      { form: { _token: deleteToken, action: 'delete', id: String(former.id) }, maxRedirects: 0 });
    check(deniedDelete.status() === 302 && Number(await value('SELECT COUNT(*) FROM users WHERE id=?', [former.id])) === 1
      && Number(await value('SELECT sponsor_id FROM income_first_match_evidence WHERE user_id=?', [b.id])) === former.id,
      'a forged deletion cannot orphan the saved first-match evidence');
  } finally {
    await db.query('UPDATE income_first_match_evidence SET sponsor_id=? WHERE user_id=?', [priorEvidence.sponsor_id, b.id]);
    await db.query('DELETE FROM income_matching_state WHERE user_id=?', [former.id]);
    await db.query('DELETE FROM users WHERE id=?', [former.id]);
  }
  check(pageErrors.length === 0, 'no browser JavaScript errors: ' + pageErrors.join('; '));
  console.log(`${checks} Income & BV UI checks passed.`);
} finally {
  if (blockedAdminId) await db.query("UPDATE admins SET status='active' WHERE id=?", [blockedAdminId]);
  if (markerInstalled) await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'", [oldSiteName]);
  if (browser) await browser.close();
  await db.end();
}
