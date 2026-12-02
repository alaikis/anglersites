# Verify Report — conditional-content

日期：2026-12-02
命令：`bash scripts/verify.sh 8100`（`.impetus.yaml` 的 `verify_command`）
结果：**VERIFY PASSED**

## 1. 语法检查

`find app views public bin tests -name '*.php' | xargs php -l` → lint ok（无 parse error）。

## 2. 迁移

`php bin/migrate.php` → migrate ok

| 迁移 | 状态 |
| --- | --- |
| 001_init.sql | skip（已应用） |
| 002_templates.sql | skip（已应用） |
| 003_compliance.sql | applied |
| 004_variants.sql | applied |

迁移后表数量 22，新增 `geo_rules`、`compliance_log`、`variants`。

## 3. 专项测试

| 测试 | 结果 |
| --- | --- |
| `tests/compliance_test.php` | PASS 40 / FAIL 0 — COMPLIANCE PASSED |
| `tests/variant_test.php` | PASS 68 / FAIL 0 — VARIANT PASSED |
| `tests/entry_page_test.php` | PASS 49 / FAIL 0 |
| `tests/e2e.php` | PASS 156 / FAIL 0 |

## 4. 出口标准核对

| 阶段 | 出口标准 | 结论 |
| --- | --- | --- |
| P0 | 非 general 分级在 saas_shared 被硬拦截 | 通过（`sensitive + saas_shared 被拒绝`、`被拒绝时库里分级没被改掉`） |
| P0 | `cannabis + US-CA` 放行、`US-UT` 返回 451 | 通过（`US-CA 放行`、`block 用 451 状态码`） |
| P0 | 门禁页不含真实内容 | 通过（`门页不含真实内容`、`门页带 noindex`、`门页不引用站点模板资源`） |
| P0 | 审计不存明文 IP | 通过（`审计的 IP 是摘要不是明文`） |
| P1 | CLI 对固定上下文断言 resolve 结果 | 通过（`bin/variant.php test`，条件命中/降级/兜底断言全绿） |
| P1 | 无变体时线上页面 100% 回退原内容 | 通过（`无变体时详情页 200`、`X-Variant: none`、`正文保持原样`） |
| P1 | 命中变体时正文替换 | 通过（`命中变体后标题换掉`、`正文换掉`、`原始正文不出现`） |

## 5. 未覆盖项

- 后台变体管理 UI 未做（本轮走 `bin/variant.php`），见 tasks 4.1。
- P1.5 年龄门只到「门禁页 + 规则」层，`AgeVerifier` 接口与签名 cookie 未实现，见 tasks 4.2。
- 变体命中报表未做，`hit_count` 仅累计，见 tasks 4.3。

## 6. 风险与回归

- 未配置 `geo_mode`（默认 off）、无变体、`rating=general` 的既有站点行为不变；`e2e` 156 条基线断言未回退可作为证据。
- `variants` 解析为请求级缓存，写入后自动失效；无需重启服务。
