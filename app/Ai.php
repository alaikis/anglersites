<?php
/**
 * AI Agent 内核（P0/P1/P2）
 *
 * 设计原则：
 *  - 不引入 Composer，协议对齐 OpenAI 兼容 /chat/completions
 *  - Provider → Agent → Tool → Run 四层，全部站点级隔离
 *  - AI 只产出结构（块 JSON / token 值 / 文本建议），落库永远走人的确认或草稿
 *  - 机器判定字段（is_bot/risk_score 等）不进上下文，继承平台红线
 */
declare(strict_types=1);

/* ============================================================
 * 密钥：api_key 只存密文
 * ============================================================ */

final class AiCrypto
{
    private static function key(): string
    {
        $secret = (string) (Env::get('APP_KEY') ?: Env::get('APP_SECRET') ?: '');
        if ($secret === '') {
            // 没配密钥时退化为站点无关的稳定派生值，仅用于本地演示环境
            $secret = 'anglersites|' . (string) (Env::get('DB_PATH') ?: 'data/app.sqlite');
        }
        return hash('sha256', 'ai-provider|' . $secret, true);
    }

    public static function seal(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new HttpError('密钥加密失败，检查 PHP openssl 扩展', 500);
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function open(string $blob): string
    {
        if ($blob === '' || !str_starts_with($blob, 'v1:')) {
            return '';
        }
        $raw = base64_decode(substr($blob, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    /** 后台只展示尾号，永不回显明文 */
    public static function hint(string $plain): string
    {
        $len = mb_strlen($plain);
        if ($len === 0) {
            return '';
        }
        return $len <= 4 ? str_repeat('*', $len) : '****' . mb_substr($plain, -4);
    }
}

/* ============================================================
 * HTTP 小工具（curl 优先，退化到 stream）
 * ============================================================ */

final class AiHttp
{
    public static function postJson(string $url, array $headers, array $body, int $timeout = 60): array
    {
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::send('POST', $url, $headers, (string) $payload, $timeout);
    }

    public static function get(string $url, int $timeout = 15, int $maxBytes = 262144): array
    {
        return self::send('GET', $url, [], '', $timeout, $maxBytes);
    }

    private static function send(string $method, string $url, array $headers, string $body, int $timeout, int $maxBytes = 1048576): array
    {
        $start = microtime(true);
        $headers[] = 'User-Agent: AnglerSites-AI/1.0';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => max(5, min(180, $timeout)),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
            ];
            if ($method !== 'GET' && $body !== '') {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return [
                'ok' => $resp !== false && $code >= 200 && $code < 300,
                'code' => $code,
                'body' => is_string($resp) ? $resp : '',
                'error' => $resp === false ? ('网络请求失败：' . $err) : ($code >= 300 ? ('接口返回 HTTP ' . $code) : ''),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            ];
        }

        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => max(5, min(180, $timeout)),
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 3,
        ]]);
        $resp = @file_get_contents($url, false, $ctx, 0, $maxBytes);
        $code = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
                    $code = (int) $m[1];
                }
            }
        }
        return [
            'ok' => $resp !== false && $code >= 200 && $code < 300,
            'code' => $code,
            'body' => is_string($resp) ? $resp : '',
            'error' => $resp === false ? '网络请求失败（可能是 PHP 未启用 curl 或无出网权限）' : ($code >= 300 ? '接口返回 HTTP ' . $code : ''),
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }
}

/* ============================================================
 * Provider
 * ============================================================ */

final class AiProviders
{
    public const STATUSES = ['active' => '启用', 'paused' => '停用'];

    public static function all(?string $siteId): array
    {
        $rows = Db::all(
            'SELECT * FROM ai_providers WHERE site_id IS NULL OR site_id = ? ORDER BY created_at DESC',
            [$siteId ?? '']
        );
        return array_map([self::class, 'out'], $rows);
    }

    public static function get(string $id): ?array
    {
        $row = Db::one('SELECT * FROM ai_providers WHERE id = ?', [$id]);
        return $row === null ? null : self::out($row);
    }

    /** 取一个可用配置：站点专属优先，其次全局 */
    public static function pick(?string $siteId): ?array
    {
        $row = Db::one(
            "SELECT * FROM ai_providers WHERE status = 'active' AND site_id = ? ORDER BY created_at DESC LIMIT 1",
            [$siteId ?? '']
        );
        if ($row === null) {
            $row = Db::one(
                "SELECT * FROM ai_providers WHERE status = 'active' AND site_id IS NULL ORDER BY created_at DESC LIMIT 1"
            );
        }
        if ($row === null) {
            return null;
        }
        $p = self::out($row);
        $p['api_key'] = AiCrypto::open((string) $row['api_key_enc']);
        return $p;
    }

