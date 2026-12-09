<?php
// Кабинет Водоканала billing.vodokanal.kharkov.ua (Yii2, ведёт КП «ХТМ» філія «Харківзбут»): «Вхід без реєстрації» —
// особовий рахунок + прізвище → форма показань. Снято 04.11.2026 в Chrome владельца (только просмотр):
//   /login: form#no-login-form → POST /get-form-send-indications, поля _csrf-frontend, NoLoginForm[acc], NoLoginForm[fam]; капчи нет;
//   дальше (по js/common.js сайта): form#send-counters-form, у каждого лічильника DynamicModel[newIndication…], дата — select
//   DynamicModel[dataIndication…] (сайт выставляет одну дату всем).
// Человек нажимает «Відправити через сайт Водоканалу» и подтверждает экран «Перевірте» — тогда наш сервер (Водоканал его пускает
// с 04.11.2026, VkStatus) делает то же, что браузер: открывает /login (cookie + CSRF), вводит рахунок и прізвище, заполняет показания
// и отправляет. Сам, без нажатия, — никогда. Рахунок и прізвище приходят из приложения в каждом запросе и у нас не хранятся.
// Структура страниц, которую увидели (без личных данных: цифры замаскированы), — журнал SITE_DATA/cache/vkcab_log.json, /admin.
declare(strict_types=1);
if (!defined('TEPLO')) { http_response_code(404); exit; }

final class VkCab {
  const BASE = 'https://billing.vodokanal.kharkov.ua';
  /** Ответ сайта «рахунок не знайдено» (свои слова Водоканала). */
  const NF_RE = '/не\s*коректн|некоректн|невірн|неверн|не\s+знайден|не\s+найден|не\s+значат|не\s+співпада|не\s+совпада|не\s+існу|не\s+существ|не\s+відповіда|не\s+соответств/iu';
  /** 208-а (власник 09.12, скрін живого сайту): рахунок і прізвище вірні — сторінка «Стан особового рахунку № …» (адреса, борг, квитанція), а під нею
   *  «На особовому рахунку не значаться лічильники» / «На лицевом счете не значатся счетчики». Це не «не впускає»: впустив, полів показань немає.
   *  Помилка входу на живому — одним реченням «Не коректні дані: … або на особовому рахунку не значаться лічильники» — її відрізняє NF_ONLY. */
  const NM_RE = '/не\s+значат\p{L}*\s+(?:лічильник|счетчик|счётчик)|(?:лічильник|счетчик|счётчик)\p{L}*\s+не\s+значат/iu';
  const NF_ONLY = '/не\s*коректн|некоректн|невірн|неверн|не\s+знайден|не\s+найден|не\s+співпада|не\s+совпада|не\s+існу|не\s+существ|не\s+відповіда|не\s+соответств/iu';
  /** Впустив, але лічильників на рахунку немає: повідомлення сайту лише про лічильники (без «не коректні дані») і форми входу на сторінці немає. */
  public static function noMeters(array $msgs, bool $loginForm): bool {
    if ($loginForm) return false;
    $t = implode(' ', array_merge($msgs['err'] ?? [], $msgs['info'] ?? []));
    return (bool)preg_match(self::NM_RE, $t) && !preg_match(self::NF_ONLY, $t);
  }
  /** В тестах: fn(string $method, string $url, ?string $body, string $cookie): ['code', 'body', 'cookies' => [Set-Cookie…], 'location' => ?string, 'err' => ?string] */
  public static $http = null;
  public static function base(): string { return rtrim((string)Cfg::get('vk_cab_base', self::BASE), '/'); }
  /** Можно ли отправлять через кабинет: есть разбор HTML (php-xml) и не выключено в config.php ('vk_cab_send' => false). */
  public static function ready(): bool { return class_exists('DOMDocument') && Cfg::get('vk_cab_send', true) !== false; }
  public static function logFile(): string { return Cfg::data() . '/cache/vkcab_log.json'; }
  public static function log(): array { $j = json_decode((string)@file_get_contents(self::logFile()), true); return is_array($j) ? $j : []; }

  // ---------- что приходит из приложения ----------
  public static function input(array $in): array {
    $acc = preg_replace('/\D/', '', (string)($in['acc'] ?? '')); $fam = trim(preg_replace('/\s+/u', ' ', (string)($in['fam'] ?? '')));
    if (strlen($acc) < 3 || strlen($acc) > 14) throw new HttpError(422, 'bad_acc', ['human' => self::h('acc')]);
    if (mb_strlen($fam) < 2 || mb_strlen($fam) > 20 || !preg_match("/^[\p{L}'’ʼ\- ]+$/u", $fam)) throw new HttpError(422, 'bad_fam', ['human' => self::h('fam')]);
    return [$acc, $fam];
  }
  private static $lang = 'uk';
  public static function lang(string $l): void { self::$lang = $l === 'ru' ? 'ru' : 'uk'; }
  private static function h(string $k, array $p = []): string {
    $ru = self::$lang === 'ru';
    $m = [
      'acc' => $ru ? 'Впишите лицевой счёт Водоканала — цифры, как в квитанции.' : 'Впишіть особовий рахунок Водоканалу — цифри, як у квитанції.',
      'fam' => $ru ? 'Впишите фамилию владельца счёта, как в квитанции (до 20 букв, без инициалов).' : 'Впишіть прізвище власника рахунку, як у квитанції (до 20 літер, без ініціалів).',
      'down' => $ru ? 'Сайт Водоканала сейчас не отвечает. Попробуйте позже или отправьте через бот Водоканала.' : 'Сайт Водоканалу зараз не відповідає. Спробуйте пізніше або надішліть через бот Водоканалу.',
      'nodom' => $ru ? 'Отправка через сайт Водоканала на нашем сервере ещё не включена. Отправьте через бот Водоканала.' : 'Надсилання через сайт Водоканалу на нашому сервері ще не ввімкнене. Надішліть через бот Водоканалу.',
      'notfound' => $ru ? 'Сайт Водоканала не принял счёт {a} с фамилией «{f}». Проверьте по квитанции лицевой счёт и фамилию владельца — по-украински, без инициалов. Если всё верно, возможно, на счёте не числятся счётчики — тогда отправьте через бот Водоканала.' : 'Сайт Водоканалу не прийняв рахунок {a} з прізвищем «{f}». Перевірте за квитанцією особовий рахунок і прізвище власника — українською, без ініціалів. Якщо все вірно, можливо, на рахунку не значаться лічильники — тоді надішліть через бот Водоканалу.',
      'nometers' => $ru ? 'Счёт {a} и фамилия «{f}» верные — сайт Водоканала пускает, но пишет, что на счёте не числятся счётчики, поэтому показаний не примет. Если счётчики в квартире есть — попросите Водоканал (бот или телефон) взять их на учёт по этому счёту.' : 'Рахунок {a} і прізвище «{f}» правильні — сайт Водоканалу впускає, але пише, що на рахунку не значаться лічильники, тож показань не прийме. Якщо лічильники у квартирі є — попросіть Водоканал (бот чи телефон) узяти їх на облік за цим рахунком.',
      'ukr' => $ru ? 'В фамилии есть русские буквы (ы, э, ъ, ё) — впишите её по-украински, как в квитанции.' : 'У прізвищі є російські літери (ы, э, ъ, ё) — впишіть його українською, як у квитанції.',
      'changed' => $ru ? 'Сайт Водоканала показал страницу, которую мы не узнали (возможно, он изменился). Отправьте через бот Водоканала — мы уже видим проблему.' : 'Сайт Водоканалу показав сторінку, яку ми не впізнали (можливо, він змінився). Надішліть через бот Водоканалу — ми вже бачимо проблему.',
      'items' => $ru ? 'Нечего отправлять: нет показаний для счётчиков Водоканала.' : 'Нічого надсилати: немає показань для лічильників Водоканалу.',
      'mismatch' => $ru ? 'Не поняли, какой счётчик на сайте Водоканала какой. Выберите для каждого водомера — и отправьте ещё раз.' : 'Не зрозуміли, який лічильник на сайті Водоканалу який. Виберіть для кожного водоміра — і надішліть ще раз.',
      'busy' => $ru ? 'Слишком много попыток. Подождите немного и попробуйте снова.' : 'Забагато спроб. Зачекайте трохи й спробуйте знову.',
      'less' => $ru ? 'Показание «{n}» меньше, чем Водоканал уже знает ({p}) — не отправили. Проверьте цифры.' : 'Показання «{n}» менше, ніж Водоканал уже знає ({p}) — не надіслали. Перевірте цифри.',
      'done' => $ru ? 'За этот период на сайте Водоканала показания уже переданы: {l}. Повторно сайт не принимает до следующего периода. Если цифры не ваши — обратитесь в Водоканал.' : 'За цей період на сайті Водоканалу показання вже передані: {l}. Повторно сайт не приймає до наступного періоду. Якщо цифри не ваші — зверніться до Водоканалу.',
      'accepted' => $ru ? 'Показания счётчиков за текущий период приняты (сайт Водоканала).' : 'Показання лічильників за поточний період прийняті (сайт Водоканалу).',
      'hot' => $ru ? 'горячая' : 'гаряча', 'cold' => $ru ? 'холодная' : 'холодна',
      'which' => $ru ? 'Не поняли, какой счётчик на сайте Водоканала какой. Выберите для каждого водомера — и отправьте ещё раз.' : 'Не зрозуміли, який лічильник на сайті Водоканалу який. Виберіть для кожного водоміра — і надішліть ще раз.',
      // 181-я: по кожному лічильнику після надсилання
      'less_site' => $ru ? 'меньше, чем последние на сайте ({p})' : 'менше, ніж останні на сайті ({p})',
      'not_taken' => $ru ? 'сайт не принял, причину не показал — позвоните в Водоканал или передайте ботом' : 'сайт не прийняв, причини не показав — подзвоніть у Водоканал або передайте ботом',
      'part_ok' => $ru ? 'Принято: {l}.' : 'Прийнято: {l}.', 'part_no' => $ru ? 'Не принято: {l}.' : 'Не прийнято: {l}.',
      'part_head' => $ru ? '⚠️ Водоканал принял не всё (счёт {a}):' : '⚠️ Водоканал прийняв не все (рахунок {a}):',
      'earlier' => $ru ? '(принято сайтом раньше)' : '(сайт прийняв раніше)',
    ][$k];
    foreach ($p as $a => $b) $m = str_replace('{' . $a . '}', (string)$b, $m);
    return $m;
  }

