/*
 * Browser regression test for the member dashboard. Use ONLY a disposable
 * test site and yash_test_* database seeded with the dashboard demo members.
 * Requires Node.js 20+, mysql2, playwright-core, and a Chromium executable
 * (YASH_TEST_CHROMIUM) or @sparticuz/chromium. See README for safety flags.
 * Override the positive-point demo member with YASH_TEST_MEMBER and
 * YASH_TEST_MEMBER_PASSWORD, and the zero-point member with
 * YASH_TEST_EMPTY_MEMBER and YASH_TEST_EMPTY_MEMBER_PASSWORD. Passwords
 * default to their respective member IDs.
 */
import { randomBytes } from 'node:crypto';
import path from 'node:path';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const dbName = process.env.YASH_TEST_DB || '';
const base = process.env.YASH_TEST_BASE_URL || '';
const parsed = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(dbName) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !parsed || !['127.0.0.1', 'localhost', '[::1]'].includes(parsed.hostname)) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback test URL and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', port: Number(process.env.DB_PORT || 3306),
  user: process.env.DB_USER || 'root', password: process.env.DB_PASS || '', database: dbName });
let browser, checks = 0;
const fundIds = [], rewardIds = [];
const prefix = 'UI Test ' + randomBytes(5).toString('hex');
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function financialSnapshot() {
  return JSON.stringify([
    await rows('SELECT id,self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'), await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'),
    await rows('SELECT * FROM points_logs ORDER BY id'),
    await rows('SELECT car_fund_points,car_fund_amount FROM plan_settings ORDER BY id'),
    await rows("SELECT skey,svalue FROM settings WHERE skey IN ('dashboard_tour_points','dashboard_tour_amount') ORDER BY skey"),
  ]);
}
async function insertFund(name, target, status, sort) {
  const [result] = await db.query('INSERT INTO dashboard_milestones (name,target_points,amount,status,sort_order,created_at,updated_at) VALUES (?,?,12345,?,?,NOW(),NOW())', [name, target, status, sort]);
  fundIds.push(result.insertId); return result.insertId;
}
async function insertReward(points, title, type, amount, status, sort) {
  const [result] = await db.query('INSERT INTO award_rewards (points,reward_title,reward_type,amount,status,sort_order,created_at) VALUES (?,?,?,?,?,?,NOW())', [points, title, type, amount, status, sort]);
  rewardIds.push(result.insertId); return result.insertId;
}
async function login(page, username, password) {
  await page.goto(base + '/login.php');
  await page.locator('[name=login]').fill(username);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/user/index.php'), page.locator('button[type=submit]').click()]);
  await page.locator('.member-dashboard').waitFor();
}

