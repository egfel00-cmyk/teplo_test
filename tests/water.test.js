// Учёт воды: проверки, команда для бота Водоканала, стоимость, разбор фото барабана. Только синтетика.
const W = require('../web/src/water.js');
let pass = 0, fail = 0;
const ok = (n, c, x) => { if (c) { pass++; console.log('  OK  ' + n); } else { fail++; console.log(' FAIL ' + n + (x !== undefined ? ' → ' + JSON.stringify(x) : '')); } };
const M = [{ id: 'h1', kind: 'hot', vkId: '555555' }, { id: 'c1', kind: 'cold', vkId: '777777' }];

console.log('Проверка показаний:');
let r = W.check(M, { h1: '120', c1: '300' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('обычный месяц — без замечаний', !W.blocked(r) && r.h1.length === 0 && r.c1.length === 0, r);
r = W.check(M, { h1: '110', c1: '300' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('меньше прошлого — блок', W.blocked(r) && r.h1[0].code === 'less');
r = W.check(M, { h1: '118', c1: '296' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('не изменилось — можно (пустая квартира, бойлер), с пояснением', !W.blocked(r) && r.h1[0].code === 'same');
r = W.check(M, { h1: '160', c1: '300' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('скачок > 25 м³/мес — предупреждение', r.h1.some(x => x.code === 'jump') && !W.blocked(r));
r = W.check(M, { h1: '130', c1: '298' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('горячей намного больше холодной — «не перепутаны ли счётчики»', r.h1.some(x => x.code === 'hot_gt_cold'));
r = W.check(M, { h1: '120,456', c1: '300' }, { date: '2026-10-15', vals: { h1: '118', c1: '296' } }, '2026-11-15');
ok('дробь — подсказка «передают целые кубометры»', r.h1.some(x => x.code === 'fraction' && x.whole === 120));
ok('пустое поле — блок', W.blocked(W.check(M, { h1: '', c1: '1' }, null, '2026-11-15')));

console.log('\nКоманда для бота Водоканала:');
let c = W.vkCommand('905614', ' Іваненко ', M, { h1: '63', c1: '42,7' });
ok('формат /2=рахунок:Прізвище|ID-показання,…', c.ok && c.text === '/2=905614:Іваненко|555555-63,777777-42', c.text);
ok('команда «узнать ID»', c.info === '/1=905614:Іваненко');
c = W.vkCommand('905614', 'Іваненко', [{ id: 'h1', kind: 'hot' }, M[1]], { h1: '63', c1: '42' });
ok('счётчик без ID — в missing, команда не готова', !c.ok && c.missing[0] === 'h1');
ok('без рахунку — noAccount', W.vkCommand('', 'X', M, { h1: '1', c1: '2' }).noAccount);

console.log('\nСтоимость и сроки:');
const p = W.cost(3, 2, '2026-11-02');
ok('холодная 3 м³ + горячая 2 м³ по тарифам с 1.10.2026', Math.abs(p.total - (3 * (48.629 + 20.61) + 2 * (86.32 + 20.61))) < 1e-6, p.total);
ok('с 2027 — новый тариф', W.tariffAt('2027-02-01').supply === 57.504);
ok('до 20 числа окно открыто', W.vkWindow('2026-11-18').open && W.vkWindow('2026-11-18').daysLeft === 2 && !W.vkWindow('2026-11-21').open);

console.log('\nИстория:');
const S = W.series([{ id: 'a', date: '2026-09-15', vals: { h1: '100', c1: '250' } }, { id: 'b', date: '2026-10-15', vals: { h1: '103', c1: '256' } }, { id: 'x', date: '2026-10-01', deleted: true, vals: { h1: '1' } }], M);
ok('потребление между соседними, удалённые не считаются', S.length === 2 && S[1].hot === 3 && S[1].cold === 6 && S[0].hot === null);

console.log('\nФото барабана:');
const L = (text, h) => ({ text, h, score: 0.95 });
ok('8 цифр (5 чёрных + 3 красных) → целые м³', W.fromOcr({ lines: [L('NK-15r', 30), L('00123456', 80), L('2013', 30)] }).value === 123);
ok('с прошлым показанием выбирается целая часть, ближайшая не меньше', W.fromOcr({ lines: [L('0012345', 80)] }, 120).value === 123);
ok('заводской номер с буквами не берётся', W.fromOcr({ lines: [L('AB12345678', 90), L('00321', 70)] }).value === 321);
ok('заводской № рядом с «No», год и «x 0,0001» не берутся — null', W.fromOcr({ lines: [Object.assign(L('No', 77), { y: 1118 }), Object.assign(L('3204434', 65), { y: 1142 }), L('2013', 59), L('x0,0001', 60)] }, 450) === null);
ok('барабан с ведущими нулями важнее заводского №', W.fromOcr({ lines: [L('3204434', 65), L('0050231', 50)] }).value === 502);
ok('нет цифр — null', W.fromOcr({ lines: [L('Heat', 40)] }) === null);

console.log('\nОкно барабана (найдено по цвету):');
const D = (text, o) => Object.assign({ text, votes: 3, score: 0.98, cells: 5 }, o || {});
ok('уверенное окно главнее строк текста', W.fromOcr({ drums: [D('00175', { red: '927', tint: 'red' })], lines: [L('796991', 60)] }).value === 175);
ok('окно отделяет м³ от дробей: 6 чёрных роликов', W.fromOcr({ drums: [D('000815', { red: '33', cells: 6 })] }).value === 815);
ok('показание ≥ 1000 м³ (не путать с заводским №)', W.fromOcr({ drums: [D('01023')] }).value === 1023);
ok('неуверенное окно не перебивает строку цифр', W.fromOcr({ drums: [D('515050', { votes: 1, score: 0.56 })], lines: [L('00064512', 80)] }).value === 64);
ok('строка «0137052» начинается с окна «00137» — берём окно', W.fromOcr({ drums: [D('00137', { votes: 1 })], lines: [L('0137052', 80)] }).value === 137);
let h = W.fromOcr({ drums: [D('0023')] });
ok('полуповорот без прошлого — не выдумываем, просим ввести (0023?)', h.value === null && h.partial === '0023?');
h = W.fromOcr({ drums: [D('0023')] }, 237);
ok('полуповорот с прошлым — наименьшее не меньше прошлого, «проверьте»', h.value === 237 && h.half && !h.sure);
ok('полноширинные цифры из распознавателя', W.fromOcr({ lines: [L('０0502347', 80)] }).value === 502);

console.log('\nИстория по видам и месяцы:');
const S2 = W.series([
  { id: 'a', date: '2026-09-15', vals: { h1: '100', c1: '250' } },
  { id: 'b', date: '2026-10-01', vals: { c1: '254' } },                 // только холодная
  { id: 'c', date: '2026-10-15', vals: { h1: '103', c1: '256' } }], M);
ok('запись только по холодной — горячая считается от своего прошлого', S2[1].hot === null && S2[1].cold === 4 && S2[2].hot === 3 && S2[2].daysHot === 30 && S2[2].cold === 2 && S2[2].daysCold === 14, S2.map(x => [x.hot, x.cold, x.daysHot, x.daysCold]));
const MO = W.monthly(S2, 'cold');
ok('холодная по месяцам: две записи октября складываются', MO.length === 1 && MO[0].ym === '2026-10' && MO[0].m3 === 6 && MO[0].days === 30 && MO[0].cost > 0, MO);
ok('сводка: среднее м³ в месяц', Math.abs(W.summary(MO).perMonth - 6 * 30.44 / 30) < 0.01);

console.log('\nРаскладка фото по водомерам:');
const DR = (text, o) => Object.assign({ text, votes: 3, score: 0.95, cells: 5, x: 0, y: 0, w: 300, h: 60 }, o || {});
let A = W.assign([{ drums: [DR('00437', { tint: 'blue' })], lines: [] }, { drums: [DR('00175', { tint: 'red' })], lines: [] }], M, {});
ok('два фото: по цвету кольца — красное к горячей, синее к холодной', A.by.h1.value === 175 && A.by.c1.value === 437 && A.by.h1.photo === 1 && A.by.h1.why === 'tint' && !A.unused.length, A);
A = W.assign([{ drums: [DR('00175', { tint: 'red', x: 0 }), DR('00437', { tint: 'blue', x: 900 })], lines: [] }], M, {});
ok('одно фото с двумя водомерами — оба окна', A.by.h1.value === 175 && A.by.c1.value === 437 && A.by.c1.photo === 0, A);
const MS = [{ id: 'h1', kind: 'hot', serial: '20123456' }, { id: 'c1', kind: 'cold', serial: '3204434' }];
A = W.assign([{ drums: [DR('00437')], lines: [{ text: '3204434', x: 0, y: 100, w: 200, h: 30 }] }], MS, {});
ok('заводской № на фото главнее всего', A.by.c1 && A.by.c1.value === 437 && A.by.c1.why === 'serial' && !A.by.h1, A);
A = W.assign([{ drums: [DR('00172')], lines: [] }, { drums: [DR('00433')], lines: [] }], M, { h1: '170', c1: '430' });
ok('без цвета и номера — по близости к прошлым показаниям', A.by.h1.value === 172 && A.by.c1.value === 433 && A.by.h1.why === 'prev', A);
A = W.assign([{ drums: [DR('00175')], lines: [] }, { drums: [DR('00437')], lines: [] }], M, {});
ok('подсказок нет — обе раскладки «наугад», просим проверить', A.by.h1.guess && A.by.c1.guess && A.by.h1.why === '', A);
A = W.assign([{ drums: [DR('00175', { tint: 'red' })], lines: [] }, { drums: [DR('00175', { tint: 'red' })], lines: [] }, { drums: [], lines: [{ text: 'Heat' }] }], M, {});
ok('второе фото того же водомера и фото без барабана — не использованы', A.by.h1.value === 175 && !A.by.c1 && A.unused.join() === '1,2', A);

A = W.assign([{ drums: [D('00175', { votes: 1, score: 0.81, tint: 'red' })], lines: [{ text: 'No79699', alts: ['079699'], h: 30, score: 0.9 }] }, { drums: [D('00458', { votes: 1, score: 0.99, tint: 'blue' })], lines: [] }], M, { h1: '55885', c1: '55555' });
ok('прошлые введены с ошибкой (больше) — прочитанное всё равно в поля, по цвету', A.by.h1 && A.by.h1.value === 175 && A.by.h1.less && A.by.c1 && A.by.c1.value === 458 && !A.unused.length, A);
ok('строка «No79699» (заводской №) и её варианты — не показание', W.fromOcr({ drums: [D('00175', { votes: 1, score: 0.81 })], lines: [{ text: 'No79699', alts: ['079699', '79699'], h: 40, score: 0.9 }] }).value === 175);

console.log('\nНачало окна под бликом (два счётчика издалека):');
A = W.assign([{ drums: [DR('00458', { tint: 'blue', x: 900 }), DR('175', { tint: 'red', lead: 2, cells: 3, red: '432' })], lines: [] }], M, {});
ok('КСМ «175» (нули под бликом) и MASTER на одном кадре — оба в поля, горячая с «перевірте»', A.by.h1 && A.by.h1.value === 175 && A.by.h1.lead && !A.by.h1.sure && A.by.c1.value === 458, A);
A = W.assign([{ drums: [DR('00458', { tint: 'blue', x: 900 }), DR('175', { tint: 'red', lead: 2, cells: 3 })], lines: [] }], M, { h1: '1168', c1: '450' });
ok('с прошлым 1168 — тысячи из прошлого: 1175, уверенно', A.by.h1.value === 1175 && A.by.h1.sure && !A.by.h1.lead, A);
const fl = W.fromOcr({ drums: [DR('319', { sure: true, red: '226', cells: 3 })], lines: [{ text: '319226', h: 40, score: 0.95 }] });
ok('одно окно «319» и строка «319226» — 319, а не 31922', fl.value === 319 && fl.lead && !fl.sure, fl);
ok('случайное тёмное пятно «151» без красных и одного голоса — не окно', !W.goodDrum(DR('151', { votes: 1, score: 0.88 })) && !W.goodDrum(DR('151', { score: 0.95 })));


console.log('\nРолик между цифрами, разобранный движком (half):');
const HV = (i, d, o) => Object.assign({ i, d, sc: 0.93, margin: 0.08, rank: d === null ? [9, 8, 1, 2, 3, 4, 5, 6, 7, 0] : [d] }, o || {});
h = W.fromOcr({ drums: [D('00239', { red: '995', half: [HV(4, 9)] })], lines: [L('0023995', 80)] });
ok('пара 9|0 узнана: 239 без прошлого, «перевірте» (half), строка с красными не мешает', h.value === 239 && h.half && !h.sure && h.pair[0].join() === '9,0', h);
h = W.fromOcr({ drums: [D('00502', { red: '980', votes: 1, score: 0.83, half: [HV(4, 2)] })], lines: [L('0050~980', 80)] });
ok('слабое окно, но пара узнана — окно главнее строки «0050~980» (не 509)', h.value === 502 && h.half, h);
h = W.fromOcr({ drums: [D('00502', { half: [HV(4, 2)] })] }, 500);
ok('пара узнана и не меньше прошлого — уверенно', h.value === 502 && h.sure && h.half, h);
h = W.fromOcr({ drums: [D('00502', { half: [HV(4, 2)] })] }, 503);
ok('меньшая цифра пары меньше прошлого — берём большую (503)', h.value === 503 && h.sure, h);
h = W.fromOcr({ drums: [D('00239', { half: [HV(3, 3), HV(4, 9)] })] });
ok('перенос 239→240 (два ролика между цифрами) — 239', h.value === 239 && h.half, h);
h = W.fromOcr({ drums: [D('0023', { red: '995', half: [HV(4, null)] })], lines: [L('0023995', 80)] });
ok('пару не узнали — «0023?», строка «0023995» (4 чёрных + красные) не подставляется', h.value === null && h.partial === '0023?', h);
h = W.fromOcr({ drums: [D('0023', { red: '995', half: [HV(4, null)] })], lines: [L('00239995', 80)] });
ok('пару не узнали, а строка видит на ролик больше и те же красные — берём строку, «перевірте»', h.value === 239 && h.half && !h.sure, h);
h = W.fromOcr({ drums: [D('0023', { half: [HV(4, null, { rank: [9, 1, 2] })] })] }, 237);
ok('не узнали, но есть прошлое 237 — цифра по сходству (9), а не первая подходящая (7)', h.value === 239 && h.half && !h.sure, h);

// литры: красные, совпавшие в 2 из 3 обработок (redSure), идут в показание через запятую
{
  let r = W.fromOcr({ drums: [D('00458', { red: '870', redSure: '87' })] });
  ok('окно 00458 + красные «87» (совпали) → 458 и литры 87 → «458,87»', r.value === 458 && r.frac === '87' && W.withFrac(r.value, r.frac) === '458,87', r);
  r = W.fromOcr({ drums: [D('00458', { red: '870' })] });
  ok('красные не подтверждены второй обработкой — без литров', r.value === 458 && !r.frac, r);
  r = W.fromOcr({ drums: [D('00502', { red: '980', redSure: '98', half: [HV(4, 2)] })] });
  ok('последний чёрный на переходе, взяли меньшую (502) — литры 98 её: 502,98', r.value === 502 && r.frac === '98', r);
  r = W.fromOcr({ drums: [D('00502', { red: '980', redSure: '98', half: [HV(4, 2)] })] }, 503);
  ok('с прошлым 503 взяли большую (503) — литры «98» не её, отбрасываем', r.value === 503 && !r.frac, r);
  const a = W.assign([{ drums: [D('00458', { red: '870', redSure: '870', tint: 'blue' })], lines: [] }], [{ id: 'c1', kind: 'cold' }], {});
  ok('раскладка по водомерам несёт литры', a.by.c1 && a.by.c1.value === 458 && a.by.c1.frac === '870', a.by.c1);
  ok('ввод: «458,870» → «458.870», «0458» → «458», «458,» → «458»; «4,5,6», «1,2345», «абв» — не число',
    W.norm('458,870') === '458.870' && W.norm('0458') === '458' && W.norm('458,') === '458' && W.norm('4,5,6') === null && W.norm('1,2345') === null && W.norm('абв') === null);
  const c = W.check([{ id: 'c1', kind: 'cold' }], { c1: '4,5,6' }, null, '2026-11-02');
  ok('проверка: не число — блок «bad», а не «пусто»', c.c1[0].code === 'bad' && c.c1[0].level === 'block', c);
  const c2 = W.check([{ id: 'c1', kind: 'cold' }], { c1: '440,25' }, { date: '2026-10-15', vals: { c1: '437.900' } }, '2026-11-02');
  ok('проверка с литрами: 440,25 после 437,900 — +3 м³ (целые), подсказка «цілі: 440»', c2.c1.some(x => x.code === 'fraction' && x.whole === 440) && !W.blocked(c2), c2);
}

// лічильник знімали: розхід через період без лічильника не рахується
{
  const ms = [{ id: 'c1', kind: 'cold' }];
  const recs = [{ id: 'a', date: '2026-09-15', vals: { c1: '430' } }, { id: 'b', date: '2026-10-15', vals: { c1: '437' } }, { id: 'c', date: '2026-11-10', vals: { c1: '5' } }];
  let sr = W.series(recs, ms, [{ id: 'g', what: 'c1', from: '2026-10-20', to: '2026-10-25', vTo: '2' }]);
  ok('новый водомер с 2 м³ — +3 от показаний после установки, 16 дней', sr[2].cold === 3 && sr[2].daysCold === 16 && sr[2].fromCold === '2026-10-25', sr[2]);
  sr = W.series(recs, ms, [{ id: 'g', what: 'c1', from: '2026-10-20', to: '2026-10-25' }]);
  ok('показания после установки неизвестны — промежуток не считаем', sr[2].cold === null, sr[2]);
  sr = W.series(recs, ms, [{ id: 'g', what: 'c1', from: '2026-10-20', to: '2026-10-25', vTo: '2', deleted: true }]);
  ok('удалённый период не мешает (5 < 437 — как раньше, без расхода)', sr[2].cold === null && sr[1].cold === 7, sr);
}

console.log('\nВодомір знімали — оценка:');
{
  const recs = [['2025-11-15', 100], ['2026-02-15', 109], ['2026-05-15', 118]].map(([d, v]) => ({ id: d, date: d, vals: { c1: String(v), h1: String(v / 2) } }));
  const g = { from: '2026-05-15', to: '2026-06-14', reason: 'verify', what: 'c1' };
  const e = W.gapWater(g, recs, { id: 'c1', kind: 'cold' }, { today: '2026-11-02' });
  ok('повірка → среднесуточное за 12 мес до снятия: 18 м³ / 181 сут', e.method === 'avg' && Math.abs(e.perDay - 18 / 181) < 1e-6 && e.base.from === '2025-11-15', e);
  ok('30 суток ≈ 2,98 м³, холодная по тарифу 16,032+8,484', e.days === 30 && Math.abs(e.m3 - 2.98) < 0.02 && Math.abs(e.cost - e.m3 * (16.032 + 8.484)) < 0.05, e);
  const n = W.gapWater(Object.assign({}, g, { reason: 'repair' }), recs, { id: 'h1', kind: 'hot' }, { today: '2026-11-02', persons: 2 });
  ok('поломка → норма Харьковводоканала: горячая 3 м³ × 2 особи', n.method === 'norm' && n.norm.hot === 3 && Math.abs(n.perMonth - 6 * 12 / 365.25 * 30.44) < 0.01, n);
  ok('горячая: ХТМ 86,32 + отведение', Math.abs(n.htm - n.m3 * 86.32) < 0.05 && Math.abs(n.vk - n.m3 * 8.484) < 0.05, n);
  ok('без числа прописанных — need persons', W.gapWater(Object.assign({}, g, { reason: 'repair' }), recs, { id: 'c1', kind: 'cold' }, { today: '2026-11-02' }).need === 'persons');
  ok('явный способ «за середнім» главнее причины', W.gapWater(Object.assign({}, g, { reason: 'repair', pay: 'avg' }), recs, { id: 'c1', kind: 'cold' }, { today: '2026-11-02' }).method === 'avg');
  ok('без истории за год — need history', W.gapWater(g, [], { id: 'c1', kind: 'cold' }, { today: '2026-11-02' }).need === 'history');
  const cs = W.gapWater({ from: '2026-09-20', to: '2026-10-10', reason: 'repair' }, recs, { id: 'c1', kind: 'cold' }, { today: '2026-11-02', persons: 1, cfg: { normRow: 'gas_bath' } });
  ok('тариф меняется с 1.10: сентябрь по старому, октябрь по новому; норма «колонка» 9,92', cs.norm.cold === 9.92 && cs.rows.length === 2 && Math.abs(cs.rows[1].cost - cs.rows[1].m3 * (48.629 + 20.61)) < 0.02 && Math.abs(cs.rows[0].cost - cs.rows[0].m3 * (16.032 + 8.484)) < 0.02, cs.rows);
  ok('своя норма из настроек главнее таблицы', W.normOf({ normRow: 'chw_bath', normCold: '5,5' }).cold === 5.5);
}

// 17.11 (@ayo_kvv): кромка окна «1» перед роликами — «100543» → 543 (100 000 м³ не бывает); настоящие 6 роликов «000543» и 5 цифр «10234» — как есть
{
  const d0 = { text: '100543', red: '344', redSure: '344', votes: 2, score: 0.87, sure: true };
  const r1 = W.fromOcr({ lines: [], drums: [d0] }, null);
  ok('барабан «100543» → 543, литры 344', r1 && r1.value === 543 && r1.frac === '344', r1);
  const r2 = W.fromOcr({ lines: [], drums: [Object.assign({}, d0, { text: '000543' })] }, null);
  ok('шесть роликов «000543» → 543', r2 && r2.value === 543, r2);
  const r3 = W.fromOcr({ lines: [], drums: [Object.assign({}, d0, { text: '10234' })] }, null);
  ok('пять цифр «10234» не трогаем', r3 && r3.value === 10234, r3);
}

// 184-я (КСМ ВК-1,5-3 і MASTER у /admin, 22.11): рядок «0017» — обрізаний початок вікна «00176» (0,98, один голос) — віримо вікну;
// показання лише рядком («00459604», вікна немає) — колір друку циферблата поруч (tint рядка) іде в розкладку гаряча/холодна
{
  const ks = { text: '00176', red: '237', redSure: '2', score: 0.983, votes: 1, cells: 12, tint: 'red' };
  const r1 = W.fromOcr({ lines: [{ text: '0017', h: 48, score: 0.95 }, { text: '6', h: 32 }], drums: [{ text: '180', score: 0.41, votes: 1, cells: 3 }, ks] }, null);
  ok('КСМ: «0017» рядком + вікно «00176» → 176, не 17', r1 && r1.value === 176 && r1.drum, r1);
  const r2 = W.fromOcr({ lines: [{ text: '00459604', h: 60, score: 0.97, tint: 'blue' }], drums: [] }, null);
  ok('MASTER рядком «00459604» → 459, колір рядка blue', r2 && r2.value === 459 && r2.tint === 'blue', r2);
  const a = W.assign([{ lines: [{ text: '00459604', h: 60, score: 0.97, tint: 'blue' }], drums: [] }], [{ id: 'h1', kind: 'hot' }, { id: 'c1', kind: 'cold' }], {});
  ok('…розкладка: холодна за кольором (why tint), не гаряча навмання', a.by.c1 && a.by.c1.value === 459 && a.by.c1.why === 'tint' && !a.by.h1, a.by);
}

// 185-я (газ METRIX G4, /admin 21.11): вікно з’їхало на червоні — «195571» (3 голоси) проти «06195» + «57» (2 голоси): 6 цифр без нуля — не 5 чорних роликів
{
  const r = W.fromOcr({ lines: [], drums: [{ text: '195571', red: '8', score: 0.968, votes: 3, tint: 'red', cells: 11 }, { text: '06195', red: '57', score: 0.929, votes: 2, cells: 3 }, { text: '5711', score: 0.802, votes: 1, tint: 'red', cells: 5 }] }, null);
  ok('газ METRIX: «06195» замість «195571» (100 000 м³ не буває)', r && r.value === 6195 && r.digits === '06195', r);
  const e = W.fromOcr({ lines: [], drums: [{ text: '100543', score: 0.95, votes: 2, cells: 6 }] }, null);
  ok('…«100543» (кромка «1» перед нулем) — як і було: 543', e && e.value === 543, e);
}

// 203-я (/admin 30.11–01.12; номери змінено): газ GMS — «1» кромки + невпізнаний ролик у кінці; Apator — «…ma» хвостом і «△P63 T50»; NOVATOR — червоний друк, а водомір один холодний
{
  const gms = { text: '10172', red: '4855', score: 0.903, votes: 5, tint: null, cells: 7, half: [{ i: 5, d: null, sc: 0.763, margin: 0.01, rank: [3, 0, 9, 1, 2, 6, 4, 5, 7, 8], part: 'high' }] };
  const r = W.fromOcr({ lines: [], drums: [gms] }, null);
  ok('GMS: «10172» + «?» → «0172?» (кромка «1»), найближча цифра — 1723 у кінці', r && r.value === null && r.partial === '0172?' && r.best === 1723 && r.bestLast, r);
  const r2 = W.fromOcr({ lines: [], drums: [gms] }, 1715);
  ok('…з прошлими 1715 — 1723 (≥ прошлих)', r2 && r2.value === 1723, r2);
  const r4 = W.fromOcr({ lines: [], drums: [{ text: '101720', red: '78', redSure: '78', score: 0.919, votes: 4, cells: 7, half: [{ i: 5, d: 0, sc: 0.8, margin: 0.055, rank: [0, 3, 9], part: 'high' }] }] }, null);
  ok('…те саме фото в Chrome: «101720», нуль упізнано парою — 1720', r4 && r4.value === 1720, r4);
  const r3 = W.fromOcr({ lines: [], drums: [Object.assign({}, gms, { text: '01720', half: undefined })] }, null);
  ok('…без ролика на переході «01720» — 1720 (як і було)', r3 && r3.value === 1720, r3);
  const ap = [{ text: '11223344', h: 40 }, { text: '00261708ma', alts: ['00261708m'], h: 44, score: 0.95 }, { text: '2018', h: 30 }, { text: 'JS2,5-02', h: 30 }, { text: 'AP63 T50', alts: ['△P63 T50'], h: 28 }, { text: 'x0,0001', h: 24 }];
  const a1 = W.fromOcr({ lines: ap, drums: [{ text: '22725605420', score: 0.79, votes: 1, cells: 18 }] }, null);
  ok('Apator: «00261708ma» → 261, не «△P63 T50» → 6350', a1 && a1.value === 261, a1);
  const M2 = [{ id: 'h1', kind: 'hot' }, { id: 'c1', kind: 'cold' }];
  const a2 = W.assign([{ lines: ap, drums: [] }], M2, {});
  ok('…«T50» на циферблаті — холодна (why tcl)', a2.by.c1 && a2.by.c1.value === 261 && a2.by.c1.why === 'tcl' && !a2.by.h1, a2.by);
  const a5 = W.assign([{ lines: [{ text: '00261708m²', h: 44, score: 0.95 }, { text: 'JS2,5-02', h: 30 }, { text: '△P63750', h: 28 }], drums: [] }], M2, {});
  ok('…«JS2,5-02» без «T50» (T прочитано як 7) — теж холодна', a5.by.c1 && a5.by.c1.value === 261 && !a5.by.h1, a5.by);
  const a6 = W.assign([{ lines: [{ text: '00261708', h: 44, score: 0.95 }, { text: 'AP63T50', h: 28 }], drums: [] }], M2, {});
  ok('…«AP63T50» склеєно — холодна', a6.by.c1 && a6.by.c1.value === 261, a6.by);
  const hot = [{ text: '00143947', h: 44, score: 0.95 }, { text: 'JS90-2,5-02', h: 30 }, { text: 'AP63 T90', h: 28 }];
  const a3 = W.assign([{ lines: hot, drums: [] }], M2, {});
  ok('…«JS90 · T90» — гаряча', a3.by.h1 && a3.by.h1.value === 143 && !a3.by.c1, a3.by);
  const uni = W.assign([{ lines: [{ text: '00382555', h: 40 }, { text: 'T30/T90', h: 20 }], drums: [] }], M2, {}).by, ux = uni.h1 || uni.c1;
  ok('…«T30/T90» (універсальний) — підказки немає: навмання (guess)', ux && ux.value === 382 && ux.guess && ux.why === '', uni);
  const nov = W.assign([{ lines: [{ text: 'NOVATOR', h: 30 }, { text: 'T30/T90', h: 20 }], drums: [{ text: '00382', red: '555', score: 0.996, votes: 2, tint: 'red', cells: 7 }] }], [{ id: 'c1', kind: 'cold' }], {});
  ok('NOVATOR: червоне кільце, а водомір один холодний — 382 йому', nov.by.c1 && nov.by.c1.value === 382, nov);
  const nov2 = W.assign([{ lines: [], drums: [{ text: '00382', red: '555', score: 0.996, votes: 2, tint: 'red', cells: 7 }] }], M2, {});
  ok('…є гарячий — червоне кільце йде в гарячу (як і було)', nov2.by.h1 && nov2.by.h1.value === 382 && !nov2.by.c1, nov2.by);
}

console.log(`\nИтог: ${pass} OK, ${fail} FAIL`);
process.exit(fail ? 1 : 0);
