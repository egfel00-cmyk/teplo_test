<?php
// Теплосервис — ядро: конфиг, БД, ответы, IP, лимиты. PHP 8.0+, без зависимостей.
// Сервер pokabot: адрес — getenv('SITE_BASE'), запись — только в getenv('SITE_DATA'), база и секреты — SITE_DATA/config.php.
declare(strict_types=1);
if (!defined('TEPLO')) { http_response_code(404); exit; }

final class Cfg {
  private static ?array $c = null;
  private static ?array $o = null;
  /** Ключи, которые владелец может задать из /admin → «Настройки» (лежат в SITE_DATA/uploads/settings/settings.json, не в git).
   *  Непустое значение оттуда главнее config.php — чтобы включать/менять без доступа к серверу. */
  const RUNTIME = ['anthropic_api_key', 'anthropic_model', 'bot_token', 'bot_username', 'webhook_secret', 'bot_token_prev', 'apns_key', 'apns_key_id', 'apns_team_id',
    'smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_from_name', 'mail_admin_to', 'mail_digest', 'mail_draft',
    'jar_url'];   // 196-я: банка monobank «на каву» (пункт меню сайту)   // почта (81-я, app/mail.php; mail_draft — 113-я: поля без ключа)   // bot_token_prev — прежний бот после смены: вход в Mini App из его меню ещё работает

