# 实现评审报告：ads-tracking

- 变更：ads-tracking（Google Ads + Meta 广告投放跟踪整合）
- Profile：standard ｜ Base：00fb734 ｜ Target：HEAD（f257ccc）
- 评审方式：只读；v1 规则集覆盖 `*.sql`，PHP 关键改动按 sec/xss/authz/敏感数据/兼容性人工复核

## 评审范围

变更 11 个代码文件 + 文档/openspec 产物。v1 规则集可直接评审的只有 `migrations/019_ads_events.sql`；其余为 `.php`，按维度人工复核（Ads.php、_ads_head.php、_consent.php、/ads/collect、settingsSave）。

## 结论

**gate: PASS**（1 条 low 级 deferred 发现，无阻断问题）

## 分维度发现

### 1. SQL 注入 — PASS
- `019_ads_events.sql` 为静态 DDL（`IF NOT EXISTS`），无动态拼接；应用侧 `Ads::record/pending/markSent/markFailed` 全部走 `Db::q/insert/all/one` 预编译参数。

### 2. 迁移安全 / 兼容性 — PASS
- `019` 纯 `CREATE TABLE/INDEX IF NOT EXISTS`，幂等可重跑；新增索引均为点查/唯一约束，不引入全表扫描。

### 3. XSS — PASS
- `_ads_head.php` 站点 ID 经 `json_encode(..., JSON_HEX_TAG|HEX_AMP|HEX_APOS|HEX_QUOT)` 注入 JS 字面量，防 `</script>` 逃逸。
- `_consent.php` 文案经 `htmlspecialchars(..., ENT_QUOTES)` 输出。
- `settings.php` 广告字段值经 `Str::h()` 转义。

### 4. 越权 / 鉴权 / 滥用 — PASS
- `/ads/collect` 门控：站点 `ads_tracking_enabled` 关闭时拒收（不持久化、不转发）。
- 后台广告配置走 `Auth::assertCsrf()` + `self::ctx()`（guardAccess），并用 `ads_form` 标记隔离，避免保存基本设置时复位 ads_*；写操作 `Audit::log('site.ads.update')`。

### 5. 敏感数据 — PASS（1 low deferred）
- Meta CAPI 转发前对 email/phone 归一后 SHA-256，**不明文传输 PII**。
- 令牌/secret 后台用 `type=password` 打码回显，不进日志/审计明文。
- **ADS-1（low）**：令牌明文存站点 settings（SQLite）；DB 与代码同机，泄露面等同 `.env`，当前单实例可接受，v2 可改环境变量注入或加密列。

### 6. 兼容性 — PASS
- 未开启 `ads_tracking_enabled` 时：前台不注入任何像素/收集脚本；`/ads/collect` 拒收。既有站点零变化（`tests/ads_test.php` 覆盖）。

## 测试证据

- `tests/ads_test.php`：28 断言全过（配置门控/总开关关→isEnabled false/event_id 唯一/PII 归一 SHA-256/Meta CAPI 载荷 event_id 去重+action_source+test_event_code/GA4 MP client_id+event_id/未启用不转发/令牌打码/ads_form 门控）。
- `scripts/verify.sh 8100`：**VERIFY PASSED**（含 ads_test 28 项 + 既有全量 156 项，0 fail）。
- `php -l`（build_command）：全量语法检查通过。