    public static function save(?string $siteId, array $in): string
    {
        $id = trim((string) ($in['id'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        $baseUrl = rtrim(trim((string) ($in['base_url'] ?? '')), '/');
        $model = trim((string) ($in['model'] ?? ''));
        $key = trim((string) ($in['api_key'] ?? ''));
        $timeout = max(10, min(180, (int) ($in['timeout'] ?? 60)));
        $jsonMode = !empty($in['json_mode']) ? 1 : 0;
        $status = array_key_exists((string) ($in['status'] ?? ''), self::STATUSES) ? (string) $in['status'] : 'active';

        if ($baseUrl === '' || !preg_match('#^https?://#i', $baseUrl)) {
            throw new HttpError('填一下接口地址，形如 https://api.deepseek.com/v1', 422);
        }
        if ($model === '') {
            throw new HttpError('模型名不能空，比如 deepseek-chat', 422);
        }
        if ($name === '') {
            $name = $model;
        }
        $now = Str::now();

        if ($id !== '') {
            $row = Db::one('SELECT * FROM ai_providers WHERE id = ?', [$id]);
            if ($row === null) {
                throw new HttpError('这条模型配置不在了', 404);
            }
            $enc = (string) $row['api_key_enc'];
            if ($key !== '' && !str_starts_with($key, '****')) {
                $enc = AiCrypto::seal($key);
            }
            Db::q(
                'UPDATE ai_providers SET name=?, base_url=?, model=?, api_key_enc=?, timeout=?, json_mode=?, status=?, updated_at=? WHERE id=?',
                [$name, $baseUrl, $model, $enc, $timeout, $jsonMode, $status, $now, $id]
            );
            return $id;
        }

        if ($key === '') {
            throw new HttpError('第一次保存要填 API Key', 422);
        }
        $newId = Str::shortuuid();
        Db::q(
            'INSERT INTO ai_providers(id, site_id, name, base_url, model, api_key_enc, timeout, json_mode, status, created_at, updated_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$newId, $siteId, $name, $baseUrl, $model, AiCrypto::seal($key), $timeout, $jsonMode, $status, $now, $now]
        );
        return $newId;
    }

    public static function remove(string $id): void
    {
        Db::q('DELETE FROM ai_providers WHERE id = ?', [$id]);
    }

    private static function out(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'site_id' => $r['site_id'] === null ? null : (string) $r['site_id'],
            'name' => (string) $r['name'],
            'base_url' => (string) $r['base_url'],
            'model' => (string) $r['model'],
            'key_hint' => AiCrypto::hint(AiCrypto::open((string) $r['api_key_enc'])),
            'timeout' => (int) $r['timeout'],
            'json_mode' => (int) $r['json_mode'],
            'status' => (string) $r['status'],
            'api_key' => '',
        ];
    }
}

/* ============================================================
 * Agent（内置 writer / styler / fixer + 可自定义）
 * ============================================================ */

final class AiAgents
{
    public const BUILTIN = ['writer', 'styler', 'fixer'];

    private const DEFAULT_TOOLS = [
        'site_context' => ['site_context', 'entry_context'],
        'writer' => ['site_context', 'entry_context', 'fetch_url'],
        'styler' => ['site_context', 'theme_slots'],
        'fixer' => ['site_context'],
    ];

    public static function defaults(): array
    {
        return [
            'writer' => [
                'name' => '写手（长文 / 初稿）',
                'system_prompt' => "你是建站平台里的中文写手，服务对象是不会写代码的中小站长。\n"
                    . "你要把一句话主题写成可直接排版的页面初稿：结构清楚、每段不超过四句、不用营销腔。\n"
                    . "只用真实存在的信息；缺资料就写通用而具体的内容，绝不编造数据、案例、客户名、奖项。\n"
                    . "不要输出 Markdown，不要输出解释，只输出约定格式的 JSON。",
                'temperature' => 0.7,
                'max_tokens' => 3000,
                'output_schema_json' => '{"title":"页面标题","summary":"一句话摘要","blocks":[{"type":"heading","data":{"text":"小标题","level":"2"}},{"type":"paragraph","data":{"text":"段落正文"}}]}',
            ],
            'styler' => [
                'name' => '美化师（皮肤 / 骨架）',
                'system_prompt' => "你是建站平台的美化顾问。你只能改配色、字体、圆角、宽度这类皮肤参数，以及给出 [[tag:]] 模板骨架建议。\n"
                    . "严禁输出 CSS 文件、<script>、<style> 或任何 JS；严禁承诺改功能。\n"
                    . "配色要适合中文正文阅读，对比度够，不要花。只输出约定格式的 JSON。",
                'temperature' => 0.4,
                'max_tokens' => 1200,
                'output_schema_json' => '{"tokens":{"accent":"#0f766e","bg":"#ffffff","fg":"#111827","muted":"#6b7280","radius":"12px","width":"1120px","font_size":"17px","font_family":"system","header_style":"plain","list_style":"plain","hero_title":"主标题","footer_text":"页脚文案"},"reason":"一句话说明改动理由","skeleton":"<section class=\"sec\">[[tag:field key=body]]</section>"}',
            ],
            'fixer' => [
                'name' => '校稿（润色 / 精简 / 翻译）',
                'system_prompt' => "你是中文校稿编辑，只改文字不动结构。保持原意、保留专有名词与数字。\n"
                    . "改写要克制：润色不注水，精简不丢信息，翻译成目标语言后仍符合当地表达习惯。\n"
                    . "只输出约定格式的 JSON。",
                'temperature' => 0.3,
                'max_tokens' => 2000,
                'output_schema_json' => '{"text":"改写后的正文","note":"一句话说明改了什么"}',
            ],
        ];
    }

    /** 首次进入 AI 页时把内置 agent 写进库，之后可在后台改 */
    public static function ensure(?string $siteId): void
    {
        $exists = (int) (Db::val('SELECT COUNT(*) FROM ai_agents WHERE site_id IS NULL OR site_id = ?', [$siteId ?? '']) ?? 0);
        if ($exists > 0) {
            return;
        }
        foreach (self::defaults() as $slug => $d) {
            Db::q(
                'INSERT INTO ai_agents(id, site_id, slug, name, system_prompt, temperature, max_tokens, tools_json, output_schema_json, status, created_at, updated_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    Str::shortuuid(), $siteId, $slug, (string) $d['name'], (string) $d['system_prompt'],
                    (float) $d['temperature'], (int) $d['max_tokens'],
                    json_encode(self::DEFAULT_TOOLS[$slug] ?? ['site_context'], JSON_UNESCAPED_UNICODE),
                    (string) $d['output_schema_json'], 'active', Str::now(), Str::now(),
                ]
            );
        }
    }

    public static function all(?string $siteId): array
    {
        $rows = Db::all(
            'SELECT * FROM ai_agents WHERE site_id IS NULL OR site_id = ? ORDER BY created_at ASC',
            [$siteId ?? '']
        );
        return array_map([self::class, 'out'], $rows);
    }

    public static function bySlug(?string $siteId, string $slug): ?array
    {
        $row = Db::one(
            'SELECT * FROM ai_agents WHERE slug = ? AND site_id = ? ORDER BY created_at DESC LIMIT 1',
            [$slug, $siteId ?? '']
        );
        if ($row === null) {
            $row = Db::one(
                "SELECT * FROM ai_agents WHERE slug = ? AND site_id IS NULL AND status = 'active' ORDER BY created_at DESC LIMIT 1",
                [$slug]
            );
        }
        return $row === null ? null : self::out($row);
    }

    public static function get(string $id): ?array
    {
        $row = Db::one('SELECT * FROM ai_agents WHERE id = ?', [$id]);
        return $row === null ? null : self::out($row);
    }

    public static function save(?string $siteId, array $in): string
    {
        $id = trim((string) ($in['id'] ?? ''));
        $slug = strtolower(trim((string) ($in['slug'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        $prompt = trim((string) ($in['system_prompt'] ?? ''));
        $temperature = (float) ($in['temperature'] ?? 0.6);
        $maxTokens = (int) ($in['max_tokens'] ?? 2048);
        $status = array_key_exists((string) ($in['status'] ?? ''), AiProviders::STATUSES) ? (string) $in['status'] : 'active';
        $tools = array_values(array_filter(array_map('trim', (array) ($in['tools'] ?? [])), static fn(string $t): bool => $t !== ''));
        $schema = trim((string) ($in['output_schema_json'] ?? ''));

        if ($slug === '' || !preg_match('/^[a-z0-9_\-]{2,24}$/', $slug)) {
            throw new HttpError('标识只能用小写字母、数字、下划线，2-24 位', 422);
        }
        if ($name === '') {
            throw new HttpError('给这个助手起个名字', 422);
        }
        $temperature = max(0.0, min(1.5, $temperature));
        $maxTokens = max(256, min(8000, $maxTokens));
        $tools = array_values(array_intersect($tools, array_keys(AiTools::registry())));

        if ($schema !== '') {
            $ok = Ai::extractJson($schema);
            if ($ok === null) {
                throw new HttpError('输出格式不是合法 JSON', 422);
            }
        }

        $now = Str::now();
        if ($id !== '') {
            Db::q(
                'UPDATE ai_agents SET slug=?, name=?, system_prompt=?, temperature=?, max_tokens=?, tools_json=?, output_schema_json=?, status=?, updated_at=? WHERE id=?',
                [$slug, $name, $prompt, $temperature, $maxTokens, json_encode($tools, JSON_UNESCAPED_UNICODE), $schema, $status, $now, $id]
            );
            return $id;
        }
        $newId = Str::shortuuid();
        Db::q(
            'INSERT INTO ai_agents(id, site_id, slug, name, system_prompt, temperature, max_tokens, tools_json, output_schema_json, status, created_at, updated_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            [$newId, $siteId, $slug, $name, $prompt, $temperature, $maxTokens, json_encode($tools, JSON_UNESCAPED_UNICODE), $schema, $status, $now, $now]
        );
        return $newId;
    }

    public static function remove(string $id): void
    {
        $row = Db::one('SELECT slug FROM ai_agents WHERE id = ?', [$id]);
        if ($row !== null && in_array((string) $row['slug'], self::BUILTIN, true)) {
            throw new HttpError('内置助手不能删，可以停用', 422);
        }
        Db::q('DELETE FROM ai_agents WHERE id = ?', [$id]);
    }

    private static function out(array $r): array
    {
        $tools = json_decode((string) ($r['tools_json'] ?? '[]'), true);
        return [
            'id' => (string) $r['id'],
            'site_id' => $r['site_id'] === null ? null : (string) $r['site_id'],
            'slug' => (string) $r['slug'],
            'name' => (string) $r['name'],
            'system_prompt' => (string) $r['system_prompt'],
            'temperature' => (float) $r['temperature'],
            'max_tokens' => (int) $r['max_tokens'],
            'tools' => is_array($tools) ? array_values(array_map('strval', $tools)) : [],
            'output_schema_json' => (string) $r['output_schema_json'],
            'status' => (string) $r['status'],
            'builtin' => in_array((string) $r['slug'], self::BUILTIN, true),
        ];
    }
}

/* ============================================================
 * 工具（只读；写操作一律回到人的确认）
 * ============================================================ */

final class AiTools
{
    /** 机器判定字段永远不进上下文 */
    private const BANNED = ['is_bot', 'bot_score', 'risk_score', 'is_reviewer', 'is_auditor', 'fingerprint'];

    public static function registry(): array
    {
        return [
            'site_context' => [
                'label' => '站点信息（名称 / 域名 / 语言）',
                'readonly' => true,
                'desc' => '当前站点的名称、描述、域名、语言与时区',
            ],
            'entry_context' => [
                'label' => '当前条目的标题与字段',
                'readonly' => true,
                'desc' => '正在编辑的这条内容的标题、集合、已有字段值',
            ],
            'theme_slots' => [
                'label' => '当前皮肤参数（token）',
                'readonly' => true,
                'desc' => '可以让美化师在现有基础上调色，而不是凭空猜',
            ],
            'fetch_url' => [
                'label' => '读取参考网页正文',
                'readonly' => true,
                'desc' => '抓取 1-3 个网页的正文作为参考资料（会出网）',
            ],
        ];
    }

    public static function prefetch(array $names, array $ctx): array
    {
        $out = [];
        foreach ($names as $name) {
            if (!isset(self::registry()[$name])) {
                continue;
            }
            try {
                $out[$name] = self::run($name, $ctx);
            } catch (Throwable $e) {
                $out[$name] = ['ok' => false, 'note' => $e->getMessage()];
            }
        }
        return $out;
    }

    public static function run(string $name, array $ctx): array
    {
        switch ($name) {
            case 'site_context':
                $site = (array) ($ctx['site'] ?? []);
                return ['ok' => true, 'data' => [
                    'name' => (string) ($site['name'] ?? ''),
                    'description' => (string) ($site['description'] ?? ''),
                    'domain' => (string) ($site['domain'] ?? ''),
                    'locale' => (string) ($site['locale'] ?? 'zh-CN'),
                    'timezone' => (string) ($site['timezone'] ?? ''),
                ]];

            case 'entry_context':
                $entry = (array) ($ctx['entry'] ?? []);
                $fields = json_decode((string) ($entry['data_json'] ?? '{}'), true);
                $fields = is_array($fields) ? $fields : [];
                foreach (self::BANNED as $k) {
                    unset($fields[$k]);
                }
                return ['ok' => true, 'data' => [
                    'title' => (string) ($entry['title'] ?? ''),
                    'slug' => (string) ($entry['slug'] ?? ''),
                    'collection' => (string) ($ctx['collection_name'] ?? ''),
                    'fields' => $fields,
                ]];

            case 'theme_slots':
                $tokens = (array) ($ctx['tokens'] ?? []);
                $slots = [];
                foreach (Templates::SLOTS as $slot) {
                    $slots[(string) $slot] = (string) ($tokens[(string) $slot] ?? '');
                }
                return ['ok' => true, 'data' => ['slots' => $slots]];

            case 'fetch_url':
                $urls = array_slice((array) ($ctx['ref_urls'] ?? []), 0, 3);
                $pages = [];
                foreach ($urls as $u) {
                    $u = trim((string) $u);
                    if ($u === '' || !preg_match('#^https?://#i', $u)) {
                        continue;
                    }
                    $res = AiHttp::get($u, 15, 262144);
                    $text = $res['ok'] ? self::readable($res['body']) : '';
                    $pages[] = [
                        'url' => $u,
                        'domain' => self::domain($u),
                        'ok' => $text !== '',
                        'text' => mb_substr($text, 0, 4000),
                        'note' => $text !== '' ? '已抓取正文，可引用，出处链接用 url 字段' : ($res['error'] !== '' ? $res['error'] : '没抓到正文'),
                    ];
                }
                return ['ok' => $pages !== [], 'data' => ['pages' => $pages]];

            default:
                throw new HttpError('未知工具：' . $name, 422);
        }
    }

    /** 取域名做署名用：https://www.a.com/x → a.com */
    public static function domain(string $url): string
    {
        $host = strtolower((string) parse_url(trim($url), PHP_URL_HOST));
        return (string) preg_replace('#^www\.#i', '', $host);
    }

    /** HTML → 可读纯文本（够用即可，不追求完美） */
    public static function readable(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|li|h[1-6]|tr)>#i', "\n", $html) ?? $html;
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
        return trim($text);
    }
}

/* ============================================================
 * Run / Step
 * ============================================================ */

final class AiRuns
{
    public static function start(array $row): string
    {
        $id = Str::shortuuid();
        Db::q(
            'INSERT INTO ai_runs(id, site_id, agent_id, agent_slug, entry_id, media_id, user_id, action, status, input_json, target_ref, created_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $id,
                (string) ($row['site_id'] ?? ''),
                $row['agent_id'] ?? null,
                (string) ($row['agent_slug'] ?? ''),
                $row['entry_id'] ?? null,
                $row['media_id'] ?? null,
                $row['user_id'] ?? null,
                (string) ($row['action'] ?? ''),
                'running',
                json_encode($row['input'] ?? [], JSON_UNESCAPED_UNICODE),
                (string) ($row['target_ref'] ?? ''),
                Str::now(),
            ]
        );
        return $id;
    }

    public static function step(string $runId, array $s): void
    {
        $seq = (int) (Db::val('SELECT COALESCE(MAX(seq), 0) + 1 FROM ai_steps WHERE run_id = ?', [$runId]) ?? 1);
        Db::q(
            'INSERT INTO ai_steps(id, run_id, seq, kind, tool_name, args_json, result_json, note, tokens, cost_ms, created_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [
                $seq > 0 ? Str::shortuuid() : Str::shortuuid(),
                $runId,
                $seq,
                (string) ($s['kind'] ?? 'llm'),
                (string) ($s['tool'] ?? ''),
                json_encode($s['args'] ?? [], JSON_UNESCAPED_UNICODE),
                json_encode($s['result'] ?? [], JSON_UNESCAPED_UNICODE),
                (string) ($s['note'] ?? ''),
                (int) ($s['tokens'] ?? 0),
                (int) ($s['cost_ms'] ?? 0),
                Str::now(),
            ]
        );
    }

    public static function finish(string $runId, string $text, ?array $json, int $tin, int $tout, int $costMs): void
    {
        Db::q(
            "UPDATE ai_runs SET status='done', output_text=?, output_json=?, tokens_in=?, tokens_out=?, cost_ms=? WHERE id=?",
            [
                mb_substr($text, 0, 20000),
                $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE),
                $tin, $tout, $costMs, $runId,
            ]
        );
    }

    public static function fail(string $runId, string $error, int $costMs = 0): void
    {
        Db::q("UPDATE ai_runs SET status='failed', error=?, cost_ms=? WHERE id=?", [mb_substr($error, 0, 500), $costMs, $runId]);
    }

    public static function markApplied(string $runId): void
    {
        Db::q("UPDATE ai_runs SET applied_at=? WHERE id=?", [Str::now(), $runId]);
    }

    public static function get(string $id): ?array
    {
        $row = Db::one('SELECT * FROM ai_runs WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row['output_json_decoded'] = json_decode((string) $row['output_json'], true);
        $row['input_decoded'] = json_decode((string) $row['input_json'], true);
        return $row;
    }

    public static function steps(string $id): array
    {
        return Db::all('SELECT * FROM ai_steps WHERE run_id = ? ORDER BY seq ASC', [$id]);
    }

    public static function recent(string $siteId, int $limit = 40): array
    {
        $limit = max(1, min(200, $limit));
        return Db::all('SELECT * FROM ai_runs WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . $limit, [$siteId]);
    }

    /** 某条目上待采纳的建议（不自动写库，等人点） */
    public static function pending(string $siteId, string $entryId, string $targetRef = ''): array
    {
        $sql = "SELECT * FROM ai_runs WHERE site_id = ? AND entry_id = ? AND status = 'done' AND applied_at IS NULL AND output_json != ''";
        $args = [$siteId, $entryId];
        if ($targetRef !== '') {
            $sql .= ' AND target_ref = ?';
            $args[] = $targetRef;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT 5';
        $rows = Db::all($sql, $args);
        foreach ($rows as &$r) {
            $r['output_json_decoded'] = json_decode((string) $r['output_json'], true);
        }
        return $rows;
    }

    /** 按 target_ref 找还没采纳的建议（模板皮肤这类没有 entry 的运行） */
    public static function pendingByTarget(string $siteId, string $targetRef, int $limit = 3): array
    {
        if ($targetRef === '') {
            return [];
        }
        $rows = Db::all(
            "SELECT * FROM ai_runs WHERE site_id = ? AND target_ref = ? AND status = 'done' AND applied_at IS NULL AND output_json != '' ORDER BY created_at DESC LIMIT " . max(1, min(20, $limit)),
            [$siteId, $targetRef]
        );
        foreach ($rows as &$r) {
            $r['output_json_decoded'] = json_decode((string) $r['output_json'], true);
        }
        return $rows;
    }

    public static function countByStatus(string $siteId): array
    {
        $rows = Db::all('SELECT status, COUNT(*) AS n FROM ai_runs WHERE site_id = ? GROUP BY status', [$siteId]);
        $out = ['done' => 0, 'failed' => 0, 'running' => 0];
        foreach ($rows as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }
}

/* ============================================================
 * 模型客户端
 * ============================================================ */

final class AiClient
{
    public function __construct(private array $provider)
    {
    }

    public function chat(array $messages, array $opt = []): array
    {
        $base = rtrim((string) $this->provider['base_url'], '/');
        $url = str_ends_with($base, '/chat/completions') ? $base : $base . '/chat/completions';
        $body = [
            'model' => (string) $this->provider['model'],
            'messages' => $messages,
            'temperature' => (float) ($opt['temperature'] ?? 0.6),
            'max_tokens' => (int) ($opt['max_tokens'] ?? 2048),
        ];
        if (!empty($opt['json']) && (int) ($this->provider['json_mode'] ?? 1) === 1) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . (string) ($this->provider['api_key'] ?? ''),
        ];
        $timeout = (int) ($this->provider['timeout'] ?? 60);
        $res = AiHttp::postJson($url, $headers, $body, $timeout);

        // 有的兼容端点不认 response_format，退回一次
        if (!$res['ok'] && isset($body['response_format'])) {
            unset($body['response_format']);
            $res2 = AiHttp::postJson($url, $headers, $body, $timeout);
            $res2['latency_ms'] += $res['latency_ms'];
            $res = $res2;
        }

        if (!$res['ok']) {
            $detail = $this->errorText($res['body']);
            return [
                'ok' => false,
                'error' => ($res['error'] !== '' ? $res['error'] : '模型接口失败') . ($detail !== '' ? '：' . $detail : ''),
                'latency_ms' => (int) $res['latency_ms'],
            ];
        }

        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => '模型返回的不是 JSON，检查接口地址是否为 OpenAI 兼容格式', 'latency_ms' => (int) $res['latency_ms']];
        }
        $text = '';
        if (isset($data['choices'][0]['message']['content'])) {
            $c = $data['choices'][0]['message']['content'];
            if (is_array($c)) {
                foreach ($c as $part) {
                    $text .= is_array($part) ? (string) ($part['text'] ?? '') : (string) $part;
                }
            } else {
                $text = (string) $c;
            }
        }
        if (trim($text) === '') {
            return ['ok' => false, 'error' => '模型没有返回内容（可能触发内容策略或 max_tokens 太小）', 'latency_ms' => (int) $res['latency_ms']];
        }
        return [
            'ok' => true,
            'text' => $text,
            'tokens_in' => (int) ($data['usage']['prompt_tokens'] ?? 0),
            'tokens_out' => (int) ($data['usage']['completion_tokens'] ?? 0),
            'latency_ms' => (int) $res['latency_ms'],
        ];
    }

    private function errorText(string $body): string
    {
        $data = json_decode($body, true);
        if (is_array($data)) {
            $msg = $data['error']['message'] ?? $data['message'] ?? $data['error'] ?? '';
            if (is_string($msg) && $msg !== '') {
                return mb_substr($msg, 0, 200);
            }
        }
        return mb_substr(trim(strip_tags($body)), 0, 160);
    }
}

/* ============================================================
 * 选题库（ai_topics）：存选题，一键 AI 成文
 * ============================================================ */
final class AiTopics
{
    public static function listOf(?string $siteId): array
    {
        if ($siteId === null || $siteId === '') {
            return [];
        }
        $rows = Db::all(
            'SELECT * FROM ai_topics WHERE site_id = ? AND status = ? ORDER BY updated_at DESC',
            [$siteId, 'active']
        );
        return array_map(static fn(array $r): array => [
            'id' => (string) $r['id'],
            'title' => (string) $r['title'],
            'notes' => (string) $r['notes'],
            'language' => (string) $r['language'],
            'tone' => (string) $r['tone'],
            'run_count' => (int) $r['run_count'],
            'last_run_at' => $r['last_run_at'] !== null ? (string) $r['last_run_at'] : '',
            'updated_at' => (string) $r['updated_at'],
        ], $rows);
    }

    public static function get(string $siteId, string $id): ?array
    {
        $r = Db::one('SELECT * FROM ai_topics WHERE site_id = ? AND id = ?', [$siteId, $id]);
        return $r === null ? null : self::shape($r);
    }

    public static function save(?string $siteId, array $in): string
    {
        $now = Str::now();
        $id = (string) ($in['id'] ?? '');
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new HttpError('选题标题不能为空', 422, 'VALIDATION');
        }
        if ($siteId === null || $siteId === '') {
            $siteId = null;
        }
        $row = [
            'title' => mb_substr($title, 0, 200),
            'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 2000),
            'language' => mb_substr(trim((string) ($in['language'] ?? '')), 0, 20),
            'tone' => mb_substr(trim((string) ($in['tone'] ?? '')), 0, 40),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($id !== '' && self::get((string) $siteId, $id) !== null) {
            Db::q(
                'UPDATE ai_topics SET title=?, notes=?, language=?, tone=?, updated_at=? WHERE site_id=? AND id=?',
                [$row['title'], $row['notes'], $row['language'], $row['tone'], $now, $siteId, $id]
            );
            return $id;
        }
        $id = Str::shortuuid();
        Db::q(
            'INSERT INTO ai_topics(id, site_id, title, notes, language, tone, status, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?,?)',
            [$id, $siteId, $row['title'], $row['notes'], $row['language'], $row['tone'], 'active', $now, $now]
        );
        return $id;
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::q('UPDATE ai_topics SET status = ?, updated_at = ? WHERE site_id = ? AND id = ?', ['archived', Str::now(), $siteId, $id]);
    }

    public static function markRun(string $siteId, string $id): void
    {
        Db::q(
            'UPDATE ai_topics SET run_count = run_count + 1, last_run_at = ?, updated_at = ? WHERE site_id = ? AND id = ?',
            [Str::now(), Str::now(), $siteId, $id]
        );
    }

    private static function shape(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'title' => (string) $r['title'],
            'notes' => (string) $r['notes'],
            'language' => (string) $r['language'],
            'tone' => (string) $r['tone'],
            'run_count' => (int) $r['run_count'],
            'last_run_at' => $r['last_run_at'] !== null ? (string) $r['last_run_at'] : '',
            'updated_at' => (string) $r['updated_at'],
        ];
    }
}

/* ============================================================
 * 门面
 * ============================================================ */

final class Ai
{
    public const SETTING_ENABLED = 'ai_enabled';
    public const SETTING_NOTICE_ACK = 'ai_notice_ack';

