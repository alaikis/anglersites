# 任务清单：影分身

## 1. 数据层
- [x] 1.1 `migrations/007_doppelganger.sql`：`responses` 加 `parent_id`、`fail_count`、`fail_streak`、`degraded_until`、`last_ok_at`
- [x] 1.2 `response_groups` 加 `policy`
- [x] 1.3 `response_slots` 加 `seed_json`
- [x] 1.4 新建 `doppel_sticky` 表与唯一索引 `(slot_id, sticky_key)`
- [x] 1.5 索引 `idx_responses_parent`、`idx_responses_health`
- [x] 1.6 迁移在 `bin/migrate.php` 跑通（001~006 skip，007 apply）

## 2. 核心类 `app/Doppelganger.php`
- [x] 2.1 常量 `POLICIES`、`SEEDS`、`COOKIE=dfid`、`DEGRADE_STREAK=3`、`DEGRADE_SECONDS=300`
- [x] 2.2 `seedOf()` / `dim()`：cookie → ip(`/24`、`/64`) → ua → lang → session
- [x] 2.3 `stickyId()` / `peek()` / `recall()` / `bind()` / `unbind()` / `prune()`
- [x] 2.4 `healthy()` / `markFail()` / `markOk()`（时间统一按时间戳比较）
- [x] 2.5 `pick()` / `pickWeighted()` / `policyOf()` / `seedsOf()`
- [x] 2.6 测试注入位：`ctx['dfid']`、`ctx['seed_ip']`、`ctx['seed_ua']`，不留明文

## 3. 决策链接入 `app/ResponsePool.php`
- [x] 3.1 `resolve($siteId,$slotId,$ctx,$sticky=true)`：种子生成、粘性复用、策略挑选、熔断、绑定
- [x] 3.2 `preview()` 走 `sticky=false`，内部预览不钉死访客分身
- [x] 3.3 `create()/update()` 支持 `parent_id`，`parentOf()` 只允许一层、禁止跨槽、禁止自指
- [x] 3.4 `remove()` 联动 `unbind()`
- [x] 3.5 `groupSave()` 落 `policy`
- [x] 3.6 `slotSeed()`：规范化 + cookie 置顶 + 写 `seed_json`
- [x] 3.7 `explain()` 增池级诊断：`group_exists`、`group_status`、`group_open`、`group_policy`、`parent_id`、`hit`、`group_explain`

## 4. 后台
- [x] 4.1 `Admin::responseGroupSave()` / `responseGroupToggle()` 透传 `policy`
- [x] 4.2 `Admin::responseCreate()` 透传 `parent_id`
- [x] 4.3 `Admin::responseSlotSeed()` + 路由 `POST .../groups/{key}` 同级 `.../seed`
- [x] 4.4 `views/pages/responses.php`：分组表升级为「影分身池」表，显示挑法
- [x] 4.5 池表单加 `policy` 下拉，条件 placeholder 补 UTM / referrer_host 示例
- [x] 4.6 新增「防飘设置」卡片：5 个种子维度多选 + 当前生效链展示
- [x] 4.7 分身列表加「血缘」列（本体/替身）、新增表单加「本体ID」输入

## 5. CLI `bin/response.php`
- [x] 5.1 `doppel:seed`：打印种子维度、实际取值、稳定种子
- [x] 5.2 `doppel:sticky`：按 `--dfid` 查绑定，列出最近 20 条
- [x] 5.3 `slot:seed --seeds=cookie,ip`
- [x] 5.4 `group:policy --group=x --policy=failover`

## 6. 测试
- [x] 6.1 `tests/doppel_test.php`：表结构、粘性、种子降级、四种策略、熔断恢复、来源分池、血缘、解绑清理（67 断言）
- [x] 6.2 纳入 `scripts/verify.sh`
- [x] 6.3 全量 verify 通过：compliance 40 / variant 68 / entry_page 49 / response 87 / doppel 67 / admin 32 / e2e 156

## 7. 文档与交付
- [x] 7.1 OpenSpec：proposal / design / tasks / specs
- [x] 7.2 交付文档 `docs/handover/2026-12-03-doppelganger.md`
- [x] 7.3 后台响应页说明文案补「影分身池 / 防飘 / 来源分身」
- [x] 7.4 推送并更新演示站
