# Impetus Design Handoff

- Change: shortuuid-primary-keys
- Phase: design
- Mode: compact
- Context hash: c62f614b77e7eb460ce4ab6e595b45d2990748bde648b8a791053cc649b49ed0

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/shortuuid-primary-keys/proposal.md

- Source: openspec/changes/shortuuid-primary-keys/proposal.md
- Lines: 1-39
- SHA256: 08eb4930ca747e766f6d263b30651ba4c7623e09ef4e79b166061f189e3753dd

```md
# 提案：主键全面改用 shortuuid（ULID → shortuuid）

## 背景

anglercms 当前所有主键为 `TEXT`，统一由 `Str::ulid()` 生成（26 位 Crockford Base32），全仓 **38 处调用、15 个文件**；`data/schema.sql` 中 **13 张表**为 `id TEXT PRIMARY KEY`，外键集中在 `users / sites / collections / entries / media`（`REFERENCES ...(id)`）。用户要求**全面改用 shortuuid** 作为主键：更短、URL/日志友好、仍安全唯一。

## 目标

1. 新增 `Str::shortuuid()`：base57（去掉易混字符）编码 128-bit 随机，约 21–22 字符、URL 安全。
2. 所有主键生成点从 `Str::ulid()` 切换为 `Str::shortuuid()`（新数据全 shortuuid）。
3. **存量数据迁移**：把现有 ULID 主键重映射为 shortuuid，并同步更新所有引用外键，保证无悬空引用。
4. 唯一性：主键冲突时重试（概率极低），不改列类型（仍 `TEXT`）。

## 非目标

- 不引入 composer 依赖（自实现 base57）。
- 不改表结构/列类型（仍 `TEXT PRIMARY KEY`）。
- 不改业务语义与路由结构，仅 id 取值格式变化。
- 不迁移非主键列。

## 方案要点

- `Str::shortuuid()`：`base57`（字母表去 `0OIl` 等）编码 16 字节随机（UUIDv4 语义）→ ~22 字符。
- 生成点：全量替换 `Str::ulid()` 调用点；保留 `ulid()` 仅作历史兼容别名（或直接移除，视设计）。
- 数据迁移：因 `Migrator` 仅应用 `migrations/*.sql`，且 SQLite 无法用纯 SQL 生成 base57，需提供一次性数据迁移（PHP 脚本 + 状态记录），在**单事务 + `PRAGMA foreign_keys=OFF`** 下按表重映射 PK 并同步更新外键列；迁移幂等、可重入、先备份。
- 新装：`schema.sql` 不变，seed/默认数据用 shortuuid。

## 影响

- **数据**：全库主键格式变化；所有对外暴露的 id（API `API`、后台 URL、导出）变短。需一次迁移 + 备份。
- **代码**：15 个文件的 38 处生成点；测试夹具同步。
- **兼容**：外部调用方不得依赖 id 长度/前缀；如已有外部依赖 ULID 长度需评估。

## 验收

- 新写入数据的主键均为 shortuuid 格式。
- 存量迁移后，全库无悬空外键、无重复主键；迁移可重复执行不产生副作用。
- 全量测试通过；后台/API/前台按 id 的跳转与引用正常。
- 迁移前置备份存在、可回滚。
```

## openspec/changes/shortuuid-primary-keys/design.md

- Source: openspec/changes/shortuuid-primary-keys/design.md
- Lines: 1-48
- SHA256: 5f8224eb8e9cfe88777457a2440ea7e657b11b03e9056db29c9a8268c75c2956

```md
# 设计：主键全面改用 shortuuid（ULID → shortuuid）

## 总体

把主键生成从 ULID 切到 shortuuid，并提供一次性、幂等、可回滚的存量数据迁移。列类型仍 `TEXT`，无 schema 变更。

## 1. shortuuid 生成器

- 新增 `Str::shortuuid(): string`：对 16 字节随机（UUIDv4 语义）做 **base57** 编码。
  - 字母表去易混字符：`23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz`（无 `0 O I l`）。
  - 约 21–22 字符，URL 安全。
- `Str::ulid()` 保留为兼容别名（内部改为返回 `shortuuid()`），避免遗漏间接用法；调用点统一替换为 `Str::shortuuid()` 以明确意图。

## 2. 唯一性与冲突

- 主键列已有 `TEXT PRIMARY KEY` 约束；插入冲突概率极低，但生成点外层提供**一次重试**（捕获唯一约束冲突后用新 id 重试）以彻底稳妥。

## 3. 生成点替换

- 15 个文件共 38 处 `Str::ulid()` → `Str::shortuuid()`（Repo/Souls/Variants/Access/Compliance/Templates/Taxonomy/Routes/Storage/ResponsePool/Doppelganger/Ai/AiAdmin/Auth/Support 等）。
- 检查并更新任何 SQL seed 里写死的 id 字面量（新装默认数据用 shortuuid）。

## 4. 存量数据迁移（关键难点）

因 `Migrator` 只应用 `migrations/*.sql`，而 SQLite 无法用纯 SQL 生成 base57，采用**一次性 PHP 迁移脚本** `bin/remap-ids.php`：

1. **备份**：先复制 `data/app.sqlite` 到 `data/backup/`。
2. **外键图**：运行时解析 `data/schema.sql` 的 `REFERENCES <parent>(<col>)`，得到 `(child_table, fk_col) → (parent_table, parent_col)` 映射；并对每张 `id TEXT PRIMARY KEY` 表建立 `id` 重映射。
3. **事务内重映射**：`PRAGMA foreign_keys=OFF; BEGIN;`
   - 对每个有 id 主键的表：为每行生成新 shortuuid，`UPDATE` 主键；
   - 对每条外键列：按父表映射把旧值 `UPDATE` 为新值；
   - `COMMIT; PRAGMA foreign_keys=ON;`
4. **校验**：`PRAGMA foreign_key_check` 必须为空；抽样核对计数一致。
5. **幂等/可重入**：用标记（`data/.shortuuid_migrated` 或 meta 行）防止重复执行；已迁移则跳过。

> 决策：不改用 Migrator（其仅 SQL、且有 REQUIRED_TABLES 校验）；用独立 `bin/remap-ids.php` + 标记文件，便于手动/发布时执行并回滚。

## 5. 测试策略

- `tests/shortuuid_test.php`：格式（base57 字符集、长度范围）、唯一性抽样、`Str::ulid()` 别名一致。
- 迁移脚本：对临时库副本跑 `bin/remap-ids.php`，断言迁移前后行数一致、无悬空外键、二次执行无变化。
- 回归：现有全量测试（fixtures 走 `Sites::create` 等，自动获得 shortuuid），确认按 id 的 CRUD/路由/API 正常。

## 6. 风险与回滚

- 风险：迁移中断导致外键错乱 → 事务包裹 + `foreign_key_check` + 前置备份。
- 回滚：用备份库替换；标记文件删除后可重跑。
- 外部依赖：API 返回 id 变短；确认调用方不依赖 ULID 长度/前缀。
```

## openspec/changes/shortuuid-primary-keys/tasks.md

- Source: openspec/changes/shortuuid-primary-keys/tasks.md
- Lines: 1-36
- SHA256: e587b1b3ef65e7d106fab56f0a27803ab132b61813fcdff37bcc3b7114c01dbf

```md
# 任务：主键全面改用 shortuuid（ULID → shortuuid）

> 每个任务验收后勾选并补证据。风险最高的是数据迁移（任务 3）。

## 1. 生成器

- [ ] **1.1 `Str::shortuuid()` 实现**
  - base57（去 `0OIl`）编码 16 字节随机，~21–22 字符；`Str::ulid()` 改为别名返回 shortuuid。
  - 验收：`tests/shortuuid_test.php` 断言字符集/长度/唯一抽样通过。

## 2. 生成点替换

- [ ] **2.1 全局替换 `Str::ulid()` → `Str::shortuuid()`**
  - 15 文件 38 处；检查 SQL seed 中写死 id 字面量并改 shortuuid。
  - 验收：`grep "Str::ulid("` 仅剩别名定义/兼容处；新建 site/collection/entry/soul/variant/media 的 id 均为 shortuuid 格式。

- [ ] **2.2 主键冲突重试**
  - 生成/插入处对唯一约束冲突做一次重试。
  - 验收：单元测试模拟冲突可重试成功。

## 3. 存量数据迁移（关键）

- [ ] **3.1 `bin/remap-ids.php`**
  - 备份 → 解析 schema 外键图 → `PRAGMA foreign_keys=OFF` 事务内重映射 13 表主键 + 全部外键列 → `foreign_key_check` → 标记文件。
  - 幂等：已迁移跳过；可回滚（备份）。
  - 验收：对临时库副本演练，迁移后行数一致、`foreign_key_check` 为空、二次执行无变化。

- [ ] **3.2 迁移演练与回滚验证**
  - 用开发库副本跑迁移；抽查关键外键（sites→collections→entries→revisions/variants；users→sites）。
  - 验收：引用链完整；用备份可回滚。

## 4. 回归

- [ ] **4.1 全量测试**
  - 现有测试 + 新增迁移测试全绿。
  - 验收：`php tests/*` 相关全通过；后台/API/前台按 id 跳转正常。
```

## openspec/changes/shortuuid-primary-keys/specs/primary-key-scheme/spec.md

- Source: openspec/changes/shortuuid-primary-keys/specs/primary-key-scheme/spec.md
- Lines: 1-45
- SHA256: 3050dc4b2298447b1426ebf190d7f059a28ebf83081227f65b21bb5279b9b183

```md
# primary-key-scheme delta spec

## ADDED Requirements

### Requirement: 新实体的主键使用 shortuuid
系统 SHALL 用 shortuuid（base57，去掉易混字符，约 21–23 字符、URL 安全）作为所有实体的主键；`Str::ulid()` MUST 作为兼容别名返回与 shortuuid 相同格式的值。主键列类型 MUST 保持 `TEXT`。

#### Scenario: 创建实体生成 shortuuid 主键
- **WHEN** 新建站点、集合、条目、分身、变体、媒体等任一实体
- **THEN** 其 `id` 为 base57 字符集、长度 21–23、URL 安全
- **AND** 不包含 `0`、`O`、`I`、`l` 等易混字符

#### Scenario: 主键唯一冲突自动重试
- **WHEN** 生成的主键与已有主键冲突
- **THEN** 系统用新 shortuuid 重试一次并成功写入

### Requirement: 存量数据全量迁移为 shortuuid
系统 SHALL 提供一次性迁移，把现有全部实体主键从 ULID 重映射为 shortuuid，并同步更新所有引用这些主键的外键列。迁移 MUST 保持各表行数不变，且迁移后 `PRAGMA foreign_key_check` MUST 为空（无悬空外键、无重复主键）。

#### Scenario: 迁移后引用链完整
- **WHEN** 在含存量数据的库上执行迁移
- **THEN** 所有表行数不变
- **AND** 站点→集合→条目→修订/变体、用户→站点等引用关系仍完整
- **AND** `foreign_key_check` 返回空

#### Scenario: 迁移失败回滚
- **WHEN** 迁移过程中任一步失败
- **THEN** 事务回滚，库保持迁移前状态
- **AND** 可用前置备份恢复

### Requirement: 迁移幂等与可重入
迁移 MUST 幂等：已成功迁移的库再次执行时不做任何变更。迁移成功后 MUST 留下标记，进程可据此跳过。

#### Scenario: 重复执行迁移
- **WHEN** 对已迁移完成的库再次运行迁移
- **THEN** 不产生任何数据变化
- **AND** 退出成功并提示已迁移

### Requirement: 迁移过程可备份可回滚
迁移 MUST 在执行前备份数据库；备份 MUST 足以恢复到迁移前状态。

#### Scenario: 迁移前备份存在
- **WHEN** 启动迁移
- **THEN** 先在备份目录生成迁移前数据库副本
- **AND** 迁移失败时可据此恢复
```

