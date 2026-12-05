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
