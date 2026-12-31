<?php
/**
 * 通知体系 + 联系表单 单元测试：php tests/notifications_test.php
 * 覆盖：SMTP 配置/打码/留空保持、渠道校验与 CRUD、事件订阅过滤、
 *       email/webhook/telegram 发送（注入 transport 离线跑）、HMAC 签名、
 *       失败落库+重试、联系表单校验/蜜罐/限流/落库/触发通知、留言状态。
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Auth', 'Access', 'Render', 'Templates', 'Migrator', 'Notifications', 'Contact'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: 'data/tmp';
if (!str_starts_with($tmpDir, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $tmpDir)) {
    $tmpDir = $root . '/' . ltrim($tmpDir, './');
}
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/notify_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
(new Migrator($root, $tmp))->run();

$site = Sites::create('u_notify', 'notify-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

// 注入 transport
$httpCalls = [];
$httpReply = [200, '{"ok":true}'];
$smtpCalls = [];
$smtpReply = ['ok' => true, 'error' => ''];
Notifications::setTransport([
    'http' => function (string $url, string $body, array $headers, int $timeout) use (&$httpCalls, &$httpReply): array {
        $httpCalls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
        return $httpReply;
    },
    'smtp' => function (array $cfg, array $mail) use (&$smtpCalls, &$smtpReply): array {
        $smtpCalls[] = ['cfg' => $cfg, 'mail' => $mail];
        return $smtpReply;
    },
]);

echo "== 1. 系统 SMTP 配置 ==\n";
ok('初始未就绪', Notifications::smtpReady() === false);
try {
    Notifications::setSmtp(['enabled' => true, 'host' => '', 'from_email' => 'a@b.com']);
    ok('启用但缺 host → 422', false);
} catch (HttpError $e) {
    ok('启用但缺 host → 422', $e->status === 422);
}
try {
    Notifications::setSmtp(['enabled' => false, 'from_email' => 'not-an-email']);
    ok('发件邮箱非法 → 422', false);
} catch (HttpError $e) {
    ok('发件邮箱非法 → 422', $e->status === 422);
}
Notifications::setSmtp([
    'enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'encryption' => 'tls',
    'username' => 'u', 'password' => 's3cret', 'from_email' => 'no-reply@vintedl.test',
    'from_name' => 'vintedl', 'timeout' => 8,
]);
ok('SMTP 就绪', Notifications::smtpReady() === true);
ok('SMTP 打码不回显密码', (Notifications::smtpMasked()['password'] ?? '') === '********');
Notifications::setSmtp(['from_name' => 'vintedl HQ', 'password' => '']);
$cfgNow = Notifications::smtpConfig();
ok('密码留空保持原值', $cfgNow['password'] === 's3cret');
ok('其它字段可增量更新', $cfgNow['from_name'] === 'vintedl HQ' && $cfgNow['host'] === 'smtp.test');

echo "== 2. 渠道校验 / CRUD / 脱敏 ==\n";
try {
    Notifications::createChannel($sid, ['kind' => 'email', 'config' => ['to' => 'bad']]);
    ok('email 收件邮箱非法 → 422', false);
} catch (HttpError $e) {
    ok('email 收件邮箱非法 → 422', $e->status === 422);
}
try {
    Notifications::createChannel($sid, ['kind' => 'webhook', 'config' => ['url' => 'ftp://x']]);
    ok('webhook url 非法 → 422', false);
} catch (HttpError $e) {
    ok('webhook url 非法 → 422', $e->status === 422);
}
try {
    Notifications::createChannel($sid, ['kind' => 'telegram', 'config' => ['bot_token' => 'bad', 'chat_id' => '-1001234567']]);
    ok('telegram token 非法 → 422', false);
} catch (HttpError $e) {
    ok('telegram token 非法 → 422', $e->status === 422);
}

$chEmail = Notifications::createChannel($sid, [
    'kind' => 'email', 'name' => '客服邮箱',
    'config' => ['to' => 'ops@vintedl.test, hello@vintedl.test', 'subject_prefix' => '[vintedl]'],
    'events' => ['contact.submitted'],
]);
ok('email 渠道创建', str_starts_with($chEmail['id'], 'nc_') && $chEmail['config']['to'] === 'ops@vintedl.test, hello@vintedl.test');
ok('渠道默认启用的持久化', $chEmail['enabled'] === true);

$chHook = Notifications::createChannel($sid, [
    'kind' => 'webhook', 'name' => 'Webhook',
    'config' => ['url' => 'https://hook.test/incoming', 'secret' => 'tok-secret'],
    'events' => ['*'],
]);
ok('webhook 渠道密钥打码', ($chHook['config']['secret'] ?? '') === '********');
$rawHook = Notifications::channel($sid, $chHook['id']);
ok('channel() 取到明文配置', ($rawHook['config']['secret'] ?? '') === 'tok-secret');

$chTg = Notifications::createChannel($sid, [
    'kind' => 'telegram', 'name' => 'TG',
    'config' => ['bot_token' => '123456789:AAbbCCddEEffGGhhIIjjKKllMMnnOOppQQ', 'chat_id' => '-1001234567890'],
    'events' => ['contact.submitted'],
]);
ok('telegram token 打码', ($chTg['config']['bot_token'] ?? '') === '********');
ok('channel count = 3', count(Notifications::listChannels($sid)) === 3);

$upd = Notifications::updateChannel($sid, $chHook['id'], ['name' => 'Webhook 2']);
ok('updateChannel 改名', $upd['name'] === 'Webhook 2');
ok('updateChannel 保留密钥', (Notifications::channel($sid, $chHook['id'])['config']['secret'] ?? '') === 'tok-secret');

echo "== 3. 事件过滤 / email 发送 ==\n";
$smtpCalls = [];
$r = Notifications::dispatch($sid, 'notify.test', ['message' => 'hello']);
ok('notify.test 只命中 * 渠道（1 个）', count($r) === 1 && ($r[0]['kind'] ?? '') === 'webhook');
$smtpCalls = [];
$r = Notifications::dispatch($sid, 'contact.submitted', ['contact' => ['name' => 'Ann', 'email' => 'ann@test.dev', 'subject' => 'Hi', 'message' => 'Need help', 'page' => '/contact']]);
$byKind = [];
foreach ($r as $row) {
    $byKind[$row['kind']] = $row;
}
ok('contact.submitted 命中 3 个渠道', count($r) === 3 && isset($byKind['email']) && isset($byKind['webhook']) && isset($byKind['telegram']));
ok('email 发送成功', ($byKind['email']['status'] ?? '') === 'sent');
$mail = $smtpCalls[0]['mail'] ?? [];
ok('email 收件人 2 个 + 主题前缀', ($mail['to'] ?? []) === ['ops@vintedl.test', 'hello@vintedl.test'] && str_starts_with((string) ($mail['subject'] ?? ''), '[vintedl] Contact form: Hi'));
ok('email 正文含留言内容', str_contains((string) ($mail['text'] ?? ''), 'Need help') && str_contains((string) ($mail['text'] ?? ''), 'ann@test.dev'));

echo "== 4. webhook 发送 + HMAC 签名 ==\n";
$httpCalls = [];
$httpReply = [200, 'ok'];
$rHook = Notifications::dispatch($sid, 'contact.submitted', ['contact' => ['name' => 'Bob', 'email' => 'bob@test.dev', 'subject' => '', 'message' => 'Yo']], ['channel_id' => $chHook['id']]);
ok('webhook 投递 sent', ($rHook[0]['status'] ?? '') === 'sent');
$call = $httpCalls[0] ?? [];
$body = (string) ($call['body'] ?? '');
$j = json_decode($body, true);
ok('webhook 体为 JSON 且含 event/data', is_array($j) && ($j['event'] ?? '') === 'contact.submitted' && (($j['data']['contact']['message'] ?? '') === 'Yo'));
$sig = '';
foreach ((array) ($call['headers'] ?? []) as $h) {
    if (stripos((string) $h, 'X-Notify-Signature:') === 0) {
        $sig = trim(substr((string) $h, strlen('X-Notify-Signature:')));
    }
}
ok('webhook HMAC-SHA256 签名正确', $sig === 'sha256=' . hash_hmac('sha256', $body, 'tok-secret'));

echo "== 5. telegram 发送 ==\n";
$httpCalls = [];
$httpReply = [200, '{"ok":true,"result":{}}'];
$rTg = Notifications::dispatch($sid, 'contact.submitted', ['contact' => ['name' => 'Cid', 'email' => 'cid@test.dev', 'message' => 'Telegram msg']], ['channel_id' => $chTg['id']]);
ok('telegram 投递 sent', ($rTg[0]['status'] ?? '') === 'sent');
$tgUrl = (string) ($httpCalls[0]['url'] ?? '');
parse_str((string) ($httpCalls[0]['body'] ?? ''), $tgForm);
ok('telegram url 含 bot token/sendMessage', str_contains($tgUrl, 'api.telegram.org/bot123456789:') && str_ends_with($tgUrl, '/sendMessage'));
ok('telegram 表单 chat_id + text', ($tgForm['chat_id'] ?? '') === '-1001234567890' && str_contains((string) ($tgForm['text'] ?? ''), 'Telegram msg'));

echo "== 6. 失败落库 + 重试 ==\n";
$httpCalls = [];
$httpReply = [500, 'upstream down'];
$rFail = Notifications::dispatch($sid, 'notify.test', ['message' => 'x'], ['channel_id' => $chHook['id']]);
ok('webhook 500 → failed', ($rFail[0]['status'] ?? '') === 'failed' && str_contains((string) ($rFail[0]['error'] ?? ''), 'HTTP 500'));
$did = (string) ($rFail[0]['id'] ?? '');
$drow = Db::one('SELECT * FROM notification_deliveries WHERE id = ?', [$did]);
ok('失败日志入库（attempts=1/last_error）', $drow !== null && (int) $drow['attempts'] === 1 && str_contains((string) $drow['last_error'], 'HTTP 500'));
$httpReply = [200, 'ok'];
$retry = Notifications::retryDelivery($sid, $did);
ok('重试成功 sent', ($retry['status'] ?? '') === 'sent');
$drow2 = Db::one('SELECT * FROM notification_deliveries WHERE id = ?', [$did]);
ok('重试后 attempts=2 且清空错误', (int) $drow2['attempts'] === 2 && (string) $drow2['last_error'] === '' && (string) $drow2['status'] === 'sent');
$listFailed = Notifications::deliveries($sid, 10, 'failed');
ok('按状态过滤 failed', is_array($listFailed));
ok('deliveries 默认按时间倒序含记录', count(Notifications::deliveries($sid, 50)) >= 5);

echo "== 7. 联系表单 process（校验/蜜罐/限流/落库/通知） ==\n";
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$httpCalls = [];
$httpReply = [200, 'ok'];
$okRes = Contact::process($sid, ['name' => 'Dana', 'email' => 'dana@test.dev', 'subject' => 'Order', 'message' => 'Hello there, question about my order.'], '/contact');
ok('有效提交成功并落库', !empty($okRes['ok']) && str_starts_with((string) ($okRes['id'] ?? ''), 'cm_'));
$hookCalls = array_values(array_filter($httpCalls, static fn(array $c): bool => str_contains((string) ($c['url'] ?? ''), 'hook.test')));
ok('提交触发通知（webhook 命中 1 次）', count($hookCalls) === 1 && str_contains((string) ($hookCalls[0]['body'] ?? ''), 'Hello there'));
$cm = Db::one('SELECT * FROM contact_messages WHERE id = ?', [$okRes['id']]);
ok('留言字段落库正确', $cm !== null && $cm['name'] === 'Dana' && $cm['email'] === 'dana@test.dev' && $cm['page'] === '/contact' && $cm['status'] === 'new');
ok('ip 只存哈希', $cm !== null && strlen((string) $cm['ip_hash']) === 32 && !str_contains((string) $cm['ip_hash'], '203.0.113'));

$badRes = Contact::process($sid, ['name' => 'X', 'email' => 'bad-email', 'message' => 'hi']);
ok('邮箱非法 → invalid', empty($badRes['ok']) && ($badRes['error'] ?? '') === 'invalid');
$shortRes = Contact::process($sid, ['name' => 'X', 'email' => 'x@test.dev', 'message' => ' ']);
ok('留言为空 → invalid', empty($shortRes['ok']) && ($shortRes['error'] ?? '') === 'invalid');

$httpCalls = [];
$hpRes = Contact::process($sid, ['name' => 'Bot', 'email' => 'bot@test.dev', 'message' => 'spam', '_hp' => 'filled']);
ok('蜜罐命中假成功', !empty($hpRes['ok']) && array_key_exists('id', $hpRes) && $hpRes['id'] === null);
ok('蜜罐不落库不通知', count($httpCalls) === 0 && (int) Db::val("SELECT COUNT(*) FROM contact_messages WHERE email = 'bot@test.dev' AND site_id = ?", [$sid]) === 0);

$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
$rl1 = Contact::process($sid, ['name' => 'E', 'email' => 'e@test.dev', 'message' => 'first msg'], '/contact', ['rate_limit' => 2]);
$rl2 = Contact::process($sid, ['name' => 'E', 'email' => 'e@test.dev', 'message' => 'second msg'], '/contact', ['rate_limit' => 2]);
$rl3 = Contact::process($sid, ['name' => 'E', 'email' => 'e@test.dev', 'message' => 'third msg'], '/contact', ['rate_limit' => 2]);
ok('限流：前 2 条通过', !empty($rl1['ok']) && !empty($rl2['ok']));
ok('限流：第 3 条 rate_limited', empty($rl3['ok']) && ($rl3['error'] ?? '') === 'rate_limited');

echo "== 8. 留言管理 ==\n";
Contact::updateStatus($sid, (string) $okRes['id'], 'read');
ok('留言状态改 read', (Contact::message($sid, (string) $okRes['id'])['status'] ?? '') === 'read');
$msgs = Contact::messages($sid, 50);
ok('messages 列表含留言且倒序', count($msgs) >= 3 && $msgs[0]['created_at'] >= $msgs[count($msgs) - 1]['created_at']);
Contact::delete($sid, (string) $okRes['id']);
ok('删除留言', Contact::message($sid, (string) $okRes['id']) === null);

echo "== 9. 渠道停用/删除 ==\n";
$dis = Notifications::updateChannel($sid, $chEmail['id'], ['enabled' => false]);
ok('停用渠道', $dis['enabled'] === false);
$r2 = Notifications::dispatch($sid, 'contact.submitted', ['contact' => ['name' => 'F', 'email' => 'f@test.dev', 'message' => 'x']]);
ok('停用渠道不再收到', !in_array('email', array_column($r2, 'kind'), true));
Notifications::deleteChannel($sid, $chHook['id']);
ok('删除后 listChannels 不含', !in_array($chHook['id'], array_column(Notifications::listChannels($sid), 'id'), true));

echo "== 10. 商城买家邮件渠道（shop_email） ==\n";
$smtpOn = ['enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => '', 'from_email' => 'noreply@test.dev', 'from_name' => 'Test', 'timeout' => 10];
$smtpCaptured = [];
Notifications::setTransport([
    'http' => fn() => [200, ''],
    'smtp' => function (array $cfg, array $mail) use (&$smtpCaptured): array {
        $smtpCaptured[] = ['cfg' => $cfg, 'mail' => $mail];
        return ['ok' => true, 'error' => ''];
    },
]);
$chBuyer = Notifications::createChannel($sid, [
    'kind' => 'shop_email',
    'name' => '买家订单邮件',
    'config' => ['subject_prefix' => '[TEST]'],
    'events' => ['shop.order.created', 'shop.order.shipped', 'shop.order.refunded'],
]);
ok('shop_email 渠道创建', ($chBuyer['kind'] ?? '') === 'shop_email');
$shipRes = Notifications::dispatch($sid, 'shop.order.shipped', [
    'order' => ['order_no' => 'SO42', 'buyer_email' => 'buyer@test.dev', 'tracking' => 'SF123', 'total_cents' => 1990, 'currency' => 'CNY'],
]);
ok('shop_email 投递成功', count($shipRes) === 1 && $shipRes[0]['status'] === 'sent');
$last = end($smtpCaptured);
ok('收件人取自 payload.buyer_email', in_array('buyer@test.dev', $last['mail']['to'], true));
ok('发货主题含物流', str_contains($last['mail']['subject'], '已发货') && str_contains($last['mail']['text'], 'SF123'));
$refRes = Notifications::dispatch($sid, 'shop.order.refunded', [
    'order' => ['order_no' => 'SO42', 'buyer_email' => 'buyer@test.dev', 'refund_cents' => 1990, 'reason' => '七天无理由', 'currency' => 'CNY'],
]);
$lastRef = end($smtpCaptured);
ok('退款邮件含金额', in_array('buyer@test.dev', $lastRef['mail']['to'], true) && str_contains($lastRef['mail']['text'], '19.90'));
$noEmailRes = Notifications::dispatch($sid, 'shop.order.created', ['order' => ['order_no' => 'SO43', 'buyer_email' => '']]);
ok('无买家邮箱 → 投递失败（收件为空）', $noEmailRes[0]['status'] === 'failed' && str_contains($noEmailRes[0]['error'], '收件邮箱为空'));
$gated = Notifications::dispatch($sid, 'shop.order.shipped', ['order' => ['order_no' => 'SO44', 'buyer_email' => 'buyer@test.dev']], [], ['shop_email' => false]);
ok('shop_email 开关门控（gates=false 跳过）', $gated === []);

Notifications::setTransport(null);
@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