  /** Значения по умолчанию; секреты и база — только из SITE_DATA/config.php (не из git). */
  private static function defaults(): array {
    return [
      'db' => null,               // ['host','name','user','pass'] или ['dsn' => 'sqlite:…'] для локального запуска
      'app_url' => null,          // по умолчанию — https://<хост><SITE_BASE>/
      'bot_token' => '', 'bot_username' => '', 'webhook_secret' => '',
      'jar_url' => 'https://send.monobank.ua/jar/5yVLwwv59i',   // 196-я: банка «передай» «На каву та підтримку» (власник 27.11); /admin → «Настройки» — інша
      'bot_widgets' => true,      // нагадування в особистому чаті — інтерактивною карткою (Bot API 10.4, app/widget.php); false — звичайним повідомленням
      'anthropic_api_key' => '', 'anthropic_model' => 'claude-sonnet-5-5',
      // почта (app/mail.php): SMTP внешнего сервиса по 587 — Hetzner закрывает 25 и 465; задаётся в /admin → «Настройки» → «Пошта»
      'smtp_host' => '', 'smtp_port' => '587', 'smtp_user' => '', 'smtp_pass' => '', 'smtp_from' => '', 'smtp_from_name' => '', 'mail_admin_to' => '', 'mail_digest' => '',
      'cookie_secure' => true, 'session_days' => 30,
      // кто видит аналитику (/admin): email аккаунта или Telegram id
      'admins' => ['emails' => ['admin@teplo.test'], 'telegram' => []],   // тестовый период: учётка владельца уже создана на бою; заменить в config.php
      'photo_keep_days' => 90,    // фото на распознавание хранятся столько дней (cron.php чистит)
      // кому верить в заголовке CF-Connecting-IP: Cloudflare + локальные адреса (Caddy на том же сервере)
      'trusted_proxies' => array_merge(['127.0.0.1/32', '::1/128'], self::cloudflare()),
      'limits' => [
        'ip_all' => [120, 60], 'login_ip' => [10, 300], 'login_fail_acc' => [5, 900], 'register_ip' => [5, 3600],
        'telegram_ip' => [30, 300], 'state_user' => [60, 60],
        'forgot_ip' => [10, 3600], 'forgot_acc' => [3, 3600],   // «Забули пароль?»: листів з одного IP і на одну адресу в годину
        'recog_upload' => [120, 3600],   // фото на распознавание: в час на пользователя
        'recog_run' => [40, 86400],      // запросов к нейросети: в сутки на пользователя (пачки по 3 фото)
        'recog_guest' => [60, 3600],     // копии фото и итог без входа (101-а): в час на браузер (vid аналитики)
        'recog_guest_ip' => [150, 3600], // и в час на IP — чтобы без входа не забивали диск
        'feedback_ip' => [10, 3600],     // отзывов с одного IP в час
        'visit_ip' => [120, 3600],       // отметок «открыли сайт» с одного IP в час (устройства в аналитике)
        'consent_ip' => [60, 3600],      // записей «выбор в баннере cookie» с одного IP в час
        'bot_photo' => [60, 3600],       // фото боту в Telegram: в час на пользователя
        'vk_cab' => [30, 3600],          // проверок/отправок через кабинет Водоканала: в час на пользователя
        'vk_cab_all' => [400, 3600],     // и всего с нашего сервера — не нагружать сайт Водоканала
        'lb_user' => [20, 3600],         // автоподача місцевим КП (LocalBot): підключень/надсилань на людину в годину
        'lb_all' => [300, 3600],         // і всього з нашого сервера
        'htm_cab' => [20, 3600],         // подключений/проверок/внесений в кабинет ХТМ: в час на пользователя (cron-перепроверки не считаются)
        'htm_cab_all' => [300, 3600],    // и всего с нашего сервера
        'gpv_addr' => [120, 3600],
        'prov' => [600, 3600],           // постачальники й тарифи за адресою: в час з одного IP (153-я: було 120 — квартир 4–5 і довідник «Кому платите»
                                         // на кожне відкриття, мобільний CGNAT — упирались у 429, і квартира жила з харківськими вікнами)
        'plsug' => [900, 3600],          // підказки населеного пункту у формі адреси (на кожне натискання, з паузою): в час з одного IP       // поисков очереди отключений по адресу: в час с одного IP
        'events_ip' => [900, 3600],      // пачек событий журнала действий с одного IP в час
        'relay_ip' => [20, 3600],        // проб обленерго с NAS (POST /api/relay/probe) с одного IP в час
        'relay_bad' => [30, 3600],       // ретранслятор: запросов с неверным ключом с одного IP в час
        'share_ip' => [60, 3600],        // 179-я: запрошення в спільну квартиру — переглянути/приєднатися з одного IP в годину
        'share_inv' => [40, 3600],       // і створити запрошення (посилання, лист) — на людину в годину
        'tgin_ip' => [60, 3600],         // 190-я: «Зберегти через Telegram» — дотик (почати вхід через бота) з одного IP за годину
        'tgpre_ip' => [400, 3600],       // 192-а: реєстрація заздалегідь — щойно кнопку намалювали й раз на 4 хв, поки на екрані (мобільні IP спільні — CGNAT)
        'tgpoll_ip' => [3000, 3600],     // «підтвердили?» — раз на 3 с, поки сторінка на екрані (одна вкладка — до 1200 за годину)
        'tgcode_u' => [10, 3600],        // 192-а: код із сайту, надісланий боту руками — спроб на людину в Telegram за годину
        'tgcode_bad' => [300, 3600],     // і неправильних кодів від усіх разом за годину (більше — коди не приймаємо годину: не дати підбирати)
      ],
      'max_body_bytes' => 300 * 1024,
      'max_photo_bytes' => 12 * 1024 * 1024,
      'max_probe_bytes' => 3 * 1024 * 1024,   // вывод curl страницы обленерго (RelayProbe)
    ];
  }
  /** Диапазоны Cloudflare (cloudflare.com/ips). */
  public static function cloudflare(): array {
    return ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
      '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
      '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
  }
  private static ?string $hook = null;   // адрес сайта из вебхука бота (cron)
  public static function set(array $c): void { self::$c = array_replace(self::defaults(), $c); self::$o = null; self::$hook = null; }
  public static function settingsFile(): string { return self::data() . '/uploads/settings/settings.json'; }
  /** Секрет сервера для подписанных ссылок (создаётся сам при первом обращении, лежит рядом с настройками, 0600, не в git). */
  public static function secret(): string {
    static $k = null; if ($k !== null) return $k;
    $f = dirname(self::settingsFile()) . '/link.key';
    $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
    if (!preg_match('/^[a-f0-9]{64}$/', $v)) {
      $v = bin2hex(random_bytes(32)); $d = dirname($f);
      if (!is_dir($d)) @mkdir($d, 0700, true);
      if (@file_put_contents($f, $v, LOCK_EX) !== false) @chmod($f, 0600);
    }
    return $k = $v;
  }
  /** Значения, сохранённые из /admin. */
  public static function runtime(): array {
    if (self::$o === null) {
      $f = self::settingsFile();
      $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
      self::$o = is_array($j) ? array_filter(array_intersect_key($j, array_flip(self::RUNTIME)), fn($v) => is_string($v) && $v !== '') : [];
    }
    return self::$o;
  }
  /** Сохранить настройки из /admin: пустая строка или null — удалить ключ (вернётся значение из config.php). */
  public static function saveRuntime(array $patch): void {
    $o = self::runtime();
    foreach (array_intersect_key($patch, array_flip(self::RUNTIME)) as $k => $v) { if ($v === null || $v === '') unset($o[$k]); else $o[$k] = (string)$v; }
    $f = self::settingsFile(); $dir = dirname($f);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new HttpError(500, 'settings_write', ['human' => 'Не удалось создать папку настроек в SITE_DATA/uploads.']);
    $tmp = $f . '.tmp' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false || !@rename($tmp, $f)) { @unlink($tmp); throw new HttpError(500, 'settings_write', ['human' => 'Не удалось записать файл настроек.']); }
    @chmod($f, 0600);
    self::$o = $o;
  }
  /** Откуда взято значение: 'admin' (из /admin), 'config' (config.php) или null (не задано). */
  public static function source(string $k): ?string {
    if (isset(self::runtime()[$k])) return 'admin';
    self::get('db'); return !empty(self::$c[$k]) && self::$c[$k] !== (self::defaults()[$k] ?? null) ? 'config' : null;
  }
  public static function get(string $k, $default = null) {
    if (in_array($k, self::RUNTIME, true) && isset(self::runtime()[$k])) return self::runtime()[$k];
    if (self::$c === null) {
      $f = rtrim((string)getenv('SITE_DATA'), '/') . '/config.php';
      $cfg = is_file($f) ? require $f : [];
      self::$c = array_replace(self::defaults(), is_array($cfg) ? $cfg : []);
    }
    return self::$c[$k] ?? $default;
  }
  public static function base(): string { return rtrim((string)getenv('SITE_BASE'), '/'); }
  public static function data(): string { return rtrim((string)getenv('SITE_DATA'), '/'); }
  public static function appUrl(): string {
    $u = (string)self::get('app_url', '');
    if ($u !== '') return rtrim($u, '/') . '/';
    $host = preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') return 'https://' . $host . self::base() . '/';
    // cron (CLI): запроса нет — HTTP_HOST пуст. Адрес берём из вебхука бота (его ставит /admin с настоящим адресом), иначе
    // кнопки напоминаний вели на https://localhost/… и Telegram отвечал ошибкой (02.11.2026: elec2 → error)
    if (self::$hook === null) {
      self::$hook = '';
      // последний узнанный адрес — в SITE_DATA/cache/app_url: сбой getWebhookInfo не должен снимать кнопки с напоминаний (77-я)
      $keep = self::data() !== '' ? self::data() . '/cache/app_url' : '';
      if (class_exists('Telegram', false) && self::get('bot_token')) {
        try { $r = Telegram::call('getWebhookInfo', []); } catch (Throwable $e) { $r = []; }
        if (preg_match('~^(https://[^/?#\s]+/(?:[^?#\s]*/)?)api/bot/webhook~', (string)($r['result']['url'] ?? ''), $m)) {
          self::$hook = $m[1];
          if ($keep !== '' && @file_get_contents($keep) !== self::$hook) { @mkdir(dirname($keep), 0700, true); @file_put_contents($keep, self::$hook, LOCK_EX); }
        }
      }
      if (self::$hook === '' && $keep !== '' && preg_match('~^https://(?!localhost[:/])[^/?#\s]+/[^?#\s]*$~', (string)@file_get_contents($keep), $m)) self::$hook = $m[0];
    }
    return self::$hook !== '' ? self::$hook : 'https://localhost' . self::base() . '/';
  }
  /** Адрес сайта известен (не заглушка localhost) — можно давать ссылки наружу (кнопки в Telegram). */
  public static function appUrlKnown(): bool { return !preg_match('~^https://localhost[:/]~', self::appUrl()); }
}

