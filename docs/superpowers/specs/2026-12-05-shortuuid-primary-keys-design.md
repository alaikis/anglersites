---
impetus_change: shortuuid-primary-keys
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-05-shortuuid-primary-keys
status: final
---

# 技术设计：主键全面改用 shortuuid（ULID → shortuuid）

> canonical spec = `openspec/changes/shortuuid-primary-keys/specs/primary-key-scheme/spec.md`。本文件为实现设计，不重定义需求。

## 意图

把主键生成从 ULID 切到 shortuuid（更短、URL/日志友好），并**全量迁移存量数据**（13 表主键 + 全部外键重映射），列类型仍 `TEXT`，无 schema 变更。

## 目标 / 非目标 / 反目标

- 目标：`Str::shortuuid()`；38 处生成点切换；存量全量迁移为 shortuuid。
- 非目标：不引 composer 依赖；不改列类型；不改业务语义/路由。
- 反目标（做了即失败）：迁移后出现悬空外键或重复主键；迁移不可重入/不可回滚；破坏现有 CRUD/API。

## 约束

- 零依赖：自实现 base57。
- `Migrator` 仅应用 `migrations/*.sql`，无法生成 base57；迁移用独立 PHP 脚本。
- 现有测试以 `Sites::create()` 等构造夹具，切换后自动获得 shortuuid，不应依赖 id 长度。

## 方案

### 1. 生成器 `Str::shortuuid()`
- 取 `random_bytes(16)`，按大整数做 base57 编码（字母表 `23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz`），输出 ~22 字符。
- `Str::ulid()` 改为 `return self::shortuuid();`（兼容别名）。

### 2. 生成点替换
- 15 文件 38 处 `Str::ulid()` → `Str::shortuuid()`。
- 生成/插入处对 `UNIQUE constraint` 冲突重试一次。

### 3. 存量迁移 `bin/remap-ids.php`
1. 备份 DB 到 `data/backup/`。
2. 解析 `data/schema.sql` 的 `REFERENCES <parent>(<col>)` 构建 FK 图；枚举所有 `id TEXT PRIMARY KEY` 表。
3. `PRAGMA foreign_keys=OFF; BEGIN;`
   - 对每个 id 主键表：逐行生成 shortuuid，`UPDATE` 主键；
   - 对每条 FK 列：按父表映射把旧值更新为新值；
   - `COMMIT; PRAGMA foreign_keys=ON;`
4. `PRAGMA foreign_key_check` 必须为空；抽样核对行数。
5. 幂等：成功后写标记 `data/.shortuuid_migrated`（存在则跳过）。

### 4. 数据流
运行期创建实体内 `Str::shortuuid()` → 写入 `TEXT` 主键；迁移脚本一次性重写存量。

## 留给实现者

- base57 大整数编码实现细节；FK 图解析与更新顺序（父表先改或先建映射再统一更新子表——用两阶段：先全表建 old→new 映射并改父表，再改所有子表 FK）。
- 冲突重试具体落点（各 insert 封装处）。
- 迁移脚本的 CLI 输出与失败退出码。

## 测试策略

- `tests/shortuuid_test.php`：字符集 ∈ base57、长度 21–23、抽样唯一；`ulid()` 与 `shortuuid()` 同格式。
- 迁移测试：临时库副本跑 `bin/remap-ids.php`，断言行数一致、`foreign_key_check` 空、二次运行无变化。
- 回归：现有测试全绿；后台/API 按 id 跳转正常。

## Approaches（取舍）

- 迁移范围：选**全量迁移存量**（用户定）。备选"仅新数据"零风险但不"全面"；"保留旧 id 兼容映射"最复杂，暂不做。
- 迁移执行：选**独立脚本**而非 Migrator（Migrator 仅 SQL、无法 base57）。备选：扩展 Migrator 支持 PHP 迁移——改动大、影响迁移器语义，放弃。
- id 方案：base57 128-bit 随机（标准 shortuuid 语义）；不改列类型。
