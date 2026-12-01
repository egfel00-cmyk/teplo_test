// 202-а (власник 01.12 12:04: «добавил горячий счётчик, вписал 65 — удалил, а в холодной стало 65, было до 1 куба — баг»): журнал показав —
// «Зберегти» з порожньою холодною зупинялось на «Впишіть показання», фокус стрибав на поле холодної, і людина вписувала туди те саме число.
// Тепер порожній водомір не зупиняє збереження, коли вписано інший: зберігаємо лише вписані, холодна лишається як була.
// node e2e_wnpart.cjs  (сайт 127.0.0.1:8013)
const { chromium } = require('playwright'); const demo = require('./demo.cjs');
const U = 'http://127.0.0.1:8013/';
let pass = 0, fail = 0; const ok = (n, c, x) => { if (c) { pass++; console.log('  OK  ' + n); } else { fail++; console.log(' FAIL ' + n + (x !== undefined ? ' → ' + JSON.stringify(x) : '')); } };
(async () => {
  const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 390, height: 844 }, locale: 'uk-UA' })).newPage(); p.setDefaultTimeout(6000);
  const errs = []; p.on('pageerror', e => errs.push(e.message));
  const d = new Date().toISOString().slice(0, 10), s = demo({ today: d });
  // новий гарячий водомір без показань (як щойно додав власник)
  s.places[0].water.meters.push({ id: 'hnew', kind: 'hot', name: 'Тамбур', serial: '', vkId: '', verifiedUntil: '' });
  s.water = (s.water || []).filter(w => w.date !== d);
  await p.goto(U); await p.evaluate(s => { localStorage.clear(); localStorage.setItem('teplo.v1', JSON.stringify(s)); }, s); await p.reload(); await p.waitForTimeout(400);
  await p.evaluate(() => { location.hash = '#water-hot'; }); await p.waitForTimeout(600);
  await p.evaluate(() => { location.hash = '#wnew'; }); await p.waitForTimeout(900);
  const cold0 = await p.evaluate(() => { const s = JSON.parse(localStorage.getItem('teplo.v1')); return s.places[0].water.meters.filter(m => m.kind === 'cold' && !m.deleted).map(m => m.id); });
  await p.fill('#wn-hnew', '65'); await p.click('[data-key=wn-save]'); await p.waitForTimeout(800);
  const st = await p.evaluate(() => JSON.parse(localStorage.getItem('teplo.v1')));
  const rec = (st.water || []).filter(w => !w.deleted && w.date === new Date().toISOString().slice(0, 10) && !w.base)[0];
  ok('вписали лише новий гарячий — збережено з першого натискання', !!rec && rec.vals.hnew === '65', rec);
  ok('…у записі немає значень інших водомірів (холодна не стала 65)', !!rec && Object.keys(rec.vals).every(k => k === 'hnew') && cold0.every(id => rec.vals[id] === undefined), rec && rec.vals);
  ok('…без помилок сторінки', !errs.length, errs);
  console.log(`\nИтог: ${pass} OK, ${fail} FAIL`); await b.close(); process.exit(fail ? 1 : 0);
})();
