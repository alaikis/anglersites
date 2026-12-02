---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_10962b37ee8111f1961f525400f8a581
    ReservedCode1: KK0VujiNdHDTs2XFnP7uZG3LLD6fjvJaV6wBcF43bIPsg9vbGbfc09NpiK/M1BZUlttUP07u8r8imanGQsNTZuvsFxN4mBnLq3fD7y7GkrBzVUDN02jECZ3EXTdJLse/2/vnysHJEZN8OpfCCS5jxePyATRpWY9XAxakQlutXHKNxOKhZRT+raIqwBM=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_10962b37ee8111f1961f525400f8a581
    ReservedCode2: KK0VujiNdHDTs2XFnP7uZG3LLD6fjvJaV6wBcF43bIPsg9vbGbfc09NpiK/M1BZUlttUP07u8r8imanGQsNTZuvsFxN4mBnLq3fD7y7GkrBzVUDN02jECZ3EXTdJLse/2/vnysHJEZN8OpfCCS5jxePyATRpWY9XAxakQlutXHKNxOKhZRT+raIqwBM=
---

# 交付说明：动态响应内容池工具箱（response-pool-toolkit）

- 变更编号：`response-pool-toolkit`
- 日期：2026-12-03
- 阶段：五项能力全部实现，控制面 + 前台 + CLI + 回归已闭环
- 归档目录：`openspec/changes/2026-12-03-response-pool-toolkit/`
- 验证结果：`bash scripts/verify.sh 8123` → VERIFY PASSED（432 断言全绿）

## 一、交付范围（用户要求「都做」）

| 编号 | 能力 | 落地情况 |
| --- | --- | --- |
| A | 默认兜底池 + 多组条件过滤池 | 已实现。`responses.group_key` + `response_groups`，组间按优先级竞争、组内按 bucket 稳定轮换、全落空回兜底 |
| B | 广告/审查场景合规技术支持 | 已实现工具侧能力：审核友好预览短签、一致性自查、审计流水、三级状态开关、评分/地域本地化；明确不内建伪装与跨审绕过 |
| C | 模板标签调用体系 | 已实现 7 类标签，走既有 `Shortcodes::render()`，未新增模板语法 |
| D | 类 WordPress 分类 | 已实现 `terms`/`entry_terms`，category 树状 + tag 扁平，前台 `/t/{taxonomy}/{slug}` 归档 |
| E | slug 体系与路由动态渲染 | 已实现 `routes`，五种目标类型，保留字与 slug 冲突检测，`/go/{slug}` 命中计数 |

## 二、新增与改动文件

### 数据层

| 文件 | 内容 |
| --- | --- |
| `migrations/005_response_pool.sql` | `media_assets`、`media_mirrors`、`response_slots`、`responses`、`response_events` + 10 个索引 |
| `migrations/006_groups_taxonomy_routes.sql` | `responses.group_key`、`response_groups`、`terms`、`entry_terms`、`routes` 及唯一索引 |

### 应用层

| 文件 | 内容 |
| --- | --- |
| `app/ResponsePool.php` | `Asset`（资产 + 镜像 + 签名）、`ResponsePool`（槽/条目/分组/解析/分发/下载/预览/自查/流水） |
| `app/Taxonomy.php` | 分类与标签的树、列表、归档取数 |
| `app/Routes.php` | slug 路由创建、校验、条件匹配、分发 |
| `app/Shortcodes.php` | 扩展 `slot/asset/route/term/terms` 标签与 `catalog()` |
| `app/Controllers/Admin.php` | 新增动态响应、分类标签、短链路由三组页面与写操作 |
| `app/Controllers/PublicSite.php` | 分类归档页分发 |
| `public/index.php` | 新增 `/r/{ref}`、`/dl/{ref}`、`/rp/{ref}`、`/go/{slug}` 与后台路由；`/media` 支持 ETag/Range/附件下载 |

### 视图与 CLI

- `views/pages/responses.php`、`taxonomy.php`、`routes.php`、`response_docs.php`
- `views/admin_shell.php`：导航新增「动态响应」「分类标签」「短链路由」
- `bin/response.php`：`asset:add/list`、`mirror:add/list`、`slot:add/list`、`add/list/on/off/rm/test/log`

### 测试

- `tests/response_test.php`（87 断言）、`tests/admin_test.php`（32 断言）
- `scripts/verify.sh`：两个新测试并入全量回归

## 三、后台入口

| 页面 | 路径 |
| --- | --- |
| 动态响应 | `/admin/s/{site}/responses` |
| 字段说明 | `/admin/s/{site}/responses/docs` |
| 分类标签 | `/admin/s/{site}/taxonomy` |
| 短链路由 | `/admin/s/{site}/routes` |

## 四、使用要点

1. 先建响应槽（`main`、`download` 之类），再建资产与条目。
2. 要给同一槽配多套策略时，用 `group_key` 分组：同组内是候选（OR），组间按 `response_groups.priority` 竞争。
3. 每个槽至少要有一条 `is_fallback=1` 的兜底，否则审计会告警「缺兜底」。
4. 页面里直接写标签：`[[slot:main]]`、`[[asset:apk-main]]`、`[[route:promo]]`、`[[term:category/guides list=5]]`。
5. 投放前用预览短签（默认 30 分钟）给审阅方看，不用把后台账号交出去。
6. 需要按地区/分级区隔时，走已有 `geo_rules` 与 `rating`，不要用内容伪装替代合规配置。

## 五、本轮修复

- `Admin::routeToggle()` 使用了 `disabled`，而 `Routes::STATUSES` 为 `active/paused`，导致切换无效；已统一为 `paused`。
- `tests/admin_test.php` 三处造数与鉴权问题已修（`site_members`、`collections` 非法字段、CSRF 令牌取法）。

## 六、已知边界

- 未做线上 CDN 缓存头实测。
- 预览页仅本地验证，未做多浏览器人工走查。
- 代码未提交、未推送；Jenkins `sites_elstella_net` 未触发，演示站未更新。
*（内容由AI生成，仅供参考）*
