---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_4d847c95eefd11f1961f525400f8a581
    ReservedCode1: e/OBPEm6zJ/Vus3tH9xZgYpyj99J4iGrK0Xjmar56gsy+R4eweRdumNg/Acw8761hzjNOHLVSYEOhjw+XAMhQLmWpLzmoHa+xzuL59VwK2p5wDVt1fokw6og2uERsfQku3ExZ7MnLY0iafd1EzcGMYMpvqwcZtFqSp4HpOu77hii7ZGEWytJX+egp2Q=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_4d847c95eefd11f1961f525400f8a581
    ReservedCode2: e/OBPEm6zJ/Vus3tH9xZgYpyj99J4iGrK0Xjmar56gsy+R4eweRdumNg/Acw8761hzjNOHLVSYEOhjw+XAMhQLmWpLzmoHa+xzuL59VwK2p5wDVt1fokw6og2uERsfQku3ExZ7MnLY0iafd1EzcGMYMpvqwcZtFqSp4HpOu77hii7ZGEWytJX+egp2Q=
---

# 交付记录：后台 entries 拆分 + 分身表单化 + 统计零值修复（2026-12-03）

## 一、用户报障
1. `/admin/s/{site}/entries` 一页堆了列表、灵魂、分身、影分身池四块，操作列按钮挤在一起；条目上的「分身」按钮只是锚点，不是真的分身列表。
2. 媒体库、分类没有分身；所有表现内容都该能配分身；普通用户填不了 JSON。
3. `/admin/s/{site}/analytics` 全部为 0。

## 二、本次改动

### 1. entries 页拆分（报障 1）
- `views/pages/entries.php` 重写为纯列表：列 = 内容 / 状态 / 分身 / 更新 / 操作。
- 每条内容的「分身 N」按钮跳独立页 `GET /admin/s/{site}/entries/{id}/variants`（`views/pages/entry_variants.php`）。
- 灵魂条件组独立页 `GET /admin/s/{site}/souls`（`views/pages/souls.php`），显示每个灵魂被多少分身引用。
- 影分身池摘要从 entries 页移除，入口回 `/responses`。
- 保留「快速新建」抽屉与「预览」抽屉入口，主按钮仍是 `btn btn-primary`，不影响既有交互与 `entry_page_test`。

### 2. 分身配置表单化（报障 2 的可交付部分）
- `Variants::conditionsFromRows()`：把 `cond[i][field]/op/value` 行式输入转成 `{"all":[...]}`，多值逗号拆分，`between` 强制两值，`exists/is_true/is_false` 不收值，最后统一走 `Conditions::assert()`。
- `Variants::payloadFromFields()`：按当前集合 `fields` 生成要替换的字段，`number` 转数字、`boolean` 转真假、`json` 走解析。
- 后台新建分身 / 灵魂都用行式表单；高级 `conditions_json` / `payload_json` 折叠保留，填了整套覆盖表单。
- 条件字段下拉直接取 `Context::FIELDS`，机器判定字段仍进不来（合规红线未动）。

### 3. 统计零值修复（报障 3）
- **补埋点**：`PublicSite::render()` 在 Gate 放行后调用 `self::track()`，服务端直接记一条 `Analytics::collect()`；跳过 `/assets`、`/healthz`、`/favicon.ico`；`ANALYTICS_TRACK=0` 可整站关闭。
- **PV upsert**：`analytics_daily` 原来裸 `INSERT`，同路径同日第二次访问撞主键；改为 upsert 累加 `pv`。
- **UV 口径**：`migrations/011_analytics_indexes.sql` 先清理重复行再建 `ux_analytics_sessions_site_day_session(site_id,day,session_hash)` 唯一索引，另补 `analytics_events(site_id,day)`、`analytics_daily(site_id,day)` 查询索引。
- **UV 不再等于 PV**：`Analytics::summary()` / `daily()` 的 UV 改从 `analytics_sessions` 按 站点+天+会话 去重，`analytics_daily` 只承担 PV。
- 机器人流量仍只进 `analytics_events`（`is_bot=1`），不进汇总。

## 三、测试
新增 `tests/analytics_test.php`（21 断言，覆盖埋点写入、同路径二次访问不炸唯一约束、跨页 UV 不重复计、换访客 UV+1、机器人隔离、静态资源不计、后台页非零、唯一索引存在），并入 `scripts/verify.sh`。

全量回归（本地 8100）：

| 测试 | 结果 |
| --- | --- |
| compliance_test | PASS 0 FAIL |
| variant_test | PASS 0 FAIL |
| entry_page_test | 49 PASS / 0 FAIL |
| response_test | PASS 0 FAIL |
| doppel_test | 71 PASS / 0 FAIL |
| bot_test / risk_test | PASS 0 FAIL |
| soul_test | PASS 0 FAIL（断言已随页面拆分更新） |
| admin_test | PASS 0 FAIL |
| analytics_test | 21 PASS / 0 FAIL |
| e2e | PASS 0 FAIL |

## 四、发布与线上验证
- 提交 `b2b071c`，push 到 `origin/main`，Jenkins job `sites_elstella_net` 自动发布；`deploy/remote-post-deploy.sh` 会自动执行 `php bin/migrate.php`，011 随发布应用。
- `sites.elstella.net`：`/` 200、`/healthz` 200、`/login` 200、`/assets/app.css` 200。
- 新路由生效验证（未登录态对照）：`/admin/s/rakreel/souls` → 303 跳登录，`/admin/s/rakreel/entries/abc/variants` → 303 跳登录；对照不存在路径 `/admin/s/rakreel/nonexistent-xyz` → 404。说明新路由已在线上，发布成功。

## 五、遗留
- 分身作用域扩展到 media / term / template 属大改动，按流程单独立项：`openspec/changes/2026-12-03-variant-scope/`（proposal / design / tasks 已就位，表单化部分已在本次交付）。
- 本次未改 `docs/`、`openspec/changes/2026-12-03-risk-score/` 等既有未提交的文件，保持工作区干净。
*（内容由AI生成，仅供参考）*
