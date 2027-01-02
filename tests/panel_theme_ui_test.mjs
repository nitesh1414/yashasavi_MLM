/*
 * Browser regression checks for the shared member/admin/superadmin theme.
 * Use ONLY a disposable test site and yash_test_* database with the demo
 * member YSH100002/YSH100002. A superadmin GET can generate weekly payouts.
 * Requires Node.js 20+, mysql2, playwright-core, and YASH_TEST_CHROMIUM or
 * @sparticuz/chromium. The test writes and removes a temporary fund marker
 * to prove the HTTP site uses the selected database before admin login.
 * See README for the safety flags and optional login overrides.
 */
import { randomBytes } from 'node:crypto';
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
const marker = 'Panel Theme Test ' + randomBytes(6).toString('hex');
let browser, markerId, checks = 0;
function check(ok, message) {
  if (!ok) throw new Error('FAIL: ' + message);
  checks++;
  console.log('PASS: ' + message);
}
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function snapshot() {
  return JSON.stringify([
    await rows('SELECT id,self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'),
    await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'),
    await rows('SELECT * FROM payout_statements ORDER BY id'),
    await rows('SELECT * FROM payout_statement_rows ORDER BY id'),
    await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'),
    await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'),
    await rows('SELECT * FROM income_rank_events ORDER BY user_id,rank_id'),
    await rows('SELECT * FROM points_logs ORDER BY id'),
    await rows('SELECT car_fund_points,car_fund_amount FROM plan_settings ORDER BY id'),
    await rows("SELECT skey,svalue FROM settings WHERE skey IN ('dashboard_tour_points','dashboard_tour_amount') ORDER BY skey"),
  ]);
}
async function login(page, loginPath, loginField, username, password, destination) {
  await page.goto(base + loginPath);
  await page.locator(`[name=${loginField}]`).fill(username);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function inspectPage(page, route, area, width) {
  const response = await page.goto(base + route, { waitUntil: 'load' });
  if (route.startsWith('/superadmin/reward_deliveries.php')) {
    // This listing is server-side: wait for its first redraw before navigating
    // away or inspecting its search controls.
    await page.waitForFunction(() => {
      const table = document.querySelector('[data-delivery-table]');
      return table && table.classList.contains('dataTable') && table.getAttribute('aria-busy') === 'false';
    });
    check(await page.locator('#reward-table-error').isHidden(), `${width}px ${route} loads its server-side DataTable`);
  }
  const details = await page.evaluate(() => {
    const body = document.body, top = document.querySelector('.topbar'), title = top?.querySelector('.page-title');
    const right = top?.querySelector('.tb-right'), toggle = top?.querySelector('.menu-toggle');
    const r = el => el?.getBoundingClientRect();
    const stats = [...document.querySelectorAll('.stat-card')].map(card => {
      const label = card.querySelector(':scope > div:not(.st-ico) > span');
      const value = card.querySelector(':scope > div:not(.st-ico) > b');
      return { label: !!label, value: !!value, order: label && value && !!(label.compareDocumentPosition(value) & Node.DOCUMENT_POSITION_FOLLOWING),
        labelColor: label && getComputedStyle(label).color, valueColor: value && getComputedStyle(value).color,
        labelWeight: label && getComputedStyle(label).fontWeight, valueWeight: value && getComputedStyle(value).fontWeight,
        icon: !!card.querySelector('.st-ico .fas[aria-hidden="true"]') };
    });
    return { bodyClass: body.className, background: getComputedStyle(body).backgroundColor,
      topBackground: top && getComputedStyle(top).backgroundColor, titleColor: title && getComputedStyle(title).color,
      userColor: top?.querySelector('.tb-name') && getComputedStyle(top.querySelector('.tb-name')).color,
      titleRight: r(title)?.right, rightLeft: r(right)?.left,
      toggleDisplay: toggle && getComputedStyle(toggle).display, toggleRight: r(toggle)?.right, titleLeft: r(title)?.left,
      viewport: innerWidth, docWidth: document.documentElement.scrollWidth, bodyWidth: body.scrollWidth,
      tableCount: document.querySelectorAll('table.table-dt, table[data-delivery-table].dataTable').length,
      columnFilters: document.querySelectorAll('.dt-col-filter').length,
      globalSearches: document.querySelectorAll('.dataTables_wrapper .dataTables_filter input').length,
      cardsWithinViewport: [...document.querySelectorAll('.content-inner .card, .content-inner .stat-card, .md-panel, .md-metric')]
        .every(el => r(el).left >= -1 && r(el).right <= innerWidth + 1 && el.scrollWidth <= el.clientWidth + 2), stats };
  });
  check(response?.status() === 200 && details.bodyClass.includes('area-' + area), `${width}px ${route} opens in the ${area} panel`);
  check(details.background === 'rgb(244, 247, 245)' && details.topBackground === 'rgb(96, 148, 243)'
    && details.titleColor === 'rgb(0, 0, 0)' && details.userColor === 'rgb(0, 0, 0)', `${width}px ${route} uses the shared background and contrasting sky-blue top bar`);
  check(details.docWidth <= details.viewport && details.bodyWidth <= details.viewport && details.cardsWithinViewport
    && details.titleRight <= details.rightLeft + 1
    && (details.toggleDisplay === 'none' || details.toggleRight <= details.titleLeft + 1), `${width}px ${route} keeps panel cards and top-bar controls within the viewport`);
  if (details.tableCount) {
    check(details.columnFilters === 0 && details.globalSearches === details.tableCount,
      `${width}px ${route} has global DataTable searches but no per-column filter boxes`);
  }
  if (details.stats.length) {
    check(details.stats.every(s => s.label && s.value && s.order && s.icon
      && s.labelColor === 'rgb(0, 0, 0)' && s.valueColor === 'rgb(0, 0, 0)'
      && s.labelWeight === '400' && s.valueWeight === '400'), `${width}px ${route} has compact, readable dashboard-style statistics`);
  }
}

try {
  const [result] = await db.query("INSERT INTO dashboard_milestones (name,target_points,amount,status,sort_order,created_at,updated_at) VALUES (?,1,0,'active',0,NOW(),NOW())", [marker]);
  markerId = result.insertId;
  const launch = process.env.YASH_TEST_CHROMIUM
    ? { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] }
    : { executablePath: await (await import('@sparticuz/chromium')).default.executablePath(),
        // Single-process Chromium can share cookies across isolated contexts.
        args: (await import('@sparticuz/chromium')).default.args.filter(arg => arg !== '--single-process') };
  browser = await playwright.launch({ ...launch, headless: true });
  const contexts = {};
  for (const role of ['member', 'admin', 'superadmin']) contexts[role] = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const member = await contexts.member.newPage(), admin = await contexts.admin.newPage(), superadmin = await contexts.superadmin.newPage();
  const errors = [];
  for (const page of [member, admin, superadmin]) page.on('pageerror', error => errors.push(error.message));
  const memberName = process.env.YASH_TEST_MEMBER || 'YSH100002';
  await login(member, '/login.php', 'login', memberName, process.env.YASH_TEST_MEMBER_PASSWORD || memberName, 'user/index.php');
  check((await member.locator('.member-dashboard').innerText()).includes(marker), 'member page proves the site uses the selected disposable database');
  await db.query('DELETE FROM dashboard_milestones WHERE id=?', [markerId]);
  markerId = null;
  const user = await one('SELECT id FROM users WHERE username=?', [memberName]);
  check(!!user, 'demo member exists in the disposable database');
  const order = await one('SELECT id FROM orders WHERE user_id=? ORDER BY id LIMIT 1', [user.id]);
  check(!!order, 'demo member has an order for detail-page checks');
  await login(admin, '/admin/login.php', 'username', process.env.YASH_TEST_CMS_ADMIN || 'admin', process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123', 'admin/index.php');
  await login(superadmin, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  // The superadmin login above is allowed to generate due reports in this disposable DB.
  const before = await snapshot();
  const statement = await one('SELECT statement_id FROM payout_statement_rows WHERE user_id=? ORDER BY statement_id DESC LIMIT 1', [user.id]);

  const routes = {
    user: ['/user/index.php', '/user/wallet.php', '/user/shop.php', '/user/cart.php', '/user/orders.php',
      `/user/order_view.php?id=${order.id}`, '/user/earnings.php', '/user/payout-balance.php', '/user/payout.php',
      '/user/payout-rewards.php', '/user/team.php', '/user/tree.php', '/user/profile.php', '/user/kyc.php',
      '/user/password.php', '/user/plan.php', '/user/add-member.php'],
    admin: ['/admin/index.php', '/admin/pages.php', '/admin/page_edit.php', '/admin/products.php', '/admin/product_edit.php',
      '/admin/settings.php', '/admin/profile.php', '/admin/sliders.php', '/admin/ad_banner.php', '/admin/categories.php',
      '/admin/enquiries.php', '/admin/testimonials.php', '/admin/documents.php'],
    superadmin: ['/superadmin/index.php', '/superadmin/users.php', `/superadmin/user_view.php?id=${user.id}`,
      `/superadmin/user_edit.php?id=${user.id}`, `/superadmin/user_position.php?id=${user.id}`,
      `/superadmin/user_delete.php?id=${user.id}`, '/superadmin/user_sponsor.php', '/superadmin/milestones.php',
      '/superadmin/plan.php', '/superadmin/payouts.php', '/superadmin/reports.php', '/superadmin/wallets.php',
      '/superadmin/commissions.php', '/superadmin/tree.php', '/superadmin/add-member.php', '/superadmin/bulk_members.php',
      '/superadmin/ranks.php', '/superadmin/orders.php', `/superadmin/order_view.php?id=${order.id}`,
      '/superadmin/order_add.php', '/superadmin/rewards.php', '/superadmin/reward_deliveries.php', '/superadmin/announcements.php', '/superadmin/products.php',
      '/superadmin/documents.php', '/superadmin/admins.php', '/superadmin/profile.php', '/superadmin/income_recalculate.php'],
  };
  if (statement) routes.user.push(`/user/receipt.php?statement=${statement.statement_id}`);
  for (const width of [1440, 320]) {
    for (const [area, page] of [['user', member], ['admin', admin], ['superadmin', superadmin]]) {
      await page.setViewportSize({ width, height: 900 });
      for (const route of routes[area]) await inspectPage(page, route, area, width);
    }
  }
  // Exercise the intermediate tablet/phone breakpoints on representative pages.
  for (const width of [280, 360, 540, 768, 820, 1024]) {
    for (const [area, page, sample] of [
      ['user', member, ['/user/index.php', '/user/wallet.php', '/user/plan.php',
        ...(statement ? [`/user/receipt.php?statement=${statement.statement_id}`] : [])]],
      ['admin', admin, ['/admin/index.php', '/admin/settings.php']],
      ['superadmin', superadmin, ['/superadmin/index.php', '/superadmin/users.php', '/superadmin/reports.php']],
    ]) {
      await page.setViewportSize({ width, height: 900 });
      for (const route of sample) await inspectPage(page, route, area, width);
    }
  }
  for (const page of [member, admin, superadmin]) await page.setViewportSize({ width: 320, height: 900 });

  await member.goto(base + '/user/index.php');
  const dashboardStat = await member.locator('.md-metric').first().evaluate(el => ({
    background: getComputedStyle(el).backgroundColor, radius: getComputedStyle(el).borderRadius,
  }));
  for (const [page, route] of [[member, '/user/wallet.php'], [admin, '/admin/index.php'], [superadmin, '/superadmin/index.php']]) {
    await page.goto(base + route);
    const style = await page.locator('.stat-card').first().evaluate(el => ({
      background: getComputedStyle(el).backgroundColor, radius: getComputedStyle(el).borderRadius,
    }));
    check(style.background === dashboardStat.background && style.radius === dashboardStat.radius,
      `${route} statistic surfaces match the member dashboard`);
  }

  await member.goto(base + '/user/wallet.php');
  const walletTable = member.locator('.dataTables_wrapper').first();
  await walletTable.locator('.dataTables_filter input').fill('sponsor');
  check((await walletTable.locator('tbody tr:visible').count()) > 0
    && (await walletTable.locator('tbody').innerText()).toLowerCase().includes('sponsor'), 'wallet table search still filters transactions');
  await walletTable.locator('.dataTables_filter input').fill('');
  const sort = walletTable.locator('thead th').first();
  const oldSort = await sort.getAttribute('class');
  await sort.click();
  check((await sort.getAttribute('class')) !== oldSort, 'wallet table sorting still responds');
  check(await walletTable.evaluate(el => { el.scrollLeft = el.scrollWidth; return el.scrollLeft > 0; }), 'mobile wallet table scrolls horizontally instead of compressing columns');
  const longStatsFit = await member.locator('.stat-card').first().evaluate(card => {
    const label = card.querySelector(':scope > div:not(.st-ico) > span');
    const value = card.querySelector(':scope > div:not(.st-ico) > b');
    label.textContent = 'LongLabel'.repeat(12);
    value.innerHTML = '<span class="money">₹9,999,999,999,999.99</span>';
    return [label, value, value.firstElementChild].every(el => el.scrollWidth <= el.clientWidth + 1)
      && card.getBoundingClientRect().right <= innerWidth + 1;
  });
  check(longStatsFit, 'long statistic labels and amounts wrap inside mobile cards');

  await member.keyboard.press('Tab');
  await member.locator('.menu-toggle').focus();
  check(await member.locator('.menu-toggle').evaluate(el => getComputedStyle(el).outlineColor === 'rgb(0, 0, 0)'
    && getComputedStyle(el).outlineStyle !== 'none'), 'keyboard focus remains visible against the sky-blue top bar');
  await member.locator('.menu-toggle').click();
  check(await member.locator('#sidebar').evaluate(el => el.classList.contains('open'))
    && await member.locator('.menu-toggle').getAttribute('aria-expanded') === 'true', 'member mobile navigation opens accessibly');
  await member.locator('.side-close').click();
  check(await member.locator('.menu-toggle').getAttribute('aria-expanded') === 'false', 'member mobile navigation closes');
  await admin.goto(base + '/admin/settings.php');
  check(await admin.locator('input[name="site_name"]').isVisible() && await admin.locator('button[type=submit]').first().isVisible(), 'admin settings form remains usable on mobile');
  await admin.locator('.menu-toggle').click();
  await Promise.all([admin.waitForURL('**/admin/pages.php'), admin.locator('.side-nav a[href="pages.php"]').click()]);
  check(await admin.locator('.side-nav a[href="pages.php"]').evaluate(el => el.classList.contains('active')), 'admin mobile navigation reaches and highlights the destination');
  await superadmin.goto(base + '/superadmin/users.php');
  await superadmin.locator('.filter-form input[name=q]').fill(memberName);
  await Promise.all([superadmin.waitForURL('**/superadmin/users.php?q=*'), superadmin.locator('.filter-form button[type=submit]').click()]);
  check((await superadmin.locator('.table-wrap').innerText()).includes(memberName), 'superadmin distributor search still submits');
  await member.goto(base + '/user/shop.php');
  await member.locator('.shop-card button[type=submit]').first().click();
  check((await member.locator('.card-title').first().innerText()).includes('Cart (1)'), 'mobile shop add-to-cart still works');

  const noJsContext = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 1440, height: 900 } });
  const noJs = await noJsContext.newPage();
  await login(noJs, '/superadmin/login.php', 'username', process.env.YASH_TEST_ADMIN || 'superadmin', process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123', 'superadmin/index.php');
  await noJs.goto(base + '/superadmin/reports.php');
  await noJs.setViewportSize({ width: 320, height: 900 });
  check(await noJs.evaluate(() => document.body.scrollWidth <= innerWidth
    && [...document.querySelectorAll('.card > table.table-dt')].some(table => {
      table.scrollLeft = table.scrollWidth;
      return table.scrollLeft > 0;
    })), 'unwrapped report tables remain scrollable without JavaScript');

  if (statement) {
    for (const [page, route, selector] of [
      [member, `/user/receipt.php?statement=${statement.statement_id}`, '#receipt'],
      [superadmin, `/superadmin/payouts.php?statement=${statement.statement_id}`, '#payoutStatement'],
    ]) {
      await page.goto(base + route);
      await page.emulateMedia({ media: 'print' });
      const print = await page.evaluate(selector => {
        const target = document.querySelector(selector), noPrint = target?.querySelector('.no-print');
        return { visible: target && getComputedStyle(target).visibility, background: target && getComputedStyle(target).backgroundColor,
          shadow: target && getComputedStyle(target).boxShadow, topbar: getComputedStyle(document.querySelector('.topbar')).visibility,
          noPrint: noPrint && getComputedStyle(noPrint).display };
      }, selector);
      check(print.visible === 'visible' && print.background === 'rgb(255, 255, 255)' && print.shadow === 'none'
        && print.topbar === 'hidden' && print.noPrint === 'none', `${selector} preserves its clean print layout`);
      await page.emulateMedia({ media: 'screen' });
    }
  } else console.log('SKIP: no payout statement in this disposable fixture; print layouts not exercised');

  const publicPage = await browser.newPage({ viewport: { width: 320, height: 844 }, serviceWorkers: 'block' });
  await publicPage.goto(base + '/index.php');
  check(await publicPage.locator('link[href*="assets/css/style.css"]').count() > 0
    && await publicPage.locator('link[href*="assets/css/dash.css"]').count() === 0, 'public website remains on its separate stylesheet');
  for (const loginPath of ['/admin/login.php', '/superadmin/login.php']) {
    await publicPage.goto(base + loginPath);
    check(await publicPage.locator('.dash-login').evaluate(el => getComputedStyle(el).backgroundColor === 'rgb(255, 255, 255)'
      && getComputedStyle(document.body).backgroundImage.includes('linear-gradient')), `${loginPath} keeps its existing login appearance`);
  }
  check(await snapshot() === before, 'panel visits and session-only cart changes leave financial records unchanged');
  check(errors.length === 0, 'panel pages have no uncaught JavaScript errors: ' + errors.join('; '));
  console.log(`OK: panel theme UI (${checks} checks)`);
} finally {
  if (markerId) await db.query('DELETE FROM dashboard_milestones WHERE id=?', [markerId]);
  if (browser) await browser.close().catch(() => {});
  await db.end();
}
