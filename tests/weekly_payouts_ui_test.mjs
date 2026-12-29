/*
 * DESTRUCTIVE integration/UI rehearsal. Use a freshly seeded disposable
 * yash_test_* DB and a separate loopback test site pointing at that DB.
 * This drops evidence, history and visibility tables to rehearse the upgrader,
 * then creates financial fixtures and exercises payments. Never run against a real installation.
 *
 * YASH_TEST_DB=yash_test_weekly_ui YASH_TEST_ALLOW_WRITES=1 \
 *   YASH_TEST_BASE_URL=http://127.0.0.1:8765 node tests/weekly_payouts_ui_test.mjs
 * Requires mysql2, playwright-core, and Chromium/@sparticuz/chromium.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const name = process.env.YASH_TEST_DB || '';
const base = (process.env.YASH_TEST_BASE_URL || '').replace(/\/$/, '');
const url = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !url || !['http:', 'https:'].includes(url.protocol) || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
    || url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback site and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', port: Number(process.env.DB_PORT || 3306),
  user: process.env.DB_USER || 'root', password: process.env.DB_PASS || '', database: name, dateStrings: true });
let browser, oldSiteName, markerInstalled = false, checks = 0;
const marker = 'Weekly Payout Test ' + randomBytes(8).toString('hex');
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function value(sql, args = []) { return Object.values(await one(sql, args))[0]; }
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function financialState() {
  return [await rows('SELECT * FROM users ORDER BY id'), await rows('SELECT * FROM commissions ORDER BY id'),
    await rows('SELECT * FROM wallet_transactions ORDER BY id'), await rows('SELECT * FROM payouts ORDER BY id'),
    await rows('SELECT * FROM income_matching_state ORDER BY user_id'), await rows('SELECT * FROM payout_statements ORDER BY id'), await rows('SELECT * FROM payout_statement_rows ORDER BY id'),
    await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'), await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id')];
}
async function visibilityFinancialState() {
  return [await financialState(), await rows('SELECT * FROM weekly_payout_generations ORDER BY statement_id'),
    await rows('SELECT * FROM weekly_payout_qualifications ORDER BY statement_id,user_id'),
    await rows('SELECT * FROM weekly_payout_regenerations ORDER BY id'),
    await rows('SELECT * FROM weekly_payout_regeneration_rows ORDER BY row_id'),
    await rows('SELECT * FROM weekly_payout_regeneration_qualifications ORDER BY regeneration_id,user_id'),
    await rows('SELECT * FROM weekly_payout_reservation_archive ORDER BY payout_id')];
}
async function newContext(options = {}) {
  const ctx = await browser.newContext({ serviceWorkers: 'block', ...options });
  await ctx.route('**/*', route => new URL(route.request().url()).origin === url.origin ? route.continue() : route.abort());
  return ctx;
}
async function login(page, path, field, user, password, destination) {
  await page.goto(base + path);
  await page.locator(`[name=${field}]`).fill(user);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function postLoginWithoutFollowing(ctx) {
  const response = await ctx.request.get(base + '/superadmin/login.php');
  const html = await response.text();
  const token = html.match(/name="_token" value="([^"]+)"/)?.[1];
  if (!token) throw new Error('Superadmin login CSRF token not found.');
  return ctx.request.post(base + '/superadmin/login.php', { form: { _token: token,
    username: process.env.YASH_TEST_ADMIN || 'superadmin', password: process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123' }, maxRedirects: 0 });
}
async function clickAndNavigate(page, label) {
  await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.getByRole('button', { name: label, exact: true }).click()]);
}
function dateShift(date, days) { const d = new Date(date); d.setUTCDate(d.getUTCDate() + days); return d; }
// The fixture uses the application's default Asia/Kolkata timezone, not the DB server timezone.
const local = new Date(Date.now() + 330 * 60 * 1000);
const date = new Date(Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate()));
const daysBack = (date.getUTCDay() + 1) % 7 || 7;
const saturday = dateShift(date, -daysBack);
const day = d => d.toISOString().slice(0, 10);
const sat = day(saturday), old = day(dateShift(saturday, -21)) + ' 12:00:00';
const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const shortDate = d => `${String(d.getUTCDate()).padStart(2, '0')} ${months[d.getUTCMonth()]} ${d.getUTCFullYear()}`;
const shortWeek = end => {
  const start = dateShift(end, -6);
  if (start.getUTCFullYear() !== end.getUTCFullYear()) return `${shortDate(start)} – ${shortDate(end)}`;
  if (start.getUTCMonth() !== end.getUTCMonth()) return `${shortDate(start).slice(0, 6)} – ${shortDate(end)}`;
  return `${String(start.getUTCDate()).padStart(2, '0')}–${shortDate(end)}`;
};
const within = day(dateShift(saturday, -2)) + ' 12:00:00', after = day(dateShift(saturday, 1)) + ' 00:00:00';
async function addIncome(id, amount, when) {
  const [insert] = await db.query("INSERT INTO commissions (user_id,type,amount,bv,note,status,created_at) VALUES (?,'binary',?,0,'Weekly UI fixture','credited',?)", [id,amount,when]);
  await db.query('UPDATE users SET wallet_balance=wallet_balance+?,total_earned=total_earned+? WHERE id=?', [amount,amount,id]);
  const balance = await value('SELECT wallet_balance FROM users WHERE id=?', [id]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at) VALUES (?,'credit',?,?,'commission',?,'Weekly UI fixture',?)", [id,amount,balance,insert.insertId,when]);
}
async function addMember(username, leg, selfBv) {
  const [insert] = await db.query("INSERT INTO users (username,password,full_name,mobile,sponsor_id,placement_id,leg,path,depth,self_bv,is_active,activated_at,status,kyc_status,bank_name,bank_account_no,bank_ifsc,bank_holder,created_at) SELECT ?,password,?,'9876543210',1,1,?,'/',1,?,1,'2020-01-02 00:00:00','active','verified','Test Bank',?,'TEST0001',?,'2020-01-01 00:00:00' FROM users WHERE id=1",
    [username,'Weekly ' + username,leg,selfBv,'123' + username,'Test Holder']);
  const id = insert.insertId;
  await db.query('UPDATE users SET path=? WHERE id=?', ['/1/' + id + '/',id]);
  await db.query('INSERT INTO income_matching_state (user_id) VALUES (?)', [id]);
  return id;
}
try {
  const fresh = await one(`SELECT (SELECT COUNT(*) FROM users) users_n,(SELECT COUNT(*) FROM commissions) commissions_n,
    (SELECT COUNT(*) FROM payouts) payouts_n,(SELECT COUNT(*) FROM payout_statements) statements_n,
    (SELECT COUNT(*) FROM weekly_payout_runs) runs_n,(SELECT COUNT(*) FROM weekly_payout_generations) revisions_n`);
  if (+fresh.users_n !== 1 || Object.entries(fresh).some(([k,v]) => k !== 'users_n' && +v !== 0)) {
    throw new Error('This test requires a freshly seeded disposable database.');
  }
  oldSiteName = await value("SELECT svalue FROM settings WHERE skey='site_name'");
  await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'", [marker]); markerInstalled = true;
  const options = process.env.YASH_TEST_CHROMIUM
    ? { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] }
    : { executablePath: await (await import('@sparticuz/chromium')).default.executablePath(),
        args: (await import('@sparticuz/chromium')).default.args.filter(a => a !== '--single-process') };
  browser = await playwright.launch({ ...options, headless: true });
  const guest = await newContext(), superCtx = await newContext(), adminCtx = await newContext(), memberCtx = await newContext();
  const gp = await guest.newPage(), sp = await superCtx.newPage(), ap = await adminCtx.newPage(), mp = await memberCtx.newPage();
  const pageErrors = [];
  for (const p of [gp,sp,ap,mp]) p.on('pageerror', error => pageErrors.push(error.message));
  let confirmationDialogs = 0;
  sp.on('dialog', dialog => { confirmationDialogs++; return dialog.accept(); });
  const markerPage = await gp.goto(base + '/superadmin/login.php');
  check(markerPage.status() === 200 && (await gp.locator('body').innerText()).includes(marker),
    'site marker confirms that the loopback test site uses the selected disposable database');
  const guestGet = await guest.request.get(base + '/superadmin/payouts.php', { maxRedirects: 0 });
  const guestPost = await guest.request.post(base + '/superadmin/payouts.php', { form: { action: 'report_regenerate', id: '1', confirm_regenerate: '1' }, maxRedirects: 0 });
  const guestDeleteGet = await guest.request.get(base + '/superadmin/payout_delete.php?id=1', { maxRedirects: 0 });
  const guestDeletePost = await guest.request.post(base + '/superadmin/payout_delete.php', { form: { action:'hide',id:'1',confirm_hide:'1' }, maxRedirects:0 });
  check(guestGet.status() === 302 && guestPost.status() === 302 && guestDeleteGet.status() === 302 && guestDeletePost.status() === 302
      && +(await value('SELECT COUNT(*) FROM payouts')) === 0 && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides')) === 0,
    'guest GET and forged regeneration or hide POST are rejected without a payout or hide event');

  // Rehearse a populated previous release, including an already-debited
  // legacy weekly hold, before entering any panel GET.
  const heldMember = await addMember('UPGRADEHELD','L',0);
  await addIncome(heldMember,1000,old);
  const [heldInsert] = await db.query(`INSERT INTO payouts
    (user_id,request_no,amount,tds_amount,admin_charge,net_amount,status,bank_name,bank_account_no,bank_ifsc,bank_holder,created_at)
    VALUES (?,'UPGRADE-HELD',600,30,30,540,'pending','Test Bank','123UPGRADEHELD','TEST0001','Test Holder',?)`,[heldMember,old]);
  const heldPayout = heldInsert.insertId;
  await db.query('UPDATE users SET wallet_balance=wallet_balance-600 WHERE id=?',[heldMember]);
  await db.query(`INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at)
    VALUES (?,'debit',600,400,'payout',?,'Legacy upgrade fixture',?)`,[heldMember,heldPayout,old]);
  const legacySat = day(dateShift(saturday,-7));
  const [heldStatement] = await db.query(`INSERT INTO payout_statements
    (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
    VALUES (?,?,600,30,30,540,1,0,?)`,[old,legacySat,old]);
  await db.query(`INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
    VALUES (?,?,'UPGRADEHELD','Legacy hold','9876543210',600,1,?)`,[heldStatement.insertId,heldMember,heldPayout]);
  // A pre-upgrade pending first-match event has no sponsor evidence.
  await db.query("UPDATE income_matching_state SET first_match_seen=1,first_parent_id=1,first_bonus_amount=225,first_bonus_status='pending_parent' WHERE user_id=?", [heldMember]);
  // A missing legacy timestamp must become a prospective observation only.
  await db.query('UPDATE plan_settings SET updated_at=NULL WHERE id=1');
  const beforeUpgrade = await financialState();
  for (const table of ['income_first_match_evidence','weekly_payout_manual_confirmations','weekly_payout_statement_hides','weekly_payout_reservation_archive','weekly_payout_regeneration_qualifications','weekly_payout_regeneration_rows','weekly_payout_regenerations',
    'weekly_payout_qualifications','weekly_payout_generations','weekly_payout_plan_history','weekly_payout_bv_baselines']) {
    await db.query('DROP TABLE `' + table + '`');
  }
  const loginResult = await postLoginWithoutFollowing(superCtx);
  check(loginResult.status() === 302, 'superadmin can authenticate without triggering a panel GET during maintenance');
  await sp.goto(base + '/install/upgrade.php');
  check((await sp.locator('body').innerText()).includes('older database schema'), 'upgrade page detects the missing evidence and revision storage');
  await clickAndNavigate(sp, 'Run Upgrade');
  check((await sp.locator('body').innerText()).includes('Upgrade complete!'), 'upgrade creates the missing evidence/history tables and captures a prospective baseline');
  const tableCount = await value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('income_first_match_evidence','weekly_payout_bv_baselines','weekly_payout_plan_history','weekly_payout_generations','weekly_payout_qualifications','weekly_payout_regenerations','weekly_payout_regeneration_rows','weekly_payout_regeneration_qualifications','weekly_payout_reservation_archive','weekly_payout_statement_hides','weekly_payout_manual_confirmations')");
  check(+tableCount === 11 && equal(await financialState(), beforeUpgrade)
      && +(await value('SELECT COUNT(*) FROM income_first_match_evidence')) === 0
      && await value('SELECT first_bonus_status FROM income_matching_state WHERE user_id=?', [heldMember]) === 'pending_parent',
    'migration creates income evidence and the visibility ledger without inferring old sponsors or changing financial records');
  const baseline = await one('SELECT * FROM weekly_payout_bv_baselines WHERE user_id=1');
  check(baseline && +baseline.self_bv === 0 && baseline.observed_at > sat + ' 23:59:59', 'upgrade baseline is timestamped now, not backdated to the earlier cutoff');
  const planBaseline = await one('SELECT * FROM weekly_payout_plan_history');
  check(planBaseline && +planBaseline.activation_bv === 3000 && planBaseline.effective_at === planBaseline.recorded_at
      && planBaseline.effective_at > sat + ' 23:59:59' && +planBaseline.admin_id === 1,
    'upgrade observes an undated green threshold prospectively and records the superadmin');
  await sp.goto(base + '/install/upgrade.php');
  await clickAndNavigate(sp, 'Run Upgrade');
  check(+(await value('SELECT COUNT(*) FROM weekly_payout_bv_baselines WHERE user_id=1')) === 1
      && equal(await one('SELECT * FROM weekly_payout_plan_history'),planBaseline), 'rerunning upgrade does not duplicate or backdate the observations');

  // Historic qualification and income fixtures, entirely in the test DB.
  await db.query("UPDATE plan_settings SET updated_at='2020-01-01 00:00:00' WHERE id=1");
  await db.query("UPDATE users SET created_at='2020-01-01 00:00:00',self_bv=3000,kyc_status='verified',bank_name='Test Bank',bank_account_no='123456',bank_ifsc='TEST0001',bank_holder='Root Holder' WHERE id=1");
  await db.query("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (1,'self',3000,3000,'Dated UI evidence','2020-01-02 00:00:00')");
  const red = await addMember('YSH100002','L',1000), late = await addMember('YSH100003','R',3000);
  await db.query("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (?,'self',1000,1000,'Manual red evidence',?), (?,'self',1000,1000,'Before cutoff',?), (?,'self',2000,3000,'After cutoff',?)",
    [red,within,late,within,late,after]);
  await addIncome(1,1000,old); await addIncome(red,800,old); await addIncome(late,800,old);
  await login(ap, '/admin/login.php', 'username', process.env.YASH_TEST_CMS_ADMIN || 'admin', process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123', 'admin/index.php');
  await login(mp, '/login.php', 'login', process.env.YASH_TEST_MEMBER || 'YSH100001', process.env.YASH_TEST_MEMBER_PASSWORD || 'User@123', 'user/index.php');
  for (const [ctx,role] of [[adminCtx,'CMS admin'],[memberCtx,'member']]) {
    const get = await ctx.request.get(base + '/superadmin/payouts.php', { maxRedirects: 0 });
    const post = await ctx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:'1', confirm_regenerate:'1' }, maxRedirects: 0 });
    const review = await ctx.request.get(base + '/superadmin/payout_delete.php?id=1', { maxRedirects:0 });
    const hide = await ctx.request.post(base + '/superadmin/payout_delete.php', { form: { action:'hide',id:'1',confirm_hide:'1' }, maxRedirects:0 });
    check(get.status() === 302 && post.status() === 302 && review.status() === 302 && hide.status() === 302
        && +(await value('SELECT COUNT(*) FROM payouts')) === 1 && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides')) === 0,
      role + ' cannot review, hide or regenerate a superadmin statement');
  }
  await sp.goto(base + '/superadmin/payouts.php');
  const heldToken = await sp.locator('input[name=_token]').first().inputValue();
  const heldPay = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'paid', id:String(heldPayout), _token:heldToken }, maxRedirects:0 });
  check(heldPay.status() === 302 && await value('SELECT status FROM payouts WHERE id=?',[heldPayout]) === 'pending'
      && +(await value('SELECT wallet_balance FROM users WHERE id=?',[heldMember])) === 400,
    'an unverified legacy weekly hold cannot be paid or debited again after upgrade');
  await sp.reload();
  await clickAndNavigate(sp, '📅 Run Due Reports');
  const run = await one('SELECT * FROM weekly_payout_runs WHERE period_end=?', [sat]);
  check(run && run.statement_id, 'the superadmin can generate the latest completed Saturday');
  const original = +run.statement_id;
  await sp.goto(base + '/superadmin/payouts.php?statement=' + original);
  const reportText = await sp.locator('#payoutStatement').innerText();
  check(reportText.includes(`from Sunday ${shortDate(dateShift(saturday,-6))} - to Saturday ${shortDate(saturday)}`),
    'the detailed statement retains its full Sunday-to-Saturday dates');
  check(reportText.includes('YSH100001') && !reportText.includes('YSH100002') && !reportText.includes('YSH100003'),
    'statement contains the qualified member, not manual-red or post-cutoff qualifiers');
  check(!(await sp.locator('body').innerText()).includes('manual activation alone') && reportText.includes('3000-self-bv'),
    'payout screen hides explanatory copy while retaining cutoff evidence');
  check(+(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='reserved'", [original])) === 1
      && +(await value('SELECT wallet_balance FROM users WHERE id=1')) === 1000
      && +(await value('SELECT COUNT(*) FROM payouts WHERE user_id IN (?,?)', [red,late])) === 0,
    'generation reserves only the qualified member without debiting wallets');
  const form = sp.locator('form').filter({ has: sp.locator('input[value=report_regenerate]') });
  const token = await form.locator('input[name=_token]').inputValue();
  const firstGeneration = await form.locator('input[name=generation]').inputValue();
  const firstVisibility = await form.locator('input[name=visibility]').inputValue();
  check(firstGeneration === '0' && firstVisibility === '0:0', 'initial generation and visibility tokens are present on the regeneration form');
  const badCsrf = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(original), generation:firstGeneration, visibility:firstVisibility, confirm_regenerate:'1', _token:'invalid' }, maxRedirects: 0 });
  check([403,419].includes(badCsrf.status()) && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === 1,
    'invalid CSRF cannot regenerate or release a reservation');
  const noConfirm = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(original), generation:firstGeneration, visibility:firstVisibility, _token:token }, maxRedirects: 0 });
  check(noConfirm.status() === 302 && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 0,
    'a valid-CSRF request still needs explicit regeneration acknowledgement');
  for (const generation of [undefined,'nonsense']) {
    const invalid = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(original),
      ...(generation === undefined ? {} : {generation}), visibility:firstVisibility, confirm_regenerate:'1', _token:token }, maxRedirects:0 });
    check(invalid.status() === 302 && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 0,
      'missing or malformed generation token cannot refresh a statement');
  }
  for (const visibility of [undefined,'bad','1:2']) {
    const invalid = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(original),
      generation:firstGeneration, ...(visibility === undefined ? {} : {visibility}), confirm_regenerate:'1', _token:token }, maxRedirects:0 });
    check(invalid.status() === 302 && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 0,
      'missing or malformed visibility version cannot refresh a statement');
  }
  await sp.reload();
  const beforeConfirm = confirmationDialogs;
  await sp.locator('input[name=confirm_regenerate]').check();
  check(confirmationDialogs === beforeConfirm, 'checking the acknowledgement does not trigger a premature confirmation dialog');
  await clickAndNavigate(sp, 'Regenerate Statement');
  const second = Number(new URL(sp.url()).searchParams.get('statement'));
  const firstHistory = +(await value('SELECT MAX(id) FROM weekly_payout_regenerations WHERE statement_id=?',[original]));
  check(confirmationDialogs === beforeConfirm + 1, 'the actual regeneration submission requests confirmation');
  check(second === original && firstHistory > 0 && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === 1
      && (await sp.locator('#payoutStatement').innerText()).includes('REGENERATED IN PLACE'),
    'unpaid regeneration updates and clearly labels the one existing weekly statement');
  check(+(await value("SELECT COUNT(*) FROM weekly_payout_reservation_archive WHERE statement_id=? AND status='released' AND prior_reservation_status='reserved'",[original])) === 1
      && +(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='reserved'",[original])) === 1
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type IN ('payout','refund')")) === 0,
    'old reservation is audited and replaced without a debit or refund');
  for (const action of ['report_in_process','report_paid','report_release','report_regenerate']) {
    const control = sp.locator('form').filter({has:sp.locator(`input[name=action][value=${action}]`)});
    check(await control.count() === 1 && +(await control.locator('input[name=generation]').inputValue()) === firstHistory
        && await control.locator('input[name=visibility]').inputValue() === firstVisibility,
      action + ' form carries the refreshed generation and visibility tokens');
    const staleAction = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action, id:String(original),
      generation:firstGeneration, visibility:firstVisibility, confirm_release:'1', confirm_regenerate:'1', _token:token }, maxRedirects:0 });
    check(staleAction.status() === 302 && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 1
        && await value('SELECT status FROM weekly_payout_runs WHERE statement_id=?',[original]) === 'unpaid'
        && +(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='reserved'",[original])) === 1,
      action + ' rejects an otherwise valid stale submission');
  }
  // The listing is compact, but keeps full cutoff context and chronological sorting.
  // These empty historical snapshots deliberately cross a year and sort differently
  // by their displayed day numbers. They are removed before the hide rehearsal.
  const sortFixtures = [];
  for (const cutoff of ['2021-12-25', '2022-01-01', '2022-01-08']) {
    const [fixture] = await db.query(`INSERT INTO payout_statements
      (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
      VALUES (NOW(),?,0,0,0,0,0,0,NOW())`, [cutoff]);
    sortFixtures.push(fixture.insertId);
  }
  // A zero date can survive in a legacy database, even if strict mode now
  // prevents new ones. Simulate it only in this disposable connection.
  const previousSqlMode = await value('SELECT @@SESSION.sql_mode');
  try {
    await db.query("SET SESSION sql_mode=''");
    const [invalid] = await db.query(`INSERT INTO payout_statements
      (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
      VALUES (NOW(),'0000-00-00',0,0,0,0,0,0,NOW())`);
    sortFixtures.push(invalid.insertId);
  } finally {
    await db.query('SET SESSION sql_mode=?', [previousSqlMode]);
  }
  await sp.goto(base + '/superadmin/payouts.php');
  const statementsTable = sp.locator('#weeklyStatements table');
  const expectedHeadings = ['ID','Week','Generated','Status','Members','Gross (gen.)','Net (gen.)','Not created (gen.)','Actions'];
  const headings = (await statementsTable.locator('thead th').allTextContents()).map(text => text.trim());
  check(equal(headings, expectedHeadings)
      && await statementsTable.locator('thead th').nth(5).getAttribute('title') === 'Gross at generation'
      && await statementsTable.locator('thead th').nth(6).getAttribute('title') === 'Net at generation'
      && await statementsTable.locator('thead th').nth(7).getAttribute('title') === 'Requests not created at generation',
    'statement table uses short headings while retaining generation-total context');
  const listedRow = statementsTable.locator('tbody tr').filter({has:sp.locator(`a[href="payouts.php?statement=${original}"]`)});
  const listedWeek = listedRow.locator('td').nth(1);
  check((await listedWeek.innerText()) === shortWeek(saturday)
      && await listedWeek.getAttribute('data-order') === sat
      && (await listedWeek.getAttribute('title')).includes('from Sunday'),
    'the Week cell shows short dates with the full label and ISO sorting key');
  const crossYearWeek = statementsTable.locator('tbody tr').filter({
    has:sp.locator(`a[href="payouts.php?statement=${sortFixtures[1]}"]`),
  }).locator('td').nth(1);
  check((await crossYearWeek.innerText()) === '26 Dec 2021 – 01 Jan 2022'
      && await crossYearWeek.getAttribute('data-order') === '2022-01-01',
    'a cross-year week displays both years in the table');
  const invalidWeek = statementsTable.locator('tbody tr').filter({
    has:sp.locator(`a[href="payouts.php?statement=${sortFixtures[3]}"]`),
  }).locator('td').nth(1);
  check((await invalidWeek.innerText()) === 'Legacy: invalid cutoff'
      && await invalidWeek.getAttribute('title') === 'Legacy cutoff (invalid date)',
    'a zero-date legacy cutoff displays an explicit warning');
  const search = sp.locator('#weeklyStatements .dataTables_filter input');
  const unfilteredRows = await statementsTable.locator('tbody tr').count();
  for (const term of ['26 Dec 2021 – 01 Jan 2022', 'from Sunday 26 Dec 2021', 'Saturday 01 Jan 2022']) {
    await search.fill(term);
    await sp.waitForFunction(value => window.jQuery('#weeklyStatements table').DataTable().search() === value, term);
    check(await crossYearWeek.isVisible() && await statementsTable.locator('tbody tr').count() < unfilteredRows,
      'search finds the compact and full week labels: ' + term);
  }
  await search.fill('');
  await sp.waitForFunction(() => window.jQuery('#weeklyStatements table').DataTable().search() === '');
  await statementsTable.locator('thead th').nth(1).click();
  const sortedWeeks = await statementsTable.locator('tbody tr td:nth-child(2)').evaluateAll(cells => cells.map(cell => cell.getAttribute('data-order')));
  check(sortedWeeks.length >= 6 && equal(sortedWeeks, [...sortedWeeks].sort()),
    'ascending Week sort follows ISO cutoffs across months and years, even with a legacy invalid date');
  await statementsTable.locator('thead th').nth(1).click();
  const descendingWeeks = await statementsTable.locator('tbody tr td:nth-child(2)').evaluateAll(cells => cells.map(cell => cell.getAttribute('data-order')));
  check(equal(descendingWeeks, [...sortedWeeks].reverse()), 'descending Week sort follows the cutoff dates');
  for (const width of [390,320]) {
    await sp.setViewportSize({width, height:844});
    check(await listedWeek.isVisible() && await sp.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
      width + 'px statement listing stays inside the phone viewport');
  }
  await sp.setViewportSize({width:1280, height:720});
  await db.query('DELETE FROM payout_statements WHERE id IN (?)', [sortFixtures]);
  // Deletion is a reversible hide after a dependency review, not a financial operation.
  const deleteLink = sp.locator(`#weeklyStatements a[href="payout_delete.php?id=${original}"]`);
  check(await deleteLink.count() === 1, 'the main weekly statement list offers Delete');
  await Promise.all([sp.waitForNavigation({waitUntil:'domcontentloaded'}), deleteLink.click()]);
  const reviewText = await sp.locator('#statementDeleteReview').innerText();
  check(reviewText.includes('only hides') && reviewText.includes('1 current') && reviewText.includes('1 historical')
      && reviewText.includes('1 pending') && reviewText.includes('1 reserved') && reviewText.includes('1 released')
      && reviewText.includes('1,000') && reviewText.includes('Members can still see'),
    'delete review displays current and historical dependencies, outstanding funds and clear retention warnings');
  for (const width of [390,320]) {
    await sp.setViewportSize({width,height:844});
    check(await sp.getByRole('button',{name:'Hide Statement',exact:true}).isVisible()
        && await sp.locator('input[name=confirm_hide]').isVisible()
        && await sp.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
      width + 'px dependency review and hide control fit the phone viewport');
  }
  await sp.setViewportSize({width:1280,height:720});
  const reviewCsrf = await sp.locator('#statementDeleteReview input[name=_token]').inputValue();
  const reviewedToken = await sp.locator('#statementDeleteReview input[name=dependency_token]').inputValue();
  const beforeRefusedHide = await visibilityFinancialState();
  const badHideCsrf = await superCtx.request.post(base + '/superadmin/payout_delete.php', { form: {
    action:'hide', id:String(original), confirm_hide:'1', dependency_token:reviewedToken, _token:'invalid' }, maxRedirects:0 });
  const noHideConfirm = await superCtx.request.post(base + '/superadmin/payout_delete.php', { form: {
    action:'hide', id:String(original), dependency_token:reviewedToken, _token:reviewCsrf }, maxRedirects:0 });
  check([403,419].includes(badHideCsrf.status()) && noHideConfirm.status() === 302
      && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=?',[original])) === 0
      && equal(await visibilityFinancialState(),beforeRefusedHide),
    'hide requires valid CSRF and explicit dependency acknowledgement without changing financial data');
  const liveRow = await one(`SELECT s.id,s.payout_id FROM payout_statement_rows s
    LEFT JOIN weekly_payout_regeneration_rows h ON h.row_id=s.id
    WHERE s.statement_id=? AND s.payout_done=1 AND h.row_id IS NULL`,[original]);
  await db.query('UPDATE payout_statement_rows SET payout_id=NULL WHERE id=?',[liveRow.id]); // simulate an out-of-band broken dependency
  const staleHide = await superCtx.request.post(base + '/superadmin/payout_delete.php', { form: {
    action:'hide', id:String(original), confirm_hide:'1', dependency_token:reviewedToken, _token:reviewCsrf }, maxRedirects:0 });
  await sp.goto(base + '/superadmin/payout_delete.php?id=' + original);
  check(staleHide.status() === 302 && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=?',[original])) === 0
      && (await sp.locator('#statementDeleteReview').innerText()).includes('inconsistent payout links'),
    'changed dependencies reject a stale hide and the refreshed review warns about broken links');
  await db.query('UPDATE payout_statement_rows SET payout_id=? WHERE id=?',[liveRow.payout_id,liveRow.id]);
  await sp.goto(base + '/superadmin/payout_delete.php?id=' + original);
  const approvedHideToken = await sp.locator('input[name=dependency_token]').inputValue();
  const beforeHide = await visibilityFinancialState();
  await sp.locator('input[name=confirm_hide]').check();
  await clickAndNavigate(sp, 'Hide Statement');
  const event = await one('SELECT * FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide=1',[original]);
  check(event && +event.hidden_by === 1 && +JSON.parse(event.dependency_json).reservations.reserved === 1
      && new URL(sp.url()).searchParams.get('hidden') === '1'
      && await sp.locator(`#weeklyStatements a[href="payouts.php?statement=${original}"]`).count() === 1
      && equal(await visibilityFinancialState(),beforeHide),
    'confirmed hide records reviewed dependencies and moves the entry to Hidden Statements without changing its business records');
  const hiddenTable = sp.locator('#weeklyStatements table');
  const hiddenWeek = hiddenTable.locator('tbody tr').filter({
    has:sp.locator(`a[href="payouts.php?statement=${original}"]`),
  }).locator('td').nth(1);
  check(equal((await hiddenTable.locator('thead th').allTextContents()).map(text => text.trim()), expectedHeadings)
      && (await hiddenWeek.innerText()) === shortWeek(saturday)
      && await hiddenWeek.getAttribute('data-order') === sat
      && (await hiddenWeek.getAttribute('title')).includes('from Sunday'),
    'hidden statements use the same short headings, dates and sorting key');
  const badRestoreCsrf = await superCtx.request.post(base + '/superadmin/payout_delete.php', { form: {
    action:'restore',id:String(original),hide_id:String(event.id),_token:'invalid' },maxRedirects:0 });
  check([403,419].includes(badRestoreCsrf.status())
      && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE id=? AND active_hide=1',[event.id])) === 1,
    'restore also requires CSRF and cannot change visibility on a forged request');
  await sp.goto(base + '/superadmin/payouts.php');
  check(await sp.locator(`#weeklyStatements a[href="payouts.php?statement=${original}"]`).count() === 0
      && await sp.locator('#weeklyStatements a[href="payouts.php?hidden=1"]').count() === 1,
    'a hidden statement disappears only from the main weekly statement list');
  await mp.goto(base + '/user/payout-balance.php');
  const memberHiddenList = await mp.locator(`#weekly-statements a[href="receipt.php?statement=${original}"]`).count();
  await mp.goto(base + '/user/receipt.php?statement=' + original);
  check(memberHiddenList === 1 && (await mp.locator('#receipt').innerText()).includes('Earlier payouts on this same statement'),
    'the member can still see the hidden statement and retained regeneration history');
  await sp.goto(base + '/superadmin/payouts.php?statement=' + original);
  const hiddenVersion = await sp.locator('input[name=visibility]').first().inputValue();
  check(hiddenVersion === String(event.id) + ':1' && (await sp.locator('body').innerText()).includes('hidden from the main list')
      && await sp.getByRole('button',{name:'Regenerate Statement',exact:true}).count() === 0,
    'hidden detail remains accessible, warns about active reservations and requires restore before regeneration');
  const preHidePaid = await superCtx.request.post(base + '/superadmin/payouts.php', { form: {
    action:'report_paid',id:String(original),generation:String(firstHistory),visibility:firstVisibility,_token:token },maxRedirects:0 });
  const hiddenRegen = await superCtx.request.post(base + '/superadmin/payouts.php', { form: {
    action:'report_regenerate',id:String(original),generation:String(firstHistory),visibility:hiddenVersion,confirm_regenerate:'1',_token:token },maxRedirects:0 });
  check(preHidePaid.status() === 302 && hiddenRegen.status() === 302
      && equal(await visibilityFinancialState(),beforeHide),
    'a pre-hide Paid form and a forged hidden regeneration cannot settle or replace reservations');
  await clickAndNavigate(sp, '📅 Run Due Reports');
  check(equal(await visibilityFinancialState(),beforeHide)
      && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === 1,
    'automatic page visits and manual catch-up do not recreate the hidden week or reserve new funds');
  await sp.goto(base + '/superadmin/payouts.php?hidden=1');
  await clickAndNavigate(sp, 'Restore');
  const restoredVersion = String(event.id) + ':0';
  check(new URL(sp.url()).searchParams.get('statement') === String(original)
      && await sp.locator('input[name=visibility]').first().inputValue() === restoredVersion
      && (await sp.locator('body').innerText()).includes('Statement visibility history (1)')
      && await sp.getByRole('button',{name:'Regenerate Statement',exact:true}).count() === 1
      && equal(await visibilityFinancialState(),beforeHide),
    'restore returns the same statement to the list and retains an actor/timestamp audit without financial changes');
  await sp.locator('summary').filter({hasText:'Statement visibility history'}).click();
  const reviewedAudit = sp.getByText('Reviewed dependencies at hide',{exact:true});
  await reviewedAudit.click();
  const auditText = await reviewedAudit.locator('..').innerText();
  check(!auditText.includes('Historical review, not a current payment instruction')
      && auditText.includes('1 pending') && auditText.includes('1 reserved') && auditText.includes('1 released')
      && auditText.includes('1,000') && auditText.includes('Qualification evidence'),
    'visibility history exposes the retained dependency review as historical information');
  const oldHiddenAction = await superCtx.request.post(base + '/superadmin/payouts.php', { form: {
    action:'report_in_process',id:String(original),generation:String(firstHistory),visibility:hiddenVersion,_token:token },maxRedirects:0 });
  const oldHideAction = await superCtx.request.post(base + '/superadmin/payout_delete.php', { form: {
    action:'hide',id:String(original),confirm_hide:'1',dependency_token:approvedHideToken,_token:token },maxRedirects:0 });
  check(oldHiddenAction.status() === 302 && oldHideAction.status() === 302
      && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide=1',[original])) === 0
      && equal(await visibilityFinancialState(),beforeHide),
    'pre-restore status forms and pre-hide dependency reviews remain stale after restore');
  await sp.reload();
  await clickAndNavigate(sp, 'Mark In Process');
  check(await sp.getByRole('button', { name:'Regenerate Statement', exact:true }).count() === 0
      && (await sp.locator('body').innerText()).includes('Regeneration unavailable: report In Process.'), 'In Process UI shows why regeneration is unavailable');
  const inProcessToken = await sp.locator('input[name=_token]').first().inputValue();
  await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(second), generation:String(firstHistory), visibility:restoredVersion, confirm_regenerate:'1', _token:inProcessToken }, maxRedirects: 0 });
  check(+(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 1, 'forged in-process regeneration is blocked by the server');
  const unconfirmedRelease = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_release', id:String(second), generation:String(firstHistory), visibility:restoredVersion, _token:inProcessToken }, maxRedirects: 0 });
  check(unconfirmedRelease.status() === 302 && +(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='reserved'",[second])) === 1
      && await value('SELECT status FROM weekly_payout_runs WHERE statement_id=?',[second]) === 'in_process',
    'a release without explicit external-transfer acknowledgement leaves an In Process reservation intact');
  await sp.reload();
  await clickAndNavigate(sp, 'Mark Report Paid');
  const paidId = await value("SELECT payout_id FROM weekly_payout_reservations WHERE statement_id=? AND status='paid'",[second]);
  const paidBefore = await one('SELECT * FROM payouts WHERE id=?',[paidId]);
  check(paidId && +(await value('SELECT wallet_balance FROM users WHERE id=1')) === 0
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type='payout' AND type='debit'")) === 1,
    'Paid settles the one qualified reservation exactly once');
  check(await sp.getByRole('button', { name:'Regenerate Statement', exact:true }).count() === 1, 'a paid statement still offers regeneration');
  await addIncome(1,700,old); // simulate subsequently recorded old income in this disposable fixture
  await sp.locator('input[name=confirm_regenerate]').check();
  await clickAndNavigate(sp, 'Regenerate Statement');
  const third = Number(new URL(sp.url()).searchParams.get('statement'));
  const paidHistory = +(await value('SELECT MAX(id) FROM weekly_payout_regenerations WHERE statement_id=?',[original]));
  check(third === original && paidHistory > firstHistory && equal(await one('SELECT * FROM payouts WHERE id=?',[paidId]), paidBefore)
      && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === 1,
    'paid regeneration changes the same statement and preserves the complete original payment record');
  check(+(await value("SELECT amount FROM weekly_payout_reservations WHERE statement_id=? AND status='reserved'",[third])) === 700
      && +(await value("SELECT COUNT(*) FROM weekly_payout_reservation_archive WHERE payout_id=? AND status='paid'",[paidId])) === 1
      && +(await value('SELECT wallet_balance FROM users WHERE id=1')) === 700,
    'paid regeneration reserves only additional unpaid cutoff income and archives the original payment');
  const csv = await superCtx.request.get(base + '/superadmin/payouts.php?statement=' + third + '&download=1');
  const csvText = await csv.text();
  check(csv.status() === 200 && csvText.includes('CURRENT - REGENERATED IN PLACE') && csvText.includes('Self BV at cutoff')
      && csvText.includes('YSH100001') && !csvText.includes('YSH100002') && !csvText.includes('YSH100003'),
    'CSV identifies the updated statement and exports qualification evidence without red or late members');
  await sp.locator('details summary').filter({hasText:'Regeneration history'}).click();
  check(await sp.getByRole('link',{name:'View previous contents'}).count() === 2,
    'the current statement exposes both prior read-only audit snapshots');
  const historyUrl = '/superadmin/payout_history.php?statement=' + original + '&history=' + paidHistory;
  for (const [ctx,role] of [[guest,'guest'],[adminCtx,'CMS admin'],[memberCtx,'member']]) {
    check((await ctx.request.get(base + historyUrl,{maxRedirects:0})).status() === 302,
      role + ' cannot access the superadmin regeneration audit');
  }
  await sp.goto(base + historyUrl);
  const historyText = await sp.locator('#payoutHistory').innerText();
  check(historyText.includes('Historical audit only') && historyText.includes('Paid:')
      && historyText.includes('In Process:') && historyText.includes('superadmin #1') && historyText.includes('YSH100001'),
    'historical audit retains prior batch timestamps, actor, paid member and a clear no-payment warning');
  const historyCsv = await (await superCtx.request.get(base + historyUrl + '&download=1')).text();
  check(historyCsv.includes('HISTORICAL - NOT A PAYMENT INSTRUCTION') && historyCsv.includes('YSH100001')
      && historyCsv.includes('Payout status at regeneration') && historyCsv.includes('Processed by at regeneration'),
    'historical CSV is explicitly marked as not a payment instruction and includes saved request status');
  await sp.goto(base + '/superadmin/payout_history.php?statement=' + original + '&history=' + firstHistory);
  const oldRow = sp.locator('#payoutHistory tr').filter({hasText:'YSH100001'});
  check((await oldRow.innerText()).includes('Pending') && (await oldRow.innerText()).includes('Reservation: reserved')
      && (await oldRow.innerText()).includes('Unpaid · released'),
    'history displays the original pending request alongside its later released status');
  await sp.goto(base + '/superadmin/payouts.php?statement=' + third);
  for (const width of [390,320]) {
    await sp.setViewportSize({ width, height: 844 });
    const fits = await sp.evaluate(() => document.documentElement.scrollWidth <= innerWidth);
    check(await sp.getByRole('button',{name:'Mark Report Paid',exact:true}).isVisible()
        && await sp.locator('#payoutStatement').isVisible() && fits,
      width + 'px updated statement controls fit the phone viewport');
  }
  await clickAndNavigate(sp, 'Mark Report Paid');
  check(+(await value('SELECT total_withdrawn FROM users WHERE id=1')) === 1700
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type='payout' AND type='debit'")) === 2,
    'paying the updated statement records only the additional 700 once');
  const stale = await superCtx.request.post(base + '/superadmin/payouts.php', { form: { action:'report_regenerate', id:String(original), generation:String(firstHistory), visibility:restoredVersion, confirm_regenerate:'1', _token:token }, maxRedirects: 0 });
  check(stale.status() === 302 && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === 1
      && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 2,
    'a stale duplicate submission cannot change the statement or add another entry');
  const runCsv = await (await superCtx.request.get(base + '/superadmin/payouts.php?run=' + encodeURIComponent(paidBefore.created_at) + '&download=1')).text();
  check(runCsv.includes('not a payment instruction') && runCsv.includes('HISTORICAL - BEFORE REGENERATION'),
    'timestamp-based exports identify earlier requests and warn that they are not bank instructions');
  await mp.goto(base + '/user/payout-balance.php');
  check(await mp.locator(`#weekly-statements a[href="receipt.php?statement=${original}"]`).count() === 1,
    'the member sees only one entry for the regenerated statement');
  await mp.goto(base + '/user/receipt.php?statement=' + original);
  const receiptText = await mp.locator('#receipt').innerText();
  check(receiptText.includes('Regenerated statement') && receiptText.includes('Earlier payouts on this same statement')
      && receiptText.includes(paidBefore.request_no) && receiptText.includes('Paid'),
    'member receipt shows the current amount and retained earlier paid requests');
  await mp.goto(base + '/user/index.php');
  check((await mp.locator('body').innerText()).includes('Latest Weekly Payout Statement')
      && await mp.locator(`a[href="receipt.php?statement=${original}"]`).count() === 1,
    'member dashboard links to the current same-ID statement');
  await mp.goto(base + '/user/payout.php');
  check(await mp.locator(`a[href="receipt.php?statement=${original}"]`).count() === 1,
    'member payout page also lists the statement only once');
  // Isolate the new archived-evidence guard with an otherwise unused member.
  const auditOnly = await addMember('AUDITONLY','R',0);
  await sp.goto(base + '/superadmin/user_delete.php?id=' + auditOnly);
  check((await sp.locator('body').innerText()).includes('about to permanently delete this member'),
    'an otherwise unused test member is initially deletable');
  await db.query(`INSERT INTO weekly_payout_regeneration_qualifications
    (regeneration_id,statement_id,user_id,self_bv,observed_at,observation_source,bv_log_id,green_threshold,threshold_source,qualification_rule)
    VALUES (?,?,?,3000,?,'bv-log',NULL,3000,'test','3000-self-bv')`,[paidHistory,original,auditOnly,within]);
  await sp.reload();
  check((await sp.locator('body').innerText()).includes('This member CANNOT be deleted')
      && (await sp.locator('body').innerText()).includes('business history'),
    'archived qualification evidence alone blocks member deletion');
  const deleteAttempt = await superCtx.request.post(base + '/superadmin/user_delete.php', { form: {action:'delete',id:String(auditOnly),_token:token}, maxRedirects:0 });
  check(deleteAttempt.status() === 302 && +(await value('SELECT COUNT(*) FROM users WHERE id=?',[auditOnly])) === 1,
    'a forged deletion cannot remove a member referenced by archived evidence');
  const beforeWipe = await financialState();
  const wipe = await superCtx.request.post(base + '/superadmin/bulk_members.php', { form: {action:'wipe',_token:token}, maxRedirects:0 });
  check(wipe.status() === 302 && equal(await financialState(),beforeWipe)
      && +(await value('SELECT COUNT(*) FROM weekly_payout_regeneration_qualifications WHERE user_id=?',[auditOnly])) === 1,
    'network wipe is refused without erasing statement or archived qualification history');
  // Simulate a second pre-existing legacy snapshot for the same Saturday;
  // it is historical even though it was not the direct regeneration source.
  const [otherInsert] = await db.query(`INSERT INTO payout_statements
    (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
    VALUES (NOW(),?,0,0,0,0,0,1,NOW())`,[sat]);
  const otherLegacy = otherInsert.insertId;
  await db.query(`INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,gross,payout_done,reason)
    VALUES (?,1,'YSH100001','Legacy duplicate','9876543210',100,0,'No payout created')`,[otherLegacy]);
  await sp.goto(base + '/superadmin/payouts.php?statement=' + otherLegacy);
  const otherCsv = await (await superCtx.request.get(base + '/superadmin/payouts.php?statement=' + otherLegacy + '&download=1')).text();
  check((await sp.locator('#payoutStatement').innerText()).includes('HISTORICAL / SUPERSEDED') && otherCsv.includes('SUPERSEDED - HISTORICAL'),
    'another legacy snapshot for the same week is historical in both the screen and CSV');
  const [broken] = await db.query(`INSERT INTO payout_statement_rows
    (statement_id,user_id,username,full_name,mobile,gross,payout_done,payout_id)
    VALUES (?,1,'YSH100001','Broken test link','9876543210',100,1,NULL)`,[otherLegacy]);
  await sp.goto(base + '/superadmin/payouts.php?statement=' + original);
  const beforeBroken = await financialState();
  await sp.locator('input[name=confirm_regenerate]').check();
  await clickAndNavigate(sp, 'Regenerate Statement');
  check((await sp.locator('body').innerText()).includes('inconsistent payout records')
      && equal(await financialState(),beforeBroken)
      && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[original])) === 2,
    'a broken payout link on another statement warns the superadmin and leaves all financial records unchanged');
  await db.query('DELETE FROM payout_statement_rows WHERE id=?',[broken.insertId]);
  const [ambiguous] = await db.query(`INSERT INTO payout_statements
    (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
    VALUES (NOW(),?,0,0,0,0,0,0,NOW())`,[day(dateShift(saturday,-5))]);
  await sp.goto(base + '/superadmin/payouts.php?statement=' + ambiguous.insertId);
  check((await sp.locator('body').innerText()).includes('Regeneration unavailable: invalid historical cutoff.')
      && (await sp.locator('#payoutStatement').innerText()).includes('not a Saturday')
      && await sp.getByRole('button',{name:'Regenerate Statement',exact:true}).count() === 0,
    'an arbitrary legacy cutoff is clearly labelled and cannot be silently regenerated as a Saturday');
  await mp.goto(base + '/user/receipt.php?statement=' + otherLegacy);
  check((await mp.locator('#receipt').innerText()).includes('Historical / superseded'), 'member receipt also marks the other legacy snapshot historical');
  const redCtx = await newContext(), redPage = await redCtx.newPage();
  await login(redPage, '/login.php', 'login', 'YSH100002', process.env.YASH_TEST_MEMBER_PASSWORD || 'User@123', 'user/index.php');
  const foreign = await redCtx.request.get(base + '/user/receipt.php?statement=' + third, { maxRedirects: 0 });
  check(foreign.status() === 302 && !(await foreign.text()).includes('Root Holder'), 'an excluded member cannot access another member’s receipt');
  const noJsCtx = await newContext({ javaScriptEnabled:false, viewport:{width:390,height:844} });
  const noJsLogin = await postLoginWithoutFollowing(noJsCtx);
  const noJs = await noJsCtx.newPage();
  await noJs.goto(base + '/superadmin/payouts.php');
  const legacyWeek = noJs.locator('#weeklyStatements tbody tr').filter({
    has:noJs.locator(`a[href="payouts.php?statement=${ambiguous.insertId}"]`),
  }).locator('td').nth(1);
  check((await legacyWeek.innerText()) === 'Legacy cutoff ' + shortDate(dateShift(saturday,-5)) + ' (not Sat)'
      && (await legacyWeek.getAttribute('title')).includes('not a Saturday'),
    'the no-JavaScript listing visibly warns about a legacy cutoff instead of inventing a week');
  await noJs.goto(base + '/superadmin/payout_delete.php?id=' + ambiguous.insertId);
  const beforeNoJsHide = await visibilityFinancialState();
  check(noJsLogin.status() === 302 && await noJs.locator('input[name=confirm_hide]').count() === 1
      && await noJs.getByRole('button',{name:'Hide Statement',exact:true}).count() === 1
      && (await noJs.locator('#statementDeleteReview').innerText()).includes('not a completed Saturday'),
    'no-JavaScript review warns about an ambiguous legacy cutoff and offers the hide acknowledgement');
  await noJs.locator('input[name=confirm_hide]').check();
  await clickAndNavigate(noJs, 'Hide Statement');
  check(+(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide=1',[ambiguous.insertId])) === 1
      && equal(await visibilityFinancialState(),beforeNoJsHide),
    'confirmed no-JavaScript hide leaves the legacy statement and financial records intact');
  const hiddenLegacyWeek = noJs.locator('#weeklyStatements tbody tr').filter({
    has:noJs.locator(`a[href="payouts.php?statement=${ambiguous.insertId}"]`),
  }).locator('td').nth(1);
  check((await hiddenLegacyWeek.innerText()) === 'Legacy cutoff ' + shortDate(dateShift(saturday,-5)) + ' (not Sat)',
    'the hidden no-JavaScript listing also displays the legacy cutoff warning');
  await clickAndNavigate(noJs, 'Restore');
  check(+(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=? AND active_hide IS NULL',[ambiguous.insertId])) === 1
      && equal(await visibilityFinancialState(),beforeNoJsHide),
    'a hidden legacy statement can be restored without JavaScript or financial changes');
  await noJs.goto(base + '/superadmin/payouts.php?statement=' + third);
  check(noJsLogin.status() === 302 && await noJs.locator('input[name=confirm_regenerate]').count() === 1
      && await noJs.getByRole('button',{name:'Regenerate Statement',exact:true}).count() === 1,
    'regeneration acknowledgement and submit control are available without JavaScript');
  const beforeNoJsCount = +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat]));
  await noJs.locator('input[name=confirm_regenerate]').check();
  await clickAndNavigate(noJs, 'Regenerate Statement');
  const noJsRevision = Number(new URL(noJs.url()).searchParams.get('statement'));
  check(noJsRevision === original && +(await value('SELECT COUNT(*) FROM payout_statements WHERE period_date=?',[sat])) === beforeNoJsCount
      && +(await value('SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=?',[noJsRevision])) === 0
      && +(await value('SELECT total_withdrawn FROM users WHERE id=1')) === 1700,
    'confirmed no-JavaScript regeneration updates the same statement without duplicating paid income');
  await mp.goto(base + '/user/payout-balance.php');
  check(await mp.locator(`#weekly-statements a[href="receipt.php?statement=${original}"]`).count() === 1
      && (await mp.locator('#weekly-statements').innerText()).includes('Earlier historical payout'),
    'when no current amount remains, the member still sees one historical entry and its paid status');
  await mp.goto(base + '/user/receipt.php?statement=' + original);
  const emptyReceiptText = await mp.locator('#receipt').innerText();
  check(emptyReceiptText.includes('Earlier historical payout') && emptyReceiptText.includes('Paid')
      && emptyReceiptText.includes(paidBefore.request_no),
    'receipt retains paid history when regeneration leaves no current member row');
  await addIncome(1,600,old);
  await noJs.locator('input[name=confirm_regenerate]').check();
  await clickAndNavigate(noJs, 'Regenerate Statement');
  const releaseRevision = Number(new URL(noJs.url()).searchParams.get('statement'));
  await clickAndNavigate(noJs, 'Mark In Process');
  await noJs.locator('input[name=confirm_release]').check();
  await clickAndNavigate(noJs, 'Release Reservations (Unpaid)');
  check(+(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='released'",[releaseRevision])) === 1
      && +(await value('SELECT wallet_balance FROM users WHERE id=1')) === 600
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type='refund'")) === 0
      && equal(await one('SELECT * FROM payouts WHERE id=?',[paidId]),paidBefore),
    'acknowledged no-JavaScript release leaves paid history intact and creates no debit or refund');
  const beforePlan = await financialState();
  await sp.goto(base + '/superadmin/plan.php');
  await sp.locator('input[name=activation_bv]').fill('4500');
  await clickAndNavigate(sp, '💾 Save Plan Settings');
  const history = await rows('SELECT * FROM weekly_payout_plan_history ORDER BY effective_at,id');
  check(history.length === 2 && +history[0].activation_bv === 3000 && +history[1].activation_bv === 4500,
    'plan save records the previous and new green thresholds with effective timestamps');
  check(equal(await financialState(),beforePlan), 'saving the plan and its threshold history does not recalculate or rewrite financial records');
  // In this disposable DB only, simulate an older broken install with no
  // plan row/history and verify the upgrader uses APP_TIMEZONE to create it.
  const beforeMissingPlanUpgrade = await financialState();
  await db.query('DELETE FROM weekly_payout_plan_history');
  await db.query('DELETE FROM plan_settings WHERE id=1');
  await sp.goto(base + '/install/upgrade.php');
  await clickAndNavigate(sp, 'Run Upgrade');
  const createdPlan = await one('SELECT * FROM plan_settings WHERE id=1');
  const createdHistory = await one('SELECT * FROM weekly_payout_plan_history');
  const appClock = createdPlan ? Date.parse(createdPlan.updated_at.replace(' ','T') + 'Z') : NaN;
  check(createdPlan && createdHistory && +createdPlan.activation_bv === 3000 && createdHistory.effective_at === createdPlan.updated_at
      && Math.abs(appClock - (Date.now() + 330 * 60 * 1000)) < 60000,
    'upgrade creates a missing plan and its evidence using the application clock, not the DB timezone');
  check(equal(await financialState(),beforeMissingPlanUpgrade), 'repairing a missing plan does not alter existing payments or ledgers');
  check(pageErrors.length === 0, 'tested pages produce no JavaScript errors');
  console.log(`OK: weekly payout UI/security/upgrade (${checks} checks)`);
} finally {
  if (browser) await browser.close();
  if (markerInstalled) await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'", [oldSiteName]);
  await db.end();
}