final class Db {
  private static ?PDO $pdo = null;
  public static function set(PDO $p): void { self::$pdo = $p; }
  public static function pdo(): PDO {
    if (!self::$pdo) {
      $c = Cfg::get('db');
      if (!is_array($c)) throw new HttpError(503, 'db_not_configured');
      $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
      self::$pdo = !empty($c['dsn'])
        ? new PDO($c['dsn'], $c['user'] ?? null, $c['pass'] ?? null, $opt)
        : new PDO('mysql:host=' . ($c['host'] ?? '127.0.0.1') . ';dbname=' . $c['name'] . ';charset=utf8mb4', $c['user'], $c['pass'], $opt);
      if (self::driver() === 'sqlite') self::$pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
      self::migrate();
    }
    return self::$pdo;
  }
  public static function driver(): string { return self::$pdo->getAttribute(PDO::ATTR_DRIVER_NAME); }
  public static function q(string $sql, array $p = []): PDOStatement { $s = self::pdo()->prepare($sql); $s->execute($p); return $s; }
  public static function one(string $sql, array $p = []): ?array { $r = self::q($sql, $p)->fetch(); return $r === false ? null : $r; }
  public static function id(): int { return (int)self::pdo()->lastInsertId(); }

  /** Схема создаётся кодом при первом обращении (руками в базу никто не заходит). */
  public static function migrate(): void {
    $my = self::driver() !== 'sqlite';
    $ai = $my ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $txt = $my ? 'MEDIUMTEXT' : 'TEXT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $sql = [
      "CREATE TABLE IF NOT EXISTS users (id $ai, email VARCHAR(190) NULL UNIQUE, password_hash VARCHAR(255) NULL, name VARCHAR(120) NULL, created_at VARCHAR(25) NOT NULL, last_login_at VARCHAR(25) NULL)$tail",
      "CREATE TABLE IF NOT EXISTS user_identities (id $ai, user_id INT NOT NULL, type VARCHAR(16) NOT NULL, external_id VARCHAR(64) NOT NULL, username VARCHAR(64) NULL, linked_at VARCHAR(25) NOT NULL, UNIQUE (type, external_id))$tail",
      "CREATE TABLE IF NOT EXISTS sessions (token_hash CHAR(64) PRIMARY KEY, user_id INT NOT NULL, created_at INT NOT NULL, expires_at INT NOT NULL, ip VARCHAR(45) NULL, ua VARCHAR(200) NULL)$tail",
      "CREATE TABLE IF NOT EXISTS rate_limits (k VARCHAR(190) NOT NULL, window_start INT NOT NULL, cnt INT NOT NULL, PRIMARY KEY (k, window_start))$tail",
      "CREATE TABLE IF NOT EXISTS user_state (user_id INT PRIMARY KEY, data $txt NOT NULL, version INT NOT NULL, updated_at VARCHAR(25) NOT NULL)$tail",
      "CREATE TABLE IF NOT EXISTS audit_log (id $ai, user_id INT NULL, action VARCHAR(60) NOT NULL, ip VARCHAR(45) NULL, created_at VARCHAR(25) NOT NULL)$tail",
      // отзывы с плавающей кнопки
      "CREATE TABLE IF NOT EXISTS feedback (id $ai, user_id INT NULL, text TEXT NOT NULL, contact VARCHAR(190) NULL, page VARCHAR(120) NULL, screen VARCHAR(16) NULL, lang VARCHAR(5) NULL, ua VARCHAR(200) NULL, ip VARCHAR(45) NULL, status VARCHAR(12) NOT NULL DEFAULT 'new', created_at VARCHAR(25) NOT NULL)$tail",
      // фото на распознавание (файлы — SITE_DATA/uploads/photos/<user>/), результат и проблема человеческим языком
      "CREATE TABLE IF NOT EXISTS photos (id CHAR(24) PRIMARY KEY, user_id INT NOT NULL, file VARCHAR(80) NOT NULL, mime VARCHAR(20) NOT NULL, bytes INT NOT NULL, w INT NULL, h INT NULL, status VARCHAR(12) NOT NULL DEFAULT 'uploaded', result TEXT NULL, problem TEXT NULL, created_at VARCHAR(25) NOT NULL)$tail",
      // журнал распознавания: ошибки запросов и итог (что не нашлось, что человек исправил)
      // документы к счётчику (паспорт, поверка) — файлы в SITE_DATA/uploads/docs/<user>/
      "CREATE TABLE IF NOT EXISTS docs (id CHAR(24) PRIMARY KEY, user_id INT NOT NULL, place VARCHAR(40) NOT NULL, kind VARCHAR(16) NOT NULL, file VARCHAR(80) NOT NULL, mime VARCHAR(40) NOT NULL, bytes INT NOT NULL, name VARCHAR(120) NULL, created_at VARCHAR(25) NOT NULL)$tail",
      // одноразовые ссылки «привязать Telegram через бота» (t.me/<бот>?start=link_<token>)
      "CREATE TABLE IF NOT EXISTS link_tokens (token CHAR(32) PRIMARY KEY, user_id INT NOT NULL, expires_at INT NOT NULL)$tail",
      // 190-я: «Зберегти через Telegram» — вхід у браузері через бота (TgLogin): хеш t з посилання, хеш секрету браузера k, код для звірки, стан new|seen|ok|used|no
      "CREATE TABLE IF NOT EXISTS tg_logins (token_hash CHAR(64) PRIMARY KEY, kh CHAR(64) NOT NULL, code CHAR(4) NOT NULL, ua VARCHAR(60) NULL, lang CHAR(2) NULL, st VARCHAR(4) NOT NULL, user_id INT NULL, created_at INT NOT NULL, expires_at INT NOT NULL)$tail",
      // «Забули пароль?» (123-я): одноразове посилання з листа — у базі лише хеш токена, діє годину
      "CREATE TABLE IF NOT EXISTS pw_resets (token_hash CHAR(64) PRIMARY KEY, user_id INT NOT NULL, expires_at INT NOT NULL, used_at INT NULL, created_at INT NOT NULL)$tail",
      // фото, присланные боту в Telegram: ждут, пока человек откроет сервис — там их распознаёт браузер (бесплатно)
      "CREATE TABLE IF NOT EXISTS bot_inbox (photo_id CHAR(24) PRIMARY KEY, user_id INT NOT NULL, taken_at INT NOT NULL, done TINYINT NOT NULL DEFAULT 0, created_at VARCHAR(25) NOT NULL)$tail",
      // напоминания ботом: какое уже отправлено в этом месяце (не чаще раза)
      "CREATE TABLE IF NOT EXISTS reminders_sent (user_id INT NOT NULL, kind VARCHAR(16) NOT NULL, ym CHAR(7) NOT NULL, sent_at VARCHAR(25) NOT NULL, PRIMARY KEY (user_id, kind, ym))$tail",
      "CREATE TABLE IF NOT EXISTS reminder_snooze (user_id INT NOT NULL, kind VARCHAR(16) NOT NULL, ym CHAR(7) NOT NULL, at CHAR(10) NOT NULL, chat_id VARCHAR(32) NOT NULL, PRIMARY KEY (user_id, kind, ym))$tail",
      "CREATE TABLE IF NOT EXISTS widget_msgs (chat_id VARCHAR(32) NOT NULL, message_id BIGINT NOT NULL, data TEXT NOT NULL, at VARCHAR(25) NOT NULL, PRIMARY KEY (chat_id, message_id))$tail",
      // фото лічильника в чат → картка (121-а, app/widget.php BotCard): photos — id фото, plan — що й куди відправити (готує застосунок), data — chat_data картки
      "CREATE TABLE IF NOT EXISTS bot_cards (id $ai, user_id INT NOT NULL, chat_id VARCHAR(32) NOT NULL, message_id BIGINT NULL, lang CHAR(2) NOT NULL, photos TEXT NOT NULL, plan TEXT NULL, data TEXT NOT NULL, stage VARCHAR(8) NOT NULL, created_at VARCHAR(25) NOT NULL, updated_at VARCHAR(25) NOT NULL)$tail",
      // с чего работают: телефон / планшет / компьютер (одна строка на браузер в сутки, app/visits.php)
      "CREATE TABLE IF NOT EXISTS visits (day CHAR(10) NOT NULL, vid VARCHAR(24) NOT NULL, user_id INT NULL, device VARCHAR(8) NOT NULL, os VARCHAR(10) NOT NULL, tg TINYINT NOT NULL DEFAULT 0, pwa TINYINT NOT NULL DEFAULT 0, sw SMALLINT NULL, hits INT NOT NULL DEFAULT 1, first_at VARCHAR(25) NOT NULL, last_at VARCHAR(25) NOT NULL, PRIMARY KEY (day, vid))$tail",
      "CREATE TABLE IF NOT EXISTS recog_reports (id $ai, user_id INT NOT NULL, photo_ids TEXT NULL, kind VARCHAR(16) NOT NULL, ok TINYINT NOT NULL DEFAULT 0, text TEXT NOT NULL, data TEXT NULL, created_at VARCHAR(25) NOT NULL)$tail",
      // прошлые версии user_state (StateHist, app/admin.php): data — JSON, сжатый gz+base64 (enc = 'gz'); saved_at — когда версия стала
      // текущей, replaced_at — когда её заменили; reason: put — новым сохранением, restore — восстановлением из /admin
      "CREATE TABLE IF NOT EXISTS user_state_hist (id $ai, user_id INT NOT NULL, version INT NOT NULL, data $txt NOT NULL, enc VARCHAR(4) NOT NULL DEFAULT '', bytes INT NOT NULL DEFAULT 0, saved_at VARCHAR(25) NOT NULL, replaced_at VARCHAR(25) NOT NULL, reason VARCHAR(12) NOT NULL DEFAULT 'put'" . ($my ? ', INDEX ix_state_hist_user (user_id, id)' : '') . ")$tail",
    ];
    // ответы бота Водоканала (@hvk_user_bot), пересланные человеком нашему боту: подтверждение передачи показаний (ok), ошибка (err),
    // прочее (info — например, ответ на /1= с ID счётчиков); msg_at — когда ответил бот Водоканала (unix)
    // кабинеты поставщиков: логин и пароль человека (пароль зашифрован ключом из SITE_DATA, CabVault) и задания робота
    $sql[] = "CREATE TABLE IF NOT EXISTS cab_creds (id $ai, user_id INT NOT NULL, prov VARCHAR(8) NOT NULL, login VARCHAR(190) NOT NULL, secret TEXT NOT NULL, extra TEXT NULL, state VARCHAR(16) NOT NULL, info TEXT NULL, created_at VARCHAR(25) NOT NULL, checked_at VARCHAR(25) NULL, UNIQUE (user_id, prov))$tail";
    $sql[] = "CREATE TABLE IF NOT EXISTS cab_jobs (id $ai, user_id INT NOT NULL, prov VARCHAR(8) NOT NULL, acc VARCHAR(40) NOT NULL, payload TEXT NOT NULL, status VARCHAR(16) NOT NULL, result TEXT NULL, tries INT NOT NULL DEFAULT 0, next_at INT NOT NULL DEFAULT 0, created_at VARCHAR(25) NOT NULL, updated_at VARCHAR(25) NOT NULL)$tail";
    // ретранслятор на NAS (Relay): задания — проба страниц, сухая проверка формы, подача света; шаг выдаётся NAS по одному
    $sql[] = "CREATE TABLE IF NOT EXISTS relay_jobs (id $ai, kind VARCHAR(8) NOT NULL, user_id INT NULL, payload TEXT NULL, state VARCHAR(10) NOT NULL, step INT NOT NULL DEFAULT 0, req TEXT NULL, ctx TEXT NULL, log TEXT NULL, result TEXT NULL, err VARCHAR(40) NULL, created_at INT NOT NULL, taken_at INT NULL, done_at INT NULL)$tail";
    $sql[] = "CREATE TABLE IF NOT EXISTS vk_replies (id $ai, user_id INT NOT NULL, kind VARCHAR(8) NOT NULL, text TEXT NOT NULL, msg_at INT NOT NULL, created_at VARCHAR(25) NOT NULL)$tail";
    // что люди делали с ботом Водоканала: send — нажали «Відправити», ok — «Прийняв», silent — «Не відповідає», err — «Помилка»;
    // notified — тем, кто жаловался «не відповідає», уже написали «бот знову працює»
    $sql[] = "CREATE TABLE IF NOT EXISTS vk_events (id $ai, user_id INT NOT NULL, kind VARCHAR(8) NOT NULL, at INT NOT NULL, notified TINYINT NOT NULL DEFAULT 0)$tail";
    // журнал действий (app/journal.php): события браузера по сеансам; свои/тестовые браузеры — vid_tags (me / test, manual — вручную в /admin)
    $sql[] = "CREATE TABLE IF NOT EXISTS events (id $ai, at VARCHAR(25) NOT NULL, day CHAR(10) NOT NULL, vid VARCHAR(24) NOT NULL, sid VARCHAR(16) NOT NULL, user_id INT NULL, name VARCHAR(40) NOT NULL, screen VARCHAR(40) NULL, props TEXT NULL)$tail";
    $sql[] = "CREATE TABLE IF NOT EXISTS vid_tags (vid VARCHAR(24) PRIMARY KEY, tag VARCHAR(8) NOT NULL, manual TINYINT NOT NULL DEFAULT 0, at VARCHAR(25) NOT NULL)$tail";
    // согласие на cookie (баннер, 07.11.2026): решение браузера — подтверждение согласия; cid — случайный id согласия из браузера (не vid аналитики),
    // v — версия текста/категорий, analytics 0/1, how: accept · reject · save. IP и User-Agent не храним
    $sql[] = "CREATE TABLE IF NOT EXISTS consents (id $ai, cid VARCHAR(24) NOT NULL, user_id INT NULL, v SMALLINT NOT NULL, analytics TINYINT NOT NULL, how VARCHAR(8) NOT NULL, at VARCHAR(25) NOT NULL)$tail";
    $sql[] = 'CREATE INDEX IF NOT EXISTS ix_consents_cid ON consents (cid, id)';
    $sql[] = 'CREATE INDEX IF NOT EXISTS ix_events_day ON events (day)';
    $sql[] = 'CREATE INDEX IF NOT EXISTS ix_events_vs ON events (vid, sid, id)';
    if (!$my) $sql[] = 'CREATE INDEX IF NOT EXISTS ix_state_hist_user ON user_state_hist (user_id, id)';
    foreach ($sql as $s) self::$pdo->exec($s);
    // фото, приложенные к записи истории (тепло/вода), не удаляются по сроку хранения, пока запись есть
    self::addColumn('photos', 'kept', 'TINYINT NOT NULL DEFAULT 0');
    // фото без входа (101-а, «Гость 1KYW»): user_id = 0, vid — id браузера из аналитики (есть лишь при согласии на аналитику)
    self::addColumn('photos', 'vid', 'VARCHAR(24) NULL');
    self::addColumn('recog_reports', 'vid', 'VARCHAR(24) NULL');
    // итог отправки напоминания: ok / blocked / no_chat / error: …
    self::addColumn('reminders_sent', 'status', 'VARCHAR(80) NULL');
    // когда бот последний раз точно мог писать человеку (написал боту / «Старт» / разрешил в Mini App) — после смены бота (07.11.2026) плашка «натисніть Старт»
    self::addColumn('user_identities', 'bot_ok', 'VARCHAR(25) NULL');
    // что делал браузер за день (и без входа): stage 0 открыл · 1 клацал по экранам · 2 добавил счётчик · 3 внёс показания; сколько счётчиков/показаний
    self::addColumn('visits', 'stage', 'TINYINT NOT NULL DEFAULT 0');
    self::addColumn('visits', 'meters', 'INT NOT NULL DEFAULT 0');
    self::addColumn('visits', 'recs', 'INT NOT NULL DEFAULT 0');
    // чей бот ответил: vk — Водоканал (@hvk_user_bot), obl — Харківобленерго (@Kooz2bot), grm — Газмережі (@mygrmu_bot)
    self::addColumn('vk_replies', 'src', "VARCHAR(8) NOT NULL DEFAULT 'vk'");
    // документы, скачанные сервером сами (квитанция Водоканала): откуда, за какой месяц, отпечаток — не качать и не прикреплять дважды
    self::addColumn('docs', 'src', 'VARCHAR(8) NULL');
    self::addColumn('docs', 'ym', 'CHAR(7) NULL');
    self::addColumn('docs', 'sha', 'CHAR(40) NULL');
    // документ — до якого лічильника квартири (10.11: фото паспорта й повірки в налаштуваннях кожного лічильника); старі — без лічильника = теплолічильник
    self::addColumn('docs', 'meter', 'VARCHAR(40) NULL');
    self::addColumn('docs', 'by_user', 'INT NULL');   // 186-я: документ спільної квартири лежить у власника, додав — цей
    // звідки заходять (120-а): країна, регіон і місто з заголовків Cloudflare (CF-IPCountry; місто й регіон — «Add visitor location headers»), без IP
    // відповідь на відгук (121-а): текст, коли, куди (tg / mail), реакція людини з картки (ok / more)
    self::addColumn('feedback', 'reply', 'TEXT NULL'); self::addColumn('feedback', 'reply_at', 'VARCHAR(25) NULL'); self::addColumn('feedback', 'reply_via', 'VARCHAR(8) NULL'); self::addColumn('feedback', 'reply_ack', 'VARCHAR(8) NULL');
    self::addColumn('feedback', 'reply_seen', 'VARCHAR(25) NULL');   // 206-а: відповідь на сайті (у людини ні Telegram, ні e-mail) — коли прочитала
    // 192-а: код входу через бота — 6 цифр (старий `code` CHAR(4)); його можна надіслати боту руками, коли посилання не відкрило Telegram
    self::addColumn('tg_logins', 'code6', 'VARCHAR(8) NULL');
    self::addColumn('visits', 'cc', 'CHAR(2) NULL'); self::addColumn('visits', 'region', 'VARCHAR(64) NULL'); self::addColumn('visits', 'city', 'VARCHAR(80) NULL');
  }
  /** ALTER … ADD COLUMN IF NOT EXISTS (в SQLite такого нет — смотрим список колонок). */
  private static function addColumn(string $t, string $c, string $def): void {
    if (self::driver() === 'sqlite') {
      foreach (self::$pdo->query("PRAGMA table_info($t)")->fetchAll() as $col) if (($col['name'] ?? '') === $c) return;
      self::$pdo->exec("ALTER TABLE $t ADD COLUMN $c $def");
    } elseif (!self::$pdo->query("SHOW COLUMNS FROM $t LIKE '$c'")->fetch()) self::$pdo->exec("ALTER TABLE $t ADD COLUMN IF NOT EXISTS $c $def");   // без DDL на каждом запросе
  }
}

