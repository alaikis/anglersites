---
change: shortuuid-primary-keys
design-doc: docs/superpowers/specs/2026-12-05-shortuuid-primary-keys-design.md
base-ref: da4a77b48012c76d2be6b6b8ccc5300432f473e9
archived-with: 2026-12-05-shortuuid-primary-keys
---

# shortuuid 主键改造 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 把主键从 ULID 切到 shortuuid（base57），并把存量 13 表主键 + 全部外键全量迁移为 shortuuid。

**Architecture:** 新增 `Str::shortuuid()`（base57 编码 16 字节随机），`Str::ulid()` 作别名；全量替换 38 处生成点；独立脚本 `bin/remap-ids.php` 在单事务内重映射存量主键与外键。

**Tech Stack:** PHP 8.3、SQLite、自研测试脚本（`ok()` + 临时库副本）。

**Spec:** `openspec/changes/shortuuid-primary-keys/specs/primary-key-scheme/spec.md`；设计 `docs/superpowers/specs/2026-12-05-shortuuid-primary-keys-design.md`。

## Global Constraints

- 零依赖：自实现 base57；字母表 `23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz`（无 `0OIl`），输出 21–23 字符。
- 主键列类型保持 `TEXT`；不改 schema。
- 迁移 MUST：单事务、`PRAGMA foreign_keys=OFF`、迁移后 `PRAGMA foreign_key_check` 为空、行数不变、幂等（标记文件）、前置备份。
- 注释/文案中文，匹配现有 `app/` 风格。

## Review Focus

- base57 编码对大整数的正确性（16 字节 → ~22 字符，无前导 0 丢位）→ Task 1。
- 迁移后悬空外键/重复主键 → Task 4。
- 迁移幂等（二次运行无变化）→ Task 4。
- 迁移中断回滚 → Task 4。
- 生成点遗漏（仍有 `Str::ulid(` 调用）→ Task 2。

archived-with: 2026-12-05-shortuuid-primary-keys
---

### Task 1: `Str::shortuuid()` 生成器 + `ulid()` 别名

**Files:**
- Modify: `app/Support.php`（`Str` 类，`ulid()` 附近 ~163 行）
- Test: `tests/shortuuid_test.php`（新建）

**Interfaces:**
- Produces: `Str::shortuuid(): string`（base57，21–23 字符）；`Str::ulid(): string` 改为 `return self::shortuuid();`。

- [ ] **Step 1: 写失败测试** `tests/shortuuid_test.php`：`Support.php` 引导；断言 `strlen(Str::shortuuid())` 在 21..23；首字符 ∈ 字母表；1000 次抽样去重后仍 1000 个；`Str::ulid()` 输出同字符集同长度。
- [ ] **Step 2: 运行确认失败** `php tests/shortuuid_test.php` → FAIL（`shortuuid` 未定义）。
- [ ] **Step 3: 实现** 在 `Str` 加 `const SHORT_ALPHABET`（57 字符）与 `shortuuid()`：`random_bytes(16)` 转大整数，循环取模 57 拼串，前导不足补该字母表首字符到长度 ≥21；`ulid()` 返回 `self::shortuuid()`。
- [ ] **Step 4: 运行确认通过** `php tests/shortuuid_test.php` → PASS。

### Task 2: 全量替换生成点

**Files:**
- Modify: 15 个 `app/**.php` 中 38 处 `Str::ulid()` → `Str::shortuuid()`（Repo/Souls/Variants/Access/Compliance/Templates/Taxonomy/Routes/Storage/ResponsePool/Doppelganger/Ai/AiAdmin/Auth/Support）
- Test: `tests/shortuuid_test.php`（追加）

**Interfaces:**
- Consumes: `Str::shortuuid()`（Task 1）。

- [ ] **Step 1: 追加测试**：用 `Sites::create()`、`Collections::create()`、`Entries::create()`、`Souls::create()`、`Variants::create()` 各建一条，断言返回 `id` 均为 base57 且长度 21–23。
- [ ] **Step 2: 运行确认失败** `php tests/shortuuid_test.php` → FAIL（现为 ULID）。
- [ ] **Step 3: 实现** 全局把 `Str::ulid(` 替换为 `Str::shortuuid(`（保留 `ulid()` 定义本身）；检查 `data/schema.sql`/seed 中写死的 id 字面量（若有）改为 shortuuid。
- [ ] **Step 4: 运行确认通过** `php tests/shortuuid_test.php` → PASS；`grep -rn "Str::ulid(" app` 仅剩 `Support.php` 的别名定义。

### Task 3: 主键冲突重试

**Files:**
- Modify: `app/Repo.php`（`Sites::create`/`Collections::create`/`Entries::create` 等插入封装）

**Interfaces:**
- Produces: 生成 id 冲突时用新 shortuuid 重试一次（捕获唯一约束异常）。

- [ ] **Step 1: 写测试**：模拟一次冲突（预插一条同 id 或用可注入生成器）断言最终写入成功且 id 不同；若难以模拟，用 `Db` 捕获 PDOException 的封装函数单测。
- [ ] **Step 2: 运行确认失败**。
- [ ] **Step 3: 实现**：抽出 `withUniqueId(callable $make): string` 或等效重试包装。
- [ ] **Step 4: 运行确认通过**。

### Task 4: 存量迁移脚本 `bin/remap-ids.php` + 迁移测试

**Files:**
- Create: `bin/remap-ids.php`
- Test: `tests/shortuuid_migrate_test.php`

**Interfaces:**
- Consumes: `Support.php`（Db/Str）、`data/schema.sql`（解析 FK）。
- Produces: CLI 脚本：备份 → 解析 FK 图 → `foreign_keys=OFF` 事务重映射 → `foreign_key_check` → 写标记 `data/.shortuuid_migrated`。

- [ ] **Step 1: 写测试** `tests/shortuuid_migrate_test.php`：拷贝开发库到临时库；记录各表行数；`exec php bin/remap-ids.php --db=<tmp>`；断言行数不变、`PRAGMA foreign_key_check` 为空、所有 id 为 base57、二次运行输出"已迁移"且数据零变化。
- [ ] **Step 2: 运行确认失败**（脚本不存在）。
- [ ] **Step 3: 实现 `bin/remap-ids.php`**：解析 `data/schema.sql` 的 `REFERENCES <parent>(<col>)`；对每个 `id TEXT PRIMARY KEY` 表两阶段（先建 old→new 映射并改父表，再改所有子表 FK 列）；单事务 + `foreign_keys=OFF`；`foreign_key_check` 非空即回滚非零退出；备份到 `data/backup/`；幂等标记。
- [ ] **Step 4: 运行确认通过** `php tests/shortuuid_migrate_test.php` → PASS。

### Task 5: 全量回归

**Files:**
- 无新增

- [ ] **Step 1: 跑现有测试**（可脱机者）：`php tests/access_test.php`、`php tests/variant_test.php`、`php tests/migrate_test.php`、`php tests/shortuuid_test.php`、`php tests/shortuuid_migrate_test.php`。断言全绿；server 依赖者 SKIP/既有失败需说明。
- [ ] **Step 2: 抽查按 id 的 CRUD/路由**（用夹具建 site→collection→entry 并 publicFind/更新）。

archived-with: 2026-12-05-shortuuid-primary-keys
---

## 提交策略（Impetus 覆盖）

本计划不含逐任务 commit。全部任务完成、Task 5 验收、通过实现评审窗口后，按 `impetus/reference/commit-convention.md` 做一次变更级 build 提交。`issue_id` 为 null，最终提交方式由用户在评审窗口确认。
