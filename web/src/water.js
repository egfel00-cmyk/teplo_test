/*
 * Теплосервис — учёт воды (Харьков): водомеры квартиры, проверка показаний, стоимость, подготовка передачи.
 * Куда: холодная и горячая — КП «Харківводоканал» до 20 числа (горячая — для водоотведения);
 *       горячая — ещё и КП «ХТМ» (за саму горячую воду).
 * Бот Водоканала @hvk_user_bot принимает: /2=РАХУНОК:Прізвище|ID1-показання,ID2-показання (ID — из ответа на /1=…).
 * Без DOM: работает в браузере и в node (тесты).
 */
(function (root) {
  'use strict';
  var VK_BOT = 'https://t.me/hvk_user_bot', VK_CABINET = 'https://billing.vodokanal.kharkov.ua', VK_DEADLINE = 20;
  // ₴/м³ с НДС; меняется с даты: с 01.10.2026 — решение исполкома Харьковского горсовета № 509 от 23.09.2026 (тарифы КП «ХТМ»; в анонсе 07.08 было 49,446 / 20,82),
  // с 01.01.2027 — утверждено исполкомом 12.11.2026; горячая вода — тариф ХТМ из платёжки
  var TARIFFS = [
    { from: '2000-01-01', supply: 16.032, drain: 8.484 },
    { from: '2026-10-01', supply: 48.629, drain: 20.61 },
    { from: '2027-01-01', supply: 57.504, drain: 27.992 }
  ];
  var HOT = 86.32;

  function num(v) { if (v === null || v === undefined || v === '') return null; var n = Number(String(v).replace(',', '.').replace(/\s/g, '')); return isFinite(n) ? n : null; }
  function tariffAt(date, custom) {
    var t = TARIFFS[0]; TARIFFS.forEach(function (x) { if (String(date || '') >= x.from) t = x; });
    var c = custom || {};
    return { supply: num(c.supply) || t.supply, drain: c.drain === 0 ? 0 : num(c.drain) || t.drain, hot: num(c.hot) || HOT };   // drain 0 — водовідведення немає (тариф квартири з платіжки)
  }
  /** Стоимость за объём: холодная = водоснабжение + отведение; горячая = тариф ХТМ + отведение Водоканала. */
  function cost(dCold, dHot, date, custom) {
    var t = tariffAt(date, custom), c = Math.max(0, dCold || 0), h = Math.max(0, dHot || 0);
    var parts = { coldSupply: c * t.supply, coldDrain: c * t.drain, hot: h * t.hot, hotDrain: h * t.drain };
    parts.vk = parts.coldSupply + parts.coldDrain + parts.hotDrain; parts.htm = parts.hot; parts.total = parts.vk + parts.htm;
    return parts;
  }

  /** Целые кубометры: красные цифры (литры) не передают — «1234,567» → 1234. */
  function whole(v) { var n = num(v); return n === null ? null : Math.floor(n + 1e-9); }

  /**
   * Проверка новых показаний против прошлых.
   * meters: [{id, kind}], vals: {id: '123'}, prev: {date, vals}. → {id: [{code, level:'block'|'warn'|'info', ...}]}
   */
  function check(meters, vals, prev, date) {
    var out = {}, days = prev && prev.date && date ? Math.max(1, Math.round((Date.parse(date) - Date.parse(prev.date)) / 864e5)) : null;
    var d = {};
    meters.forEach(function (m) {
      var list = [], raw = vals[m.id], v = num(raw), p = prev && prev.vals ? num(prev.vals[m.id]) : null;
      if (raw !== null && raw !== undefined && String(raw).trim() !== '' && norm(raw) === null) { out[m.id] = [{ code: 'bad', level: 'block' }]; return; }
      if (v === null) { out[m.id] = [{ code: 'empty', level: 'block' }]; return; }
      if (v < 0) list.push({ code: 'neg', level: 'block' });
      if (v !== Math.floor(v)) list.push({ code: 'fraction', level: 'info', whole: Math.floor(v) });
      if (p !== null) {
        var dv = whole(v) - whole(p); d[m.id] = dv;
        if (dv < 0) list.push({ code: 'less', level: 'block', prev: p });
        else if (dv === 0) list.push({ code: 'same', level: 'info' });
        else if (days && dv / days * 30 > 25) list.push({ code: 'jump', level: 'warn', perMonth: Math.round(dv / days * 30) });   // > 25 м³ в месяц на один счётчик — редкость для квартиры
      }
      out[m.id] = list;
    });
    // горячей вдвое больше холодной — чаще всего перепутаны счётчики
    var hot = 0, cold = 0, hasHot = false, hasCold = false;
    meters.forEach(function (m) { if (d[m.id] === undefined) return; if (m.kind === 'hot') { hot += d[m.id]; hasHot = true; } else { cold += d[m.id]; hasCold = true; } });
    if (hasHot && hasCold && hot >= 3 && hot > cold * 2) meters.forEach(function (m) { if (m.kind === 'hot' && out[m.id]) out[m.id].push({ code: 'hot_gt_cold', level: 'warn' }); });
    return out;
  }
  function blocked(issues) { return Object.keys(issues).some(function (k) { return issues[k].some(function (x) { return x.level === 'block'; }); }); }

  /** Команда для бота Водоканала. Счётчики без ID — в missing (их ID человек узнаёт командой /1=). */
  function vkCommand(account, surname, meters, vals) {
    var acc = String(account || '').replace(/\D/g, ''), sn = String(surname || '').trim(), parts = [], missing = [];
    meters.forEach(function (m) { var v = whole(vals[m.id]); if (v === null) return; if (!m.vkId) { missing.push(m.id); return; } parts.push(String(m.vkId).replace(/\D/g, '') + '-' + v); });
    return { ok: !!acc && !!sn && parts.length > 0 && !missing.length, text: '/2=' + acc + ':' + sn + '|' + parts.join(','), info: '/1=' + acc + ':' + sn, missing: missing, noAccount: !acc || !sn };
  }

  /** Окно передачи в Водоканал: до 20 числа текущего месяца. */
  function vkWindow(today) {
    var day = Number(String(today).slice(8, 10)), left = VK_DEADLINE - day;
    return { open: day <= VK_DEADLINE, daysLeft: left, deadline: String(today).slice(0, 8) + VK_DEADLINE };
  }

  function daysBetween(a, b) { return Math.max(1, Math.round((Date.parse(b) - Date.parse(a)) / 864e5)); }
  /**
   * Записи квартиры по дате; потребление по каждому счётчику — от его прошлого показания (запись может быть только
   * по горячей или только по холодной), вместе по видам. hot/cold = null, если по этому виду сравнить не с чем.
   * days — от прошлой записи; daysHot/daysCold и fromHot/fromCold — от прошлых показаний этого вида.
   * gaps — периоды без лічильника [{what: id водоміра, from, to, vTo}]: розхід через них не рахується.
   */
  function series(records, meters, gaps) {
    var rs = records.filter(function (r) { return r && !r.deleted; }).sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : (a.base ? -1 : b.base ? 1 : (a.createdAt || '') < (b.createdAt || '') ? -1 : 1); });
    var last = {}, gs = (gaps || []).filter(function (g) { return g && !g.deleted && g.from; });
    return rs.map(function (r, i) {
      var p = i ? rs[i - 1] : null, by = {}, sum = { hot: 0, cold: 0 }, any = { hot: false, cold: false }, from = { hot: '', cold: '' };
      meters.forEach(function (m) {
        var v = whole(r.vals && r.vals[m.id]), k = m.kind === 'hot' ? 'hot' : 'cold', l = last[m.id];
        if (v === null) return;
        // водомір знімали після прошлого показання: рахуємо від показань після встановлення, невідомі — проміжок пропускаємо
        if (l) {
          var g = gs.filter(function (x) { return x.what === m.id && x.from >= l.date && x.from < r.date; }).sort(function (a, b) { return a.from < b.from ? -1 : 1; }).slice(-1)[0];
          if (g) l = g.to && g.to <= r.date && whole(g.vTo) !== null ? { v: whole(g.vTo), date: g.to } : null;
        }
        if (l && v >= l.v) { by[m.id] = v - l.v; sum[k] += v - l.v; any[k] = true; if (l.date > from[k]) from[k] = l.date; }
        last[m.id] = { v: v, date: r.date };
      });
      return { rec: r, prev: p, by: by, hot: any.hot ? sum.hot : null, cold: any.cold ? sum.cold : null,
        days: p ? daysBetween(p.date, r.date) : null,
        fromHot: from.hot || null, fromCold: from.cold || null,
        daysHot: from.hot ? daysBetween(from.hot, r.date) : null, daysCold: from.cold ? daysBetween(from.cold, r.date) : null };
    });
  }

  /**
   * Потребление по месяцам для статистики: месяц — по дате снятия (так считают и Водоканал, и квитанция),
   * несколько записей за месяц складываются. kind: 'hot'|'cold'. → [{ym, m3, days, cost, perMonth, from, to}]
   */
  function monthly(ser, kind, custom) {
    var by = {}, hot = kind === 'hot';
    ser.forEach(function (x) {
      var d = hot ? x.hot : x.cold, days = hot ? x.daysHot : x.daysCold, from = hot ? x.fromHot : x.fromCold;
      if (d === null || d === undefined || !days) return;
      var ym = String(x.rec.date).slice(0, 7), b = by[ym] || (by[ym] = { ym: ym, m3: 0, days: 0, cost: 0, from: from, to: x.rec.date });
      b.m3 += d; b.days += days; if (from < b.from) b.from = from; if (x.rec.date > b.to) b.to = x.rec.date;
      b.cost += (hot ? cost(0, d, x.rec.date, custom) : cost(d, 0, x.rec.date, custom)).total;
    });
    return Object.keys(by).sort().map(function (k) { var b = by[k]; b.perMonth = b.days ? b.m3 / b.days * 30.44 : null; return b; });
  }
  /** Сводка для статистики и советов: среднее м³ и ₴ в месяц за последние до 12 месяцев с данными. */
  function summary(months) {
    // 148-а (власник 14.11: «в выборку по среднему бери максимум 12 мес»): не 12 записів, а 365 днів до останніх показань; період на краю — частково
    if (!months.length) return null;
    var last = months[months.length - 1], end = Date.parse(last.to), start = end - 365 * 864e5, m3 = 0, days = 0, uah = 0;
    months.forEach(function (b) {
      var bt = Date.parse(b.to), bf = b.from ? Date.parse(b.from) : bt - (b.days || 0) * 864e5, bd = Math.max(1, Math.round((bt - bf) / 864e5));
      var ov = Math.round((Math.min(bt, end) - Math.max(bf, start)) / 864e5); if (ov <= 0) return;
      var f = Math.min(1, ov / bd); m3 += b.m3 * f; uah += b.cost * f; days += Math.min(ov, b.days || ov);
    });
    if (!days) return null;
    return { months: Math.max(1, Math.min(12, Math.round(days / 30.44))), m3: m3, uah: uah, perMonth: m3 / days * 30.44, uahMonth: uah / days * 30.44, last: last };
  }

  /**
   * Показание водомера по тексту с фото (барабаны). Берём самую крупную строку из 4–9 цифр без букв (не заводской номер);
   * 8 цифр подряд = 5 чёрных (м³) + 3 красных (литры) — отбрасываем литры; с прошлым показанием выбираем длину целой части,
   * при которой значение не меньше прошлого и ближе всего к нему.
   */
  // Барабан водоміра: 5 чорних цифр (м³) + червоні (дроби). Заводський № (поруч «№»/«No»), рік випуску й цифри
  // на циферблаті — не показання. Не впевнені — повертаємо null: краще попросити ввести, ніж підставити чуже число.
  function fromOcr(res, prevVal) {
    // окно барабана (по цвету) главнее строк текста, только если прочитано уверенно; иначе — сверяем со строкой цифр
    var dr = fromDrum(res, prevVal), ln = fromLines(res, prevVal);
    if (dr && dr.value !== null && dr.strong) return dr;
    // ролик между цифрами разобран по окну: строка текста его не видит («0050~980», «0050980» — уже с красными) — верим окну;
    // не узнали цифру — строка годится, только если совпала со всеми видимыми цифрами окна
    if (dr && dr.pair && dr.value !== null && /^0/.test(dr.digits)) return dr;
    if (dr && dr.rolls && dr.partial && /^0/.test(dr.digits) && (dr.strong || dr.digits.length >= 4)) {
      // строка годится, только если в ней на один чёрный ролик больше, чем в окне, а хвост — те же красные: «0050980» —
      // это 4 чёрных + красные (первая красная на переходе всегда 9), а не «00509»
      var pat = new RegExp('^' + dr.partial.replace('?', '\\d')), red0 = String(dr.red || ''), lnd = ln ? ln.digits : '';
      if (ln && red0 && lnd.length === dr.partial.length + red0.length && lnd.slice(-red0.length) === red0 && pat.test(lnd)) {
        var o3 = { value: Number(lnd.slice(0, dr.partial.length)), digits: lnd.slice(0, dr.partial.length), red: red0, sure: false, half: true, drum: true, tint: dr.tint };
        if (prevVal === null || prevVal === undefined || prevVal === '' || o3.value >= Math.floor(num(prevVal))) return o3;
      }
      return dr;
    }
    // 184-я (КСМ у /admin): рядок тексту — обрізаний початок вікна («0017» при вікні «00176», 0,98): вікно бачило більше — йому й віримо
    if (ln && dr && dr.value !== null && !dr.half && dr.digits.length >= 5 && ln.digits.length < dr.digits.length && dr.digits.indexOf(ln.digits) === 0) return dr;
    if (ln && dr && dr.value === ln.value) { ln.sure = true; ln.drum = true; ln.red = dr.red; ln.frac = dr.frac; ln.tint = dr.tint; ln.lead = dr.lead && !dr.sure; return ln; }
    // начало окна под бликом: строка текста («175432») видит то же, что окно, — окну и верим (оно отделило м³ от дробей)
    if (dr && dr.lead && dr.value !== null) return dr;
    // строка «0137052» начинается с цифр окна «00137» — окно отделило м³ от дробей, ему и верим
    if (ln && dr && dr.value !== null && dr.digits.length >= 4 && ln.digits.replace(/^0+/, '').indexOf(String(dr.value)) === 0) { dr.sure = !dr.half; return dr; }
    if (ln) return ln;
    if (dr) { dr.sure = false; return dr; }
    return null;
  }
  function fromLines(res, prevVal) {
    var lines = (res && res.lines) || [], best = null, p = num(prevVal);
    var serialY = lines.filter(function (l) { return /^(N[oо0º]|№)\.?$/i.test(String(l.text || '').trim()); }).map(function (l) { return l.y != null ? l.y : (l.box ? l.box[1] : null); });
    lines.forEach(function (l) {
      // «No796991» / «№ 796991» — заводской № одной строкой: не показание, и её варианты распознавания (без «No») — тоже
      if (/^\s*(N[oо0º°]|№)\s*\.?\s*\d/i.test(String(l.text || ''))) return;
      var ly = l.y != null ? l.y : (l.box ? l.box[1] : null);
      var nearSerial = ly != null && serialY.some(function (y) { return y != null && Math.abs(y - ly) < (l.h || 40) * 1.5; });
      [l.text].concat(l.alts || []).forEach(function (tx) {
        var s = String(tx || '').replace(/[０-９]/g, function (c) { return String.fromCharCode(c.charCodeAt(0) - 0xFEE0); }).replace(/[Oo]/g, '0').replace(/[Il|]/g, '1');
        // 203-я (Apator JS2,5, /admin 30.11): «00261708ma» — одиниця «m³» хвостом (рядок відкидали, а «△P63 T50» дав 6350) — хвіст знімаємо
        var tl = s.match(/^\s*(0[\d\s]{4,}\d)\s*[A-Za-zА-Яа-я³'"”’]{1,3}\.?\s*$/); if (tl) s = tl[1];
        if (/[A-Za-zА-Яа-яІіЇїЄє]{2}/.test(s) || /[,.]\d{3,}/.test(s)) return;   // подписи, «x 0,0001»
        if (/\d\s*[A-Za-zА-Яа-яІіЇїЄєΔ△∆]+\s*\d/.test(s)) return;   // «△P63 T50», «R40/H160» — числа, розділені літерою: класи на циферблаті, не показання
        var dg = s.replace(/\D/g, '');
        if (dg.length < 4 || dg.length > 9) return;
        if (/^(19|20)\d\d$/.test(dg)) return;                       // рік випуску
        var lead0 = dg.charAt(0) === '0';
        if (nearSerial || (dg.length === 7 && !lead0) || (dg.length >= 8 && !lead0)) return;   // заводський №
        var score = (l.h || 1) * (l.score || 1) * (lead0 ? 1.5 : 1) * (dg.length >= 5 ? 1.2 : 1);
        if (!best || score > best.score) best = { digits: dg, score: score, tint: l.tint || null };
      });
    });
    if (!best) return null;
    var d = best.digits, value;
    if (p !== null) {
      var cands = [];
      for (var k = Math.max(1, d.length - 4); k <= d.length; k++) { var v = Number(d.slice(0, k)); if (v >= Math.floor(p) && v - p < 500) cands.push(v); }
      if (!cands.length) return null;
      value = Math.min.apply(null, cands);
    } else value = Number(d.length >= 8 ? d.slice(0, d.length - 3) : d.slice(0, Math.min(5, d.length)));
    return { value: value, digits: d, sure: p !== null, tint: best.tint };
  }

  /**
   * Окно барабана, найденное движком по цвету (res.drums): text — цифры чёрных роликов, red — красных.
   * Число роликов оцениваем по пропорциям окна (cells): прочитано меньше — один ролик между цифрами (полуповорот);
   * тогда по правилу берём меньшую цифру, а с прошлым показанием — наименьшее значение не меньше прошлого.
   * → {value, digits, red, sure, half, tint, partial, lead} | null (окна нет — разбираем строки текста как раньше)
   *   lead — начало окна под бликом: value собрано из 3 видимых цифр (+ тысячи из прошлого показания)
   */
  function fromDrum(res, prevVal) {
    var ds = ((res && res.drums) || []).filter(function (d) { return d && String(d.text || '').length >= 3; });
    if (!ds.length) return null;
    // 185-я (газ METRIX G4, /admin 21.11): «195571» (вікно з’їхало на червоні, 3 голоси) обігнало «06195» — 6 цифр без нуля попереду — це вже не 5 чорних роликів
    // (100 000 м³ на квартирному лічильнику не буває): такому вікну менше віри; «10…» (кромка перед нулем, нижче) — не чіпаємо
    var q = function (d) { var t = String(d.text).replace(/\D/g, ''); return (d.votes || 0) + (d.score || 0) + (/^0/.test(t) ? 1 : 0) + (t.length >= 4 && t.length <= 6 ? 0.5 : 0) - (t.length === 6 && !/^(0|10)/.test(t) ? 1.5 : 0); };
    ds.sort(function (a, b) { return q(b) - q(a); });
    var d = ds[0], dg = String(d.text).replace(/\D/g, ''), p = num(prevVal), red = String(d.red || '').replace(/\D/g, '');
    if (dg.length >= 7) { red = red || dg.slice(dg.length - 3); dg = dg.slice(0, dg.length - 3); }   // захватили и красные
    // 17.11 (@ayo_kvv, NOVATOR ЛК-15Х боком): синяя кромка окна читается «1» перед роликами — «100543» вместо «00543».
    // 100 000 м³ и больше на квартирном (и домовом) водомере не бывает — «1» перед нулём отбрасываем
    // 203-я (газ GMS-ARSENAL G2.5, /admin 30.11: «10172» + ролик, не впізнаний у кінці; людина вписала 1720): невпізнаний ролик за текстом —
    // теж ролик вікна: «1» кромки + «0172» + «?» = 6 роликів, а чорних 5 — «1» кромку відкидаємо й місця роликів зсуваємо
    // Той самий знімок у Chrome: «101720» — нуль у кінці впізнано парою (half з d) — теж кромка: рахуємо всі ролики, і впізнані на переході
    var hsh = 0, miss0 = (d.half || []).filter(function (x) { return x && (x.d === null || x.d === undefined); }).length, h0 = (d.half || []).some(function (x) { return x && x.i <= 1; });
    if (dg.length >= 6 && /^10/.test(dg) && !(d.half && d.half.length)) dg = dg.slice(1);
    else if (dg.length >= 5 && d.half && d.half.length && !h0 && dg.length + miss0 >= 6 && /^10/.test(dg)) { dg = dg.slice(1); hsh = 1; }
    // литры: красные цифры, совпавшие в двух обработках из трёх (redSure) — до 3 штук, подряд с начала
    var frac = String(d.redSure || '').replace(/\D/g, '').slice(0, 3);
    // меньше цифр, чем роликов, и начало окна видно (ведущий ноль) — последний ролик между цифрами
    // ведущие ролики закрыл блик: 3 цифры без нуля впереди, окно найдено уверенно — это хвост числа, впереди обычно нули;
    // с прошлым показанием — тысячи берём из него (1168 и «175» → 1175), без прошлого — нули, но «перевірте»
    if (dg.length === 3 && !/^0/.test(dg) && (d.lead || d.sure) && (d.votes || 0) >= 2) {
      var tail = Number(dg), lo = { value: tail, digits: dg, red: red, frac: frac, sure: false, strong: false, half: false, lead: true, tint: d.tint || null, drum: true };
      if (p !== null) {
        var pf0 = Math.floor(p + 1e-9), th = Math.floor(pf0 / 1000) * 1000, c3 = [th + tail, th + 1000 + tail].filter(function (v) { return v >= pf0 && v - pf0 < 500; });
        if (c3.length) { lo.value = c3[0]; lo.sure = true; } else lo.less = tail < pf0;
      }
      return lo;
    }
    var strong = dg.length >= 4 && (d.votes || 0) >= 2 && (d.score || 0) >= 0.9 && /^0/.test(dg);
    // ролик между цифрами разобран движком (d.half): узнанная пара — в тексте меньшая цифра; не узнали — на её месте «?»
    var hv = (d.half || []).map(function (x) { if (!hsh || !x) return x; var y = {}; for (var kk in x) y[kk] = x[kk]; y.i = x.i - hsh; return y; }).filter(function (x) { return x && x.i >= 0 && x.i <= dg.length; });
    if (hv.length) {
      var miss = hv.filter(function (x) { return x.d === null || x.d === undefined; });
      var o2 = { value: Number(dg), digits: dg, red: red, frac: frac, sure: false, strong: strong, half: true, tint: d.tint || null, drum: true, pair: hv.map(function (x) { return x.d === null || x.d === undefined ? null : [x.d, (x.d + 1) % 10]; }) };
      if (!miss.length) {
        if (p !== null) {
          // с прошлым: меньшая цифра пары, а если она меньше прошлого — большая (прошлый раз взяли её)
          var pf1 = Math.floor(p + 1e-9), up = Number(dg) + 1;
          if (o2.value >= pf1 && o2.value - pf1 < 100) o2.sure = true;
          else if (up >= pf1 && up - pf1 < 100 && hv.length === 1 && hv[0].i === dg.length - 1) { o2.value = up; o2.sure = true; o2.frac = ''; }   // взяли большую — литры «9xx» уже не её
          else if (o2.value < pf1) o2.less = true;
        }
        return o2;
      }
      if (miss.length === 1) {
        var at = miss[0].i, mk = function (k) { return Number(dg.slice(0, at) + k + dg.slice(at)); };
        if (p !== null) {
          // с прошлым: цифры по сходству с роликом — первая, при которой не меньше прошлого и недалеко от него
          var pf2 = Math.floor(p + 1e-9), rk = (miss[0].rank || []).concat([0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
          for (var r2 = 0; r2 < rk.length; r2++) { var v2 = mk(rk[r2]); if (v2 >= pf2 && v2 - pf2 < 100) { o2.value = v2; o2.digits = dg.slice(0, at) + rk[r2] + dg.slice(at); o2.frac = ''; return o2; } }
        }
        // best — цифра, найближча за формою (rank[0]): газ без прошлих бере її з позначкою «перевірте останній ролик», а не число з іншого рядка
        var rk0 = (miss[0].rank || [])[0], bd = rk0 === undefined || rk0 === null ? null : dg.slice(0, at) + rk0 + dg.slice(at);
        return { value: null, partial: dg.slice(0, at) + '?' + dg.slice(at), digits: dg, red: red, half: true, rolls: true, tint: o2.tint, drum: true, strong: strong, best: bd === null ? null : Number(bd), bestDigits: bd, bestLast: at === dg.length };
      }
    }
    var exp = d.cells || 5, half = /^0/.test(dg) && dg.length < Math.min(exp, 5);
    var out = { value: Number(dg), digits: dg, red: red, frac: half ? '' : frac, sure: strong && !half, strong: strong, half: half, tint: d.tint || null, drum: true };
    if (p !== null) {
      var pf = Math.floor(p + 1e-9);
      if (half || out.value < pf) {
        // недочитанный последний ролик: дописываем цифру — наименьшее значение не меньше прошлого
        for (var k = 0; k <= 9; k++) { var v = Number(dg + k); if (v >= pf && v - pf < 100) { out.value = v; out.half = true; out.sure = false; out.frac = ''; return out; } }
        if (out.value < pf) { out.sure = false; out.less = true; }
      } else if (out.value - pf > 500) out.sure = false;
      else if ((d.votes || 0) >= 2) out.sure = true;
      return out;
    }
    if (half) return { value: null, partial: dg + '?', digits: dg, red: red, half: true, tint: out.tint, drum: true, strong: strong };
    return out;
  }

  /** Окну барабана можно верить при раскладке (а не случайному тёмному пятну). */
  function goodDrum(d) {
    var t = String((d && d.text) || '').replace(/\D/g, '');
    if (t.length === 3 && !/^0/.test(t)) return !!(d.lead || d.sure) && (d.votes || 0) >= 2 && (d.score || 0) >= 0.9;   // начало под бликом
    return t.length >= 4 && ((d.votes || 0) >= 2 || (d.score || 0) >= 0.9);
  }
  function center(o) { return { x: (o.x || 0) + (o.w || 0) / 2, y: (o.y || 0) + (o.h || 0) / 2 }; }
  /** Клас температури з написів циферблата: «T30»/«T50» — холодна, «T90»/«T130»/«JS90» — гаряча; обидва або нічого — null. */
  function tclass(lines) {
    var s = (lines || []).map(function (l) { return [l.text].concat(l.alts || []).join(' '); }).join(' ').toUpperCase().replace(/[ТТ]/g, 'T');
    // «AP63T50» — OCR склеює клас тиску з класом температури; Apator «JS2,5-02» — холодна, «JS90-2,5-02» — гаряча
    var hot = /(?:^|[^A-Z])T\s?(?:90|95|130|150)(?![0-9])|JS\s?-?\s?90|(?:^|\D)90\s?°\s?C/.test(s), cold = /(?:^|[^A-Z])T\s?(?:30|50)(?![0-9])|(?:^|[^A-Z])JS\s?-?\s?[1-9][,.]\d|(?:^|\D)30\s?°\s?C/.test(s);
    return hot === cold ? null : hot ? 'hot' : 'cold';
  }
  /**
   * Пачка фото → показания по водомерам. photos: [{lines, drums}] (TeploOCR.read с {all:true}); meters: [{id, kind, serial}];
   * prev: {meterId: прошлое показание}. На одном фото может быть несколько водомеров (каждое уверенное окно — отдельно).
   * Чьё окно: заводской № на фото (на фото с несколькими окнами — ближайшему окну) → цвет кольца (красное — горячая,
   * синее — холодная) → близость к прошлому (не меньше и ненамного больше).
   * → { by: {meterId: {value, partial, photo, sure, half, why: 'serial'|'tint'|'prev'|'', guess}}, unused: [индексы фото] }
   *   guess — другой водомер подходил так же хорошо (могли перепутать), why '' — подсказок не было вовсе.
   */
  function assign(photos, meters, prev) {
    prev = prev || {};
    var serials = meters.map(function (m) { return { m: m, s: String(m.serial || '').replace(/\D/g, '') }; }).filter(function (x) { return x.s.length >= 5; });
    var cands = [];
    (photos || []).forEach(function (ph, i) {
      if (!ph) return;
      var ds = (ph.drums || []).filter(function (d) { return String(d.text || '').replace(/\D/g, '').length >= 3; }), good = ds.filter(goodDrum), seen = [];
      (ph.lines || []).forEach(function (l) {
        var dg = [l.text].concat(l.alts || []).join(' ').replace(/[OoОо]/g, '0').replace(/\D/g, '');
        serials.forEach(function (x) { if (dg.indexOf(x.s) >= 0) seen.push({ m: x.m, at: center(l) }); });
      });
      if (good.length >= 2) good.forEach(function (d) { cands.push({ photo: i, res: { drums: [d], lines: [] }, drum: d, seen: seen, multi: good }); });
      else cands.push({ photo: i, res: ph, drum: good[0] || ds[0] || null, seen: seen, multi: null, tcl: tclass(ph.lines) });
    });
    var pairs = [];
    cands.forEach(function (c, ci) {
      meters.forEach(function (m) {
        var p = prev[m.id] !== undefined && prev[m.id] !== '' ? prev[m.id] : null, r = fromOcr(c.res, p);
        if (!r) return;
        var sc = r.value !== null ? 10 : 3, why = '', veto = false;
        c.seen.forEach(function (x) {
          // на фото с несколькими окнами номер относится к ближайшему окну
          var mine = !c.multi || c.multi.every(function (o) { if (o === c.drum) return true; var a = center(c.drum), b = center(o); return Math.hypot(a.x - x.at.x, a.y - x.at.y) <= Math.hypot(b.x - x.at.x, b.y - x.at.y); });
          if (!mine) return;
          if (x.m.id === m.id) { sc += 100; why = 'serial'; } else { sc -= 100; veto = true; }
        });
        var tint = (c.drum && c.drum.tint) || r.tint;
        // 203-я (NOVATOR з червоним друком, /admin 30.11): у квартирі лише холодний — червоне кільце не забороняє; колір рахуємо, лише коли є водомір того виду
        var hasK = function (hot) { return meters.some(function (mm) { return (mm.kind === 'hot') === hot; }); };
        if ((tint === 'red' || tint === 'blue') && hasK(tint === 'red')) { if ((tint === 'red') === (m.kind === 'hot')) { sc += 20; why = why || 'tint'; } else { sc -= 20; veto = true; } }
        // клас температури на циферблаті (Apator «T50» — холодна, «T90»/«JS90» — гаряча; обидва — універсальний): лише одне вікно на фото
        if (c.tcl && !c.multi && hasK(c.tcl === 'hot')) { if ((c.tcl === 'hot') === (m.kind === 'hot')) { sc += 15; why = why || 'tcl'; } else sc -= 15; }
        if (p !== null && r.value !== null) {
          var dv = r.value - Math.floor(num(p) + 1e-9);
          if (dv < 0) sc -= 40; else if (dv <= 60) { sc += 15 - Math.min(10, dv / 4); why = why || 'prev'; } else if (dv > 300) sc -= 30;
        }
        if (r.sure) sc += 3;
        pairs.push({ c: ci, m: m, r: r, sc: sc, why: why, veto: veto });
      });
    });
    pairs.sort(function (a, b) { return b.sc - a.sc || a.c - b.c; });
    var by = {}, usedC = {}, usedP = {};
    var take = function (x) {
      var guess = pairs.some(function (y) { return y.c === x.c && y.m !== x.m && y.sc > x.sc - 5; });
      by[x.m.id] = { value: x.r.value, frac: x.r.value !== null ? (x.r.frac || '') : '', partial: x.r.partial || null, photo: cands[x.c].photo, sure: !!x.r.sure && !guess, half: !!x.r.half, pair: x.r.pair || null, why: x.why, guess: guess, less: !!x.r.less, lead: !!x.r.lead && !x.r.sure };
      usedC[x.c] = true; usedP[cands[x.c].photo] = true;
    };
    pairs.forEach(function (x) { if (!by[x.m.id] && !usedC[x.c] && x.sc >= -5) take(x); });
    // прочитанное не выбрасываем: меньше прошлого (или прошлое введено с ошибкой) — всё равно в поле, проверка покажет;
    // только не против явных подсказок (чужой заводской №, цвет другого вида)
    pairs.forEach(function (x) { if (!by[x.m.id] && !usedC[x.c] && !x.veto) take(x); });
    var unused = []; (photos || []).forEach(function (ph, i) { if (!usedP[i]) unused.push(i); });
    return { by: by, unused: unused };
  }

  /** Показание для поля ввода: целые м³ и литры через запятую («458,87»); литров нет — только целые. */
  function withFrac(value, frac) { if (value === null || value === undefined) return ''; var f = String(frac || '').replace(/\D/g, '').slice(0, 3); return String(value) + (f ? ',' + f : ''); }
  /** Введённое человеком → хранимое: «458,870» → «458.870», «458» → «458»; не число (или больше 3 знаков после запятой) — null. */
  function norm(v) {
    var s = String(v === null || v === undefined ? '' : v).replace(/\s/g, '').replace(',', '.').replace(/\.$/, '');
    return /^\d+(\.\d{1,3})?$/.test(s) ? s.replace(/^0+(?=\d)/, '') : null;
  }
  function uid() { return 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6); }

  /*
   * Норми водоспоживання на 1 особу в місяць, м³, коли засобів обліку немає — житловий фонд Харкова (КП «Харківводоканал»,
   * vodokanal.kharkov.ua/content/normy, 28.12.2016). Водовідведення = холодна + гаряча. Рядки — для квартир у багатоповерхівках.
   */
  var NORMS = [
    { id: 'chw_bath', cold: 6.88, hot: 3.00 },    // з централізованою гарячою, ванни 1500–1700 мм і душ, до 9 поверхів
    { id: 'chw_bath10', cold: 6.93, hot: 3.00 },  // те саме, понад 9 поверхів
    { id: 'chw_shower', cold: 6.29, hot: 3.00 },  // з централізованою гарячою, умивальники, мийки й душ (без ванни)
    { id: 'gas_bath', cold: 9.92, hot: 0 },       // ванни з газовими водонагрівачами (колонка), без гарячої з мережі
    { id: 'gas_multi', cold: 9.85, hot: 0 },      // ванни зі швидкодіючими газовими нагрівачами, багатоточковий розбір
    { id: 'nobath', cold: 5.56, hot: 0 }          // без ванн, з газопостачанням
  ];
  function normOf(cfg) {
    var c = cfg || {}, row = NORMS.filter(function (x) { return x.id === c.normRow; })[0] || NORMS[0];
    return { id: row.id, cold: num(c.normCold) !== null ? num(c.normCold) : row.cold, hot: num(c.normHot) !== null ? num(c.normHot) : row.hot };
  }
  function dayAdd(d, k) { return new Date(Date.parse(d + 'T00:00:00Z') + k * 864e5).toISOString().slice(0, 10); }
  /**
   * Водомір знімали — скільки води й грошей (оцінка за правилами).
   * Повірка з демонтажем (Методика розподілу №315, розд. I п. 5) — середньодобове споживання цього водоміра за 12 місяців до зняття
   * × доби; поломка / заміна — як без обліку: норма Харківводоканалу × зареєстровані особи. pay: avg|norm|unknown (тоді — за
   * причиною). recs — записи води, meter {id, kind}; o: {today, custom (свої тарифи), persons, cfg (normRow/normCold/normHot)}.
   * → {method: avg|norm, need: history|persons|null, perDay, perMonth, m3, cost, vk, htm, days, rows: [{ym, days, m3, cost}]}
   */
  function gapWater(g, recs, meter, o) {
    o = o || {}; if (!g || !g.from || !meter || !o.today) return null;
    var end = g.to && g.to < o.today ? g.to : o.today, n = Math.max(0, daysBetween(g.from, end)), hot = meter.kind === 'hot';
    var method = g.pay === 'avg' || g.pay === 'norm' ? g.pay : (g.reason === 'verify' ? 'avg' : 'norm'), perDay = null, need = null, base = null, nr = null;
    if (method === 'avg') {
      // показання цього водоміра за рік до зняття (+ показання при знятті)
      var pts = (recs || []).filter(function (r) { return r && !r.deleted && r.date <= g.from && r.date >= dayAdd(g.from, -365) && whole(r.vals && r.vals[meter.id]) !== null; })
        .map(function (r) { return { d: r.date, v: whole(r.vals[meter.id]) }; });
      if (whole(g.vFrom) !== null) pts.push({ d: g.from, v: whole(g.vFrom) });
      pts.sort(function (a, b) { return a.d < b.d ? -1 : a.d > b.d ? 1 : a.v - b.v; });
      var a = pts[0], b = pts[pts.length - 1], span = a && b ? daysBetween(a.d, b.d) : 0;
      if (span >= 20 && b.v >= a.v) { perDay = (b.v - a.v) / span; base = { from: a.d, to: b.d, days: span }; } else need = 'history';
    } else {
      nr = normOf(o.cfg); var per = num(o.persons);
      if (per === null || per <= 0) need = 'persons';
      else perDay = (hot ? nr.hot : nr.cold) * per * 12 / 365.25;
    }
    var rows = [], by = {};
    for (var k = 1; k <= n; k++) { var ym = dayAdd(g.from, k).slice(0, 7); if (!by[ym]) { by[ym] = { ym: ym, days: 0, m3: 0, cost: 0 }; rows.push(by[ym]); } by[ym].days++; }
    var sum = { m3: 0, cost: 0, vk: 0, htm: 0 };
    rows.forEach(function (r) {
      r.m3 = perDay === null ? 0 : +(perDay * r.days).toFixed(2);
      var c = hot ? cost(0, r.m3, r.ym + '-01', o.custom) : cost(r.m3, 0, r.ym + '-01', o.custom);
      r.cost = +c.total.toFixed(2); sum.m3 += r.m3; sum.cost += c.total; sum.vk += c.vk; sum.htm += c.htm;
    });
    return { method: method, need: need, perDay: perDay, perMonth: perDay === null ? null : +(perDay * 30.44).toFixed(2), base: base, norm: nr, persons: num(o.persons),
      m3: +sum.m3.toFixed(2), cost: +sum.cost.toFixed(2), vk: +sum.vk.toFixed(2), htm: +sum.htm.toFixed(2), days: n, open: !g.to || g.to > o.today, rows: rows };
  }

  var api = { NORMS: NORMS, normOf: normOf, gapWater: gapWater, VK_BOT: VK_BOT, VK_CABINET: VK_CABINET, VK_DEADLINE: VK_DEADLINE, TARIFFS: TARIFFS, HOT: HOT,
    num: num, whole: whole, withFrac: withFrac, norm: norm, tariffAt: tariffAt, cost: cost, check: check, blocked: blocked, vkCommand: vkCommand, vkWindow: vkWindow, series: series, monthly: monthly, summary: summary, fromOcr: fromOcr, assign: assign, goodDrum: goodDrum, fromDrum: fromDrum, uid: uid };
  if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.TeploWater = api;
})(typeof window !== 'undefined' ? window : this);