final class HttpError extends Exception {
  public function __construct(public int $status, public string $err, public array $extra = []) { parent::__construct($err); }
}

final class Http {
  public static function now(): int { return time(); }
  public static function iso(): string { return gmdate('c'); }

  /** Реальный IP: CF-Connecting-IP / X-Forwarded-For — только если запрос пришёл от доверенного адреса (Cloudflare, локальный прокси). */
  public static function ip(array $server): string {
    $remote = $server['REMOTE_ADDR'] ?? '0.0.0.0';
    if (self::inList($remote, (array)Cfg::get('trusted_proxies', []))) {
      $cf = $server['HTTP_CF_CONNECTING_IP'] ?? '';
      if ($cf && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
      $xff = trim(explode(',', $server['HTTP_X_FORWARDED_FOR'] ?? '')[0]);
      if ($xff && filter_var($xff, FILTER_VALIDATE_IP)) return $xff;
    }
    return $remote;
  }
  public static function inList(string $ip, array $cidrs): bool {
    $bin = @inet_pton($ip); if ($bin === false) return false;
    foreach ($cidrs as $c) {
      [$net, $bits] = array_pad(explode('/', $c, 2), 2, null);
      $nb = @inet_pton($net); if ($nb === false || strlen($nb) !== strlen($bin)) continue;
      $bits = $bits === null ? strlen($bin) * 8 : (int)$bits;
      $bytes = intdiv($bits, 8); $rem = $bits % 8;
      if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
      if ($rem && ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rem)) & 0xFF)) continue;
      return true;
    }
    return false;
  }
}

