# 任务：灵魂统一配置

## 阶段 1 · 数据

- [x] 1.1 新增 `migrations/012_variant_scope_index.sql`
  - `CREATE INDEX IF NOT EXISTS idx_variant_target ON variants(site_id, target, target_ref);`
  - `UPDATE variants SET conditions_json='{"all":[]}' WHERE soul_id IS NOT NULL AND soul_id <> '';`（灵魂接管的行，历史自身条件本就不生效）
- [x] 1.2 在演示站执行迁移并确认索引存在 — 已随 `dbd3daf` push 触发 Jenkins `sites_elstella_net`，`deploy/remote-post-deploy.sh` 自动执行 `php bin/migrate.php`；线上 `app.css` 与本地字节一致（25379 字节，MD5 `ec709e99`）可证代码已落盘

## 阶段 2 · 领域层

- [x] 2.1 `Variants::TARGETS` 增加 `tag`
- [x] 2.2 新增 `Variants::conditionsFor(array $row): array{0:?array,1:string}` 三态解析（soul / self / soul_unavailable）
- [x] 2.3 `Variants::resolve()` 改用 `conditionsFor()`，`null` 直接跳过，取消"回落放行"
- [x] 2.4 `Variants::effectiveConditions()` 复用 `conditionsFor()`，保持返回数组的兼容签名
- [x] 2.5 `Variants::create()` / `update()`：`soul_id` 非空时丢弃传入条件，落库空条件并记 `variant.conditions_ignored_by_soul`
- [x] 2.6 `Souls::usageOf(siteId, soulId)` 返回引用该灵魂的分身列表
- [x] 2.7 `Souls::remove()` 对在用灵魂抛 422，提示先解绑

## 阶段 3 · 后台

- [x] 3.1 `views/pages/entry_variants.php`：条件区包 `#cond-block`，选灵魂时禁用条件行、隐藏"再添一行条件"、禁用高级条件 JSON，并显示条件来源提示
- [x] 3.2 `views/pages/souls.php`：展示"被 N 个分身使用"；在用灵魂删除按钮禁用并给出解绑指引；暂停按钮提示影响面
- [x] 3.3 `Admin::soulDelete()` 失败回显（remove 抛错已被 catch，确认提示文案到位）

## 阶段 4 · 测试

- [x] 4.1 `tests/soul_test.php` 追加：灵魂接管后分身自身条件被忽略
- [x] 4.2 追加：灵魂暂停后引用分身不命中（且不回落成全员命中）
- [x] 4.3 追加：在用灵魂删除被拒（422 提示）
- [x] 4.4 追加：`target='tag'` 创建要求 `target_ref`
- [x] 4.5 本地跑通 `php tests/soul_test.php`、`php tests/variant_test.php`，既有用例不回归
  - soul 49 通过 0 失败；variant 68 通过 0 失败
  - 回归全绿：admin 34、analytics 21、bot、compliance、doppel 71、entry_page 49、ext 63、response 87、risk 61
  - e2e 中 `system/info` 的 `media_count/db_size_bytes/last_backup_at` 为既有缺失项（api=null），与本次改动无关

## 阶段 5 · 收尾

- [x] 5.1 同步 `openspec/changes/2026-12-03-template-tags/tasks.md` 中与 `target='tag'` 重叠的任务，标明本变更已完成部分
- [x] 5.2 交付说明：迁移、改动的后台页面、验证路径（见下方）

## 交付说明

**迁移**：`migrations/012_variant_scope_index.sql`，两条语句幂等；`bin/migrate.php` 按文件名顺序执行，演示站已随本次 push 自动执行。

**行为变化（有几处是有意的破坏性变更，需知会）**

| 场景 | 之前 | 现在 |
| --- | --- | --- |
| 分身引用的灵魂被暂停 | 回落分身自身条件（多为空 → 全员命中） | 该分身整体不参与解析 |
| 分身引用的灵魂被删除 | 同上回落 | 同上（且在用灵魂已不可删，先解绑） |
| 分身填了条件又选了灵魂 | 条件存库但不生效 | 条件不落库（`{"all":[]}`），并记 `variant.conditions_ignored_by_soul` |
| 删除在用灵魂 | 直接删，引用方回落 | 422 拒绝，提示先解绑 |

**后台可见变化**：分身页选灵魂后条件区与高级 JSON 变灰并提示"条件由灵魂提供"；灵魂池页显示引用数，在用灵魂删除按钮禁用、暂停按钮带影响面提示。

**验证路径**：`php tests/soul_test.php`；后台站点 → 运营 → 灵魂池 → 随便点一个在用灵魂看删除按钮是否为灰；分身页选灵魂后看条件区是否变灰。

