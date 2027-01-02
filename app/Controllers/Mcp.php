<?php
/**
 * 渔夫建站 · MCP 服务端（Model Context Protocol）
 *
 * 传输：JSON-RPC 2.0 over HTTP（POST）。鉴权复用站点访问令牌（Authorization: Bearer <PAT>）。
 * 目的：让智能体用标准工具调用管理内容模型、页面、首页与文档，
 *       从而“连上系统就能创建模板和页面”，不必先学一遍 REST 细节。
 */
declare(strict_types=1);

final class Mcp
{
    public const PROTOCOL_VERSION = '2024-11-05';

    /** MCP 入口：GET 给出版本与工具概览，POST 处理 JSON-RPC。 */
    public static function handle(array $args): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'POST') {
            Res::json([
                'name' => 'anglersites',
                'protocolVersion' => self::PROTOCOL_VERSION,
                'transport' => 'http-jsonrpc',
                'endpoint' => '/mcp',
                'auth' => 'Authorization: Bearer <站点访问令牌>',
                'docs' => '/skills.md',
                'tools' => array_map(static fn(array $t): string => $t['name'], self::definitions()),
            ]);
        }

        $raw = (string) file_get_contents('php://input');
        $req = json_decode($raw, true);
        if (!is_array($req)) {
            self::fail(null, -32700, '请求不是合法 JSON');
        }

        $id = $req['id'] ?? null;
        $rpcMethod = (string) ($req['method'] ?? '');
        $params = (array) ($req['params'] ?? []);

        // 通知类消息不需要响应体
        if ($id === null && str_starts_with($rpcMethod, 'notifications/')) {
            http_response_code(202);
            exit;
        }

        try {
            $result = match ($rpcMethod) {
                'initialize' => [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'serverInfo' => ['name' => 'anglersites', 'version' => trim((string) @file_get_contents(APP_ROOT . '/VERSION')) ?: '1.0.0'],
                    'capabilities' => [
                        'tools' => ['listChanged' => false],
                        'resources' => ['subscribe' => false, 'listChanged' => false],
                    ],
                    'instructions' => '渔夫建站（AnglerSites）内容管理服务。先调 site_info 与 collections_list 摸清结构，再用 entry_create 建页面，最后 home_set 把页面设为站点首页。完整说明见资源 anglersites://skills.md。',
                ],
                'ping' => new stdClass(),
                'tools/list' => ['tools' => self::publicDefinitions()],
                'tools/call' => self::callTool($params),
                'resources/list' => ['resources' => [[
                    'uri' => 'anglersites://skills.md',
                    'name' => 'skills.md',
                    'description' => '渔夫建站对接说明：MCP 端点、工具清单、建页面与设首页的标准流程',
                    'mimeType' => 'text/markdown',
                ]]],
                'resources/read' => self::readResource((string) ($params['uri'] ?? '')),
                'prompts/list' => ['prompts' => []],
                default => throw new HttpError('未知方法：' . $rpcMethod, 404, 'METHOD_NOT_FOUND'),
            };
        } catch (HttpError $e) {
            self::fail($id, -32000, $e->getMessage(), ['errorCode' => $e->errorCode, 'status' => $e->status]);
        } catch (Throwable $e) {
            Log::error('mcp 调用失败', ['err' => $e->getMessage()]);
            self::fail($id, -32603, '服务内部错误：' . $e->getMessage());
        }

        Res::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /** 供 /skills.md 复用的说明文档 */
    public static function skillsMarkdown(string $baseUrl = ''): string
    {
        $base = rtrim($baseUrl, '/');
        $tools = '';
        foreach (self::definitions() as $t) {
            $tools .= '| `' . $t['name'] . '` | ' . $t['description'] . ' | ' . $t['scope'] . " |\n";
        }

        $slots = '';
        foreach (Templates::SLOTS as $k => $s) {
            $rule = match ($s['type']) {
                'color' => '`#rrggbb`',
                'range' => (int) $s['min'] . '–' . (int) $s['max'],
                'choice' => '`' . implode('` / `', array_keys($s['options'])) . '`',
                default => '纯文本，≤80 字',
            };
            $def = (string) $s['default'];
            $slots .= '| `' . $k . '` | ' . $s['label'] . ' | ' . $rule . ' | ' . ($def === '' ? '（空）' : $def) . " |\n";
        }

        $appVersion = trim((string) @file_get_contents(APP_ROOT . '/VERSION')) ?: '1.0.0';

        return <<<MD
---
name: anglersites
title: 渔夫建站（AnglerSites）
description: 用智能体管理站点：建内容模型、写页面、把页面设为首页、生成整套外观模板。
version: {$appVersion}
mcp:
  transport: http
  url: {$base}/mcp
  auth: "Authorization: Bearer <站点访问令牌>（或 HTTP Basic：邮箱:密码 + ?site=<slug>）"
  resources: ["anglersites://skills.md"]
---

# 渔夫建站 · 智能体接入说明（skills.md）

把这一页交给任何一个能连 MCP 的智能体，它就能自己建页面、写正文、做外观模板、设首页。

## 0. 三十秒安装

1. 后台「设置与令牌 → API 令牌」建一个令牌，权限勾上 `site:read`、`schema:read`、`schema:write`、`content:read`、`content:write`、`content:publish`、`site:write`（想让它做模板就必须给 `site:write`）。
2. 在智能体里新增一个 MCP 服务，地址填 `{$base}/mcp`，请求头带 `Authorization: Bearer <令牌>`。
   - 令牌绑定单个站点：所有工具调用都作用在该令牌所属站点上，无需也无法在调用中切换站点。
   - 备选鉴权：HTTP Basic（请求头 `Authorization: Basic <base64(邮箱:密码)>`），可用 `?site=<slug>` 指定该账号下的站点，否则取账号第一个站点；Basic 凭据拥有全部权限。
3. 连上后先调 `site_info` 核对站点，再按下面流程干活。

## 0.1 术语表（全站统一口径，按这张表说话）

| 概念 | 统一叫法 | 英文 / 标识 | 旧称（只在读旧数据时兼容） |
| --- | --- | --- | --- |
| 投放位 | 投放位 | slot（`response_slots`，`/r/{ref}`） | 响应槽 / 槽 |
| 响应组 | 响应组 | group（`response_groups`，`group_key`） | 分身池 / 池子 |
| 响应 | 响应 | response（`responses`） | 条目 |
| 本体 | 本体 | origin（`parent_id` 为空，别名 `origin_id`） | 原体 |
| 分身 | 分身 | derivative（`parent_id` 非空） | 替身 / 影分身 |
| 受众条件组 | 受众条件组 | audience group（`audience_groups`，参数 `soul_id` / `audience_group_id`） | 灵魂 / 受众池 / 条件组 |
| 内容变体 | 内容变体 | variant（`variants`） | 版本 / 条目级分身 |

规则：
- 对用户只说这张表的中文叫法；`slot / group / response / origin / derivative / audience group / variant` 是唯一英文标识。
- 兼容别名只用于读旧数据、接旧调用：`soul` = audience group，`doppelganger` / `替身` = derivative，`pool` / `分身池` = group，`原体` = 本体。新代码和新文案不得再用旧称。

## 1. MCP 客户端配置

```json
{
  "mcpServers": {
    "anglersites": {
      "type": "http",
      "url": "{$base}/mcp",
      "headers": { "Authorization": "Bearer <粘贴刚才的令牌>" }
    }
  }
}
```

## 2. 工具清单

| 工具 | 作用 | 需要权限 |
| --- | --- | --- |
{$tools}

## 3. 从零做一个页面并设为首页

1. `collections_list` 看有没有 `pages`；没有就 `collection_create`（slug=`pages`，字段 `title`/`slug`/`body`）。
2. `entry_create`：`collection=pages`，`data` 放 `title`、`slug`、`body`，`publish=true` 直接上线。
3. `home_set` 把这条设成首页；想还原成文章列表就 `home_clear`。
4. 打开站点主域名，根路径就是这张页面。

## 3.1 全文搜索（自动收录，无需建索引）

内容（条目正文 / 标题 / 路径 / 媒体名）自动进全文索引，访客可经站点 `/search?q=关键词` 检索。
- 你 `entry_create` / `entry_update` 写的正文即时可搜，不用额外调用。
- 中文整词可命中；子串搜索自动降级模糊匹配（仍可命中）。
- 无对应 MCP 写工具——搜索是只读能力，建好内容即生效。

## 3.2 多租户语境（/tenant/ 前缀）

站点归属租户时，前台按 `/tenant/{slug}/...` 前缀访问；MCP 调用与此无关：
- MCP 站点解析顺序：① 若开启按域名解析（平台开关 `mcp_host_site`，默认开），请求 Host（含 X-Forwarded-Host）命中某站点且凭据用户是该站成员 → 用该站点；② 否则回退令牌绑定站点（Bearer）或 `?site=<slug>`/账号首个站点（Basic）。**不读 `X-Site-Id` 头**。
- 想切换 MCP 是否按域名解析：调 MCP 工具 `mcp_host_site`（`{"enabled":true|false}`，缺省=只查询）。
- 想在租户下多站点操作：给每个站点各建一个令牌（或用 Basic + `?site=`），换站点即换令牌。
- 租户停用（status=disabled）只影响前台 `/tenant/{slug}/...` 路径（404）；只要站点行未删除，MCP 调用照常可用，不会返回 `SITE_NOT_FOUND`。

## 3.3 多站点管理（跨站点）

MCP 默认是「单请求单站点」：内容类工具（条目/模板/媒体/广告…）都作用在鉴权解析出的那一个站点。
要统一管理一个账号下的多个站点，用下面三个跨站点工具（作用在**账号名下**，非单站令牌绑定范围）：

1. `sites_list`（site:read）：列出当前账号名下全部站点（slug / 主域名 / 状态 / 租户）。
2. `site_create`（site:write）：在账号名下新建站点（自动建默认集合 + owner 成员）。
3. `site_domain_add`（site:write）：给某站点（传 slug 或 id）绑定域名。

说明：
- 这三个工具按**认证账号**解析站点成员关系，PAT 属主与 Basic 登录账号均可用。
- 新建的站点仍需用「该站点自己的令牌」或 `Basic + ?site=<新slug>` 去做内容管理（跨站点创建后，单站 PAT 不自动覆盖新站）。
- 域名绑定后前台按 Host 解析到对应站点；`is_primary` 控制主域。

## 4. 正文写法

后台有两种编辑器，对应两种字段类型：

- `text` 字段 = 富文本，存 HTML：`<h2>标题</h2><p>正文 <strong>加粗</strong></p><ul><li>项</li></ul><p><a href="/about">链接</a></p>`。只保留基础排版标签，脚本一律清洗。
- `portableText` 字段 = 块编辑器（古登堡式），存块数组 JSON，版式最稳：

```json
[
  {"type":"h2","text":"为什么选我们"},
  {"type":"paragraph","text":"十年跨境履约经验，货在本地仓。"},
  {"type":"ul","items":["当天出库","七天无理由"]},
  {"type":"quote","text":"客户原话：比预期快两天。"},
  {"type":"image","url":"/media/xxx.jpg","alt":"仓库实拍"},
  {"type":"hr"}
]
```

可用块类型：`paragraph`、`h1`、`h2`、`h3`、`quote`、`code`、`ul`、`ol`、`image`、`hr`。
不给结构化数组时也可以直接传纯文本（空行分段、`## ` 标题、`> ` 引用），系统会自己转。

### 4.1 块布局画布（layout 自由定位）

每个块可选 `layout` 键做自由画布定位（1200 基线，百分比/px）：

```json
{"type":"paragraph","text":"...","layout":{"mode":"free","x":0,"y":0,"w":50,"z":0}}
```

- `mode`：`flow`（默认纵向流）或 `free`（自由定位）
- `x/y/w/h/z`：坐标与层级（取整钳制，越界上游拦截）
- 未设 `layout` 的块走纵向堆叠，旧数据像素级不变

## 5. 外观模板

模板只改观感，不动内容结构，所以可以让智能体放心生成。

可选 token：

| token | 含义 | 取值 | 默认 |
| --- | --- | --- | --- |
{$slots}

推荐流程：

1. `template_list` 看现有模板与 `slots` 规则。
2. `template_create`：给 `name` 和一组 `tokens`（比如主色 `#c2410c`、衬线字体、卡片列表），先不启用。
3. `template_apply` 启用；不满意就 `template_update` 微调，或 `template_delete` 回内置默认。
4. 需要上面没覆盖的细节时，`template_create`/`template_update` 还有两个参数：
   - `css`：写补充样式（会过滤 `@import`、脚本、外链 url）；
   - `body`：模板页面骨架 HTML，可写 `[[tag]]` 短标签展开真实内容（见 5.8），留空则用内置默认骨架。

### 5.3 页面 layout 预设（分栏骨架）

模板可选 `layout` 预设套页面骨架（只管结构，观感仍由 token 定）：

| 预设 | 含义 |
| --- | --- |
| `default` | 纵向堆叠（默认，兼容旧数据） |
| `hero-split` | 双栏 hero（左文案右图） |
| `feature-grid` | 特性卡网格 |
| `cta-band` | 通栏 CTA 区块 |

`template_create` / `template_update` 的 `layout` 参数选预设；条目 `data.layout` 可覆盖单页骨架。未设走 `default`。

### 5.4 模板编辑小白指南（照抄即可用）

不想懂 token 原理，直接套 4 个内置预设 + 改 3 处文案，三步出活：

**第 1 步：选风格预设（让用户单选）**

调 `theme_presets` 拿 4 套内置 token 预设，让用户在「单选」里挑一个风格：

| 预设 | 气质 | 主色 | 适用 |
| --- | --- | --- | --- |
| `tech` | 科技/产品 | 靛蓝 #4f46e5 | SaaS、AI 工具、开发者 |
| `business` | 企业/信赖 | 墨绿 #0f6f5c | 金融、咨询、B2B |
| `minimal` | 极简/文艺 | 炭黑 #111827 | 个人站、作品集 |
| `magazine` | 杂志/暖色 | 砖红 #c2410c | 媒体、博客、电商 |

**第 2 步：一键建模板（套预设 + 改 3 处文案）**

```
template_create：
  name   = 用户起的模板名
  tokens = theme_presets 返回的对应预设（整包传入，别手填 token）
  layout = 按场景选（见 5.3）
  apply  = false（先不启用，预览满意再 apply）
```

建完只改 3 处即可个性化，其余全走预设默认：
1. `hero_title`：首页大标题（如「用 AI 把官网、内容与多语言一起长出来」）
2. `footer_text`：页脚版权（如「© 2026 你的公司」）
3. `accent`：想换主色就只改这一个（如 #c2410c），其它 token 保持预设

**第 3 步：启用 + 预览**

```
template_apply（启用）
→ 浏览器开 /admin/s/{site}/templates/preview 看效果
→ 不满意：template_update 调 tokens（增量覆盖）或 css（补充样式，自动过滤 @import/脚本/外链）
→ 回退：template_delete 删掉，回内置默认
```

**需要自定义细节才动这些（平时不用碰）：**

- 换字体：`font_family` = sans/serif/mono
- 调圆角：`radius` 0-28（杂志风小、科技风大）
- 调内容宽度：`width` 600-1200（文章窄、落地页宽）
- 页头布局：`header_style` = split（品牌左菜单右）/ center（居中）/ minimal（无菜单）
- 列表样式：`list_style` = card（卡片）/ plain（纯文字）
- 补充 CSS：`css` 参数写自定义样式（只追加，不改系统 token 变量）

**模板编辑边界（别越界）：**
- 模板只改观感（token/css/body 骨架），**不动内容数据**（条目正文走 5.4 内容 SOP）
- 内容放块编辑器（portableText），模板只定「穿什么衣服」，块定「站什么位置」
- 页面分栏（hero-split 等）是模板的 layout 预设，块自由定位是块的 layout 键，两者分工不冲突

## 5.5 决策方式（强制：单选/多选 + 录入）

做模板或内容前，凡需用户选择处，必须用「单选 / 多选 + 录入(填空)」让用户拍板，禁止只抛开放式文字问答：
- 选项明确 → 单选（风格 tech/business/minimal/magazine、是否启用模板、首页用哪条）
- 可多个 → 多选（需要哪些页面/区块/字段）
- 需具体值 → 录入（品牌名、主色、文案、域名）

**模板小白接入（3 步出活，照 5.4 即可）**：
1. `theme_presets` → 让用户单选 1 个风格预设
2. `template_create`（tokens=整包预设 + layout + 改 3 处文案 hero_title/footer_text/accent）
3. `template_apply` → 预览 → 不满意 `template_update` 微调
不懂 token 原理也能套预设直接出模板，只有要个性化细节才动单条 token。

## 5.6 模板设计 SOP（内置常规主题 token 预设）

内置预设：tech / business / minimal / magazine（用 theme_presets 工具获取，或直接采用）。
步骤：
1. theme_presets 取预设（让用户在单选里选风格）。
2. template_create：tokens 采用该预设；name 用用户命名；body 可留空（默认外观）或给页面骨架。
3. template_apply 启用；不满意用 template_update 调 tokens/css/body。
4. 预览：/admin/s/{site}/templates/preview 。

## 5.8 模板标签速查（body 里写 [[tag]]，比 WordPress shortcode 更强）

模板 `body` 里用 `[[tag:ref 参数...]]` 展开成真实内容。双层括号（与 HTML 属性区分）。
不执行 PHP，输出过净化；未识别标签原样保留；缺数据输出空串，任何情况不 500。

**模板源专用标签（5 种）**：

| 标签 | 作用 | 常用参数 |
| --- | --- | --- |
| `[[field:title]]` | 条目标题 | `as=h1`（包 h1/h2/p/span）、`variant=` |
| `[[field:body]]` | 条目正文（已含区块分身替换） | `variant=` |
| `[[field:excerpt limit=120]]` | 正文摘要 | `limit`、`as` |
| `[[field:date]]` | 发布时间 | `as` |
| `[[field:url]]` | 条目地址 / 出链接 | `link`、`label`、`as=a` |
| `[[field:任意自定义键]]` | 取条目 data 里任意字段 | 纯文本输出 |
| `[[site:name]]` | 站点名 | 也支持 `[[site:url]]`、`[[site:year]]` |
| `[[token:accent]]` | 外观 token 取值（颜色/字号等） | 见 5 节 token 表 |
| `[[list:posts limit=5]]` | 集合文章列表 | `limit`（ref 写集合 slug，缺省 posts） |
| `[[media:ref]]` | 图片/视频（签名 URL） | `url`（纯地址）、`link`、`alt`、`width` |

**正文/模板通用标签（5 种，Shortcodes）**：

| 标签 | 作用 |
| --- | --- |
| `[[slot:主ref label="文案"]]` | 响应槽链接（按条件池/兜底池出内容） |
| `[[asset:apk-main]]` | 签名下载链接；`img` 参数内联成图片 |
| `[[route:spring-promo]]` | slug 路由跳转 |
| `[[term:category/guides list=5]]` | 分类归档链接 / 该分类下文章列表 |
| `[[terms:category]]` | 全部分类/标签列表 |

**两个通用参数（WordPress 没有的超集）**：

- `variant="ref"`：引用一个 `target=tag` 的分身，按访客条件覆盖该标签结果（A/B 换文案/换图）
  例：`[[field:title variant=hero-title]]` → 命中分身则出分身文案，否则原标题
- `when="cond"`：就地条件判断，不成立整段不输出
  例：`[[media:promo when="device=mobile"]]`、`[[site:url when="country in JP,US"]]`
  条件语法：`field op value; field op value`，op 取 `=` `!=` `>` `>=` `<` `<=` `in` `not_in`

### 5.9 多语言说明（多语言站点操作）

渔夫建站多语言（i18n）已内置，智能体建多语言站点流程：

1. **语言解析优先级**：cookie 偏好 → `Accept-Language` → `?lang=` 查询 → 站点默认（`locale` 设置）
2. **按语言建条目**：`entry_create` 的 `data.locale` 传语言 tag（`zh-CN`/`ja`/`en`…，条目维度特殊键，不进字段数据），同 slug 不同 locale 即多语言版本；默认版 `locale` 留空
   - 命中该语言版 → 回落默认版（locale NULL）→ 回落任意已发布版
3. **hreflang 自动出**：某 slug 有 ≥2 个已发布语言版本 → 页面自动出 `<link rel="alternate">` + `x-default`
4. **语言前缀路由**：`/ja/articles/1` 自动选日文版（无需手动改 URL 结构）
5. **后台多语言面板**：`/admin/s/{site}/i18n` 管理各语言版条目

**媒体多语言限制**：当前 `media_assets` 无 `locale` 维度，媒体 alt/封面**不分语言版本**（日本访客与中文访客看同一张图同一份 alt）。如需媒体多语言（按语言出 alt/本地化封面），需后续扩展（迁移加 `media_assets.locale` + `I18n::pickMediaVersion`）——见独立变更 `media-i18n`。

### 5.10 三个可抄的模板 body 骨架

**默认文章页**（单条目详情）：

```html
<article>
  <h1 class="hero-title">[[field:title]]</h1>
  <p class="meta">[[field:date]] · [[site:name]]</p>
  [[field:body]]
  <p><a href="[[field:url]]">分享本页</a></p>
</article>
```

**落地页**（hero + 特性列表 + CTA）：

```html
<section class="hero">
  <h1>[[field:title variant=hero-title]]</h1>
  <p>[[field:excerpt limit=160]]</p>
  <img src="[[media:hero url]]" alt="[[site:name]]">
  <a class="btn" href="[[asset:apk-main]]">[[slot:main label="免费下载"]]</a>
</section>
<section class="features">
  <h2>最新动态</h2>
  [[list:posts limit=5]]
</section>
<section class="cta" when="device=mobile">
  <p>移动端专属优惠</p>
</section>
```

**归档页**（分类列表）：

```html
<h1>[[term:category/{slug}]]</h1>
[[term:category/{slug} list=10]]
<p><a href="[[route:home]]">返回首页</a></p>
```

照抄改文案即可，标签自动展开成真实内容；`variant`/`when` 按需加。

## 5.11 内容 AI 生成 SOP

1. collections_list 确认集合（缺则 collection_create）。
2. 生成内容：text 字段写富文本 HTML；或 portableText 写块数组（paragraph/h1..h3/quote/code/ul/ol/image/hr）。
3. entry_create（publish=true 直接上线）；首页用 home_set 设置。
4. entry_update 迭代；entry_publish / entry_unpublish 控制上线。

## 5.12 Elementor 编辑器体系（内容 + 模板）

- 文档模型：统一 v2 文档 `sections[].columns[].blocks[]`；组件沿用 16 种块类型，结构节点支持 `container`（嵌套 ≤3）、`template_ref`（引用模板）、`loop`（按集合循环，limit ≤50）；样式支持 `style` 与 `responsive.tablet/mobile`；节点支持 `when` 条件与组件字段 `bindings` 动态绑定（entry_field/site_field/term_field/token/template_tag）。
- 模板库与主题模板：`element_template_*` 工具管理 `kind=library`（page/section/container/widget）与 `kind=theme`（header/footer/single/archive/page/404）模板；主题模板带显示条件（targets/collections/entries/languages/when）、优先级 priority（小者先）与 draft/published 状态。
- 全局样式令牌：站点级 `design.tokens` 覆盖全局令牌，文档 `settings.tokens` 覆盖单个设计；令牌输出为受控 CSS 变量。
- 整页设计与条目内容：`page_design_list/get/save/delete` 管理整页设计文档；`entry_blocks_get/save` 读写条目正文块（仍存 entries.data._blocks，保存时统一校验与快照修订）。
- 修订与导入导出：模板/页设计/条目块保存均写入修订快照（每目标保留最近 20 条），可经后台历史版本恢复；`element_template_export/import` 使用 `anglersites.elementor/v1` JSON（copy 模式重映射 ID 与 template_ref，overwrite 按同 ID 校验 rev，原子事务）。
- 权限：读取模板/整页设计需要 `site:read`，写入需要 `site:write`；条目块读取 `content:read`、写入 `content:write`；所有工具按站点令牌隔离。

## 5.13 媒体与广告快配 SOP

媒体：
1. `media_list` 查已有素材；缺图/视频/APK 时用 `media_upload`。
2. `media_upload` 支持 `url`（http/https 抓取）或 `content`（直接内容，可 base64）；成功后用返回的 `media.url` / `media.download_url` 做引用。
3. `media_trash` 只移入回收状态，不物理删除。

广告跟踪：
1. `ads_config_get` 读取现状；密钥字段只显示打码值。
2. `ads_config_set` 快速写入 Meta/GA4/Google Ads；密钥字段留空保持原值。
3. 开启跟踪需要 `enabled=true`；合规场景建议 `require_consent=true`。

Meta（Facebook）一键接入：
1. `meta_oauth_start` 返回 OAuth 授权 URL（authorize_url），用站点属主身份发起；未配置 META_APP_ID/SECRET（.env 与平台级兜底均缺）时 reason=meta_not_configured。
2. `meta_oauth_status` 读取连接状态 + 令牌有效期（expired/soon/days_left）+ 多 Meta 账户列表。
3. `meta_oauth_disconnect` 断开一键接入（清空 Pixel/CAPI 令牌）。
4. `meta_setup_checklist` 返回可粘贴的 `.env` 配置块（自动算好 `META_REDIRECT_URI` 回调地址）+ 需人工步骤清单 + 凭据来源（credential_source：env/platform/none）；`.env` 未配时优先用 `meta_platform_set` 写平台级兜底（app_id + app_secret，无需改服务器 .env），再调 `meta_oauth_start` 完成一键接入。
5. `meta_platform_get` / `meta_platform_set` 读/写平台级 Meta 应用凭据（settings site_id='0'，.env 未配时的兜底；secret 打码不回显明文，set 时留空保持原值）。
4. 多账户管理走 `ads_accounts_list` / `ads_account_create`（platform=meta）/ `ads_account_delete`。

广告/下载快配：
1. `media_upload` 上传 APK/图片/视频，得到 `media.id`。
2. `asset_create` 创建资产（`media_id` + `kind=apk|image|video|file`）。
3. 需要多地址分发时 `asset_mirror_add`。
4. `ad_slot_create` 创建响应槽（`/r/{ref}`）。
5. `ad_response_create` 创建兜底下载（`type=download`，`payload.asset_ref` 指向资产）与条件响应（`conditions` 用受众条件组/内容变体同款条件语法）。
6. 调权重/优先级/状态用 `ad_response_update`，用 `ad_response_list` 核对。

## 5.14 本体 / 分身（响应）编辑规则（强制）

响应血缘：`parent_id` 为空 = **本体**（origin，原始响应）；非空 = **分身**（derivative，沿用本体载荷、只覆盖差异字段）。后台列表用「本体/分身」徽章标明，并显示分身所属的本体。`parent_id` 的别名是 `origin_id`，`role` 可传 `origin` / `derivative`。

编辑任何响应前：
1. 先调 `ad_response_edit_targets(slot)`，拿到 `origins`（本体）与 `derivatives`（分身；兼容旧字段名 `doppelgangers`）。
2. 若 `has_doppelgangers = true`（或 `derivatives` 非空），**必须先让用户用单选（radio/select）确认**：编辑本体，还是哪一个分身（逐个列出名称）。
3. 用户选定后，把所选 `id` 传给 `ad_response_update(id=...)`。**不得自行挑一个、不得批量猜**。
4. 无分身时直接编辑本体即可。

创建分身时 `ad_response_create` 的 `parent_id`（或 `origin_id`）传所选本体 id；`ad_response_update` 的 `parent_id` 传空串即改回本体。`group_key`（响应组）的别名是 `group` / `pool_key`。

## 6. 错误码

- `UNAUTHENTICATED`：令牌没带上或已失效。
- `INSUFFICIENT_SCOPE`：令牌缺权限范围。
- `BAD_CREDENTIALS`：HTTP Basic 账号或密码不正确。
- `NO_SITE`：Basic 凭据名下没有可用站点。
- `SITE_NOT_FOUND`：令牌所属站点不存在或已删除。
- `FIELDS_EMPTY`：字段结构不能为空，至少留一个字段。
- `TEMPLATE_NOT_FOUND`：模板 id/key 不存在。
- `VALIDATION`：字段校验没过，按返回的字段名补数据。

## 7. 其它入口

- REST：`{$base}/api/v1/...`
- 人读文档页：`{$base}/docs`
- 本文档：`{$base}/skills.md`
- MCP 资源：`anglersites://skills.md`
- 站内搜索：`{$base}/search?q=关键词`（全文检索，自动收录内容，无需建索引）

MD;
    }

    public static function publicDefinitions(): array
    {
        $defs = Hooks::filter('mcp.tools', self::definitions(), []);
        return array_map(static function (array $t): array {
            unset($t['scope']);
            return $t;
        }, $defs);
    }

    /** 工具定义：名称、说明、入参 schema、所需权限 */
    private static function definitions(): array
    {
        $obj = static fn(array $props = [], array $required = []): array => [
            'type' => 'object',
            'properties' => $props === [] ? new stdClass() : $props,
            'required' => $required,
            'additionalProperties' => false,
        ];
        $str = static fn(string $desc): array => ['type' => 'string', 'description' => $desc];
        $bool = static fn(string $desc): array => ['type' => 'boolean', 'description' => $desc];

        return [
            [
                'name' => 'theme_presets',
                'description' => '内置常规主题 token 预设（tech/business/minimal/magazine）+ 默认 tokens，用于 template_create/update 的 tokens',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            /* ---- 多站点管理（作用在当前账号名下，跨站点；PAT 属主与 Basic 均可）---- */
            [
                'name' => 'sites_list',
                'description' => '列出当前账号名下的全部站点（含主域名/状态/租户），用于多站点管理的第一步；返回 slug 可传给 site_domain_add / site_create 等',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'site_create',
                'description' => '在当前账号名下新建一个站点（多站点能力），自动建默认集合并授予 owner 成员；返回新站点 slug/id',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('站点名称（用于生成 slug，中文可）'),
                ], ['name']),
            ],
            [
                'name' => 'site_domain_add',
                'description' => '给某站点绑定一个域名/主机名（多站点域名管理）；site 传站点 slug 或 id',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'site' => $str('站点 slug 或 id'),
                    'hostname' => $str('要绑定的域名，如 www.example.com'),
                ], ['site', 'hostname']),
            ],
            [
                'name' => 'mcp_host_site',
                'description' => '查看/设置 MCP 是否按请求域名（Host）解析站点（平台级开关，默认开）。开启后调用 https://<站点域名>/mcp 会操作该域名的站点（需凭据用户为该站成员），而不仅是令牌绑定的站点',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'enabled' => $bool('true=按域名解析站点，false=仅令牌绑定站点（缺省=只查询不修改）'),
                ]),
            ],
            [
                'name' => 'site_info',
                'description' => '站点概况：站点标识、主域名、集合清单',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'collections_list',
                'description' => '列出内容模型（集合）及其字段',
                'scope' => 'schema:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'collection_get',
                'description' => '按 slug 取单个集合与字段定义',
                'scope' => 'schema:read',
                'inputSchema' => $obj(['slug' => $str('集合标识，如 pages')], ['slug']),
            ],
            [
                'name' => 'collection_create',
                'description' => '新建内容模型；fields 不传则默认 title/slug/body 三个字段',
                'scope' => 'schema:write',
                'inputSchema' => $obj([
                    'slug' => $str('集合标识，小写字母数字与连字符'),
                    'name' => $str('显示名'),
                    'kind' => $str('collection 列表型（默认）或 singleton 单例型'),
                    'url_pattern' => $str('前台 URL 模板，如 /{slug}'),
                    'fields' => [
                        'type' => 'array',
                        'description' => '字段数组，每项 {slug,label,type,required}',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'slug' => $str('字段标识'),
                                'label' => $str('显示名'),
                                'type' => $str('string/text/number/boolean/datetime/select/reference/slug/portableText/json/media'),
                                'required' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                ], ['slug', 'name']),
            ],
            [
                'name' => 'collection_update',
                'description' => '改集合显示名或 URL 模板（标识与类型不可改）',
                'scope' => 'schema:write',
                'inputSchema' => $obj([
                    'slug' => $str('集合标识'),
                    'name' => $str('新的显示名'),
                    'url_pattern' => $str('新的 URL 模板，留空表示不带模板'),
                ], ['slug']),
            ],
            [
                'name' => 'collection_sync_fields',
                'description' => '整体替换字段结构（按字段 slug 对齐，未提交的字段会被删除，条目里已存数据保留）',
                'scope' => 'schema:write',
                'inputSchema' => $obj([
                    'slug' => $str('集合标识'),
                    'fields' => ['type' => 'array', 'description' => '完整字段数组，顺序即表单顺序', 'items' => ['type' => 'object']],
                ], ['slug', 'fields']),
            ],
            [
                'name' => 'entries_list',
                'description' => '分页列出某集合下的条目',
                'scope' => 'content:read',
                'inputSchema' => $obj([
                    'collection' => $str('集合标识'),
                    'page' => ['type' => 'integer', 'description' => '页码，从 1 开始'],
                    'per' => ['type' => 'integer', 'description' => '每页条数，默认 20'],
                    'q' => $str('按标题搜索'),
                ], ['collection']),
            ],
            [
                'name' => 'entry_get',
                'description' => '按条目 ID 取单条内容（含草稿与线上数据）',
                'scope' => 'content:read',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_create',
                'description' => '新建条目；publish=true 时直接上线',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'collection' => $str('集合标识'),
                    'data' => ['type' => 'object', 'description' => '字段数据，键为字段 slug'],
                    'publish' => $bool('是否立即发布，默认 false 存草稿'),
                ], ['collection', 'data']),
            ],
            [
                'name' => 'entry_update',
                'description' => '更新条目字段数据（可带 rev 做乐观锁）',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('条目 ID'),
                    'data' => ['type' => 'object', 'description' => '要更新的字段，键为字段 slug'],
                    'rev' => ['type' => 'integer', 'description' => '期望的当前修订号，防并发覆盖'],
                ], ['id', 'data']),
            ],
            [
                'name' => 'entry_publish',
                'description' => '把条目发布上线',
                'scope' => 'content:publish',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_unpublish',
                'description' => '把条目下线回草稿',
                'scope' => 'content:publish',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_delete',
                'description' => '把条目移入回收状态（逻辑删除）',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_slots_extract',
                'description' => '提取条目 body 里的可编辑命名槽位（标题/副标题/按钮/图片等叶子元素），返回槽位列表与注入锚点后的 HTML；用于傻瓜式改文案/链接/图片前看清有哪些可改项',
                'scope' => 'content:read',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_slots_apply',
                'description' => '按命名槽位把新值写回条目 body（只改被定位的叶子/链接/图片，其余 HTML 原样保留）；可带 rev 做乐观锁。text 槽位传字符串，link 传 {text,href}，image 传 {src,alt}',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('条目 ID'),
                    'values' => ['type' => 'object', 'description' => '槽位键 => 新值'],
                    'rev' => ['type' => 'integer', 'description' => '期望的当前修订号，防并发覆盖'],
                ], ['id', 'values']),
            ],
            [
                'name' => 'home_get',
                'description' => '查看当前首页配置',
                'scope' => 'content:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'home_set',
                'description' => '把某条已发布条目设为站点首页',
                'scope' => 'content:publish',
                'inputSchema' => $obj(['entry_id' => $str('条目 ID')], ['entry_id']),
            ],
            [
                'name' => 'home_clear',
                'description' => '取消首页配置，根路径回到文章列表',
                'scope' => 'content:publish',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'template_list',
                'description' => '列出站点模板外观（tokens、custom css）与当前生效模板 key；slots 给出全部可调项与取值规则',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'template_get',
                'description' => '按 id 或 key 读取单个模板外观',
                'scope' => 'site:read',
                'inputSchema' => $obj(['id' => $str('模板 ID'), 'key' => $str('模板 key，如 sunrise')]),
            ],
            [
                'name' => 'template_create',
                'description' => '新建模板外观并返回模板 id。tokens 为外观键值：accent/bg/fg/muted 用 #rrggbb，radius 0-28，width 600-1200，font_size 14-20，font_family 取 sans|serif|mono，header_style 取 split|center|minimal，list_style 取 card|plain，hero_title/footer_text 为纯文本；body 为首页/模板 HTML 骨架（支持 [[field:title]] / [[site:name]] / [[token:accent]] 等标签、when 条件与 variant 槽）；css 为自定义 CSS；layout 取 default|hero-split|feature-grid|cta-band（页面分栏骨架，默认 default）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('模板名称'),
                    'tokens' => ['type' => 'object', 'description' => '外观 token 键值对', 'additionalProperties' => true],
                    'body' => $str('模板 HTML 骨架（可选，≤200KB；支持 [[field:title]] 等标签 / when 条件 / variant 槽）'),
                    'css' => $str('自定义 CSS（可选，会过滤脚本与外部链接）'),
                    'layout' => ['type' => 'string', 'description' => '页面 layout 预设：default|hero-split|feature-grid|cta-band', 'enum' => ['default', 'hero-split', 'feature-grid', 'cta-band']],
                    'apply' => $bool('创建后立即启用'),
                ], ['name']),
            ],
            [
                'name' => 'template_update',
                'description' => '修改模板外观：只传要改的字段，tokens 为增量覆盖；body 改模板 HTML 骨架（空串清空）；css 改自定义 CSS；layout 改页面分栏骨架',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('模板 ID'),
                    'name' => $str('新名称（可选）'),
                    'tokens' => ['type' => 'object', 'description' => '要覆盖的 token（可选）', 'additionalProperties' => true],
                    'body' => $str('模板 HTML 骨架（可选，传空串可清空）'),
                    'css' => $str('自定义 CSS（可选，传空串可清空）'),
                    'layout' => ['type' => 'string', 'description' => '页面 layout 预设（可选）', 'enum' => ['default', 'hero-split', 'feature-grid', 'cta-band']],
                    'apply' => $bool('保存后立即启用'),
                ], ['id']),
            ],
            [
                'name' => 'template_apply',
                'description' => '启用指定模板，站点前台立刻换外观',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('模板 ID 或 key')], ['id']),
            ],
            [
                'name' => 'template_delete',
                'description' => '删除模板；若删的是当前生效模板，自动回到内置默认',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('模板 ID')], ['id']),
            ],
            /* ---- 受众条件组（souls） ---- */
            [
                'name' => 'souls_list',
                'description' => '列出站点全部受众条件组（audience group）：名称、条件摘要、状态、被引用数',
                'scope' => 'content:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'soul_get',
                'description' => '按 ID 取单个受众条件组（含完整条件 JSON 与引用它的变体列表）',
                'scope' => 'content:read',
                'inputSchema' => $obj(['id' => $str('受众条件组 ID（别名 audience_group_id）'), 'audience_group_id' => $str('别名：同 id（可选）')], []),
            ],
            [
                'name' => 'soul_create',
                'description' => '新建受众条件组。conditions 为条件数组（JSON），格式 {"all":[{"field":"utm_source","op":"eq","value":"facebook"}]}；留空 = 所有人',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'name' => $str('受众名称，如 fb-ad-target'),
                    'conditions' => ['type' => 'object', 'description' => '条件表达式，默认 {"all":[]}（所有人）'],
                    'note' => $str('备注（可选）'),
                    'status' => ['type' => 'string', 'description' => 'active / paused，默认 active', 'enum' => ['active', 'paused']],
                ], ['name']),
            ],
            [
                'name' => 'soul_update',
                'description' => '更新受众条件组（名称 / 条件 / 状态 / 备注）',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('受众条件组 ID（别名 audience_group_id）'),
                    'audience_group_id' => $str('别名：同 id（可选）'),
                    'name' => $str('新名称（可选）'),
                    'conditions' => ['type' => 'object', 'description' => '新条件表达式（可选）'],
                    'note' => $str('新备注（可选）'),
                    'status' => ['type' => 'string', 'description' => 'active / paused（可选）', 'enum' => ['active', 'paused']],
                ], ['id']),
            ],
            [
                'name' => 'soul_toggle',
                'description' => '切换受众条件组启用/暂停状态',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('受众条件组 ID（别名 audience_group_id）'), 'audience_group_id' => $str('别名：同 id（可选）')], []),
            ],
            [
                'name' => 'soul_delete',
                'description' => '删除受众条件组；若仍被变体引用则拒绝（先解除引用）',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('受众条件组 ID（别名 audience_group_id）'), 'audience_group_id' => $str('别名：同 id（可选）')], []),
            ],
            /* ---- 变体（variants） ---- */
            [
                'name' => 'variants_list',
                'description' => '列出站点变体（可按条目 / 目标类型过滤）',
                'scope' => 'content:read',
                'inputSchema' => $obj([
                    'entry_id' => $str('按条目过滤（可选）'),
                    'target' => ['type' => 'string', 'description' => '目标类型 entry/block/tag/field/menu（可选）', 'enum' => ['entry', 'block', 'tag', 'field', 'menu']],
                ]),
            ],
            [
                'name' => 'variant_get',
                'description' => '按 ID 取单个变体（含条件 / 内容载荷 / 受众条件组引用 / 命中计数）',
                'scope' => 'content:read',
                'inputSchema' => $obj(['id' => $str('变体 ID')], ['id']),
            ],
            [
                'name' => 'variant_create',
                'description' => '新建变体。target=entry 需 entry_id；target=block/tag/field/menu 需 target_ref。soul_id（别名 audience_group_id）引用受众条件组（引用后自身条件由组接管）',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'name' => $str('变体名称'),
                    'target' => ['type' => 'string', 'description' => '目标类型', 'enum' => ['entry', 'block', 'tag', 'field', 'menu'], 'default' => 'entry'],
                    'entry_id' => $str('条目 ID（target=entry 必填）'),
                    'target_ref' => $str('目标 ref（target=block/tag/field/menu 必填）'),
                    'soul_id' => $str('引用的受众条件组 ID（可选；别名 audience_group_id，引用后条件由组接管）'),
                    'conditions' => ['type' => 'object', 'description' => '条件表达式（未引用受众条件组时生效）'],
                    'payload' => ['type' => 'object', 'description' => '内容载荷（覆盖哪些字段）'],
                    'priority' => ['type' => 'integer', 'description' => '优先级（默认 100，数值越大越优先）'],
                    'status' => ['type' => 'string', 'description' => 'draft/active/paused（默认 draft）', 'enum' => ['draft', 'active', 'paused']],
                    'is_fallback' => $bool('是否兜底变体（所有条件不命中时用它）'),
                ], ['name']),
            ],
            [
                'name' => 'variant_update',
                'description' => '更新变体（名称 / 条件 / 内容 / 优先级 / 状态 / 受众条件组引用）',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('变体 ID'),
                    'name' => $str('新名称（可选）'),
                    'conditions' => ['type' => 'object', 'description' => '新条件表达式（可选）'],
                    'payload' => ['type' => 'object', 'description' => '新内容载荷（可选）'],
                    'priority' => ['type' => 'integer', 'description' => '新优先级（可选）'],
                    'status' => ['type' => 'string', 'description' => 'draft/active/paused（可选）', 'enum' => ['draft', 'active', 'paused']],
                    'soul_id' => ['type' => 'string', 'description' => '改引用的受众条件组（可选；别名 audience_group_id，传 null 解绑）'],
                ], ['id']),
            ],
            [
                'name' => 'variant_toggle',
                'description' => '切换变体启用/暂停（active ↔ paused）',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('变体 ID')], ['id']),
            ],
            [
                'name' => 'variant_delete',
                'description' => '删除变体（逻辑删除）',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('变体 ID')], ['id']),
            ],
            /* ---- 通知中心（渠道 / SMTP / 投递日志 / 联系留言） ---- */
            [
                'name' => 'notify_channels_list',
                'description' => '列出站点通知渠道（email / webhook / telegram / shop_email；密钥字段打码）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'notify_channel_create',
                'description' => '新建通知渠道。kind=email 需 config{to,subject_prefix?}；webhook 需 config{url,secret?}；telegram 需 config{bot_token,chat_id}；shop_email 收件人取自事件 payload（买家邮箱），仅需 config{subject_prefix?}。events 默认 ["contact.submitted"]，可含 "*"',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'kind' => ['type' => 'string', 'description' => 'email / webhook / telegram / shop_email', 'enum' => ['email', 'webhook', 'telegram', 'shop_email']],
                    'name' => $str('渠道名称（可选）'),
                    'config' => ['type' => 'object', 'description' => '渠道配置（按 kind）', 'additionalProperties' => true],
                    'events' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '订阅事件（contact.submitted / notify.test / *）'],
                    'enabled' => $bool('是否启用（默认 true）'),
                ], ['kind', 'config']),
            ],
            [
                'name' => 'notify_channel_update',
                'description' => '更新通知渠道：只传要改的字段，config 为增量合并（密钥留空/******** 保持原值）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('渠道 ID'),
                    'name' => $str('新名称（可选）'),
                    'config' => ['type' => 'object', 'description' => '要覆盖的配置（可选）', 'additionalProperties' => true],
                    'events' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '新事件列表（可选）'],
                    'enabled' => $bool('启用/停用（可选）'),
                ], ['id']),
            ],
            [
                'name' => 'notify_channel_delete',
                'description' => '删除通知渠道（软删；历史投递日志保留）',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('渠道 ID')], ['id']),
            ],
            [
                'name' => 'notify_channel_test',
                'description' => '向指定渠道发送一条测试通知（notify.test），返回是否成功与错误',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('渠道 ID')], ['id']),
            ],
            [
                'name' => 'notify_smtp_get',
                'description' => '读取系统级 SMTP 发信配置（密码打码）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'notify_smtp_set',
                'description' => '保存系统级 SMTP 发信配置（全站共用）。字段：enabled/host/port/encryption(tls|ssl|none)/username/password/from_email/from_name/timeout；密码留空或 ******** 保持原值',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'enabled' => $bool('启用'),
                    'host' => $str('SMTP 主机'),
                    'port' => ['type' => 'integer', 'description' => '端口（默认 587/465）'],
                    'encryption' => ['type' => 'string', 'description' => 'tls / ssl / none', 'enum' => ['tls', 'ssl', 'none']],
                    'username' => $str('用户名'),
                    'password' => $str('密码/授权码（留空保持）'),
                    'from_email' => $str('发件邮箱'),
                    'from_name' => $str('发件人显示名（可选）'),
                    'timeout' => ['type' => 'integer', 'description' => '超时秒（3-30）'],
                ]),
            ],
            [
                'name' => 'notify_deliveries_list',
                'description' => '列出最近通知投递日志（可按 status=sent|failed 过滤）',
                'scope' => 'content:read',
                'inputSchema' => $obj([
                    'status' => ['type' => 'string', 'description' => 'sent / failed / pending（可选）'],
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 200'],
                ]),
            ],
            [
                'name' => 'notify_delivery_retry',
                'description' => '重发一条失败的通知投递',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('投递 ID')], ['id']),
            ],
            [
                'name' => 'contact_messages_list',
                'description' => '列出最近联系表单留言',
                'scope' => 'content:read',
                'inputSchema' => $obj(['limit' => ['type' => 'integer', 'description' => '默认 50，最大 200']]),
            ],
            [
                'name' => 'contact_message_update',
                'description' => '更新联系留言状态：new / read / spam',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('留言 ID'),
                    'status' => ['type' => 'string', 'description' => 'new / read / spam', 'enum' => ['new', 'read', 'spam']],
                ], ['id', 'status']),
            ],
            [
                'name' => 'contact_message_delete',
                'description' => '删除联系留言',
                'scope' => 'content:write',
                'inputSchema' => $obj(['id' => $str('留言 ID')], ['id']),
            ],
            /* ---- Elementor 编辑器体系：模板库/主题模板/导入导出/整页设计/条目块 ---- */
            /* ---- 媒体 / 广告 / 动态响应快配 ---- */
            [
                'name' => 'media_list',
                'description' => '列出站点媒体库（可按语言过滤），返回可引用地址 /media/{id}',
                'scope' => 'media:read',
                'inputSchema' => $obj([
                    'page' => ['type' => 'integer', 'description' => '页码，默认 1'],
                    'per' => ['type' => 'integer', 'description' => '每页数量，默认 24，最大 100'],
                    'locale' => $str('媒体语言 tag（可选）'),
                ]),
            ],
            [
                'name' => 'media_upload',
                'description' => '上传或抓取媒体内容到站点媒体库；支持 url 抓取或 content 直接写（base64 可选），返回 media id 与 /media/{id} 地址',
                'scope' => 'media:write',
                'inputSchema' => $obj([
                    'filename' => $str('文件名'),
                    'url' => $str('远程下载地址（http/https）'),
                    'content' => $str('媒体内容；若 content_base64=true 则为 base64 内容'),
                    'content_base64' => $bool('content 是否 base64 编码'),
                    'mime' => $str('MIME 类型（可选，缺省自动识别）'),
                    'locale' => $str('媒体语言 tag（可选）'),
                ], ['filename']),
            ],
            [
                'name' => 'media_trash',
                'description' => '把媒体移入回收状态（逻辑删除）',
                'scope' => 'media:write',
                'inputSchema' => $obj(['id' => $str('媒体 ID')], ['id']),
            ],
            /* ---- 商城（商品 / 优惠券 / 订单 / 商城设置；商品写 + 券 + 订单 + 设置，购物车为游客会话不在 MCP） ---- */
            [
                'name' => 'shop_products_list',
                'description' => '列出站点商品（WooCommerce 式电商目录）；含规格/价格(分)/库存/上下架，按站点隔离',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'enabled_only' => $bool('只看上架商品（默认 false，含下架）'),
                    'q' => $str('按名称/SKU 模糊搜索（可选）'),
                    'tag' => $str('按标签过滤（可选）'),
                    'vendor' => $str('按品牌过滤（可选）'),
                    'type' => $str('按商品类型过滤（可选）'),
                    'sort' => ['type' => 'string', 'description' => '排序：default/newest/price_asc/price_desc/name', 'enum' => ['default', 'newest', 'price_asc', 'price_desc', 'name']],
                    'min_price_cents' => $str('最低价（分，可选）'),
                    'max_price_cents' => $str('最高价（分，可选）'),
                ]),
            ],
            [
                'name' => 'shop_product_get',
                'description' => '按 ID 或 slug 读取单个商品（未删）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'id' => $str('商品 ID 或 slug（二选一，传哪个查哪个）'),
                ]),
            ],
            [
                'name' => 'shop_product_create',
                'description' => '新建商品；价格单位分，stock -1=不限量，attrs 为规格键值数组；slug 留空按名称生成',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('商品名称'),
                    'slug' => $str('路径 slug（可选，缺省按名称生成）'),
                    'summary' => $str('摘要（可选）'),
                    'body_html' => $str('图文正文 HTML（可选）'),
                    'price_cents' => $str('价格（整数分），默认 0'),
                    'currency' => $str('币种符号，默认站点设置 currency（CNY）'),
                    'sku' => $str('SKU（可选）'),
                    'stock' => $str('库存，-1=不限量，默认 -1'),
                    'low_stock_threshold' => $str('低库存预警阈值（0=不预警）'),
                    'allow_backorder' => $bool('允许缺货下单（backorder）'),
                'meta_title' => $str('SEO 标题（可选）'),
                'meta_description' => $str('SEO 描述（可选）'),
                'translations' => ['type' => 'object', 'description' => '多语言翻译（可选），形如 {"en":{"name":"..","summary":"..","meta_title":"..","meta_description":".."},"ja":{...}}；未填字段回退默认语言'],
                    'related' => ['type' => 'array', 'description' => '相关推荐商品 id 数组（≤12）', 'items' => ['type' => 'string']],
                    'weight_g' => $str('重量克（可选，0）'),
                    'attrs' => ['type' => 'object', 'description' => '规格键值（颜色/尺码等），≤12 项', 'additionalProperties' => ['type' => 'string']],
                    'images' => ['type' => 'array', 'description' => '商品图片（首张为主图）；元素为媒体 id 字符串或 {id, alt} 对象，≤20 张', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'alt' => ['type' => 'string']]]],
                    'category' => $str('商品分类（分类 ID 或 slug；留空=未分类）'),
                    'product_type' => $str('商品类型（可选，如 数码/服饰）'),
                    'tags' => ['type' => 'array', 'description' => '标签数组（可选，≤20 个）', 'items' => ['type' => 'string']],
                    'vendor' => $str('品牌/厂商（可选）'),
                    'options' => ['type' => 'array', 'description' => '选项定义 [{name, values[]}]（≤3 项）；有选项=变体商品', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'values' => ['type' => 'array', 'items' => ['type' => 'string']]]]],
                    'variants' => ['type' => 'array', 'description' => '变体 [{id?, options:{选项:值}, price_cents(-1=继承商品价), sku, stock, weight_g, enabled}]'],
                    'enabled' => $bool('上架（默认 true）'),
                    'sort_order' => $str('排序，越小越前（可选，0）'),
                ], ['name']),
            ],
            [
                'name' => 'shop_product_update',
                'description' => '按 ID 更新商品字段（仅改传入字段）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('商品 ID'),
                    'name' => $str('商品名称'),
                    'summary' => $str('摘要'),
                    'body_html' => $str('图文正文 HTML'),
                    'price_cents' => $str('价格（整数分）'),
                    'currency' => $str('币种符号'),
                    'sku' => $str('SKU'),
                    'stock' => $str('库存，-1=不限量'),
                    'low_stock_threshold' => $str('低库存预警阈值'),
                    'allow_backorder' => $bool('允许缺货下单'),
                    'meta_title' => $str('SEO 标题'),
                    'meta_description' => $str('SEO 描述'),
                    'translations' => ['type' => 'object', 'description' => '多语言翻译（可选）{"en":{name,summary,meta_title,meta_description},...}'],
                    'related' => ['type' => 'array', 'description' => '相关推荐商品 id 数组', 'items' => ['type' => 'string']],
                    'weight_g' => $str('重量克'),
                    'attrs' => ['type' => 'object', 'description' => '规格键值', 'additionalProperties' => ['type' => 'string']],
                    'images' => ['type' => 'array', 'description' => '商品图片（首张为主图）；元素为媒体 id 字符串或 {id, alt} 对象，≤20 张', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'alt' => ['type' => 'string']]]],
                    'category' => $str('商品分类（分类 ID 或 slug；空串=未分类）'),
                    'product_type' => $str('商品类型'),
                    'tags' => ['type' => 'array', 'description' => '标签数组', 'items' => ['type' => 'string']],
                    'vendor' => $str('品牌/厂商'),
                    'options' => ['type' => 'array', 'description' => '选项定义 [{name, values[]}]（≤3 项）'],
                    'variants' => ['type' => 'array', 'description' => '变体矩阵 [{id?, options:{选项:值}, price_cents(-1=继承), sku, stock, weight_g, enabled}]'],
                    'enabled' => $bool('上下架'),
                    'sort_order' => $str('排序'),
                ], ['id']),
            ],
            [
                'name' => 'shop_product_toggle',
                'description' => '切换商品上下架状态',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('商品 ID')], ['id']),
            ],
            [
                'name' => 'shop_product_delete',
                'description' => '软删商品（逻辑删除）',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('商品 ID')], ['id']),
            ],
            [
                'name' => 'shop_inventory_adjust',
                'description' => '调整商品/变体库存并写流水（delta 正负均可；variant_id 可选）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'product_id' => $str('商品 ID'),
                    'variant_id' => $str('变体 ID（可选）'),
                    'delta' => $str('变动量（整数，正负均可）'),
                    'reason' => $str('原因（可选）'),
                ], ['product_id', 'delta']),
            ],
            [
                'name' => 'shop_categories_list',
                'description' => '列出站点商品分类（未删；树形展平，含 depth/parent_id）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],            [
                'name' => 'shop_category_create',
                'description' => '新建商品分类（可设父分类/排序/启用）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('分类名称'),
                    'slug' => $str('路径 slug（可选，缺省按名称生成）'),
                    'parent_id' => $str('父分类 ID 或 slug（可选）'),
                    'description' => $str('描述（可选）'),
                    'sort_order' => $str('排序，越小越前（可选，0）'),
                    'enabled' => $bool('启用（默认 true）'),
                ], ['name']),
            ],
            [
                'name' => 'shop_category_update',
                'description' => '按 ID/slug 更新分类字段（仅改传入字段）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('分类 ID 或 slug'),
                    'name' => $str('分类名称'),
                    'slug' => $str('路径 slug'),
                    'parent_id' => $str('父分类 ID/slug；空串=顶级'),
                    'description' => $str('描述'),
                    'sort_order' => $str('排序'),
                    'enabled' => $bool('启用'),
                ], ['id']),
            ],
            [
                'name' => 'shop_category_toggle',
                'description' => '切换分类启用状态',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('分类 ID 或 slug')], ['id']),
            ],
            [
                'name' => 'shop_category_delete',
                'description' => '软删分类（子分类上移父级，商品归为未分类）',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('分类 ID 或 slug')], ['id']),
            ],
            [
                'name' => 'shop_shipping_zones_list',
                'description' => '列出站点运费分区（按城市匹配；cities 为空=默认区）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'shop_shipping_zone_create',
                'description' => '新建运费分区；金额单位分；mode=free/flat/per_item/weight/threshold_free',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('分区名称'),
                    'cities' => $str('城市（逗号分隔，空=默认区）'),
                    'mode' => ['type' => 'string', 'description' => 'free/flat/per_item/weight/threshold_free', 'enum' => ['free', 'flat', 'per_item', 'weight', 'threshold_free']],
                    'flat_cents' => $str('固定运费（分）'),
                    'per_item_cents' => $str('单件运费（分）'),
                    'per_kg_cents' => $str('每公斤运费（分）'),
                    'free_threshold_cents' => $str('免邮门槛（分）'),
                    'sort_order' => $str('排序（小先匹配）'),
                    'enabled' => $bool('启用（默认 true）'),
                ], ['name']),
            ],
            [
                'name' => 'shop_shipping_zone_update',
                'description' => '按 ID 更新运费分区字段（仅改传入字段）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('分区 ID'),
                    'name' => $str('分区名称'),
                    'cities' => $str('城市（逗号分隔，空=默认区）'),
                    'mode' => ['type' => 'string', 'enum' => ['free', 'flat', 'per_item', 'weight', 'threshold_free']],
                    'flat_cents' => $str('固定运费（分）'),
                    'per_item_cents' => $str('单件运费（分）'),
                    'per_kg_cents' => $str('每公斤运费（分）'),
                    'free_threshold_cents' => $str('免邮门槛（分）'),
                    'sort_order' => $str('排序'),
                    'enabled' => $bool('启用'),
                ], ['id']),
            ],
            [
                'name' => 'shop_shipping_zone_toggle',
                'description' => '切换运费分区启用状态',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('分区 ID')], ['id']),
            ],
            [
                'name' => 'shop_shipping_zone_delete',
                'description' => '软删运费分区',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('分区 ID')], ['id']),
            ],
            [
                'name' => 'shop_coupons_list',
                'description' => '列出站点优惠券（未删，含停用；按创建倒序）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'shop_coupon_create',
                'description' => '建优惠券；type=fixed 按立减（value 为分）/percent 折扣（value 0-100）/free_shipping 免邮；可设门槛/限次/每客户限次/适用范围/有效期/自动折扣',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'code' => $str('券码 3-32 位大写字母/数字/-/_（auto=true 时可省略）'),
                    'type' => ['type' => 'string', 'description' => 'fixed / percent / free_shipping，默认 fixed', 'enum' => ['fixed', 'percent', 'free_shipping']],
                    'value' => $str('立减分 或 折扣百分比（0-100）'),
                    'min_total_cents' => $str('门槛（商品小计，分），默认 0'),
                    'max_uses' => $str('限次，0=不限，默认 0'),
                    'per_customer_limit' => $str('每客户限次（按下单邮箱统计），0=不限，默认 0'),
                    'applies_to' => ['type' => 'string', 'description' => '适用范围：all / product / category，默认 all', 'enum' => ['all', 'product', 'category']],
                    'applies_ids' => ['type' => 'array', 'description' => '适用范围 id 数组（商品 id 或分类 id）', 'items' => ['type' => 'string']],
                    'auto' => $bool('自动折扣（无需券码，结算自动匹配最优）'),
                    'starts_at' => $str('生效时间（可选）'),
                    'ends_at' => $str('失效时间（可选）'),
                    'enabled' => $bool('启用（默认 true）'),
                ], []),
            ],
            [
                'name' => 'shop_coupon_update',
                'description' => '按 ID 或 code 更新优惠券（仅改传入字段）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('优惠券 ID 或 code'),
                    'type' => ['type' => 'string', 'description' => 'fixed / percent / free_shipping', 'enum' => ['fixed', 'percent', 'free_shipping']],
                    'value' => $str('立减分 或 折扣百分比'),
                    'min_total_cents' => $str('门槛分'),
                    'max_uses' => $str('限次'),
                    'per_customer_limit' => $str('每客户限次'),
                    'applies_to' => ['type' => 'string', 'enum' => ['all', 'product', 'category']],
                    'applies_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'auto' => $bool('自动折扣'),
                    'starts_at' => $str('生效时间'),
                    'ends_at' => $str('失效时间'),
                    'enabled' => $bool('启用'),
                ], ['id']),
            ],
            [
                'name' => 'shop_coupon_toggle',
                'description' => '切换优惠券启用/停用',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('优惠券 ID 或 code')], ['id']),
            ],
            [
                'name' => 'shop_coupon_delete',
                'description' => '软删优惠券',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('优惠券 ID 或 code')], ['id']),
            ],
            [
                'name' => 'shop_orders_list',
                'description' => '列出站点订单（未删，按创建倒序；含商品行数）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'status' => ['type' => 'string', 'description' => '按状态过滤：pending/paid/shipped/cancelled/refunded（可选）', 'enum' => ['pending', 'paid', 'shipped', 'cancelled', 'refunded']],
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 200'],
                ]),
            ],
            [
                'name' => 'shop_order_get',
                'description' => '按订单 ID 或 order_no 读取订单（含商品行）',
                'scope' => 'site:read',
                'inputSchema' => $obj(['id' => $str('订单 ID 或 order_no')], ['id']),
            ],
            [
                'name' => 'shop_customers_list',
                'description' => '列出站点客户（前台注册/登录的商城客户；按创建倒序；可按邮箱/姓名/手机搜索）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'q' => $str('按邮箱/姓名/手机模糊搜索（可选）'),
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 200'],
                ]),
            ],
            [
                'name' => 'shop_customer_addresses',
                'description' => '读取某客户的地址簿（默认地址优先）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'customer_id' => $str('客户 ID（必填）'),
                ], ['customer_id']),
            ],
            [
                'name' => 'shop_customer_orders',
                'description' => '按客户邮箱列出该客户的订单（我的订单；含商品行）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'email' => $str('客户邮箱（必填）'),
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 200'],
                ], ['email']),
            ],
            [
                'name' => 'shop_wishlist_list',
                'description' => '列出某客户/游客的心愿单（按 customer_id 或 email；含商品现价/降价/缺货状态）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'customer_id' => $str('客户 ID（已登录客户，可选）'),
                    'email' => $str('买家邮箱（游客/客户，可选；与 customer_id 二选一）'),
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 200'],
                ]),
            ],
            [
                'name' => 'shop_wishlist_add',
                'description' => '加入心愿单（幂等；已存在则刷新价格并置 new）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'product_id' => $str('商品 ID 或 slug（必填）'),
                    'customer_id' => $str('客户 ID（可选）'),
                    'email' => $str('买家邮箱（游客识别用，可选）'),
                ], ['product_id']),
            ],
            [
                'name' => 'shop_wishlist_remove',
                'description' => '从心愿单移除（按条目 id）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'wishlist_id' => $str('心愿单条目 ID（必填）'),
                ], ['wishlist_id']),
            ],
            [
                'name' => 'shop_abandoned_list',
                'description' => '列出弃车（有商品未下单的购物车；可按滞留时长与邮箱搜索）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'min_age_minutes' => ['type' => 'integer', 'description' => '仅滞留 N 分钟以上的弃车（可选，默认 0）'],
                    'q' => $str('按买家邮箱 / 车 id 模糊搜索（可选）'),
                    'limit' => ['type' => 'integer', 'description' => '默认 50，最大 500'],
                ]),
            ],
            [
                'name' => 'shop_abandoned_remind',
                'description' => '给弃车发挽回邮件（收件人取车 buyer_email 或显式 email；成功后状态置 reminded，走 shop_email 渠道 + 事件 shop.cart.abandoned）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'cart_id' => $str('弃车 id（必填）'),
                    'email' => $str('收件邮箱（可选，缺省用车上留的 buyer_email）'),
                ], ['cart_id']),
            ],
            [
                'name' => 'shop_order_set_status',
                'description' => '订单状态机流转：pending→paid/shipped/refunded/cancelled；ref 作发货单号或核销备注；取消自动回补库存',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('订单 ID 或 order_no'),
                    'to' => ['type' => 'string', 'description' => '目标状态：paid/shipped/cancelled/refunded', 'enum' => ['paid', 'shipped', 'cancelled', 'refunded']],
                    'ref' => $str('发货单号（to=shipped）或核销备注（to=paid），可选'),
                ], ['id', 'to']),
            ],
            [
                'name' => 'shop_checkout',
                'description' => '无状态下单：先 shop_cart_add 建车（传 cart_id），再本工具下单；$in 同前台结算（name/email/phone/address/city/postcode/note/coupon）。返回订单。',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                'cart_id' => $str('无状态购物车 id（shop_cart_add 返回；为空则新建车）'),
                'name' => $str('收货人姓名（必填）'),
                'email' => $str('买家邮箱（可选）'),
                'phone' => $str('电话（可选）'),
                'address' => $str('收货地址（可选）'),
                'city' => $str('城市（可选）'),
                'postcode' => $str('邮编（可选）'),
                'note' => $str('备注（可选）'),
                'coupon' => $str('优惠券码（可选）'),
            ], ['cart_id', 'name']),
        ],
        [
            'name' => 'shop_cart_add',
            'description' => '无状态加购：新建或追加到指定购物车（传 cart_id），返回车数据（cart_id + 行 + 合计）。',
            'scope' => 'site:write',
            'inputSchema' => $obj([
                'cart_id' => $str('无状态购物车 id（可选，为空则新建）'),
                'product_id' => $str('商品 ID 或 slug（必填）'),
                'qty' => ['type' => 'integer', 'description' => '数量，默认 1，范围 1..99'],
                'variant_id' => $str('变体 ID（变体商品可选）'),
            ], ['product_id']),
        ],
        [
            'name' => 'shop_gift_card_create',
            'description' => '批量生成礼品卡（金额元，自动转分；返回码与余额）。可用 count/owner_email/notes/expires_at',
            'scope' => 'site:write',
            'inputSchema' => $obj([
                'amount_yuan' => $str('单张面值（元），自动 ×100 落分（必填 >0）'),
                'count' => ['type' => 'integer', 'description' => '生成张数，默认 1，上限 500'],
                'owner_email' => $str('持卡人邮箱（可选）'),
                'notes' => $str('备注（可选）'),
                'expires_at' => $str('过期时间（可选，ISO）'),
            ], ['amount_yuan']),
        ],
        [
            'name' => 'shop_gift_cards_list',
            'description' => '列出礼品卡（未删；含余额/状态；可按状态 active/depleted 过滤）',
            'scope' => 'site:read',
            'inputSchema' => $obj([
                'status' => ['type' => 'string', 'description' => '按状态过滤：active/depleted（可选）', 'enum' => ['active', 'depleted']],
            ]),
        ],
        [
            'name' => 'shop_bundles_list',
            'description' => '列出捆绑销售（未删；主商品 + 子商品 + 组合价）',
            'scope' => 'site:read',
            'inputSchema' => $obj(),
        ],
        [
            'name' => 'shop_bundle_create',
            'description' => '建捆绑：主商品 + 子商品组合，组合价/折扣（元自动转分）',
            'scope' => 'site:write',
            'inputSchema' => $obj([
                'main_product_id' => $str('捆绑主商品 ID（必填）'),
                'child_product_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '子商品 ID 数组（最多 20）'],
                'bundle_price_yuan' => $str('组合价（元），默认 0'),
                'discount_yuan' => $str('额外立减（元），默认 0'),
                'name' => $str('捆绑名（可选）'),
                'enabled' => $bool('启用（默认 true）'),
            ], ['main_product_id']),
        ],
        [
            'name' => 'shop_bundle_delete',
            'description' => '软删一个捆绑',
            'scope' => 'site:write',
            'inputSchema' => $obj(['id' => $str('捆绑 ID（必填）')], ['id']),
        ],
        [
            'name' => 'shop_subscriptions_list',
            'description' => '列出订阅（未删；可按状态 active/paused/cancelled/ended 过滤）',
            'scope' => 'site:read',
            'inputSchema' => $obj([
                'status' => ['type' => 'string', 'description' => '按状态过滤（可选）', 'enum' => ['active', 'paused', 'cancelled', 'ended']],
            ]),
        ],
        [
            'name' => 'shop_subscription_create',
            'description' => '建订阅：绑定商品 + 周期（day/week/month/year），金额缺省取商品价',
            'scope' => 'site:write',
            'inputSchema' => $obj([
                'product_id' => $str('订阅商品 ID（必填）'),
                'interval' => ['type' => 'string', 'description' => '周期：day/week/month/year，默认 month', 'enum' => ['day', 'week', 'month', 'year']],
                'amount_yuan' => $str('每期金额（元），缺省取商品价'),
                'customer_email' => $str('客户邮箱（可选）'),
                'customer_name' => $str('客户姓名（可选）'),
            ], ['product_id']),
        ],
        [
            'name' => 'shop_subscription_set_status',
            'description' => '订阅生命周期：active/paused/cancelled/ended',
            'scope' => 'site:write',
            'inputSchema' => $obj([
                'id' => $str('订阅 ID（必填）'),
                'status' => ['type' => 'string', 'enum' => ['active', 'paused', 'cancelled', 'ended']],
            ], ['id', 'status']),
        ],
        [
            'name' => 'shop_subscription_renew',
            'description' => '立即为一个 active 订阅造期订单（复用网关下单），回写下期扣费时间',
            'scope' => 'site:write',
            'inputSchema' => $obj(['id' => $str('订阅 ID（必填）')], ['id']),
        ],
        [
            'name' => 'shop_digital_download',
            'description' => '校验并取数字商品下载项（订单 + 行 + 邮箱）；返回媒体附件 URL /media/{id}/file 与剩余次数',
            'scope' => 'site:read',
            'inputSchema' => $obj([
                'order' => $str('订单 ID 或 order_no（必填）'),
                'item' => $str('订单行 ID（必填）'),
                'email' => $str('买家邮箱（可选，缺省取订单 buyer_email）'),
            ], ['order', 'item']),
        ],
            [
                'name' => 'shop_order_refund',
                'description' => '订单退款（金额分；仅 paid/shipped 可退；可选回补库存；全额退完自动置 refunded）',
                'scope' => 'site:write',
                'inputSchema' => $obj([                    'id' => $str('订单 ID 或 order_no'),
                    'amount_cents' => $str('退款金额（分）'),
                    'reason' => $str('原因（可选）'),
                    'restock' => $bool('回补库存（默认 false）'),
                ], ['id', 'amount_cents']),
            ],
            [
                'name' => 'shop_settings_get',
                'description' => '读取站点商城设置（启用/货币/运费策略/免邮门槛/下单通知开关）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'shop_settings_set',
                'description' => '保存站点商城设置；金额字段单位为元，自动 ×100 落分；只改传入键',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'enabled' => $bool('启用商城（下单与前台商品可见）'),
                    'notify_on_order' => $bool('新订单/收款/发货 推送通知'),
                    'currency' => $str('币种符号，如 CNY/USD'),
                    'shipping_mode' => ['type' => 'string', 'description' => 'free/flat/per_item/threshold_free', 'enum' => ['free', 'flat', 'per_item', 'threshold_free']],
                    'shipping_flat_yuan' => $str('固定运费（元），默认 0'),
                    'shipping_per_item_yuan' => $str('单件运费（元），默认 0'),
                    'free_threshold_yuan' => $str('满额免邮门槛（元，0=不启用），仅 threshold_free 生效'),
                    'tax_enabled' => $bool('启用税费'),
                    'tax_rate' => $str('税率（百分比，如 13 表示 13%）'),
                    'tax_inclusive' => $bool('商品价含税（价内税，合计不变）'),
                    'payment_gateway' => ['type' => 'string', 'description' => '支付网关：manual（线下收款）/cod（货到付款）/stripe（在线）/paypal（在线）/alipay（支付宝）/wechat（微信扫码）', 'enum' => ['manual', 'cod', 'stripe', 'paypal', 'alipay', 'wechat']],
                    'shop_email_enabled' => $bool('向买家发送订单确认/发货/退款邮件（需 SMTP）'),
                    'abandoned_remind_enabled' => $bool('允许对弃单购物车发挽回邮件'),
                    'wishlist_price_drop_enabled' => $bool('商品降价/补货时通知心愿单买家'),
                    'stripe_secret_key' => $str('Stripe Secret Key（sk_live_/sk_test_；打码占位 ******** 保留原值）'),
                    'stripe_webhook_secret' => $str('Stripe Webhook Secret（whsec_；入站自动核销；打码占位保留）'),
                    'paypal_client_id' => $str('PayPal Client ID（打码占位保留）'),
                    'paypal_client_secret' => $str('PayPal Client Secret（打码占位保留）'),
                    'paypal_sandbox' => $bool('PayPal 沙箱模式（true=沙箱）'),
                    'alipay_app_id' => $str('支付宝 App ID（打码占位保留）'),
                    'alipay_private_key' => $str('支付宝应用私钥 RSA2（打码占位保留；完整 PEM 或 base64）'),
                    'alipay_public_key' => $str('支付宝公钥（验签 Webhook 用，可空=不验签）'),
                    'alipay_sandbox' => $bool('支付宝沙箱模式（true=沙箱网关）'),
                    'wechat_mch_id' => $str('微信商户号 mch_id（打码占位保留）'),
                    'wechat_app_id' => $str('微信 AppID（打码占位保留）'),
                    'wechat_api_key' => $str('微信 API 密钥 / 证书序列号（打码占位保留）'),
                    'wechat_sandbox' => $bool('微信开发联调模式'),
                    'public_base_url' => $str('站点对外基础 URL（在线网关回调通知用，https）'),
                ]),
            ],
            [
                'name' => 'ads_config_get',
                'description' => '读取广告跟踪配置（Meta/GA4/Google Ads）与一键接入状态；密钥字段打码',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'ads_config_set',
                'description' => '快速保存广告跟踪配置；密钥字段留空保持原值，Meta 手动字段变更会复位一键接入标记',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'enabled' => $bool('广告跟踪总开关'),
                    'require_consent' => $bool('是否要求用户同意'),
                    'meta_pixel_id' => $str('Meta Pixel ID'),
                    'meta_capi_token' => $str('Meta CAPI access token（留空保持）'),
                    'meta_capi_enabled' => $bool('启用 Meta Conversions API'),
                    'meta_test_event_code' => $str('Meta 测试事件码'),
                    'ga4_id' => $str('GA4 measurement ID'),
                    'ga4_api_secret' => $str('GA4 API secret（留空保持）'),
                    'google_ads_id' => $str('Google Ads 客户 ID'),
                    'google_ads_label' => $str('Google Ads conversion label'),
                    'accounts' => ['type' => 'array', 'description' => '可选：多账户写入（同一平台 N 个账户），每项 {platform,label,pixel_id,capi_token,capi_enabled,test_event_code,ga4_id,api_secret,customer_id,conversion_label,enabled,priority}；同像素/GA4/AW 去重更新'],
                ]),
            ],
            [
                'name' => 'ads_accounts_list',
                'description' => '列出站点广告账户（多账户表 + 旧 settings 回退）；可按平台过滤',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads（缺省全部）'],
                ]),
            ],
            [
                'name' => 'ads_account_create',
                'description' => '新增/更新广告账户（同平台同像素/GA4/AW 去重，重复调用走更新）；密钥字段留空保留原值',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads', 'enum' => ['meta', 'ga4', 'google_ads']],
                    'id' => $str('账户 ID（更新已有账户时传）'),
                    'label' => $str('账户/像素名称'),
                    'pixel_id' => $str('Meta Pixel ID（meta 平台必填）'),
                    'capi_token' => $str('Meta CAPI access token（留空保持）'),
                    'capi_enabled' => $bool('启用 Meta CAPI 转发'),
                    'test_event_code' => $str('Meta 测试事件码'),
                    'ga4_id' => $str('GA4 measurement ID（ga4 平台必填）'),
                    'api_secret' => $str('GA4 API secret（留空保持）'),
                    'customer_id' => $str('Google Ads 客户 ID（google_ads 平台必填）'),
                    'conversion_label' => $str('Google Ads conversion label'),
                    'enabled' => $bool('是否启用（缺省启用）'),
                    'priority' => ['type' => 'integer', 'description' => 'fan-out 优先级（小优先，缺省 100）'],
                ], ['platform']),
            ],
            [
                'name' => 'ads_account_update',
                'description' => '按 ID 更新广告账户（字段留空保持原值；平台专属字段按 platform 取）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('账户 ID'),
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads（可省，取现有）', 'enum' => ['meta', 'ga4', 'google_ads']],
                    'label' => $str('新名称'),
                    'pixel_id' => $str('Meta Pixel ID'),
                    'capi_token' => $str('Meta CAPI access token（留空保持）'),
                    'capi_enabled' => $bool('启用 Meta CAPI 转发'),
                    'test_event_code' => $str('Meta 测试事件码'),
                    'ga4_id' => $str('GA4 measurement ID'),
                    'api_secret' => $str('GA4 API secret（留空保持）'),
                    'customer_id' => $str('Google Ads 客户 ID'),
                    'conversion_label' => $str('Google Ads conversion label'),
                    'enabled' => $bool('是否启用'),
                    'priority' => ['type' => 'integer', 'description' => 'fan-out 优先级'],
                ], ['id']),
            ],
            [
                'name' => 'ads_account_delete',
                'description' => '停用广告账户（enabled=0，保留行）；物理删除用 force=true',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('账户 ID；缺省=停用该站点全部账户'),
                    'force' => $bool('true=物理删除行；缺省 false=仅停用'),
                ]),
            ],
            [
                'name' => 'ads_channels_list',
                'description' => '列出站点广告转发渠道（ad_forward_channels，DB 化）；official=直连平台 API / app_proxy=转发到中央应用（如 sprites.ai）；可按平台过滤',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads / sprites_ai（缺省全部）'],
                ]),
            ],
            [
                'name' => 'ads_channel_create',
                'description' => '新建广告转发渠道；channel_type=official|app_proxy，platform 限 meta/ga4/google_ads/sprites_ai；app_proxy 需 endpoint（+auth_header 代理令牌）；未配置渠道时转发自动回退旧多账户逻辑',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'name' => $str('渠道名称'),
                    'channel_type' => ['type' => 'string', 'description' => 'official（直连平台 API）或 app_proxy（转发到中央应用）', 'enum' => ['official', 'app_proxy']],
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads / sprites_ai', 'enum' => ['meta', 'ga4', 'google_ads', 'sprites_ai']],
                    'endpoint' => $str('app_proxy 渠道的目标端点（官方渠道可省）'),
                    'auth_header' => $str('凭据头，如 Bearer xxx；官方渠道留空=用站点既有凭据'),
                    'payload_json' => $str('载荷映射 JSON（可选），如 {"pixel_id":"...","test_event_code":"..."}'),
                    'dedup_key' => $str('去重键（同站点+平台+类型下区分渠道，缺省空）'),
                    'enabled' => $bool('是否启用，默认 true'),
                    'priority' => ['type' => 'integer', 'description' => '优先级，小者先转（缺省 100）'],
                ], ['platform']),
            ],
            [
                'name' => 'ads_channel_update',
                'description' => '更新广告转发渠道（部分字段；auth_header 留空保持原值）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('渠道 ID（ads_channels_list 返回）'),
                    'name' => $str('渠道名称'),
                    'channel_type' => ['type' => 'string', 'description' => 'official / app_proxy', 'enum' => ['official', 'app_proxy']],
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads / sprites_ai', 'enum' => ['meta', 'ga4', 'google_ads', 'sprites_ai']],
                    'endpoint' => $str('app_proxy 端点'),
                    'auth_header' => $str('凭据头（留空保持原值）'),
                    'payload_json' => $str('载荷映射 JSON'),
                    'dedup_key' => $str('去重键'),
                    'enabled' => $bool('是否启用'),
                    'priority' => ['type' => 'integer', 'description' => '优先级'],
                    'status' => ['type' => 'string', 'description' => 'active / inactive'],
                ], ['id']),
            ],
            [
                'name' => 'ads_channel_delete',
                'description' => '删除广告转发渠道',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('渠道 ID'),
                ], ['id']),
            ],
            [
                'name' => 'ads_channel_test',
                'description' => '向指定渠道发一条测试事件（event_name=test_event），返回成败与响应；渠道结果落 ads_events（channel_id/channel_type/platform）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('渠道 ID（ads_channels_list 返回）'),
                    'event_name' => $str('测试事件名（缺省 test_event）'),
                ], ['id']),
            ],
            [
                'name' => 'ads_events_list',
                'description' => '广告转化事件流水（增强列：log_tag/referer/快照关联）；可按 log_tag/platform/status/快照筛选',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'limit' => ['type' => 'integer', 'description' => '条数（缺省 100）'],
                    'log_tag' => $str('按 log 标签筛选'),
                    'platform' => ['type' => 'string', 'description' => 'meta / ga4 / google_ads', 'enum' => ['meta', 'ga4', 'google_ads']],
                    'status' => ['type' => 'string', 'description' => 'pending / sent / failed', 'enum' => ['pending', 'sent', 'failed']],
                    'snapshot' => $bool('只看带快照关联的事件'),
                ]),
            ],
            [
                'name' => 'ads_consent',
                'description' => '同意状态机：读取当前状态（none/granted/denied/withdrawn/expired）或记录一次变更（decision=granted/denied/withdrawn）+ 审计流水',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'decision' => ['type' => 'string', 'description' => 'granted / denied / withdrawn；缺省只读当前状态', 'enum' => ['granted', 'denied', 'withdrawn']],
                    'limit' => ['type' => 'integer', 'description' => '审计流水条数（缺省 20）'],
                ]),
            ],
            [
                'name' => 'meta_oauth_start',
                'description' => '发起 Meta（Facebook）一键接入 OAuth：返回授权 URL（authorize_url），用站点属主/首个成员身份构造 state。未配置 META_APP_ID/SECRET 时返回 reason=meta_not_configured',
                'scope' => 'site:write',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'meta_oauth_status',
                'description' => '读取 Meta 一键接入状态：连接状态 + 令牌有效期（expired/soon/days_left）+ 多 Meta 账户列表',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'meta_oauth_disconnect',
                'description' => '断开 Meta 一键接入（清空 Pixel/CAPI 令牌与连接标记）',
                'scope' => 'site:write',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'meta_setup_checklist',
                'description' => 'Meta 广告一键接入「配置清单」：返回 ready 状态、可粘贴的 .env 配置块（自动算好 META_REDIRECT_URI 回调地址）、需人工完成的步骤清单；.env 未配时也可用 meta_platform_set 写平台级凭据兜底（无需改服务器 .env）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'meta_platform_get',
                'description' => '读取平台级 Meta 应用配置（settings site_id=\'0\'，.env 未配时的兜底凭据）；app_secret 打码显示，不泄漏明文',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'meta_platform_set',
                'description' => '写平台级 Meta 应用配置（.env 未配时兜底）。app_id / app_secret / redirect_uri 均可留空保持原值；secret 留空=保持，新值=覆盖',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'app_id' => $str('Meta 开发者应用 App ID（数字串，留空保持）'),
                    'app_secret' => $str('Meta 应用 App Secret（留空保持，打码不回显明文）'),
                    'redirect_uri' => $str('可选：写死 OAuth 回调地址（多域名/反代场景；留空保持，留空未设则按访问域名自动算）'),
                ]),
            ],
            [
                'name' => 'meta_one_click',
                'description' => '智能体一键接入 Meta：生成一次性「魔法登录链接」（用户点开自动登录后台，免密码），登录后顺路完成 Meta 授权。返回 {ready, magic_login_url, authorize_url, next, user_id}。未配置 .env 时 ready=false，magic_login_url 仍可登录后台看向导',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'ttl' => ['type' => 'integer', 'description' => '魔法链接有效期（秒），默认 900，最大 3600'],
                ]),
            ],
            [
                'name' => 'ad_attribution',
                'description' => '广告来源归因：按 utm_campaign × source_platform 聚合的访问统计（含 utm_medium 细分、click_id 值与最近归因事件明细）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'days' => ['type' => 'integer', 'description' => '统计窗口天数（缺省 30，最大 400）'],
                    'limit' => ['type' => 'integer', 'description' => '每组/明细条数上限（缺省 20）'],
                ]),
            ],
            [
                'name' => 'offsite_click_stats',
                'description' => '站外下载/跳转效果：按 response_events.target_url（http/https 站外目标）聚合的点击数、去重访客、设备/国家分布与按天趋势',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'days' => ['type' => 'integer', 'description' => '统计窗口天数（缺省 30，最大 400）'],
                    'limit' => ['type' => 'integer', 'description' => '站外目标条数上限（缺省 20）'],
                ]),
            ],
            [
                'name' => 'page_heat_get',
                'description' => '页面热点：按 (path, el_id) 的点击/滚动/停留聚合，heat_value = 本元素 clicks / 该页最大 clicks（0..1），click_density = clicks / 该页 PV',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'path' => $str('只看某路径（缺省全站）'),
                    'days' => ['type' => 'integer', 'description' => '统计窗口天数（缺省 30，最大 400）'],
                ]),
            ],
            [
                'name' => 'asset_list',
                'description' => '列出广告/媒体资产（media_assets），可按类型过滤',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'kind' => ['type' => 'string', 'description' => 'apk / image / video / file', 'enum' => ['apk', 'image', 'video', 'file']],
                ]),
            ],
            [
                'name' => 'asset_get',
                'description' => '按 ID 或 ref 读取资产详情，含镜像池与签名下载地址',
                'scope' => 'site:read',
                'inputSchema' => $obj(['id' => $str('资产 ID'), 'ref' => $str('资产 ref')]),
            ],
            [
                'name' => 'asset_create',
                'description' => '创建资产；可用 media_id 引用站内媒体或 external_url 引用外链，用于动态响应下载/素材分发',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'ref' => $str('资产 ref（缺省自动生成）'),
                    'kind' => ['type' => 'string', 'description' => 'apk / image / video / file', 'enum' => ['apk', 'image', 'video', 'file']],
                    'name' => $str('资产名称（必填）'),
                    'media_id' => $str('站内媒体 ID'),
                    'external_url' => $str('外部下载地址（http/https）'),
                    'entry_id' => $str('关联条目 ID（可选）'),
                    'mime' => $str('MIME 类型'),
                    'size' => ['type' => 'integer', 'description' => '文件大小（字节）'],
                    'sha256' => $str('SHA-256 校验'),
                    'version_label' => $str('版本标签'),
                    'status' => ['type' => 'string', 'description' => 'active / disabled', 'enum' => ['active', 'disabled']],
                ], ['name']),
            ],
            [
                'name' => 'asset_update',
                'description' => '更新资产名称/状态/外链/版本标签',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('资产 ID'),
                    'name' => $str('新名称'),
                    'external_url' => $str('新外链（空串清除）'),
                    'version_label' => $str('新版本标签'),
                    'status' => ['type' => 'string', 'description' => 'active / disabled', 'enum' => ['active', 'disabled']],
                ], ['id']),
            ],
            [
                'name' => 'asset_delete',
                'description' => '删除资产（软删；已绑定响应会被校验）',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('资产 ID')], ['id']),
            ],
            [
                'name' => 'asset_mirror_add',
                'description' => '给资产添加一个镜像/分发地址（加权轮换）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('资产 ID'),
                    'url' => $str('镜像 http(s) 地址'),
                    'weight' => ['type' => 'integer', 'description' => '权重 1-1000，默认 100'],
                ], ['id', 'url']),
            ],
            [
                'name' => 'ad_slot_list',
                'description' => '列出投放位（response_slots）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'ad_slot_create',
                'description' => '创建投放位，用于 /r/{ref} 广告/下载分发',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'ref' => $str('投放位 ref（缺省自动生成）'),
                    'name' => $str('投放位名称（必填）'),
                    'status' => ['type' => 'string', 'description' => 'active / paused', 'enum' => ['active', 'paused']],
                    'note' => $str('备注'),
                ], ['name']),
            ],
            [
                'name' => 'ad_response_list',
                'description' => '列出某投放位下的条件响应与兜底响应',
                'scope' => 'site:read',
                'inputSchema' => $obj(['slot' => $str('投放位 ref 或 ID（别名 slot_ref）')], ['slot']),
            ],
            [
                'name' => 'ad_response_edit_targets',
                'description' => '编辑响应前必读：列出该投放位下的「本体」与所有「分身」，用于让用户用单选确认要编辑本体还是哪个分身。has_doppelgangers=true（或 derivatives 非空）时必须先让用户单选，再用所选 id 调 ad_response_update；不要自行挑一个',
                'scope' => 'site:read',
                'inputSchema' => $obj(['slot' => $str('投放位 ref 或 ID（别名 slot_ref）')], ['slot']),
            ],
            [
                'name' => 'ad_response_create',
                'description' => '创建广告响应；download 的 payload.asset_ref 指向资产，可配条件/权重/兜底，实现广告快速配置',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'slot' => $str('投放位 ref 或 ID（必填；别名 slot_ref）'),
                    'type' => ['type' => 'string', 'description' => 'download / html / image / video / redirect', 'enum' => ['download', 'html', 'image', 'video', 'redirect']],
                    'name' => $str('响应名称（必填）'),
                    'payload' => ['type' => 'object', 'description' => '响应载荷；download 常用 {"asset_ref":"apk-main"}', 'additionalProperties' => true],
                    'conditions' => ['type' => 'object', 'description' => '条件表达式，默认 {"all":[]}'],
                    'is_fallback' => $bool('是否兜底响应'),
                    'weight' => ['type' => 'integer', 'description' => '权重 1-1000'],
                    'priority' => ['type' => 'integer', 'description' => '优先级'],
                    'group_key' => $str('响应组 key（别名 group / pool_key）'),
                    'status' => ['type' => 'string', 'description' => 'draft / active / paused', 'enum' => ['draft', 'active', 'paused']],
                    'parent_id' => $str('所属本体响应 ID（可选，留空=本体；别名 origin_id）'),
                ], ['slot', 'type', 'name']),
            ],
            [
                'name' => 'ad_response_update',
                'description' => '更新广告响应：名称/状态/条件/载荷/权重/优先级/分组/兜底',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('响应 ID'),
                    'name' => $str('新名称'),
                    'payload' => ['type' => 'object', 'description' => '新响应载荷'],
                    'conditions' => ['type' => 'object', 'description' => '新条件表达式'],
                    'is_fallback' => $bool('是否兜底响应'),
                    'weight' => ['type' => 'integer'],
                    'priority' => ['type' => 'integer'],
                    'group_key' => $str('响应组 key（别名 group / pool_key）'),
                    'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'paused']],
                    'parent_id' => $str('所属本体响应 ID（别名 origin_id；留空=改回本体）'),
                ], ['id']),
            ],
            [
                'name' => 'element_template_list',
                'description' => '列出站点 Elementor 模板（kind=library 可复用模板 / kind=theme 主题模板），可按 kind/type/status/关键词筛选',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'kind' => ['type' => 'string', 'description' => 'library / theme', 'enum' => ['library', 'theme']],
                    'type' => $str('模板类型（library: page|section|container|widget；theme: header|footer|single|archive|page|404）'),
                    'status' => ['type' => 'string', 'description' => 'draft / published', 'enum' => ['draft', 'published']],
                    'q' => $str('名称搜索关键词'),
                ]),
            ],
            [
                'name' => 'element_template_get',
                'description' => '按 ID 读取 Elementor 模板（含 kind/type/name/doc/settings/conditions/status/priority/_rev）',
                'scope' => 'site:read',
                'inputSchema' => $obj(['id' => $str('模板 ID，etpl_ 开头')], ['id']),
            ],
            [
                'name' => 'element_template_create',
                'description' => '创建 Elementor 模板：kind=library 为可复用模板（page|section|container|widget），kind=theme 为主题模板（header|footer|single|archive|page|404）；doc 为统一 v2 文档（sections[].columns[].blocks[]，支持 container/template_ref/loop/style/responsive/when/bindings）',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'kind' => ['type' => 'string', 'description' => 'library / theme', 'enum' => ['library', 'theme']],
                    'type' => $str('模板类型'),
                    'name' => $str('模板名称'),
                    'doc' => ['type' => 'object', 'description' => '统一 Elementor v2 文档', 'additionalProperties' => true],
                    'settings' => ['type' => 'object', 'description' => '文档设置（tokens/noindex 等）', 'additionalProperties' => true],
                    'conditions' => ['type' => 'object', 'description' => '显示条件（targets/collections/entries/languages/when）', 'additionalProperties' => true],
                    'status' => ['type' => 'string', 'description' => 'draft / published，默认 draft', 'enum' => ['draft', 'published']],
                    'priority' => ['type' => 'integer', 'description' => '优先级（小者先，默认 100）'],
                ], ['kind', 'type', 'name', 'doc']),
            ],
            [
                'name' => 'element_template_update',
                'description' => '更新 Elementor 模板（CAS：传当前 rev/_rev）；可改 name/doc/settings/conditions/status/priority',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('模板 ID'),
                    'rev' => ['type' => 'integer', 'description' => '当前版本号（缺省使用当前 _rev）'],
                    'name' => $str('模板名称'),
                    'doc' => ['type' => 'object', 'description' => '统一 Elementor v2 文档', 'additionalProperties' => true],
                    'settings' => ['type' => 'object', 'description' => '文档设置', 'additionalProperties' => true],
                    'conditions' => ['type' => 'object', 'description' => '显示条件', 'additionalProperties' => true],
                    'status' => ['type' => 'string', 'description' => 'draft / published', 'enum' => ['draft', 'published']],
                    'priority' => ['type' => 'integer', 'description' => '优先级'],
                ], ['id']),
            ],
            [
                'name' => 'element_template_delete',
                'description' => '软删 Elementor 模板（保留修订）',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('模板 ID')], ['id']),
            ],
            [
                'name' => 'element_template_duplicate',
                'description' => '复制 Elementor 模板为新的草稿模板',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('模板 ID')], ['id']),
            ],
            [
                'name' => 'element_template_export',
                'description' => '导出模板/整页设计为 anglersites.elementor/v1 JSON（不含站点敏感数据；媒体保留 /media/{id} 引用）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'template_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要导出的模板 ID 列表（可选）'],
                    'kind' => ['type' => 'string', 'description' => 'library / theme', 'enum' => ['library', 'theme']],
                    'type' => $str('模板类型筛选'),
                    'include_page_designs' => ['type' => 'boolean', 'description' => '是否包含整页设计文档'],
                    'page_design_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要导出的整页设计 ID 列表'],
                ]),
            ],
            [
                'name' => 'element_template_import',
                'description' => '导入 anglersites.elementor/v1 JSON；mode=copy 生成新 ID 并重映射 template_ref，mode=overwrite 按同 ID 更新并校验 rev；原子事务，错误整批回滚',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'payload' => ['type' => 'object', 'description' => 'anglersites.elementor/v1 导出对象（也可为 JSON 字符串）', 'additionalProperties' => true],
                    'mode' => ['type' => 'string', 'description' => 'copy / overwrite，默认 copy', 'enum' => ['copy', 'overwrite']],
                ], ['payload']),
            ],
            [
                'name' => 'page_design_list',
                'description' => '列出站点整页设计（page_designs）',
                'scope' => 'site:read',
                'inputSchema' => $obj(),
            ],
            [
                'name' => 'page_design_get',
                'description' => '按 ID 读取整页设计（含 doc/settings/_rev）',
                'scope' => 'site:read',
                'inputSchema' => $obj(['id' => $str('整页设计 ID')], ['id']),
            ],
            [
                'name' => 'page_design_save',
                'description' => '保存整页设计：不传 id 创建（需 name 或 slug），传 id 更新（可带 rev 做 CAS）；doc 为统一 v2 文档',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'id' => $str('整页设计 ID（更新时传）'),
                    'name' => $str('名称'),
                    'slug' => $str('路径 slug'),
                    'doc' => ['type' => 'object', 'description' => '统一 Elementor v2 文档', 'additionalProperties' => true],
                    'settings' => ['type' => 'object', 'description' => 'settings（tokens/noindex 等）', 'additionalProperties' => true],
                    'status' => ['type' => 'string', 'description' => 'draft / published', 'enum' => ['draft', 'published']],
                    'rev' => ['type' => 'integer', 'description' => '当前版本号（CAS 可选）'],
                ], ['doc']),
            ],
            [
                'name' => 'page_design_delete',
                'description' => '删除整页设计',
                'scope' => 'site:write',
                'inputSchema' => $obj(['id' => $str('整页设计 ID')], ['id']),
            ],
            [
                'name' => 'entry_blocks_get',
                'description' => '读取条目正文块文档（entries.data._blocks 经统一文档模型包装后的 doc 与 rev）',
                'scope' => 'content:read',
                'inputSchema' => $obj(['id' => $str('条目 ID')], ['id']),
            ],
            [
                'name' => 'entry_blocks_save',
                'description' => '保存条目正文块文档（doc 统一文档或 blocks 扁平数组；CAS rev 可选，不匹配返回冲突）',
                'scope' => 'content:write',
                'inputSchema' => $obj([
                    'id' => $str('条目 ID'),
                    'rev' => ['type' => 'integer', 'description' => '当前 entries.rev（CAS 可选）'],
                    'doc' => ['type' => 'object', 'description' => '统一 Elementor v2 文档（单 section 单 column）', 'additionalProperties' => true],
                    'blocks' => ['type' => 'array', 'description' => '扁平块数组（与 doc 二选一）', 'items' => ['type' => 'object']],
                ], ['id']),
            ],
            [
                'name' => 'element_module_snapshot',
                'description' => '对模板/整页设计/条目正文块的某个节点（sec_/col_/blk_/el_）做模块级快照，写一条 target_ref=node_id 的修订；不改动目标 _rev',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'target_type' => ['type' => 'string', 'description' => 'template / page_design / entry_blocks', 'enum' => ['template', 'page_design', 'entry_blocks']],
                    'target_id' => $str('目标 ID（模板 etpl_ / 整页设计 pd_ / 条目 ID）'),
                    'node_id' => $str('节点 ID（sec_xxx / col_xxx / blk_xxx / el_xxx）'),
                    'label' => $str('快照标签（可选，≤80 字）'),
                ], ['target_type', 'target_id', 'node_id']),
            ],
            [
                'name' => 'element_snapshots_list',
                'description' => '列出模板/整页设计/条目正文块的修订（最新在前）；传 target_ref=node_id 只看该节点的模块快照，不传看全部（全量 + 各节点）',
                'scope' => 'site:read',
                'inputSchema' => $obj([
                    'target_type' => ['type' => 'string', 'description' => 'template / page_design / entry_blocks', 'enum' => ['template', 'page_design', 'entry_blocks']],
                    'target_id' => $str('目标 ID（模板 etpl_ / 整页设计 pd_ / 条目 ID）'),
                    'target_ref' => $str('可选：节点 ID；留空=全量快照与全部节点快照'),
                ], ['target_type', 'target_id']),
            ],
            [
                'name' => 'element_snapshot_restore',
                'description' => '恢复修订：传 revision_id（可选 target_ref=node_id 做模块级恢复，否则全量恢复）；产生新版本',
                'scope' => 'site:write',
                'inputSchema' => $obj([
                    'target_type' => ['type' => 'string', 'description' => 'template / page_design / entry_blocks', 'enum' => ['template', 'page_design', 'entry_blocks']],
                    'target_id' => $str('目标 ID（模板 etpl_ / 整页设计 pd_ / 条目 ID）'),
                    'revision_id' => $str('修订 ID（erev_ 开头）'),
                    'target_ref' => $str('可选：节点 ID；传则按该节点做模块级恢复'),
                ], ['target_type', 'target_id', 'revision_id']),
            ],
        ];
    }

    private static function callTool(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $in = (array) ($params['arguments'] ?? []);

        $def = null;
        foreach (Hooks::filter('mcp.tools', self::definitions(), []) as $t) {
            if ($t['name'] === $name) {
                $def = $t;
                break;
            }
        }
        if ($def === null) {
            throw new HttpError('未知工具：' . $name, 404, 'TOOL_NOT_FOUND');
        }

        $c = self::auth((string) $def['scope']);
        $sid = $c['site_id'];
        // 扩展点：扩展可以接管自己声明的工具；返回 null 表示不处理
        $pluginOut = Hooks::filter('mcp.call', null, ['name' => $name, 'args' => $in, 'site_id' => $sid, 'site' => $c['site']]);
        if ($pluginOut !== null) {
            $data = is_array($pluginOut) ? $pluginOut : ['result' => $pluginOut];
            return [
                'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}']],
                'structuredContent' => $data,
                'isError' => false,
            ];
        }
        $data = self::dispatch($name, $in, $sid, $c['site']);

        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}']],
            'structuredContent' => $data,
            'isError' => false,
        ];
    }

    private static function dispatch(string $name, array $in, string $sid, array $site): array
    {
        switch ($name) {
            case 'theme_presets':
                return ['defaults' => Templates::defaults(), 'presets' => Templates::tokenPresets()];

            case 'sites_list':
                $user = self::mcpCurrentUser($sid);
                $rows = Db::all(
                    'SELECT s.*, (SELECT hostname FROM domains d WHERE d.site_id = s.id AND d.is_primary = 1) AS primary_host
                     FROM sites s JOIN site_members m ON m.site_id = s.id
                     WHERE m.user_id = ? AND s.deleted_at IS NULL ORDER BY s.created_at ASC',
                    [(string) $user['id']]
                );
                return ['sites' => array_map(static fn(array $s): array => [
                    'id' => (string) $s['id'],
                    'slug' => (string) $s['slug'],
                    'name' => (string) $s['name'],
                    'status' => (string) ($s['status'] ?? 'active'),
                    'locale' => (string) ($s['locale'] ?? ''),
                    'primary_host' => $s['primary_host'] !== null ? (string) $s['primary_host'] : null,
                    'tenant_id' => $s['tenant_id'] ?? null,
                ], $rows)];

            case 'site_create':
                $user = self::mcpCurrentUser($sid);
                $name = trim((string) ($in['name'] ?? ''));
                if ($name === '') {
                    throw new HttpError('缺少站点名称 name', 422, 'VALIDATION');
                }
                $new = Sites::create((string) $user['id'], $name);
                return ['ok' => true, 'site' => [
                    'id' => (string) $new['id'],
                    'slug' => (string) $new['slug'],
                    'name' => (string) $new['name'],
                ]];

            case 'site_domain_add':
                $user = self::mcpCurrentUser($sid);
                $key = trim((string) ($in['site'] ?? ''));
                $host = trim((string) ($in['hostname'] ?? ''));
                $target = self::resolveSiteKeyForUser((string) $user['id'], $key);
                $row = Domains::add((string) $target['id'], $host);
                return ['ok' => true, 'domain' => [
                    'id' => (string) $row['id'],
                    'hostname' => (string) $row['hostname'],
                    'role' => (string) ($row['role'] ?? ''),
                    'cf_status' => (string) ($row['cf_status'] ?? ''),
                ]];

            case 'mcp_host_site':
                if (array_key_exists('enabled', $in)) {
                    $en = $in['enabled'];
                    $on = ($en === true || $en === 1 || $en === '1' || $en === 'true' || $en === 'on');
                    Settings::set('0', 'mcp_host_site', $on ? '1' : '0');
                    Audit::log('mcp.host_site.set', $sid, 'settings', null, ['enabled' => $on]);
                }
                return ['mcp_host_site' => self::hostSiteEnabled()];

            case 'site_info':
                $cols = [];
                foreach (Collections::listOf($sid) as $col) {
                    $cols[] = ['slug' => $col['slug'], 'name' => $col['name'], 'kind' => $col['kind'], 'entry_count' => $col['entry_count'] ?? null];
                }
                return [
                    'site' => ['id' => $site['id'], 'slug' => $site['slug'], 'name' => $site['name']],
                    'home' => Home::get($sid) === null ? null : ['entry_id' => Home::currentEntryId($sid)],
                    'collections' => $cols,
                ];

            case 'collections_list':
                $out = [];
                foreach (Collections::listOf($sid) as $col) {
                    $out[] = self::shapeCollection($col);
                }
                return ['collections' => $out];

            case 'collection_get':
                return ['collection' => self::shapeCollection(Collections::get($sid, (string) ($in['slug'] ?? '')))];

            case 'collection_create':
                $fields = [];
                foreach ((array) ($in['fields'] ?? []) as $row) {
                    $row = (array) $row;
                    if (trim((string) ($row['slug'] ?? '')) === '') {
                        continue;
                    }
                    $fields[] = [
                        'slug' => (string) $row['slug'],
                        'label' => (string) ($row['label'] ?? $row['slug']),
                        'type' => (string) ($row['type'] ?? 'string'),
                        'required' => !empty($row['required']) ? 1 : 0,
                    ];
                }
                if ($fields === []) {
                    $fields = [
                        ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1],
                        ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1],
                        ['slug' => 'body', 'label' => '正文', 'type' => 'portableText', 'required' => 0],
                    ];
                }
                $kind = (string) ($in['kind'] ?? 'collection');
                if (!in_array($kind, ['collection', 'singleton'], true)) {
                    $kind = 'collection';
                }
                $pattern = isset($in['url_pattern']) && trim((string) $in['url_pattern']) !== '' ? trim((string) $in['url_pattern']) : null;
                $col = Collections::create($sid, (string) ($in['slug'] ?? ''), (string) ($in['name'] ?? ''), $kind, $fields, $pattern);
                return ['collection' => self::shapeCollection($col)];

            case 'collection_update':
                $patch = [];
                if (isset($in['name']) && trim((string) $in['name']) !== '') {
                    $patch['name'] = trim((string) $in['name']);
                }
                if (array_key_exists('url_pattern', $in)) {
                    $p = trim((string) $in['url_pattern']);
                    $patch['url_pattern'] = $p !== '' ? $p : null;
                }
                return ['collection' => self::shapeCollection(Collections::update($sid, (string) ($in['slug'] ?? ''), $patch))];

            case 'collection_sync_fields':
                return ['collection' => self::shapeCollection(Collections::syncFields($sid, (string) ($in['slug'] ?? ''), (array) ($in['fields'] ?? [])))];

            case 'entries_list':
                $col = Collections::get($sid, (string) ($in['collection'] ?? ''));
                $page = max(1, (int) ($in['page'] ?? 1));
                $per = min(100, max(1, (int) ($in['per'] ?? 20)));
                $res = Entries::adminList($sid, $col, $page, $per, (string) ($in['q'] ?? ''));
                $res['list'] = array_map(static fn(array $e): array => [
                    'id' => $e['id'],
                    'slug' => $e['slug'],
                    'status' => $e['status'],
                    'title' => $e['title'] ?? null,
                    'updated_at' => $e['updated_at'] ?? null,
                ], $res['list'] ?? []);
                return $res;

            case 'entry_get':
                $e = Entries::get($sid, (string) ($in['id'] ?? ''));
                if ($e === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                return ['entry' => $e];

            case 'entry_create':
                $col = Collections::get($sid, (string) ($in['collection'] ?? ''));
                $status = !empty($in['publish']) ? 'published' : 'draft';
                $e = Entries::create($sid, $col, (array) ($in['data'] ?? []), $status);
                return ['entry' => $e];

            case 'entry_update':
                $id = (string) ($in['id'] ?? '');
                $e = Entries::get($sid, $id);
                if ($e === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                $col = Collections::get($sid, (string) $e['collection_id']);
                $rev = isset($in['rev']) ? (int) $in['rev'] : null;
                return ['entry' => Entries::update($sid, $col, $id, (array) ($in['data'] ?? []), $rev)];

            case 'entry_publish':
                return ['entry' => Entries::publish($sid, (string) ($in['id'] ?? ''))];

            case 'entry_unpublish':
                return ['entry' => Entries::unpublish($sid, (string) ($in['id'] ?? ''))];

            case 'entry_delete':
                Entries::trash($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            case 'home_get':
                $h = Home::get($sid);
                return $h === null
                    ? ['home' => null]
                    : ['home' => ['collection' => $h['collection']['slug'] ?? null, 'entry_id' => (string) ($h['entry']['id'] ?? '')]];

            case 'home_set':
                Home::set($sid, (string) ($in['entry_id'] ?? ''));
                return ['ok' => true, 'home_entry_id' => Home::currentEntryId($sid)];

            case 'home_clear':
                Home::clear($sid);
                return ['ok' => true];

            case 'template_list':
                $active = Templates::active($sid);
                return [
                    'active' => (string) $active['key'],
                    'slots' => Templates::SLOTS,
                    'templates' => array_map([self::class, 'shapeTemplate'], Templates::all($sid)),
                ];

            case 'template_get':
                $tpl = null;
                if (trim((string) ($in['id'] ?? '')) !== '') {
                    $tpl = Templates::find($sid, (string) $in['id']);
                } elseif (trim((string) ($in['key'] ?? '')) !== '') {
                    $tpl = Templates::find($sid, (string) $in['key']);
                }
                if ($tpl === null) {
                    throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
                }
                return ['template' => self::shapeTemplate($tpl)];

            case 'template_create':
                $tpl = Templates::create(
                    $sid,
                    (string) ($in['name'] ?? ''),
                    is_array($in['tokens'] ?? null) ? $in['tokens'] : [],
                    (string) ($in['css'] ?? ''),
                    (string) ($in['body'] ?? ''),
                    (string) ($in['layout'] ?? 'default')
                );
                if (!empty($in['apply'])) {
                    Templates::apply($sid, (string) ($tpl['id'] ?? ''));
                }
                return ['template' => self::shapeTemplate($tpl)];

            case 'template_update':
                $id = (string) ($in['id'] ?? '');
                $patch = [];
                if (array_key_exists('name', $in)) {
                    $patch['name'] = (string) $in['name'];
                }
                if (array_key_exists('tokens', $in)) {
                    $patch['tokens'] = is_array($in['tokens']) ? $in['tokens'] : [];
                }
                if (array_key_exists('css', $in)) {
                    $patch['css'] = (string) $in['css'];
                }
                if (array_key_exists('body', $in)) {
                    $patch['body'] = (string) $in['body'];
                }
                if (array_key_exists('layout', $in)) {
                    $patch['layout'] = (string) $in['layout'];
                }
                $tpl = Templates::update($sid, $id, $patch);
                if (!empty($in['apply'])) {
                    Templates::apply($sid, $id);
                }
                return ['template' => self::shapeTemplate($tpl)];

            case 'template_apply':
                $tpl = Templates::apply($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true, 'active' => (string) $tpl['key'], 'name' => (string) $tpl['name']];

            case 'template_delete':
                Templates::remove($sid, (string) ($in['id'] ?? ''));
                $active = Templates::active($sid);
                return ['ok' => true, 'active' => (string) $active['key']];

            /* ---- 受众条件组（souls） ---- */

            case 'souls_list':
                $out = [];
                foreach (Souls::listOf($sid) as $s) {
                    $usage = Souls::usageOf($sid, (string) $s['id']);
                    $out[] = [
                        'id' => (string) $s['id'],
                        'audience_group_id' => (string) $s['id'],
                        'name' => (string) $s['name'],
                        'status' => (string) $s['status'],
                        'note' => (string) ($s['note'] ?? ''),
                        'conditions' => json_decode((string) ($s['conditions_json'] ?? '{}'), true),
                        'summary' => Souls::summary($s),
                        'used_by' => count($usage),
                    ];
                }
                return ['souls' => $out];

            case 'soul_get':
                $s = Souls::get($sid, self::argStr($in, 'id', ['audience_group_id', 'audience_id', 'soul_id'], '受众条件组 '));
                if ($s === null) {
                    throw new HttpError('受众不存在', 404);
                }
                $usage = Souls::usageOf($sid, (string) $s['id']);
                return [
                    'id' => (string) $s['id'],
                    'audience_group_id' => (string) $s['id'],
                    'name' => (string) $s['name'],
                    'status' => (string) $s['status'],
                    'note' => (string) ($s['note'] ?? ''),
                    'conditions' => json_decode((string) ($s['conditions_json'] ?? '{}'), true),
                    'summary' => Souls::summary($s),
                    'used_by' => array_map(static fn(array $v): array => [
                        'variant_id' => (string) $v['id'],
                        'name' => (string) $v['name'],
                        'target' => (string) $v['target'],
                        'status' => (string) $v['status'],
                    ], $usage),
                ];

            case 'soul_create':
                $s = Souls::create($sid, [
                    'name' => (string) ($in['name'] ?? ''),
                    'conditions_json' => $in['conditions'] ?? ['all' => []],
                    'note' => (string) ($in['note'] ?? ''),
                    'status' => (string) ($in['status'] ?? 'active'),
                ]);
                return ['ok' => true, 'soul' => [
                    'id' => (string) $s['id'],
                    'audience_group_id' => (string) $s['id'],
                    'name' => (string) $s['name'],
                    'status' => (string) $s['status'],
                    'summary' => Souls::summary($s),
                ]];

            case 'soul_update':
                $data = [];
                if (isset($in['name'])) { $data['name'] = (string) $in['name']; }
                if (isset($in['conditions'])) { $data['conditions_json'] = $in['conditions']; }
                if (isset($in['note'])) { $data['note'] = (string) $in['note']; }
                if (isset($in['status'])) { $data['status'] = (string) $in['status']; }
                $s = Souls::update($sid, self::argStr($in, 'id', ['audience_group_id', 'audience_id', 'soul_id'], '受众条件组 '), $data);
                return ['ok' => true, 'soul' => [
                    'id' => (string) $s['id'],
                    'audience_group_id' => (string) $s['id'],
                    'name' => (string) $s['name'],
                    'status' => (string) $s['status'],
                    'summary' => Souls::summary($s),
                ]];

            case 'soul_toggle':
                $s = Souls::toggle($sid, self::argStr($in, 'id', ['audience_group_id', 'audience_id', 'soul_id'], '受众条件组 '));
                return ['ok' => true, 'status' => (string) $s['status']];

            case 'soul_delete':
                Souls::remove($sid, self::argStr($in, 'id', ['audience_group_id', 'audience_id', 'soul_id'], '受众条件组 '));
                return ['ok' => true];

            /* ---- 变体（variants） ---- */

            case 'variants_list':
                $entryId = isset($in['entry_id']) ? (string) $in['entry_id'] : null;
                $target = isset($in['target']) ? (string) $in['target'] : null;
                $out = [];
                foreach (Variants::listOf($sid, $entryId, $target) as $v) {
                    $out[] = [
                        'id' => (string) $v['id'],
                        'name' => (string) $v['name'],
                        'target' => (string) $v['target'],
                        'target_ref' => $v['target_ref'] ?? null,
                        'status' => (string) $v['status'],
                        'priority' => (int) $v['priority'],
                        'is_fallback' => (int) $v['is_fallback'] === 1,
                        'soul_id' => $v['soul_id'] ?? null,
                        'audience_group_id' => $v['soul_id'] ?? null,
                        'hit_count' => (int) $v['hit_count'],
                        'conditions' => json_decode((string) ($v['conditions_json'] ?? '{}'), true),
                        'payload' => json_decode((string) ($v['payload_json'] ?? '{}'), true),
                    ];
                }
                return ['variants' => $out];

            case 'variant_get':
                $v = Variants::get($sid, (string) ($in['id'] ?? ''));
                if ($v === null) {
                    throw new HttpError('变体不存在', 404);
                }
                return [
                    'id' => (string) $v['id'],
                    'name' => (string) $v['name'],
                    'entry_id' => $v['entry_id'] ?? null,
                    'target' => (string) $v['target'],
                    'target_ref' => $v['target_ref'] ?? null,
                    'status' => (string) $v['status'],
                    'priority' => (int) $v['priority'],
                    'is_fallback' => (int) $v['is_fallback'] === 1,
                    'soul_id' => $v['soul_id'] ?? null,
                    'audience_group_id' => $v['soul_id'] ?? null,
                    'hit_count' => (int) $v['hit_count'],
                    'conditions' => json_decode((string) ($v['conditions_json'] ?? '{}'), true),
                    'payload' => json_decode((string) ($v['payload_json'] ?? '{}'), true),
                ];

            case 'variant_create':
                $data = [
                    'name' => (string) ($in['name'] ?? ''),
                    'target' => (string) ($in['target'] ?? 'entry'),
                    'entry_id' => $in['entry_id'] ?? null,
                    'target_ref' => $in['target_ref'] ?? null,
                    'soul_id' => self::arg($in, 'soul_id', ['audience_group_id', 'audience_id']),
                    'conditions_json' => $in['conditions'] ?? ['all' => []],
                    'payload_json' => $in['payload'] ?? new stdClass(),
                    'priority' => (int) ($in['priority'] ?? 100),
                    'status' => (string) ($in['status'] ?? 'draft'),
                    'is_fallback' => !empty($in['is_fallback']) ? 1 : 0,
                ];
                $v = Variants::create($sid, $data);
                return ['ok' => true, 'variant' => [
                    'id' => (string) $v['id'],
                    'name' => (string) $v['name'],
                    'target' => (string) $v['target'],
                    'status' => (string) $v['status'],
                    'soul_id' => $v['soul_id'] ?? null,
                ]];

            case 'variant_update':
                $data = [];
                if (isset($in['name'])) { $data['name'] = (string) $in['name']; }
                if (isset($in['conditions'])) { $data['conditions_json'] = $in['conditions']; }
                if (isset($in['payload'])) { $data['payload_json'] = $in['payload']; }
                if (isset($in['priority'])) { $data['priority'] = (int) $in['priority']; }
                if (isset($in['status'])) { $data['status'] = (string) $in['status']; }
                $hasSoulIn = array_key_exists('soul_id', $in) || array_key_exists('audience_group_id', $in) || array_key_exists('audience_id', $in);
                $soulIn = self::arg($in, 'soul_id', ['audience_group_id', 'audience_id']);
                if ($hasSoulIn) { $data['soul_id'] = $soulIn !== null ? (string) $soulIn : ''; }
                $v = Variants::update($sid, (string) ($in['id'] ?? ''), $data);
                return ['ok' => true, 'variant' => [
                    'id' => (string) $v['id'],
                    'name' => (string) $v['name'],
                    'status' => (string) $v['status'],
                ]];

            case 'variant_toggle':
                $cur = Variants::get($sid, (string) ($in['id'] ?? ''));
                if ($cur === null) {
                    throw new HttpError('变体不存在', 404);
                }
                $next = (string) $cur['status'] === 'active' ? 'paused' : 'active';
                $v = Variants::update($sid, (string) $cur['id'], ['status' => $next]);
                return ['ok' => true, 'status' => (string) $v['status']];

            case 'variant_delete':
                Variants::remove($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            /* ---- 通知中心 ---- */

            case 'notify_channels_list':
                return ['channels' => Notifications::listChannels($sid, true)];

            case 'notify_channel_create':
                $ch = Notifications::createChannel($sid, [
                    'kind' => (string) ($in['kind'] ?? ''),
                    'name' => (string) ($in['name'] ?? ''),
                    'config' => is_array($in['config'] ?? null) ? $in['config'] : [],
                    'events' => (array) ($in['events'] ?? ['contact.submitted']),
                    'enabled' => $in['enabled'] ?? true,
                ]);
                return ['ok' => true, 'channel' => $ch];

            case 'notify_channel_update':
                $data = [];
                if (array_key_exists('name', $in)) {
                    $data['name'] = (string) $in['name'];
                }
                if (array_key_exists('config', $in) && is_array($in['config'])) {
                    $data['config'] = $in['config'];
                }
                if (array_key_exists('events', $in) && is_array($in['events'])) {
                    $data['events'] = $in['events'];
                }
                if (array_key_exists('enabled', $in)) {
                    $data['enabled'] = $in['enabled'];
                }
                return ['ok' => true, 'channel' => Notifications::updateChannel($sid, (string) ($in['id'] ?? ''), $data)];

            case 'notify_channel_delete':
                Notifications::deleteChannel($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            case 'notify_channel_test':
                return Notifications::testChannel($sid, (string) ($in['id'] ?? ''));

            case 'notify_smtp_get':
                return ['smtp' => Notifications::smtpMasked(), 'ready' => Notifications::smtpReady()];

            case 'notify_smtp_set':
                Notifications::setSmtp($in);
                return ['ok' => true, 'smtp' => Notifications::smtpMasked(), 'ready' => Notifications::smtpReady()];

            case 'notify_deliveries_list':
                return ['deliveries' => Notifications::deliveries(
                    $sid,
                    (int) ($in['limit'] ?? 50),
                    isset($in['status']) ? (string) $in['status'] : null
                )];

            case 'notify_delivery_retry':
                return Notifications::retryDelivery($sid, (string) ($in['id'] ?? ''));

            case 'contact_messages_list':
                return ['messages' => Contact::messages($sid, (int) ($in['limit'] ?? 50))];

            case 'contact_message_update':
                Contact::updateStatus($sid, (string) ($in['id'] ?? ''), (string) ($in['status'] ?? 'read'));
                return ['ok' => true];

            case 'contact_message_delete':
                Contact::delete($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            /* ---- Elementor 编辑器体系 ---- */

            case 'media_list':
                $res = Media::listOf($sid, max(1, (int) ($in['page'] ?? 1)), min(100, max(1, (int) ($in['per'] ?? 24))), isset($in['locale']) && trim((string) $in['locale']) !== '' ? trim((string) $in['locale']) : null);
                $out = [];
                foreach ((array) ($res['items'] ?? []) as $m) {
                    $out[] = self::shapeMedia($m);
                }
                return ['total' => (int) ($res['total'] ?? count($out)), 'page' => (int) ($res['page'] ?? 1), 'media' => $out];

            case 'media_upload':
                $filename = trim((string) ($in['filename'] ?? ''));
                if ($filename === '') {
                    throw new HttpError('缺少 filename', 422, 'VALIDATION');
                }
                $mime = isset($in['mime']) && trim((string) $in['mime']) !== '' ? trim((string) $in['mime']) : null;
                $content = '';
                if (isset($in['url']) && trim((string) $in['url']) !== '') {
                    $url = trim((string) $in['url']);
                    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                        throw new HttpError('url 必须是 http(s) 地址', 422, 'VALIDATION');
                    }
                    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
                    $body = @file_get_contents($url, false, $ctx);
                    if ($body === false) {
                        throw new HttpError('远程媒体下载失败', 502, 'REMOTE_FETCH_FAILED');
                    }
                    $content = (string) $body;
                } elseif (isset($in['content']) && trim((string) $in['content']) !== '') {
                    $content = !empty($in['content_base64']) ? base64_decode((string) $in['content'], true) : (string) $in['content'];
                    if ($content === false) {
                        throw new HttpError('content base64 解码失败', 422, 'VALIDATION');
                    }
                } else {
                    throw new HttpError('缺少 url 或 content', 422, 'VALIDATION');
                }
                if (strlen($content) > 100 * 1024 * 1024) {
                    throw new HttpError('媒体内容不能超过 100MB', 413, 'UPLOAD_TOO_LARGE');
                }
                $locale = isset($in['locale']) && trim((string) $in['locale']) !== '' ? trim((string) $in['locale']) : null;
                $m = self::storeMediaContent($sid, $filename, $content, $mime, $locale);
                $m = $m['media'] ?? $m;
                return ['ok' => true, 'reused' => (bool) ($m['reused'] ?? false), 'media' => self::shapeMedia($m)];

            case 'media_trash':
                Media::trash($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            case 'shop_products_list':
                $onlyEnabled = !empty($in['enabled_only']);
                $q = trim((string) ($in['q'] ?? ''));
                $rows = Shop::list($sid, false, $onlyEnabled, '', [
                    'tag' => trim((string) ($in['tag'] ?? '')),
                    'vendor' => trim((string) ($in['vendor'] ?? '')),
                    'type' => trim((string) ($in['type'] ?? '')),
                    'q' => $q,
                    'sort' => trim((string) ($in['sort'] ?? '')),
                    'min_price_cents' => trim((string) ($in['min_price_cents'] ?? '')),
                    'max_price_cents' => trim((string) ($in['max_price_cents'] ?? '')),
                ]);
                return ['count' => count($rows), 'products' => array_map(static fn(array $p): array => [
                    'id' => (string) $p['id'],
                    'slug' => (string) $p['slug'],
                    'name' => (string) $p['name'],
                    'summary' => (string) ($p['summary'] ?? ''),
                    'price_cents' => (int) $p['price_cents'],
                    'currency' => (string) ($p['currency'] ?? 'CNY'),
                    'sku' => (string) ($p['sku'] ?? ''),
                    'stock' => (int) $p['stock'],
                    'enabled' => (bool) $p['enabled'],
                    'attrs' => json_decode((string) ($p['attrs_json'] ?? '{}'), true) ?: [],
                    'images' => Shop::images($p),
                    'category_id' => (string) ($p['category_id'] ?? ''),
                    'product_type' => (string) ($p['product_type'] ?? ''),
                    'tags' => Shop::tags($p),
                    'vendor' => (string) ($p['vendor'] ?? ''),
                ], $rows)];

            case 'shop_product_get':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少商品 ID/slug', 422, 'VALIDATION');
                }
                $p = Shop::get($sid, $key) ?: Shop::bySlug($sid, $key, false);
                if (!$p) {
                    throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
                }
                return ['product' => self::shapeShopProduct($p)];

            case 'shop_product_create':
                $in['enabled'] = array_key_exists('enabled', $in) ? $in['enabled'] : true;
                if (array_key_exists('category', $in) && !array_key_exists('category_id', $in)) {
                    $in['category_id'] = (string) $in['category'];
                }
                $p = Shop::create($sid, $in);
                Audit::log('shop.product.mcp_create', $sid, 'shop_product', (string) $p['id'], ['name' => (string) $p['name'], 'slug' => (string) $p['slug']]);
                return ['ok' => true, 'product' => self::shapeShopProduct($p)];

            case 'shop_product_update':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少商品 ID', 422, 'VALIDATION');
                }
                $patch = [];
                foreach (['name', 'summary', 'body_html', 'price_cents', 'currency', 'sku', 'stock', 'weight_g', 'sort_order', 'product_type', 'vendor', 'low_stock_threshold', 'meta_title', 'meta_description'] as $k) {
                    if (array_key_exists($k, $in)) {
                        $patch[$k] = (string) $in[$k];
                    }
                }
                if (array_key_exists('allow_backorder', $in)) {
                    $patch['allow_backorder'] = !empty($in['allow_backorder']);
                }
                if (array_key_exists('related', $in)) {
                    $patch['related'] = is_array($in['related']) ? $in['related'] : (string) $in['related'];
                }
                if (array_key_exists('tags', $in)) {
                    $patch['tags'] = is_array($in['tags']) ? $in['tags'] : (string) $in['tags'];
                }
                if (array_key_exists('attrs', $in) && is_array($in['attrs'])) {
                    $patch['attrs'] = $in['attrs'];
                }
                if (array_key_exists('images', $in)) {
                    $patch['images'] = is_array($in['images']) ? $in['images'] : [];
                }
                if (array_key_exists('options', $in) && is_array($in['options'])) {
                    $patch['options'] = $in['options'];
                }
                if (array_key_exists('variants', $in) && is_array($in['variants'])) {
                    $patch['variants'] = $in['variants'];
                }
                if (array_key_exists('translations', $in) && is_array($in['translations'])) {
                    $patch['translations'] = $in['translations'];
                }
                if (array_key_exists('category', $in) && !array_key_exists('category_id', $in)) {
                    $patch['category_id'] = (string) $in['category'];
                }
                if (array_key_exists('category_id', $in)) {
                    $patch['category_id'] = (string) $in['category_id'];
                }
                if (array_key_exists('enabled', $in)) {
                    $patch['enabled'] = !empty($in['enabled']);
                }
                $p = Shop::update($sid, $id, $patch);
                Audit::log('shop.product.mcp_update', $sid, 'shop_product', $id, ['fields' => array_keys($patch)]);
                return ['ok' => true, 'product' => self::shapeShopProduct($p)];

            case 'shop_product_toggle':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少商品 ID', 422, 'VALIDATION');
                }
                $p = Shop::toggle($sid, $id);
                Audit::log('shop.product.mcp_toggle', $sid, 'shop_product', $id, ['enabled' => (bool) $p['enabled']]);
                return ['ok' => true, 'product' => self::shapeShopProduct($p)];

            case 'shop_product_delete':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少商品 ID', 422, 'VALIDATION');
                }
                Shop::delete($sid, $id);
                Audit::log('shop.product.mcp_delete', $sid, 'shop_product', $id);
                return ['ok' => true];

            case 'shop_inventory_adjust':
                $pid = trim((string) ($in['product_id'] ?? ''));
                if ($pid === '') {
                    throw new HttpError('缺少商品 ID', 422, 'VALIDATION');
                }
                $res = Shop::adjustStock($sid, $pid, (int) ($in['delta'] ?? 0), (string) ($in['reason'] ?? ''), '', (string) ($in['variant_id'] ?? ''));
                Audit::log('shop.inventory.mcp_adjust', $sid, 'shop_product', $pid, ['delta' => (int) ($in['delta'] ?? 0)]);
                return ['ok' => true, 'stock_after' => $res['stock_after'], 'target' => $res['target'], 'log' => $res['log']];

            case 'shop_categories_list':
                $rows = Shop::categoryFlat($sid, false);
                return ['count' => count($rows), 'categories' => array_map([self::class, 'shapeShopCategory'], $rows)];

            case 'shop_category_create':
                $in['enabled'] = array_key_exists('enabled', $in) ? $in['enabled'] : true;
                $c = Shop::createCategory($sid, $in);
                Audit::log('shop.category.mcp_create', $sid, 'shop_category', (string) $c['id'], ['name' => (string) $c['name'], 'slug' => (string) $c['slug']]);
                return ['ok' => true, 'category' => self::shapeShopCategory($c)];

            case 'shop_category_update':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少分类 ID/slug', 422, 'VALIDATION');
                }
                $cat = Shop::category($sid, $key);
                if (!$cat) {
                    throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
                }
                $patch = [];
                foreach (['name', 'slug', 'parent_id', 'description', 'sort_order'] as $k) {
                    if (array_key_exists($k, $in)) {
                        $patch[$k] = (string) $in[$k];
                    }
                }
                if (array_key_exists('enabled', $in)) {
                    $patch['enabled'] = !empty($in['enabled']);
                }
                $c = Shop::updateCategory($sid, (string) $cat['id'], $patch);
                Audit::log('shop.category.mcp_update', $sid, 'shop_category', (string) $c['id'], ['fields' => array_keys($patch)]);
                return ['ok' => true, 'category' => self::shapeShopCategory($c)];

            case 'shop_category_toggle':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少分类 ID/slug', 422, 'VALIDATION');
                }
                $cat = Shop::category($sid, $key);
                if (!$cat) {
                    throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
                }
                $c = Shop::toggleCategory($sid, (string) $cat['id']);
                Audit::log('shop.category.mcp_toggle', $sid, 'shop_category', (string) $c['id'], ['enabled' => (bool) $c['enabled']]);
                return ['ok' => true, 'category' => self::shapeShopCategory($c)];

            case 'shop_category_delete':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少分类 ID/slug', 422, 'VALIDATION');
                }
                $cat = Shop::category($sid, $key);
                if (!$cat) {
                    throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
                }
                Shop::deleteCategory($sid, (string) $cat['id']);
                Audit::log('shop.category.mcp_delete', $sid, 'shop_category', (string) $cat['id']);
                return ['ok' => true];

            case 'shop_shipping_zones_list':
                $rows = Shop::shippingZones($sid, false);
                return ['count' => count($rows), 'zones' => array_map([self::class, 'shapeShopShippingZone'], $rows)];

            case 'shop_shipping_zone_create':
                $in['enabled'] = array_key_exists('enabled', $in) ? $in['enabled'] : true;
                $z = Shop::createShippingZone($sid, $in);
                Audit::log('shop.shipping_zone.mcp_create', $sid, 'shop_shipping_zone', (string) $z['id'], ['name' => (string) $z['name']]);
                return ['ok' => true, 'zone' => self::shapeShopShippingZone($z)];

            case 'shop_shipping_zone_update':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少分区 ID', 422, 'VALIDATION');
                }
                $patch = [];
                foreach (['name', 'cities', 'mode', 'flat_cents', 'per_item_cents', 'per_kg_cents', 'free_threshold_cents', 'sort_order'] as $k) {
                    if (array_key_exists($k, $in)) {
                        $patch[$k] = (string) $in[$k];
                    }
                }
                if (array_key_exists('enabled', $in)) {
                    $patch['enabled'] = !empty($in['enabled']);
                }
                $z = Shop::updateShippingZone($sid, $id, $patch);
                Audit::log('shop.shipping_zone.mcp_update', $sid, 'shop_shipping_zone', $id, ['fields' => array_keys($patch)]);
                return ['ok' => true, 'zone' => self::shapeShopShippingZone($z)];

            case 'shop_shipping_zone_toggle':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少分区 ID', 422, 'VALIDATION');
                }
                $z = Shop::toggleShippingZone($sid, $id);
                Audit::log('shop.shipping_zone.mcp_toggle', $sid, 'shop_shipping_zone', $id, ['enabled' => (bool) $z['enabled']]);
                return ['ok' => true, 'zone' => self::shapeShopShippingZone($z)];

            case 'shop_shipping_zone_delete':
                $id = trim((string) ($in['id'] ?? ''));
                if ($id === '') {
                    throw new HttpError('缺少分区 ID', 422, 'VALIDATION');
                }
                Shop::deleteShippingZone($sid, $id);
                Audit::log('shop.shipping_zone.mcp_delete', $sid, 'shop_shipping_zone', $id);
                return ['ok' => true];

            case 'shop_coupons_list':
                $rows = Shop::coupons($sid);
                return ['count' => count($rows), 'coupons' => array_map([self::class, 'shapeShopCoupon'], $rows)];

            case 'shop_coupon_create':
                $c = Shop::createCoupon($sid, $in);
                Audit::log('shop.coupon.mcp_create', $sid, 'shop_coupon', (string) $c['id'], ['code' => (string) $c['code'], 'type' => (string) $c['type']]);
                return ['ok' => true, 'coupon' => self::shapeShopCoupon($c)];

            case 'shop_coupon_update':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少优惠券 ID/code', 422, 'VALIDATION');
                }
                $c = Shop::updateCoupon($sid, $key, $in);
                Audit::log('shop.coupon.mcp_update', $sid, 'shop_coupon', (string) $c['id'], ['fields' => array_keys($in)]);
                return ['ok' => true, 'coupon' => self::shapeShopCoupon($c)];

            case 'shop_coupon_toggle':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少优惠券 ID/code', 422, 'VALIDATION');
                }
                $c = Shop::toggleCoupon($sid, $key);
                Audit::log('shop.coupon.mcp_toggle', $sid, 'shop_coupon', (string) $c['id'], ['enabled' => (bool) $c['enabled']]);
                return ['ok' => true, 'coupon' => self::shapeShopCoupon($c)];

            case 'shop_coupon_delete':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少优惠券 ID/code', 422, 'VALIDATION');
                }
                Shop::deleteCoupon($sid, $key);
                Audit::log('shop.coupon.mcp_delete', $sid, 'shop_coupon', $key);
                return ['ok' => true];

            case 'shop_orders_list':
                $status = trim((string) ($in['status'] ?? ''));
                $allowed = ['pending', 'paid', 'shipped', 'cancelled', 'refunded'];
                if ($status !== '' && !in_array($status, $allowed, true)) {
                    throw new HttpError('status 需为 pending/paid/shipped/cancelled/refunded', 422, 'VALIDATION');
                }
                $limit = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 50;
                $orders = Shop::orders($sid, $status, $limit);
                return ['count' => count($orders), 'orders' => array_map([self::class, 'shapeShopOrder'], $orders)];

            case 'shop_order_get':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少订单 ID/order_no', 422, 'VALIDATION');
                }
                $o = Shop::order($sid, $key);
                if (!$o) {
                    throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
                }
                return ['order' => self::shapeShopOrder($o)];

            case 'shop_abandoned_list':
                $mA = max(0, isset($in['min_age_minutes']) ? (int) $in['min_age_minutes'] : 0);
                $mq = trim((string) ($in['q'] ?? ''));
                $mlim = isset($in['limit']) ? max(1, min(500, (int) $in['limit'])) : 50;
                $abandoned = Shop::abandonedCarts($sid, $mA, $mlim, $mq);
                return [
                    'count' => count($abandoned),
                    'carts' => array_map(static fn(array $a): array => [
                        'cart_id' => $a['id'],
                        'count' => (int) $a['count'],
                        'total_cents' => (int) $a['total_cents'],
                        'currency' => (string) $a['currency'],
                        'buyer_email' => (string) $a['buyer_email'],
                        'created_at' => (string) $a['created_at'],
                        'updated_at' => (string) $a['updated_at'],
                        'reminder_status' => (string) $a['reminder_status'],
                        'lines' => array_map(static fn(array $l): array => [
                            'product_id' => (string) $l['product_id'],
                            'name' => (string) ($l['name'] ?? ''),
                            'qty' => (int) $l['qty'],
                            'line_total_cents' => (int) $l['line_total_cents'],
                        ], $a['lines']),
                    ], $abandoned),
                ];

            case 'shop_abandoned_remind':
                $cartId = trim((string) ($in['cart_id'] ?? ''));
                if ($cartId === '') {
                    throw new HttpError('缺少 cart_id', 422, 'VALIDATION');
                }
                $remEmail = trim((string) ($in['email'] ?? ''));
                $res = Shop::remindAbandonedCart($sid, $cartId, $remEmail !== '' ? $remEmail : null);
                Audit::log('shop.cart.mcp_abandoned_remind', $sid, 'shop_cart', $cartId, ['email' => $remEmail, 'sent' => $res['sent']]);
                return ['ok' => $res['ok'], 'sent' => $res['sent'], 'error' => (string) ($res['error'] ?? '')];

            case 'shop_order_set_status':
                $key = trim((string) ($in['id'] ?? ''));
                $to = trim((string) ($in['to'] ?? ''));
                if ($key === '' || $to === '') {
                    throw new HttpError('缺少订单 ID 或目标状态', 422, 'VALIDATION');
                }
                $o = Shop::setOrderStatus($sid, $key, $to, (string) ($in['ref'] ?? ''));
                Audit::log('shop.order.mcp_status', $sid, 'shop_order', (string) $o['id'], ['to' => $to, 'ref' => (string) ($in['ref'] ?? '')]);
                return ['ok' => true, 'order' => self::shapeShopOrder($o)];

            case 'shop_order_refund':
                $key = trim((string) ($in['id'] ?? ''));
                if ($key === '') {
                    throw new HttpError('缺少订单 ID/订单号', 422, 'VALIDATION');
                }
                $amount = (int) ($in['amount_cents'] ?? 0);
                $rf = Shop::createRefund($sid, $key, $amount, (string) ($in['reason'] ?? ''), !empty($in['restock']));
                Audit::log('shop.order.mcp_refund', $sid, 'shop_order', $key, ['amount_cents' => $amount, 'restock' => !empty($in['restock'])]);
                $o = Shop::order($sid, $key);
                return [
                    'ok' => true,
                    'refund' => [
                        'id' => (string) $rf['id'],
                        'amount_cents' => (int) $rf['amount_cents'],
                        'reason' => (string) $rf['reason'],
                        'restock' => (bool) $rf['restock'],
                        'created_at' => (string) $rf['created_at'],
                    ],
                    'order' => $o ? self::shapeShopOrder($o) : null,
                ];

            case 'shop_checkout':
                $cartId = trim((string) ($in['cart_id'] ?? ''));
                $o = Shop::apiCheckout($sid, $cartId, $in);
                Audit::log('shop.checkout.mcp', $sid, 'shop_order', (string) $o['id'], ['order_no' => $o['order_no'] ?? null, 'total_cents' => $o['total_cents'] ?? 0]);
                return ['ok' => true, 'order' => self::shapeShopOrder($o)];

            case 'shop_cart_add':
                $cartId = trim((string) ($in['cart_id'] ?? ''));
                $pid = trim((string) ($in['product_id'] ?? ''));
                if ($pid === '') {
                    throw new HttpError('缺少 product_id', 422, 'VALIDATION');
                }
                $qty = isset($in['qty']) ? (int) $in['qty'] : 1;
                $cart = Shop::apiCartAdd($sid, $cartId, $pid, $qty, (string) ($in['variant_id'] ?? ''));
                return [
                    'ok' => true,
                    'cart' => [
                        'cart_id' => (string) ($cart['id'] ?? ''),
                        'count' => (int) ($cart['count'] ?? 0),
                        'total_cents' => (int) ($cart['total_cents'] ?? 0),
                        'currency' => (string) ($cart['currency'] ?? 'CNY'),
                        'lines' => $cart['lines'] ?? [],
                    ],
                ];

            case 'shop_gift_card_create':
                $amountCents = max(0, Shop::yuanToCents((string) ($in['amount_yuan'] ?? '0')));
                if ($amountCents <= 0) {
                    throw new HttpError('礼品卡面值必须 >0', 422, 'VALIDATION');
                }
                $count = isset($in['count']) ? max(1, min(500, (int) $in['count'])) : 1;
                $cards = Shop::createGiftCards($sid, $amountCents, $count, $in);
                Audit::log('shop.giftcard.mcp_create', $sid, 'shop_gift_card', null, ['count' => count($cards), 'amount_cents' => $amountCents]);
                return ['ok' => true, 'count' => count($cards), 'cards' => array_map(static fn(array $c): array => [
                    'id' => (string) $c['id'],
                    'code' => (string) $c['code'],
                    'balance_cents' => (int) $c['balance_cents'],
                ], $cards)];

            case 'shop_gift_cards_list':
                $gStatus = trim((string) ($in['status'] ?? ''));
                $gRows = Shop::giftCards($sid, $gStatus);
                return ['count' => count($gRows), 'cards' => array_map(static fn(array $c): array => [
                    'id' => (string) $c['id'],
                    'code' => (string) $c['code'],
                    'balance_cents' => (int) $c['balance_cents'],
                    'initial_cents' => (int) $c['initial_cents'],
                    'status' => (string) $c['status'],
                    'owner_email' => (string) ($c['owner_email'] ?? ''),
                    'expires_at' => $c['expires_at'] !== null ? (string) $c['expires_at'] : null,
                    'created_at' => (string) ($c['created_at'] ?? ''),
                ], $gRows)];

            case 'shop_bundles_list':
                $bRows = Shop::bundles($sid);
                return ['count' => count($bRows), 'bundles' => array_map([self::class, 'shapeShopBundle'], $bRows)];

            case 'shop_bundle_create':
                $in['bundle_price_cents'] = max(0, Shop::yuanToCents((string) ($in['bundle_price_yuan'] ?? '0')));
                $in['discount_cents'] = max(0, Shop::yuanToCents((string) ($in['discount_yuan'] ?? '0')));
                $b = Shop::createBundle($sid, $in);
                Audit::log('shop.bundle.mcp_create', $sid, 'shop_bundle', (string) $b['id'], ['main' => (string) $b['main_product_id']]);
                return ['ok' => true, 'bundle' => self::shapeShopBundle($b)];

            case 'shop_bundle_delete':
                $bKey = trim((string) ($in['id'] ?? ''));
                if ($bKey === '') {
                    throw new HttpError('缺少捆绑 ID', 422, 'VALIDATION');
                }
                Shop::deleteBundle($sid, $bKey);
                Audit::log('shop.bundle.mcp_delete', $sid, 'shop_bundle', $bKey);
                return ['ok' => true];

            case 'shop_subscriptions_list':
                $sStatus = trim((string) ($in['status'] ?? ''));
                $sRows = Shop::subscriptions($sid, $sStatus);
                return ['count' => count($sRows), 'subscriptions' => array_map([self::class, 'shapeShopSubscription'], $sRows)];

            case 'shop_subscription_create':
                $in['amount_cents'] = isset($in['amount_yuan']) && (string) $in['amount_yuan'] !== ''
                    ? max(0, Shop::yuanToCents((string) $in['amount_yuan'])) : 0;
                $sub = Shop::createSubscription($sid, $in);
                Audit::log('shop.subscription.mcp_create', $sid, 'shop_subscription', (string) $sub['id'], ['interval' => (string) $sub['interval']]);
                return ['ok' => true, 'subscription' => self::shapeShopSubscription($sub)];

            case 'shop_subscription_set_status':
                $subKey = trim((string) ($in['id'] ?? ''));
                $subTo = trim((string) ($in['status'] ?? ''));
                if ($subKey === '' || $subTo === '') {
                    throw new HttpError('缺少订阅 ID 或目标状态', 422, 'VALIDATION');
                }
                $sub = Shop::setSubscriptionStatus($sid, $subKey, $subTo);
                Audit::log('shop.subscription.mcp_status', $sid, 'shop_subscription', (string) $sub['id'], ['to' => $subTo]);
                return ['ok' => true, 'subscription' => self::shapeShopSubscription($sub)];

            case 'shop_subscription_renew':
                $subKey = trim((string) ($in['id'] ?? ''));
                if ($subKey === '') {
                    throw new HttpError('缺少订阅 ID', 422, 'VALIDATION');
                }
                $ord = Shop::renewSubscription($sid, $subKey);
                Audit::log('shop.subscription.mcp_renew', $sid, 'shop_subscription', $subKey, ['order_no' => (string) ($ord['order_no'] ?? '')]);
                return ['ok' => true, 'order' => self::shapeShopOrder($ord)];

            case 'shop_digital_download':
                $dOrder = trim((string) ($in['order'] ?? ''));
                $dItem = trim((string) ($in['item'] ?? ''));
                if ($dOrder === '' || $dItem === '') {
                    throw new HttpError('缺少订单或订单行 ID', 422, 'VALIDATION');
                }
                // order 可能是订单号（SOx）或订单 id（ULID）：先解析出订单
                $dOrdRow = Shop::order($sid, $dOrder);
                if (!$dOrdRow) {
                    throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
                }
                $dOrderId = (string) $dOrdRow['id'];
                $dEmail = trim((string) ($in['email'] ?? ''));
                if ($dEmail === '') {
                    $dEmail = (string) ($dOrdRow['buyer_email'] ?? '');
                }
                $res = Shop::digitalDownload($sid, $dOrderId, $dItem, $dEmail);
                if (!$res || !$res['media']) {
                    throw new HttpError('数字下载不可用（订单/商品/次数或媒体不存在）', 404, 'SHOP_DOWNLOAD_INVALID');
                }
                $m = (array) $res['media'];
                return [
                    'ok' => true,
                    'order' => $dOrder,
                    'item' => $dItem,
                    'media_id' => (string) $m['id'],
                    'media_url' => '/media/' . rawurlencode((string) $m['id']) . '/file',
                    'filename' => (string) ($m['filename'] ?? ''),
                    'remaining' => (int) $res['remaining'],
                ];

            case 'shop_customers_list':
                $cq = trim((string) ($in['q'] ?? ''));
                $clim = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 50;
                $crows = Shop::customers($sid, $cq, $clim);
                return [
                    'count' => count($crows),
                    'customers' => array_map(static fn(array $cu): array => [
                        'id' => (string) $cu['id'],
                        'email' => (string) $cu['email'],
                        'name' => (string) ($cu['name'] ?? ''),
                        'phone' => (string) ($cu['phone'] ?? ''),
                        'status' => (string) ($cu['status'] ?? 'active'),
                        'created_at' => (string) ($cu['created_at'] ?? ''),
                    ], $crows),
                ];

            case 'shop_customer_addresses':
                $cuId = trim((string) ($in['customer_id'] ?? ''));
                if ($cuId === '') {
                    throw new HttpError('缺少 customer_id', 422, 'VALIDATION');
                }
                $addrs = Shop::addresses($sid, $cuId);
                return [
                    'customer_id' => $cuId,
                    'addresses' => array_map(static fn(array $a): array => [
                        'id' => (string) $a['id'],
                        'recipient' => (string) $a['recipient'],
                        'phone' => (string) $a['phone'],
                        'address' => (string) $a['address'],
                        'city' => (string) $a['city'],
                        'postcode' => (string) $a['postcode'],
                        'is_default' => (int) $a['is_default'] === 1,
                    ], $addrs),
                ];

            case 'shop_customer_orders':
                $cemail = strtolower(trim((string) ($in['email'] ?? '')));
                if ($cemail === '') {
                    throw new HttpError('缺少 email', 422, 'VALIDATION');
                }
                $clim2 = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 50;
                $corders = Shop::myOrders($sid, $cemail, $clim2);
                return [
                    'count' => count($corders),
                    'orders' => array_map([self::class, 'shapeShopOrder'], $corders),
                ];

            case 'shop_wishlist_list':
                $wlCid = trim((string) ($in['customer_id'] ?? ''));
                $wlEmail = strtolower(trim((string) ($in['email'] ?? '')));
                $wlLim = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 50;
                $witems = Shop::wishlistItems($sid, $wlCid, $wlEmail, $wlLim);
                return [
                    'count' => count($witems),
                    'items' => array_map(static fn(array $w): array => [
                        'wishlist_id' => (string) $w['wlist_id'],
                        'product_id' => (string) $w['product_id'],
                        'product_name' => (string) $w['product_name'],
                        'slug' => (string) ($w['slug'] ?? ''),
                        'price_cents' => (int) $w['price_cents'],
                        'currency' => (string) ($w['currency'] ?? 'CNY'),
                        'on_sale' => (bool) $w['on_sale'],
                        'in_stock' => (bool) $w['in_stock'],
                        'status' => (string) $w['wlist_status'],
                    ], $witems),
                ];

            case 'shop_wishlist_add':
                $wlPid = trim((string) ($in['product_id'] ?? ''));
                if ($wlPid === '') {
                    throw new HttpError('缺少 product_id', 422, 'VALIDATION');
                }
                $wlCid = trim((string) ($in['customer_id'] ?? ''));
                $wlEmail = strtolower(trim((string) ($in['email'] ?? '')));
                $entry = Shop::wishlistAdd($sid, $wlPid, $wlCid, $wlEmail);
                Audit::log('shop.wishlist.mcp_add', $sid, 'shop_wishlist', (string) $entry['id'], ['product_id' => $wlPid]);
                return ['ok' => true, 'entry' => [
                    'wishlist_id' => (string) $entry['id'],
                    'product_id' => (string) $entry['product_id'],
                    'status' => (string) $entry['status'],
                ]];

            case 'shop_wishlist_remove':
                $wlId = trim((string) ($in['wishlist_id'] ?? ''));
                if ($wlId === '') {
                    throw new HttpError('缺少 wishlist_id', 422, 'VALIDATION');
                }
                Shop::wishlistRemove($sid, $wlId);
                Audit::log('shop.wishlist.mcp_remove', $sid, 'shop_wishlist', $wlId, []);
                return ['ok' => true];

            case 'shop_settings_get':
                $s = Shop::settings($sid);
                return ['settings' => [
                    'enabled' => $s['enabled'] === '1',
                    'currency' => $s['currency'],
                    'shipping_mode' => $s['shipping_mode'],
                    'shipping_flat_cents' => (int) $s['shipping_flat_cents'],
                    'shipping_per_item_cents' => (int) $s['shipping_per_item_cents'],
                    'shipping_weight_per_kg_cents' => (int) ($s['shipping_weight_per_kg_cents'] ?? 0),
                    'free_threshold_cents' => (int) $s['free_threshold_cents'],
                    'notify_on_order' => $s['notify_on_order'] === '1',
                    'tax_enabled' => ($s['tax_enabled'] ?? '0') === '1',
                    'tax_rate' => (float) ($s['tax_rate'] ?? 0),
                    'tax_inclusive' => ($s['tax_inclusive'] ?? '0') === '1',
                    'payment_gateway' => (string) ($s['payment_gateway'] ?? 'manual'),
                    'shop_email_enabled' => ($s['shop_email_enabled'] ?? '1') === '1',
                    'abandoned_remind_enabled' => ($s['abandoned_remind_enabled'] ?? '1') === '1',
                    'wishlist_price_drop_enabled' => ($s['wishlist_price_drop_enabled'] ?? '1') === '1',
                    'stripe_configured' => trim((string) ($s['stripe_secret_key'] ?? '')) !== '',
                    'paypal_configured' => trim((string) ($s['paypal_client_id'] ?? '')) !== '' && trim((string) ($s['paypal_client_secret'] ?? '')) !== '',
                    'paypal_sandbox' => ($s['paypal_sandbox'] ?? '0') === '1',
                    'alipay_configured' => trim((string) ($s['alipay_app_id'] ?? '')) !== '' && trim((string) ($s['alipay_private_key'] ?? '')) !== '',
                    'wechat_configured' => trim((string) ($s['wechat_mch_id'] ?? '')) !== '' && trim((string) ($s['wechat_api_key'] ?? '')) !== '' && trim((string) ($s['wechat_app_id'] ?? '')) !== '',
                    'public_base_url' => (string) ($s['public_base_url'] ?? ''),
                    'market_currencies' => Shop::marketCurrencies($sid),
                    'fx_rates' => json_decode((string) ($s['fx_rates'] ?? ''), true) ?: [],
                ]];

            case 'shop_settings_set':
                $in2 = $in;
                if (array_key_exists('enabled', $in2)) {
                    Shop::setSetting($sid, 'enabled', !empty($in2['enabled']) ? '1' : '0');
                }
                if (array_key_exists('notify_on_order', $in2)) {
                    Shop::setSetting($sid, 'notify_on_order', !empty($in2['notify_on_order']) ? '1' : '0');
                }
                if (array_key_exists('currency', $in2) && trim((string) $in2['currency']) !== '') {
                    Shop::setSetting($sid, 'currency', strtoupper(trim((string) $in2['currency'])));
                }
                $modes = ['free', 'flat', 'per_item', 'threshold_free'];
                if (array_key_exists('shipping_mode', $in2) && in_array((string) $in2['shipping_mode'], $modes, true)) {
                    Shop::setSetting($sid, 'shipping_mode', (string) $in2['shipping_mode']);
                }
                foreach (['shipping_flat_yuan' => 'shipping_flat_cents', 'shipping_per_item_yuan' => 'shipping_per_item_cents', 'free_threshold_yuan' => 'free_threshold_cents', 'shipping_weight_per_kg_yuan' => 'shipping_weight_per_kg_cents'] as $yk => $sk) {
                    if (array_key_exists($yk, $in2)) {
                        Shop::setSetting($sid, $sk, (string) Shop::yuanToCents((string) $in2[$yk]));
                    }
                }
                if (array_key_exists('tax_enabled', $in2)) {
                    Shop::setSetting($sid, 'tax_enabled', !empty($in2['tax_enabled']) ? '1' : '0');
                }
                if (array_key_exists('tax_rate', $in2) && is_numeric((string) $in2['tax_rate'])) {
                    Shop::setSetting($sid, 'tax_rate', (string) max(0.0, (float) $in2['tax_rate']));
                }
                if (array_key_exists('tax_inclusive', $in2)) {
                    Shop::setSetting($sid, 'tax_inclusive', !empty($in2['tax_inclusive']) ? '1' : '0');
                }
                if (array_key_exists('payment_gateway', $in2)) {
                    $gwId = (string) $in2['payment_gateway'];
                    if (array_key_exists($gwId, Shop::gateways($sid))) {
                        Shop::setSetting($sid, 'payment_gateway', $gwId);
                    }
                }
                if (array_key_exists('shop_email_enabled', $in2)) {
                    Shop::setSetting($sid, 'shop_email_enabled', !empty($in2['shop_email_enabled']) ? '1' : '0');
                }
                if (array_key_exists('abandoned_remind_enabled', $in2)) {
                    Shop::setSetting($sid, 'abandoned_remind_enabled', !empty($in2['abandoned_remind_enabled']) ? '1' : '0');
                }
                if (array_key_exists('wishlist_price_drop_enabled', $in2)) {
                    Shop::setSetting($sid, 'wishlist_price_drop_enabled', !empty($in2['wishlist_price_drop_enabled']) ? '1' : '0');
                }
                // 线上支付网关凭据（打码占位 '********' = 保留原值）
                foreach (['stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_id', 'paypal_client_secret', 'alipay_app_id', 'alipay_private_key', 'alipay_public_key', 'wechat_mch_id', 'wechat_app_id', 'wechat_api_key'] as $ck) {
                    if (array_key_exists($ck, $in2)) {
                        $cv = trim((string) $in2[$ck]);
                        if ($cv !== '********') {
                            Shop::setSetting($sid, $ck, $cv);
                        }
                    }
                }
                if (array_key_exists('paypal_sandbox', $in2)) {
                    Shop::setSetting($sid, 'paypal_sandbox', !empty($in2['paypal_sandbox']) ? '1' : '0');
                }
                if (array_key_exists('alipay_sandbox', $in2)) {
                    Shop::setSetting($sid, 'alipay_sandbox', !empty($in2['alipay_sandbox']) ? '1' : '0');
                }
                if (array_key_exists('wechat_sandbox', $in2)) {
                    Shop::setSetting($sid, 'wechat_sandbox', !empty($in2['wechat_sandbox']) ? '1' : '0');
                }
                if (array_key_exists('public_base_url', $in2)) {
                    Shop::setSetting($sid, 'public_base_url', trim((string) $in2['public_base_url']));
                }
                if (array_key_exists('market_currencies', $in2)) {
                    $mc = is_array($in2['market_currencies']) ? $in2['market_currencies'] : (preg_split('/[,，;]/', trim((string) $in2['market_currencies'])) ?: []);
                    $mc = array_values(array_filter(array_map(static fn($v) => strtoupper(trim((string) $v)), $mc), static fn($cc) => $cc !== ''));
                    Shop::setSetting($sid, 'market_currencies', json_encode($mc, JSON_UNESCAPED_UNICODE));
                }
                if (array_key_exists('fx_rates', $in2) && is_array($in2['fx_rates'])) {
                    $fx = [];
                    foreach ($in2['fx_rates'] as $k => $v) {
                        $code = strtoupper(trim((string) $k));
                        if ($code !== '' && is_numeric((string) $v) && (float) $v > 0) {
                            $fx[$code] = (float) $v;
                        }
                    }
                    Shop::setSetting($sid, 'fx_rates', json_encode($fx, JSON_UNESCAPED_UNICODE));
                }
                $changed = array_values(array_intersect(array_keys($in2), ['enabled', 'notify_on_order', 'currency', 'shipping_mode', 'shipping_flat_yuan', 'shipping_per_item_yuan', 'free_threshold_yuan', 'shipping_weight_per_kg_yuan', 'tax_enabled', 'tax_rate', 'tax_inclusive', 'payment_gateway', 'shop_email_enabled', 'abandoned_remind_enabled', 'wishlist_price_drop_enabled', 'stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_id', 'paypal_client_secret', 'paypal_sandbox', 'alipay_app_id', 'alipay_private_key', 'alipay_public_key', 'alipay_sandbox', 'wechat_mch_id', 'wechat_app_id', 'wechat_api_key', 'wechat_sandbox', 'public_base_url', 'market_currencies', 'fx_rates']));
                Audit::log('shop.settings.mcp_update', $sid, 'shop_settings', null, ['fields' => $changed]);
                $s = Shop::settings($sid);
                return ['ok' => true, 'settings' => [
                    'enabled' => $s['enabled'] === '1',
                    'currency' => $s['currency'],
                    'shipping_mode' => $s['shipping_mode'],
                    'shipping_flat_cents' => (int) $s['shipping_flat_cents'],
                    'shipping_per_item_cents' => (int) $s['shipping_per_item_cents'],
                    'shipping_weight_per_kg_cents' => (int) ($s['shipping_weight_per_kg_cents'] ?? 0),
                    'free_threshold_cents' => (int) $s['free_threshold_cents'],
                    'notify_on_order' => $s['notify_on_order'] === '1',
                    'tax_enabled' => ($s['tax_enabled'] ?? '0') === '1',
                    'tax_rate' => (float) ($s['tax_rate'] ?? 0),
                    'tax_inclusive' => ($s['tax_inclusive'] ?? '0') === '1',
                    'payment_gateway' => (string) ($s['payment_gateway'] ?? 'manual'),
                    'shop_email_enabled' => ($s['shop_email_enabled'] ?? '1') === '1',
                    'abandoned_remind_enabled' => ($s['abandoned_remind_enabled'] ?? '1') === '1',
                    'wishlist_price_drop_enabled' => ($s['wishlist_price_drop_enabled'] ?? '1') === '1',
                    'stripe_configured' => trim((string) ($s['stripe_secret_key'] ?? '')) !== '',
                    'paypal_configured' => trim((string) ($s['paypal_client_id'] ?? '')) !== '' && trim((string) ($s['paypal_client_secret'] ?? '')) !== '',
                    'paypal_sandbox' => ($s['paypal_sandbox'] ?? '0') === '1',
                    'alipay_configured' => trim((string) ($s['alipay_app_id'] ?? '')) !== '' && trim((string) ($s['alipay_private_key'] ?? '')) !== '',
                    'wechat_configured' => trim((string) ($s['wechat_mch_id'] ?? '')) !== '' && trim((string) ($s['wechat_api_key'] ?? '')) !== '' && trim((string) ($s['wechat_app_id'] ?? '')) !== '',
                    'public_base_url' => (string) ($s['public_base_url'] ?? ''),
                    'market_currencies' => Shop::marketCurrencies($sid),
                    'fx_rates' => json_decode((string) ($s['fx_rates'] ?? ''), true) ?: [],
                ]];

            case 'ads_config_get':
                $cfg = Ads::config($sid);
                $prev = Settings::all($sid);
                $metaToken = (string) ($prev['ads_meta_capi_token'] ?? '');
                $ga4Secret = (string) ($prev['ads_ga4_api_secret'] ?? '');
                $cfg['meta_capi_token_masked'] = $metaToken === '' ? '' : self::maskSecret($metaToken);
                $cfg['ga4_api_secret_masked'] = $ga4Secret === '' ? '' : self::maskSecret($ga4Secret);
                $cfg['meta_connected'] = (string) ($prev[AdsMeta::CONNECTED_KEY] ?? '') === '1';
                return ['ads' => $cfg];

            case 'ads_config_set':
                $cur = Ads::config($sid);
                $prev = Settings::all($sid);
                $metaChangedManually = false;
                $adsKeys = [
                    'enabled' => 'ads_tracking_enabled',
                    'require_consent' => 'ads_require_consent',
                    'meta_pixel_id' => 'ads_meta_pixel_id',
                    'meta_capi_token' => 'ads_meta_capi_token',
                    'meta_capi_enabled' => 'ads_meta_capi_enabled',
                    'meta_test_event_code' => 'ads_meta_test_event_code',
                    'ga4_id' => 'ads_ga4_id',
                    'ga4_api_secret' => 'ads_ga4_api_secret',
                    'google_ads_id' => 'ads_google_ads_id',
                    'google_ads_label' => 'ads_google_ads_label',
                ];
                $secretKeys = ['ads_meta_capi_token', 'ads_ga4_api_secret'];
                $flagKeys = ['ads_tracking_enabled', 'ads_require_consent', 'ads_meta_capi_enabled'];
                foreach ($adsKeys as $field => $key) {
                    if (!array_key_exists($field, $in)) {
                        if (in_array($key, $flagKeys, true)) {
                            Settings::set($sid, $key, '0');
                        }
                        continue;
                    }
                    $val = in_array($key, $flagKeys, true) ? (($in[$field] === true || $in[$field] === '1' || $in[$field] === 1 || $in[$field] === 'true' || $in[$field] === 'on') ? '1' : '0') : (string) $in[$field];
                    if (in_array($key, $secretKeys, true) && trim($val) === '') {
                        continue;
                    }
                    if (in_array($key, ['ads_meta_pixel_id', 'ads_meta_capi_token'], true) && (string) ($prev[$key] ?? '') !== $val) {
                        $metaChangedManually = true;
                    }
                    Settings::set($sid, $key, $val);
                }
                if ($metaChangedManually && !empty($prev[AdsMeta::CONNECTED_KEY])) {
                    Settings::set($sid, AdsMeta::CONNECTED_KEY, '0');
                }
                Audit::log('site.ads.mcp_update', $sid, 'settings', null, ['fields' => array_keys(array_intersect_key($in, array_flip(array_keys($adsKeys))))]);
                // 多账户写入：逐账户 upsert（同像素/GA4/AW 去重 → 更新），密钥字段留空保持原值
                if (isset($in['accounts']) && is_array($in['accounts'])) {
                    $written = [];
                    foreach ($in['accounts'] as $acct) {
                        if (!is_array($acct)) {
                            continue;
                        }
                        $data = [];
                        foreach (['label', 'pixel_id', 'capi_token', 'capi_enabled', 'test_event_code', 'ga4_id', 'api_secret', 'customer_id', 'conversion_label', 'enabled', 'priority'] as $fk) {
                            if (array_key_exists($fk, $acct)) {
                                $data[$fk] = $acct[$fk];
                            }
                        }
                        $row = Ads::upsertAccount($sid, (string) ($acct['platform'] ?? ''), $data, isset($acct['id']) ? (string) $acct['id'] : null);
                        $written[] = ['id' => (string) $row['id'], 'platform' => (string) $row['platform'], 'label' => (string) $row['label']];
                    }
                    Audit::log('site.ad_accounts.mcp_update', $sid, 'site_ad_accounts', null, ['count' => count($written)]);
                }
                $next = Ads::config($sid);
                $next['meta_connected'] = (string) (Settings::all($sid)[AdsMeta::CONNECTED_KEY] ?? '') === '1';
                return ['ok' => true, 'ads' => $next];

            case 'ads_accounts_list':
                $platform = isset($in['platform']) && trim((string) $in['platform']) !== '' ? (string) $in['platform'] : null;
                $out = [];
                foreach (Ads::accounts($sid, $platform) as $a) {
                    $out[] = [
                        'id' => (string) $a['id'],
                        'platform' => (string) $a['platform'],
                        'label' => (string) ($a['label'] ?? ''),
                        'enabled' => (bool) ($a['enabled'] ?? true),
                        'priority' => (int) ($a['priority'] ?? 100),
                        'account_key' => (string) ($a['account_key'] ?? ''),
                        'config' => $a['config'] ?? [],
                    ];
                }
                return ['accounts' => $out];

            case 'ads_account_create':
                $platform = (string) ($in['platform'] ?? '');
                if (!in_array($platform, ['meta', 'ga4', 'google_ads'], true)) {
                    throw new HttpError('未知广告平台：' . $platform, 422, 'VALIDATION');
                }
                $data = [];
                foreach (['label', 'pixel_id', 'capi_token', 'capi_enabled', 'test_event_code', 'ga4_id', 'api_secret', 'customer_id', 'conversion_label', 'enabled', 'priority'] as $fk) {
                    if (isset($in[$fk])) {
                        $data[$fk] = $in[$fk];
                    }
                }
                $row = Ads::upsertAccount($sid, $platform, $data, isset($in['id']) ? (string) $in['id'] : null);
                return ['ok' => true, 'account' => [
                    'id' => (string) $row['id'], 'platform' => (string) $row['platform'],
                    'label' => (string) ($row['label'] ?? ''), 'account_key' => (string) ($row['account_key'] ?? ''),
                    'config' => $row['config'] ?? [],
                ]];

            case 'ads_account_update':
                $acctId = (string) ($in['id'] ?? '');
                $existing = Ads::account($sid, $acctId);
                if ($existing === null) {
                    throw new HttpError('账户不存在', 404, 'AD_ACCOUNT_NOT_FOUND');
                }
                $platform = (string) ($in['platform'] ?? $existing['platform'] ?? '');
                $data = $existing['config'] ?? [];
                foreach ($data as $k => $v) {
                    $field = $k;
                    if ($k === 'api_secret') {
                        $field = 'api_secret';
                    }
                    if (array_key_exists($field, $in)) {
                        $data[$k] = $in[$field];
                    }
                }
                foreach (['label', 'enabled', 'priority'] as $fk) {
                    if (isset($in[$fk])) {
                        $data[$fk] = $in[$fk];
                    }
                }
                $row = Ads::upsertAccount($sid, $platform, $data, $acctId);
                return ['ok' => true, 'account' => [
                    'id' => (string) $row['id'], 'platform' => (string) $row['platform'],
                    'label' => (string) ($row['label'] ?? ''), 'config' => $row['config'] ?? [],
                ]];

            case 'ads_account_delete':
                $force = !empty($in['force']);
                $acctId = isset($in['id']) ? (string) $in['id'] : null;
                if ($force) {
                    Ads::deleteAccount($sid, (string) $acctId);
                } else {
                    Ads::disableAccount($sid, $acctId);
                }
                return ['ok' => true, 'removed' => $force ? true : false, 'id' => (string) $acctId];

            case 'ads_channels_list':
                $platform = isset($in['platform']) && trim((string) $in['platform']) !== '' ? (string) $in['platform'] : null;
                $out = [];
                foreach (AdChannels::listOf($sid, $platform) as $ch) {
                    $out[] = [
                        'id' => (string) $ch['id'],
                        'name' => (string) $ch['name'],
                        'channel_type' => (string) $ch['channel_type'],
                        'platform' => (string) $ch['platform'],
                        'endpoint' => $ch['endpoint'] ?? null,
                        'auth_header_set' => !empty($ch['auth_header']),
                        'dedup_key' => (string) $ch['dedup_key'],
                        'enabled' => (bool) $ch['enabled'],
                        'priority' => (int) $ch['priority'],
                        'status' => (string) $ch['status'],
                        'payload' => $ch['payload'] ?? [],
                    ];
                }
                return ['channels' => $out];

            case 'ads_channel_create':
                $data = [];
                foreach (['name', 'channel_type', 'endpoint', 'auth_header', 'payload_json', 'dedup_key', 'enabled', 'priority', 'status'] as $fk) {
                    if (isset($in[$fk])) {
                        $data[$fk] = $in[$fk];
                    }
                }
                $data['platform'] = (string) $in['platform'];
                $row = AdChannels::create($sid, $data);
                return ['ok' => true, 'channel' => [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'channel_type' => (string) $row['channel_type'],
                    'platform' => (string) $row['platform'],
                    'enabled' => (bool) $row['enabled'],
                    'priority' => (int) $row['priority'],
                ]];

            case 'ads_channel_update':
                $id = (string) $in['id'];
                $cur = AdChannels::find($sid, $id);
                if ($cur === null) {
                    throw new HttpError('渠道不存在', 404, 'AD_CHANNEL_NOT_FOUND');
                }
                $data = [];
                foreach (['name', 'channel_type', 'platform', 'endpoint', 'auth_header', 'payload_json', 'dedup_key', 'enabled', 'priority', 'status'] as $fk) {
                    if (isset($in[$fk])) {
                        $data[$fk] = $in[$fk];
                    }
                }
                $row = AdChannels::update($sid, $id, $data);
                return ['ok' => true, 'channel' => [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'channel_type' => (string) $row['channel_type'],
                    'platform' => (string) $row['platform'],
                    'enabled' => (bool) $row['enabled'],
                    'priority' => (int) $row['priority'],
                ]];

            case 'ads_channel_delete':
                $id = (string) ($in['id'] ?? '');
                if ($id === '' || AdChannels::find($sid, $id) === null) {
                    throw new HttpError('渠道不存在', 404, 'AD_CHANNEL_NOT_FOUND');
                }
                AdChannels::delete($sid, $id);
                return ['ok' => true, 'id' => $id];

            case 'ads_channel_test':
                $id = (string) ($in['id'] ?? '');
                $ch = AdChannels::find($sid, $id);
                if ($ch === null) {
                    throw new HttpError('渠道不存在', 404, 'AD_CHANNEL_NOT_FOUND');
                }
                $eventName = trim((string) ($in['event_name'] ?? 'test_event')) !== '' ? (string) $in['event_name'] : 'test_event';
                $event = [
                    'event_name' => $eventName,
                    'event_id' => 'test-' . Str::shortuuid(),
                    'payload' => ['_test' => 'channel_test', 'site_id' => $sid],
                    'user' => [],
                ];
                $res = Ads::sendViaChannelPublic($ch, $event);
                return [
                    'ok' => (bool) $res['ok'],
                    'code' => (int) $res['code'],
                    'body' => substr((string) $res['body'], 0, 500),
                    'channel_id' => (string) $ch['id'],
                    'platform' => (string) $ch['platform'],
                ];

            case 'ads_events_list':
                $filters = [];
                foreach (['log_tag', 'platform', 'status'] as $fk) {
                    if (isset($in[$fk]) && trim((string) $in[$fk]) !== '') {
                        $filters[$fk] = (string) $in[$fk];
                    }
                }
                if (!empty($in['snapshot'])) {
                    $filters['snapshot'] = true;
                }
                $limit = isset($in['limit']) ? max(1, min(500, (int) $in['limit'])) : 100;
                $rows = Ads::listEvents($sid, $limit, $filters);
                return ['events' => $rows];

            case 'ads_consent':
                $decision = isset($in['decision']) && in_array((string) $in['decision'], ['granted', 'denied', 'withdrawn'], true) ? (string) $in['decision'] : null;
                $limit = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 20;
                $out = ['state' => Consent::state($sid), 'can_track' => Consent::canTrack($sid)];
                if ($decision !== null) {
                    $out['transition'] = Consent::record($sid, $decision, 'mcp');
                    $out['state'] = Consent::state($sid);
                }
                $out['log'] = Consent::log($sid, $limit);
                return $out;

            case 'meta_oauth_start':
                return self::oauthStartFor($sid, $site);

            case 'meta_oauth_status':
                return AdsMeta::status($sid);

            case 'meta_oauth_disconnect':
                AdsMeta::disconnect($sid);
                return ['ok' => true];

            case 'meta_setup_checklist':
                // 智能体「Meta 一键接入配置清单」：.env 未配时生成给部署方的可粘贴配置块，
                // 已配（或平台级兜底已配）时直接给 authorize_url 让用户浏览器授权（零人工建应用之外的步骤）。
                $redirect = AdsMeta::redirectUri();
                $envBlock = "META_APP_ID=\nMETA_APP_SECRET=\nMETA_REDIRECT_URI={$redirect}";
                $ready = AdsMeta::ready();
                $status = AdsMeta::status($sid);
                $plat = AdsMeta::platformMasked();
                $fromEnv = [
                    'app_id' => trim((string) Env::get('META_APP_ID', '')) !== '',
                    'app_secret' => trim((string) Env::get('META_APP_SECRET', '')) !== '',
                    'redirect_uri' => trim((string) Env::get('META_REDIRECT_URI', '')) !== '',
                ];
                // 凭据实际来源：.env 已配 → env；否则平台级兜底（platform）；都没 → 未配置
                $credSource = $fromEnv['app_id'] || $fromEnv['app_secret']
                    ? 'env'
                    : (trim((string) ($plat['meta_app_id'] ?? '')) !== '' && trim((string) ($plat['meta_app_secret'] ?? '')) !== '' ? 'platform' : 'none');
                $next = [];
                if ($ready && !empty($status['connected'])) {
                    $next = '已连接，无需操作；令牌将自动监控过期。';
                } elseif ($ready) {
                    $oauth = self::oauthStartFor($sid, $site);
                    $next = is_array($oauth) && !empty($oauth['authorize_url'])
                        ? '把 authorize_url 交给用户浏览器完成授权，回调会自动发现 Pixel 并写入。'
                        : '配置已就绪，可调用 meta_oauth_start 发起授权。';
                } else {
                    $next = '凭据未配置：可用 meta_platform_set 写平台级兜底（app_id + app_secret，无需改服务器 .env），或把 env_block 交给部署方写入服务器 .env；随后调用 meta_oauth_start 完成一键接入。';
                }
                return [
                    'ready' => $ready,
                    'connected' => (bool) ($status['connected'] ?? false),
                    'credential_source' => $credSource,
                    'env_configured' => $fromEnv,
                    'platform' => $plat,
                    'env_block' => $envBlock,
                    'redirect_uri' => $redirect,
                    'accounts' => (int) count((array) ($status['accounts'] ?? [])),
                    'manual_steps' => [
                        '在 https://developers.facebook.com 创建一个 Meta 开发者应用（类型 Other/Business），拿到 App ID 与 App Secret。',
                        '在该应用的 Facebook Login → 设置 → 有效 OAuth 重定向 URI 中登记上方 redirect_uri。',
                        '把自己加为应用测试员（App Testers），让 ads_management 高级权限在你自己的广告账户生效（无需 Meta 平台审批）。',
                        '凭据二选一：① 服务器 .env 填 META_APP_ID / META_APP_SECRET（.env 已配则优先于平台级）；② 智能体直接调 meta_platform_set 写平台级兜底。',
                    ],
                    'next' => $next,
                ];

            case 'meta_platform_get':
                // 平台级 Meta 应用配置（site_id='0'）：.env 未配时的兜底凭据；secret 打码
                $plat = AdsMeta::platformMasked();
                return [
                    'platform' => $plat,
                    'from_env' => [
                        'app_id' => trim((string) Env::get('META_APP_ID', '')) !== '',
                        'app_secret' => trim((string) Env::get('META_APP_SECRET', '')) !== '',
                        'redirect_uri' => trim((string) Env::get('META_REDIRECT_URI', '')) !== '',
                    ],
                    'priority_note' => '.env 已配置则 .env 赢；否则用平台级值；再否则为空（一键接入不可用）。',
                ];

            case 'meta_platform_set':
                // 写平台级 Meta 应用配置；secret 留空/打码占位 = 保持原值
                $in = [
                    'app_id' => (string) ($in['app_id'] ?? ''),
                    'app_secret' => (string) ($in['app_secret'] ?? ''),
                    'redirect_uri' => (string) ($in['redirect_uri'] ?? ''),
                ];
                $saved = AdsMeta::setPlatform($in);
                Audit::log('platform.meta_app.mcp_set', $sid, 'settings', null, [
                    'app_id' => trim((string) ($in['app_id'] ?? '')) !== '',
                    'app_secret' => trim((string) ($in['app_secret'] ?? '')) !== '',
                    'redirect_uri' => trim((string) ($in['redirect_uri'] ?? '')) !== '',
                ]);
                return ['ok' => true, 'platform' => $saved, 'ready' => AdsMeta::ready()];


            case 'meta_one_click':
                // 智能体「一键接入 Meta」：给终端用户一个点开即登录后台的魔法链接，登录后顺路进 Meta 授权。
                // 用户身份取站点属主（owner → 首个成员 → owner_id），与 meta_oauth_start 发起人一致。
                $ttl = isset($in['ttl']) ? max(60, min(3600, (int) $in['ttl'])) : 900;
                $owner = Db::one(
                    'SELECT user_id FROM site_members WHERE site_id = ? AND role = ? ORDER BY created_at ASC LIMIT 1',
                    [$sid, 'owner']
                );
                $uid = $owner !== null ? (string) $owner['user_id'] : '';
                if ($uid === '') {
                    $first = Db::one('SELECT user_id FROM site_members WHERE site_id = ? ORDER BY created_at ASC LIMIT 1', [$sid]);
                    $uid = $first !== null ? (string) $first['user_id'] : '';
                }
                if ($uid === '') {
                    $uid = (string) ($site['owner_id'] ?? '');
                }
                if ($uid === '') {
                    throw new HttpError('无法确定发起人（站点无成员）', 422, 'VALIDATION');
                }
                $ready = AdsMeta::ready();
                $fromEnv = [
                    'app_id' => trim((string) Env::get('META_APP_ID', '')) !== '',
                    'app_secret' => trim((string) Env::get('META_APP_SECRET', '')) !== '',
                ];
                $credSource = $fromEnv['app_id'] || $fromEnv['app_secret']
                    ? 'env'
                    : (trim((string) (AdsMeta::platformSettings()['meta_app_id'] ?? '')) !== '' && trim((string) (AdsMeta::platformSettings()['meta_app_secret'] ?? '')) !== '' ? 'platform' : 'none');
                $next = $ready ? '/admin/s/' . rawurlencode((string) $site['slug']) . '/ads/meta/oauth/start' : '/admin/s/' . rawurlencode((string) $site['slug']) . '/ads/meta/wizard';
                $ml = Auth::magicLink($uid, $next, $ttl);
                $magicUrl = '/login/magic?token=' . rawurlencode($ml['token']);
                // 绝对 URL（供智能体把链接直接丢给用户点开）
                $base = self::baseUrl();
                return [
                    'user_id' => $uid,
                    'ready' => $ready,
                    'credential_source' => $credSource,
                    'magic_login_url' => $base . $magicUrl,
                    'authorize_url' => $ready ? self::oauthStartFor($sid, $site)['authorize_url'] : null,
                    'next' => $next,
                    'ttl_sec' => $ml['ttl_sec'],
                    'note' => $ready ? '' : '未配置凭据（.env 或平台级均未配）：可先调 meta_platform_set 写平台级兜底（app_id + app_secret），再重跑 meta_one_click 获取 authorize_url。',
                ];

            case 'ad_attribution':
                $days = isset($in['days']) ? max(1, min(400, (int) $in['days'])) : 30;
                $limit = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 20;
                $a = Analytics::adAttribution($sid, $days, $limit);
                return [
                    'days' => $days,
                    'by_campaign' => $a['by_campaign'],
                    'by_platform' => $a['by_platform'],
                    'recent' => $a['recent'],
                    'note' => '广告来源归因：utm_campaign × source_platform 聚合（含 utm_medium 细分与 click_id 值），数据来自访问事件。',
                ];

            case 'offsite_click_stats':
                $days = isset($in['days']) ? max(1, min(400, (int) $in['days'])) : 30;
                $limit = isset($in['limit']) ? max(1, min(200, (int) $in['limit'])) : 20;
                $o = Analytics::offsiteClickStats($sid, $days, $limit);
                return [
                    'days' => $days,
                    'total' => $o['total'],
                    'by_target' => $o['by_target'],
                    'daily' => $o['daily'],
                    'note' => '站外下载/跳转效果：按 target_url（http/https 目标）聚合的点击数/去重/设备国家分布与按天趋势。',
                ];

            case 'page_heat_get':
                $days = isset($in['days']) ? max(1, min(400, (int) $in['days'])) : 30;
                $path = isset($in['path']) ? trim((string) $in['path']) : null;
                $h = Analytics::pageHeat($sid, $path, $days);
                return [
                    'days' => $days,
                    'path' => $path,
                    'pages' => $h['pages'],
                    'note' => '页面热点：按 (path, el_id) 的点击/滚动/停留聚合；heat_value = 本元素 clicks / 该页最大 clicks（0..1），click_density = clicks / 该页 PV。',
                ];

            case 'asset_list':
                $kind = isset($in['kind']) && trim((string) $in['kind']) !== '' ? trim((string) $in['kind']) : null;
                if ($kind !== null && !in_array($kind, Asset::KINDS, true)) {
                    throw new HttpError('未知资产类型：' . $kind, 422, 'VALIDATION');
                }
                $out = [];
                foreach (Asset::listOf($sid, $kind, null) as $row) {
                    $out[] = self::shapeAsset($row);
                }
                return ['assets' => $out];

            case 'asset_get':
                $row = trim((string) ($in['ref'] ?? '')) !== '' ? Asset::byRef($sid, (string) $in['ref']) : Asset::get($sid, (string) ($in['id'] ?? ''));
                if ($row === null) {
                    throw new HttpError('资产不存在', 404, 'ASSET_NOT_FOUND');
                }
                $out = self::shapeAsset($row);
                $out['mirrors'] = array_map(static fn(array $m): array => [
                    'id' => (string) $m['id'], 'url' => (string) $m['url'], 'weight' => (int) $m['weight'], 'status' => (string) $m['status'],
                ], Asset::mirrors((string) $row['id']));
                $out['public_url'] = Asset::publicUrl($row);
                $out['target_url'] = Asset::targetUrl($row);
                return ['asset' => $out];

            case 'asset_create':
                $data = [];
                foreach (['ref', 'kind', 'name', 'media_id', 'external_url', 'entry_id', 'mime', 'sha256', 'version_label', 'status'] as $key) {
                    if (isset($in[$key])) {
                        $data[$key] = $in[$key];
                    }
                }
                if (isset($in['size'])) {
                    $data['size'] = (int) $in['size'];
                }
                $row = Asset::create($sid, $data);
                return ['ok' => true, 'asset' => self::shapeAsset($row)];

            case 'asset_update':
                $data = [];
                foreach (['name', 'external_url', 'version_label', 'status'] as $key) {
                    if (isset($in[$key])) {
                        $data[$key] = $in[$key];
                    }
                }
                $row = Asset::update($sid, (string) ($in['id'] ?? ''), $data);
                return ['ok' => true, 'asset' => self::shapeAsset($row)];

            case 'asset_delete':
                Asset::remove($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            case 'asset_mirror_add':
                $weight = isset($in['weight']) ? max(1, min(1000, (int) $in['weight'])) : 100;
                $mirror = Asset::addMirror($sid, (string) ($in['id'] ?? ''), (string) ($in['url'] ?? ''), $weight);
                return ['ok' => true, 'mirror' => [
                    'id' => (string) $mirror['id'], 'url' => (string) $mirror['url'], 'weight' => (int) $mirror['weight'], 'status' => (string) $mirror['status'],
                ]];

            case 'ad_slot_list':
                $out = [];
                foreach (ResponsePool::slots($sid) as $row) {
                    $out[] = self::shapeSlot($row);
                }
                return ['slots' => $out];

            case 'ad_slot_create':
                $row = ResponsePool::slotCreate($sid, [
                    'ref' => (string) ($in['ref'] ?? ''),
                    'name' => (string) ($in['name'] ?? ''),
                    'status' => (string) ($in['status'] ?? 'active'),
                    'note' => (string) ($in['note'] ?? ''),
                ]);
                return ['ok' => true, 'slot' => self::shapeSlot($row)];

            case 'ad_response_list':
                $slot = self::resolveSlot($sid, self::argStr($in, 'slot', ['slot_ref', 'ref'], '投放位 '));
                $out = [];
                foreach (ResponsePool::listOf($sid, (string) $slot['id']) as $row) {
                    $out[] = self::shapeResponse($row);
                }
                return ['slot' => self::shapeSlot($slot), 'responses' => $out];

            case 'ad_response_edit_targets':
                $slot = self::resolveSlot($sid, self::argStr($in, 'slot', ['slot_ref', 'ref'], '投放位 '));
                $all = ResponsePool::listOf($sid, (string) $slot['id']);
                $nameById = [];
                foreach ($all as $r0) {
                    $nameById[(string) $r0['id']] = (string) ($r0['name'] ?? '');
                }
                $origins = [];
                $dopps = [];
                foreach ($all as $r0) {
                    $it = ['id' => (string) $r0['id'], 'name' => (string) ($r0['name'] ?? ''), 'type' => (string) ($r0['type'] ?? ''), 'status' => (string) ($r0['status'] ?? '')];
                    if (empty($r0['parent_id'])) {
                        $it['role'] = 'origin';
                        $origins[] = $it;
                    } else {
                        $it['role'] = 'derivative';
                        $it['parent_id'] = (string) $r0['parent_id'];
                        $it['origin_id'] = (string) $r0['parent_id'];
                        $it['parent_name'] = $nameById[(string) $r0['parent_id']] ?? '';
                        $dopps[] = $it;
                    }
                }
                return [
                    'slot' => self::shapeSlot($slot),
                    'origins' => $origins,
                    'derivatives' => $dopps,
                    'doppelgangers' => $dopps,
                    'has_doppelgangers' => $dopps !== [],
                    'has_derivatives' => $dopps !== [],
                    'note' => $dopps === []
                        ? '无分身：直接编辑任意本体（ad_response_update 传 id）。'
                        : '存在分身：请让用户用单选确认编辑本体还是哪个分身（列出 origins + derivatives），再调 ad_response_update 传所选 id；不要自行挑一个。',
                ];

            case 'ad_response_create':
                $slot = self::resolveSlot($sid, self::argStr($in, 'slot', ['slot_ref', 'ref'], '投放位 '));
                $parentId = (string) (self::arg($in, 'parent_id', ['origin_id', 'derivative_of', 'parent']) ?? '');
                $role = strtolower(trim((string) ($in['role'] ?? '')));
                if ($role === 'origin' || $role === '本体') {
                    $parentId = '';
                } elseif (($role === 'derivative' || $role === 'doppelganger' || $role === '分身') && $parentId === '') {
                    throw new HttpError('role=derivative 时必须给 parent_id（或 origin_id）', 422, 'VALIDATION');
                }
                $data = [
                    'slot' => (string) $slot['ref'],
                    'type' => (string) ($in['type'] ?? 'html'),
                    'name' => (string) ($in['name'] ?? ''),
                    'payload_json' => $in['payload'] ?? new stdClass(),
                    'conditions_json' => $in['conditions'] ?? ['all' => []],
                    'is_fallback' => !empty($in['is_fallback']) ? 1 : 0,
                    'weight' => (int) ($in['weight'] ?? 100),
                    'priority' => (int) ($in['priority'] ?? 100),
                    'group_key' => (string) (self::arg($in, 'group_key', ['group', 'pool_key', 'pool']) ?? ''),
                    'status' => (string) ($in['status'] ?? 'draft'),
                    'parent_id' => $parentId,
                ];
                $row = ResponsePool::create($sid, $data);
                return ['ok' => true, 'response' => self::shapeResponse($row)];

            case 'ad_response_update':
                $data = [];
                if (isset($in['name'])) { $data['name'] = (string) $in['name']; }
                if (isset($in['payload'])) { $data['payload_json'] = $in['payload']; }
                if (isset($in['conditions'])) { $data['conditions_json'] = $in['conditions']; }
                if (isset($in['is_fallback'])) { $data['is_fallback'] = $in['is_fallback'] ? 1 : 0; }
                if (isset($in['weight'])) { $data['weight'] = (int) $in['weight']; }
                if (isset($in['priority'])) { $data['priority'] = (int) $in['priority']; }
                $groupIn = self::arg($in, 'group_key', ['group', 'pool_key', 'pool']);
                if ($groupIn !== null) { $data['group_key'] = (string) $groupIn; }
                if (isset($in['status'])) { $data['status'] = (string) $in['status']; }
                $parentIn = self::arg($in, 'parent_id', ['origin_id', 'derivative_of', 'parent']);
                $role = strtolower(trim((string) ($in['role'] ?? '')));
                if ($role === 'origin' || $role === '本体') {
                    $parentIn = '';
                } elseif (($role === 'derivative' || $role === 'doppelganger' || $role === '分身') && (string) ($parentIn ?? '') === '') {
                    throw new HttpError('role=derivative 时必须给 parent_id（或 origin_id）', 422, 'VALIDATION');
                }
                if ($parentIn !== null) { $data['parent_id'] = (string) $parentIn; }
                $row = ResponsePool::update($sid, self::argStr($in, 'id', [], '响应 '), $data);
                return ['ok' => true, 'response' => self::shapeResponse($row)];

            case 'element_template_list':
                $filters = [];
                foreach (['kind', 'type', 'status', 'q'] as $key) {
                    if (isset($in[$key]) && is_scalar($in[$key]) && trim((string) $in[$key]) !== '') {
                        $filters[$key] = trim((string) $in[$key]);
                    }
                }
                return ['templates' => array_map([self::class, 'shapeElementTemplate'], ElementTemplates::listOf($sid, $filters))];

            case 'element_template_get':
                $tpl = ElementTemplates::get($sid, (string) ($in['id'] ?? ''));
                if ($tpl === null) {
                    throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
                }
                return ['template' => self::shapeElementTemplate($tpl)];

            case 'element_template_create':
                $doc = $in['doc'] ?? null;
                if (is_string($doc)) {
                    $decoded = json_decode($doc, true);
                    $doc = is_array($decoded) ? $decoded : null;
                }
                if (!is_array($doc)) {
                    throw new HttpError('缺少 doc 文档对象', 422, 'VALIDATION');
                }
                $tpl = ElementTemplates::create(
                    $sid,
                    (string) ($in['kind'] ?? ''),
                    (string) ($in['type'] ?? ''),
                    (string) ($in['name'] ?? ''),
                    $doc,
                    is_array($in['settings'] ?? null) ? $in['settings'] : [],
                    is_array($in['conditions'] ?? null) ? $in['conditions'] : [],
                    (string) ($in['status'] ?? 'draft'),
                    (int) ($in['priority'] ?? 100)
                );
                return ['template' => self::shapeElementTemplate($tpl)];

            case 'element_template_update':
                $id = (string) ($in['id'] ?? '');
                $cur = ElementTemplates::get($sid, $id);
                if ($cur === null) {
                    throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
                }
                $rev = isset($in['rev']) && is_numeric($in['rev']) ? (int) $in['rev'] : (int) $cur['_rev'];
                $patch = [];
                if (array_key_exists('name', $in)) {
                    $patch['name'] = (string) $in['name'];
                }
                if (array_key_exists('doc', $in)) {
                    $doc = $in['doc'];
                    if (is_string($doc)) {
                        $doc = json_decode($doc, true);
                    }
                    if (!is_array($doc)) {
                        throw new HttpError('doc 必须是对象', 422, 'VALIDATION');
                    }
                    $patch['doc'] = $doc;
                }
                if (array_key_exists('settings', $in)) {
                    $patch['settings'] = is_array($in['settings']) ? $in['settings'] : [];
                }
                if (array_key_exists('conditions', $in)) {
                    $patch['conditions'] = is_array($in['conditions']) ? $in['conditions'] : [];
                }
                if (array_key_exists('status', $in)) {
                    $patch['status'] = (string) $in['status'];
                }
                if (array_key_exists('priority', $in)) {
                    $patch['priority'] = (int) $in['priority'];
                }
                $tpl = ElementTemplates::update($sid, $id, $patch, $rev);
                return ['template' => self::shapeElementTemplate($tpl)];

            case 'element_template_delete':
                ElementTemplates::remove($sid, (string) ($in['id'] ?? ''));
                return ['ok' => true];

            case 'element_template_duplicate':
                $copy = ElementTemplates::duplicate($sid, (string) ($in['id'] ?? ''));
                return ['template' => self::shapeElementTemplate($copy)];

            case 'element_template_export':
                $opts = [];
                foreach (['template_ids', 'page_design_ids'] as $key) {
                    if (isset($in[$key]) && is_array($in[$key])) {
                        $opts[$key] = array_values(array_map('strval', $in[$key]));
                    }
                }
                foreach (['kind', 'type'] as $key) {
                    if (isset($in[$key]) && is_string($in[$key]) && $in[$key] !== '') {
                        $opts[$key] = $in[$key];
                    }
                }
                if (array_key_exists('include_page_designs', $in)) {
                    $opts['include_page_designs'] = (bool) $in['include_page_designs'];
                }
                if (array_key_exists('include_templates', $in)) {
                    $opts['include_templates'] = (bool) $in['include_templates'];
                }
                return ElementPortability::export($sid, $opts);

            case 'element_template_import':
                $payload = $in['payload'] ?? ($in['json'] ?? null);
                $mode = is_string($in['mode'] ?? null) && $in['mode'] !== '' ? $in['mode'] : 'copy';
                if (is_string($payload)) {
                    return ElementPortability::importJson($sid, $payload, $mode);
                }
                if (is_array($payload)) {
                    return ElementPortability::import($sid, $payload, $mode);
                }
                throw new HttpError('缺少 payload 导入对象', 422, 'VALIDATION');

            case 'page_design_list':
                return ['designs' => array_map([self::class, 'shapePageDesign'], PageDesign::listOf($sid))];

            case 'page_design_get':
                $pd = PageDesign::get((string) ($in['id'] ?? ''));
                if ($pd === null || (string) ($pd['site_id'] ?? '') !== $sid) {
                    throw new HttpError('整页设计不存在', 404, 'PAGE_DESIGN_NOT_FOUND');
                }
                return ['design' => self::shapePageDesign($pd, true)];

            case 'page_design_save':
                $id = trim((string) ($in['id'] ?? ''));
                $doc = $in['doc'] ?? null;
                if (is_string($doc)) {
                    $doc = json_decode($doc, true);
                }
                if (!is_array($doc)) {
                    throw new HttpError('缺少 doc 文档对象', 422, 'VALIDATION');
                }
                $settings = is_array($in['settings'] ?? null) ? $in['settings'] : [];
                $status = isset($in['status']) && in_array($in['status'], ['draft', 'published', 'trashed'], true) ? (string) $in['status'] : null;
                if ($id === '') {
                    $name = is_scalar($in['name'] ?? null) ? trim((string) $in['name']) : '';
                    $slugRaw = is_scalar($in['slug'] ?? null) ? trim((string) $in['slug']) : '';
                    if ($name === '' && $slugRaw === '') {
                        throw new HttpError('创建整页设计需要 name 或 slug', 422, 'VALIDATION');
                    }
                    $slug = Str::slugOf($slugRaw !== '' ? $slugRaw : $name);
                    if ($slug === '') {
                        $slug = 'page-' . bin2hex(random_bytes(3));
                    }
                    $baseSlug = $slug;
                    $i = 2;
                    while (Db::one('SELECT id FROM page_designs WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$sid, $slug]) !== null) {
                        $slug = $baseSlug . '-' . $i++;
                    }
                    $created = PageDesign::create($sid, $slug, $name !== '' ? $name : $slug);
                    $id = (string) $created['id'];
                    $updateData = ['blocks_json' => $doc, 'settings_json' => $settings];
                    if ($status !== null) {
                        $updateData['status'] = $status;
                    } else {
                        $updateData['status'] = 'draft';
                    }
                    $saved = PageDesign::update($id, $updateData, (int) $created['_rev']);
                } else {
                    $cur = PageDesign::get($id);
                    if ($cur === null || (string) ($cur['site_id'] ?? '') !== $sid) {
                        throw new HttpError('整页设计不存在', 404, 'PAGE_DESIGN_NOT_FOUND');
                    }
                    $rev = isset($in['rev']) && is_numeric($in['rev']) ? (int) $in['rev'] : (int) $cur['_rev'];
                    $updateData = ['blocks_json' => $doc, 'settings_json' => $settings];
                    if ($status !== null) {
                        $updateData['status'] = $status;
                    }
                    $saved = PageDesign::update($id, $updateData, $rev);
                }
                return ['design' => self::shapePageDesign($saved, true)];

            case 'page_design_delete':
                $id = (string) ($in['id'] ?? '');
                $pd = PageDesign::get($id);
                if ($pd === null || (string) ($pd['site_id'] ?? '') !== $sid) {
                    throw new HttpError('整页设计不存在', 404, 'PAGE_DESIGN_NOT_FOUND');
                }
                PageDesign::delete($id);
                return ['ok' => true];

            case 'entry_slots_extract':
                $entry = Entries::get($sid, (string) ($in['id'] ?? ''));
                if ($entry === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                $body = (string) (($entry['draft']['body'] ?? '') !== '' ? ($entry['draft']['body'] ?? '') : ($entry['data']['body'] ?? ''));
                $ex = HtmlSlots::extract($body);
                return [
                    'entry_id' => (string) $entry['id'],
                    'rev' => (int) $entry['rev'],
                    'slots' => $ex['slots'],
                    'html_anchored' => $ex['html_anchored'],
                ];

            case 'entry_slots_apply':
                $eid = (string) ($in['id'] ?? '');
                $entry = Entries::get($sid, $eid);
                if ($entry === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                if (isset($in['rev']) && is_numeric($in['rev']) && (int) $in['rev'] !== (int) $entry['rev']) {
                    throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
                }
                $values = is_array($in['values'] ?? null) ? $in['values'] : [];
                if ($values === []) {
                    throw new HttpError('缺少 values（槽位新值）', 422, 'VALUES_REQUIRED');
                }
                $col = Collections::get($sid, (string) $entry['collection_id']);
                $body = (string) (($entry['draft']['body'] ?? '') !== '' ? ($entry['draft']['body'] ?? '') : ($entry['data']['body'] ?? ''));
                $res = HtmlSlots::apply($body, $values);
                $saved = Entries::update($sid, $col, $eid, ['body' => $res['html']], (int) $entry['rev']);
                Audit::log('entry_slots.mcp_apply', $sid, 'entry', $eid, ['keys' => array_keys($values), 'changed' => (int) $res['changed'], 'missing' => $res['missing']]);
                return [
                    'ok' => true,
                    'entry_id' => $eid,
                    'rev' => (int) $saved['rev'],
                    'changed' => (int) $res['changed'],
                    'missing' => $res['missing'],
                ];

            case 'entry_blocks_get':
                $entry = Entries::get($sid, (string) ($in['id'] ?? ''));
                if ($entry === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                $blocks = Blocks::documentOf($entry);
                return [
                    'entry_id' => (string) $entry['id'],
                    'rev' => (int) $entry['rev'],
                    'doc' => ElementDocument::fromEntryBlocks($blocks),
                    'blocks' => $blocks,
                ];

            case 'entry_blocks_save':
                $eid = (string) ($in['id'] ?? '');
                $entry = Entries::get($sid, $eid);
                if ($entry === null) {
                    throw new HttpError('条目不存在', 404, 'ENTRY_NOT_FOUND');
                }
                if (isset($in['rev']) && is_numeric($in['rev']) && (int) $in['rev'] !== (int) $entry['rev']) {
                    throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
                }
                if (array_key_exists('doc', $in) && is_array($in['doc'])) {
                    $rawDoc = $in['doc'];
                    if (array_is_list($rawDoc)) {
                        $normalized = ElementDocument::fromEntryBlocks($rawDoc);
                    } else {
                        $normalized = ElementDocument::normalizeDoc($rawDoc, true);
                    }
                } elseif (array_key_exists('blocks', $in) && is_array($in['blocks'])) {
                    $normalized = ElementDocument::fromEntryBlocks((array) $in['blocks']);
                } else {
                    throw new HttpError('缺少 doc 或 blocks', 422, 'VALIDATION');
                }
                $blocks = ElementDocument::toEntryBlocks($normalized);
                $newRev = Blocks::saveDocument($sid, $entry, $blocks);
                if ($newRev === false) {
                    throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
                }
                ElementRevisions::record($sid, 'entry_blocks', $eid, (int) $newRev, $normalized, [], 'mcp');
                Audit::log('entry_blocks.mcp_save', $sid, 'entry', $eid, ['rev' => (int) $newRev]);
                return ['ok' => true, 'entry_id' => $eid, 'rev' => (int) $newRev, 'blocks' => count($blocks)];

            case 'element_module_snapshot':
                $type = self::assertMcpTargetType($in);
                $tid = (string) ($in['target_id'] ?? '');
                $nodeId = trim((string) ($in['node_id'] ?? ''));
                if ($nodeId === '' || !preg_match('/^[A-Za-z0-9_\-]{4,40}$/', $nodeId)) {
                    throw new HttpError('node_id 不合法（须 sec_/col_/blk_/el_ 前缀 4..40 字）', 422, 'VALIDATION');
                }
                $label = is_string($in['label'] ?? null) ? trim($in['label']) : '';
                return match ($type) {
                    'template' => self::shapeSnapshot(ElementTemplates::snapshotModule($sid, $tid, $nodeId, $label)),
                    'page_design' => self::shapeSnapshot(PageDesign::snapshotModule($sid, $tid, $nodeId, $label)),
                    'entry_blocks' => self::entrySnapshotModule($sid, $tid, $nodeId, $label),
                };

            case 'element_snapshots_list':
                $type = self::assertMcpTargetType($in);
                $tid = (string) ($in['target_id'] ?? '');
                $ref = trim((string) ($in['target_ref'] ?? ''));
                $ref = ElementRevisions::cleanTargetRef($ref);
                $rows = match ($type) {
                    'template' => ElementTemplates::listModuleRevisions($sid, $tid, $ref),
                    'page_design' => PageDesign::listModuleRevisions($sid, $tid, $ref),
                    'entry_blocks' => ElementRevisions::listFor($sid, 'entry_blocks', $tid, $ref),
                };
                $out = [];
                foreach ($rows as $r) {
                    $out[] = [
                        'id' => (string) ($r['id'] ?? ''),
                        'target_ref' => (string) ($r['target_ref'] ?? ''),
                        'rev' => (int) ($r['rev'] ?? 0),
                        'label' => (string) ($r['label'] ?? ''),
                        'created_at' => (string) ($r['created_at'] ?? ''),
                    ];
                }
                return ['target_type' => $type, 'target_id' => $tid, 'target_ref' => $ref, 'revisions' => $out];

            case 'element_snapshot_restore':
                $type = self::assertMcpTargetType($in);
                $tid = (string) ($in['target_id'] ?? '');
                $rid = (string) ($in['revision_id'] ?? '');
                if ($rid === '') {
                    throw new HttpError('revision_id 必填', 422, 'VALIDATION');
                }
                $ref = trim((string) ($in['target_ref'] ?? ''));
                if ($ref !== '') {
                    $ref = ElementRevisions::cleanTargetRef($ref);
                }
                if ($ref !== '') {
                    // 模块级恢复
                    return match ($type) {
                        'template' => ['ok' => true, 'template' => self::shapeElementTemplate(ElementTemplates::restoreModule($sid, $tid, $rid, $ref))],
                        'page_design' => ['ok' => true, 'design' => self::shapePageDesign(PageDesign::restoreModule($sid, $tid, $rid, $ref), true)],
                        'entry_blocks' => self::entryRestoreModule($sid, $tid, $rid, $ref),
                    };
                }
                // 全量恢复
                return match ($type) {
                    'template' => ['ok' => true, 'template' => self::shapeElementTemplate(ElementTemplates::restoreRevision($sid, $tid, $rid))],
                    'page_design' => ['ok' => true, 'design' => self::shapePageDesign(PageDesign::restoreRevision($sid, $tid, $rid), true)],
                    'entry_blocks' => self::entryRestoreFull($sid, $tid, $rid),
                };
        }

        throw new HttpError('工具未实现：' . $name, 501, 'TOOL_NOT_IMPLEMENTED');
    }

    private static function assertMcpTargetType(array $in): string
    {
        $type = trim((string) ($in['target_type'] ?? ''));
        if (!in_array($type, ElementRevisions::TARGETS, true)) {
            throw new HttpError('target_type 必须是 ' . implode(' / ', ElementRevisions::TARGETS), 422, 'VALIDATION');
        }
        return $type;
    }

    private static function shapeSnapshot(array $res): array
    {
        $rev = $res['revision'] ?? null;
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'revision_id' => is_array($rev) ? (string) ($rev['id'] ?? '') : '',
            'node_id' => is_array($rev) ? (string) ($rev['node_id'] ?? '') : '',
            'rev' => is_array($rev) ? (int) ($rev['rev'] ?? 0) : 0,
            'label' => is_array($rev) ? (string) ($rev['label'] ?? '') : '',
        ];
    }

    /** 条目正文模块级快照：写 target_ref=nodeId 的 entry_blocks 修订；不动 entries.rev */
    private static function entrySnapshotModule(string $sid, string $eid, string $nodeId, string $label): array
    {
        $entry = Entries::get($sid, $eid);
        $blocks = Blocks::documentOf($entry);
        $payload = ElementDocument::nodePayloadById($blocks, $nodeId);
        if ($payload === null) {
            throw new HttpError('节点不存在：' . $nodeId, 404, 'NODE_NOT_FOUND');
        }
        ElementRevisions::record($sid, 'entry_blocks', $eid, (int) $entry['rev'], $payload, [], $label !== '' ? $label : 'module_snapshot', $nodeId);
        $rows = ElementRevisions::listFor($sid, 'entry_blocks', $eid, $nodeId);
        $latest = $rows !== [] ? $rows[0] : null;
        Audit::log('entry_blocks.mcp_snapshot_module', $sid, 'entry', $eid, ['node_id' => $nodeId]);
        return self::shapeSnapshot(['ok' => true, 'revision' => $latest !== null ? [
            'id' => (string) $latest['id'],
            'node_id' => (string) ($latest['target_ref'] ?? ''),
            'rev' => (int) $latest['rev'],
            'label' => (string) ($latest['label'] ?? ''),
        ] : null]);
    }

    /** 条目正文模块级恢复：把快照节点替换回当前 blocks 并 CAS 写回 + 全量修订 */
    private static function entryRestoreModule(string $sid, string $eid, string $rid, string $nodeId): array
    {
        $revision = ElementRevisions::find($sid, 'entry_blocks', $eid, $rid, $nodeId);
        if ($revision === null) {
            throw new HttpError('修订不存在', 404, 'NOT_FOUND');
        }
        $entry = Entries::get($sid, $eid);
        $blocks = Blocks::documentOf($entry);
        $payload = is_array($revision['doc'] ?? null) ? $revision['doc'] : [];
        $node = is_array($payload['node'] ?? null) ? $payload['node'] : null;
        if ($node === null) {
            throw new HttpError('修订无节点载荷', 422, 'NO_PAYLOAD');
        }
        if (!ElementDocument::replaceNodeById($blocks, $nodeId, $node)) {
            throw new HttpError('节点已不在文档中，无法恢复：' . $nodeId, 409, 'NODE_MISSING');
        }
        $blocks = Blocks::normalizeDocument($blocks);
        $newRev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($newRev === false) {
            throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
        }
        ElementRevisions::record($sid, 'entry_blocks', $eid, (int) $newRev, ElementDocument::fromEntryBlocks($blocks), [], 'restore_module');
        Audit::log('entry_blocks.mcp_restore_module', $sid, 'entry', $eid, ['revision_id' => $rid, 'node_id' => $nodeId]);
        return ['ok' => true, 'entry_id' => $eid, 'rev' => (int) $newRev, 'node_id' => $nodeId];
    }

    /** 条目正文全量恢复：走 Blocks::saveDocument + ElementRevisions */
    private static function entryRestoreFull(string $sid, string $eid, string $rid): array
    {
        $revision = ElementRevisions::find($sid, 'entry_blocks', $eid, $rid);
        if ($revision === null) {
            throw new HttpError('修订不存在', 404, 'NOT_FOUND');
        }
        $entry = Entries::get($sid, $eid);
        $blocks = ElementDocument::toEntryBlocks(is_array($revision['doc'] ?? null) ? $revision['doc'] : []);
        $newRev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($newRev === false) {
            throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
        }
        ElementRevisions::record($sid, 'entry_blocks', $eid, (int) $newRev, ElementDocument::fromEntryBlocks($blocks), [], 'restore');
        Audit::log('entry_blocks.mcp_restore', $sid, 'entry', $eid, ['revision_id' => $rid]);
        return ['ok' => true, 'entry_id' => $eid, 'rev' => (int) $newRev];
    }

    private static function shapeMedia(array $m): array
    {
        return [
            'id' => (string) ($m['id'] ?? ''),
            'filename' => (string) ($m['filename'] ?? ''),
            'mime' => (string) ($m['mime'] ?? ''),
            'size' => (int) ($m['size'] ?? 0),
            'width' => isset($m['width']) && $m['width'] !== null ? (int) $m['width'] : null,
            'height' => isset($m['height']) && $m['height'] !== null ? (int) $m['height'] : null,
            'status' => (string) ($m['status'] ?? 'ready'),
            'locale' => $m['locale'] ?? null,
            'url' => '/media/' . rawurlencode((string) ($m['id'] ?? '')),
            'download_url' => '/media/' . rawurlencode((string) ($m['id'] ?? '')) . '/file',
            'created_at' => (string) ($m['created_at'] ?? ''),
        ];
    }

    private static function storeMediaContent(string $sid, string $filename, string $content, ?string $mime, ?string $locale): array
    {
        $m = Media::storeContent($sid, $filename, $content, $mime);
        if ($locale !== null && $locale !== '') {
            Db::update('media', ['locale' => $locale], 'id = :id', ['id' => (string) $m['id']]);
            $m = Media::get($sid, (string) $m['id']);
        }
        return ['media' => $m, 'reused' => false];
    }

    /* ---------------- 商城（WooCommerce 式）工具出参整形 ---------------- */

    /** 商品出参整形（列表/读/写统一） */
    private static function shapeShopProduct(array $p): array
    {
        return [
            'id' => (string) ($p['id'] ?? ''),
            'slug' => (string) ($p['slug'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'summary' => (string) ($p['summary'] ?? ''),
            'price_cents' => (int) ($p['price_cents'] ?? 0),
            'currency' => (string) ($p['currency'] ?? 'CNY'),
            'sku' => (string) ($p['sku'] ?? ''),
            'stock' => (int) ($p['stock'] ?? -1),
            'weight_g' => (int) ($p['weight_g'] ?? 0),
            'enabled' => (bool) ($p['enabled'] ?? true),
            'sort_order' => (int) ($p['sort_order'] ?? 0),
            'attrs' => json_decode((string) ($p['attrs_json'] ?? '{}'), true) ?: [],
            'images' => Shop::images($p),
            'category_id' => (string) ($p['category_id'] ?? ''),
            'product_type' => (string) ($p['product_type'] ?? ''),
            'tags' => Shop::tags($p),
            'vendor' => (string) ($p['vendor'] ?? ''),
            'low_stock_threshold' => (int) ($p['low_stock_threshold'] ?? 0),
            'allow_backorder' => (bool) ($p['allow_backorder'] ?? false),
            'meta_title' => (string) ($p['meta_title'] ?? ''),
            'meta_description' => (string) ($p['meta_description'] ?? ''),
            'translations' => Shop::translations((string) ($p['site_id'] ?? ''), (string) ($p['id'] ?? '')),
            'related' => Shop::relatedIds($p),
            'options' => Shop::options($p),
            'variants' => array_map(static fn(array $v): array => [
                'id' => (string) $v['id'],
                'options' => $v['options'] ?? [],
                'label' => (string) $v['label'],
                'price_cents' => (int) $v['price_cents'],
                'sku' => (string) $v['sku'],
                'stock' => (int) $v['stock'],
                'weight_g' => (int) $v['weight_g'],
                'enabled' => (bool) $v['enabled'],
            ], Shop::variants((string) ($p['site_id'] ?? ''), (string) ($p['id'] ?? ''))),
            'created_at' => (string) ($p['created_at'] ?? ''),
            'updated_at' => (string) ($p['updated_at'] ?? ''),
        ];
    }

    /** 运费分区出参整形 */
    private static function shapeShopShippingZone(array $z): array
    {
        return [
            'id' => (string) ($z['id'] ?? ''),
            'name' => (string) ($z['name'] ?? ''),
            'cities' => Shop::cleanCities((string) ($z['cities'] ?? '')),
            'mode' => (string) ($z['mode'] ?? 'flat'),
            'flat_cents' => (int) ($z['flat_cents'] ?? 0),
            'per_item_cents' => (int) ($z['per_item_cents'] ?? 0),
            'per_kg_cents' => (int) ($z['per_kg_cents'] ?? 0),
            'free_threshold_cents' => (int) ($z['free_threshold_cents'] ?? 0),
            'sort_order' => (int) ($z['sort_order'] ?? 0),
            'enabled' => (bool) ($z['enabled'] ?? true),
        ];
    }

    /** 商品分类出参整形 */
    private static function shapeShopCategory(array $c): array
    {
        return [
            'id' => (string) ($c['id'] ?? ''),
            'parent_id' => (string) ($c['parent_id'] ?? ''),
            'slug' => (string) ($c['slug'] ?? ''),
            'name' => (string) ($c['name'] ?? ''),
            'description' => (string) ($c['description'] ?? ''),
            'sort_order' => (int) ($c['sort_order'] ?? 0),
            'enabled' => (bool) ($c['enabled'] ?? true),
            'depth' => (int) ($c['depth'] ?? 0),
        ];
    }

    /** 优惠券出参整形 */
    private static function shapeShopCoupon(array $c): array
    {
        return [
            'id' => (string) ($c['id'] ?? ''),
            'code' => (string) ($c['code'] ?? ''),
            'type' => (string) ($c['type'] ?? 'fixed'),
            'value' => (int) ($c['value'] ?? 0),
            'min_total_cents' => (int) ($c['min_total_cents'] ?? 0),
            'max_uses' => (int) ($c['max_uses'] ?? 0),
            'used_count' => (int) ($c['used_count'] ?? 0),
            'per_customer_limit' => (int) ($c['per_customer_limit'] ?? 0),
            'applies_to' => (string) ($c['applies_to'] ?? 'all'),
            'applies_ids' => json_decode((string) ($c['applies_ids'] ?? '[]'), true) ?: [],
            'auto' => (bool) ($c['auto'] ?? false),
            'starts_at' => $c['starts_at'] ?? null,
            'ends_at' => $c['ends_at'] ?? null,
            'enabled' => (bool) ($c['enabled'] ?? true),
        ];
    }

    /** 捆绑出参整形 */
    private static function shapeShopBundle(array $b): array
    {
        return [
            'id' => (string) ($b['id'] ?? ''),
            'main_product_id' => (string) ($b['main_product_id'] ?? ''),
            'child_product_ids' => json_decode((string) ($b['child_product_ids'] ?? '[]'), true) ?: [],
            'bundle_price_cents' => (int) ($b['bundle_price_cents'] ?? 0),
            'discount_cents' => (int) ($b['discount_cents'] ?? 0),
            'name' => (string) ($b['name'] ?? ''),
            'enabled' => (bool) ($b['enabled'] ?? true),
            'created_at' => (string) ($b['created_at'] ?? ''),
        ];
    }

    /** 订阅出参整形 */
    private static function shapeShopSubscription(array $s): array
    {
        return [
            'id' => (string) ($s['id'] ?? ''),
            'product_id' => (string) ($s['product_id'] ?? ''),
            'customer_email' => (string) ($s['customer_email'] ?? ''),
            'customer_name' => (string) ($s['customer_name'] ?? ''),
            'amount_cents' => (int) ($s['amount_cents'] ?? 0),
            'currency' => (string) ($s['currency'] ?? 'CNY'),
            'interval' => (string) ($s['interval'] ?? 'month'),
            'status' => (string) ($s['status'] ?? 'active'),
            'current_period_end' => $s['current_period_end'] !== null ? (string) $s['current_period_end'] : null,
            'next_charge_at' => $s['next_charge_at'] !== null ? (string) $s['next_charge_at'] : null,
            'created_at' => (string) ($s['created_at'] ?? ''),
        ];
    }

    /** 订单出参整形（含商品行快照） */
    private static function shapeShopOrder(array $o): array
    {
        $items = [];
        foreach ((array) ($o['items'] ?? []) as $it) {
            $items[] = [
                'product_id' => (string) ($it['product_id'] ?? ''),
                'product_name' => (string) ($it['product_name'] ?? ''),
                'sku' => (string) ($it['sku'] ?? ''),
                'unit_price_cents' => (int) ($it['unit_price_cents'] ?? 0),
                'qty' => (int) ($it['qty'] ?? 1),
                'line_total_cents' => (int) ($it['line_total_cents'] ?? 0),
            ];
        }
        return [
            'id' => (string) ($o['id'] ?? ''),
            'order_no' => (string) ($o['order_no'] ?? ''),
            'status' => (string) ($o['status'] ?? 'pending'),
            'buyer_name' => (string) ($o['buyer_name'] ?? ''),
            'buyer_email' => (string) ($o['buyer_email'] ?? ''),
            'buyer_phone' => (string) ($o['buyer_phone'] ?? ''),
            'ship_city' => (string) ($o['ship_city'] ?? ''),
            'ship_province' => (string) ($o['ship_province'] ?? ''),
            'ship_country' => (string) ($o['ship_country'] ?? ''),
            'ship_address' => (string) ($o['ship_address'] ?? ''),
            'coupon_code' => (string) ($o['coupon_code'] ?? ''),
            'gift_card_code' => (string) ($o['gift_card_code'] ?? ''),
            'items_total_cents' => (int) ($o['items_total_cents'] ?? 0),
            'discount_cents' => (int) ($o['discount_cents'] ?? 0),
            'shipping_cents' => (int) ($o['shipping_cents'] ?? 0),
            'tax_cents' => (int) ($o['tax_cents'] ?? 0),
            'gateway' => (string) ((json_decode((string) ($o['payment_json'] ?? ''), true) ?: [])['gateway'] ?? ''),
            'refunded_cents' => (int) ($o['refunded_cents'] ?? 0),
            'total_cents' => (int) ($o['total_cents'] ?? 0),
            'tracking_no' => (string) ($o['tracking_no'] ?? ''),
            'created_at' => (string) ($o['created_at'] ?? ''),
            'items' => $items,
        ];
    }

    private static function maskSecret(string $secret): string
    {
        $secret = trim($secret);
        if ($secret === '') {
            return '';
        }
        $len = strlen($secret);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($secret, 0, 3) . str_repeat('*', min(12, max(0, $len - 6))) . substr($secret, -3);
    }

    private static function shapeAsset(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'ref' => (string) ($row['ref'] ?? ''),
            'kind' => (string) ($row['kind'] ?? 'file'),
            'name' => (string) ($row['name'] ?? ''),
            'media_id' => $row['media_id'] ?? null,
            'external_url' => $row['external_url'] ?? null,
            'mime' => (string) ($row['mime'] ?? ''),
            'size' => (int) ($row['size'] ?? 0),
            'sha256' => $row['sha256'] ?? null,
            'version_label' => $row['version_label'] ?? null,
            'status' => (string) ($row['status'] ?? 'active'),
            'entry_id' => $row['entry_id'] ?? null,
            'locale' => $row['locale'] ?? null,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * 取入参：规范名优先，其次兼容别名。
     * 术语统一后，旧参数名（pool_key / origin_id / soul_id…）只作为别名接受。
     */
    private static function arg(array $in, string $canonical, array $aliases = []): mixed
    {
        if (array_key_exists($canonical, $in)) {
            return $in[$canonical];
        }
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $in)) {
                return $in[$alias];
            }
        }
        return null;
    }

    /** 必填入参（字符串），缺失时抛 VALIDATION */
    private static function argStr(array $in, string $canonical, array $aliases = [], string $label = ''): string
    {
        $v = self::arg($in, $canonical, $aliases);
        $s = is_scalar($v) ? trim((string) $v) : '';
        if ($s === '') {
            throw new HttpError(($label !== '' ? $label : $canonical) . '不能为空', 422, 'VALIDATION');
        }
        return $s;
    }

    private static function shapeSlot(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'ref' => (string) ($row['ref'] ?? ''),
            'slot_ref' => (string) ($row['ref'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'status' => (string) ($row['status'] ?? 'active'),
            'note' => $row['note'] ?? null,
            'url' => '/r/' . rawurlencode((string) ($row['ref'] ?? '')),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    private static function shapeResponse(array $row): array
    {
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        $conditions = json_decode((string) ($row['conditions_json'] ?? '{}'), true);
        $parentId = (string) ($row['parent_id'] ?? '');
        return [
            'id' => (string) ($row['id'] ?? ''),
            'slot_id' => (string) ($row['slot_id'] ?? ''),
            'type' => (string) ($row['type'] ?? 'html'),
            'name' => (string) ($row['name'] ?? ''),
            'status' => (string) ($row['status'] ?? 'draft'),
            'priority' => (int) ($row['priority'] ?? 100),
            'weight' => (int) ($row['weight'] ?? 100),
            'is_fallback' => (int) ($row['is_fallback'] ?? 0) === 1,
            'group_key' => $row['group_key'] ?? null,
            'parent_id' => $parentId,
            'origin_id' => $parentId,
            'role' => $parentId === '' ? 'origin' : 'derivative',
            'payload' => is_array($payload) ? $payload : new stdClass(),
            'conditions' => is_array($conditions) ? $conditions : ['all' => []],
            'hit_count' => (int) ($row['hit_count'] ?? 0),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private static function resolveSlot(string $sid, string $refOrId): array
    {
        $key = trim($refOrId);
        if ($key === '') {
            throw new HttpError('缺少 slot（投放位 ref 或 ID；别名 slot_ref）', 422, 'VALIDATION');
        }
        if (preg_match('#^[A-Za-z0-9._-]{1,64}$#', $key)) {
            $row = ResponsePool::slot($sid, $key);
        } else {
            $row = Db::one('SELECT * FROM response_slots WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$key, $sid]);
        }
        if ($row === null) {
            throw new HttpError('投放位不存在：' . $key, 404, 'SLOT_NOT_FOUND');
        }
        return $row;
    }

    private static function shapeElementTemplate(array $tpl): array
    {
        return [
            'id' => (string) ($tpl['id'] ?? ''),
            'kind' => (string) ($tpl['kind'] ?? 'library'),
            'type' => (string) ($tpl['type'] ?? ''),
            'name' => (string) ($tpl['name'] ?? ''),
            'doc' => is_array($tpl['doc'] ?? null) ? $tpl['doc'] : [],
            'settings' => is_array($tpl['settings'] ?? null) ? $tpl['settings'] : [],
            'conditions' => is_array($tpl['conditions'] ?? null) ? $tpl['conditions'] : [],
            'status' => (string) ($tpl['status'] ?? 'draft'),
            'priority' => (int) ($tpl['priority'] ?? 100),
            'rev' => (int) ($tpl['_rev'] ?? 1),
            'created_at' => (string) ($tpl['created_at'] ?? ''),
            'updated_at' => (string) ($tpl['updated_at'] ?? ''),
        ];
    }

    private static function shapePageDesign(array $pd, bool $full = false): array
    {
        $out = [
            'id' => (string) ($pd['id'] ?? ''),
            'name' => (string) ($pd['name'] ?? ''),
            'slug' => (string) ($pd['slug'] ?? ''),
            'status' => (string) ($pd['status'] ?? 'draft'),
            'rev' => (int) ($pd['_rev'] ?? 1),
            'home' => (string) ($pd['slug'] ?? '') === PageDesign::HOME_SLUG,
            'updated_at' => (string) ($pd['updated_at'] ?? ''),
        ];
        if ($full) {
            $doc = json_decode((string) ($pd['blocks_json'] ?? '{}'), true);
            $out['doc'] = is_array($doc) ? (isset($doc['sections']) ? $doc : ElementDocument::normalizeDoc($doc)) : ['version' => 2, 'sections' => []];
            $settings = json_decode((string) ($pd['settings_json'] ?? '{}'), true);
            $out['settings'] = is_array($settings) ? $settings : [];
        }
        return $out;
    }

    private static function shapeTemplate(array $tpl): array
    {
        return [
            'id' => (string) ($tpl['id'] ?? ''),
            'key' => (string) ($tpl['key'] ?? ''),
            'name' => (string) ($tpl['name'] ?? ''),
            'tokens' => $tpl['tokens'] ?? Templates::defaults(),
            'body' => (string) ($tpl['body'] ?? ''),
            'css' => (string) ($tpl['css'] ?? ''),
            'layout' => (string) ($tpl['layout'] ?? 'default'),
        ];
    }

    private static function shapeCollection(array $col): array
    {
        return [
            'slug' => $col['slug'],
            'name' => $col['name'],
            'kind' => $col['kind'],
            'url_pattern' => $col['url_pattern'] ?? null,
            'entry_count' => $col['entry_count'] ?? null,
            'fields' => array_map(static fn(array $f): array => [
                'slug' => $f['slug'],
                'label' => $f['label'],
                'type' => $f['type'],
                'required' => (int) ($f['required'] ?? 0),
            ], $col['fields'] ?? []),
        ];
    }

    private static function readResource(string $uri): array
    {
        if ($uri !== 'anglersites://skills.md') {
            throw new HttpError('未知资源：' . $uri, 404, 'RESOURCE_NOT_FOUND');
        }
        return ['contents' => [[
            'uri' => $uri,
            'mimeType' => 'text/markdown',
            'text' => self::skillsMarkdown(self::baseUrl()),
        ]]];
    }

    public static function baseUrl(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return rtrim((string) Env::get('APP_URL'), '/');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        return ($https ? 'https://' : 'http://') . $host;
    }

    private static function auth(string $scope): array
    {
        $tok = Auth::bearer();
        if ($tok) {
            Scope::assert($tok['scopes'], $scope);
            $cred = $tok;
        } else {
            // 账号 + 密码：HTTP Basic（邮箱:密码），可用 ?site=<slug> 指定站点，否则取该账号第一个站点
            $basic = self::basicCredentials();
            if ($basic === null) {
                throw new HttpError('鉴权失败：' . self::bearerFailReason(), 401, 'UNAUTHENTICATED');
            }
            [$email, $password] = $basic;
            $u = Db::one('SELECT * FROM users WHERE lower(email) = ?', [strtolower(trim($email))]);
            if (!$u || !password_verify($password, (string) ($u['password_hash'] ?? '')) || (string) ($u['status'] ?? '') !== 'active') {
                throw new HttpError('账号或密码不正确', 401, 'BAD_CREDENTIALS');
            }
            $defaultSite = null;
            $slug = trim((string) (Req::query('site') ?? ''));
            if ($slug !== '') {
                $defaultSite = Db::one('SELECT s.* FROM sites s JOIN site_members m ON m.site_id = s.id WHERE s.slug = ? AND m.user_id = ? AND s.deleted_at IS NULL', [$slug, $u['id']]);
            }
            if ($defaultSite === null) {
                $defaultSite = Db::one('SELECT s.* FROM sites s JOIN site_members m ON m.site_id = s.id WHERE m.user_id = ? AND s.deleted_at IS NULL ORDER BY s.created_at ASC LIMIT 1', [$u['id']]);
            }
            if ($defaultSite === null) {
                throw new HttpError('该账号没有可用站点', 403, 'NO_SITE');
            }
            $scopes = Scope::ALL;
            Scope::assert($scopes, $scope);
            $cred = ['user_id' => (string) $u['id'], 'site_id' => (string) $defaultSite['id'], 'scopes' => $scopes, 'token_id' => null];
        }

        $siteId = (string) $cred['site_id'];
        // 按域名解析站点（平台级开关，默认开）：Host 命中某站点且该凭据用户是其成员 → 用 Host 站点。
        // 这样打 https://<某站域名>/mcp 就会操作该域名的站点，而不用管令牌绑定的是哪个站点。
        if (self::hostSiteEnabled()) {
            $host = trim((string) (Req::header('host') ?? ($_SERVER['HTTP_HOST'] ?? '')));
            if ($host !== '') {
                $hostSite = SiteContext::byHost($host);
                if ($hostSite !== null) {
                    $member = Db::one('SELECT 1 FROM site_members WHERE site_id = ? AND user_id = ?', [(string) $hostSite['id'], (string) $cred['user_id']]);
                    if ($member !== null) {
                        $siteId = (string) $hostSite['id'];
                    }
                }
            }
        }
        $site = Db::one('SELECT * FROM sites WHERE id = ? AND deleted_at IS NULL', [$siteId]);
        if (!$site) {
            throw new HttpError('令牌所属站点不存在', 404, 'SITE_NOT_FOUND');
        }
        return ['token' => $cred, 'site' => $site, 'site_id' => (string) $site['id']];
    }

    /** 平台级开关：MCP 是否按请求域名（Host）解析站点（默认开）。平台设置存 site_id='0'。 */
    private static function hostSiteEnabled(): bool
    {
        $v = Settings::get('0', 'mcp_host_site');
        if ($v === null || $v === '') {
            return true;
        }
        return $v === '1' || $v === 1 || $v === true;
    }

    /**
     * Bearer 鉴权失败时给出可区分的原因：未带头 / 头格式错 / 令牌无效或撤销 / 令牌过期。
     * 便于调用方（智能体/用户）一眼定位是"客户端没发令牌"还是"令牌本身不可用"。
     */
    private static function bearerFailReason(): string
    {
        $h = (string) Req::header('authorization');
        if (trim($h) === '') {
            return '未收到 Authorization 头——客户端没有把 Bearer 令牌带上（检查 MCP 客户端的请求头配置）';
        }
        if (!str_starts_with($h, 'Bearer ')) {
            return 'Authorization 头格式不对——应为 "Bearer <令牌>"';
        }
        $raw = substr($h, 7);
        $row = Db::one('SELECT expires_at FROM api_tokens WHERE token_hash = ?', [hash('sha256', $raw)]);
        if ($row === null) {
            return '令牌无效或已被撤销——请到后台「设置 → API 令牌」重新生成';
        }
        if ($row['expires_at'] !== null && (string) $row['expires_at'] < Str::now()) {
            return '令牌已过期——请重新生成';
        }
        return '令牌鉴权失败';
    }

    private static function basicCredentials(): ?array
    {
        $h = (string) Req::header('authorization');
        if (stripos($h, 'Basic ') !== 0) {
            return null;
        }
        $decoded = base64_decode(substr($h, 6), true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return null;
        }
        [$e, $p] = explode(':', $decoded, 2);
        return [$e, $p];
    }

    /**
     * Meta 一键接入：构造 OAuth authorize_url（meta_oauth_start 与 meta_setup_checklist 共用）。
     * 未配置 META_APP_ID/SECRET 时返回 reason=meta_not_configured（不抛错，供智能体生成 .env 配置块）。
     * @return array{authorize_url:?string,user_id?:string,reason?:string}
     */
    private static function oauthStartFor(string $sid, array $site): array
    {
        if (!AdsMeta::ready()) {
            return ['authorize_url' => null, 'reason' => 'meta_not_configured'];
        }
        // 取站点属主（owner）作为 state 的 user_id；缺 owner 则回退首个成员，再兜底站点 owner_id
        $owner = Db::one(
            'SELECT user_id FROM site_members WHERE site_id = ? AND role = ? ORDER BY created_at ASC LIMIT 1',
            [$sid, 'owner']
        );
        $uid = $owner !== null ? (string) $owner['user_id'] : '';
        if ($uid === '') {
            $first = Db::one(
                'SELECT user_id FROM site_members WHERE site_id = ? ORDER BY created_at ASC LIMIT 1',
                [$sid]
            );
            $uid = $first !== null ? (string) $first['user_id'] : '';
        }
        if ($uid === '') {
            $uid = (string) ($site['owner_id'] ?? '');
        }
        if ($uid === '') {
            throw new HttpError('无法确定 Meta OAuth 发起人（站点无成员）', 422, 'VALIDATION');
        }
        $state = AdsMeta::makeState($sid, $uid);
        return ['authorize_url' => AdsMeta::authorizeUrl($state, AdsMeta::redirectUri()), 'user_id' => $uid];
    }

    /**
     * 多站点管理面：取当前认证账号（用户行），sites_list / site_create / site_domain_add 跨站操作都作用在这个账号名下。
     * PAT → 令牌属主；Basic → 登录用户。
     */
    private static function mcpCurrentUser(string $sid): array
    {
        $tok = Auth::bearer();
        if ($tok !== null) {
            $uid = (string) ($tok['user_id'] ?? '');
            if ($uid !== '') {
                $u = Db::one('SELECT * FROM users WHERE id = ?', [$uid]);
                if ($u !== null) {
                    return $u;
                }
            }
        }
        $basic = self::basicCredentials();
        if ($basic !== null) {
            [$email, $password] = $basic;
            $u = Db::one('SELECT * FROM users WHERE lower(email) = ?', [strtolower(trim($email))]);
            if ($u === null || !password_verify($password, (string) ($u['password_hash'] ?? ''))) {
                throw new HttpError('账号或密码不正确', 401, 'BAD_CREDENTIALS');
            }
            return $u;
        }
        throw new HttpError('缺少凭据', 401, 'UNAUTHENTICATED');
    }

    /** 按 slug 或 id 解析某账号名下的站点（多站点管理：跨站但限账号成员）。 */
    private static function resolveSiteKeyForUser(string $userId, string $key): array
    {
        $key = trim($key);
        if ($key === '') {
            throw new HttpError('缺少站点标识 site', 422, 'VALIDATION');
        }
        $site = Db::one(
            'SELECT s.* FROM sites s JOIN site_members m ON m.site_id = s.id
             WHERE (s.slug = ? OR s.id = ?) AND m.user_id = ? AND s.deleted_at IS NULL',
            [$key, $key, $userId]
        );
        if ($site === null) {
            throw new HttpError('站点不存在或不属于当前账号', 404, 'SITE_NOT_FOUND');
        }
        return $site;
    }

    private static function fail(mixed $id, int $code, string $message, array $data = []): void
    {
        $err = ['code' => $code, 'message' => $message];
        if ($data !== []) {
            $err['data'] = $data;
        }
        Res::json(['jsonrpc' => '2.0', 'id' => $id, 'error' => $err], $code === -32700 ? 400 : 200);
    }
}

/** /skills.md 与公开文档页共用的静态说明 */
final class SkillDoc
{
    public static function markdown(): string
    {
        return Mcp::skillsMarkdown(Mcp::baseUrl());
    }

    /** 公开文档页（不需要登录，方便把链接直接丢给外部智能体） */
    public static function page(array $args): void
    {
        $base = Mcp::baseUrl();
        $md = self::markdown();
        $toolCount = count(Mcp::publicDefinitions());
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>渔夫建站 · 智能体接入文档</title>'
            . '<link rel="stylesheet" href="' . \Str::asset('/assets/app.css') . '"></head><body class="landing-body">'
            . '<main class="landing-wrap docs-wrap"><h1>渔夫建站 · 智能体接入文档</h1>'
            . '<p class="muted">这一页是给智能体看的说明书，也是给人看的：把地址发给智能体，它照着装完就能建页面、做模板、设首页。当前开放 '
            . $toolCount . ' 个 MCP 工具。</p>'
            . '<p class="docs-actions">'
            . '<a class="btn btn-primary" href="/skills.md" target="_blank" rel="noopener">打开 /skills.md</a> '
            . '<button class="btn" type="button" data-copy-md>复制全文</button> '
            . '<a class="btn" href="/admin">进入后台</a>'
            . '</p>'
            . '<p class="muted">MCP 地址：<code>' . htmlspecialchars($base, ENT_QUOTES) . '/mcp</code>'
            . '　鉴权：<code>Authorization: Bearer &lt;站点令牌&gt;</code></p>'
            . '<pre class="docs-pre" id="skill-md">' . htmlspecialchars($md, ENT_NOQUOTES) . '</pre>'
            . '</main>'
            . '<script>(function(){var b=document.querySelector("[data-copy-md]");if(!b){return;}'
            . 'b.addEventListener("click",function(){var el=document.getElementById("skill-md");'
            . 'var t=el?el.textContent:"";var done=function(){var o=b.textContent;b.textContent="已复制";'
            . 'setTimeout(function(){b.textContent=o;},1500);};'
            . 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done,done);return;}'
            . 'var ta=document.createElement("textarea");ta.value=t;document.body.appendChild(ta);ta.select();'
            . 'try{document.execCommand("copy");}catch(e){}document.body.removeChild(ta);done();});})();</script>'
            . '</body></html>';
        Res::html($html);
    }

    public static function raw(array $args): void
    {
        Res::header('Content-Type', 'text/markdown; charset=utf-8');
        echo self::markdown();
        exit;
    }
}