/** Фиксированное окно: не больше N событий за T секунд на ключ. Хранится в БД. */
final class RateLimit {
  public static function hit(string $name, string $key, bool $count = true): void {
    $l = Cfg::get('limits')[$name] ?? null; if (!$l) return;   // лимит не задан — не ограничиваем
    [$max, $win] = $l;
    $start = intdiv(Http::now(), $win) * $win; $k = substr($name . ':' . $key, 0, 190);
    $row = Db::one('SELECT cnt FROM rate_limits WHERE k = ? AND window_start = ?', [$k, $start]);
    $cnt = $row ? (int)$row['cnt'] : 0;
    if ($cnt >= $max) throw new HttpError(429, 'rate_limited', ['retryAfter' => $start + $win - Http::now()]);
    // одним запросом: «прочитал — вставил» гонялось — два запроса в начале окна оба вставляли, второй падал 500 (дубль ключа)
    if ($count) Db::q(Db::driver() === 'sqlite'
      ? 'INSERT INTO rate_limits (k, window_start, cnt) VALUES (?, ?, 1) ON CONFLICT (k, window_start) DO UPDATE SET cnt = cnt + 1'
      : 'INSERT INTO rate_limits (k, window_start, cnt) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE cnt = cnt + 1', [$k, $start]);
    if (random_int(1, 200) === 1) Db::q('DELETE FROM rate_limits WHERE window_start < ?', [Http::now() - 86400 * 2]);
  }
  public static function check(string $name, string $key): void { self::hit($name, $key, false); }
}

