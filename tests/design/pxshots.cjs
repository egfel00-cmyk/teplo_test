// 201-а: скрини шаблону «Передача постачальнику» (ХТМ гарячої й тепла, Водоканал) — 390 темна/світла, 1280 темна. Стенди: bash tests/e2e/stand.sh up
// NODE_PATH=$(npm root -g) node tests/design/pxshots.cjs /tmp/pxshots
const { chromium } = require('playwright'); const demo = require('../e2e/demo.cjs');
const U = 'http://127.0.0.1:8013/', out = process.argv[2] || '/tmp/pxshots';
(async () => {
  require('fs').mkdirSync(out, { recursive: true });
  const b = await chromium.launch(); const errs = [];
  for (const [w, dark, tag] of [[390, 1, 'd'], [390, 0, 'l'], [1280, 1, 'wd']]) {
    const ctx = await b.newContext({ viewport: { width: w, height: w < 600 ? 844 : 900 }, colorScheme: dark ? 'dark' : 'light', locale: 'uk-UA' }); const p = await ctx.newPage();
    p.on('pageerror', e => errs.push(e.message));
    await p.goto(U); await p.evaluate(() => localStorage.clear()); await p.reload();
    await p.evaluate(e => window.TeploSync.register(e, 'Pass-12345678'), 'px' + Date.now() + tag + '@teplo.test');
    const s = demo({ today: '2026-11-12' }); s.theme = dark ? 'dark' : 'light'; s.ui = { theme: s.theme, at: Date.now() }; s.updatedAt = Date.now();
    await p.evaluate(s => localStorage.setItem('teplo.v1', JSON.stringify(s)), s); await p.reload(); await p.waitForTimeout(800);
    await p.goto(U + '#pvp-hot-main'); await p.waitForTimeout(1800);
    await p.screenshot({ path: `${out}/htm_none_${tag}.png`, fullPage: true });
    if (tag === 'd') { await p.click('[data-key=px-save-htm-pvp]'); await p.waitForTimeout(500); await p.screenshot({ path: `${out}/htm_err_${tag}.png`, fullPage: true }); }
    await p.evaluate(() => window.TeploSync.api('POST', '/cab/htm/connect', { email: 'test@stand.local', password: 'stand-pass-123', phone: '', consent: true }));
    await p.goto(U + '#pvp-heat-main'); await p.reload(); await p.waitForTimeout(2200);
    await p.screenshot({ path: `${out}/htm_on_${tag}.png`, fullPage: true });
    await p.goto(U + '#pvp-water-main'); await p.reload(); await p.waitForTimeout(2000);
    await p.screenshot({ path: `${out}/vk_${tag}.png`, fullPage: true });
    if (tag === 'd') { await p.goto(U + '#water-hot'); await p.reload(); await p.waitForTimeout(2000); const d = await p.$('details[data-key=where-water]'); if (d && !(await d.evaluate(x => x.open))) { await (await d.$('summary')).click(); await p.waitForTimeout(400); }
      const el = await p.$('[data-key=where-water]'); if (el) await el.screenshot({ path: `${out}/hotpage_${tag}.png` }); }
    await ctx.close();
  }
  if (errs.length) console.log(errs.join('\n'));
  await b.close();
})();
