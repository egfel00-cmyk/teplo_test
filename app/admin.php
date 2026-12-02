<?php
// Аналитика и поддержка для владельца: /admin (страница) + /api/admin/* (JSON).
// Доступ — только тем, кто перечислен в config.php: 'admins' => ['emails' => [...], 'telegram' => ['id или username']].
// Отзывы с плавающей кнопки принимаются здесь же (Feedback::create) — для них вход не нужен.
declare(strict_types=1);
if (!defined('TEPLO')) { http_response_code(404); exit; }

final class Feedback {
  public static function create(?array $user, array $in, Req $r, string $ip): array {
    $text = trim((string)($in['text'] ?? ''));
    if (mb_strlen($text) < 2) throw new HttpError(422, 'empty');
    RateLimit::hit('feedback_ip', $ip);
    $cut = fn($v, $n) => ($v = trim((string)$v)) === '' ? null : mb_substr($v, 0, $n);
    // як відповісти (90-а): ім'я, e-mail, Telegram — необов'язково, складаємо в contact «Олена · olena@… · @olena»; старе поле contact теж приймаємо
    $tg = preg_replace('~^(?:https?://)?(?:t\.me/|telegram\.me/)?@?~i', '', trim((string)($in['tg'] ?? '')));
    $parts = array_values(array_filter([$cut($in['name'] ?? '', 60), $cut($in['email'] ?? '', 90), $tg !== '' ? '@' . mb_substr($tg, 0, 40) : null, $cut($in['contact'] ?? '', 190)]));
    $contact = $parts ? mb_substr(implode(' · ', $parts), 0, 190) : null;
    Db::q('INSERT INTO feedback (user_id, text, contact, page, screen, lang, ua, ip, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
      $user ? (int)$user['id'] : null, mb_substr($text, 0, 4000), $contact, $cut($in['page'] ?? '', 120), $cut($in['screen'] ?? '', 16),
      $cut($in['lang'] ?? '', 5), mb_substr($r->header('User-Agent'), 0, 200), $ip, 'new', Http::iso()]);
    return ['ok' => true];
  }

  /** Картка «Відповідь на ваш відгук» у чаті з ботом (121-а): що писали (коротко), відповідь, «Зрозуміло» / «Ще питання». */
  const HTML = <<<'HTML'
