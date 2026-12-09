<?php
// Тесты сервера без веб-сервера и без зависимостей, только синтетика. Запуск: php tests/server.php
declare(strict_types=1);
define('TEPLO', 1);
require __DIR__ . '/../app/core.php';
require __DIR__ . '/../app/telegram.php';
require __DIR__ . '/../app/apple.php';
require __DIR__ . '/../app/mail.php';
require __DIR__ . '/../app/reminders.php';
require __DIR__ . '/../app/widget.php';
BotWidget::$off = true;   // старі перевірки нагадувань — звичайним повідомленням; картки — окремо (120-а)
require __DIR__ . '/../app/recognize.php';
require __DIR__ . '/../app/admin.php';
require __DIR__ . '/../app/vkcab.php';
require __DIR__ . '/../app/cabs.php';
require __DIR__ . '/../app/htmsvc.php';
require __DIR__ . '/../app/vksvc.php';
require __DIR__ . '/../app/localbot.php';
require __DIR__ . '/../app/gpv.php';
require __DIR__ . '/../app/providers.php';
require __DIR__ . '/../app/visits.php';
require __DIR__ . '/../app/journal.php';
require __DIR__ . '/../app/docs.php';
require __DIR__ . '/../app/indexnow.php';
require __DIR__ . '/../app/relay.php';
require __DIR__ . '/../app/share.php';
require __DIR__ . '/../app/push.php';
require __DIR__ . '/../app/tarwatch.php';
require __DIR__ . '/../app/api.php';
$TMP = sys_get_temp_dir() . '/teplo_test_' . getmypid(); putenv('SITE_DATA=' . $TMP);

$TOKEN = '123456:TEST-TOKEN-not-real';
Cfg::set(['app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'bot_username' => 'TeploTestBot', 'webhook_secret' => 'hook-secret', 'anthropic_api_key' => 'test-key',
  'limits' => ['ip_all' => [1000, 60], 'login_ip' => [10, 300], 'login_fail_acc' => [5, 900], 'register_ip' => [5, 3600], 'telegram_ip' => [30, 300], 'state_user' => [60, 60], 'recog_upload' => [120, 3600], 'recog_run' => [40, 86400], 'feedback_ip' => [3, 3600]], 'admins' => ['emails' => ['boss@example.ua'], 'telegram' => []]]);
Db::set(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC])); Db::migrate();

$pass = 0; $fail = 0;
function ok(string $n, bool $c, $info = null): void { global $pass, $fail; echo ($c ? '  OK  ' : ' FAIL ') . $n . (!$c && $info !== null ? '  → ' . json_encode($info, JSON_UNESCAPED_UNICODE) : '') . "\n"; $c ? $pass++ : $fail++; }

/** Мини-браузер: держит cookie, шлёт X-CSRF, как sync.js. */
final class Browser {
  public array $jar = []; public string $ip;
  public function __construct(string $ip = '10.0.0.1') { $this->ip = $ip; }
  public function req(string $m, string $path, ?array $body = null, array $extraServer = [], bool $csrf = true, ?string $raw = null): Res {
    if (empty($this->jar['ts_csrf'])) { $r0 = Api::handle(new Req('GET', '/api/config', ['REMOTE_ADDR' => $this->ip], $this->jar)); $this->take($r0); }
    $server = $extraServer + ['REMOTE_ADDR' => $this->ip, 'HTTP_USER_AGENT' => 'test'];
    if ($csrf && $m !== 'GET') $server['HTTP_X_CSRF'] = $this->jar['ts_csrf'] ?? '';
    $res = Api::handle(new Req($m, $path, $server, $this->jar, $raw ?? ($body === null ? '' : json_encode($body))));
    $this->take($res); return $res;
  }
  private function take(Res $r): void { foreach ($r->cookies as [$n, $v, $o]) { if ($o['expires'] < time()) unset($this->jar[$n]); else $this->jar[$n] = $v; } }
}
function initData(string $token, array $user, ?int $authDate = null, bool $tamper = false): string {
  $p = ['auth_date' => (string)($authDate ?? time()), 'query_id' => 'AAH', 'user' => json_encode($user)];
  ksort($p); $dcs = implode("\n", array_map(fn($k) => "$k=" . $p[$k], array_keys($p)));
  $p['hash'] = hash_hmac('sha256', $dcs, hash_hmac('sha256', $token, 'WebAppData', true));
  if ($tamper) $p['user'] = json_encode(['id' => 999] + $user);
  return http_build_query($p);
}
function widget(string $token, array $u): array {
  $p = $u + ['auth_date' => (string)time()]; ksort($p);
  $dcs = implode("\n", array_map(fn($k) => "$k=" . $p[$k], array_keys($p)));
  $p['hash'] = hash_hmac('sha256', $dcs, hash('sha256', $token, true)); return $p;
}

echo "Подписи Telegram:\n";
$u = ['id' => 777001, 'first_name' => 'Микола', 'username' => 'reva_test', 'language_code' => 'uk'];
ok('Mini App: верная подпись принимается', Telegram::verifyWebApp(initData($TOKEN, $u), $TOKEN)['id'] === '777001');
foreach (['подменённый пользователь' => initData($TOKEN, $u, null, true), 'чужой токен' => initData('999:OTHER', $u), 'старше суток' => initData($TOKEN, $u, time() - 90000)] as $n => $d) {
  try { Telegram::verifyWebApp($d, $TOKEN); ok("Mini App: $n — отказ", false); } catch (HttpError $e) { ok("Mini App: $n — отказ ($e->err)", true); }
}
ok('Login Widget: верная подпись', Telegram::verifyWidget(widget($TOKEN, ['id' => '777001', 'first_name' => 'Микола', 'username' => 'reva_test']), $TOKEN)['username'] === 'reva_test');
try { $w = widget($TOKEN, ['id' => '777001', 'first_name' => 'Микола']); $w['id'] = '1'; Telegram::verifyWidget($w, $TOKEN); ok('Login Widget: подмена id — отказ', false); } catch (HttpError $e) { ok('Login Widget: подмена id — отказ', true); }

echo "\nВход по паролю и CSRF:\n";
$phone = new Browser('10.0.0.1');
$r = $phone->req('POST', '/api/auth/register', ['email' => 'a@b.ua', 'password' => 'short']);
ok('слабый пароль → 422', $r->status === 422 && $r->body['error'] === 'weak_password');
$r = $phone->req('POST', '/api/auth/register', ['email' => 'Reva@Example.ua', 'password' => 'correct horse 1'], [], false);
ok('без X-CSRF → 403', $r->status === 403 && $r->body['error'] === 'csrf');
$r = $phone->req('POST', '/api/auth/register', ['email' => 'Reva@Example.ua', 'password' => 'correct horse 1']);
ok('регистрация → сессия', $r->status === 200 && !empty($phone->jar['ts_sid']) && $r->body['user']['email'] === 'reva@example.ua');
$sidCookie = array_values(array_filter($r->cookies, fn($c) => $c[0] === 'ts_sid'))[0][2];
ok('cookie сессии: HttpOnly, Secure, SameSite=Lax', $sidCookie['httponly'] && $sidCookie['secure'] && $sidCookie['samesite'] === 'Lax');
ok('повторная регистрация того же email → 409', (new Browser('10.0.0.2'))->req('POST', '/api/auth/register', ['email' => 'reva@example.ua', 'password' => 'another pass 2'])->status === 409);

echo "\nСинхронизация двух устройств:\n";
$laptop = new Browser('10.0.0.3');
$r = $laptop->req('POST', '/api/auth/login', ['email' => 'reva@example.ua', 'password' => 'correct horse 1']);
ok('вход с другого устройства', $r->status === 200);
$s1 = ['readings' => [['id' => 'r1', 'createdAt' => '2026-11-10T08:00:00Z']], 'meter' => ['modelId' => 'sharky774'], 'updatedAt' => 1];
$r = $phone->req('PUT', '/api/state', ['state' => $s1, 'baseVersion' => 0]);
ok('телефон сохранил (версия 1)', $r->status === 200 && $r->body['version'] === 1);
$r = $laptop->req('GET', '/api/state');
ok('ноутбук видит данные телефона', $r->status === 200 && $r->body['state']->readings[0]->id === 'r1' && $r->body['version'] === 1);
$r = $laptop->req('PUT', '/api/state', ['state' => $s1 + ['x' => 1], 'baseVersion' => 0]);
ok('устаревшая версия → 409 с актуальными данными для слияния', $r->status === 409 && $r->body['version'] === 1 && isset($r->body['state']));
ok('без входа данные недоступны', (new Browser('10.0.0.9'))->req('GET', '/api/state')->status === 401);
// 150-а («Победа»: свой поставщик света сбрасывался после обновления): пустой {} — остаётся {}, не [] (иначе записанное в него JS терял)
$s0 = '{"state":{"readings":[],"places":[{"id":"pob","prov":{},"bill":{},"water":{"meters":[]}}],"updatedAt":2},"baseVersion":1}';
$r = $phone->req('PUT', '/api/state', null, [], true, $s0);
$g = json_encode($laptop->req('GET', '/api/state')->body['state'], JSON_UNESCAPED_UNICODE);
ok('пустой {} квартиры (prov, bill) возвращается {}, а не []', $r->status === 200 && str_contains($g, '"prov":{}') && str_contains($g, '"bill":{}') && str_contains($g, '"meters":[]'), $g);
$r = $laptop->req('PUT', '/api/state', null, [], true, '{"state":{"readings":[],"x":{}},"baseVersion":1}');
ok('409: в данных для слияния {} тоже остаётся {}', $r->status === 409 && str_contains(json_encode($r->body['state']), '"prov":{}'));
ok('данные без readings → 422', $phone->req('PUT', '/api/state', null, [], true, '{"state":{"places":[]},"baseVersion":2}')->status === 422);

echo "\nTelegram-вход и связывание:\n";
$tgPhone = new Browser('10.0.0.4');
$r = $tgPhone->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, $u)]);
ok('вход из бота (Mini App) создаёт аккаунт', $r->status === 200 && $r->body['user']['telegram']['username'] === 'reva_test' && !$r->body['user']['hasPassword']);
$tgUid = $r->body['user']['id'];
$r = (new Browser('10.0.0.5'))->req('POST', '/api/auth/telegram/widget', widget($TOKEN, ['id' => '777001', 'first_name' => 'Микола', 'username' => 'reva_test']));
ok('кнопка на сайте входит в ТОТ ЖЕ аккаунт', $r->status === 200 && $r->body['user']['id'] === $tgUid);
$r = $tgPhone->req('POST', '/api/auth/password', ['email' => 'tg@example.ua', 'password' => 'telegram pass 3']);
ok('аккаунту из Telegram добавлен email+пароль', $r->status === 200 && $r->body['user']['hasPassword'] && $r->body['user']['email'] === 'tg@example.ua');
$r = (new Browser('10.0.0.6'))->req('POST', '/api/auth/login', ['email' => 'tg@example.ua', 'password' => 'telegram pass 3']);
ok('…и теперь вход по паролю попадает в тот же аккаунт', $r->status === 200 && $r->body['user']['id'] === $tgUid);
$r = $phone->req('POST', '/api/auth/link-telegram', widget($TOKEN, ['id' => '777001', 'first_name' => 'Микола']));
ok('чужой Telegram к другому аккаунту не привязать → 409', $r->status === 409 && $r->body['error'] === 'telegram_linked_elsewhere');
$r = $phone->req('POST', '/api/auth/link-telegram', widget($TOKEN, ['id' => '555', 'first_name' => 'Інший']));
ok('свой Telegram к аккаунту с паролем привязывается', $r->status === 200 && $r->body['user']['telegram']['id'] === '555');

echo "\nЗащита от перебора и флуда:\n";
$att = new Browser('10.0.1.1'); $codes = [];
for ($i = 0; $i < 7; $i++) $codes[] = $att->req('POST', '/api/auth/login', ['email' => 'reva@example.ua', 'password' => 'wrong-' . $i])->status;
ok('после 5 неверных паролей аккаунт заблокирован (429)', $codes[4] === 401 && $codes[5] === 429, $codes);
ok('…даже с верным паролем, пока идёт блокировка', (new Browser('10.0.1.2'))->req('POST', '/api/auth/login', ['email' => 'reva@example.ua', 'password' => 'correct horse 1'])->status === 429);
$flood = new Browser('10.0.2.1'); $last = 0;
for ($i = 0; $i < 12; $i++) $last = $flood->req('POST', '/api/auth/login', ['email' => "x$i@e.ua", 'password' => 'whatever1'])->status;
ok('с одного IP не больше 10 попыток входа за 5 минут', $last === 429);
$r = Api::handle(new Req('GET', '/api/config', ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7']));
ok('за Cloudflare берём реальный IP из CF-Connecting-IP', Http::ip(['REMOTE_ADDR' => '172.68.10.20', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7']) === '203.0.113.7');
ok('…и от локального прокси (Caddy)', Http::ip(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7']) === '203.0.113.7');
ok('…но не верим этому заголовку от чужих адресов', Http::ip(['REMOTE_ADDR' => '198.51.100.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7']) === '198.51.100.1');
$big = str_repeat('x', 310 * 1024);
ok('слишком большой запрос → 413', Api::handle(new Req('PUT', '/api/state', ['REMOTE_ADDR' => '10.0.3.1'], [], $big))->status === 413);

echo "\nБот:\n";
$sent = null; Telegram::$send = function ($m, $p) use (&$sent) { $sent = [$m, $p]; return ['ok' => true]; };
$r = Api::handle(new Req('POST', '/api/bot/webhook', ['REMOTE_ADDR' => '149.154.167.1', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'nope'], [], '{}'));
ok('вебхук с неверным секретом → 403', $r->status === 403);
$upd = ['message' => ['chat' => ['id' => 42], 'from' => ['language_code' => 'ru'], 'text' => '/start']];
$r = Api::handle(new Req('POST', '/api/bot/webhook', ['REMOTE_ADDR' => '149.154.167.1', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'hook-secret'], [], json_encode($upd)));
ok('/start → кнопка web_app на сайт (русский пользователь — русский текст)', $r->status === 200 && $sent[0] === 'sendMessage' && $sent[1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] === 'https://teplo.example/' && str_contains($sent[1]['text'], 'Нажмите'));

echo "\nРаспознавание фото (сырое тело, синтетика):\n";
$img = imagecreatetruecolor(40, 20); ob_start(); imagepng($img); $png = ob_get_clean();
$up = function (Browser $b, string $body, string $type) { return $b->req('POST', '/api/recognize/upload', null, ['HTTP_CONTENT_TYPE' => $type], true, $body); };
ok('без входа фото не принимается', $up(new Browser('10.0.4.1'), $png, 'image/png')->status === 401);
$rb = new Browser('10.0.4.2'); $rb->req('POST', '/api/auth/register', ['email' => 'photo@example.ua', 'password' => 'photo pass 77']);
$r1 = $up($rb, $png, 'image/png'); $r2 = $up($rb, $png, 'image/png');
ok('PNG сырым телом → id', $r1->status === 200 && preg_match('/^[a-f0-9]{24}$/', $r1->body['id'] ?? ''));
ok('не картинка под видом image/png → 415', $up($rb, '<?php echo 1;', 'image/png')->status === 415);
$seen = null; Recognize::$call = function ($payload) use (&$seen) { $seen = $payload; return ['content' => [['type' => 'text', 'text' => 'Ось: {"meter":{"modelId":"sharky774","confidence":0.9},"photos":[{"index":0,"readings":[{"field":"energy","value":"14.100","confidence":0.97}]}]}']]]; };
$rr = $rb->req('POST', '/api/recognize/run', ['ids' => [$r1->body['id'], $r2->body['id']], 'offset' => 0, 'ctx' => ['expectedModel' => 'sharky774', 'prev' => ['energy' => 13.245], 'lang' => 'uk']]);
ok('распознавание: модель и поле из ответа', $rr->status === 200 && $rr->body['meter']['modelId'] === 'sharky774' && $rr->body['photos'][0]['readings'][0]['value'] === '14.100');
ok('в нейросеть ушли 2 фото и промпт сервера', count($seen['messages'][0]['content']) === 3 && str_contains(end($seen['messages'][0]['content'])['text'], 'SHARKY 774'));
$p1 = Db::one('SELECT * FROM photos WHERE id = ?', [$r1->body['id']]); $p2 = Db::one('SELECT * FROM photos WHERE id = ?', [$r2->body['id']]);
ok('фото сохранено на диске и в базе, результат записан', is_file(Recognize::path($p1)) && $p1['status'] === 'recognized' && str_contains($p1['result'], '14.100'));
ok('фото, о котором нейросеть промолчала, — проблема по-русски', $p2['status'] === 'failed' && str_contains((string)$p2['problem'], 'ничего не сказала'));
$r3l = $up($rb, $png, 'image/png'); $r4l = $up($rb, $png, 'image/png');
$rl = $rb->req('POST', '/api/recognize/local', ['ids' => [$r3l->body['id'], $r4l->body['id']], 'results' => [
  ['photo' => ['index' => 0, 'kind' => 'screen', 'readings' => [['field' => 'energy', 'value' => '15.482', 'unit' => 'Gcal', 'confidence' => 0.9]], 'quality' => 'ok', 'meterType' => 'heat'], 'ms' => 1200, 'ocr' => [['t' => '00015.482', 's' => 0.93, 'h' => 66]]],
  ['photo' => ['index' => 1, 'kind' => 'other', 'readings' => [], 'quality' => 'ok', 'meterType' => 'water'], 'ms' => 900]]]);
$pl3 = Db::one('SELECT * FROM photos WHERE id = ?', [$r3l->body['id']]); $pl4 = Db::one('SELECT * FROM photos WHERE id = ?', [$r4l->body['id']]);
ok('распознано в браузере → результат и текст распознавателя в аналитике', $rl->status === 200 && $rl->body['saved'] === 2 && $pl3['status'] === 'recognized' && $pl3['problem'] === null
  && json_decode($pl3['result'], true)['engine'] === 'local' && json_decode($pl3['result'], true)['ocr'][0]['t'] === '00015.482');
ok('…фото водомера — причина «счётчик воды, а не тепла»', str_contains((string)$pl4['problem'], 'воды, а не тепла'));
// вода «з фото»: итог по водомерам и окна барабанов — тоже в аналитику, с причинами по-русски
$r5l = $up($rb, $png, 'image/png'); $r6l = $up($rb, $png, 'image/png');
$rw = $rb->req('POST', '/api/recognize/local', ['ids' => [$r5l->body['id'], $r6l->body['id']], 'results' => [
  ['photo' => ['index' => 0, 'kind' => 'water', 'meterType' => 'water', 'readings' => [['field' => 'water_hot', 'meter' => 'h1', 'value' => 502, 'partial' => null, 'half' => false, 'guess' => true, 'lead' => false]]], 'ms' => 6800,
    'drums' => [['text' => '00502', 'red' => '310', 'score' => 0.6, 'votes' => 1, 'tint' => 'red', 'shifted' => [['i' => 2, 'd' => 5]]]]],
  ['photo' => ['index' => 1, 'kind' => 'water', 'meterType' => 'water', 'readings' => [['field' => 'water_cold', 'meter' => 'c1', 'value' => null, 'partial' => '0023?', 'half' => true]]], 'ms' => 5000]]]);
$pl5 = Db::one('SELECT * FROM photos WHERE id = ?', [$r5l->body['id']]); $pl6 = Db::one('SELECT * FROM photos WHERE id = ?', [$r6l->body['id']]);
ok('вода з фото → в аналитике: водомер, окно барабана; «наугад» — замечание, не «счётчик воды, а не тепла»', $rw->status === 200 && $pl5['status'] === 'recognized'
  && json_decode($pl5['result'], true)['drums'][0]['text'] === '00502' && str_contains((string)$pl5['problem'], 'наугад') && !str_contains((string)$pl5['problem'], 'не тепла'));
ok('…ролик между цифрами не узнан — «0023?», человек допишет', str_contains((string)$pl6['problem'], 'холодная вода: ролик между цифрами не узнан («0023?»)'));
ok('чужие фото так не перезаписать', (new Browser('10.0.4.9'))->req('POST', '/api/recognize/local', ['ids' => [$r3l->body['id']], 'results' => []])->status === 401);
// 101-а: «Гость 1KYW» — фото без входа не доходили до /admin. Теперь с id браузера из аналитики (X-Vid, лише за згодою) — копія й підсумок під «Гость XXXX»
$gb = new Browser('10.0.4.11'); $gv = 'guestvid1kyw0001'; $gx = ['HTTP_CONTENT_TYPE' => 'image/png', 'HTTP_X_VID' => $gv];
$g1 = $gb->req('POST', '/api/recognize/upload', null, $gx, true, $png);
$gl = $gb->req('POST', '/api/recognize/local', ['ids' => [$g1->body['id'] ?? ''], 'results' => [['photo' => ['index' => 0, 'kind' => 'screen', 'readings' => [], 'quality' => 'blur', 'meterType' => 'heat'], 'ms' => 700]]], ['HTTP_X_VID' => $gv]);
$gp = Db::one('SELECT * FROM photos WHERE id = ?', [$g1->body['id'] ?? '']);
$gs = $gb->req('POST', '/api/recognize/local', ['ids' => [$g1->body['id'] ?? ''], 'results' => []], ['HTTP_X_VID' => 'otherguest0002']);
$gr = $gb->req('POST', '/api/recognize/report', ['ids' => [$g1->body['id'] ?? ''], 'missing' => ['energy']], ['HTTP_X_VID' => $gv]);
ok('101-а: без входа, але з id браузера (згода на аналітику) — копія фото й підсумок у /admin; чужий браузер не перепише; підсумок — у recog_reports з vid',
  $g1->status === 200 && $gp && (int)$gp['user_id'] === 0 && $gp['vid'] === $gv && is_file(Recognize::path($gp)) && $gl->status === 200 && ($gl->body['saved'] ?? 0) === 1
  && str_contains((string)Db::one('SELECT problem FROM photos WHERE id = ?', [$gp['id']])['problem'], 'показаний не найдено') && ($gs->body['saved'] ?? -1) === 0
  && $gr->status === 200 && Db::one('SELECT vid FROM recog_reports ORDER BY id DESC')['vid'] === $gv
  && $up(new Browser('10.0.4.12'), $png, 'image/png')->status === 401 && $gb->req('POST', '/api/recognize/upload', null, ['HTTP_CONTENT_TYPE' => 'image/png', 'HTTP_X_VID' => 'short'], true, $png)->status === 401,
  [$g1->status, $g1->body, $gp, $gl->body, $gs->body, $gr->status]);
Recognize::$call = function () { throw new HttpError(504, 'timeout', ['human' => 'Нейросеть не ответила за 26 с']); };
ok('таймаут нейросети → 504 клиенту', $rb->req('POST', '/api/recognize/run', ['ids' => [$r1->body['id']]])->status === 504);
ok('…и причина в журнале человеческим языком', str_contains(Db::one("SELECT text FROM recog_reports WHERE kind = 'run_error' ORDER BY id DESC")['text'], 'не ответила'));
Recognize::$call = null; Cfg::set(['anthropic_api_key' => null] + ['admins' => ['emails' => ['boss@example.ua']], 'limits' => ['ip_all' => [1000, 60], 'login_ip' => [10, 300], 'login_fail_acc' => [5, 900], 'register_ip' => [50, 3600], 'telegram_ip' => [30, 300], 'state_user' => [60, 60], 'recog_upload' => [120, 3600], 'recog_run' => [40, 86400], 'feedback_ip' => [3, 3600]]]);
$r3 = $up($rb, $png, 'image/png');
ok('без ключа: фото принимается (тестовый режим)', $r3->status === 200);
$rr = $rb->req('POST', '/api/recognize/run', ['ids' => [$r3->body['id']]]);
ok('без ключа: 503 recognition_off, причина записана в фото', $rr->status === 503 && str_contains((string)Db::one('SELECT problem FROM photos WHERE id = ?', [$r3->body['id']])['problem'], 'не задан ключ API'));
$rr = $rb->req('POST', '/api/recognize/report', ['ids' => [$r1->body['id']], 'missing' => ['flow'], 'corrections' => [['field' => 'energy', 'recognized' => '14.100', 'final' => '14.160']]]);
ok('итог распознавания — по-русски: что не найдено и что исправил человек', $rr->status === 200 && str_contains($t = Db::one("SELECT text FROM recog_reports WHERE kind = 'summary' ORDER BY id DESC")['text'], 'расход') && str_contains($t, '14.160'));
ok('больше 3 фото за запрос → 422', $rb->req('POST', '/api/recognize/run', ['ids' => array_fill(0, 4, str_repeat('a', 24))])->status === 422);

echo "\nОтзывы и аналитика:\n";
$anon = new Browser('10.0.5.1');
ok('отзыв без входа принимается со страницей', $anon->req('POST', '/api/feedback', ['text' => 'Не понял шаг 3', 'page' => '#step-3', 'screen' => 'S05', 'contact' => '@someone'])->status === 200
  && Db::one('SELECT page, screen FROM feedback ORDER BY id DESC')['page'] === '#step-3');
ok('пустой отзыв → 422', $anon->req('POST', '/api/feedback', ['text' => ' '])->status === 422);
// 90-та: як відповісти — ім'я, e-mail, Telegram (t.me/… → @…) складаються в contact
$anon->req('POST', '/api/feedback', ['text' => 'два', 'name' => 'Олена', 'email' => 'olena@example.ua', 'tg' => 'https://t.me/olena_k']);
ok('90-та: відгук з ім\'ям, e-mail і Telegram → contact «Олена · olena@example.ua · @olena_k»', Db::one('SELECT contact FROM feedback ORDER BY id DESC')['contact'] === 'Олена · olena@example.ua · @olena_k', Db::one('SELECT contact FROM feedback ORDER BY id DESC'));
$anon->req('POST', '/api/feedback', ['text' => 'три']);
ok('лимит отзывов с одного IP → 429', $anon->req('POST', '/api/feedback', ['text' => 'четыре'])->status === 429);
ok('аналитика без входа → 401', $anon->req('GET', '/api/admin/overview')->status === 401);
ok('аналитика обычному пользователю → 403', $rb->req('GET', '/api/admin/users')->status === 403 && $rb->req('GET', '/api/admin/me')->body['admin'] === false);
$boss = new Browser('10.0.5.2'); $boss->req('POST', '/api/auth/register', ['email' => 'Boss@example.ua', 'password' => 'boss pass 123']);
$ov = $boss->req('GET', '/api/admin/overview');
ok('админ: сводка', $ov->status === 200 && $ov->body['feedback'] === 3 && $ov->body['photos'] >= 3 && $ov->body['photosFailed'] >= 2);
$us = $boss->req('GET', '/api/admin/users', null, ['QUERY_STRING' => 'q=photo@']);
ok('админ: поиск пользователя по email', $us->status === 200 && count($us->body['users']) === 1 && (int)$us->body['users'][0]['photos'] === 7);
$ud = $boss->req('GET', '/api/admin/user', null, ['QUERY_STRING' => 'id=' . $us->body['users'][0]['id']]);
ok('админ: карточка пользователя с фото и журналом', $ud->status === 200 && count($ud->body['photos']) === 7 && count($ud->body['reports']) >= 2);
// с чего работают: отметки браузеров → сводка в /admin
$anon->req('POST', '/api/visit', ['vid' => 'abc12345phone', 'device' => 'mobile', 'os' => 'iOS', 'tg' => true, 'sw' => 390]);
$anon->req('POST', '/api/visit', ['vid' => 'abc12345phone', 'device' => 'mobile', 'os' => 'iOS', 'tg' => true, 'sw' => 390]);
$boss->req('POST', '/api/visit', ['vid' => 'boss1234desk', 'device' => 'desktop', 'os' => 'macOS', 'sw' => 1512]);
$pad = new Browser('10.0.5.9'); $pad->req('POST', '/api/visit', ['vid' => 'pad12345', 'device' => 'tablet', 'os' => 'Android', 'sw' => 800]);
$anon->req('POST', '/api/visit', ['vid' => 'junk12345', 'device' => 'фигня', 'os' => 'x']);   // чужие значения → по User-Agent ('test' → компьютер, other)
ok('разбор User-Agent: Android без Mobile — планшет, Android Mobile — телефон, iPhone — телефон iOS', Visits::guess('Mozilla/5.0 (Linux; Android 13; SM-X200) Safari/537.36') === ['device' => 'tablet', 'os' => 'Android']
  && Visits::guess('Mozilla/5.0 (Linux; Android 14; Pixel 8) Mobile Safari/537.36')['device'] === 'mobile' && Visits::guess('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)') === ['device' => 'mobile', 'os' => 'iOS']);
ok('отметка без vid → 400', $anon->req('POST', '/api/visit', ['vid' => '1'])->status === 400);
// 120-а: звідки заходять — країна/регіон/місто з заголовків Cloudflare, по днях; без IP
$gk = new Browser('10.0.5.21'); $gk->req('POST', '/api/visit', ['vid' => 'geokh123', 'device' => 'mobile', 'os' => 'Android'], ['HTTP_CF_IPCOUNTRY' => 'UA', 'HTTP_CF_REGION' => 'Kharkivska oblast', 'HTTP_CF_IPCITY' => 'Kharkiv']);
$gp = new Browser('10.0.5.22'); $gp->req('POST', '/api/visit', ['vid' => 'geopl123', 'device' => 'desktop', 'os' => 'Windows'], ['HTTP_CF_IPCOUNTRY' => 'PL']);
$gx = new Browser('10.0.5.23'); $gx->req('POST', '/api/visit', ['vid' => 'geoxx123', 'device' => 'desktop', 'os' => 'Windows'], ['HTTP_CF_IPCOUNTRY' => 'T1', 'HTTP_CF_IPCITY' => '<script>']);
$vg = $boss->req('GET', '/api/admin/visitgeo', null, ['QUERY_STRING' => 'days=7&all=1'])->body;
$vgc = array_column($vg['countries'] ?? [], 'n', 'cc'); $vkh = array_values(array_filter($vg['cities'] ?? [], fn($x) => ($x['city'] ?? '') === 'Kharkiv'));
ok('звідки заходять: UA — Харків (Kharkivska oblast), PL — без міста, Tor (T1) — «невідомо», місто без <script>; по днях; IP не зберігаємо',
  ($vgc['UA'] ?? 0) >= 1 && ($vgc['PL'] ?? 0) >= 1 && ($vgc['??'] ?? 0) >= 1 && ($vkh[0]['region'] ?? '') === 'Kharkivska oblast' && $vg['withCity'] >= 1 && !empty($vg['byDay'][0]['places'])
  && !str_contains(json_encode($vg), '<script') && !str_contains(json_encode($vg), '10.0.5.2'), $vg);
Db::q("DELETE FROM visits WHERE vid IN ('geokh123', 'geopl123', 'geoxx123')");   // дальше — свої перевірки пристроїв без цих трьох
$dv = $boss->req('GET', '/api/admin/devices', null, ['QUERY_STRING' => 'days=30&all=1']);
ok('устройства: телефон 1 браузер / 2 открытия, компьютер вошедший, неизвестное → по UA (Android без Mobile = планшет)', $dv->status === 200
  && $dv->body['device']['mobile']['v'] === 1 && $dv->body['device']['mobile']['h'] === 2 && $dv->body['device']['desktop']['u'] === 1
  && $dv->body['device']['tablet']['v'] === 1 && $dv->body['device']['desktop']['v'] === 2 && isset($dv->body['os']['other']) && $dv->body['tg']['tg']['v'] === 1 && $dv->body['tg']['web']['v'] === 3 && $dv->body['width']['360–430'] === 1, $dv->body);
ok('устройства — только админу', $anon->req('GET', '/api/admin/devices')->status === 401);
// отклик (03.11.2026): без входа — открыл, клацал, добавил счётчик, внёс показания; act-пинг не считается новым открытием
$anon->req('POST', '/api/visit', ['vid' => 'abc12345phone', 'device' => 'mobile', 'os' => 'iOS', 'act' => 1, 'stage' => 1, 'meters' => 0, 'recs' => 0]);
$anon->req('POST', '/api/visit', ['vid' => 'abc12345phone', 'device' => 'mobile', 'os' => 'iOS', 'act' => 1, 'stage' => 3, 'meters' => 2, 'recs' => 1]);
$anon->req('POST', '/api/visit', ['vid' => 'abc12345phone', 'device' => 'mobile', 'os' => 'iOS', 'act' => 1, 'stage' => 1, 'meters' => 1, 'recs' => 0]);   // меньше — не убавляет
$pad->req('POST', '/api/visit', ['vid' => 'pad12345', 'device' => 'tablet', 'os' => 'Android', 'act' => 1, 'stage' => 1]);
$vr = Db::one("SELECT hits, stage, meters, recs FROM visits WHERE vid = 'abc12345phone'");
ok('отклик: этап и числа — максимум за день, act-пинг не добавляет открытий', (int)$vr['hits'] === 2 && (int)$vr['stage'] === 3 && (int)$vr['meters'] === 2 && (int)$vr['recs'] === 1, $vr);
$da = $boss->req('GET', '/api/admin/devices', null, ['QUERY_STRING' => 'days=7&all=1'])->body; $today = Visits::day(); $ta = $da['act'][$today] ?? [];
ok('отклик по дням: открыли 4, клацали 2, внесли показания 1 (без входа 1), вошёл 1', ($ta['v'] ?? 0) === 4 && $ta['s1'] === 2 && $ta['s3'] === 1 && $ta['anon3'] === 1 && $ta['u'] === 1 && $da['actSum']['s3'] === 1 && $da['actSum']['new'] === 4, [$ta, $da['actSum'] ?? null]);
$dx = $boss->req('GET', '/api/admin/devices', null, ['QUERY_STRING' => 'days=7'])->body; $tx = $dx['act'][$today] ?? [];
ok('статистика без своих: браузер, где входил админ, не считается (открыли 3, вошёл 0); ?all=1 — все', ($tx['v'] ?? 0) === 3 && ($tx['u'] ?? -1) === 0 && $dx['device']['desktop']['v'] === 1, [$tx, $dx['device'] ?? null]);
// журнал действий: пачка событий → сеансы в /admin (свои и тест скрыты), лента сеанса, пометки, чистка
$je = fn(Browser $b, string $vid, string $sid, array $ev, array $srv = []) => $b->req('POST', '/api/events', ['vid' => $vid, 'sid' => $sid, 'now' => 10000, 'ev' => $ev], $srv);
$j1 = $je($anon, 'abc12345phone', 'sessA1', [['t' => 1000, 'n' => 'open', 's' => 'home', 'p' => ['tg' => 1, 'w' => 390]], ['t' => 2000, 'n' => 'tap', 's' => 'home', 'p' => ['a' => 'wadd', 'x' => 'Додати лічильник']],
  ['t' => 3000, 'n' => 'field', 's' => 'wnew', 'p' => ['f' => 'wn-c1', 'v' => 1, 'ok' => 0]], ['t' => 4000, 'n' => 'alert', 's' => 'wnew', 'p' => ['m' => 'Показання менше за попередні']],
  ['t' => 5000, 'n' => 'saved', 's' => 'wnew', 'p' => ['m' => 1, 'li' => 0]], ['t' => 6000, 'n' => 'ocr', 's' => 'wnew', 'p' => ['ok' => 0, 'ms' => 2100]], ['t' => 7000, 'n' => 'api_error', 's' => 'wnew', 'p' => ['p' => '/vk/cab/check', 'c' => 422]],
  ['t' => 7500, 'n' => 'BAD name!', 's' => 'x'], ['t' => 8000, 'n' => 'tap', 's' => 'home', 'p' => ['x' => str_repeat('я', 300), 'nested' => ['a' => 1]]]]);
ok('журнал: пачка событий принята (кривое имя пропущено), без vid/sid — 400', $j1->status === 200 && $j1->body['n'] === 8 && $je($anon, '1', 'sessA1', [])->status === 400 && $je($anon, 'abc12345phone', '1', [])->status === 400, $j1->body);
$je($boss, 'boss1234desk', 'sessB1', [['t' => 9000, 'n' => 'screen', 's' => 'home']]);
$je($pad, 'pad12345', 'sessP1', [['t' => 9000, 'n' => 'screen', 's' => 'home']], ['HTTP_USER_AGENT' => 'Mozilla/5.0 HeadlessChrome/153.0']);
ok('журнал: браузер админа помечен «это я» сам, Headless — «тест»', (Db::one("SELECT tag FROM vid_tags WHERE vid = 'boss1234desk'")['tag'] ?? '') === 'me' && (Db::one("SELECT tag FROM vid_tags WHERE vid = 'pad12345'")['tag'] ?? '') === 'test');
$js = $boss->req('GET', '/api/admin/journal', null, ['QUERY_STRING' => 'days=7'])->body; $jall = $boss->req('GET', '/api/admin/journal', null, ['QUERY_STRING' => 'days=7&all=1'])->body;
$sa = array_values(array_filter($js['sessions'] ?? [], fn($x) => $x['sid'] === 'sessA1'))[0] ?? null;
ok('журнал в /admin: сеансы людей (свои и тест скрыты — 2), итог сеанса (ошибки, сообщения, сохранения), шаги', count($js['sessions'] ?? []) === 1 && $js['hidden'] === 2 && count($jall['sessions']) === 3
  && $sa && $sa['n'] === 8 && $sa['errs'] === 1 && $sa['saves'] === 1 && str_starts_with($sa['label'], 'Гость ') && $js['funnel']['meter'] === 1 && $js['funnel']['photoFail'] === 1 && $js['funnel']['errors'] === 1 && $js['funnel']['opened'] === 1, $js);
// 151-а (власник: «хто новий, а хто повернувся»): той самий браузер заходив 3 дні тому — сеанс «вернувся, 2-й день», у підсумку — повернулися 1, нових 0
$sa0 = $sa;
ok('журнал: без раніших заходів — «новий» (1-й день), у підсумку людей нових 1', ($sa0['ret']['n'] ?? 0) === 1 && ($js['people']['new'] ?? -1) === 1 && ($js['people']['ret'] ?? -1) === 0, [$sa0['ret'] ?? null, $js['people'] ?? null]);
$d3 = Visits::day(time() - 3 * 86400);
Db::q('INSERT INTO visits (day, vid, user_id, device, os, tg, pwa, sw, hits, first_at, last_at, stage, meters, recs) VALUES (?, ?, NULL, ?, ?, 0, 0, 390, 1, ?, ?, 1, 0, 0)', [$d3, 'abc12345phone', 'mobile', 'iOS', Http::iso(), Http::iso()]);
$jr = $boss->req('GET', '/api/admin/journal', null, ['QUERY_STRING' => 'days=7'])->body; $sr = array_values(array_filter($jr['sessions'] ?? [], fn($x) => $x['sid'] === 'sessA1'))[0] ?? [];
ok('журнал: заходив 3 дні тому — «вернувся», 2-й день, впершe — тоді, проміжок 3 дні; людей: новий 1 (вперше — у цьому тижні), повернувся 1', ($sr['ret']['n'] ?? 0) === 2 && ($sr['ret']['first'] ?? '') === $d3 && ($sr['ret']['gap'] ?? 0) === 3
  && ($jr['people']['new'] ?? -1) === 1 && ($jr['people']['ret'] ?? -1) === 1, [$sr['ret'] ?? null, $jr['people'] ?? null]);
$dr = $boss->req('GET', '/api/admin/devices', null, ['QUERY_STRING' => 'days=7&all=1'])->body;
ok('відгук по днях: сьогодні «повернулися» 1 (телефон заходив раніше), «впершe» на 1 менше', (($dr['act'][$today]['ret'] ?? 0) === 1) && ($dr['act'][$today]['new'] ?? 0) === ($ta['new'] ?? 0) - 1 && ($dr['actSum']['ret'] ?? 0) >= 1, [$dr['act'][$today] ?? null, $ta]);
Db::q('DELETE FROM visits WHERE day = ? AND vid = ?', [$d3, 'abc12345phone']);
$jt = $boss->req('GET', '/api/admin/journal/session', null, ['QUERY_STRING' => 'vid=abc12345phone&sid=sessA1'])->body; $ev = $jt['events'] ?? [];
ok('лента сеанса: по порядку, длинный текст обрезан (120), вложенные поля отброшены', count($ev) === 8 && $ev[0]['n'] === 'open' && $ev[3]['p']['m'] === 'Показання менше за попередні' && mb_strlen($ev[7]['p']['x']) === 120 && !isset($ev[7]['p']['nested']) && $ev[0]['at'] <= $ev[7]['at'], $ev[7] ?? $jt);
$jb = $boss->req('GET', '/api/admin/journal/session', null, ['QUERY_STRING' => 'vid=boss1234desk&sid=sessB1'])->body;
ok('лента сеансу (127-а): увійшов — у заголовку email, без входу — user null («Гость …»)', !empty($jb['user']['email']) && array_key_exists('user', $jt) && $jt['user'] === null && str_starts_with($jt['label'] ?? '', 'Гость '), [$jb['user'] ?? null, $jt['user'] ?? 'нема']);
$boss->req('POST', '/api/admin/journal/tag', ['vid' => 'abc12345phone', 'tag' => 'test']);
$jsx = $boss->req('GET', '/api/admin/journal', null, ['QUERY_STRING' => 'days=7'])->body;
$boss->req('POST', '/api/admin/journal/tag', ['vid' => 'abc12345phone', 'tag' => '']);
ok('пометка вручную: «тест» — сеанс скрыт; снять — снова виден; журнал — только админу', count($jsx['sessions']) === 0 && count($boss->req('GET', '/api/admin/journal', null, ['QUERY_STRING' => 'days=7'])->body['sessions']) === 1
  && $anon->req('GET', '/api/admin/journal')->status === 401 && $boss->req('POST', '/api/admin/journal/tag', ['vid' => 'abc12345phone', 'tag' => 'zzz'])->status === 400);
Db::q("UPDATE events SET day = '2020-01-01' WHERE sid = 'sessB1'");
ok('чистка журнала: старше 60 дней — удалено', Journal::cleanup() === 1 && !Db::one("SELECT 1 AS x FROM events WHERE sid = 'sessB1'"));
$bid = Db::one("SELECT id FROM users WHERE email = 'boss@example.ua'")['id'];
$bu = $boss->req('GET', '/api/admin/user', null, ['QUERY_STRING' => 'id=' . $bid]);
ok('карточка человека: его устройства', $bu->status === 200 && count($bu->body['devices']) === 1 && $bu->body['devices'][0]['device'] === 'desktop', $bu->body['devices'] ?? null);
$ph = $boss->req('GET', '/api/admin/photos', null, ['QUERY_STRING' => 'filter=problems']);
ok('админ: фото с проблемами', $ph->status === 200 && count($ph->body['photos']) >= 2);
$gph = array_values(array_filter($ph->body['photos'] ?? [], fn($x) => ($x['vid'] ?? '') === 'guestvid1kyw0001'));
$grp = array_values(array_filter($boss->req('GET', '/api/admin/reports')->body['reports'] ?? [], fn($x) => ($x['vid'] ?? '') === 'guestvid1kyw0001'));
ok('101-а: фото й підсумок без входу — в /admin з підписом «Гость XXXX», як у журналі', count($gph) === 1 && $gph[0]['guest'] === Journal::label('guestvid1kyw0001') && $gph[0]['exists']
  && count($grp) === 1 && $grp[0]['guest'] === Journal::label('guestvid1kyw0001'), [$gph, $grp]);
$pf = $boss->req('GET', '/api/admin/photo', null, ['QUERY_STRING' => 'id=' . $r1->body['id']]);
ok('админ: байты фото отдаются через PHP', $pf->status === 200 && $pf->file['mime'] === 'image/png' && is_file($pf->file['path']));
ok('чужому — фото не отдаётся', $rb->req('GET', '/api/admin/photo', null, ['QUERY_STRING' => 'id=' . $r1->body['id']])->status === 403);
$fid = (int)Db::one('SELECT id FROM feedback ORDER BY id LIMIT 1')['id'];
ok('админ: отметить отзыв обработанным', $boss->req('POST', '/api/admin/feedback', ['id' => $fid, 'status' => 'done'])->status === 200 && Db::one('SELECT status FROM feedback WHERE id = ?', [$fid])['status'] === 'done');
Db::q('UPDATE photos SET created_at = ? WHERE id = ?', [gmdate('c', time() - 100 * 86400), $r1->body['id']]);
ok('очистка: фото старше 90 дней удаляются', Admin::cleanup() === 1 && !is_file(Recognize::path($p1)));

echo "\nФото в записях истории:\n";
$id2 = $r2->body['id'];
$g = $rb->req('GET', '/api/photo', null, ['QUERY_STRING' => 'id=' . $id2]);
ok('хозяину фото записи отдаётся байтами', $g->status === 200 && $g->file['mime'] === 'image/png' && is_file($g->file['path']));
ok('чужому — 404 (не 403: не выдаём, что фото есть)', $boss->req('GET', '/api/photo', null, ['QUERY_STRING' => 'id=' . $id2])->status === 404);
ok('без входа — 401', (new Browser('10.0.4.9'))->req('GET', '/api/photo', null, ['QUERY_STRING' => 'id=' . $id2])->status === 401);
$k = $rb->req('POST', '/api/photo/keep', ['ids' => [$id2, 'zz', str_repeat('a', 24)], 'keep' => true]);
ok('keep: хранить фото записи (чужие/кривые id пропускаются)', $k->status === 200 && $k->body['n'] === 1 && (int)Db::one('SELECT kept FROM photos WHERE id = ?', [$id2])['kept'] === 1);
ok('keep: чужое фото пометить нельзя', $boss->req('POST', '/api/photo/keep', ['ids' => [$id2], 'keep' => false])->body['n'] === 0);
Db::q('UPDATE photos SET created_at = ? WHERE id = ?', [gmdate('c', time() - 100 * 86400), $id2]);
ok('очистка не трогает фото записей истории', Admin::cleanup() === 0 && is_file(Recognize::path(Db::one('SELECT * FROM photos WHERE id = ?', [$id2]))));
$rb->req('POST', '/api/photo/keep', ['ids' => [$id2], 'keep' => false]);
$p2 = Db::one('SELECT * FROM photos WHERE id = ?', [$id2]);
ok('запись удалили (keep=false) — фото снова уходит по сроку', Admin::cleanup() === 1 && !is_file(Recognize::path($p2)));

echo "\nНастройки из /admin (ключ API, бот):\n";
$calls = []; $goodKey = 'sk-ant-api03-' . str_repeat('x', 40);
Recognize::$check = function ($key, $payload) use ($goodKey) { if ($key !== $goodKey) throw new HttpError(503, 'recognition_off', ['human' => 'Ключ API отклонён (HTTP 401)']); return ['ok' => true, 'model' => $payload['model']]; };
Telegram::$send = function ($m, $p, $tok = null) use (&$calls) { $calls[] = [$m, $tok];
  if ($m === 'getMe') return $tok === '1234567890:AAbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' ? ['ok' => true, 'result' => ['username' => 'TeploNewBot']] : ['ok' => false, 'description' => 'Unauthorized'];
  if ($m === 'getWebhookInfo') return ['ok' => true, 'result' => ['url' => 'https://teplo.example/api/bot/webhook']]; return ['ok' => true]; };
ok('настройки: обычному пользователю → 403', $rb->req('GET', '/api/admin/settings')->status === 403 && $rb->req('POST', '/api/admin/settings/anthropic', ['key' => $goodKey])->status === 403);
$st = $boss->req('GET', '/api/admin/settings');
ok('настройки: ключа нет — распознавание выключено', $st->status === 200 && $st->body['anthropic']['key'] === '' && $st->body['anthropic']['model'] === 'claude-sonnet-5-5');
$r = $boss->req('POST', '/api/admin/settings/anthropic', ['key' => 'sk-ant-api03-' . str_repeat('y', 40)]);
ok('ключ, который API отклонил, не сохраняется', $r->status === 422 && $r->body['error'] === 'key_check_failed' && !Cfg::get('anthropic_api_key'));
ok('мусор вместо ключа → 422', $boss->req('POST', '/api/admin/settings/anthropic', ['key' => 'hello world'])->body['error'] === 'bad_key');
$r = $boss->req('POST', '/api/admin/settings/anthropic', ['key' => $goodKey]);
ok('верный ключ сохраняется, наружу — только маска', $r->status === 200 && Cfg::get('anthropic_api_key') === $goodKey && $r->body['settings']['anthropic']['source'] === 'admin'
  && !str_contains(json_encode($r->body), $goodKey) && is_file(Cfg::settingsFile()) && (fileperms(Cfg::settingsFile()) & 0077) === 0);
Cfg::set(['admins' => ['emails' => ['boss@example.ua']], 'app_url' => 'https://teplo.example/']);
ok('ключ переживает перезапуск (читается из файла)', Cfg::get('anthropic_api_key') === $goodKey && $boss->req('GET', '/api/config')->body['recognition'] === true);
ok('сменить модель без повторного ввода ключа', $boss->req('POST', '/api/admin/settings/anthropic', ['model' => 'claude-opus-5-5'])->status === 200 && Cfg::get('anthropic_model') === 'claude-opus-5-5');
$r = $boss->req('POST', '/api/admin/settings/telegram', ['token' => '1234567890:AAzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz']);
ok('чужой токен бота не сохраняется', $r->status === 422 && $r->body['error'] === 'token_rejected' && !Cfg::get('bot_token'));
$calls = [];
$r = $boss->req('POST', '/api/admin/settings/telegram', ['token' => '1234567890:AAbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb']);
$sec = (string)Cfg::get('webhook_secret');
ok('бот подключается: имя из getMe, секрет придуман, вебхук поставлен', $r->status === 200 && $r->body['bot'] === 'TeploNewBot' && Cfg::get('bot_username') === 'TeploNewBot' && strlen($sec) === 48
  && in_array('setWebhook', array_column($calls, 0), true) && in_array('setChatMenuButton', array_column($calls, 0), true));
ok('после подключения вебхук принимает секрет', $anon->req('POST', '/api/bot/webhook', ['message' => ['chat' => ['id' => 5], 'from' => ['language_code' => 'uk']]], ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $sec])->status === 200);
ok('отключить бота и удалить ключ', $boss->req('POST', '/api/admin/settings/telegram', ['clear' => 1])->status === 200 && !Cfg::get('bot_token')
  && $boss->req('POST', '/api/admin/settings/anthropic', ['clear' => 1])->status === 200 && !Cfg::get('anthropic_api_key'));
Recognize::$check = null; Telegram::$send = null;

echo "\nПривязка Telegram через бота:\n";
Cfg::set(['admins' => ['emails' => ['boss@example.ua']], 'app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'bot_username' => 'TeploTestBot', 'webhook_secret' => 'hook-secret',
  'limits' => ['ip_all' => [1000, 60], 'tgcode_u' => [10, 3600], 'tgcode_bad' => [300, 3600], 'login_ip' => [10, 300], 'login_fail_acc' => [5, 900], 'register_ip' => [50, 3600], 'telegram_ip' => [30, 300], 'state_user' => [60, 60], 'recog_upload' => [120, 3600], 'recog_run' => [40, 86400], 'feedback_ip' => [3, 3600]]]);
$sent = []; Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
$lb = new Browser('10.0.9.1'); $lb->req('POST', '/api/auth/register', ['email' => 'link@example.ua', 'password' => 'link pass 123']);
$lk = $lb->req('POST', '/api/auth/link-bot');
ok('ссылка на бота с одноразовым токеном', $lk->status === 200 && preg_match('~^https://t\.me/[^?]+\?start=link_([a-f0-9]{32})$~', $lk->body['url'], $mm));
$from = ['id' => 555777, 'username' => 'linker', 'language_code' => 'uk'];
$hook = fn($text) => $anon->req('POST', '/api/bot/webhook', ['message' => ['chat' => ['id' => 555777], 'from' => $from, 'text' => $text]], ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => (string)Cfg::get('webhook_secret')]);
$hook('/start link_' . $mm[1]);
$linkedTo = Db::one("SELECT user_id FROM user_identities WHERE type = 'telegram' AND external_id = '555777'");
ok('«Старт» в боте → Telegram привязан к этому аккаунту, бот ответил', $linkedTo && (int)$linkedTo['user_id'] === (int)$lb->req('GET', '/api/me')->body['user']['id'] && str_contains(end($sent)[1]['text'], 'прив’язано'));
$hook('/start link_' . $mm[1]);
ok('повторно та же ссылка не работает', str_contains(end($sent)[1]['text'], 'застаріло'));

echo "\n190-я: «Зберегти через Telegram» — вхід у браузері через бота:\n";
$gb = new Browser('10.0.9.2'); $tt = 'Ab3_-xYz0123456789abcdEF'; $kk = str_repeat('k', 40);
$st = $gb->req('POST', '/api/auth/tg/start', ['t' => $tt, 'k' => $kk, 'lang' => 'uk'], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36']);
ok('браузер реєструє своє посилання: код 6 цифр (192-а), бот', $st->status === 200 && preg_match('/^\d{6}$/', $st->body['code']) && $st->body['bot'] === 'TeploTestBot', $st->body);
$sp6 = fn(string $c): string => strlen($c) === 6 ? substr($c, 0, 3) . ' ' . substr($c, 3) : $c;
ok('той самий t чужим k — 409; кривий t — 422', $anon->req('POST', '/api/auth/tg/start', ['t' => $tt, 'k' => str_repeat('z', 40)])->status === 409 && $gb->req('POST', '/api/auth/tg/start', ['t' => 'short', 'k' => $kk])->status === 422);
ok('до підтвердження — wait; без k — 410', $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => $kk])->body['state'] === 'wait' && $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => 'x'])->status === 410);
$from2 = ['id' => 555888, 'first_name' => 'Ганна', 'username' => 'hanna_t', 'language_code' => 'uk'];
$hook2 = fn(array $upd) => $anon->req('POST', '/api/bot/webhook', $upd, ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => (string)Cfg::get('webhook_secret')]);
$sent = []; $hook2(['message' => ['message_id' => 7, 'chat' => ['id' => 555888, 'type' => 'private'], 'from' => $from2, 'text' => '/start in_' . $tt]]);
$q = end($sent)[1] ?? [];
ok('бот питає «Увійти в браузері Chrome · Windows?» з кодом і кнопками', str_contains($q['text'] ?? '', 'Chrome · Windows') && str_contains($q['text'], 'Код на сайті — ' . $sp6($st->body['code']))
  && ($q['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'li:' . $tt && ($q['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? '') === 'lx:' . $tt, $q);
ok('сам /start вхід не дає — seen, акаунта ще немає', $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => $kk])->body['state'] === 'seen' && !Db::one("SELECT id FROM user_identities WHERE type = 'telegram' AND external_id = '555888'"));
$sent = []; $hook2(['callback_query' => ['id' => 'cq1', 'data' => 'li:' . $tt, 'from' => $from2, 'message' => ['message_id' => 8, 'chat' => ['id' => 555888]]]]);
ok('«Так, увійти» → акаунт Telegram (новий, з ім’ям), бот: «поверніться в браузер»', ($tid = Db::one("SELECT user_id FROM user_identities WHERE type = 'telegram' AND external_id = '555888'")) && Db::one('SELECT name FROM users WHERE id = ?', [$tid['user_id']])['name'] === 'Ганна'
  && in_array('editMessageText', array_column($sent, 0), true) && str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), 'Поверніться у браузер Chrome'));
$pl = $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => $kk]);
ok('браузер забирає вхід: ok + user, сесія cookie і токен у відповіді (192-а: вбудовані браузери губили cookie)', $pl->status === 200 && $pl->body['state'] === 'ok' && (int)$pl->body['user']['id'] === (int)$tid['user_id'] && strlen($pl->body['session'] ?? '') === 64
  && (int)$gb->req('GET', '/api/me')->body['user']['id'] === (int)$tid['user_id'] && $gb->req('GET', '/api/me')->body['user']['telegram']['username'] === 'hanna_t');
$pl2 = $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => $kk]);
ok('192-а: відповідь могла загубитись — 2 хв той самий браузер отримує вхід знову (інший токен); чужий k — 410', $pl2->status === 200 && $pl2->body['state'] === 'ok' && ($pl2->body['session'] ?? '') !== ($pl->body['session'] ?? '')
  && $anon->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => str_repeat('z', 40)])->status === 410);
Db::q('UPDATE tg_logins SET expires_at = ? WHERE token_hash = ?', [time() - 1, hash('sha256', $tt)]);
ok('після 2 хв — 410', $gb->req('POST', '/api/auth/tg/poll', ['t' => $tt, 'k' => $kk])->status === 410);
Db::q('UPDATE tg_logins SET expires_at = ? WHERE token_hash = ?', [time() + 100, hash('sha256', $tt)]);
$sent = []; $hook2(['callback_query' => ['id' => 'cq2', 'data' => 'li:' . $tt, 'from' => $from2, 'message' => ['message_id' => 8, 'chat' => ['id' => 555888]]]]);
ok('кнопка вдруге — «застаріло»', str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), 'застаріло'));
$sent = []; $hook2(['message' => ['message_id' => 8, 'chat' => ['id' => 555888, 'type' => 'private'], 'from' => $from2, 'text' => '/start in_' . $tt]]);
ok('192-а: «Старт» ще раз після «Так» — не «застаріло», а «вхід уже підтверджено — поверніться у браузер Chrome»', str_contains(end($sent)[1]['text'] ?? '', 'Вхід уже підтверджено — поверніться у браузер Chrome'), end($sent));
// «Ні, це не я» — вхід не дається
$gb2 = new Browser('10.0.9.3'); $t2 = 'Zz9_-zYz0123456789abcdQQ';
$gb2->req('POST', '/api/auth/tg/start', ['t' => $t2, 'k' => $kk, 'lang' => 'ru'], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1']);
$sent = []; $hook2(['message' => ['message_id' => 9, 'chat' => ['id' => 555889, 'type' => 'private'], 'from' => ['id' => 555889, 'language_code' => 'ru'], 'text' => '/start in_' . $t2]]);
ok('ru: «в браузере Safari · iPhone»', str_contains(end($sent)[1]['text'] ?? '', 'в браузере Safari · iPhone'), end($sent));
$hook2(['callback_query' => ['id' => 'cq3', 'data' => 'lx:' . $t2, 'from' => ['id' => 555889, 'language_code' => 'ru'], 'message' => ['message_id' => 10, 'chat' => ['id' => 555889]]]]);
ok('«Нет, это не я» → браузер: no, без входу і без нового акаунта', $gb2->req('POST', '/api/auth/tg/poll', ['t' => $t2, 'k' => $kk])->body['state'] === 'no' && $gb2->req('GET', '/api/me')->status === 401
  && !Db::one("SELECT id FROM user_identities WHERE type = 'telegram' AND external_id = '555889'"));
$sent = []; $hook2(['message' => ['message_id' => 11, 'chat' => ['id' => 555890, 'type' => 'private'], 'from' => ['id' => 555890, 'language_code' => 'uk'], 'text' => '/start in_NotRegistered0123456789x']]);
ok('незареєстроване посилання — «застаріло», без кнопок', str_contains(end($sent)[1]['text'] ?? '', 'застаріло') && !isset(end($sent)[1]['reply_markup']));
// 191-а: реєстрація заздалегідь (pre) — дотик до сайту не долетів (Threads/Instagram), бот однаково питає; дотик — 'pre' → 'new' і новий строк
$gb3 = new Browser('10.0.9.33'); $t3 = 'Pre3Pre3Pre3Pre3Pre3Pre3'; $k3 = str_repeat('Q', 40);
$p3 = $gb3->req('POST', '/api/auth/tg/start', ['t' => $t3, 'k' => $k3, 'lang' => 'uk', 'pre' => 1], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 Barcelona 334.0']);
$r3 = Db::one('SELECT st, code6 AS code FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t3)]);
ok('pre: рядок «pre» з кодом, health не рахує його «почали» (pre 1)', $p3->status === 200 && ($r3['st'] ?? '') === 'pre' && ($r3['code'] ?? '') === ($p3->body['code'] ?? '-')
  && ($anon->req('GET', '/api/health')->body['tgin']['pre'] ?? 0) === 1, [$p3->body, $r3]);
Db::q('UPDATE tg_logins SET expires_at = ? WHERE token_hash = ?', [time() + 60, hash('sha256', $t3)]);
$sent = []; $hook2(['message' => ['message_id' => 12, 'chat' => ['id' => 555891, 'type' => 'private'], 'from' => ['id' => 555891, 'language_code' => 'uk'], 'text' => '/start in_' . $t3]]);
$r3b = Db::one('SELECT st, expires_at FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t3)]);
ok('pre, дотик не долетів: бот однаково питає «Так, увійти» з кодом, рядок — seen, строк знову 15 хв', str_contains(end($sent)[1]['text'] ?? '', 'Код на сайті — ' . $sp6($p3->body['code']))
  && isset(end($sent)[1]['reply_markup']) && ($r3b['st'] ?? '') === 'seen' && (int)$r3b['expires_at'] > time() + 800, [end($sent), $r3b]);
$t4 = 'Pre4Pre4Pre4Pre4Pre4Pre4';
$gb3->req('POST', '/api/auth/tg/start', ['t' => $t4, 'k' => $k3, 'pre' => 1]); Db::q('UPDATE tg_logins SET expires_at = ? WHERE token_hash = ?', [time() + 30, hash('sha256', $t4)]);
$p4 = $gb3->req('POST', '/api/auth/tg/start', ['t' => $t4, 'k' => $k3]); $r4 = Db::one('SELECT st, expires_at FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t4)]);
ok('дотик після pre: той самий код, «new», строк знову 15 хв; чужий k — 409', $p4->status === 200 && ($r4['st'] ?? '') === 'new' && (int)$r4['expires_at'] > time() + 800
  && $gb3->req('POST', '/api/auth/tg/start', ['t' => $t4, 'k' => str_repeat('W', 40)])->status === 409, [$p4->body, $r4]);
ok('/api/health → tgin: почали 4 (+ бот після pre, + натиснутий після pre), підтвердили 1, забрали 1, «не я» 1', ($hh = $anon->req('GET', '/api/health')->body['tgin'] ?? []) && $hh['n'] === 4 && $hh['ok'] === 1 && $hh['used'] === 1 && $hh['no'] === 1, $hh);

echo "\n192-а: вхід через бота — будь-який браузер телефона (вбудовані Threads/Instagram, код руками, оновлення pre, загублена відповідь):\n";
$gb5 = new Browser('10.0.9.35'); $k5 = str_repeat('R', 40); $IA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22A3354 Barcelona 352.0.0.20.86 (iPhone15,2; iOS 18_0)';
ok('uaShort: Threads, Instagram, Facebook, TikTok, Viber, Telegram — назвою застосунку; Samsung Internet, Chrome Android', TgLogin::uaShort($IA) === 'Threads · iPhone'
  && TgLogin::uaShort('Mozilla/5.0 (iPhone) Mobile/15E148 Instagram 360.0.0.30.109') === 'Instagram · iPhone' && TgLogin::uaShort('Mozilla/5.0 (iPhone) [FBAN/FBIOS;FBAV/480.0]') === 'Facebook · iPhone'
  && TgLogin::uaShort('Mozilla/5.0 (Linux; Android 14; wv) Chrome/131 Mobile Safari/537.36 musical_ly_2023') === 'TikTok · Android' && TgLogin::uaShort('Mozilla/5.0 (iPhone) Viber/24.1') === 'Viber · iPhone'
  && TgLogin::uaShort('Mozilla/5.0 (Linux; Android 14) SamsungBrowser/27.0 Chrome/125 Mobile Safari/537.36') === 'Samsung Internet · Android' && TgLogin::uaShort('Mozilla/5.0 (Linux; Android 14) Chrome/131 Mobile Safari/537.36') === 'Chrome · Android');
$t5 = 'Cod5Cod5Cod5Cod5Cod5Cod5'; $p5 = $gb5->req('POST', '/api/auth/tg/start', ['t' => $t5, 'k' => $k5, 'lang' => 'uk', 'pre' => 1], ['HTTP_USER_AGENT' => $IA]); $c5 = $p5->body['code'] ?? '';
Db::q('UPDATE tg_logins SET expires_at = ? WHERE token_hash = ?', [time() + 40, hash('sha256', $t5)]);
$gb5->req('POST', '/api/auth/tg/start', ['t' => $t5, 'k' => $k5, 'pre' => 1]); $r5 = Db::one('SELECT st, expires_at FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t5)]);
ok('pre повторно (кнопка довго на екрані) — строк знову 15 хв, рядок лишається «pre»', ($r5['st'] ?? '') === 'pre' && (int)$r5['expires_at'] > time() + 800, $r5);
$fromC = ['id' => 555901, 'first_name' => 'Ольга', 'language_code' => 'uk']; $say = fn(string $txt, array $f = []) => $hook2(['message' => ['message_id' => 50, 'chat' => ['id' => ($f ?: $fromC)['id'], 'type' => 'private'], 'from' => $f ?: $fromC, 'text' => $txt]]);
$sent = []; $say($sp6($c5));
ok('код руками для «pre» (кнопку лише показали, коду ніхто не бачив) — «немає», без кнопок', str_contains(end($sent)[1]['text'] ?? '', 'Такого коду немає') && !isset(end($sent)[1]['reply_markup']), end($sent));
$pp5 = $gb5->req('POST', '/api/auth/tg/poll', ['t' => $t5, 'k' => $k5]);
ok('опит буває лише після дотику — «pre» стає «new» (дотик міг не долетіти), відповідь wait', $pp5->body['state'] === 'wait' && Db::one('SELECT st FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t5)])['st'] === 'new');
$sent = []; $say('/start'); $sent = []; $say(' ' . $sp6($c5) . ' ');
$q5 = end($sent)[1] ?? []; $cb5 = $q5['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '';
ok('Telegram не відкрився — людина сама надіслала боту код «482 913»: питання «Увійти в браузері Threads · iPhone?» з кнопками ly/ln (без t)', str_contains($q5['text'] ?? '', 'у браузері Threads · iPhone')
  && preg_match('/^ly:[a-f0-9]{24}$/', $cb5) && str_starts_with($q5['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? '', 'ln:') && !str_contains(json_encode($q5), $t5)
  && Db::one('SELECT st FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t5)])['st'] === 'seen', $q5);
$sent = []; $hook2(['callback_query' => ['id' => 'cq5', 'data' => $cb5, 'from' => $fromC, 'message' => ['message_id' => 51, 'chat' => ['id' => 555901]]]]);
ok('«Так, увійти» за кодом → ok; бот: «Поверніться у Threads»', str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), 'Поверніться у Threads') && Db::one('SELECT st FROM tg_logins WHERE token_hash = ?', [hash('sha256', $t5)])['st'] === 'ok', $sent);
$pl5 = $gb5->req('POST', '/api/auth/tg/poll', ['t' => $t5, 'k' => $k5]);
ok('браузер Threads забирає вхід: ok + токен', $pl5->body['state'] === 'ok' && strlen($pl5->body['session'] ?? '') === 64);
$nc = new Browser('10.0.9.36'); $nc->jar['ts_sid'] = str_repeat('0', 64);
ok('стара cookie не перекриває новий вхід: діє X-Session', (int)($nc->req('GET', '/api/me', null, ['HTTP_X_SESSION' => $pl5->body['session']])->body['user']['id'] ?? 0) === (int)$pl5->body['user']['id']);
$sent = []; $say('482-913');   // неіснуючий
ok('чужий/застарілий код — підказка «натисніть ще раз — буде новий код», не привітання', str_contains(end($sent)[1]['text'] ?? '', 'Такого коду немає') && !str_contains(end($sent)[1]['text'] ?? '', 'Вітаю'));
$sent = []; $say('1234567');
ok('7 цифр — не код: звичайне привітання', str_contains(end($sent)[1]['text'] ?? '', 'Вітаю'));
$fx = ['id' => 555902, 'language_code' => 'ru']; for ($i = 0; $i < 10; $i++) $say('111 ' . sprintf('%03d', $i), $fx); $sent = []; $say('111 999', $fx);
ok('11-та спроба коду за годину — «слишком много попыток» (ru)', str_contains(end($sent)[1]['text'] ?? '', 'Слишком много попыток'), end($sent));
$sent = []; $hook2(['message' => ['message_id' => 52, 'chat' => ['id' => 555903, 'type' => 'private'], 'from' => ['id' => 555903], 'forward_origin' => ['type' => 'user'], 'text' => '123 456']]);
ok('переслане повідомлення з цифрами — не код', !str_contains(end($sent)[1]['text'] ?? '', 'Такого коду'));
Telegram::$send = null;

echo "\nДокументы к счётчику:\n";
$du = fn(Browser $b, string $body, string $type, string $q) => $b->req('POST', '/api/docs/upload', null, ['HTTP_CONTENT_TYPE' => $type, 'QUERY_STRING' => $q], true, $body);
ok('без входа документ не принимается', $du(new Browser('10.0.9.9'), $png, 'image/png', 'kind=passport')->status === 401);
$d1 = $du($lb, $png, 'image/png', 'place=p1&kind=passport'); $d2 = $du($lb, "%PDF-1.4\n%fake", 'application/pdf', 'place=p1&kind=verification');
ok('фото паспорта и PDF поверки сохраняются', $d1->status === 200 && $d2->status === 200 && $d1->body['doc']['kind'] === 'passport' && $d2->body['doc']['mime'] === 'application/pdf');
ok('не PDF под видом PDF → 415', $du($lb, '<?php 1;', 'application/pdf', 'kind=other')->status === 415);
$dl = $lb->req('GET', '/api/docs');
ok('список своих документов', count($dl->body['docs']) === 2 && $dl->body['docs'][0]['place'] === 'p1');
$d3 = $du($lb, $png, 'image/png', 'place=p1&kind=verification&meter=c9'); $d4 = $du($lb, $png, 'image/png', 'place=p1&kind=passport&meter=../x');
ok('документ к счётчику квартиры: meter сохраняется, кривой id — без счётчика', $d3->body['doc']['meter'] === 'c9' && $d4->status === 200 && $d4->body['doc']['meter'] === null && $d1->body['doc']['meter'] === null, [$d3->body, $d4->body]);
$lb->req('POST', '/api/docs/delete', ['id' => $d3->body['doc']['id']]); $lb->req('POST', '/api/docs/delete', ['id' => $d4->body['doc']['id']]);
ok('чужой не видит и не скачивает', count($rb->req('GET', '/api/docs')->body['docs']) === 0 && $rb->req('GET', '/api/docs/file', null, ['QUERY_STRING' => 'id=' . $d1->body['doc']['id']])->status === 404);
ok('свой файл отдаётся через PHP', $lb->req('GET', '/api/docs/file', null, ['QUERY_STRING' => 'id=' . $d1->body['doc']['id']])->file['mime'] === 'image/png');
ok('удаление', $lb->req('POST', '/api/docs/delete', ['id' => $d2->body['doc']['id']])->status === 200 && count($lb->req('GET', '/api/docs')->body['docs']) === 1);

echo "\nПлатёжки к записям истории:\n";
$b1 = $du($lb, "%PDF-1.4\n%bill", 'application/pdf', 'place=p1&kind=bill&name=' . rawurlencode('Платіжка жовтень.pdf'));
ok('платёжка PDF сохраняется (kind=bill) с именем файла', $b1->status === 200 && $b1->body['doc']['kind'] === 'bill' && $b1->body['doc']['name'] === 'Платіжка жовтень.pdf');
$lk = $lb->req('GET', '/api/docs/link', null, ['QUERY_STRING' => 'id=' . $b1->body['doc']['id']]);
ok('подписанная ссылка — только хозяину', $lk->status === 200 && str_starts_with($lk->body['url'], 'docs/open?id=') && $rb->req('GET', '/api/docs/link', null, ['QUERY_STRING' => 'id=' . $b1->body['doc']['id']])->status === 404);
parse_str(parse_url($lk->body['url'], PHP_URL_QUERY), $lq);
ok('по ссылке файл открывается без входа', (new Browser('10.0.9.8'))->req('GET', '/api/docs/open', null, ['QUERY_STRING' => http_build_query($lq)])->file['mime'] === 'application/pdf');
$bad = $lq; $bad['e'] = (string)((int)$lq['e'] + 60);
$old = $lq; $old['e'] = (string)(time() - 5);
ok('подделка срока или просроченная — 404', (new Browser('10.0.9.8'))->req('GET', '/api/docs/open', null, ['QUERY_STRING' => http_build_query($bad)])->status === 404 && (new Browser('10.0.9.8'))->req('GET', '/api/docs/open', null, ['QUERY_STRING' => http_build_query($old)])->status === 404);

echo "\nПогода для статистики (только владельцу):\n";
$urls = []; Weather::$fetch = function ($u) use (&$urls) { $urls[] = $u; return ['daily' => ['time' => ['2025-01-01', '2025-01-02'], 'temperature_2m_mean' => [-3.24, null]]]; };
ok('погода: обычному пользователю — нет', $rb->req('GET', '/api/admin/weather', null, ['QUERY_STRING' => 'from=2025-01-01&to=2025-01-02'])->status === 403);
$wr = $boss->req('GET', '/api/admin/weather', null, ['QUERY_STRING' => 'from=2025-01-01&to=2025-01-02']);
ok('погода: средняя за сутки, пропуски не выдумываем', $wr->status === 200 && $wr->body['days'] === ['2025-01-01' => -3.2] && str_contains($urls[0], 'archive-api.open-meteo.com'));
$n = count($urls); $boss->req('GET', '/api/admin/weather', null, ['QUERY_STRING' => 'from=2025-01-01&to=2025-01-02']);
ok('погода: старый период — из кэша, без запроса', count($urls) === $n);
ok('погода: мусор в датах → 422', $boss->req('GET', '/api/admin/weather', null, ['QUERY_STRING' => 'from=x&to=y'])->status === 422);
Weather::$fetch = null;

echo "\nФото боту в Telegram → входящие аккаунта:\n";
Cfg::set(['app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret']);
$sent = []; Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
Telegram::$fetch = fn($id) => $id === 'BIG' ? $png : null;
@unlink((Cfg::data() ?: sys_get_temp_dir() . '/teplo_data') . '/cache/tgreply_9001');
$hook = fn(array $msg) => Api::handle(new Req('POST', '/api/bot/webhook', ['REMOTE_ADDR' => '149.154.167.1', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'hook-secret'], [], json_encode(['message' => $msg])));
$pm = fn($date) => ['chat' => ['id' => 9001], 'date' => $date, 'from' => ['id' => 9001, 'first_name' => 'Фото', 'language_code' => 'uk'], 'photo' => [['file_id' => 'SMALL'], ['file_id' => 'BIG']]];
$t0 = time() - 600; $r = $hook($pm($t0));
$ib = Db::one("SELECT COUNT(*) AS n FROM bot_inbox b JOIN user_identities i ON i.user_id = b.user_id WHERE i.external_id = '9001'");
ok('фото сохранено во входящие (берётся самый большой размер), аккаунт Telegram создан', $r->status === 200 && (int)$ib['n'] === 1);
ok('ответ — кнопка Mini App «Розпізнати фото» с ?inbox=1', ($sent[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?inbox=1');
$n0 = count($sent); $hook($pm($t0 + 60));
ok('второе фото альбома — без повторного ответа', count($sent) === $n0);
$bad = $pm($t0 + 100); $bad['photo'] = [['file_id' => 'GONE']]; $hook($bad);
ok('не скачалось — честно просим прислать ещё раз', str_contains($sent[count($sent) - 1][1]['text'] ?? '', 'ще раз'));
$tgb = new Browser('10.0.12.1'); $tgb->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9001, 'first_name' => 'Фото'])]);
$in = $tgb->req('GET', '/api/inbox');
ok('Mini App видит 2 фото по порядку съёмки', $in->status === 200 && count($in->body['items']) === 2 && $in->body['items'][0]['takenAt'] < $in->body['items'][1]['takenAt']);
ok('файл отдаётся владельцу', $tgb->req('GET', '/api/inbox/file', null, ['QUERY_STRING' => 'id=' . $in->body['items'][0]['id']])->file['mime'] === 'image/png');
ok('чужому — нет', $rb->req('GET', '/api/inbox/file', null, ['QUERY_STRING' => 'id=' . $in->body['items'][0]['id']])->status === 404 && count($rb->req('GET', '/api/inbox')->body['items']) === 0);
$tgb->req('POST', '/api/inbox/done', ['ids' => array_column($in->body['items'], 'id')]);
ok('после «разобрано» входящие пусты', count($tgb->req('GET', '/api/inbox')->body['items']) === 0);
// ответ бота Водоканала, пересланный нам: подтверждение передачи воды
$fw = fn($text, $date, $user = ['id' => 555, 'is_bot' => true, 'username' => 'hvk_user_bot', 'first_name' => 'КП Харківводоканал']) => ['chat' => ['id' => 9001], 'date' => time(), 'from' => ['id' => 9001, 'first_name' => 'Фото', 'language_code' => 'uk'],
  'forward_origin' => ['type' => 'user', 'sender_user' => $user, 'date' => $date], 'text' => $text];
$n0 = count($sent); $hook($fw("Показання прийнято. Дякуємо!\nЛічильник 12345 — 458", time() - 30));
$vr = Db::one("SELECT r.* FROM vk_replies r JOIN user_identities i ON i.user_id = r.user_id WHERE i.external_id = '9001' ORDER BY r.id DESC");
ok('переслали ответ @hvk_user_bot «прийнято» → сохранён как ok, время — когда ответил бот', $vr && $vr['kind'] === 'ok' && (int)$vr['msg_at'] === time() - 30 && str_contains($vr['text'], '12345'), $vr);
ok('…наш бот отвечает «Зберіг підтвердження» с кнопкой в воду', str_contains($sent[count($sent) - 1][1]['text'] ?? '', 'Зберіг підтвердження') && ($sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?go=water-cold');
$hook($fw("Помилка: невірне прізвище або особовий рахунок", time() - 20));
$hook($fw("Особовий рахунок 905614. Лічильники: ID 12345 (холодна), ID 12346 (гаряча)", time() - 10));
$hook(['chat' => ['id' => 9001], 'date' => time(), 'from' => ['id' => 9001, 'language_code' => 'uk'], 'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 7, 'is_bot' => true, 'username' => 'other_bot'], 'date' => time()], 'text' => 'Показання прийнято']);
$vl = $tgb->req('GET', '/api/vk/replies')->body['replies'] ?? [];
ok('/api/vk/replies: ошибка → err, ID счётчиков → info, чужой бот не сохраняется; новые сверху', count($vl) === 3 && $vl[0]['kind'] === 'info' && $vl[1]['kind'] === 'err' && $vl[2]['kind'] === 'ok', $vl);
ok('чужим ответы не видны, без входа — 401', count($rb->req('GET', '/api/vk/replies')->body['replies'] ?? []) === 0 && (new Browser('10.0.12.9'))->req('GET', '/api/vk/replies')->status === 401);
ok('Telegram::vkKind: «не прийнято» — ошибка, «успішно збережено» — ok', Telegram::vkKind('Показання не прийнято') === 'err' && Telegram::vkKind('Дані успішно збережено') === 'ok' && Telegram::vkKind('Баланс: 120 грн') === 'info');
// ответы ботов света (@Kooz2bot) и газа (@mygrmu_bot), пересланные нам: подтверждение передачи
$obl = ['id' => 556, 'is_bot' => true, 'username' => 'Kooz2bot', 'first_name' => 'ХарківОбленергоБот'];
$grm = ['id' => 557, 'is_bot' => true, 'username' => 'mygrmu_bot', 'first_name' => 'Газмережі'];
$hook($fw("Дякуємо! Ваші показники успішно передано.", time() - 25, $obl));
ok('переслали ответ @Kooz2bot «показники передано» → src obl, ok; наш бот — «підтвердження Харківобленерго», кнопка в свет',
  ($x = Db::one("SELECT * FROM vk_replies ORDER BY id DESC")) && $x['src'] === 'obl' && $x['kind'] === 'ok'
  && str_contains($sent[count($sent) - 1][1]['text'] ?? '', 'Харківобленерго') && ($sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?go=elec', $x);
$hook($fw("Номер телефону збережено. Тепер ви можете передавати показники лічильника", time() - 24, $obl));
ok('…«номер телефону збережено» — не подтверждение показаний (info)', Db::one("SELECT kind FROM vk_replies ORDER BY id DESC")['kind'] === 'info');
$hook($fw("Показання лічильника прийнято", time() - 23, $grm));
ok('переслали ответ @mygrmu_bot → src grm, ok, кнопка в газ', ($x = Db::one("SELECT * FROM vk_replies ORDER BY id DESC")) && $x['src'] === 'grm' && $x['kind'] === 'ok'
  && ($sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?go=gas', $x);
$q = fn($b, $src) => $b->req('GET', '/api/bot/replies', null, ['QUERY_STRING' => 'src=' . $src]);
$bo = $q($tgb, 'obl')->body['replies'] ?? []; $bg = $q($tgb, 'grm')->body['replies'] ?? [];
ok('/api/bot/replies: свет — 2 (новые сверху), газ — 1; в /api/vk/replies они не попадают (вода — те же 3)',
  count($bo) === 2 && $bo[0]['kind'] === 'info' && $bo[1]['kind'] === 'ok' && count($bg) === 1 && $bg[0]['kind'] === 'ok'
  && count($tgb->req('GET', '/api/vk/replies')->body['replies'] ?? []) === 3, [$bo, $bg]);
ok('/api/bot/replies: src=vk или мусор — 422, без входа — 401, чужим — пусто', $q($tgb, 'vk')->status === 422 && $q($tgb, 'x')->status === 422
  && $q(new Browser('10.0.12.8'), 'obl')->status === 401 && count($q($rb, 'obl')->body['replies'] ?? []) === 0);
ok('Telegram::botKind: «Показники день … ніч … прийнято», «Прийнято показники» — ok; «Дані збережено», «Введіть показники» — info; «не прийнято» — err',
  Telegram::botKind('obl', 'Показники день 10250 ніч 5130 прийнято') === 'ok' && Telegram::botKind('grm', 'Прийнято показники за жовтень') === 'ok'
  && Telegram::botKind('obl', 'Дані збережено') === 'info' && Telegram::botKind('obl', 'Введіть показники') === 'info' && Telegram::botKind('grm', 'Показання не прийнято') === 'err'
  && Telegram::botKind('vk', 'Дані успішно збережено') === 'ok');
// работает ли бот Водоканала: признаки жизни — пересланные ответы и «Прийняв», жалобы «не відповідає» после них
$sil = new Browser('10.0.12.20'); $sil->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9002, 'first_name' => 'Тиша'])]);
ok('статус бота без входа: ok (только что пересылали ответы)', ($tgb->req('GET', '/api/vk/status')->body['bot']['state'] ?? '') === 'ok' && (new Browser('10.0.12.21'))->req('GET', '/api/vk/status')->status === 200);
ok('событие без входа — 401, мусор — 422', (new Browser('10.0.12.22'))->req('POST', '/api/vk/event', ['kind' => 'silent'])->status === 401 && $sil->req('POST', '/api/vk/event', ['kind' => 'boom'])->status === 422);
Db::q('UPDATE vk_replies SET msg_at = msg_at - 7200'); Db::q("UPDATE vk_events SET at = at - 7200");
$ev = $sil->req('POST', '/api/vk/event', ['kind' => 'silent'])->body;
ok('«Не відповідає» после последнего ответа → бот «не відповідає з …», 1 человек', ($ev['status']['bot']['state'] ?? '') === 'silent' && $ev['status']['bot']['users'] === 1 && $ev['status']['bot']['since'] >= time() - 5, $ev);
$n0 = count($sent); $hook($fw("Показання прийнято", time()));
$tell = array_values(array_filter(array_slice($sent, $n0), fn($x) => ($x[1]['chat_id'] ?? null) === '9002'));
ok('кто-то переслал ответ бота → тому, кто жаловался, наш бот пишет «знову відповідає» с кнопкой', count($tell) === 1 && str_contains($tell[0][1]['text'], 'знову відповідає') && str_contains($tell[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '', '?go=water-cold'), $tell);
ok('…статус снова ok, повторно не пишем', ($tgb->req('GET', '/api/vk/status')->body['bot']['state'] ?? '') === 'ok' && VkStatus::aliveAgain(['state' => 'silent']) === 0);
// кабинет: сервер открывает страницу входа
VkStatus::$fetch = fn($u) => ['code' => 200, 'body' => '<title>Сторінка авторизації | Інформаційна система КП "Харківводоканал"</title>', 'err' => null, 'ms' => 300];
$c1 = VkStatus::probeCabinet(1000);
VkStatus::$fetch = fn($u) => ['code' => 0, 'body' => '', 'err' => 'Connection timed out', 'ms' => 12000];
$c2 = VkStatus::probeCabinet(1600); $c3 = VkStatus::probeCabinet(2200);
VkStatus::$fetch = fn($u) => ['code' => 502, 'body' => 'Bad gateway', 'err' => null, 'ms' => 100];
$c4 = VkStatus::probeCabinet(2800);
ok('кабинет: открылся → ok; не открылся → down «с» первого провала; 502 — тоже down; everOk помнит', $c1['state'] === 'ok' && $c2['state'] === 'down' && $c3['since'] === 1600 && $c4['state'] === 'down' && $c4['since'] === 1600 && $c4['everOk'] && $c4['lastOk'] === 1000, [$c1, $c3, $c4]);
VkStatus::$fetch = fn($u) => ['code' => 200, 'body' => '<html>Харківводоканал вхід</html>', 'err' => null, 'ms' => 200];
ok('кабинет снова открылся → ok с нового времени; статус для приложения', VkStatus::probeCabinet(3400)['since'] === 3400 && ($tgb->req('GET', '/api/vk/status')->body['cab']['state'] ?? '') === 'ok');
VkStatus::$fetch = null;
// кабинет Водоканала «без реєстрації»: наш сервер вводит рахунок і прізвище, заполняет показания (синтетический кабинет tests/vk-mock)
echo "\nКабинет Водоканала (VkCab, синтетический кабинет):\n";
require_once __DIR__ . '/vk-mock/pages.php';
$VKM = []; $vkCalls = [];
VkCab::$http = function ($m, $url, $body, $cookie) use (&$VKM, &$vkCalls) { $vkCalls[] = [$m, $url, $cookie];
  [$code, $html, $h] = vkm_request($m, $url, $body, $cookie, $VKM); $out = ['code' => $code, 'body' => $html, 'cookies' => [], 'location' => null];
  foreach ($h as $x) { if (stripos($x, 'Set-Cookie:') === 0) $out['cookies'][] = trim(substr($x, 11)); if (stripos($x, 'Location:') === 0) $out['location'] = trim(substr($x, 9)); }
  return $out; };
$cab = fn($path, $body) => $tgb->req('POST', $path, $body);
$vkSent = function () use (&$VKM) { $n = 0; foreach ($VKM as $k => $x) if ($k[0] !== '_' && is_array($x)) $n += (int)($x['sent'] ?? 0); return $n; };
ok('без входа — 401; кривой рахунок / прізвище — 422 с подсказкой', (new Browser('10.0.12.30'))->req('POST', '/api/vk/cab/check', ['acc' => '905614', 'fam' => 'Шевченко'])->status === 401
  && ($r = $cab('/api/vk/cab/check', ['acc' => '12', 'fam' => 'Шевченко']))->status === 422 && str_contains($r->body['human'] ?? '', 'особовий рахунок')
  && $cab('/api/vk/cab/check', ['acc' => '905614', 'fam' => 'x'])->status === 422 && count($vkCalls) === 0);
$r = $cab('/api/vk/cab/check', ['acc' => '905614', 'fam' => 'Шевченко']); $ck = $r->body;
ok('проверка: сайт нашёл рахунок → 2 лічильники (ключ поля, №, вид, прошлые показания), даты, адрес', $r->status === 200 && count($ck['meters'] ?? []) === 2
  && $ck['meters'][0]['key'] === 'DynamicModel[newIndication][1282444]' && $ck['meters'][0]['serial'] === '0123456' && $ck['meters'][0]['kind'] === 'cold' && $ck['meters'][0]['prev'] == 430
  && $ck['meters'][1]['kind'] === 'hot' && $ck['meters'][1]['prevDate'] === '01.10.2026' && ($ck['dates'][0]['v'] ?? '') === '2026-11-04' && $ck['dates'][0]['sel'] && str_contains((string)$ck['addr'], 'Сумська'), $ck);
ok('…как браузер: GET /login → cookie → POST с _csrf-frontend и NoLoginForm[acc|fam] → редирект с той же сессией; на сайт ничего не отправлено', $vkCalls[0][0] === 'GET' && str_ends_with($vkCalls[0][1], '/login')
  && str_contains($vkCalls[1][2], '_csrf-frontend=c00kie') && $VKM['_last']['path'] === '/send-indications' && $vkSent() === 0);
$r = $cab('/api/vk/cab/check', ['acc' => '905615', 'fam' => 'Шевченко']);
ok('чужой рахунок (как живой сайт: страница без форм «Не коректні дані…») → 422 cab_not_found: наше объяснение + слова сайта', $r->status === 422 && $r->body['error'] === 'cab_not_found' && str_contains($r->body['human'], '905615') && str_contains($r->body['human'], 'українською') && str_contains(implode(' ', $r->body['site'] ?? []), 'Не коректні дані'), $r->body);
$r = $cab('/api/vk/cab/check', ['acc' => '977770', 'fam' => 'Шевченко']);
ok('…и старый вариант: снова форма входа с ошибкой → тоже cab_not_found', $r->status === 422 && $r->body['error'] === 'cab_not_found' && str_contains(implode(' ', $r->body['site'] ?? []), 'не знайдено'), $r->body);
$r = $cab('/api/vk/cab/check', ['acc' => '905615', 'fam' => 'Шевчэнко']);
ok('…в прізвищі русские буквы → подсказка «впишіть українською»', $r->status === 422 && str_contains($r->body['human'], 'російські літери'), $r->body['human'] ?? null);
// 208-а (живий сайт 09.12, скрін власника): рахунок і прізвище вірні, «Стан особового рахунку» + «На особовому рахунку не значаться лічильники» — не «не пускає»
$r = $cab('/api/vk/cab/check', ['acc' => '905622', 'fam' => 'Шевченко']);
ok('208-а: впустив, лічильників на рахунку немає → 422 cab_no_meters (не cab_not_found): «правильні», слова сайту, адреса; без «перевірте за квитанцією»', $r->status === 422 && $r->body['error'] === 'cab_no_meters'
  && str_contains($r->body['human'], '905622') && str_contains($r->body['human'], 'правильні') && !str_contains($r->body['human'], 'Перевірте') && str_contains(implode(' ', $r->body['site'] ?? []), 'не значаться лічильники')
  && str_contains((string)($r->body['addr'] ?? ''), 'Перемоги'), $r->body);
$r = $cab('/api/vk/cab/check', ['acc' => '905622', 'fam' => 'Шевченко', 'lang' => 'ru']);
ok('208-а: …по-русски «верные … не числятся счётчики»', $r->body['error'] === 'cab_no_meters' && str_contains($r->body['human'], 'верные') && str_contains($r->body['human'], 'не числятся'), $r->body['human'] ?? null);
ok('208-а: NM — лише без «не коректні дані» і без форми входу', VkCab::noMeters(['err' => ['На лицевом счете не значатся счетчики.'], 'info' => []], false)
  && !VkCab::noMeters(['err' => ['Не коректні дані: особовий рахунок або Прізвище абонента , або на особовому рахунку не значаться лічильники.'], 'info' => []], false)
  && !VkCab::noMeters(['err' => ['На особовому рахунку не значаться лічильники.'], 'info' => []], true) && !VkCab::noMeters(['err' => ['Особовий рахунок не знайдено.'], 'info' => []], false));
// живой сайт 07.11.2026 (рахунок владельца): показания за листопад уже приняты — полей ввода нет, блоки «Передані показання … ПРИЙНЯТІ»
$r = $cab('/api/vk/cab/check', ['acc' => '905616', 'fam' => 'Шевченко']); $dn = $r->body['done'] ?? [];
ok('показания периода уже на сайте → 200, meters пусто, done: вид, №, цифры, период, «прийняті», повірка; адрес «пр. …»', $r->status === 200 && ($r->body['meters'] ?? null) === [] && count($dn) === 2
  && $dn[0]['kind'] === 'hot' && $dn[0]['serial'] === '8221019' && $dn[0]['value'] == 132 && $dn[0]['period'] === '2026-11' && $dn[0]['accepted'] === true && $dn[0]['verify'] === '2026-02-07'
  && $dn[1]['kind'] === 'cold' && $dn[1]['serial'] === '8254605' && $dn[1]['value'] == 179 && $dn[1]['verify'] === '2026-11-07' && str_contains((string)($r->body['addr'] ?? ''), 'Перемоги'), $r->body);
$p0 = count($vkCalls);
$dr = VkCab::deliver(1, '905616', 'Шевченко', [['key' => null, 'value' => '132', 'serial' => '8221019', 'name' => 'Гаряча', 'kind' => 'hot'], ['key' => null, 'value' => '179', 'serial' => null, 'name' => 'Холодна', 'kind' => 'cold']], null, 'bgsend', true);
ok('…очередь с теми же цифрами → ok «вже прийняті», на сайт ничего не шлём', $dr['result'] === 'ok' && !empty($dr['already']) && str_contains($dr['text'], 'прийняті') && count($vkCalls) === $p0 + 2, $dr);
try { VkCab::deliver(1, '905616', 'Шевченко', [['key' => null, 'value' => '140', 'serial' => '8221019', 'name' => 'Гаряча', 'kind' => 'hot']], null, 'bgsend', true); $de = null; } catch (HttpError $e) { $de = $e; }
ok('…другие цифры → 409 cab_done: что уже на сайте, повторно не принимает', $de && $de->status === 409 && $de->err === 'cab_done' && str_contains($de->extra['human'], 'гаряча № 8221019 — 132') && str_contains($de->extra['human'], 'холодна № 8254605 — 179'), $de ? $de->extra : null);
$vkReal = VkCab::$http; VkCab::$http = fn($m, $url, $b, $c) => str_contains($url, 'get-form-send') ? ['code' => 200, 'body' => '<html><body><div class="alert alert-danger">Сервіс тимчасово недоступний</div></body></html>'] : $vkReal($m, $url, $b, $c);
$r = $cab('/api/vk/cab/check', ['acc' => '905615', 'fam' => 'Шевченко']);
ok('…страница без форм с другой ошибкой — не «не знайдено», а cab_changed со словами сайта', $r->status === 424 && $r->body['error'] === 'cab_changed' && str_contains(implode(' ', $r->body['site'] ?? []), 'недоступний'), $r->body);
// живой «Перевірити» 07.11 01:42 UTC: сайт показал страницу, которую не узнали → журнал пишет, что на ней есть (поля, скрипты, AJAX-адреса)
VkCab::$http = fn($m, $url, $b, $c) => str_contains($url, 'get-form-send') ? ['code' => 200, 'ctype' => 'text/html; charset=UTF-8', 'body' => '<html><head><title>Абонент Шевченко, о/р 905615</title><script src="/js/common.js?v=17"></script></head><body>'
  . '<h3>Показання лічильників</h3><p>вул. Сумська, 10</p><input type="hidden" name="acc" value="905615"><div id="counters"></div><a href="/site/logout">Вихід</a><a href="/abonent/905615/history">Історія</a>'
  . '<script>$(function(){ $.post("/get-counters", {acc: "905615"}, function(h){ $("#counters").html(h); }); });</script></body></html>'] : $vkReal($m, $url, $b, $c);
$r = $cab('/api/vk/cab/check', ['acc' => '905615', 'fam' => 'Шевченко']); $vle = VkCab::summary()['lastErr'] ?? []; $vlj = json_encode($vle, JSON_UNESCAPED_UNICODE);
$vlast = VkCab::log(); $vlast = $vlast[count($vlast) - 1]['page'] ?? []; $vlaj = json_encode($vlast, JSON_UNESCAPED_UNICODE);
ok('…страница без формы показаний → cab_changed; /api/health → vkcab.lastErr: шаги и структура (скрипты, AJAX-адреса, поля, ссылки), без слов сайта, рахунку и прізвища', $r->status === 424
  && ($vle['result'] ?? '') === 'changed' && ($vle['where'] ?? '') === 'check' && in_array('/get-counters', $vle['page']['ajax'] ?? [], true) && in_array('/js/common.js', $vle['page']['scripts'] ?? [], true)
  && in_array('input:acc', $vle['page']['names'] ?? [], true) && in_array('/abonent/######/history', $vle['page']['links'] ?? [], true) && str_starts_with($vle['page']['ctype'] ?? '', 'text/html') && !isset($vle['page']['text'])
  && !preg_match('/905615|Шевченко|Показання|Сумськ/u', $vlj), $vle);
ok('…в журнале /admin — ещё и заголовки страницы: прізвище и рахунок — ***, цифры — #, адрес не пишем', in_array('Показання лічильників', $vlast['text'] ?? [], true)
  && !preg_match('/905615|Шевченко|Сумськ/u', $vlaj) && str_contains($vlaj, 'Абонент ***'), $vlast);
VkCab::$http = $vkReal;
$pc0 = count($vkCalls); $pr = VkStatus::probeNotFound(); $vs = $tgb->req('GET', '/api/vk/status')->body;
ok('проба «не знайдено» (cron): выдуманный рахунок → cab_not_found, слова сайта и структура — в /api/vk/status без цифр; показания не шлём', ($pr['error'] ?? '') === 'cab_not_found'
  && ($pr['result'] ?? '') === 'notfound' && str_contains(implode(' ', $pr['site']), 'Не коректні дані') && ($vs['probe']['error'] ?? '') === 'cab_not_found' && count($vs['probe']['steps'] ?? []) === 2
  && !preg_match('/\d{4}/', json_encode($vs['probe']['site'] + $vs['probe']['msgs'], JSON_UNESCAPED_UNICODE)) && !array_filter(array_slice($vkCalls, $pc0), fn($c) => str_contains($c[1], '/send-indications')), $pr);
ok('…раз на версию разбора: повторно не пробуем', VkStatus::probeNotFound() === null && count($vkCalls) === $pc0 + 2);
$k1 = $ck['meters'][0]['key']; $k2 = $ck['meters'][1]['key']; $n0 = count($sent);
$r = $cab('/api/vk/cab/send', ['acc' => '905614', 'fam' => 'шевченко', 'items' => [['key' => $k1, 'value' => '458', 'serial' => '0123456', 'name' => 'Холодна'], ['key' => $k2, 'value' => '175', 'serial' => '0654321', 'name' => 'Гаряча']], 'date' => '2026-11-03']);
$post = $VKM['_lastPost']['post'] ?? [];
ok('отправка: сайт принял → ok, текст ответа сайта', $r->status === 200 && $r->body['ok'] === true && $r->body['result'] === 'ok' && str_contains($r->body['text'], 'прийнято'), $r->body);
ok('…в форму ушли наши цифры, выбранная дата, CSRF и кнопка — как из браузера', ($post['DynamicModel']['newIndication']['1282444'] ?? '') === '458' && ($post['DynamicModel']['newIndication']['1282445'] ?? '') === '175'
  && ($post['DynamicModel']['dataIndication']['1282444'] ?? '') === '2026-11-03' && ($post['_csrf-frontend'] ?? '') === VKM_TOKEN && array_key_exists('send-button', $post), $post);
$tm = array_values(array_filter(array_slice($sent, $n0), fn($x) => ($x[1]['chat_id'] ?? null) === '9001'));
ok('…наш бот пишет в Telegram «✅ Водоканал прийняв» с цифрами и кнопкой в воду', count($tm) === 1 && str_contains($tm[0][1]['text'], 'Водоканал прийняв') && str_contains($tm[0][1]['text'], 'Холодна — 458') && str_contains($tm[0][1]['text'], 'рахунок 905614'), $tm);
$r = $cab('/api/vk/cab/send', ['acc' => '905614', 'fam' => 'Шевченко', 'items' => [['key' => $k1, 'value' => '400']]]);
ok('меньше прошлых → сайт вернул форму с ошибкой у поля → ok=false, result err, слова сайта', $r->status === 200 && $r->body['ok'] === false && $r->body['result'] === 'err' && str_contains($r->body['text'], 'меншими'), $r->body);
$s0 = $vkSent(); $p0 = count($vkCalls);
$r = $cab('/api/vk/cab/send', ['acc' => '905614', 'fam' => 'Шевченко', 'items' => [['key' => $k1, 'value' => '470', 'serial' => '9999999']]]);
ok('номер лічильника не совпал с тем, что на сайте → 409 cab_mismatch (форму показаний не отправляли)', $r->status === 409 && $r->body['error'] === 'cab_mismatch' && count($r->body['meters'] ?? []) === 2 && $vkSent() === $s0
  && !array_filter(array_slice($vkCalls, $p0), fn($c) => $c[0] === 'POST' && str_contains($c[1], '/send-indications')), $r->body);
$r = $cab('/api/vk/cab/send', ['acc' => '905614', 'fam' => 'Шевченко', 'items' => [['key' => 'evil', 'value' => '1'], ['key' => $k1, 'value' => 'abc']]]);
ok('мусор вместо показаний / чужие поля → 422 cab_no_items', $r->status === 422 && $r->body['error'] === 'cab_no_items');
VkCab::$http = fn($m, $url, $b, $c) => ['code' => 0, 'body' => '', 'err' => 'Connection timed out'];
$r = $cab('/api/vk/cab/check', ['acc' => '905614', 'fam' => 'Шевченко']);
ok('сайт не отвечает → 424 cab_down с подсказкой про бот (502 Cloudflare подменил бы своей страницей)', $r->status === 424 && $r->body['error'] === 'cab_down' && str_contains($r->body['human'], 'бот'));
VkCab::$http = fn($m, $url, $b, $c) => ['code' => 200, 'body' => '<html><body><form id="other"><input name="x"></form></body></html>'];
ok('страница входа другая → 424 cab_changed', ($r = $cab('/api/vk/cab/check', ['acc' => '905614', 'fam' => 'Шевченко']))->status === 424 && $r->body['error'] === 'cab_changed');
VkCab::$http = fn($m, $url, $b, $c) => ['code' => 302, 'body' => '', 'location' => 'https://evil.example/steal'];
ok('редирект на чужой сайт — не идём (cab_changed)', ($r = $cab('/api/vk/cab/check', ['acc' => '905614', 'fam' => 'Шевченко']))->status === 424 && $r->body['error'] === 'cab_changed');
$lg = VkCab::log(); $all = json_encode($lg, JSON_UNESCAPED_UNICODE);
ok('журнал для /admin: проверки и отправки с итогом и структурой формы; рахунок, прізвище, адрес и цифры не пишем', count($lg) >= 6 && in_array('ok', array_column($lg, 'result'), true) && in_array('notfound', array_column($lg, 'result'), true)
  && !str_contains($all, '905614') && !str_contains($all, 'Шевченко') && !str_contains($all, 'Сумська') && !str_contains($all, '0123456') && str_contains($all, 'newIndication'), $lg[count($lg) - 1] ?? null);
ok('/api/vk/status: у кабинета флаг send (можно отправлять через сайт)', ($tgb->req('GET', '/api/vk/status')->body['cab']['send'] ?? null) === true);
// диагностика «незнайома сторінка» (cron, VkStatus::recheck): живой сайт 07.11 — форма показаний без полей (их строит common.js) → сервер сам,
// только чтение, входит рахунком и прізвищем из квартир учёток админа; скелет страницы — в журнал и /api/health, куски скрипта сайта — в /api/vk/status
$adm = Db::one("SELECT id FROM users WHERE email = 'admin@teplo.test'"); if (!$adm) { Db::q("INSERT INTO users (email, created_at) VALUES ('admin@teplo.test', ?)", [Http::iso()]); $adm = Db::one("SELECT id FROM users WHERE email = 'admin@teplo.test'"); }
Db::q('DELETE FROM user_state WHERE user_id = ?', [$adm['id']]);
Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, 1, ?)', [$adm['id'], json_encode(['places' => [['id' => 'p1', 'water' => ['account' => '905614', 'surname' => 'Шевченко']], ['id' => 'p2', 'water' => ['account' => '', 'surname' => '']]]], JSON_UNESCAPED_UNICODE), Http::iso()]);
$vkJs = []; VkCab::$http = function ($m, $url, $b, $c) use ($vkReal, &$vkJs) {
  if (str_contains($url, '/js/common.js')) { $vkJs[] = $url; return ['code' => 200, 'body' => "var x = 1;\n$(document).on('click', '.ind-edit', function () { var id = $(this).data('counter');\n  $('#send-counters-form').append('<input name=\"DynamicModel[newIndication][' + id + ']\">'); });"]; }
  if (str_contains($url, 'get-form-send')) return ['code' => 200, 'body' => '<html><head><script src="/js/common.js?v=3"></script><script src="/assets/ab12/jquery.min.js"></script></head><body><div class="wrap"><form id="send-counters-form" action="/counters#">'
    . '<input type="hidden" name="_csrf-frontend" value="t"><input type="hidden" name="DynamicModel[acc]" value="905614"></form><table class="table"><tr><th>Лічильник</th></tr><tr data-id="1282444"><td>Шевченко</td><td><input type="text" class="ind" data-counter="0123456"></td></tr></table></div></body></html>'];
  return $vkReal($m, $url, $b, $c); };
$lu0 = VkCab::summary()['lastUser']; $rc = VkStatus::recheck(); $rl = VkCab::log(); $rl = $rl[count($rl) - 1]; $rlj = json_encode($rl, JSON_UNESCAPED_UNICODE);
ok('диагностика: одна квартира админа с рахунком → вход только на чтение (форму показаний не шлём), итог cab_changed', count($rc['res'] ?? []) === 1 && $rc['res'][0]['error'] === 'cab_changed'
  && ($rl['op'] ?? '') === 'recheck' && !array_filter(array_slice($vkCalls, -3), fn($c) => str_contains($c[1], '/counters')), $rc);
ok('…скелет страницы: теги, классы, data-* без текста; рахунок, прізвище и цифры не пишем', str_contains($rl['page']['skel'] ?? '', '<form id="send-counters-form"') && str_contains($rl['page']['skel'], 'data-counter="#######"')
  && str_contains($rl['page']['skel'], 'value?') && !preg_match('/905614|Шевченко|0123456/u', json_encode($rl['page']['skel'], JSON_UNESCAPED_UNICODE)), $rl['page']['skel'] ?? null);
ok('…куски скрипта сайта (не jQuery) — в /api/vk/status → recheck.js; «человек» в /api/health не сдвинулся; второй раз не входим', ($rc['js'][0]['src'] ?? '') === '/js/common.js' && count($vkJs) === 1
  && str_contains(implode(' ', $rc['js'][0]['bits']), 'newIndication') && ($tgb->req('GET', '/api/vk/status')->body['recheck']['js'][0]['src'] ?? '') === '/js/common.js'
  && VkCab::summary()['lastUser'] === $lu0 && (VkCab::summary()['lastErr']['op'] ?? '') === 'recheck' && VkStatus::recheck() === null, $rc['js'] ?? null);
$t7 = gmmktime(5, 30, 0, 11, 8, 2026);   // 07:30 по Киеву
$closed = ['v' => VkStatus::RECHECK_V, 'at' => $t7 - 21 * 3600, 'res' => [['error' => 'ok', 'meters' => 0], ['error' => 'cab_not_found', 'meters' => 0]]];
ok('Водоканал: период закрыт («прийняті») — заходим снова раз в сутки в 7-м часу по Киеву, до открытой формы', VkStatus::recheckDue($closed, $t7) && !VkStatus::recheckDue($closed, $t7 + 3 * 3600)
  && !VkStatus::recheckDue(['at' => $t7 - 2 * 3600] + $closed, $t7) && !VkStatus::recheckDue(['res' => [['error' => 'ok', 'meters' => 2]]] + $closed, $t7)
  && !VkStatus::recheckDue(['res' => [['error' => 'cab_changed', 'meters' => 0]]] + $closed, $t7) && !VkStatus::recheckDue(['res' => [['error' => 'cab_not_found', 'meters' => 0]]] + $closed, $t7) && VkStatus::recheckDue(['v' => 0] + $closed, $t7));
// квитанции Водоканала в фоне, без человека (VkBills, cron; владелец 07.11.2026)
echo "\nКвитанции Водоканала в фоне (VkBills):\n";
$vkPdf = "%PDF-1.4\n% kvyt-zhovten\n%%EOF\n"; $vkPdfN = 0;
$vkJsForm = '<html><body><div class="wrap"><form id="send-counters-form" action="/counters#"><input type="hidden" name="_csrf-frontend" value="t"><input type="hidden" name="DynamicModel[acc]" value="905614"></form>'
  . '<table class="table"><tr><th>Лічильник</th></tr><tr data-id="1282444"><td><input type="text" class="ind" data-counter="0123456"></td></tr></table><p>Завантажити квитанцію:</p><iframe src="/tmp/1.654321.checkPDF.pdf"></iframe></div></body></html>';
VkCab::$http = function ($m, $url, $b, $c) use ($vkReal, &$vkPdf, &$vkPdfN, $vkJsForm) {
  $path = (string)parse_url($url, PHP_URL_PATH);
  if (preg_match('~^/tmp/[\w.]+\.checkPDF\.pdf$~', $path)) { $vkPdfN++; return ['code' => 200, 'body' => $vkPdf]; }
  if (str_contains($url, 'get-form-send') && str_contains((string)$b, '905614')) return ['code' => 200, 'body' => $vkJsForm];   // живой открытый период: форма без полей
  return $vkReal($m, $url, $b, $c); };
$mkU = function (string $email, array $st) { Db::q('INSERT INTO users (email, created_at) VALUES (?, ?)', [$email, Http::iso()]); $id = (int)Db::one('SELECT id FROM users WHERE email = ?', [$email])['id'];
  Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, 1, ?)', [$id, json_encode($st, JSON_UNESCAPED_UNICODE), Http::iso()]); return $id; };
$stOf = fn(int $id) => Db::one('SELECT data, version FROM user_state WHERE user_id = ?', [$id]);
$recW = fn(string $id, string $place, string $date, array $x = []) => ['id' => $id, 'place' => $place, 'date' => $date, 'vals' => ['m1' => 12.5], 'createdAt' => $date . 'T08:00:00Z', 'updatedAt' => 1000] + $x;
$plW = fn(string $id, string $acc, string $fam, array $w = []) => ['id' => $id, 'name' => 'Мамина', 'updatedAt' => 5, 'water' => ['account' => $acc, 'surname' => $fam, 'meters' => [['id' => 'm1', 'kind' => 'cold']]] + $w];
// выбор квартир
$st = ['places' => [$plW('a', '905616', 'Шевченко'), $plW('b', '905617', 'Шевченко', ['billAuto' => false]), $plW('c', '12', 'Шевченко'), $plW('d', '905618', 'Коваль')],
  'water' => [$recW('w1', 'a', '2026-10-14'), $recW('w2', 'b', '2026-10-14'), $recW('w3', 'c', '2026-10-14'), $recW('w4', 'd', '2026-10-01', ['base' => true]), $recW('w5', 'a', '2026-09-14')]];
$tg = VkBills::targets($st, '2026-10');
ok('квитанции: подходит квартира с рахунком і прізвищем (и с записью за прошлый месяц, и только со стартовой — тогда ляжет «Платіжкою»); «Квитанції самі» выключено, кривой рахунок — нет', count($tg) === 2 && $tg[0] === ['place' => 'a', 'acc' => '905616', 'fam' => 'Шевченко'] && $tg[1]['place'] === 'd', $tg);
$wy = array_map(fn($x) => $x[0], VkBills::why($st, '2026-10'));
ok('…причины по квартирам: ok, off («Квитанції самі» выключено), noacc (кривой рахунок), ok (только стартовая — будет «Платіжка»)', $wy === ['ok', 'off', 'noacc', 'ok'], $wy);
$st2 = $st; $st2['water'][0]['bills'] = [['id' => 'x', 'auto' => 'vk']];
$st3 = ['places' => [$plW('main', '905616', 'Шевченко')], 'water' => [['id' => 'old', 'date' => '2026-10-03', 'vals' => []]]];
ok('…у записи месяца уже есть квитанция с сайта — нет; старая запись без place — к первой квартире', !array_filter(VkBills::targets($st2, '2026-10'), fn($t) => $t['place'] === 'a') && count(VkBills::targets($st3, '2026-10')) === 1 && VkBills::recIdx($st['water'], 'a', 'a', '2026-10') === 0);
// окно и состояние сайта
$tB = gmmktime(8, 0, 0, 11, 7, 2026);   // 10:00 по Киеву, 7 листопада → квитанция за жовтень
VkStatus::$fetch = fn($u) => ['code' => 200, 'body' => '<html>Харківводоканал вхід</html>', 'err' => null, 'ms' => 200]; VkStatus::probeCabinet($tB - 300); VkStatus::$fetch = null;
Db::q('DELETE FROM user_state'); Db::q('DELETE FROM docs'); @unlink(VkBills::file());
$uA = $mkU('bill-a@example.ua', ['readings' => [], 'tariff' => new stdClass(), 'remind' => new stdClass(), 'updatedAt' => 777,
  'places' => [$plW('a', '905616', 'Шевченко')], 'water' => [$recW('w1', 'a', '2026-10-14'), $recW('w0', 'a', '2026-09-12')]]);
$n0 = count($vkCalls);
ok('квитанции: 26-го, ночью (23:30 по Киеву) и рано утром — не ходим', VkBills::cron(gmmktime(8, 0, 0, 11, 26, 2026)) === [] && VkBills::cron(gmmktime(21, 30, 0, 11, 7, 2026)) === [] && VkBills::cron(gmmktime(4, 0, 0, 11, 7, 2026)) === [] && count($vkCalls) === $n0);
$lu0 = VkCab::summary()['lastUser']; $v0 = (int)$stOf($uA)['version'];
$cr = VkBills::cron($tB); $sA = json_decode($stOf($uA)['data'], true); $bl = $sA['water'][0]['bills'] ?? [];
$dA = Db::one('SELECT * FROM docs WHERE user_id = ?', [$uA]);
ok('квитанции: 7-го в 10:00 — вход (только чтение), PDF в документы (src vk, ym 2026-10, место a), к записи жовтня — bills auto vk', $cr === [[$uA, 'got']] && $dA && $dA['src'] === 'vk' && $dA['ym'] === '2026-10' && $dA['place'] === 'a' && $dA['kind'] === 'bill'
  && count($bl) === 1 && $bl[0]['auto'] === 'vk' && $bl[0]['id'] === $dA['id'] && $bl[0]['mime'] === 'application/pdf' && str_contains($bl[0]['name'], 'жовтень 2026') && $vkPdfN === 1 && !array_filter(array_slice($vkCalls, $n0), fn($c) => $c[0] === 'POST' && str_contains($c[1], '/counters')), [$cr, $bl, $dA]);
$rawA = $stOf($uA)['data'];
ok('…в данных человека: новая версия, запись новее (updatedAt), остальное как было ({} осталось {}), прошлая версия — в историю (vkbill)', (int)$stOf($uA)['version'] === $v0 + 1 && $sA['water'][0]['updatedAt'] > 1000 && ($sA['water'][1]['bills'] ?? null) === null
  && $sA['updatedAt'] === 777 && str_contains($rawA, '"tariff":{}') && str_contains($rawA, '"remind":{}') && (Db::one("SELECT reason FROM user_state_hist WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$uA])['reason'] ?? '') === 'vkbill', $rawA);
ok('…«человек» в журнале кабинета не сдвинулся; через минуту — некуда идти (уже прикрепили) → пауза, на сайт не ходим', VkCab::summary()['lastUser'] === $lu0 && VkBills::cron($tB + 60) === [] && $vkPdfN === 1 && !empty(VkBills::read()['idle']));
$sc = (array)(VkBills::summary()['scan'] ?? []);
ok('…/api/health → vkBills.scan: почему обход никуда не пошёл — квитанция уже есть (hasbill), месяц жовтень', ($sc['ym'] ?? '') === '2026-10' && (array)($sc['k'] ?? []) === ['hasbill' => 1], $sc);
// та же квитанция (сайт не обновил) → через RETRY снова; новая — к своему месяцу
@unlink(VkBills::file());
$uB = $mkU('bill-b@example.ua', ['readings' => [], 'places' => [$plW('p1', '905616', 'Шевченко')], 'water' => [$recW('b1', 'p1', '2026-10-20')]]);
Db::q('INSERT INTO docs (id, user_id, place, kind, file, mime, bytes, name, created_at, src, ym, sha) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [str_repeat('b', 24), $uB, 'p1', 'bill', 'x.pdf', 'application/pdf', 10, 'Квитанція Водоканалу, вересень 2026', Http::iso(), 'vk', '2026-09', sha1($vkPdf)]);
$c1 = VkBills::cron($tB + 120); $c2 = VkBills::cron($tB + 180); $vkPdf = "%PDF-1.4\n% kvyt-zhovten-nova\n%%EOF\n";
$c3 = VkBills::cron($tB + 3 * 3600); $c4 = VkBills::cron($tB + 21 * 3600); $sB = json_decode($stOf($uB)['data'], true);
ok('квитанции: сайт ещё показывает прошлую (тот же отпечаток, вересень) → same, не кладём; раньше чем через 20 ч не повторяем; новая — got', $c1 === [[$uB, 'same']] && $c2 === [] && $c3 === [] && $c4 === [[$uB, 'got']]
  && count($sB['water'][0]['bills'] ?? []) === 1 && in_array('2026-10', (array)(VkBills::read()['p'][$uB . '|p1']['got'] ?? []), true) && (VkBills::read()['p'][$uB . '|p1']['n'] ?? 0) === 2, [$c1, $c2, $c3, $c4, VkBills::read()['p'] ?? null]);
$h = json_decode(json_encode((new Browser())->req('GET', '/api/health')->body['vkBills'] ?? [], JSON_UNESCAPED_UNICODE), true); $hj = json_encode($h, JSON_UNESCAPED_UNICODE);
ok('…/api/health → vkBills: последний итог и счёт за месяц, без рахунків, прізвищ и людей', ($h['last']['res'] ?? '') === 'got' && ($h['n']['2026-10']['got'] ?? 0) === 1 && !preg_match('/905616|Шевченко|bill-b|"' . $uB . '\|/u', $hj), $h);
// «не знайдено» — не ходим, пока не изменят рахунок/прізвище; «Квитанції самі» выключили — не ходим
@unlink(VkBills::file()); Db::q('DELETE FROM user_state WHERE user_id IN (?, ?)', [$uA, $uB]);
$uD = $mkU('bill-d@example.ua', ['readings' => [], 'places' => [$plW('q', '905615', 'Шевченко')], 'water' => [$recW('d1', 'q', '2026-10-20')]]);
$d1 = VkBills::cron($tB); $d2 = VkBills::cron($tB + 22 * 3600);
Db::q('UPDATE user_state SET data = ? WHERE user_id = ?', [json_encode(['readings' => [], 'places' => [$plW('q', '905614', 'Шевченко')], 'water' => [$recW('d1', 'q', '2026-10-20')]], JSON_UNESCAPED_UNICODE), $uD]);
$vkPdf = "%PDF-1.4\n% kvyt-d\n%%EOF\n"; @unlink(VkBills::file());
$d3 = VkBills::cron($tB + 23 * 3600);
ok('квитанции: чужой рахунок → notfound, на следующий день не ходим; исправили на свой (страница «форма без полей», как живой сайт в открытый период) → got', $d1 === [[$uD, 'notfound']] && $d2 === [] && $d3 === [[$uD, 'got']], [$d1, $d2, $d3]);
$vkPdf = "%PDF-1.4\n% kvyt-nm\n%%EOF\n"; $fb = VkCab::fetchBill($uD, '905622', 'Шевченко', 'q', 'autobill', $tB);
ok('208-а: квитанція рахунку без лічильників («не значаться лічильники») — забираємо, не notfound', !empty($fb['doc']) && ($fb['ym'] ?? '') !== '', $fb);
Db::q('UPDATE user_state SET data = ? WHERE user_id = ?', [json_encode(['readings' => [], 'places' => [$plW('q', '905614', 'Шевченко', ['billAuto' => false])], 'water' => [$recW('d2', 'q', '2026-11-20')]], JSON_UNESCAPED_UNICODE), $uD]);
@unlink(VkBills::file());
ok('…«Квитанції самі» выключено — не ходим', VkBills::cron(gmmktime(8, 0, 0, 12, 3, 2026)) === []);
// нет показаний воды за месяц — отдельная «Платіжка Водоканалу» (как у ХТМ, 08.11); внесут показания — приложение перенесёт её к ним
@unlink(VkBills::file()); Db::q('DELETE FROM user_state WHERE user_id = ?', [$uD]);
$uE = $mkU('bill-e@example.ua', ['readings' => [], 'places' => [$plW('e1', '905614', 'Шевченко')], 'water' => [$recW('e0', 'e1', '2026-09-01', ['base' => true])]]);
$vkPdf = "%PDF-1.4
% kvyt-e
%%EOF
"; $e1 = VkBills::cron($tB); $sE = json_decode($stOf($uE)['data'], true); $po = array_values(array_filter($sE['water'], fn($r) => !empty($r['billOnly'])));
$e2 = VkBills::cron($tB + 21 * 3600);
ok('квитанции: показаний воды за жовтень нет → «Платіжка Водоканалу» {billOnly, ym 2026-10, date 31.10, vals {}, квартира, bills auto vk}; на другой день — не ходим (got)', $e1 === [[$uE, 'new']] && count($po) === 1
  && $po[0]['ym'] === '2026-10' && $po[0]['date'] === '2026-10-31' && $po[0]['place'] === 'e1' && $po[0]['vals'] === [] && str_contains($stOf($uE)['data'], '"vals":{}') && ($po[0]['bills'][0]['auto'] ?? '') === 'vk'
  && ($po[0]['bills'][0]['ym'] ?? '') === '2026-10' && str_starts_with($po[0]['id'], 'vb') && $e2 === [], [$e1, $e2, $po]);
$sE2 = $sE; $sE2['water'][] = $recW('e2', 'e1', '2026-10-15');
ok('…«Платіжка» — не показания: есть квитанция за месяц (hasbill), стартовая/показания не трогаем; в записи показаний за месяц — новая квитанция легла бы к ней', VkBills::why($sE, '2026-10')[0][0] === 'hasbill'
  && VkBills::recIdx($sE2['water'], 'e1', 'e1', '2026-10') === null && VkBills::target([$recW('x', 'e1', '2026-10-15'), ['id' => 'vbx', 'place' => 'e1', 'billOnly' => true, 'ym' => '2026-10', 'date' => '2026-10-31']], 'e1', 'e1', '2026-10') === [0, false]);
Db::q('DELETE FROM user_state WHERE user_id = ?', [$uE]); @unlink(VkBills::file());
$r = $cab('/api/vk/bill', ['acc' => '905614', 'fam' => 'Шевченко', 'place' => 'main']);
ok('кнопка/приложение: страница «форма без полей» (открытый период) — квитанция всё равно берётся (раньше — «форма змінилась»)', $r->status === 200 && (!empty($r->body['doc']) || !empty($r->body['same'])), $r->body);
VkCab::$http = null;
Telegram::$send = null; Telegram::$fetch = null;

echo "\nНапоминания ботом:\n";
$kyiv = fn(string $local) => (new DateTimeImmutable($local, new DateTimeZone('Europe/Kyiv')))->getTimestamp();
ok('16-го в 10:17 по Киеву — вода (за 4 дня до 20-го)', (Reminders::due($kyiv('2026-11-16 10:17'))['kind'] ?? '') === 'water16');
ok('рано утром и в другие дни — ничего', Reminders::due($kyiv('2026-11-16 08:17')) === null && Reminders::due($kyiv('2026-11-15 12:17')) === null);
ok('21-го — тепло (за 4 дня до 25-го); 5, 15, 19, 22-го и 2, 4-го — ничего (одно напоминание, владелец 05.11)', Reminders::due($kyiv('2026-11-21 19:17'))['kind'] === 'heat21'
  && !array_filter(['05', '15', '19', '22'], fn($d) => Reminders::due($kyiv("2026-11-$d 11:17")) !== null) && Reminders::due($kyiv('2026-12-02 11:17')) === null && Reminders::due($kyiv('2026-12-04 11:17')) === null);
$wst = ['places' => [['id' => 'main', 'meter' => ['modelId' => 'sharky774'], 'water' => ['meters' => [['id' => 'h1', 'kind' => 'hot']]]]],
  'readings' => [['id' => 'r1', 'htm' => ['date' => '2026-11-06', 'energy' => '10']]], 'water' => [['id' => 'b', 'place' => 'main', 'date' => '2026-11-01', 'base' => true, 'vals' => ['h1' => '5']]]];
ok('вода: в этом месяце только стартовые — напоминаем', Reminders::needs($wst, 'water16', '2026-11'));
$w2 = $wst; $w2['water'][] = ['id' => 'w', 'place' => 'main', 'date' => '2026-11-10', 'vals' => ['h1' => '7']];
ok('вода: запись этого месяца есть — молчим', !Reminders::needs($w2, 'water16', '2026-11'));
$w3 = $wst; $w3['water'][] = ['id' => 'wo', 'place' => 'main', 'date' => '2026-11-10', 'vals' => ['h1' => '7'], 'own' => true];
$w3['readings'] = [['id' => 'r9', 'htm' => ['date' => '2026-11-06', 'energy' => '10'], 'own' => true]];
ok('«лише для себе» — не передача: вода и тепло этого месяца «для себя» — всё равно напоминаем', Reminders::needs($w3, 'water16', '2026-11') && Reminders::needs($w3, 'heat21', '2026-11'));
ok('тепло: показания в окне 5–25 есть — молчим; в прошлом месяце — напоминаем', !Reminders::needs($wst, 'heat21', '2026-11') && Reminders::needs($wst, 'heat21', '2026-12'));
ok('без водомеров про воду не пишем; выключено в настройках — не пишем', !Reminders::needs(['places' => [['id' => 'main']]], 'water16', '2026-11') && !Reminders::needs($wst + ['remind' => ['off' => true]], 'water16', '2026-11'));
$wg = $wst; $wg['places'][0]['gaps'] = [['id' => 'g1', 'what' => 'h1', 'from' => '2026-11-03', 'to' => ''], ['id' => 'g2', 'what' => 'heat', 'from' => '2026-12-01', 'to' => '2026-12-10']];
ok('лічильник знято (ремонт/повірка): водомір — не нагадуємо; тепло — лише поки знято', !Reminders::needs($wg, 'water16', '2026-11', '2026-11-15')
  && !Reminders::needs($wg, 'heat21', '2026-12', '2026-12-05') && Reminders::needs($wg, 'heat21', '2026-12', '2026-12-22'));
// прибрали лічильник з квартири (removed): про нього не нагадуємо; друга квартира лише з холодною — нагадуємо про воду
$wr = $wst; $wr['places'][0]['meter']['removed'] = '2026-11-02'; $wr['places'][0]['water']['meters'][0]['removed'] = '2026-11-02';
ok('прибраний теплолічильник і водомір — не нагадуємо', !Reminders::needs($wr, 'heat21', '2026-12') && !Reminders::needs($wr, 'water16', '2026-11'));
$wr['places'][] = ['id' => 'p2', 'name' => 'Мамина', 'water' => ['meters' => [['id' => 'c9', 'kind' => 'cold']]]];
ok('друга квартира лише з холодною: вода — нагадуємо, тепло — ні', Reminders::needs($wr, 'water16', '2026-11') && !Reminders::needs($wr, 'heat21', '2026-12'));
// 80-та: регіон за адресою — Львів: без «ХТМ», «до 20-го», «Харківобленерго»; тепло не за ХТМ — не нагадуємо
$lvp = ['id' => 'main', 'address' => 'м. Львів, вул. Городоцька, 10', 'city' => ['n' => 'Львів', 'h' => 'UA46060250000025047', 'r' => 'lv'], 'meter' => ['modelId' => 'sharky774'],
  'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold']]], 'meters' => [['id' => 'e1', 'kind' => 'elec']]];
$lvs = ['places' => [$lvp]];
// 142-а: у Львові в довіднику свої вікна — вода 10 – передостанній робочий, світло 28–3, тепло 25–31 → нагадування за 4 дні до ЇХ кінця, не 16-го/передостаннього
ok('Львів: у фіксовані дні (вода 16-го, світло передостаннього) — не нагадуємо: у постачальників свої вікна; тепло (не ХТМ) 21-го — ні',
  !Reminders::placesDue($lvs, 'water16', '2026-11') && !Reminders::placesDue($lvs, 'elec1', '2026-11') && !Reminders::needs($lvs, 'heat21', '2026-12'));
$lsp = [Reminders::winSpan([10, -2], '2026-11'), Reminders::winSpan([28, 3], '2026-11'), Reminders::winSpan([25, 1], '2026-11'), Reminders::winSpan([1, 3], '2026-11'), Reminders::winSpan([-2, 3], '2026-02'), Reminders::winSpan([25, 31], '2026-11'), Reminders::winSpan([20, 27], '2026-12')];
ok('вікна (як perWin у застосунку): 10–пр.роб. листопада → 27.11 (пт), нагадати 23.11; 28–3 → 03.12, 29.11; 25–1 → 01.12, 27.11; 1–3 → нагадати 1-го; −2…3 у лютому → 27.02–03.03; 25–31 → 30.11, 26.11',
  $lsp[0] === ['b' => '2026-11-10', 'e' => '2026-11-27', 'r' => '2026-11-23'] && $lsp[1] === ['b' => '2026-11-28', 'e' => '2026-12-03', 'r' => '2026-11-29']
  && $lsp[2] === ['b' => '2026-11-25', 'e' => '2026-12-01', 'r' => '2026-11-27'] && $lsp[3]['r'] === '2026-11-01' && $lsp[4] === ['b' => '2026-02-27', 'e' => '2026-03-03', 'r' => '2026-02-27']
  && $lsp[5]['e'] === '2026-11-30' && $lsp[5]['r'] === '2026-11-26' && $lsp[6]['r'] === '2026-12-23', $lsp);
$ld = fn(string $d) => array_column(Reminders::localDue($lvs, $d), 'kind');
ok('Львів: 23.11 — waterL23, 26.11 — heatL26, 29.11 — elecL29; 16.11 і 22.11 — нічого', $ld('2026-11-23') === ['waterL23'] && $ld('2026-11-26') === ['heatL26'] && $ld('2026-11-29') === ['elecL29']
  && $ld('2026-11-16') === [] && $ld('2026-11-22') === [], [$ld('2026-11-23'), $ld('2026-11-26'), $ld('2026-11-29')]);
$lw = Reminders::placesDue($lvs, 'waterL23', '2026-11', '2026-11-23'); $lwt = Reminders::text('waterL23', 'uk', $lw, '2026-11-23')['text'];
$le = Reminders::placesDue($lvs, 'elecL29', '2026-11', '2026-11-29'); $let = Reminders::text('elecL29', 'ru', $le, '2026-11-29')['text'];
$lh = Reminders::placesDue($lvs, 'heatL26', '2026-11', '2026-11-26'); $lht = Reminders::text('heatL26', 'uk', $lh, '2026-11-26');
ok('Львів: вода — «До 27 листопада — 4 дні», Львівводоканал, без «20-го» і бота Водоканалу; світло — «До 3 декабря — 4 дня», Львівенергозбут, без Харкова; тепло — «До 30 листопада», Львівтеплоенерго, одне число, кнопка тепла',
  ($lw[0]['kh'] ?? null) === false && ($lw[0]['e'] ?? '') === '2026-11-27' && str_contains($lwt, 'До 27 листопада — 4 дні') && str_contains($lwt, 'Львівводоканал') && !str_contains($lwt, '20-го') && !str_contains($lwt, 'бота Водоканалу')
  && str_contains($let, 'До 3 декабря — 4 дня') && str_contains($let, 'Львівенергозбут') && !str_contains($let, 'Харьков') && !str_contains($let, 'Харэнерго')
  && str_contains($lht['text'], 'До 30 листопада — 4 дні') && str_contains($lht['text'], 'Львівтеплоенерго') && str_contains($lht['text'], 'одне число') && !str_contains($lht['text'], 'ХТМ') && str_ends_with($lht['url'], '?go=hnew'), [$lw, $lwt, $let, $lht['text']]);
// 143-я: Київ — YASNO приймає з 30 до 3 числа: нагадування 30.11 (elecL30), не харківське elec1; застосунок бере те саме вікно (swin)
$kys = ['places' => [['id' => 'k', 'address' => 'м. Київ, вул. Хрещатик, 1, кв. 1', 'city' => ['n' => 'Київ', 'r' => 'ky'], 'meters' => [['id' => 'e1', 'kind' => 'elec']]]]];
$kyd = array_column(Reminders::localDue($kys, '2026-11-30'), 'kind'); $kyp = Reminders::placesDue($kys, 'elecL30', '2026-11', '2026-11-30');
ok('Київ: світло YASNO 30–3 — 30.11 elecL30 (до 03.12), elec1 — ні', $kyd === ['elecL30'] && ($kyp[0]['e'] ?? '') === '2026-12-03' && !Reminders::placesDue($kys, 'elec1', '2026-11'), [$kyd, $kyp]);
// 144-я: «Свій постачальник» — гараж без адреси, світло кооперативу без строку: жодних нагадувань (ні elec1, ні elecL…); зі строком «до 25» — gasL/elecL21 з його назвою
$gar = ['places' => [['id' => 'g', 'name' => 'Гараж', 'meters' => [['id' => 'e1', 'kind' => 'elec']], 'prov' => ['elec' => ['own' => 1, 'name' => 'ГК «Мотор»', 'due' => 'none']]]]];
$gar2 = $gar; $gar2['places'][0]['prov']['elec']['due'] = 'till'; $gar2['places'][0]['prov']['elec']['till'] = 25;
$gd = array_column(Reminders::localDue($gar2, '2026-11-21'), 'kind'); $gp = Reminders::placesDue($gar2, 'elecL21', '2026-11', '2026-11-21'); $gt = Reminders::text('elecL21', 'uk', $gp, '2026-11-21')['text'];
ok('свій постачальник: без строку — мовчимо; «до 25» — 21.11 elecL21 з назвою, без «за середнім»; elec1 — ні',
  !Reminders::placesDue($gar, 'elec1', '2026-11') && !Reminders::localDue($gar, '2026-11-21') && $gd === ['elecL21'] && !Reminders::placesDue($gar2, 'elec1', '2026-11')
  && str_contains($gt, 'ГК «Мотор»') && str_contains($gt, 'До 25 листопада') && str_contains($gt, 'призначення платежу') && !str_contains($gt, 'середнім'), [$gd, $gp, $gt]);
$own = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'meter' => ['modelId' => 'sharky774'], 'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold']]],
  'prov' => ['water' => ['own' => 1, 'name' => 'ОСББ «Сад»'], 'heat' => ['own' => 1, 'name' => 'Котельня ОСББ']]]]];
ok('свій постачальник води й тепла в Харкові: water16 і heat21 — ні (не Водоканал і не ХТМ)', !Reminders::placesDue($own, 'water16', '2026-11') && !Reminders::needs($own, 'heat21', '2026-11'));
// 177-я: свій постачальник гарячої (place.prov.hot) — гарячі водоміри окремо від Водоканалу: без строку — мовчимо, «до 25» — 21.11 hotL21; water16 — лише за холодні
$hw = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold'], ['id' => 'h1', 'kind' => 'hot']]],
  'prov' => ['hot' => ['own' => 1, 'name' => 'ОСББ «Бойлер»', 'due' => 'none']]]], 'water' => [['id' => 'w1', 'place' => 'main', 'date' => '2026-11-05', 'vals' => ['h1' => '12']]]];
$hw2 = $hw; $hw2['places'][0]['prov']['hot']['due'] = 'till'; $hw2['places'][0]['prov']['hot']['till'] = 25; $hw2['water'] = [['id' => 'w1', 'place' => 'main', 'date' => '2026-11-05', 'vals' => ['c1' => '40']]];
$hw3 = $hw2; $hw3['water'][] = ['id' => 'w2', 'place' => 'main', 'date' => '2026-11-12', 'vals' => ['h1' => '13']];
$hd = array_column(Reminders::localDue($hw2, '2026-11-21'), 'kind'); $hp = Reminders::placesDue($hw2, 'hotL21', '2026-11', '2026-11-21'); $ht = Reminders::text('hotL21', 'uk', $hp, '2026-11-21');
$hwd = BotWidget::data('hotL21', '2026-11', 'uk', $hp, '2026-11-21');
ok('гаряча — свій постачальник: без строку — hotL немає; запис лише гарячої — water16 усе одно (холодної немає); «до 25» — 21.11 hotL21 з назвою, кнопка «Передати показання» → гаряча першою',
  !Reminders::localDue($hw, '2026-11-21') && Reminders::placesDue($hw, 'water16', '2026-11') && $hd === ['hotL21'] && !Reminders::placesDue($hw2, 'water16', '2026-11')
  && str_contains($ht['text'], 'гарячої води') && str_contains($ht['text'], 'ОСББ «Бойлер»') && str_contains($ht['text'], 'До 25 листопада') && $ht['button'] === 'Передати показання' && str_contains($ht['url'], 'go=wnew&k=hot')
  && !Reminders::placesDue($hw3, 'hotL21', '2026-11', '2026-11-21') && ($hwd['t'] ?? '') === 'Показання гарячої води' && ($hwd['e'] ?? '') === '2026-11-25', [$hd, $hp, $ht, $hwd]);
$hw4 = $hw; unset($hw4['places'][0]['prov']); $hw4['water'] = [['id' => 'w1', 'place' => 'main', 'date' => '2026-11-05', 'vals' => ['h1' => '12']]];
ok('гаряча без свого постачальника — як було: будь-який запис води місяця знімає water16', !Reminders::placesDue($hw4, 'water16', '2026-11') && !Reminders::localDue($hw4, '2026-11-21'));
$lv2 = $lvs; $lv2['water'] = [['id' => 'w1', 'place' => 'main', 'date' => '2026-11-12', 'vals' => ['c1' => '5']]];
$lv3 = $lvs; $lv3['water'] = [['id' => 'w1', 'place' => 'main', 'date' => '2026-11-03', 'vals' => ['c1' => '5']]];
ok('Львів: внесли у вікні (12.11) — мовчимо; до вікна (03.11, раніше за 05.11) — нагадуємо; «нагадати завтра» після кінця вікна (28.11) — ні',
  !Reminders::placesDue($lv2, 'waterL23', '2026-11', '2026-11-23') && Reminders::placesDue($lv3, 'waterL23', '2026-11', '2026-11-23') && !Reminders::placesDue($lvs, 'waterL23', '2026-11', '2026-11-28')
  && Reminders::placesDue($lvs, 'waterL23', '2026-11', '2026-11-24'));
$khs = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'meter' => ['modelId' => 'sharky774'], 'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold']]]]]];
// 191-а: попередження про новий тариф (вода Харкова з 01.01.2027 — рішення виконкому від 12.11.2026)
Providers::$today = '2026-11-26';
$tf1 = Reminders::tariffDue($khs, '2026-11-26'); $tfT = $tf1 ? Reminders::tariffText($tf1[0], 'uk') : ['text' => '']; $tfR = $tf1 ? Reminders::tariffText($tf1[0], 'ru') : ['text' => ''];
$khOwn = $khs; $khOwn['places'][0]['prov'] = ['water' => ['supply' => 50]];
$khOff = $khs; $khOff['remind'] = ['off' => true];
$khNoW = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'meter' => ['modelId' => 'sharky774']]]];
ok('тариф: Харків з водоміром 26.11 → tar-water 2027-01, вода 48,63 → 57,50 (+18 %), водовідведення 20,61 → 27,99, підстава — рішення від 12.11.2026; ru — «Основание»',
  count($tf1) === 1 && $tf1[0]['kind'] === 'tar-water' && $tf1[0]['ym'] === '2027-01' && str_contains($tfT['text'], '48,63 → 57,50 ₴/м³ (+18 %)')
  && str_contains($tfT['text'], '20,61 → 27,99') && str_contains($tfT['text'], 'Підстава: рішення виконкому Харківської міської ради від 12.11.2026')
  && str_contains($tfT['text'], 'З 1 січня 2027 дорожчає вода') && str_contains($tfR['text'], 'Основание: решение исполкома') && str_contains($tfR['text'], 'С 1 января 2027'), [$tf1, $tfT['text']]);
ok('тариф: раніше ніж за 45 днів, у день зміни, своя ціна, нагадування вимкнено, без водоміра — мовчимо',
  !Reminders::tariffDue($khs, '2026-11-10') && !Reminders::tariffDue($khs, '2027-01-01') && !Reminders::tariffDue($khOwn, '2026-11-26')
  && !Reminders::tariffDue($khOff, '2026-11-26') && !Reminders::tariffDue($khNoW, '2026-11-26'));
Providers::$today = null;
$kw = Reminders::placesDue($khs, 'water16', '2026-11');
ok('Харків за адресою — як було: «До 20-го», Водоканал; тепло (ХТМ) — нагадуємо; місцевих вікон немає', ($kw[0]['kh'] ?? null) === true && str_contains(Reminders::text('water16', 'uk', $kw)['text'], 'До 20-го') && Reminders::needs($khs, 'heat21', '2026-12')
  && Reminders::localDue($khs, '2026-11-23') === [] && Reminders::localDue($khs, '2026-11-26') === [], $kw);
// вода без відомого вікна (Шептицький) — як раніше: 16-го загальним текстом
$shp = ['id' => 'p2', 'name' => 'Шептицький', 'address' => 'м. Шептицький, вул. Шептицького, 1', 'water' => ['meters' => [['id' => 'c7', 'kind' => 'cold']]]];
$mix = ['places' => [$khs['places'][0], $shp]];
$mt = Reminders::text('water16', 'uk', Reminders::placesDue($mix, 'water16', '2026-11'))['text'];
ok('Харків + Шептицький (вікно води невідоме) в одному повідомленні 16-го — загальний текст без «до 20-го», постачальника не називаємо (різні)', !str_contains($mt, '20-го') && !str_contains($mt, 'постачальник') && str_contains($mt, '«Шептицький»'), $mt);
$bch = ['places' => [['id' => 'b1', 'name' => 'Буча', 'address' => 'м. Буча, вул. Енергетиків, 1', 'water' => ['meters' => [['id' => 'c8', 'kind' => 'cold']]]], ['id' => 'k1', 'name' => 'Київ', 'address' => 'м. Київ, вул. Хрещатик, 1', 'meter' => ['modelId' => 'sharky774']]]];
$bd = Reminders::localDue($bch, '2026-11-26'); $bw = BotWidget::data('waterL26', '2026-11', 'uk', Reminders::placesDue($bch, 'waterL26', '2026-11', '2026-11-26'), '2026-11-26');
ok('Буча 25–30 і Київтеплоенерго 5–31 — обидва 26.11: waterL26 і heatL26 окремо; картка: «Передати до 30.11 · КП «Бучасервіс»», смужка з 25.11', array_column($bd, 'kind') === ['waterL26', 'heatL26']
  && ($bw['s'] ?? '') === 'Передати до 30.11 · КП «Бучасервіс»' && ($bw['b'] ?? '') === '2026-11-25' && ($bw['e'] ?? '') === '2026-11-30' && ($bw['t'] ?? '') === 'Показання води', [$bd, $bw]);
// 112-а: вивіз сміття — довідник (Харків: КВПВ 23,47 з людини), нагадування 10-го за минулий місяць лише тим, хто увімкнув у квартирі
$kl = Providers::lookup('м. Харків, вул. Сумська, 10');
ok('довідник: Харків — вивіз сміття КП «Комплекс з вивозу побутових відходів», 23,47 ₴ з людини, check', ($kl['kinds']['waste']['price'] ?? null) == 23.47 && str_contains((string)($kl['kinds']['waste']['org'] ?? ''), 'Комплекс') && !empty($kl['kinds']['waste']['check']), $kl['kinds']['waste'] ?? null);
$ml = Providers::lookup('смт Мала Данилівка, вул. Академічна, 1');
ok('довідник: Мала Данилівка — КП «Малоданилівський комунальник», 32 ₴ з людини (намір 04.11.2025), телефон', ($ml['kinds']['waste']['price'] ?? null) == 32 && str_contains((string)($ml['kinds']['waste']['org'] ?? ''), 'Малоданилівський') && !empty($ml['kinds']['waste']['phones']), $ml['kinds']['waste'] ?? null);
// 113-я: вивіз сміття в громадах Харківщини
$wl = [];
foreach (['Лозова, вул. Грецька, 1' => [42.0, 45.64, 'Еко-Сан'], 'Чугуїв, вул. Харківська, 1' => [75.43, 83.36, 'Чугуївський комунальний'], 'Мерефа, вул. Дніпровська, 1' => [29.82, 30.05, 'Служба замовника'],
  'Ізюм, вул. Соборна, 1' => [19.23, 23.95, 'Благоустрій'], 'Люботин, вул. Слобожанська, 1' => [29.4, null, null], 'Зміїв, вул. Покровська, 1' => [44.05, 47.44, 'Зміїв-сервіс']] as $a => [$pp, $pv, $og]) {
  $w = Providers::lookup($a)['kinds']['waste'] ?? [];
  if (($w['price'] ?? null) != $pp || ($w['priv'] ?? null) != $pv || ($og && !str_contains((string)($w['org'] ?? ''), $og)) || (empty($w['src']) || empty($w['src_ru']))) $wl[$a] = $w;
}
ok('довідник 113-ї: сміття — Лозова 42 (Еко-Сан, з 01.09.2026), Чугуїв 75,43, Мерефа 29,82, Ізюм 19,23, Люботин 29,40; 115-ї — Зміїв 44,05 / 47,44 (Зміїв-сервіс); у всіх src', !$wl, $wl);
// 116-а: Балаклія — 33,23 / 53,34 з людини + абонплата 10,01 за особовий рахунок (розпорядження МВА № 1899); у нагадуванні — до суми один раз
$bw = Providers::lookup('Балаклія, вул. Жовтнева, 1')['kinds']['waste'] ?? [];
$bS = ['places' => [['id' => 'b', 'address' => 'м. Балаклія, вул. Жовтнева, 1', 'waste' => ['on' => true, 'persons' => 2]]]];
$bd = Reminders::placesDue($bS, 'waste10', '2026-11'); $bt = Reminders::text('waste10', 'uk', $bd, '2026-12-10');
ok('довідник 116-ї: Балаклія — 33,23 / 53,34, абонплата 10,01, з 01.10.2026; нагадування ≈ 76,47 ₴ (2 × 33,23 ₴ + 10,01 ₴ абонплата)',
  ($bw['price'] ?? null) == 33.23 && ($bw['priv'] ?? null) == 53.34 && ($bw['abon'] ?? null) == 10.01 && str_contains((string)($bw['org'] ?? ''), 'Житлокомунсервіс') && !empty($bw['src_ru'])
  && ($bd[0]['sum'] ?? null) == 76.47 && str_contains($bt['text'], '≈ 76,47 ₴ (2 × 33,23 ₴ + 10,01 ₴ абонплата)'), [$bw, $bd, $bt['text'] ?? null]);
$rw = Providers::lookup('Берестин, вул. Історична, 1')['kinds']['waste'] ?? [];
ok('довідник 116-ї: Берестин — Берестинський ККП без суми з людини (тариф за м³), check, 2 телефони, куди платити', str_contains((string)($rw['org'] ?? ''), 'Берестинський') && array_key_exists('price', $rw) && $rw['price'] === null
  && !empty($rw['check']) && count((array)($rw['phones'] ?? [])) === 2 && !empty($rw['pay_ru']), $rw);
$rb = Providers::lookup('Богодухів, вул. Ярослава Мудрого, 1')['kinds']['waste'] ?? [];
ok('довідник 117-ї: Богодухів — КП «Господар», суми з людини немає (тариф за м³), check, з 01.09.2026, куди платити', str_contains((string)($rb['org'] ?? ''), 'Господар') && array_key_exists('price', $rb) && $rb['price'] === null
  && !empty($rb['check']) && !empty($rb['pay']) && str_contains((string)($rb['src'] ?? ''), '№ 445') && (($rb['phones'][0][1] ?? '') === '(05758) 3-23-32'), $rb);   // телефон — 118-а
// 118-а: Златопіль (і стара назва Первомайський) — № 19 від 28.01.2026; Валки — № 175 від 15.06.2026; Золочів — намір КП, check;
// «селище Золочів» — Харківщина, а не місто Золочів на Львівщині (просто «Золочів» — як і було, місто, Харківщина — у «Не той?»)
$zw = Providers::lookup('Первомайський, вул. Соборна, 1')['kinds']['waste'] ?? []; $vw = Providers::lookup('м. Валки, вул. Харківська, 1')['kinds']['waste'] ?? [];
$zs = Providers::lookup('селище Золочів, вул. Сумська, 1'); $zl = Providers::lookup('Золочів, вул. Сумська, 1');
ok('довідник 118-ї: Златопіль 30,59 / 33,46 з 01.02.2026 · Валки 64,70 / 67,94, 2 телефони · «смт Золочів» → Харківщина, 33,00, check · «Золочів» → Львівщина, Харківщина в «Не той?»',
  ($zw['price'] ?? null) == 30.59 && ($zw['priv'] ?? null) == 33.46 && ($zw['from'] ?? '') === '2026-02-01' && empty($zw['check']) && str_contains((string)($zw['src'] ?? ''), '№ 19')
  && ($vw['price'] ?? null) == 64.7 && ($vw['priv'] ?? null) == 67.94 && count((array)($vw['phones'] ?? [])) === 2 && !empty($vw['src_ru'])
  && ($zs['place']['r'] ?? '') === 'kh' && ($zs['kinds']['waste']['price'] ?? null) == 33.0 && !empty($zs['kinds']['waste']['check'])
  && ($zl['place']['r'] ?? '') === 'lv' && in_array('kh', array_column((array)($zl['alts'] ?? []), 'r'), true), [$zw, $vw, $zs['place'] ?? $zs, $zl['place'] ?? $zl]);
// 119-а: Пісочин (№ 08/9-26, з 01.05.2026; новий тариф оголошено 01.10 — check), Дергачі (повідомлення КП, вересень 2026 — check),
// Сахновщина (виконком 08.05.2026, з 01.06.2026), Солоницівка (тариф 2021 скасовано 18.06.2026, нового немає — price null, check)
$pw9 = Providers::lookup('Песочин, ул. Транспортная 2')['kinds']['waste'] ?? []; $dw9 = Providers::lookup('м. Дергачі, вул. Сумський шлях, 1')['kinds']['waste'] ?? [];
$sw9 = Providers::lookup('смт Сахновщина, вул. Шевченка, 1')['kinds']['waste'] ?? []; $lw9 = Providers::lookup('Солоницівка, вул. Сумський шлях, 3')['kinds']['waste'] ?? [];
ok('довідник 119-ї: Пісочин 48,60 / 50,38 з 01.05.2026, check · Дергачі 33 / 30, check · Сахновщина 30 з 01.06.2026 · Солоницівка — без суми, check, куди платити',
  ($pw9['price'] ?? null) == 48.6 && ($pw9['priv'] ?? null) == 50.38 && ($pw9['from'] ?? '') === '2026-05-01' && !empty($pw9['check']) && str_contains((string)($pw9['src'] ?? ''), '№ 08/9-26') && (($pw9['phones'][0][1] ?? '') === '(075) 112-78-80')
  && ($dw9['price'] ?? null) == 33.0 && ($dw9['priv'] ?? null) == 30.0 && !empty($dw9['check']) && str_contains((string)($dw9['org'] ?? ''), 'Дергачіекоресурс')
  && ($sw9['price'] ?? null) == 30.0 && !isset($sw9['priv']) && ($sw9['from'] ?? '') === '2026-06-01' && empty($sw9['check'])
  && str_contains((string)($lw9['org'] ?? ''), 'Солоницівське ЖЕГ') && array_key_exists('price', $lw9) && $lw9['price'] === null && !empty($lw9['check']) && !empty($lw9['pay_ru']), [$pw9, $dw9, $sw9, $lw9]);
// 142-а: Краснокутськ (ВУЖКГ, № 134 від 30.04.2026 + абонплата 20 ₴), Південне (КП «Благоустрій смт Буди», № 165 від 10.06.2026), Рогань і Докучаєвське (ЖЕУ «Докучаївське», № 897 від 30.09.2024),
// Слобожанське (КП «Комунальник», № 1 від 15.01.2025 — за нормами КП); нагадування Краснокутська: 2 × 30,00 + 20,00 абонплата
$w142 = []; foreach (['смт Краснокутськ, вул. Миру, 1' => [30.0, 29.7, 20.0, 'ВУЖКГ'], 'м. Південне, вул. Гагаріна, 1' => [55.43, null, null, 'Благоустрій смт Буди'], 'селище Буди, вул. Залізнична, 1' => [55.43, null, null, 'Благоустрій смт Буди'],
  'Рогань, вул. Роганська, 1' => [54.32, 57.72, null, 'Докучаївське'], 'Докучаєвське, вул. Центральна, 1' => [54.32, 57.72, null, 'Докучаївське'], 'Слобожанське, вул. Дружби, 1' => [38.79, 45.87, null, 'Комунальник']] as $a => [$pp, $pv, $ab, $og]) {
  $w = Providers::lookup($a)['kinds']['waste'] ?? [];
  if (($w['price'] ?? null) != $pp || ($w['priv'] ?? null) != $pv || ($w['abon'] ?? null) != $ab || !str_contains((string)($w['org'] ?? ''), $og) || empty($w['src']) || empty($w['src_ru']) || empty($w['from'])) $w142[$a] = $w;
}
$kS = ['places' => [['id' => 'k', 'address' => 'смт Краснокутськ, вул. Миру, 1', 'waste' => ['on' => true, 'persons' => 2]]]];
$kd = Reminders::placesDue($kS, 'waste10', '2026-11');
ok('довідник 142-ї: сміття — Краснокутськ 30,00 / 29,70 + абонплата 20,00, Південне й Буди 55,43, Рогань і Докучаєвське 54,32 / 57,72, Слобожанське 38,79 / 45,87; у всіх src і from; нагадування Краснокутськ ≈ 80,00 ₴',
  !$w142 && ($kd[0]['sum'] ?? null) == 80.0, [$w142, $kd]);
// 143-я: Кегичівка — намір ККП «Кегичівка – Сервіс плюс» 28,90 / 35,10 з 01.06.2024 (check); Нова Водолага — від домоволодінь безкоштовно (Служба благоустрою), ціни немає
$kw = Providers::lookup('смт Кегичівка, вул. Волошина, 1')['kinds']['waste'] ?? []; $nw = Providers::lookup('Нова Водолага, вул. Гагаріна, 1')['kinds']['waste'] ?? [];
ok('довідник 143-ї: сміття — Кегичівка 28,90 / 35,10 (check), Нова Водолага — безкоштовно, без ціни, з поясненням',
  ($kw['price'] ?? null) == 28.9 && ($kw['priv'] ?? null) == 35.1 && !empty($kw['check']) && str_contains((string)($kw['org'] ?? ''), 'Кегичівка') && !empty($kw['src_ru'])
  && array_key_exists('price', $nw) && $nw['price'] === null && !empty($nw['check']) && str_contains((string)($nw['note'] ?? ''), 'безкоштовний') && str_contains((string)($nw['org'] ?? ''), 'Служба благоустрою'), [$kw, $nw]);
$d10 = Reminders::kindOn(new DateTimeImmutable('2026-12-10 12:00', new DateTimeZone('Europe/Kyiv')));
ok('10.12 — waste10 за листопад; «найближче» його пропускає (лише показання)', $d10 === ['waste10', '2026-11'] && (Reminders::next(strtotime('2026-12-06 12:00:00 Europe/Kyiv'))['kind'] ?? '') === 'water16', $d10);
$wsS = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'waste' => ['on' => true, 'persons' => 3]], ['id' => 'p2', 'name' => 'Мамина', 'address' => 'смт Мала Данилівка, вул. Академічна, 1', 'water' => ['persons' => 2], 'waste' => ['on' => true, 'remindOff' => true]], ['id' => 'p3', 'name' => 'Дача']]];
$wsd = Reminders::placesDue($wsS, 'waste10', '2026-11');
ok('сміття: лише увімкнені й не вимкнені квартири; сума 3 × 23,47 = 70,41', array_column($wsd, 'id') === ['main'] && $wsd[0]['sum'] == 70.41 && $wsd[0]['n'] === 3, $wsd);
$wsS['places'][1]['waste']['remindOff'] = false; $wsS['places'][1]['waste']['price'] = 35;
$wsd2 = Reminders::placesDue($wsS, 'waste10', '2026-11'); $wst2 = Reminders::text('waste10', 'uk', $wsd2, '2026-12-10');
ok('сміття: друга квартира — люди з води (2), своя ціна 35 → 70,00; текст «за листопад», обидві з кнопками ?go=waste&place=', ($wsd2[1]['sum'] ?? null) == 70.0 && str_contains($wst2['text'], 'Вивіз сміття за листопад') && str_contains($wst2['text'], '«Мамина»: ≈ 70,00 ₴ (2 × 35,00 ₴)')
  && count($wst2['buttons']) === 2 && str_ends_with($wst2['buttons'][1][1], '?go=waste&place=p2'), [$wsd2, $wst2]);
$wst3 = Reminders::text('waste10', 'ru', [['id' => 'main', 'label' => 'Моя квартира', 'all' => 1, 'org' => null, 'n' => null, 'price' => null, 'sum' => null, 'pay' => '', 'pay_ru' => '']], '2026-12-10');
ok('сміття: суми не знаємо — «сумма — в платёжке», одна квартира без назви', str_contains($wst3['text'], 'Вывоз мусора за ноябрь') && str_contains($wst3['text'], 'сумма — в платёжке') && !str_contains($wst3['text'], '«Моя'), $wst3);
// 115-а: оплату за листопад уже записали (за кілька місяців наперед, з жовтня) — 10.12 не нагадуємо; видалена оплата не рахується
$wsP = $wsS; $wsP['places'][0]['waste']['pays'] = [['id' => 'a', 'ym' => '2026-10', 'n' => 2, 'date' => '2026-11-12', 'amount' => 140.82], ['id' => 'b', 'ym' => '2026-11', 'date' => '2026-12-01', 'amount' => 70, 'deleted' => true]];
$wsP['places'][1]['waste']['pays'] = [['id' => 'c', 'ym' => '2026-11', 'date' => '2026-12-02', 'amount' => 70, 'deleted' => true]];
ok('сміття: листопад сплачено наперед (жовтень–листопад) — «Моя» без нагадування, «Мамина» (оплату видалили) — з ним', array_column(Reminders::placesDue($wsP, 'waste10', '2026-11'), 'id') === ['p2']
  && Reminders::wastePaid(['pays' => [['ym' => '2026-11', 'n' => 3]]], '2027-01') && !Reminders::wastePaid(['pays' => [['ym' => '2026-11', 'n' => 3]]], '2027-02'), Reminders::placesDue($wsP, 'waste10', '2026-11'));
// несколько квартир (этап 2): одно сообщение со списком квартир, кнопка в каждую; выключатель у квартиры
$wm = $wst; $wm['places'][] = ['id' => 'p2', 'name' => 'Мамина', 'water' => ['meters' => [['id' => 'c9', 'kind' => 'cold']]]];
$pd = Reminders::placesDue($wm, 'water16', '2026-11');
ok('две квартиры без воды за месяц — обе в списке, без названия — «Моя квартира»', array_column($pd, 'label') === ['Моя квартира', 'Мамина'] && $pd[0]['all'] === 2, $pd);
$wm2 = $wm; $wm2['places'][1]['remindOff'] = true;
ok('квартира выключена (remindOff) — про неё молчим, про другую — пишем', array_column(Reminders::placesDue($wm2, 'water16', '2026-11'), 'id') === ['main']);
$wm3 = $wm2; $wm3['places'][0]['remindOff'] = true;
ok('обе выключены — не пишем вовсе', !Reminders::needs($wm3, 'water16', '2026-11'));
$tx = Reminders::text('water16', 'uk', $pd);
ok('текст: «Квартири: «Моя квартира», «Мамина»», кнопка в каждую (?go=wnew&k=cold&place=…)', str_contains($tx['text'], 'Квартири: «Моя квартира», «Мамина»') && count($tx['buttons']) === 2
  && str_ends_with($tx['buttons'][1][1], '?go=wnew&k=cold&place=p2') && $tx['buttons'][1][0] === 'Передати показання — Мамина', $tx);
$tx1 = Reminders::text('heat21', 'ru', [['id' => 'p2', 'label' => 'Мамина', 'all' => 2]]);
ok('одна из двух ждёт — «Квартира: «Мамина»», кнопка с place', str_contains($tx1['text'], 'Квартира: «Мамина»') && count($tx1['buttons']) === 1 && str_ends_with($tx1['url'], '?go=hnew&place=p2'), $tx1);
$tx0 = Reminders::text('water16', 'uk', Reminders::placesDue($wst, 'water16', '2026-11'));
ok('одна квартира — как раньше: без списка, кнопка без place', !str_contains($tx0['text'], 'Квартира') && count($tx0['buttons']) === 1 && str_ends_with($tx0['url'], '?go=wnew&k=cold') && $tx0['button'] === 'Передати показання', $tx0);
$rm = new Browser('10.0.13.1'); $rm->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7777, 'first_name' => 'Нагадай'])]);
$put = $rm->req('PUT', '/api/state', ['state' => $wst + ['remind' => ['lang' => 'ru']], 'baseVersion' => 0]);
$sent = []; Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
$res = Reminders::run($kyiv('2026-11-16 10:17'));
$mine = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7777'));
ok('рассылка: человеку с водомерами — по-русски, кнопка открывает ввод воды', $put->status === 200 && count($mine) === 1 && str_contains($mine[0][1]['text'], 'Водоканал') && str_contains($mine[0][1]['text'], 'Настройках')
  && ($mine[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?go=wnew&k=cold', $mine);
$n1 = count($sent); Reminders::run($kyiv('2026-11-16 11:17'));
ok('через час — повторно не шлём', count($sent) === $n1);
$rm2 = new Browser('10.0.13.2'); $rm2->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7788, 'first_name' => 'Дві'])]);
$rm2->req('PUT', '/api/state', ['state' => $wm, 'baseVersion' => 0]);
$sent = []; Reminders::run($kyiv('2026-11-16 12:17'));
$two = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7788'));
$kb = $two[0][1]['reply_markup']['inline_keyboard'] ?? [];
ok('рассылка двум квартирам: одно сообщение, две кнопки — по одной на квартиру', count($two) === 1 && count($kb) === 2 && str_ends_with($kb[1][0]['web_app']['url'], '&place=p2') && str_contains($two[0][1]['text'], 'Мамина'), $two);
$row = Db::one("SELECT status FROM reminders_sent WHERE user_id = (SELECT user_id FROM user_identities WHERE external_id = '7777') AND kind = 'water16'");
ok('итог доставки записан: ok', ($row['status'] ?? '') === 'ok', $row);
// 142-а: Буча (вода 25–30) — 26.11 о 10:17 своє нагадування waterL26 (разом із 16-м у Харкові не плутається), позначка kind+ym, через годину — не дублюємо
$rmB = new Browser('10.0.13.3'); $rmB->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7791, 'first_name' => 'Буча'])]);
$rmB->req('PUT', '/api/state', ['state' => ['readings' => [], 'water' => [], 'places' => [['id' => 'b1', 'address' => 'м. Буча, вул. Енергетиків, 1', 'water' => ['meters' => [['id' => 'c8', 'kind' => 'cold']]]]]], 'baseVersion' => 0]);
$sent = []; $rB = Reminders::run($kyiv('2026-11-26 10:17')); $mB = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7791'));
$n2 = count($sent); Reminders::run($kyiv('2026-11-26 11:17'));
$sB = Db::one("SELECT kind, ym, status FROM reminders_sent WHERE user_id = (SELECT user_id FROM user_identities WHERE external_id = '7791')");
ok('Буча: 26.11 — «До 30 листопада — 4 дні … (КП «Бучасервіс»)», кнопка воды; reminders_sent waterL26 2026-11 ok; через годину — не повторюємо; 16.11 Бучі — нічого',
  count($mB) === 1 && str_contains($mB[0][1]['text'], 'До 30 листопада — 4 дні') && str_contains($mB[0][1]['text'], 'Бучасервіс') && ($sB['kind'] ?? '') === 'waterL26' && ($sB['ym'] ?? '') === '2026-11'
  && ($sB['status'] ?? '') === 'ok' && count($sent) === $n2 && in_array([Db::one("SELECT user_id FROM user_identities WHERE external_id = '7791'")['user_id'], 'waterL26', 'ok', '2026-11'], array_map(fn($x) => [(string)$x[0], $x[1], $x[2], $x[3]], $rB), false)
  && !array_filter($res, fn($x) => (string)$x[0] === (string)Db::one("SELECT user_id FROM user_identities WHERE external_id = '7791'")['user_id']), [$mB, $sB, $rB]);
// cron (CLI) без app_url: HTTP_HOST нет — адрес из вебхука бота, а не https://localhost (02.11.2026 elec2 → error)
$cfgKeep = ['app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret'];
$hostKeep = $_SERVER['HTTP_HOST'] ?? null; unset($_SERVER['HTTP_HOST']);
Cfg::set(['app_url' => '', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret']);
$hookCalls = 0; Telegram::$send = function ($m, $p, $tok = null) use (&$sent, &$hookCalls) { if ($m === 'getWebhookInfo') { $hookCalls++; return ['ok' => true, 'result' => ['url' => 'https://pokabot.xyz/teplo_test/api/bot/webhook']]; } $sent[] = [$m, $p]; return ['ok' => true]; };
ok('cron без app_url: адрес сайта — из вебхука бота (один запрос)', Cfg::appUrl() === 'https://pokabot.xyz/teplo_test/' && Cfg::appUrl() === 'https://pokabot.xyz/teplo_test/' && $hookCalls === 1 && Cfg::appUrlKnown(), Cfg::appUrl());
$tx2 = Reminders::text('heat21', 'uk');
ok('кнопка напоминания — на настоящий адрес, не localhost', $tx2['url'] === 'https://pokabot.xyz/teplo_test/?go=hnew', $tx2['url']);
// 77-я: узнанный адрес хранится в SITE_DATA/cache/app_url — сбой getWebhookInfo (сеть, 5xx) кнопки не снимает
ok('узнанный по вебхуку адрес записан в cache/app_url', @file_get_contents(Cfg::data() . '/cache/app_url') === 'https://pokabot.xyz/teplo_test/');
Cfg::set(['app_url' => '', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret']);
Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { if ($m === 'getWebhookInfo') return []; $sent[] = [$m, $p]; return ['ok' => true]; };
ok('getWebhookInfo не ответил — адрес из cache/app_url, кнопки остаются', Cfg::appUrl() === 'https://pokabot.xyz/teplo_test/' && Cfg::appUrlKnown(), Cfg::appUrl());
@file_put_contents(Cfg::data() . '/cache/app_url', 'https://localhost/');
Cfg::set(['app_url' => '', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret']);
ok('в cache/app_url заглушка localhost — не верим', !Cfg::appUrlKnown(), Cfg::appUrl());
@unlink(Cfg::data() . '/cache/app_url');
Cfg::set(['app_url' => '', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret']);
Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { if ($m === 'getWebhookInfo') return ['ok' => true, 'result' => ['url' => '']]; $sent[] = [$m, $p]; return ['ok' => true]; };
ok('вебхука нет — адрес неизвестен (кнопок не будет, текст дойдёт)', !Cfg::appUrlKnown());
Db::q("DELETE FROM reminders_sent WHERE kind = 'water16'"); $sent = []; Reminders::run($kyiv('2026-11-16 13:17'));
$nb = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7777'));
ok('…и напоминание уходит без кнопки, а не с ошибкой', count($nb) === 1 && !isset($nb[0][1]['reply_markup']), $nb);
if ($hostKeep !== null) $_SERVER['HTTP_HOST'] = $hostKeep;
Cfg::set($cfgKeep); Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
ok('ближайшее после 4 ноября — 16-е, вода; 16-го в 21:00 — 21-е, тепло; 25.11 — 29.11, свет; 30.11 — 1.12, газ за ноябрь', Reminders::next($kyiv('2026-11-04 20:54')) === ['date' => '2026-11-16', 'kind' => 'water16', 'ym' => '2026-11']
  && Reminders::next($kyiv('2026-11-16 21:00')) === ['date' => '2026-11-21', 'kind' => 'heat21', 'ym' => '2026-11'] && Reminders::next($kyiv('2026-11-25 12:00'))['kind'] === 'elec1' && Reminders::next($kyiv('2026-11-30 21:00')) === ['date' => '2026-12-01', 'kind' => 'gas1', 'ym' => '2026-11']);
// світло: передостанній день місяця (вікно відкрилось) і 2-ге (завтра останній), ym — місяць, за який показання
ok('свет: 29.11 — elec1 за ноябрь (за 4 дня до 3.12), 2.12 — ничего, 27.02.2027 — elec1; 2.11 после 20:00 → следующее 16-е', (Reminders::due($kyiv('2026-11-29 10:17')) ?? []) === ['ym' => '2026-11', 'kind' => 'elec1']
  && Reminders::due($kyiv('2026-12-02 12:17')) === null && (Reminders::due($kyiv('2027-02-27 10:17'))['kind'] ?? '') === 'elec1'
  && Reminders::next($kyiv('2026-11-02 20:30'))['date'] === '2026-11-16' && Reminders::elecWindow('2026-11') === ['2026-11-29', '2026-12-03']);
$es = ['places' => [['id' => 'main', 'meters' => [['id' => 'e1', 'kind' => 'elec', 'zones' => 2]]], ['id' => 'p2', 'name' => 'Мамина', 'meters' => [['id' => 'e2', 'kind' => 'elec', 'removed' => '2026-10-01']]]],
  'mrecs' => [['id' => 'b', 'place' => 'main', 'meter' => 'e1', 'date' => '2026-11-29', 'base' => true, 'z' => ['day' => '1', 'night' => '1']]]];
ok('свет: только стартовые в окне — напоминаем; прибранный счётчик — нет', array_column(Reminders::placesDue($es, 'elec1', '2026-11'), 'id') === ['main']);
$es['mrecs'][] = ['id' => 'o', 'place' => 'main', 'meter' => 'e1', 'date' => '2026-11-30', 'own' => true, 'z' => ['day' => '3', 'night' => '1']];
ok('свет: показания «лише для себе» в окне — всё равно напоминаем', Reminders::needs($es, 'elec1', '2026-11'));
$ws = ['places' => [['id' => 'main', 'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold']]]]], 'water' => [['id' => 'w', 'place' => 'main', 'date' => '2026-11-10', 'own' => true, 'vals' => ['c1' => '5']]]];
ok('вода: только «лише для себе» в месяце — напоминаем', Reminders::needs($ws, 'water16', '2026-11'));
$es['mrecs'][] = ['id' => 'r', 'place' => 'main', 'meter' => 'e1', 'date' => '2026-12-01', 'z' => ['day' => '5', 'night' => '2']];
ok('свет: показания 1.12 (в окне за ноябрь) — молчим; за декабрь — напоминаем', !Reminders::needs($es, 'elec1', '2026-11') && Reminders::needs($es, 'elec1', '2026-12'));
// газ: 1-го і 4-го за попередній місяць; вікно — з 28-го по 5-те
$gs = ['places' => [['id' => 'main', 'meters' => [['id' => 'g1', 'kind' => 'gas']]]], 'mrecs' => []];
ok('газ: 1.12 — gas1 за ноябрь (за 4 дня до 5-го), 4.12 — ничего; окно 28.11–5.12', (Reminders::due($kyiv('2026-12-01 10:17')) ?? []) === ['ym' => '2026-11', 'kind' => 'gas1'] && Reminders::due($kyiv('2026-12-04 15:17')) === null && Reminders::gasWindow('2026-11') === ['2026-11-28', '2026-12-05']);
ok('газ: без показаний — напоминаем; показания 30.11 (SMS с 28-го) — молчим', Reminders::needs($gs, 'gas1', '2026-11') && !Reminders::needs(array_merge($gs, ['mrecs' => [['id' => 'x', 'place' => 'main', 'meter' => 'g1', 'date' => '2026-11-30', 'z' => ['all' => '5']]]]), 'gas1', '2026-11'));
ok('газ: кнопка ?go=gnew, до 27.11 — про SMS 4647', str_ends_with(Reminders::text('gas1', 'uk', Reminders::placesDue($gs, 'gas1', '2026-11'))['url'], '?go=gnew') && str_contains(Reminders::text('gas1', 'ru', [], '2026-11-01')['text'], '4647'));
$g12 = [Reminders::text('gas1', 'uk', [], '2026-12-01')['text'], Reminders::text('gas1', 'ru', [], '2026-12-01')['text']];
ok('газ: с 28.11 (SMS 4647 закрыли) — без SMS, «Куб» и 0 800 303 104', !str_contains($g12[0] . $g12[1], '4647') && !str_contains($g12[0] . $g12[1], 'SMS') && str_contains($g12[0], '«Куб»') && str_contains($g12[1], '0 800 303 104'), $g12);
$te = Reminders::text('elec1', 'uk', Reminders::placesDue($es, 'elec1', '2026-12'));
ok('свет: текст про Харківобленерго, кнопка ?go=enew', str_contains($te['text'], 'Харківобленерго') && str_contains($te['url'], '?go=enew&place=main') && str_starts_with($te['button'], 'Передати показання'), $te);
ok('ответы Telegram: 403 → blocked, нет чата → no_chat, сбой связи/429 → повторить', Reminders::status(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user']) === 'blocked'
  && Reminders::status(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']) === 'no_chat' && Reminders::status([]) === null && Reminders::status(['ok' => false, 'error_code' => 429]) === null);
$pv = Reminders::preview('heat21', '2026-12'); $me7 = array_values(array_filter($pv, fn($x) => $x['lang'] === 'ru'));
ok('предпросмотр на 21 декабря: человек в списке, ещё не отправлено', count($me7) === 1 && $me7[0]['sent'] === null, $pv);
$tries = 0; Telegram::$send = function () use (&$tries) { $tries++; return []; };
Reminders::run($kyiv('2026-12-21 10:17'));
$cnt = fn() => (int)(Db::one("SELECT COUNT(*) n FROM reminders_sent WHERE kind = 'heat21' AND ym = '2026-12'")['n'] ?? 0);
ok('сбой связи — отметки нет, через час повтор', $tries >= 1 && $cnt() === 0);
Telegram::$send = fn() => ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot can\'t initiate conversation with a user'];
Reminders::run($kyiv('2026-12-21 11:17'));
$bl = Db::q("SELECT status FROM reminders_sent WHERE kind = 'heat21' AND ym = '2026-12'")->fetchAll(PDO::FETCH_COLUMN);
ok('не нажимал «Старт» — blocked, больше не пробуем', $bl && !array_diff($bl, ['blocked']), $bl);
// 120-а: нагадування — карткою-віджетом (Bot API 10.4): «Оплатив» пише оплату в історію, «Нагадати завтра», свіжий стан при показі
BotWidget::$off = false;
ok('картка: код ≤ 4096 байт після zlib 9, без зовнішніх адрес', BotWidget::packed() < 4096 && !preg_match('~https?://~', BotWidget::HTML), BotWidget::packed());
$x_wg = new Browser('10.0.13.21'); $x_wg->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7799, 'first_name' => 'Картка'])]);
$x_wgS = ['places' => [['id' => 'main', 'address' => 'м. Харків, вул. Сумська, 10', 'waste' => ['on' => true, 'persons' => 3]]], 'readings' => [], 'remind' => ['lang' => 'uk']];
$x_wg->req('PUT', '/api/state', ['state' => $x_wgS, 'baseVersion' => 0]);
$sent = []; $x_mid = 500; Telegram::$send = function ($m, $p, $tok = null) use (&$sent, &$x_mid) { $sent[] = [$m, $p, ++$x_mid]; return ['ok' => true, 'result' => ['message_id' => $x_mid]]; };
Reminders::run($kyiv('2026-12-10 10:17'));
$x_wc = array_values(array_filter($sent, fn($x) => (string)($x[1]['chat_id'] ?? '') === '7799'));
$x_wcd = json_decode((string)($x_wc[0][1]['chat_data'] ?? ''), true);
ok('10.12: вивіз сміття — sendWidget: код, chat_data (листопад, ≈ 70,41 ₴), підпис і кнопка застосунку під карткою', count($x_wc) === 1 && $x_wc[0][0] === 'sendWidget' && !empty($x_wc[0][1]['allow_queries'])
  && ($x_wcd['k'] ?? '') === 'waste10' && ($x_wcd['ym'] ?? '') === '2026-11' && ($x_wcd['p'][0]['v'] ?? '') === '≈ 70,41 ₴' && ($x_wcd['e'] ?? '') === '2026-12-20'
  && str_contains((string)$x_wc[0][1]['caption'], 'Вивіз сміття за листопад') && str_contains((string)($x_wc[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? ''), '?go=waste'), $x_wc);
BotWidget::$now = $kyiv('2026-12-10 11:20');
$x_wq = function (string $data, int $msg) { return Api::handle(new Req('POST', '/api/bot/webhook', ['REMOTE_ADDR' => '149.154.167.1', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'hook-secret'], [],
  json_encode(['update_id' => 9, 'widget_query' => ['id' => 'q' . $data, 'from' => ['id' => 7799, 'first_name' => 'Картка'], 'chat' => ['id' => 7799, 'type' => 'private'], 'message_id' => $msg, 'data' => $data]]))); };
$sent = []; $x_wq('paid:0', $x_wc[0][2]);
$x_wa = array_values(array_filter($sent, fn($x) => $x[0] === 'answerWidgetQuery')); $x_wad = json_decode((string)($x_wa[0][1]['data'] ?? ''), true);
$x_wst = json_decode((string)Db::one("SELECT s.data FROM user_state s JOIN user_identities i ON i.user_id = s.user_id WHERE i.external_id = '7799'")['data'], true);
$x_wpay = $x_wst['places'][0]['waste']['pays'][0] ?? [];
ok('«Оплатив» — оплата за листопад 70,41 у стані (src bot), картка «✓ Оплачено», стан збережено в повідомленні', ($x_wad['p'][0]['d'] ?? 0) === 1 && str_starts_with((string)($x_wad['p'][0]['x'] ?? ''), 'Оплачено')
  && ($x_wpay['ym'] ?? '') === '2026-11' && ($x_wpay['amount'] ?? null) == 70.41 && ($x_wpay['src'] ?? '') === 'bot' && count(array_filter($sent, fn($x) => $x[0] === 'editMessageWidgetData')) === 1, [$sent, $x_wpay]);
$sent = []; $x_wq('paid:0', $x_wc[0][2]);
ok('другий дотик «Оплатив» — без другої оплати', count($x_wst['places'][0]['waste']['pays']) === 1 && count(json_decode((string)Db::one("SELECT s.data FROM user_state s JOIN user_identities i ON i.user_id = s.user_id WHERE i.external_id = '7799'")['data'], true)['places'][0]['waste']['pays']) === 1);
// нагадати завтра: ще не оплатили (друга людина) → завтра о 10:17 картка ще раз; оплатили — мовчимо
$x_wg2 = new Browser('10.0.13.22'); $x_wg2->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7800, 'first_name' => 'Завтра'])]);
$x_wg2->req('PUT', '/api/state', ['state' => $x_wgS, 'baseVersion' => 0]);
Db::q("DELETE FROM reminders_sent WHERE kind = 'waste10'"); $sent = []; Reminders::run($kyiv('2026-12-10 11:17'));
$x_w2 = array_values(array_filter($sent, fn($x) => (string)($x[1]['chat_id'] ?? '') === '7800'));
$sent = []; Api::handle(new Req('POST', '/api/bot/webhook', ['REMOTE_ADDR' => '149.154.167.1', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'hook-secret'], [],
  json_encode(['update_id' => 10, 'widget_query' => ['id' => 'qz', 'from' => ['id' => 7800], 'chat' => ['id' => 7800, 'type' => 'private'], 'message_id' => $x_w2[0][2] ?? 0, 'data' => 'later']])));
$x_wzd = json_decode((string)(array_values(array_filter($sent, fn($x) => $x[0] === 'answerWidgetQuery'))[0][1]['data'] ?? ''), true);
$sent = []; $x_sz0 = Reminders::runSnooze($kyiv('2026-12-10 18:17')); $x_sz1 = Reminders::runSnooze($kyiv('2026-12-11 10:17'));
ok('«Нагадати завтра» — «Нагадаю 11.12 о 10:00»; того ж дня — ні, 11.12 о 10:17 — картка ще раз, потім запис прибрано',
  str_starts_with((string)($x_wzd['z'] ?? ''), '11.12') && $x_sz0 === [] && count($x_sz1) === 1 && ($x_sz1[0][2] ?? '') === 'ok' && ($sent[0][0] ?? '') === 'sendWidget' && Db::one('SELECT COUNT(*) n FROM reminder_snooze')['n'] == 0, [$x_wzd, $x_sz1, $sent]);
// Telegram відмовив у картці — звичайне повідомлення
Db::q("DELETE FROM reminders_sent WHERE kind = 'waste10'"); $sent = [];
Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return $m === 'sendWidget' ? ['ok' => false, 'description' => 'Bad Request: method not found'] : ['ok' => true, 'result' => ['message_id' => 1]]; };
Reminders::run($kyiv('2026-12-10 12:17'));
$x_wf = array_values(array_filter($sent, fn($x) => (string)($x[1]['chat_id'] ?? '') === '7800'));
ok('sendWidget не пройшов — те саме нагадування звичайним повідомленням', count($x_wf) === 2 && $x_wf[1][0] === 'sendMessage' && str_contains((string)$x_wf[1][1]['text'], 'Вивіз сміття'), $x_wf);
ok('вебхук приймає widget_query (перелік оновлень, HOOK_V)', in_array('widget_query', Telegram::UPDATES, true) && Telegram::HOOK_V >= 2);
BotWidget::$off = true; BotWidget::$now = null;
Telegram::$send = null;
Cfg::set(['app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret', 'admins' => ['emails' => ['boss@example.ua']]]);
$boss = new Browser('10.0.13.9'); $boss->req('POST', '/api/auth/login', ['email' => 'boss@example.ua', 'password' => 'boss pass 123']);
$ar = $boss->req('GET', '/api/admin/reminders');
ok('/admin: вкладка напоминаний — ближайшее, журнал с итогами', $ar->status === 200 && !empty($ar->body['next']['date']) && count(array_filter($ar->body['log'], fn($x) => $x['status'] === 'blocked')) >= 1, $ar->body['next'] ?? $ar->status);
@unlink(Cron::file()); $h0 = (new Browser('10.0.13.8'))->req('GET', '/api/health');
Cron::write(['last' => gmdate('c', time() - 120)]); $h1 = (new Browser('10.0.13.7'))->req('GET', '/api/health');
ok('/api/health: cron ни разу → null, был 2 мин назад → ~120 с', $h0->body['cronAgo'] === null && abs(($h1->body['cronAgo'] ?? 0) - 120) <= 2, [$h0->body, $h1->body]);
ok('/api/health: пересланные ответы ботов — только счёт по боту и итогу, без текстов', (((array)$h1->body['fwd'])['obl ok'] ?? 0) >= 1 && (((array)$h1->body['fwd'])['vk ok'] ?? 0) >= 1 && !preg_match('/прийнят|збережен/iu', json_encode($h1->body['fwd'], JSON_UNESCAPED_UNICODE)), $h1->body['fwd'] ?? null);

echo "\nГрафики отключений света (ГПВ Харьковоблэнерго, синтетический файл в формате OE_OUTAGE_DATA):\n";
$gday = fn(string $ymd) => (new DateTimeImmutable($ymd . ' 00:00', new DateTimeZone('Europe/Kyiv')))->getTimestamp();
$hrs = fn(array $no, array $first = [], array $second = [], array $may = []) => array_combine(range(1, 24), array_map(fn($h) => in_array($h, $no, true) ? 'no' : (in_array($h, $first, true) ? 'first' : (in_array($h, $second, true) ? 'second' : (in_array($h, $may, true) ? 'maybe' : 'yes'))), range(1, 24)));
$gq = []; foreach (Gpv::QUEUES as $q) $gq['GPV' . $q] = $hrs([]);
$g4 = $gq; $g4['GPV1.1'] = $hrs([7, 8, 9, 14, 15, 16, 17, 18, 19, 24], [20], [13]); $g4['GPV3.1'] = $hrs([1, 2], [], [], [10]);
$g5 = $gq; $g5['GPV1.1'] = $hrs([12]);
$gsrc = json_encode(['regionId' => 'Kharkiv', 'lastUpdated' => '2026-11-04T05:05:00Z', 'fact' => ['data' => [(string)$gday('2026-11-03') => $gq, (string)$gday('2026-11-04') => $g4, (string)$gday('2026-11-05') => $g5], 'update' => '04.11.2026 07:05', 'today' => $gday('2026-11-04')],
  'preset' => ['time_type' => ['yes' => 'Світло є', 'no' => 'Світла немає']]]);
$gp = Gpv::parse($gsrc);
ok('разбор: 1.1 на 4.11 — 06:00–09:00, 12:30–19:30, 23:00–24:00 (first/second — по 30 хв, сусідні зливаються)', ($gp['days']['2026-11-04']['1.1']['off'] ?? null) === [[360, 540], [750, 1170], [1380, 1440]] && $gp['update'] === '04.11.2026 07:05', $gp['days']['2026-11-04']['1.1'] ?? $gp);
ok('…«можливе» — окремо, 12 підчерг; мусор — null', ($gp['days']['2026-11-04']['3.1']['may'] ?? null) === [[540, 600]] && count($gp['days']['2026-11-04']) === 12 && Gpv::parse('{"x":1}') === null && Gpv::parse('<html>') === null);
@unlink(Gpv::file()); Gpv::$http = fn($u) => ['code' => 200, 'body' => $gsrc];
$now4 = $kyiv('2026-11-04 07:10'); $rf = Gpv::refresh($now4); $ga = Gpv::api($now4);
ok('cron забрал график → /api/gpv: сегодня и завтра (вчера — нет), время обновления, ссылка на поиск очереди', $rf['ok'] && array_keys((array)$ga['days']) === ['2026-11-04', '2026-11-05'] && $ga['update'] === '04.11.2026 07:05' && !$ga['stale'] && str_contains($ga['lookup'], 'oblenergo.kharkiv.ua'), $ga);
Gpv::$http = fn($u) => ['code' => 503, 'body' => ''];
$rf2 = Gpv::refresh($now4 + 600);
ok('источник не ответил — прежний график остаётся, ошибка записана', !$rf2['ok'] && $rf2['err'] === 'HTTP 503' && count((array)Gpv::api($now4 + 600)['days']) === 2 && Gpv::api($now4 + 4 * 3600)['stale']);
Gpv::$http = fn($u) => ['code' => 200, 'body' => $gsrc]; Gpv::refresh($now4);
Gpv::$http = fn($u) => str_contains($u, '.pdf') ? ['code' => 200, 'body' => "%PDF-1.4 test"] : ['code' => 200, 'body' => $gsrc];
$fd = Gpv::fetchDocs($now4); $fd2 = Gpv::fetchDocs($now4 + 600);
$dd = (new Browser('10.0.13.24'))->req('GET', '/api/gpv/doc', null, ['QUERY_STRING' => 'k=vul']);
ok('офіційний PDF з сайту обленерго: сервер забрав (раз на добу), /api/gpv/doc?k=vul віддає; невідомий k — 404', $fd['ok'] && $fd['docs']['vul']['bytes'] === 13 && $fd2 === null && $dd->status === 200 && (new Browser('10.0.13.24'))->req('GET', '/api/gpv/doc', null, ['QUERY_STRING' => 'k=../x'])->status === 404, [$fd, $dd->status]);
Gpv::$http = fn($u) => ['code' => 200, 'body' => $gsrc];
$gst = ['readings' => [], 'places' => [['id' => 'main', 'name' => '', 'address' => 'вул. Сумська, 10', 'gpv' => '1.1'], ['id' => 'p2', 'name' => 'Мамина', 'address' => 'пр. Науки, 5', 'gpv' => '3.1'],
  ['id' => 'p3', 'name' => 'Дача', 'address' => '', 'gpv' => '2.1'], ['id' => 'p4', 'name' => 'Здаю', 'address' => 'вул. Пушкінська, 1', 'gpv' => '4.1', 'gpvTg' => false], ['id' => 'p5', 'address' => 'x', 'gpv' => '9.9']]];
ok('кому писать: квартиры с адресом и очередью; без адреса, «не надсилати», кривая очередь — нет', array_column(Gpv::placesFor($gst), 'id') === ['main', 'p2'] && Gpv::placesFor($gst)[0]['label'] === 'Моя квартира');
$gt = Gpv::text('uk', Gpv::placesFor($gst), Gpv::read()['days']['2026-11-04'], '2026-11-04');
ok('текст: «на сьогодні, 4 листопада», по квартирі — черга й години без світла, разом; «можливі»; кнопка ?go=gpv', str_contains($gt['text'], 'на сьогодні, 4 листопада') && str_contains($gt['text'], '▌Моя квартира (вул. Сумська, 10) — черга 1.1')
  && str_contains($gt['text'], 'Без світла: 06:00–09:00, 12:30–19:30, 23:00–24:00 (разом 11 год)') && str_contains($gt['text'], 'Можливі відключення: 09:00–10:00') && str_contains($gt['text'], 'Без світла: 00:00–02:00')
  && str_ends_with($gt['buttons'][0][1], '?go=gpv'), $gt['text'] ?? $gt);
$g1 = Gpv::text('ru', [Gpv::placesFor($gst)[1]], Gpv::read()['days']['2026-11-05'], '2026-11-05');
ok('у этой очереди сегодня отключений нет — не пишем; одна квартира — кнопка с place', $g1 === null && str_ends_with(Gpv::text('ru', [Gpv::placesFor($gst)[0]], Gpv::read()['days']['2026-11-05'], '2026-11-05')['buttons'][0][1], '?go=gpv&place=main'));
$gb = new Browser('10.0.13.21'); $gb->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7781, 'first_name' => 'Світло'])]);
$gpu = $gb->req('PUT', '/api/state', ['state' => $gst, 'baseVersion' => 0]); if ($gpu->status !== 200) echo '   (PUT state: ' . $gpu->status . ' ' . json_encode($gpu->body) . ")\n";
$sent = []; Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
ok('160-а: ранкова розсилка графіків вимкнена за замовчуванням (як і графіки на сайті) — о 7:15 нікому', Gpv::morning($kyiv('2026-11-04 07:15')) === [] && $sent === []);
Gpv::$tgOn = true;
$gm0 = Gpv::morning($kyiv('2026-11-04 06:55'));
$gm = Gpv::morning($kyiv('2026-11-04 07:15')); $mine = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7781'));
ok('утро: до 7:00 — молчим; в 7:15 — одно сообщение с графиком и кнопкой «Відкрити графік»', $gm0 === [] && count($mine) === 1 && str_contains($mine[0][1]['text'], 'черга 1.1')
  && ($mine[0][1]['reply_markup']['inline_keyboard'][0][0]['text'] ?? '') === 'Відкрити графік', $mine);
Gpv::morning($kyiv('2026-11-04 08:15')); $mine2 = array_values(array_filter($sent, fn($x) => (string)$x[1]['chat_id'] === '7781'));
ok('…раз в день: в 8:15 повторно не пишем; отметка gpv-04 — в журнале напоминаний', count($mine2) === 1 && Db::one("SELECT status FROM reminders_sent WHERE kind = 'gpv-04' AND ym = '2026-11'")['status'] === 'ok');
@unlink(Gpv::file()); $sent = []; Gpv::$tgOn = null;
ok('графика на сегодня нет (не публиковали) — ничего не шлём', Gpv::morning($kyiv('2026-11-06 07:15')) === [] && !$sent);
// кому придёт график и ближайшее напоминание — только числа в /api/health (считает cron)
$gr0 = Gpv::readiness();
$gb2 = new Browser('10.0.13.22'); $gb2->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 7782, 'first_name' => 'Без черги'])]);
$gb2->req('PUT', '/api/state', ['state' => ['readings' => [], 'places' => [['id' => 'main', 'address' => 'вул. Неіснуюча, 999']]], 'baseVersion' => 0]);
$gr1 = Gpv::readiness();
ok('сколько получат график: с адресом и очередью — ready; адрес без очереди (не нашли) — noQueue', $gr0['ready'] >= 1 && $gr1['tg'] === $gr0['tg'] + 1 && $gr1['noQueue'] === $gr0['noQueue'] + 1 && $gr1['ready'] === $gr0['ready'], [$gr0, $gr1]);
$rn = Reminders::nextPreview($kyiv('2026-11-04 21:00'));
ok('ближайшее напоминание 4.11 вечером — water16 16.11, сколько положено и сколько уже ушло', ($rn['kind'] ?? '') === 'water16' && $rn['date'] === '2026-11-16' && $rn['ym'] === '2026-11' && is_int($rn['n']) && is_int($rn['sent']), $rn);
$vkl0 = @file_get_contents(VkCab::logFile());
file_put_contents(VkCab::logFile(), json_encode([['at' => time() - 100, 'op' => 'probe', 'result' => 'notfound', 'msgs' => ['err' => ['Не коректні дані: рахунок ###']]], ['at' => time() - 50, 'op' => 'check', 'result' => 'ok', 'user' => 5],
  ['at' => time() - 40, 'op' => 'send', 'result' => 'unknown', 'user' => 5]], JSON_UNESCAPED_UNICODE));
Cron::write(Cron::read() + ['gpvReady' => $gr1 + ['at' => gmdate('c')], 'remindNext' => $rn]);
$hh = (new Browser('10.0.13.23'))->req('GET', '/api/health'); $hv = (array)($hh->body['vkcab']['n'] ?? []);
ok('/api/health: gpvReady и remindNext из cron; vkcab — счёт «операция итог» и время последней проверки человеком, без слов сайта',
  ($hh->body['gpvReady']['ready'] ?? null) === $gr1['ready'] && ($hh->body['remindNext']['kind'] ?? '') === 'water16' && $hv === ['check ok' => 1, 'probe notfound' => 1, 'send unknown' => 1]
  && abs(strtotime((string)$hh->body['vkcab']['lastUser']) - (time() - 40)) <= 2 && !preg_match('/коректн|###/u', json_encode($hh->body, JSON_UNESCAPED_UNICODE)), $hh->body);
if ($vkl0 === false) @unlink(VkCab::logFile()); else file_put_contents(VkCab::logFile(), $vkl0);
// очередь по адресу квартиры — синтетический справочник
$gcfg = ['app_url' => 'https://teplo.example/', 'bot_token' => $TOKEN, 'webhook_secret' => 'hook-secret', 'admins' => ['emails' => ['boss@example.ua']]];
Gpv::$addrIdx = null; Cfg::set($gcfg + ['gpv_addr_file' => '/nonexistent/gpv_addr.json']);
ok('справочника ещё нет → ready: false', Gpv::lookup('вул. Сумська, 10') === ['ready' => false, 'found' => false]);
$gidx = ['v' => 1, 'src' => ['name' => 'Адреси та черги.pdf'], 'items' => array_map(fn($x) => ['c' => $x[0], 'ck' => Gpv::skelCity($x[0]), 's' => $x[1], 'k' => $x[1] === '' ? '' : Gpv::skel($x[1]), 'h' => $x[2], 'q' => $x[3]], [
  ['Харків', 'вул. Сумська', ['10', '12а', '14'], '3.1'], ['Харків', 'вул. Сумська', ['50', '52'], '5.2'], ['Харків', 'просп. Науки', null, '4.2'],
  ['Харків', 'вул. Академіка Павлова', ['120', '122'], '1.1'], ['Харків', 'вул. Гвардійців-Широнінців', null, '6.1'], ['Харків', 'вул. Шевченка', ['5'], '2.1'], ['Харків', 'вул. Шевченка', null, '2.2'],
  ['Мала Данилівка', '', null, '6.2'], ['Люботин', 'вул. Глінки', null, '2.2'], ['Люботин', 'вул. Будянська', ['5', '7'], '2.1'],
  ['Харків', '', null, '5.2'],   // «м. Харків» при підприємстві — не місто (такий запис пошук не використовує)
  ['Першотравневе', 'вул. 8 Березня', null, '1.2'], ['Першотравневе', 'вул. Миру', null, '4.1'], ['Високий', 'вул. Харківська', null, '2.1'], ['Високий', 'вул. Миру', null, '1.1'],
  ['Ч.Бишкин', '', null, '4.2'], ['Ст. Мерчик', 'вул. Миру', null, '1.2'], ['Ст. Мерчик', 'вул. Шкільна', null, '5.2'], ['Буди', 'вул. Залізнична', null, '2.1'],
  ['Чугуїв', 'вул. Рєпіна', null, '5.2'], ['Чугуїв', 'вул. Харківська', null, '4.1']])];
$gtmp = sys_get_temp_dir() . '/gpv_addr_test.json'; file_put_contents($gtmp, json_encode($gidx, JSON_UNESCAPED_UNICODE)); Cfg::set($gcfg + ['gpv_addr_file' => $gtmp]); Gpv::$addrIdx = null;
$gL = fn($a) => Gpv::lookup($a);
ok('«вул. Сумська, 10, кв. 61» → 3.1 (будинок у переліку)', ($r = $gL('вул. Сумська, 10, кв. 61'))['found'] && $r['q'] === '3.1' && $r['street'] === 'вул. Сумська' && $r['city'] === 'Харків', $r);
ok('по-русски «г. Харьков, ул. Сумская 52» → 5.2; «12-А» → 3.1', ($r = $gL('г. Харьков, ул. Сумская 52'))['found'] && $r['q'] === '5.2' && $gL('Сумська 12-А')['q'] === '3.1', $r);
ok('вся улица в одной очереди: «пр. Науки, 5» → 4.2; «ак. Павлова 120» → 1.1; описка «Гвардейцев Широнинцев 3» → 6.1',
  $gL('пр. Науки, 5')['q'] === '4.2' && $gL('ак. Павлова 120')['q'] === '1.1' && ($gL('Гвардейцев Широнинцев 3')['q'] ?? '') === '6.1', [$gL('ак. Павлова 120'), $gL('Гвардейцев Широнинцев 3')]);
ok('улица в нескольких очередях без номера дома → варианты 3.1 и 5.2', ($r = $gL('Сумська'))['found'] === false && $r['reason'] === 'nohouse' && $r['options'] === ['3.1', '5.2'], $r);
ok('дом не из списков, но есть «вся остальная улица» → её очередь (Шевченка 7 → 2.2, Шевченка 5 → 2.1)', $gL('Шевченка 7')['q'] === '2.2' && $gL('вул. Шевченка, 5')['q'] === '2.1');
ok('улицы нет в перечне → found: false, reason street', ($r = $gL('вул. Неіснуюча, 5'))['found'] === false && $r['reason'] === 'street', $r);
// як на бою: у переліку області в Харкова лише 1–2 вулиці при в/ч в одній черзі — російське «Харьков» не має давати цю чергу «за пунктом»
$gmini = sys_get_temp_dir() . '/gpv_addr_mini.json'; file_put_contents($gmini, json_encode(['v' => 1, 'items' => [['c' => 'Харків', 'ck' => 'харкив', 's' => 'проїзд Кільцевий', 'k' => Gpv::skel('проїзд Кільцевий'), 'h' => null, 'q' => '6.1'],
  ['c' => 'Люботин', 'ck' => 'люботин', 's' => 'вул. Глінки', 'k' => 'глинки', 'h' => null, 'q' => '2.2']]], JSON_UNESCAPED_UNICODE));
Cfg::set($gcfg + ['gpv_addr_file' => $gmini]); Gpv::$addrIdx = null;
$ru = array_map($gL, ['г. Харьков, ул. Сумская, 10, кв. 5', 'Харьков, просп. Науки 45', 'в Харькове, ул. Клочковская 100']);
ok('російською «г. Харьков, …», «Харьков, …», «в Харькове» — це Харків (kharkiv), черги «за пунктом» немає', count(array_filter($ru, fn($r) => $r['kharkiv'] && !$r['found'] && empty($r['options']))) === 3 && $gL('Люботин, Глінки 5')['q'] === '2.2', $ru);
$gst2 = ['places' => [['id' => 'a', 'address' => 'г. Харьков, ул. Сумская, 10', 'gpv' => '6.1', 'gpvAuto' => ['addr' => 'г. Харьков, ул. Сумская, 10', 'city' => 'Харків']],
  ['id' => 'b', 'address' => 'г. Харьков, ул. Сумская, 10', 'gpv' => '6.1'], ['id' => 'c', 'address' => 'Люботин, Глінки 5', 'gpv' => '1.1', 'gpvAuto' => ['addr' => 'Люботин, Глінки 5']]]];
ok('ранкова розсилка: черга «за адресою» звіряється з довідником (неправильну 6.1 не шлемо, Люботин 1.1 → 2.2), обрана вручну — як є',
  array_map(fn($x) => $x['id'] . $x['q'], Gpv::placesFor($gst2)) === ['b6.1', 'c2.2'], Gpv::placesFor($gst2));
Cfg::set($gcfg + ['gpv_addr_file' => $gtmp]); Gpv::$addrIdx = null;
ok('Харків: «весь Харків» з переліку не підставляємо — вулиці немає → reason street без варіантів', ($r = $gL('вул. Неіснуюча, 5'))['kharkiv'] && empty($r['options']) && ($gL('м. Харків')['found'] ?? true) === false, $r);
ok('число в назві вулиці: «вул. 8 Березня, 1» → 1.2 (будинок 1, не 8); «вул. Харківська» не вирізаємо як «Харків,» → 2.1',
  ($r = $gL('с. Першотравневе, вул. 8 Березня, 1'))['q'] === '1.2' && $r['house'] === '1' && ($gL('с. Високий, вул. Харківська, 1')['q'] ?? '') === '2.1', [$r, $gL('с. Високий, вул. Харківська, 1')]);
ok('пункт з ініціалом у переліку: «с. Червоний Бишкин» → 4.2 (Ч.Бишкин); «Старий Мерчик, вул. Миру 3» → 1.2 (Ст. Мерчик)',
  ($gL('с. Червоний Бишкин')['q'] ?? '') === '4.2' && ($gL('Старий Мерчик, вул. Миру 3')['q'] ?? '') === '1.2' && ($gL('с. Ст. Мерчик, вул. Шкільна, 2')['q'] ?? '') === '5.2', [$gL('с. Червоний Бишкин'), $gL('Старий Мерчик, вул. Миру 3')]);
ok('вулиці немає, а пункт перелічено вулицями: одна черга (Буди) → вона; кілька (Чугуїв) → варіанти 4.1 і 5.2',
  ($r = $gL('смт Буди, вул. Нова, 4'))['found'] && $r['q'] === '2.1' && $r['how'] === 'city' && ($r2 = $gL('м. Чугуїв, вул. Вигадана, 10'))['found'] === false && $r2['reason'] === 'street' && $r2['options'] === ['4.1', '5.2'], [$r, $r2 ?? null]);
ok('населённый пункт: «м. Люботин, вул. Глінки, 3» → 2.2; «Люботин, Будянська 7» → 2.1; «с. Мала Данилівка, вул. Сумська, 3» → 6.2 (все село), а не харківська Сумська',
  ($gL('м. Люботин, вул. Глінки, 3')['q'] ?? '') === '2.2' && ($gL('Люботин, Будянська 7')['q'] ?? '') === '2.1' && ($r = $gL('с. Мала Данилівка, вул. Сумська, 3'))['q'] === '6.2' && $r['how'] === 'city', $r);
ok('пункта нет в перечне → reason city; Харків — признак kharkiv', ($r = $gL('м. Вигаданськ, вул. Ватутіна, 1'))['reason'] === 'city' && !$r['kharkiv'] && $gL('вул. Сумська, 10')['kharkiv'] === true, $r);
ok('/api/gpv/addr — тот же ответ (без входа)', ((new Browser('10.0.13.25'))->req('GET', '/api/gpv/addr', null, ['QUERY_STRING' => 'q=' . rawurlencode('вул. Сумська, 14')])->body['q'] ?? '') === '3.1');
@unlink($gtmp); Cfg::set($gcfg); Gpv::$addrIdx = null;
// перечень «Адреси та черги»: пост из канала Харківобленерго с PDF переслали нашему боту → сохранили, отдаём /api/gpv/list.pdf
$gpdf = "%PDF-1.4\n% синтетика\n"; Telegram::$fetch = fn($id) => $id === 'pdf-1' ? $gpdf : null; $sent = [];
$ghook = fn(array $m) => (new Browser('10.0.13.22'))->req('POST', '/api/bot/webhook', ['message' => $m + ['chat' => ['id' => 7781], 'from' => ['id' => 7781, 'first_name' => 'Світло'], 'date' => time()]], ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => (string)Cfg::get('webhook_secret')]);
$ghook(['document' => ['file_id' => 'pdf-1', 'file_name' => 'Адреси та черги.pdf', 'mime_type' => 'application/pdf', 'file_size' => 20], 'forward_origin' => ['type' => 'channel', 'chat' => ['id' => -100123, 'username' => 'kharkivenergy', 'type' => 'channel'], 'message_id' => 1445, 'date' => 1761120000]]);
$gl = (new Browser('10.0.13.23'))->req('GET', '/api/gpv/list.pdf');
ok('PDF «Адреси та черги» из канала обленерго → сохранён, бот: «Зберіг перелік адрес», /api/gpv/list.pdf отдаёт файл', ($gl->file['mime'] ?? '') === 'application/pdf' && file_get_contents($gl->file['path']) === $gpdf
  && str_contains(end($sent)[1]['text'] ?? '', 'Зберіг перелік адрес') && (Gpv::listMeta()['post'] ?? 0) === 1445, end($sent));
$gpdf2 = "%PDF-1.4\n% місто\n"; Telegram::$fetch = fn($id) => $id === 'pdf-1' ? $gpdf : ($id === 'pdf-2' ? $gpdf2 : null);
$ghook(['document' => ['file_id' => 'pdf-2', 'file_name' => 'Вулиці та черги.pdf', 'mime_type' => 'application/pdf', 'file_size' => 20], 'forward_origin' => ['type' => 'channel', 'chat' => ['id' => -100123, 'username' => 'kharkivenergy', 'type' => 'channel'], 'message_id' => 1500, 'date' => 1761120000]]);
$f1 = substr(sha1($gpdf), 0, 10); $g1 = (new Browser('10.0.13.23'))->req('GET', '/api/gpv/list.pdf', null, ['QUERY_STRING' => 'f=' . $f1]); $g2 = (new Browser('10.0.13.23'))->req('GET', '/api/gpv/list.pdf');
ok('другий перелік («Вулиці та черги») не затирає перший: list.pdf — останній, ?f=<sha10> — кожен окремо, у list.json — обидва', file_get_contents($g2->file['path']) === $gpdf2 && file_get_contents($g1->file['path']) === $gpdf
  && count(Gpv::listMeta()['all'] ?? []) === 2 && (new Browser('10.0.13.23'))->req('GET', '/api/gpv/list.pdf', null, ['QUERY_STRING' => 'f=../../x'])->file['path'] === $g2->file['path'], Gpv::listMeta());
foreach (glob(Gpv::listDir() . '/list-*.pdf') as $x) @unlink($x);
@unlink(Gpv::listDir() . '/list.pdf'); @unlink(Gpv::listDir() . '/list.json');
$ghook(['document' => ['file_id' => 'pdf-1', 'file_name' => 'Адреси та черги.pdf', 'mime_type' => 'application/pdf', 'file_size' => 20]]);
ok('…тот же файл от обычного человека (не из канала, не админ) — не берём', Gpv::listFile() === null && (new Browser('10.0.13.24'))->req('GET', '/api/gpv/list.pdf')->status === 404);
Gpv::$http = null; Telegram::$send = null; Telegram::$fetch = null;

echo "\nАналитика: квартиры и все виды счётчиков:\n";
$mv = new Browser('10.0.14.1'); $mv->req('POST', '/api/auth/register', ['email' => 'many@example.ua', 'password' => 'many pass 123']);
$mst = ['v' => 1, 'onboarded' => true, 'meter' => ['modelId' => 'sharky774', 'unit' => 'Gcal'], 'contacts' => ['phone' => '', 'email' => ''],
  'places' => [
    ['id' => 'main', 'name' => '', 'address' => 'вул. Сумська, 10', 'meter' => ['modelId' => 'sharky774', 'unit' => 'Gcal'],
      'water' => ['account' => '123', 'meters' => [['id' => 'h1', 'kind' => 'hot', 'removed' => '2026-10-01'], ['id' => 'c1', 'kind' => 'cold']]],
      'meters' => [['id' => 'e1', 'kind' => 'elec', 'zones' => 2], ['id' => 'g1', 'kind' => 'gas', 'deleted' => true]]],
    ['id' => 'p2', 'name' => 'Мамина', 'meters' => [['id' => 'g2', 'kind' => 'gas']], 'water' => ['meters' => [['id' => 'c9', 'kind' => 'cold']]]],
    ['id' => 'p3', 'deleted' => true, 'meters' => [['id' => 'e9', 'kind' => 'elec']]]],
  'readings' => [
    ['id' => 'r1', 'place' => 'main', 'htm' => ['date' => '2026-10-10', 'energy' => '1.000'], 'status' => 'accepted'],
    ['id' => 'r2', 'place' => 'main', 'htm' => ['date' => '2026-09-10', 'energy' => '0.500'], 'status' => 'handed', 'own' => true],
    ['id' => 'r3', 'place' => 'main', 'htm' => ['date' => '2026-11-01', 'energy' => '1.200'], 'status' => 'handed', 'deleted' => true]],
  'water' => [
    ['id' => 'w0', 'place' => 'main', 'date' => '2026-08-01', 'vals' => ['c1' => '100'], 'base' => true],
    ['id' => 'w1', 'place' => 'main', 'date' => '2026-10-15', 'vals' => ['c1' => '105'], 'sent' => ['vk' => '2026-10-15']],
    ['id' => 'w2', 'place' => 'p2', 'date' => '2026-10-20', 'vals' => ['c9' => '7'], 'own' => true, 'photos' => [['id' => 'x1']]],
    ['id' => 'w3', 'place' => 'main', 'date' => '2026-11-02', 'vals' => ['c1' => '108'], 'deleted' => true]],
  'mrecs' => [
    ['id' => 'm1', 'place' => 'main', 'meter' => 'e1', 'kind' => 'elec', 'date' => '2026-10-31', 'z' => ['day' => '100', 'night' => '50'], 'sent' => ['obl' => '2026-10-31']],
    ['id' => 'm2', 'place' => 'p2', 'meter' => 'g2', 'kind' => 'gas', 'date' => '2026-11-01', 'z' => ['all' => '12.5'], 'sent' => []],
    ['id' => 'm3', 'place' => 'p2', 'meter' => 'g2', 'kind' => 'gas', 'date' => '2026-10-01', 'z' => ['all' => '10'], 'base' => true]]];
ok('состояние с квартирами сохранено', $mv->req('PUT', '/api/state', ['state' => $mst, 'baseVersion' => 0])->status === 200);
$mu = $boss->req('GET', '/api/admin/users', null, ['QUERY_STRING' => 'q=many@'])->body['users'][0]['state'] ?? [];
ok('сводка: 2 квартиры (удалённая не в счёт), виды без прибранных и удалённых', ($mu['places'] ?? 0) === 2 && $mu['kinds'] === ['elec' => 1, 'hot' => 0, 'cold' => 2, 'gas' => 1, 'heat' => 1], $mu);
ok('сводка: показаний без удалённых и стартовых — тепло 2, вода 2, свет 1, газ 1; «для себя» 2; передано тепла 1 (не «для себя»)',
  $mu['recs'] === ['heat' => 2, 'water' => 2, 'elec' => 1, 'gas' => 1] && $mu['own'] === 2 && $mu['handed'] === 1 && $mu['readings'] === 2, $mu);
ok('сводка: последнее — самое позднее по дате среди всех видов (газ 1.11, не удалённое тепло 1.11)', ($mu['last']['date'] ?? '') === '2026-11-01' && $mu['last']['kind'] === 'gas' && $mu['last']['sent'] === false, $mu['last'] ?? null);
ok('сводка: адрес первой квартиры, модель, фото в записях', $mu['apartment'] === 'вул. Сумська, 10' && $mu['meter'] === 'sharky774' && $mu['photos'] === 1 && $mu['onboarded'] === true);
ok('старые данные без квартир: тепло и показания считаются', Admin::stateSummary(json_encode(['meter' => ['modelId' => 't330'], 'readings' => [['htm' => ['date' => '2026-01-01'], 'status' => 'checked']]]))['kinds']['heat'] === 1
  && Admin::stateSummary(null)['places'] === 0);
$ovm = $boss->req('GET', '/api/admin/overview')->body;
ok('сводка /admin: «что ведут» — с 2+ квартирами, люди по видам, показания по видам', ($ovm['tracking']['multi'] ?? 0) >= 1 && $ovm['tracking']['users']['gas'] >= 1 && $ovm['tracking']['recs']['elec'] >= 1, $ovm['tracking'] ?? null);
$states = Db::q('SELECT data FROM user_state')->fetchAll(); $nonEmpty = count(array_filter($states, function ($r) { $m = Admin::stateSummary($r['data']); return array_sum($m['kinds']) + array_sum($m['recs']) > 0; }));
ok('«сохранили данные» — только с счётчиками или показаниями (пустое состояние — не данные)', $ovm['withData'] === $nonEmpty && $ovm['withData'] === $ovm['tracking']['withData'] && array_sum(Admin::stateSummary('{"v":1,"lang":"uk","places":[]}')['recs']) === 0, [$ovm['withData'], $nonEmpty, count($states)]);
// «входили за 7 дней»: вход давно, но открывал сайт вошедшим (visits) — активен
Db::q("UPDATE users SET last_login_at = ? WHERE email = 'many@example.ua'", [gmdate('c', time() - 30 * 86400)]);
// «Звідки й скільки» (89-а): пункт, постачальник, розхід за місяць, ціна й сума — без e-mail і адрес
GeoStats::$today = '2026-11-10';
$geo = $boss->req('GET', '/api/admin/geo', null, ['QUERY_STRING' => 'all=1']);
$gj = json_encode($geo->body, JSON_UNESCAPED_UNICODE);
ok('гео: без e-mail, імен і адрес (лише пункт)', $geo->status === 200 && !str_contains($gj, '@example') && !str_contains($gj, 'Сумська') && !str_contains($gj, 'Мамина'), mb_substr($gj, 0, 300));
$gp = array_values(array_filter($geo->body['people'], fn($x) => count($x['places']) === 2))[0] ?? null;
$gm = $gp['places'][0] ?? []; $g2 = $gp['places'][1] ?? [];
ok('гео: квартира з адресою «вул. Сумська» — Харків (Харківська), без адреси — where null', ($gm['where']['n'] ?? '') === 'Харків' && ($gm['where']['oblast'] ?? '') === 'Харківська' && $g2['where'] === null, [$gm['where'] ?? null, $g2['where'] ?? null]);
ok('гео: тепло — 0,5 Гкал за 30 днів → ≈0,507 на місяць, ціна ХТМ загальна', abs(($gm['kinds']['heat']['use'] ?? 0) - 0.507) < 0.001 && $gm['kinds']['heat']['src'] === 'def' && $gm['kinds']['heat']['recs'] === 2, $gm['kinds']['heat'] ?? null);
ok('гео: холодна вода — 5 м³ за 75 днів (зі стартовими) ≈2,03 на місяць × (48,629 + 20,61)', abs(($gm['kinds']['cold']['use'] ?? 0) - 2.027) < 0.001 && abs($gm['kinds']['cold']['price'] - 69.239) < 0.001 && $gm['kinds']['cold']['recs'] === 1, $gm['kinds']['cold'] ?? null);
ok('гео: прибрана гаряча й видалений газ — не рахуються; світло з одним показанням — без розходу', !isset($gm['kinds']['hot']) && !isset($gm['kinds']['gas']) && $gm['kinds']['elec']['use'] === null && $gm['kinds']['elec']['recs'] === 1, array_keys($gm['kinds'] ?? []));
ok('гео: газ у квартирі без адреси — 2,5 м³ за 31 день, 7,96 → сума ≈19,5 ₴', abs(($g2['kinds']['gas']['use'] ?? 0) - 2.452) < 0.001 && abs($g2['kinds']['gas']['sum'] - 19.52) < 0.01, $g2['kinds']['gas'] ?? null);
$gk = $geo->body['regions'][0] ?? []; $gpv = array_values(array_filter($geo->body['providers'], fn($x) => $x['kind'] === 'heat' && $x['org']))[0] ?? [];
ok('гео: зведення — область → громада → пункт, постачальник тепла (ХТМ) і середні', ($gk['r'] ?? '') === 'kh' && ($gk['hromadas'][0]['settlements'][0]['n'] ?? '') === 'Харків'
  && str_contains((string)($gpv['org'] ?? ''), 'теплов') && $gpv['n'] >= 1 && $gpv['avgSum'] > 0 && $geo->body['totals']['noAddr'] >= 1, [$gk['name'] ?? null, $gpv]);
$geo0 = $boss->req('GET', '/api/admin/geo')->body;
$gin = GeoStats::internalUsers();
ok('гео: без all — свої (адмін) не рахуються', count($gin) >= 1 && !array_filter($geo0['people'], fn($x) => isset($gin[$x['id']])) && count($geo0['people']) <= count($geo->body['people']), [$geo0['totals'], array_keys($gin)]);
ok('гео: не адмін — 403', $mv->req('GET', '/api/admin/geo')->status === 403);
ok('гео: ціна громади не з Харкова невідома — none, своя з платіжки — own', GeoStats::prices([], ['prov' => ['water' => ['supply' => 30, 'drain' => 20]]], ['water' => ['org' => 'КП', 'supply' => null]])['cold'] === [50.0, 'own']
  && GeoStats::prices([], [], ['water' => ['org' => 'КП', 'supply' => null], 'heat' => ['org' => null]])['cold'][1] === 'none' && GeoStats::prices([], [], ['water' => ['org' => 'КП', 'supply' => 40.5, 'drain' => 20]])['cold'] === [60.5, 'dir']);
GeoStats::$today = null;
$a0 = $boss->req('GET', '/api/admin/overview')->body['activeWeek'];
Db::q("UPDATE users SET last_login_at = ? WHERE email = 'many@example.ua'", [gmdate('c', time() - 30 * 86400)]); Db::q("DELETE FROM visits WHERE user_id = (SELECT id FROM users WHERE email = 'many@example.ua')");
$a1 = $boss->req('GET', '/api/admin/overview')->body['activeWeek'];
$mv->req('POST', '/api/visit', ['vid' => 'many1234phone', 'device' => 'mobile', 'os' => 'Android']);
$a2 = $boss->req('GET', '/api/admin/overview')->body['activeWeek'];
ok('«входили за 7 дней» считает и открывавших сайт уже вошедшими', $a2 === $a1 + 1, [$a0, $a1, $a2]);
// світло/газ «з фото» — в аналитику с причинами по-русски
$r7l = $up($mv, $png, 'image/png'); $r8l = $up($mv, $png, 'image/png');
$re = $mv->req('POST', '/api/recognize/local', ['ids' => [$r7l->body['id'], $r8l->body['id']], 'results' => [
  ['photo' => ['index' => 0, 'kind' => 'elec', 'meterType' => 'electric', 'readings' => [['field' => 'elec_day', 'meter' => 'e1', 'value' => 10530, 'guess' => true]]], 'ms' => 3000, 'ocr' => [['t' => '010530.5', 's' => 1]]],
  ['photo' => ['index' => 1, 'kind' => 'gas', 'meterType' => 'gas', 'where' => 'setup', 'readings' => []], 'ms' => 2000]]]);
$pl7 = Db::one('SELECT * FROM photos WHERE id = ?', [$r7l->body['id']]); $pl8 = Db::one('SELECT * FROM photos WHERE id = ?', [$r8l->body['id']]);
ok('світло з фото → в аналитике: зона не подписана — «взяли по порядку», не «счётчик электроэнергии, а не тепла»', $re->status === 200 && $pl7['status'] === 'recognized'
  && str_contains((string)$pl7['problem'], 'свет, день: зона не подписана') && !str_contains((string)$pl7['problem'], 'не тепла'), $pl7['problem']);
ok('газ при настройке без цифр → «показаний газового счётчика не найдено (настройка нового счётчика)»', str_contains((string)$pl8['problem'], 'газового счётчика на фото не найдено (настройка нового счётчика)'), $pl8['problem']);
// 17.11 (@ayo_kvv): однозонный свет без прошлых — «сверить не с чем», не «зона не подписана»; водомеров в квартире нет — так и пишем
$r9l = $up($mv, $png, 'image/png'); $r10l = $up($mv, $png, 'image/png');
$mv->req('POST', '/api/recognize/local', ['ids' => [$r9l->body['id'], $r10l->body['id']], 'results' => [
  ['photo' => ['index' => 0, 'kind' => 'elec', 'meterType' => 'electric', 'readings' => [['field' => 'elec_all', 'meter' => 'e1', 'value' => 8039, 'frac' => '26', 'guess' => true]]], 'ms' => 3000, 'ocr' => [['t' => '803926', 's' => 0.95]]],
  ['photo' => ['index' => 1, 'kind' => 'water', 'meterType' => 'water', 'readings' => [], 'note' => 'no_meters'], 'ms' => 2000]]]);
$pl9 = Db::one('SELECT * FROM photos WHERE id = ?', [$r9l->body['id']]); $pl10 = Db::one('SELECT * FROM photos WHERE id = ?', [$r10l->body['id']]);
ok('однозонный свет без прошлых → «свет: прошлых показаний нет — сверить не с чем»', str_contains((string)$pl9['problem'], 'свет: прошлых показаний нет') && !str_contains((string)$pl9['problem'], 'зона'), $pl9['problem']);
ok('вода, окно прочитано, водомеров в квартире нет → так и пишем', str_contains((string)$pl10['problem'], 'в квартире нет водомеров'), $pl10['problem']);

echo "\nИстория версий данных и восстановление из /admin:\n";
$hu = new Browser('10.0.21.1'); $hu->req('POST', '/api/auth/register', ['email' => 'hist@example.ua', 'password' => 'hist pass 123']);
$huid = (int)Db::one("SELECT id FROM users WHERE email = 'hist@example.ua'")['id'];
$good = ['updatedAt' => 1000, 'onboarded' => true, 'places' => [['id' => 'main', 'name' => 'Победа', 'meter' => ['modelId' => 'sharky774'], 'water' => ['meters' => [['id' => 'c1', 'kind' => 'cold']]], 'updatedAt' => 900]],
  'readings' => [['id' => 'r1', 'createdAt' => '2026-10-20T08:00:00Z', 'updatedAt' => 800, 'photos' => [['id' => str_repeat('ab', 12)]]]]];
$bad = ['updatedAt' => 2000, 'onboarded' => true, 'places' => [['id' => 'main', 'name' => '', 'meter' => null, 'water' => ['meters' => []], 'updatedAt' => 2000], ['id' => 'p2', 'name' => 'Чужая', 'updatedAt' => 2000]],
  'readings' => [['id' => 'r1', 'createdAt' => '2026-10-20T08:00:00Z', 'updatedAt' => 800, 'deleted' => true], ['id' => 'junk', 'createdAt' => '2026-11-03T08:00:00Z', 'updatedAt' => 1990]], 'wipedAt' => 1500];
ok('первое сохранение — истории ещё нет', $hu->req('PUT', '/api/state', ['state' => $good, 'baseVersion' => 0])->body['version'] === 1 && !Db::one('SELECT id FROM user_state_hist WHERE user_id = ?', [$huid]));
ok('то же самое ещё раз — версия растёт, копии одинаковых данных не множатся', $hu->req('PUT', '/api/state', ['state' => $good, 'baseVersion' => 1])->body['version'] === 2 && !Db::one('SELECT id FROM user_state_hist WHERE user_id = ?', [$huid]));
ok('сохранение, затёршее квартиру, — прошлая версия ушла в историю', $hu->req('PUT', '/api/state', ['state' => $bad, 'baseVersion' => 2])->body['version'] === 3);
$hr = Db::one('SELECT * FROM user_state_hist WHERE user_id = ? ORDER BY id DESC', [$huid]);
ok('в истории — версия 2, сжатая, с временем сохранения и замены', $hr && (int)$hr['version'] === 2 && $hr['enc'] === (function_exists('gzdeflate') ? 'gz' : '') && $hr['reason'] === 'put'
  && json_decode((string)StateHist::raw($hr), true)['places'][0]['name'] === 'Победа' && (int)$hr['bytes'] === strlen(json_encode($good, JSON_UNESCAPED_UNICODE)), $hr);
ok('история не админу — 403', $hu->req('GET', '/api/admin/state/history', null, ['QUERY_STRING' => 'id=' . $huid])->status === 403
  && $hu->req('POST', '/api/admin/state/restore', ['user' => $huid, 'id' => (int)$hr['id']])->status === 403);
$hl = $boss->req('GET', '/api/admin/state/history', null, ['QUERY_STRING' => 'id=' . $huid])->body['history'] ?? [];
ok('история в /admin: сначала текущая (v3, 2 квартиры, тепла нет), дальше v2 (Победа, тепло и холодная)', count($hl) === 2 && !empty($hl[0]['current']) && $hl[0]['version'] === 3 && $hl[0]['summary']['places'] === 2
  && $hl[0]['summary']['kinds']['heat'] === 0 && $hl[1]['version'] === 2 && $hl[1]['labels'] === ['Победа'] && $hl[1]['summary']['kinds']['heat'] === 1 && $hl[1]['summary']['kinds']['cold'] === 1, $hl);
ok('версию можно посмотреть целиком; чужой пользователь / нет такой — 404', ($boss->req('GET', '/api/admin/state/version', null, ['QUERY_STRING' => 'user=' . $huid . '&id=' . $hr['id']])->body['state']['places'][0]['name'] ?? '') === 'Победа'
  && $boss->req('GET', '/api/admin/state/version', null, ['QUERY_STRING' => 'user=' . ($huid + 99) . '&id=' . $hr['id']])->status === 404);
Db::q('INSERT INTO photos (id, user_id, file, mime, bytes, status, created_at, kept) VALUES (?, ?, ?, ?, ?, ?, ?, 0)', [str_repeat('ab', 12), $huid, 'x.png', 'image/png', 10, 'recognized', Http::iso()]);
$rs = $boss->req('POST', '/api/admin/state/restore', ['user' => $huid, 'id' => (int)$hr['id']]);
$now = json_decode((string)Db::one('SELECT data FROM user_state WHERE user_id = ?', [$huid])['data'], true);
ok('«Восстановить»: версия 2 стала текущей под новым номером 4', $rs->status === 200 && $rs->body['version'] === 4 && $rs->body['from'] === 2 && $now['places'][0]['name'] === 'Победа' && $now['places'][0]['meter']['modelId'] === 'sharky774', $rs->body);
$ms = $now['restoredAt'] ?? 0;
ok('…с метками «сейчас» (побеждает копии в браузерах) и restoredAt', $ms > 1700000000000 && $now['updatedAt'] === $ms && $now['places'][0]['updatedAt'] === $ms && $now['readings'][0]['updatedAt'] === $ms && empty($now['readings'][0]['deleted']));
$pl = array_column($now['places'], null, 'id'); $rr = array_column($now['readings'], null, 'id');
ok('…квартира и запись, которых в ней не было, — «надгробия»', !empty($pl['p2']['deleted']) && $pl['p2']['updatedAt'] === $ms && !empty($rr['junk']['deleted']) && count($now['readings']) === 2);
ok('…«стереть всё» из затёртой версии не переносится', !isset($now['wipedAt']));
ok('…фото записи снова хранится, пока есть запись', (int)Db::one('SELECT kept FROM photos WHERE id = ?', [str_repeat('ab', 12)])['kept'] === 1);
$hr2 = Db::one('SELECT * FROM user_state_hist WHERE user_id = ? ORDER BY id DESC', [$huid]);
ok('…а затёртая версия 3 — в истории («заменена восстановлением»), её тоже можно вернуть', (int)$hr2['version'] === 3 && $hr2['reason'] === 'restore' && json_decode((string)StateHist::raw($hr2), true)['places'][1]['name'] === 'Чужая');
ok('…в «Входах и действиях» человека — кто и что восстановил', str_contains((string)Db::one('SELECT action FROM audit_log WHERE user_id = ? ORDER BY id DESC', [$huid])['action'], 'восстановлена версия 2 → 4 (boss@example.ua)'));
$c9 = $hu->req('PUT', '/api/state', ['state' => $bad, 'baseVersion' => 3]);
ok('устройство человека со старой версией → 409 и получает восстановленные данные для слияния', $c9->status === 409 && $c9->body['version'] === 4 && $c9->body['state']->places[0]->name === 'Победа');
ok('восстановить несуществующую версию — 404', $boss->req('POST', '/api/admin/state/restore', ['user' => $huid, 'id' => 999999])->status === 404);
// чистка: старше 48 ч — по одной за день, старше 30 дней — нет, за 48 ч — не больше 200
Db::q('DELETE FROM user_state_hist WHERE user_id = ?', [$huid]);
$ins = function (int $ago, int $v) use ($huid) { Db::q('INSERT INTO user_state_hist (user_id, version, data, enc, bytes, saved_at, replaced_at, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$huid, $v, '{"readings":[]}', '', 15, gmdate('c', time() - $ago - 60), gmdate('c', time() - $ago), 'put']); };
$d5 = strtotime(gmdate('Y-m-d', time() - 5 * 86400) . 'T12:00:00Z'); $off = time() - $d5;
$ins($off + 3600, 1); $ins($off + 1800, 2); $ins($off, 3);   // три за один день 5 дней назад
$ins(40 * 86400, 0);                                          // старше 30 дней
for ($i = 0; $i < 205; $i++) $ins(3600 + 204 - $i, 100 + $i);  // свежие, по порядку: v100 — самая старая
$gone = StateHist::cleanup();
$left = array_map('intval', array_column(Db::q('SELECT version FROM user_state_hist WHERE user_id = ? ORDER BY id', [$huid])->fetchAll(), 'version'));
ok('чистка истории: за день 5 дней назад осталась последняя (v3), старше 30 дней — нет, свежих — 200', $gone === 8 && in_array(3, $left, true) && !in_array(1, $left, true) && !in_array(2, $left, true) && !in_array(0, $left, true) && count($left) === 201 && !in_array(104, $left, true) && in_array(105, $left, true) && in_array(304, $left, true), [$gone, count($left)]);

// кнопка меню бота: «Відкрити» для всіх, «Открыть» — у чаті російськомовного після /start; команда /start — двома мовами
$mc = []; Telegram::$send = function ($m, $p, $tok = null) use (&$mc) { $mc[] = [$m, $p]; return ['ok' => true]; };
Telegram::menuSetup(); Telegram::handleUpdate(['message' => ['chat' => ['id' => 555], 'from' => ['id' => 555, 'language_code' => 'ru'], 'text' => '/start']]);
Telegram::handleUpdate(['message' => ['chat' => ['id' => 556], 'from' => ['id' => 556, 'language_code' => 'uk'], 'text' => '/start']]);
$mb = array_values(array_filter($mc, fn($x) => $x[0] === 'setChatMenuButton'));
ok('кнопка меню бота: «Відкрити» за замовчуванням, «Открыть» у чаті рос. після /start (укр. — без окремої), /start описано укр. і рос.', count($mb) === 2 && $mb[0][1]['menu_button']['text'] === 'Відкрити' && !isset($mb[0][1]['chat_id'])
  && $mb[1][1]['chat_id'] === 555 && $mb[1][1]['menu_button']['text'] === 'Открыть' && count(array_filter($mc, fn($x) => $x[0] === 'setMyCommands' && ($x[1]['language_code'] ?? '') === 'ru')) === 1
  && str_contains(end($mc)[1]['text'] ?? '', 'Що вміє сервіс'), $mb);
// опис бота (84-я): за замовчуванням/uk/ru — свій текст у лімітах Telegram (512 / 120), чотири області; en — порожньо (покаже за замовчуванням)
$ds = []; foreach ($mc as [$m, $p]) if (in_array($m, ['setMyDescription', 'setMyShortDescription'], true)) $ds[$m . ':' . ($p['language_code'] ?? '')] = $p['description'] ?? $p['short_description'] ?? null;
ok('опис бота: 8 викликів, укр. за замовчуванням і uk, рос. для ru, en порожній; ≤ 512 і ≤ 120 знаків; чотири області; без «!»', count($ds) === 8
  && $ds['setMyDescription:'] === $ds['setMyDescription:uk'] && str_contains($ds['setMyDescription:'], 'Львівщина') && str_contains($ds['setMyDescription:'], 'Одещина')
  && str_contains($ds['setMyDescription:ru'], 'Львовская') && $ds['setMyDescription:en'] === '' && $ds['setMyShortDescription:en'] === ''
  && max(array_map('mb_strlen', array_filter($ds, fn($v, $k) => str_starts_with($k, 'setMyDescription'), ARRAY_FILTER_USE_BOTH))) <= 512
  && max(array_map('mb_strlen', array_filter($ds, fn($v, $k) => str_starts_with($k, 'setMyShortDescription'), ARRAY_FILTER_USE_BOTH))) <= 120
  && !preg_grep('/!/', $ds) && (Telegram::health()['about']['ok'] ?? 0) === 8, array_map('mb_strlen', $ds));
Telegram::$send = null;
// смена бота из чата: админ пересылает сообщение @BotFather с токеном нового бота (владелец 07.11: «перенеси и настрой бот сам»)
{
  $NEW = '7777777777:AAHnewTokenForTestsOnly_0123456789ab'; $rt0 = Cfg::runtime(); $calls = [];
  Telegram::$send = function ($m, $p, $tok = null) use (&$calls, $NEW, $TOKEN) {
    $calls[] = [$m, $p, $tok];
    if ($m === 'getMe') return $tok === $NEW ? ['ok' => true, 'result' => ['username' => 'NewTeploBot']] : ($tok === $TOKEN ? ['ok' => true, 'result' => ['username' => 'TeploTestBot']] : ['ok' => false, 'description' => 'Unauthorized']);
    if ($m === 'getMyDescription') return ['ok' => true, 'result' => ['description' => ($p['language_code'] ?? '') === 'ru' ? 'Описание' : 'Опис']];
    if ($m === 'getMyShortDescription') return ['ok' => true, 'result' => ['short_description' => '']];
    if ($m === 'getMyCommands') return ['ok' => true, 'result' => [['command' => 'start', 'description' => 'Почати'], ['command' => 'help', 'description' => 'Довідка']]];
    return ['ok' => true];
  };
  $bf = "Done! Congratulations on your new bot. You will find it at t.me/NewTeploBot.\n\nUse this token to access the HTTP API:\n$NEW\nKeep your token secure and store it safely.";
  $r0 = Telegram::handleUpdate(['message' => ['message_id' => 41, 'chat' => ['id' => 4241, 'type' => 'private'], 'from' => ['id' => 4241, 'language_code' => 'uk'], 'text' => $bf]]);
  $del = array_values(array_filter($calls, fn($c) => $c[0] === 'deleteMessage'));
  ok('бот из чата: токен от НЕ админа — не меняем, сообщение с токеном удалено (старым ботом), ответ «лише адміністратор»', ($r0['bot'] ?? '') === 'not_admin' && Cfg::get('bot_token') === $TOKEN
    && count($del) === 1 && $del[0][1]['message_id'] === 41 && $del[0][2] === $TOKEN && str_contains((string)($r0['text'] ?? ''), 'адміністратор') && !array_filter($calls, fn($c) => $c[0] === 'getMe'), $calls);
  $bossId = (int)(Db::one('SELECT id FROM users WHERE email = ?', ['boss@example.ua'])['id'] ?? 0);
  if (!$bossId) { Db::q('INSERT INTO users (email, created_at) VALUES (?, ?)', ['boss@example.ua', Http::iso()]); $bossId = (int)Db::id(); }
  $bossTg = Db::one("SELECT * FROM user_identities WHERE user_id = ? AND type = 'telegram'", [$bossId]); Db::q("DELETE FROM user_identities WHERE user_id = ? AND type = 'telegram'", [$bossId]);
  Db::q("INSERT INTO user_identities (user_id, type, external_id, username, linked_at) VALUES (?, 'telegram', '4242', 'boss_tg', ?)", [$bossId, Http::iso()]);
  ok('…у админа есть Telegram (привязан к учётке админа) — /api/health → bot.adminTg', Admin::hasTg() === true && Admin::isTg(['id' => 4242]) && !Admin::isTg(['id' => 4241]));
  $calls = [];
  $r1 = Telegram::handleUpdate(['message' => ['message_id' => 42, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'language_code' => 'uk'],
    'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 93372553, 'username' => 'BotFather']], 'text' => $bf]]);
  $by = fn($m, $tok = null) => array_values(array_filter($calls, fn($c) => $c[0] === $m && ($tok === null || $c[2] === $tok)));
  $last = end($calls);
  ok('бот из чата: админ переслал сообщение @BotFather — новый токен сохранён, вебхук новому (тот же secret), описание и команды перенесены, у старого вебхук снят',
    ($r1['bot'] ?? '') === 'ok' && Cfg::get('bot_token') === $NEW && Cfg::get('bot_username') === 'NewTeploBot' && Cfg::get('bot_token_prev') === $TOKEN && Cfg::get('webhook_secret') === 'hook-secret'
    && count($by('setWebhook', null)) === 1 && ($by('setWebhook')[0][1]['secret_token'] ?? '') === 'hook-secret' && count($by('setMyDescription', $NEW)) === 4 && count($by('setMyCommands', $NEW)) >= 1
    && count($by('deleteWebhook', $TOKEN)) === 1 && ($by('deleteMessage')[0][2] ?? '') === $TOKEN, $calls);
  ok('…ответ — от старого бота (чат с ним): «тепер сервіс — @NewTeploBot», что перенесено, /setdomain с адресом сайта, кнопка на нового; токена в ответе нет',
    $last[0] === 'sendMessage' && $last[2] === $TOKEN && str_contains($last[1]['text'], '@NewTeploBot') && str_contains($last[1]['text'], 'опис, команди') && str_contains($last[1]['text'], '/setdomain → @NewTeploBot → teplo.example')
    && ($last[1]['reply_markup']['inline_keyboard'][0][0]['url'] ?? '') === 'https://t.me/NewTeploBot' && !str_contains(json_encode($last[1]), 'AAHnew'), $last);
  $hb = (new Browser('10.0.13.5'))->req('GET', '/api/health')->body['bot'] ?? []; $hj = json_encode($hb);
  ok('…/api/health → bot: имя нового, прежний есть, смена (с кого на кого, что перенесено), попытка из чата ok — без токенов', ($hb['username'] ?? '') === 'NewTeploBot' && ($hb['prev'] ?? null) === true
    && ($hb['moved']['from'] ?? '') === 'TeploTestBot' && ($hb['moved']['to'] ?? '') === 'NewTeploBot' && ($hb['chat']['res'] ?? '') === 'ok' && !str_contains($hj, 'AAHnew') && !str_contains($hj, 'TEST-TOKEN'), $hb);
  $wa = (new Browser('10.0.13.6'))->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9070, 'first_name' => 'Старий'])]);
  $wb = (new Browser('10.0.13.7'))->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($NEW, ['id' => 9071, 'first_name' => 'Новий'])]);
  $wc = (new Browser('10.0.13.8'))->req('POST', '/api/auth/telegram/webapp', ['initData' => initData('555:SOMEONE-ELSE-token-xx', ['id' => 9072, 'first_name' => 'Чужий'])]);
  ok('…вход в Mini App: из меню нового бота и ещё из меню прежнего — да, подпись чужого бота — 401', $wa->status === 200 && $wb->status === 200 && $wc->status === 401, [$wa->status, $wb->status, $wc->status]);
  $calls = []; $r2 = Telegram::handleUpdate(['message' => ['message_id' => 43, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'language_code' => 'ru'], 'text' => $NEW]]);
  $r3 = Telegram::handleUpdate(['message' => ['message_id' => 44, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'language_code' => 'uk'], 'text' => '8888888888:AAHrejectedTokenForTests_0123456789']]);
  ok('…тот же токен ещё раз — «уже подключён», ничего не меняем; токен, который Telegram не принял, — «Не вийшло», бот прежний', ($r2['bot'] ?? '') === 'same' && ($r3['bot'] ?? '') === 'err'
    && str_contains((string)$r3['text'], 'Telegram не принял') && Cfg::get('bot_token') === $NEW, [$r2, $r3]);
  // вернуть тестовый бот: дальше тесты ждут TeploTestBot
  Cfg::saveRuntime(['bot_token' => null, 'bot_username' => null, 'bot_token_prev' => null, 'webhook_secret' => $rt0['webhook_secret'] ?? null]);
  Db::q("DELETE FROM user_identities WHERE external_id = '4242'");
  if ($bossTg) Db::q('INSERT INTO user_identities (user_id, type, external_id, username, linked_at) VALUES (?, ?, ?, ?, ?)', [$bossId, 'telegram', $bossTg['external_id'], $bossTg['username'], $bossTg['linked_at']]);
}
Telegram::$send = null;
// постачальники й тарифи за адресою (app/data/providers.json); дата — фіксована, бо тарифи датовані
Providers::$today = '2026-11-05';
$pv = fn($q) => Providers::lookup($q);
$a1 = $pv('Малая Даниловка, ул.Академическая 10, кв.20'); $a2 = $pv('смт Мала Данилівка, вул. Академічна, 10, кв. 20'); $a3 = $pv('с-ще Мала Данилівка, Академічна 10');
ok('постачальники: «Малая Даниловка, ул.Академическая 10» / «смт Мала Данилівка…» / «с-ще …» → Мала Данилівка (КАТОТТГ), громада, Газмережі Харківська філія 2,388, вода — КП «Малоданилівський комунальник» 10,11 (Мала Данилівка, № 38 від 27.01.2022), у Лісному — без тарифу',
  $a1['found'] && $a1['place']['name'] === 'Мала Данилівка' && $a2['place']['id'] === $a1['place']['id'] && $a3['place']['id'] === $a1['place']['id'] && $a1['how'] === 'name'
  && $a1['place']['hromada'] === 'Малоданилівська' && $a1['place']['district'] === 'Харківський' && $a1['kinds']['gas']['dist'] === 2.388 && $a1['kinds']['water']['supply'] === 10.11 && str_contains($a1['kinds']['water']['org'], 'Малоданилівський') && ($pv('с. Лісне, Харківський район, вул. Миру 1')['kinds']['water']['supply'] ?? null) === null, $a1);
// 93-я: вода громад Харківщини — Пісочин 41,43/56,37, Високий 52,00/38,56 (№ 154), Слобожанське 37,54/35,92 (№ 429), Малинівка 41,39/48,18 (СВА № 496)
$w93 = fn($a) => ($x = $pv($a)['kinds']['water'] ?? []) ? [$x['supply'] ?? null, $x['drain'] ?? null] : null;
ok('вода: Пісочин 41,43/56,37 · Високий 52/38,56 · Слобожанське 37,54/35,92 · Малинівка 41,39/48,18 · Біляївка 30,00 для населення (97-а; повний 44,60) (рос. «Песочин», «Высокий», «Малиновка»)',
  $w93('Песочин, ул. Надежды 1') === [41.43, 56.37] && $w93('смт Високий, вул. Маяковського 31') === [52.0, 38.56] && $w93('м. Слобожанське, вул. Енергетиків 1') === [37.54, 35.92]
  && $w93('Малиновка, ул. Центральная 1') === [41.39, 48.18] && $w93('с. Біляївка, Лозівський район, вул. Миру 1') === [30.0, null], [$w93('Песочин, ул. Надежды 1'), $w93('смт Високий, вул. Маяковського 31'), $w93('м. Слобожанське, вул. Енергетиків 1'), $w93('Малиновка, ул. Центральная 1')]);
// 94-а: Старий Салтів (СВА № 884), Близнюки, Зачепилівка, Печеніги, Златопіль (№ 812), Золочів і Феськи (СВА 2026), Великий Бурлук (№ 223), Вільхівка й Мала Рогань; Шевченкове — Viber КП «АКВА»
$t94 = [$w93('смт Старий Салтів, вул. Перемоги 1'), $w93('смт Близнюки, вул. Свободи 2'), $w93('смт Зачепилівка, вул. Центральна 1'), $w93('Печеніги, вул. Незалежності 5'), $w93('м. Златопіль, вул. Миру 1'),
  $w93('смт Золочів, Харківська обл., вул. Сумська 1'), $w93('с. Феськи, вул. Центральна 3'), $w93('смт Великий Бурлук, вул. Шевченка 2'), $w93('с. Вільхівка, вул. Центральна 1'), $w93('с. Мала Рогань, вул. Миру 4')];
ok('вода 94-ї: Старий Салтів 28/50 · Близнюки 22,85/6,90 · Зачепилівка 42/42,85 · Печеніги 30/18 · Златопіль 64,62/58,50 · Золочів 46,50/64,50 · Феськи 48,70/49,40 · Великий Бурлук 30,24/45,52 · Вільхівка 23,07 · Мала Рогань 16,27/15,07 · Капитолівка (Оскіл) 26,904/22,968; Шевченкове — Viber',
  $t94 === [[28.0, 50.0], [22.85, 6.9], [42.0, 42.85], [30.0, 18.0], [64.62, 58.5], [46.5, 64.5], [48.7, 49.4], [30.24, 45.52], [23.07, null], [16.27, 15.07]]
  && str_contains($pv('смт Шевченкове, вул. Центральна 1')['kinds']['water']['how'] ?? '', 'Viber') && $w93('с. Капитолівка, вул. Миру 1') === [26.904, 22.968], $t94);
// 95-а: Коломак — 61,80 для всіх (проєкт рішення на 2025, check), Борівське КВКП — телефон; Савинська — ВА № 348 (тест 29-ї сесії)
$kl = $pv('смт Коломак, вул. Мазепи 17')['kinds']['water'] ?? []; $bw = $pv('смт Борова, вул. Миру 76')['kinds']['water'] ?? [];
ok('вода 95-ї: Коломак 61,80 (check, стоки — окремо) · Борова — телефон КВКП (05759) 6-12-44',
  ($kl['supply'] ?? null) === 61.8 && !empty($kl['check']) && str_contains($kl['org'] ?? '', 'Коломацьке') && ($bw['phones'][0][0] ?? '') === '+380575961244', [$kl, $bw['phones'] ?? null]);
// 96-а: Барвінкове — для населення 25,91 / 38,39 (виконком № 331/24 і № 332/24, 108,11 — для бюджету); Пролісне — 24,20 / 11,00 (січень 2021, check); Вільхівка — кабінет abon і телефон КП
$bv6 = $pv('м. Барвінкове, вул. Соборна 1')['kinds']['water'] ?? []; $pr6 = $pv('смт Пролісне, вул. Світла 1')['kinds']['water'] ?? []; $vh6 = $pv('с. Вільхівка, вул. Центральна 1')['kinds']['water'] ?? [];
ok('вода 96-ї: Барвінкове 25,91 / 38,39 з 26.03.2024 (не 108,11) · Пролісне 24,20 / 11,00 (check) · Вільхівка — кабінет abon.com.ua і 057 740 85 20, рішення по наміру 126,01 немає',
  [$bv6['supply'] ?? null, $bv6['drain'] ?? null, $bv6['from'] ?? null] === [25.91, 38.39, '2024-03-26'] && str_contains($bv6['src'] ?? '', '331/24')
  && [$pr6['supply'] ?? null, $pr6['drain'] ?? null] === [24.2, 11.0] && !empty($pr6['check'])
  && str_contains($vh6['cab'] ?? '', 'kp_maloroganskiy_komungosp') && ($vh6['phones'][0][0] ?? '') === '+380577408520' && ($vh6['supply'] ?? null) === 23.07, [$bv6, $pr6, $vh6['cab'] ?? null]);
$k1 = $pv('пр. Победы 86А, кв. 61'); $k2 = $pv('Харьков, ул. Сумская 10'); $k3 = $pv('с. Неіснуюче, вул. Миру 1');
ok('Харків: адреса з вулиці без пункту → Харків (how default), «Харьков, …» → Харків (name); незнайомий пункт → found false (не вигадуємо Харків); світло 4,32 і газ 7,96 — загальнодержавні з джерелом',
  $k1['found'] && $k1['place']['name'] === 'Харків' && $k1['how'] === 'default' && $k2['place']['name'] === 'Харків' && $k2['how'] === 'name' && !$k3['found'] && $k3['reason'] === 'place'
  && $k1['national']['elec']['price'] === 4.32 && $k1['national']['gas']['price'] === 7.96 && $k1['national']['elec']['to'] === '2027-04-30' && $k1['kinds']['water']['supply'] === 48.629 && $k1['kinds']['gas']['dist'] === 0.516, [$k1['how'] ?? null, $k3]);
// 97-а: «повний тариф ≠ тариф населення» — Біляївка (№ 46: 44,60 повний, населенню Біляївки, Рідного, Миронівки 30,00), Берестин (населенню 53,98 / 96,02, повні 71,88 / 107,74 — юрособам),
// Богодухів — 66,50 / 55,19 з 01.05.2026 (№ 186) і 69,96 / 55,61 з 2027 (№ 531), Переяслав — next 37,20 / 67,50 з 2027
$bl7 = $pv('с-ще Біляївка, Лозівський р-н, вул. Миру 1')['kinds']['water'] ?? []; $rd7 = $pv('с. Рідне, Біляївська громада')['kinds']['water'] ?? []; $vo7 = $pv('с. Верхня Орілька, Лозівський р-н')['kinds']['water'] ?? [];
$br7 = $pv('м. Берестин, вул. Полтавська 10')['kinds']['water'] ?? []; $nt7 = $pv('смт Наталине, Берестинський р-н')['kinds']['water'] ?? [];
$bg7 = $pv('м. Богодухів, вул. Шевченка 1')['kinds']['water'] ?? []; $pe7 = $pv('м. Переяслав, вул. Шевченка 1')['kinds']['water'] ?? [];
ok('вода 97-ї: Біляївка, Рідне — 30,00 (№ 46), інші села — 44,60 · Берестин 53,98 / 96,02 (не 71,88) · Наталине — повні 71,88 · Богодухів 66,50 / 55,19, 2027 — 69,96 · Переяслав 2027 — 37,20 / 67,50',
  [$bl7['supply'] ?? null, $rd7['supply'] ?? null, $vo7['supply'] ?? null] === [30.0, 30.0, 44.6] && str_contains($bl7['src'] ?? '', '№ 46 від 23.03.2026') && ($bl7['from'] ?? null) === '2026-04-01'
  && [$br7['supply'] ?? null, $br7['drain'] ?? null] === [53.98, 96.02] && str_contains($br7['note'] ?? '', '71,88') && ($nt7['supply'] ?? null) === 71.88
  && [$bg7['supply'] ?? null, $bg7['drain'] ?? null, $bg7['from'] ?? null] === [66.5, 55.19, '2026-05-01'] && (($bg7['next'] ?? [])['supply'] ?? (($bg7['next'][0] ?? [])['supply'] ?? null)) === 69.96
  && (($pe7['next'] ?? [])['supply'] ?? (($pe7['next'][0] ?? [])['supply'] ?? null)) === 37.2 && ($pe7['supply'] ?? null) === 34.14,
  [$bl7['supply'] ?? null, $rd7['supply'] ?? null, $vo7['supply'] ?? null, $br7['supply'] ?? null, $nt7['supply'] ?? null, $bg7, $pe7['next'] ?? null]);
// 98-а: Златопіль — Ржавчик 56,74 (№ 549), Грушине/Караченців — свої (не міські 64,62), тепло населенню 2 107,93 (№ 548); Роздільна 75,07 (№ 137, з 01.06.2025);
// Подільськ — тариф продовжено на 2026 + абонплата 19,50; Моршин — програма допомоги № 1447; Борислав — 73,85 повний, населенню 51,60
$zr8 = $pv('с. Ржавчик, Лозівський р-н')['kinds'] ?? []; $zg8 = $pv('с. Грушине, Златопільська громада')['kinds']['water'] ?? []; $zl8 = $pv('м. Златопіль, вул. Миру 1')['kinds'] ?? [];
$rz8 = $pv('м. Роздільна, вул. Європейська 1')['kinds']['water'] ?? []; $pd8 = $pv('м. Подільськ, вул. Соборна 1')['kinds']['water'] ?? [];
$mo8 = $pv('м. Моршин, вул. Привокзальна 1')['kinds']['water'] ?? []; $bo8 = $pv('м. Борислав, вул. Шевченка 1')['kinds']['water'] ?? [];
ok('98-а: Ржавчик 56,74 · Грушине 69,38 (99-а, № 814; не міські 64,62) · Златопіль: вода 64,62, тепло 2 107,93 · Роздільна 75,07 з 01.06.2025 · Подільськ 59,86 + абонплата 19,50 · Моршин — допомога № 1447 · Борислав 51,60 (повний 73,85)',
  ($zr8['water']['supply'] ?? null) === 56.74 && str_contains($zr8['water']['src'] ?? '', '№ 549') && ($zg8['supply'] ?? null) === 69.38 && str_contains($zg8['src'] ?? '', '№ 814') && str_contains($zg8['note'] ?? '', '47,46')
  && ($zl8['water']['supply'] ?? null) === 64.62 && ($zl8['heat']['price'] ?? null) === 2107.93 && ($zl8['heat']['abon'] ?? null) === 15.41
  && [$rz8['supply'] ?? null, $rz8['from'] ?? null] === [75.07, '2025-06-01'] && str_contains($rz8['src'] ?? '', '№ 137 від 07.05.2025')
  && ($pd8['supply'] ?? null) === 59.86 && str_contains($pd8['note'] ?? '', '19,50') && str_contains($pd8['src'] ?? '', '№ 391')
  && ($mo8['supply'] ?? null) === 61.766 && str_contains($mo8['src'] ?? '', '№ 1447') && ($bo8['supply'] ?? null) === 51.6 && str_contains($bo8['note'] ?? '', '73,85'),
  [$zr8['water']['supply'] ?? null, $zg8['supply'] ?? 'x', $zl8['heat']['price'] ?? null, $rz8['supply'] ?? null, $pd8['supply'] ?? null, $mo8['supply'] ?? null, $bo8['supply'] ?? null]);
// 99-а: Хмельницька область (km) — КАТОТТГ (60 громад), світло Хмельницькобленерго, газ Газмережі (Шепетівка — Шепетівкагаз), Хмельницька громада:
// вода 28,872 / 28,992 з 15.07.2026 (№ 1121), гаряча 87,59 і тепло 1 480,92 для населення на час воєнного стану (№ 1612 від 22.10.2026)
$km1 = $pv('Хмельницкий, ул. Проскуровская 1'); $km2 = $pv('Проскурів, вул. Соборна 1'); $km3 = $pv('Хмельницька обл., м. Шепетівка, вул. Шевченка 1');
$km4 = $pv('Нетешин, ул. Шевченко 1'); $km5 = $pv('Переяслав-Хмельницкий, ул. Шкильная 1'); $km6 = $pv('Червоне, Полонська громада');
$kmA = json_decode(file_get_contents(__DIR__ . '/../app/data/km_katottg.json'), true);
ok('99-а: Хмельниччина — «Хмельницкий» і «Проскурів» → Хмельницька громада: вода 28,872 / 28,992 з 15.07.2026 (№ 1121), гаряча 87,59, тепло 1 480,92 (№ 1612); світло — Хмельницькобленерго, газ 1,848; Шепетівка — Шепетівкагаз 1,284; Нетішин — ВП ХАЕС (100-а); Переяслав-Хмельницький — Київщина; Червоне (Полонська) → Андріївка',
  count($kmA['hromadas'] ?? []) === 60 && ($km1['place']['r'] ?? '') === 'km' && ($km1['place']['hromada'] ?? '') === 'Хмельницька' && ($km2['place']['name'] ?? '') === 'Хмельницький'
  && [$km1['kinds']['water']['supply'] ?? null, $km1['kinds']['water']['drain'] ?? null, $km1['kinds']['water']['hot'] ?? null, $km1['kinds']['water']['from'] ?? null] === [28.872, 28.992, 87.59, '2026-07-15']
  && str_contains($km1['kinds']['water']['src'] ?? '', '№ 1121 від 14.07.2026') && ($km1['kinds']['heat']['price'] ?? null) === 1480.92 && str_contains($km1['kinds']['heat']['src'] ?? '', '№ 1612')
  && ($km1['kinds']['elec']['net'] ?? '') === 'АТ «Хмельницькобленерго»' && ($km1['kinds']['gas']['dist'] ?? null) === 1.848 && str_starts_with($km1['kinds']['gas']['grm'] ?? '', 'Газмережі')
  && ($km3['kinds']['gas']['grm'] ?? '') === 'ПАТ «Шепетівкагаз»' && ($km3['kinds']['gas']['dist'] ?? null) === 1.284 && ($km3['kinds']['gas']['org'] ?? '') === 'ГК «Нафтогаз України»'
  && ($km4['place']['name'] ?? '') === 'Нетішин' && str_contains($km4['kinds']['water']['org'] ?? '', 'Хмельницька АЕС') && ($km5['place']['r'] ?? '') === 'kv' && ($km6['place']['name'] ?? '') === 'Андріївка',
  [$km1['place'] ?? $km1, $km1['kinds']['water'] ?? null, $km3['kinds']['gas'] ?? null, $km4['place'] ?? $km4, $km5['place'] ?? $km5, $km6['place'] ?? $km6]);
// 193-я: Запорізька область (zp) — КАТОТТГ 67 громад; 42 тимчасово окуповані цілком і 6 частково (Перелік Мінрозвитку № 376, ред. 13.11.2026): там жодного постачальника,
// лише пояснення; Запоріжжя — вода 41,688 / 27,684 з 01.06.2026 (№ 423), тепло 1 655,08 (Концерн МТМ); Вільнянськ — Облводоканал; світло — лист на pokaz@zoe.com.ua (робот zoe)
$zp1 = $pv('Запорожье, пр. Соборный 10'); $zp2 = $pv('Запоріжжя, вул. Перемоги 1'); $zp3 = $pv('Мелитополь, ул. Ленина 1'); $zp4 = $pv('Мирне, Гуляйпільська громада');
$zp5 = $pv('Гуляйполе, вул. Шевченка 1'); $zp6 = $pv('Вольнянск, ул. Центральная 1'); $zp7 = $pv('Енергодар'); $zp8 = $pv('Куйбышево');
$zpA = json_decode(file_get_contents(__DIR__ . '/../app/data/zp_katottg.json'), true); $zpD = json_decode(file_get_contents(__DIR__ . '/../app/data/prov_zp.json'), true);
$zpTotOk = true; foreach ($zpD['tot'] as $hk => $t) { $hid = null; foreach ($zpA['hromadas'] as $id => $h) if (($h['k'] ?? $h['n']) === $hk) $hid = $id;
  if (!$hid || !preg_match('/^2022-0[23]-\d\d$/', $t['from'] ?? '')) $zpTotOk = false;
  foreach ((array)($t['part'] ?? []) as $n) if (!array_filter($zpA['settlements'], fn($x) => $x['h'] === $hid && $x['n'] === $n)) $zpTotOk = false; }
ok('193-я: Запоріжжя — «Запорожье» → Запорізька громада: вода 41,688 / 27,684 з 01.06.2026 (№ 423), тепло МТМ 1 655,08, світло — робот zoe; окуповані Мелітополь, Енергодар, Кам’янка (Більмак, Куйбишеве) і Мирне (Гуляйпільська) — без постачальників і з поясненням, Гуляйполе — ні; Вільнянськ — Облводоканал 54,648',
  count($zpA['hromadas'] ?? []) === 67 && $zpTotOk && count($zpD['tot']) === 48 && ($zp1['place']['r'] ?? '') === 'zp' && ($zp1['place']['hromada'] ?? '') === 'Запорізька' && ($zp2['place']['name'] ?? '') === 'Запоріжжя'
  && [$zp1['kinds']['water']['supply'] ?? null, $zp1['kinds']['water']['drain'] ?? null, $zp1['kinds']['water']['from'] ?? null, $zp1['kinds']['water']['win'] ?? null] === [41.688, 27.684, '2026-06-01', [1, 31]]
  && str_contains($zp1['kinds']['water']['doc'] ?? '', '№ 423 від 28.05.2026') && ($zp1['kinds']['heat']['price'] ?? null) === 1655.08 && ($zp1['kinds']['heat']['org'] ?? '') === 'Концерн «Міські теплові мережі»'
  && ($zp1['kinds']['elec']['via'] ?? '') === 'zoe' && ($zp1['kinds']['elec']['net'] ?? '') === 'АТ «Запоріжжяобленерго»' && ($zp1['kinds']['gas']['dist'] ?? null) === 1.104 && empty($zp1['tot'])
  && ($zp3['place']['name'] ?? '') === 'Мелітополь' && ($zp3['tot']['from'] ?? '') === '2022-02-25' && array_key_exists('org', $zp3['kinds']['elec'] ?? []) && empty($zp3['kinds']['elec']['org']) && empty($zp3['kinds']['elec']['via']) && empty($zp3['kinds']['gas']['grm'])
  && str_contains($zp3['kinds']['water']['note'] ?? '', 'Тимчасово окупована') && str_contains($zp3['kinds']['elec']['src'] ?? '', 'z0380-25') && ($zp7['tot']['from'] ?? '') === '2022-03-04'
  && ($zp8['place']['name'] ?? '') === 'Кам’янка' && !empty($zp8['tot']) && ($zp4['place']['hromada'] ?? '') === 'Гуляйпільська' && !empty($zp4['tot']) && empty($zp5['tot']) && ($zp5['kinds']['elec']['via'] ?? '') === 'zoe'
  && str_contains($zp6['kinds']['water']['org'] ?? '', 'Облводоканал') && ($zp6['kinds']['water']['supply'] ?? null) === 54.648 && ($zp6['kinds']['water']['win'] ?? null) === [25, 31],
  [$zp1['place'] ?? $zp1, $zp1['kinds']['water'] ?? null, $zp3['tot'] ?? $zp3, $zp4['place'] ?? $zp4, $zp5['tot'] ?? null, $zp6['kinds']['water']['org'] ?? null, $zp8['place'] ?? $zp8, $zpTotOk]);
// 195-я: Запорізька — вивіз Запоріжжя (Вельтум 39,69 / 44,33), вода Широкого (Благводсервіс 52,70, без стоків), Матвіївки (намір → check), Степного (Степок 43,00),
// Михайлівки (лише тариф громади, постачальник — з платіжки), Степногірськ — Облводоканал без стоків; tar — сторінки тарифів КП для слеження
$z95a = $pv('Запоріжжя, вул. Перемоги 1'); $z95b = $pv('Широке, Широківська громада'); $z95c = $pv('Степногірськ'); $z95d = $pv('Степне, Запорізький район');
ok('195-я: Запорізька — вивіз Запоріжжя 39,69 / 44,33 (Вельтум), Широке 52,70 без водовідведення, Степногірськ — Облводоканал 54,648 (check), Степне (196-я: Облводоканал з 01.10.2026); tar у Водоканалу й МТМ',
  ($z95a['kinds']['waste']['price'] ?? null) === 39.69 && ($z95a['kinds']['waste']['priv'] ?? null) === 44.33 && str_contains($z95a['kinds']['waste']['org'] ?? '', 'Вельтум')
  && ($zpD['hromadas']['Запорізька']['water']['tar'] ?? '') === 'https://vodokanal.zp.ua/?page_id=16' && ($zpD['hromadas']['Запорізька']['heat']['tar'] ?? '') === 'https://teploseti.zp.ua/taryfy/'
  && ($z95b['kinds']['water']['supply'] ?? null) === 52.7 && array_key_exists('drain', $z95b['kinds']['water'] ?? []) && $z95b['kinds']['water']['drain'] === null && str_contains($z95b['kinds']['water']['doc'] ?? '', '№ 236')
  && ($z95c['kinds']['water']['supply'] ?? null) === 54.648 && !empty($z95c['kinds']['water']['check']) && str_contains($z95c['kinds']['water']['org'] ?? '', 'Облводоканал')
  && ($z95d['kinds']['water']['supply'] ?? null) === 54.648 && str_contains($z95d['kinds']['water']['org'] ?? '', 'Облводоканал') && ($zpD['hromadas']['Матвіївська']['water']['drain'] ?? null) === 60.5 && !empty($zpD['hromadas']['Матвіївська']['water']['check'])
  && array_key_exists('org', $zpD['hromadas']['Михайлівська (Запорізький р-н)']['water']) && $zpD['hromadas']['Михайлівська (Запорізький р-н)']['water']['org'] === null && ($zpD['hromadas']['Михайлівська (Запорізький р-н)']['water']['drain'] ?? null) === 40.8,
  [$z95a['kinds']['waste'] ?? $z95a, $z95b['place'] ?? $z95b, $z95b['kinds']['water'] ?? null, $z95c['place'] ?? $z95c, $z95d['place'] ?? $z95d]);
// 196-я: банка monobank «на каву» — посилання лише send.monobank.ua/jar/<id>; пункт меню й рядок у Налаштуваннях лише з посиланням, у застосунку iOS — ні
$jn = [Admin::jarNorm('https://send.monobank.ua/jar/8AbCdEf123'), Admin::jarNorm('send.monobank.ua/jar/8AbCdEf123/?t=1#x'), Admin::jarNorm('http://send.monobank.ua/jar/8AbCdEf123'),
  Admin::jarNorm('https://evil.example/jar/8AbCdEf123'), Admin::jarNorm('https://send.monobank.ua/jar/<x>'), Admin::jarNorm('')];
$jsA = (string)@file_get_contents(dirname(__DIR__) . '/web/src/app.js'); $jsI = (string)@file_get_contents(dirname(__DIR__) . '/web/src/i18n.js');
ok('196-я: банка — нормалізація посилання (без ?, #, «/», з https), чужий домен і сміття — порожньо; jarNav у меню, рядок під «Акаунтом», не в застосунку; тексти uk і ru',
  $jn === ['https://send.monobank.ua/jar/8AbCdEf123', 'https://send.monobank.ua/jar/8AbCdEf123', 'https://send.monobank.ua/jar/8AbCdEf123', '', '', '']
  && in_array('jar_url', Cfg::RUNTIME, true) && str_contains($jsA, "jarNav() + '</nav>'") && str_contains($jsA, "x[0] === 'pgs_acc' && jarUrl()") && str_contains($jsA, 'return !APP && JAR_RE.test(u)')
  && substr_count($jsI, "jar_t: '") === 2 && str_contains($jsI, 'Банка на каву та сказати дякую') && str_contains($jsI, 'Банка на кофе и сказать спасибо'), $jn);
// 196-я: Запорізька — вода решти громад: Долинське 57,80 (№ 105), Новоолександрівка й Степне — Облводоканал, Павлівське 50,80 (№ 352), Комишуваха 30,079 (check),
// Біленьке — КП «Біленьке» з вікном 25–30 і роботом blnk (e-mail з п. 22 договору), Дніпровка — своє КП, Верхня Терса 19,68
$z96 = fn($a) => $pv($a)['kinds']['water'] ?? [];
$d96 = $z96('Долинське, Запорізький район'); $n96 = $z96('Новоолександрівка, Запорізький район'); $p96 = $z96('Павлівське, Запорізький район'); $k96 = $z96('Комишуваха');
$b96 = $z96('Біленьке, Запорізький район'); $dn96 = $z96('Дніпровка, Запорізький район'); $vt96 = $z96('Верхня Терса'); $pm96 = $z96('Петро-Михайлівка');
ok('196-я: Запорізька — Долинське 57,80 (№ 105), Новоолександрівка — Облводоканал 54,648, Павлівське 50,80 (№ 352), Комишуваха 30,079 (check), Біленьке — КП «Біленьке» 25–30 via blnk, Дніпровка й Петро-Михайлівка — свої КП, Верхня Терса 19,68',
  ($d96['supply'] ?? null) === 57.8 && str_contains($d96['doc'] ?? '', '№ 105') && str_contains($d96['org'] ?? '', 'Долинське')
  && ($n96['supply'] ?? null) === 54.648 && str_contains($n96['org'] ?? '', 'Облводоканал') && ($n96['win'] ?? null) === [25, 31]
  && ($p96['supply'] ?? null) === 50.8 && str_contains($p96['doc'] ?? '', '№ 352') && ($k96['supply'] ?? null) === 30.079 && !empty($k96['check'])
  && ($b96['org'] ?? '') === 'КП «Біленьке»' && ($b96['win'] ?? null) === [25, 30] && ($b96['via'] ?? '') === 'blnk' && ($b96['robot'] ?? '') === 'server'
  && (LocalBot::BOTS['blnk']['to'] ?? '') === 'kp.bilenke@gmail.com' && (LocalBot::BOTS['blnk']['win'] ?? null) === [25, 30] && (LocalBot::BOTS['blnk']['t'] ?? '') === 'mail'
  && str_contains($dn96['org'] ?? '', 'Дніпровської') && str_contains($pm96['org'] ?? '', 'Петро-Михайлівський') && ($vt96['supply'] ?? null) === 19.68,
  [$d96['org'] ?? null, $n96['org'] ?? null, $p96['supply'] ?? null, $k96['supply'] ?? null, $b96['via'] ?? null, $dn96['org'] ?? null, $vt96['supply'] ?? null]);
// 100-а: Хмельниччина — 8 громад по населенню: вода, тепло (мораторій — тариф на 24.02.2022), строки й канали показань
$kp0 = $pv('Каменец-Подольский, ул. Соборная 1')['kinds'] ?? []; $sp0 = $pv('Шепетовка, ул. Шевченко 1')['kinds'] ?? []; $nt0 = $pv('Нетешин, ул. Шевченко 1')['kinds'] ?? [];
$sl0 = $pv('Славута, ул. Соборности 1')['kinds'] ?? []; $sk0 = $pv('Староконстантинов, ул. Острожского 1')['kinds'] ?? []; $pl0 = $pv('м. Полонне, вул. Лесі Українки 1')['kinds'] ?? [];
$kr0 = $pv('Красилов, ул. Грушевского 1')['kinds'] ?? []; $vl0 = $pv('Волочиськ, вул. Незалежності 1')['kinds'] ?? [];
$wv = fn($k) => [$k['water']['supply'] ?? null, $k['water']['drain'] ?? null, $k['water']['from'] ?? null];
ok('100-а: Кам’янець 29,03 / 26,18 з 01.08.2026 (№ 638, № 646), тепло 1 597,73 · Шепетівка 61,21 / 54,72 (№ 389), тепло 2 293,76 · Нетішин 51,43 / 51,38, з 2027 — 60,91 / 60,82, тепло 302,66 · Славута 51,83 / 50,34 (№ 292) · Старокостянтинів 26,89 / 24,62 (на 24.02.2022) · Полонне 35,62 / 39,61 (101-а: № 36), тепло 1 985,25 · Красилів 34,16 / 23,34 (№ 2964) · Волочиськ 59,65 / 38,95 (№ 414)',
  $wv($kp0) === [29.03, 26.18, '2026-08-01'] && str_contains($kp0['water']['src'] ?? '', '№ 646') && str_contains($kp0['water']['how'] ?? '', 'до 28 числа') && ($kp0['heat']['price'] ?? null) === 1597.73
  && $wv($sp0) === [61.21, 54.72, '2026-10-01'] && str_contains($sp0['water']['src'] ?? '', '№ 389') && ($sp0['heat']['price'] ?? null) === 2293.76 && ($sp0['gas']['grm'] ?? '') === 'ПАТ «Шепетівкагаз»'
  && $wv($nt0) === [51.43, 51.38, '2026-01-01'] && ($nt0['water']['next']['supply'] ?? null) === 60.91 && ($nt0['heat']['price'] ?? null) === 302.66
  && $wv($sl0) === [51.83, 50.34, '2026-10-01'] && str_contains($sl0['water']['note'] ?? '', '23,24') && ($sl0['heat']['price'] ?? null) === 2215.33
  && [$sk0['water']['supply'] ?? null, $sk0['water']['drain'] ?? null] === [26.89, 24.62] && str_contains($sk0['water']['how'] ?? '', 'з 10 числа по 3') && ($sk0['heat']['price'] ?? null) === 1747.57
  && ($pl0['water']['org'] ?? '') === 'КП «Полонне тепловодопостачання»' && $wv($pl0) === [35.62, 39.61, '2025-02-01'] && str_contains($pl0['water']['src'] ?? '', '№ 36') && ($pl0['heat']['price'] ?? null) === 1985.25
  && $wv($kr0) === [34.16, 23.34, '2026-08-01'] && str_contains($kr0['water']['src'] ?? '', '№ 2964') && ($kr0['heat']['price'] ?? null) === 1315.32
  && $wv($vl0) === [59.65, 38.95, '2026-09-01'] && str_contains($vl0['water']['how'] ?? '', 'з 25 числа') && empty($vl0['heat']['price']) && str_contains($vl0['heat']['org'] ?? '', 'Тепловик'),
  [$wv($kp0), $wv($sp0), $wv($nt0), $wv($sl0), $wv($sk0), $pl0['water']['org'] ?? null, $wv($kr0), $wv($vl0)]);
// 101-а: Хмельниччина — ще громади: Ізяслав, Городок, Деражня, Дунаївці, Віньківці, Теофіполь (+ Летичів, Білогір'я — «з платіжки»; Ярмолинці, Чемерівці, Нова Ушиця — за таблицею 2025)
$iz1 = $pv('Изяслав, ул. Шевченко 1')['kinds'] ?? []; $gr1 = $pv('Городок, Хмельницкая обл., ул. Грушевского 1')['kinds'] ?? []; $dr1 = $pv('м. Деражня, вул. Миру 1')['kinds'] ?? [];
$dn1 = $pv('Дунаевцы, ул. Шевченко 1')['kinds'] ?? []; $vn1 = $pv('смт Віньківці, вул. Соборна 1')['kinds'] ?? []; $tf1 = $pv('смт Теофіполь, вул. Шевченка 1')['kinds'] ?? [];
$lt1 = $pv('смт Летичів, вул. Соборна 1')['kinds'] ?? []; $ya1 = $pv('смт Ярмолинці, вул. Шевченка 1')['kinds'] ?? [];
ok('101-а: Ізяслав 54,25 / 49,61 з 01.11.2026 (check), тепло 1 674,55 (№ 270) · Городок 20,44 / 9,25 · Деражня 32,09 / 48,57 (№ 93) · Дунаївці 44,88 / 58,30 (№ 159), тепло — лише бюджетним · Віньківці 35,85 / 43,85 (№ 177) · Теофіполь 43,80 / 27,20 · Летичів — з платіжки · Ярмолинці 24,90 / 39,20',
  $wv($iz1) === [54.25, 49.61, '2026-11-01'] && !empty($iz1['water']['check']) && ($iz1['heat']['price'] ?? null) === 1674.55 && str_contains($iz1['heat']['src'] ?? '', '№ 270')
  && $wv($gr1) === [20.44, 9.25, '2020-06-01'] && str_contains($gr1['water']['org'] ?? '', 'Городоккомунсервіс')
  && $wv($dr1) === [32.09, 48.57, '2026-07-01'] && str_contains($dr1['water']['src'] ?? '', '№ 93') && str_contains($dr1['water']['how'] ?? '', '(068) 910-26-27')
  && $wv($dn1) === [44.88, 58.3, '2026-06-01'] && str_contains($dn1['water']['src'] ?? '', '№ 159') && empty($dn1['heat']['org']) && str_contains($dn1['heat']['note'] ?? '', 'бюджетним')
  && $wv($vn1) === [35.85, 43.85, '2026-07-01'] && str_contains($vn1['water']['note'] ?? '', '22,40') && $wv($tf1) === [43.8, 27.2, '2026-04-02']
  && ($lt1['water']['org'] ?? '') === 'КГП «Злагода»' && [$lt1['water']['supply'] ?? null, $lt1['water']['drain'] ?? null] === [32.2, 37.5] &&   // 104-а: рішення № 98 від 08.06.2026 з 01.07.2026 (населення — 32,20 з 50,20)
  [$ya1['water']['supply'] ?? null, $ya1['water']['drain'] ?? null] === [24.9, 39.2],
  [$wv($iz1), $wv($gr1), $wv($dr1), $wv($dn1), $wv($vn1), $wv($tf1), $lt1['water']['org'] ?? null, $wv($ya1), $gr1 ? null : $pv('Городок, Хмельницкая обл., ул. Грушевского 1')]);
// 99-а: «повний ≠ населення» — Немішаєве 56,55 (пільгові 40,80 закінчились, вікно 25–31), Українка 53,06 для всіх, Арциз № 155
$nm9 = $pv('с. Немішаєве, вул. Шевченка 1')['kinds']['water'] ?? []; $uk9 = $pv('м. Українка, вул. Юності 1')['kinds']['water'] ?? []; $ar9 = $pv('м. Арциз, вул. Миру 1')['kinds']['water'] ?? [];
ok('99-а: Немішаєве 56,55 / 68,65, пільгові 40,80 / 47,88 — в note, показання з 25 по 31; Українка 53,06 — і населенню, абонплата 10,01; Арциз — № 155',
  [$nm9['supply'] ?? null, $nm9['drain'] ?? null] === [56.55, 68.65] && str_contains($nm9['note'] ?? '', '40,80') && str_contains($nm9['how'] ?? '', '25 по 31') && str_contains($nm9['src'] ?? '', '№ 1383')
  && ($uk9['supply'] ?? null) === 53.06 && str_contains($uk9['note'] ?? '', '10,01') && str_contains($ar9['src'] ?? '', '№ 155'), [$nm9['how'] ?? null, $uk9['note'] ?? null, $ar9['supply'] ?? null]);
// форма адреси (61-а сесія): підказка населеного пункту під час набору
$sg = fn($q, $r = 'kh') => array_map(fn($x) => $x['n'] . '/' . $x['r'] . '/' . $x['c'], Providers::suggest($q, $r)['items']);
$s1 = $sg('Льв'); $s2 = $sg('Харьк'); $s3 = $sg('Киев'); $s4 = $sg('Александровк'); $s5 = $sg('м. Бровар'); $s6 = $sg('Олександрівка', 'od'); $s7 = $sg('Ы'); $s8 = $sg('Мала Дан');
ok('suggest: «Льв» → Львів (lv), «Харьк» → Харків першим, «Киев» → Київ (ky), «Александровк» → Олександрівка (kh першими), «м. Бровар» → Бровари, свій регіон першим, 1 літера — порожньо, до 8',
  ($s1[0] ?? '') === 'Львів/lv/M' && ($s2[0] ?? '') === 'Харків/kh/M' && ($s3[0] ?? '') === 'Київ/ky/M' && str_starts_with($s4[0] ?? '', 'Олександрівка/kh/') && ($s5[0] ?? '') === 'Бровари/kv/M'
  && str_starts_with($s6[0] ?? '', 'Олександрівка/od/') && $s7 === [] && ($s8[0] ?? '') === 'Мала Данилівка/kh/X' && count($sg('Нов')) === 8, [$s1, $s2, $s3, $s4[0] ?? null, $s5, $s6[0] ?? null, $s8[0] ?? null]);
$sx = Providers::suggest('Львів')['items'][0] ?? [];
ok('suggest: пункт — як у довіднику (n, h, r, c, громада, район, область) — застосунок кладе його в p.city і p.settle', ($sx['h'] ?? '') !== '' && $sx['hromada'] === 'Львівська' && $sx['district'] === 'Львівський' && $sx['oblast'] === 'Львівська' && $sx['c'] === 'M', $sx);
ok('графік відключень — лише Харківщина: адреса рядком (як було) і p.city kh — так; p.city lv — ні',
  Gpv::khPlace(['address' => 'вул. Сумська, 10']) && Gpv::khPlace(['city' => ['n' => 'Харків', 'r' => 'kh']]) && !Gpv::khPlace(['city' => ['n' => 'Львів', 'r' => 'lv']]));
// довідник v2: уся область — описки, рос. назви, старі назви, уточнення
$v = fn($q, $n = null, $h = null) => Providers::lookup($q, $n, $h);
$c1 = $v('Чугуев, ул. Мира 2'); $c2 = $v('Балаклея, Жовтнева 5'); $c3 = $v('Красноград, Полтавская 10'); $c4 = $v('г. Первомайский, ул. Мира 1'); $c5 = $v('Южный, Кирова 5');
ok('v2: рос. назви (Чугуев, Балаклея) і старі (Красноград → Берестин, Первомайский → Златопіль, Южный → Південне — місто, не село) → пункт і громада',
  $c1['place']['name'] === 'Чугуїв' && $c2['place']['name'] === 'Балаклія' && $c3['place']['name'] === 'Берестин' && $c3['how'] === 'old' && $c3['place']['hromada'] === 'Берестинська'
  && $c4['place']['name'] === 'Златопіль' && $c4['place']['hromada'] === 'Златопільська' && $c5['place']['name'] === 'Південне' && $c5['place']['kind'] === 'M', [$c1['place'] ?? $c1, $c3['place'] ?? $c3, $c5['place'] ?? $c5]);
$t1 = $v('Волчанск'); $t2 = $v('Двуречная'); $t3 = $v('Малоданилівка'); $t4 = $v('Песочин, Набережная 3');
ok('v2: описки й рос. форми (Волчанск, Двуречная, «Малоданилівка» разом, Песочин) → how typo; Песочин — селище, «Не той?» — село в Богодухівській',
  $t1['place']['name'] === 'Вовчанськ' && $t1['how'] === 'typo' && $t2['place']['name'] === 'Дворічна' && $t3['place']['name'] === 'Мала Данилівка' && $t4['place']['name'] === 'Пісочин' && $t4['place']['kind'] === 'X'
  && count($t4['alts']) === 1 && $t4['alts'][0]['hromada'] === 'Богодухівська', [$t1['how'] ?? $t1, $t4]);
$m1 = $v('Миколаївка, вул. Миру 5'); $m2 = $v('с. Олександрівка, Дергачівський р-н'); $m3 = $v('Миколаївка, вул. Миру 5', $m1['candidates'][3]['n'] ?? '', $m1['candidates'][3]['h'] ?? '');
ok('v2: Миколаївка (17 у області, 13 громад) → reason ambiguous і список «Уточніть» (пункт, громада, район); старий район звужує; уточнення n+h → how settled',
  !$m1['found'] && $m1['reason'] === 'ambiguous' && count($m1['candidates']) >= 12 && !empty($m1['candidates'][0]['hromada']) && !empty($m1['candidates'][0]['district'])
  && !$m2['found'] && count($m2['candidates']) === 2 && $m3['found'] && $m3['how'] === 'settled' && $m3['place']['h'] === $m1['candidates'][3]['h'], [count($m1['candidates'] ?? []), $m2['candidates'] ?? $m2, $m3['how'] ?? $m3]);
// довідник, 26-та сесія: датований тариф Харківводоканалу, виправлення й нові громади
$hw = $k1['kinds']['water'];
Providers::$today = '2027-01-02'; Providers::reset(); $hw2 = $pv('пр. Победы 86А, кв. 61')['kinds']['water']; Providers::$today = '2026-11-05'; Providers::reset();
ok('Харків (рішення № 509): до 01.01.2027 — 48,629 / 20,61 і next 57,504 / 27,992; з 02.01.2027 — уже 57,504 / 27,992 з 2027-01-01, без next',
  $hw['supply'] === 48.629 && $hw['drain'] === 20.61 && ($hw['next']['from'] ?? '') === '2027-01-01' && $hw['next']['supply'] === 57.504 && $hw['next']['drain'] === 27.992
  && $hw2['supply'] === 57.504 && $hw2['drain'] === 27.992 && $hw2['from'] === '2027-01-01' && !isset($hw2['next']), [$hw, $hw2]);
ok('Providers::dated: список кроків — чинний останній, що настав; наступний — у next; без next — як є',
  Providers::dated(['supply' => 1, 'next' => [['from' => '2027-06-01', 'supply' => 3], ['from' => '2026-01-01', 'supply' => 2]]], '2026-11-05') === ['supply' => 2, 'from' => '2026-01-01', 'next' => ['from' => '2027-06-01', 'supply' => 3]]
  && Providers::dated(['supply' => 5], '2026-11-05') === ['supply' => 5]);
// 170-а: підстава ціни — doc; крок next без своєї підстави знімає стару, зі своєю — ставить свою
ok('довідник: doc — Харків «Рішення виконкому Харківської міської ради від 23.09.2026 № 509»; з 02.01.2027 — підстава кроку (рішення від 12.11.2026, 191-а); крок без doc — без doc; крок з doc — свій; ProvEdit тримає doc',
  ($hw['doc'] ?? '') === 'Рішення виконкому Харківської міської ради від 23.09.2026 № 509' && str_starts_with($hw2['doc'] ?? '', 'Рішення виконкому Харківської міської ради від 12.11.2026')
  && !isset(Providers::dated(['supply' => 1, 'doc' => 'А', 'next' => ['from' => '2026-01-01', 'supply' => 2]], '2026-11-05')['doc'])
  && (Providers::dated(['supply' => 1, 'doc' => 'А', 'next' => ['from' => '2026-01-01', 'supply' => 2, 'doc' => 'Б']], '2026-11-05')['doc'] ?? '') === 'Б'
  && (ProvEdit::clean(['org' => 'X', 'doc' => ' Рішення № 1 від 01.01.2026 '])['doc'] ?? '') === 'Рішення № 1 від 01.01.2026', [$hw['doc'] ?? null, $hw2['doc'] ?? null]);
$w = fn($q) => $pv($q)['kinds'] ?? [];
$bl = $w('Балаклія, вул. Жовтнева 5'); $lz = $w('м. Лозова, вул. Ломоносова 2'); $cg = $w('Чугуїв, вул. Миру 2'); $mf = $w('Мерефа, вул. Дніпровська 1');
ok('вода: Балаклія — населення 38,80 / 59,50 з 01.11.2026 (не 74,08 — то бюджет; абонплата в note); Лозова 48 / 51 з 01.11.2024 і бот; Чугуїв 31,62 / 22,62; Мерефа — водовідведення 54,33',
  $bl['water']['supply'] === 38.8 && $bl['water']['drain'] === 59.5 && $bl['water']['from'] === '2026-11-01' && str_contains($bl['water']['note'] ?? '', '16,97') && $lz['water']['supply'] === 48.0 && $lz['water']['drain'] === 51.0 && $lz['water']['from'] === '2024-11-01'
  && str_contains($lz['water']['bot'] ?? '', 't.me/') && $cg['water']['supply'] === 31.62 && $cg['water']['drain'] === 22.62 && $mf['water']['drain'] === 54.33, [$bl['water'] ?? null, $lz['water'] ?? null]);
$bg = $w('Богодухов, ул. Шевченко 1'); $rg = $w('смт Рогань, вул. Шкільна 3'); $pd = $w('Южный, Кирова 5'); $bz = $w('Безлюдовка, ул. Мира 2'); $sl = $w('Слобожанське, вул. Ювілейна 4'); $zl = $w('г. Первомайский, мкр 1/2');
ok('нові громади: Богодухів 66,50 / 55,19 з 01.05.2026 (97-а; було 29,26 / 48,19); Рогань — вода 21,54 / 16,97 і тепло 1 839,62 (не ХТМ); Південне 28,84 без водовідведення; Безлюдівка 23,072 / 23,667; Слобожанське — тепло від Зміївської ТЕС; Златопіль — КП «Тепломережі»',
  $bg['water']['supply'] === 66.5 && $bg['water']['drain'] === 55.19 && $rg['water']['supply'] === 21.54 && $rg['heat']['price'] === 1839.62 && !isset($rg['heat']['via'])
  && $pd['water']['supply'] === 28.84 && $pd['water']['drain'] === null && $bz['water']['supply'] === 23.072 && str_contains($sl['heat']['org'] ?? '', 'Зміївська ТЕС')
  && str_contains($zl['water']['org'] ?? '', 'Тепломережі') && str_contains($zl['heat']['org'] ?? '', 'Тепломережі'), [$bg['water'] ?? null, $rg['heat'] ?? null, $pd['water'] ?? null]);
$lb = $w('Люботин, вул. Слобожанська 26'); $zv = $w('Зміїв, вул. Харківська 1'); $iz = $w('Ізюм, вул. Соборна 1'); $dr = $w('Дергачі, вул. Сумський шлях 1'); $sn = $w('Солоницівка, вул. Пушкіна 3');
ok('27-ма сесія: Люботин 56,88 / 76,68 з 01.10.2026 (рішення № 423); Зміїв 70 / 80,70 з 01.08.2026; Ізюм 26,904 / 22,968; Дергачі 29,70 / 9,65 і тепло КП «Постачальник послуг»; Солоницівка — вода 69,72 від КП, тепло лишається ХТМ',
  $lb['water']['supply'] === 56.88 && $lb['water']['drain'] === 76.68 && $lb['water']['from'] === '2026-10-01' && $zv['water']['supply'] === 70.0 && $zv['water']['drain'] === 80.7
  && $iz['water']['supply'] === 26.904 && $iz['water']['drain'] === 22.968 && $dr['water']['supply'] === 29.7 && str_contains($dr['heat']['org'] ?? '', 'Постачальник послуг')
  && $sn['water']['supply'] === 69.72 && $sn['water']['drain'] === null && str_contains($sn['water']['org'] ?? '', 'Солоницівське') && ($sn['heat']['via'] ?? '') === 'htm', [$lb['water'] ?? null, $sn['water'] ?? null]);
$kt = $w('с. Котлярі, вул. Миру 1'); $bu = $w('смт Буди, вул. Шевченка 2'); $fs = $w('с. Феськи, вул. Центральна 3'); $es = $w('Есхар, вул. Шевченка 1'); $mr = $w('с. Мала Рогань, вул. Миру 4');
ok('пункти зі своїм постачальником: Котлярі 16,29 / 11,75 (решта Безлюдівської — 23,072); Буди — КП «Будиводоканал»; Феськи — «Феськівське ЖКГ»; Есхар — «Вода Есхара»; Мала Рогань — «Малороганський комунгосп»',
  $kt['water']['supply'] === 16.29 && $kt['water']['drain'] === 11.75 && $bz['water']['supply'] === 23.072 && str_contains($bu['water']['org'] ?? '', 'Будиводоканал') && $bu['water']['supply'] === null
  && str_contains($fs['water']['org'] ?? '', 'Феськівське') && str_contains($es['water']['org'] ?? '', 'Вода Есхара') && str_contains($mr['water']['org'] ?? '', 'Малороганський'), [$kt['water'] ?? null, $bu['water'] ?? null]);
$iy = $pv('с. Іськів Яр'); $sb = $pv('Сосновий Бір, вул. Лісна 1'); $dk = $v('Олександрівка, Дергачівський р.');
ok('назва на «-р» — не район: Есхар, Іськів Яр, Сосновий Бір знаходяться; «Дергачівський р.» і далі — підказка району',
  ($es['org'] ?? null) === null && ($iy['place']['name'] ?? '') === 'Іськів Яр' && ($sb['place']['name'] ?? '') === 'Сосновий Бір' && ($dk['reason'] ?? '') === 'ambiguous'
  && Providers::parse('Олександрівка, Дергачівський р.')['d'] === [Providers::nk('Дергачівський')], [$iy['place'] ?? $iy, $sb['place'] ?? $sb]);
$sh = $w('смт Сахновщина, вул. Шевченка 10'); $bv = $w('Барвінкове, вул. Соборна 1'); $bo = $w('Борова, вул. Миру 76');
ok('нові громади 27-ї: Сахновщина 29,15 / 27,92 з 10.01.2022 і телефони КВКП; Барвінкове — для населення 25,91 / 38,39 (96-а; 108,11 — для бюджету); Борова — Борівське КВКП без тарифу',
  $sh['water']['supply'] === 29.15 && $sh['water']['drain'] === 27.92 && count($sh['water']['phones'] ?? []) === 3 && $bv['water']['supply'] === 25.91 && $bv['water']['drain'] === 38.39
  && str_contains($bo['water']['org'] ?? '', 'Борівське') && $bo['water']['supply'] === null, [$sh['water'] ?? null, $bv['water'] ?? null]);
$kp = $w('м. Куп’янськ, вул. Соборна 1'); $vb = $w('смт Великий Бурлук, вул. Шевченка 2'); $pc = $w('Печенеги, ул. Независимости 5'); $ol = $w('с. Картамиш, вул. Миру 3');
$vh = $w('с. Вільхівка, вул. Центральна 1'); $np = $w('смт Новопокровка, вул. Дворянська 9'); $kg = $w('смт Кегичівка, вул. Волошина 7');
ok('28-ма сесія: Куп’янськ — КП «Куп’янський водоканал» і тепло «Куп’янськтеплоенерго»; Великий Бурлук — КВКП «Водоканал»; Печеніги — КП «Джерело»; Картамиш (Олексіївська) — «Агрокомунгосп»; Вільхівка — «Малороганський комунгосп» (як і Мала Рогань); Новопокровка — «Вода Есхара» 21,48 / 24,36, без чужого КП «Новопокровське» (то Дніпропетровщина), Есхар — «Вода Есхара» 21,48 / 24,90 і бот; Кегичівка — 50,00 з лічильником (повний 76,80 у note)',
  str_contains($kp['water']['org'] ?? '', 'Куп’янський водоканал') && str_contains($kp['heat']['org'] ?? '', 'Куп’янськтеплоенерго') && $kp['water']['supply'] === null
  && str_contains($vb['water']['org'] ?? '', 'Великобурлуцьке') && str_contains($pc['water']['org'] ?? '', 'Джерело') && str_contains($ol['water']['org'] ?? '', 'Агрокомунгосп')
  && str_contains($vh['water']['org'] ?? '', 'Малороганський') && str_contains($mr['water']['org'] ?? '', 'Малороганський')
  && str_contains($np['water']['org'] ?? '', 'Вода Есхара') && $np['water']['supply'] === 21.48 && $np['water']['drain'] === 24.36 && !str_contains(json_encode($np, JSON_UNESCAPED_UNICODE), 'Новопокровське')
  && str_contains($es['water']['org'] ?? '', 'Вода Есхара') && $es['water']['drain'] === 24.9 && str_contains($es['water']['bot'] ?? '', 't.me/')
  && $kg['water']['supply'] === 50.0 && $kg['water']['from'] === '2026-01-01' && str_contains($kg['water']['note'] ?? '', '76,80'), [$kp['water'] ?? null, $np['water'] ?? null, $pc['water'] ?? null]);
$sv = $w('смт Савинці, вул. Соборна 43'); $mz = $w('с. Морозівка, Ізюмський р-н'); $zm = $w('с. Залиман'); $ck = $w('смт Чкаловське, вул. Світла 1'); $ml = $w('смт Малинівка, вул. Соїча 5');
$vv = $w('м. Вовчанськ, вул. Соборна 92'); $dr2 = $w('Дергачі, вул. Сумський шлях 1');
ok('29-та сесія (94-а, 95-а): Савинці — КП ЖКГ «Савинське» 56,34 / 62,44 з 01.07.2026 (ВА № 348), решта Савинської — з платіжки (8,14 була абонплата за сміття), Залиман і Довгалівка — 56,34; Чкаловське → Пролісне, КП «Пролісненське ЖКЕУ-2013»; Малинівка — тепло 1 463,06; Борова — тепло КПТМ; Вовчанськ — КП «Вовчанськ» і ПТМ; Дергачі — програма відшкодування в note',
  str_contains($sv['water']['org'] ?? '', 'Савинське') && $sv['water']['supply'] === 56.34 && $sv['water']['drain'] === 62.44 && array_key_exists('org', $mz['water'] ?? []) && $mz['water']['org'] === null && !str_contains(json_encode($mz, JSON_UNESCAPED_UNICODE), '8,14')
  && $zm['water']['supply'] === 56.34 && ($w('с. Довгалівка, Ізюмський р-н')['water']['supply'] ?? null) === 56.34 && str_contains($ck['water']['org'] ?? '', 'Пролісненське') && $ml['heat']['price'] === 1463.06 && str_contains($ml['heat']['org'] ?? '', 'Малинівка')
  && str_contains($bo['heat']['org'] ?? '', 'теплових мереж') && str_contains($vv['water']['org'] ?? '', 'КП «Вовчанськ»') && str_contains($vv['heat']['org'] ?? '', 'Вовчанське')
  && $dr2['water']['supply'] === 29.7 && str_contains($dr2['water']['note'] ?? '', 'відшкодування'), [$sv['water'] ?? null, $mz['water'] ?? null, $ck['water'] ?? null, $ml['heat'] ?? null]);
// 30-та сесія: Чкаловська громада → Пролісненська (розпорядження КМУ № 1331-р від 26.11.2025): нова назва в місці й довіднику, стара в адресі теж звужує
{ $p1 = $v('смт Пролісне, вул. Світла 1'); $p2 = $v('с. Миколаївка, Чкаловська громада'); $p3 = $v('с. Миколаївка, Пролісненська громада'); $p4 = $v('с. Миколаївка, Пролисненская громада');
  ok('Пролісненська громада: назва, стара «Чкаловська» в адресі, рос. написання; вода — КП «Пролісненське ЖКЕУ-2013»',
    ($p1['place']['hromada'] ?? '') === 'Пролісненська' && str_contains($p1['kinds']['water']['org'] ?? '', 'Пролісненське')
    && $p2['found'] && $p2['place']['n'] === 'Миколаївка' && $p2['place']['hromada'] === 'Пролісненська' && $p3['found'] && $p3['place']['h'] === $p2['place']['h'] && $p4['found'] && $p4['place']['h'] === $p2['place']['h']
    && !isset(Providers::data()['hromadas']['Чкаловська']), [$p1['place'] ?? $p1, $p2['candidates'] ?? $p2['place'] ?? null]); }
// кожна громада довідника є в КАТОТТГ (інакше її ніхто не знайде), у кожного тарифу — джерело; кожен «громада/пункт» — справжній пункт цієї громади
$kh = array_map(fn($id) => Providers::hname((string)$id), array_keys(Providers::kat()['hromadas'])); $bad = [];
$tariffs = function ($hn, $x) use (&$bad) { foreach ($x as $kd => $o) if ((isset($o['supply']) && $o['supply'] !== null) || (isset($o['drain']) && $o['drain'] !== null) || (isset($o['price']) && $o['price'] !== null)) if (empty($o['src']) || empty($o['src_ru'])) $bad[] = "$hn/$kd без src"; };
foreach (Providers::data()['hromadas'] as $hn => $x) { if (!in_array($hn, $kh, true)) $bad[] = $hn; $tariffs($hn, $x); }
$katSt = []; foreach (Providers::kat()['settlements'] as $s) $katSt[Providers::hname((string)$s['h']) . '/' . $s['n']] = true;
foreach ((array)(Providers::data()['settlements'] ?? []) as $key => $x) { if (!isset($katSt[$key])) $bad[] = "пункт $key"; $tariffs($key, $x); }
ok('довідник: усі громади й пункти є в КАТОТТГ, у кожного тарифу є джерело (укр. і рос.)', !$bad, $bad);
// 57-ма сесія: області — Київ, Київщина, Одещина, Львівщина (КАТОТТГ <r>_katottg.json, довідник prov_<r>.json)
{ $ky = $v('м. Київ, вул. Хрещатик 1'); $ky2 = $v('Киев, ул. Крещатик 22'); $od = $v('Одесса, ул. Дерибасовская 5'); $lv = $v('Львов, ул. Городоцкая 10');
  $br = $v('Фастів, вул. Соборна 1'); $bv = $v('Бровари, вул. Київська 1'); $bc = $v('Белая Церковь, ул. Ярослава Мудрого 1'); $sh = $v('Червоноград, вул. Шевченка 1'); $yu = $v('Южное, Одесская обл., ул. Строителей 1');
  ok('області: Київ (і «Киев») — Київводоканал 36,85 / 26,94, гаряча 97,89, Київтеплоенерго 1 654,41, YASNO, Київгаз 0,384; Одеса — Інфоксводоканал, Одесагаз; Львів — Львівводоканал 36,036 / 20,34, Газмережі Львівська філія',
    ($ky['place']['r'] ?? '') === 'ky' && ($ky2['place']['name'] ?? '') === 'Київ' && $ky['kinds']['water']['supply'] === 36.85 && $ky['kinds']['water']['drain'] === 26.94 && $ky['kinds']['water']['hot'] === 97.89
    && $ky['kinds']['heat']['price'] === 1654.41 && str_contains($ky['kinds']['elec']['org'] ?? '', 'YASNO') && $ky['kinds']['gas']['grm'] === 'ПАТ «Київгаз»' && $ky['kinds']['gas']['dist'] === 0.384 && $ky['place']['district'] === ''
    && ($od['place']['oblast'] ?? '') === 'Одеська' && str_contains($od['kinds']['water']['org'] ?? '', 'Інфоксводоканал') && str_contains($od['kinds']['gas']['grm'] ?? '', 'Одесагаз')
    && ($lv['place']['r'] ?? '') === 'lv' && $lv['kinds']['water']['supply'] === 36.036 && $lv['kinds']['gas']['grm'] === 'Газмережі, Львівська філія', [$ky['place'] ?? $ky, $od['place'] ?? $od]);
  ok('області: Фастів (з 58-ї — Фастівводоканал 31,404 / 42,936), «Белая Церковь» → Біла Церква, Червоноград → Шептицький (стара назва), «Южное, Одесская обл.» → Південне Одещини (область в адресі); світло й газ — обласні',
    ($br['place']['oblast'] ?? '') === 'Київська' && $br['kinds']['water']['supply'] === 31.404 && $br['kinds']['water']['drain'] === 42.936 && str_contains($br['kinds']['gas']['grm'] ?? '', 'Київська філія')
    && ($bc['place']['name'] ?? '') === 'Біла Церква' && $bc['kinds']['water']['supply'] === 36.9 && $bv['kinds']['water']['drain'] === 33.52 && ($sh['place']['name'] ?? '') === 'Шептицький' && $sh['how'] === 'old' && ($yu['place']['r'] ?? '') === 'od' && ($yu['place']['hromada'] ?? '') === 'Південненська', [$yu['place'] ?? $yu, $sh['place'] ?? $sh]);
  // 58-ма сесія: громади трьох областей
  $bo = $v('Бориспіль, вул. Київський Шлях 2'); $ch = $v('Черноморск, ул. 1 Мая 1'); $st = $v('Стрий, вул. Шевченка 5'); $tr = $v('Трускавець, вул. Січових Стрільців 1'); $bj = $v('Боярка, вул. Хрещатик 1');
  ok('громади: Бориспіль 46,80 / 28,14 (з 01.09.2026), «Черноморск» → Чорноморськводоканал 59,46 / 35,52, Стрий 42,62 / 29,44 з 01.06.2026 (звірити), Трускавець — організація без розподілу тарифу (разом 94,76 у підказці), Боярка 32,46 / 29,93',
    $bo['kinds']['water']['supply'] === 46.8 && $bo['kinds']['water']['drain'] === 28.14 && ($ch['place']['hromada'] ?? '') === 'Чорноморська' && $ch['kinds']['water']['supply'] === 59.46 && $ch['kinds']['water']['drain'] === 35.52
    && $st['kinds']['water']['supply'] === 42.62 && $st['kinds']['water']['from'] === '2026-06-01' && !empty($st['kinds']['water']['check']) && str_contains($tr['kinds']['water']['org'] ?? '', 'Трускавецький') && $tr['kinds']['water']['supply'] === null
    && str_contains($tr['kinds']['water']['note'] ?? '', '94,76') && $bj['kinds']['water']['supply'] === 32.46 && $sh['kinds']['water']['supply'] === 36.84,
    [$bo['kinds']['water'] ?? $bo, $ch['place'] ?? $ch, $tr['kinds']['water'] ?? $tr]);
  // 59-та сесія: ще громади
  $vg = $v('Вишгород, вул. Київська 1'); $sl = $v('Славутич, Київський квартал 1'); $pr = $v('Переяслав, вул. Шевченка 1'); $zl = $v('Золочів, Львівська обл., вул. Шевченка 1');
  $yv = $v('Яворів, вул. Львівська 1'); $re = $v('Рені, вул. Соборна 1'); $ob = $v('Обухів, вул. Київська 1');
  ok('громади 59-ї: Вишгород населенню 22,52 / 25,26 (199-а: № 349, різниця — з бюджету), Славутич 52,26 / 51,90, Переяслав 34,14 / 62,76, Золочів Львівщини 35,22 / 34,38 (не Харківщини), Яворів — лише вода 36,54, Рені — з 76-ї 27,00 (№ 282), Обухів — з 68-ї 81,12 / 50,58 (№ 292)',
    $vg['kinds']['water']['supply'] === 22.52 && $vg['kinds']['water']['drain'] === 25.26 && empty($vg['kinds']['water']['check']) && $sl['kinds']['water']['drain'] === 51.9 && $pr['kinds']['water']['drain'] === 62.76
    && ($zl['place']['r'] ?? '') === 'lv' && $zl['kinds']['water']['supply'] === 35.22 && $yv['kinds']['water']['supply'] === 36.54 && $yv['kinds']['water']['drain'] === null
    && $re['kinds']['water']['supply'] === 27.0 && empty($re['kinds']['water']['check']) && str_contains($ob['kinds']['water']['org'] ?? '', 'Обухівводоканал') && $ob['kinds']['water']['supply'] === 81.12 && $ob['kinds']['water']['drain'] === 50.58 && str_contains($ob['kinds']['water']['bot'] ?? '', 'ovodabot'),
    [$vg['kinds']['water'] ?? $vg, $zl['place'] ?? $zl, $yv['kinds']['water'] ?? $yv, $ob['kinds']['water'] ?? $ob]);
  // 60-та сесія
  $bs = $v('Буськ, вул. Шевченка 1'); $ss = $v('Старий Самбір, вул. Л. Українки 1'); $td = $v('Теплодар, вул. Енергетиків 1'); $vs = $v('Васильків, вул. Соборна 1');
  ok('громади 60-ї: Буськ 46,92 / 27,38, Старий Самбір 41,45 / 30,66 населенню (99-а; було 36,34 / 22,80), Самбір 66,17 / 24,24 з 01.07.2026 (99-а), Теплодар 46,44 / 33,06 (звірити), Васильків — з 68-ї ККП 21,48 / 9,80 (населення) й Васильківтепломережа',
    $bs['kinds']['water']['supply'] === 46.92 && $bs['kinds']['water']['drain'] === 27.38 && [$ss['kinds']['water']['supply'] ?? null, $ss['kinds']['water']['drain'] ?? null] === [41.45, 30.66] && str_contains($ss['kinds']['water']['src'] ?? '', '№ 2809') && str_contains($ss['kinds']['water']['note'] ?? '', '45,81')
    && [$v('м. Самбір, вул. Шевченка 1')['kinds']['water']['supply'] ?? null, $v('Самбор, ул. Шевченко 1')['kinds']['water']['from'] ?? null] === [66.17, '2026-07-01']
    && ($td['place']['r'] ?? '') === 'od' && $td['kinds']['water']['supply'] === 46.44 && ($vs['place']['r'] ?? '') === 'kv' && $vs['kinds']['water']['supply'] === 21.48 && $vs['kinds']['water']['drain'] === 9.8 && str_contains($vs['kinds']['water']['note'] ?? '', 'Столичний')
    && str_contains($vs['kinds']['heat']['org'] ?? '', 'Васильківтепломережа'), [$bs['kinds']['water'] ?? $bs, $td['place'] ?? $td, $vs['kinds'] ?? $vs]);
  // 61-ша сесія
  $nr = $v('Новый Раздол, ул. Шевченко 5'); $sk = $v('Сокаль, вул. Шептицького 1'); $bl = $v('Беляевка, ул. Горького 3'); $bg = $v('м. Болград, вул. Миру 1'); $iz = $v('Измаил, пр. Мира 2'); $yg = $v('Яготин, вул. Незалежності 1');
  ok('громади 61-ї: Новий Розділ 47,8 / 37,9 (рос. «Новый Раздол»), Сокаль 34,25 / 52,94 з 01.08.2026 (№ 190), Біляївка 31,14 / 48,90 і телефони, Болград (з 79-ї — 40,98 / 37,10), Ізмаїл і Яготин — підприємство (Ізмаїл з 73-ї — з тарифом)',
    ($nr['place']['name'] ?? '') === 'Новий Розділ' && $nr['kinds']['water']['supply'] === 47.8 && $nr['kinds']['water']['drain'] === 37.9 && $sk['kinds']['water']['drain'] === 52.94 && $sk['kinds']['water']['from'] === '2026-08-01'
    && ($bl['place']['r'] ?? '') === 'od' && $bl['kinds']['water']['supply'] === 31.14 && count($bl['kinds']['water']['phones'] ?? []) === 2 && $bg['kinds']['water']['drain'] === 37.1
    && str_contains($iz['kinds']['water']['org'] ?? '', 'Ізмаїльське') && ($yg['place']['r'] ?? '') === 'kv' && str_contains($yg['kinds']['water']['org'] ?? '', 'Яготинське'),
    [$nr['place'] ?? $nr, $bl['kinds']['water'] ?? $bl, $iz['kinds']['water'] ?? $iz]);
  // 62-га сесія
  $rz = $v('Ржищев, ул. Франко 3'); $tt = $v('Тетіїв, вул. Соборна 1'); $rd = $v('Раздельная, ул. Шевченко 81'); $nc = $v('Нові Чобручі, вул. Миру 1');
  $zd = $v('Жидачів, вул. Шевченка 1'); $sko = $v('Сколе, вул. Данила Галицького 1'); $mr = $v('Моршин, вул. Шевченка 1'); $kb = $v('Кам’янка-Бузька, вул. Шевченка 1'); $ms = $v('Мостиська, вул. Грушевського 1');
  ok('громади 62-ї: Ржищів 55 / 75 (рос. «Ржищев»), Тетіїв 37 / 36 і 2 телефони, Роздільна 75,07 (98-а; було 61,97), Нові Чобручі — пункт 55,98, Жидачів 35,73 / 37,58, Сколе 24,86 / 40,88, Моршин 61,766 з 01.10.2026 (63-я), Кам’янка-Бузька 35,29 (63-я, звірити), Мостиська — підприємство без тарифу',
    ($rz['place']['r'] ?? '') === 'kv' && $rz['kinds']['water']['supply'] === 55.0 && $rz['kinds']['water']['drain'] === 75.0 && $tt['kinds']['water']['drain'] === 36.0 && count($tt['kinds']['water']['phones'] ?? []) === 2
    && ($rd['place']['r'] ?? '') === 'od' && $rd['kinds']['water']['supply'] === 75.07 && !empty($rd['kinds']['water']['check']) && $nc['kinds']['water']['supply'] === 55.98 && $nc['kinds']['water']['from'] === '2025-06-01'
    && ($zd['place']['r'] ?? '') === 'lv' && $zd['kinds']['water']['drain'] === 37.58 && $sko['kinds']['water']['supply'] === 24.86 && $mr['kinds']['water']['from'] === '2026-10-01' && $mr['kinds']['water']['supply'] === 61.766
    && str_contains($kb['kinds']['water']['org'] ?? '', 'Кам’янкаводоканал') && $kb['kinds']['water']['supply'] === 35.29 && !empty($kb['kinds']['water']['check']) && $ms['kinds']['water']['supply'] === null,
    [$rz['place'] ?? $rz, $rd['kinds']['water'] ?? $rd, $nc['place'] ?? $nc, $kb['place'] ?? $kb]);
  // 63-тя сесія
  $chr = $v('Черноморск, ул. 1 Мая 1'); $vy = $v('Вилкове, вул. Дунайська 1'); $myk = $v('Миколаїв, Львівська обл., вул. Шевченка 1'); $bib = $v('Бібрка, вул. Шевченка 1');
  $nkl = $v('Новий Калинів, вул. Шевченка 1'); $blz = $v('Белз, вул. Шевченка 1'); $tur = $v('Турка, вул. Шевченка 1'); $sqv = $v('Сквира, вул. Богачевського 28'); $rvr = $v('Рава-Руська, вул. Шевченка 1');
  ok('громади 63-ї: Чорноморськ — тепло КП «ЧТЕ» без ціни, вода — кабінет, бот і 5 телефонів; Вилкове — КП (з 73-ї — «Зміїний» з тарифом); Миколаїв (Львівщина) 33,84 / 34,64; Бібрка 53,28 / 45,96; Новий Калинів — вода й тепло; Белз 30 без стоків; Турка — постачальник з платіжки; Сквира 31,92 / 47,86; Рава-Руська 34,5 / 43,5',
    str_contains($chr['kinds']['heat']['org'] ?? '', 'Чорноморськтеплоенерго') && $chr['kinds']['heat']['price'] === null && !empty($chr['kinds']['heat']['check'])
    && ($chr['kinds']['water']['cab'] ?? '') === 'https://cvk.od.ua/' && str_contains($chr['kinds']['water']['bot'] ?? '', 'cvk_od_bot') && count($chr['kinds']['water']['phones'] ?? []) === 5
    && ($vy['place']['r'] ?? '') === 'od' && ($vy['kinds']['water']['org'] ?? '') !== ''
    && ($myk['place']['r'] ?? '') === 'lv' && $myk['kinds']['water']['supply'] === 33.84 && $myk['kinds']['water']['drain'] === 34.64
    && $bib['kinds']['water']['supply'] === 53.28 && $bib['kinds']['water']['drain'] === 45.96 && $nkl['kinds']['water']['supply'] === 25.98 && str_contains($nkl['kinds']['heat']['org'] ?? '', 'Новокалинівське')
    && $blz['kinds']['water']['supply'] === 30.0 && $blz['kinds']['water']['drain'] === null && ($tur['place']['r'] ?? '') === 'lv' && $tur['kinds']['water']['org'] === null && !empty($tur['kinds']['water']['src'])
    && ($sqv['place']['r'] ?? '') === 'kv' && $sqv['kinds']['water']['supply'] === 31.92 && $rvr['kinds']['water']['drain'] === 43.5,
    [$chr['kinds']['heat'] ?? $chr, $vy['place'] ?? $vy, $myk['place'] ?? $myk, $tur['place'] ?? $tur, $sqv['place'] ?? $sqv]);
  // 64-та сесія
  $dbt = $v('Добротвір, вул. Шевченка 1'); $shd = $v('Східниця, вул. Шевченка 1'); $nyr = $v('Новий Яричів, вул. Шевченка 1'); $krs = $v('Красне, Золочівський р-н, вул. Шевченка 1');
  $slv = $v('Славское, ул. Шевченко 1'); $zhr = $v('Журавно, вул. Шевченка 1'); $lpv = $v('Липівка, Тростянецька громада'); $trs = $v('Тростянець, Стрийський р-н, вул. Шевченка 1'); $pgr = $v('Підгірне, Підберізцівська громада');
  ok('громади 64-ї: Добротвір 20,89 / 23,17 і ГВ 36,61, тепло — два виконавці без ціни; Східниця 62,5 / 14,05; Новий Яричів 26,36 / 24,64; Красне 30,88 / 17,57; Славське 17,5 / 22,5 (рос.); Журавно — разом у note; Липівка — пункт Миколаївводоканалу, а Тростянець — без; Підгірне — свій постачальник',
    ($dbt['place']['r'] ?? '') === 'lv' && $dbt['kinds']['water']['supply'] === 20.89 && $dbt['kinds']['water']['drain'] === 23.17 && $dbt['kinds']['water']['hot'] === 36.61
    && $dbt['kinds']['heat']['price'] === null && str_contains($dbt['kinds']['heat']['note'] ?? '', '629,64') && str_contains($dbt['kinds']['heat']['note'] ?? '', '2474,41')
    && $shd['kinds']['water']['supply'] === 62.5 && $shd['kinds']['water']['drain'] === 14.05 && $nyr['kinds']['water']['drain'] === 24.64
    && ($krs['place']['r'] ?? '') === 'lv' && $krs['kinds']['water']['supply'] === 30.88 && ($slv['place']['r'] ?? '') === 'lv' && $slv['kinds']['water']['drain'] === 22.5
    && $zhr['kinds']['water']['supply'] === null && str_contains($zhr['kinds']['water']['note'] ?? '', '56,04')
    && str_contains($lpv['kinds']['water']['org'] ?? '', 'Миколаївводоканал') && $lpv['kinds']['water']['supply'] === 33.84 && !str_contains($trs['kinds']['water']['org'] ?? '', 'Миколаївводоканал')
    && str_contains($pgr['kinds']['water']['org'] ?? '', 'Миклашів') && $pgr['kinds']['water']['drain'] === 5.13,
    [$dbt['kinds'] ?? $dbt, $krs['place'] ?? $krs, $slv['place'] ?? $slv, $lpv['place'] ?? $lpv, $trs['place'] ?? $trs, $pgr['place'] ?? $pgr]);
  $kil = $v('Килия, ул. Мира 1'); $shv = $v('Шевченкове, Кілійська громада'); $lsk = $v('Ліски, Кілійська громада'); $ttb = $v('Татарбунари, вул. Гульченка 16'); $bsh = $v('Баштанівка, Татарбунарська громада'); $brz = $v('Березівка, Одеська обл., вул. Миру 1');
  // 66-та: Кілія — рішення № 202 від 31.03.2026; Татарбунари — з 01.01.2026 (№ 281); Березівка — рішення № 08-134 (2021)
  ok('Одещина 64-ї/66-ї/67-ї: Кілія 63,41 / 57,65 з 01.04.2026 (рос.), Шевченкове — пункт 99,73, Ліски — за домогосподарство в note (225,44); Татарбунари 35 / 35 з 01.01.2026, Баштанівка — дві ціни в note; Березівка — 15,00 (2021, check), орієнтир 2023 у note',
    ($kil['place']['r'] ?? '') === 'od' && $kil['kinds']['water']['supply'] === 63.41 && $kil['kinds']['water']['drain'] === 57.65 && ($kil['kinds']['water']['from'] ?? '') === '2026-04-01' && empty($kil['kinds']['water']['check'])
    && $shv['kinds']['water']['supply'] === 99.73 && ($shv['kinds']['water']['from'] ?? '') === '2026-04-01'
    && $lsk['kinds']['water']['supply'] === null && str_contains($lsk['kinds']['water']['note'] ?? '', '225,44') && $ttb['kinds']['water']['supply'] === 35.0 && $ttb['kinds']['water']['drain'] === 35.0
    && ($ttb['kinds']['water']['from'] ?? '') === '2026-01-01' && $bsh['kinds']['water']['supply'] === null && str_contains($bsh['kinds']['water']['note'] ?? '', '60') && ($brz['place']['r'] ?? '') === 'od'
    && $brz['kinds']['water']['supply'] === 15.0 && !empty($brz['kinds']['water']['check']) && str_contains($brz['kinds']['water']['note'] ?? '', '33,36'),
    [$kil['place'] ?? $kil, $shv['place'] ?? $shv, $bsh['place'] ?? $bsh, $brz['place'] ?? $brz]);
  $dlz = $v('Дельжилер, Татарбунарська громада'); $stk = $v('Струмок, Татарбунарська громада'); $spk = $v('Спаське, Татарбунарська громада'); $bll = $v('Білолісся, вул. Шевченка 1');
  $gnz = $v('Гніздичів, вул. Грушевського 1'); $kzv = $v('Козьова, вул. Європейська 1'); $brn = $v('Бориня, вул. Франка 1');
  ok('громади 66-ї: Дельжилер — КП «Дмитрівка» 60 з 01.05.2026; Струмок і Спаське — КП «Струмочок» 60 (100-а: саме населенню, іншим 70); Білолісся — 30; Гніздичів, Козьова, Бориня — Львівщина без тарифу, «з платіжки» в note',
    str_contains($dlz['kinds']['water']['org'] ?? '', 'Дмитрівка') && $dlz['kinds']['water']['supply'] === 60.0 && ($dlz['kinds']['water']['from'] ?? '') === '2026-05-01'
    && str_contains($stk['kinds']['water']['org'] ?? '', 'Струмочок') && $stk['kinds']['water']['supply'] === 60.0 && str_contains($stk['kinds']['water']['note'] ?? '', 'саме для населення') && str_contains($dlz['kinds']['water']['src'] ?? '', '84,98') && $spk['kinds']['water']['supply'] === 60.0 && $bll['kinds']['water']['supply'] === 30.0
    && ($gnz['place']['r'] ?? '') === 'lv' && $gnz['kinds']['water']['supply'] === null && str_contains($gnz['kinds']['water']['note'] ?? '', 'платіжки')
    && ($kzv['place']['r'] ?? '') === 'lv' && ($kzv['place']['hromada'] ?? '') === 'Козівська' && $kzv['kinds']['water']['supply'] === null
    && ($brn['place']['r'] ?? '') === 'lv' && str_contains($brn['kinds']['water']['note'] ?? '', 'Житлово-комунальне господарство'),
    [$dlz['place'] ?? $dlz, $stk['place'] ?? $stk, $bll['place'] ?? $bll, $gnz['place'] ?? $gnz, $kzv['place'] ?? $kzv, $brn['place'] ?? $brn]);
  // 67-ма: Кілія — села за рішенням № 202 (додатки 6–10), села без тарифу КП «Світло» і Нерушай — без тарифу громади
  $vsl = $v('Василівка, Кілійська громада'); $frm = $v('Фурманівка, Кілійська громада'); $nsl = $v('Новоселівка, Кілійська громада'); $trd = $v('Трудове, Кілійська громада');
  $pmz = $v('Помазани, Кілійська громада'); $chy = $v('Червоний Яр, Кілійська громада'); $nrs = $v('Нерушай, Татарбунарська громада');
  ok('громади 67-ї: Василівка 84,17, Фурманівка 79,42, Новоселівка 85,57 з 01.04.2026; Трудове, Помазани, Червоний Яр — без тарифу Кілії (63,41 не підставляємо); Нерушай — без тарифу міста',
    ($vsl['place']['hromada'] ?? '') === 'Кілійська' && $vsl['kinds']['water']['supply'] === 84.17 && $frm['kinds']['water']['supply'] === 79.42 && $nsl['kinds']['water']['supply'] === 85.57
    && ($nsl['kinds']['water']['from'] ?? '') === '2026-04-01' && empty($nsl['kinds']['water']['check'])
    && ($trd['place']['hromada'] ?? '') === 'Кілійська' && $trd['kinds']['water']['supply'] === null && $trd['kinds']['water']['drain'] === null && ($trd['kinds']['water']['org'] ?? null) === null
    && str_contains($trd['kinds']['water']['note'] ?? '', 'платіжки') && $pmz['kinds']['water']['supply'] === null && $chy['kinds']['water']['supply'] === null
    && ($nrs['place']['hromada'] ?? '') === 'Татарбунарська' && $nrs['kinds']['water']['supply'] === null && ($nrs['kinds']['water']['org'] ?? null) === null,
    [$vsl['place'] ?? $vsl, $trd['place'] ?? $trd, $trd['kinds']['water'] ?? null, $nrs['place'] ?? $nrs]);
  // 67-ма: пригород Одеси — Таїрове, Сухий Лиман, Лиманка, Фонтанка, Овідіополь (Калаглія, Миколаївка), Великодолинське, Авангард (Хлібодарське)
  $tai = $v('Таирово, ул. Перемоги 1'); $slm = $v('Сухий Лиман, Таїровська громада'); $lmk = $v('Лиманка, Таїровська громада'); $fnt = $v('Фонтанка, вул. Степна 1');
  $kry = $v('Крижанівка, Фонтанська громада'); $ovd = $v('Овидиополь, ул. Колесниченко 1'); $klg = $v('Калаглія, Овідіопольська громада'); $mkv = $v('Миколаївка, Овідіопольська громада');
  $vdl = $v('Великодолинське, вул. Соборна 1'); $avg = $v('Авангард, вул. Добрянського 1'); $hld = $v('Хлібодарське, Авангардівська громада');
  ok('пригород Одеси 67-ї: Таїрове 35,84 / 38,42 (рос.); Сухий Лиман — КП «Лиман» 30,50 з 01.09.2026; Лиманка — без тарифу; Фонтанка й Крижанівка — КП «Надія» 39,80 / 36,50; Овідіополь 47,94 / 115,81, Калаглія 35, Миколаївка 38,20; Великодолинське 57,65 з 01.11.2026; Авангард — Драгнава 24,84, Хлібодарське — без тарифу',
    ($tai['place']['hromada'] ?? '') === 'Таїровська' && $tai['kinds']['water']['supply'] === 35.84 && $tai['kinds']['water']['drain'] === 38.42
    && str_contains($slm['kinds']['water']['org'] ?? '', 'Лиман') && $slm['kinds']['water']['supply'] === 30.5 && ($slm['kinds']['water']['from'] ?? '') === '2026-09-01' && str_contains($slm['kinds']['water']['note'] ?? '', '40,70')
    && $lmk['kinds']['water']['supply'] === null && ($lmk['kinds']['water']['org'] ?? null) === null
    && ($fnt['place']['hromada'] ?? '') === 'Фонтанська' && $fnt['kinds']['water']['supply'] === 39.8 && $fnt['kinds']['water']['drain'] === 36.5 && $kry['kinds']['water']['supply'] === 39.8
    && ($ovd['place']['hromada'] ?? '') === 'Овідіопольська' && $ovd['kinds']['water']['supply'] === 47.94 && $ovd['kinds']['water']['drain'] === 115.81
    && str_contains($klg['kinds']['water']['org'] ?? '', 'Кришталь') && $klg['kinds']['water']['supply'] === 35.0 && $klg['kinds']['water']['drain'] === null && $mkv['kinds']['water']['supply'] === 38.2
    && $vdl['kinds']['water']['supply'] === 57.65 && ($vdl['kinds']['water']['from'] ?? '') === '2026-11-01'
    && ($avg['place']['hromada'] ?? '') === 'Авангардівська' && str_contains($avg['kinds']['water']['org'] ?? '', 'Драгнава') && $avg['kinds']['water']['supply'] === 24.84
    && $hld['kinds']['water']['supply'] === null && ($hld['kinds']['water']['org'] ?? null) === null,
    [$tai['place'] ?? $tai, $slm['place'] ?? $slm, $fnt['place'] ?? $fnt, $ovd['place'] ?? $ovd, $mkv['place'] ?? $mkv, $vdl['place'] ?? $vdl, $avg['place'] ?? $avg, $hld['place'] ?? $hld]);
  // 67-ма: Київщина — Гостомель (своє КП і частина — Ірпіньводоканал), Горенка, Коцюбинське, Козинці (Ірпіньводоканал)
  $gst = $v('Гостомель, вул. Свято-Покровська 1'); $grn = $v('Горенка, Гостомельська громада'); $kcb = $v('Коцюбинское, ул. Пономарёва 1'); $kzn = $v('Козинці, Ірпінська громада');
  ok('Київщина 67-ї: Гостомель — КП «Гостомельводотеплопостачання» 47,78 / 64,58 з 01.09.2026, кабінет і бот; Горенка — те саме; Коцюбинське (рос.) — «Біличі» 25,56 / 20,04; Козинці — Ірпіньводоканал 35,56',
    ($gst['place']['r'] ?? '') === 'kv' && $gst['kinds']['water']['supply'] === 47.78 && $gst['kinds']['water']['drain'] === 64.58 && ($gst['kinds']['water']['from'] ?? '') === '2026-09-01'
    && str_contains($gst['kinds']['water']['cab'] ?? '', 'gkh.in.ua') && str_contains($gst['kinds']['water']['note'] ?? '', 'Ірпіньводоканал') && $grn['kinds']['water']['supply'] === 47.78
    && ($kcb['place']['hromada'] ?? '') === 'Коцюбинська' && $kcb['kinds']['water']['supply'] === 25.56 && $kcb['kinds']['water']['drain'] === 20.04
    && ($kzn['place']['hromada'] ?? '') === 'Ірпінська' && $kzn['kinds']['water']['supply'] === 35.56,
    [$gst['place'] ?? $gst, $grn['place'] ?? $grn, $kcb['place'] ?? $kcb, $kzn['place'] ?? $kzn]);
  // 68-ма: сёла вокруг Одеси — сайти громад (gromada.org.ua, WordPress), рішення на rada.info
  $usa = $v('Міжлиманське, Усатівська громада'); $nab = $v('Набережне, Усатівська громада'); $mrn = $v('Маринівка, Усатівська громада');
  $nrb = $v('Нерубайское, ул. Центральная 1'); $hlb = $v('Холодна Балка, Нерубайська громада'); $usn = $v('Усатове, Нерубайська громада');
  $dch = $v('Дачне, Одеський р-н, вул. Миру 1'); $egr = $v('Єгорівка, Дачненська громада'); $mjk = $v('Маяки, Одеський р-н, вул. Шкільна 1'); $ndl = $v('Надлиманське, Маяківська громада');
  $lbt = $v('Лібенталь, Маяківська громада'); $udb = $v('Удобне, Маяківська громада'); $jsk = $v('Яськи, вул. Центральна 1');
  ok('Одещина 68-ї: Міжлиманське 25,40 (звірити), Набережне 26,12 / 33,74, Маринівка — КП без тарифу; Нерубайське (рос.) 24,70 / 15,00, Холодна Балка — «Комфорт» 24,70 без стоків, Усатове-селище — ВУЖКГ ст. Усатово; Дачне — КП без тарифу, Єгорівка 29,13; Маяки 40,44 / 100,09, Надлиманське — без стоків, Лібенталь — УПТК-1 40,80, Удобне — 39,92; Яськи 15 (2021, звірити)',
    ($usa['place']['hromada'] ?? '') === 'Усатівська' && $usa['kinds']['water']['supply'] === 25.4 && !empty($usa['kinds']['water']['check'])
    && str_contains($nab['kinds']['water']['org'] ?? '', 'Набережне') && $nab['kinds']['water']['drain'] === 33.74 && str_contains($mrn['kinds']['water']['org'] ?? '', 'Маринівське') && $mrn['kinds']['water']['supply'] === null
    && ($nrb['place']['hromada'] ?? '') === 'Нерубайська' && $nrb['kinds']['water']['supply'] === 24.7 && $nrb['kinds']['water']['drain'] === 15.0
    && str_contains($hlb['kinds']['water']['org'] ?? '', 'Комфорт') && $hlb['kinds']['water']['drain'] === null && (($usn['place']['hromada'] ?? '') !== 'Нерубайська' || str_contains($usn['kinds']['water']['org'] ?? '', 'Усатово'))
    && str_contains($dch['kinds']['water']['org'] ?? '', 'Дачненський') && $dch['kinds']['water']['supply'] === null && $egr['kinds']['water']['supply'] === 29.13
    && ($mjk['place']['hromada'] ?? '') === 'Маяківська' && $mjk['kinds']['water']['supply'] === 40.44 && $mjk['kinds']['water']['drain'] === 100.09 && $ndl['kinds']['water']['supply'] === 40.44 && $ndl['kinds']['water']['drain'] === null
    && str_contains($lbt['kinds']['water']['org'] ?? '', 'УПТК-1') && $lbt['kinds']['water']['supply'] === 40.8 && $udb['kinds']['water']['supply'] === 39.92
    && $jsk['kinds']['water']['supply'] === 15.0 && !empty($jsk['kinds']['water']['check']),
    [$usa['place'] ?? $usa, $nab['place'] ?? $nab, $nrb['place'] ?? $nrb, $usn['place'] ?? $usn, $dch['place'] ?? $dch, $mjk['place'] ?? $mjk, $ndl['kinds']['water'] ?? $ndl, $jsk['place'] ?? $jsk]);
  $vdk = $v('Великий Дальник, вул. Б. Хмельницького 1'); $dlk = $v('Дальник, вул. Дружби 1'); $mrj = $v('Мар’янівка, Дальницька громада'); $dbo = $v('Доброолександрівка, Дальницька громада');
  $krk = $v('Красносілка, Одеський р-н, вул. Центральна 1'); $vzr = $v('Визирка, вул. Центральна 1'); $dbs = $v('Доброслав, вул. Київська 1'); $krm = $v('Кремидівка, Доброславська громада');
  ok('Одещина 68-ї: Великий Дальник — з 69-ї 42,88 (№ 138), кабінет gkh.in.ua і бот, стоки — у note; Дальник 40,70, Мар’янівка — УПТК-2 42, Доброолександрівка — з платіжки; Красносілка 35,19 / 42,13; Визирка 24,90; Доброслав 24,00, Кремидівка — 17,50 (2021)',
    ($vdk['place']['hromada'] ?? '') === 'Великодальницька' && $vdk['kinds']['water']['supply'] === 42.88 && ($vdk['kinds']['water']['from'] ?? '') === '2026-09-01' && str_contains($vdk['kinds']['water']['cab'] ?? '', 'gkh.in.ua')
    && str_contains($vdk['kinds']['water']['note'] ?? '', '13,24') && ($dlk['place']['hromada'] ?? '') === 'Дальницька' && $dlk['kinds']['water']['supply'] === 40.7
    && str_contains($mrj['kinds']['water']['org'] ?? '', 'УПТК-2') && $mrj['kinds']['water']['supply'] === 42.0 && ($dbo['kinds']['water']['org'] ?? null) === null && $dbo['kinds']['water']['supply'] === null
    && ($krk['place']['hromada'] ?? '') === 'Красносільська' && $krk['kinds']['water']['drain'] === 42.13 && $vzr['kinds']['water']['supply'] === 24.9
    && ($dbs['place']['hromada'] ?? '') === 'Доброславська' && $dbs['kinds']['water']['supply'] === 24.0 && str_contains($krm['kinds']['water']['org'] ?? '', 'Кремидівська') && $krm['kinds']['water']['supply'] === 17.5,
    [$vdk['place'] ?? $vdk, $dlk['place'] ?? $dlk, $mrj['place'] ?? $mrj, $krk['place'] ?? $krk, $vzr['place'] ?? $vzr, $dbs['place'] ?? $dbs]);
  // 68-ма (99-а: адреси з районом — є однойменні пункти на Хмельниччині): Київщина — Буча, Білогородка (з next на 2027), Святопетрівське, Гореничі, Чабани/Новосілки, Дмитрівка, Макарів, Гатне
  $bch = $v('Буча, вул. Енергетиків 1'); $blg = $v('Білогородка, Бучанський р-н, вул. Київська 1'); $svp = $v('Святопетрівське, вул. Шевченка 1'); $grc = $v('Гореничі, вул. Шевченка 1');
  $chb = $v('Чабани, вул. Машинобудівників 1'); $nvs = $v('Новосілки, Чабанівська громада'); $dmt = $v('Дмитрівка, Дмитрівська громада'); $mkr = $v('Макаров, ул. Димитрия Ростовского 1'); $gtn = $v('Гатне, вул. Київська 1');
  ok('Київщина 68-ї: Буча 20,47 / 35,89; Білогородка 25,21 / 53,34 (з 2027 — 29,38); Святопетрівське 53,92 / 38,12; Гореничі 36,55 / 49,63; Чабани 24,30 / 18,60, Новосілки — з платіжки; Дмитрівка 32,59 / 37,15 (звірити); Макарів (рос.) — з 70-ї 33,60 / 30,00 (№ 751); Гатне — з платіжки',
    ($bch['place']['hromada'] ?? '') === 'Бучанська' && $bch['kinds']['water']['supply'] === 20.47 && $bch['kinds']['water']['drain'] === 35.89
    && ($blg['place']['hromada'] ?? '') === 'Білогородська' && $blg['kinds']['water']['supply'] === 25.21 && ($blg['kinds']['water']['next']['supply'] ?? null) === 29.38
    && str_contains($svp['kinds']['water']['org'] ?? '', 'Святопетрівське') && $svp['kinds']['water']['supply'] === 53.92 && $grc['kinds']['water']['drain'] === 49.63 && ($grc['kinds']['water']['next']['from'] ?? '') === '2027-01-01'
    && ($chb['place']['hromada'] ?? '') === 'Чабанівська' && $chb['kinds']['water']['supply'] === 24.3 && $chb['kinds']['water']['drain'] === 18.6 && ($nvs['kinds']['water']['org'] ?? null) === null
    && ($dmt['place']['hromada'] ?? '') === 'Дмитрівська' && $dmt['kinds']['water']['drain'] === 37.15 && !empty($dmt['kinds']['water']['check'])
    && ($mkr['place']['hromada'] ?? '') === 'Макарівська' && $mkr['kinds']['water']['supply'] === 33.6 && $mkr['kinds']['water']['drain'] === 30.0 && empty($mkr['kinds']['water']['check'])
    && ($gtn['place']['hromada'] ?? '') === 'Гатненська' && ($gtn['kinds']['water']['org'] ?? null) === null,
    [$bch['place'] ?? $bch, $blg['kinds']['water'] ?? $blg, $grc['place'] ?? $grc, $chb['place'] ?? $chb, $dmt['place'] ?? $dmt, $mkr['place'] ?? $mkr, $gtn['place'] ?? $gtn]);
  // 69-та: Одещина — Великий Дальник № 138, Трояндове (КП «Калина»), Лиманка (Комунсервіс у note); Київщина — Немішаївська, Діброва/Забуччя, Боярка 2027
  $pdl = $v('Петродолинське, вул. Центральна 1'); $trn = $v('Трояндове, Доброславська громада'); $lmn = $v('Лиманка, Таїровська громада');
  $nmh = $v('Немешаево, ул. Шевченко 1'); $kld = $v('Клавдієво-Тарасове, вул. Центральна 1'); $zbc = $v('Забуччя, Ірпінська громада'); $dbr = $v('Діброва, Ірпінська громада');
  $irp = $v('Ірпінь, вул. Соборна 1'); $bjr = $v('Боярка, вул. Хрещатик 1');
  ok('громади 69-ї: Петродолинське — з 70-ї ПП «УПТК-1» 40,80 (№ 137); Трояндове — КП «Калина» 17,00 (2021, звірити); Лиманка — без тарифу, Комунсервіс 40,50 з 12.11 у note; Немішаєве (рос.) і Клавдієво-Тарасове — КП «Микуличі» 56,55 / 68,65; Забуччя й Діброва — без тарифу Ірпеня; Ірпінь — абонплата 13,92; Боярка — 2027 у note',
    ($pdl['place']['hromada'] ?? '') === 'Великодальницька' && str_contains($pdl['kinds']['water']['org'] ?? '', 'УПТК-1') && $pdl['kinds']['water']['supply'] === 40.8 && ($pdl['kinds']['water']['from'] ?? '') === '2026-09-01'
    && str_contains($trn['kinds']['water']['org'] ?? '', 'Калина') && $trn['kinds']['water']['supply'] === 17.0 && !empty($trn['kinds']['water']['check'])
    && ($lmn['kinds']['water']['org'] ?? null) === null && str_contains($lmn['kinds']['water']['note'] ?? '', '40,50')
    && ($nmh['place']['hromada'] ?? '') === 'Немішаївська' && str_contains($nmh['kinds']['water']['org'] ?? '', 'Микуличі') && $nmh['kinds']['water']['supply'] === 56.55 && $kld['kinds']['water']['drain'] === 68.65
    && ($zbc['place']['hromada'] ?? '') === 'Ірпінська' && ($zbc['kinds']['water']['org'] ?? null) === null && $zbc['kinds']['water']['supply'] === null && $dbr['kinds']['water']['supply'] === null
    && $irp['kinds']['water']['supply'] === 35.56 && str_contains($irp['kinds']['water']['note'] ?? '', '13,92') && $bjr['kinds']['water']['supply'] === 32.46 && str_contains($bjr['kinds']['water']['note'] ?? '', '69,02'),
    [$pdl['place'] ?? $pdl, $trn['place'] ?? $trn, $lmn['kinds']['water'] ?? $lmn, $nmh['place'] ?? $nmh, $zbc['place'] ?? $zbc, $irp['kinds']['water'] ?? $irp]);
  // 70-та: Київщина — Бородянка й 10 сіл ДП «Теплоенерго», Макарівська громада (№ 751), Червона Слобода, Боярка-села; Одещина — Великий Дальник з УПТК-1 у note
  $brd = $v('Бородянка, вул. Центральна 1'); $nzl = $v('Нове Залісся, Бородянська громада'); $zgl = $v('Загальці, вул. Шевченка 1'); $shb = $v('Шибене, Бородянська громада'); $brs = $v('Берестянка, Бородянська громада');
  $mkv = $v('Маковище, Макарівська громада'); $csl = $v('Червона Слобода, Макарівська громада'); $knz = $v('Княжичі, Боярська громада'); $prv = $v('Перевіз, Боярська громада');
  $vd2 = $v('Великий Дальник, вул. Б. Хмельницького 1');
  ok('громади 70-ї: Бородянка й Нове Залісся — 56,76 / 82,58 (№ 624); Загальці, Шибене — ДП «Теплоенерго» 30,00 (№ 1345), Берестянка — з платіжки; Маковище — тариф КП «Макарів ВУЖКГ» 33,60; Червона Слобода — «Слобода Ко» без тарифу; Княжичі — Боярка-Водоканал 32,46, Перевіз — з платіжки; Великий Дальник — 42,88 і УПТК-1 у note',
    ($brd['place']['hromada'] ?? '') === 'Бородянська' && $brd['kinds']['water']['supply'] === 56.76 && $brd['kinds']['water']['drain'] === 82.58 && empty($brd['kinds']['water']['check'])
    && $nzl['kinds']['water']['supply'] === 56.76 && str_contains($zgl['kinds']['water']['org'] ?? '', 'Теплоенерго') && $zgl['kinds']['water']['supply'] === 30.0 && ($zgl['kinds']['water']['from'] ?? '') === '2025-11-01'
    && !empty($zgl['kinds']['water']['phones']) && $shb['kinds']['water']['supply'] === 30.0 && ($brs['kinds']['water']['org'] ?? null) === null && $brs['kinds']['water']['supply'] === null
    && ($mkv['place']['hromada'] ?? '') === 'Макарівська' && $mkv['kinds']['water']['supply'] === 33.6 && str_contains($csl['kinds']['water']['org'] ?? '', 'Слобода') && $csl['kinds']['water']['supply'] === null
    && ($knz['place']['hromada'] ?? '') === 'Боярська' && $knz['kinds']['water']['supply'] === 32.46 && ($prv['kinds']['water']['org'] ?? null) === null && $prv['kinds']['water']['supply'] === null
    && $vd2['kinds']['water']['supply'] === 42.88 && str_contains($vd2['kinds']['water']['note'] ?? '', 'УПТК-1'),
    [$brd['place'] ?? $brd, $zgl['kinds']['water'] ?? $zgl, $brs['place'] ?? $brs, $mkv['place'] ?? $mkv, $csl['place'] ?? $csl, $knz['place'] ?? $knz, $prv['place'] ?? $prv]);
  // 71-ша: старі назви за Постановою ВР № 3984-IX (2024) — «Тарутине» йшло в Ватутіне Харківщини; нинішня назва важливіша за стару; Бессарабське — КП «ВУЖКГ» 23,00 / 30,00;
  // Затока — КП «Бугаз» без тарифу; Шевченківська (Харківщина) — тепло КП «АКВА» лише бюджетним
  $trt = $v('Тарутине, вул. Широка 1'); $brz = $v('смт Березине, Одеська обл.'); $chv = $v('Червоне, Львівська обл.'); $ptr = $v('Петрівка, Березівський р-н');
  $prs = $v('Перше Травня, Київська обл.'); $ztk = $v('Затока, вул. Приморська 5'); $sum = $v('Сумське, Шевченківська громада');
  $ptrN = array_column($ptr['candidates'] ?? [], 'n');
  ok('71-ша: Тарутине → Бессарабське (23,00 / 30,00, № 299), Березине → Соборне, Червоне (Львівщина) → Галицьке; «Петрівка, Березівський р-н» — спершу нинішні Петрівки, Буялик (стара Петрівка) — останнім; Перше Травня (Київщина) — 4 перейменовані на вибір; Затока — КП «Бугаз» без тарифу; Сумське — тепло без постачальника',
    ($trt['place']['name'] ?? '') === 'Бессарабське' && ($trt['how'] ?? '') === 'old' && $trt['kinds']['water']['supply'] === 23.0 && $trt['kinds']['water']['drain'] === 30.0 && str_contains($trt['kinds']['water']['src'] ?? '', '№ 299')
    && ($brz['place']['name'] ?? '') === 'Соборне' && ($chv['place']['name'] ?? '') === 'Галицьке' && ($chv['place']['district'] ?? '') === 'Золочівський'
    && count($ptrN) >= 3 && $ptrN[0] === 'Петрівка' && end($ptrN) === 'Буялик' && count($prs['candidates'] ?? []) === 4
    && str_contains($ztk['kinds']['water']['org'] ?? '', 'Бугаз') && $ztk['kinds']['water']['supply'] === null
    && ($sum['place']['hromada'] ?? '') === 'Шевченківська' && array_key_exists('org', $sum['kinds']['heat'] ?? []) && $sum['kinds']['heat']['org'] === null && str_contains($sum['kinds']['heat']['src'] ?? '', '№ 608'),
    [$trt['place'] ?? $trt, $brz['place'] ?? $brz, $chv['place'] ?? $chv, $ptrN, count($prs['candidates'] ?? []), $ztk['kinds']['water'] ?? $ztk, $sum['kinds']['heat'] ?? $sum]);
  // 72-га: Одещина — селища без води: Любашівка 47,40 (№ 246), Саврань 47,88, Шабо 44,00 / 61,00 (№ 92/2026), Сергіївка 15,00 / 12,00 у межах норми (№ 259; № 187 скасоване);
  // Окни, Захарівка, Велика Михайлівка, Сарата — постачальник є, ціна з платіжки; Тарутинська — 23,00 у всіх КП (села без стоків)
  $lbs = $v('Любашівка, вул. Князя Володимира 84'); $svr = $v('Саврань, вул. Соборна 9'); $shb2 = $v('Шабо, вул. Центральна 1'); $srg = $v('Сергеевка, ул. Гагарина 3, Одесская обл.');
  $ppz = $v('Попаздра, Сергіївська громада'); $okn = $v('Окни, вул. Центральна 1'); $zhr = $v('Захарівка, Роздільнянський р-н'); $vmh = $v('Велика Михайлівка, вул. Центральна 123');
  $srt = $v('Сарата, вул. Захисників України 44'); $smh = $v('Михайлівка, Саратська громада'); $rvn = $v('Рівне, Тарутинська громада'); $trt2 = $v('Бессарабське, вул. Широка 1');
  ok('72-га: Любашівка 47,40; Саврань 47,88; Шабо 44,00 / 61,00; Сергіївка (рос.) 15,00 / 12,00, Попаздра — з платіжки; Окни, Захарівка, Велика Михайлівка, Сарата — постачальник без ціни; села Саратської — з платіжки; Рівне (Тарутинська) — 23,00 без стоків, Бессарабське — 23,00 / 30,00',
    ($lbs['place']['hromada'] ?? '') === 'Любашівська' && str_contains($lbs['kinds']['water']['org'] ?? '', 'Джерело') && $lbs['kinds']['water']['supply'] === 47.4 && str_contains($lbs['kinds']['water']['note'] ?? '', '80,50')
    && $svr['kinds']['water']['supply'] === 47.88 && ($svr['kinds']['water']['from'] ?? '') === '2023-12-01'
    && $shb2['kinds']['water']['supply'] === 44.0 && $shb2['kinds']['water']['drain'] === 61.0 && empty($shb2['kinds']['water']['check']) && ($shb2['kinds']['water']['from'] ?? '') === '2026-06-01'
    && ($srg['place']['name'] ?? '') === 'Сергіївка' && $srg['kinds']['water']['supply'] === 15.0 && $srg['kinds']['water']['drain'] === 12.0 && str_contains($srg['kinds']['water']['note'] ?? '', '3,6 м³')
    && str_contains($ppz['kinds']['water']['org'] ?? '', 'Курорт-Сервіс') && $ppz['kinds']['water']['supply'] === null
    && str_contains($okn['kinds']['water']['org'] ?? '', 'Красноокнянський') && $okn['kinds']['water']['supply'] === null
    && ($zhr['place']['hromada'] ?? '') === 'Захарівська' && !empty($zhr['kinds']['water']['phones'])
    && str_contains($vmh['kinds']['water']['org'] ?? '', 'Злагода') && str_contains($vmh['kinds']['water']['note'] ?? '', '43,71')
    && str_contains($srt['kinds']['water']['org'] ?? '', 'Сарата Комунсервіс') && $srt['kinds']['water']['supply'] === null && ($smh['kinds']['water']['org'] ?? null) === null
    && ($rvn['place']['hromada'] ?? '') === 'Тарутинська' && $rvn['kinds']['water']['supply'] === 23.0 && $rvn['kinds']['water']['drain'] === null
    && $trt2['kinds']['water']['supply'] === 23.0 && $trt2['kinds']['water']['drain'] === 30.0 && str_contains($trt2['kinds']['water']['src'] ?? '', '28.12.2023'),
    [$lbs['kinds']['water'] ?? $lbs, $shb2['kinds']['water'] ?? $shb2, $srg['place'] ?? $srg, $zhr['place'] ?? $zhr, $rvn['kinds']['water'] ?? $rvn]);
  // 73-тя: Велика Михайлівка — 43,71 не прийнято (93-тя сесія), діє 21,00; Захарівка — 52,10 з 01.12.2024 (№ 2693-VIII);
  // Тарутинська — КП по селах (Соборне, Підгірне, Петрівськ, Серпневе, Рівне, Вільне — 23,00, продовжено на 2026), решта сіл — з платіжки;
  // Ізмаїл 34,30 / 42,30 (№ 431), Балта 65,64 / 71,26 (№ 92), Вилкове — КП «Зміїний» 38,40 / 43,33, Приморське 42,00; Бородінська 25,00; Лиманська (Лиманське) — 3 КП по селах
  $vmh3 = $v('Велика Михайлівка, вул. Центральна 1'); $zhr3 = $v('Захарівка, Одеська обл.'); $sbr = $v('Березине, Одеська обл.'); $pdg = $v('Підгірне, Тарутинська громада');
  $vln = $v('Вільне, Тарутинська громада'); $kls = $v('Калачівка, Тарутинська громада'); $izm = $v('Измаил, ул. Покровская 1'); $blt = $v('Балта, вул. Шевченка 1');
  $vlk = $v('Вилкове, вул. Шевченка 1'); $prm = $v('Приморське, Вилківська громада'); $dsn = $v('Десантне, Вилківська громада'); $bdj = $v('Бородино, Одесская обл.');
  $kch = $v('Кучурган, Лиманська громада');
  ok('73-тя: Велика Михайлівка 21,00 (43,71 не прийнято); Захарівка 52,10; Березине → Соборне — «Побутовець» 23,00; Підгірне — «Джерело» з телефоном; Вільне — «Сількомунгосп»; Калачівка — з платіжки; Ізмаїл (рос.) 34,30 / 42,30; Балта 65,64 / 71,26; Вилкове — «Зміїний» 38,40 / 43,33; Приморське 42,00, Десантне — з платіжки; Бородино (рос.) → Буджак 25,00; Кучурган — КП «Кучурганський водограй» без ціни',
    $vmh3['kinds']['water']['supply'] === 21.0 && str_contains($vmh3['kinds']['water']['src'] ?? '', 'НЕ ПРИЙНЯТО')
    && $zhr3['kinds']['water']['supply'] === 52.1 && ($zhr3['kinds']['water']['from'] ?? '') === '2024-12-01' && str_contains($zhr3['kinds']['water']['src'] ?? '', '2693-VIII')
    && ($sbr['place']['name'] ?? '') === 'Соборне' && str_contains($sbr['kinds']['water']['org'] ?? '', 'Побутовець') && $sbr['kinds']['water']['supply'] === 23.0 && str_contains($sbr['kinds']['water']['src'] ?? '', '1816')
    && str_contains($pdg['kinds']['water']['org'] ?? '', 'Джерело') && !empty($pdg['kinds']['water']['phones']) && str_contains($vln['kinds']['water']['org'] ?? '', 'Сількомунгосп')
    && ($kls['place']['hromada'] ?? '') === 'Тарутинська' && ($kls['kinds']['water']['org'] ?? null) === null && $kls['kinds']['water']['supply'] === null
    && ($izm['place']['name'] ?? '') === 'Ізмаїл' && $izm['kinds']['water']['supply'] === 34.3 && $izm['kinds']['water']['drain'] === 42.3
    && $blt['kinds']['water']['supply'] === 65.64 && $blt['kinds']['water']['drain'] === 71.26 && ($blt['kinds']['water']['from'] ?? '') === '2024-06-01'
    && str_contains($vlk['kinds']['water']['org'] ?? '', 'Зміїний') && $vlk['kinds']['water']['supply'] === 38.4 && $vlk['kinds']['water']['drain'] === 43.33
    && str_contains($prm['kinds']['water']['org'] ?? '', 'Приморське') && $prm['kinds']['water']['supply'] === 42.0 && $prm['kinds']['water']['drain'] === null
    && ($dsn['kinds']['water']['org'] ?? null) === null && $dsn['kinds']['water']['supply'] === null
    && ($bdj['place']['name'] ?? '') === 'Буджак' && $bdj['kinds']['water']['supply'] === 25.0
    && str_contains($kch['kinds']['water']['org'] ?? '', 'Кучурганський') && $kch['kinds']['water']['supply'] === null,
    [$vmh3['kinds']['water']['supply'] ?? $vmh3, $zhr3['kinds']['water']['supply'] ?? $zhr3, $sbr['place'] ?? $sbr, $kls['place'] ?? $kls, $izm['place'] ?? $izm, $blt['kinds']['water'] ?? $blt, $vlk['kinds']['water']['org'] ?? $vlk, $dsn['place'] ?? $dsn, $bdj['place'] ?? $bdj, $kch['place'] ?? $kch]);
  // 74-та (99-а: Вигода — з районом, на Хмельниччині ще дві): Одещина — 9 громад без води: Старокозацька (КП, ТОВ і ФОП по селах: 34,32 / 29,98 / 35,00), Тузли 52,80 (№ 69/2026, з ПДВ), Суворовська — без тарифу (підвіз, кооператив),
  // Саф’яни 50,00 (№ 114), Броска — мережа Ізмаїла, Вигода 38,39 / Кам’янка 46,80 / Василівка 36,00, Куяльницька — з платіжки, Затишшя 25,00 / Перехрестове 18,00, Цебрикове 45,00, Великоплоске 60,00
  $stk = $v('Старокозаче, вул. Миру 1'); $rsi = $v('Руськоіванівка, Старокозацька громада'); $krn = $v('Карналіївка, Старокозацька громада'); $zln = $v('Зеленівка, Старокозацька громада');
  $tzl = $v('Лебедівка, Тузлівська громада'); $svv = $v('Суворово, Одесская обл.'); $sfn = $v('Сафьяны, Измаильский р-н'); $brs = $v('Броска, Саф’янівська громада');
  $vgd = $v('Вигода, Одеський р-н, вул. Нова 1'); $kmn = $v('Кам’янка, Вигодянська громада'); $sct = $v('Секретарівка, Вигодянська громада'); $kln = $v('Куяльник, вул. Куяльницька 1');
  $zts = $v('Торосове, Затишанська громада'); $prh = $v('Перехрестове, Затишанська громада'); $cbr = $v('Цебрикове, вул. Миру 1'); $vpl = $v('Великоплоске, вул. Центральна 1');
  ok('74-та: Старокозаче 34,32 (намір 48,39), Руськоіванівка 29,98, Карналіївка — ФОП 35,00, Зеленівка — з платіжки; Тузли 52,80 з ПДВ; Суворове (рос.) → Катлабуг — без тарифу; Саф’яни (рос.) 50,00; Броска — Ізмаїл 34,30; Вигода 38,39, Кам’янка 46,80, Секретарівка — з платіжки; Куяльник — 59,00 (75-та); Торосове 25,00, Перехрестове 18,00 (проєкт 25,00); Цебрикове 45,00; Великоплоске 60,00',
    ($stk['place']['hromada'] ?? '') === 'Старокозацька' && $stk['kinds']['water']['supply'] === 34.32 && str_contains($stk['kinds']['water']['note'] ?? '', '48,39') && str_contains($stk['kinds']['water']['src'] ?? '', '№ 3028')
    && $rsi['kinds']['water']['supply'] === 29.98 && str_contains($krn['kinds']['water']['org'] ?? '', 'ФОП') && $krn['kinds']['water']['supply'] === 35.0
    && ($zln['kinds']['water']['org'] ?? null) === null && $zln['kinds']['water']['supply'] === null
    && $tzl['kinds']['water']['supply'] === 52.8 && ($tzl['kinds']['water']['from'] ?? '') === '2026-09-01' && str_contains($tzl['kinds']['water']['src'] ?? '', '69/2026')
    && ($svv['place']['name'] ?? '') === 'Катлабуг' && $svv['kinds']['water']['supply'] === null && str_contains($svv['kinds']['water']['note'] ?? '', 'Водогосподар')
    && ($sfn['place']['name'] ?? '') === 'Саф’яни' && $sfn['kinds']['water']['supply'] === 50.0 && str_contains($sfn['kinds']['water']['src'] ?? '', '№ 114')
    && str_contains($brs['kinds']['water']['org'] ?? '', 'Ізмаїльське') && $brs['kinds']['water']['supply'] === 34.3 && !empty($brs['kinds']['water']['check'])
    && $vgd['kinds']['water']['supply'] === 38.39 && $kmn['kinds']['water']['supply'] === 46.8 && str_contains($kmn['kinds']['water']['src'] ?? '', '№ 1641') && $sct['kinds']['water']['supply'] === null
    && ($kln['place']['hromada'] ?? '') === 'Куяльницька' && $kln['kinds']['water']['supply'] === 59.0
    && $zts['kinds']['water']['supply'] === 25.0 && str_contains($zts['kinds']['water']['org'] ?? '', 'Господар') && $prh['kinds']['water']['supply'] === 18.0 && !empty($prh['kinds']['water']['check'])
    && $cbr['kinds']['water']['supply'] === 45.0 && str_contains($cbr['kinds']['water']['src'] ?? '', '2271-VIII') && $vpl['kinds']['water']['supply'] === 60.0 && ($vpl['kinds']['water']['from'] ?? '') === '2026-09-01',
    [$stk['kinds']['water'] ?? $stk, $svv['place'] ?? $svv, $sfn['place'] ?? $sfn, $brs['kinds']['water']['org'] ?? $brs, $kmn['kinds']['water'] ?? $kmn, $prh['kinds']['water'] ?? $prh, $cbr['kinds']['water'] ?? $cbr]);
  // 75-та: Куяльницька — КП «Куяльницьке» 59,00 / 35,00 (№ 231), Любомирка — кооператив; Стара Некрасівка — «Сімвол» 30,00 (№ 232); Миколаївка Березівська 45,00 (№ 131);
  // Молога 39,72 (№ 64); Маразліївка 58,61 / 32,00; Коноплянська, Раухівська, Розквітівська, Долинська, Новоборисівська, Успенівська — постачальник без ціни; Рені-села — свої КП
  $kl2 = $v('Куяльник, вул. Куяльницька 1'); $lbm = $v('Любомирка, Куяльницька громада'); $snk = $v('Стара Некрасівка, Саф’янівська громада'); $mkb = $v('Миколаївка, Березівський р-н, вул. Незалежності 1');
  $mlg = $v('Молога, вул. Кишинівська 1'); $mrz = $v('Маразліївка, Маразліївська громада'); $nbr = $v('Новоборисівка, вул. Центральна 1'); $rzk = $v('Розквіт, Березівський р-н');
  $orl = $v('Орлівка, Ренійська громада'); $ktl = $v('Котловина, вул. Центральна 1'); $pln = $v('Плавні, Ренійська громада'); $ren = $v('Рені, вул. Дунайська 1');
  ok('75-та: Куяльник 59,00 / 35,00 (№ 231), Любомирка — з платіжки; Стара Некрасівка — «Сімвол» 30,00; Миколаївка (Березівський р-н) 45,00; Молога 39,72; Маразліївка 58,61 / 32,00; Новоборисівка — «Мрія-В-Кут» 45,00 (76-та); Розквіт — КП без ціни; Орлівка — «Джерело» 39,44, Котловина — «Комунальник» 29,00 (76-та), Плавні — з платіжки, Рені — КП «Водоканал»',
    $kl2['kinds']['water']['supply'] === 59.0 && $kl2['kinds']['water']['drain'] === 35.0 && str_contains($kl2['kinds']['water']['src'] ?? '', '№ 231')
    && ($lbm['kinds']['water']['org'] ?? null) === null && $lbm['kinds']['water']['supply'] === null
    && str_contains($snk['kinds']['water']['org'] ?? '', 'Сімвол') && $snk['kinds']['water']['supply'] === 30.0
    && ($mkb['place']['hromada'] ?? '') === 'Миколаївська' && $mkb['kinds']['water']['supply'] === 45.0 && str_contains($mkb['kinds']['water']['src'] ?? '', '№ 131')
    && $mlg['kinds']['water']['supply'] === 39.72 && ($mlg['kinds']['water']['from'] ?? '') === '2026-06-15'
    && $mrz['kinds']['water']['supply'] === 58.61 && $mrz['kinds']['water']['drain'] === 32.0
    && str_contains($nbr['kinds']['water']['org'] ?? '', 'Мрія') && $nbr['kinds']['water']['supply'] === 45.0 && str_contains($nbr['kinds']['water']['src'] ?? '', '№ 139')
    && str_contains($rzk['kinds']['water']['org'] ?? '', 'Розквіт') && $rzk['kinds']['water']['supply'] === null
    && str_contains($orl['kinds']['water']['org'] ?? '', 'Джерело') && $orl['kinds']['water']['supply'] === 39.44 && $ktl['kinds']['water']['supply'] === 29.0
    && ($pln['kinds']['water']['org'] ?? null) === null && $pln['kinds']['water']['supply'] === null && str_contains($ren['kinds']['water']['org'] ?? '', 'Водоканал'),
    [$kl2['kinds']['water'] ?? $kl2, $mkb['place'] ?? $mkb, $mlg['kinds']['water'] ?? $mlg, $mrz['place'] ?? $mrz, $nbr['place'] ?? $nbr, $rzk['place'] ?? $rzk, $orl['place'] ?? $orl, $ktl['place'] ?? $ktl, $pln['place'] ?? $pln]);
  // 76-та: Рені — рішення на 2026 рік (mega.nz): місто 27,00 / 27,00 (№ 282, № 94), села — пільгові ціни для населення; Новоборисівка 45,00 (№ 139);
  // Кулевча, Костянтинівка, Сергіївка — 30,00 (№ 96, № 97); Кубей 25,00 (№ 1775), Оріхівка — підвіз; Чогодарівка 22,11; Зеленогірське 63,70; Слобідка 60,00 / 82,00 (№ 66); Петропавлівка, Дивізія, Ширяєве — КП без ціни
  $rn2 = $v('Рені, вул. Дунайська 1'); $lmn = $v('Лиманське, Ренійська громада'); $ngr = $v('Нагірне, Ренійська громада'); $kt2 = $v('Котловина, вул. Центральна 1');
  $klv = $v('Кулевча, вул. Шевченка 1'); $srg = $v('Сергіївка, Кулевчанська громада'); $rzv = $v('Розівка, Кулевчанська громада'); $kbj = $v('Кубей, вул. Миру 1'); $orh = $v('Оріхівка, Кубейська громада');
  $chg = $v('Чогодарівка, вул. Миру 1'); $zlg = $v('Зеленогірське, вул. Миру 1'); $slb = $v('Слобідка, Подільський р-н'); $ptp = $v('Петропавлівка, Білгород-Дністровський р-н'); $dvz = $v('Дивізія, вул. Миру 1');
  $plh = $v('Плахтіївка, Білгород-Дністровський р-н'); $shr = $v('Ширяєве, вул. Миру 1'); $znm = $v('Знам’янка, Березівський р-н');
  ok('76-та: Рені 27,00 / 27,00 (№ 282); Лиманське 29,00, Нагірне 30,00, Котловина 29,00; Кулевча 30,00 (№ 96), Сергіївка 30,00 (№ 97), Розівка — з платіжки; Кубей 25,00, Оріхівка — підвіз; Чогодарівка 22,11; Зеленогірське 63,70; Слобідка 60,00 / 82,00; Петропавлівка, Дивізія, Ширяєве — КП без ціни; Плахтіївка, Знам’янка — з платіжки',
    $rn2['kinds']['water']['supply'] === 27.0 && $rn2['kinds']['water']['drain'] === 27.0 && str_contains($rn2['kinds']['water']['src'] ?? '', '№ 282') && empty($rn2['kinds']['water']['check'])
    && $lmn['kinds']['water']['supply'] === 29.0 && str_contains($lmn['kinds']['water']['org'] ?? '', 'Вікторія') && $ngr['kinds']['water']['supply'] === 30.0 && ($ngr['kinds']['water']['from'] ?? '') === '2026-03-01' && $kt2['kinds']['water']['supply'] === 29.0
    && ($klv['place']['hromada'] ?? '') === 'Кулевчанська' && $klv['kinds']['water']['supply'] === 30.0 && str_contains($klv['kinds']['water']['src'] ?? '', '№ 96')
    && str_contains($srg['kinds']['water']['org'] ?? '', 'Сергіївка') && $srg['kinds']['water']['supply'] === 30.0 && ($rzv['kinds']['water']['org'] ?? null) === null && $rzv['kinds']['water']['supply'] === null
    && $kbj['kinds']['water']['supply'] === 25.0 && str_contains($kbj['kinds']['water']['org'] ?? '', 'Кайнакі') && $orh['kinds']['water']['supply'] === null && str_contains($orh['kinds']['water']['note'] ?? '', 'підвозить')
    && $chg['kinds']['water']['supply'] === 22.11 && $zlg['kinds']['water']['supply'] === 63.7 && $slb['kinds']['water']['supply'] === 60.0 && $slb['kinds']['water']['drain'] === 82.0 && str_contains($slb['kinds']['water']['src'] ?? '', '№ 66')
    && str_contains($ptp['kinds']['water']['org'] ?? '', 'Петропавлівський') && $ptp['kinds']['water']['supply'] === null && str_contains($dvz['kinds']['water']['org'] ?? '', 'Господарочка')
    && ($plh['place']['hromada'] ?? '') === 'Плахтіївська' && ($plh['kinds']['water']['org'] ?? null) === null && $plh['kinds']['water']['supply'] === null && str_contains($shr['kinds']['water']['org'] ?? '', 'Ширяївське') && ($znm['kinds']['water']['org'] ?? null) === null,
    [$rn2['kinds']['water'] ?? $rn2, $lmn['place'] ?? $lmn, $klv['place'] ?? $klv, $srg['place'] ?? $srg, $kbj['place'] ?? $kbj, $orh['place'] ?? $orh, $chg['place'] ?? $chg, $zlg['place'] ?? $zlg, $slb['place'] ?? $slb, $ptp['place'] ?? $ptp, $plh['place'] ?? $plh, $shr['place'] ?? $shr, $znm['place'] ?? $znm]);
  // 77-ма: громади Одещини без води — Березівський (Великий Буялик, Курісове, Новокальчеве), Болградський (Василівка — без водогону, Павлівка, Теплиця/Мирнопілля), Степанівка
  $vbj = $v('Великий Буялик, вул. Миру 1'); $krs = $v('Курісове, вул. Шевченка 1'); $nkl = $v('Новокальчеве, вул. Паркова 1'); $klc = $v('Калчева, Василівська громада');
  $pvl = $v('Павлівка, Болградський р-н'); $tpl = $v('Теплиця, вул. Центральна 1'); $mrn = $v('Мирнопілля, Теплицька громада'); $rsh = $v('Роща, Теплицька громада'); $stp = $v('Степанівка, Роздільнянський р-н');
  ok('77-ма: Великий Буялик — «Водограй»/«Благодар» з платіжки; Курісове — «Сількомунгосп» без ціни; Новокальчеве — «Ранок» 13,00 (№ 192-VIII); Калчева — без водогону; Павлівка — «Водограй»; Теплиця й Роща — «Акватік», Мирнопілля — «Кришталь»; Степанівка — «Степанівське»',
    ($vbj['place']['hromada'] ?? '') === 'Великобуялицька' && str_contains($vbj['kinds']['water']['org'] ?? '', 'Водограй') && $vbj['kinds']['water']['supply'] === 39.46 && $vbj['kinds']['water']['drain'] === 32.59 && str_contains($vbj['kinds']['water']['note'] ?? '', '53,77')
    && str_contains($krs['kinds']['water']['org'] ?? '', 'Сількомунгосп') && $krs['kinds']['water']['supply'] === null
    && $nkl['kinds']['water']['supply'] === 13.0 && str_contains($nkl['kinds']['water']['src'] ?? '', '№ 192-VIII')
    && ($klc['place']['hromada'] ?? '') === 'Василівська' && ($klc['kinds']['water']['org'] ?? null) === null && str_contains($klc['kinds']['water']['note'] ?? '', 'бювети')
    && ($pvl['place']['hromada'] ?? '') === 'Павлівська' && str_contains($pvl['kinds']['water']['org'] ?? '', 'Водограй')
    && str_contains($tpl['kinds']['water']['org'] ?? '', 'Акватік') && str_contains($mrn['kinds']['water']['org'] ?? '', 'Кришталь') && str_contains($rsh['kinds']['water']['org'] ?? '', 'Акватік')
    && ($stp['place']['hromada'] ?? '') === 'Степанівська' && str_contains($stp['kinds']['water']['org'] ?? '', 'Степанівське') && $stp['kinds']['water']['supply'] === null,
    [$vbj['place'] ?? $vbj, $krs['place'] ?? $krs, $nkl['kinds']['water'] ?? $nkl, $klc['place'] ?? $klc, $pvl['place'] ?? $pvl, $tpl['place'] ?? $tpl, $mrn['place'] ?? $mrn, $rsh['place'] ?? $rsh, $stp['place'] ?? $stp]);
  // 79-та: Болград — тарифи «Горводоканалу» станом на 01.03.2026 (сторінка КП на сайті ради), телефони абонвідділу
  $bg = $v('Болград, вул. Миру 1');
  ok('79-та: Болград — 40,98 / 37,10, звірити, абонвідділ і диспетчер',
    ($bg['place']['hromada'] ?? '') === 'Болградська' && $bg['kinds']['water']['supply'] === 40.98 && $bg['kinds']['water']['drain'] === 37.1 && !empty($bg['kinds']['water']['check'])
    && count($bg['kinds']['water']['phones'] ?? []) === 3 && str_contains($bg['kinds']['water']['src'] ?? '', '01.03.2026'), $bg['kinds']['water'] ?? $bg);
  // 80-та: Львівщина — усі 73 громади в довіднику (4 останні — без тарифу, src — де шукали); Одещина — Лиманська (Лиман) і Чорноморська (Чорноморське)
  $trs = $v('Тростянець, Стрийський район, вул. Зелена 1'); $zbl = $v('Заболотці, вул. Шевченка 1'); $bsk = $v('Бісковичі, вул. Мудрого 1'); $chs = $v('Чорноморське, вул. Курортна 5');
  $lvAll = json_decode(file_get_contents(__DIR__ . '/../app/data/prov_lv.json'), true)['hromadas']; $lvK = json_decode(file_get_contents(__DIR__ . '/../app/data/lv_katottg.json'), true)['hromadas'];
  $lvMiss = array_values(array_filter(array_map(fn($x) => $x['k'] ?? $x['n'], $lvK), fn($n) => !isset($lvAll[$n])));
  $odAll = json_decode(file_get_contents(__DIR__ . '/../app/data/prov_od.json'), true)['hromadas']; $odK = json_decode(file_get_contents(__DIR__ . '/../app/data/od_katottg.json'), true)['hromadas'];
  $lvMiss = array_merge($lvMiss, array_values(array_filter(array_map(fn($x) => $x['k'] ?? $x['n'], $odK), fn($n) => !isset($odAll[$n]))));   // і Одещина — усі 91
  ok('80-та: Львівщина й Одещина — усі громади КАТОТТГ є в довіднику; Тростянець, Заболотці, Бісковичі — без тарифу, «з платіжки», src з датою; Чорноморське — селищна громада (не Чорноморськ), ЖКГ селища в note',
    $lvMiss === [] && ($trs['place']['hromada'] ?? '') === 'Тростянецька' && $trs['kinds']['water']['supply'] === null && str_contains($trs['kinds']['water']['note'] ?? '', 'платіжки')
    && str_contains($zbl['kinds']['water']['src'] ?? '', '09.11.2026') && ($bsk['place']['hromada'] ?? '') === 'Бісковицька' && !empty($bsk['kinds']['water']['src'])
    && ($chs['place']['r'] ?? '') === 'od' && ($chs['place']['h'] ?? '') === 'UA51100390000087217' && str_contains($chs['kinds']['water']['note'] ?? '', 'Курортна') && $chs['kinds']['water']['supply'] === null,
    [$lvMiss, $trs['kinds']['water'] ?? $trs, $chs['place'] ?? $chs]);
  // 65-та сесія: Львівщина — сайти громад (gromada.org.ua: /sitemap/, рішення на rada.info)
  $pus = $v('Пустомити, вул. Шевченка 1'); $mur = $v('Сороки-Львівські, вул. Польова 1'); $kul = $v('Куликов, ул. Шевченко 1'); $skl = $v('Сокільники, вул. Стрийська 1');
  $prs = $v('Поршна, Солонківська громада'); $sln = $v('Солонка, вул. Шевченка 1'); $shc = $v('Щирець, вул. Шевченка 1');
  ok('громади 65-ї: Пустомити 33,30 / 47,64 з 01.04.2026; Сороки-Львівські — КП «ЕкоУстрій» 33,01 / 21,30; Куликів (рос.) 30,55 без стоків; Сокільники — Львівводоканал, стоки з платіжки; Поршна — 12,45 (пункт), Солонка — без тарифу; Щирець — підказка в note',
    ($pus['place']['r'] ?? '') === 'lv' && $pus['kinds']['water']['supply'] === 33.3 && $pus['kinds']['water']['drain'] === 47.64 && ($pus['kinds']['water']['from'] ?? '') === '2026-04-01'
    && str_contains($mur['kinds']['water']['org'] ?? '', 'ЕкоУстрій') && $mur['kinds']['water']['drain'] === 21.3 && ($kul['place']['r'] ?? '') === 'lv' && $kul['kinds']['water']['supply'] === 30.55 && $kul['kinds']['water']['drain'] === null
    && str_contains($skl['kinds']['water']['org'] ?? '', 'Львівводоканал') && $skl['kinds']['water']['drain'] === null && str_contains($prs['kinds']['water']['org'] ?? '', 'Винниківське') && $prs['kinds']['water']['supply'] === 12.45
    && $sln['kinds']['water']['supply'] === null && ($sln['place']['r'] ?? '') === 'lv' && $shc['kinds']['water']['supply'] === null && str_contains($shc['kinds']['water']['note'] ?? '', 'Пустомитиводоканал'),
    [$pus['place'] ?? $pus, $mur['place'] ?? $mur, $kul['place'] ?? $kul, $skl['place'] ?? $skl, $prs['place'] ?? $prs, $sln['place'] ?? $sln]);
  $pd2 =$v('Южный, Кирова 5'); $mk = $v('Миколаївка, Київська обл.');
  ok('однакові назви в областях: без області — Харківщина першою, Одещина в «Не той?»; «Миколаївка, Київська обл.» — лише дві київські',
    ($pd2['place']['r'] ?? '') === 'kh' && in_array('od', array_column($pd2['alts'] ?? [], 'r'), true) && !$mk['found'] && count($mk['candidates']) === 2 && $mk['candidates'][0]['oblast'] === 'Київська', [$pd2['alts'] ?? $pd2, $mk['candidates'] ?? $mk]);
  // 84-та сесія: Київщина — Рокитне (№ 514, з 01.02.2026), Ставище (№ 1314, звірити), Глеваха, Баришівка, Іванків — підприємство без суми
  $rk84 = $v('смт Рокитне, Білоцерківський р-н, вул. Заводська 2'); $st84 = $v('Ставище, вул. Цимбала Сергія 48'); $gl84 = $v('Глеваха, вул. Вокзальна 26');
  $br84 = $v('Барышевка, ул. Центральная 1'); $iv84 = $v('Іванків, вул. Шевченка 1');
  ok('громади 84-ї: Рокитне 45,06 / 90,14 з 01.02.2026, Ставище — з 01.04.2026 лише сума 88,43 у note (87-ма) і телефон ЖКП, Глеваха — КЖЕП, Баришівка (рос.) — «Господар» і 2 телефони, Іванків — «Іванківводоканал»',
    ($rk84['place']['r'] ?? '') === 'kv' && $rk84['kinds']['water']['supply'] === 45.06 && $rk84['kinds']['water']['drain'] === 90.14 && $rk84['kinds']['water']['from'] === '2026-02-01'
    && $st84['kinds']['water']['supply'] === null && str_contains($st84['kinds']['water']['note'] ?? '', '88,43') && count($st84['kinds']['water']['phones'] ?? []) === 1
    && str_contains($gl84['kinds']['water']['org'] ?? '', 'КЖЕП') && $gl84['kinds']['water']['supply'] === null
    && ($br84['place']['name'] ?? '') === 'Баришівка' && str_contains($br84['kinds']['water']['org'] ?? '', 'Господар') && count($br84['kinds']['water']['phones'] ?? []) === 2
    && str_contains($iv84['kinds']['water']['org'] ?? '', 'Іванківводоканал'), [$rk84['place'] ?? $rk84, $st84['kinds']['water'] ?? $st84, $br84['place'] ?? $br84]);
  // 85-та сесія: Київщина +19 громад — Велика Димерка, Димер, Володарка, Поліська (суми 2023, «звірити»), Петрівська 30 / 35, Калинівська (Бровари) — КП «Громадський сервіс», Красилівка — свій КП, Козин — ЖКК, Пристолична — «не знайшли»
  $vd85 = $v('смт Велика Димерка, вул. Бобрицька 1'); $dm85 = $v('Димер, Вишгородський р-н, вул. Соборна 1'); $pt85 = $v('Нові Петрівці, вул. Свято-Покровська 1');
  $kl85 = $v('Калинівка, Броварський р-н, вул. Чернігівська 1'); $kr85 = $v('Красилівка, Броварський р-н, вул. Шевченка 1'); $kz85 = $v('Козин, Обухівський р-н, вул. Партизанська 2'); $ps85 = $v('Щасливе, Бориспільський р-н, вул. Фестивальна 1');
  $kf85 = $v('Калинівка, Фастівський р-н, вул. Центральна 57'); $ds85 = $v('Дослідницьке, Білоцерківський р-н, вул. Науки 1');
  ok('громади 85-ї: Велика Димерка 41,83 / 39,86 з 2024 (87-ма; звірити, телефон), Димер 38,74 / 36,55, Нові Петрівці 30 / 35 з 01.05.2025, Калинівка (Бровари) — «Громадський сервіс» без суми, Красилівка — КП «Красилівське», Козин — ЖКК, Щасливе — «не знайшли», Калинівка (Фастів) — інша громада, Дослідницьке — ДЖЕП',
    ($vd85['place']['r'] ?? '') === 'kv' && $vd85['kinds']['water']['supply'] === 41.83 && !empty($vd85['kinds']['water']['check']) && count($vd85['kinds']['water']['phones'] ?? []) === 1
    && $dm85['kinds']['water']['drain'] === 36.55 && $pt85['kinds']['water']['supply'] === 30.0 && $pt85['kinds']['water']['from'] === '2025-05-01'
    && str_contains($kl85['kinds']['water']['org'] ?? '', 'Громадський сервіс') && $kl85['kinds']['water']['supply'] === null
    && str_contains($kr85['kinds']['water']['org'] ?? '', 'Красилівське') && str_contains($kz85['kinds']['water']['org'] ?? '', 'Козин')
    && $ps85['kinds']['water']['org'] === null && str_contains($ps85['kinds']['water']['src'] ?? '', '09.11.2026')
    && ($kf85['place']['h'] ?? '') !== ($kl85['place']['h'] ?? '') && str_contains($kf85['kinds']['water']['note'] ?? '', 'Джерело-20')
    && str_contains($ds85['kinds']['water']['org'] ?? '', 'Дослідницьке'),
    [$vd85['place'] ?? $vd85, $kl85['place'] ?? $kl85, $kf85['place'] ?? $kf85, $kr85['place'] ?? $kr85, $ds85['place'] ?? $ds85]);
  // 86-та сесія: Київщина — останні 11 громад (69 з 69): Студеники 34 / 18,80 (звірити), Дівички — КП «ЖКГ», Єрківці — ТОВ «КЕГ», Фурси — «не знайшли» з КП громади, Томашівка — «не знайшли»
  $sd86 = $v('Студеники, Бориспільський р-н, вул. Шевченка 1'); $dv86 = $v('Дівички, Бориспільський р-н, вул. Шевченка 1'); $er86 = $v('Єрківці, Бориспільський р-н, вул. Шевченка 1');
  $fr86 = $v('Фурси, Білоцерківський р-н, вул. Шевченка 1'); $tm86 = $v('Томашівка, Фастівський р-н, вул. Шевченка 1');
  ok('громади 86-ї: Студеники 34 / 18,80 з 01.06.2024 (звірити), Дівички — КП «ЖКГ» і абонплата, Єрківці — ТОВ «КЕГ», Фурси — КП ЖКВП «Фурсівське» лише в підказці, Томашівка — «не знайшли»',
    ($sd86['place']['r'] ?? '') === 'kv' && $sd86['kinds']['water']['supply'] === 34.0 && $sd86['kinds']['water']['drain'] === 18.8 && $sd86['kinds']['water']['from'] === '2024-06-01' && !empty($sd86['kinds']['water']['check'])
    && str_contains($dv86['kinds']['water']['org'] ?? '', 'Дівичківської') && str_contains($dv86['kinds']['water']['note'] ?? '', '20 ₴')
    && str_contains($er86['kinds']['water']['org'] ?? '', 'Комунально-експлуатаційне') && ($er86['place']['h'] ?? '') === ($dv86['place']['h'] ?? '')
    && $fr86['kinds']['water']['org'] === null && str_contains($fr86['kinds']['water']['note'] ?? '', 'Фурсівське')
    && $tm86['kinds']['water']['org'] === null && str_contains($tm86['kinds']['water']['src'] ?? '', '09.11.2026'),
    [$sd86['place'] ?? $sd86, $dv86['place'] ?? $dv86, $er86['place'] ?? $er86, $fr86['place'] ?? $fr86, $tm86['place'] ?? $tm86]);
  // 87-ма сесія: Київщина — свіжі суми: Українка 53,06 / 64,22 з 01.05.2026 (і як передати — gkh.in.ua), Березань 39,12 / 60,84, Богуслав 39 / 85,50, Кагарлик 42,72 / 44,85 з 01.10.2024,
  // Яготин 32,15 / 48,70; лише сума (вода + стоки) у note — Миронівка 99,13, Згурівка 91,66, Узин 85,01
  $uk87 = $v('Українка, вул. Юності 1'); $bz87 = $v('Березань, вул. Шевченка 1'); $bg87 = $v('Богуслав, вул. Миру 1'); $kg87 = $v('Кагарлик, вул. Незалежності 1');
  $yg87 = $v('Яготин, вул. Незалежності 1'); $mr87 = $v('Миронівка, вул. Соборності 48'); $zg87 = $v('Згурівка, вул. Миру 1'); $uz87 = $v('Узин, вул. Йосипа Шамрая 1');
  ok('громади 87-ї: Українка 53,06 / 64,22 з 01.05.2026 і бот gkh.in.ua, Березань 39,12 / 60,84, Богуслав 39 / 85,50, Кагарлик 42,72 / 44,85, Яготин 32,15 / 48,70; Миронівка, Згурівка, Узин — сума в note',
    ($uk87['place']['r'] ?? '') === 'kv' && $uk87['kinds']['water']['supply'] === 53.06 && $uk87['kinds']['water']['drain'] === 64.22 && $uk87['kinds']['water']['from'] === '2026-05-01' && str_contains($uk87['kinds']['water']['bot'] ?? '', 'GKH_IN_UA_BOT')
    && $bz87['kinds']['water']['supply'] === 39.12 && $bz87['kinds']['water']['drain'] === 60.84 && empty($bz87['kinds']['water']['check']) && str_contains($bz87['kinds']['water']['src'] ?? '', '№ 253')   // 104-а: рішення № 253 від 19.12.2025 знайдено
    && $bg87['kinds']['water']['drain'] === 85.5 && $kg87['kinds']['water']['supply'] === 42.72 && $kg87['kinds']['water']['from'] === '2024-10-01' && $yg87['kinds']['water']['drain'] === 48.7
    && $mr87['kinds']['water']['supply'] === null && str_contains($mr87['kinds']['water']['note'] ?? '', '99,13') && str_contains($zg87['kinds']['water']['note'] ?? '', '91,66') && str_contains($uz87['kinds']['water']['note'] ?? '', '85,01'),
    [$uk87['place'] ?? $uk87, $bz87['place'] ?? $bz87, $bg87['place'] ?? $bg87, $kg87['place'] ?? $kg87, $yg87['place'] ?? $yg87, $mr87['place'] ?? $mr87, $zg87['place'] ?? $zg87, $uz87['place'] ?? $uz87]);
  $yu87 = $v('Южное, Одесская обл., ул. Строителей 1'); $ar87 = $v('Арциз, вул. Соборна 1'); $pl87 = $v('Подільськ, вул. Соборна 1');
  ok('Одещина 87-ї: Південне 42,192 / 53,604 з 01.07.2026 (204-а: № 2988, джерело tar), Арциз 52,81 / 46,38 з 01.09.2025, Подільськ 59,86 / 37,07 з 01.07.2024',
    ($yu87['place']['r'] ?? '') === 'od' && $yu87['kinds']['water']['supply'] === 42.192 && $yu87['kinds']['water']['drain'] === 53.604 && $yu87['kinds']['water']['from'] === '2026-07-01'
    && $ar87['kinds']['water']['from'] === '2025-09-01' && $pl87['kinds']['water']['from'] === '2024-07-01' && str_starts_with($pl87['kinds']['water']['site'] ?? '', 'https://'),
    [$yu87['kinds']['water'] ?? $yu87, $ar87['place'] ?? $ar87, $pl87['place'] ?? $pl87]);
  // 90-та: Калита (КП «Надія», Семиполки) — 40,00 / 40,00 за № 102 від 20.05.2025, на 2026 запропоновано 57,71 / 63,99; Великий Буялик (КП «Водограй») — діючі 39,46 / 32,59, подано 53,77 / 25,20
  $ka90 = $v('Семиполки, вул. Миру 14'); $vb90 = $v('Буялик, вул. Андрія Дудника 1');
  ok('90-та: Калита 40,00 / 40,00 (№ 102) з наміром 57,71 / 63,99; Буялик — «Водограй» 39,46 / 32,59 з наміром 53,77 / 25,20',
    ($ka90['place']['hromada'] ?? '') === 'Калитянська' && $ka90['kinds']['water']['supply'] === 40.0 && $ka90['kinds']['water']['drain'] === 40.0 && str_contains($ka90['kinds']['water']['note'] ?? '', '57,71')
    && ($vb90['place']['hromada'] ?? '') === 'Великобуялицька' && $vb90['kinds']['water']['supply'] === 39.46 && str_contains($vb90['kinds']['water']['org'] ?? '', 'Водограй'),
    [$ka90['place'] ?? $ka90, $ka90['kinds']['water'] ?? null, $vb90['place'] ?? $vb90]);
  // однакові назви громад в одній області — ключ «Назва (центр)» / «Назва (район р-н)»
  $keys = array_map(fn($id) => Providers::hkey((string)$id), array_keys(array_filter(Providers::kat()['hromadas'], fn($h) => in_array($h['r'] ?? '', ['kv', 'od'], true))));
  ok('ключі громад унікальні в області: Чорноморська (Чорноморськ) і (Чорноморське), Калинівська (Броварський р-н)', count($keys) === count(array_unique($keys)) && in_array('Чорноморська (Чорноморськ)', $keys, true) && in_array('Калинівська (Броварський р-н)', $keys, true));
  $bad2 = [];
  foreach (array_keys(Providers::REGIONS) as $r) { if ($r === 'kh') continue; $d = Providers::raw($r);
    foreach ($d['hromadas'] as $hn => $x) { if (!ProvEdit::keyOk($r, 'hromadas', (string)$hn)) $bad2[] = "$r/$hn"; $tariffs("$r/$hn", $x); }
    foreach ($d['settlements'] as $sk => $x) { if (!ProvEdit::keyOk($r, 'settlements', (string)$sk)) $bad2[] = "$r/пункт $sk"; $tariffs("$r/$sk", $x); }
    $tariffs("$r/область", $d['oblast']); foreach ($d['oblast'] as $kd => $o) foreach (ProvEdit::URLS as $f) if (isset($o[$f]) && !str_starts_with((string)$o[$f], 'https://')) $bad2[] = "$r/$kd/$f"; }
  ok('довідники областей: громади й пункти є в КАТОТТГ, у тарифів є src і src_ru, посилання — https', !$bad2 && !$bad, array_merge($bad2, $bad)); }
// правки довідника з /admin (ProvEdit): власник править сам — поверх репозиторію, з журналом і відкатом
{ $r0 = $boss->req('GET', '/api/admin/prov'); $rk = $boss->req('GET', '/api/admin/prov/region', null, ['QUERY_STRING' => 'r=kv']);
  $rh = $boss->req('GET', '/api/admin/prov/region', null, ['QUERY_STRING' => 'r=kh']);
  $brv = array_values(array_filter($rh->body['hromadas'] ?? [], fn($x) => $x['key'] === 'Липецька'))[0] ?? null;
  $kvw = count(array_filter($rk->body['hromadas'] ?? [], fn($x) => $x['water'] !== null));
  ok('/admin «Справочник»: регіони з лічильниками громад, Київщина — 69 громад і всі з водою (86-та), Липецька (Харківщина) без води; без входу — 401',
    $r0->status === 200 && count($r0->body['regions']) === 7 && $rk->status === 200 && count($rk->body['hromadas']) === 69 && $kvw === 69 && $brv && $brv['water'] === null && $anon->req('GET', '/api/admin/prov')->status === 401, [$r0->status, $rk->status, $kvw, $brv]);
  $sv = $boss->req('POST', '/api/admin/prov/save', ['r' => 'kv', 'scope' => 'hromadas', 'key' => 'Броварська', 'kind' => 'water',
    'value' => ['org' => 'КП «Броваритепловодоенергія»', 'supply' => '40,5', 'drain' => '', 'phones' => ['(04594) 1-23-45; диспетчер'], 'cab' => 'javascript:alert(1)', 'site' => 'https://example.ua/pokaz', 'robot' => 'hack', 'x' => 1, 'check' => true, 'src' => 'тест', 'src_ru' => 'тест']]);
  $w2 = $v('Бровари, вул. Київська 1')['kinds']['water'];
  ok('/admin save: вода громади — числа з комою, порожній тариф → null, телефони → [tel, показ, підпис], небезпечне посилання й невідоме поле відкинуто; люди одразу бачать',
    $sv->status === 200 && ($sv->body['kinds']['water']['edited'] ?? false) && $w2['org'] === 'КП «Броваритепловодоенергія»' && $w2['supply'] === 40.5 && $w2['drain'] === null && !isset($w2['cab']) && !isset($w2['x']) && !isset($w2['robot'])
    && $w2['site'] === 'https://example.ua/pokaz' && ($w2['phones'][0][0] ?? '') === '+3804594123' . '45' && ($w2['phones'][0][2] ?? '') === 'диспетчер', [$sv->status, $w2]);
  $bad3 = $boss->req('POST', '/api/admin/prov/save', ['r' => 'kv', 'scope' => 'hromadas', 'key' => 'Неіснуюча', 'kind' => 'water', 'value' => ['org' => 'x']]);
  $off = $boss->req('POST', '/api/admin/prov/save', ['r' => 'ky', 'scope' => 'hromadas', 'key' => 'Київ', 'kind' => 'heat', 'value' => false]); $ky3 = $v('м. Київ, вул. Хрещатик 1')['kinds']['heat'];
  $lg = $boss->req('GET', '/api/admin/prov')->body; $back = $boss->req('POST', '/api/admin/prov/save', ['r' => 'ky', 'scope' => 'hromadas', 'key' => 'Київ', 'kind' => 'heat', 'value' => null]); $ky4 = $v('м. Київ, вул. Хрещатик 1')['kinds']['heat'];
  ok('/admin: чужий ключ → 422; «прибрати» (false) — тепло Києва невідоме, у журналі з попереднім значенням; «як у репозиторії» (null) — знову Київтеплоенерго; health → prov.edits',
    $bad3->status === 422 && $off->status === 200 && $ky3['org'] === null && ($lg['log'][0]['op'] ?? '') === 'off' && str_contains($lg['log'][0]['prev']['org'] ?? '', 'Київтеплоенерго')
    && $back->status === 200 && str_contains($ky4['org'] ?? '', 'Київтеплоенерго') && ($lg['edits']['edits'] ?? 0) >= 2, [$bad3->status, $ky3, $lg['log'][0] ?? null]);
  $en = $boss->req('GET', '/api/admin/prov/entry', null, ['QUERY_STRING' => 'r=lv&scope=hromadas&key=' . rawurlencode('Львівська')]);
  $st = $boss->req('POST', '/api/admin/prov/save', ['r' => 'lv', 'scope' => 'settlements', 'key' => 'Львівська/Винники', 'kind' => 'water', 'value' => ['org' => 'КП «Винниківське»', 'supply' => '', 'src' => '', 'src_ru' => '']]);
  $vn = $v('м. Винники, вул. Галицька 1')['kinds']['water']; $lv2 = $v('Львів, вул. Городоцька 10')['kinds']['water'];
  ok('/admin entry: Львівська — вода з репозиторію, пункти громади (Винники); пункт зі своїм постачальником — лише у Винниках, без тарифу Львова',
    $en->status === 200 && str_contains($en->body['kinds']['water']['cur']['org'] ?? '', 'Львівводоканал') && in_array('Винники', array_column($en->body['points'] ?? [], 'n'), true)
    && $st->status === 200 && $vn['org'] === 'КП «Винниківське»' && $vn['supply'] === null && $lv2['supply'] === 36.036, [$vn, $en->status]);
  $hl = $phone->req('GET', '/api/health')->body['prov'] ?? null;
  ok('/api/health → prov: регіони, правки, проба, скільки шукали (без адрес)', is_array($hl) && isset($hl['regions']['kv']['h']) && $hl['regions']['kv']['h'] === 69 && ($hl['edits']['edits'] ?? 0) >= 2 && !str_contains(json_encode($hl, JSON_UNESCAPED_UNICODE), 'Київська 1'), $hl);
  ok('ProvProbe: адреси кабінетів довідника зібрані; вердикт за сторінкою (пароль → login, капча, Cloudflare)', isset(ProvProbe::urls()['https://my.vodokanal.kiev.ua/'])
    && ProvProbe::verdict(['code' => 200, 'pass' => true]) === 'login' && ProvProbe::verdict(['code' => 200, 'pass' => true, 'widget' => true]) === 'captcha' && ProvProbe::verdict(['code' => 403, 'cfKind' => 'challenge']) === 'cf'
    && ProvProbe::verdict(['code' => 200, 'forms' => 1, 'fields' => ['acc']]) === 'form' && ProvProbe::verdict(['code' => 0]) === 'down');
  ProvProbe::store('https://my.vodokanal.kiev.ua/', ['code' => 200, 'ms' => 300, 'at' => gmdate('c'), 'pass' => true, 'forms' => 1, 'fields' => ['login', 'password'], 'widget' => false, 'script' => true, 'verdict' => 'login']);
  $pl = (array)($phone->req('GET', '/api/health')->body['prov']['list'] ?? []); $pk = $pl['my.vodokanal.kiev.ua/'] ?? [];
  ok('/api/health → prov.list: по адресу — вердикт, поля, скрипт капчи, где в справочнике', ($pk['v'] ?? '') === 'login' && ($pk['fields'] ?? '') === 'login,password' && ($pk['cap'] ?? '') === 'script'
    && in_array('ky:Київ.water.cab', array_map(fn($x) => preg_replace('/=.*/', '', $x), (array)($pk['in'] ?? [])), true), $pk);
  $fs = ProvProbe::forms('<form method="post" action="/auth.php?x=1"><input name="_token" type="hidden"><input name="auth_no_os"><input name="auth_password" type="password"><button>Увійти</button></form>'
    . '<form action="https://ex.ua/meter"><input name="meter_no_os"><input name="meter_val[1]" type="number"><input type="submit"></form>');
  ProvProbe::store('https://my.vodokanal.kiev.ua/', ['code' => 200, 'at' => gmdate('c'), 'pass' => true, 'forms' => 2, 'fset' => $fs, 'verdict' => 'login', 'pv' => ProvProbe::PV]);
  $pk = (array)(((array)($phone->req('GET', '/api/health')->body['prov']['list'] ?? []))['my.vodokanal.kiev.ua/'] ?? []);
  ok('ProvProbe PV 2: будова кожної форми — метод, шлях дії, поля «ім’я:тип» (токен — token) → /api/health prov.list.fset', $fs === ['post /auth.php?… [_token:token,auth_no_os:text,auth_password:password,:button]', 'get /meter [meter_no_os:text,meter_val[1]:number,:submit]']
    && str_contains($pk['fset'] ?? '', 'meter_no_os:text') && ProvProbe::PV === 2, [$fs, $pk]);
  // правка, що збігається з репозиторієм (сесія вже перенесла), прибирається сама; інші лишаються
  $same = Providers::raw('ky')['hromadas']['Київ']['heat'];
  $boss->req('POST', '/api/admin/prov/save', ['r' => 'ky', 'scope' => 'hromadas', 'key' => 'Київ', 'kind' => 'heat', 'value' => $same]);
  $before = ProvEdit::summary()['edits']; $pr = ProvEdit::prune(); $after = ProvEdit::summary()['edits']; ProvEdit::reset();
  ok('ProvEdit::prune: правка = репозиторій → прибрана (тепло Києва), чужі правки (Винники) лишились', $pr === 1 && $after === $before - 1 && $v('м. Винники, вул. Галицька 1')['kinds']['water']['org'] === 'КП «Винниківське»', [$before, $pr, $after]);
  // прибрати правки — далі тести бачать репозиторій
  @unlink(ProvEdit::file()); Providers::reset(); }
{ $res = $phone->req('GET', '/api/providers', null, ['QUERY_STRING' => 'q=' . rawurlencode('Малая Даниловка, Академическая 10')]);
  ok('GET /api/providers?q= → 200, Мала Данилівка', $res->status === 200 && ($res->body['place']['name'] ?? '') === 'Мала Данилівка', [$res->status, $res->body]); }
{ // журнал сбоев сервера для /admin: пишется, новые сверху, без лишнего; обрезается до последних KEEP
  ErrLog::add('GET', '/api/bot/replies', new RuntimeException('SQLSTATE[HY000] boom'));
  ErrLog::add('POST', '/api/state', new LogicException('second'));
  $el = ErrLog::list(5);
  ok('ErrLog: новые сверху, метод/путь/текст/где', count($el) === 2 && $el[0]['p'] === '/api/state' && str_contains($el[1]['e'], 'RuntimeException: SQLSTATE') && preg_match('/\.php:\d+$/', $el[0]['w']), $el);
  $ov = Admin::route('GET /api/admin/overview', [], [], ['id' => 1, 'email' => 'a@b.c']);
  ok('сводка /admin отдаёт errors', isset($ov['errors']) && count($ov['errors']) === 2);
  for ($i = 0; $i < 700; $i++) ErrLog::add('GET', '/api/x' . $i, new RuntimeException(str_repeat('x', 150)));
  $n = count(file(ErrLog::file())); ok('ErrLog обрезается (≤ ' . (ErrLog::KEEP + 400) . ' строк)', $n <= ErrLog::KEEP + 400 && ErrLog::list(1)[0]['p'] === '/api/x699', $n);
  @unlink(ErrLog::file()); }
{ // лимит одним запросом (INSERT … ON CONFLICT): счёт точный, строка уже есть (соседний запрос успел) — не 500, а +1; на пределе — 429
  $lk = 'rl_test:' . bin2hex(random_bytes(3)); [$lmax, $lwin] = Cfg::get('limits')['login_ip']; $lst = intdiv(Http::now(), $lwin) * $lwin;
  Db::q('INSERT INTO rate_limits (k, window_start, cnt) VALUES (?, ?, 1)', ['login_ip:' . $lk, $lst]);   // как будто соседний запрос вставил между SELECT и INSERT
  $codes = []; for ($i = 0; $i < $lmax; $i++) { try { RateLimit::hit('login_ip', $lk); $codes[] = 200; } catch (HttpError $e) { $codes[] = $e->status; } }
  $cnt = (int)Db::one('SELECT cnt FROM rate_limits WHERE k = ? AND window_start = ?', ['login_ip:' . $lk, $lst])['cnt'];
  ok("RateLimit: строка уже есть — +1 без ошибки, на {$lmax}-м — 429, счёт $lmax", $codes === array_merge(array_fill(0, $lmax - 1, 200), [429]) && $cnt === $lmax, [$codes, $cnt]); }
{ // журнал: «#tgWebAppData=…» (Mini App открылся со своими данными входа) — экран «home», данных входа в журнале нет
  $je($anon, 'tgw12345hash', 'sessTG1', [['t' => 1000, 'n' => 'screen', 's' => 'tgWebAppData=query_id%3DAAH0XucP%26user%3D%257B%257D&tgWebAppVersion=8.0']]);
  $sc = Db::one("SELECT screen FROM events WHERE vid = 'tgw12345hash'")['screen'] ?? null;
  ok('журнал: экран «tgWebAppData=…» записан как home', $sc === 'home', $sc); }
{ // /api/health → errs: ошибки у людей без людей — JS по месту, API по адресу, тосты только общие (≥ 3 браузера), числа замаскированы
  $d = Visits::day(); $ins = fn($vid, $n, $scr, $p) => Db::q('INSERT INTO events (at, day, vid, sid, user_id, name, screen, props) VALUES (?, ?, ?, ?, NULL, ?, ?, ?)', [gmdate('c'), $d, $vid, 'errsum1', $n, $scr, json_encode($p, JSON_UNESCAPED_UNICODE)]);
  foreach (['errvidAAAA1', 'errvidAAAA2', 'errvidAAAA3'] as $i => $v) { $ins($v, 'js_error', 'water', ['m' => "Cannot read properties of undefined (reading 'vals')", 'at' => 'site.html:12:3456']); $ins($v, 'toast', 'home', ['m' => 'Не вдалося зберегти']); }
  $ins('errvidAAAA1', 'api_error', 'home', ['p' => '/state', 'c' => 409, 'e' => 'conflict']); $ins('errvidAAAA1', 'toast', 'home', ['m' => 'Збережено: Мамина 1234567']);
  $es = Journal::errSummary(1); $j0 = $es['js'][0] ?? []; $tj = json_encode($es['toasts'], JSON_UNESCAPED_UNICODE);
  ok('ошибки за дни одной сводкой: JS — текст, место, 3 браузера; API — /state 409; тост «Не вдалося зберегти» (3 браузера) есть, личный (1 браузер) — нет',
    ($j0['m'] ?? '') === "Cannot read properties of undefined (reading 'vals')" && ($j0['at'] ?? '') === 'site.html:12:3456' && ($j0['vids'] ?? 0) === 3 && ($j0['scr'][0] ?? '') === 'water'
    && array_filter($es['api'], fn($a) => $a['p'] === '/state' && $a['c'] === 409) && str_contains($tj, 'Не вдалося зберегти') && !str_contains($tj, 'Мамина') && $es['withErr'] >= 3, $es);
  $ins('navvidIOS01', 'nav_shift', 'place-main', ['g' => 312, 'ih' => 532, 'vh' => 844, 'ot' => 0]); $ins('navvidIOS01', 'nav_shift', 'home', ['g' => 290, 'ih' => 554, 'vh' => 844, 'ot' => 0]);
  $nsh = Journal::errSummary(1)['navShift'] ?? [];
  ok('/api/health → errs.navShift: поправка вкладок iOS спрацювала 2 рази в 1 браузері, зсув і висоти — без людей', ($nsh['n'] ?? 0) === 2 && $nsh['vids'] === 1 && $nsh['g'][0] === ['g' => 312, 'ih' => 532, 'vh' => 844, 'ot' => 0], $nsh);
  // 126-а: камера (подія «cam») числами — разів, знімки, помилка доступу, розпізнавач не догрузився; за пристроями — середній і найдовший кадр
  $ins('camvidIOS01', 'cam', 'heat', ['k' => 'heat', 'n' => 2, 'auto' => 1, 'fr' => 9, 's' => 20, 'ms' => 300, 'mx' => 700]); $ins('camvidIOS01', 'cam', 'heat', ['k' => 'heat', 'n' => 1, 'fr' => 4, 'ms' => 500, 'mx' => 900, 'eng' => '40%']);
  $ins('camvidAND01', 'cam', 'water', ['k' => 'water', 'n' => 0, 'e' => 'denied']);
  $cm = json_decode(json_encode(Journal::errSummary(1)['cam'] ?? []), true);
  ok('/api/health → errs.cam: 3 рази в 2 браузерах, 3 знімки (1 авто), denied 1, розпізнавач не догрузився 1; за пристроями (без візиту — «?») — середній кадр 400 мс, найдовший 900',
    ($cm['n'] ?? 0) === 3 && $cm['vids'] === 2 && $cm['shots'] === 3 && $cm['auto'] === 1 && ($cm['err']['denied'] ?? 0) === 1 && $cm['eng'] === 1
    && array_filter($cm['dev'], fn($d) => $d['n'] === 3 && $d['vids'] === 2 && $d['ms'] === 400 && $d['mx'] === 900), $cm);
  // 128-а: monobank (подія «mono») — лише числа; номерів (5+ цифр) немає, лишні поля відкинуто
  $ins('monovidAND1', 'mono', 'mono', ['how' => 'done', 'w' => 7, 'of' => 7, 'pg' => 1, 'c' => 1, 'n' => 812, 'gov' => 1, 'ut' => 2, 'g' => 'heat+ water-', 's' => 410, 'acc' => '1234567']);
  $mo = json_decode(json_encode(Journal::errSummary(1)['mono'] ?? []), true); $ml = $mo['last'][0] ?? [];
  ok('/api/health → errs.mono: 1 пошук — вікон 7, сторінка 1, операцій 812, штраф відсіяно, групи «heat+ water-»; без номерів',
    ($mo['n'] ?? 0) === 1 && $mo['vids'] === 1 && $ml['how'] === 'done' && $ml['pg'] === 1 && $ml['n'] === 812 && $ml['gov'] === 1 && $ml['g'] === 'heat+ water-' && !isset($ml['acc']), $mo);
  Db::q("DELETE FROM events WHERE sid = 'errsum1'"); }
{ // 186-я («Гость 7G4H»): расширение браузера бросало ошибку каждые 5 с — в сеансе одна и та же ошибка JS не больше 5 строк, сверх — `rep`; src — не наш код
  $ext = ['t' => 1000, 'n' => 'js_error', 's' => 'home', 'p' => ['m' => "Cannot read properties of undefined (reading 'M_ID')", 'at' => 'promise']];
  $je($anon, 'jsdupvid0001', 'jsdup1', array_fill(0, 12, $ext));
  $rows = Db::q("SELECT props FROM events WHERE vid = 'jsdupvid0001' AND name = 'js_error' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  $last = json_decode((string)end($rows), true); $sum = array_values(array_filter(Journal::errSummary(1)['js'], fn($x) => str_contains($x['m'], 'M_ID')));
  ok('ошибка JS ×12 в сеансе — 5 строк, у последней rep 7; в сводке /api/health — 12', count($rows) === 5 && ($last['rep'] ?? 0) === 7 && ($sum[0]['n'] ?? 0) === 12, [$rows, $sum]);
  $je($anon, 'jsdupvid0001', 'jsdup1', [['t' => 1000, 'n' => 'js_error', 's' => 'home', 'p' => ['m' => 'boom', 'at' => 'promise', 'src' => 'ext']]]);
  $sx = array_values(array_filter(Journal::errSummary(1)['js'], fn($x) => $x['m'] === 'boom'));
  ok('другая ошибка в том же сеансе пишется; расширение браузера — src ext в сводке', ($sx[0]['src'] ?? '') === 'ext' && ($sx[0]['n'] ?? 0) === 1, $sx);
  // накопленное до 186-й (старая вкладка): 9 одинаковых строк → jsCollapse оставляет 5, остальное — rep последней из них
  $d = Visits::day(); for ($i = 0; $i < 9; $i++) Db::q('INSERT INTO events (at, day, vid, sid, user_id, name, screen, props) VALUES (?, ?, ?, ?, NULL, ?, ?, ?)', [gmdate('c'), $d, 'jsdupvid0002', 'jsdup2', 'js_error', 'home', json_encode($ext['p'], JSON_UNESCAPED_UNICODE)]);
  $gone = Journal::jsCollapse(1); $r2 = Db::q("SELECT props FROM events WHERE vid = 'jsdupvid0002' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  ok('jsCollapse: 9 одинаковых → 5 строк, у пятой rep 4', $gone === 4 && count($r2) === 5 && (json_decode((string)$r2[4], true)['rep'] ?? 0) === 4 && empty(json_decode((string)$r2[3], true)['rep']), [$gone, $r2]);
  Db::q("DELETE FROM events WHERE vid IN ('jsdupvid0001', 'jsdupvid0002')"); }
echo "\nВыход:\n";
$phone->req('POST', '/api/auth/logout');
ok('после выхода /api/me → 401', $phone->req('GET', '/api/me')->status === 401);

echo "\n— кабинеты поставщиков: проба страниц входа (CabProbe)\n";
CabWeb::$http = function ($m, $url, $b, $c, $h) {
  if (str_contains($url, 'hts.kharkov.ua/cabinet')) return ['code' => 200, 'body' => mb_convert_encoding('<html><script src="https://www.google.com/recaptcha/api.js"></script><form><input name="email"><input name="passw" type="password"></form>Кабінет</html>', 'Windows-1251', 'UTF-8')];
  if (str_contains($url, 'pa.oblenergo')) return ['code' => 302, 'body' => '', 'location' => 'https://evil.example/login'];
  if (str_contains($url, 'my.grmu.com.ua')) return ['code' => 200, 'body' => '<div id="app" data-page="' . htmlspecialchars(json_encode(['component' => 'Auth/Login', 'props' => ['captcha' => 'sitekey123']]), ENT_QUOTES) . '"></div>'];
  return ['code' => 0, 'body' => '', 'err' => 'no route'];
};
$pr = CabProbe::run();
ok('ХТМ: форма входа есть, скрипт reCAPTCHA без виджета → ok', ($pr['htm']['ok'] ?? null) === true && $pr['htm']['script'] === true && $pr['htm']['widget'] === false, $pr['htm']);
ok('обленерго: редирект на чужой сайт → не ok, offsite', ($pr['obl']['ok'] ?? null) === false && ($pr['obl']['offsite'] ?? '') === 'evil.example', $pr['obl']);
ok('Газмережі: Inertia с captcha в props → не ok', ($pr['grm']['ok'] ?? null) === false && ($pr['grm']['captchaProp'] ?? null) === true && ($pr['grm']['component'] ?? '') === 'Auth/Login', $pr['grm']);
ok('…форма настройки капчи без значений: строка → длина, включена', ($pr['grm']['captchaShape'] ?? null) === 'str:10' && ($pr['grm']['captchaOn'] ?? null) === true && ($pr['grm']['props'] ?? null) === ['captcha'], $pr['grm']);
ok('captchaOn: {enabled: false, siteKey} → выключена; {siteKey} → не поняли; null → нет; shape прячет значения', CabProbe::captchaOn(['enabled' => false, 'siteKey' => 'abc']) === false && CabProbe::captchaOn(['siteKey' => 'abc']) === null
  && CabProbe::captchaKind('0x4AAAAAAABkMYinukE8nzYS') === 'turnstile' && CabProbe::captchaKind('6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI') === 'recaptcha' && CabProbe::captchaKind('sitekey123') === null
  && CabProbe::captchaOn(null) === false && CabProbe::shape(['enabled' => false, 'siteKey' => '6LcAAAAA', 'driver' => 'turnstile']) === ['enabled' => false, 'siteKey' => 'str:8', 'driver' => 'turnstile']);
ok('проба записана и видна в /api/health', (CabProbe::read()['v'] ?? 0) === CabProbe::V && ($pr['htm']['lastOk'] ?? null) !== null && $pr['obl']['lastOk'] === null);
ok('турникет Cloudflare → widget', CabWeb::captcha('<input type="hidden" name="cf-turnstile-response">')['widget'] === true);
// вид отказа Cloudflare: от него зависит, пустит ли обленерго ретранслятор из Украины
$geo = '<!DOCTYPE html><title>Access denied | pa.oblenergo.kharkov.ua used Cloudflare to restrict access</title><h1><span>Error</span><span class="cf-error-code">1009</span></h1>'
  . '<p>The owner of this website (pa.oblenergo.kharkov.ua) has banned the country or region your IP address is in (DE) from accessing this website.</p>Cloudflare Ray ID';
$robots = [];
CabWeb::$http = function ($m, $url, $b, $c, $h) use (&$geo, &$robots) {
  if (str_ends_with($url, '/robots.txt')) { $robots[] = $url; return ['code' => str_contains($geo, '1009') ? 403 : 200, 'body' => 'User-agent: *', 'h' => ['server' => 'cloudflare']]; }
  if (str_contains($url, 'pa.oblenergo')) return ['code' => 403, 'body' => $geo, 'h' => ['server' => 'cloudflare'] + (str_contains($geo, 'Just a moment') ? ['cf-mitigated' => 'challenge'] : [])];
  return ['code' => 200, 'body' => '<form><input name="passw"></form>'];
};
$o = CabProbe::one('obl');
ok('обленерго 1009 → cfKind geo, страна DE, robots тоже закрыт', ($o['cfKind'] ?? '') === 'geo' && ($o['cfCode'] ?? 0) === 1009 && ($o['cfCc'] ?? '') === 'DE' && ($o['robots'] ?? 0) === 403 && $o['ok'] === false
  && $robots === ['https://pa.oblenergo.kharkov.ua/robots.txt'], $o);
$geo = '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body><script src="/cdn-cgi/challenge-platform/h/g/orchestrate/chl_page/v1"></script></body></html>';
$o = CabProbe::one('obl');
ok('обленерго «Just a moment» + cf-mitigated → challenge, robots открыт', ($o['cfKind'] ?? '') === 'challenge' && !isset($o['cfCode']) && ($o['cf'] ?? null) === true && ($o['robots'] ?? 0) === 200, $o);
$geo = '<title>Attention Required! | Cloudflare</title><h1>Sorry, you have been blocked</h1><span class="cf-error-code">1020</span>';
ok('1020 → block', (CabProbe::one('obl')['cfKind'] ?? '') === 'block');
$o = CabProbe::one('htm');
ok('без Cloudflare — ни cfKind, ни robots', !isset($o['cfKind']) && !isset($o['robots']) && $o['ok'] === true, $o);
ok('403 своего сайта без Cloudflare → не cfKind', CabWeb::cfKind('<h1>Forbidden</h1>', 403, ['server' => 'nginx']) === []);
CabWeb::$http = null;
$hj = (array)(new Browser('10.0.13.9'))->req('GET', '/api/health')->body;
ok('/api/health → rev совпадает с tests/rev.php', ($hj['rev'] ?? '') === trim((string)shell_exec('php ' . escapeshellarg(__DIR__ . '/rev.php'))) && preg_match('/^[0-9a-f]{12}$/', $hj['rev'] ?? ''), $hj['rev'] ?? null);

echo "\n— Проба обленерго из Украины: NAS шлёт вывод curl -i -L, сервер разбирает (RelayProbe)\n";
$cfOut = "HTTP/2 403 \r\ndate: Sat, 07 Nov 2026 03:00:00 GMT\r\ncontent-type: text/html; charset=UTF-8\r\ncf-mitigated: challenge\r\nserver: cloudflare\r\ncf-ray: 8f00-KBP\r\n\r\n"
  . '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body><div id="challenge-error-text">Enable JavaScript and cookies to continue</div><script>(function(){window._cf_chl_opt={cType: "managed"};var a=document.createElement("script");a.src="/cdn-cgi/challenge-platform/h/g/orchestrate/chl_page/v1?ray=8f00";})();</script></body></html>'
  . "\n#lichylnyky 403 0 0.41\n";
$sp = RelayProbe::split($cfOut);
ok('split: код, заголовки, тело и метка curl -w', $sp['codes'] === [403] && ($sp['h']['cf-mitigated'] ?? '') === 'challenge' && str_starts_with($sp['body'], '<!DOCTYPE') && !str_contains($sp['body'], '#lichylnyky') && ($sp['w'] ?? null) === ['code' => 403, 'redirects' => 0, 's' => 0.41], $sp['w'] ?? $sp['codes']);
$a = RelayProbe::analyze('obl', $cfOut);
ok('managed challenge → cloudflare/challenge, формы нет', $a['verdict'] === 'cloudflare' && ($a['cfKind'] ?? '') === 'challenge' && $a['form'] === false && $a['code'] === 403 && !empty($a['cfRay']), $a);
$loginHtml = '<html><head><title>Особистий кабінет</title><script src="/frontend/web/assets/1a2b/yii.js"></script></head><body><div class="site-login"><form id="login-form" action="/frontend/web/index.php/uk/site/login" method="post">'
  . '<input type="hidden" name="_csrf-frontend" value="abc"><input type="text" name="LoginForm[email]" required><input type="password" name="LoginForm[password]" required><input type="checkbox" name="LoginForm[rememberMe]" value="1"><button type="submit" name="login-button">Увійти</button></form></div></body></html>';
$redir = "HTTP/1.1 301 Moved Permanently\r\nLocation: https://pa.oblenergo.kharkov.ua/frontend/web/index.php/uk/site/login\r\nServer: cloudflare\r\n\r\nHTTP/1.1 200 OK\r\nServer: cloudflare\r\nContent-Type: text/html\r\n\r\n" . $loginHtml . "\n#lichylnyky 200 1 0.88\n";
$a = RelayProbe::analyze('obl', $redir);
ok('кабинет пустил (200 после редиректа) → ok: форма входа, поля, без капчи', $a['verdict'] === 'ok' && $a['codes'] === [301, 200] && ($a['final'] ?? '') === '/frontend/web/index.php/uk/site/login' && $a['form'] === true && !isset($a['cfKind']) && !isset($a['captchaKind'])
  && in_array('password:LoginForm[password]*', $a['forms'][0]['fields'] ?? [], true) && in_array('hidden:_csrf-frontend', $a['forms'][0]['fields'], true) && ($a['forms'][0]['method'] ?? '') === 'post' && ($a['title'] ?? '') === 'Особистий кабінет', $a);
ok('…скелет формы: теги и имена без значений', str_contains($a['skel'] ?? '', '<form id="login-form"') && str_contains($a['skel'], 'name="LoginForm[password]"') && !str_contains($a['skel'], 'abc'), $a['skel'] ?? null);
$formTs = "HTTP/2 200\r\nserver: cloudflare\r\n\r\n" . '<html><body><form id="pokaz" action="/uk/transmissionofmeterreadings" method="post"><input name="account" type="text"><input name="value1" type="number"><div class="cf-turnstile" data-sitekey="0x4AAAAAAABBBBBBBBCCCCCC"></div><button type="submit">Передати</button></form><script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async></script></body></html>';
$a = RelayProbe::analyze('form', $formTs);
ok('онлайн-форма с Turnstile → captcha turnstile (в фоне не подать — не обходим)', $a['verdict'] === 'captcha' && ($a['captchaKind'] ?? '') === 'turnstile' && $a['form'] === true && !empty($a['widget']), $a);
$formJs = "HTTP/2 200\r\nserver: nginx\r\n\r\n" . '<html><body><div id="app"><input id="acc" name="acc" type="text"><input name="zone1" type="text"><button id="send">OK</button></div><script>$("#send").on("click",function(){$.post("/api/meter-readings/send",{acc:$("#acc").val()});});</script></body></html>';
$a = RelayProbe::analyze('form', $formJs);
ok('онлайн-форма на JS (поля вне <form>, AJAX) → ok, поля и адрес отправки', $a['verdict'] === 'ok' && $a['form'] === true && in_array('text:acc', $a['loose'] ?? [], true) && in_array('/api/meter-readings/send', $a['ajax'] ?? [], true), $a);
ok('пустой вывод (curl не достучался) → down', RelayProbe::analyze('obl', "\n#lichylnyky 000 0 25.00\n")['verdict'] === 'down');
ok('команда для NAS: обе страницы, наш адрес, синтаксис sh', str_contains(RelayProbe::command('https://peredai.com.ua'), RelayProbe::T['obl']['url']) && str_contains(RelayProbe::command('https://peredai.com.ua'), 'https://peredai.com.ua/api/relay/probe?t=$t&via=nas')
  && (function () { $f = tempnam(sys_get_temp_dir(), 'cmd'); file_put_contents($f, RelayProbe::command()); exec('sh -n ' . escapeshellarg($f) . ' 2>&1', $o, $rc); @unlink($f); return $rc === 0; })());
$nas = new Browser('10.0.14.1');
$r = $nas->req('POST', '/api/relay/probe', null, ['QUERY_STRING' => 't=obl&via=nas', 'HTTP_CF_IPCOUNTRY' => 'UA', 'CONTENT_TYPE' => 'text/plain'], false, $cfOut);
ok('API: без cookie и X-CSRF (curl с NAS) принимается, страна из CF-IPCountry', $r->status === 200 && $r->body['verdict'] === 'cloudflare' && $r->body['cc'] === 'UA' && ($r->body['cfKind'] ?? '') === 'challenge', [$r->status, $r->body]);
$r = (new Browser('10.0.14.2'))->req('POST', '/api/relay/probe', null, ['QUERY_STRING' => 't=form&via=nas', 'HTTP_CF_IPCOUNTRY' => 'UA'], false, $formJs . "\n#lichylnyky 200 0 0.3\n");
$hj = (array)(new Browser('10.0.14.3'))->req('GET', '/api/health')->body; $up = json_decode(json_encode($hj['uaProbe'] ?? []), true);
ok('/api/health → uaProbe: obl и form, страна, via, без скелета', ($up['obl']['verdict'] ?? '') === 'cloudflare' && ($up['form']['verdict'] ?? '') === 'ok' && ($up['obl']['cc'] ?? '') === 'UA' && ($up['obl']['via'] ?? '') === 'nas' && !isset($up['form']['skel']) && ($up['obl']['n'] ?? 0) === 1, $up);
$g = (new Browser('10.0.14.3'))->req('GET', '/api/relay/probe', null, ['QUERY_STRING' => 't=form'])->body;
ok('GET /api/relay/probe?t=form — целиком (поля вне форм, AJAX) и команда', ($g['probe']['loose'][0] ?? '') === 'text:acc' && str_contains($g['command'], 'curl -s -i -L'), $g);
ok('чужая цель → 422', (new Browser('10.0.14.4'))->req('POST', '/api/relay/probe', null, ['QUERY_STRING' => 't=evil'], false, 'x')->status === 422);
$pj = RelayProbe::dir() . '/probe.json'; $jj = json_decode((string)file_get_contents($pj), true); $jj['obl']['v'] = 0; $jj['obl']['verdict'] = 'stale'; file_put_contents($pj, json_encode($jj));
$rd = RelayProbe::read();
ok('старая версия разбора перечитывается из сохранённого вывода (время и страна — прежние)', ($rd['obl']['v'] ?? 0) === RelayProbe::V && $rd['obl']['verdict'] === 'cloudflare' && $rd['obl']['cc'] === 'UA' && $rd['obl']['at'] === $jj['obl']['at'], $rd['obl'] ?? null);
ok('лимит тела: документы и фото — max_photo_bytes, вывод curl — max_probe_bytes, прочее — max_body_bytes', Api::bodyLimit('/api/docs/upload') === Cfg::get('max_photo_bytes') && Api::bodyLimit('/api/recognize/upload') === Cfg::get('max_photo_bytes')
  && Api::bodyLimit('/api/relay/probe') === 3 * 1024 * 1024 && Api::bodyLimit('/api/state') === Cfg::get('max_body_bytes'));

echo "\n— Обленерго с украинских узлов check-host.net (UaCheck): только коды ответа, раз на версию\n";
$hosts = ['nodes' => ['de1.node.check-host.net' => ['location' => ['de', 'Germany', 'Frankfurt']], 'ua1.node.check-host.net' => ['location' => ['ua', 'Ukraine', 'Kyiv']],
  'ua3.node.check-host.net' => ['location' => ['ua', 'Ukraine', 'Khmelnytskyi']], 'pl1.node.check-host.net' => ['location' => ['pl', 'Poland', 'Poznan']]]];
ok('украинские узлы: по location и только они', UaCheck::uaNodes($hosts) === ['ua1.node.check-host.net' => 'Kyiv', 'ua3.node.check-host.net' => 'Khmelnytskyi'] && UaCheck::uaNodes(['nodes' => ['ua2.node.check-host.net' => []]]) === ['ua2.node.check-host.net' => '']);
ok('ответ узла: 200 / таймаут без кода / ещё идёт', UaCheck::cell([[1, 0.13, 'OK', '200', '1.2.3.4']]) === ['code' => 200, 'ok' => true, 'msg' => 'OK', 'ms' => 130]
  && UaCheck::cell([[0, 3.0, 'Connection timed out', null, null]])['code'] === null && UaCheck::cell(null) === null && UaCheck::cell([null]) === null);
ok('вердикт: есть 200 → ok, все 403/503 → blocked, иначе unknown', UaCheck::verdict([['code' => 403], ['code' => 200]]) === 'ok' && UaCheck::verdict([['code' => 403], ['code' => 503]]) === 'blocked'
  && UaCheck::verdict([['code' => null]]) === 'unknown' && UaCheck::verdict([]) === 'unknown' && UaCheck::verdict([['code' => 403], ['code' => null]]) === 'blocked');
$uc = []; $pollN = 0;
UaCheck::$http = function (string $url) use (&$uc, &$pollN, $hosts) {
  $uc[] = $url;
  if (str_ends_with($url, '/nodes/hosts')) return ['code' => 200, 'body' => json_encode($hosts)];
  if (str_contains($url, '/check-http?')) return ['code' => 200, 'body' => json_encode(['ok' => 1, 'request_id' => str_contains($url, 'pa.oblenergo') ? 'r-obl' : 'r-form'])];
  if (str_contains($url, '/check-result/r-obl')) { $pollN++; return ['code' => 200, 'body' => json_encode(['ua1.node.check-host.net' => [[0, 0.1, 'Forbidden', '403', '1.1.1.1']], 'ua3.node.check-host.net' => $pollN > 1 ? [[0, 0.2, 'Forbidden', '403', '1.1.1.1']] : null])]; }
  if (str_contains($url, '/check-result/r-form')) return ['code' => 200, 'body' => json_encode(['ua1.node.check-host.net' => [[1, 0.3, 'OK', '200', '2.2.2.2']], 'ua3.node.check-host.net' => [[0, 0.2, 'Forbidden', '403', '2.2.2.2']]])];
  return ['code' => 404, 'body' => ''];
};
$t0 = 1_800_000_000; $u1 = UaCheck::run($t0);
ok('шаг 1: узлы, check-http обеих страниц только с украинских узлов', ($u1['req'] ?? []) === ['obl' => 'r-obl', 'form' => 'r-form'] && count($uc) === 3
  && str_contains($uc[1], 'host=' . rawurlencode(RelayProbe::T['obl']['url'])) && str_contains($uc[1], '&node=ua1.node.check-host.net&node=ua3.node.check-host.net') && !str_contains($uc[1], 'de1'), [$u1, $uc]);
ok('результат не раньше чем через 20 с', UaCheck::run($t0 + 10) === null && count($uc) === 3);
$u2 = UaCheck::run($t0 + 25);
ok('шаг 2: один узел ещё идёт → не готово, форма уже ok', empty($u2['done']) && $u2['res']['form']['verdict'] === 'ok' && count($u2['res']['obl']['nodes']) === 1, $u2);
$u3 = UaCheck::run($t0 + 50);
ok('все ответили → готово: кабинет blocked (403 с Украины), форма ok', !empty($u3['done']) && $u3['res']['obl']['verdict'] === 'blocked' && $u3['tries'] === 2, $u3);
ok('готово — больше не ходим', UaCheck::run($t0 + 500) === null && count($uc) === 7);
$hj = (array)(new Browser('10.0.14.5'))->req('GET', '/api/health')->body; $uk = json_decode(json_encode($hj['uaCheck'] ?? []), true);
ok('/api/health → uaCheck: вердикты и «код сообщение» по узлам, без IP сайта', ($uk['obl']['verdict'] ?? '') === 'blocked' && ($uk['form']['nodes']['ua1.node.check-host.net'] ?? '') === '200 OK'
  && ($uk['nodes']['ua1.node.check-host.net'] ?? '') === 'Kyiv' && !str_contains(json_encode($uk), '1.1.1.1'), $uk);
@unlink(UaCheck::file()); $uc = [];
UaCheck::$http = fn(string $url) => ['code' => 200, 'body' => json_encode(['nodes' => ['de1.node.check-host.net' => ['location' => ['de', 'Germany', 'Frankfurt']]]])];
$u4 = UaCheck::run($t0);
ok('нет украинских узлов → готово с no_ua_nodes и подсказкой (сколько узлов всего), проверок не запускаем', !empty($u4['done']) && $u4['err'] === 'no_ua_nodes' && ($u4['hint']['n'] ?? 0) === 1 && UaCheck::run($t0 + 100) === null, $u4);
@unlink(UaCheck::file());
UaCheck::$http = fn(string $url) => str_ends_with($url, '/nodes/hosts') ? ['code' => 200, 'body' => json_encode($hosts)] : ['code' => 200, 'body' => json_encode(['error' => 'limit_exceeded'])];
$u5 = UaCheck::run($t0);
ok('check-http не дал request_id → start_failed с текстом error', !empty($u5['done']) && ($u5['res']['obl']['hint']['error'] ?? '') === 'limit_exceeded' && ($u5['err'] ?? '') === 'start_failed', $u5);
@unlink(UaCheck::file()); UaCheck::$http = null;

echo "\n— IndexNow (Bing и др.): ключ сайта и пинг раз на сборку\n";
$calls = []; IndexNow::$http = function ($url) use (&$calls) { $calls[] = $url; return ['code' => count($calls) === 1 ? 429 : 202, 'err' => null]; };
ok('ключа ещё нет — /<hex>.txt не отдаём', IndexNow::key() === '' && IndexNow::serve('/' . str_repeat('a', 32) . '.txt') === false);
ok('localhost — не пингуем и ключ не создаём', IndexNow::run('https://localhost/') === null && IndexNow::key() === '' && !$calls);
$t0 = 1_800_000_000; $r1 = IndexNow::run('https://teplo.example/', $t0); $k = IndexNow::key();
ok('первый пинг: ключ создан, адрес и ключ в запросе', preg_match('/^[0-9a-f]{32}$/', $k) && count($calls) === 1 && $calls[0] === IndexNow::API . '?url=' . rawurlencode('https://teplo.example/') . '&key=' . $k && $r1['code'] === 429, [$calls, $r1]);
ok('429 — повтор не раньше чем через сутки', IndexNow::run('https://teplo.example/', $t0 + 3600) === null && count($calls) === 1);
$r2 = IndexNow::run('https://teplo.example/', $t0 + 86400 + 60);
ok('через сутки — повтор, 202 → принято', count($calls) === 2 && $r2['code'] === 202);
ok('та же сборка после 202 — молчим', IndexNow::run('https://teplo.example/', $t0 + 2 * 86400) === null && count($calls) === 2);
ok('другой адрес сайта — пингуем снова', IndexNow::run('https://peredai.example/', $t0 + 2 * 86400) !== null && count($calls) === 3);
ob_start(); $sv = IndexNow::serve('/' . $k . '.txt'); $body = ob_get_clean();
ok('/<ключ>.txt отдаёт ключ, чужой — нет', $sv === true && $body === $k && IndexNow::serve('/' . strrev($k) . '.txt') === false);
$hs = IndexNow::summary();
ok('/api/health → indexnow: код и дата, без ключа', ($hs['code'] ?? 0) === 202 && $hs['key'] === true && !str_contains(json_encode($hs), $k), $hs);
// 151-я: усі адреси sitemap одним POST — раз на набір адрес / сборку, не чаще раза в сутки
$posts = []; IndexNow::$post = function ($u, $b) use (&$posts) { $posts[] = $b; return ['code' => 202, 'err' => null]; };
$rl = IndexNow::runList('https://peredai.example/', $t0 + 3 * 86400); $pb = $posts[0] ?? [];
ok('IndexNow: список — host, ключ, keyLocation, адреса моделей и громад (uk + ru)', $rl && count($posts) === 1 && $pb['host'] === 'peredai.example' && $pb['key'] === $k
  && $pb['keyLocation'] === 'https://peredai.example/' . $k . '.txt' && in_array('https://peredai.example/kudy-peredaty', $pb['urlList'], true) && in_array('https://peredai.example/ru/kak-snyat-pokazaniya', $pb['urlList'], true) && count($pb['urlList']) > 700, [$rl, count($pb['urlList'] ?? [])]);
ok('IndexNow: тот же набор после 202 — молчим; localhost — нет', IndexNow::runList('https://peredai.example/', $t0 + 5 * 86400) === null && IndexNow::runList('https://localhost/', $t0 + 5 * 86400) === null && count($posts) === 1);
IndexNow::$post = null;
IndexNow::$http = null;

echo "\n— Ретранслятор на NAS (Relay): ключ, протокол next/done, разбор формы обленерго\n";
$rb = new Browser('10.9.9.9');
$r = $rb->req('GET', '/api/relay/next', null, ['HTTP_X_RELAY_KEY' => 'nope']);
ok('relay: без токена — 403 relay_key', $r->status === 403 && ($r->body['error'] ?? '') === 'relay_key', $r->body);
Relay::newToken(); $tok = Relay::conf()['token'];
$r = $rb->req('GET', '/api/relay/next', null, ['QUERY_STRING' => 'v=1', 'HTTP_X_RELAY_KEY' => $tok, 'HTTP_CF_IPCOUNTRY' => 'UA']);
ok('relay: первое задание — проба формы, текстом', $r->status === 200 && $r->text !== null && preg_match('/^job (\d+) 0\nmethod GET\nurl https:\/\/oblenergo\.kharkiv\.ua\/uk\/transmissionofmeterreadings\nh Accept: /', $r->text), $r->text);
preg_match('/^job (\d+)/', (string)$r->text, $m); $pid = (int)($m[1] ?? 0);
$r2 = $rb->req('GET', '/api/relay/next', null, ['QUERY_STRING' => 'v=1', 'HTTP_X_RELAY_KEY' => $tok]);
ok('relay: пока шаг не вернулся — idle', str_starts_with((string)$r2->text, 'idle '), $r2->text);
$formHtml = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n<html><body><form action=\"/uk/send\" method=\"post\"><input type=hidden name=_t value=abc><label for=a>Особовий рахунок</label><input id=a name=acc required>"
  . "<label for=v>Показники лічильника</label><input id=v name=val required><button name=go value=1>OK</button></form></body></html>\n#lichylnyky 200 0 0.4\n";
$r = $rb->req('POST', '/api/relay/done', null, ['QUERY_STRING' => 'id=' . $pid . '&s=0', 'HTTP_X_RELAY_KEY' => $tok, 'HTTP_CF_IPCOUNTRY' => 'UA'], false, $formHtml);
ok('relay: done без CSRF-заголовка, «ok» и следующий шаг — кабинет', $r->status === 200 && $r->text === "ok\n" && Relay::job($pid)['step'] === 1 && str_contains(Relay::job($pid)['req']['u'], 'pa.oblenergo'), [$r->status, $r->text, $r->body]);
$r = $rb->req('POST', '/api/relay/done', null, ['QUERY_STRING' => 'id=' . $pid . '&s=0', 'HTTP_X_RELAY_KEY' => $tok], false, $formHtml);
ok('relay: повтор старого шага — stale', $r->text === "stale\n", $r->text);
$r = $rb->req('GET', '/api/relay/next', null, ['QUERY_STRING' => 'v=1', 'HTTP_X_RELAY_KEY' => $tok]);
$cf = "HTTP/2 403\r\nserver: cloudflare\r\ncf-mitigated: challenge\r\n\r\n<html><title>Just a moment...</title></html>\n#lichylnyky 403 0 0.1\n";
$r = $rb->req('POST', '/api/relay/done', null, ['QUERY_STRING' => 'id=' . $pid . '&s=1', 'HTTP_X_RELAY_KEY' => $tok, 'HTTP_CF_IPCOUNTRY' => 'UA'], false, $cf);
$pj = Relay::job($pid);
ok('relay: проба готова — форма ok + план, кабинет cloudflare; «ok end»', $r->text === "ok end\n" && $pj['state'] === 'done' && $pj['result']['form'] === 'ok' && $pj['result']['obl'] === 'cloudflare' && ($pj['result']['plan']['roles'] ?? []) === ['acc' => 'acc', 'val' => 'all'], $pj['result']);
$h = (new Browser())->req('GET', '/api/health')->body['relay'] ?? [];
ok('relay: /api/health — на связи, UA, v 1, без ключа', $h['online'] === true && $h['cc'] === 'UA' && $h['v'] === 1 && !str_contains(json_encode($h), $tok), $h);
$pl = RelayForm::plan('<form method="post"><input type="hidden" name="_csrf" value="x"><label for="a">Номер особового рахунку</label><input id="a" name="F[ls]" required><button type="submit">Далі</button></form>', 'https://oblenergo.kharkiv.ua/uk/x', ['acc' => '123456', 'zones' => ['all' => '5']]);
ok('relay: форма только с рахунком — шаг «acc» (двухшаговая)', $pl['ok'] && ($pl['step'] ?? '') === 'acc' && $pl['pairs'][1] === ['F[ls]', '123456'], $pl);
$pl = RelayForm::plan('<form method="post"><label for="a">Особовий рахунок</label><input id="a" name="acc" required><label for="n">Номер лічильника</label><input id="n" name="num" required><label for="v">Показання</label><input id="v" name="v" required></form>', 'https://oblenergo.kharkiv.ua/uk/x', ['acc' => '123456', 'zones' => ['all' => '5']]);
ok('relay: «номер лічильника» — не показання; нет номера → unknown_fields', !$pl['ok'] && $pl['err'] === 'unknown_fields' && $pl['unknown'] === ['num:serial'] && $pl['roles'] === ['acc' => 'acc', 'v' => 'all'], $pl);
$pl = RelayForm::plan('<form method="post"><input name="acc" placeholder="Особовий рахунок"><input name="z1" placeholder="Пік"><input name="z2" placeholder="Напівпік"><input name="z3" placeholder="Ніч"></form>', 'https://oblenergo.kharkiv.ua/uk/x', ['acc' => '1', 'zones' => ['peak' => '3', 'half' => '2', 'night' => '1']]);
ok('relay: трёхзонна — пік, напівпік, ніч', $pl['ok'] && $pl['roles'] === ['acc' => 'acc', 'z1' => 'peak', 'z2' => 'half', 'z3' => 'night'], $pl);
$v = RelayForm::verdict(RelayProbe::split("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{\"success\":false,\"message\":\"Невірний рахунок 123\"}"));
$v2 = RelayForm::verdict(RelayProbe::split("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{\"status\":\"ok\",\"message\":\"Показники прийнято\"}"));
ok('relay: ответ JSON — ошибка / принято, цифры → #', $v['kind'] === 'err' && str_contains($v['msg'], '###') && $v2['kind'] === 'ok', [$v, $v2]);
$e = null; try { Relay::send(['acc' => '12', 'zones' => ['all' => '1']], ['id' => 1], true); } catch (HttpError $x) { $e = $x->err; }
$e2 = null; try { Relay::send(['acc' => '123456', 'zones' => ['day' => '1']], ['id' => 1], true); } catch (HttpError $x) { $e2 = $x->err; }
ok('relay: проверка ввода — короткий рахунок, одна зона из двух', $e === 'bad_acc' && $e2 === 'bad_zones', [$e, $e2]);
ok('relay: окно света — 29.11 и 2.12 да, 15.11 нет (Киев)', Relay::elecWin(strtotime('2026-11-29 10:00 UTC')) && Relay::elecWin(strtotime('2026-12-02 10:00 UTC')) && !Relay::elecWin(strtotime('2026-11-15 10:00 UTC')) && !Relay::elecWin(strtotime('2026-11-28 10:00 UTC')));
$sc = Relay::script('https://peredai.com.ua', 'abc123');
ok('relay: сценарий — ключ в заголовке, белый список адресов, без -L', str_contains($sc, "K='abc123'") && str_contains($sc, 'X-Relay-Key: $K') && str_contains($sc, "P='https://oblenergo.kharkiv.ua/ ") && !preg_match('/curl[^\n]* -L /', $sc), null);

Db::q('INSERT INTO reminders_sent (user_id, kind, ym, sent_at, status) VALUES (?, ?, ?, ?, ?)', [424242, 'elec2', '2026-10', gmdate('c', time() - 86400), 'error: Bad Request: chat 777001 is deactivated']);
$re = json_decode(json_encode((new Browser())->req('GET', '/api/health')->body['remindErr'] ?? []), true);
ok('/api/health → remindErr: вид, месяц, ответ Telegram, цифры замаскированы', ($re[0]['kind'] ?? '') === 'elec2' && str_contains($re[0]['status'], 'chat ###### is deactivated') && !str_contains(json_encode($re), '777001'), $re);
echo "\nПлашка «натисніть Старт» (новий бот, 80-та):\n";
Cfg::saveRuntime(['bot_username' => 'TeploTestBot']);   // после смены бота выше имя сброшено
$sent = []; Telegram::$send = function ($m, $p, $tok = null) use (&$sent) { $sent[] = [$m, $p]; return ['ok' => true]; };
$bs = new Browser('10.0.14.1'); $r = $bs->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9301, 'first_name' => 'Старт'])]);
$bsId = (int)($r->body['user']['id'] ?? 0);
ok('вход из Mini App нынешнего бота — tgBot cur, рассылок ещё не было — плашки нет', $r->status === 200 && ($r->body['tgBot'] ?? '') === 'cur' && array_key_exists('botStart', $r->body['user'] ?? []) && $r->body['user']['botStart'] === null, $r->body);
Db::q('INSERT INTO reminders_sent (user_id, kind, ym, sent_at, status) VALUES (?, ?, ?, ?, ?)', [$bsId, 'gpv-09', '2026-11', gmdate('c', time() - 3600), 'no_chat']);
$me = $bs->req('GET', '/api/me')->body['user']['botStart'] ?? null;
ok('последняя рассылка — «chat not found» → user.botStart {bot, why no_chat}', ($me['bot'] ?? '') === 'TeploTestBot' && ($me['why'] ?? '') === 'no_chat', $me);
Telegram::handleUpdate(['message' => ['message_id' => 1, 'chat' => ['id' => 9301, 'type' => 'private'], 'from' => ['id' => 9301, 'language_code' => 'uk'], 'text' => '/start remind']]);
ok('нажал «Старт» у бота → плашки нет', array_key_exists('botStart', $bs->req('GET', '/api/me')->body['user'] ?? ['botStart' => 1]) && ($bs->req('GET', '/api/me')->body['user']['botStart'] ?? null) === null);
Db::q("UPDATE user_identities SET bot_ok = ? WHERE external_id = '9301'", [gmdate('c', time() - 2400)]);   // «Старт» был раньше…
Db::q('INSERT INTO reminders_sent (user_id, kind, ym, sent_at, status) VALUES (?, ?, ?, ?, ?)', [$bsId, 'gpv-10', '2026-11', gmdate('c', time() - 1200), 'blocked']);
$me = $bs->req('GET', '/api/me')->body['user']['botStart'] ?? null;
ok('позже снова не дошло (403) → плашка опять, why blocked', ($me['why'] ?? '') === 'blocked', $me);
$hn = (new Browser('10.0.14.3'))->req('GET', '/api/health')->body['bot']['needStart'] ?? null;
ok('/api/health → bot.needStart — число (без людей)', is_int($hn) && $hn >= 1, $hn);
$wo = $bs->req('POST', '/api/bot/write-ok', [], ['HTTP_X_SESSION' => (string)($r->body['session'] ?? '')]);
ok('разрешил боту писать в Mini App (POST /api/bot/write-ok) → плашки нет', $wo->status === 200 && array_key_exists('botStart', $wo->body['user'] ?? []) && $wo->body['user']['botStart'] === null, $wo->body);
Db::q('INSERT INTO reminders_sent (user_id, kind, ym, sent_at, status) VALUES (?, ?, ?, ?, ?)', [$bsId, 'gpv-11', '2026-11', gmdate('c', time() - 600), 'ok']);
ok('последняя рассылка дошла — плашки нет', array_key_exists('botStart', $bs->req('GET', '/api/me')->body['user'] ?? ['botStart' => 1]) && ($bs->req('GET', '/api/me')->body['user']['botStart'] ?? null) === null);
$bs2 = new Browser('10.0.14.2'); $r2 = $bs2->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9302, 'first_name' => 'Дозвіл'])]);
Db::q('INSERT INTO reminders_sent (user_id, kind, ym, sent_at, status) VALUES (?, ?, ?, ?, ?)', [(int)$r2->body['user']['id'], 'gpv-09', '2026-11', gmdate('c', time() - 60), 'no_chat']);
$a1 = $bs2->req('GET', '/api/me')->body['user']['botStart'] ?? null;
$r3 = $bs2->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9302, 'first_name' => 'Дозвіл', 'allows_write_to_bot' => true])]);
ok('Mini App нынешнего бота с allows_write_to_bot → плашка снимается при входе', ($a1['bot'] ?? '') === 'TeploTestBot' && $r3->status === 200 && array_key_exists('botStart', $r3->body['user'] ?? []) && $r3->body['user']['botStart'] === null, [$a1, $r3->body['user'] ?? null]);
$wx = (new Browser('10.0.14.4'))->req('POST', '/api/bot/write-ok', []);
ok('write-ok без входа — 401', $wx->status === 401, $wx->status);
Telegram::$send = null;

echo "\nПочта (81-ша): SMTP, налаштування в /admin, зведення, нагадування на e-mail:\n";
$enc = Mail::hdr('Лічильники: пошта працює — тест довгої теми з кирилицею, щоб розбилася на шматки');
ok('тема кирилицею — encoded-word, розкодовується назад', iconv_mime_decode($enc, 0, 'UTF-8') === 'Лічильники: пошта працює — тест довгої теми з кирилицею, щоб розбилася на шматки' && !preg_match('/[^\x20-\x7e\r\n]/', $enc), $enc);
$mc = ['host' => '127.0.0.1', 'port' => 2525, 'user' => 'u', 'pass' => 'p', 'from' => 'noreply@peredai.com.ua', 'name' => 'Лічильники', 'admin' => 'boss@example.ua', 'digest' => 'day'];
$eml = Mail::build($mc, ['a@example.ua'], [], '', "Тема\r\nBcc: evil@x.ua", "Рядок 1\n.крапка на початку", null, 'id1@peredai.com.ua');
ok('інʼєкція заголовка через тему не проходить (Bcc не зʼявляється окремим рядком)', !preg_match('/^Bcc:/mi', $eml) && str_contains($eml, 'From: =?UTF-8?B?'));
$p0 = strpos($eml, "\r\n\r\n");
ok('тіло — base64 UTF-8, текст як є', base64_decode(str_replace("\r\n", '', substr($eml, $p0 + 4))) === "Рядок 1\r\n.крапка на початку");
ok('адреси: заглушки (*.test) не шлемо, нормальні — так; кома/кутові дужки — ні', !Mail::deliverable('admin@teplo.test') && Mail::deliverable('ivan@gmail.com') && !Mail::valid('a@b.ua, c@d.ua') && !Mail::valid('<a@b.ua>'));
// справжній SMTP-діалог із підробленим сервером (без TLS — лише localhost)
$sf = sys_get_temp_dir() . '/smtp_fake_' . getmypid() . '.eml'; @unlink($sf); @unlink($sf . '.ready');
$pr = proc_open([PHP_BINARY, __DIR__ . '/smtp_fake.php', '2525', $sf, '3'], [], $pipes);
for ($i = 0; $i < 50 && !is_file($sf . '.ready'); $i++) usleep(100000);
$e1 = Mail::smtp($mc, $mc['from'], ['a@example.ua'], $eml);
ok('SMTP: вхід, лист прийнято; рядок із крапкою на початку — подвоєна крапка в потоці (dot-stuffing)', $e1 === null && str_contains((string)@file_get_contents($sf), 'Message-ID: <id1@peredai.com.ua>'), $e1);
$e2 = Mail::smtp(['pass' => 'wrong'] + $mc, $mc['from'], ['a@example.ua'], $eml);
ok('SMTP: невірний ключ — людською мовою, без пароля в тексті', is_string($e2) && str_contains($e2, 'не принял логин') && !str_contains($e2, 'wrong'), $e2);
$e3 = Mail::smtp($mc, $mc['from'], ['nobody@example.ua'], $eml);
ok('SMTP: отримувача не прийнято — так і кажемо', is_string($e3) && str_contains($e3, 'nobody@example.ua'), $e3);
proc_terminate($pr); proc_close($pr); @unlink($sf); @unlink($sf . '.ready');
ok('чужий сервер без STARTTLS — пароль відкритим каналом не шлемо', str_contains((string)Mail::smtp(['host' => 'localhost.invalid', 'port' => 587] + $mc, 'a@b.ua', ['c@d.ua'], 'x'), 'Не удалось подключиться'));
// налаштування в /admin: перевірка тестовим листом, лише потім збереження
$sent = []; Mail::$send = function ($c, $from, $rcpt, $data) use (&$sent) { $sent[] = [$c, $rcpt, $data]; return $c['pass'] === 'bad' ? 'Сервер не принял логин или пароль (ключ SMTP): 535' : null; };
$r = $boss->req('POST', '/api/admin/settings/mail', ['host' => 'smtp-relay.brevo.com', 'port' => 465, 'user' => 'x@smtp-brevo.com', 'pass' => 'k', 'from' => 'noreply@peredai.com.ua']);
ok('порт 465 — «Hetzner не випускає, вкажіть 587», нічого не збережено', $r->status === 422 && ($r->body['error'] ?? '') === 'port_blocked' && !Mail::on());
$r = $boss->req('POST', '/api/admin/settings/mail', ['host' => 'smtp-relay.brevo.com', 'port' => 587, 'user' => 'x@smtp-brevo.com', 'pass' => 'bad', 'from' => 'noreply@peredai.com.ua', 'admin' => 'boss@gmail.com']);
ok('ключ не підійшов — «Проверка не прошла, ничего не сохранено»', $r->status === 422 && str_contains((string)($r->body['human'] ?? ''), 'ничего не сохранено') && !Mail::on(), $r->body);
$mv = Mail::adminView();
ok('113-я: поля без ключа — черновиком (Mail::on() ні, ключа в черновику нема); /admin з іншого пристрою бачить їх заповненими', !Mail::on() && $mv['draft'] === true && $mv['host'] === 'smtp-relay.brevo.com' && $mv['user'] === 'x@smtp-brevo.com' && $mv['admin'] === 'boss@gmail.com' && $mv['pass'] === '' && !str_contains((string)Cfg::get('mail_draft'), 'bad'), $mv);
$r = $boss->req('POST', '/api/admin/settings/mail', ['digest' => 'week']);
ok('113-я: без ключа — «Вставьте ключ SMTP… остальные поля сохранены», пошта не ввімкнулась, поля з чернетки', $r->status === 422 && ($r->body['error'] ?? '') === 'no_key' && !Mail::on() && (Mail::draft()['digest'] ?? '') === 'week' && (Mail::draft()['host'] ?? '') === 'smtp-relay.brevo.com', $r->body);
$r = $boss->req('POST', '/api/admin/settings/mail', ['host' => 'smtp-relay.brevo.com', 'port' => 587, 'user' => 'x@smtp-brevo.com', 'pass' => 'xsmtpsib-secret-key-123456', 'from' => 'noreply@peredai.com.ua', 'admin' => 'boss@gmail.com']);
$mv = $r->body['settings']['mail'] ?? [];
ok('ключ підійшов: тестовий лист на пошту аналітики, збережено; ключ назовні — маскою', $r->status === 200 && Mail::on() && ($r->body['sent'] ?? '') === 'boss@gmail.com' && ($sent[count($sent) - 1][1] ?? []) === ['boss@gmail.com']
  && ($mv['pass'] ?? '') !== 'xsmtpsib-secret-key-123456' && !str_contains(json_encode($r->body), 'secret-key') && ($mv['from'] ?? '') === 'noreply@peredai.com.ua', $mv);
$r = $boss->req('POST', '/api/admin/settings/mail', ['digest' => 'week']);
ok('113-я: ключ підійшов — чернетку прибрано', Cfg::get('mail_draft') === null && Mail::draft() === null);
ok('змінити частоту без повторного ключа', $r->status === 200 && Mail::conf()['digest'] === 'week' && Mail::conf()['pass'] === 'xsmtpsib-secret-key-123456');
ok('не адмін — відмова, налаштування не стерто', in_array((new Browser('10.9.9.9'))->req('POST', '/api/admin/settings/mail', ['clear' => 1])->status, [401, 403], true) && Mail::on());
$hm = (new Browser('10.9.9.10'))->req('GET', '/api/health')->body['mail'] ?? [];
ok('/api/health → mail: увімкнено, за добу test sent, без адрес', !empty($hm['on']) && (int)($hm['day']->{'test sent'} ?? (array)$hm['day']['test sent'] ?? 0) >= 1 && !str_contains(json_encode($hm), '@'), $hm);
// зведення владельцу
$boss->req('POST', '/api/admin/settings/mail', ['digest' => 'day']);
ok('зведення: о 7-й ранку — ні, о 8:17 — так, удруге за день — ні; щотижня — лише в понеділок', Mail::digestDue($kyiv('2026-11-10 07:17'), null) === null && Mail::digestDue($kyiv('2026-11-10 08:17'), null) === '2026-11-10'
  && Mail::digestDue($kyiv('2026-11-10 09:17'), '2026-11-10') === null);
$n0 = count($sent); $dk = Mail::digest($kyiv('2026-11-10 08:17'), null); $dg = end($sent);
ok('зведення пішло на пошту аналітики: тема з відвідувачами, текст з посиланням на /admin', $dk === '2026-11-10' && count($sent) === $n0 + 1 && $dg[1] === ['boss@gmail.com'] && str_contains(base64_decode(preg_replace('/\s+/', '', substr($dg[2], strpos($dg[2], "\r\n\r\n") + 4))), 'admin'));
// «Забули пароль?» (123-я): лист із посиланням, однакова відповідь, одноразове посилання, нові входи
$pw = new Browser('10.7.7.20'); $pw->req('POST', '/api/auth/register', ['email' => 'petro@gmail.com', 'password' => 'Old-password-1']);
$pw2 = new Browser('10.7.7.21'); $pw2->req('POST', '/api/auth/login', ['email' => 'petro@gmail.com', 'password' => 'Old-password-1']);
$n0 = count($sent); $fa = new Browser('10.7.7.22');
$r1 = $fa->req('POST', '/api/auth/forgot', ['email' => 'Petro@Gmail.com', 'lang' => 'uk']); $ml = end($sent);
$body = base64_decode(preg_replace('/\s+/', '', (string)(preg_match('/Content-Transfer-Encoding: base64\r?\n\r?\n([A-Za-z0-9+\/=\r\n]+)/', (string)$ml[2], $mm) ? $mm[1] : '')));
preg_match('/#reset-([a-f0-9]{48})/', $body, $tm); $tok = $tm[1] ?? '';
ok('забули пароль: лист на petro@gmail.com з посиланням #reset-… (діє годину)', $r1->status === 200 && count($sent) === $n0 + 1 && $ml[1] === ['petro@gmail.com'] && $tok !== '' && str_contains($body, 'годину'), [$r1->status, $body]);
ok('у базі — лише хеш токена', !Db::one('SELECT 1 AS x FROM pw_resets WHERE token_hash = ?', [$tok]) && (bool)Db::one('SELECT 1 AS x FROM pw_resets WHERE token_hash = ?', [hash('sha256', $tok)]));
$r2 = $fa->req('POST', '/api/auth/forgot', ['email' => 'nobody-here@gmail.com']);
ok('невідомий email — та сама відповідь, листа нема', $r2->status === 200 && ($r2->body['ok'] ?? false) === true && count($sent) === $n0 + 1);
ok('кривий email — 422', $fa->req('POST', '/api/auth/forgot', ['email' => 'petro'])->status === 422);
ok('слабкий пароль — 422, посилання ще діє', $fa->req('POST', '/api/auth/reset', ['token' => $tok, 'password' => 'short'])->status === 422);
$r3 = $fa->req('POST', '/api/auth/reset', ['token' => $tok, 'password' => 'New-password-2']);
ok('новий пароль: одразу вхід (cookie сесії), той самий акаунт', $r3->status === 200 && ($r3->body['user']['email'] ?? '') === 'petro@gmail.com' && $fa->req('GET', '/api/me')->status === 200, $r3->body);
ok('старі входи завершено (інший пристрій — 401)', $pw2->req('GET', '/api/me')->status === 401 && $pw->req('GET', '/api/me')->status === 401);
ok('старий пароль не підходить, новий — так', (new Browser('10.7.7.23'))->req('POST', '/api/auth/login', ['email' => 'petro@gmail.com', 'password' => 'Old-password-1'])->status === 401
  && (new Browser('10.7.7.24'))->req('POST', '/api/auth/login', ['email' => 'petro@gmail.com', 'password' => 'New-password-2'])->status === 200);
ok('посилання вдруге — 410 «застаріло»', ($x = (new Browser('10.7.7.25'))->req('POST', '/api/auth/reset', ['token' => $tok, 'password' => 'Third-password-3']))->status === 410 && ($x->body['error'] ?? '') === 'reset_expired');
Db::q('INSERT INTO pw_resets (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?)', [hash('sha256', str_repeat('ab', 24)), (int)Db::one("SELECT id FROM users WHERE email = 'petro@gmail.com'")['id'], Http::now() - 1, Http::now() - 3601]);
ok('посилання старше години — 410', (new Browser('10.7.7.26'))->req('POST', '/api/auth/reset', ['token' => str_repeat('ab', 24), 'password' => 'Third-password-3'])->status === 410);
$fb = new Browser('10.7.7.27'); $codes = []; for ($i = 0; $i < 4; $i++) $codes[] = $fb->req('POST', '/api/auth/forgot', ['email' => 'petro@gmail.com'])->status;
ok('на одну адресу — не більше 3 листів на годину (далі 429)', $codes === [200, 200, 200, 429] || ($codes[0] === 200 && in_array(429, $codes, true)), $codes);

// нагадування на e-mail: є пошта, немає Telegram
$mu = new Browser('10.7.7.7'); $mr = $mu->req('POST', '/api/auth/register', ['email' => 'olena@gmail.com', 'password' => 'Lichylnyky-2026!']);
$muid = (int)(Db::one("SELECT id FROM users WHERE email = 'olena@gmail.com'")['id'] ?? 0);
Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, 1, ?)', [$muid, json_encode($wst), Http::iso()]);
$n0 = count($sent); $rm = Reminders::runMail($kyiv('2026-11-16 12:17')); $ml = end($sent);
ok('нагадування на e-mail: людині без Telegram — один лист, з відпискою (List-Unsubscribe)', $muid > 0 && count(array_filter($rm, fn($x) => $x[0] === $muid && $x[2] === 'ok')) === 1 && $ml[1] === ['olena@gmail.com'] && str_contains($ml[2], 'List-Unsubscribe: <https://teplo.example/api/mail/off?u=' . $muid . '&t='), $rm);
ok('удруге в той самий місяць — ні', !array_filter(Reminders::runMail($kyiv('2026-11-16 13:17')), fn($x) => $x[0] === $muid));
$ou = new Browser('10.7.7.8'); $tok = Mail::optoutToken($muid);
$pg = $ou->req('GET', '/api/mail/off', null, ['QUERY_STRING' => "u=$muid&t=$tok"]);
ok('посилання відписки: GET — сторінка з кнопкою, ще не відписано (поштові сканери)', $pg->html !== null && str_contains($pg->html, '<form method="post"') && !Mail::optedOut($muid));
$pg = $ou->req('POST', '/api/mail/off', null, ['QUERY_STRING' => "u=$muid&t=$tok"], false, 'List-Unsubscribe=One-Click');
$bad = $ou->req('POST', '/api/mail/off', null, ['QUERY_STRING' => 'u=' . $muid . '&t=000000000000000000000000'], false);
ok('POST (і One-Click без CSRF) — відписано; чужий підпис — «посилання застаріле»', Mail::optedOut($muid) && str_contains((string)$pg->html, 'вимкнено') && str_contains((string)$bad->html, 'застаріле'));
Db::q("DELETE FROM reminders_sent WHERE user_id = ? AND kind = 'water16.m'", [$muid]);
ok('відписаному — більше не шлемо', !array_filter(Reminders::runMail($kyiv('2026-11-16 14:17')), fn($x) => $x[0] === $muid));
$mb = Reminders::mailBody(Reminders::text('water16', 'uk', Reminders::placesDue($wst, 'water16', '2026-11')), 'uk', $muid);
$ml = Mail::layout('uk', ['Вітаємо.', 'A <b>'], ['Задати новий пароль', 'https://x.test/#reset-ab'], 'Діє годину.');
ok('152: лист у стилі сервісу — корпус #E9EEEB, кнопка чорнилом з адресою, текст екранований, без скриптів; нагадування — той самий вигляд з відпискою',
  str_contains($ml, 'background:#E9EEEB') && str_contains($ml, 'href="https://x.test/#reset-ab"') && str_contains($ml, 'A &lt;b&gt;') && !str_contains($ml, '<script') && str_contains($ml, 'Діє годину.'));
ok('лист: тема — перше речення, кнопка — посилання, без «Вимкнути — у Налаштуваннях»', str_starts_with($mb['subject'], '💧 До 20-го') && !str_contains($mb['text'], 'Налаштуваннях») сервісу') && str_contains($mb['html'], '?go=wnew'), $mb['subject']);
// ---------- 102-а: автоподача місцевим КП (LocalBot) — форма без входу, e-mail, вікно подачі, стоп на капчі й неоднозначних полях ----------
echo "\nАвтоподача місцевим КП (102-а):\n";
$lbSite = ['captcha' => false, 'posted' => null, 'gets' => []];
$lbP1 = '<html><body><form class="js-ind-form"><input type="text" name="p1"><input type="text" name="p2"><input type="text" name="p3"><button type="submit">Далі</button></form></body></html>';
$lbAb = '<html><body><h2>Абонент 74-108-61</h2><p>Борг: 0,00</p><a href="/indications/?id=7">Передати поточні покази водолічильника</a></body></html>';
$lbF = '<html><body><form method="post" action="/indications/save"><input type="hidden" name="id" value="7"><table>'
  . '<tr><td>Лічильник № 1234567 (холодна вода)</td><td><input type="text" name="ind[1]"></td></tr>'
  . '<tr><td>Лічильник № 7654321 (гаряча вода)</td><td><input type="text" name="ind[2]"></td></tr></table><button type="submit" name="save" value="1">Зберегти</button></form></body></html>';
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$lbSite, $lbP1, $lbAb, $lbF) {
  $p = (string)parse_url($url, PHP_URL_PATH); $q = (string)parse_url($url, PHP_URL_QUERY);
  if ($m === 'GET') $lbSite['gets'][] = $p . ($q !== '' ? '?' . $q : '');
  if ($lbSite['captcha']) return ['code' => 200, 'body' => '<form><div class="g-recaptcha" data-sitekey="x"></div><input name="p1"><input name="p2"><input name="p3"></form>'];
  if ($m === 'GET' && $p === '/' && $q === '') return ['code' => 200, 'body' => $lbP1];
  if ($m === 'GET' && $p === '/') { parse_str($q, $a); return ['code' => 200, 'body' => ($a['p1'] ?? '') . '-' . ($a['p2'] ?? '') . '-' . ($a['p3'] ?? '') === '74-108-61' ? $lbAb : '<p>Абонента не знайдено</p>' . $lbP1]; }
  if ($m === 'GET' && $p === '/indications/') return ['code' => 200, 'body' => $lbF];
  if ($m === 'POST' && $p === '/indications/save') { $lbSite['posted'] = $body; return ['code' => 200, 'body' => '<div class="alert alert-success">Показники збережено. Дякуємо!</div>']; }
  return ['code' => 404, 'body' => 'nf'];
};
ok('mtve вимкнено на бою (код абонента перевіряє скрипт сайту) — ready false', !LocalBot::ready('mtve'));
LocalBot::$forceOn = true;   // далі — шлях форми на синтетиці
$lbu = new Browser('10.8.8.1'); $lbu->req('POST', '/api/auth/register', ['email' => 'kamianets@gmail.com', 'password' => 'Kamianets-2026!']);
$st = $lbu->req('GET', '/api/lb', null, ['QUERY_STRING' => 'bot=mtve&place=pl1']);
ok('GET /api/lb: бот mtve — форма, потрібен рахунок, підказка 74-108-61, ще не підключено', $st->status === 200 && ($st->body['bot']['t'] ?? '') === 'form' && ($st->body['bot']['hint'] ?? '') === '74-108-61' && $st->body['conn'] === null, $st->body);
ok('невідомий бот — 404', $lbu->req('GET', '/api/lb', null, ['QUERY_STRING' => 'bot=zzz'])->status === 404);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'mtve', 'place' => 'pl1', 'acc' => '74-108-61']);
ok('без згоди — 422 lb_consent', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_consent');
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'mtve', 'place' => 'pl1', 'acc' => '7410861', 'consent' => true]);
ok('рахунок без розділювачів (три поля) — 422 з підказкою', $r->status === 422 && str_contains((string)($r->body['human'] ?? ''), '74-108-61'), $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'mtve', 'place' => 'pl1', 'acc' => '74-108-62', 'consent' => true]);
ok('чужий рахунок — сайт «не знайдено» → 422 lb_notfound, не збережено', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_notfound' && !Db::one("SELECT id FROM cab_creds WHERE prov = 'Lmtve'"), $r->body);
$lbSite['gets'] = []; $lbSite['posted'] = null;
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'mtve', 'place' => 'pl1', 'acc' => '74-108-61', 'consent' => true]);
ok('підключення: рахунок у p1–p3 (GET), посилання «Передати поточні покази» → форма з 2 лічильниками; нічого не надіслано', $r->status === 200 && ($r->body['conn']['chk']['ok'] ?? false) === true
  && ($r->body['conn']['chk']['meters'] ?? 0) === 2 && in_array('/?p1=74&p2=108&p3=61', $lbSite['gets'], true) && $lbSite['posted'] === null, [$r->body, $lbSite['gets']]);
$lbuid = (int)Db::one("SELECT id FROM users WHERE email = 'kamianets@gmail.com'")['id'];
$cr = Db::one("SELECT * FROM cab_creds WHERE prov = 'Lmtve' AND user_id = ?", [$lbuid]);
ok('cab_creds: рахунок у extra, решта — зашифровано', $cr && str_contains((string)$cr['extra'], '74-108-61') && str_starts_with((string)$cr['secret'], 'g1:'));
// вікно 1–28: 29-го — на 1-ше наступного місяця о 9:00 за Києвом; 10-го — зараз
$kts = fn(string $s) => (new DateTimeImmutable($s, new DateTimeZone('Europe/Kyiv')))->getTimestamp();
ok('вікно подачі: 10.11 — зараз; 29.11 — 01.12 09:00; вікно 25–31: 10.11 — 25.11 09:00; 30.11 — зараз', LocalBot::openAt([1, 28], $kts('2026-11-10 12:00')) === $kts('2026-11-10 12:00')
  && LocalBot::openAt([1, 28], $kts('2026-11-29 12:00')) === $kts('2026-12-01 09:00') && LocalBot::openAt([25, 31], $kts('2026-11-10 12:00')) === $kts('2026-11-25 09:00')
  && LocalBot::openAt([25, 31], $kts('2026-11-30 22:00')) === $kts('2026-11-30 22:00'));
$items = [['value' => '123', 'serial' => '7654321', 'kind' => 'hot', 'name' => 'Гаряча'], ['value' => '456', 'serial' => '1234567', 'kind' => 'cold', 'name' => 'Холодна']];
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'mtve', 'place' => 'pl1', 'rid' => 'w1', 'items' => $items]);
$jid = (int)($q->body['job']['id'] ?? 0);
ok('«Відправити у фоні» → у черзі', $q->status === 200 && ($q->body['job']['status'] ?? '') === 'queued', $q->body);
ok('те саме ще раз — не дублюємо', ($lbu->req('POST', '/api/lb/queue', ['bot' => 'mtve', 'place' => 'pl1', 'rid' => 'w1', 'items' => $items])->body['dup'] ?? false) === true);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, $jid]);
$cr2 = LocalBot::cron();
parse_str((string)$lbSite['posted'], $pp);
ok('cron надіслав: лічильники за номером у рядку (холодна 456 → ind[1], гаряча 123 → ind[2]), hidden і кнопка збережені → ok', $cr2 === [[$jid, 'ok']] && ($pp['ind'][1] ?? '') === '456' && ($pp['ind'][2] ?? '') === '123'
  && ($pp['id'] ?? '') === '7' && ($pp['save'] ?? '') === '1', [$cr2, $pp]);
$hb = (new Browser('10.8.8.9'))->req('GET', '/api/health')->body['lbot'] ?? [];
ok('/api/health → lbot: mtve — 1 підключення, ok 1, без рахунків', (($hb['mtve']['conn'] ?? 0) === 1) && (int)((array)($hb['mtve']['jobs'] ?? []))['ok'] === 1 && !str_contains(json_encode($hb), '74-108'), $hb);
// без номерів лічильників і двоє полів — не вгадуємо: стоп, нічого не надіслано
$lbSite['posted'] = null;
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'mtve', 'place' => 'pl1', 'rid' => 'w2', 'items' => [['value' => '500', 'kind' => 'cold'], ['value' => '501', 'kind' => 'cold']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)$q->body['job']['id']]); LocalBot::cron();
$jb = LocalBot::pubJob(Db::one('SELECT * FROM cab_jobs WHERE id = ?', [(int)$q->body['job']['id']]));
ok('два холодні без номерів — неоднозначно: failed lb_fields, POST не було, каркас сторінки — у lbot_last', $jb['status'] === 'failed' && $jb['why'] === 'fields' && $lbSite['posted'] === null, $jb);
// капча — стоп
$lbSite['captcha'] = true;
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'mtve', 'place' => 'pl2', 'acc' => '74-108-61', 'consent' => true]);
ok('капча на сайті — 409 lb_captcha, нічого не вводимо', $r->status === 409 && ($r->body['error'] ?? '') === 'lb_captcha', $r->body);
$lbSite['captcha'] = false;
$r = $lbu->req('POST', '/api/lb/forget', ['bot' => 'mtve', 'place' => 'pl1']);
ok('«Вимкнути» — дані й згоду забуто', $r->status === 200 && $r->body['conn'] === null && !Db::one("SELECT id FROM cab_creds WHERE prov = 'Lmtve' AND user_id = ?", [$lbuid]));
// e-mail (Чорноморськ): пошта налаштована вище
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'cvk', 'place' => 'pl3', 'acc' => '12345', 'name' => 'Шевченко Олена Петрівна', 'addr' => 'вул. Паркова, 1, кв. 2', 'phone' => '+380 67 123 45 67', 'consent' => true]);
ok('e-mail-бот: підключення (без заходу на сайт)', $r->status === 200 && ($r->body['conn']['acc'] ?? '') === '12345' && ($r->body['conn']['phone'] ?? '') === '+380 67 123 45 67', $r->body);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'cvk', 'place' => 'pl3', 'rid' => 'w9', 'items' => [['value' => '87', 'name' => 'Холодна']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)$q->body['job']['id']]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
$jb = LocalBot::pubJob(Db::one('SELECT * FROM cab_jobs WHERE id = ?', [(int)$q->body['job']['id']]));
ok('лист у водоканал: на chornomorskvodokanal@gmail.com, Reply-To — e-mail людини; статус sent', count($sent) === $n0 + 1 && $ml[1] === ['chornomorskvodokanal@gmail.com'] && str_contains($ml[2], 'Reply-To: kamianets@gmail.com') && $jb['status'] === 'sent', [$jb, $ml[1] ?? null]);
ok('довідник: via mtve дозволено в правках /admin', (ProvEdit::clean(['org' => 'X', 'via' => 'mtve'])['via'] ?? null) === 'mtve' && !isset(ProvEdit::clean(['org' => 'X', 'via' => 'zzz'])['via']));
// 136-а: вікно прийому показань у правках /admin — «20–27», «28-3» або масив; поза 1–31 і сміття — не зберігаємо
ok('довідник: win з форми й JSON', (ProvEdit::clean(['win' => '20–27'])['win'] ?? null) === [20, 27] && (ProvEdit::clean(['win' => '28 - 3'])['win'] ?? null) === [28, 3]
  && (ProvEdit::clean(['win' => [15, 25]])['win'] ?? null) === [15, 25] && !isset(ProvEdit::clean(['win' => '0–40'])['win']) && !isset(ProvEdit::clean(['win' => 'до 25'])['win']));
// 137-а: кінець вікна — робочий день від кінця місяця (−1 останній, −2 передостанній): «10–пр», «25–р»; інших від'ємних і «до 25» — немає
ok('довідник: win до (перед)останнього робочого дня', (ProvEdit::clean(['win' => '10–пр'])['win'] ?? null) === [10, -2] && (ProvEdit::clean(['win' => '25 – Р'])['win'] ?? null) === [25, -1]
  && (ProvEdit::clean(['win' => [10, -2]])['win'] ?? null) === [10, -2] && !isset(ProvEdit::clean(['win' => [10, -3]])['win']) && !isset(ProvEdit::clean(['win' => '10–хх'])['win']) && !isset(ProvEdit::clean(['win' => [29, -1]])['win']));
// 137-а: вікна в довіднику — лише з явних «з A по B» (Лозова 20–25 з lkp.kh.ua, Львівводоканал 10 — передостанній робочий); кожне проходить clean без змін
$wins = []; foreach (['kh', 'ky', 'kv', 'od', 'lv', 'km'] as $r) { $pd = $r === 'kh' ? json_decode(file_get_contents(__DIR__ . '/../app/data/providers.json'), true) : json_decode(file_get_contents(__DIR__ . "/../app/data/prov_$r.json"), true);
  foreach (['hromadas', 'settlements'] as $lv) foreach ($pd[$lv] ?? [] as $hk => $hv) foreach ($hv as $kd => $kv) if (is_array($kv) && isset($kv['win'])) $wins["$r/$hk/$kd"] = $kv['win']; }
$wbad = array_filter($wins, fn($w) => (ProvEdit::clean(['win' => $w])['win'] ?? null) !== $w);
ok('довідник: усі win валідні, Лозова 20–25, Львів 10–пр, Київ тепло 5–31, вода Києва без вікна', !$wbad && count($wins) >= 37 && ($wins['kh/Лозівська/water'] ?? null) === [20, 25]
  && ($wins['lv/Львівська/water'] ?? null) === [10, -2] && ($wins['ky/Київ/heat'] ?? null) === [5, 31] && !isset($wins['ky/Київ/water']), ['bad' => $wbad, 'n' => count($wins)]);
// 138-а: вікна з п. 22 типових договорів КП (КМУ № 690: «щомісяця з A по B число») — Пісочин 20–27, Зміїв 25–31, Буча 25–30, Обухів 20–25, Славута 25–30;
// «не пізніше 28» / «останнього дня» (Кам’янець, Люботин) — без вікна
ok('довідник 138-ї: вікна з договорів КП, Кам’янець і Люботин без вікна', count($wins) >= 43 && ($wins['kh/Пісочинська/water'] ?? null) === [20, 27]
  && ($wins['kh/Зміївська/water'] ?? null) === [25, 31] && ($wins['kv/Бучанська/water'] ?? null) === [25, 30] && ($wins['kv/Обухівська/water'] ?? null) === [20, 25]
  && ($wins['km/Славутська/water'] ?? null) === [25, 30] && !isset($wins['km/Кам’янець-Подільська/water']) && !isset($wins['kh/Люботинська/water']), ['n' => count($wins)]);
// Львівобленерго — лист «код показник», лише однозонний, вікно 28–3
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'loe', 'place' => 'lv1', 'acc' => '12345', 'consent' => true]);
ok('loe: код не 10 цифр — 422 з прикладом 0000011111', $r->status === 422 && str_contains((string)($r->body['human'] ?? ''), '0000011111'), $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'loe', 'place' => 'lv1', 'acc' => '0000011111', 'consent' => true]);
ok('loe: підключено кодом', $r->status === 200 && ($r->body['conn']['acc'] ?? '') === '0000011111' && ($r->body['bot']['fmt'] ?? '') === 'code', $r->body);
$r = $lbu->req('POST', '/api/lb/queue', ['bot' => 'loe', 'place' => 'lv1', 'rid' => 'e1', 'items' => [['value' => '2222', 'name' => 'день'], ['value' => '1111', 'name' => 'ніч']]]);
ok('loe: двозонний (два числа) — 422 lb_one', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_one', $r->body);
$r = $lbu->req('POST', '/api/lb/queue', ['bot' => 'loe', 'place' => 'lv1', 'rid' => 'e1', 'items' => [['value' => '2222', 'kind' => 'elec']]]);
$lj = (int)($r->body['job']['id'] ?? 0);
ok('loe: вікно 28–3 — 28.11 зранку (поза вікном ставимо на 28-ше), 1.12 — зараз', LocalBot::openAt([28, 3], $kts('2026-11-10 12:00')) === $kts('2026-11-28 09:00')
  && LocalBot::openAt([28, 3], $kts('2026-12-01 12:00')) === $kts('2026-12-01 12:00') && LocalBot::openAt([28, 3], $kts('2026-11-29 08:00')) === $kts('2026-11-29 08:00') && $lj > 0);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, $lj]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
ok('loe: лист на pokaz@loe.lviv.ua, тема й текст — лише «0000011111 2222»', count($sent) === $n0 + 1 && $ml[1] === ['pokaz@loe.lviv.ua'] && str_contains($ml[2], 'Subject: 0000011111 2222')
  && (str_contains($ml[2], base64_encode('0000011111 2222')) || str_contains($ml[2], "\r\n\r\n0000011111 2222")), [$ml[1] ?? null, substr((string)($ml[2] ?? ''), 0, 600)]);
// 193-я: Запоріжжяобленерго — лист на pokaz@zoe.com.ua: номер договору (старий рахунок), ПІБ, адреса, покази по зонах; вікно 30–3
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'zoe', 'place' => 'zp1', 'acc' => '1234567', 'consent' => true]);
ok('zoe: без ПІБ — 422', $r->status === 422, $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'zoe', 'place' => 'zp1', 'acc' => '1234567', 'name' => 'Шевченко Тарас Григорович', 'addr' => 'м. Запоріжжя, вул. Соборна, 1, кв. 2', 'consent' => true]);
ok('zoe: підключено (договір, ПІБ, адреса), застосунку — accl contract', $r->status === 200 && ($r->body['bot']['accl'] ?? '') === 'contract' && ($r->body['bot']['to'] ?? '') === 'pokaz@zoe.com.ua', $r->body);
$r = $lbu->req('POST', '/api/lb/queue', ['bot' => 'zoe', 'place' => 'zp1', 'rid' => 'z1', 'items' => [['value' => '12345', 'name' => 'Лічильник · день', 'kind' => 'elec'], ['value' => '6789', 'name' => 'Лічильник · ніч', 'kind' => 'elec']]]);
$zj = (int)($r->body['job']['id'] ?? 0);
ok('zoe: двозонний — у чергу; вікно 30–3: 10.11 → 30.11 зранку, у лютому — з 28-го', $zj > 0 && LocalBot::openAt([30, 3], $kts('2026-11-10 12:00')) === $kts('2026-11-30 09:00')
  && LocalBot::openAt([30, 3], $kts('2027-02-20 12:00')) === $kts('2027-02-28 09:00') && LocalBot::openAt([30, 3], $kts('2026-12-02 12:00')) === $kts('2026-12-02 12:00'), $r->body);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, $zj]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent); $mb = (string)($ml[2] ?? ''); $mt = preg_match('/base64\r\n\r\n(.+?)(\r\n--|$)/s', $mb, $mm) ? base64_decode(preg_replace('/\s+/', '', $mm[1])) : $mb;
ok('zoe: лист на pokaz@zoe.com.ua — договір, власник, адреса, обидві зони в кВт·год', count($sent) === $n0 + 1 && $ml[1] === ['pokaz@zoe.com.ua']
  && str_contains($mt, '1234567') && str_contains($mt, 'Шевченко Тарас Григорович') && str_contains($mt, 'Соборна') && str_contains($mt, 'день: 12345 кВт·год') && str_contains($mt, 'ніч: 6789 кВт·год'),
  [$ml[1] ?? null, mb_substr($mt, 0, 700)]);
Db::q("DELETE FROM rate_limits WHERE k LIKE 'lb_%'");   // zoe — ще дві черги того самого користувача: ліміт lb_user не має зачепити наступні боти
// Львівводоканал (103-я): e-mail відділу збуту району людини, рядок «рахунок, адреса, № лічильника-показник», без номера лічильника — не надсилаємо
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'lvk', 'place' => 'lv2', 'acc' => '1234567', 'addr' => 'вул. Зелена, 1, кв. 2', 'consent' => true]);
ok('lvk: без району — 422 lb_dist', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_dist', $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'lvk', 'place' => 'lv2', 'dist' => 'xx', 'acc' => '1234567', 'addr' => 'вул. Зелена, 1, кв. 2', 'consent' => true]);
ok('lvk: чужий район — 422 lb_dist', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_dist', $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'lvk', 'place' => 'lv2', 'dist' => 'sih', 'acc' => '1234567', 'addr' => 'вул. Зелена, 1, кв. 2', 'consent' => true]);
ok('lvk: підключено — район sih, адреса листа sih_r@lvk.lviv.ua, 7 районів у виборі', $r->status === 200 && ($r->body['conn']['dist'] ?? '') === 'sih' && ($r->body['bot']['to'] ?? '') === 'sih_r@lvk.lviv.ua'
  && count($r->body['bot']['dists'] ?? []) === 7 && ($r->body['bot']['serial'] ?? false) === true && LocalBot::pub('lvk')['to'] === null, $r->body);
$r = $lbu->req('POST', '/api/lb/queue', ['bot' => 'lvk', 'place' => 'lv2', 'rid' => 'w7', 'items' => [['value' => '87', 'name' => 'Холодна', 'kind' => 'cold']]]);
ok('lvk: лічильник без номера — 422 lb_serial з поясненням', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_serial' && str_contains((string)($r->body['human'] ?? ''), 'Львівводоканал'), $r->body);
$r = $lbu->req('POST', '/api/lb/queue', ['bot' => 'lvk', 'place' => 'lv2', 'rid' => 'w7', 'items' => [['value' => '87.345', 'serial' => 'A123', 'name' => 'Холодна', 'kind' => 'cold'], ['value' => '41', 'serial' => 'B77', 'name' => 'Гаряча', 'kind' => 'hot']]]);
$lj = (int)($r->body['job']['id'] ?? 0);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, $lj]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
$mb = preg_match('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n(?:--|$)/', (string)($ml[2] ?? ''), $mm) ? base64_decode(preg_replace('/\s+/', '', $mm[1])) : '';
$jb = LocalBot::pubJob(Db::one('SELECT * FROM cab_jobs WHERE id = ?', [$lj]));
ok('lvk: лист на sih_r@lvk.lviv.ua — по рядку на лічильник «1234567, вул. Зелена, 1, кв. 2, A123-87»; статус sent', count($sent) === $n0 + 1 && $ml[1] === ['sih_r@lvk.lviv.ua']
  && str_contains($mb, "1234567, вул. Зелена, 1, кв. 2, A123-87\r\n1234567, вул. Зелена, 1, кв. 2, B77-41") && $jb['status'] === 'sent' && $jb['text'] === 'e-mail → sih_r@lvk.lviv.ua', [$jb, $ml[1] ?? null, $mb]);
$lvw = Providers::lookup('Львів, вул. Зелена, 1')['kinds']['water'] ?? [];
ok('довідник: Львів — вода via lvk, robot server', ($lvw['via'] ?? '') === 'lvk' && ($lvw['robot'] ?? '') === 'server', $lvw);
$pr = LocalBot::probe(); $pr2 = LocalBot::probe(); $hp = (new Browser('10.8.8.10'))->req('GET', '/api/health')->body['lbot']['mtve']['probe'] ?? [];
ok('проба mtve: вигаданий рахунок 0-0-0 → «не знайдено» (шлях форми працює), раз на версію; /api/health → lbot.mtve.probe', $pr === ['mtve', 'notfound'] && ($pr2[0] ?? '') !== 'mtve' && ($hp['res'] ?? '') === 'notfound', [$pr, $pr2, $hp]);
// Кабінети з входом (104-а): Васильків my.kpkkp.info (Yii: _csrf у cookie й формі), Березань (вхід особовим рахунком), Буча — шлях t:cab
$cbSite = ['posted' => null, 'logins' => 0];
$cbLogin = fn(string $err = '') => '<html><body>' . $err . '<form id="login-form" action="/user/login" method="post"><input type="hidden" name="_csrf" value="tok123">'
  . '<input type="text" name="LoginForm[email]"><input type="password" name="LoginForm[password]"><input type="hidden" name="LoginForm[rememberMe]" value="0"><input type="checkbox" name="LoginForm[rememberMe]" value="1">'
  . '<button type="submit" name="login-button">Увійти</button></form><a href="/user/registr">Реєстрація за платежем</a></body></html>';
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$cbSite, $cbLogin) {
  $p = (string)parse_url($url, PHP_URL_PATH); $in = str_contains($cookie, 'sess=ok');
  if ($m === 'GET' && $p === '/user/login') return ['code' => 200, 'body' => $cbLogin(), 'cookies' => ['_csrf=c1; path=/; HttpOnly']];
  if ($m === 'POST' && $p === '/user/login') {
    parse_str((string)$body, $a); $cbSite['logins']++;
    if (!str_contains($cookie, '_csrf=c1') || ($a['_csrf'] ?? '') !== 'tok123') return ['code' => 400, 'body' => 'Bad Request (#400): csrf'];
    if (($a['LoginForm']['email'] ?? '') !== 'vasyl@gmail.com' || ($a['LoginForm']['password'] ?? '') !== 'Vasyl-2026') return ['code' => 200, 'body' => $cbLogin('<div class="help-block">Невірний e-mail або пароль.</div>')];
    return ['code' => 302, 'body' => '', 'location' => '/site/index', 'cookies' => ['sess=ok; path=/']];
  }
  if (!$in) return ['code' => 302, 'body' => '', 'location' => '/user/login'];
  // після входу — меню і форма зміни пароля (інша форма з паролем — не ознака «не пустило»)
  if ($p === '/site/index') return ['code' => 200, 'body' => '<html><body><nav><a href="/site/index">Головна</a> <a href="/meter/index">Мої лічильники</a></nav>'
    . '<form action="/user/pass" method="post"><input type="password" name="old_password"><input type="password" name="new_password"><button type="submit">Змінити</button></form></body></html>'];
  if ($m === 'GET' && $p === '/meter/index') return ['code' => 200, 'body' => '<html><body><form method="post" action="/meter/save"><input type="hidden" name="_csrf" value="tok456"><table>'
    . '<tr><td>Водомір № 00451122 (холодна)</td><td><input type="text" name="Meter[11][value]"></td></tr><tr><td>Водомір № 00451133 (гаряча)</td><td><input type="text" name="Meter[12][value]"></td></tr></table>'
    . '<button type="submit">Зберегти показники</button></form></body></html>'];
  if ($m === 'POST' && $p === '/meter/save') { $cbSite['posted'] = $body; return ['code' => 200, 'body' => '<div class="alert alert-success">Показники збережено</div>']; }
  return ['code' => 404, 'body' => 'nf'];
};
$st = $lbu->req('GET', '/api/lb', null, ['QUERY_STRING' => 'bot=vkkp&place=kv1']);
ok('cab vkkp: кабінет, потрібні логін і пароль; brz — логін = особовий рахунок (lk acc); bucha — є', ($st->body['bot']['t'] ?? '') === 'cab' && ($st->body['bot']['need'] ?? []) === ['login', 'pass']
  && LocalBot::pub('brz')['lk'] === 'acc' && LocalBot::pub('vkkp')['lk'] === null && LocalBot::get('bucha') !== null, $st->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'brz', 'place' => 'kv2', 'login' => 'abc', 'pass' => 'x', 'consent' => true]);
ok('brz: логін не схожий на особовий рахунок — 422 «Впишіть особовий рахунок — він же логін кабінету»', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_login_acc' && str_contains((string)($r->body['human'] ?? ''), 'особовий рахунок'), $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'vkkp', 'place' => 'kv1', 'login' => 'vasyl@gmail.com', 'pass' => 'wrong', 'consent' => true]);
ok('vkkp: невірний пароль — та сама форма входу → 422 lb_login_bad, не збережено', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_login_bad' && !Db::one("SELECT id FROM cab_creds WHERE prov = 'Lvkkp'"), $r->body);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'vkkp', 'place' => 'kv1', 'login' => 'vasyl@gmail.com', 'pass' => 'Vasyl-2026', 'consent' => true]);
$cr = Db::one("SELECT * FROM cab_creds WHERE prov = 'Lvkkp'");
ok('vkkp: вхід (_csrf з форми й cookie) → «Мої лічильники» → форма з 2 водомірами; нічого не надіслано; пароль — лише зашифрований, назовні pass: true', $r->status === 200 && ($r->body['conn']['chk']['ok'] ?? false) === true
  && ($r->body['conn']['chk']['meters'] ?? 0) === 2 && $cbSite['posted'] === null && ($r->body['conn']['pass'] ?? null) === true && !str_contains(json_encode($r->body), 'Vasyl-2026')
  && $cr && !str_contains((string)$cr['extra'] . $cr['secret'], 'Vasyl-2026'), $r->body);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'vkkp', 'place' => 'kv1', 'rid' => 'k1', 'items' => [['value' => '41', 'serial' => '00451133', 'kind' => 'hot', 'name' => 'Гаряча'], ['value' => '412', 'serial' => '00451122', 'kind' => 'cold', 'name' => 'Холодна']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)($q->body['job']['id'] ?? 0)]); LocalBot::cron();
parse_str((string)$cbSite['posted'], $pp); $jb = LocalBot::pubJob(Db::one('SELECT * FROM cab_jobs WHERE id = ?', [(int)($q->body['job']['id'] ?? 0)]));
ok('vkkp: cron — новий вхід, показання за номером водоміра (холодна 412 → Meter[11], гаряча 41 → Meter[12]), _csrf форми збережено → ok', $jb['status'] === 'ok'
  && ($pp['Meter'][11]['value'] ?? '') === '412' && ($pp['Meter'][12]['value'] ?? '') === '41' && ($pp['_csrf'] ?? '') === 'tok456', [$jb, $pp]);
$k = Providers::lookup('Буча, вул. Енергетиків, 1')['kinds']['water'] ?? []; $v = Providers::lookup('Васильків, вул. Гоголя, 1')['kinds']['water'] ?? []; $z = Providers::lookup('Березань, вул. Шевченка, 1')['kinds']['water'] ?? [];
ok('довідник: Буча via bucha, Васильків via vkkp, Березань via brz — robot server', ($k['via'] ?? '') === 'bucha' && ($v['via'] ?? '') === 'vkkp' && ($z['via'] ?? '') === 'brz'
  && ($k['robot'] ?? '') === 'server' && ($v['robot'] ?? '') === 'server' && ($z['robot'] ?? '') === 'server', [$k['via'] ?? null, $v['via'] ?? null, $z['via'] ?? null]);
// 104-а: поле капчі у формі входу (Drupal captcha_response) — стоп, нічого не вводимо
CabWeb::$http = fn($m, $url, $body, $cookie, $h) => ['code' => 200, 'body' => '<form action="/user/login" method="post"><input name="name"><input type="password" name="pass"><input type="hidden" name="captcha_sid" value="1">'
  . '<input type="text" name="captcha_response"><input type="submit" name="op" value="Увійти"></form>'];
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'tvk', 'place' => 'lv5', 'login' => 'trusk@gmail.com', 'pass' => 'x-2026', 'consent' => true]);
ok('tvk: у формі входу поле капчі (captcha_response) — 409 lb_captcha, не підключено', $r->status === 409 && ($r->body['error'] ?? '') === 'lb_captcha' && !Db::one("SELECT id FROM cab_creds WHERE prov = 'Ltvk'"), $r->body);
// Стрий: лист на zbut_voda@ukr.net — лише рахунок і адреса (без порожніх «Абонент:», «Телефон:»)
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'svk', 'place' => 'lv6', 'acc' => '45678', 'addr' => 'вул. Шевченка, 5, кв. 7', 'consent' => true]);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'svk', 'place' => 'lv6', 'rid' => 's1', 'items' => [['value' => '312', 'name' => 'Холодна', 'kind' => 'cold']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)($q->body['job']['id'] ?? 0)]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
$mb = preg_match('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n(?:--|$)/', (string)($ml[2] ?? ''), $mm) ? base64_decode(preg_replace('/\s+/', '', $mm[1])) : (string)($ml[2] ?? '');
ok('svk: лист на zbut_voda@ukr.net — «Особовий рахунок: 45678», «Адреса: …», без порожніх «Абонент:» і «Телефон:»', $r->status === 200 && count($sent) === $n0 + 1 && $ml[1] === ['zbut_voda@ukr.net']
  && str_contains($mb, 'Особовий рахунок: 45678') && str_contains($mb, 'Адреса: вул. Шевченка, 5, кв. 7') && !str_contains($mb, 'Абонент:') && !str_contains($mb, 'Телефон:'), [$r->body, $ml[1] ?? null, $mb]);
// 138-а: Славута — лист на otbanka@i.ua (п. 22 договору КП): рахунок, ПІБ, адреса; бот Бучі чекає вікна 25–30
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'slv', 'place' => 'km7', 'acc' => '10234', 'name' => 'Іваненко Олена', 'addr' => 'вул. Козацька, 3, кв. 12', 'consent' => true]);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'slv', 'place' => 'km7', 'rid' => 'v1', 'items' => [['value' => '205', 'name' => 'Холодна', 'kind' => 'cold']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)($q->body['job']['id'] ?? 0)]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
$mb = preg_match('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n(?:--|$)/', (string)($ml[2] ?? ''), $mm) ? base64_decode(preg_replace('/\s+/', '', $mm[1])) : (string)($ml[2] ?? '');
$sl = Providers::lookup('Славута, вул. Козацька, 3')['kinds']['water'] ?? [];
ok('slv: лист на otbanka@i.ua — рахунок, ПІБ, адреса; у довіднику Славута via slv, server, вікно 25–30', $r->status === 200 && count($sent) === $n0 + 1 && $ml[1] === ['otbanka@i.ua']
  && str_contains($mb, '10234') && str_contains($mb, 'Іваненко Олена') && str_contains($mb, 'вул. Козацька, 3, кв. 12') && ($sl['via'] ?? '') === 'slv' && ($sl['robot'] ?? '') === 'server'
  && ($sl['win'] ?? null) === [25, 30] && (LocalBot::BOTS['bucha']['win'] ?? null) === [25, 30], [$r->body, $ml[1] ?? null, $mb, $sl['via'] ?? null]);
// 140-а: перший робот для тепла — Ізяслав (izt): лист на iz_teplo@ukr.net — одне число, енергія в одиниці табло (МВт·год), рахунок, ПІБ, адреса; одиниця — лише з білого списку
Db::q("DELETE FROM rate_limits WHERE k LIKE 'lb_%'");   // той самий тестовий користувач уже поставив кілька черг
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'izt', 'place' => 'iz1', 'acc' => '3021', 'name' => 'Петренко Іван', 'addr' => 'вул. Шевченка, 7, кв. 4', 'consent' => true]);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'izt', 'place' => 'iz1', 'rid' => 'r1', 'items' => [['value' => '12.345', 'name' => 'Енергія, МВт·год', 'kind' => 'heat', 'unit' => 'MWh']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)($q->body['job']['id'] ?? 0)]);
$n0 = count($sent); LocalBot::cron(); $ml = end($sent);
$mb = preg_match('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n(?:--|$)/', (string)($ml[2] ?? ''), $mm) ? base64_decode(preg_replace('/\s+/', '', $mm[1])) : (string)($ml[2] ?? '');
$izh = Providers::lookup('Ізяслав, вул. Шевченка, 7')['kinds']['heat'] ?? [];
ok('izt: тепло листом на iz_teplo@ukr.net — «Енергія …: 12.345 МВт·год», рахунок, ПІБ, адреса; у довіднику Ізяслав-тепло via izt, server, вікно 25–30, till 30; одиниця «MJ» — відкинута',
  $r->status === 200 && count($sent) === $n0 + 1 && $ml[1] === ['iz_teplo@ukr.net'] && str_contains($mb, '12.345 МВт·год') && str_contains($mb, 'лічильника тепла')
  && str_contains($mb, 'Особовий рахунок: 3021') && str_contains($mb, 'Петренко Іван') && !str_contains($mb, 'м³') && ($izh['via'] ?? '') === 'izt' && ($izh['robot'] ?? '') === 'server'
  && ($izh['win'] ?? null) === [25, 30] && ($izh['till'] ?? null) === 30 && !isset(LocalBot::items([['value' => '1', 'kind' => 'heat', 'unit' => 'MJ']])[0]['unit'])
  && (LocalBot::items([['value' => '1', 'kind' => 'heat', 'unit' => 'GJ']])[0]['unit'] ?? '') === 'GJ', [$r->body, $q->body, $ml[1] ?? null, $mb, $izh['via'] ?? null]);
$bv = Providers::lookup('Бровари, вул. Київська, 6')['kinds']['heat'] ?? []; $sp = Providers::lookup('Шепетівка, вул. Героїв Небесної Сотні, 1')['kinds']['heat'] ?? [];
ok('тепло листом (140-а, друга частина): Броварі brvt → tepl0@ukr.net (цифра 0), 20–25, till 25; Шепетівка shtm → shepetivka_ptm@ukr.net, без вікна (у договорі порожнє)',
  ($bv['via'] ?? '') === 'brvt' && ($bv['win'] ?? null) === [20, 25] && ($bv['till'] ?? null) === 25 && (LocalBot::BOTS['brvt']['to'] ?? '') === 'tepl0@ukr.net'
  && ($sp['via'] ?? '') === 'shtm' && !isset($sp['win']) && !isset(LocalBot::BOTS['shtm']['win']) && (LocalBot::BOTS['shtm']['to'] ?? '') === 'shepetivka_ptm@ukr.net'
  && ($sp['robot'] ?? '') === 'server' && ($bv['robot'] ?? '') === 'server', [$bv['via'] ?? null, $bv['win'] ?? null, $sp['via'] ?? null]);
$sk = Providers::lookup('Старокостянтинів, вул. Острозького, 1')['kinds']['heat'] ?? []; $ir = Providers::lookup('Ірпінь, вул. Соборна, 1')['kinds']['heat'] ?? [];
ok('тепло листом (140-а): Старокостянтинів skt → info@teplovik.org, 25–28; Ірпінь itep → irpenteplopostach@ukr.net, 29–31 (з «Реквізитів виконавця» договорів); обидва heat, одне число',
  ($sk['via'] ?? '') === 'skt' && ($sk['robot'] ?? '') === 'server' && ($sk['win'] ?? null) === [25, 28] && (LocalBot::BOTS['skt']['to'] ?? '') === 'info@teplovik.org'
  && ($ir['via'] ?? '') === 'itep' && ($ir['robot'] ?? '') === 'server' && ($ir['win'] ?? null) === [29, 31] && (LocalBot::BOTS['itep']['to'] ?? '') === 'irpenteplopostach@ukr.net'
  && LocalBot::BOTS['skt']['kinds'] === ['heat'] && LocalBot::BOTS['itep']['kinds'] === ['heat'] && !empty(LocalBot::BOTS['itep']['one']), [$sk['via'] ?? null, $ir['via'] ?? null]);
// 139-а: Чабани — e-mail chabanyvoda@ukr.net (п. 22 договору КП, з 20 по 25; лист — як у slv), Солоницівка — вікно 1–5
$cb = Providers::lookup('Чабани, вул. Покровська, 2')['kinds']['water'] ?? []; $sn = Providers::lookup('Солоницівка, вул. Пушкіна, 1')['kinds']['water'] ?? [];
ok('chab: робот mail на chabanyvoda@ukr.net (рахунок, ПІБ, адреса), вікно 20–25; Чабани via chab, server; Солоницівка 1–5', (LocalBot::BOTS['chab']['t'] ?? '') === 'mail'
  && (LocalBot::BOTS['chab']['to'] ?? '') === 'chabanyvoda@ukr.net' && (LocalBot::BOTS['chab']['win'] ?? null) === [20, 25] && (LocalBot::BOTS['chab']['need'] ?? null) === ['acc', 'name', 'addr']
  && ($cb['via'] ?? '') === 'chab' && ($cb['robot'] ?? '') === 'server' && ($cb['win'] ?? null) === [20, 25] && ($sn['win'] ?? null) === [1, 5], [$cb['via'] ?? null, $cb['win'] ?? null, $sn['win'] ?? null]);
// 139-а: Подільськ — п. 22 типового індивідуального договору КВЕП «з 25 по 01 число»; робот podv чекає того ж вікна
$pd = Providers::lookup('Подільськ, вул. Соборна, 1')['kinds']['water'] ?? []; $dc = Providers::lookup('Дачне, Одеський р-н, вул. Миру 1')['kinds']['water'] ?? []; $bg = Providers::lookup('Богодухів, вул. Шевченка, 1')['kinds']['water'] ?? [];
ok('п. 22 договорів (139-а): Подільськ 25–1 (podv), Дачне 1–10 (dach), Богодухів 20–25 (bgdv) — у довіднику й у роботів', ($pd['via'] ?? '') === 'podv' && ($pd['win'] ?? null) === [25, 1] && (LocalBot::BOTS['podv']['win'] ?? null) === [25, 1]
  && ($dc['win'] ?? null) === [1, 10] && ($dc['via'] ?? '') === 'dach' && (LocalBot::BOTS['dach']['win'] ?? null) === [1, 10] && str_contains($dc['how'] ?? '', 'з 1 по 10 число')
  && ($bg['win'] ?? null) === [20, 25] && ($bg['via'] ?? '') === 'bgdv' && (LocalBot::BOTS['bgdv']['win'] ?? null) === [20, 25], [$pd['win'] ?? null, $dc['win'] ?? null, $bg['win'] ?? null]);
$L = fn(string $a, string $k = 'water') => Providers::lookup($a)['kinds'][$k] ?? [];
$dr = $L('Дрогобич, вул. Шевченка, 1'); $st2 = $L('Стрий, вул. Шевченка, 1'); $tr = $L('Трускавець, вул. Шевченка, 1'); $mo = $L('Моршин, вул. Шевченка, 1');
$bo = $L('Бориспіль, вул. Київський Шлях, 1'); $ir = $L('Ірпінь, вул. Соборна, 1'); $vy = $L('Вишневе, вул. Святошинська, 1'); $sp = $L('Шептицький, вул. Шевченка, 1'); $bh = $L('Бровари, вул. Київська, 1', 'heat');
ok('довідник 104-ї: Дрогобич dvk, Стрий svk, Трускавець tvk, Моршин і Бориспіль abinf, Ірпінь ivk, Вишневе umg; Шептицький — captcha; Бровари тепло 1 823,59 з 20.10.2026',
  ($dr['via'] ?? '') === 'dvk' && ($st2['via'] ?? '') === 'svk' && ($tr['via'] ?? '') === 'tvk' && ($mo['via'] ?? '') === 'abinf' && ($bo['via'] ?? '') === 'abinf' && ($ir['via'] ?? '') === 'ivk' && ($vy['via'] ?? '') === 'umg'
  && ($sp['robot'] ?? '') === 'captcha' && ($bh['price'] ?? null) === 1823.59 && ($bh['from'] ?? '') === '2026-10-20' && empty($bh['check']),
  [$dr['via'] ?? null, $st2['via'] ?? null, $tr['via'] ?? null, $mo['via'] ?? null, $bo['via'] ?? null, $ir['via'] ?? null, $vy['via'] ?? null, $sp['robot'] ?? null, $bh['price'] ?? null]);
// 105-а: Бровари — ASP.NET-кабінет без входу (flow aspx): адреса → списки сайту з postback, рахунок → таблиця показань → «Зберегти показники»
echo "\nАвтоподача — ASP.NET-форма за адресою (105-а):\n";
require_once __DIR__ . '/lb-mock/aspx.php';
$axSt = ['hop' => false, 'last' => null, 'posts' => 0];
$lbu = new Browser('10.8.8.21'); $lbu->req('POST', '/api/auth/register', ['email' => 'brovary@gmail.com', 'password' => 'Brovary-2026!']);   // свій ліміт lb_user (20/год)
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$axSt) {
  if (!preg_match('~^https://debt\.crewingcrm\.com/brovk/~', $url)) return ['code' => 404, 'body' => 'nf'];
  $P = []; if ($m === 'POST') { parse_str((string)$body, $P); $axSt['posts']++; }
  [$code, $html] = lb_aspx($m, $P, $axSt); return ['code' => $code, 'body' => $html];
};
$st = $lbu->req('GET', '/api/lb', null, ['QUERY_STRING' => 'bot=brovk&place=br1']);
ok('brovk: форма на сайті КП (flow aspx), потрібні адреса й особовий рахунок, вікно 15–25', ($st->body['bot']['t'] ?? '') === 'form' && ($st->body['bot']['flow'] ?? '') === 'aspx'
  && ($st->body['bot']['need'] ?? []) === ['addr', 'acc'] && ($st->body['bot']['win'] ?? null) === [15, 25] && ($st->body['bot']['ready'] ?? false) === true, $st->body);
$ax = fn(string $addr, string $acc = '1234567', string $pl = 'br1') => $lbu->req('POST', '/api/lb/connect', ['bot' => 'brovk', 'place' => $pl, 'addr' => $addr, 'acc' => $acc, 'consent' => true]);
$r = $ax('вул. Київська, 11-А, кв. 12');
ok('без населеного пункту — 422 «Допишіть … населений пункт — на сайті є: Бровари, Квітневе», не збережено', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_addr_settle'
  && str_contains((string)($r->body['human'] ?? ''), 'Бровари, Квітневе') && !Db::one("SELECT id FROM cab_creds WHERE prov = 'Lbrovk'"), $r->body);
$r = $ax('м. Бровари, вул. Киевская, 11а, кв. 12');
ok('вулиці немає в списку — 422 lb_addr_street «Не знайшли вулицю «Киевская»»', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_addr_street' && str_contains((string)($r->body['human'] ?? ''), 'Киевская'), $r->body);
$r = $ax('м. Бровари, вул. Київська, 11а');
ok('будинок із квартирами, а квартири немає — 422 «Допишіть номер квартири»', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_addr_flat0', $r->body);
$r = $ax('м. Бровари, вул. Київська, 13, кв. 12');
ok('будинку немає — 422 «На сайті немає будинку «13» на вулиці Київська»', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_addr_house' && str_contains((string)($r->body['human'] ?? ''), '«13»') && str_contains((string)($r->body['human'] ?? ''), 'Київська'), $r->body);
$r = $ax('м. Бровари, вул. Київська, 11а, кв. 12', '7654321');
ok('адреса є, рахунок чужий — сайт «Особовий рахунок не знайдено!» → 422 lb_notfound', $r->status === 422 && ($r->body['error'] ?? '') === 'lb_notfound', $r->body);
$p0 = $axSt['posts']; $r = $ax('м. Бровари, вул. Київська, 11а, кв. 12');
ok('підключено: пункт → вулиця → будинок (3 postback) + пошук → таблиця з 2 лічильниками (роль поля — із заголовка «Поточні показники»); нічого не надіслано',
  $r->status === 200 && ($r->body['conn']['chk']['ok'] ?? false) === true && ($r->body['conn']['chk']['meters'] ?? 0) === 2 && $axSt['posts'] - $p0 === 4 && $axSt['last'] === null
  && ($r->body['conn']['addr'] ?? '') === 'м. Бровари, вул. Київська, 11а, кв. 12', [$r->body, $axSt['posts'] - $p0]);
$q = $lbu->req('POST', '/api/lb/queue', ['bot' => 'brovk', 'place' => 'br1', 'rid' => 'b1', 'items' => [['value' => '41', 'serial' => '7654321', 'kind' => 'hot', 'name' => 'Гаряча'], ['value' => '412', 'serial' => '1234567', 'kind' => 'cold', 'name' => 'Холодна']]]);
Db::q('UPDATE cab_jobs SET next_at = ? WHERE id = ?', [time() - 1, (int)($q->body['job']['id'] ?? 0)]); LocalBot::cron();
$jb = LocalBot::pubJob(Db::one('SELECT * FROM cab_jobs WHERE id = ?', [(int)($q->body['job']['id'] ?? 0)])); $la = $axSt['last'] ?? [];
ok('cron: холодна 412 → рядок № 1234567, гаряча 41 → № 7654321; кнопка «Зберегти показники» без «Пошук», адреса й рахунок збережені → ok', $jb['status'] === 'ok'
  && ($la['ctl00$MainContent$GridViewPOK$ctl02$TextBoxPOK'] ?? '') === '412' && ($la['ctl00$MainContent$GridViewPOK$ctl03$TextBoxPOK'] ?? '') === '41' && ($la['ls'] ?? '') === '1234567' && ($la['k'] ?? '') === '5012', [$jb, $la]);
$axSt['hop'] = true; $r = $ax('Бровари, Київська 11-А кв.12', '1234567', 'br2');
ok('сторінка абонента з посиланням-postback «Передати показники» (LinkButton) → таблиця показань', $r->status === 200 && ($r->body['conn']['chk']['meters'] ?? 0) === 2, $r->body);
$A = fn(string $a, array $o) => (function () use ($a, $o) { $u = ['БРОВАРИ']; try { return LbAddr::street(LbAddr::parse($a), $o, $u)[0]; } catch (HttpError $e) { return $e->err; } })();
$so = [['33', 'БАНДЕРИ СТЕПАНА'], ['157', 'ПРОВ.ВІДРОДЖЕННЯ'], ['124', 'ВІДРОДЖЕННЯ'], ['4', 'АВIАЦIЙНА'], ['89', '136 БАТАЛЬЙОНУ'], ['208', 'ВУЛ 999,'], ['109', 'СУШКА РОМАНА'], ['110', 'ПРОВ.СУШКА РОМАНА']];
ok('LbAddr: «Степана Бандери» = «БАНДЕРИ СТЕПАНА», «Бандери» — теж; провулок і вулиця Відродження — різні; латинська I на сайті; «Київ» — схожі; «999» — не вулиця',
  $A('Бровари, вул. Степана Бандери 1', $so) === '33' && $A('Бровари, Бандери 1', $so) === '33' && $A('Бровари, пров. Відродження, 6', $so) === '157' && $A('Бровари, вул. Відродження 6', $so) === '124'
  && $A('Бровари, вул. Авіаційна, 6', $so) === '4' && $A('Бровари, вул. 136 Батальйону, 136', $so) === '89' && $A('Бровари, Сушка 2', $so) === '109' && $A('Бровари, вул. Небесної 999', $so) === 'lb_addr_street'
  && LbAddr::nums(LbAddr::parse('Бровари, вул. 136 Батальйону, 136, 5'), ['БРОВАРИ', '136', 'БАТАЛЬЙОНУ']) === ['136', '5'] && LbAddr::nums(LbAddr::parse('Бровари, Чорновола 6-кв.4'), ['БРОВАРИ', 'ЧОРНОВОЛА']) === ['6', '4']
  && LbAddr::nums(LbAddr::parse('Бровари, Сушка, буд. 11 а, кв 3'), ['БРОВАРИ', 'СУШКА']) === ['11А', '3'], [$A('Бровари, Сушка 2', $so), $A('Бровари, вул. Небесної 999', $so)]);
$lj = json_decode((string)@file_get_contents(LocalBot::lastFile()), true) ?: []; unset($lj['brovk']); file_put_contents(LocalBot::lastFile(), json_encode($lj));
$p0 = $axSt['posts']; $pr = LocalBot::probe(); $pr2 = LocalBot::probe(); $hp = (new Browser('10.8.8.10'))->req('GET', '/api/health')->body['lbot']['brovk']['probe'] ?? [];
ok('проба brovk: вул. Київська, 6 (без квартир) + вигаданий рахунок → пункт, вулиця, будинок, пошук (4 POST) → «не знайдено»; раз на версію (далі — svod)', $pr === ['brovk', 'notfound'] && ($pr2[0] ?? null) !== 'brovk'
  && $axSt['posts'] - $p0 === 4 && ($hp['res'] ?? '') === 'notfound', [$pr, $pr2, $hp, $axSt['posts'] - $p0]);
$bw = Providers::lookup('Бровари, вул. Київська, 1')['kinds']['water'] ?? [];
ok('довідник: Бровари — вода via brovk, robot server', ($bw['via'] ?? '') === 'brovk' && ($bw['robot'] ?? '') === 'server', [$bw['via'] ?? null, $bw['robot'] ?? null]);
LocalBot::$forceOn = false;
CabWeb::$http = null;
Mail::$send = null; Cfg::saveRuntime(array_fill_keys(Mail::KEYS, null));

// 106-а: платформа info-gkh.com.ua (Богодухів, Сахновщина, Подільськ, Міжлиманське) — у формі входу першим іде текстове поле cmd=login: його не чіпаємо, рахунок — у account
$ig = ['post' => null, 'saved' => null];
$igForm = '<html><body><form id="login_form" method="post" action="https://bogodukhivvoda.info-gkh.com.ua/cabinet/login"><input type="text" name="cmd" value="login" style="display:none">'
  . '<input type="text" name="account" placeholder="Особовий рахунок"><input type="password" name="password"><button type="submit">Увійти</button></form>'
  . '<form method="post" action="https://bogodukhivvoda.info-gkh.com.ua/cabinet/login"><input type="text" name="cmd" value="register"><input type="text" name="account"><input type="text" name="flat"><input type="text" name="password"><input type="text" name="email"><button type="submit">Зареєструватись</button></form></body></html>';
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$ig, $igForm) {
  $p = (string)parse_url($url, PHP_URL_PATH);
  if ($m === 'GET' && $p === '/cabinet/login') return ['code' => 200, 'body' => $igForm];
  if ($m === 'POST' && $p === '/cabinet/login') { parse_str((string)$body, $a); $ig['post'] = $a;
    return ($a['cmd'] ?? '') === 'login' && ($a['account'] ?? '') === '2041175' && ($a['password'] ?? '') === 'Bgd-2026' ? ['code' => 302, 'body' => '', 'location' => '/cabinet', 'cookies' => ['ig=ok; path=/']] : ['code' => 200, 'body' => $igForm]; }
  if (!str_contains($cookie, 'ig=ok')) return ['code' => 302, 'body' => '', 'location' => '/cabinet/login'];
  if ($m === 'GET' && $p === '/cabinet') return ['code' => 200, 'body' => '<html><body><a href="/cabinet/counters">Показники лічильників</a></body></html>'];
  if ($m === 'GET' && $p === '/cabinet/counters') return ['code' => 200, 'body' => '<html><body><form method="post" action="/cabinet/counters"><table><tr><td>Лічильник № 778899 (холодна вода)</td><td><input type="text" name="value[55]"></td></tr></table>'
    . '<button type="submit">Передати показники</button></form></body></html>'];
  if ($m === 'POST' && $p === '/cabinet/counters') { $ig['saved'] = $body; return ['code' => 200, 'body' => 'Показники прийнято']; }
  return ['code' => 404, 'body' => 'nf'];
};
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'bgdv', 'place' => 'bg1', 'login' => '2041175', 'pass' => 'Bgd-2026', 'consent' => true]);
ok('info-gkh (bgdv): вхід — cmd=login лишається, рахунок у account, пароль у password → «Показники лічильників» → форма з 1 лічильником; нічого не надіслано',
  $r->status === 200 && ($r->body['conn']['chk']['ok'] ?? false) === true && ($r->body['conn']['chk']['meters'] ?? 0) === 1 && ($ig['post']['cmd'] ?? '') === 'login'
  && ($ig['post']['account'] ?? '') === '2041175' && $ig['saved'] === null && LocalBot::pub('bgdv')['lk'] === 'acc', [$r->body, $ig['post']]);
// Славутич (svod): форма POST auth.php — особовий рахунок ls (10 цифр) і номер лічильника pas замість пароля; номер зберігається як секрет
$sv = ['post' => null];
$svForm = '<html><body><form action="auth.php" method="post"><h1>ВВЕДИТЬ АДРЕСУ:</h1><select id="kvart"><option value="111">ТАЛЛIНСЬКИЙ</option></select><input type="text" id="dom"><input type="text" id="kv">'
  . '<h1>АБО ВВЕДИТЬ ОСОБИСТИЙ РАХУНОК:</h1><input type="text" id="ls" name="ls" maxlength="10"><h1>ВВЕДІТЬ ОДИН З НОМЕРІВ ВАШОГО ЛІЧИЛЬНИКА:</h1><input type="text" id="pas" name="pas"><input type="submit" class="kn" value="УВІЙТИ"></form></body></html>';
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$sv, $svForm) {
  $p = (string)parse_url($url, PHP_URL_PATH);
  if ($m === 'GET' && $p === '/kab/kabinet.html') return ['code' => 200, 'body' => $svForm];
  if ($m === 'POST' && $p === '/kab/auth.php') { parse_str((string)$body, $a); $sv['post'] = $a;
    if (($a['ls'] ?? '') !== '1110010010' || ($a['pas'] ?? '') !== 'AB123456') return ['code' => 200, 'body' => '<p>Абонента не знайдено</p>' . $svForm];
    return ['code' => 200, 'body' => '<html><body><form method="post" action="save.php"><table><tr><td>Лічильник № AB123456</td><td><input type="text" name="pok1"></td></tr></table><input type="submit" value="Зберегти показники"></form></body></html>']; }
  return ['code' => 404, 'body' => 'nf'];
};
$r0 = $lbu->req('POST', '/api/lb/connect', ['bot' => 'svod', 'place' => 'sl1', 'acc' => '1110010010', 'pass' => '?', 'consent' => true]);
$r = $lbu->req('POST', '/api/lb/connect', ['bot' => 'svod', 'place' => 'sl1', 'acc' => '1110010010', 'pass' => 'AB123456', 'consent' => true]);
ok('svod: «номер лічильника» замість пароля — «?» → 422 lb_pass_serial; ls + pas → форма з 1 лічильником, номер не віддаємо назовні; подводка form3',
  $r0->status === 422 && ($r0->body['error'] ?? '') === 'lb_pass_serial' && str_contains((string)($r0->body['human'] ?? ''), 'номер будь-якого')
  && $r->status === 200 && ($r->body['conn']['chk']['meters'] ?? 0) === 1 && ($sv['post']['ls'] ?? '') === '1110010010' && ($sv['post']['pas'] ?? '') === 'AB123456'
  && !str_contains(json_encode($r->body), 'AB123456') && LocalBot::pub('svod')['pk'] === 'serial', [$r0->body, $r->body, $sv['post']]);
// 107-а: на бою сайт відповів на вигаданий рахунок сторінкою «Помилка входу» без форми (auth-error) — проба v2 дала page/no_form
$svErr = fn(string $p) => '<html><head><title>Помилка входу</title></head><body><div class="auth-error"><h1>Помилка входу</h1><p>' . $p . '</p><a href="kabinet.html">Повернутися назад</a></div></body></html>';
$sv['err'] = 'Невірний особовий рахунок або номер лічильника.';
CabWeb::$http = function ($m, $url, $body, $cookie, $h) use (&$sv, $svForm, $svErr) {
  $p = (string)parse_url($url, PHP_URL_PATH);
  if ($m === 'GET' && $p === '/kab/kabinet.html') return ['code' => 200, 'body' => $svForm];
  if ($m === 'POST' && $p === '/kab/auth.php') { parse_str((string)$body, $a); $sv['post'] = $a; return ['code' => 200, 'body' => $svErr($sv['err'])]; }
  return ['code' => 404, 'body' => 'nf'];
};
$e1 = $lbu->req('POST', '/api/lb/connect', ['bot' => 'svod', 'place' => 'sl1', 'acc' => '1110010099', 'pass' => 'ZZ000000', 'consent' => true]);
$sv['err'] = 'Ви ввели не всю інформацію. Будь ласка, поверніться назад та заповніть усі поля.';
$e2 = $lbu->req('POST', '/api/lb/connect', ['bot' => 'svod', 'place' => 'sl1', 'acc' => '1110010099', 'pass' => 'ZZ000000', 'consent' => true]);
$lj = json_decode((string)@file_get_contents(LocalBot::lastFile()), true) ?: []; foreach (['mtve', 'brovk'] as $k) $lj[$k]['probe'] = ['v' => LocalBot::PROBE_V]; unset($lj['svod']); file_put_contents(LocalBot::lastFile(), json_encode($lj));
$pv = LocalBot::probe(); $pvh = (new Browser('10.8.8.10'))->req('GET', '/api/health')->body['lbot']['svod']['probe'] ?? [];
ok('svod: «Помилка входу» без форми — «невірний особовий рахунок» → lb_notfound «перевірте обидва»; «не всю інформацію» → підключено з перевіркою page (наша помилка, без тексту); проба — page acc_empty + txt (лише в пробі)',
  $e1->status === 422 && ($e1->body['error'] ?? '') === 'lb_notfound' && str_contains((string)($e1->body['human'] ?? ''), 'номер лічильника')
  && $e2->status === 200 && ($e2->body['conn']['chk']['why'] ?? '') === 'page' && $pv === ['svod', 'page'] && ($pvh['why'] ?? '') === 'acc_empty'
  && str_contains((string)($pvh['txt'] ?? ''), 'Ви ввели не всю інформацію') && !str_contains(json_encode($e2->body, JSON_UNESCAPED_UNICODE), 'не всю') && ($sv['post']['ls'] ?? '') === '9990000000' && ($sv['post']['pas'] ?? '') === '0000000', [$e1->body, $e2->body, $pv, $pvh]);
$nfx = (new ReflectionMethod('LbWalk', 'notFound')); $nfx->setAccessible(true);
ok('notFound: «Невірний особовий рахунок», «рахунок введено невірно», «неправильний номер лічильника», «Абонент не існує» — так; сторінка кабінету з «номер лічильника можливо переглянути» — ні',
  $nfx->invoke(null, '<p>Невірний особовий рахунок</p>') && $nfx->invoke(null, '<p>Особовий рахунок введено невірно</p>') && $nfx->invoke(null, '<p>Неправильний номер лічильника</p>')
  && $nfx->invoke(null, '<p>Абонент не існує</p>') && !$nfx->invoke(null, $svForm . '<p>Номер лічильника можливо переглянути у квитанції</p>'));
CabWeb::$http = null;
$L = fn(string $a, string $k = 'water') => Providers::lookup($a)['kinds'][$k] ?? [];
$vi = []; foreach (['Фастів, вул. Шевченка, 1' => 'fvk', 'Вишгород, вул. Шолуденка, 1' => 'vyvk', 'Славутич, Київський квартал, 1' => 'svod', 'Золочів, Львівська обл., вул. Шевченка, 1' => 'zvk',
  'Подільськ, вул. Соборна, 1' => 'podv', 'Богодухів, вул. Шевченка, 1' => 'bgdv', 'Сахновщина, вул. Шевченка, 1' => 'sahv', 'Мерефа, вул. Дніпровська, 1' => 'mvk'] as $a => $want) { $x = $L($a); $vi[$a] = [$x['via'] ?? null, $x['robot'] ?? null]; }
ok('довідник 106-ї: Фастів, Вишгород, Славутич, Золочів (Львівщина), Подільськ, Богодухів, Сахновщина, Мерефа — via свій бот, robot server; Переяслав — captcha',
  $vi === ['Фастів, вул. Шевченка, 1' => ['fvk', 'server'], 'Вишгород, вул. Шолуденка, 1' => ['vyvk', 'server'], 'Славутич, Київський квартал, 1' => ['svod', 'server'], 'Золочів, Львівська обл., вул. Шевченка, 1' => ['zvk', 'server'],
    'Подільськ, вул. Соборна, 1' => ['podv', 'server'], 'Богодухів, вул. Шевченка, 1' => ['bgdv', 'server'], 'Сахновщина, вул. Шевченка, 1' => ['sahv', 'server'], 'Мерефа, вул. Дніпровська, 1' => ['mvk', 'server']]
  && ($L('Переяслав, вул. Шевченка, 1')['robot'] ?? '') === 'captcha', $vi);

// 107-а: ще info-gkh (Вороньків, Дачне, Любашівка) і Yii billingsoft (Богуслав, Рені, Петрівське); Ставище — кабінет не відповідав (none)
$v7 = []; foreach (['Вороньків, вул. Шевченка, 1' => 'vork', 'Богуслав, вул. Шевченка, 1' => 'bgsv', 'Нові Петрівці, вул. Ново-Київська, 1' => 'ptkp', 'Рені, вул. Соборна, 1' => 'renv',
  'Дачне, Одеська обл., вул. Клубна, 1' => 'dach', 'Любашівка, вул. Володимира Князя, 1' => 'lubk'] as $a => $want) { $x = $L($a); $v7[$a] = ($x['via'] ?? null) === $want && ($x['robot'] ?? '') === 'server' && isset(LocalBot::BOTS[$want]) && str_contains((string)($x['how'] ?? ''), LocalBot::BOTS[$want]['site']); }
ok('довідник 107-ї: Вороньків, Богуслав, Нові Петрівці, Рені (1–5), Дачне, Любашівка — via свій бот, robot server, у «як» — адреса кабінету; Ставище — stav (108-а)',
  !in_array(false, $v7, true) && LocalBot::pub('renv')['win'] === [1, 5] && LocalBot::pub('vork')['lk'] === 'acc' && LocalBot::pub('bgsv')['lk'] === null
  && ($L('Ставище, вул. Шевченка, 1')['via'] ?? '') === 'stav', $v7);

// 108-а: Ставище — billingsoft з нашого сервера відповідає (з браузера в Україні — відхилено) → робот stav; Ірпінь — тепло КПП «Теплоенергопостач» (кабінет billingsoft з капчею — без бота)
$st8 = $L('Ставище, вул. Шевченка, 1'); $ir8 = $L('Ірпінь, вул. Соборна, 1', 'heat');
ok('довідник 108-ї: Ставище — via stav, robot server, у «як» — my.stavjkp.kyiv.ua; Ірпінь — тепло КПП «Теплоенергопостач», кабінет my.tep-irpin.org.ua (капча; подає робот itep листом), ціна з платіжки',
  ($st8['via'] ?? '') === 'stav' && ($st8['robot'] ?? '') === 'server' && str_contains((string)($st8['how'] ?? ''), LocalBot::BOTS['stav']['site'])
  && LocalBot::pub('stav')['t'] === 'cab' && LocalBot::pub('stav')['lk'] === null
  && ($ir8['org'] ?? '') === 'КПП «Теплоенергопостач» ІМР' && ($ir8['cab'] ?? '') === 'https://my.tep-irpin.org.ua/' && array_key_exists('price', $ir8) && $ir8['price'] === null && !empty($ir8['check']) && ($ir8['via'] ?? '') === 'itep' && ($ir8['robot'] ?? '') === 'server',   // 140-а: кабінет — з капчею, але e-mail з договору — робот itep
  [$st8['via'] ?? null, $st8['robot'] ?? null, $ir8['org'] ?? null, $ir8['cab'] ?? null]);

// 109-а: Яготин — billingsoft my.vodayagotin.com.ua → робот yagv; Арциз, Кілія, Чугуїв — лише телефони (phone); Миронівка — Telegram-бот (bot); Берестин, Теплодар — загальний e-mail (none)
$y9 = $L('Яготин, вул. Незалежності, 1');
ok('довідник 109-ї: Яготин — via yagv, robot server, у «як» — my.vodayagotin.com.ua і бот; Арциз/Кілія/Чугуїв — phone, Миронівка — bot, Берестин/Теплодар — none',
  ($y9['via'] ?? '') === 'yagv' && ($y9['robot'] ?? '') === 'server' && str_contains((string)($y9['how'] ?? ''), LocalBot::BOTS['yagv']['site']) && ($y9['bot'] ?? '') === 'https://t.me/vodayagotin_bot'
  && LocalBot::pub('yagv')['t'] === 'cab' && LocalBot::pub('yagv')['lk'] === null
  && ($L('Арциз, вул. Соборна, 1')['robot'] ?? '') === 'phone' && ($L('Кілія, вул. Героїв України, 1')['robot'] ?? '') === 'phone' && ($L('Чугуїв, вул. Харківська, 1')['robot'] ?? '') === 'phone'
  && ($L('Чугуїв, вул. Харківська, 1', 'heat')['robot'] ?? '') === 'phone' && ($L('Миронівка, вул. Соборна, 1')['robot'] ?? '') === 'bot'
  && ($L('Берестин, вул. Шиндлера, 1')['robot'] ?? '') === 'none' && ($L('Теплодар, вул. Польова, 1')['robot'] ?? '') === 'none',
  [$y9['via'] ?? null, $y9['robot'] ?? null]);

// 121-а: фото лічильника в чат → картка: «Розпізнати» під карткою, альбом — та сама картка; застосунок віддає цифри й план;
// «Відправити» — робот Водоканалу в черзі одразу, тепло без кабінету — зрозуміла причина; статус — у тій самій картці (cron); «у фоні» й опитування
echo "\nКартка фото в чаті:\n";
BotWidget::$off = false;
ok('картка фото: код ≤ 4096 байт після zlib 9, без зовнішніх адрес', BotCard::packed() < 4096 && !preg_match('~https?://~', BotCard::HTML), BotCard::packed());
$sent = []; $x_mid = 900; Telegram::$send = function ($m, $p, $tok = null) use (&$sent, &$x_mid) { $sent[] = [$m, $p]; return ['ok' => true, 'result' => ['message_id' => ++$x_mid]]; };
Telegram::$fetch = fn($id) => $id === 'BIG' ? $png : null;
$cpm = fn($date) => ['chat' => ['id' => 9101], 'date' => $date, 'from' => ['id' => 9101, 'first_name' => 'Картка', 'language_code' => 'uk'], 'photo' => [['file_id' => 'SMALL'], ['file_id' => 'BIG']]];
$hook($cpm(time() - 30));
$cw = array_values(array_filter($sent, fn($x) => $x[0] === 'sendWidget'));
$cd = json_decode((string)($cw[0][1]['chat_data'] ?? ''), true); $cid = (int)(Db::one("SELECT id FROM bot_cards WHERE chat_id = '9101'")['id'] ?? 0);
ok('фото → одна картка: sendWidget, «нове», 1 фото; під карткою «Розпізнати» → ?inbox=1&card=ID', count($cw) === 1 && ($cd['k'] ?? '') === 'rd' && ($cd['s'] ?? '') === 'new' && ($cd['n'] ?? 0) === 1
  && ($cw[0][1]['reply_markup']['inline_keyboard'][0][0]['text'] ?? '') === 'Розпізнати' && ($cw[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://teplo.example/?inbox=1&card=' . $cid
  && !array_filter($sent, fn($x) => $x[0] === 'sendMessage'), $sent);
$sent = []; $hook($cpm(time() - 20));
$ce = $sent[0] ?? null; $ced = json_decode((string)($ce[1]['chat_data'] ?? ''), true);
ok('друге фото (альбом) — та сама картка: editMessageWidgetData, 2 фото, нової картки нема', count($sent) === 1 && $ce[0] === 'editMessageWidgetData' && ($ced['n'] ?? 0) === 2, $sent);
$cb = new Browser('10.0.13.31'); $cb->req('POST', '/api/auth/telegram/webapp', ['initData' => initData($TOKEN, ['id' => 9101, 'first_name' => 'Картка'])]);
$ci = [['k' => 'water', 't' => 'Холодна вода', 'v' => '437 м³', 'w' => 'Водоканал', 'ok' => 1, 'plan' => ['svc' => 'vk', 'in' => ['acc' => '1234567', 'fam' => 'Петренко', 'rid' => 'wr1', 'place' => 'main', 'items' => [['key' => null, 'value' => '437', 'serial' => '0012345', 'name' => 'Холодна', 'kind' => 'cold']]]]],
  ['k' => 'heat', 't' => 'Тепло', 'v' => '15,482 Гкал', 'w' => 'ХТМ', 'ok' => 1, 'plan' => ['svc' => 'htm', 'in' => ['acc' => '', 'rid' => 'r9', 'place' => 'main', 'vals' => ['date' => '12.11.2026', 'energy' => '15.482']]]]];
ok('чужий не може віддати цифри картці — 404', $x_wg->req('POST', '/api/bot/card', ['card' => $cid, 'items' => $ci])->status === 404);
$sent = []; $r = $cb->req('POST', '/api/bot/card', ['card' => $cid, 'items' => $ci]);
$cr = array_values(array_filter($sent, fn($x) => $x[0] === 'editMessageWidgetData')); $crd = json_decode((string)($cr[0][1]['chat_data'] ?? ''), true);
$ck = array_values(array_filter($sent, fn($x) => $x[0] === 'editMessageReplyMarkup'));
ok('застосунок віддав цифри → картка «готово»: 2 рядки з куди, «Відправити» доступне; під карткою — «Перевірити в застосунку»', $r->status === 200 && ($crd['s'] ?? '') === 'ready' && count($crd['r'] ?? []) === 2
  && ($crd['r'][0]['v'] ?? '') === '437 м³' && ($crd['r'][0]['w'] ?? '') === 'Водоканал' && ($crd['r'][0]['a'] ?? 0) === 1
  && ($ck[0][1]['reply_markup']['inline_keyboard'][0][0]['text'] ?? '') === 'Перевірити в застосунку', [$r->body, $crd, $ck]);
$cmid = (int)Db::one('SELECT message_id FROM bot_cards WHERE id = ?', [$cid])['message_id'];
$wq = fn($data, $tg = 9101) => BotWidget::query(['id' => 'q' . mt_rand(), 'data' => $data, 'from' => ['id' => $tg], 'chat' => ['id' => 9101], 'message_id' => $cmid]);
$sent = []; $a = $wq('send'); $ad = json_decode((string)($a['data'] ?? ''), true);
$cj = Db::one("SELECT * FROM cab_jobs WHERE prov = 'vk' AND acc = '1234567' ORDER BY id DESC LIMIT 1"); $cjp = json_decode((string)($cj['payload'] ?? ''), true);
ok('«Відправити»: вода — у черзі Водоканалу одразу (з карткою, не автоподача), позначка «в черзі»', ($ad['s'] ?? '') === 'sent' && ($ad['r'][0]['s'] ?? '') === 'q'
  && $cj && $cj['status'] === 'queued' && (int)$cj['next_at'] <= time() + 1 && ($cjp['card'] ?? 0) === $cid && empty($cjp['auto']), [$ad, $cj]);
ok('тепло без підключеного кабінету — «не вдалося» з поясненням, а не тиша', ($ad['r'][1]['s'] ?? '') === 'f' && ($ad['r'][1]['m'] ?? '') !== '', $ad['r'][1] ?? null);
ok('окремих повідомлень «надішлемо о…» нема — статус у картці', !array_filter($sent, fn($x) => $x[0] === 'sendMessage'), $sent);
ok('чужий дотик нічого не відправляє', ($wq('send', 777)['data'] ?? '') !== '' && (int)Db::one("SELECT COUNT(*) n FROM cab_jobs WHERE prov = 'vk' AND acc = '1234567'")['n'] === 1);
Db::q("UPDATE cab_jobs SET status = 'ok', result = ? WHERE id = ?", [json_encode(['text' => 'Показання прийнято', 'doneAt' => time()]), $cj['id']]);
$sent = []; $cc = BotCard::cron(); $ccd = json_decode((string)($sent[0][1]['chat_data'] ?? ''), true);
ok('робот відправив — cron оновив ту саму картку: «прийнято»', $cc === [$cid] && ($sent[0][0] ?? '') === 'editMessageWidgetData' && (int)$sent[0][1]['message_id'] === $cmid && ($ccd['r'][0]['s'] ?? '') === 'ok', [$cc, $sent]);
$sent = []; ok('далі cron мовчить (нічого не змінилось)', BotCard::cron() === [] && !$sent);
$a = $wq('st'); $ad = json_decode((string)($a['data'] ?? ''), true);
ok('після «прийнято» — пропозиція «надалі у фоні» (вода)', ($ad['o'] ?? '') === 'vk', $ad);
$a = $wq('auto'); $ad = json_decode((string)($a['data'] ?? ''), true); $cu = (int)Db::one("SELECT user_id FROM bot_cards WHERE id = ?", [$cid])['user_id'];
ok('«Так, у фоні» — автовідправку води ввімкнено одним дотиком', ($ad['o'] ?? '') === 'on' && VkSvc::autoOn($cu), $ad);
$a = $wq('p:n'); $ad = json_decode((string)($a['data'] ?? ''), true);
ok('опитування «усе зрозуміло?» — відповідь у картці й у /admin (recog_reports card_poll)', ($ad['p'] ?? '') === 'n' && Db::one("SELECT ok FROM recog_reports WHERE kind = 'card_poll' AND user_id = ?", [$cu])['ok'] === 0 || (int)(Db::one("SELECT ok FROM recog_reports WHERE kind = 'card_poll' AND user_id = ?", [$cu])['ok'] ?? 1) === 0, $ad);
$sent = []; $hook($cpm(time() - 5)); $cw2 = array_values(array_filter($sent, fn($x) => $x[0] === 'sendWidget'));
ok('нове фото після відправленої картки — нова картка', count($cw2) === 1, $sent);
// 122-а: «перевірте» → людина виправила й зберегла в застосунку → картка: збережене й «Відправити»; місцевий КП (LocalBot) — у плані картки; лист КП — «Лист надіслано»
$cid2 = (int)(Db::one("SELECT id FROM bot_cards WHERE chat_id = '9101' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
$r = $cb->req('POST', '/api/bot/card', ['card' => $cid2, 'items' => [['k' => 'water', 't' => 'Вода', 'v' => '', 'w' => 'КП', 'ok' => 0, 'm' => 'Деякі цифри треба перевірити']]]);
ok('не прочитано — картка «перевірте», «Відправити» нема', $r->status === 200 && ($r->body['stage'] ?? '') === 'fix' && empty(json_decode(BotCard::get($cid2)['data'], true)['r'][0]['a']), $r->body);
(new ReflectionMethod('LocalBot', 'save'))->invoke(null, $cu, 'mtve', 'pl9', ['acc' => '74-108-61'], []);
LocalBot::$forceOn = true;
$lbi = [['value' => '456', 'serial' => '1234567', 'kind' => 'cold', 'name' => 'Холодна']];
$r = $cb->req('POST', '/api/bot/card', ['card' => $cid2, 'items' => [['k' => 'water', 't' => 'Вода', 'v' => '456 м³', 'w' => 'КП «Водоканал»', 'ok' => 1, 'plan' => ['svc' => 'lb', 'in' => ['bot' => 'mtve', 'place' => 'pl9', 'rid' => 'wc9', 'items' => $lbi]]]]]);
$c2 = BotCard::get($cid2); $c2d = json_decode($c2['data'], true);
ok('зберіг у застосунку після «перевірте» — картка «готово»: збережені цифри, «Відправити» (місцевий КП)', $r->status === 200 && $c2['stage'] === 'ready' && ($c2d['r'][0]['a'] ?? 0) === 1 && ($c2d['r'][0]['v'] ?? '') === '456 м³', $c2d);
$cmid2 = (int)$c2['message_id'];
$wq2 = fn($data) => BotWidget::query(['id' => 'q' . mt_rand(), 'data' => $data, 'from' => ['id' => 9101], 'chat' => ['id' => 9101], 'message_id' => $cmid2]);
$sent = []; $a = $wq2('send'); $ad = json_decode((string)($a['data'] ?? ''), true);
$lj = Db::one("SELECT * FROM cab_jobs WHERE prov = 'Lmtve' AND user_id = ? ORDER BY id DESC LIMIT 1", [$cu]); $ljp = json_decode((string)($lj['payload'] ?? ''), true);
ok('«Відправити» → бот місцевого КП у черзі з карткою (застосунок зв’яже запис); окремого «надішлемо о…» нема', ($ad['s'] ?? '') === 'sent' && ($ad['r'][0]['s'] ?? '') === 'q' && $lj && ($ljp['card'] ?? 0) === $cid2 && ($ljp['rid'] ?? '') === 'wc9'
  && !array_filter($sent, fn($x) => $x[0] === 'sendMessage') && (LocalBot::pubJob($lj)['card'] ?? null) === $cid2, [$ad, $lj, $sent]);
Db::q("UPDATE cab_jobs SET status = 'sent', result = ? WHERE id = ?", [json_encode(['text' => 'Лист надіслано', 'doneAt' => time()]), $lj['id']]);
$sent = []; $cc2 = BotCard::cron(); $a = $wq2('st'); $ad = json_decode((string)($a['data'] ?? ''), true);
ok('лист КП надіслано — cron: у картці «Лист надіслано» (кінець), «у фоні» не пропонуємо', in_array($cid2, $cc2, true) && ($ad['r'][0]['s'] ?? '') === 'ms' && ($ad['o'] ?? null) === '', [$cc2, $ad]);
LocalBot::$forceOn = false;
// 145-а: свій постачальник води в квартирі — старий застосунок прислав план Водоканалу, картка однаково без «Відправити», з назвою свого
$ust0 = Db::one('SELECT data, version FROM user_state WHERE user_id = ?', [$cu]);
Db::q('DELETE FROM user_state WHERE user_id = ?', [$cu]);
Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, ?, ?)', [$cu, json_encode(['places' => [['id' => 'pl7', 'name' => 'Гараж', 'prov' => ['water' => ['own' => 1, 'name' => 'ОСББ «Сад»']]]]], JSON_UNESCAPED_UNICODE), 1, Http::iso()]);
$sent = []; $hook($cpm(time() - 4)); $cid3 = (int)(Db::one("SELECT id FROM bot_cards WHERE chat_id = '9101' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
$r = $cb->req('POST', '/api/bot/card', ['card' => $cid3, 'items' => [['k' => 'water', 't' => 'Вода', 'v' => '437 м³', 'w' => 'Водоканал', 'ok' => 1, 'plan' => ['svc' => 'vk', 'in' => ['acc' => '1234567', 'fam' => 'Петренко', 'rid' => 'wr7', 'place' => 'pl7', 'items' => []]]]]]);
$c3 = BotCard::get($cid3); $c3d = json_decode($c3['data'], true);
ok('свій постачальник води: у картці — «ОСББ «Сад»», без «Відправити», пояснення «реквізити в застосунку»; план порожній', $r->status === 200 && ($c3d['r'][0]['a'] ?? 1) === 0 && ($c3d['r'][0]['w'] ?? '') === 'ОСББ «Сад»'
  && str_contains((string)($c3d['r'][0]['m'] ?? ''), 'Інший постачальник') && json_decode((string)$c3['plan'], true) === [null], [$c3d, $c3['plan']]);
ok('BotCard::ownKinds — лише свої види по квартирах', BotCard::ownKinds($cu) === ['pl7' => ['water' => 'ОСББ «Сад»']], BotCard::ownKinds($cu));
Db::q('DELETE FROM user_state WHERE user_id = ?', [$cu]);
if ($ust0) Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, ?, ?)', [$cu, $ust0['data'], (int)$ust0['version'], Http::iso()]);
$hs = BotCard::summary();
ok('/api/health → botCards: картки за 30 днів по стадіях, позначки рядків, опитування — лише числа', ($hs['n30'] ?? 0) >= 2 && ($hs['stage']->sent ?? 0) >= 2 && isset($hs['marks']->ms) && ($hs['poll']->n ?? 0) >= 1 && !str_contains(json_encode($hs), '9101'), $hs);
// відповідь на відгук (121-а): власник відповідає в /admin → людині картка в Telegram; «Ще питання» — відгук знову «новий»
ok('картка відповіді: код ≤ 4096 байт після zlib 9, без зовнішніх адрес', Feedback::packed() < 4096 && !preg_match('~https?://~', Feedback::HTML), Feedback::packed());
$cb->req('POST', '/api/feedback', ['text' => 'Не зрозумів, куди натиснути, щоб відправити воду', 'lang' => 'uk', 'page' => '#water-cold']);
$fid = (int)Db::one('SELECT id FROM feedback ORDER BY id DESC LIMIT 1')['id'];
$sent = []; $r = $boss->req('POST', '/api/admin/feedback/reply', ['id' => $fid, 'text' => 'Натисніть «Відправити у фоні» під цифрами — ми надішлемо самі.']);
$fw = array_values(array_filter($sent, fn($x) => $x[0] === 'sendWidget')); $fwd = json_decode((string)($fw[0][1]['chat_data'] ?? ''), true);
ok('відповідь на відгук → картка в Telegram: що писав, відповідь, «Написати ще» під карткою; відгук «оброблено»', $r->status === 200 && ($r->body['via'] ?? '') === 'tg' && count($fw) === 1
  && (string)$fw[0][1]['chat_id'] === '9101' && ($fwd['k'] ?? '') === 'fb' && str_contains($fwd['q'] ?? '', 'куди натиснути') && str_contains($fwd['a'] ?? '', 'Відправити у фоні')
  && str_contains($fw[0][1]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '', '?fb=1') && Db::one('SELECT status FROM feedback WHERE id = ?', [$fid])['status'] === 'done', [$r->body, $fw]);
$fmid = (int)Db::one("SELECT message_id FROM widget_msgs WHERE chat_id = '9101' ORDER BY at DESC LIMIT 1")['message_id'];
$a = BotWidget::query(['id' => 'fq1', 'data' => 'more', 'from' => ['id' => 9101], 'chat' => ['id' => 9101], 'message_id' => $fmid]); $ad = json_decode((string)($a['data'] ?? ''), true);
$fr = Db::one('SELECT status, reply_ack FROM feedback WHERE id = ?', [$fid]);
ok('«Ще питання» — у картці «напишіть ще», в /admin реакція і відгук знову «новий»', ($ad['r'] ?? '') === 'more' && $fr['reply_ack'] === 'more' && $fr['status'] === 'new', [$ad, $fr]);
ok('відповісти не-адміну не можна', $cb->req('POST', '/api/admin/feedback/reply', ['id' => $fid, 'text' => 'х'])->status === 403 || $cb->req('POST', '/api/admin/feedback/reply', ['id' => $fid, 'text' => 'хх'])->status === 401);
// 206-а (Світлана #56): ні Telegram, ні e-mail — відповідь чекає на головній сайту, «Зрозуміло» прибирає
Db::q('INSERT INTO users (email, name, created_at) VALUES (NULL, ?, ?)', ['Svitlana', Http::iso()]); $su = (int)Db::id();
Db::q("INSERT INTO feedback (user_id, text, lang, status, created_at) VALUES (?, 'Що треба вписати в рядку ID у Водоканалі', 'uk', 'new', ?)", [$su, Http::iso()]); $sfid = (int)Db::id();
$r = $boss->req('POST', '/api/admin/feedback/reply', ['id' => $sfid, 'text' => 'Лише для Харківводоканалу — поза Харковом залиште порожнім.']); $sr = Feedback::siteReplies($su);
ok('206-а: без Telegram і e-mail відповідь → «на сайті», у /api/me → fbReplies', $r->status === 200 && ($r->body['via'] ?? '') === 'site' && count($sr) === 1 && $sr[0]['id'] === $sfid && str_contains($sr[0]['q'], 'ID у Водоканалі'), [$r->body, $sr]);
Feedback::seen(['id' => $su], ['id' => $sfid]); Feedback::seen(['id' => $su + 999], ['id' => $sfid]);
ok('206-а: «Зрозуміло» — відповідь прочитана й зникає з головної; чужий seen нічого не міняє', Feedback::siteReplies($su) === [] && Db::one('SELECT reply_seen FROM feedback WHERE id = ?', [$sfid])['reply_seen'] !== null);
ok('206-а: POST /api/feedback/seen без входу → 401', $anon->req('POST', '/api/feedback/seen', ['id' => $sfid])->status === 401);
BotWidget::$off = true;

// 106-а: лендинг «Передати у фоні» — стрічка LP_AUTO (app.js) знає всіх ботів LocalBot + htm, vk; /api/config → auto — лише готові (e-mail — без пошти ні)
preg_match('~var LP_AUTO = \[(.*?)\n  \];~s', (string)file_get_contents(__DIR__ . '/../web/src/app.js'), $lm);
preg_match_all("~'(\w+)'(?:, 1)?\]~", $lm[1] ?? '', $li); $lpIds = array_unique($li[1] ?? []);
$cfgAuto = (new Browser('10.8.8.11'))->req('GET', '/api/config')->body['auto'] ?? null;
ok('лендинг: LP_AUTO = усі LocalBot::BOTS + htm, vk; config.auto — htm і готові боти, без e-mail (пошти нема) і без вимкненого mtve',
  !array_diff(array_merge(['htm', 'vk'], array_keys(LocalBot::BOTS)), $lpIds) && !array_diff($lpIds, array_merge(['htm', 'vk'], array_keys(LocalBot::BOTS)))
  && is_array($cfgAuto) && in_array('htm', $cfgAuto, true) && in_array('brovk', $cfgAuto, true) && !in_array('loe', $cfgAuto, true) && !in_array('mtve', $cfgAuto, true),
  [array_values($lpIds), $cfgAuto]);

// 114-а: «Рахунки з monobank» — браузер ходить у api.monobank.ua напряму (токен і виписка — не через наш сервер); CSP сторінки пускає лише його
$ix = file_get_contents(dirname(__DIR__) . '/index.php');
ok('CSP сторінки: connect-src — self і лише https://api.monobank.ua', preg_match_all("~connect-src ([^;]+);~", $ix, $cm) && in_array("'self' https://api.monobank.ua", $cm[1], true)
  && !array_filter($cm[1], fn($x) => trim(str_replace(["'self'", 'https://api.monobank.ua'], '', $x)) !== ''), $cm[1] ?? null);

// 127-а: тепло не від ХТМ — строки й канали з сайтів постачальників; логотип «Барабан» — фавікон, manifest, пак
$H = fn(string $a) => Providers::lookup($a)['kinds']['heat'] ?? [];
$lv = $H('Львів, вул. Городоцька, 1'); $km = $H('Хмельницький, вул. Проскурівська, 1'); $bv = $H('Бровари, вул. Київська, 1'); $od = $H('Одеса, вул. Дерибасівська, 1');
ok('довідник тепла 127-ї: Львів till 31, relay, бот і Viber; Хмельницький till 30; Бровари till 25; Одеса — кабінет, абонплата 21,17, без till',
  ($lv['till'] ?? 0) === 31 && ($lv['robot'] ?? '') === 'relay' && str_starts_with($lv['bot'] ?? '', 'https://t.me/') && str_starts_with($lv['viber'] ?? '', 'https://')
  && ($km['till'] ?? 0) === 30 && ($bv['till'] ?? 0) === 25 && ($bv['price'] ?? null) === 1823.59
  && ($od['cab'] ?? '') === 'https://cabinet.teplo.od.ua/' && ($od['abon'] ?? null) === 21.17 && !isset($od['till']), [$lv['till'] ?? null, $km['till'] ?? null, $bv['till'] ?? null, $od]);
// 128-а: тепло ще 6 громад — постачальник з prozorro/ЄДР, «одне число», ціна з платіжки (мораторій)
$h128 = ['Біла Церква, вул. Ярослава Мудрого, 1' => 'Білоцерківтепломережа', 'Бориспіль, вул. Київський Шлях, 1' => 'Бориспільтепломережа', 'Фастів, вул. Соборна, 1' => 'Фастівтепломережа',
  'Ізмаїл, просп. Миру, 1' => 'Ізмаїлтеплокомуненерго', 'Дрогобич, вул. Шевченка, 1' => 'Дрогобичтеплоенерго', 'Стрий, вул. Шевченка, 1' => 'Стрийтеплоенерго'];
// 129-а: ціна населенню знайдена — Біла Церква (minfin, НКРЕКП 2021) і Бориспіль (рішення № 871); решта — з платіжки
$P129 = ['Біла Церква, вул. Ярослава Мудрого, 1' => 1823.29, 'Бориспіль, вул. Київський Шлях, 1' => 1762.76];
$bad128 = []; foreach ($h128 as $ad => $org) { $x = $H($ad); if (!str_contains($x['org'] ?? '', $org) || !str_contains($x['how'] ?? '', 'одне число') || ($x['price'] ?? null) !== ($P129[$ad] ?? null) || empty($x['src_ru'])) $bad128[$ad] = $x['org'] ?? null; }
ok('довідник тепла 128-ї: Біла Церква, Бориспіль, Фастів, Ізмаїл, Дрогобич, Стрий — постачальник, «одне число», ціна з платіжки, джерело', !$bad128 && str_contains(json_encode($H('Ізмаїл, просп. Миру, 1')['phones'] ?? []), '04841'), $bad128);
$root = dirname(__DIR__); $mf = json_decode((string)@file_get_contents("$root/web/icon/manifest.json"), true);
$si = (string)file_get_contents("$root/web/src/index.html");
ok('логотип: favicon.ico і apple-touch-icon у корені, manifest з іконками, що існують, посилання в <head>, пак ZIP',
  is_file("$root/favicon.ico") && is_file("$root/apple-touch-icon.png") && is_array($mf) && count($mf['icons'] ?? []) >= 3
  && !array_filter($mf['icons'], fn($i) => !is_file("$root/web/icon/" . $i['src'])) && str_contains($si, 'rel="manifest" href="web/icon/manifest.json"')
  && str_contains($si, 'rel="icon" href="web/icon/favicon.svg"') && filesize("$root/web/icon/peredai-icons.zip") > 100000, $mf);

// 141-а: дві функції з одним ім'ям на верхньому рівні app.js — друга тихо підміняє першу (так зламався рядок строку на картках: dueSoon)
preg_match_all('/^  function\s+([A-Za-z_$][\w$]*)\s*\(/m', (string)file_get_contents("$root/web/src/app.js"), $mm);
$dupFn = array_keys(array_filter(array_count_values($mm[1]), fn($c) => $c > 1));
ok('app.js: немає двох функцій верхнього рівня з одним ім\'ям (' . count($mm[1]) . ')', !$dupFn && count($mm[1]) > 300, $dupFn);
// 189-а: ico('key') без значка в ICONS — у кнопці «Підключити вхід ХТМ цієї квартири» стояло слово «undefined»
$appSrc = (string)file_get_contents("$root/web/src/app.js"); $icAt = strpos($appSrc, '  var ICONS = {'); $icBody = substr($appSrc, $icAt, strpos($appSrc, "\n  };", $icAt) - $icAt);
preg_match_all("/([\\w-]+)'?:\\s*'</", $icBody, $icHave); preg_match_all("/ico\\('([\\w-]+)'/", $appSrc, $icUsed);
$icMiss = array_values(array_diff(array_unique($icUsed[1]), $icHave[1]));
ok('app.js: кожен ico(\'…\') є в ICONS (' . count(array_unique($icUsed[1])) . ' значків)', !$icMiss && count($icHave[1]) > 50, $icMiss);
// 143-я (скрин власника 14.11: «від {d}» під ціною світла): mp_from був двічі — ціна ({s}) і monobank ({d}), другий тихо підміняв перший; так само bc_vk / bc_heat.
// Ключі мови рахуємо простим розбором (рядки в лапках пропускаємо), кожну мову окремо
$i18 = (string)file_get_contents("$root/web/src/i18n.js"); $ruAt = strpos($i18, "\n    ru: {");
$i18keys = function (string $txt): array { $out = []; $n = strlen($txt); $q = '';
  for ($i = 0; $i < $n; $i++) { $c = $txt[$i];
    if ($q !== '') { if ($c === '\\') { $i++; continue; } if ($c === $q) $q = ''; continue; }
    if ($c === "'" || $c === '"' || $c === '`') { $q = $c; continue; }
    if (preg_match('/\G([A-Za-z_]\w*)\s*:/', $txt, $m, 0, $i) && ($i === 0 || strpbrk($txt[$i - 1], " \n\t,{") !== false)) { $out[] = $m[1]; $i += strlen($m[0]) - 1; } }
  return $out; };
$dupUk = array_keys(array_filter(array_count_values($i18keys(substr($i18, 0, $ruAt))), fn($c) => $c > 1));
$ruEnd = strpos($i18, "\n  };", $ruAt); $dupRu = array_keys(array_filter(array_count_values($i18keys(substr($i18, $ruAt + 10, ($ruEnd ?: strlen($i18)) - $ruAt - 10))), fn($c) => $c > 1));
ok('i18n: у кожній мові ключ один раз (інакше другий тихо підміняє перший)', !$dupUk && !$dupRu, [$dupUk, $dupRu]);

// 147-я: каталог постачальників для пошуку в «Кому платите» і вибір людини — головніший за адресу в нагадуваннях
Providers::reset(); $cw = Providers::catalog('water'); $ce = Providers::catalog('elec'); $cg = Providers::catalog('gas');
$bu = array_values(array_filter($cw['items'], fn($x) => str_contains($x['o'], 'Бучасервіс')))[0] ?? null;
ok('каталог: вода — сотні постачальників, Бучасервіс з містом Буча і пунктом для /api/providers; світло — 7 областей (193-я: + Запоріжжяелектропостачання); газ — з оператором ГРМ',
  count($cw['items']) > 100 && $bu && in_array('Буча', $bu['t'], true) && $bu['n'] !== '' && $bu['h'] !== '' && count($ce['items']) === 7 && count(array_filter($cg['items'], fn($x) => !empty($x['g']))) >= 5 && Providers::catalog('xxx')['items'] === []);
$lvi = array_values(array_filter($ce['items'], fn($x) => str_contains($x['o'], 'Львівенергозбут')))[0];
$pv = Reminders::placeProv(['address' => '', 'prov' => ['elec' => ['own' => 0, 'sel' => ['o' => $lvi['o'], 'n' => $lvi['n'], 'h' => $lvi['h']]], 'water' => ['own' => 0, 'sel' => ['o' => $bu['o'], 'n' => $bu['n'], 'h' => $bu['h']]]]]);
ok('нагадування: обраний у довіднику постачальник — замість харківського (світло — Львівенергозбут, вода — Бучасервіс з вікном, не Харківводоканал)',
  str_contains((string)$pv['elec'], 'Львівенергозбут') && str_contains((string)$pv['water'], 'Бучасервіс') && $pv['hvk'] === false && !empty($pv['win']['water']), $pv);

// 149-я: сторінки «Як зняти показання <модель>» (план конкурентів, п. 1) — дані не відстали від models.js, сторінки й sitemap
require_once "$root/app/seo.php"; require_once "$root/app/calc.php";
$sj = json_decode((string)file_get_contents("$root/app/data/seo/models.json"), true);
$srcNow = substr(md5(implode("\n", array_map(fn($f) => (string)file_get_contents("$root/$f"), ['web/src/models.js', 'web/src/rules.js', 'web/src/i18n.js']))), 0, 12);
ok('seo: models.json зібраний з поточних models.js / rules.js / i18n.js (інакше — node tools_seo.cjs)', ($sj['src'] ?? '') === $srcNow, [$sj['src'] ?? null, $srcNow]);
$sp = Seo::render('uk', 'sharky774', '', 'https://peredai.com.ua/'); $sr = Seo::render('ru', 't330', '', 'https://peredai.com.ua/'); $si2 = Seo::render('uk', '', '', 'https://peredai.com.ua/');
ok('seo: сторінка моделі — заголовок, кроки словами, hreflang, HowTo, без <script> крім ld+json; ru — по-російськи; невідома — null; список — 37',
  count($sj['models'] ?? []) === 37 && str_contains((string)$sp, '<h1>Як зняти показання SHARKY 774</h1>') && str_contains((string)$sp, 'Натисніть кнопку 2 рази')
  && str_contains((string)$sp, 'hreflang="ru" href="https://peredai.com.ua/ru/kak-snyat-pokazaniya/sharky774"') && str_contains((string)$sp, '"@type":"HowTo"')
  && preg_match_all('~<script~', (string)$sp) === 2 && preg_match_all('~<script type="application/ld\+json">~', (string)$sp) === 2 && str_contains((string)$sr, 'Зажмите кнопку и держите больше 3 с') && Seo::render('uk', 'nope', '', 'https://x/') === null
  && substr_count((string)$si2, '<li><a href="/yak-znyaty-pokaznannya/') === 37 && Seo::match('/ru/kak-snyat-pokazaniya/t330') === ['ru', 't330', 'm'] && Seo::match('/yak-znyaty-pokaznannya/../x') === null);
$hs = Seo::hroms(); $hb = (string)Seo::render('uk', 'bucha', '', 'https://peredai.com.ua/', 'h'); $hk = (string)Seo::render('ru', 'kharkiv', '', 'https://peredai.com.ua/', 'h');
$hi = (string)Seo::render('uk', '', '', 'https://peredai.com.ua/', 'h');
ok('seo: громади — 374 адреси латиницею (КМУ № 55; 193-я: + 25 громад Запоріжжя, окуповані — без сторінки), Буча: Бучасервіс з тарифом, вікно «з 25 по 30», «відправить сам»; Харків ru: ХТМ «с 5 по 25», Водоканал «с 1 по 20»; список — 374; невідома — null',
  count($hs) === 374 && isset($hs['bucha'], $hs['kharkiv'], $hs['bila-tserkva'], $hs['zaporizhzhia']) && !isset($hs['melitopol']) && Seo::translit('Згурівка') === 'zghurivka' && Seo::translit('Яготин') === 'yahotyn'
  && str_contains($hb, 'КП «Бучасервіс»') && str_contains($hb, '20,47') && str_contains($hb, 'Показання: з 25 по 30 число') && str_contains($hb, 'передай відправить показання сам')
  && str_contains($hk, 'Показания: с 5 по 25 число') && str_contains($hk, 'Показания: с 1 по 20 число') && !str_contains($hk, 'натисн') && substr_count($hi, '<li><a href="/kudy-peredaty/') === 374
  && Seo::render('uk', 'nope', '', 'https://x/', 'h') === null && Seo::match('/ru/kuda-peredat/bucha') === ['ru', 'bucha', 'h'], [count($hs), mb_substr(strip_tags($hb), 0, 300)]);
$hku = (string)Seo::render('uk', 'kharkiv', '', 'https://peredai.com.ua/', 'h');
ok('seo: підстава ціни (170-а) — Харків: «Підстава: рішення виконкому Харківської міської ради від 23.09.2026 № 509» після тарифу 48,63; ru — «Основание:»; Буча — рішення № 6249',
  str_contains($hku, 'Тариф: вода 48,63') && str_contains($hku, 'Підстава: рішення виконкому Харківської міської ради від 23.09.2026 № 509') && strpos($hku, 'Тариф: вода 48,63') < strpos($hku, 'Підстава: рішення')
  && str_contains($hk, 'Основание: рішення виконкому Харківської міської ради від 23.09.2026 № 509') && str_contains($hb, 'Підстава: рішення виконкому Бучанської міської ради № 6249'), mb_substr(strip_tags($hku), 0, 600));
// 152-а: сторінки постачальників (план конкурентів, п. 7) — під запити «<постачальник> передати показання»
$pv = Seo::provs(); $pslugs = array_keys($pv);
$pko = (string)Seo::render('uk', 'kharkivoblenerho', '', 'https://peredai.com.ua/', 'p'); $png = (string)Seo::render('ru', 'naftohaz-ukrainy', '', 'https://peredai.com.ua/', 'p');
$pix = (string)Seo::render('uk', '', '', 'https://peredai.com.ua/', 'p'); $pvk = (string)Seo::render('uk', 'kharkivvodokanal', '', 'https://peredai.com.ua/', 'p');
ok('seo: постачальники — ≥ 380 сторінок (організації й оператори мереж), адреси латиницею без повторів; Харківобленерго — оператор мережі з каналами й посиланнями на Харківенергозбут і громади; Нафтогаз ru — ГРМ окремими картками; список — усі',
  count($pv) >= 380 && count(array_unique($pslugs)) === count($pslugs) && !array_filter($pslugs, fn($x) => !preg_match('~^[a-z0-9-]{2,70}$~', $x))
  && in_array('net', $pv['kharkivoblenerho']['roles'] ?? [], true) && isset($pv['kharkivvodokanal'], $pv['yasno'], $pv['naftohaz-ukrainy'], $pv['hazmerezhi-kharkivska-filiia'])
  && str_contains($pko, '<title>АТ «Харківобленерго» — як передати показання світла</title>') && str_contains($pko, 'ХарківОбленергоБот') && str_contains($pko, 'href="/postachalnyky/kharkivenerhozbut"')
  && str_contains($pko, 'href="/kudy-peredaty/kharkiv"') && str_contains($pko, 'hreflang="ru" href="https://peredai.com.ua/ru/postavshchiki/kharkivoblenerho"') && !preg_match('~<script(?! type="application/ld\+json")~', $pko)
  && str_contains($png, 'href="/ru/postavshchiki/odesahaz"') && substr_count($png, '<section class="card kc">') >= 5 && str_contains($png, '«Куб»')
  && str_contains($pvk, 'Показання: з 1 по 20 число') && !array_filter($pslugs, fn($x) => !str_contains($pix, 'href="/postachalnyky/' . $x . '"'))
  && Seo::match('/ru/postavshchiki/yasno') === ['ru', 'yasno', 'p'] && Seo::render('uk', 'nope', '', 'https://x/', 'p') === null && str_contains($hb, 'href="/postachalnyky/buchaservis"'),
  [count($pv), mb_substr(strip_tags($pko), 0, 200)]);
// 154-а: хлібні крихти для пошуку — BreadcrumbList з видимих nav.bc і h1, абсолютні адреси без #якорів; інших <script>, крім ld+json, немає
$bcj = function (string $h) { return preg_match('~<script type="application/ld\+json">(\{"@context":"https://schema.org","@type":"BreadcrumbList".*?)</script>~', $h, $m) ? json_decode($m[1], true) : null; };
$bvk = $bcj($pvk); $bhk = $bcj((string)Seo::render('uk', 'kharkiv', '', 'https://peredai.com.ua/', 'h')); $bsp = $bcj((string)$sp);
ok('seo: крихти — постачальник (передай › Постачальники › КП «Харківводоканал»), громада без #області, модель; лише ld+json-скрипти',
  $bvk && array_column($bvk['itemListElement'], 'name') === ['передай', 'Постачальники', 'КП «Харківводоканал»'] && $bvk['itemListElement'][2]['item'] === 'https://peredai.com.ua/postachalnyky/kharkivvodokanal'
  && $bvk['itemListElement'][0]['item'] === 'https://peredai.com.ua/' && $bhk && $bhk['itemListElement'][1]['item'] === 'https://peredai.com.ua/kudy-peredaty' && count($bhk['itemListElement']) === 3
  && $bsp && count($bsp['itemListElement']) === 3 && preg_match_all('~<script(?! type="application/ld\+json")~', $pko . $pvk . $hb . $hk) === 0, [$bvk, $bhk]);
// 154-а: «Увійти через Apple» — перевірка identityToken (RS256 ключами JWKS, iss, aud = Bundle ID, exp, nonce = sha256)
$apk = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); $apd = openssl_pkey_get_details($apk);
$b64u = fn(string $x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
$apJwks = [['kty' => 'RSA', 'kid' => 'K1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64u($apd['rsa']['n']), 'e' => $b64u($apd['rsa']['e'])]];
$apTok = function (array $claims, string $kid = 'K1') use ($apk, $b64u) { $h = $b64u(json_encode(['alg' => 'RS256', 'kid' => $kid])); $c = $b64u(json_encode($claims));
  openssl_sign($h . '.' . $c, $sig, $apk, OPENSSL_ALGO_SHA256); return $h . '.' . $c . '.' . $b64u($sig); };
$apNow = 1800000000; $apBase = ['iss' => 'https://appleid.apple.com', 'aud' => 'ua.com.peredai.app', 'exp' => $apNow + 600, 'iat' => $apNow, 'sub' => '001234.abcd.1111', 'email' => 'X@privaterelay.appleid.com', 'is_private_email' => 'true', 'nonce' => hash('sha256', 'n-1')];
$apErr = function (callable $f) { try { $f(); return 'ok'; } catch (HttpError $e) { return $e->err; } };
$apOk = Apple::verify($apTok($apBase), $apJwks, Apple::AUD, 'n-1', $apNow);
ok('apple: дійсний токен → sub, e-mail малими, «прихований» e-mail; чужий aud, прострочений, інший ключ, чужий nonce, підробка — відмова',
  $apOk === ['sub' => '001234.abcd.1111', 'email' => 'x@privaterelay.appleid.com', 'relay' => true]
  && $apErr(fn() => Apple::verify($apTok(['aud' => 'com.other.app'] + $apBase), $apJwks, Apple::AUD, 'n-1', $apNow)) === 'apple_bad_audience'
  && $apErr(fn() => Apple::verify($apTok(['exp' => $apNow - 3600] + $apBase), $apJwks, Apple::AUD, 'n-1', $apNow)) === 'apple_expired'
  && $apErr(fn() => Apple::verify($apTok($apBase, 'K2'), $apJwks, Apple::AUD, 'n-1', $apNow)) === 'apple_unknown_key'
  && $apErr(fn() => Apple::verify($apTok($apBase), $apJwks, Apple::AUD, 'n-2', $apNow)) === 'apple_bad_nonce'
  && $apErr(fn() => Apple::verify($apTok(['iss' => 'https://evil.example'] + $apBase), $apJwks, Apple::AUD, 'n-1', $apNow)) === 'apple_bad_issuer'
  && $apErr(fn() => Apple::verify(preg_replace('~\.([^.]+)\.~', '.' . $b64u(json_encode(['sub' => 'другий'] + $apBase)) . '.', $apTok($apBase)), $apJwks, Apple::AUD, 'n-1', $apNow)) === 'apple_bad_signature'
  && $apErr(fn() => Apple::verify('abc', $apJwks, Apple::AUD, null, $apNow)) === 'apple_bad_token'
  && openssl_pkey_get_public(Apple::pem($apJwks[0]['n'], $apJwks[0]['e'])) !== false, $apOk);
ok('seo: sitemap — головна + пари: 38 (моделі) + 6 (комуналка: Харків, Київ, Одеса, Львів, Хмельницький — 177-а, Запоріжжя — 193-я) + 4 (калькулятори) + 375 (громади) + 1 + постачальники', count(Seo::pairs()) === 38 + 6 + 4 + 375 + 1 + count($pv)
  && in_array([Seo::KUK . '/kharkiv', Seo::KRU . '/kharkiv'], Seo::pairs(), true) && in_array([Seo::KUK . '/lviv', Seo::KRU . '/lviv'], Seo::pairs(), true), count(Seo::pairs()));
// 170-а: калькулятори сторінками (вода КМУ № 690, світло зони, газ + розподіл)
$cw = Calc::water(5.0, 3.0, ['supply' => 48.629, 'drain' => 20.61, 'hot' => 86.32]); $cw0 = Calc::water(4.0, 0.0, ['supply' => null, 'drain' => null]);
$cwn = Calc::water(2.0, 1.0, ['supply' => 30, 'drain' => 0, 'hot' => 90]); $cwo = Calc::water(1.0, null, ['supply' => 30, 'drain' => 10], ['s' => 40.0]);
$ce = Calc::elec(2, ['day' => 150, 'night' => 80], 4.32); $ce3 = Calc::elec(3, ['peak' => 10, 'half' => 10, 'night' => 10], 4.32);
$cg = Calc::gas(50.0, 7.96, 1200.0, 0.516); $cg0 = Calc::gas(50.0, 7.96, null, 0.516);
ok('калькулятори: вода — холодна 5 × 48,629 + гаряча 3 × 86,32 + водовідведення 8 × 20,61 = 666,99; невідомий тариф — need s/d; водовідведення 0 — без рядка; своя ціна главніша; світло день/ніч 820,80, три зони 125,28; газ 398 + 51,60',
  abs($cw['total'] - 666.985) < 0.0001 && array_column($cw['rows'], 0) === ['cold', 'hot', 'drain'] && $cw['rows'][2][1] === 8.0 && $cw0['need'] === ['s', 'd'] && $cw0['total'] == 0
  && array_column($cwn['rows'], 0) === ['cold', 'hot'] && abs($cwo['total'] - 50) < 1e-9 && abs($ce['total'] - 820.8) < 1e-9 && abs($ce3['total'] - (10 * 4.32 * 1.5 + 10 * 4.32 + 10 * 4.32 * 0.4)) < 1e-9
  && abs($cg['total'] - 449.6) < 1e-9 && $cg['distMonth'] === 51.6 && $cg0['distMonth'] === null && count($cg0['rows']) === 1
  && Calc::num('5,5') === 5.5 && Calc::num('-1') === null && Calc::num('abc') === null && Calc::num('') === null, [$cw['total'], $ce3['total'], $cg]);
Seo::$q = ['h' => 'kharkiv', 'c' => '5', 'g' => '3']; $cv = (string)Seo::render('uk', 'voda', '', 'https://peredai.com.ua/', 'c');
Seo::$q = ['z' => '2', 'day' => '150', 'night' => '80']; $cs = (string)Seo::render('ru', 'svet', '', 'https://peredai.com.ua/', 'c');
Seo::$q = []; $ci = (string)Seo::render('uk', '', '', 'https://peredai.com.ua/', 'c'); $cgz = (string)Seo::render('uk', 'gaz', '', 'https://peredai.com.ua/', 'c');
ok('калькулятори: сторінки — вода Харкова з параметрами «666,99 ₴», підстава № 509, «з 01.01.2027 … 770,42», noindex, canonical без параметрів; ru /svet — 820,80; список і газ — index; форма GET, без скриптів; match /svet лише ru',
  str_contains($cv, 'Разом за місяць: 666,99 ₴') && str_contains($cv, 'Підстава: рішення виконкому Харківської міської ради від 23.09.2026 № 509') && str_contains($cv, '770,42 ₴')
  && str_contains($cv, 'content="noindex, follow"') && str_contains($cv, '<link rel="canonical" href="https://peredai.com.ua/kalkulyator/voda">') && str_contains($cs, 'Итого за месяц: 820,80 ₴')
  && str_contains($ci, 'content="index, follow"') && str_contains($ci, '/kalkulyator/svitlo') && str_contains($cgz, '<form class="card" method="get"') && str_contains($cgz, '0,516')
  && preg_match_all('~<script~', $cv) === preg_match_all('~<script type="application/ld\+json">~', $cv) && Seo::match('/ru/kalkulyator/svet') === ['ru', 'svet', 'c'] && Seo::match('/kalkulyator/svet') === null
  && Seo::match('/kalkulyator') === ['uk', '', 'c'] && in_array([Calc::UK . '/svitlo', Calc::RU . '/svet'], Seo::pairs(), true), mb_substr(strip_tags($cv), 0, 300));
$llm = Seo::llms('https://peredai.com.ua/');
ok('llms.txt (170-а): заголовок з доменом із запиту, цитата-суть, розділи (громади, комуналка Харкова, постачальники, моделі, ru, Optional) — повні адреси; числа живцем',
  str_starts_with($llm, "# передай (peredai.com.ua)\n\n> ") && str_contains($llm, '- [Куди передати показання — за громадами](https://peredai.com.ua/kudy-peredaty): ' . count(Seo::hroms()) . ' громад')
  && str_contains($llm, '(https://peredai.com.ua/komunalka/kharkiv)') && str_contains($llm, '(https://peredai.com.ua/ru/kak-snyat-pokazaniya)') && str_contains($llm, "\n## Optional\n")
  && str_contains($llm, count(Seo::provs()) . ' постачальників') && str_contains(Seo::llms('http://127.0.0.1:8013/'), '# передай (127.0.0.1)'), mb_substr($llm, 0, 200));
// 170-а: «Комуналка в Харкові: куди передати показники» — шпаргалка, картки з підставою ціни, FAQPage; ru; громади/постачальники — «комуналка» й «передати показники»
$ku = (string)Seo::render('uk', 'kharkiv', '', 'https://peredai.com.ua/', 'k'); $kr = (string)Seo::render('ru', 'kharkiv', '', 'https://peredai.com.ua/', 'k');
$kt = fn(string $h) => preg_match('~<title>(.*?)</title>~', $h, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
$hku2 = (string)Seo::render('uk', 'kharkiv', '', 'https://peredai.com.ua/', 'h'); $hbu = (string)Seo::render('uk', 'bucha', '', 'https://peredai.com.ua/', 'h');
$kyu = (string)Seo::render('uk', 'kyiv', '', 'https://peredai.com.ua/', 'h'); $pko2 = $pko;
ok('seo: комуналка Харкова — title «Комуналка в Харкові: куди передати показники…», шпаргалка (обленерго 1–3, Водоканал 1–20, ХТМ 5–25, газ 1–5), «Підстава: рішення … № 509», FAQPage з тими ж питаннями, лише ld+json; ru; /komunalka/poltava — 404; match',
  $kt($ku) === 'Комуналка в Харкові: куди передати показники — світло, вода, газ, тепло' && str_contains($ku, 'з 1 по 20 число') && str_contains($ku, 'з 5 по 25 число') && str_contains($ku, 'останні 2 дні місяця і з 1 по 3 число')
  && str_contains($ku, 'з 1 по 5 число') && str_contains($ku, 'Підстава: рішення виконкому Харківської міської ради від 23.09.2026 № 509') && str_contains($ku, '"@type":"FAQPage"') && str_contains($ku, 'Скільки коштує вода в Харкові?')
  && str_contains($ku, '"@type":"BreadcrumbList"') && preg_match_all('~<script~', $ku) === preg_match_all('~<script type="application/ld\+json">~', $ku) && !str_contains($ku, 'натисн')
  && $kt($kr) === 'Коммуналка в Харькове: куда передать показания — свет, вода, газ, тепло' && str_contains($kr, 'Сколько стоит вода в Харькове?') && str_contains($kr, 'Основание: рішення')
  && Seo::match('/komunalka/kharkiv') === ['uk', 'kharkiv', 'k'] && Seo::match('/ru/kommunalka/kharkiv/') === ['ru', 'kharkiv', 'k'] && Seo::match('/komunalka/poltava') === null && Seo::render('uk', 'poltava', '', 'https://x/', 'k') === null, [$kt($ku), $kt($kr)]);
// 177-а: «Комуналка в …» Києва, Одеси, Львова, Хмельницького — з довідника: вікна (win/till), «як» (how), тарифи з підставою (doc), гаряча (hotOrg), робот (via)
$kom = []; foreach (['kyiv', 'odesa', 'lviv', 'khmelnytskyi'] as $sl) foreach (['uk', 'ru'] as $l) $kom[$sl . $l] = (string)Seo::render($l, $sl, '', 'https://peredai.com.ua/', 'k');
$kfaq = fn(string $h) => preg_match('~"@type":"FAQPage".*?</script>~s', $h, $m) ? substr_count($m[0], '"@type":"Question"') : 0;
ok('seo: комуналка Києва, Одеси, Львова, Хмельницького — з довідника: «у Львові» / «во Львове»; вікна (Київ, світло з 30 по 3; Одеса, вода з 1 по 4; Хмельницький, тепло до 30), гаряча — Київтеплоенерго 97,89, тариф 36,708 (три знаки), тепло з підставою № 1612; Львів — «передасть сам» листом (Львівобленерго, Львівводоканал); FAQPage = питання на сторінці; без «натисн»; Seo::match',
  $kt($kom['lvivuk']) === 'Комуналка у Львові: куди передати показники — світло, вода, газ, тепло' && $kt($kom['lvivru']) === 'Коммуналка во Львове: куда передать показания — свет, вода, газ, тепло'
  && $kt($kom['kyivuk']) === 'Комуналка в Києві: куди передати показники — світло, вода, газ, тепло' && str_contains($kom['kyivuk'], 'з 30 числа по 3 число наступного місяця')
  && str_contains($kom['kyivuk'], 'Гаряча вода — 97,89 ₴ за м³ (КП «Київтеплоенерго»)') && str_contains($kom['odesauk'], 'з 1 по 4 число') && str_contains($kom['khmelnytskyiuk'], 'до 30 числа')
  && str_contains($kom['khmelnytskyiuk'], 'Підстава: рішення виконкому Хмельницької МР № 1612 від 22.10.2026') && str_contains($kom['lvivuk'], '36,036 ₴ за м³ води')
  && str_contains($kom['lvivuk'], 'передасть показання Львівобленерго сам, листом на e-mail постачальника') && !str_contains($kom['kyivuk'], 'передасть показання')
  && array_sum(array_map(fn($h) => (int)!str_contains($h, 'натисн') && $kfaq($h) >= 5 && $kfaq($h) === substr_count($h, '<h3>') && preg_match_all('~<script~', $h) === preg_match_all('~<script type="application/ld\+json">~', $h), $kom)) === 8
  && $kfaq($kom['kyivru']) === $kfaq($kom['kyivuk']) && $kfaq($kom['lvivru']) === $kfaq($kom['lvivuk'])
  && Seo::match('/komunalka/kyiv') === ['uk', 'kyiv', 'k'] && Seo::match('/ru/kommunalka/khmelnytskyi') === ['ru', 'khmelnytskyi', 'k'] && str_contains($kom['odesauk'], 'href="/kudy-peredaty/odesa"'),
  array_map(fn($h) => [$kt($h), $kfaq($h), substr_count($h, '<h3>')], $kom));
ok('seo: громади й постачальники — «комуналка» й «передати показники» в title/description; Київ — без «(м. Київ)»; Харків громада → посилання на «Комуналка в Харкові»',
  $kt($hku2) === 'Комуналка Харків (Харківська обл.): куди передати показники — світло, вода, газ, тепло' && str_contains($hbu, 'Куди й до якого числа передати показники лічильників у Буча')
  && $kt($kyu) === 'Комуналка Київ: куди передати показники — світло, вода, газ, тепло' && str_contains($hku2, 'href="/komunalka/kharkiv"')
  && str_contains($pko2, 'передати показники лічильників, тарифи на комуналку'), [$kt($hku2), $kt($kyu)]);
ok('seo: стара адреса постачальника (Search Console 404 /ru/postavshchiki/savynske) → 301 на нинішню, громада — так само, немає — null', Seo::moved('p', 'savynske') === 'savynske-savyntsi' && Seo::path('ru', 'p', 'savynske-savyntsi') === '/ru/postavshchiki/savynske-savyntsi' && Seo::moved('p', 'nema-takogo') === null && Seo::moved('m', 'sharky') === null);

// 172-я (владелец 18.11 05:13: «грн везде заменить на символ гривны»): у текстах для людей — «₴» («1 234 ₴», «₴/м³»).
// «грн» лишається лише там, що йде в банк (призначення платежу my_purp_def, «Скопіювати все» — рядок з «для банку»),
// і в розборі чужих сторінок (htmsvc.php — кабінет ХТМ пише «грн»). Новий текст з «грн» — помилка цього тесту.
$uahBad = [];
foreach (array_merge(glob(__DIR__ . '/../web/src/*.js'), glob(__DIR__ . '/../app/*.php'), [__DIR__ . '/../web/admin.html']) as $f) {
  if (in_array(basename($f), ['htmsvc.php', 'tarwatch.php'], true)) continue;   // розбір чужих сторінок: кабінет ХТМ, сторінки «Тарифи» КП (194-я) пишуть «грн»
  foreach (file($f) as $i => $l) {
    if (!preg_match('/(?<![\p{Cyrillic}])грн(?![\p{Cyrillic}])/u', $l) || str_contains($l, 'my_purp_def') || str_contains($l, 'для банку')) continue;
    if (preg_match('~^\s*(//|\*|/\*)~', $l)) continue;  // коментарі
    $uahBad[] = basename($f) . ':' . ($i + 1);
  }
}
$uahData = 0; foreach (glob(__DIR__ . '/../app/data/*.json') as $f) $uahData += preg_match_all('/(?<![\p{Cyrillic}])грн(?![\p{Cyrillic}])/u', file_get_contents($f));
ok('₴ замість «грн» (172-а): у JS/PHP/admin і довіднику немає «грн», крім банку (призначення, «Скопіювати все») і розбору ХТМ та сторінок КП (194-я)',
  !$uahBad && !$uahData && str_contains(file_get_contents(__DIR__ . '/../web/src/i18n.js'), "{сума} грн"), [$uahBad, $uahData]);

// 181-я: жива форма ХТМ «три часи» 22.11.2026 (/api/health → htmcab.form): Fd — TimeProstoya, Pd — TimeRash (за підписом)
$lf = []; foreach (['LastDtPok' => 'Дата зняття показань', 'LastValuePok' => 'Накопичена енергія, ГКал', 'LastRashPok' => 'Обсяг', 'HeatRash' => 'Миттєва витрата', 'HeatPower' => 'Теплова потужність', 'TempPod' => 'Температура подачі',
  'TempO' => 'Температура повернення', 'LastTimePok' => 'Час напрацювання (Bd)', 'TimeProstoya' => 'Час простою (Fd)', 'TimeRash' => 'Час роботи з витратою (Pd)', 'ErrorKod' => 'Код помилки'] as $nm => $lb) $lf[] = ['name' => $nm, 'type' => 'text', 'lbl' => $lb];
foreach ([['Comment', 'text'], ['phone', 'text'], ['email', 'text'], ['send', 'submit']] as [$nm, $ty]) $lf[] = ['name' => $nm, 'type' => $ty, 'lbl' => ''];
$lp = HtmCab::plan($lf);
ok('ХТМ «три часи»: TimeProstoya — час простою (errHours), TimeRash — Pd; форма зрозуміла', $lp['match'] && $lp['times3'] && ($lp['roles']['TimeProstoya'] ?? '') === 'errHours' && ($lp['roles']['TimeRash'] ?? '') === 'flowHours', $lp);


// 194-я (владелец 27.11): слежение за тарифами без токенов — TarWatch. minfin (вода/газ — с датой, тепло — против прошлого снимка), страница «Тарифи» КП (`tar`):
// изменение → tar_changes, владельцу в Telegram один раз; «Принять в справочник» → next {from, …, doc, url} (плашка и бот за 45 дней со ссылкой), «Игнорировать».
$mfHtml = function (string $cap, array $regs, string $cls = 'grid'): string {
  $h = '<html><head><meta charset="utf-8"><title>Тарифи</title></head><body><table class="' . $cls . '"><caption>' . $cap . '</caption><tr><th rowspan="2">Постачальник</th><th colspan="4">Тариф</th></tr>';
  foreach ($regs as $reg => $rows) { $h .= '<tr><th colspan="6" class="region normal">' . $reg . '</th></tr>'; foreach ($rows as $r) $h .= '<tr>' . implode('', array_map(fn($c) => '<td class="smaller">' . $c . '</td>', $r)) . '</tr>'; }
  return $h . '</table></body></html>';
};
$WAT = 'https://index.minfin.com.ua/ua/tariff/water/'; $GAS = 'https://index.minfin.com.ua/ua/tariff/gas/distrib/'; $HEA = 'https://index.minfin.com.ua/ua/tariff/heating/';
$TW = [];   // url → html
CabWeb::$http = function ($m, $u, $b, $c, $h) use (&$TW) { return isset($TW[$u]) ? ['code' => 200, 'body' => $TW[$u]] : ['code' => 404, 'body' => 'nf']; };
TarWatch::$now = strtotime('2026-11-27 10:00:00 UTC'); Providers::$today = '2026-11-27';
$TW[$WAT] = $mfHtml('Тарифи на централізоване водопостачання та водовідведення (для населення)', [
  'Запорізька обл.' => [['КП "Водо&shy;канал" Запоріжжя', '41,688', '27,684', '', '69,372', 'з 01.06.2026']],
  'Одеська обл.' => [['ТОВ "Інфокс" ("Інфоксводоканал")', '36,708', '28,836', '', '65,544', 'з 15.08.2026']],
  'Хмельницька обл.' => [['КП "Міськтепловоденергія" (Кам\'янець-Подільський)', '29,028', '26,184', '', '55,212', 'з 15.07.2026']],
  'Полтавська обл.' => [['КП "Полтававодоканал"', '46,800', '36,912', '', '83,712', 'з 01.08.2026']],
  'Львівська обл.' => [['ЛМКП "Львівводоканал"', '36,036', '20,340', '', '56,376', 'з 01.08.2026']]]);   // 195-я: Сокільники (стоки null) — не сигнал
$TW[$GAS] = $mfHtml('Вартість доставки газу операторами ГРМз 1.11.2026', ['Харківська обл.' => [['"Газмережі", Харківська міська філія', '0,516'], ['"Газмережі", Харківська філія', '2,388']], 'Київська обл.' => [['ПАТ "Київгаз"', '0,384']]]);
$TW[$HEA] = $mfHtml('Тарифи на централізоване опалення для населення(на 1 лютого 2021 року)', ['Харківська обл.' => [['КП "Харківські теплові мережі"', 'одноставковий', '1748,47', '']],
  'Львівська обл.' => [['ЛМКП "Львівтеплоенерго"', 'двоставковий', '', ''], ['умовно-змінна частина', '1363,44', '']]], 'grid2');
$pw = TarWatch::mfParse($TW[$WAT]); $ph = TarWatch::mfParse($TW[$HEA]); $pg = TarWatch::mfParse($TW[$GAS]);
ok('194-я: minfin — область з th.region, назва без м’якого переносу, числа й «з 01.06.2026»; тепло двоставкове — two, «умовно-змінна» пропущено; газ — дата з підпису таблиці',
  $pw[0] === ['reg' => 'Запорізька обл.', 'org' => 'КП "Водоканал" Запоріжжя', 'n' => [41.688, 27.684, 69.372], 'from' => '2026-06-01', 'two' => false]
  && count($ph) === 2 && $ph[0]['n'] === [1748.47] && $ph[1]['two'] === true && $ph[1]['n'] === [] && $pg[1]['from'] === '2026-11-01' && $pg[1]['n'] === [2.388], [$pw[0], $ph, $pg[1]]);
ok('194-я: той самий постачальник — «КП «Водоканал» (м. Запоріжжя)» = «КП "Водоканал" Запоріжжя», «Інфоксводоканал» ⊂ «Інфокс (Інфоксводоканал)»; газ — лише однакові (міська ≠ обласна філія); «КП «Водоканал»» ≠ запорізький',
  TarWatch::same('КП «Водоканал» (м. Запоріжжя)', 'КП "Водоканал" Запоріжжя') && TarWatch::same('ТОВ «Інфоксводоканал»', 'ТОВ "Інфокс" ("Інфоксводоканал")')
  && !TarWatch::same('Газмережі, Харківська філія', '"Газмережі", Харківська міська філія', true) && TarWatch::same('Газмережі, Харківська філія', '"Газмережі", Харківська філія', true)
  && !TarWatch::same('КП «Водоканал»', 'КП "Водоканал" Запоріжжя') && TarWatch::mfRegion('Київська обл.') === ['kv', 'ky']);
// перший прохід: у довіднику ті самі ціни (Кам’янець: 29,03 з 01.08 — новіший і з округленням) — змін немає; тепло й газ — точка відліку
$tw1 = [TarWatch::check($WAT), TarWatch::check($GAS), TarWatch::check($HEA)];
$twn = fn() => (int)(Db::one('SELECT COUNT(*) n FROM tar_changes')['n'] ?? 0);
ok('194-я: перший прохід minfin — довідник збігається (у т.ч. округлення 29,03 ≈ 29,028 і новіший запис), тепло — точка відліку: змін 0',
  array_column($tw1, 'code') === [200, 200, 200] && $twn() === 0, [$tw1, Db::q('SELECT org, was, val FROM tar_changes')->fetchAll()]);
// нове: Запоріжжя з 01.01.2027, обласна доставка газу Харківщини з 01.01.2027, ХТМ на minfin змінився
$TW[$WAT] = str_replace(['41,688', '27,684', 'з 01.06.2026'], ['45,130', '32,890', 'з 01.01.2027'], $TW[$WAT]);
$TW[$GAS] = str_replace(['2,388', 'ГРМз 1.11.2026'], ['2,500', 'ГРМз 1.01.2027'], $TW[$GAS]);
$TW[$HEA] = str_replace('1748,47', '1923,32', $TW[$HEA]);
TarWatch::$now += 13 * 3600; $tw2 = [TarWatch::check($WAT), TarWatch::check($GAS), TarWatch::check($HEA)];
$chg = array_map([TarWatch::class, 'row'], Db::q('SELECT * FROM tar_changes ORDER BY id')->fetchAll()); $ck = []; foreach ($chg as $x) $ck[$x['kind']] = $x;
ok('194-я: зміни — вода Запоріжжя 41,688/27,684 → 45,13/32,89 з 01.01.2027 (+12,5 % разом, Запорізька громада), доставка газу — лише обласна філія (не міська), тепло ХТМ — проти минулого знімка (громади з ХТМ)',
  count($chg) === 3 && $ck['water']['src'] === 'mf' && $ck['water']['val'] === ['supply' => 45.13, 'drain' => 32.89] && $ck['water']['was'] === ['supply' => 41.688, 'drain' => 27.684]
  && $ck['water']['from'] === '2027-01-01' && $ck['water']['places'][0]['key'] === 'Запорізька' && abs($ck['water']['pct'] - 12.5) < 0.05
  && $ck['gas']['places'] === [['r' => 'kh', 'scope' => 'oblast', 'key' => '', 'kind' => 'gas']] && $ck['gas']['val'] === ['dist' => 2.5]
  && $ck['heat']['src'] === 'mfs' && $ck['heat']['was'] === ['price' => 1748.47] && in_array('Харківська', array_column($ck['heat']['places'], 'key'), true), $chg);
$TWsent = []; Telegram::$send = function ($m, $p) use (&$TWsent) { if ($m === 'sendMessage') $TWsent[] = $p; return ['ok' => true, 'result' => ['message_id' => 1]]; };
$boss = Db::one("SELECT id FROM users WHERE email = 'boss@example.ua'");
if (!$boss) { Db::q("INSERT INTO users (email, created_at) VALUES ('boss@example.ua', ?)", [Http::iso()]); $boss = ['id' => Db::id()]; }
if (!Db::one("SELECT 1 AS x FROM user_identities WHERE user_id = ? AND type = 'telegram'", [(int)$boss['id']])) Db::q("INSERT INTO user_identities (user_id, type, external_id, username, linked_at) VALUES (?, 'telegram', '700700', 'boss', ?)", [(int)$boss['id'], Http::iso()]);
$TWsent = []; $tn1 = TarWatch::notify(); $tn2 = TarWatch::notify(); $twx = implode("\n---\n", array_column($TWsent, 'text'));
ok('194-я: власнику в Telegram — кожна зміна (було → стало, відсоток, дата, де побачили) з кнопкою в /admin; повторно — нічого',
  $tn1 >= 3 && $tn2 === 0 && str_contains($twx, 'КП "Водоканал" Запоріжжя') && str_contains($twx, '41,688 → 45,13 ₴/м³') && str_contains($twx, '(+12,5 %) с 01.01.2027')
  && str_contains($twx, 'Где увидели: https://index.minfin.com.ua/ua/tariff/water/') && str_contains(json_encode(end($TWsent)), 'admin#tar'), $twx);
$tw3 = TarWatch::check($WAT);
ok('194-я: та сама таблиця ще раз — нової зміни немає (sig)', $tw3['changes'] === 0 && $twn() === 3);
$wid = $ck['water']['id']; $acc = TarWatch::accept(['id' => $wid, 'from' => '2027-01-01', 'supply' => '45,13', 'drain' => '32,89', 'doc' => 'Рішення виконкому Запорізької МР № 999 від 01.12.2026', 'url' => 'https://zp.gov.ua/docs/999'], 'boss@example.ua');
$zw = ProvEdit::cur('zp', 'hromadas', 'Запорізька', 'water'); $zk = Providers::kinds(['n' => 'Запоріжжя', 'h' => Providers::lookup('Запоріжжя')['place']['h'] ?? '', 'r' => 'zp']);
ok('194-я: «Принять в справочник» — next {з 01.01.2027, 45,13 / 32,89, рішення, посилання}; чинна ціна до дати — стара; minfin більше не сигналить',
  $acc['ok'] && $acc['saved'] === 1 && ($zw['next']['url'] ?? '') === 'https://zp.gov.ua/docs/999' && ($zw['next']['supply'] ?? 0) === 45.13 && ($zw['supply'] ?? 0) === 41.688
  && ($zk['water']['next']['doc'] ?? '') === 'Рішення виконкому Запорізької МР № 999 від 01.12.2026' && TarWatch::check($WAT)['changes'] === 0
  && Db::one('SELECT status FROM tar_changes WHERE id = ?', [$wid])['status'] === 'accepted', [$acc, $zw, $zk['water'] ?? null]);
$gid = $ck['gas']['id']; TarWatch::accept(['id' => $gid, 'from' => '2027-01-01', 'dist' => '2,5', 'doc' => 'Постанова НКРЕКП № 1 від 01.12.2026'], 'boss@example.ua');
$kg = ProvEdit::cur('kh', 'oblast', '', 'gas');
ok('194-я: доставка газу — крок next {dist}: до дати 2,388, з 01.01.2027 — 2,5 (distFrom), ціна газу й «from» не чіпаються',
  Providers::dated($kg, '2026-12-31')['dist'] === 2.388 && Providers::dated($kg, '2027-01-02')['dist'] === 2.5 && Providers::dated($kg, '2027-01-02')['distFrom'] === '2027-01-01'
  && !isset(Providers::dated($kg, '2027-01-02')['next']) && ProvEdit::clean(['next' => ['from' => '2027-01-01', 'dist' => '2,5']])['next'] === ['from' => '2027-01-01', 'dist' => 2.5], $kg);
// сторінка «Тарифи» КП (поле tar): перший знімок — точка відліку; нове посилання про тарифи → зміна з документом; суми змінились → kpn
$zw0 = ProvEdit::cur('zp', 'hromadas', 'Запорізька', 'water'); ProvEdit::save('zp', 'hromadas', 'Запорізька', 'water', ['tar' => 'https://vodokanal.zp.ua/taryfy/'] + $zw0, 'boss@example.ua');
$KP = 'https://vodokanal.zp.ua/taryfy/';
$TW[$KP] = '<html><head><title>Тарифи</title></head><body><nav><a href="/">Головна</a><a href="/taryfy/">Тарифи</a></nav><h1>Тарифи</h1><p>Водопостачання — 41,688 грн за 1 м³ з ПДВ, водовідведення — 27,684 грн/м³. Вивіз — 23,47 грн з ПДВ з особи на місяць.</p>'
  . '<ul><li><a href="/news/1">Рішення № 423 від 28.05.2026 «Про встановлення тарифів»</a></li></ul><script>var x = "100 грн/м³";</script></body></html>';
$k1 = TarWatch::check($KP); $kpSnap = TarWatch::kpParse($TW[$KP], $KP);
$TW[$KP] = str_replace(['41,688', '<ul>'], ['45,13', '<ul><li><a href="/docs/999.pdf" title="pdf">Рішення виконкому № 999 від 01.12.2026 «Про встановлення тарифів на водопостачання» з 01.01.2027</a></li><li><a href="tel:0800">Подзвонити</a></li>'], $TW[$KP]);
$k2 = TarWatch::check($KP); $k3 = TarWatch::check($KP);
$kc = array_map([TarWatch::class, 'row'], Db::q("SELECT * FROM tar_changes WHERE src IN ('kp', 'kpn') ORDER BY id")->fetchAll());
ok('194-я: сторінка КП — посилання про тарифи (без tel:, без скриптів) і суми «41.688 м³»; нове рішення → зміна (текст посилання, адреса документа, дата «з 01.01.2027»), суми → kpn; повтор — нічого',
  $k1['changes'] === 0 && isset($kpSnap['links']['https://vodokanal.zp.ua/news/1']) && in_array('41.688 м³', $kpSnap['nums'], true) && in_array('23.47 особа', $kpSnap['nums'], true) && !in_array('100 м³', $kpSnap['nums'], true)
  && $k2['changes'] === 2 && $k3['changes'] === 0 && count($kc) === 2 && $kc[0]['src'] === 'kp' && $kc[0]['url'] === 'https://vodokanal.zp.ua/docs/999.pdf' && $kc[0]['from'] === '2027-01-01'
  && str_contains((string)$kc[0]['doc'], '№ 999') && $kc[1]['src'] === 'kpn' && in_array('45.13 м³', $kc[1]['val']['nums'], true) && $kc[0]['places'][0]['key'] === 'Запорізька', [$k1, $k2, $kpSnap, $kc]);
TarWatch::ignore($kc[1]['id'], 'boss@example.ua');
$ts = TarWatch::stats(); $th = TarWatch::health();
ok('194-я: статистика — місяць (зміни, прийнято, середній %), джерела (minfin і КП), громади під наглядом (Запорізька — і minfin, і сторінка); /api/health → tar без людей',
  $ts['months'][0]['ym'] === '2026-11' && $ts['months'][0]['accepted'] === 2 && $ts['months'][0]['ignored'] === 1 && $ts['counts']['new'] >= 2 && $th['src']['mf']['ok'] >= 3 && $th['src']['kp']['ok'] >= 1
  && $ts['hromadas']['watched'] >= 1 && $ts['hromadas']['all'] > $ts['hromadas']['watched'] && isset($th['minfin']->{'water/'}) && $th['minfin']->{'water/'}['rows'] === 5, [$ts['months'], $th]);
$wsx = TarWatch::withStep(['org' => 'X', 'supply' => 10.0, 'next' => [['from' => '2027-01-01', 'supply' => 11.0], ['from' => '2027-07-01', 'supply' => 12.0]]], 'water', '2027-01-01', ['supply' => 11.5], 'Р', '', 'https://a.ua/1');
ok('194-я: крок з тією ж датою замінюється, порядок — за датою; tar і next.url проходять ProvEdit::clean', $wsx['next'][0] === ['from' => '2027-01-01', 'supply' => 11.5, 'doc' => 'Р', 'url' => 'https://a.ua/1'] && $wsx['next'][1]['from'] === '2027-07-01'
  && ProvEdit::clean(['org' => 'X', 'tar' => 'https://kp.ua/taryfy', 'next' => $wsx['next']])['tar'] === 'https://kp.ua/taryfy' && !isset(ProvEdit::clean(['tar' => 'http://kp.ua/x'])['tar']), $wsx);
$ttx = Reminders::tariffText(['k' => 'water', 'from' => '2027-01-01', 'places' => [['pid' => 'p1', 'name' => '', 'org' => 'КП «Водоканал»', 'rows' => ['supply' => [41.688, 45.13]], 'doc' => '', 'doc_ru' => '', 'url' => 'https://zp.gov.ua/docs/999']]], 'uk');
ok('194-я: бот — прийняли з посиланням без назви рішення → «Підстава: посилання»', str_contains($ttx['text'], 'Підстава: https://zp.gov.ua/docs/999'), $ttx['text']);
TarWatch::$now = strtotime('2026-11-30 08:00:00 UTC'); $TWsent = [];   // понеділок, 10:00 Києва
ok('194-я: нагадування раз на тиждень у понеділок — «не разобрано изменений тарифов», вдруге за тиждень — ні', TarWatch::remind() && !TarWatch::remind() && str_contains($TWsent[0]['text'] ?? '', 'Не разобрано изменений тарифов'), $TWsent);
CabWeb::$http = null; Telegram::$send = null; TarWatch::$now = null; Providers::$today = null;

echo "\nИтог: $pass OK, $fail FAIL\n";
exit($fail ? 1 : 0);