    /** 内容类组件白名单：html 块不给 AI 写，避免塞脚本 */
    public const WRITER_TYPES = [
        'hero', 'heading', 'paragraph', 'richtext', 'image', 'gallery', 'video',
        'quote', 'list', 'table', 'cards', 'cta', 'faq', 'notice', 'divider',
    ];

    public static function enabled(string $siteId): bool
    {
        $all = Settings::all($siteId);
        return !empty($all[self::SETTING_ENABLED]);
    }

    public static function setEnabled(string $siteId, bool $on): void
    {
        Settings::set($siteId, self::SETTING_ENABLED, $on ? 1 : 0);
    }

    /** 就绪检查：开关 → 模型 → 助手 */
    public static function ready(string $siteId, string $slug = 'writer'): array
    {
        if (!self::enabled($siteId)) {
            return ['ok' => false, 'error' => 'AI 还是关着的，先在「AI 助手」里打开总开关'];
        }
        $provider = AiProviders::pick($siteId);
        if ($provider === null) {
            return ['ok' => false, 'error' => '还没配模型，先填接口地址、模型名和 Key'];
        }
        if ((string) ($provider['api_key'] ?? '') === '') {
            return ['ok' => false, 'error' => '这个模型的 Key 读不出来了，重新填一次'];
        }
        $agent = AiAgents::bySlug($siteId, $slug);
        if ($agent === null) {
            return ['ok' => false, 'error' => '找不到助手「' . $slug . '」'];
        }
        if ((string) $agent['status'] !== 'active') {
            return ['ok' => false, 'error' => '助手「' . $agent['name'] . '」是停用状态'];
        }
        return ['ok' => true, 'error' => '', 'provider' => $provider, 'agent' => $agent];
    }

