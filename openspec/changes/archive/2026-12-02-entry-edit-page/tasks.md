# Tasks — entry-edit-page

## 1. 独立编辑页

- [x] 1.1 新增 `views/pages/entry_edit.php`：页面头（面包屑 / 标题 / 状态徽标 / 返回列表 / 查看线上）+ 左主体 + 右信息列（字段结构、版本信息）
- [x] 1.2 改造 `views/partial/entry_form.php`：引入 `$form_id`，整页与片段两种底栏；整页模式不渲染字段结构与版本信息
- [x] 1.3 `app/Controllers/Admin.php`：`entryNew` / `entryEdit` 按 `X-Partial` 或 `?partial=1` 分流，默认整页
- [x] 1.4 `app/Controllers/Admin.php`：`entryStore` / `entryUpdate` 成功后 303 回编辑页；409 失败按渲染模式返回

## 2. 列表页与抽屉降级

- [x] 2.1 `views/pages/entries.php`：「新建内容」与标题链接去掉 `data-drawer`，走整页
- [x] 2.2 `views/pages/entries.php`：新增「预览」入口使用 `data-drawer`，承载快速预览
- [x] 2.3 `views/partial/entry_form.php`：片段模式提供「打开完整编辑页」链接
- [x] 2.4 `public/assets/app.css`：新增 `.entry-edit-grid` 等少量布局样式

## 3. 测试

- [x] 3.1 新增 `tests/entry_page_test.php`（沙箱 + 断言：整页 / 片段 / 新建页 / 鉴权 / 列表入口 / 409 整页）
- [x] 3.2 跑 `tests/entry_page_test.php` 全绿
- [x] 3.3 跑 `tests/e2e.php` 基线回归，断言数不下降

## 4. 演示站发布链路

- [x] 4.1 整理 `scripts/` 下的发布脚本与 Jenkins 说明文档，保证 Jenkins 侧可直接调用
- [x] 4.2 新建 Jenkins job `sites_elstella_net`（SCM: `git@github.com:alaikis/anglersites.git` / `*/main` / `github-alaikis`）
- [x] 4.3 触发一次构建，备份 → 同步 → 迁移 → 权限 → `php -l` → `nginx -t` → 探活
- [x] 4.4 演示站验证：编辑页整页可访问、抽屉片段仍可用、列表入口正确

## 5. 交付

- [x] 5.1 提交（中文 + 类型前缀）并推送 `main`
- [x] 5.2 产出交接说明：改动点、测试结果、发布方式与回滚方式
