/*
 * Reward-delivery and team UI/security integration test. DESTRUCTIVE: only
 * run against a disposable seeded yash_test_* DB and separate loopback site.
 * Requires mysql2, playwright-core and a Chromium executable (or
 * @sparticuz/chromium). A superadmin visit can generate weekly reports.
 * See README for the safety flags and optional credential overrides.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const dbName = process.env.YASH_TEST_DB || '';
const base = process.env.YASH_TEST_BASE_URL || '';
const parsed = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(dbName) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !parsed || !['127.0.0.1', 'localhost', '[::1]'].includes(parsed.hostname)) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback URL and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '', database: dbName });
const suffix = randomBytes(4).toString('hex');
const prefix = 'T' + suffix;
let browser, checks = 0, hiddenTable = false, partialEnum = false, restoreMember, rewardId;
const userIds = [], rewardIds = [];
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function snapshot() {
  return JSON.stringify([
    await rows('SELECT id,self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'), await rows('SELECT * FROM payout_statements ORDER BY id'),
    await rows('SELECT * FROM payout_statement_rows ORDER BY id'), await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'),
    await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'), await rows('SELECT * FROM points_logs ORDER BY id'),
    await rows('SELECT * FROM plan_settings ORDER BY id'),
  ]);
}
async function login(page, loginPath, loginField, username, password, destination) {
  await page.goto(base + loginPath);
  await page.locator(`[name=${loginField}]`).fill(username);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function insertUser(username, name, sponsorId, parent, leg, points, password) {
  const [result] = await db.query("INSERT INTO users (username,password,full_name,mobile,sponsor_id,placement_id,leg,path,depth,reward_points,status,created_at) VALUES (?,?,?,?,?,?,?,'/',?,?,'active',NOW())",
    [username, password, name, '9876543210', sponsorId, parent.id, leg, Number(parent.depth) + 1, points]);
  userIds.push(result.insertId);
  const path = parent.path + result.insertId + '/';
  await db.query('UPDATE users SET path=? WHERE id=?', [path, result.insertId]);
  return { id: result.insertId, path, depth: Number(parent.depth) + 1, username };
}
async function createReward(points, title, status = 'active') {
  const [result] = await db.query("INSERT INTO award_rewards (points,reward_title,reward_type,amount,status,sort_order,created_at) VALUES (?,?,'item',0,?,0,NOW())", [points, title, status]);
  rewardIds.push(result.insertId); return result.insertId;
}
const memberIds = page => page.locator('[data-team-member]').evaluateAll(els => els.map(el => Number(el.dataset.teamMember)).sort((a, b) => a - b));
const sorted = values => values.map(Number).sort((a, b) => a - b);
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const deliveryRow = (page, user, reward) => page.locator(`[data-delivery-user="${user}"][data-delivery-reward="${reward}"]`);
async function submitButton(page, button) {
  await Promise.all([page.waitForNavigation(), button.click()]);
}

try {
  const memberName = process.env.YASH_TEST_MEMBER || 'YSH100002';
  const member = await one('SELECT id,username,password,path,depth,reward_points FROM users WHERE username=?', [memberName]);
  const root = await one('SELECT id,path,depth FROM users WHERE placement_id IS NULL ORDER BY id LIMIT 1');
  const left = await one("SELECT id,path,depth FROM users WHERE placement_id=? AND leg='L'", [member?.id]);
  const right = await one("SELECT id,path,depth FROM users WHERE placement_id=? AND leg='R'", [member?.id]);
  const leftChild = left && await one("SELECT id,path,depth FROM users WHERE placement_id=? AND leg='L'", [left.id]);
  if (!member || !root || !left || !right || !leftChild || Number(member.reward_points) < 1
      || await one("SELECT id FROM users WHERE placement_id=? AND leg='R'", [root.id])
      || await one("SELECT id FROM users WHERE placement_id=? AND leg='R'", [leftChild.id])
      || await one("SELECT id FROM users WHERE placement_id=? AND leg='L'", [right.id])) {
    throw new Error('Test needs the documented demo tree with available fixture positions and positive member points.');
  }
  const points = Number(member.reward_points);
  const deepLeft = await insertUser(prefix + 'L', 'Left branch fixture ' + suffix, root.id, leftChild, 'R', 0, member.password);
  const deepRight = await insertUser(prefix + 'R', 'Right branch fixture ' + suffix, root.id, right, 'L', 0, member.password);
  const outside = await insertUser(prefix + 'D', 'Direct outside fixture ' + suffix, member.id, root, 'R', points, member.password);
  const title = 'Delivery ' + suffix + ' <img src=x onerror=alert(1)>';
  rewardId = await createReward(points, title);
  const future = await createReward(points + 1, 'Future ' + suffix);
  const inactive = await createReward(points, 'Inactive ' + suffix, 'inactive');
  const launch = process.env.YASH_TEST_CHROMIUM
    ? { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] }
    : { executablePath: await (await import('@sparticuz/chromium')).default.executablePath(), args: (await import('@sparticuz/chromium')).default.args };
  browser = await playwright.launch({ ...launch, headless: true });
  const mc = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const oc = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
  const sc = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const ac = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const anon = await browser.newContext({ serviceWorkers: 'block' });
  const mp = await mc.newPage(), op = await oc.newPage(), sp = await sc.newPage(), ap = await ac.newPage();
  const errors = [];
  for (const p of [mp, op, sp, ap]) p.on('pageerror', err => errors.push(err.message));
  sp.on('dialog', dialog => dialog.accept());
  await login(mp, '/login.php', 'login', memberName, process.env.YASH_TEST_MEMBER_PASSWORD || memberName, 'user/index.php');
  check((await mp.locator(`[data-reward="${rewardId}"]`).innerText()).includes(title), 'test reward proves the site uses the selected disposable database');
  await login(op, '/login.php', 'login', outside.username, process.env.YASH_TEST_MEMBER_PASSWORD || memberName, 'user/index.php');
  await login(ap, '/admin/login.php', 'username', process.env.YASH_TEST_CMS_ADMIN || 'admin', process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123', 'admin/index.php');
  await login(sp, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  // The initial superadmin visit can generate a report only in this disposable DB.
  const savedPlan = await one('SELECT sponsor_percent,car_fund_points,car_fund_amount FROM plan_settings WHERE id=1');
  const savedTour = await rows("SELECT skey,svalue FROM settings WHERE skey IN ('dashboard_tour_points','dashboard_tour_amount') ORDER BY skey");
  await sp.goto(base + '/superadmin/plan.php');
  const planText = await sp.locator('body').innerText();
  check(!planText.includes('Legacy Car Fund and Tour settings')
    && await sp.locator('[name=car_fund_points],[name=car_fund_amount],[name=dashboard_tour_points],[name=dashboard_tour_amount]').count() === 0,
    'MLM Plan Settings no longer displays the legacy Car Fund and Tour controls');
  const planToken = await sp.locator('input[name=_token]').first().inputValue();
  const changedSponsor = (Number(savedPlan.sponsor_percent) + 1).toFixed(2);
  let planResponse = await sc.request.post(base + '/superadmin/plan.php', { form: { _token: planToken, tab: 'main',
    sponsor_percent: changedSponsor, car_fund_points: '999', car_fund_amount: '12345', dashboard_tour_points: '987', dashboard_tour_amount: '54321'
  }, maxRedirects: 0 });
  const afterPlan = await one('SELECT sponsor_percent,car_fund_points,car_fund_amount FROM plan_settings WHERE id=1');
  check(planResponse.status() === 302 && Number(afterPlan.sponsor_percent) === Number(changedSponsor)
    && Number(afterPlan.car_fund_points) === Number(savedPlan.car_fund_points)
    && Number(afterPlan.car_fund_amount) === Number(savedPlan.car_fund_amount)
    && equal(await rows("SELECT skey,svalue FROM settings WHERE skey IN ('dashboard_tour_points','dashboard_tour_amount') ORDER BY skey"), savedTour),
    'other plan settings remain editable while forged legacy fields cannot overwrite saved values');
  planResponse = await sc.request.post(base + '/superadmin/plan.php', { form: { _token: planToken, tab: 'main',
    sponsor_percent: String(savedPlan.sponsor_percent) }, maxRedirects: 0 });
  check(planResponse.status() === 302 && Number((await one('SELECT sponsor_percent FROM plan_settings WHERE id=1')).sponsor_percent) === Number(savedPlan.sponsor_percent),
    'the ordinary plan setting can be restored independently of the hidden legacy values');
  const before = await snapshot();

  const allExpected = sorted((await rows('SELECT id FROM users WHERE id<>? AND path LIKE ?', [member.id, member.path + '%'])).map(r => r.id));
  const leftExpected = sorted((await rows('SELECT id FROM users WHERE path LIKE ?', [left.path + '%'])).map(r => r.id));
  const rightExpected = sorted((await rows('SELECT id FROM users WHERE path LIKE ?', [right.path + '%'])).map(r => r.id));
  const directExpected = sorted((await rows('SELECT id FROM users WHERE sponsor_id=? AND id<>?', [member.id, member.id])).map(r => r.id));
  await mp.goto(base + '/user/team.php');
  check(equal(await memberIds(mp), allExpected) && !(await memberIds(mp)).includes(outside.id), 'All defaults to the placement downline, not the whole site or external directs');
  check(equal(await mp.locator('.team-filter-buttons a').allTextContents(), ['All','Left','Right','Direct'])
    && await mp.locator('.team-filter-buttons a[aria-current=page]').innerText() === 'All', 'all four native team buttons are present and the selected view is identified');
  await mp.getByRole('navigation', { name: 'Team filters' }).getByRole('link', { name: 'Left', exact: true }).click();
  check(equal(await memberIds(mp), leftExpected) && (await mp.locator(`[data-team-member="${deepLeft.id}"] td`).nth(2).innerText()) === 'Left',
    'Left includes the entire left subtree, even descendants placed on their immediate parent’s right');
  await mp.getByRole('navigation', { name: 'Team filters' }).getByRole('link', { name: 'Right', exact: true }).click();
  check(equal(await memberIds(mp), rightExpected) && (await mp.locator(`[data-team-member="${deepRight.id}"] td`).nth(2).innerText()) === 'Right',
    'Right includes the entire right subtree, even descendants placed on their immediate parent’s left');
  await mp.getByRole('navigation', { name: 'Team filters' }).getByRole('link', { name: 'Direct', exact: true }).click();
  check(equal(await memberIds(mp), directExpected) && (await mp.locator(`[data-team-member="${outside.id}"] td`).nth(2).innerText()) === 'Outside downline',
    'Direct uses sponsor ID and includes personal directs placed outside the downline');
  await mp.locator('#team-search').fill(outside.username);
  await Promise.all([mp.waitForNavigation(), mp.locator('.filter-form button[type=submit]').click()]);
  check(equal(await memberIds(mp), [outside.id]) && new URL(mp.url()).searchParams.get('type') === 'direct', 'page-specific team search retains the selected filter');
  await mp.goto(base + '/user/team.php?type=downline');
  check(equal(await memberIds(mp), allExpected), 'legacy Downline links still show All');
  const noJs = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 320, height: 800 } });
  await noJs.addCookies(await mc.cookies());
  const noJsPage = await noJs.newPage();
  await noJsPage.goto(base + '/user/team.php?type=left');
  check(equal(await memberIds(noJsPage), leftExpected) && await noJsPage.locator('.team-filter-buttons a').count() === 4,
    'team filtering works without JavaScript');

  let response = await anon.request.get(base + '/superadmin/reward_deliveries.php', { maxRedirects: 0 });
  check(response.status() === 302 && response.headers().location.includes('login.php'), 'anonymous users cannot view reward delivery administration');
  const attack = { action: 'set_delivery', user_id: String(member.id), reward_id: String(rewardId), delivery_status: 'delivered' };
  for (const [context, name] of [[mc, 'member'], [ac, 'CMS admin']]) {
    for (const status of ['delivered', 'in_process', 'not_delivered']) {
      response = await context.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, delivery_status: status }, maxRedirects: 0 });
      check(response.status() === 302 && response.headers().location.includes('login.php'), name + ' cannot set reward delivery to ' + status);
    }
  }
  check(Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 0,
    'unauthorized requests created no delivery history');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  const csrf = await sp.locator('input[name=_token]').first().inputValue();
  const unusedTitle = 'Unused item ' + suffix;
  const unusedForm = { _token: csrf, action: 'save', points: '1', reward_title: unusedTitle, reward_type: 'item',
    amount: '', description: '', status: 'active', sort_order: '0' };
  response = await sc.request.post(base + '/superadmin/rewards.php', { form: unusedForm, maxRedirects: 0 });
  const unused = await one('SELECT id,amount FROM award_rewards WHERE reward_title=?', [unusedTitle]);
  if (unused) rewardIds.push(unused.id);
  check(response.status() === 302 && unused && Number(unused.amount) === 0, 'an unused item reward can still be created with an empty cash amount');
  response = await sc.request.post(base + '/superadmin/rewards.php?edit=' + unused.id,
    { form: { ...unusedForm, reward_title: unusedTitle + ' edited' }, maxRedirects: 0 });
  check(response.status() === 302 && (await one('SELECT reward_title FROM award_rewards WHERE id=?', [unused.id])).reward_title === unusedTitle + ' edited',
    'a reward without history can still be edited');
  await sc.request.post(base + '/superadmin/rewards.php', { form: { _token: csrf, action: 'delete', id: String(unused.id) }, maxRedirects: 0 });
  check(!(await one('SELECT id FROM award_rewards WHERE id=?', [unused.id])), 'a reward without history can still be deleted');
  check((await deliveryRow(sp, member.id, rewardId).innerText()).includes('Not delivered')
    && (await deliveryRow(sp, outside.id, rewardId).innerText()).includes('Not delivered'), 'superadmin sees eligible members and unconfirmed rewards');
  check(!(await sp.locator('body').innerText()).includes('Eligibility uses saved matching points and active reward thresholds.')
    && !(await sp.locator('body').innerText()).includes('Marking delivery records a confirmation only; it does not credit a wallet or make a payment.'),
    'the specified eligibility and payment paragraph is removed');
  const initialActions = deliveryRow(sp, member.id, rewardId);
  check(await initialActions.locator('button[name=delivery_status]').count() === 3
    && await initialActions.locator('button[value=not_delivered]').isDisabled()
    && await initialActions.locator('button[value=delivered]').isEnabled()
    && await initialActions.locator('button[value=in_process]').isEnabled(),
    'each eligible reward offers delivered, in process and not delivered actions and identifies the current state');
  check(await sp.locator(`[data-delivery-reward="${future}"], [data-delivery-reward="${inactive}"]`).count() === 0,
    'future and inactive rewards are excluded from the eligible list');
  check(await deliveryRow(sp, member.id, rewardId).locator('img').count() === 0
    && (await deliveryRow(sp, member.id, rewardId).innerText()).includes(title), 'reward names are escaped in the superadmin list');
  response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, delivery_status: 'in_process', _token: 'invalid' }, maxRedirects: 0 });
  check([403, 419].includes(response.status()) && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 0,
    'invalid CSRF cannot put a reward in process');
  for (const status of ['delivered','in_process']) {
    response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, delivery_status: status, reward_id: String(future), _token: csrf }, maxRedirects: 0 });
    check(response.status() === 302 && !(await one('SELECT user_id FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id, future])),
      'a forged request cannot mark an unreached reward ' + status);
  }
  await submitButton(sp, deliveryRow(sp, member.id, rewardId).locator('button[value=in_process]'));
  check((await deliveryRow(sp, member.id, rewardId).locator('.badge-warning').innerText()) === 'In process'
    && await deliveryRow(sp, member.id, rewardId).locator('button[value=in_process]').isDisabled()
    && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'in_process',
    'superadmin can mark an eligible reward in process and sees its current status');
  await mp.goto(base + '/user/index.php'); await op.reload();
  const card = mp.locator(`[data-reward="${rewardId}"]`), otherCard = op.locator(`[data-reward="${rewardId}"]`);
  check(await card.getAttribute('data-delivery-status') === 'in_process' && (await card.innerText()).includes('In process')
    && await card.evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(255, 243, 214)',
    'in-process rewards appear amber with an explicit label on the member dashboard');
  check(await otherCard.getAttribute('data-delivery-status') === 'not_delivered' && (await otherCard.innerText()).includes('Not delivered')
    && await otherCard.evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(251, 228, 226)', 'another member’s same reward remains red and unconfirmed');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId + '&status=in_process');
  check(await deliveryRow(sp, member.id, rewardId).count() === 1 && await deliveryRow(sp, outside.id, rewardId).count() === 0
    && await sp.locator('#delivery-status').inputValue() === 'in_process', 'the eligible list filters in-process rewards');
  await sp.goto(base + '/superadmin/reward_deliveries.php?view=history&status=in_process&q=' + encodeURIComponent(title));
  check(await sp.locator('[data-delivery-event]').count() === 1
    && (await sp.locator('[data-delivery-event] .badge').first().innerText()) === 'In process'
    && await sp.locator('#delivery-status').inputValue() === 'in_process', 'history filters and labels in-process events correctly');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  await submitButton(sp, deliveryRow(sp, member.id, rewardId).locator('button[value=delivered]'));
  check((await deliveryRow(sp, member.id, rewardId).innerText()).includes('Delivered')
    && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'delivered',
    'superadmin can mark an in-process reward delivered');
  await mp.reload();
  check(await card.getAttribute('data-delivery-status') === 'delivered' && (await card.innerText()).includes('Delivered')
    && await card.evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(221, 243, 226)', 'delivered reward appears green with an explicit status');
  check(await mp.locator('#rewards-list-title').innerText() === 'Rewards'
    && !(await mp.locator('.md-rewards-panel').innerText()).includes('payment or delivery is not confirmed')
    && (await mp.locator('.md-profile-grid').innerText()).includes('Member ID\n' + memberName)
    && await mp.locator('.member-dashboard > section').first().locator('h1').innerText() === 'Member information',
    'dashboard starts with member information and has the requested Rewards heading and text');
  response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, _token: csrf }, maxRedirects: 0 });
  check(response.status() === 302 && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 2,
    'repeated delivered submissions do not duplicate history');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId + '&status=delivered');
  check(await deliveryRow(sp, member.id, rewardId).count() === 1 && await deliveryRow(sp, outside.id, rewardId).count() === 0,
    'delivery status filter identifies confirmed members');

  response = await sc.request.post(base + '/superadmin/rewards.php?edit=' + rewardId, { form: {
    _token: csrf, action: 'save', points: String(points), reward_title: title + ' changed', reward_type: 'item', amount: '0', description: '', sort_order: '0', status: 'active'
  }, maxRedirects: 0 });
  check(response.status() === 200 && (await one('SELECT reward_title FROM award_rewards WHERE id=?', [rewardId])).reward_title === title,
    'a reward with delivery history cannot be redefined');
  await sc.request.post(base + '/superadmin/rewards.php', { form: { _token: csrf, action: 'delete', id: String(rewardId) }, maxRedirects: 0 });
  check(!!(await one('SELECT id FROM award_rewards WHERE id=?', [rewardId])), 'a reward with delivery history cannot be deleted');

  const unchangedIdentity = { _token: csrf, action: 'save', points: String(points), reward_title: title,
    reward_type: 'item', amount: '0', description: 'Delivery fixture', sort_order: '4' };
  response = await sc.request.post(base + '/superadmin/rewards.php?edit=' + rewardId,
    { form: { ...unchangedIdentity, status: 'inactive' }, maxRedirects: 0 });
  check(response.status() === 302 && (await one('SELECT status FROM award_rewards WHERE id=?', [rewardId])).status === 'inactive',
    'a reward with history may still be made inactive without changing its identity');
  restoreMember = { id: member.id, points };
  await db.query('UPDATE users SET reward_points=0 WHERE id=?', [member.id]);
  await sp.goto(base + '/superadmin/reward_deliveries.php?view=history&q=' + encodeURIComponent(title));
  const historyRow = sp.locator('[data-delivery-event]').first();
  check((await historyRow.innerText()).includes(memberName) && (await historyRow.innerText()).includes('superadmin')
    && await historyRow.locator('button[value=in_process]').count() === 1
    && await historyRow.locator('button[value=not_delivered]').count() === 1,
    'history retains the member, reward and actor and offers corrections after eligibility changes');
  await submitButton(sp, historyRow.locator('button[value=in_process]'));
  check((await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'in_process'
    && (await historyRow.locator('.badge').innerText()) === 'In process'
    && await historyRow.locator('button[value=not_delivered]').count() === 1,
    'a delivery can be corrected to in process in history even after eligibility changes');
  await submitButton(sp, historyRow.locator('button[value=not_delivered]'));
  check((await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'not_delivered'
    && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 4,
    'correcting in process to not delivered preserves all earlier history');
  for (const status of ['delivered','in_process']) {
    response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, delivery_status: status, _token: csrf }, maxRedirects: 0 });
    check(response.status() === 302 && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'not_delivered'
      && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 4,
      'a no-longer-eligible reward cannot be newly marked ' + status);
  }
  response = await sc.request.post(base + '/superadmin/rewards.php?edit=' + rewardId,
    { form: { ...unchangedIdentity, status: 'active' }, maxRedirects: 0 });
  check(response.status() === 302 && (await one('SELECT status FROM award_rewards WHERE id=?', [rewardId])).status === 'active',
    'a recorded reward can be reactivated without rewriting its history');
  await db.query('UPDATE users SET reward_points=? WHERE id=?', [points,member.id]); restoreMember = null;
  await mp.reload();
  check(await card.getAttribute('data-delivery-status') === 'not_delivered'
    && await card.evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(251, 228, 226)', 'corrected delivery returns to red on the member dashboard');

  const statusColumn = await one("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reward_delivery_status' AND COLUMN_NAME='status'");
  if (statusColumn?.COLUMN_TYPE.toLowerCase() !== "enum('not_delivered','delivered','in_process')"
      || Number((await one("SELECT COUNT(*) n FROM reward_delivery_status WHERE status='in_process' OR status='' ")).n) !== 0) {
    throw new Error('Refusing to narrow a custom status column or one containing in-process or invalid records.');
  }
  const beforePartial = JSON.stringify([await rows('SELECT * FROM reward_delivery_status ORDER BY user_id,reward_id'),
    await rows('SELECT * FROM reward_delivery_events ORDER BY id')]);
  await db.query("ALTER TABLE reward_delivery_status MODIFY status ENUM('not_delivered','delivered') NOT NULL"); partialEnum = true;
  await mp.reload();
  check(await card.getAttribute('data-delivery-status') === 'unavailable' && (await card.innerText()).includes('Status unavailable'),
    'a partially upgraded enum is displayed as unavailable instead of a false state');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  check((await sp.locator('.alert-warning').innerText()).includes('1.8.58')
    && await deliveryRow(sp, member.id, rewardId).locator('button').count() === 0,
    'a partially upgraded enum disables delivery actions and points to the migration guide');
  response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, delivery_status: 'in_process', _token: csrf }, maxRedirects: 0 });
  check(response.status() === 302 && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 4,
    'a forged in-process update fails closed while the enum upgrade is incomplete');
  await db.query("ALTER TABLE reward_delivery_status MODIFY status ENUM('not_delivered','delivered','in_process') NOT NULL"); partialEnum = false;
  check(JSON.stringify([await rows('SELECT * FROM reward_delivery_status ORDER BY user_id,reward_id'),
    await rows('SELECT * FROM reward_delivery_events ORDER BY id')]) === beforePartial,
    'restoring the partial enum leaves statuses and history unchanged');

  await db.query('RENAME TABLE reward_delivery_status TO reward_delivery_status_test_hidden'); hiddenTable = true;
  await mp.reload();
  check(await card.getAttribute('data-delivery-status') === 'unavailable'
    && (await card.innerText()).includes('Status unavailable'), 'missing storage is shown as unknown rather than falsely not delivered');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  check((await sp.locator('.alert-warning').innerText()).includes('Delivery status is unavailable')
    && await deliveryRow(sp, member.id, rewardId).locator('button').count() === 0, 'delivery changes are disabled when the schema is incomplete');
  response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, _token: csrf }, maxRedirects: 0 });
  check(response.status() === 302 && Number((await one('SELECT COUNT(*) AS n FROM reward_delivery_events WHERE reward_id=?', [rewardId])).n) === 4,
    'a forged update cannot write while delivery storage is incomplete');
  response = await sc.request.post(base + '/superadmin/rewards.php?edit=' + rewardId,
    { form: { ...unchangedIdentity, reward_title: title + ' altered', status: 'active' }, maxRedirects: 0 });
  check(response.status() === 200 && (await one('SELECT reward_title FROM award_rewards WHERE id=?', [rewardId])).reward_title === title,
    'reward identity changes fail closed while delivery storage is incomplete');
  await sc.request.post(base + '/superadmin/rewards.php', { form: { _token: csrf, action: 'delete', id: String(rewardId) }, maxRedirects: 0 });
  check(!!(await one('SELECT id FROM award_rewards WHERE id=?', [rewardId])), 'reward deletion also fails closed with incomplete storage');
  await db.query('RENAME TABLE reward_delivery_status_test_hidden TO reward_delivery_status'); hiddenTable = false;
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId + '&status=not_delivered');
  check(await deliveryRow(sp, member.id, rewardId).count() === 1 && await deliveryRow(sp, outside.id, rewardId).count() === 1,
    'the not-delivered filter includes both corrected and never-confirmed rewards');
  const noJsSuper = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 320, height: 800 }, serviceWorkers: 'block' });
  await noJsSuper.addCookies(await sc.cookies());
  const noJsAdminPage = await noJsSuper.newPage();
  await noJsAdminPage.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  await submitButton(noJsAdminPage, deliveryRow(noJsAdminPage, outside.id, rewardId).locator('button[value=in_process]'));
  await op.reload();
  check((await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [outside.id,rewardId])).status === 'in_process'
    && await otherCard.getAttribute('data-delivery-status') === 'in_process',
    'in-process actions work on a small screen without JavaScript and update only that member');
  response = await sc.request.post(base + '/superadmin/reward_deliveries.php', { form: { ...attack, user_id: String(outside.id), _token: csrf }, maxRedirects: 0 });
  check(response.status() === 302 && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [outside.id,rewardId])).status === 'delivered',
    'another eligible member has an independent delivery record');
  await db.query('UPDATE users SET reward_points=0 WHERE id=?', [outside.id]);
  await sp.goto(base + '/superadmin/user_delete.php?id=' + outside.id);
  check((await sp.locator('body').innerText()).includes('reward delivery history'), 'member deletion explains that delivery history must be preserved');
  await sc.request.post(base + '/superadmin/user_delete.php?id=' + outside.id, { form: { _token: csrf, id: String(outside.id), action: 'delete' }, maxRedirects: 0 });
  check(!!(await one('SELECT id FROM users WHERE id=?', [outside.id])), 'a member with delivery history cannot be deleted even after points fall');
  await db.query('UPDATE users SET reward_points=? WHERE id=?', [points, outside.id]);
  const usersBeforeWipe = Number((await one('SELECT COUNT(*) AS n FROM users')).n);
  await sc.request.post(base + '/superadmin/bulk_members.php', { form: { _token: csrf, action: 'wipe' }, maxRedirects: 0 });
  await sp.goto(base + '/superadmin/bulk_members.php');
  check((await sp.locator('body').innerText()).includes('reward delivery history')
    && Number((await one('SELECT COUNT(*) AS n FROM users')).n) === usersBeforeWipe,
    'bulk wipe is blocked when reward delivery history exists');

  // Create a long, isolated branch to exercise real server-side pagination.
  const paginationIds = []; let parent = outside;
  for (let i = 0; i < 52; i++) {
    parent = await insertUser(prefix + 'P' + i, 'Page fixture ' + i, root.id, parent, 'L', points, member.password);
    paginationIds.push(parent.id);
  }
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId);
  const firstIds = await sp.locator('[data-delivery-user]').evaluateAll(els => els.map(el => Number(el.dataset.deliveryUser)));
  check(firstIds.length === 50 && await sp.locator('.pagination-nav').getByRole('link', { name: 'Next' }).count() === 1, 'eligible member list paginates after fifty rows');
  await sp.locator('.pagination-nav').getByRole('link', { name: 'Next' }).click();
  const secondIds = await sp.locator('[data-delivery-user]').evaluateAll(els => els.map(el => Number(el.dataset.deliveryUser)));
  check(secondIds.length > 0 && secondIds.every(id => !firstIds.includes(id))
    && new Set([...firstIds,...secondIds]).size >= 54, 'pagination returns the remaining members without duplicates');
  await sp.goto(base + '/superadmin/reward_deliveries.php?reward=' + rewardId + '&q=' + encodeURIComponent(prefix + 'P51'));
  check(await sp.locator('[data-delivery-user]').count() === 1 && await deliveryRow(sp, paginationIds[51], rewardId).count() === 1,
    'server search reaches eligible members beyond the first page');
  for (const id of [...paginationIds].reverse()) await db.query('DELETE FROM users WHERE id=?', [id]);
  userIds.splice(userIds.length - paginationIds.length, paginationIds.length);

  for (const width of [280, 320, 390, 768, 1440]) {
    await mp.setViewportSize({ width, height: 900 }); await sp.setViewportSize({ width, height: 900 });
    for (const [page, route] of [[mp, '/user/index.php'], [mp, '/user/team.php?type=direct'], [sp, '/superadmin/reward_deliveries.php?reward=' + rewardId]]) {
      await page.goto(base + route);
      const fit = await page.evaluate(() => ({ viewport: innerWidth, doc: document.documentElement.scrollWidth,
        cards: [...document.querySelectorAll('.card,.md-rewards-item,.md-panel')].every(el => el.scrollWidth <= el.clientWidth + 1),
        noColumnFilters: !document.querySelector('.dt-col-filter') }));
      check(fit.doc <= fit.viewport && fit.cards && fit.noColumnFilters, width + 'px ' + route + ' fits without per-column filters');
      if (route.includes('/user/team.php') || route.includes('/superadmin/reward_deliveries.php')) {
        const selector = route.includes('/user/team.php') ? '.team-list-table tbody tr td:first-child b' : '.reward-delivery-table tbody tr td:first-child a';
        check(await page.locator(selector).first().evaluate(el => {
          const range = document.createRange(); range.selectNodeContents(el);
          return getComputedStyle(el).whiteSpace === 'nowrap' && range.getClientRects().length === 1;
        }), width + 'px ' + route + ' keeps member IDs on one readable line');
      }
    }
  }
  await mp.goto(base + '/user/team.php?type=direct');
  check(await mp.locator('.dataTables_filter input').count() === 1 && await mp.locator('.dt-col-filter').count() === 0,
    'global DataTable search remains while column filters are removed');
  await mp.locator('.dataTables_filter input').fill(outside.username);
  check((await mp.locator('tbody').innerText()).includes(outside.username) && !(await mp.locator('tbody').innerText()).includes('Priya Sharma'),
    'global DataTable search still filters rows');
  check(await snapshot() === before, 'delivery actions and team browsing leave financial records and member points unchanged');
  check(errors.length === 0, 'reward and team pages have no uncaught JavaScript errors: ' + errors.join('; '));
  console.log('OK: reward and team UI/security (' + checks + ' checks)');
} finally {
  if (hiddenTable) await db.query('RENAME TABLE reward_delivery_status_test_hidden TO reward_delivery_status').catch(() => {});
  if (partialEnum) await db.query("ALTER TABLE reward_delivery_status MODIFY status ENUM('not_delivered','delivered','in_process') NOT NULL").catch(() => {});
  if (restoreMember) await db.query('UPDATE users SET reward_points=? WHERE id=?', [restoreMember.points,restoreMember.id]).catch(() => {});
  if (browser) await browser.close().catch(() => {});
  for (const id of rewardIds) {
    await db.query('DELETE FROM reward_delivery_status WHERE reward_id=?', [id]).catch(() => {});
    await db.query('DELETE FROM reward_delivery_events WHERE reward_id=?', [id]).catch(() => {});
    await db.query('DELETE FROM award_rewards WHERE id=?', [id]).catch(() => {});
  }
  for (const id of [...userIds].reverse()) await db.query('DELETE FROM users WHERE id=?', [id]).catch(() => {});
  await db.end();
}