    /**
     * 统一执行入口。
     * $opt: action, entry_id, media_id, target_ref, user_id, messages(额外对话), ref_urls, subject, context, json(bool), temperature
     */
    public static function run(string $siteId, string $slug, array $opt): array
    {
        $rdy = self::ready($siteId, $slug);
        if (!$rdy['ok']) {
            return ['ok' => false, 'error' => $rdy['error'], 'run_id' => ''];
        }
        $provider = (array) $rdy['provider'];
        $agent = (array) $rdy['agent'];

        $ctx = (array) ($opt['context'] ?? []);
        $ctx['ref_urls'] = (array) ($opt['ref_urls'] ?? []);
        $tools = AiTools::prefetch((array) $agent['tools'], $ctx);

        $system = self::systemPrompt($siteId, $agent, $tools, !empty($opt['json']));
        $messages = [['role' => 'system', 'content' => $system]];
        foreach ((array) ($opt['messages'] ?? []) as $m) {
            if (is_array($m) && isset($m['role'], $m['content'])) {
                $messages[] = ['role' => (string) $m['role'], 'content' => (string) $m['content']];
            }
        }
        if (trim((string) ($opt['subject'] ?? '')) !== '') {
            $messages[] = ['role' => 'user', 'content' => (string) $opt['subject']];
        }

        $runId = AiRuns::start([
            'site_id' => $siteId,
            'agent_id' => $agent['id'],
            'agent_slug' => $slug,
            'entry_id' => $opt['entry_id'] ?? null,
            'media_id' => $opt['media_id'] ?? null,
            'user_id' => $opt['user_id'] ?? null,
            'action' => (string) ($opt['action'] ?? ''),
            'target_ref' => (string) ($opt['target_ref'] ?? ''),
            'input' => [
                'subject' => mb_substr((string) ($opt['subject'] ?? ''), 0, 2000),
                'ref_urls' => $ctx['ref_urls'],
                'provider' => (string) $provider['model'],
                'agent' => $slug,
            ],
        ]);

        foreach ($tools as $name => $result) {
            AiRuns::step($runId, [
                'kind' => 'tool',
                'tool' => (string) $name,
                'args' => ['ref_urls' => $name === 'fetch_url' ? $ctx['ref_urls'] : ''],
                'result' => ['ok' => (bool) ($result['ok'] ?? false), 'bytes' => strlen((string) json_encode($result, JSON_UNESCAPED_UNICODE))],
                'note' => (string) ($result['note'] ?? ''),
            ]);
        }

        $client = new AiClient($provider);
        $res = $client->chat($messages, [
            'temperature' => (float) (($opt['temperature'] ?? null) !== null ? $opt['temperature'] : $agent['temperature']),
            'max_tokens' => (int) ($opt['max_tokens'] ?? $agent['max_tokens']),
            'json' => !empty($opt['json']),
        ]);

        if (!$res['ok']) {
            AiRuns::fail($runId, (string) $res['error'], (int) ($res['latency_ms'] ?? 0));
            return ['ok' => false, 'error' => (string) $res['error'], 'run_id' => $runId];
        }

        $parsed = !empty($opt['json']) ? self::extractJson((string) $res['text']) : null;
        AiRuns::step($runId, [
            'kind' => 'llm',
            'note' => 'model=' . (string) $provider['model'],
            'tokens' => (int) $res['tokens_in'] + (int) $res['tokens_out'],
            'cost_ms' => (int) $res['latency_ms'],
            'result' => ['json' => $parsed !== null, 'chars' => mb_strlen((string) $res['text'])],
        ]);
        AiRuns::finish(
            $runId,
            (string) $res['text'],
            $parsed,
            (int) $res['tokens_in'],
            (int) $res['tokens_out'],
            (int) $res['latency_ms']
        );

        if (!empty($opt['json']) && $parsed === null) {
            return ['ok' => false, 'error' => '模型没按 JSON 输出，重新生成一次试试', 'run_id' => $runId, 'text' => (string) $res['text']];
        }

        return [
            'ok' => true,
            'run_id' => $runId,
            'text' => (string) $res['text'],
            'json' => $parsed,
            'tokens_in' => (int) $res['tokens_in'],
            'tokens_out' => (int) $res['tokens_out'],
            'latency_ms' => (int) $res['latency_ms'],
        ];
    }