/** Отметки cron.php (SITE_DATA/cache/cron.json): last — последний запуск (раз в минуту), hourly — итог часовых дел. */
final class Cron {
  public static function file(): string { return Cfg::data() . '/cache/cron.json'; }
  public static function read(): array { $j = json_decode((string)@file_get_contents(self::file()), true); return is_array($j) ? $j : []; }
  public static function write(array $j): void { @mkdir(dirname(self::file()), 0700, true); @file_put_contents(self::file(), json_encode($j, JSON_UNESCAPED_UNICODE), LOCK_EX); }
  /** Сколько секунд назад запускался cron (null — ни разу). */
  public static function age(): ?int { $t = strtotime((string)(self::read()['last'] ?? '')); return $t ? max(0, time() - $t) : null; }
}

/** Сбои сервера (500) для /admin → «Сводка»: логов сервера у сессий нет. SITE_DATA/tmp/errors.jsonl, последние ~200 строк.
 *  Без тела запроса и личных данных: метод, путь, текст исключения, файл:строка. */
final class ErrLog {
  const KEEP = 200;
  public static function file(): string { return Cfg::data() . '/tmp/errors.jsonl'; }
  public static function add(string $method, string $path, Throwable $e): void {
    $f = self::file(); @mkdir(dirname($f), 0700, true);
    $line = json_encode(['at' => time(), 'm' => $method, 'p' => substr($path, 0, 80), 'e' => substr(get_class($e) . ': ' . $e->getMessage(), 0, 300),
      'w' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
    clearstatcache(true, $f); if (@filesize($f) > 120000) { $a = @file($f) ?: []; @file_put_contents($f, implode('', array_slice($a, -self::KEEP)), LOCK_EX); }
  }
  /** Последние n сбоев, новые сверху. */
  public static function list(int $n = 30): array {
    $a = @file(self::file(), FILE_IGNORE_NEW_LINES) ?: []; $out = [];
    foreach (array_reverse(array_slice($a, -$n)) as $l) { $j = json_decode($l, true); if (is_array($j)) $out[] = $j; }
    return $out;
  }
}
