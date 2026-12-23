// 209-а (власник 23.12): нижні вкладки меншають при гортанні й напівпрозорі; перші екрани вкладок — без заголовка (усередині — є); квартира на головній
// розкривається з ПЕРШОГО дотику, навіть коли iPhone не віддав click; у застосунку й у Telegram інтерфейс не масштабується, у браузері — як був.
// cd tests/e2e && NODE_PATH=$(npm root -g) node e2e_tabbar.cjs
const { chromium } = require('playwright');
const demo = require('./demo.cjs');
let pass = 0, fail = 0;
const ok = (name, c, extra) => { if (c) pass++; else fail++; console.log((c ? 'ok   ' : 'FAIL ') + name + (extra !== undefined && !c ? '  ' + JSON.stringify(extra).slice(0, 400) : '')); };
const B = 'http://127.0.0.1:8013/';
const IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) ';
(async () => {
  const b = await chromium.launch();
  const mk = async (o) => {
    const ctx = await b.newContext({ viewport: { width: o.w || 390, height: 760 }, locale: 'uk-UA', hasTouch: true, isMobile: true, colorScheme: o.scheme || 'dark', userAgent: IOS + (o.app ? 'Mobile/15E148 PeredaiApp/1.0' : 'Version/26.0 Mobile/15E148 Safari/604.1') });
    if (o.app) await ctx.addInitScript(v => { window.__msgs = []; window.webkit = { messageHandlers: { peredai: { postMessage: m => window.__msgs.push(JSON.parse(JSON.stringify(m))) } } }; window.PeredaiNative = { v, sheet: 1, pmenu: 1, list: 1, add: 1, km: 1, ctx: 1, tz: 1 }; }, o.app);
    if (o.tg) { await ctx.route('**/telegram-web-app.js*', r => r.abort()); await ctx.addInitScript(() => { window.Telegram = { WebApp: { initData: 'query_id=x&hash=y', initDataUnsafe: {}, ready() {}, expand() {}, onEvent() {}, colorScheme: 'dark' } }; }); }
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
    await p.goto(B);
    await p.evaluate(s => { localStorage.setItem('teplo.v1', JSON.stringify(s)); localStorage.setItem('teplo.cc', JSON.stringify({ v: 1, a: 0, at: new Date().toISOString(), id: 'x' })); }, demo({ elec: true, gas: true, second: true }));
    return { ctx, p, errs, cdp: await ctx.newCDPSession(p) };
  };
  const open = async (p, r) => { await p.goto('about:blank'); await p.goto(B + '#' + r); await p.waitForSelector('#main'); await p.waitForTimeout(500); };
  const wheel = async (p, dy) => { for (let i = 0; i < 10; i++) { await p.evaluate(d => window.scrollBy(0, d), dy / 10); await p.waitForTimeout(25); } await p.waitForTimeout(420); };
  const nav = p => p.$eval('.nav', e => { const r = e.getBoundingClientRect(), c = getComputedStyle(e), s = e.querySelector('a span'); return { h: Math.round(r.height), w: Math.round(r.width), l: Math.round(r.left), b: Math.round(innerHeight - r.bottom), bg: c.backgroundColor, bf: c.backdropFilter || c.webkitBackdropFilter || '', lb: +getComputedStyle(s).opacity, a: Math.min(...[...e.querySelectorAll('a:not(.nav-jar)')].map(a => a.getBoundingClientRect().height)) }; });
  const alpha = bg => { const m = /\/\s*([\d.]+)\s*\)|rgba\([^)]*,\s*([\d.]+)\)/.exec(bg); return m ? +(m[1] || m[2]) : 1; };

  // 1. капсула: напівпрозора, відступ від країв, меншає вниз і повертається вгору
  for (const scheme of ['dark', 'light']) {
    const A = await mk({ scheme }), p = A.p;
    await open(p, 'home'); const n0 = await nav(p);
    ok(scheme + ': панель вкладок — плаваюча (відступ з боків і знизу)', n0.l >= 10 && n0.b >= 8, n0);
    ok(scheme + ': фон напівпрозорий з розмиттям', alpha(n0.bg) < 0.8 && /blur/.test(n0.bf), n0);
    ok(scheme + ': угорі сторінки — повна, з підписами', n0.h === 62 && n0.lb === 1, n0);
    await wheel(p, 420); const n1 = await nav(p);
    ok(scheme + ': гортання вниз — менша, лише значки', n1.h < n0.h - 10 && n1.w < n0.w - 60 && n1.lb === 0, n1);
    ok(scheme + ': у малій дотик не менше 44 px', n1.a >= 44, n1);
    await wheel(p, -120); const n2 = await nav(p);
    ok(scheme + ': гортання вгору — знову повна', n2.h === 62 && n2.lb === 1, n2);
    await wheel(p, 300); await p.evaluate(() => { location.hash = '#prefs'; }); await p.waitForTimeout(700);
    ok(scheme + ': інша вкладка — повна', (await nav(p)).h === 62);
    ok(scheme + ': підписи не виходять за капсулу', await p.evaluate(() => { const n = document.querySelector('.nav').getBoundingClientRect(); return [...document.querySelectorAll('.nav a:not(.nav-jar) span')].every(s => { const r = s.getBoundingClientRect(); return r.left >= n.left && r.right <= n.right; }); }));
    // низ сторінки: останній рядок не під капсулою
    await p.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight)); await p.waitForTimeout(500);
    ok(scheme + ': помилок немає', !A.errs.length, A.errs); await A.ctx.close();
  }
  { const A = await mk({ w: 320 }); await open(A.p, 'home');
    ok('320 px: підписи не накладаються', await A.p.evaluate(() => { const r = [...document.querySelectorAll('.nav a:not(.nav-jar) span')].map(s => s.getBoundingClientRect()); return r.every((x, i) => !i || x.left >= r[i - 1].right - 0.5); }));
    ok('320 px: сторінка не ширша за екран', await A.p.evaluate(() => document.documentElement.scrollWidth <= innerWidth)); await A.ctx.close(); }

  // 2. перші екрани вкладок — без видимого заголовка, він лишається читалкам екрана; усередині рівнів — видимий
  { const A = await mk({}), p = A.p, vis = () => p.evaluate(() => { const h = document.querySelector('#main h1'); if (!h) return null; const r = h.getBoundingClientRect(); return { t: h.textContent, big: r.height > 4 && r.width > 4 }; });
    for (const r of ['home', 'history', 'stats', 'prefs']) { await open(p, r); const v = await vis(); ok('корінь #' + r + ': заголовка не видно, текст є', v && !v.big && v.t.length > 3, v); }
    for (const r of ['prefs-look', 'place-main', 'month-main']) { await open(p, r); const v = await vis(); ok('усередині #' + r + ': заголовок видно', v && v.big, v); }
    await A.ctx.close();
    const D = await (await b.newContext({ viewport: { width: 1280, height: 800 }, locale: 'uk-UA' })).newPage(); await D.goto(B); await D.evaluate(s => localStorage.setItem('teplo.v1', JSON.stringify(s)), demo({ elec: true })); await D.goto('about:blank'); await D.goto(B + '#history'); await D.waitForTimeout(600);
    ok('комп’ютер: бічне меню й заголовок — як були', await D.evaluate(() => document.querySelector('#main h1').getBoundingClientRect().height > 20 && getComputedStyle(document.querySelector('.nav')).position === 'sticky')); }

  // 3. квартира — з першого дотику
  { const A = await mk({}), p = A.p, c = A.cdp; await open(p, 'home');
    const tap = async (sel, o = {}) => { await p.locator(sel).scrollIntoViewIfNeeded(); await p.waitForTimeout(250); const bb = await p.locator(sel).boundingBox(), x = bb.x + 60, y = bb.y + 24;
      await c.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] }); await p.waitForTimeout(o.hold || 80);
      if (o.dy) { for (let i = 1; i <= 6; i++) { await c.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y + o.dy * i / 6 }] }); await p.waitForTimeout(16); } }
      await c.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] }); await p.waitForTimeout(o.wait || 700); };
    const isOpen = id => p.$eval('#' + id, d => d.open), S2 = '#hp-p2 > summary';
    const o0 = await isOpen('hp-p2'); await tap(S2); ok('один дотик — перемкнулась (click прийшов)', (await isOpen('hp-p2')) === !o0);
    // iPhone: click цього дотику не приходить (WebKit вважає його наведенням)
    await p.evaluate(() => { window.__eat = true; window.addEventListener('click', e => { if (window.__eat) { e.stopImmediatePropagation(); e.preventDefault(); } }, true); });
    for (let i = 0; i < 3; i++) { const o1 = await isOpen('hp-p2'); await tap(S2); ok('click не прийшов — дотик ' + (i + 1) + ' усе одно спрацював', (await isOpen('hp-p2')) === !o1); }
    await p.evaluate(() => { window.__eat = false; });
    // click запізнився, а екран між дотиком і click перемалювали — не згортає назад
    { const o2 = await isOpen('hp-p2'); await p.evaluate(() => { window.__eat = true; }); await tap(S2, { wait: 120 }); await p.evaluate(() => { window.__eat = false; location.hash = '#home?r=1'; }); await p.waitForTimeout(250);
      await p.$eval(S2, s => s.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }))); await p.waitForTimeout(600);
      ok('запізнілий click після перемальовки не згортає назад', (await isOpen('hp-p2')) === !o2); }
    { const o3 = await isOpen('hp-p2'); await tap(S2, { dy: -90 }); ok('гортання пальцем від шапки — не дотик', (await isOpen('hp-p2')) === o3); }
    { const o4 = await isOpen('hp-p2'); await p.locator(S2).focus(); await p.keyboard.press('Enter'); await p.waitForTimeout(600); ok('клавіатура — як була', (await isOpen('hp-p2')) === !o4); }
    ok('помилок немає', !A.errs.length, A.errs); await A.ctx.close(); }

  // 4. масштаб: застосунок і Telegram — ні, браузер — так
  { const vp = p => p.$eval('meta[name="viewport"]', m => m.content);
    const W = await mk({}); await open(W.p, 'home'); ok('браузер: масштаб двома пальцями лишається', !/user-scalable|maximum-scale/.test(await vp(W.p)), await vp(W.p)); await W.ctx.close();
    const T = await mk({ tg: true }); await open(T.p, 'home'); ok('Telegram: інтерфейс не масштабується', /maximum-scale=1\b/.test(await vp(T.p)) && /user-scalable=no/.test(await vp(T.p)), await vp(T.p)); await T.ctx.close();
    for (const v of [4, 5]) { const A = await mk({ app: v }); await open(A.p, 'home');
      ok('застосунок v' + v + ': не масштабується', /user-scalable=no/.test(await vp(A.p)) && /viewport-fit=cover/.test(await vp(A.p)), await vp(A.p));
      await A.p.evaluate(() => window.TeploHost.textZoom(1.24)); const z = await vp(A.p);
      ok('застосунок v' + v + ': великий текст iPhone — масштаб сторінки рівно його', /width=315\b/.test(z) && /initial-scale=1\.24, minimum-scale=1\.24, maximum-scale=1\.24/.test(z), z);
      // 5. v5: рідної панелі на корені немає — вибір квартири й виду на сторінці; v4 (уже встановлений) — без змін
      await A.p.evaluate(() => window.TeploHost.textZoom(1)); await open(A.p, 'history');
      const q = await A.p.evaluate(() => { const s = x => { const e = document.querySelector(x); return !!e && e.getBoundingClientRect().height > 10; }; return { pl: s('.place-sw'), k: s('.kind-sw'), nav: s('.nav'), top: s('header.top') }; });
      ok('застосунок v' + v + ': ' + (v === 5 ? 'квартира й види — на сторінці' : 'квартира й види — на рідній панелі'), q.pl === (v === 5) && q.k === (v === 5) && !q.nav && !q.top, q);
      const m = await A.p.evaluate(() => window.__msgs.filter(x => x.t === 'route').pop()); ok('застосунок v' + v + ': корінь вкладки — up порожній', m.up === '' && m.tab === 'history', m);
      ok('застосунок v' + v + ': ' + (v === 5 ? 'тема сайту — рідним частинам' : 'тему стара збірка не отримує'), v === 5 ? m.th === 'auto' && m.bg === '#111827' : m.th === undefined, { th: m.th, bg: m.bg });
      ok('помилок немає', !A.errs.length, A.errs); await A.ctx.close(); } }
  console.log(`\n${pass} ok, ${fail} fail`); await b.close(); process.exit(fail ? 1 : 0);
})();