try {
  const marker = await insertFund(prefix + ' Marker', 150, 'active', 1);
  let launch;
  if (process.env.YASH_TEST_CHROMIUM) {
    launch = { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] };
  } else {
    const chromium = (await import('@sparticuz/chromium')).default;
    launch = { executablePath: await chromium.executablePath(), args: chromium.args };
  }
  browser = await playwright.launch({ ...launch, headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 950 }, serviceWorkers: 'block' });
  await context.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { configurable: true,
    value: { writeText(value) { window.__copiedText = value; return Promise.resolve(); } } }));
  const page = await context.newPage(), errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const memberName = process.env.YASH_TEST_MEMBER || 'YSH100002';
  await login(page, memberName, process.env.YASH_TEST_MEMBER_PASSWORD || memberName);
  check((await page.locator(`[data-metric="fund-${marker}"]`).innerText()).includes(prefix + ' Marker'),
    'member page proves the site uses the selected disposable database');
  const member = await one('SELECT u.id,u.reward_points,r.name AS rank_name FROM users u LEFT JOIN ranks r ON r.id=u.rank_id WHERE u.username=?', [memberName]);
  const points = Number(member.reward_points);
  check(points > 0 && points < 4294967295, 'demo member has positive matching points');
  const before = await financialSnapshot();
  const longName = prefix + ' ' + 'L'.repeat(55);
  const longFund = await insertFund(longName, 4294967295, 'active', 2);
  const hiddenFund = await insertFund(prefix + ' Hidden', 10, 'inactive', 0);
  const cash = await insertReward(points, prefix + ' <img src=x onerror=alert(1)>', 'cash', 9999999999.99, 'active', 2);
  const longRewardName = prefix + ' ' + 'R'.repeat(140);
  const longReward = await insertReward(points, longRewardName, 'item', 0, 'active', 1);
  const future = await insertReward(points + 1, prefix + ' Future', 'item', 0, 'active', 0);
  const inactive = await insertReward(points, prefix + ' Inactive', 'item', 0, 'inactive', 0);
  const zero = await insertReward(0, prefix + ' Zero', 'item', 0, 'active', 0);
  await page.reload();

  const configured = await rows("SELECT id FROM dashboard_milestones WHERE status='active' ORDER BY sort_order,id");
  const expectedKeys = ['package', 'sponsor', 'matching', 'first-match', 'rank', 'cash-reward', 'royalty', 'payout',
    ...configured.map(row => 'fund-' + row.id), 'total'];
  const keys = await page.locator('.md-metric').evaluateAll(elements => elements.map(element => element.dataset.metric));
  check(JSON.stringify(keys) === JSON.stringify(expectedKeys), 'dashboard contains only active table funds and preserves Rank before Cash Reward');
  const fmt = n => n.toLocaleString('en-US');
  const markerCard = page.locator(`[data-metric="fund-${marker}"]`);
  check((await markerCard.innerText()).includes(`${fmt(points)}pts/150pts`) && await markerCard.locator('.md-metric-status').count() === 0,
    'fund card shows gained points against its target with no extra status');
  check((await page.locator(`[data-metric="fund-${longFund}"]`).innerText()).includes(`${fmt(points)}pts/4,294,967,295pts`)
    && await page.locator(`[data-metric="fund-${hiddenFund}"]`).count() === 0, 'long targets display accurately and inactive funds stay hidden');
  check(await page.locator('[data-metric=car], [data-metric=tour], [data-metric=awards], #wallet-overview-title').count() === 0,
    'legacy fixed cards, rewards count and Wallet overview are absent');
  check(!(await page.locator('[data-metric=rank]').innerText()).includes('Current rank')
    && !(await page.locator('[data-metric=payout]').innerText()).includes('Eligible gross'), 'unwanted rank and payout captions are absent');
  const earnings = await rows("SELECT type,SUM(amount) AS amount FROM commissions WHERE user_id=? AND status='credited' GROUP BY type", [member.id]);
  const byType = Object.fromEntries(earnings.map(row => [row.type, Number(row.amount)]));
  const money = amount => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR',
    minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(amount);
  const expectedValues = { sponsor: money(byType.sponsor || 0), matching: money(byType.binary || 0),
    'first-match': money(byType.sponsor_matching || 0), rank: member.rank_name || 'Not ranked',
    'cash-reward': money(byType.rank || 0), royalty: money(byType.level || 0),
    total: money(earnings.reduce((sum, row) => sum + Number(row.amount), 0)) };
  check((await page.locator('[data-metric=package] .md-metric-value').innerText()).trim() !== '', 'package value remains visible');
  for (const [key, value] of Object.entries(expectedValues)) {
    check((await page.locator(`[data-metric="${key}"]`).innerText()).includes(value), key + ' still displays saved member data');
  }
  check(await page.locator(`[data-reward="${cash}"]`).count() === 1 && await page.locator(`[data-reward="${longReward}"]`).count() === 1
    && await page.locator(`[data-reward="${future}"], [data-reward="${inactive}"], [data-reward="${zero}"]`).count() === 0,
    'only active positive reward thresholds reached by the member appear');
  check((await page.locator(`[data-reward="${cash}"]`).innerText()).includes('Fund: ₹9,99,99,99,999.99')
    && await page.locator(`[data-reward="${cash}"] img`).count() === 0
    && (await page.locator(`[data-reward="${cash}"]`).innerText()).includes('<img src=x onerror=alert(1)>'),
    'cash fund amounts are displayed and reward titles are escaped');
  check((await page.locator('.md-rewards-panel').innerText()).includes('Your matching points: ' + fmt(points) + ' pts')
    && !(await page.locator('.md-rewards-panel').innerText()).includes('payment or delivery is not confirmed')
    && (await page.locator('#rewards-list-title').innerText()) === 'Rewards',
    'reward list shows points under the Rewards heading without the obsolete note');
  check(await page.locator('.member-dashboard > section').first().locator('h1').innerText() === 'Member information'
    && await page.locator('.md-welcome').count() === 0
    && (await page.locator('.md-profile-grid').innerText()).includes('Member ID\n' + memberName),
    'dashboard begins with member information including the member ID');
  check(await page.locator(`[data-reward="${cash}"]`).getAttribute('data-delivery-status') === 'not_delivered'
    && (await page.locator(`[data-reward="${cash}"]`).innerText()).includes('Not delivered')
    && await page.locator(`[data-reward="${cash}"]`).evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(251, 228, 226)',
    'an unconfirmed reward has a red surface and an explicit Not delivered label');

  const visual = await page.evaluate(() => {
    const cards = [...document.querySelectorAll('.md-panel,.md-metric,.md-team-card,.md-rewards-panel,.two-col .card')];
    const bad = [];
    for (const card of cards) {
      const walker = document.createTreeWalker(card, NodeFilter.SHOW_TEXT); let text;
      while ((text = walker.nextNode())) {
        if (!text.textContent.trim() || !text.parentElement) continue;
        const css = getComputedStyle(text.parentElement);
        if (css.color !== 'rgb(0, 0, 0)' || css.fontWeight !== '400') {
          bad.push([text.textContent.trim().slice(0, 35), css.color, css.fontWeight]);
        }
      }
    }
    return { bad, colors: [...document.querySelectorAll('.md-metric')].map(el => getComputedStyle(el).backgroundColor) };
  });
  check(visual.bad.length === 0, 'all dashboard card text is black and normal weight: ' + JSON.stringify(visual.bad));
  check(new Set(visual.colors).size >= 8, 'metric cards retain varied light shades');

  const link = await page.locator('#referral-link').inputValue();
  await page.locator('#referral-copy').click();
  check(await page.evaluate(() => window.__copiedText) === link, 'referral link copy still works');
  await page.locator('#referral-qr-open').click();
  check(await page.locator('#referral-qr-dialog').evaluate(el => el.open), 'referral QR dialog still opens');
  await page.keyboard.press('Escape');
  check(!(await page.locator('#referral-qr-dialog').evaluate(el => el.open)), 'Escape still closes the referral QR dialog');

  for (const width of [320, 360, 390, 540, 768, 820, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    const layout = await page.evaluate(() => {
      const metricCards = [...document.querySelectorAll('.md-metric')];
      const textCards = [...metricCards, ...document.querySelectorAll('.md-rewards-item')];
      const clipped = textCards.filter(el => el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1)
        .map(el => el.dataset.metric || el.dataset.reward);
      const rects = metricCards.slice(0, 3).map(el => { const r = el.getBoundingClientRect();
        return { x: r.x, y: r.y, right: r.right, height: r.height }; });
      return { viewport: innerWidth, doc: document.documentElement.scrollWidth, clipped, rects };
    });
    check(layout.doc <= layout.viewport && layout.rects.every(r => r.x >= 0 && r.right <= layout.viewport + 0.5),
      width + 'px has no horizontal page or metric overflow');
    check(layout.clipped.length === 0, width + 'px does not clip long fund names, targets or reward titles: ' + layout.clipped.join(','));
    check(layout.rects[0].height < 136, width + 'px normal metric cards are compact');
    if (width <= 820) check(Math.abs(layout.rects[0].y - layout.rects[1].y) < 1 && layout.rects[2].y > layout.rects[0].y,
      width + 'px keeps two metric cards per row');
    if (process.env.YASH_TEST_SCREENSHOT_DIR && [320, 1440].includes(width)) {
      await page.screenshot({ path: path.join(process.env.YASH_TEST_SCREENSHOT_DIR, 'dashboard-' + width + '.png') });
    }
  }
  const emptyName = process.env.YASH_TEST_EMPTY_MEMBER || 'YSH100004';
  const emptyMember = await one('SELECT reward_points FROM users WHERE username=?', [emptyName]);
  check(emptyMember && Number(emptyMember.reward_points) === 0, 'empty-state fixture has no matching points');
  const emptyContext = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
  const emptyPage = await emptyContext.newPage();
  await login(emptyPage, emptyName, process.env.YASH_TEST_EMPTY_MEMBER_PASSWORD || emptyName);
  check((await emptyPage.locator('.md-rewards-panel').innerText()).includes('No matching-point rewards reached yet.')
    && await emptyPage.locator('[data-reward]').count() === 0, 'members with zero points see an honest empty rewards list');
  check(await financialSnapshot() === before, 'rendering funds and rewards leaves points, income, wallets, payouts and legacy settings unchanged');
  check(errors.length === 0, 'dashboard has no uncaught JavaScript errors: ' + errors.join('; '));
  console.log('OK: dashboard browser (' + checks + ' checks)');
} finally {
  if (browser) await browser.close().catch(() => {});
  for (const id of fundIds) await db.query('DELETE FROM dashboard_milestones WHERE id=?', [id]).catch(() => {});
  for (const id of rewardIds) await db.query('DELETE FROM award_rewards WHERE id=?', [id]).catch(() => {});
  await db.end();
}
