# 术语统一（硬约束）

后台文案、MCP、CLI、表名用同一套叫法，避免"分身/替身/影分身""本体/原体""灵魂/受众池"混用。

| 概念 | 统一叫法 | 英文 / 标识 | 旧称（只用于读旧数据、接旧调用） |
| --- | --- | --- | --- |
| 投放位 | 投放位 | slot（`response_slots`，`/r/{ref}`） | 响应槽 / 槽 |
| 响应组 | 响应组 | group（`response_groups`，`group_key`） | 分身池 / 池子 |
| 响应 | 响应 | response（`responses`） | 条目 |
| 本体 | 本体 | origin（`parent_id` 为空，别名 `origin_id`） | 原体 |
| 分身 | 分身 | derivative（`parent_id` 非空） | 替身 / 影分身 |
| 受众条件组 | 受众条件组 | audience group（`audience_groups`，参数 `soul_id` / `audience_group_id`） | 灵魂 / 受众池 / 条件组 |
| 内容变体 | 内容变体 | variant（`variants`） | 版本 / 条目级分身 |

## 规则

1. **对用户只说统一叫法**：界面、报错、MCP skills、CLI 输出都不再用旧称。
2. **英文标识唯一**：`slot / group / response / origin / derivative / audience group / variant`。
3. **兼容别名只进不出**：入参接受 `pool_key` / `pool` / `group`、`origin_id` / `derivative_of` / `parent`、`soul_id` / `audience_group_id` / `audience_id`、`role=origin|derivative`；输出同时给规范字段与旧字段名，便于旧调用方平滑迁移。
4. **数据库**：迁移 `37_rename_terminology.sql` 把 `variant_souls` 改名 `audience_groups`、`doppel_sticky` 改名 `response_sticky`；旧表名保留为只读视图 + `INSTEAD OF` 触发器，旧 SQL 仍可读写，但新代码一律用新表名。
5. **列名暂不改**：`variants.soul_id`、`responses.parent_id`、`responses.group_key` 保持，靠参数别名与文案统一，不做列重命名（避免破坏历史数据与外部脚本）。

## 校验

`php tests/naming_terms_test.php` 覆盖：迁移落地、旧视图读写、服务层读写、文案、MCP 术语表与别名、视图不再出现旧称。
