# Verification Report: fix-new-site-entry

- Change: `fix-new-site-entry`（anglercms，分支 `ai/administrator/fix-new-site-entry` → 已本地合入 `main`，提交 `45f84d9`）
- Verified at: 2026-12-28
- Workflow: full（open → design → build → verify）
- Verify mode: full（scale：tasks=5 > 3、delta spec=1）

## Summary

| 检查项 | 结果 | 证据 |
|---|---|---|
| tasks.md 全部勾选 | PASS | 5/5 已勾选（1.1、1.2、2.1、2.2、3.1） |
| 实现匹配 design.md / Design Doc | PASS | 删除 `AuthPages::onboarding()` 早退重定向；视图传 `back` + 文案/返回链接；见 `docs/superpowers/specs/2026-12-28-new-site-entry-design.md` |
| delta spec 场景覆盖（openspec-verify-change） | PASS | `openspec/changes/fix-new-site-entry/specs/site-onboarding/spec.md` 5 个场景实现并测试覆盖；`openspec validate --strict` 通过 |
| proposal 目标满足 | PASS | 已有站点用户 GET /onboarding 200 表单；POST 创建新站并 303 到新站后台；新站进切换菜单；无站点用户与未登录行为不变 |
| Design Doc 存在且关联 change | PASS | frontmatter `impetus_change: fix-new-site-entry` / `role: technical-design` / `canonical_spec: openspec` |
| delta spec ↔ Design Doc 无矛盾 | PASS | 唯一差异：实际重定向为 303（`Res::redirect` 默认 PRG），delta spec 已同步为 302/303 |
| Build 命令 | PASS | `find app views public bin tests -name '*.php' ... php -l` → `BUILD_OK` |
| 专项测试 | PASS | `tests/onboarding_test.php` 15 passed / 0 failed；`tests/admin_test.php` 34 passed / 0 failed；`tests/e2e.php` PASS 156 / FAIL 0 |
| 全量 `bash scripts/verify.sh 8100` | 见下方偏差 | 退出码 1：3 个与本 change 无关的基准测试漂移，已由用户确认接受偏差 |
| 实现评审 gate（impetus-review） | PASS | `openspec/changes/fix-new-site-entry/.impetus/review/run-20261228-135252/`（gate PASS；规则集为 JVM/Java，无可审查文件）；另有 build 阶段独立 subagent 审查：Critical 0，Important 1（提交卫生提示，已随提交处理），Minor 7（deferred） |
| 安全 | PASS | 无硬编码密钥；`back` 由服务端根据当前用户站点 slug 生成并 `rawurlencode` + `Str::h` 转义 |

## 接受偏差（用户已确认）

全量 `bash scripts/verify.sh 8100` 退出码 1，失败项均为**基准提交 `be2dab5` 已有的无关测试漂移**，本 change 未修改相关文件：

1. `tests/preview_layout_test.php:31` —「entryBlocks 预览用 /preview/ 受控路由」：断言 `app/Controllers/Admin.php` 含 `$previewPath = '/preview/' . rawurlencode`，实际写法为 `$editVariant !== null ? ...`；`Admin.php` 本 change 未改动。
2. `tests/elementor_editor_test.php:685` —「条目列表同时提供 编辑(块) / 基础 入口」：断言条目列表含 `?basic=1` 链接，`views/pages/entries.php` 在基准提交 `be2dab5` 与当前均无该链接（该文件在工作区有用户既有的未提交改动，本 change 未触碰）。
3. `tests/elementor_mcp_test.php:340` —「无有效令牌 tools/call 报错」：测试期待错误文案含「未认证」或「凭据」，实际返回「鉴权失败：令牌无效或已被撤销…」（`UNAUTHENTICATED`，401）。本 change 未触碰 MCP 鉴权。

处理：用户在 verify 失败决策点选择「Accept deviation & continue」。影响范围仅限上述 3 个无关测试，不影响本 change 的 onboarding 行为与新增回归测试。

## 分支处理

- 选项（用户选择）：Merge back to main locally
- 执行：在 `ai/administrator/fix-new-site-entry` 提交 `45f84d9 fix(onboarding): 已有站点用户可进入新建站点页 (1.3.046)` → `checkout main` → `merge`（fast-forward）→ 合并后重跑全量 `verify.sh`（结果同上）→ `git branch -d ai/administrator/fix-new-site-entry`
- **未 push**（本地合并；若需发布遵循 AGENTS.md 单一发布链：push main 触发 Jenkins）
- 工作区中与本 change 无关的既有未提交改动（`views/pages/entries.php`、`openspec/changes/template-tags-doc/*` 删除等）保持原样未动

## 备注

- 未提交的既有无关改动与本 change 已隔离在不同文件；本 change 文件随 `45f84d9` 提交。
- VERSION：`1.3.045 → 1.3.046`（第三位小版本 +1）。
- 后续可考虑（deferred minors）：补 `back` href 精确断言、空 CSRF 负例、`$sites` 查询移到 POST 短路之后等（详见 SDD ledger）。
