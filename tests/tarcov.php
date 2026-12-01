<?php
declare(strict_types=1);
// 205-я: громади без джерела тарифів (як /admin → «Тарифи» → «Громады без источника»), з даних репозиторію: php tests/tarcov.php
define('TEPLO', 1);
$root = dirname(__DIR__);
foreach (['core','telegram','apple','mail','reminders','widget','recognize','admin','vkcab','cabs','htmsvc','vksvc','localbot','gpv','providers','visits','journal','docs','indexnow','relay','share','push','tarwatch','api'] as $f) require_once "$root/app/$f.php";
putenv('SITE_DATA=/tmp/cov_' . getmypid());
Db::set(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC])); Db::migrate();
$c = TarWatch::coverage(); $n = []; foreach ($c as $h => $x) if (!$x['src']) $n[] = $h;
echo count($c), ' none ', count($n), "\n";
foreach (['kh','kv','od'] as $r) echo $r, ': ', implode(', ', array_map(fn($h) => substr($h, 3), array_filter($n, fn($h) => str_starts_with($h, "$r|")))), "\n";
