<?php
/**
 * AI Agent 内核自检：不联网、不调模型，只测本地逻辑与落库行为。
 * 跑法：php tests/ai_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
require $root . '/app/Render.php';
require $root . '/app/Blocks.php';
require $root . '/app/Ai.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $name): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok   {$name}\n";
    } else {
        $fail++;
        echo "  FAIL {$name}\n";
    }
}

// 临时库，别碰 data/app.sqlite
$tmpDir = sys_get_temp_dir() . '/anglersites-ai-test-' . getmypid();
@mkdir($tmpDir, 0777, true);
$dbFile = $tmpDir . '/ai.sqlite';
@unlink($dbFile);
Db::init($dbFile);
foreach (glob($root . '/migrations/*.sql') as $file) {
    Db::pdo()->exec((string) file_get_contents($file));
}
$SITE = 'site_test';

echo "== 密钥加密 ==\n";
$c1 = AiCrypto::seal('sk-abcdef123456');
$c2 = AiCrypto::seal('sk-abcdef123456');
ok($c1 !== '' && $c1 !== $c2, '同一明文两次加密结果不同（随机 IV）');
ok(AiCrypto::open($c1) === 'sk-abcdef123456', '解密回原文');
ok(AiCrypto::open('garbage-not-cipher') === '', '损坏密文解密返回空串而不是抛错');
ok(AiCrypto::hint('sk-abcdef123456') === '****3456', '尾号提示只露后 4 位');
ok(strpos($c1, 'sk-abcdef') === false, '密文里不含明文片段');

echo "== JSON 容错解析 ==\n";
ok(Ai::extractJson('{"a":1}')['a'] === 1, '纯 JSON');
ok(Ai::extractJson("```json\n{\"a\":2}\n```")['a'] === 2, '带 ```json 围栏');
ok(Ai::extractJson("好的，结果如下：\n{\"a\":3}\n希望有用")['a'] === 3, '前后有废话');
ok(Ai::extractJson('[{"type":"hero"}]')[0]['type'] === 'hero', '顶层数组');
ok(Ai::extractJson('完全不是 JSON') === null, '无法解析返回 null');

echo "== 工具白名单与红线 ==\n";
$reg = AiTools::registry();
ok(isset($reg['site_context']), '有 site_context 工具');
ok(isset($reg['entry_context']), '有 entry_context 工具');
ok(!isset($reg['save_blocks']), '写操作 save_blocks 不在默认白名单');
$ec = AiTools::run('entry_context', [
    'entry' => ['title' => '测试页', 'data_json' => json_encode([
        'body' => '正文', 'is_bot' => 1, 'risk_score' => 88, 'is_reviewer' => 1, 'fingerprint' => 'abc',
    ], JSON_UNESCAPED_UNICODE)],
    'collection_name' => '文章',
]);
$sawFields = (array) ($ec['data']['fields'] ?? []);
ok(($sawFields['body'] ?? '') === '正文', '正常字段能进上下文');
ok(!isset($sawFields['is_bot']) && !isset($sawFields['risk_score']) && !isset($sawFields['is_reviewer']) && !isset($sawFields['fingerprint']), '机器判定/指纹字段不会进 AI 上下文');

echo "== Provider 配置 ==\n";
$pid = AiProviders::save($SITE, [
    'name' => '测试模型',
    'base_url' => 'https://api.example.com/v1',
    'model' => 'demo-model',
    'api_key' => 'sk-test-0001',
    'timeout' => 30,
    'json_mode' => 1,
]);
ok($pid !== '', '新建 Provider 返回 id');
$row = Db::one('SELECT * FROM ai_providers WHERE id = ?', [$pid]);
ok(($row['api_key_enc'] ?? '') !== 'sk-test-0001', '库里存的是密文');
ok(AiCrypto::open((string) $row['api_key_enc']) === 'sk-test-0001', '密文能还原');
$out = AiProviders::get($pid);
ok(($out['key_hint'] ?? '') === '****0001', '后台只显示尾号提示');
ok(($out['api_key'] ?? '') === '', '输出里的 api_key 恒为空串，不回显明文');

echo "== 内置助手 ==\n";
AiAgents::ensure($SITE);
$agents = AiAgents::all($SITE);
$slugs = array_column($agents, 'slug');
sort($slugs);
ok($slugs === ['fixer', 'styler', 'writer'], '三个内置助手就位：fixer/styler/writer');
AiAgents::ensure($SITE);
ok(count(AiAgents::all($SITE)) === 3, '重复 ensure 不重复插入');
$writer = AiAgents::bySlug($SITE, 'writer');
ok($writer !== null && (int) $writer['builtin'] === 1, 'writer 标记为内置');
$blocked = false;
try {
    AiAgents::remove((string) $writer['id']);
} catch (Throwable $e) {
    $blocked = true;
}
ok($blocked, '内置助手不允许删除');
$styler = AiAgents::bySlug($SITE, 'styler');
ok(strpos((string) $styler['system_prompt'], 'token') !== false || strpos((string) $styler['system_prompt'], '配色') !== false, 'styler 提示词限定在设计参数范围');

echo "== 运行记录 ==\n";
$runId = AiRuns::start([
    'site_id' => $SITE,
    'agent_id' => (string) $writer['id'],
    'agent_slug' => 'writer',
    'entry_id' => 'entry_1',
    'media_id' => null,
    'user_id' => 'user_1',
    'action' => 'write',
    'status' => 'running',
    'input_json' => json_encode(['subject' => '测试'], JSON_UNESCAPED_UNICODE),
    'target_ref' => 'blk_abc123',
]);
ok($runId !== '', '启动一次运行');
AiRuns::step($runId, ['kind' => 'tool', 'tool' => 'site_context', 'result' => ['ok' => true]]);
AiRuns::finish($runId, '模型输出', ['text' => '改好的文字'], 120, 240, 1800);
$run = AiRuns::get($runId);
ok(($run['status'] ?? '') === 'done', '运行标记完成');
ok(($run['output_json_decoded']['text'] ?? '') === '改好的文字', 'output_json 自动解码');
ok(count(AiRuns::steps($runId)) === 1, '步骤记录写入');
$pending = AiRuns::pending($SITE, 'entry_1');
ok(count($pending) === 1, '待确认建议能查到');
ok(count(AiRuns::pendingByTarget($SITE, 'blk_abc123')) === 1, '按 target_ref 也能查到');
AiRuns::markApplied($runId);
ok(count(AiRuns::pending($SITE, 'entry_1')) === 0, '采纳后不再出现在待确认里');
$cnt = AiRuns::countByStatus($SITE);
ok((int) $cnt['done'] === 1, '状态计数正确');

echo "== 参考资料引文块 ==\n";
$qdef = Blocks::def('quote');
$qkeys = array_column((array) ($qdef['fields'] ?? []), 'key');
ok(in_array('text', $qkeys, true) && in_array('cite', $qkeys, true) && in_array('cite_url', $qkeys, true), 'quote 组件支持正文/署名/出处链接');
ok(AiTools::domain('https://www.Example.com/a/b') === 'example.com', '域名归一化去 www 并转小写');
$prompt = Ai::writePrompt(['subject' => '冬季电池保养', 'ref_urls' => ['https://example.com/a']]);
ok(strpos($prompt, 'quote') !== false && strpos($prompt, 'cite_url') !== false, '带参考资料时提示词要求独立引文块');
ok(strpos($prompt, '绝不自己拼链接') !== false, '提示词明确禁止编造链接');
$plainPrompt = Ai::writePrompt(['subject' => '冬季电池保养']);
ok(strpos($plainPrompt, 'cite_url') === false, '没有参考资料时不塞引文块要求');

$doc = Blocks::normalizeDocument([
    ['type' => 'paragraph', 'data' => ['text' => '低温下容量会掉一成（来源：example.com）']],
    ['type' => 'quote', 'data' => ['text' => '原文：0℃ 以下充电电流需减半。', 'cite' => '来源：example.com', 'cite_url' => 'https://example.com/a']],
]);
$qblocks = array_values(array_filter($doc, static fn($b) => ($b['type'] ?? '') === 'quote'));
ok(count($qblocks) === 1, '引文块能单独成块存进文档');
ok(($qblocks[0]['data']['cite_url'] ?? '') === 'https://example.com/a', '引文块出处链接被保留');
$qhtml = Blocks::renderBlock($qblocks[0]);
ok(strpos($qhtml, 'blk-quote') !== false && strpos($qhtml, '<blockquote') !== false, '引文块渲染成 blockquote');
ok(strpos($qhtml, 'href="https://example.com/a"') !== false && strpos($qhtml, 'target="_blank"') !== false && strpos($qhtml, 'rel="noopener nofollow"') !== false, '出处渲染成安全外链');

$bad = Blocks::normalizeDocument([
    ['type' => 'quote', 'data' => ['text' => '伪协议测试', 'cite' => '来源：x', 'cite_url' => 'javascript:alert(1)']],
]);
$badq = array_values(array_filter($bad, static fn($b) => ($b['type'] ?? '') === 'quote'));
ok(($badq[0]['data']['cite_url'] ?? 'x') === '', 'javascript 伪协议被清空');
ok(strpos(Blocks::renderBlock($badq[0]), 'javascript:') === false, '渲染里不会漏出伪协议');

$guarded = Ai::guardCitations([
    ['type' => 'quote', 'data' => ['text' => '合规引用', 'cite' => '', 'cite_url' => 'https://example.com/a']],
    ['type' => 'quote', 'data' => ['text' => '编造引用', 'cite' => '来源：瞎写的', 'cite_url' => 'https://spam.example.net/x']],
    ['type' => 'paragraph', 'data' => ['text' => '普通段落不动']],
], ['https://example.com/a']);
ok(($guarded[0]['data']['cite_url'] ?? '') === 'https://example.com/a', '白名单域名内的出处链接保留');
ok(($guarded[0]['data']['cite'] ?? '') === '来源：example.com', '缺署名时按域名补上');
ok(($guarded[1]['data']['cite_url'] ?? 'x') === '', '资料里没有的域名，链接被剥掉');
ok(($guarded[1]['data']['text'] ?? '') === '编造引用', '剥链接时引文本身不丢');
ok(($guarded[2]['data']['text'] ?? '') === '普通段落不动', '非引文块不受影响');

echo "== 素材卡 ==\n";
Db::insert('ai_materials', [
    'id' => 'mat_1',
    'site_id' => $SITE,
    'media_id' => 'media_1',
    'title' => '钓鲈手册',
    'kind' => 'pdf',
    'chars' => 1200,
    'summary' => '讲了三种钓法',
    'outline_json' => json_encode(['一', '二'], JSON_UNESCAPED_UNICODE),
    'text_path' => '',
    'status' => 'ready',
    'error' => '',
    'created_at' => Str::now(),
]);
$mats = Ai::materials($SITE);
ok(count($mats) === 1 && $mats[0]['title'] === '钓鲈手册', '素材卡列表可读');
$text = Ai::materialText($SITE, ['mat_1']);
ok(strpos($text, '钓鲈手册') !== false && strpos($text, '讲了三种钓法') !== false, '素材卡文本拼装带标题与摘要');

echo "== 未配置时的可用性判断 ==\n";
ok(Ai::enabled('site_bare') === false, '默认不开总开关');
Ai::setEnabled('site_bare', true);
ok(Ai::enabled('site_bare') === true, '开关能开');
$ready = Ai::ready('site_bare', 'writer');
ok(($ready['ok'] ?? true) === false, '开了开关但没选模型时 ready 为 false');
ok(($ready['error'] ?? '') !== '', '给出可读的失败原因');
Ai::setEnabled($SITE, true);
$ready = Ai::ready($SITE, 'writer');
ok($ready['ok'] === true && ($ready['provider']['model'] ?? '') !== '', '配好模型后 ready 为 true');
ok(Ai::ready($SITE, 'no_such_agent')['ok'] === false, '助手不存在时 ready 为 false');
Ai::setEnabled('site_bare', false);
ok(Ai::ready('site_bare', 'writer')['ok'] === false, '总开关关闭时 ready 为 false');
Ai::setEnabled($SITE, false);
ok(Ai::ready($SITE, 'writer')['ok'] === false, '站点关掉总开关后 ready 也变 false');

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
@unlink($dbFile);
@unlink($dbFile . '-wal');
@unlink($dbFile . '-shm');
@rmdir($tmpDir);
exit($fail > 0 ? 1 : 0);
