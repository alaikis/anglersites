<?php
/**
 * /dl download probe (subprocess helper for ad_attribution_heat_test.php; not run directly).
 * Usage: php tests/_dl_probe.php <db> <site> <ref> <exp> <sig> [utm_source] [utm_medium] [utm_campaign] [gclid]
 * Simulates a signed download request (no real HTTP): sets $_GET/$_SERVER then calls
 * ResponsePool::download, which records a download event + bumps click_count and 302s
 * (Res::redirect exits the subprocess). Attribution flows via UTM query + gclid,
 * which Context reads from $_GET (download has no Context cache in CLI).
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Risk', 'ResponsePool'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');
$db = $argv[1] ?? '';
$siteId = $argv[2] ?? '';
$ref = $argv[3] ?? '';
$exp = $argv[4] ?? '';
$sig = $argv[5] ?? '';
if ($db === '' || $siteId === '' || $ref === '') {
    fwrite(STDERR, "usage: _dl_probe.php <db> <site> <ref> <exp> <sig> [utm_source] [utm_medium] [utm_campaign] [gclid]\n");
    exit(2);
}
Db::init($db);
Db::resetColumns();
$_GET['e'] = $exp;
$_GET['s'] = $sig;
if (($argv[6] ?? '') !== '') {
    $_GET['utm_source'] = $argv[6];
    $_GET['utm_medium'] = $argv[7] ?? '';
    $_GET['utm_campaign'] = $argv[8] ?? '';
    if (($argv[9] ?? '') !== '') {
        $_GET['gclid'] = $argv[9];
    }
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Mobile';
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
if (!$site) {
    fwrite(STDERR, "site not found\n");
    exit(3);
}
ResponsePool::download($site, $ref);
// download() exits via Res::redirect; reaching here means the exception path
echo "DL_DONE";