<style>
body{margin:0;font:15px/1.4 system-ui,sans-serif;color:var(--tg-theme-text-color)}
.w{padding:12px 14px 10px}h1{font-size:16px;font-weight:600;margin:0}
.q{color:var(--tg-theme-hint-color);font-size:13px;margin-top:6px;border-left:3px solid var(--tg-theme-section-separator-color);padding-left:8px}
.a{margin-top:10px;white-space:pre-wrap}.m{color:var(--tg-theme-hint-color);font-size:13px}
.f{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:12px}
button{font:inherit;font-size:15px;font-weight:500;border:0;border-radius:10px;padding:9px 14px;background:var(--tg-theme-button-color);color:var(--tg-theme-button-text-color);white-space:nowrap}
button.g{background:var(--tg-theme-secondary-bg-color);color:var(--tg-theme-link-color)}.ok{color:#2e9e5b;font-weight:500}
.e{color:var(--tg-theme-destructive-text-color);font-size:13px;margin-top:6px}
</style>
<div class="w" id="w"></div>
<script>
var W=window.TelegramWidget,L={uk:{h:'Відповідь на ваш відгук',ok:'Зрозуміло, дякую',more:'Ще питання',tok:'Дякуємо, що написали',tmore:'Напишіть, що ще незрозуміло, — кнопка «Написати ще» під карткою',err:'Не вийшло — спробуйте ще раз'},
ru:{h:'Ответ на ваш отзыв',ok:'Понятно, спасибо',more:'Ещё вопрос',tok:'Спасибо, что написали',tmore:'Напишите, что ещё непонятно, — кнопка «Написать ещё» под карточкой',err:'Не получилось — попробуйте ещё раз'}},d={},er='',busy=0;
function rd(){try{d=JSON.parse(W.chatData||'{}')||{}}catch(e){d={}}}
function x(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function draw(){var t=L[d.l]||L.uk,h='<h1>'+t.h+'</h1>';if(d.q)h+='<div class="q">'+x(d.q)+'</div>';h+='<div class="a">'+x(d.a)+'</div>';
if(d.r=='ok')h+='<div class="f"><span class="ok">✓ '+t.tok+'</span></div>';else if(d.r=='more')h+='<div class="f"><span class="m">'+t.tmore+'</span></div>';
else h+='<div class="f"><button data-q="ok">'+t.ok+'</button><button class="g" data-q="more">'+t.more+'</button></div>';
if(er)h+='<div class="e">'+x(er)+'</div>';document.getElementById('w').innerHTML=h}
function ask(q){if(busy)return;busy=1;W.request(q).then(function(a){busy=0;er='';if(a&&a.result){try{d=JSON.parse(a.result)}catch(e){}}W.HapticFeedback.notificationOccurred('success');draw()},function(){busy=0;er=(L[d.l]||L.uk).err;W.HapticFeedback.notificationOccurred('error');draw()})}
document.getElementById('w').addEventListener('click',function(ev){var t=ev.target;while(t&&t.getAttribute&&!t.getAttribute('data-q'))t=t.parentNode;if(t&&t.getAttribute&&t.getAttribute('data-q'))ask(t.getAttribute('data-q'))});
rd();draw();W.onEvent('chatDataChanged',function(){rd();draw()});
</script>
HTML;
  public static function packed(): int { return strlen((string)gzcompress(self::HTML, 9)); }
  private static function cut(string $s, int $n): string { $s = trim(preg_replace('/[ \t]+/u', ' ', $s)); return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s; }

  /** POST /api/admin/feedback/reply {id, text} — відповісти людині: картка в Telegram (або лист, якщо Telegram нема). */
  public static function reply(array $in): array {
    $f = Db::one('SELECT * FROM feedback WHERE id = ?', [(int)($in['id'] ?? 0)]); if (!$f) throw new HttpError(404, 'not_found');
    $text = trim((string)($in['text'] ?? '')); if (mb_strlen($text) < 2) throw new HttpError(422, 'empty');
    $text = mb_substr($text, 0, 3000); $lang = ($f['lang'] ?? '') === 'ru' ? 'ru' : 'uk'; $ru = $lang === 'ru'; $via = '';
    $tg = $f['user_id'] ? Db::one("SELECT external_id FROM user_identities WHERE user_id = ? AND type = 'telegram'", [(int)$f['user_id']]) : null;
    if ($tg && Cfg::get('bot_token')) {
      $d = ['v' => 1, 'k' => 'fb', 'f' => (int)$f['id'], 'l' => $lang, 'q' => self::cut((string)$f['text'], 90), 'a' => self::cut($text, 330)];
      if (mb_strlen($text) > 330) { Telegram::call('sendMessage', ['chat_id' => $tg['external_id'], 'text' => ($ru ? "Ответ на ваш отзыв:\n\n" : "Відповідь на ваш відгук:\n\n") . $text]); $d['a'] = self::cut($text, 160); }
      $kb = Cfg::appUrlKnown() ? ['inline_keyboard' => [[['text' => $ru ? 'Написать ещё' : 'Написати ще', 'web_app' => ['url' => Cfg::appUrl() . '?fb=1']]]]] : null;
      $m = ['chat_id' => $tg['external_id'], 'html' => self::HTML, 'chat_data' => BotWidget::enc($d), 'allow_queries' => true, 'caption' => $ru ? 'Ответ на ваш отзыв' : 'Відповідь на ваш відгук'] + ($kb ? ['reply_markup' => $kb] : []);
      $r = BotWidget::$off ? [] : Telegram::call('sendWidget', $m);
      if (!empty($r['ok'])) { BotWidget::remember($tg['external_id'], (int)($r['result']['message_id'] ?? 0), $d); $via = 'tg'; }
      else { $r = Telegram::call('sendMessage', ['chat_id' => $tg['external_id'], 'text' => ($ru ? "Ответ на ваш отзыв:\n\n" : "Відповідь на ваш відгук:\n\n") . $text] + ($kb ? ['reply_markup' => $kb] : [])); if (!empty($r['ok'])) $via = 'tg'; }
    }
    if ($via === '') {
      $em = $f['user_id'] ? (string)(Db::one('SELECT email FROM users WHERE id = ?', [(int)$f['user_id']])['email'] ?? '') : '';
      if (!filter_var($em, FILTER_VALIDATE_EMAIL) && preg_match('/[^\s·]+@[^\s·]+\.[^\s·]+/u', (string)$f['contact'], $mm)) $em = $mm[0];
      if (filter_var($em, FILTER_VALIDATE_EMAIL) && class_exists('Mail')) {
        try { Mail::send(['to' => [$em], 'subject' => $ru ? 'Ответ на ваш отзыв — «передай»' : 'Відповідь на ваш відгук — «передай»', 'text' => ($ru ? 'Вы писали: ' : 'Ви писали: ') . '«' . self::cut((string)$f['text'], 300) . "»\n\n" . $text . "\n\n— peredai.com.ua", 'kind' => 'feedback', 'user' => $f['user_id'] ? (int)$f['user_id'] : null]); $via = 'mail'; }
        catch (Throwable $e) { $via = ''; }
      }
    }
    // 206-а (Світлана #56: «Куди надійде відповідь?» — ні Telegram, ні e-mail): у людини з акаунтом відповідь чекає на головній сайту
    if ($via === '' && $f['user_id']) $via = 'site';
    if ($via === '') throw new HttpError(409, 'no_channel', ['human' => 'Ответить нечем: человек писал без входа и не оставил e-mail (или почта не настроена).']);
    Db::q("UPDATE feedback SET reply = ?, reply_at = ?, reply_via = ?, reply_ack = NULL, reply_seen = NULL, status = 'done' WHERE id = ?", [$text, Http::iso(), $via, (int)$f['id']]);
    return ['ok' => true, 'via' => $via];
  }

  /** Відповіді, що чекають людину на сайті (206-а): лише reply_via = site, ще не прочитані. */
  public static function siteReplies(int $uid): array {
    try { $rows = Db::q("SELECT id, text, reply, reply_at FROM feedback WHERE user_id = ? AND reply_via = 'site' AND reply IS NOT NULL AND reply_seen IS NULL ORDER BY id DESC LIMIT 3", [$uid])->fetchAll(); }
    catch (Throwable $e) { return []; }
    return array_map(fn($r) => ['id' => (int)$r['id'], 'q' => self::cut((string)$r['text'], 160), 'a' => (string)$r['reply'], 'at' => (string)$r['reply_at']], $rows);
  }
  /** POST /api/feedback/seen {id} — людина прочитала відповідь на сайті. */
  public static function seen(array $user, array $in): array {
    Db::q('UPDATE feedback SET reply_seen = ? WHERE id = ? AND user_id = ? AND reply_seen IS NULL', [Http::iso(), (int)($in['id'] ?? 0), (int)$user['id']]);
    return ['ok' => true];
  }

  /** Дотик картки відповіді: ok / more → реакція в /admin, картка показує подяку чи «напишіть ще». */
  public static function query(array $d, int $uid, string $q, $chat, $mid, callable $ans): array {
    $f = Db::one('SELECT user_id FROM feedback WHERE id = ?', [(int)($d['f'] ?? 0)]);
    if (!$f || !$uid || (int)$f['user_id'] !== $uid || !in_array($q, ['ok', 'more'], true)) return $ans($d);
    $d['r'] = $q; Db::q('UPDATE feedback SET reply_ack = ? WHERE id = ?', [$q, (int)$d['f']]);
    if ($q === 'more') Db::q("UPDATE feedback SET status = 'new' WHERE id = ?", [(int)$d['f']]);   // ще питання — знову «нове» в /admin
    try { Telegram::call('editMessageWidgetData', ['chat_id' => $chat, 'message_id' => $mid, 'chat_data' => BotWidget::enc($d)]); } catch (Throwable $e) { /* стан — у відповіді */ }
    BotWidget::remember($chat, $mid, $d);
    return $ans($d);
  }
}

final class Admin {
  /** Telegram-отправитель (from из сообщения боту) — админ: его id/username в admins.telegram или этот Telegram привязан к учётке админа. */
  public static function isTg(array $from): bool {
    if (empty($from['id'])) return false;
    $tgList = array_map(fn($x) => mb_strtolower(ltrim((string)$x, '@')), (array)(((array)Cfg::get('admins', []))['telegram'] ?? []));
    if (in_array((string)$from['id'], $tgList, true) || (!empty($from['username']) && in_array(mb_strtolower((string)$from['username']), $tgList, true))) return true;
    $idn = Db::one("SELECT user_id FROM user_identities WHERE type = 'telegram' AND external_id = ?", [(string)$from['id']]);
    $u = $idn ? Db::one('SELECT * FROM users WHERE id = ?', [(int)$idn['user_id']]) : null;
    return self::is($u ?: null);
  }
  /** Есть ли у админов Telegram, с которого можно сменить бота из чата (для /api/health — только да/нет). */
  public static function hasTg(): bool {
    if ((array)(((array)Cfg::get('admins', []))['telegram'] ?? [])) return true;
    $emails = array_map('mb_strtolower', (array)(((array)Cfg::get('admins', []))['emails'] ?? [])); if (!$emails) return false;
    foreach (Db::q("SELECT u.email FROM user_identities i JOIN users u ON u.id = i.user_id WHERE i.type = 'telegram' AND u.email IS NOT NULL")->fetchAll() as $x)
      if (in_array(mb_strtolower((string)$x['email']), $emails, true)) return true;
    return false;
  }
  public static function is(?array $u): bool {
    if (!$u) return false;
    $a = (array)Cfg::get('admins', []);
    $emails = array_map('mb_strtolower', (array)($a['emails'] ?? []));
    if ($u['email'] && in_array(mb_strtolower($u['email']), $emails, true)) return true;
    $tgList = array_map(fn($x) => mb_strtolower(ltrim((string)$x, '@')), (array)($a['telegram'] ?? []));
    if (!$tgList) return false;
    $tg = Db::one("SELECT external_id, username FROM user_identities WHERE user_id = ? AND type = 'telegram'", [$u['id']]);
    return $tg && (in_array((string)$tg['external_id'], $tgList, true) || ($tg['username'] && in_array(mb_strtolower($tg['username']), $tgList, true)));
  }

  const KINDS = ['elec' => 0, 'hot' => 0, 'cold' => 0, 'gas' => 0, 'heat' => 0];   // 147-я: порядок видов — свет, вода, газ, тепло
  /** Сводка по сохранённому состоянию пользователя (то, что он видит у себя): квартиры, счётчики по видам (без прибранных),
   *  показания по видам (без удалённых и стартовых), «для себя», самое позднее показание среди всех видов. */
  public static function stateSummary(?string $json): array {
    $s = $json ? json_decode($json, true) : null;
    $out = ['meter' => null, 'unit' => null, 'readings' => 0, 'handed' => 0, 'last' => null, 'phone' => null, 'contactEmail' => null, 'apartment' => null,
      'places' => 0, 'kinds' => self::KINDS, 'recs' => ['elec' => 0, 'water' => 0, 'gas' => 0, 'heat' => 0], 'own' => 0, 'photos' => 0, 'onboarded' => false];
    if (!is_array($s)) return $out;
    $live = fn($x) => is_array($x) && empty($x['deleted']);
    $alive = fn($m) => is_array($m) && empty($m['deleted']) && empty($m['removed']);
    $places = array_values(array_filter((array)($s['places'] ?? []), $live));
    if (!$places && !empty($s['meter'])) $places = [['meter' => $s['meter']]];   // старые данные — без квартир
    $meter = null;
    foreach ($places as $p) {
      if ($alive($p['meter'] ?? null)) { $out['kinds']['heat']++; $meter = $meter ?? $p['meter']; }
      foreach (array_merge((array)($p['water']['meters'] ?? []), (array)($p['meters'] ?? [])) as $m)
        if ($alive($m) && isset($out['kinds'][$m['kind'] ?? ''])) $out['kinds'][$m['kind']]++;
    }
    $rd = array_values(array_filter((array)($s['readings'] ?? []), fn($x) => $live($x) && empty($x['billOnly'])));   // «Платіжка ХТМ» — не показания
    $wr = array_values(array_filter((array)($s['water'] ?? []), fn($x) => $live($x) && empty($x['base'])));
    $mr = array_values(array_filter((array)($s['mrecs'] ?? []), fn($x) => $live($x) && empty($x['base'])));
    $all = array_merge($rd, $wr, $mr);
    // последнее — самое позднее по дате показаний (после синхронизации порядок в массиве любой)
    $cand = [];
    foreach ($rd as $x) $cand[] = ['date' => (string)($x['htm']['date'] ?? substr((string)($x['createdAt'] ?? ''), 0, 10)), 'kind' => 'heat', 'status' => $x['status'] ?? null,
      'verdict' => $x['verdict'] ?? null, 'source' => $x['via'] ?? ($x['source'] ?? null), 'own' => !empty($x['own'])];   // 151-я: via — photo|chat|hand
    foreach ($wr as $x) $cand[] = ['date' => (string)($x['date'] ?? ''), 'kind' => 'water', 'sent' => !empty($x['sent']['vk']), 'own' => !empty($x['own']), 'source' => $x['via'] ?? (!empty($x['photos']) ? 'photo' : null)];
    foreach ($mr as $x) { $g = ($x['kind'] ?? '') === 'gas';
      $cand[] = ['date' => (string)($x['date'] ?? ''), 'kind' => $g ? 'gas' : 'elec', 'sent' => !empty($x['sent'][$g ? 'grm' : 'obl']), 'own' => !empty($x['own']), 'source' => $x['via'] ?? (!empty($x['photos']) ? 'photo' : null)]; }
    usort($cand, fn($a, $b) => strcmp($b['date'], $a['date']));
    // 206-а (власник: «в юзерах явно — передано / не передано»): по кожному виду — останні показання й чи їх передали
    $tx = [];
    foreach (['elec', 'water', 'gas', 'heat'] as $k) if ($out['kinds'][$k] ?? 0) $tx[$k] = ['s' => 'none'];
    if (($out['kinds']['hot'] ?? 0) || ($out['kinds']['cold'] ?? 0)) $tx['water'] = $tx['water'] ?? ['s' => 'none'];
    foreach ($cand as $c) {
      if (isset($tx[$c['kind']]) && $tx[$c['kind']]['s'] !== 'none') continue;
      $st = $c['own'] ? 'own' : ($c['kind'] === 'heat' ? (['accepted' => 'acc', 'handed' => 'sent', 'rejected' => 'rej'][$c['status'] ?? ''] ?? 'no') : (!empty($c['sent']) ? 'sent' : 'no'));
      $tx[$c['kind']] = ['s' => $st, 'd' => $c['date']];
    }
    $first = $places[0] ?? [];
    return ['meter' => $meter['modelId'] ?? null, 'unit' => $meter['unit'] ?? null, 'readings' => count($rd),
      'handed' => count(array_filter($rd, fn($x) => empty($x['own']) && in_array($x['status'] ?? '', ['handed', 'accepted'], true))),
      'last' => $cand[0] ?? null,
      'phone' => ($s['contacts']['phone'] ?? '') ?: null, 'contactEmail' => ($s['contacts']['email'] ?? '') ?: null,
      'apartment' => ($first['address'] ?? '') ?: ($s['meter']['apartment'] ?? null),
      'places' => count($places), 'kinds' => $out['kinds'],
      'recs' => ['heat' => count($rd), 'water' => count($wr), 'elec' => count(array_filter($mr, fn($x) => ($x['kind'] ?? '') !== 'gas')), 'gas' => count(array_filter($mr, fn($x) => ($x['kind'] ?? '') === 'gas'))],
      'own' => count(array_filter($all, fn($x) => !empty($x['own']))),
      'photos' => array_sum(array_map(fn($x) => count((array)($x['photos'] ?? [])), $all)),
      'onboarded' => !empty($s['onboarded']), 'tx' => $tx];
  }

  /** Дата з рядка (ISO чи Y-m-d) або null. */
  private static function ymd($v): ?string { return is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : null; }
  /** Найраніша дата передачі запису (sent.vk / htm / obl / grm …, без «no»). */
  private static function sentDay(array $x): ?string {
    $d = null; foreach ((array)($x['sent'] ?? []) as $k => $v) { if ($k === 'no') continue; $y = self::ymd($v); if ($y && (!$d || $y < $d)) $d = $y; }
    return $d;
  }
  /** GET /api/admin/activity?months=3&all=0 — 206-а (власник 02.12): коли в місяці вносять і передають (по днях, сегменти — види) і хто з зареєстрованих повертається й як часто. */
  public static function activity(int $months, bool $all): array {
    $months = in_array($months, [1, 3, 6, 12, 0], true) ? $months : 3;
    $from = $months ? Visits::day(strtotime("-$months months")) : '0000-00-00'; $today = Visits::day();
    $skip = $all ? [] : GeoStats::internalUsers();
    $K = ['elec', 'water', 'gas', 'heat'];
    $zero = fn() => array_fill_keys($K, 0);
    $dom = ['in' => array_fill(1, 31, null), 'out' => array_fill(1, 31, null)];
    foreach ([ 'in', 'out' ] as $m) for ($i = 1; $i <= 31; $i++) $dom[$m][$i] = $zero();
    $seen = ['in' => [], 'out' => []]; $n = ['in' => 0, 'out' => 0];
    $add = function (string $m, ?string $d, string $k, string $id) use (&$dom, &$seen, &$n, $from, $today) {
      if (!$d || $d < $from || $d > $today) return;
      $key = $k . '|' . $id . '|' . $d; if ($id !== '' && isset($seen[$m][$key])) return;   // спільна квартира — той самий запис у кожного учасника
      $seen[$m][$key] = 1; $dom[$m][(int)substr($d, 8, 2)][$k]++; $n[$m]++;
    };
    $users = Db::q('SELECT u.id, u.created_at, s.data FROM users u LEFT JOIN user_state s ON s.user_id = u.id ORDER BY u.id')->fetchAll();
    $reg = [];
    foreach ($users as $u) {
      $uid = (int)$u['id']; if (isset($skip[$uid])) continue;
      $reg[$uid] = Visits::day(strtotime((string)$u['created_at']) ?: time());
      $st = $u['data'] ? json_decode((string)$u['data'], true) : null; if (!is_array($st)) continue;
      $live = fn($x) => is_array($x) && empty($x['deleted']) && empty($x['base']) && empty($x['billOnly']);
      foreach (array_filter((array)($st['readings'] ?? []), $live) as $x) {
        $add('in', self::ymd($x['htm']['date'] ?? null) ?? self::ymd($x['createdAt'] ?? null), 'heat', (string)($x['id'] ?? ''));
        if (empty($x['own']) && in_array($x['status'] ?? '', ['handed', 'accepted'], true)) $add('out', self::ymd($x['handedAt'] ?? null) ?? self::ymd($x['htm']['date'] ?? null), 'heat', (string)($x['id'] ?? ''));
      }
      foreach (array_filter((array)($st['water'] ?? []), $live) as $x) { $add('in', self::ymd($x['date'] ?? null), 'water', (string)($x['id'] ?? '')); if (empty($x['own'])) $add('out', self::sentDay($x), 'water', (string)($x['id'] ?? '')); }
      foreach (array_filter((array)($st['mrecs'] ?? []), $live) as $x) { $k = ($x['kind'] ?? '') === 'gas' ? 'gas' : 'elec';
        $add('in', self::ymd($x['date'] ?? null), $k, (string)($x['id'] ?? '')); if (empty($x['own'])) $add('out', self::sentDay($x), $k, (string)($x['id'] ?? '')); }
    }
    // повертаються: дні, коли людина відкривала сервіс (visits, з будь-якого свого пристрою)
    $days = [];
    foreach (Db::q('SELECT user_id, day FROM visits WHERE user_id IS NOT NULL GROUP BY user_id, day')->fetchAll() as $x) { $uid = (int)$x['user_id']; if (isset($reg[$uid])) $days[$uid][] = (string)$x['day']; }
    $dB = ['0' => 0, '1' => 0, '2' => 0, '3–4' => 0, '5–9' => 0, '10+' => 0];
    $fB = ['почти каждый день (≤ 2 дн.)' => 0, 'раз в неделю (3–8 дн.)' => 0, 'раз в 2–3 недели (9–20 дн.)' => 0, 'раз в месяц (21–40 дн.)' => 0, 'реже (> 40 дн.)' => 0];
    $tot = ['reg' => count($reg), 'ret' => 0, 'a7' => 0, 'a30' => 0, 'nodata' => 0]; $coh = []; $gaps = [];
    $d7 = Visits::day(time() - 6 * 86400); $d30 = Visits::day(time() - 29 * 86400);
    foreach ($reg as $uid => $r0) {
      $ds = $days[$uid] ?? []; sort($ds); $nd = count($ds);
      $dB[$nd === 0 ? '0' : ($nd === 1 ? '1' : ($nd === 2 ? '2' : ($nd <= 4 ? '3–4' : ($nd <= 9 ? '5–9' : '10+'))))]++;
      if (!$nd) $tot['nodata']++;
      $base = $ds ? min($ds[0], $r0) : $r0; $ret = (bool)array_filter($ds, fn($d) => $d > $base);
      if ($ret) {
        $tot['ret']++; $span = (strtotime(end($ds)) - strtotime($ds[0])) / 86400; $g = $nd > 1 ? $span / ($nd - 1) : $span; $gaps[] = $g;
        $fB[$g <= 2 ? 'почти каждый день (≤ 2 дн.)' : ($g <= 8 ? 'раз в неделю (3–8 дн.)' : ($g <= 20 ? 'раз в 2–3 недели (9–20 дн.)' : ($g <= 40 ? 'раз в месяц (21–40 дн.)' : 'реже (> 40 дн.)')))]++;
      }
      $last = $ds ? end($ds) : null; if ($last && $last >= $d7) $tot['a7']++; if ($last && $last >= $d30) $tot['a30']++;
      $w = date('Y-m-d', strtotime($r0 . ' -' . ((int)date('N', strtotime($r0)) - 1) . ' days'));   // тиждень реєстрації — з понеділка
      $c = $coh[$w] ?? ['reg' => 0, 'ret' => 0, 'a30' => 0]; $c['reg']++; if ($ret) $c['ret']++; if ($last && $last >= $d30) $c['a30']++; $coh[$w] = $c;
    }
    krsort($coh); sort($gaps);
    $since = Db::one('SELECT MIN(day) AS d FROM visits');
    return ['months' => $months, 'from' => $months ? $from : null, 'kinds' => $K, 'dom' => ['in' => array_values($dom['in']), 'out' => array_values($dom['out'])], 'n' => $n,
      'ret' => $tot + ['days' => $dB, 'freq' => $fB, 'gap' => $gaps ? round($gaps[intdiv(count($gaps), 2)], 1) : null, 'since' => $since['d'] ?? null,
        'cohorts' => array_slice(array_map(fn($w, $c) => ['w' => $w] + $c, array_keys($coh), $coh), 0, 16)]];
  }
  /** Что ведут все вместе: сколько людей с каждым видом счётчика, показаний по видам, с 2+ квартирами, «для себя». */
  private static function tracking(): array {
    $t = ['users' => self::KINDS, 'recs' => ['elec' => 0, 'water' => 0, 'gas' => 0, 'heat' => 0], 'multi' => 0, 'own' => 0, 'onboarded' => 0, 'withMeters' => 0, 'withData' => 0];
    foreach (Db::q('SELECT data FROM user_state')->fetchAll() as $row) {
      $sm = self::stateSummary($row['data']);
      foreach ($sm['kinds'] as $k => $n) if ($n > 0) $t['users'][$k]++;
      foreach ($sm['recs'] as $k => $n) $t['recs'][$k] += $n;
      if ($sm['places'] >= 2) $t['multi']++;
      if (array_sum($sm['kinds']) > 0) $t['withMeters']++;
      if (array_sum($sm['kinds']) > 0 || array_sum($sm['recs']) > 0) $t['withData']++;   // пустое состояние (только язык) — не «сохранил данные»
      if ($sm['onboarded']) $t['onboarded']++;
      $t['own'] += $sm['own'];
    }
    return $t;
  }

  private static function users(string $where = '', array $p = []): array {
    $rows = Db::q("SELECT u.id, u.email, u.name, u.created_at, u.last_login_at, i.external_id AS tg_id, i.username AS tg_username, s.data, s.updated_at AS state_at,
        (SELECT COUNT(*) FROM photos ph WHERE ph.user_id = u.id) AS photos,
        (SELECT COUNT(*) FROM feedback f WHERE f.user_id = u.id) AS feedback
      FROM users u LEFT JOIN user_identities i ON i.user_id = u.id AND i.type = 'telegram' LEFT JOIN user_state s ON s.user_id = u.id
      $where ORDER BY u.id DESC LIMIT 1000", $p)->fetchAll();
    return array_map(function ($u) { $sum = self::stateSummary($u['data']); unset($u['data']); return $u + ['state' => $sum]; }, $rows);
  }

  private static function photos(string $where = '', array $p = [], int $limit = 300): array {
    $rows = Db::q("SELECT ph.id, ph.user_id, ph.vid, ph.file, ph.mime, ph.bytes, ph.w, ph.h, ph.status, ph.result, ph.problem, ph.created_at, u.email, i.username AS tg_username
      FROM photos ph LEFT JOIN users u ON u.id = ph.user_id LEFT JOIN user_identities i ON i.user_id = ph.user_id AND i.type = 'telegram'
      $where ORDER BY ph.created_at DESC LIMIT $limit", $p)->fetchAll();
    foreach ($rows as &$r) { $j = $r['result'] ? json_decode($r['result'], true) : null; $r['result'] = $j; $r['exists'] = is_file(Recognize::path($r)); unset($r['file']);
      $r['guest'] = !(int)$r['user_id'] && $r['vid'] ? Journal::label((string)$r['vid']) : null; }   // без входа — «Гость 1KYW», как в журнале
    return $rows;
  }

  public static function route(string $key, array $q, array $in, array $me): array {
    switch ($key) {
      // ретранслятор на NAS (Relay): токен, проба, сухая проверка формы, подача света, пауза
      case 'GET /api/admin/relay': return Relay::admin(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua');
      case 'POST /api/admin/relay/token': Relay::newToken(); return Relay::admin(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua');
      case 'POST /api/admin/relay/off': Relay::off(); return Relay::admin(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua');
      case 'POST /api/admin/relay/resume': Relay::resume(); return Relay::admin(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua');
      case 'POST /api/admin/relay/probe': if (!Relay::on()) throw new HttpError(409, 'relay_off'); return ['ok' => true, 'id' => Relay::create('probe', [], (int)$me['id'])];
      case 'POST /api/admin/relay/dry': return Relay::send($in, $me, true);
      case 'POST /api/admin/relay/send': return Relay::send($in, $me, false);
      // довідник постачальників і тарифів: власник править сам — правки поверх файлів репозиторію (ProvEdit), сесія забирає їх у git
      case 'GET /api/admin/prov': return ProvAdmin::overview();
      case 'GET /api/admin/prov/region': return ProvAdmin::region((string)($q['r'] ?? ''));
      case 'GET /api/admin/prov/entry': return ProvAdmin::entry((string)($q['r'] ?? ''), (string)($q['scope'] ?? ''), (string)($q['key'] ?? ''));
      case 'POST /api/admin/prov/save': {
        $v = $in['value'] ?? null; if (!($v === null || $v === false || is_array($v))) throw new HttpError(422, 'bad_value');
        ProvEdit::save((string)($in['r'] ?? ''), (string)($in['scope'] ?? ''), (string)($in['key'] ?? ''), (string)($in['kind'] ?? ''), $v, (string)($me['email'] ?? $me['id'] ?? 'admin'));
        return ProvAdmin::entry((string)$in['r'], (string)$in['scope'], (string)$in['key']);
      }
      case 'POST /api/admin/prov/probe': {   // проба кабінету/форми з нашого сервера зараз (лише GET сторінки)
        $u = (string)($in['url'] ?? ''); if (!preg_match('~^https://[^\s"<>]+$~', $u)) throw new HttpError(422, 'bad_url');
        $o = ProvProbe::one($u); if (isset(ProvProbe::urls()[$u])) ProvProbe::store($u, $o); return ['url' => $u, 'probe' => $o];
      }
      case 'GET /api/admin/prov/find': { ProvEdit::$track = false; return Providers::lookup((string)($q['q'] ?? '')); }
      // 194-я: тарифы — изменения (minfin, страницы КП), принять в справочник / игнорировать, проверить источник сейчас, статистика
      case 'GET /api/admin/tar': return TarWatch::admin();
      case 'POST /api/admin/tar/accept': return TarWatch::accept($in, (string)($me['email'] ?: ('tg:' . $me['id'])));
      case 'POST /api/admin/tar/ignore': return TarWatch::ignore((int)($in['id'] ?? 0), (string)($me['email'] ?: ('tg:' . $me['id'])));
      case 'POST /api/admin/tar/check': {
        $u = (string)($in['url'] ?? ''); if (!isset(TarWatch::minfin()[$u]) && !isset(TarWatch::pages()[$u])) throw new HttpError(422, 'bad_url');
        $res0 = TarWatch::safe($u); TarWatch::notify(); return $res0 + ['admin' => TarWatch::admin()];
      }
      case 'GET /api/admin/prov/edits': return ProvEdit::all() + ['probe' => ProvProbe::read()];   // правки для перенесення в репозиторій
      case 'GET /api/admin/overview': {
        $c = fn($sql, $p = []) => (int)(Db::one($sql, $p)['n'] ?? 0);
        $week = gmdate('c', time() - 7 * 86400); $tr = self::tracking();
        return [
          'users' => $c('SELECT COUNT(*) n FROM users'), 'usersWeek' => $c('SELECT COUNT(*) n FROM users WHERE created_at >= ?', [$week]),
          // «входили за 7 дней»: вход (новая сессия) или открывали сайт уже вошедшими (visits) — сессия живёт долго, last_login_at редко меняется
          'activeWeek' => $c('SELECT COUNT(*) n FROM users u WHERE u.last_login_at >= ? OR EXISTS (SELECT 1 FROM visits v WHERE v.user_id = u.id AND v.day >= ?)', [$week, Visits::day(time() - 6 * 86400)]),
          'withTelegram' => $c("SELECT COUNT(DISTINCT user_id) n FROM user_identities WHERE type = 'telegram'"),
          'withData' => $tr['withData'],
          'feedback' => $c('SELECT COUNT(*) n FROM feedback'), 'feedbackNew' => $c("SELECT COUNT(*) n FROM feedback WHERE status = 'new'"),
          'photos' => $c('SELECT COUNT(*) n FROM photos'), 'photosFailed' => $c("SELECT COUNT(*) n FROM photos WHERE status = 'failed' OR problem IS NOT NULL"),
          'reports' => $c('SELECT COUNT(*) n FROM recog_reports'), 'reportsBad' => $c('SELECT COUNT(*) n FROM recog_reports WHERE ok = 0'),
          'recognition' => (bool)Cfg::get('anthropic_api_key'), 'telegram' => (bool)Cfg::get('bot_token'), 'photoKeepDays' => (int)Cfg::get('photo_keep_days', 90), 'cronAgo' => Cron::age(),
          'me' => $me['email'] ?: ('tg:' . $me['id']), 'tracking' => $tr, 'vk' => VkStatus::status(),
          // баннер cookie: сколько браузеров разрешили аналитику (журнал и «С чего работают» видят только их)
          'consent' => Consent::summary(30),
          'tarNew' => class_exists('TarWatch') ? TarWatch::newCount() : 0,   // 194-я: вкладка «Тарифы» — сколько не разобрано
          // пересланные нам ответы ботов поставщиков (вода / свет / газ) — живые тексты, чтобы поправить Telegram::botKind
          'botReplies' => Db::q("SELECT r.id, r.user_id, r.src, r.kind, r.text, r.msg_at, u.email, i.username AS tg_username FROM vk_replies r LEFT JOIN users u ON u.id = r.user_id
            LEFT JOIN user_identities i ON i.user_id = r.user_id AND i.type = 'telegram' ORDER BY r.id DESC LIMIT 30")->fetchAll(),
          // кабинет Водоканала: что увидел наш сервер при проверках и отправках (структура без личных данных)
          'vkcab' => array_reverse(array_slice(VkCab::log(), -15)),
          'htmcab' => array_reverse(array_slice(HtmSvc::log(), -15)),
          // свет: проба обленерго с украинского адреса (NAS/Mac владельца) — итог и команда с кнопкой «Скопировать»
          'uaProbe' => (object)RelayProbe::summary(), 'uaCmd' => RelayProbe::command(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua'),
          // ретранслятор на NAS: токен и сценарий для DSM, на связи ли, очередь, пауза
          'relay' => Relay::admin(Cfg::appUrlKnown() ? Cfg::appUrl() : 'https://peredai.com.ua'),
          // сбои сервера (500): что упало и где — SITE_DATA/tmp/errors.jsonl
          'errors' => ErrLog::list(30),
        ];
      }
      case 'GET /api/admin/activity': return self::activity((int)($q['months'] ?? 3), !empty($q['all']));
      case 'GET /api/admin/users': {
        $s = trim((string)($q['q'] ?? ''));
        if ($s === '') return ['users' => self::users()];
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($s)) . '%';
        return ['users' => self::users('WHERE LOWER(COALESCE(u.email, \'\')) LIKE ? OR LOWER(COALESCE(i.username, \'\')) LIKE ? OR i.external_id = ? OR u.id = ? OR LOWER(COALESCE(s.data, \'\')) LIKE ?', [$like, $like, $s, (int)$s, $like])];
      }
      case 'GET /api/admin/user': {
        $id = (int)($q['id'] ?? 0);
        $u = self::users('WHERE u.id = ?', [$id]); if (!$u) throw new HttpError(404, 'not_found');
        $st = Db::one('SELECT data FROM user_state WHERE user_id = ?', [$id]);
        return ['user' => $u[0], 'state' => $st ? json_decode($st['data'], true) : null,
          'feedback' => Db::q('SELECT * FROM feedback WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$id])->fetchAll(),
          'photos' => self::photos('WHERE ph.user_id = ?', [$id], 100),
          'reports' => Db::q('SELECT * FROM recog_reports WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$id])->fetchAll(),
          'audit' => Db::q('SELECT action, ip, created_at FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$id])->fetchAll(),
          'devices' => Visits::ofUser($id)];
      }
      case 'GET /api/admin/feedback':
        return ['feedback' => Db::q("SELECT f.*, u.email, i.username AS tg_username FROM feedback f LEFT JOIN users u ON u.id = f.user_id
          LEFT JOIN user_identities i ON i.user_id = f.user_id AND i.type = 'telegram' ORDER BY f.id DESC LIMIT 500")->fetchAll()];
      case 'POST /api/admin/feedback/reply': return Feedback::reply($in);
      case 'POST /api/admin/feedback': {
        $st = (string)($in['status'] ?? '');
        if (!in_array($st, ['new', 'done', 'spam'], true)) throw new HttpError(422, 'bad_status');
        Db::q('UPDATE feedback SET status = ? WHERE id = ?', [$st, (int)($in['id'] ?? 0)]);
        return ['ok' => true];
      }
      case 'GET /api/admin/photos': {
        $f = (string)($q['filter'] ?? '');
        return ['photos' => $f === 'problems' ? self::photos("WHERE ph.status = 'failed' OR ph.problem IS NOT NULL") : self::photos()];
      }
      case 'GET /api/admin/settings': return self::settings();
      case 'POST /api/admin/settings/anthropic': {
        if (!empty($in['clear'])) { Cfg::saveRuntime(['anthropic_api_key' => null]); return ['ok' => true, 'settings' => self::settings()]; }
        $key = trim((string)($in['key'] ?? '')); $model = trim((string)($in['model'] ?? ''));
        if ($model !== '' && !preg_match('/^[a-z0-9][a-z0-9.\-]{2,80}$/', $model)) throw new HttpError(422, 'bad_model', ['human' => 'Имя модели — латиница, цифры, точки и дефисы, например claude-sonnet-5-5.']);
        if ($key === '' && !Cfg::get('anthropic_api_key')) throw new HttpError(422, 'no_key', ['human' => 'Вставьте ключ API (начинается с sk-ant-).']);
        if ($key !== '' && !preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,250}$/', $key)) throw new HttpError(422, 'bad_key', ['human' => 'Это не похоже на ключ Anthropic: он начинается с sk-ant- и без пробелов.']);
        $useKey = $key !== '' ? $key : (string)Cfg::get('anthropic_api_key'); $useModel = $model !== '' ? $model : (string)Cfg::get('anthropic_model');
        try { $chk = Recognize::checkKey($useKey, $useModel); }
        catch (HttpError $e) { throw new HttpError(422, 'key_check_failed', ['human' => 'Проверка не прошла, ничего не сохранено. ' . ($e->extra['human'] ?? $e->err)]); }
        Cfg::saveRuntime(['anthropic_api_key' => $key !== '' ? $key : (Cfg::runtime()['anthropic_api_key'] ?? null), 'anthropic_model' => $model !== '' ? $model : (Cfg::runtime()['anthropic_model'] ?? null)]);
        return ['ok' => true, 'checked' => $chk, 'settings' => self::settings()];
      }
      case 'POST /api/admin/settings/telegram': {
        if (!empty($in['clear'])) {
          if (Cfg::get('bot_token')) try { Telegram::call('deleteWebhook', []); } catch (Throwable $e) {}
          Cfg::saveRuntime(['bot_token' => null, 'bot_username' => null, 'webhook_secret' => null]); return ['ok' => true, 'settings' => self::settings()];
        }
        $token = trim((string)($in['token'] ?? ''));
        if ($token === '') { $token = (string)Cfg::get('bot_token'); if ($token === '') throw new HttpError(422, 'no_token', ['human' => 'Вставьте токен бота от @BotFather.']); }
        return self::setBot($token) + ['settings' => self::settings()];
      }
      // почта (81-я): проверить тестовым письмом и только потом сохранить; clear — удалить
      case 'POST /api/admin/settings/apns': {   // 186-я: ключ APNs (.p8), Key ID, Team ID — пуші iPhone
        if (!empty($in['clear'])) { Cfg::saveRuntime(['apns_key' => null, 'apns_key_id' => null, 'apns_team_id' => null]); return ['ok' => true, 'settings' => self::settings()]; }
        $pem = trim((string)($in['key'] ?? '')); $kid = strtoupper(trim((string)($in['keyId'] ?? ''))); $team = strtoupper(trim((string)($in['teamId'] ?? '')));
        if ($pem === '') $pem = (string)Cfg::get('apns_key');
        $err = Push::checkKey($pem, $kid, $team); if ($err) throw new HttpError(422, 'bad_apns', ['human' => $err . ' Ничего не сохранено.']);
        Cfg::saveRuntime(['apns_key' => $pem, 'apns_key_id' => $kid, 'apns_team_id' => $team]);
        try { Push::jwt(); } catch (Throwable $e) { throw new HttpError(422, 'bad_apns', ['human' => 'Ключ сохранён, но подписать им не получилось: ' . $e->getMessage()]); }
        return ['ok' => true, 'settings' => self::settings()];
      }
      case 'POST /api/admin/settings/mail': return Mail::adminSave($in) + ['settings' => self::settings()];
      case 'POST /api/admin/settings/jar': {   // 196-я: банка monobank «на каву» — посилання send.monobank.ua/jar/…; порожнє — прибрати пункт
        $u = self::jarNorm((string)($in['url'] ?? ''));
        if (empty($in['clear']) && trim((string)($in['url'] ?? '')) !== '' && $u === '') throw new HttpError(422, 'bad_jar', ['human' => 'Это не ссылка на банку: нужна вида https://send.monobank.ua/jar/XXXXXXXX (в приложении monobank: банка → «Поділитися» → «Скопіювати посилання»). Ничего не сохранено.']);
        Cfg::saveRuntime(['jar_url' => !empty($in['clear']) || $u === '' ? null : $u]);
        return ['ok' => true, 'settings' => self::settings()];
      }
      case 'GET /api/admin/devices': return Visits::summary((int)($q['days'] ?? 30), !empty($q['all']));
      case 'GET /api/admin/geo': return GeoStats::report(!empty($q['all']));   // звідки люди, постачальники, розхід і суми (без e-mail і адрес)
      case 'GET /api/admin/visitgeo': return Visits::geoReport((int)($q['days'] ?? 30), !empty($q['all']));   // звідки заходять: країни, міста, по днях (120-а)
      case 'GET /api/admin/journal': return Journal::sessions((int)($q['days'] ?? 7), !empty($q['all']));
      case 'GET /api/admin/journal/session': return Journal::session((string)($q['vid'] ?? ''), (string)($q['sid'] ?? ''));
      case 'POST /api/admin/journal/tag': Journal::tag((string)($in['vid'] ?? ''), (string)($in['tag'] ?? '')); return ['ok' => true];
      case 'GET /api/admin/reminders': {
        $next = Reminders::next(time());
        return ['next' => $next, 'preview' => $next ? Reminders::preview($next['kind'], $next['ym']) : [], 'log' => Reminders::log(), 'cron' => Cron::read() + ['ago' => Cron::age()],
          'telegram' => (bool)Cfg::get('bot_token')];
      }
      case 'GET /api/admin/weather': return Weather::range((string)($q['from'] ?? ''), (string)($q['to'] ?? ''));
      // история версий данных пользователя и «Восстановить эту версию»
      case 'GET /api/admin/state/history': return ['history' => StateHist::list((int)($q['id'] ?? 0))];
      case 'GET /api/admin/state/version': return ['state' => StateHist::get((int)($q['user'] ?? 0), (int)($q['id'] ?? 0))];
      case 'POST /api/admin/state/restore': return StateHist::restore((int)($in['user'] ?? 0), (int)($in['id'] ?? 0), $me);
      case 'GET /api/admin/reports':
        return ['reports' => array_map(fn($x) => $x + ['guest' => !(int)$x['user_id'] && !empty($x['vid']) ? Journal::label((string)$x['vid']) : null],
          Db::q("SELECT r.*, u.email, i.username AS tg_username FROM recog_reports r LEFT JOIN users u ON u.id = r.user_id
          LEFT JOIN user_identities i ON i.user_id = r.user_id AND i.type = 'telegram' ORDER BY r.id DESC LIMIT 500")->fetchAll())];
    }
    throw new HttpError(404, 'not_found');
  }

  private static function mask(string $v): string { return $v === '' ? '' : (strlen($v) > 14 ? substr($v, 0, 7) . '…' . substr($v, -4) : '••••'); }
  /** Что сейчас включено — без раскрытия секретов. */
  /** Подключить бота по токену: getMe → сохранить (settings.json), вебхук/кнопка/команды (Telegram::setup), описание и команды прежнего бота — новому
   *  (Telegram::copyProfile, у прежнего снимается вебхук). → ['ok', 'bot', 'setup', 'moved'] (без токенов). */
  public static function setBot(string $token): array {
    if (!preg_match('/^\d{5,15}:[A-Za-z0-9_\-]{30,60}$/', $token)) throw new HttpError(422, 'bad_token', ['human' => 'Токен выглядит как 1234567890:AA… — скопируйте его из сообщения @BotFather целиком.']);
    $me = Telegram::call('getMe', [], $token);
    if (empty($me['ok']) || empty($me['result']['username'])) throw new HttpError(422, 'token_rejected', ['human' => 'Telegram не принял токен: ' . ($me['description'] ?? 'нет ответа') . '. Ничего не сохранено.']);
    $was = (string)Cfg::get('bot_token');   // прежний бот — перенести его описание и команды новому
    Cfg::saveRuntime(['bot_token' => $token, 'bot_username' => (string)$me['result']['username'],
      'webhook_secret' => Cfg::runtime()['webhook_secret'] ?? (Cfg::get('webhook_secret') ?: bin2hex(random_bytes(24)))]
      // прежний бот: люди ещё открывают сайт из его меню — их вход (initData подписан старым токеном) примем, пока не нажмут «Старт» у нового
      + ($was !== '' && $was !== $token ? ['bot_token_prev' => $was] : []));
    $setup = Telegram::setup();
    $moved = $was !== '' && $was !== $token ? Telegram::copyProfile($was, $token) : null;
    if ($moved) @file_put_contents(Cfg::data() . '/cache/bot_moved.json', json_encode(['at' => time(), 'from' => $moved['old'] ?? '', 'to' => (string)$me['result']['username'], 'copied' => $moved['copied'], 'skipped' => $moved['skipped'], 'errors' => $moved['errors']], JSON_UNESCAPED_UNICODE), LOCK_EX);
    return ['ok' => $setup['ok'], 'bot' => $me['result']['username'], 'setup' => $setup, 'moved' => $moved];
  }
  /** 196-я: посилання на банку monobank — лише https://send.monobank.ua/jar/<id> (без ?…, #…, «/» в кінці; без https:// — допишемо). Не те — ''. */
  public static function jarNorm(string $u): string {
    $u = trim($u); if ($u === '') return '';
    if (!preg_match('~^https?://~i', $u)) $u = 'https://' . ltrim($u, '/');
    $u = preg_replace('~[?#].*$~', '', $u); $u = rtrim($u, '/');
    return preg_match('~^https?://send\.monobank\.ua/jar/([A-Za-z0-9]{6,24})$~i', $u, $m) ? 'https://send.monobank.ua/jar/' . $m[1] : '';
  }
  public static function jarUrl(): string { return self::jarNorm((string)Cfg::get('jar_url')); }
  private static function settings(): array {
    $tg = null;
    if (Cfg::get('bot_token')) { $w = Telegram::call('getWebhookInfo', []); $r = $w['result'] ?? [];
      $tg = ['ok' => !empty($w['ok']), 'url' => $r['url'] ?? null, 'pending' => $r['pending_update_count'] ?? null, 'lastError' => $r['last_error_message'] ?? null, 'lastErrorAt' => isset($r['last_error_date']) ? gmdate('c', (int)$r['last_error_date']) : null]; }
    return [
      'anthropic' => ['key' => self::mask((string)Cfg::get('anthropic_api_key')), 'source' => Cfg::source('anthropic_api_key'), 'model' => (string)Cfg::get('anthropic_model'), 'modelSource' => Cfg::source('anthropic_model') ?? 'default'],
      'telegram' => ['token' => self::mask((string)Cfg::get('bot_token')), 'source' => Cfg::source('bot_token'), 'username' => (string)Cfg::get('bot_username'), 'webhook' => $tg,
        'webhookExpected' => Cfg::appUrl() . 'api/bot/webhook'],
      'mail' => Mail::adminView(),
      'apns' => ['keyId' => (string)Cfg::get('apns_key_id'), 'teamId' => (string)Cfg::get('apns_team_id'), 'key' => Cfg::get('apns_key') ? 'есть' : '', 'source' => Cfg::source('apns_key'),
        'push' => class_exists('Push', false) ? Push::summary() : null],
      'jar' => ['url' => self::jarUrl(), 'source' => Cfg::source('jar_url')],
      'appUrl' => Cfg::appUrl(), 'host' => parse_url(Cfg::appUrl(), PHP_URL_HOST),
    ];
  }

  /** Байты фото для админки (папка данных наружу не отдаётся). */
  public static function photoFile(string $id): array {
    if (!preg_match('/^[a-f0-9]{24}$/', $id)) throw new HttpError(404, 'not_found');
    $p = Db::one('SELECT * FROM photos WHERE id = ?', [$id]);
    if (!$p || !is_file(Recognize::path($p))) throw new HttpError(404, 'not_found');
    return ['path' => Recognize::path($p), 'mime' => $p['mime']];
  }

  /** Удалить фото старше photo_keep_days (зовёт cron.php). */
  public static function cleanup(): int {
    $before = gmdate('c', time() - 86400 * max(1, (int)Cfg::get('photo_keep_days', 90))); $n = 0;
    // фото записей истории (kept = 1) живут, пока человек не удалил запись
    foreach (Db::q('SELECT * FROM photos WHERE created_at < ? AND kept = 0', [$before])->fetchAll() as $p) { @unlink(Recognize::path($p)); $n++; }
    Db::q('DELETE FROM photos WHERE created_at < ? AND kept = 0', [$before]);
    Db::q('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400 * 2]);
    Db::q('DELETE FROM sessions WHERE expires_at < ?', [time()]);
    Db::q('DELETE FROM vk_replies WHERE msg_at < ?', [time() - 60 * 86400]);
    Db::q('DELETE FROM vk_events WHERE at < ?', [time() - 60 * 86400]);
    return $n;
  }
}

/** История версий данных пользователя (user_state_hist). При каждом PUT /api/state прошлая версия уходит сюда — если сохранение
 *  что-то затёрло (03.11.2026 вход затёр квартиру владельца), её можно вернуть из /admin → карточка → «История версий».
 *  Хранится сжатой (gz + base64). Чистка (cron, раз в час): за последние 48 ч — все (до 200 на человека), старше — последняя за
 *  каждый день, старше 30 дней — удаляется. */
final class StateHist {
  const KEEP_ALL_H = 48, KEEP_ALL_MAX = 200, KEEP_DAYS = 30, LIST_MAX = 300;

  public static function pack(string $json): array {
    if (function_exists('gzdeflate')) { $z = gzdeflate($json, 6); if ($z !== false) return [base64_encode($z), 'gz']; }
    return [$json, ''];
  }
  public static function raw(array $row): ?string {
    if (($row['enc'] ?? '') === 'gz') { $b = base64_decode((string)$row['data'], true); $j = $b === false ? false : @gzinflate($b); return is_string($j) ? $j : null; }
    return (string)$row['data'];
  }
  /** Положить версию в историю: json — данные, version — её номер, savedAt — когда она стала текущей. */
  public static function put(int $uid, string $json, int $version, string $savedAt, string $reason = 'put'): void {
    [$d, $e] = self::pack($json);
    Db::q('INSERT INTO user_state_hist (user_id, version, data, enc, bytes, saved_at, replaced_at, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      [$uid, $version, $d, $e, strlen($json), $savedAt, Http::iso(), $reason]);
  }

  /** Названия квартир (как в приложении: своё имя, иначе адрес, иначе «Моя квартира» / «Квартира N»). */
  private static function labels(?array $s): array {
    $out = []; $i = 0;
    foreach ((array)($s['places'] ?? []) as $p) {
      if (!is_array($p) || !empty($p['deleted'])) continue;
      $out[] = trim((string)($p['name'] ?? '')) ?: (trim((string)($p['address'] ?? '')) ?: ($i ? 'Квартира ' . ($i + 1) : 'Моя квартира')); $i++;
    }
    return $out;
  }
  private static function item(array $r): array {
    $j = self::raw($r); $s = $j === null ? null : json_decode($j, true);
    return ['id' => (int)$r['id'], 'version' => (int)$r['version'], 'savedAt' => $r['saved_at'], 'replacedAt' => $r['replaced_at'], 'reason' => $r['reason'],
      'bytes' => (int)$r['bytes'], 'ok' => is_array($s), 'summary' => is_array($s) ? Admin::stateSummary($j) : null, 'labels' => is_array($s) ? self::labels($s) : []];
  }
  /** Версии пользователя для /admin: сначала текущая (current: true), дальше прошлые — от новых к старым, со сводкой каждой. */
  public static function list(int $uid): array {
    $out = [];
    $cur = Db::one('SELECT data, version, updated_at FROM user_state WHERE user_id = ?', [$uid]);
    if ($cur) { $s = json_decode((string)$cur['data'], true);
      $out[] = ['id' => 0, 'current' => true, 'version' => (int)$cur['version'], 'savedAt' => $cur['updated_at'], 'replacedAt' => null, 'reason' => null,
        'bytes' => strlen((string)$cur['data']), 'ok' => true, 'summary' => Admin::stateSummary((string)$cur['data']), 'labels' => self::labels(is_array($s) ? $s : null),
        'restoredAt' => is_array($s) && !empty($s['restoredAt']) ? gmdate('c', intdiv((int)$s['restoredAt'], 1000)) : null]; }
    foreach (Db::q('SELECT * FROM user_state_hist WHERE user_id = ? ORDER BY id DESC LIMIT ' . self::LIST_MAX, [$uid])->fetchAll() as $r) $out[] = self::item($r);
    return $out;
  }
  /** Данные одной версии целиком. */
  public static function get(int $uid, int $id): array {
    $r = Db::one('SELECT * FROM user_state_hist WHERE id = ? AND user_id = ?', [$id, $uid]);
    if (!$r) throw new HttpError(404, 'not_found');
    $s = json_decode((string)self::raw($r), true);
    if (!is_array($s)) throw new HttpError(422, 'broken', ['human' => 'Версия повреждена — восстановить её нельзя.']);
    return $s;
  }

  /** Восстановленная версия должна победить копии в браузерах человека (там слияние по меткам времени, sync.js): всем квартирам и
   *  записям — свежая метка; квартиры и записи, которых в этой версии не было (появились позже), — «надгробия» (deleted), чтобы
   *  устройства их тоже убрали; restoredAt — отменяет более ранний «стереть всё» (wipedAt) на устройствах. Текущая версия при этом
   *  уходит в историю — восстановление можно отменить, вернув её. */
  public static function freshen(array $old, ?array $cur, int $ms): array {
    $s = $old; $s['updatedAt'] = $ms; $s['restoredAt'] = $ms;
    $fix = function (string $k) use (&$s, $cur, $ms): void {
      $have = []; $list = [];
      // 179-я: квартири зливаються по полях (мітки _kt) — відновленій версії всі поля свіжі, інакше старі мітки «поганої» копії взяли б гору
      $kts = function (array $x) use ($k, $ms): array { if ($k !== 'places') return $x; $kt = []; foreach (array_keys($x) as $f) if (!in_array($f, ['_kt', 'updatedAt', 'id'], true)) $kt[$f] = $ms; $x['_kt'] = $kt ?: new stdClass; return $x; };
      foreach ((array)($s[$k] ?? []) as $x) { if (!is_array($x)) continue; $x['updatedAt'] = $ms; $list[] = $kts($x); if (isset($x['id'])) $have[(string)$x['id']] = true; }
      foreach ((array)($cur[$k] ?? []) as $x) { if (!is_array($x) || !isset($x['id']) || isset($have[(string)$x['id']])) continue; $x['deleted'] = true; $x['updatedAt'] = $ms; $list[] = $kts($x); }
      if ($list || isset($s[$k])) $s[$k] = $list;
    };
    foreach (['places', 'readings', 'water', 'mrecs'] as $k) $fix($k);
    if (!isset($s['readings'])) $s['readings'] = [];
    return $s;
  }

  /** «Восстановить эту версию»: данные версии id становятся текущими (новый номер версии), текущие — в историю. */
  public static function restore(int $uid, int $id, array $admin): array {
    $old = self::get($uid, $id);
    $from = (int)Db::one('SELECT version FROM user_state_hist WHERE id = ?', [$id])['version'];
    $row = Db::one('SELECT data, version, updated_at FROM user_state WHERE user_id = ?', [$uid]);
    $cur = $row ? json_decode((string)$row['data'], true) : null;
    $new = self::freshen($old, is_array($cur) ? $cur : null, (int)floor(microtime(true) * 1000));
    $json = json_encode($new, JSON_UNESCAPED_UNICODE);
    if ($row) {
      if (Db::q('UPDATE user_state SET data = ?, version = version + 1, updated_at = ? WHERE user_id = ? AND version = ?', [$json, Http::iso(), $uid, (int)$row['version']])->rowCount() !== 1)
        throw new HttpError(409, 'conflict', ['human' => 'Человек как раз сохранял данные — обновите карточку и повторите.']);
      self::put($uid, (string)$row['data'], (int)$row['version'], (string)$row['updated_at'], 'restore');
    } else Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, 1, ?)', [$uid, $json, Http::iso()]);
    $ver = $row ? (int)$row['version'] + 1 : 1;
    // фото записей восстановленной версии снова хранятся, пока есть запись (удаление записи снимало отметку)
    $ids = [];
    foreach (['readings', 'water', 'mrecs'] as $k) foreach ((array)($old[$k] ?? []) as $x)
      if (is_array($x) && empty($x['deleted'])) foreach ((array)($x['photos'] ?? []) as $p) { $pid = is_array($p) ? (string)($p['id'] ?? '') : ''; if (preg_match('/^[a-f0-9]{24}$/', $pid)) $ids[] = $pid; }
    foreach (array_unique($ids) as $pid) Db::q('UPDATE photos SET kept = 1 WHERE id = ? AND user_id = ?', [$pid, $uid]);
    $who = $admin['email'] ?: ('#' . $admin['id']);
    Db::q('INSERT INTO audit_log (user_id, action, ip, created_at) VALUES (?, ?, ?, ?)', [$uid, mb_substr("восстановлена версия $from → $ver ($who)", 0, 60), null, Http::iso()]);
    return ['ok' => true, 'version' => $ver, 'from' => $from, 'summary' => Admin::stateSummary($json)];
  }

  /** Чистка (cron.php, раз в час). → сколько версий удалено. */
  public static function cleanup(?int $now = null): int {
    $now = $now ?? time(); $n = 0;
    $all = gmdate('c', $now - self::KEEP_ALL_H * 3600);
    $n += Db::q('DELETE FROM user_state_hist WHERE replaced_at < ?', [gmdate('c', $now - self::KEEP_DAYS * 86400)])->rowCount();
    $del = []; $seen = []; $cnt = [];
    // старше 48 ч — последняя версия каждого дня
    foreach (Db::q('SELECT id, user_id, replaced_at FROM user_state_hist WHERE replaced_at < ? ORDER BY user_id, id DESC', [$all])->fetchAll() as $r) {
      $k = $r['user_id'] . ' ' . substr((string)$r['replaced_at'], 0, 10);
      if (isset($seen[$k])) $del[] = (int)$r['id']; else $seen[$k] = true;
    }
    // за 48 ч — все, но не больше KEEP_ALL_MAX на человека
    foreach (Db::q('SELECT id, user_id FROM user_state_hist WHERE replaced_at >= ? ORDER BY user_id, id DESC', [$all])->fetchAll() as $r) {
      $u = (int)$r['user_id']; $cnt[$u] = ($cnt[$u] ?? 0) + 1; if ($cnt[$u] > self::KEEP_ALL_MAX) $del[] = (int)$r['id'];
    }
    foreach (array_chunk($del, 400) as $ch) $n += Db::q('DELETE FROM user_state_hist WHERE id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')', $ch)->rowCount();
    return $n;
  }
}

/** Работают ли бот и кабинет Водоканала. Кабинет — сервер сам открывает страницу входа (cron, раз в 10 мин; итог — SITE_DATA/cache/
 *  vk_status.json). Бот — проверить напрямую нельзя (бот не может писать другому боту): признак жизни — любой пересланный нам ответ
 *  бота (vk_replies) или «Прийняв» в приложении; «не відповідає» — жалобы после последнего признака жизни (vk_events, за сутки).
 *  Бот снова ответил — тем, кто жаловался, наш бот пишет «знову працює» (один раз). */
final class VkStatus {
  const CAB_URL = 'https://billing.vodokanal.kharkov.ua/login';
  public static $fetch = null;   // в тестах: fn(string $url): ['code' => int, 'body' => string, 'err' => ?string, 'ms' => int]
  public static function file(): string { return Cfg::data() . '/cache/vk_status.json'; }
  public static function read(): array { $j = json_decode((string)@file_get_contents(self::file()), true); return is_array($j) ? $j : []; }
  private static function write(array $j): void { @mkdir(dirname(self::file()), 0700, true); @file_put_contents(self::file(), json_encode($j, JSON_UNESCAPED_UNICODE), LOCK_EX); }
  private static function get(string $url): array {
    $t0 = microtime(true); $ch = curl_init($url);
    // 202-а (01.12: сайт відповідав за 16–24 с — 12 с давали «не відповідає», і кнопки «у фоні» не було, хоч сайт працював): 30 с, як у роботі (VkCab::slow)
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
      CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Lichylnyky/1.0; +' . Cfg::appUrl() . ')', CURLOPT_RANGE => '0-200000']);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = $body === false ? curl_error($ch) : null; curl_close($ch);
    return ['code' => $code, 'body' => is_string($body) ? $body : '', 'err' => $err, 'ms' => (int)round((microtime(true) - $t0) * 1000)];
  }
  /** Проверить кабинет: страница входа открылась (200 и текст похож на кабинет) — ok, иначе down. */
  public static function probeCabinet(?int $now = null): array {
    $now = $now ?? time(); $r = self::$fetch ? (self::$fetch)(self::CAB_URL) : self::get(self::CAB_URL);
    $ok = (int)$r['code'] === 200 && preg_match('/водоканал|авториз|логін|логин|пароль|login/iu', (string)$r['body']);
    $j = self::read(); $c = (array)($j['cab'] ?? []); $state = $ok ? 'ok' : 'down';
    $c = ['state' => $state, 'at' => $now, 'code' => (int)$r['code'], 'ms' => (int)($r['ms'] ?? 0), 'err' => $r['err'] ? mb_substr((string)$r['err'], 0, 120) : null,
      'since' => ($c['state'] ?? null) === $state ? (int)($c['since'] ?? $now) : $now, 'everOk' => !empty($c['everOk']) || $ok, 'lastOk' => $ok ? $now : ($c['lastOk'] ?? null)];
    $j['cab'] = $c; $j['log'] = array_slice(array_merge((array)($j['log'] ?? []), [[$now, $state, (int)$r['code']]]), -144);
    self::write($j); return $c;
  }
  /** 202-а: робот щойно отримав від сайту Водоканалу живу сторінку (вхід, форма) — сайт працює, хоч проба й не дочекалась: стан ok одразу, не чекаючи проби (раз на 60 с). */
  public static function alive(?int $now = null): void {
    $now = $now ?? time(); $j = self::read(); $c = (array)($j['cab'] ?? []);
    if (($c['state'] ?? '') === 'ok' && $now - (int)($c['lastOk'] ?? 0) < 60) return;
    $j['cab'] = ['state' => 'ok', 'at' => $now, 'code' => 200, 'ms' => (int)($c['ms'] ?? 0), 'err' => null, 'since' => ($c['state'] ?? null) === 'ok' ? (int)($c['since'] ?? $now) : $now,
      'everOk' => true, 'lastOk' => $now, 'via' => 'robot'];
    self::write($j);
  }
  public static function bot(?int $now = null): array {
    $now = $now ?? time();
    $alive = max((int)(Db::one("SELECT MAX(msg_at) AS n FROM vk_replies WHERE src = 'vk'")['n'] ?? 0), (int)(Db::one("SELECT MAX(at) AS n FROM vk_events WHERE kind = 'ok'")['n'] ?? 0));
    $sil = Db::one("SELECT COUNT(DISTINCT user_id) AS n, MIN(at) AS a FROM vk_events WHERE kind = 'silent' AND at > ? AND at > ?", [$alive, $now - 86400]);
    if ((int)($sil['n'] ?? 0) > 0) return ['state' => 'silent', 'since' => (int)$sil['a'], 'users' => (int)$sil['n'], 'lastOk' => $alive ?: null];
    if ($alive && $now - $alive < 7 * 86400) return ['state' => 'ok', 'lastOk' => $alive];
    return ['state' => 'unknown', 'lastOk' => $alive ?: null];
  }
  /** Для приложения и /admin. Кабинет, который ни разу не открылся с нашего сервера (может не пускать заграничные адреса), — everOk: false. */
  public static function status(): array {
    $c = self::read()['cab'] ?? null;
    // send — можно ли отправлять показания через кабинет нашим сервером (VkCab: есть разбор HTML, не выключено)
    return ['bot' => self::bot(), 'cab' => is_array($c) ? array_intersect_key($c, array_flip(['state', 'at', 'since', 'everOk', 'lastOk', 'code'])) + ['send' => VkCab::ready()] : null,
      // проба «не знайдено» (VkCab::probe): узнали ли мы ответ живого сайта на выдуманный рахунок — без личных данных
      'probe' => self::read()['probe'] ?? null, 'recheck' => self::read()['recheck'] ?? null];
  }
  /** Диагностика «незнайома сторінка» (живой «Перевірити» 07.11.2026 → форма показаний без полей): раз на RECHECK_V сервер сам входит на сайт
   *  Водоканала рахунком и прізвищем из сохранённых квартир УЧЁТОК АДМИНА (config.php → admins) — только чтение, ничего не отправляет —
   *  и пишет скелет страницы (журнал, /api/health → vkcab.lastErr) и куски скриптов сайта (/api/vk/status → recheck.js). → итог или null. */
  const RECHECK_V = 1;
  /** Тот же заход, пока у рахунків админа период закрыт («показання прийняті», полей нет): раз в сутки, в 7-м часу по Киеву, — до первого
   *  открытого периода (форма показаний с полями или незнакомая страница — она и пишется в журнал скелетом). Потом — только с новой RECHECK_V. */
  public static function recheckDue(array $rc, int $now): bool {
    if ((int)($rc['v'] ?? 0) !== self::RECHECK_V) return true;
    $res = (array)($rc['res'] ?? []);
    $closed = $res && !array_filter($res, fn($x) => ($x['error'] ?? '') === 'ok' && (int)($x['meters'] ?? 0) > 0) && array_filter($res, fn($x) => ($x['error'] ?? '') === 'ok');
    return $closed && $now - (int)($rc['at'] ?? 0) >= 20 * 3600 && (int)Gpv::kyiv($now)->format('G') === 7;
  }
  public static function recheck(?int $now = null): ?array {
    $now = $now ?? time();
    $j = self::read(); if (!self::recheckDue((array)($j['recheck'] ?? []), $now) || !VkCab::ready()) return null;
    if (empty($j['cab']['everOk'])) return null;
    $res = []; $js = []; $seen = [];
    foreach (Db::q('SELECT u.id, u.email, s.data FROM users u JOIN user_state s ON s.user_id = u.id')->fetchAll() as $u) {
      if (!Admin::is(['id' => (int)$u['id'], 'email' => $u['email']])) continue;
      $st = json_decode((string)$u['data'], true); if (!is_array($st)) continue;
      foreach ((array)($st['places'] ?? []) as $pl) {
        $w = (array)($pl['water'] ?? []); $acc = preg_replace('/\D/', '', VkBills::wacc($w)); $fam = trim((string)($w['surname'] ?? ''));
        if (strlen($acc) < 5 || $fam === '' || isset($seen[$acc]) || count($res) >= 3) continue;
        $seen[$acc] = 1;
        try { $in = VkCab::input(['acc' => $acc, 'fam' => $fam]); } catch (HttpError $e) { continue; }
        $d = VkCab::diagnose($in[0], $in[1]); $res[] = ['error' => $d['error'], 'meters' => $d['meters']]; if (!$js && $d['js']) $js = $d['js'];
      }
    }
    if (!$js) $js = VkCab::scriptBits([VkCab::base() . '/js/common.js']);   // скрипт сайта открыт и без входа
    $j = self::read(); $prev = (array)($j['recheck'] ?? []);
    $j['recheck'] = ['v' => self::RECHECK_V, 'at' => $now, 'res' => $res, 'js' => $js, 'n' => ((int)($prev['v'] ?? 0) === self::RECHECK_V ? (int)($prev['n'] ?? 1) : 0) + 1];
    if (array_filter($res, fn($x) => ($x['error'] ?? '') === 'ok' && (int)($x['meters'] ?? 0) > 0)) $j['recheck']['formAt'] = $now;   // увидели открытый период
    self::write($j);
    return $j['recheck'];
  }
  /** Проба «не знайдено» на живом сайте — раз на VkCab::PROBE_V, когда кабинет открывается; сайт не ответил — ещё до 3 раз. → итог или null. */
  public static function probeNotFound(?int $now = null): ?array {
    $j = self::read(); $p = (array)($j['probe'] ?? []); $same = (int)($p['v'] ?? 0) === VkCab::PROBE_V;
    if (empty($j['cab']['everOk']) || ($j['cab']['state'] ?? '') !== 'ok') return null;
    if ($same && (($p['error'] ?? '') !== 'cab_down' || (int)($p['tries'] ?? 0) >= 3)) return null;
    $r = VkCab::probe($now) + ['tries' => $same ? (int)($p['tries'] ?? 0) + 1 : 1];
    $j = self::read(); $j['probe'] = $r; self::write($j);
    return $r;
  }
  public static function event(int $uid, string $kind): array {
    if (!in_array($kind, ['send', 'ok', 'silent', 'err'], true)) throw new HttpError(422, 'bad_kind');
    $before = self::bot();
    Db::q('INSERT INTO vk_events (user_id, kind, at, notified) VALUES (?, ?, ?, 0)', [$uid, $kind, time()]);
    if ($kind === 'ok') self::aliveAgain($before, $uid);
    return ['ok' => true, 'status' => self::status()];
  }
  /** Бот снова отвечает (был «не відповідає») — пишем тем, кто жаловался за 3 дня (кроме того, кто сам это заметил). → сколько написали. */
  public static function aliveAgain(array $before, int $except = 0): int {
    if (($before['state'] ?? '') !== 'silent') return 0;
    $rows = Db::q("SELECT DISTINCT e.user_id, i.external_id, s.data FROM vk_events e JOIN user_identities i ON i.user_id = e.user_id AND i.type = 'telegram'
      LEFT JOIN user_state s ON s.user_id = e.user_id WHERE e.kind = 'silent' AND e.notified = 0 AND e.at > ? AND e.user_id <> ?", [time() - 3 * 86400, $except])->fetchAll();
    $n = 0;
    foreach ($rows as $r) {
      $st = json_decode((string)($r['data'] ?? ''), true); $ru = (($st['remind']['lang'] ?? '') === 'ru');
      $p = ['chat_id' => $r['external_id'], 'text' => $ru ? "Бот Водоканала снова отвечает. Откройте «передай» и нажмите «Отправить в Водоканал» ещё раз." : "Бот Водоканалу знову відповідає. Відкрийте «передай» й натисніть «Відправити у Водоканал» ще раз."];
      if (Cfg::appUrlKnown()) $p['reply_markup'] = ['inline_keyboard' => [[['text' => $ru ? 'Открыть «передай»' : 'Відкрити «передай»', 'web_app' => ['url' => Cfg::appUrl() . '?go=water-cold']]]]];
      try { Telegram::call('sendMessage', $p); $n++; } catch (Throwable $e) { /* не дошло — не страшно */ }
    }
    Db::q("UPDATE vk_events SET notified = 1 WHERE kind = 'silent' AND notified = 0");
    return $n;
  }
}

/** Средняя суточная температура в Харькове (Open-Meteo: архив + последние дни из прогноза), кэш в SITE_DATA/cache. */
final class Weather {
  const LAT = 49.99, LON = 36.23;
  public static $fetch = null;   // в тестах подменяется: fn(string $url): ?array
  private static function get(string $url): ?array {
    if (self::$fetch) return (self::$fetch)($url);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'teplo_test']);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200) return null;
    $j = json_decode((string)$r, true); return is_array($j) ? $j : null;
  }
  private static function merge(?array $j, array &$out): void {
    $d = $j['daily'] ?? null; if (!$d) return;
    foreach ((array)($d['time'] ?? []) as $i => $day) { $t = $d['temperature_2m_mean'][$i] ?? null; if (is_numeric($t) && !isset($out[$day])) $out[$day] = round((float)$t, 1); }
  }
  public static function range(string $from, string $to): array {
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    if (!preg_match($re, $from) || !preg_match($re, $to) || $from > $to) throw new HttpError(422, 'bad_range');
    $today = gmdate('Y-m-d'); if ($to > $today) $to = $today;
    if ($from < '2015-01-01') $from = '2015-01-01';
    if ($from < gmdate('Y-m-d', strtotime($to . ' -6 years'))) $from = gmdate('Y-m-d', strtotime($to . ' -6 years'));
    $dir = Cfg::data() . '/cache'; @mkdir($dir, 0700, true);
    $f = $dir . '/weather_' . $from . '_' . $to . '.json';
    // старые периоды не меняются — кэш навсегда; если захватывает последние 10 дней — на 6 часов
    $fresh = $to < gmdate('Y-m-d', time() - 10 * 86400) ? PHP_INT_MAX : 6 * 3600;
    if (is_file($f) && time() - filemtime($f) < $fresh) { $c = json_decode((string)file_get_contents($f), true); if (is_array($c)) return ['days' => $c, 'cached' => true]; }
    $out = []; $q = '&daily=temperature_2m_mean&timezone=Europe%2FKyiv';
    self::merge(self::get('https://archive-api.open-meteo.com/v1/archive?latitude=' . self::LAT . '&longitude=' . self::LON . '&start_date=' . $from . '&end_date=' . $to . $q), $out);
    if ($to >= gmdate('Y-m-d', time() - 92 * 86400)) self::merge(self::get('https://api.open-meteo.com/v1/forecast?latitude=' . self::LAT . '&longitude=' . self::LON . '&past_days=92&forecast_days=1' . $q), $out);
    $out = array_filter($out, fn($k) => $k >= $from && $k <= $to, ARRAY_FILTER_USE_KEY); ksort($out);
    if (!$out) throw new HttpError(502, 'weather_unavailable', ['human' => 'Сервис погоды не ответил.']);
    @file_put_contents($f, json_encode($out));
    return ['days' => $out, 'cached' => false];
  }
}

/** «Звідки й скільки» (89-а, власник 10.11): хто з якого пункту, громади й області (пункт квартири p.city / p.settle → КАТОТТГ), з якими постачальниками
 *  (Providers::kinds пункту), скільки показань, який розхід за місяць і яка виходить ціна й сума — сводно й по людині. Без e-mail, імен і адрес: лише пункт.
 *  Ціна за одиницю — як у застосунку: своя у квартири (p.prov, p.gasPrice) → довідник громади → загальна (Харків: ХТМ, Харківводоканал; світло 4,32; газ 7,96).
 *  GET /api/admin/geo[?all=1] — без своїх і тестових акаунтів (адміни, браузери з позначкою «я/тест»), all=1 — усі. */
final class GeoStats {
  const KINDS = ['elec', 'hot', 'cold', 'gas', 'heat'];   // 147-я: порядок видов
  const UNIT = ['heat' => 'Гкал', 'hot' => 'м³', 'cold' => 'м³', 'elec' => 'кВт·год', 'gas' => 'м³'];
  // загальні ціни застосунку: rules.js C.TARIFF (ХТМ), water.js HOT і TARIFFS (Харківводоканал), elec.js (світло 4,32, газ 7,96)
  const DEF = ['heat' => 1539.50, 'hot' => 86.32, 'elec' => 4.32, 'gas' => 7.96];
  const WATER = [['2000-01-01', 16.032, 8.484], ['2026-10-01', 48.629, 20.61], ['2027-01-01', 57.504, 27.992]];
  public static ?string $today = null;

  private static function num($v): ?float {
    if ($v === null || $v === '' || is_bool($v) || is_array($v)) return null;
    $s = str_replace([',', ' '], ['.', ''], (string)$v); return is_numeric($s) ? (float)$s : null;
  }
  private static function today(): string { return self::$today ?? gmdate('Y-m-d'); }
  /** Розхід за місяць: [[дата, значення]] за останній рік від останньої точки; менше 20 днів чи лічильник «назад» — null. */
  public static function rate(array $pts): ?float {
    $pts = array_values(array_filter($pts, fn($x) => preg_match('/^\d{4}-\d\d-\d\d/', (string)$x[0]) && $x[1] !== null));
    if (count($pts) < 2) return null;
    usort($pts, fn($a, $b) => strcmp($a[0], $b[0]));
    $last = $pts[count($pts) - 1]; $from = gmdate('Y-m-d', strtotime(substr($last[0], 0, 10) . ' -365 days'));
    $pts = array_values(array_filter($pts, fn($x) => $x[0] >= $from)); $first = $pts[0];
    $days = (strtotime(substr($last[0], 0, 10)) - strtotime(substr($first[0], 0, 10))) / 86400; $d = $last[1] - $first[1];
    if ($days < 20 || $d < 0) return null;
    return $d / $days * 30.4;
  }
  /** Пункт квартири: обраний зі списку (p.city), підтверджений (p.settle) чи знайдений за рядком адреси. null — адреси немає. */
  private static array $mc = [];
  public static function where(array $p): ?array {
    $addr = trim((string)($p['address'] ?? '')); $n = $h = null; $how = null;
    $c = is_array($p['city'] ?? null) ? $p['city'] : null; $st = is_array($p['settle'] ?? null) ? $p['settle'] : null;
    if ($c && !empty($c['n']) && !empty($c['h'])) { $n = (string)$c['n']; $h = (string)$c['h']; $how = 'city'; }
    elseif ($st && !empty($st['n']) && !empty($st['h']) && trim((string)($st['a'] ?? '')) === $addr) { $n = (string)$st['n']; $h = (string)$st['h']; $how = 'settle'; }
    if ($n === null && $addr === '') return null;
    $key = $addr . '|' . $n . '|' . $h;
    $m = self::$mc[$key] ?? (self::$mc[$key] = Providers::match($addr !== '' ? $addr : (string)$n, $n, $h) ?? []);
    if (!isset($m['p'])) return ['how' => $m ? 'ambiguous' : 'unknown'];
    $pp = $m['p']; $r = (string)($pp['r'] ?? 'kh');
    return ['n' => $pp['n'], 'h' => $pp['h'], 'r' => $r, 'c' => $pp['c'], 'hromada' => $pp['hromada'], 'district' => $r === 'ky' ? '' : $pp['district'],
      'oblast' => Providers::REGIONS[$r] ?? '', 'how' => $how ?? (string)$m['how'], 'p' => $pp];
  }
  /** Ціна за одиницю по видах для квартири: [вид => [ціна|null, own|dir|def|none]]. */
  public static function prices(array $s, array $p, ?array $kinds): array {
    $pv = (array)($p['prov'] ?? []); $out = []; $outside = $kinds !== null;   // пункт відомий: невідома ціна громади — не підставляємо харківську
    // тепло
    $own = self::num($pv['heat']['price'] ?? null); $d = $kinds['heat'] ?? null; $dhtm = $d && ($d['via'] ?? '') === 'htm';
    if ($own > 0) $out['heat'] = [$own, 'own'];
    elseif ($d && !$dhtm && self::num($d['price'] ?? null) > 0) $out['heat'] = [self::num($d['price']), 'dir'];
    elseif (self::num($s['tariff'] ?? null) > 0) $out['heat'] = [self::num($s['tariff']), 'own'];
    elseif (!$outside || $dhtm) $out['heat'] = [self::DEF['heat'], 'def'];
    else $out['heat'] = [null, 'none'];
    // вода: холодна = водопостачання + водовідведення, гаряча = гаряча + водовідведення
    $t = self::WATER[0]; foreach (self::WATER as $x) if (self::today() >= $x[0]) $t = $x;
    $sup = $t[1]; $dr = $t[2]; $hot = self::DEF['hot']; $src = 'def'; $hsrc = 'def';
    $d = $kinds['water'] ?? null; $dhvk = $d && ($d['via'] ?? '') === 'hvk';
    $wt = is_array($s['wtariff'] ?? null) ? $s['wtariff'] : [];
    if (self::num($wt['supply'] ?? null) > 0) { $sup = self::num($wt['supply']); if (self::num($wt['drain'] ?? null) > 0) $dr = self::num($wt['drain']); $src = 'own'; }
    if (self::num($wt['hot'] ?? null) > 0) { $hot = self::num($wt['hot']); $hsrc = 'own'; }
    if ($d && !$dhvk && self::num($d['supply'] ?? null) > 0) { $sup = self::num($d['supply']); $dr = self::num($d['drain'] ?? null) > 0 ? self::num($d['drain']) : (($d['drain'] ?? null) === 0 ? 0.0 : $dr); $src = 'dir'; }
    elseif ($outside && !$dhvk && $src === 'def') $src = 'none';
    if ($d && !$dhvk && self::num($d['hot'] ?? null) > 0) { $hot = self::num($d['hot']); $hsrc = 'dir'; }
    $w = (array)($pv['water'] ?? []);
    if (self::num($w['supply'] ?? null) > 0) { $sup = self::num($w['supply']); $dr = self::num($w['drain'] ?? null) > 0 ? self::num($w['drain']) : 0.0; $src = 'own'; }
    if (self::num($w['hot'] ?? null) > 0) { $hot = self::num($w['hot']); $hsrc = 'own'; }
    $out['cold'] = $src === 'none' ? [null, 'none'] : [round($sup + $dr, 3), $src];
    $out['hot'] = $src === 'none' && $hsrc === 'def' ? [null, 'none'] : [round($hot + ($src === 'none' ? 0 : $dr), 3), $hsrc === 'def' ? $src : $hsrc];
    // світло й газ — загальнодержавні ціни, якщо своєї немає
    $e = self::num($pv['elec']['price'] ?? null); $out['elec'] = $e > 0 ? [$e, 'own'] : [self::DEF['elec'], 'def'];
    $g = self::num($p['gasPrice'] ?? null); $out['gas'] = $g > 0 ? [$g, 'own'] : [self::DEF['gas'], 'def'];
    return $out;
  }
  /** Квартири людини з видами: постачальник, лічильники, показання, останнє, розхід за місяць, ціна, сума. */
  public static function person(?string $json): array {
    $s = $json ? json_decode($json, true) : null; if (!is_array($s)) return [];
    $live = fn($x) => is_array($x) && empty($x['deleted']);
    $alive = fn($m) => is_array($m) && empty($m['deleted']) && empty($m['removed']);
    $places = array_values(array_filter((array)($s['places'] ?? []), $live));
    if (!$places && !empty($s['meter'])) $places = [['id' => '', 'meter' => $s['meter']]];
    $first = (string)($places[0]['id'] ?? '');
    $rd = array_values(array_filter((array)($s['readings'] ?? []), fn($x) => $live($x) && empty($x['billOnly'])));
    $wr = array_values(array_filter((array)($s['water'] ?? []), fn($x) => $live($x) && empty($x['billOnly'])));
    $mr = array_values(array_filter((array)($s['mrecs'] ?? []), $live));
    $pl = fn($x) => (string)($x['place'] ?? '') !== '' ? (string)$x['place'] : $first;
    $out = [];
    foreach ($places as $p) {
      $pid = (string)($p['id'] ?? ''); $w = self::where($p); $kinds = $w && isset($w['p']) ? Providers::kinds($w['p']) : null;
      $pr = self::prices($s, $p, $kinds); $ks = [];
      $add = function (string $k, int $meters, array $recs, ?float $use) use (&$ks, $pr, $kinds) {
        if (!$meters && !$recs) return;
        $pk = in_array($k, ['hot', 'cold'], true) ? 'water' : $k; $d = $kinds[$pk] ?? null;
        // гаряча вода — від теплопостачальника (ХТМ, Київтеплоенерго), якщо він відомий
        $org = $k === 'hot' && !empty($d['hotOrg']) ? $d['hotOrg'] : ($k === 'hot' && !empty($kinds['heat']['org']) ? $kinds['heat']['org'] : ($d['org'] ?? null));   // 176-я: hotOrg довідника — першим
        $real = array_values(array_filter($recs, fn($x) => empty($x['base'])));
        $last = null; foreach ($real as $x) { $dt = (string)($x['date'] ?? ($x['htm']['date'] ?? '')); if ($dt > (string)$last) $last = $dt; }
        [$price, $src] = $pr[$k];
        $ks[$k] = ['org' => $org, 'meters' => $meters, 'recs' => count($real), 'last' => $last, 'use' => $use !== null ? round($use, 3) : null, 'unit' => self::UNIT[$k],
          'price' => $price, 'src' => $src, 'sum' => $use !== null && $price !== null ? round($use * $price, 2) : null];
      };
      // тепло
      $hm = $alive($p['meter'] ?? null) ? 1 : 0; $hr = array_values(array_filter($rd, fn($x) => $pl($x) === $pid));
      $pts = array_map(fn($x) => [(string)($x['htm']['date'] ?? ''), self::num($x['htm']['energy'] ?? null)], $hr);
      $b = $p['baseline'] ?? ($pid === $first ? ($s['baseline'] ?? null) : null); if (is_array($b)) $pts[] = [(string)($b['date'] ?? ''), self::num($b['energy'] ?? null)];
      $add('heat', $hm, array_map(fn($x) => ['date' => (string)($x['htm']['date'] ?? '')], $hr), $hm || $hr ? self::rate($pts) : null);
      // вода: по кожному лічильнику свого виду, розхід — сума лічильників
      $wm = array_values(array_filter((array)($p['water']['meters'] ?? []), $alive)); $pw = array_values(array_filter($wr, fn($x) => $pl($x) === $pid));
      foreach (['hot', 'cold'] as $k) {
        $ms = array_values(array_filter($wm, fn($m) => ($m['kind'] ?? '') === $k)); $use = null; $recs = [];
        foreach ($ms as $m) {
          $id = (string)($m['id'] ?? ''); $pts = [];
          foreach ($pw as $x) if (isset($x['vals'][$id])) { $pts[] = [(string)($x['date'] ?? ''), self::num($x['vals'][$id])]; $recs[$x['id'] ?? count($recs)] = $x; }
          $u = self::rate($pts); if ($u !== null) $use = ($use ?? 0) + $u;
        }
        $add($k, count($ms), array_values($recs), $use);
      }
      // світло й газ: сума зон
      $mm = array_values(array_filter((array)($p['meters'] ?? []), $alive)); $pm = array_values(array_filter($mr, fn($x) => $pl($x) === $pid));
      foreach (['elec', 'gas'] as $k) {
        $ms = array_values(array_filter($mm, fn($m) => ($m['kind'] ?? '') === $k)); $use = null; $recs = [];
        foreach ($ms as $m) {
          $id = (string)($m['id'] ?? ''); $pts = [];
          foreach ($pm as $x) if (($x['meter'] ?? '') === $id) { $z = array_map([self::class, 'num'], (array)($x['z'] ?? [])); $pts[] = [(string)($x['date'] ?? ''), in_array(null, $z, true) || !$z ? null : array_sum($z)]; $recs[] = $x; }
          $u = self::rate($pts); if ($u !== null) $use = ($use ?? 0) + $u;
        }
        $add($k, count($ms), $recs, $use);
      }
      if (!$ks) continue;
      unset($w['p']);
      $out[] = ['where' => $w, 'kinds' => $ks];
    }
    return $out;
  }
  /** Свої й тестові акаунти: адміни і ті, хто входив з браузерів, позначених «я/тест» (Journal::internal). */
  public static function internalUsers(): array {
    $ids = array_fill_keys(Journal::adminIds(), 1); $vids = array_keys(Journal::internal());
    foreach (array_chunk($vids, 200) as $ch) {
      $in = implode(',', array_fill(0, count($ch), '?'));
      foreach (Db::q("SELECT DISTINCT user_id FROM visits WHERE user_id IS NOT NULL AND vid IN ($in)", $ch)->fetchAll() as $x) $ids[(int)$x['user_id']] = 1;
    }
    return $ids;
  }
  public static function report(bool $all = false): array {
    $skip = $all ? [] : self::internalUsers();
    $rows = Db::q('SELECT u.id, u.created_at, s.data FROM users u JOIN user_state s ON s.user_id = u.id ORDER BY u.id')->fetchAll();
    $people = []; $reg = []; $prov = []; $kind = []; $tot = ['people' => 0, 'places' => 0, 'located' => 0, 'noAddr' => 0, 'unclear' => 0, 'skipped' => 0];
    $avg = fn(array $a) => $a ? round(array_sum($a) / count($a), 3) : null;
    foreach ($rows as $u) {
      $uid = (int)$u['id']; if (isset($skip[$uid])) { $tot['skipped']++; continue; }
      $ps = self::person($u['data']); if (!$ps) continue;
      $tot['people']++; $seenR = []; $seenH = []; $seenS = []; $seenP = [];
      foreach ($ps as $pl) {
        $tot['places']++; $w = $pl['where'];
        if (!$w) $tot['noAddr']++; elseif (!isset($w['n'])) $tot['unclear']++; else $tot['located']++;
        if ($w && isset($w['n'])) {
          $r = $w['r']; $reg[$r] = $reg[$r] ?? ['r' => $r, 'name' => $w['oblast'], 'people' => 0, 'places' => 0, 'hromadas' => []];
          $reg[$r]['places']++; if (!isset($seenR[$r])) { $reg[$r]['people']++; $seenR[$r] = 1; }
          $hk = $w['h']; $H = &$reg[$r]['hromadas'];
          $H[$hk] = $H[$hk] ?? ['h' => $hk, 'name' => $w['hromada'], 'district' => $w['district'], 'people' => 0, 'places' => 0, 'settlements' => []];
          $H[$hk]['places']++; if (!isset($seenH[$hk])) { $H[$hk]['people']++; $seenH[$hk] = 1; }
          $sk = $w['n']; $S = &$H[$hk]['settlements'];
          $S[$sk] = $S[$sk] ?? ['n' => $sk, 'c' => $w['c'], 'people' => 0, 'places' => 0]; $S[$sk]['places']++;
          if (!isset($seenS[$hk . '|' . $sk])) { $S[$sk]['people']++; $seenS[$hk . '|' . $sk] = 1; }
          unset($H, $S);
        }
        foreach ($pl['kinds'] as $k => $x) {
          $org = $x['org'] ?? ($w && isset($w['n']) ? '' : null); $pk = $k . '|' . (string)$org;
          $prov[$pk] = $prov[$pk] ?? ['kind' => $k, 'org' => $org, 'people' => 0, 'places' => 0, 'meters' => 0, 'recs' => 0, 'use' => [], 'price' => [], 'sum' => [], 'src' => [], 'regions' => []];
          $P = &$prov[$pk]; $P['places']++; $P['meters'] += $x['meters']; $P['recs'] += $x['recs'];
          if (!isset($seenP[$pk])) { $P['people']++; $seenP[$pk] = 1; }
          if ($x['use'] !== null) $P['use'][] = $x['use']; if ($x['price'] !== null) $P['price'][] = $x['price']; if ($x['sum'] !== null) $P['sum'][] = $x['sum'];
          $P['src'][$x['src']] = ($P['src'][$x['src']] ?? 0) + 1; if ($w && isset($w['r'])) $P['regions'][$w['oblast']] = 1;
          unset($P);
          $kind[$k] = $kind[$k] ?? ['kind' => $k, 'unit' => self::UNIT[$k], 'people' => [], 'places' => 0, 'meters' => 0, 'recs' => 0, 'use' => [], 'price' => [], 'sum' => []];
          $K = &$kind[$k]; $K['places']++; $K['people'][$uid] = 1; $K['meters'] += $x['meters']; $K['recs'] += $x['recs'];
          if ($x['use'] !== null) $K['use'][] = $x['use']; if ($x['price'] !== null) $K['price'][] = $x['price']; if ($x['sum'] !== null) $K['sum'][] = $x['sum'];
          unset($K);
        }
      }
      $people[] = ['id' => $uid, 'since' => substr((string)$u['created_at'], 0, 7), 'places' => $ps];
    }
    // зведення: середні, мін–макс суми, сортування за кількістю людей
    $fin = function (array $x) use ($avg) {
      $x['n'] = count($x['use']); $x['avgUse'] = $avg($x['use']); $x['avgPrice'] = $avg($x['price']); $x['avgSum'] = $x['sum'] ? round(array_sum($x['sum']) / count($x['sum']), 2) : null;
      $x['minSum'] = $x['sum'] ? min($x['sum']) : null; $x['maxSum'] = $x['sum'] ? max($x['sum']) : null; unset($x['use'], $x['price'], $x['sum']); return $x;
    };
    $prov = array_map(function ($x) use ($fin) { $x = $fin($x); $x['regions'] = array_keys($x['regions']); return $x; }, array_values($prov));
    $ko = array_flip(self::KINDS);
    usort($prov, fn($a, $b) => [$ko[$a['kind']], -$a['people'], (string)$a['org']] <=> [$ko[$b['kind']], -$b['people'], (string)$b['org']]);
    $kind = array_map(function ($x) use ($fin) { $x['people'] = count($x['people']); return $fin($x); }, $kind);
    uksort($kind, fn($a, $b) => $ko[$a] <=> $ko[$b]);
    $ro = array_flip(array_keys(Providers::REGIONS));
    $reg = array_values($reg); usort($reg, fn($a, $b) => [-$a['people'], $ro[$a['r']] ?? 9] <=> [-$b['people'], $ro[$b['r']] ?? 9]);
    foreach ($reg as &$r) {
      $r['hromadas'] = array_values($r['hromadas']); usort($r['hromadas'], fn($a, $b) => [-$a['people'], $a['name']] <=> [-$b['people'], $b['name']]);
      foreach ($r['hromadas'] as &$h) { $h['settlements'] = array_values($h['settlements']); usort($h['settlements'], fn($a, $b) => [-$a['people'], $a['n']] <=> [-$b['people'], $b['n']]); }
      unset($h);
    }
    unset($r);
    return ['totals' => $tot, 'regions' => $reg, 'providers' => $prov, 'kinds' => (object)$kind, 'people' => array_reverse($people), 'all' => $all, 'today' => self::today()];
  }
}
