// 197-а (власник 29.11): у шапці квартири на головній немає рядків строків («Світло: передати до 3 грудня, ще 4 дн.») —
// строк видно смужкою на картці лічильника; кнопка нагадування Telegram «Передати показання» одразу відкриває екран внесення.
// Сайт: SITE_BASE= SITE_DATA=/tmp/teplo_data php -S 127.0.0.1:8013 index.php
const { chromium } = require('playwright'); const demo = require('./demo.cjs');
const U = 'http://127.0.0.1:8013/';
let pass = 0, fail = 0; const ok = (n, c, x) => { if (c) { pass++; console.log('  OK  ' + n); } else { fail++; console.log(' FAIL ' + n + (x !== undefined ? ' → ' + JSON.stringify(x) : '')); } };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, locale: 'uk-UA' });
  await ctx.route(/api\/events/, r => r.abort());
  const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto(U);
  // дві квартири; 30.11 — вікно світла (29.11–3.12) відкрите, строк за 4 дні — раніше під назвою квартири був рядок «Світло: передати до 3 грудня»
  const load = async (path, today) => {
    const s = demo({ elec: true, gas: true, second: true, today: today || '2026-11-30' });
    s.homeOpen = { main: false, p2: true };
    await p.evaluate(x => localStorage.setItem('teplo.v1', JSON.stringify(x)), s);
    await p.goto('about:blank'); await p.goto(U + path); await p.waitForTimeout(900);   // через about:blank — інакше лише зміна хеша зі старим станом у пам'яті
    if (!/^https?:/.test(await p.evaluate(() => location.href))) throw new Error('nav');
  };
  await load('#home');
  const head = await p.$$eval('details.pacc > summary', ss => ss.map(s => s.textContent));
  ok('головна: дві квартири розкривашками', head.length === 2, head);
  ok('шапка квартири — без рядків строків (.pnote / «передати до»)', !(await p.$('.pnote, .pn-row')) && head.every(t => !/передати до|ще \d+ дн/.test(t)), head);
  ok('строк світла лишився на картці лічильника (смужка вікна)', !!(await p.$('[data-key=card-elec] .prd')));

  // кнопки з нагадування (Reminders::text): ?go=enew|gnew|wnew&k=…|hnew &place=
  await load('?go=enew&place=main');
  ok('?go=enew&place=main → екран внесення світла цієї квартири', (await p.evaluate(() => location.hash)) === '#enew' && !!(await p.$('#main h1')) && (await p.evaluate(() => JSON.parse(localStorage.getItem('teplo.v1')).placeId)) === 'main');
  await load('?go=gnew&place=main');
  ok('?go=gnew → екран внесення газу', (await p.evaluate(() => location.hash)) === '#gnew', await p.evaluate(() => location.hash));
  await load('?go=wnew&k=cold&place=main');
  const first = await p.$eval('#wn-form', f => { const i = f.querySelector('input'); return i ? i.id : ''; }).catch(() => '');
  ok('?go=wnew&k=cold → внесення води, холодна першою', (await p.evaluate(() => location.hash)) === '#wnew' && /c1/.test(first), first);
  await load('?go=wnew&k=hot&place=main');
  const first2 = await p.$eval('#wn-form', f => { const i = f.querySelector('input'); return i ? i.id : ''; }).catch(() => '');
  ok('?go=wnew&k=hot → гаряча першою', /h1/.test(first2), first2);
  await load('?go=wnew&k=cold&place=p2');
  ok('?go=wnew&place=p2 → друга квартира («Мамина»)', (await p.evaluate(() => location.hash)) === '#wnew' && /Мамина/.test(await p.textContent('#main').catch(() => '')), await p.evaluate(() => location.hash));
  await load('?go=hnew&place=main', '2026-11-21');
  ok('?go=hnew → майстер показань тепла (#step-0), адреса без go/place/k', (await p.evaluate(() => location.hash)) === '#step-0' && !/go=|place=|k=/.test(await p.evaluate(() => location.search)), await p.evaluate(() => location.href));
  await load('?go=heat&place=main');
  ok('старе посилання ?go=heat — сторінка тепла, як і було', (await p.evaluate(() => location.hash)) === '#heat');
  ok('без помилок JS', !errs.length, errs);
  console.log('\n' + pass + ' ok, ' + fail + ' FAIL'); await b.close(); process.exit(fail ? 1 : 0);
})();
