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