  // ---------- HTTP: свой cookie-jar, редиректы только внутри сайта Водоканала ----------
  private static array $jar = []; private static array $steps = []; private static float $t0 = 0;
  /** 200-я (01.12.2026: перше число — сайт відповідав 16–24 с, потім 502 і в браузері власника): у фоні (cron, CLI без ліміту 30 с) чекаємо довше.
   *  [на запит, на весь вхід] у секундах; кнопка людини — 10 / 28 (запит до нашого сервера живе 30 с). */
  private static array $budget = [10, 28];
  public static function slow(bool $on): void { self::$budget = $on ? [30, 120] : [10, 28]; }
  public static function abs(string $u, string $from): string {
    if (preg_match('~^https?://~i', $u)) return $u;
    $p = parse_url($from); $root = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($u, '//')) return ($p['scheme'] ?? 'https') . ':' . $u;
    if (str_starts_with($u, '/')) return $root . $u;
    $dir = preg_replace('~/[^/]*$~', '/', (string)($p['path'] ?? '/')); return $root . $dir . $u;
  }
  private static function sameSite(string $url): bool {
    $a = parse_url(self::base()); $b = parse_url($url);
    return strcasecmp((string)($a['host'] ?? ''), (string)($b['host'] ?? '')) === 0 && (int)($a['port'] ?? 0) === (int)($b['port'] ?? 0);
  }
  private static function once(string $method, string $url, ?string $body): array {
    $cookie = implode('; ', array_map(fn($k, $v) => $k . '=' . $v, array_keys(self::$jar), self::$jar));
    if (self::$http) $r = (self::$http)($method, $url, $body, $cookie) + ['cookies' => [], 'location' => null, 'err' => null];
    else {
      $left = self::$budget[1] - (microtime(true) - self::$t0); if ($left < 3) return ['code' => 0, 'body' => '', 'cookies' => [], 'location' => null, 'err' => 'time budget'];
      $hdr = ['cookies' => [], 'location' => null];
      $ch = curl_init($url);
      $ua = 'Mozilla/5.0 (compatible; Lichylnyky/1.0; +' . Cfg::appUrl() . ')';   // честно: кто мы
      $h = ['Accept: text/html,application/xhtml+xml', 'Accept-Language: uk-UA,uk;q=0.9'];
      if ($cookie !== '') $h[] = 'Cookie: ' . $cookie;
      if ($body !== null) $h[] = 'Content-Type: application/x-www-form-urlencoded';
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => (int)min(self::$budget[0], $left - 1), CURLOPT_CONNECTTIMEOUT => self::$budget[0] > 10 ? 10 : 5,
        CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => $h, CURLOPT_ENCODING => '', CURLOPT_MAXFILESIZE => 3 * 1024 * 1024,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$hdr) {
          if (preg_match('/^set-cookie:\s*(.+)$/i', trim($line), $m)) $hdr['cookies'][] = $m[1];
          if (preg_match('/^location:\s*(.+)$/i', trim($line), $m)) $hdr['location'] = $m[1];
          return strlen($line);
        }]);
      if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$body); }
      $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); $err = $b === false ? curl_error($ch) : null; curl_close($ch);
      $r = ['code' => $code, 'body' => is_string($b) ? $b : '', 'err' => $err, 'ctype' => $ct] + $hdr;
    }
    foreach ((array)$r['cookies'] as $sc) {
      if (!preg_match('/^\s*([^=;\s]+)=([^;]*)(.*)$/', (string)$sc, $m)) continue;
      $gone = $m[2] === '' || $m[2] === 'deleted' || (preg_match('/expires=([^;]+)/i', $m[3], $e) && ($ts = strtotime($e[1])) && $ts < time()) || preg_match('/max-age=0\b/i', $m[3]);
      if ($gone) unset(self::$jar[$m[1]]); else self::$jar[$m[1]] = $m[2];
    }
    return $r;
  }
  private static function req(string $method, string $url, ?string $body = null): array {
    for ($i = 0; $i < 5; $i++) {
      if (!self::sameSite($url)) throw new HttpError(424, 'cab_changed', ['human' => self::h('changed')]);
      $r = self::once($method, $url, $body);
      self::$steps[] = [$method, (string)(parse_url($url, PHP_URL_PATH) ?: '/'), (int)$r['code']];
      if ((int)$r['code'] === 0 || (int)$r['code'] >= 500) { self::diag(['result' => 'down', 'err' => $r['err'] ? mb_substr((string)$r['err'], 0, 100) : null]); throw new HttpError(424, 'cab_down', ['human' => self::h('down')]); }
      if (in_array((int)$r['code'], [301, 302, 303, 307, 308], true) && !empty($r['location'])) {
        $url = self::abs(trim((string)$r['location']), $url);
        if (!in_array((int)$r['code'], [307, 308], true)) { $method = 'GET'; $body = null; }
        continue;
      }
      if ((int)$r['code'] === 200 && !self::$http && class_exists('VkStatus')) { try { VkStatus::alive(); } catch (Throwable $e) {} }   // 202-а: сайт відповів роботу — він працює
      return $r + ['url' => $url];
    }
    throw new HttpError(424, 'cab_changed', ['human' => self::h('changed')]);
  }
  private static function encode(array $pairs): string { return implode('&', array_map(fn($p) => urlencode((string)$p[0]) . '=' . urlencode((string)$p[1]), $pairs)); }

  // ---------- разбор HTML ----------
  private static function dom(string $html): DOMXPath {
    $d = new DOMDocument(); $prev = libxml_use_internal_errors(true);
    $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    return new DOMXPath($d);
  }
  private static function cls(string $c): string { return "contains(concat(' ', normalize-space(@class), ' '), ' $c ')"; }
  public static function sp(string $s): string { return trim(preg_replace('/\s+/u', ' ', $s)); }
  /** Текст узла без выпадающих списков, скриптов и подсказок полей. */
  private static function text(DOMNode $n): string {
    if ($n instanceof DOMText) return $n->nodeValue;
    if ($n instanceof DOMElement && in_array(strtolower($n->nodeName), ['select', 'option', 'script', 'style', 'button', 'noscript'], true)) return ' ';
    $s = ''; foreach ($n->childNodes as $c) $s .= self::text($c) . (in_array(strtolower($c->nodeName), ['td', 'th', 'div', 'p', 'li', 'br', 'label', 'span'], true) ? ' ' : '');
    return $s;
  }
  public static function mask(string $s): string { return mb_substr(preg_replace('/\d/', '#', self::sp($s)), 0, 260); }
  /** Сообщения сайта: ошибки полей (help-block у has-error), алерты, сводка ошибок. */
  private static function messages(DOMXPath $x): array {
    $out = ['err' => [], 'ok' => [], 'info' => []];
    foreach ($x->query('//*[' . self::cls('help-block') . ' or ' . self::cls('invalid-feedback') . ' or ' . self::cls('error-summary') . ' or ' . self::cls('alert-danger') . ' or ' . self::cls('alert-error') . ' or ' . self::cls('has-error') . ' or ' . self::cls('flash-error') . ']') as $e) {
      if ($e instanceof DOMElement && preg_match('/\bhas-error\b/', $e->getAttribute('class'))) { foreach ($x->query('.//*[' . self::cls('help-block') . ']', $e) as $hb) { $t = self::sp($hb->textContent); if ($t !== '') $out['err'][] = $t; } continue; }
      $t = self::sp(self::text($e)); if ($t !== '') $out['err'][] = $t;
    }
    foreach ($x->query('//*[' . self::cls('alert-success') . ' or ' . self::cls('flash-success') . ' or ' . self::cls('alert-info') . ' or ' . self::cls('alert-warning') . ' or ' . self::cls('alert') . ']') as $e) {
      $t = self::sp(self::text($e)); if ($t === '') continue;
      $c = $e instanceof DOMElement ? $e->getAttribute('class') : '';
      if (preg_match('/alert-success|flash-success/', $c)) $out['ok'][] = $t; elseif (!preg_match('/alert-danger|alert-error/', $c)) $out['info'][] = $t;
    }
    // 181-я: загальні банери сайту — не відповідь на наші показання («Показання чотирьохтарифного лічильника можна передати в кабінеті теплових мереж» — alert-success на кожній сторінці)
    // 200-я (живий 01.12): блок лічильника («Гаряча вода (№ …) · дата наступної повірки · 1.234 Передані показання за грудень … ПРИЙНЯТІ») у червоній
    // рамці (повірка цього місяця) — не помилка й не відповідь: прийнято чи ні — рахуємо по кожному лічильнику (done/meters), не за кольором рамки
    foreach ($out as &$l) $l = array_values(array_unique(array_filter(array_map(fn($t) => mb_substr($t, 0, 300), $l), fn($t) => !preg_match(self::NOISE_RE, $t) && !self::isBlock($t))));
    return $out;
  }
  const NOISE_RE = '/чотирьохтариф|четырехтариф|четырёхтариф|кабінет\S*\s+теплов|кабинет\S*\s+теплов/iu';
  /** Текст — блок лічильника (назва з номером, повірка, передані показання), а не повідомлення сайту. */
  public static function isBlock(string $t): bool { return (bool)preg_match(self::TITLE_RE, $t) && (bool)preg_match('/Передан\p{L}*\s+показ|повір\p{L}*|Вкажіть\s+нов/iu', $t); }
  /** Поля формы так, как их отправил бы браузер: [[name, value], …] + сами элементы для подмены. */
  private static function fields(DOMXPath $x, DOMElement $form): array {
    $out = []; $els = iterator_to_array($x->query('.//input|.//select|.//textarea', $form)); $fid = $form->getAttribute('id');
    if ($fid !== '') foreach ($x->query('//input[@form]|//select[@form]|//textarea[@form]') as $e) if ($e instanceof DOMElement && $e->getAttribute('form') === $fid && !in_array($e, $els, true)) $els[] = $e;
    foreach ($els as $e) {
      /** @var DOMElement $e */
      $name = $e->getAttribute('name'); if ($name === '' || $e->hasAttribute('disabled')) continue;
      $tag = strtolower($e->nodeName); $type = strtolower($e->getAttribute('type') ?: 'text');
      if ($tag === 'input' && in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)) continue;
      if ($tag === 'input' && in_array($type, ['checkbox', 'radio'], true) && !$e->hasAttribute('checked')) continue;
      if ($tag === 'select') {
        $opts = iterator_to_array($x->query('.//option', $e)); if (!$opts) continue;
        $sel = null; foreach ($opts as $o) if ($o->hasAttribute('selected')) $sel = $o; $sel = $sel ?? $opts[0];
        $val = $sel->hasAttribute('value') ? $sel->getAttribute('value') : self::sp($sel->textContent);
        $out[] = ['name' => $name, 'value' => $val, 'type' => 'select', 'el' => $e, 'opts' => array_map(fn($o) => ['v' => $o->hasAttribute('value') ? $o->getAttribute('value') : self::sp($o->textContent), 't' => self::sp($o->textContent)], $opts)];
      } else $out[] = ['name' => $name, 'value' => $tag === 'textarea' ? $e->textContent : $e->getAttribute('value'), 'type' => $tag === 'textarea' ? 'textarea' : $type, 'el' => $e];
    }
    return $out;
  }
  private static function isInd(string $name): bool { return (bool)preg_match('/newindication/i', $name); }
  private static function isDate(string $name): bool { return (bool)preg_match('/dataindication|dateindication|date_?ind/i', $name); }
  /** Кімната водоміра: на сайті — у номері («№ Хкух 847046», «№ Гс/у 79109406»), у застосунку — назва («Кухня», «Ванна», «Санвузол», «Туалет»).
   *  → kitchen | bath | wc | null. Той самий розбір — vkcRoom у app.js. */
  public static function room(string $s): ?string {
    $s = mb_strtolower($s);
    if (preg_match('/№\s*([^\d)]{1,12})\d/u', $s, $m)) { $r = self::room1($m[1]); if ($r) return $r; }   // спершу — позначка в номері сайту
    return self::room1($s);
  }
  private static function room1(string $s): ?string {
    if (preg_match('/кух/u', $s)) return 'kitchen';
    if (preg_match('/туал|убор|\bwc\b|т\/у/u', $s)) return 'wc';
    if (preg_match('/с\/у|с\.у\.|санв|сануз|ванн|душ|bath/u', $s)) return 'bath';
    return null;
  }
  /** Кімнати сумісні: невідома з будь-якою; санвузол і туалет — майже те саме (на сайті «с/у»). 2 — та сама, 1 — сумісна, 0 — ні. */
  private static function roomFit(?string $a, ?string $b): int { if ($a === null || $b === null) return 1; if ($a === $b) return 2; return in_array($a, ['bath', 'wc'], true) && in_array($b, ['bath', 'wc'], true) ? 1 : 0; }
  /** Хто з наших водомірів який на сайті (strict, 181-я): ще не зіставлені items (i => item з ключем room, value, kind) ↔ вільні лічильники сайту.
   *  1) та сама кімната й вид, по одному з обох боків; 2) сумісні (невідома кімната) — по одному з обох боків; 3) вид — за останніми показаннями сайту
   *  (до 3 водомірів: перестановка, де всі наші ≥ останніх на сайті й сума різниць найменша, і друга за нею помітно гірша). → [i => key] */
  public static function pick(array $items, array $meters, array $used = []): array {
    $map = []; $free = fn() => array_values(array_filter($meters, fn($c) => !isset($used[$c['key']])));
    $kOk = fn($it, $c) => !$c['kind'] || !$it['kind'] || $c['kind'] === $it['kind'];
    foreach ([2, 1] as $need) for ($ch = true; $ch;) {
      $ch = false;
      foreach ($items as $i => $it) {
        if (isset($map[$i])) continue;
        $cand = array_values(array_filter($free(), fn($c) => $kOk($it, $c) && self::roomFit($it['room'], $c['room'] ?? null) >= $need && ($need === 1 || $it['room'] !== null)));
        if (count($cand) !== 1) continue;
        $c = $cand[0];
        $rivals = array_filter($items, fn($y, $j) => !isset($map[$j]) && $kOk($y, $c) && self::roomFit($y['room'], $c['room'] ?? null) >= $need && ($need === 1 || $y['room'] !== null), ARRAY_FILTER_USE_BOTH);
        if (count($rivals) !== 1) continue;
        $map[$i] = $c['key']; $used[$c['key']] = 1; $ch = true;
      }
    }
    foreach (['cold', 'hot'] as $k) {
      $mine = array_keys(array_filter($items, fn($y, $j) => !isset($map[$j]) && $y['kind'] === $k && is_numeric($y['value']), ARRAY_FILTER_USE_BOTH));
      $th = array_values(array_filter($free(), fn($c) => $c['kind'] === $k && $c['prev'] !== null));
      if (!$mine || count($mine) !== count($th) || count($mine) > 3) continue;
      $best = null; $second = INF;
      foreach (self::perms(range(0, count($th) - 1)) as $p) {
        $cost = 0.0;
        foreach ($mine as $n => $i) { $d = (float)$items[$i]['value'] - floor((float)$th[$p[$n]]['prev']); if ($d < 0 || !self::roomFit($items[$i]['room'], $th[$p[$n]]['room'] ?? null)) { $cost = INF; break; } $cost += $d; }
        if ($best === null || $cost < $best[0]) { if ($best !== null) $second = min($second, $best[0]); $best = [$cost, $p]; } else $second = min($second, $cost);
      }
      if ($best === null || !is_finite($best[0]) || $second - $best[0] < 5) continue;
      foreach ($mine as $n => $i) { $map[$i] = $th[$best[1][$n]]['key']; $used[$th[$best[1][$n]]['key']] = 1; }
    }
    return $map;
  }
  private static function perms(array $a): array { if (count($a) <= 1) return [$a]; $out = []; foreach ($a as $i => $x) { $r = $a; unset($r[$i]); foreach (self::perms(array_values($r)) as $p) $out[] = array_merge([$x], $p); } return $out; }
  /** Лічильники формы: у каждого поля newIndication — строка (tr или блок) с номером, видом, прошлыми показаниями. */
  private static function meters(DOMXPath $x, array $fields): array {
    $out = [];
    foreach ($fields as $f) {
      if (!self::isInd($f['name']) || $f['type'] === 'select' || $f['type'] === 'hidden') continue;
      $row = $x->query('ancestor::tr[1]', $f['el'])->item(0); $heads = []; $cells = [];
      if ($row) {
        foreach ($x->query('./td|./th', $row) as $td) $cells[] = self::sp(self::text($td));
        $tbl = $x->query('ancestor::table[1]', $row)->item(0);
        if ($tbl) { $ths = $x->query('.//thead//th', $tbl); if (!$ths->length) $ths = $x->query('(.//tr[th])[1]/th', $tbl); foreach ($ths as $th) $heads[] = self::sp($th->textContent); }
      } else {
        $row = $f['el']; for ($i = 0; $i < 4 && $row->parentNode instanceof DOMElement; $i++) { $row = $row->parentNode; if (preg_match('/row|counter|meter|lich|panel|item|card/i', $row->getAttribute('class'))) break; }
        $cells = array_values(array_filter(array_map(fn($n) => self::sp(self::text($n)), iterator_to_array($x->query('./*', $row))), fn($t) => $t !== ''));
      }
      $all = self::sp(implode(' · ', array_filter($cells, fn($t) => $t !== '')));
      $kind = preg_match('/гаряч|горяч|гвп|\bгв\b/iu', $all) ? 'hot' : (preg_match('/холодн|хвп|\bхв\b/iu', $all) ? 'cold' : null);
      // номер лічильника: колонка «№ / номер / заводський», иначе — самое длинное «слово» из цифр (≥ 5) в строке
      $serial = null; $prev = null; $prevDate = null;
      foreach ($heads as $i => $hd) {
        $c = $cells[$i] ?? '';
        if ($serial === null && preg_match('/№|номер|завод|лічильн|счетчик|счётчик/iu', $hd) && preg_match('/[\w\-\/]*\d[\w\-\/]*/u', $c, $m)) $serial = $m[0];
        if ($prev === null && preg_match('/попер|останн|предыд|последн|поточн|текущ/iu', $hd) && !preg_match('/дат/iu', $hd) && preg_match('/\d+(?:[.,]\d+)?/', $c, $m)) $prev = (float)str_replace(',', '.', $m[0]);
        if ($prevDate === null && preg_match('/дат/iu', $hd) && preg_match('/\d{1,2}\.\d{1,2}\.\d{2,4}/', $c, $m)) $prevDate = $m[0];
      }
      if ($serial === null && preg_match_all('/\b[\w\-\/]*\d{5,}[\w\-\/]*\b/u', $all, $mm)) { usort($mm[0], fn($a, $b) => strlen($b) - strlen($a)); $serial = $mm[0][0]; }
      // 181-я, живий сайт 23.11 (рахунок спільної квартири власника): таблиці немає — блок «Холодна вода (№ Хкух 847046) · дата наступної повірки … р. · 459.123 ·
      // Передані показання за жовтень 2026, м³: · Вкажіть нові показання…» — останні передані стоять ПЕРЕД підписом (або після двокрапки), кімната — в номері: Хкух, Гс/у
      if ($prev === null && (preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(?:·\s*)?Передан\p{L}*\s+показ/iu', $all, $m) || preg_match('/Передан\p{L}*\s+показ\p{L}*[^:]{0,60}:\s*(?:·\s*)?(\d+(?:[.,]\d+)?)(?![\d.,])/iu', $all, $m))) $prev = (float)str_replace(',', '.', $m[1]);
      $out[] = ['key' => $f['name'], 'label' => mb_substr($all, 0, 200), 'cells' => array_slice($cells, 0, 8), 'heads' => array_slice($heads, 0, 8), 'kind' => $kind, 'serial' => $serial, 'room' => self::room($all), 'prev' => $prev, 'prevDate' => $prevDate, 'verify' => self::verify($all), 'el' => $f['el'], 'row' => $row];
    }
    return $out;
  }
  private static function addr(DOMXPath $x): ?string {
    foreach ($x->query('//body//text()') as $t) { $s = self::sp($t->nodeValue); if (preg_match('/^(?:адреса?:?\s*)?(?:м\.\s*\S+,?\s*)?(?:вул|вулиця|ул|улица|просп|проспект|пр|пров|провулок|пер|переулок|пл|площа|бульв|бульвар|шосе|узвіз|майдан|набережна)\.?\s+\S/iu', $s)) return mb_substr($s, 0, 120); }
    return null;
  }

  /** Показания этого периода уже на сайте (живой сайт 07.11.2026, рахунок владельца): полей ввода нет, у каждого лічильника — блок
   *  «Гаряча вода (№ 8221019)» · «дата наступної повірки - 7 лютого 2026 р.» · «Передані показання за листопад 2026, м³: [132.000]» ·
   *  «ПОКАЗАННЯ ЛІЧИЛЬНИКІВ ЗА ПОТОЧНИЙ ПЕРІОД ПРИЙНЯТІ» · «НЕ ПОТРЕБУЮТЬ ДОДАТКОВОЇ ПЕРЕДАЧІ ІНШИМИ СПОСОБАМИ».
   *  → [{kind, serial, value, period (YYYY-MM), accepted, verify (YYYY-MM-DD)}] — по тексту, не по классам (вёрстку мы видели только скрином). */
  // 181-я: на живому номер буває з кімнатою — «(№ Хкух 847046)», «(№ Гс/у 79109406)»: без цього блок прийнятого лічильника «ріс» до всієї форми
  // (інші заголовки не впізнавались) і брав чуже значення й місяць
  const TITLE_RE = '/(гаряч\p{L}*|горяч\p{L}*|холодн\p{L}*)\s+вод\p{L}*\s*\(\s*№\s*(?:[^\d\s()]{1,10}\s+)?([^\s()]+)\s*\)/iu';
  public static function done(DOMXPath $x): array {
    $out = []; $seen = []; $all = self::sp((string)($x->query('//body')->item(0)?->textContent ?? ''));
    foreach ($x->query("//body//*[contains(., '№')][not(*[contains(., '№')])]") as $e) {
      $t = $e; for ($i = 0; $i < 4 && $t instanceof DOMElement; $i++) { $tx = self::sp($t->textContent); if (mb_strlen($tx) <= 100 && preg_match(self::TITLE_RE, $tx, $m)) break; $t = $t->parentNode; $m = null; }
      if (empty($m) || !$t instanceof DOMElement || isset($seen[$m[2]])) continue;
      $seen[$m[2]] = 1;
      $blk = null; $cur = $t;
      for ($i = 0; $i < 8 && $cur->parentNode instanceof DOMElement; $i++) { $cur = $cur->parentNode; if (preg_match_all(self::TITLE_RE, self::sp($cur->textContent)) === 1) $blk = $cur; else break; }
      $bt = self::sp(self::text($blk ?? $t));   // 200-я: з пробілами між елементами («р.</span><b>1.234</b><label>Передані» — інакше «р.1.234Передані»)
      $val = null;
      foreach ($x->query(".//input[not(@type='hidden')]", $blk ?? $t) as $in) { $v = str_replace(',', '.', trim($in->getAttribute('value'))); if (preg_match('/^\d+(?:\.\d+)?$/', $v)) { $val = $v; break; } }
      if ($val === null && preg_match('/(?:передан|показан)\p{L}*[^:]{0,60}:\s*(\d+(?:[.,]\d+)?)/iu', $bt, $mv)) $val = str_replace(',', '.', $mv[1]);
      // 200-я (живий 01.12, після надсилання): «… р. 1.234 Передані показання за грудень 2026 , м³: ПОКАЗАННЯ … ПРИЙНЯТІ» — число ПЕРЕД підписом
      if ($val === null && preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(?:·\s*)?Передан\p{L}*\s+показ/iu', $bt, $mv)) $val = str_replace(',', '.', $mv[1]);
      $period = preg_match('/за\s+(\p{L}+)\s+(\d{4})/iu', $bt, $mp) ? self::month($mp[1], $mp[2]) : null;
      $verify = null;
      if (preg_match('/повір\p{L}*\s*[-–—:]?\s*(\d{1,2})\s+(\p{L}+)\s+(\d{4})/iu', $bt, $mvr)) { $mm = self::month($mvr[2], $mvr[3]); $verify = $mm ? $mm . '-' . str_pad($mvr[1], 2, '0', STR_PAD_LEFT) : null; }
      elseif (preg_match('/повір\p{L}*\D{0,10}(\d{1,2})\.(\d{1,2})\.(\d{4})/iu', $bt, $mvr)) $verify = sprintf('%04d-%02d-%02d', $mvr[3], $mvr[2], $mvr[1]);
      $out[] = ['kind' => preg_match('/^(гаряч|горяч)/iu', $m[1]) ? 'hot' : 'cold', 'serial' => mb_substr($m[2], 0, 30), 'value' => $val !== null ? (float)$val : null, 'period' => $period,
        'accepted' => (bool)preg_match('/прийнят|принят/iu', $blk ? $bt : $all), 'verify' => $verify];
    }
    return array_slice($out, 0, 6);
  }
  /** «дата наступної повірки - 3 жовтня 2026 р.» / «… 03.10.2026» → '2026-10-03' або null. */
  public static function verify(string $t): ?string {
    if (preg_match('/повір\p{L}*\s*[-–—:]?\s*(\d{1,2})\s+(\p{L}+)\s+(\d{4})/iu', $t, $m)) { $mm = self::month($m[2], $m[3]); return $mm ? $mm . '-' . str_pad($m[1], 2, '0', STR_PAD_LEFT) : null; }
    if (preg_match('/повір\p{L}*\D{0,10}(\d{1,2})\.(\d{1,2})\.(\d{4})/iu', $t, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    return null;
  }
  /** «листопад 2026», «листопада», «ноябрь», «ноября» → '2026-11'. */
  public static function month(string $w, string $y): ?string {
    $w = mb_strtolower($w);
    $st = ['січ' => 1, 'лют' => 2, 'берез' => 3, 'квіт' => 4, 'трав' => 5, 'черв' => 6, 'лип' => 7, 'серп' => 8, 'верес' => 9, 'жовт' => 10, 'листоп' => 11, 'груд' => 12,
      'янв' => 1, 'фев' => 2, 'март' => 3, 'апр' => 4, 'мая' => 5, 'май' => 5, 'июн' => 6, 'июл' => 7, 'авг' => 8, 'сент' => 9, 'окт' => 10, 'нояб' => 11, 'дек' => 12];
    foreach ($st as $k => $n) if (str_starts_with($w, $k)) return sprintf('%04d-%02d', (int)$y, $n);
    return null;
  }

  // ---------- шаги ----------
  /** Открыть «Вхід без реєстрації» и войти по рахунку и прізвищу. → [xpath, form, fields, meters, page] */
  private static function open(string $acc, string $fam, string $op): array {
    if (!self::ready()) throw new HttpError(503, 'cab_off', ['human' => self::h('nodom')]);
    self::$jar = []; self::$steps = []; self::$t0 = microtime(true); self::$cur = ['op' => $op];
    $login = self::req('GET', self::base() . '/login');
    $x = self::dom((string)$login['body']);
    $f = $x->query("//form[@id='no-login-form']")->item(0) ?? $x->query("//form[.//input[contains(@name,'NoLoginForm')]]")->item(0);
    if (!$f) { self::diag(['result' => 'changed', 'where' => 'login', 'forms' => self::formsInfo($x), 'page' => self::pageInfo($x, $login, $fam, $acc)]); throw new HttpError(424, 'cab_changed', ['human' => self::h('changed')]); }
    $pairs = [];
    foreach (self::fields($x, $f) as $fl) {
      $v = $fl['value'];
      if (preg_match('/NoLoginForm\[acc\]/i', $fl['name'])) $v = $acc; elseif (preg_match('/NoLoginForm\[fam\]/i', $fl['name'])) $v = $fam;
      $pairs[] = [$fl['name'], $v];
    }
    if (!array_filter($pairs, fn($p) => preg_match('/NoLoginForm\[acc\]/i', $p[0]))) $pairs[] = ['NoLoginForm[acc]', $acc];
    if (!array_filter($pairs, fn($p) => preg_match('/NoLoginForm\[fam\]/i', $p[0]))) $pairs[] = ['NoLoginForm[fam]', $fam];
    $btn = $x->query(".//button[@name][not(@type) or @type='submit']|.//input[@type='submit'][@name]", $f)->item(0);
    if ($btn instanceof DOMElement) $pairs[] = [$btn->getAttribute('name'), $btn->getAttribute('value')];
    $action = self::abs($f->getAttribute('action') ?: '/get-form-send-indications', (string)$login['url']);
    $page = self::req('POST', $action, self::encode($pairs));
    $x2 = self::dom((string)$page['body']);
    $form = $x2->query("//form[@id='send-counters-form']")->item(0) ?? $x2->query("//form[.//*[contains(@name,'newIndication')]]")->item(0);
    // квитанция: поля показаний не нужны — на живом сайте в открытый период их строит скрипт (страница «форма без полей», 07.11.2026),
    // а iframe с квитанцией есть и там; важно только, что вошли (не «не знайдено»)
    $billOp = $op === 'bill' || $op === 'autobill';
    if (!$form || $billOp) {
      $lf = $x2->query("//form[@id='no-login-form']")->item(0) !== null;
      if ($billOp && !$lf) {
        $msgs = self::messages($x2);
        // 208-а: «не значаться лічильники» — впустив, квитанція на сторінці є
        if (!($msgs['err'] && preg_match(self::NF_RE, implode(' ', $msgs['err']))) || self::noMeters($msgs, false)) return ['x' => $x2, 'form' => $form, 'fields' => [], 'meters' => [], 'done' => [], 'page' => $page];
      }
      $msgs = self::messages($x2);
      if (self::noMeters($msgs, $lf)) self::nmFail($x2, $msgs, $acc, $fam);
      // живой сайт (проба 04.11.2026): чужой рахунок → 200, страница без форм, «Не коректні дані: особовий рахунок або Прізвище абонента, або на
      // особовому рахунку не значаться лічильники. Можливо необхідно вказати прізвище українською мовою». Старый вариант — снова форма входа.
      $still = $x2->query("//form[@id='no-login-form']")->item(0) !== null || ($msgs['err'] && preg_match(self::NF_RE, implode(' ', $msgs['err'])));
      self::diag(['result' => $still ? 'notfound' : 'changed', 'where' => 'check', 'msgs' => self::maskMsgs($msgs), 'forms' => self::formsInfo($x2)] + ($still ? [] : ['page' => self::pageInfo($x2, $page, $fam, $acc)]));
      if ($still) throw new HttpError(422, 'cab_not_found', ['human' => self::h('notfound', ['a' => $acc, 'f' => $fam]) . (preg_match('/[ыэъёЫЭЪЁ]/u', $fam) ? ' ' . self::h('ukr') : ''), 'site' => array_slice($msgs['err'], 0, 3)]);
      throw new HttpError(424, 'cab_changed', ['human' => self::h('changed'), 'site' => array_slice(array_merge($msgs['err'], $msgs['info']), 0, 3)]);
    }
    $fields = self::fields($x2, $form); $ms = self::meters($x2, $fields);
    if (!$ms && ($dn = self::done($x2))) return ['x' => $x2, 'form' => $form, 'fields' => $fields, 'meters' => [], 'done' => $dn, 'page' => $page];
    if (!$ms && self::noMeters($m2 = self::messages($x2), false)) self::nmFail($x2, $m2, $acc, $fam);
    if (!$ms) { self::diag(['result' => 'changed', 'where' => 'form', 'forms' => self::formsInfo($x2), 'page' => self::pageInfo($x2, $page, $fam, $acc)]); throw new HttpError(424, 'cab_changed', ['human' => self::h('changed')]); }
    return ['x' => $x2, 'form' => $form, 'fields' => $fields, 'meters' => $ms, 'done' => self::done($x2), 'page' => $page];
  }
  /** 208-а: впустив, лічильників на рахунку немає → 422 cab_no_meters (не «не впускає»): наше пояснення, слова сайту, адреса з картки рахунку. */
  private static function nmFail(DOMXPath $x, array $msgs, string $acc, string $fam): never {
    self::diag(['result' => 'nometers', 'where' => 'check', 'msgs' => self::maskMsgs($msgs), 'forms' => self::formsInfo($x)]);
    throw new HttpError(422, 'cab_no_meters', ['human' => self::h('nometers', ['a' => $acc, 'f' => $fam]), 'site' => array_slice(array_values(array_filter(array_merge($msgs['err'], $msgs['info']), fn($t) => (bool)preg_match(self::NM_RE, $t))), 0, 2), 'addr' => self::addr($x)]);
  }
  private static function pubMeters(array $ms): array { return array_map(fn($m) => array_intersect_key($m, array_flip(['key', 'label', 'kind', 'serial', 'room', 'prev', 'prevDate'])), $ms); }
  private static function dates(array $fields): array {
    foreach ($fields as $f) if ($f['type'] === 'select' && self::isDate($f['name'])) return array_map(fn($o) => ['v' => $o['v'], 't' => $o['t'], 'sel' => $o['v'] === $f['value']], array_slice($f['opts'], 0, 12));
    return [];
  }

  /** POST /api/vk/cab/check {acc, fam} — что видит сайт Водоканала: лічильники (номер, вид, прошлые показания) и даты. */
  /** POST /api/vk/bill {acc, fam, place} — квитанция с сайта Водоканала (на странице после входа — iframe …checkPDF.pdf), в фоне при заходе человека.
   *  Новая (другой отпечаток) → docs (kind bill, src vk, ym — месяц из текста страницы, иначе прошлый по Киеву); та же, что уже есть, — same. Ничего не вносим. */
  public static function bill(int $uid, array $in): array {
    self::$lang = ($in['lang'] ?? '') === 'ru' ? 'ru' : 'uk';
    [$acc, $fam] = self::input($in); self::limit($uid);
    return self::fetchBill($uid, $acc, $fam, (string)($in['place'] ?? 'main'), 'bill');
  }
  /** Квитанция с сайта: общая часть кнопки (op bill) и фона без человека (op autobill, VkBills::cron). → {doc, ym, guess} | {same, doc} | {none} */
  public static function fetchBill(int $uid, string $acc, string $fam, string $place, string $op, ?int $now = null): array {
    $c = self::open($acc, $fam, $op); $x = $c['x']; $from = (string)$c['page']['url']; $src = null;
    foreach ($x->query('//iframe[@src]|//embed[@src]|//object[@data]|//a[@href]') as $e) {
      $s = (string)($e->getAttribute('src') ?: $e->getAttribute('data') ?: $e->getAttribute('href'));
      if (preg_match('~checkPDF|\.pdf(?:[?#]|$)~i', $s)) { $src = $s; break; }
    }
    if ($src === null) { self::diag(['result' => 'nobill', 'where' => 'bill', 'user' => $uid]); return ['none' => true]; }
    $r = self::req('GET', self::abs($src, $from));
    if ((int)$r['code'] !== 200 || !str_starts_with((string)$r['body'], '%PDF-')) { self::diag(['result' => 'badbill', 'where' => 'bill', 'code' => (int)$r['code'], 'user' => $uid]); return ['none' => true]; }
    $sha = sha1((string)$r['body']);
    if ($d = Docs::bySha($uid, $sha)) return ['same' => true, 'doc' => $d];
    $txt = self::sp((string)($x->query('//body')->item(0)?->textContent ?? ''));
    $ym = preg_match('/(?:квитанц\w*|рахунок\s+за|сч[её]т\s+за)\D{0,40}?(січ\w*|лют\w*|берез\w*|квіт\w*|трав\w*|черв\w*|лип\w*|серп\w*|верес\w*|жовт\w*|листоп\w*|груд\w*)\s+(20\d\d)/iu', $txt, $m) ? self::month($m[1], $m[2]) : null;
    $guess = $ym === null;
    if ($guess) { $k = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Europe/Kyiv')); $ym = $k->modify('first day of last month')->format('Y-m'); }   // 200-я: час cron, не «зараз» (тести не від дати)
    $mn = ['січень', 'лютий', 'березень', 'квітень', 'травень', 'червень', 'липень', 'серпень', 'вересень', 'жовтень', 'листопад', 'грудень'][(int)substr($ym, 5, 2) - 1];
    $doc = Docs::put($uid, (string)$r['body'], 'application/pdf', 'pdf', $place, 'bill', 'Квитанція Водоканалу, ' . $mn . ' ' . substr($ym, 0, 4), ['src' => 'vk', 'ym' => $ym, 'sha' => $sha]);
    self::diag(['result' => 'bill', 'where' => 'bill', 'guess' => $guess, 'user' => $uid]);
    return ['doc' => $doc, 'ym' => $ym, 'guess' => $guess];
  }
  public static function check(int $uid, array $in): array {
    self::$lang = ($in['lang'] ?? '') === 'ru' ? 'ru' : 'uk';
    [$acc, $fam] = self::input($in); self::limit($uid);
    $c = self::open($acc, $fam, 'check');
    self::diag(['result' => $c['meters'] ? 'ok' : 'done', 'where' => 'check', 'form' => self::formInfo($c['x'], $c['form'], $c['fields'], $c['meters']), 'msgs' => self::maskMsgs(self::messages($c['x'])), 'done' => count($c['done']), 'user' => $uid]);
    return ['ok' => true, 'meters' => self::pubMeters($c['meters']), 'done' => $c['done'], 'dates' => self::dates($c['fields']), 'addr' => self::addr($c['x'])];
  }

  /** Показания из запроса → [{key|null, value, serial, name, kind}] (до 6). keyless — ключ поля сайта можно не знать (очередь: сервер найдёт сам). */
  public static function items(array $raw, bool $keyless = false): array {
    $out = [];
    foreach (array_slice($raw, 0, 6) as $it) {
      if (!is_array($it)) continue; $v = str_replace(',', '.', trim((string)($it['value'] ?? '')));
      $key = is_string($it['key'] ?? null) && self::isInd($it['key']) ? $it['key'] : null;
      if (!preg_match('/^\d{1,7}(?:\.\d{1,3})?$/', $v) || (!$keyless && $key === null)) continue;
      $out[] = ['key' => $key, 'value' => $v, 'serial' => isset($it['serial']) && $it['serial'] !== '' ? mb_substr((string)$it['serial'], 0, 30) : null, 'name' => mb_substr(trim((string)($it['name'] ?? '')), 0, 40),
        'kind' => in_array($it['kind'] ?? null, ['cold', 'hot'], true) ? $it['kind'] : null];
    }
    return $out;
  }

  /** POST /api/vk/cab/send {acc, fam, items: [{key, value, serial?, name?}], date?, lang?} — отправить показания. Только по нажатию человека. */
  public static function send(int $uid, array $in): array {
    self::$lang = ($in['lang'] ?? '') === 'ru' ? 'ru' : 'uk';
    [$acc, $fam] = self::input($in);
    $items = self::items((array)($in['items'] ?? []));
    if (!$items) throw new HttpError(422, 'cab_no_items', ['human' => self::h('items')]);
    self::limit($uid);
    $r = self::deliver($uid, $acc, $fam, $items, isset($in['date']) ? (string)$in['date'] : null, 'send', false);
    return ['ok' => $r['result'] === 'ok', 'result' => $r['result'], 'text' => $r['text'], 'at' => $r['at'], 'id' => 'cab-' . $r['at'], 'keys' => $r['keys']];
  }
  /** Войти по рахунку и прізвищу, разложить показания по лічильникам сайта, отправить форму. → ['result' => ok|err|unknown, 'text', 'at', 'keys' => [i => ключ поля]].
   *  strict (очередь, без человека): ключ можно не знать — сервер найдёт лічильник по номеру, виду или единственный; меньше того, что сайт уже знает, — не шлём.
   *  Не узнали страницу / не тот рахунок / не поняли, какой лічильник, — HttpError (ничего не отправлено). */
  public static function deliver(int $uid, string $acc, string $fam, array $items, ?string $date, string $op, bool $strict): array {
    $c = self::open($acc, $fam, $op);
    if (!$c['meters']) return self::already($uid, $acc, $items, $c['done'], $op);
    $byKey = []; foreach ($c['meters'] as $m) $byKey[$m['key']] = $m;
    $digits = fn($s) => preg_replace('/\D/', '', (string)$s); $used = []; $map = [];
    // 181-я (живий сайт 23.11): лічильник, чиї показання за період уже прийняті, поля не має — блок «Передані показання за листопад … ПРИЙНЯТІ»;
    // такий наш водомір не надсилаємо (і не «який який»): за номером, а без номера — якщо він один такого виду лишився без пари
    $inDig = array_map(fn($m) => $digits($m['serial']), $c['meters']);
    $acc0 = $strict ? array_values(array_filter($c['done'], fn($b) => $b['accepted'] && $digits($b['serial']) !== '' && !in_array($digits($b['serial']), $inDig, true))) : [];
    $skip = []; $accUsed = [];
    $miss = function () use ($c, &$acc0) { self::diag(['result' => 'mismatch', 'where' => 'send', 'form' => self::formInfo($c['x'], $c['form'], $c['fields'], $c['meters'])]); return new HttpError(409, 'cab_mismatch', ['human' => self::h('mismatch'), 'meters' => self::pubMeters($c['meters'])] + ($acc0 ? ['done' => $acc0] : [])); };
    foreach ($items as $i => $it) {
      $sd = ltrim($digits($it['serial']), '0');
      if ($strict && $sd !== '') foreach ($acc0 as $n => $b) if (!isset($accUsed[$n]) && ltrim($digits($b['serial']), '0') === $sd && (!$it['kind'] || $b['kind'] === $it['kind'])) { $skip[$i] = $b; $accUsed[$n] = 1; continue 2; }
      $m = $it['key'] !== null ? ($byKey[$it['key']] ?? null) : null;
      if ($strict && $m && isset($used[$m['key']])) $m = null;   // 180-я: два водоміри з тим самим збереженим ключем — шукаємо за номером і видом, а не «змінився список»
      $bad = $m && $sd !== '' && !str_contains($digits($m['label']), $sd);
      if (!$strict) { if (!$m || $bad) throw $miss(); }
      else {
        if ($bad) $m = null;
        // номер — лише того ж виду (власник 23.11: «Холодна · Кухня № 796991», а на сайті 796991 — «Гкух», гаряча): інший вид — не він, далі кімната й показання
        if (!$m && $sd !== '') foreach ($c['meters'] as $x) if (!isset($used[$x['key']]) && str_contains($digits($x['label']), $sd) && (!$x['kind'] || !$it['kind'] || $x['kind'] === $it['kind'])) { $m = $x; break; }
        if (!$m) continue;   // 181-я: решту — разом, за кімнатою й останніми показаннями (pick)
      }
      if (isset($used[$m['key']])) throw $miss();
      $used[$m['key']] = 1; $map[$i] = $m['key'];
    }
    if ($strict && count($map) + count($skip) < count($items)) {
      $rest = []; foreach ($items as $i => $it) if (!isset($map[$i]) && !isset($skip[$i])) $rest[$i] = $it + ['room' => self::room((string)($it['name'] ?? ''))];
      $map += self::pick($rest, $c['meters'], $used);
      if (count($map) + count($skip) < count($items) && count($c['meters']) === 1 && count($items) === 1) $map[array_key_first($items)] = $c['meters'][0]['key'];
      // без пари лишився один водомір виду, а на сайті один прийнятий цього виду — це він
      foreach (['cold', 'hot'] as $k) {
        $lone = array_keys(array_filter($items, fn($y, $j) => !isset($map[$j]) && !isset($skip[$j]) && $y['kind'] === $k, ARRAY_FILTER_USE_BOTH));
        $free = array_keys(array_filter($acc0, fn($b, $n) => !isset($accUsed[$n]) && $b['kind'] === $k, ARRAY_FILTER_USE_BOTH));
        if (count($lone) === 1 && count($free) === 1) { $skip[$lone[0]] = $acc0[$free[0]]; $accUsed[$free[0]] = 1; }
      }
      if (count($map) + count($skip) < count($items)) { self::diag(['result' => 'which', 'where' => 'send', 'form' => self::formInfo($c['x'], $c['form'], $c['fields'], $c['meters'])]); throw new HttpError(409, 'cab_which', ['human' => self::h('which'), 'meters' => self::pubMeters($c['meters'])] + ($acc0 ? ['done' => $acc0] : [])); }
      ksort($map);
    }
    $already = []; foreach ($skip as $i => $b) $already[] = ['i' => $i, 'name' => $items[$i]['name'], 'value' => $items[$i]['value'], 'site' => $b['value'], 'serial' => $b['serial'], 'period' => $b['period']];
    if ($skip && !$map) return ['skipped' => $already] + self::already($uid, $acc, array_values($items), $c['done'], $op);
    $items0 = $items; $items = array_intersect_key($items, $map);
    // останні на сайті — з літрами (0.924): менше — сайт мовчки не прийме (181-я: застосунок слав ціле 0 при 0.925 на табло) — не шлемо, кажемо чому
    if ($strict) foreach ($items as $i => $it) { $m = $byKey[$map[$i]]; if ($m['prev'] !== null && (float)$it['value'] + 1e-9 < (float)$m['prev']) { self::diag(['result' => 'less', 'where' => 'send']); throw new HttpError(422, 'cab_less', ['human' => self::h('less', ['n' => $it['name'] ?: $it['value'], 'p' => $m['prev']]), 'item' => $i]); } }
    $vals = []; foreach ($items as $i => $it) $vals[$map[$i]] = $it['value'];
    // поля формы как у браузера; показания — в свои поля, дата — выбранная человеком (если есть такая), иначе как предложил сайт
    $pairs = [];
    foreach ($c['fields'] as $f) {
      $v = $f['value'];
      if (isset($vals[$f['name']])) $v = $vals[$f['name']];
      elseif ($f['type'] === 'select' && self::isDate($f['name']) && $date !== null && in_array($date, array_column($f['opts'], 'v'), true)) $v = $date;
      $pairs[] = [$f['name'], $v];
    }
    $btn = $c['x']->query(".//button[@name][not(@type) or @type='submit']|.//input[@type='submit'][@name]", $c['form'])->item(0);
    if ($btn instanceof DOMElement) $pairs[] = [$btn->getAttribute('name'), $btn->getAttribute('value')];
    $action = self::abs($c['form']->getAttribute('action') ?: (string)$c['page']['url'], (string)$c['page']['url']);
    $resp = self::req(strtoupper($c['form']->getAttribute('method') ?: 'POST') === 'GET' ? 'GET' : 'POST', $action, self::encode($pairs));
    $x = self::dom((string)$resp['body']); $msgs = self::messages($x);
    $okRe = '/(?:показ\p{L}*(?:[^\p{L}]+\p{L}+){0,5}?[^\p{L}]+(?:прийнят|принят|збережен|сохранен|передан|внесен|зарахован|врахован|учтен))|(?:(?:прийнят|принят|збережен|сохранен|передан|внесен|зарахован|врахован|учтен)\p{L}*(?:[^\p{L}]+\p{L}+){0,2}?[^\p{L}]+показ)|успішно|успешно/iu';
    $okText = array_values(array_filter(array_merge($msgs['ok'], $msgs['info']), fn($t) => preg_match($okRe, $t)));
    // форма вернулась с ошибками у наших полей — это «помилка», даже если где-то есть общий алерт
    $fieldErr = [];
    $f2 = $x->query("//form[@id='send-counters-form']")->item(0) ?? $x->query("//form[.//*[contains(@name,'newIndication')]]")->item(0);
    if ($f2) foreach (self::meters($x, self::fields($x, $f2)) as $m) if (isset($vals[$m['key']]) && $m['row'] instanceof DOMElement) {
      foreach ($x->query('.//*[' . self::cls('help-block') . ' or ' . self::cls('invalid-feedback') . ']', $m['row']) as $hb) { $t = self::sp($hb->textContent); if ($t !== '') $fieldErr[] = $t; }
    }
    $dn = self::done($x); $same = $dn && !array_filter($items0, fn($it) => !self::doneFor($it, $dn) || abs((float)self::doneFor($it, $dn)['value'] - (float)$it['value']) > 0.0005 || !self::doneFor($it, $dn)['accepted']);
    // 181-я (живий сайт 23.11): після надсилання прийняті — блоками «… ПРИЙНЯТІ» без поля; лічильник, у якого поле лишилось, сайт НЕ прийняв, навіть якщо
    // десь зелений банер (так «Гаряча · Ванна — 0» пішла в «прийняв»). Сторінка з прийнятими блоками — рахуємо по кожному нашому
    $left = []; $still = [];
    if ($f2) foreach (self::meters($x, self::fields($x, $f2)) as $m) $still[$m['key']] = $m;
    if ($f2 && array_filter($dn, fn($b) => $b['accepted'])) foreach ($items as $i => $it) if (isset($still[$map[$i]])) $left[$i] = $still[$map[$i]];
    // 200-я (живий 01.12): до надсилання в лічильника було поле, після — блок «… ПРИЙНЯТІ» з його номером і без поля: сайт прийняв саме наше
    $took = [];
    foreach ($items as $i => $it) {
      $sm = $byKey[$map[$i]]; if (isset($still[$map[$i]])) continue;
      $b = self::doneFor(['serial' => $sm['serial'] ?: $it['serial'], 'kind' => $sm['kind'] ?: $it['kind'], 'key' => $map[$i]], $dn);
      if ($b && $b['accepted'] && ($b['value'] === null || abs((float)$b['value'] - (float)$it['value']) <= 0.0005)) $took[$i] = $b;
    }
    if ($items && count($took) === count($items)) { $result = 'ok'; $same = true; }
    elseif ($left && count($left) === count($items)) $result = 'err';
    elseif ($left) $result = 'part';
    elseif ($same) $result = 'ok';
    elseif ($fieldErr || ($msgs['err'] && !$msgs['ok'])) $result = 'err';
    elseif ($msgs['ok'] || $okText) $result = 'ok';
    else $result = 'unknown';
    if ($same && !$msgs['ok'] && !$okText) $okText = [self::h('accepted')];
    $text = $result === 'err' ? implode(' ', array_slice(array_unique(array_merge($fieldErr, $msgs['err'])), 0, 3)) : implode(' ', array_slice($msgs['ok'] ?: $okText ?: $msgs['info'], 0, 2));
    if ($left) {   // хто не пройшов і чому, якщо видно: прострочена повірка (дата на сторінці) — інакше сайт причини не показав
      $why = [];
      foreach ($left as $i => $m) $why[] = ($items[$i]['name'] ?: '№ ' . $m['serial']) . ' — ' . $items[$i]['value'] . ': ' . ($m['prev'] !== null && (float)$items[$i]['value'] + 1e-9 < (float)$m['prev'] ? self::h('less_site', ['p' => $m['prev']]) : self::h('not_taken'));
      $okN = array_values(array_diff_key($items, $left));
      $text = ($okN ? self::h('part_ok', ['l' => implode(', ', array_map(fn($it) => $it['name'] . ' — ' . $it['value'], $okN))]) . ' ' : '') . self::h('part_no', ['l' => implode('; ', $why)]);
    }
    self::diag(['result' => $result, 'where' => $op, 'form' => self::formInfo($c['x'], $c['form'], $c['fields'], $c['meters']), 'msgs' => self::maskMsgs($msgs), 'fieldErr' => array_map([self::class, 'mask'], $fieldErr), 'n' => count($items), 'user' => $uid]);
    Db::q('INSERT INTO audit_log (user_id, action, ip, created_at) VALUES (?, ?, ?, ?)', [$uid, 'vk_cab_' . $op . '_' . $result, null, Http::iso()]);
    $at = time();
    $lines = array_map(fn($it, $i) => ['name' => $it['name'] ?: ($byKey[$map[$i]]['serial'] ? '№ ' . $byKey[$map[$i]]['serial'] : ''), 'value' => $it['value']], $items, array_keys($items));
    $lines = array_values(array_filter($lines, fn($l, $n) => !isset($left[array_keys($items)[$n]]), ARRAY_FILTER_USE_BOTH));
    foreach ($already as $a) $lines[] = ['name' => $a['name'], 'value' => ($a['site'] !== null ? rtrim(rtrim(number_format((float)$a['site'], 3, '.', ''), '0'), '.') : $a['value']) . ' ' . self::h('earlier')];
    if ($result === 'ok') self::notify($uid, $acc, $lines, $msgs['ok'] ? $text : '');
    elseif ($result === 'part') self::notify($uid, $acc, $lines, '', self::h('part_head', ['a' => $acc]) . "\n" . $text);
    return ['result' => $result, 'text' => mb_substr($text, 0, 400), 'at' => $at, 'keys' => $map] + ($already ? ['skipped' => $already] : []) + ($left ? ['left' => array_keys($left)] : []);
  }
  /** Блок «прийняті» для нашего показания: по номеру лічильника, иначе по виду (если такой один). */
  public static function doneFor(array $it, array $done): ?array {
    $d = fn($s) => ltrim(preg_replace('/\D/', '', (string)$s), '0'); $sd = $d($it['serial'] ?? '');
    // 200-я: спершу точний номер («1234567» не має забрати блок «12345678»), далі — входження (номер із кімнатою, нулі попереду)
    if ($sd !== '') foreach ($done as $b) if ($d($b['serial']) === $sd) return $b;
    if ($sd !== '') foreach ($done as $b) if ($d($b['serial']) !== '' && (str_contains($d($b['serial']), $sd) || str_contains($sd, $d($b['serial'])))) return $b;
    $k = $it['kind'] ?? null; if (!$k && is_string($it['key'] ?? null)) foreach ($done as $b) if ($d($b['serial']) !== '' && str_contains($d($it['key']), $d($b['serial']))) return $b;
    $same = array_values(array_filter($done, fn($b) => $k && $b['kind'] === $k)); return count($same) === 1 ? $same[0] : (count($done) === 1 ? $done[0] : null);
  }
  /** Полей ввода нет — показания этого периода уже на сайте. Наши цифры те же и сайт их принял → ok (ничего не шлём);
   *  другие или сайт не сказал «прийняті» → 409 cab_done со списком того, что на сайте (повторно сайт не принимает). */
  private static function already(int $uid, string $acc, array $items, array $done, string $op): array {
    if (!$done) { self::diag(['result' => 'changed', 'where' => 'form']); throw new HttpError(424, 'cab_changed', ['human' => self::h('changed')]); }
    $match = !array_filter($items, function ($it) use ($done) { $b = self::doneFor($it, $done); return !$b || !$b['accepted'] || $b['value'] === null || abs($b['value'] - (float)$it['value']) > 0.0005; });
    self::diag(['result' => $match ? 'already' : 'done', 'where' => $op, 'done' => count($done), 'n' => count($items), 'user' => $uid]);
    if (!$match) {
      $list = implode('; ', array_map(fn($b) => self::h($b['kind'] === 'hot' ? 'hot' : 'cold') . ($b['serial'] ? ' № ' . $b['serial'] : '') . ' — ' . ($b['value'] !== null ? rtrim(rtrim(number_format($b['value'], 3, '.', ''), '0'), '.') : '?'), $done));
      throw new HttpError(409, 'cab_done', ['human' => self::h('done', ['l' => $list]), 'done' => $done]);
    }
    self::notify($uid, $acc, array_map(fn($it) => ['name' => $it['name'] ?: '', 'value' => $it['value']], $items), self::h('accepted'));
    return ['result' => 'ok', 'text' => self::h('accepted'), 'at' => time(), 'keys' => [], 'already' => true];
  }
  /** «✅ Водоканал прийняв» — в Telegram человеку (если привязан). lines: [{name, value}] */
  public static function notify(int $uid, string $acc, array $lines, string $text, ?string $head = null): void {
    $tg = Db::one("SELECT external_id FROM user_identities WHERE user_id = ? AND type = 'telegram'", [$uid]); if (!$tg || !Cfg::get('bot_token')) return;
    $ru = self::$lang === 'ru'; $l = [];
    foreach ($lines as $it) $l[] = '• ' . ($it['name'] ?: ($ru ? 'счётчик' : 'лічильник')) . ' — ' . $it['value'];
    $p = ['chat_id' => $tg['external_id'], 'text' => ($head ?? ($ru ? "✅ Водоканал принял показания (счёт $acc):" : "✅ Водоканал прийняв показання (рахунок $acc):")) . "\n" . implode("\n", $l) . ($text !== '' ? "\n\n" . ($ru ? 'Ответ сайта: ' : 'Відповідь сайту: ') . '«' . mb_substr($text, 0, 300) . '»' : '')];
    if (Cfg::appUrlKnown()) $p['reply_markup'] = ['inline_keyboard' => [[['text' => $ru ? 'Открыть «передай»' : 'Відкрити «передай»', 'web_app' => ['url' => Cfg::appUrl() . '?go=water-cold']]]]];
    try { Telegram::call('sendMessage', $p); } catch (Throwable $e) { /* не дошло — не страшно */ }
  }
  public static function limit(int $uid): void {
    try { RateLimit::hit('vk_cab', (string)$uid); RateLimit::hit('vk_cab_all', 'all'); }
    catch (HttpError $e) { throw new HttpError(429, 'rate_limited', ['human' => self::h('busy')] + $e->extra); }
  }

  // ---------- проба «не знайдено»: как живой сайт отвечает на заведомо чужой рахунок ----------
  // Сервер сам, без человека, раз на PROBE_V (cron, VkStatus::probeNotFound): вводит выдуманный рахунок и смотрит ответ. Показания не
  // шлёт. Итог — в журнал (op probe) и в /api/vk/status → probe (рахунок выдуманный, цифры замаскированы). Поправили разбор — PROBE_V + 1.
  const PROBE_V = 2, PROBE_ACC = '1000001', PROBE_FAM = 'Перевірка';
  public static function probe(?int $now = null): array {
    $now = $now ?? time(); $site = []; self::$lang = 'uk';
    try { self::open(self::PROBE_ACC, self::PROBE_FAM, 'probe'); $err = 'found'; }   // вдруг такой рахунок есть — ничего о нём не пишем
    catch (HttpError $e) { $err = $e->err; $site = array_map([self::class, 'mask'], array_slice((array)($e->extra['site'] ?? []), 0, 3)); }
    $l = self::log(); $d = $l ? $l[count($l) - 1] : [];
    $d = $err !== 'found' && ($d['op'] ?? '') === 'probe' && (int)($d['at'] ?? 0) >= time() - 60 ? array_intersect_key($d, array_flip(['result', 'where', 'steps', 'msgs', 'forms', 'err'])) : [];
    return ['v' => self::PROBE_V, 'at' => $now, 'error' => $err, 'site' => $site] + $d;
  }

  /** Итог журнала для /api/health — только числа: сколько записей «операция итог» (check ok, send ok, probe notfound…) среди
   *  последних 40 и когда была последняя проверка/отправка человека (не проба сервера). Слова сайта и рахунки — только в /admin. */
  public static function summary(): array {
    $n = []; $last = null;
    foreach (self::log() as $e) {
      $op = preg_replace('/[^a-z]/', '', (string)($e['op'] ?? '')) ?: '?'; $r = preg_replace('/[^a-z_]/', '', (string)($e['result'] ?? '')) ?: '?';
      $n["$op $r"] = ($n["$op $r"] ?? 0) + 1;
      if (!in_array($op, ['probe', 'recheck', 'autobill'], true) && (int)($e['at'] ?? 0) > (int)$last) $last = (int)$e['at'];
    }
    ksort($n);
    // последний сбой человека (не проба): шаги и структура страницы без слов сайта — как htmcab.lastErr
    $le = null;
    foreach (array_reverse(self::log()) as $e) if (($e['op'] ?? '') !== 'probe' && in_array($e['result'] ?? '', ['changed', 'down', 'mismatch', 'which'], true)) {
      $le = ['at' => gmdate('c', (int)($e['at'] ?? 0))] + array_intersect_key($e, array_flip(['op', 'result', 'where', 'steps', 'err']));
      if (isset($le['steps'])) $le['steps'] = array_map(fn($st) => [(string)($st[0] ?? ''), preg_replace('/\d/', '#', (string)($st[1] ?? '')), (int)($st[2] ?? 0)], (array)$le['steps']);
      if (isset($e['forms'])) $le['forms'] = array_map(fn($f) => ['id' => $f['id'] ?? '', 'action' => preg_replace('/\d/', '#', (string)($f['action'] ?? '')), 'names' => array_map(fn($v) => preg_replace('/\d/', '#', (string)$v), (array)($f['names'] ?? []))], (array)$e['forms']);
      if (isset($e['msgs'])) $le['msgsN'] = array_map(fn($l) => count((array)$l), (array)$e['msgs']);
      if (isset($e['page'])) { $le['page'] = $e['page']; unset($le['page']['text']); }
      break;
    }
    return ['n' => (object)$n, 'lastUser' => $last ? gmdate('c', $last) : null, 'lastErr' => $le];
  }

  // ---------- журнал для /admin: структура без личных данных ----------
  private static array $cur = [];
  private static function maskMsgs(array $m): array { return array_map(fn($l) => array_map([self::class, 'mask'], array_slice($l, 0, 5)), $m); }
  private static function formsInfo(DOMXPath $x): array {
    $out = [];
    foreach ($x->query('//form') as $f) { /** @var DOMElement $f */
      $names = []; foreach ($x->query('.//*[@name]', $f) as $e) $names[] = $e->getAttribute('name');
      $out[] = ['id' => $f->getAttribute('id'), 'action' => (string)parse_url($f->getAttribute('action'), PHP_URL_PATH), 'names' => array_slice(array_values(array_unique($names)), 0, 30)];
    }
    return array_slice($out, 0, 6);
  }
  /** Страница, которую не узнали: что на ней есть (для разбора «сайт изменился»). Без личных данных: цифры — #, прізвище и рахунок — ***,
   *  строки, похожие на адрес, не пишем. text (заголовки, подписи — слова сайта) — только в /admin; остальное — структура (и в /api/health). */
  private static function pageInfo(DOMXPath $x, array $resp, string $fam = '', string $acc = ''): array {
    $html = (string)($resp['body'] ?? '');
    $clean = function (string $s) use ($fam, $acc): string {
      $s = self::sp($s);
      foreach (array_filter([$fam, $acc], fn($v) => mb_strlen($v) >= 2) as $v) $s = preg_replace('/' . preg_quote($v, '/') . '/iu', '***', $s);
      return self::mask($s);
    };
    $path = fn(string $u): string => preg_replace('/\d/', '#', (string)(parse_url($u, PHP_URL_PATH) ?? ''));
    $txt = [];
    foreach ($x->query('//title|//h1|//h2|//h3|//h4|//h5|//legend|//label|//th|//button|//*[' . self::cls('panel-heading') . ' or ' . self::cls('card-header') . ' or ' . self::cls('modal-title') . ']') as $e) {
      $t = self::sp(self::text($e)); if ($e instanceof DOMElement && strtolower($e->nodeName) === 'button') $t = self::sp($e->textContent);
      if ($t === '' || preg_match('/(?:^|\s)(?:вул|вулиця|ул|улица|просп|проспект|пров|пер|бульв|кв)\.?\s/iu', $t)) continue;
      $txt[] = mb_substr($clean($t), 0, 120); if (count($txt) >= 16) break;
    }
    $names = []; foreach ($x->query('//input[@name]|//select[@name]|//textarea[@name]|//button[@name]') as $e) $names[] = strtolower($e->nodeName) . ':' . preg_replace('/\d/', '#', $e->getAttribute('name'));
    $scripts = []; foreach ($x->query('//script[@src]') as $e) $scripts[] = $path($e->getAttribute('src'));
    $ajax = [];
    foreach ($x->query('//script[not(@src)]') as $e) if (preg_match_all('~["\'](/[a-z][a-z0-9_\-]*(?:/[a-z0-9_\-.]+)*)(?:\?[^"\']*)?["\']~i', $e->textContent, $m)) foreach ($m[1] as $u) $ajax[] = preg_replace('/\d/', '#', $u);
    $links = []; foreach ($x->query('//a[@href]') as $e) { $h = $e->getAttribute('href'); if ($h !== '' && $h[0] !== '#' && !preg_match('~^(?:mailto|tel|javascript):~i', $h)) $links[] = $path($h); }
    $frames = []; foreach ($x->query('//iframe[@src]') as $e) $frames[] = (string)parse_url($e->getAttribute('src'), PHP_URL_HOST) . $path($e->getAttribute('src'));
    self::$lastScripts = []; foreach ($x->query('//script[@src]') as $e) self::$lastScripts[] = self::abs($e->getAttribute('src'), (string)($resp['url'] ?? self::base()));
    $root = $x->query("//form[@id='send-counters-form']/..")->item(0) ?? $x->query('//body')->item(0);
    $skel = $root ? mb_substr(self::skel($root, $fam, $acc, 0), 0, 9000) : '';
    $j = json_decode($html, true); $u = fn(array $a, int $n) => array_slice(array_values(array_unique(array_filter($a, fn($v) => $v !== ''))), 0, $n);
    return ['url' => $path((string)($resp['url'] ?? '')), 'code' => (int)($resp['code'] ?? 0), 'ctype' => mb_substr((string)($resp['ctype'] ?? ''), 0, 60), 'len' => strlen($html),
      'json' => is_array($j) ? array_slice(array_keys($j), 0, 12) : null, 'tables' => $x->query('//table')->length, 'rows' => $x->query('//tr')->length,
      'names' => $u($names, 40), 'scripts' => $u($scripts, 15), 'ajax' => $u($ajax, 20), 'links' => $u($links, 25), 'frames' => $u($frames, 5),
      'captcha' => (bool)preg_match('~g-recaptcha|cf-turnstile|h-captcha|recaptcha/api\.js|challenges\.cloudflare\.com~i', $html), 'skel' => $skel, 'text' => $u($txt, 16)];
  }
  public static array $lastScripts = [];
  /** Скелет разметки: теги и атрибуты (id, class, name, type, form, action, data-*…) без текста и значений; цифры — #, прізвище/рахунок — ***.
   *  «…» — у элемента есть текст, «value?» — у поля есть значение. Для разбора «сайт изменился» без личных данных. */
  public static function skel(DOMNode $n, string $fam, string $acc, int $depth): string {
    if (!$n instanceof DOMElement || $depth > 18) return '';
    $tag = strtolower($n->nodeName);
    if (in_array($tag, ['script', 'style', 'svg', 'noscript', 'head', 'nav', 'footer', 'header', 'link', 'meta', 'option', 'br', 'hr', 'img'], true)) return '';
    $v = function (string $s) use ($fam, $acc): string {
      foreach (array_filter([$fam, $acc], fn($q) => mb_strlen($q) >= 2) as $q) $s = preg_replace('/' . preg_quote($q, '/') . '/iu', '***', $s);
      return mb_substr(str_replace('"', "'", preg_replace('/\d/', '#', self::sp($s))), 0, 70);
    };
    $a = '';
    foreach ($n->attributes as $at) { $k = strtolower($at->name);
      if (in_array($k, ['id', 'class', 'name', 'type', 'form', 'action', 'method', 'for', 'role', 'disabled', 'readonly', 'onclick', 'onchange', 'href', 'src', 'colspan'], true) || str_starts_with($k, 'data-') || str_starts_with($k, 'aria-')) $a .= ' ' . $k . '="' . $v((string)$at->value) . '"';
      elseif ($k === 'value' && $at->value !== '') $a .= ' value?';
    }
    if ($tag === 'select') $a .= ' options=' . $n->getElementsByTagName('option')->length;
    $txt = false; $kids = '';
    foreach ($n->childNodes as $c) { if ($c instanceof DOMText && trim($c->nodeValue) !== '') $txt = true; else $kids .= self::skel($c, $fam, $acc, $depth + 1); if (strlen($kids) > 12000) break; }
    return '<' . $tag . $a . '>' . ($txt ? '…' : '') . $kids . (in_array($tag, ['input'], true) ? '' : '</' . $tag . '>');
  }

  // ---------- диагностика «сайт показал незнакомую страницу» (cron, VkStatus::recheck — только для учёток админа, только чтение) ----------
  /** Войти тем же рахунком и прізвищем, ничего не отправляя: что на странице (журнал — op recheck), и куски скриптов сайта о лічильниках. */
  public static function diagnose(string $acc, string $fam): array {
    self::$lang = 'uk'; self::$lastScripts = []; $err = 'ok'; $meters = 0;
    try { $c = self::open($acc, $fam, 'recheck'); $meters = count($c['meters']); self::diag(['result' => 'ok', 'where' => 'recheck', 'form' => self::formInfo($c['x'], $c['form'], $c['fields'], $c['meters']), 'page' => self::pageInfo($c['x'], $c['page'], $fam, $acc)]); }
    catch (HttpError $e) { $err = $e->err; }
    return ['error' => $err, 'meters' => $meters, 'js' => self::scriptBits(self::$lastScripts)];
  }
  /** Скрипты самого сайта (не jQuery/Bootstrap/Yii) — куски вокруг слов о форме показаний. Код сайта, личных данных в нём нет. */
  public static function scriptBits(array $srcs): array {
    $out = []; self::$t0 = microtime(true); $vendor = '~jquery|bootstrap|/yii[^/]*\.js|yii\.(?:validation|activeForm|gridView|captcha)|select2|moment|datepicker|kartik|fontawesome|popper|toastr|sweetalert|inputmask|pjax~i';
    foreach (array_slice(array_values(array_unique($srcs)), 0, 25) as $src) {
      if (!self::sameSite($src) || preg_match($vendor, $src) || count($out) >= 5) continue;
      try { $r = self::once('GET', $src, null); } catch (Throwable $e) { continue; }
      $js = (string)($r['body'] ?? ''); $bits = []; $used = [];
      if (preg_match_all('~send-counters|newIndication|dataIndication|Indication|counters|NoLoginForm|get-form|DynamicModel|\.ajax\s*\(|\$\.post\s*\(|\$\.get\s*\(|fetch\s*\(|\.load\s*\(|beforeSubmit|\.submit\s*\(~i', $js, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [$w, $off]) {
          $a = max(0, $off - 250); if ($used && $a <= end($used)) continue;
          $b = min(strlen($js), $off + 650); $used[] = $b;
          $bits[] = mb_convert_encoding(substr($js, $a, $b - $a), 'UTF-8', 'UTF-8');
          if (count($bits) >= 14) break;
        }
      }
      $out[] = ['src' => (string)parse_url($src, PHP_URL_PATH), 'code' => (int)($r['code'] ?? 0), 'bytes' => strlen($js), 'bits' => $bits];
    }
    return $out;
  }
  private static function formInfo(DOMXPath $x, DOMElement $form, array $fields, array $ms): array {
    return ['id' => $form->getAttribute('id'), 'action' => (string)parse_url($form->getAttribute('action'), PHP_URL_PATH), 'method' => $form->getAttribute('method'),
      'fields' => array_slice(array_map(fn($f) => [$f['name'], $f['type']] + ($f['type'] === 'select' ? [2 => count($f['opts']), 3 => self::mask($f['opts'][0]['t'] ?? '')] : []), $fields), 0, 40),
      'heads' => $ms[0]['heads'] ?? [], 'rows' => array_map(fn($m) => ['key' => $m['key'], 'cells' => array_map([self::class, 'mask'], $m['cells']), 'kind' => $m['kind'], 'serial' => $m['serial'] !== null, 'prev' => $m['prev'] !== null], $ms)];
  }
  private static function diag(array $d): void {
    $d = ['at' => time(), 'op' => self::$cur['op'] ?? '?', 'steps' => self::$steps] + $d;
    $l = self::log(); $l[] = $d; $l = array_slice($l, -40);
    @mkdir(dirname(self::logFile()), 0700, true); @file_put_contents(self::logFile(), json_encode($l, JSON_UNESCAPED_UNICODE), LOCK_EX);
  }
}
