<?php
// 206-а: засев для e2e_activity — люди з показаннями різних видів у різні числа місяця, передані й ні, і дні заходів (visits).
// Запуск: SITE_DATA=/tmp/teplo_data php tests/e2e/actseed.php → JSON з id людей
declare(strict_types=1);
define('TEPLO', 1);
foreach (['core', 'telegram', 'mail', 'reminders', 'admin', 'visits', 'journal'] as $f) require __DIR__ . '/../../app/' . $f . '.php';
Db::pdo();
$ym = date('Y-m', strtotime('-1 month')); $ym0 = date('Y-m');
$d = fn(string $m, int $day) => $m . '-' . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
$mk = function (string $email, string $created, array $st) {
  Db::q('DELETE FROM users WHERE email = ?', [$email]);
  Db::q('INSERT INTO users (email, name, created_at) VALUES (?, ?, ?)', [$email, 'Act', $created]); $id = (int)Db::id();
  Db::q('DELETE FROM user_state WHERE user_id = ?', [$id]);
  Db::q('INSERT INTO user_state (user_id, data, version, updated_at) VALUES (?, ?, 1, ?)', [$id, json_encode($st, JSON_UNESCAPED_UNICODE), Http::iso()]);
  return $id;
};
$wm = ['meters' => [['id' => 'c1', 'kind' => 'cold'], ['id' => 'h1', 'kind' => 'hot']]];
// А — вода на початку місяця, передано; світло наприкінці — не передано
$a = $mk('act-a@example.ua', date('c', strtotime('-40 days')), ['onboarded' => true, 'places' => [['id' => 'p1', 'water' => $wm, 'meters' => [['id' => 'e1', 'kind' => 'elec']]]],
  'readings' => [], 'water' => [['id' => 'wa1', 'date' => $d($ym, 2), 'sent' => ['vk' => $d($ym, 3)]], ['id' => 'wa2', 'date' => $d($ym0, 1), 'sent' => ['vk' => $d($ym0, 1)]]],
  'mrecs' => [['id' => 'ea1', 'kind' => 'elec', 'date' => $d($ym, 28), 'sent' => []]]]);
// Б — світло 1-го, передано; газ 3-го, передано; тепло 20-го — на перевірці в ХТМ
$b = $mk('act-b@example.ua', date('c', strtotime('-20 days')), ['onboarded' => true, 'places' => [['id' => 'p1', 'meter' => ['modelId' => 'sharky774'], 'meters' => [['id' => 'e1', 'kind' => 'elec'], ['id' => 'g1', 'kind' => 'gas']]]],
  'readings' => [['id' => 'hb1', 'status' => 'handed', 'handedAt' => $d($ym, 21) . 'T10:00:00Z', 'htm' => ['date' => $d($ym, 20)]]],
  'water' => [], 'mrecs' => [['id' => 'eb1', 'kind' => 'elec', 'date' => $d($ym, 1), 'sent' => ['obl' => $d($ym, 1)]], ['id' => 'gb1', 'kind' => 'gas', 'date' => $d($ym, 3), 'sent' => ['grm' => $d($ym, 4)]]]]);
// В — лічильники є, показань нема
$c = $mk('act-c@example.ua', date('c', strtotime('-3 days')), ['onboarded' => true, 'places' => [['id' => 'p1', 'water' => $wm]], 'readings' => [], 'water' => [], 'mrecs' => []]);
// заходи: А — 5 різних днів, Б — 2, В — лише день реєстрації
Db::q('DELETE FROM visits WHERE vid LIKE ?', ['actseed%']);
$v = function (int $uid, int $ago, string $vid) { Db::q('INSERT INTO visits (day, vid, user_id, device, os, hits, first_at, last_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)', [Visits::day(time() - $ago * 86400), $vid, $uid, 'phone', 'android', Http::iso(), Http::iso()]); };
foreach ([40, 30, 20, 9, 1] as $x) $v($a, $x, 'actseedA00001');
foreach ([20, 13] as $x) $v($b, $x, 'actseedB00001');
$v($c, 3, 'actseedC00001');
echo json_encode(['a' => $a, 'b' => $b, 'c' => $c, 'ym' => $ym]), "\n";