    private static function systemPrompt(string $siteId, array $agent, array $tools, bool $needJson): string
    {
        $parts = [(string) $agent['system_prompt']];

        if ($tools !== []) {
            $parts[] = "【工具上下文】（系统已代你取到，直接用，不要再问用户要）\n"
                . json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }

        if ($needJson) {
            $schema = trim((string) $agent['output_schema_json']);
            $parts[] = "【输出要求】只输出一个 JSON 对象，不要代码围栏、不要任何解释文字。\n结构参考：\n"
                . ($schema !== '' ? $schema : '{"text":"..."}');
        }

        if ((string) $agent['slug'] === 'writer') {
            $parts[] = "【可用组件】" . implode('、', self::WRITER_TYPES) . "。每块的 data 字段必须属于该组件配置里已有的键，键名用英文。\n"
                . "image/gallery/video 的链接只在用户给了真实地址时填，否则留空字符串，绝不编造图片地址。\n"
                . "不允许输出 html 组件。段落用 paragraph，小标题用 heading（level 取 2 或 3）。";
        }

        $parts[] = '【红线】不做面向审核/爬虫的分流内容，不写规避审核的话术，不使用机器判定字段（is_bot/risk_score 等）。';
        return implode("\n\n", array_filter($parts, static fn(string $s): bool => trim($s) !== ''));
    }

