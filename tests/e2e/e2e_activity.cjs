// 206-а (власник 02.12): /admin → «Пользователи» — колонка «Передача» (передано / не передано по видах, фільтри) і вкладка «Графики»:
// по числах місяця (сегменти — види, «Внесли» / «Передали», штуки / частка), пік кожного виду, підказка над стовпчиком; хто з зареєстрованих повертається.
// Нужен сайт 127.0.0.1:8013 (stand.sh up); засев — actseed.php.
const { chromium } = require('playwright'); const { execFileSync } = require('child_process'); const path = require('path');
const U = 'http://127.0.0.1:8013/';
let pass = 0, fail = 0; const ok = (n, c, x) => { if (c) { pass++; console.log('  OK  ' + n); } else { fail++; console.log(' FAIL ' + n + (x !== undefined ? ' → ' + JSON.stringify(x) : '')); } };
(async () => {
  const seed = JSON.parse(execFileSync('php', [path.join(__dirname, 'actseed.php')], { env: Object.assign({}, process.env, { SITE_DATA: process.env.SITE_DATA || '/tmp/teplo_data' }) }).toString().trim().split('\n').pop());
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1280, height: 900 }, locale: 'ru-RU' }); const p = await ctx.newPage();
  const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto(U);
  const api = (m, pth, body) => p.evaluate(async ([m, pth, body]) => { const c = (document.cookie.match(/ts_csrf=([^;]+)/) || [])[1] || ''; const r = await fetch('/api' + pth, { method: m, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': decodeURIComponent(c) }, body: body ? JSON.stringify(body) : undefined }); let j = null; try { j = await r.json(); } catch (e) {} return { s: r.status, j }; }, [m, pth, body]);
  await api('GET', '/config');
  let r = await api('POST', '/auth/register', { email: 'pvadmin@example.ua', password: 'pv-admin-test-1' });
  if (r.s !== 200) r = await api('POST', '/auth/login', { email: 'pvadmin@example.ua', password: 'pv-admin-test-1' });
  await p.goto(U + 'admin#users'); await p.waitForTimeout(900);
  const row = id => p.textContent(`tr[data-user="${id}"]`);
  ok('«Передача»: вода передано, свет не передано (А)', /вода · передано/.test(await row(seed.a)) && /свет · не передано/.test(await row(seed.a)), await row(seed.a));
  ok('«Передача»: свет и газ передано, тепло передано в ХТМ (Б)', /свет · передано/.test(await row(seed.b)) && /газ · передано/.test(await row(seed.b)) && /тепло · передано/.test(await row(seed.b)), await row(seed.b));
  ok('«Передача»: счётчики есть, показаний нет (В)', /вода · нет показаний/.test(await row(seed.c)), await row(seed.c));
  ok('жёлтая плашка у не переданного', !!(await p.$(`tr[data-user="${seed.a}"] .pill.p-warn`)));
  await p.click('[data-uf=no]'); await p.waitForTimeout(200);
  ok('фильтр «Есть не переданные» — А есть, Б и В нет', !!(await p.$(`tr[data-user="${seed.a}"]`)) && !(await p.$(`tr[data-user="${seed.b}"]`)) && !(await p.$(`tr[data-user="${seed.c}"]`)));
  await p.click('[data-uf=empty]'); await p.waitForTimeout(200);
  ok('фильтр «Без показаний» — только В', !!(await p.$(`tr[data-user="${seed.c}"]`)) && !(await p.$(`tr[data-user="${seed.a}"]`)));
  await p.screenshot({ path: '/tmp/e2e/activity-users.png', fullPage: false });
  await p.goto(U + 'admin#activity'); await p.waitForTimeout(900);
  const main = async () => (await p.textContent('main')) || '';
  ok('вкладка «Графики»: столбики по 31 числу, легенда видов', (await p.$$('.act .hit')).length === 31 && /свет · \d/.test(await main()) && /вода · \d/.test(await main()));
  ok('пик: вода — чаще всего в начале месяца', /вода — чаще всего (3[01]|1|2)–\d+ числа/.test(await main()), (await main()).match(/вода — [^%]+%/));
  await p.hover('.act .hit[data-dd="0"]'); await p.waitForTimeout(150);
  ok('подсказка над 1-м числом: свет и вода', /1 число/.test(await p.textContent('#act-tip')) && /свет \d+/.test(await p.textContent('#act-tip')) && /вода \d+/.test(await p.textContent('#act-tip')), await p.textContent('#act-tip'));
  await p.screenshot({ path: '/tmp/e2e/activity-chart.png', fullPage: true });
  await p.click('[data-acmode=out]'); await p.waitForTimeout(200);
  ok('«Передали»: свет 28-го не передан — в 28-м столбике пусто', /Передали/.test(await main()) && !(await p.$('.act .hit[data-dd="27"]')) === false && !/28<\/td>/.test(await p.innerHTML('.act details')));
  await p.click('[data-acs=p]'); await p.waitForTimeout(200);
  ok('«Доля в дне»: шкала в процентах', /100%/.test(await p.innerHTML('.act svg')));
  ok('возвращаются: 3 зарегистрировано, вернулись 2 (А и Б)', /3\s*зарегистрировано/.test(await main()) && /2 \(67%\)\s*вернулись хотя бы раз/.test(await main()), (await main()).slice((await main()).indexOf('Кто из'), (await main()).indexOf('Кто из') + 400));
  ok('по неделе регистрации — таблица', (await p.$$('main table tbody tr')).length >= 2);
  ok('без ошибок JS', !errs.length, errs);
  console.log(`\nИтог: ${pass} OK, ${fail} FAIL`); await b.close(); process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
