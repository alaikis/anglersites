---
archived-with: 2026-12-02-entry-edit-page
status: final
---
# 内容条目独立编辑页 实施计划

change: entry-edit-page
design-doc: docs/superpowers/specs/2026-12-02-entry-edit-page-design.md
base-ref: 61b97c3395c803027c2d84a401e47bf96754f0b0
plan-date: 2026-12-02
branch: ai/alex/entry-edit-page

> 提交策略：本计划不含每任务提交步骤。全部任务完成、实现 Review 窗口通过后，按
> `impetus/reference/commit-convention.md` 执行一次 change 级 build 提交。

## 目标

把「新建内容 / 编辑内容」从抽屉模式改为独立整页为主，抽屉降级为快速预览；保存后
303 回到编辑页；补齐专项与基线回归；打通 Jenkins 演示站发布链路。

## 任务

### T1 独立编辑页骨架
- T1.1 新增 `views/pages/entry_edit.php`：页面头（返回列表 / 标题 / 集合说明）、左侧表单主体、右侧状态与字段结构侧栏
- T1.2 改造 `views/partial/entry_form.php`：引入 `$form_id`（整页 `entry-form`、片段 `drawer-form`）与 `$inline_meta`（控制是否内嵌元信息卡片）
- T1.3 片段保存栏增加「打开完整编辑页」入口

### T2 控制器渲染分流
- T2.1 新增 `Admin::wantsPartial()`：识别 `X-Partial: 1` / `?partial=1` / `_partial`
- T2.2 新增 `Admin::entryFormData()` 与 `Admin::renderEntryEdit()`：默认整页，片段请求返回 partial
- T2.3 `entryNew` / `entryEdit` 改为走 `renderEntryEdit()`
- T2.4 `entryStore` / `entryUpdate` 成功后 303 到编辑页；冲突 409 与校验失败按当前渲染模式回显

### T3 列表页与样式
- T3.1 `views/pages/entries.php`：主入口「新建内容」改为整页链接，标题链接去掉 `data-drawer`
- T3.2 列表保留「快速新建」抽屉入口，新增「预览」按钮走 `?partial=1`
- T3.3 `public/assets/app.css` 新增 `.entry-edit` 两栏布局与 1100px 单栏回退

### T4 后台提示修复
- T4.1 `Admin::ctx()` 注入 `flash`（读 `ok` / `err` 查询参数），使保存成功提示真正渲染

### T5 测试
- T5.1 新增 `tests/entry_page_test.php`：整页/片段双形态、列表入口形态、跳转、409、匿名拦截
- T5.2 专项全绿
- T5.3 基线 `tests/e2e.php` 断言数不下降
- T5.4 P1–P4 既有专项回归全绿

### T6 演示站发布链路
- T6.1 整理 `scripts/` 发布脚本与 Jenkins 说明
- T6.2 新建 Jenkins job `sites_elstella_net`，SCM `git@github.com:alaikis/anglersites.git` 分支 `*/main`，凭据 `github-alaikis`
- T6.3 触发构建并校验部署产物（保留线上 `.env` / `data/` / `backups/`）
- T6.4 `sites.elstella.net` 探活与页面验证

### T7 交付
- T7.1 提交并推送 `ai/alex/entry-edit-page` → `main`
- T7.2 产出交接说明（变更点、验证命令、发布方式、回滚）

## 验证命令

```bash
php -S 127.0.0.1:8100 -t public public/index.php
php tests/entry_page_test.php http://127.0.0.1:8100
php tests/e2e.php http://127.0.0.1:8100
```

## 验收判定

- `tests/entry_page_test.php` 全 PASS
- `tests/e2e.php` PASS 数 ≥ 156 且 FAIL 为 0
- P1/P2/P3/P4 既有专项 FAIL 为 0
- 演示站首页 200，后台编辑页可用整页与片段两种形态
