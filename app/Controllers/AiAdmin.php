<?php
/**
 * 后台 AI 面板（trait，挂在 Admin 上）
 *
 * 原则：AI 只产出结构与建议，落库前一定经过人的确认或进入草稿；
 * 所有写操作读 Auth::assertCsrf()；日志/素材落 data/ai 与 data/exports。
 */
declare(strict_types=1);

trait AiAdminTrait
{
    /* ============================================================
     * 开关与模型配置
     * ============================================================ */

    public static function aiIndex(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'ai');
        $sid = (string) $c['site']['id'];
        AiAgents::ensure($sid);

        $providers = AiProviders::all($sid);
        $agents = AiAgents::all($sid);
        $materials = Db::all('SELECT * FROM ai_materials WHERE site_id = ? ORDER BY created_at DESC LIMIT 10', [$sid]);
        $runsCount = AiRuns::countByStatus($sid);
        $recent = AiRuns::recent($sid, 5);

        Res::html(Views::admin('ai', [
            'enabled' => Ai::enabled($sid),
            'ready' => Ai::ready($sid),
            'providers' => $providers,
            'agents' => $agents,
            'tools' => AiTools::registry(),
            'materials' => $materials,
            'runsCount' => $runsCount,
            'recent' => $recent,
            'csrf' => Auth::csrf(),
        ], $c, 'AI 助手'));
    }

    public static function aiToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $on = !empty(Req::body()['enabled']);
        if ($on && AiProviders::pick($sid) === null) {
            self::go((string) $c['site']['slug'], '/ai', '', '先配一个模型，再打开开关');
            return;
        }
        Ai::setEnabled($sid, $on);
        self::go((string) $c['site']['slug'], '/ai', $on ? 'AI 已打开，生成内容会发到外部模型' : 'AI 已关闭');
    }

    public static function aiProviderSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        try {
            AiProviders::save($sid, Req::body());
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/ai', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/ai', '模型配置已保存');
    }

    public static function aiProviderDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        AiProviders::remove((string) $args['id']);
        self::go((string) $c['site']['slug'], '/ai', '模型配置已删除');
    }

    public static function aiAgentSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        try {
            AiAgents::save($sid, Req::body());
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/ai', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/ai', '助手设置已保存');
    }

    public static function aiAgentDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        try {
            AiAgents::remove((string) $args['id']);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/ai', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/ai', '助手已删除');
    }

    /** 连通性测试：发一句最短的话，只验证能不能通 */
    public static function aiTest(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $res = Ai::run($sid, 'fixer', [
            'action' => 'test',
            'user_id' => (string) $c['user']['id'],
            'subject' => '只回复两个字：通了',
            'context' => ['site' => $c['site']],
            'json' => false,
            'max_tokens' => 32,
            'temperature' => 0,
        ]);
        if (!$res['ok']) {
            self::go((string) $c['site']['slug'], '/ai', '', '连不上：' . (string) $res['error']);
            return;
        }
        self::go((string) $c['site']['slug'], '/ai', '模型通了，返回：' . mb_substr(trim((string) $res['text']), 0, 40));
    }

    /* ============================================================
     * 运行记录
     * ============================================================ */

    public static function aiRuns(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'ai');
        $sid = (string) $c['site']['id'];
        $page = max(1, (int) (Req::query('page') ?? 1));
        $per = 20;
        $rows = Db::all(
            'SELECT * FROM ai_runs WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per),
            [$sid]
        );
        $total = (int) (Db::val('SELECT COUNT(*) FROM ai_runs WHERE site_id = ?', [$sid]) ?? 0);
        $exports = self::aiExportFiles($sid);

        Res::html(Views::admin('ai_runs', [
            'rows' => $rows,
            'page' => $page,
            'per' => $per,
            'total' => $total,
            'exports' => $exports,
            'csrf' => Auth::csrf(),
        ], $c, 'AI 运行记录'));
    }

    public static function aiRunDiscard(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $run = AiRuns::get((string) $args['id']);
        if ($run === null || (string) $run['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/ai/runs', '', '记录不存在');
            return;
        }
        AiRuns::markApplied((string) $run['id']);
        $back = trim((string) (Req::body()['back'] ?? ''));
        self::go((string) $c['site']['slug'], $back !== '' ? $back : '/ai/runs', '这条建议已丢弃');
    }

    /** 导出文件列表（大纲、素材文本） */
    private static function aiExportFiles(string $siteId): array
    {
        $dir = self::aiDir($siteId) . '/exports';
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..' || !is_file($dir . '/' . $f)) {
                continue;
            }
            $out[] = ['name' => $f, 'size' => (int) filesize($dir . '/' . $f), 'mtime' => (int) filemtime($dir . '/' . $f)];
        }
        usort($out, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return array_slice($out, 0, 20);
    }

    private static function aiDir(string $siteId): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $dir = $root . '/data/ai/' . preg_replace('/[^A-Za-z0-9_\-]/', '', $siteId);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /** 导出文件下载（只允许本站在 exports 目录下的文件名） */
    public static function aiExport(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $name = basename((string) (Req::query('file') ?? ''));
        if ($name === '' || !preg_match('/^[A-Za-z0-9._\-]+$/', $name)) {
            Res::err(404, '文件不存在');
            return;
        }
        $path = self::aiDir($sid) . '/exports/' . $name;
        if (!is_file($path)) {
            Res::err(404, '文件不存在');
            return;
        }
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
    }

    /* ============================================================
     * P1：块编辑器里的生成 / 改写 / 采纳
     * ============================================================ */

    /** 生成初稿：落成块文档（默认追加，可选整页替换） */
    public static function entryBlocksAi(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entry = Entries::get($sid, (string) $args['id']);
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '内容不存在');
            return;
        }
        $back = '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        $collection = Collections::get($sid, (string) $entry['collection_id']);

        $refs = [];
        foreach ((array) ($in['materials'] ?? []) as $mid) {
            $mid = trim((string) $mid);
            if ($mid === '') {
                continue;
            }
            $mt = Db::one('SELECT * FROM ai_materials WHERE id = ? AND site_id = ?', [$mid, $sid]);
            if ($mt === null) {
                continue;
            }
            $path = (string) ($mt['text_path'] ?? '');
            $text = $path !== '' && is_file($path) ? (string) file_get_contents($path) : (string) ($mt['summary'] ?? '');
            $refs[] = "【素材卡：{$mt['title']}】\n" . mb_substr($text, 0, 3000);
        }

        $urls = [];
        foreach (preg_split('/\r?\n/', (string) ($in['ref_urls'] ?? '')) as $line) {
            $line = trim((string) $line);
            if ($line !== '' && preg_match('#^https?://#i', $line)) {
                $urls[] = $line;
            }
        }

        $res = Ai::write($sid, [
            'subject' => (string) ($in['subject'] ?? ''),
            'length' => (string) ($in['length'] ?? 'standard'),
            'tone' => (string) ($in['tone'] ?? ''),
            'outline' => (string) ($in['outline'] ?? ''),
            'ref_urls' => $urls,
            'materials' => $refs,
            'entry_id' => (string) $entry['id'],
            'user_id' => (string) $c['user']['id'],
            'context' => [
                'site' => $c['site'],
                'entry' => $entry,
                'collection_name' => (string) ($collection['name'] ?? ''),
                'materials' => $refs,
            ],
        ]);
        if (!$res['ok']) {
            self::go((string) $c['site']['slug'], $back, '', '生成失败：' . (string) $res['error']);
            return;
        }

        $mode = (string) ($in['mode'] ?? 'append');
        $existing = $mode === 'replace' ? [] : Blocks::documentOf($entry);
        $blocks = array_merge($existing, (array) $res['blocks']);
        try {
            $blocks = Blocks::normalizeDocument($blocks);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        $rev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($rev === false) {
            self::go((string) $c['site']['slug'], $back, '', '这条内容刚被别人改过，刷新页面再来一次');
            return;
        }
        $tail = (string) ($entry['status'] ?? '') === 'published' ? '（这页已发布，前台马上能看到，想先看效果就切回草稿）' : '';
        self::go(
            (string) $c['site']['slug'],
            $back,
            'AI 写了 ' . count((array) $res['blocks']) . ' 块，整页现在 ' . count($blocks) . ' 块' . $tail
        );
    }

    /** 单块改写：先出建议，不写进页面 */
    public static function blockAiRewrite(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entryId = trim((string) ($in['entry_id'] ?? ''));
        $blockId = trim((string) ($in['block_id'] ?? ''));
        $entry = $entryId !== '' ? Entries::get($sid, $entryId) : null;
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '内容不存在');
            return;
        }
        $back = '/entries/' . rawurlencode($entryId) . '/blocks';
        $block = null;
        foreach (Blocks::documentOf($entry) as $b) {
            if ((string) ($b['id'] ?? '') === $blockId) {
                $block = $b;
                break;
            }
        }
        if ($block === null) {
            self::go((string) $c['site']['slug'], $back, '', '这个块已经不在页面里了，刷新再试');
            return;
        }
        $res = Ai::rewriteBlock($sid, $block, (string) ($in['action'] ?? 'polish'), [
            'entry_id' => $entryId,
            'user_id' => (string) $c['user']['id'],
            'context' => ['site' => $c['site'], 'entry' => $entry],
        ]);
        if (!$res['ok']) {
            self::go((string) $c['site']['slug'], $back, '', '改写失败：' . (string) $res['error']);
            return;
        }
        self::go((string) $c['site']['slug'], $back, '改写好了，往下看建议卡，确认没问题再采纳');
    }

    /** AI 生成整块：返回 {ok, block, html}（不落库） */
    public static function blockAiGenerate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $type = trim((string) ($in['type'] ?? 'hero'));
        $res = Ai::generateBlock($sid, (string) ($in['prompt'] ?? ''), $type, [
            'entry_id' => trim((string) ($in['entry_id'] ?? '')),
            'user_id' => (string) $c['user']['id'],
            'context' => ['site' => $c['site']],
        ]);
        header('Content-Type: application/json; charset=utf-8');
        if (!$res['ok']) {
            echo json_encode(['ok' => false, 'error' => (string) ($res['error'] ?? '生成失败')], JSON_UNESCAPED_UNICODE);
            return;
        }
        $type = (string) $res['type'];
        $block = ['id' => Blocks::newId(), 'type' => $type, 'data' => (array) $res['data']];
        $html = Blocks::renderBlock($block, ['site' => $c['site']]);
        $def = Blocks::def($type);
        $fieldsHtml = '';
        if ($def !== null) {
            foreach ((array) ($def['fields'] ?? []) as $f) {
                $fieldsHtml .= Views::render('partial/block_field', [
                    'f' => $f,
                    'val' => $block['data'][(string) ($f['key'] ?? '')] ?? '',
                    'prefix' => 'blocks[__UID__][data]',
                ]);
            }
        }
        echo json_encode(['ok' => true, 'block' => $block, 'html' => $html, 'fields_html' => $fieldsHtml], JSON_UNESCAPED_UNICODE);
    }

    /** AI 建议分身：返回 {ok, name, conditions, payload}（不落库） */
    public static function blockVariantAiSuggest(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entryId = trim((string) ($in['entry_id'] ?? ''));
        $ref = trim((string) ($in['ref'] ?? ''));
        $entry = $entryId !== '' ? Entries::get($sid, $entryId) : null;
        header('Content-Type: application/json; charset=utf-8');
        if ($entry === null) {
            echo json_encode(['ok' => false, 'error' => '内容不存在'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $block = null;
        foreach (Blocks::documentOf($entry) as $b) {
            if ((string) ($b['id'] ?? '') === $ref) {
                $block = $b;
                break;
            }
        }
        if ($block === null) {
            echo json_encode(['ok' => false, 'error' => '块不存在'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $res = Ai::suggestVariant($sid, $block, (string) ($in['prompt'] ?? ''), [
            'entry_id' => $entryId,
            'user_id' => (string) $c['user']['id'],
            'context' => ['site' => $c['site'], 'entry' => $entry],
        ]);
        if (!$res['ok']) {
            echo json_encode(['ok' => false, 'error' => (string) ($res['error'] ?? '建议失败')], JSON_UNESCAPED_UNICODE);
            return;
        }
        echo json_encode([
            'ok' => true,
            'name' => (string) $res['name'],
            'conditions' => $res['conditions'],
            'payload' => $res['payload'],
        ], JSON_UNESCAPED_UNICODE);
    }

    /** 采纳建议：把 run 里的 text 写回该块的主文本字段 */
    public static function blockAiApply(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entryId = trim((string) ($in['entry_id'] ?? ''));
        $run = AiRuns::get(trim((string) ($in['run_id'] ?? '')));
        if ($run === null || (string) $run['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/entries', '', '找不到这条建议');
            return;
        }
        $back = '/entries/' . rawurlencode($entryId) . '/blocks';
        $entry = Entries::get($sid, $entryId);
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '内容不存在');
            return;
        }
        $json = (array) ($run['output_json_decoded'] ?? []);
        $text = trim((string) ($json['text'] ?? ''));
        if ($text === '') {
            self::go((string) $c['site']['slug'], $back, '', '这条建议是空的，重新生成一次');
            return;
        }
        $blockId = (string) ($run['target_ref'] ?? '');
        $blocks = Blocks::documentOf($entry);
        $hit = false;
        foreach ($blocks as $i => $b) {
            if ((string) ($b['id'] ?? '') !== $blockId) {
                continue;
            }
            $field = self::aiTargetField((array) $b);
            if ($field === null) {
                self::go((string) $c['site']['slug'], $back, '', '这个组件文字是分类填的，采纳不了，直接复制过去手填');
                return;
            }
            $data = (array) ($b['data'] ?? []);
            $data[$field] = $text;
            $blocks[$i]['data'] = $data;
            $hit = true;
            break;
        }
        if (!$hit) {
            self::go((string) $c['site']['slug'], $back, '', '那个块已经不在了，建议作废');
            return;
        }
        try {
            $blocks = Blocks::normalizeDocument($blocks);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        $rev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($rev === false) {
            self::go((string) $c['site']['slug'], $back, '', '保存时被并发改动了，刷新再采纳');
            return;
        }
        AiRuns::markApplied((string) $run['id']);
        self::go((string) $c['site']['slug'], $back, '已采纳，页面内容更新了' . ((string) ($entry['status'] ?? '') === 'published' ? '（前台同步生效）' : ''));
    }

    /** 找这个块承载正文的字段 */
    private static function aiTargetField(array $block): ?string
    {
        $def = Blocks::def((string) ($block['type'] ?? ''));
        if ($def === null) {
            return null;
        }
        foreach ((array) $def['fields'] as $f) {
            $t = (string) ($f['type'] ?? '');
            if (in_array($t, ['textarea', 'richtext', 'html', 'text'], true)) {
                return (string) $f['key'];
            }
        }
        return null;
    }

    /* ============================================================
     * P2：长文转大纲 / 素材解析
     * ============================================================ */

    public static function entryOutline(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entry = Entries::get($sid, (string) $args['id']);
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '内容不存在');
            return;
        }
        $back = '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        $res = Ai::outline($sid, [
            'entry_id' => (string) $entry['id'],
            'user_id' => (string) $c['user']['id'],
            'blocks' => Blocks::documentOf($entry),
            'context' => ['site' => $c['site'], 'entry' => $entry],
        ]);
        if (!$res['ok']) {
            self::go((string) $c['site']['slug'], $back, '', '大纲没生成出来：' . (string) $res['error']);
            return;
        }

        $title = trim((string) ($res['title'] ?? ''));
        if ($title === '') {
            $title = (string) $entry['title'];
        }
        $md = '# ' . $title . "\n\n";
        foreach ((array) $res['slides'] as $i => $s) {
            $md .= '## ' . ($i + 1) . '. ' . (string) $s['title'] . "\n\n";
            foreach ((array) $s['points'] as $p) {
                $md .= '- ' . (string) $p . "\n";
            }
            $md .= "\n";
        }
        $md .= "---\n来源页面：" . (string) $entry['title'] . "（由 AI 整理，仅供汇报参考）\n";

        $dir = self::aiDir($sid) . '/exports';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = 'outline-' . date('Ymd-His') . '-' . substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $entry['id']), -6) . '.md';
        @file_put_contents($dir . '/' . $name, $md);
        AiRuns::markApplied((string) $res['run_id']);
        self::go((string) $c['site']['slug'], $back, '大纲已生成：' . $name . '，在「运行记录」页可以下载');
    }

    /** 素材解析：把上传的文件读成可引用文本 */
    public static function mediaAiParse(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = '/media';
        try {
            $media = Media::get($sid, (string) $args['id']);
        } catch (Throwable $e) {
            self::go((string) $c['site']['slug'], $back, '', '文件不存在');
            return;
        }
        $parsed = self::readMaterial((array) $media);
        if (!$parsed['ok']) {
            self::go((string) $c['site']['slug'], $back, '', $parsed['error']);
            return;
        }

        $summaryRes = Ai::run($sid, 'fixer', [
            'action' => 'material_summary',
            'media_id' => (string) $media['id'],
            'user_id' => (string) $c['user']['id'],
            'subject' => "把这份资料整理成写稿素材卡：三句摘要 + 5-8 条要点关键词。输出 JSON {\"summary\":\"...\",\"points\":[\"...\"]}\n\n资料正文：\n"
                . mb_substr($parsed['text'], 0, 6000),
            'context' => ['site' => $c['site']],
            'json' => true,
            'max_tokens' => 1200,
        ]);
        $summary = '';
        $points = [];
        if ($summaryRes['ok']) {
            $sj = (array) ($summaryRes['json'] ?? []);
            $summary = trim((string) ($sj['summary'] ?? ''));
            foreach ((array) ($sj['points'] ?? []) as $p) {
                if (is_scalar($p) && trim((string) $p) !== '') {
                    $points[] = mb_substr(trim((string) $p), 0, 80);
                }
            }
        } else {
            $summary = '（模型没跑通：' . (string) $summaryRes['error'] . '，已保留原文，可手动写摘要）';
        }

        $dir = self::aiDir($sid) . '/materials';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $txtPath = $dir . '/' . preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $media['id']) . '.txt';
        @file_put_contents($txtPath, $parsed['text']);

        $now = Str::now();
        Db::q(
            'INSERT INTO ai_materials(id, site_id, media_id, title, kind, chars, summary, outline_json, text_path, status, error, created_at, updated_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                Str::shortuuid(), $sid, (string) $media['id'], (string) ($media['filename'] ?? ''), $parsed['kind'],
                mb_strlen($parsed['text']), $summary, json_encode($points, JSON_UNESCAPED_UNICODE), $txtPath, 'ready', '', $now, $now,
            ]
        );
        self::go((string) $c['site']['slug'], $back, '素材卡做好了：' . mb_strlen($parsed['text']) . ' 字，写初稿时可以勾选它当参考资料');
    }

    /** 把文件读成纯文本（txt/md/csv/html/docx/pdf 文本层） */
    private static function readMaterial(array $media): array
    {
        $name = strtolower((string) ($media['filename'] ?? ''));
        $mime = strtolower((string) ($media['mime'] ?? ''));
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        try {
            $stream = Media::driver()->readStream((string) $media['storage_key']);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '文件读不出来：' . $e->getMessage(), 'text' => '', 'kind' => ''];
        }
        if (!is_resource($stream)) {
            return ['ok' => false, 'error' => '文件读不出来，可能已经不在存储里了', 'text' => '', 'kind' => ''];
        }
        $bin = (string) stream_get_contents($stream);
        if (strlen($bin) > 8 * 1024 * 1024) {
            return ['ok' => false, 'error' => '文件超过 8MB，先拆一份小点的', 'text' => '', 'kind' => ''];
        }

        if (in_array($ext, ['txt', 'md', 'markdown', 'csv', 'json'], true) || str_starts_with($mime, 'text/')) {
            $text = $bin;
            if ($ext === 'html' || $ext === 'htm' || str_contains($mime, 'html')) {
                $text = AiTools::readable($bin);
            }
            return ['ok' => true, 'text' => trim($text), 'kind' => $ext !== '' ? $ext : 'txt', 'error' => ''];
        }

        if ($ext === 'docx') {
            $tmp = tempnam(sys_get_temp_dir(), 'aidoc');
            @file_put_contents((string) $tmp, $bin);
            $text = '';
            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open((string) $tmp) === true) {
                    $xml = (string) $zip->getFromName('word/document.xml');
                    $zip->close();
                    $xml = preg_replace('#</w:p>#', "\n", $xml) ?? $xml;
                    $text = AiTools::readable($xml);
                }
            }
            @unlink((string) $tmp);
            if (trim($text) === '') {
                return ['ok' => false, 'error' => 'docx 解不开，可能是加密文档', 'text' => '', 'kind' => 'docx'];
            }
            return ['ok' => true, 'text' => trim($text), 'kind' => 'docx', 'error' => ''];
        }

        if ($ext === 'pdf') {
            $text = self::pdfText($bin);
            if (trim($text) === '') {
                return ['ok' => false, 'error' => '这份 PDF 提不出文字（大概率是扫描件或用了嵌入字体），暂时只能手填摘要', 'text' => '', 'kind' => 'pdf'];
            }
            return ['ok' => true, 'text' => trim($text) . "\n\n（提示：PDF 文本层提取在中文排版里可能丢字，引用前对一下原文）", 'kind' => 'pdf', 'error' => ''];
        }

        if (str_starts_with($mime, 'image/')) {
            return ['ok' => false, 'error' => '图片不做出文素材，走图片理解或手写摘要更靠谱', 'text' => '', 'kind' => 'image'];
        }

        return ['ok' => false, 'error' => '这个格式暂时读不了：' . ($ext !== '' ? $ext : $mime), 'text' => '', 'kind' => $ext];
    }

    /** 极简 PDF 文本层提取：解 stream + 抓 Tj/TJ，够用于纯文本型 PDF */
    private static function pdfText(string $bin): string
    {
        $out = '';
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $bin, $m)) {
            foreach ($m[1] as $chunk) {
                $data = @gzuncompress($chunk);
                if ($data === false) {
                    $data = $chunk;
                }
                if (!is_string($data) || $data === '') {
                    continue;
                }
                if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)\s*Tj|\[(?:[^\[\]]|\\\\.)*\]\s*TJ/s', $data, $mm)) {
                    foreach ($mm[0] as $piece) {
                        preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $piece, $strs);
                        foreach ($strs[0] as $s) {
                            $s = substr($s, 1, -1);
                            $s = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $s);
                            $out .= $s;
                        }
                        $out .= ' ';
                    }
                    $out .= "\n";
                }
            }
        }
        $out = preg_replace("/[ \t]+/", ' ', $out) ?? $out;
        return trim($out);
    }

    /* ============================================================
     * P1：皮肤建议
     * ============================================================ */

    public static function templateAiStyle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $tpl = Templates::find($sid, (string) $args['id']);
        if ($tpl === null) {
            self::go((string) $c['site']['slug'], '/templates', '', '模板不存在');
            return;
        }
        $res = Ai::style($sid, [
            'hint' => (string) (Req::body()['hint'] ?? ''),
            'target_ref' => 'tpl:' . (string) $tpl['id'],
            'user_id' => (string) $c['user']['id'],
            'context' => ['site' => $c['site'], 'tokens' => (array) ($tpl['tokens'] ?? [])],
        ]);
        $back = '/templates/' . rawurlencode((string) $tpl['id']);
        if (!$res['ok']) {
            self::go((string) $c['site']['slug'], $back, '', '没给出方案：' . (string) $res['error']);
            return;
        }
        self::go((string) $c['site']['slug'], $back, '方案给出来了，在页面上方确认后再应用');
    }

    public static function templateAiApply(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $tpl = Templates::find($sid, (string) $args['id']);
        if ($tpl === null) {
            self::go((string) $c['site']['slug'], '/templates', '', '模板不存在');
            return;
        }
        $back = '/templates/' . rawurlencode((string) $tpl['id']);
        $run = AiRuns::get(trim((string) ($in['run_id'] ?? '')));
        if ($run === null || (string) $run['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], $back, '', '找不到这条方案');
            return;
        }
        $json = (array) ($run['output_json_decoded'] ?? []);
        $tokens = (array) ($json['tokens'] ?? []);
        $patch = [];
        $current = (array) ($tpl['tokens'] ?? []);
        $changed = [];
        foreach (Templates::SLOTS as $slot) {
            $slot = (string) $slot;
            if (!isset($tokens[$slot]) || !is_scalar($tokens[$slot])) {
                continue;
            }
            $v = trim((string) $tokens[$slot]);
            if ($v === '' || preg_match('#<|javascript:#i', $v)) {
                continue;
            }
            if ((string) ($current[$slot] ?? '') !== $v) {
                $current[$slot] = $v;
                $changed[] = $slot;
            }
        }
        $patch['tokens'] = $current;
        $body = trim((string) ($in['apply_skeleton'] ?? '')) !== '' ? (string) ($json['skeleton'] ?? '') : '';
        if ($body !== '') {
            $patch['body'] = Render::sanitizeHtml($body, true);
        }
        if ($changed === [] && $body === '') {
            self::go((string) $c['site']['slug'], $back, '', '这套方案跟现在一样，没东西可改');
            return;
        }
        try {
            Templates::update($sid, (string) $tpl['id'], $patch);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        AiRuns::markApplied((string) $run['id']);
        self::go((string) $c['site']['slug'], $back, '皮肤已更新：' . (count($changed) > 0 ? implode('、', array_slice($changed, 0, 6)) : '仅骨架'));
    }
}