    /** 从模型输出里抠 JSON：容忍代码围栏和前后废话 */
    public static function extractJson(string $text): ?array
    {
        $t = trim($text);
        if ($t === '') {
            return null;
        }
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $t, $m)) {
            $t = trim((string) $m[1]);
        }
        $direct = json_decode($t, true);
        if (is_array($direct)) {
            return $direct;
        }
        foreach ([['{', '}'], ['[', ']']] as [$open, $close]) {
            $s = strpos($t, $open);
            $e = strrpos($t, $close);
            if ($s !== false && $e !== false && $e > $s) {
                $decoded = json_decode(substr($t, $s, $e - $s + 1), true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        return null;
    }

    /* ---------------- 业务封装：writer / styler / fixer ---------------- */

    /** 初稿提示词单独抽出来，方便自检与复用 */
    public static function writePrompt(array $opt): string
    {
        $subject = trim((string) ($opt['subject'] ?? ''));
        $length = (string) ($opt['length'] ?? 'standard');
        $tone = trim((string) ($opt['tone'] ?? ''));
        $lengthMap = [
            'short' => '短篇：6-10 块，约 400-600 字',
            'standard' => '标准：12-18 块，约 900-1400 字',
            'long' => '长篇：20-28 块，约 1800-2600 字',
        ];
        $ask = "主题：{$subject}\n篇幅：" . ($lengthMap[$length] ?? $lengthMap['standard']);
        if ($tone !== '') {
            $ask .= "\n语气：" . $tone;
        }
        if (!empty($opt['outline'])) {
            $ask .= "\n按下面大纲写：\n" . mb_substr((string) $opt['outline'], 0, 2000);
        }
        if (!empty($opt['ref_urls'])) {
            $ask .= "\n参考资料在工具上下文里，写的时候只用里面的确凿信息。\n"
                . "讲到某份资料里的具体说法或数字，正文段落末尾标（来源：域名）；\n"
                . "原文摘录要单独成块，用 quote 组件放在对应段落之后，结构："
                . '{"type":"quote","data":{"text":"原文关键句，别改写成自己的话","cite":"来源：域名","cite_url":"工具上下文里的 url"}}。'
                . "cite_url 只能填工具上下文里出现过的链接，没把握就留空字符串，绝不自己拼链接。";
        }
        if (!empty($opt['materials'])) {
            $ask .= "\n下面这些是用户上传的素材卡，遇到相关内容优先用里面的说法与数字：\n"
                . mb_substr(implode("\n\n", (array) $opt['materials']), 0, 9000);
        }
        $ask .= "\n第一块建议用 hero 或 heading，最后一块可以给 cta 或 notice。";
        return $ask;
    }

    /**
     * 引文块兜底校验：cite_url 只能是本次参考资料里出现过的域名，防止模型编链接。
     * 合法的补署名，非法的只去掉链接、保留引文本身。
     */
    public static function guardCitations(array $blocks, array $refUrls): array
    {
        $allow = [];
        foreach ($refUrls as $u) {
            $d = AiTools::domain((string) $u);
            if ($d !== '') {
                $allow[$d] = true;
            }
        }
        foreach ($blocks as $i => $b) {
            if (!is_array($b) || (string) ($b['type'] ?? '') !== 'quote') {
                continue;
            }
            $data = is_array($b['data'] ?? null) ? $b['data'] : [];
            $citeUrl = trim((string) ($data['cite_url'] ?? ''));
            if ($citeUrl === '') {
                $blocks[$i]['data'] = $data;
                continue;
            }
            $domain = AiTools::domain($citeUrl);
            if ($domain === '' || !isset($allow[$domain])) {
                $citeUrl = '';
            }
            $data['cite_url'] = $citeUrl;
            if ($citeUrl !== '' && trim((string) ($data['cite'] ?? '')) === '') {
                $data['cite'] = '来源：' . $domain;
            }
            $blocks[$i]['data'] = $data;
        }
        return $blocks;
    }

    /** 生成初稿 → 规范化成块文档（不写库，返回给控制器决定放草稿还是追加） */
    public static function write(string $siteId, array $opt): array
    {
        $subject = trim((string) ($opt['subject'] ?? ''));
        if ($subject === '') {
            return ['ok' => false, 'error' => '先写一句主题，比如「储能柜冬季运维注意事项」'];
        }
        $ask = self::writePrompt($opt);

        $res = self::run($siteId, 'writer', [
            'action' => 'write',
            'entry_id' => $opt['entry_id'] ?? null,
            'user_id' => $opt['user_id'] ?? null,
            'subject' => $ask,
            'context' => $opt['context'] ?? [],
            'ref_urls' => $opt['ref_urls'] ?? [],
            'json' => true,
        ]);
        if (!$res['ok']) {
            return $res;
        }

        $json = (array) ($res['json'] ?? []);
        $rawBlocks = [];
        if (isset($json['blocks']) && is_array($json['blocks'])) {
            $rawBlocks = $json['blocks'];
        } elseif (array_is_list($json)) {
            $rawBlocks = $json;
        }
        $filtered = [];
        foreach ($rawBlocks as $b) {
            $type = is_array($b) ? (string) ($b['type'] ?? '') : '';
            if (!in_array($type, self::WRITER_TYPES, true)) {
                continue;
            }
            $filtered[] = $b;
        }
        if ($filtered === []) {
            return ['ok' => false, 'error' => '模型给的结构里没有可用组件，重试一次或换个主题表述', 'run_id' => $res['run_id']];
        }

        try {
            $blocks = Blocks::normalizeDocument($filtered);
        } catch (HttpError $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'run_id' => $res['run_id']];
        }
        if ($blocks === []) {
            return ['ok' => false, 'error' => '生成的块都被清洗掉了，可能是组件字段不匹配', 'run_id' => $res['run_id']];
        }
        if (!empty($opt['ref_urls'])) {
            $blocks = self::guardCitations($blocks, (array) $opt['ref_urls']);
        }

        return [
            'ok' => true,
            'run_id' => $res['run_id'],
            'title' => (string) ($json['title'] ?? ''),
            'summary' => (string) ($json['summary'] ?? ''),
            'blocks' => $blocks,
            'tokens_in' => $res['tokens_in'],
            'tokens_out' => $res['tokens_out'],
        ];
    }

    /** 单块改写：返回建议文本（不落库） */
    public static function rewriteBlock(string $siteId, array $block, string $action, array $opt = []): array
    {
        $def = Blocks::def((string) ($block['type'] ?? ''));
        if ($def === null) {
            return ['ok' => false, 'error' => '这个组件不认识，刷新页面再试'];
        }
        $labels = [
            'polish' => '润色：让文字更顺，别改意思，别加废话',
            'expand' => '扩写：在原有信息基础上补充细节，别编事实',
            'shorten' => '精简：砍掉冗余，保留全部关键信息',
            'translate_en' => '翻译成英文，保留专有名词与数字',
            'tone_formal' => '改成正式书面语气',
            'tone_friendly' => '改成亲切口语的语气，但别肉麻',
            'fix' => '校正错别字与标点，不改变表达风格',
        ];
        $instruction = $labels[$action] ?? '';
        if ($instruction === '') {
            return ['ok' => false, 'error' => '不认识这个动作：' . $action];
        }
        $payload = self::blockText($block);
        if ($payload === '') {
            return ['ok' => false, 'error' => '这个块没有可改的文字'];
        }
        $subject = "任务：{$instruction}\n组件类型：{$block['type']}\n原文：\n{$payload}";

        $res = self::run($siteId, 'fixer', [
            'action' => 'block_' . $action,
            'entry_id' => $opt['entry_id'] ?? null,
            'target_ref' => (string) ($block['id'] ?? ''),
            'user_id' => $opt['user_id'] ?? null,
            'subject' => $subject,
            'context' => $opt['context'] ?? [],
            'json' => true,
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = (array) ($res['json'] ?? []);
        $text = trim((string) ($json['text'] ?? ''));
        if ($text === '') {
            return ['ok' => false, 'error' => '模型没给出改写结果', 'run_id' => $res['run_id']];
        }
        return [
            'ok' => true,
            'run_id' => $res['run_id'],
            'text' => $text,
            'note' => (string) ($json['note'] ?? ''),
            'block_id' => (string) ($block['id'] ?? ''),
            'action' => $action,
        ];
    }

    /** 取块里可改的文本字段名与值 */
    public static function blockText(array $block): string
    {
        $data = (array) ($block['data'] ?? []);
        $parts = [];
        foreach ($data as $k => $v) {
            if (is_string($v) && trim($v) !== '' && !preg_match('#^https?://#i', $v)) {
                $parts[] = $k . ': ' . trim($v);
            }
            if (is_array($v) && isset($v[0]) && is_array($v[0])) {
                foreach ($v as $i => $row) {
                    foreach ((array) $row as $rk => $rv) {
                        if (is_string($rv) && trim($rv) !== '' && !preg_match('#^https?://#i', $rv)) {
                            $parts[] = $k . '[' . $i . '].' . $rk . ': ' . trim($rv);
                        }
                    }
                }
            }
        }
        return implode("\n", $parts);
    }

    /** AI 生成整块内容：按提示词产出某类型块的字段（经 cleanPayload 净化） */
    public static function generateBlock(string $siteId, string $prompt, string $type, array $opt = []): array
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return ['ok' => false, 'error' => '请填写生成提示'];
        }
        $def = Blocks::def($type);
        if ($def === null) {
            return ['ok' => false, 'error' => '不支持的组件类型：' . $type];
        }
        $fields = [];
        foreach ((array) ($def['fields'] ?? []) as $f) {
            $fields[] = (string) ($f['key'] ?? '') . '(' . (string) ($f['type'] ?? 'text') . ')';
        }
        $subject = "任务：为组件类型 {$type} 生成一份可直接使用的字段内容。\n"
            . "提示：{$prompt}\n"
            . '需要返回的字段：' . implode(', ', $fields) . "\n"
            . '只返回 JSON，键为字段名。';
        $res = self::run($siteId, 'writer', [
            'action' => 'block_generate',
            'entry_id' => $opt['entry_id'] ?? null,
            'target_ref' => $type,
            'user_id' => $opt['user_id'] ?? null,
            'subject' => $subject,
            'context' => $opt['context'] ?? [],
            'json' => true,
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $payload = Blocks::cleanPayload((array) ($res['json'] ?? []), $type);
        return ['ok' => true, 'run_id' => $res['run_id'], 'type' => $type, 'data' => $payload];
    }

    /** AI 建议分身：为某块产出条件与替换内容（不落库） */
    public static function suggestVariant(string $siteId, array $block, string $prompt, array $opt = []): array
    {
        $type = (string) ($block['type'] ?? '');
        $subject = "任务：为页面里的一个「{$type}」块设计一个分身（按访客条件替换内容）。\n"
            . "块的现有内容：\n" . self::blockText($block) . "\n"
            . (trim($prompt) !== '' ? "受众/目标提示：{$prompt}\n" : '')
            . '返回 JSON：{"name":string,"conditions":[{"field":string,"op":string,"value":string|array}],"payload":{字段:值}}。'
            . 'conditions 为空数组表示所有访客。';
        $res = self::run($siteId, 'writer', [
            'action' => 'variant_suggest',
            'entry_id' => $opt['entry_id'] ?? null,
            'target_ref' => (string) ($block['id'] ?? ''),
            'user_id' => $opt['user_id'] ?? null,
            'subject' => $subject,
            'context' => $opt['context'] ?? [],
            'json' => true,
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = (array) ($res['json'] ?? []);
        $conds = $json['conditions'] ?? [];
        if (!is_array($conds)) {
            $conds = [];
        }
        $payload = Blocks::cleanPayload((array) ($json['payload'] ?? []), $type);
        return [
            'ok' => true,
            'run_id' => $res['run_id'],
            'name' => (string) ($json['name'] ?? 'AI 建议分身'),
            'conditions' => $conds,
            'payload' => $payload,
        ];
    }

    /** 皮肤建议 */
    public static function style(string $siteId, array $opt): array
    {
        $hint = trim((string) ($opt['hint'] ?? ''));
        $subject = '站点风格诉求：' . ($hint !== '' ? $hint : '默认给一套干净、适合长文阅读的皮肤');
        $res = self::run($siteId, 'styler', [
            'action' => 'style',
            'entry_id' => $opt['entry_id'] ?? null,
            'target_ref' => (string) ($opt['target_ref'] ?? ''),
            'user_id' => $opt['user_id'] ?? null,
            'subject' => $subject,
            'context' => $opt['context'] ?? [],
            'json' => true,
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = (array) ($res['json'] ?? []);
        $tokens = (array) ($json['tokens'] ?? []);
        $clean = [];
        foreach (Templates::SLOTS as $slot) {
            $slot = (string) $slot;
            if (!array_key_exists($slot, $tokens)) {
                continue;
            }
            $v = $tokens[$slot];
            if (!is_scalar($v)) {
                continue;
            }
            $v = trim((string) $v);
            if ($v === '' || preg_match('#<|javascript:|expression\(#i', $v)) {
                continue;
            }
            $clean[$slot] = mb_substr($v, 0, 120);
        }
        $skeleton = '';
        if (isset($json['skeleton']) && is_string($json['skeleton'])) {
            $skeleton = Render::sanitizeHtml((string) $json['skeleton'], true);
        }
        return [
            'ok' => true,
            'run_id' => $res['run_id'],
            'tokens' => $clean,
            'reason' => (string) ($json['reason'] ?? ''),
            'skeleton' => $skeleton,
        ];
    }

    /** 长文 → PPT / 文档大纲（给下载，不直接进页面） */
    public static function outline(string $siteId, array $opt): array
    {
        $blocks = (array) ($opt['blocks'] ?? []);
        $source = '';
        foreach ($blocks as $b) {
            $t = self::blockText((array) $b);
            if ($t !== '') {
                $source .= $t . "\n";
            }
        }
        $source = trim($source);
        if ($source === '') {
            return ['ok' => false, 'error' => '这页还没有可用的文字，先把内容写出来'];
        }
        $res = self::run($siteId, 'writer', [
            'action' => 'outline',
            'entry_id' => $opt['entry_id'] ?? null,
            'user_id' => $opt['user_id'] ?? null,
            'subject' => "把下面这篇内容整理成汇报用大纲：8-14 页，每页一个标题 + 3-5 条要点，要点短。\n"
                . "输出 JSON，结构 {\"title\":\"...\",\"slides\":[{\"title\":\"...\",\"points\":[\"...\"]}]}\n\n正文：\n"
                . mb_substr($source, 0, 8000),
            'context' => $opt['context'] ?? [],
            'json' => true,
            'max_tokens' => 3000,
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = (array) ($res['json'] ?? []);
        $slides = (array) ($json['slides'] ?? []);
        if ($slides === []) {
            return ['ok' => false, 'error' => '大纲没生成出来，重试一次', 'run_id' => $res['run_id']];
        }
        $clean = [];
        foreach ($slides as $s) {
            if (!is_array($s)) {
                continue;
            }
            $points = [];
            foreach ((array) ($s['points'] ?? []) as $p) {
                if (is_scalar($p) && trim((string) $p) !== '') {
                    $points[] = mb_substr(trim((string) $p), 0, 160);
                }
            }
            $clean[] = [
                'title' => mb_substr(trim((string) ($s['title'] ?? '')), 0, 120),
                'points' => array_slice($points, 0, 6),
            ];
        }
        return [
            'ok' => true,
            'run_id' => $res['run_id'],
            'title' => (string) ($json['title'] ?? ''),
            'slides' => $clean,
        ];
    }

    /** 本站素材卡列表（P2） */
    public static function materials(string $siteId, int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));
        return Db::all(
            'SELECT id, media_id, title, kind, chars, summary, status, created_at FROM ai_materials WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . $limit,
            [$siteId]
        );
    }

    /** 取素材卡原文（写稿时注入参考） */
    public static function materialText(string $siteId, array $ids): string
    {
        $ids = array_values(array_filter(array_map('strval', $ids)));
        if ($ids === []) {
            return '';
        }
        $out = [];
        foreach (array_slice($ids, 0, 5) as $id) {
            $row = Db::one('SELECT title, text_path, summary, outline_json FROM ai_materials WHERE site_id = ? AND id = ?', [$siteId, $id]);
            if ($row === null) {
                continue;
            }
            $text = '';
            if ((string) ($row['text_path'] ?? '') !== '' && is_file((string) $row['text_path'])) {
                $text = (string) file_get_contents((string) $row['text_path']);
            }
            if ($text === '') {
                $text = (string) ($row['summary'] ?? '');
            }
            $out[] = '【素材：' . (string) $row['title'] . '】' . "\n" . mb_substr($text, 0, 6000);
        }
        return implode("\n\n", $out);
    }
}
