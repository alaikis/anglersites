# 任务：块编辑器页面收尾重构

## 1. 清理前端与样式

- [x] 1.1 删除 `public/assets/blocks.js` 中旧预览切换 IIFE（`data-toggle-preview` / `blk-preview-wrap` / `blk-preview-frame`）
- [x] 1.2 删除 `public/assets/app.css` 中旧预览规则（`.blk-preview-*`）与沉浸模式规则（`blk-immersive`、`.blk-site-head*`、`.blk-site-foot`）
- [x] 1.3 全仓确认无残留引用：`data-toggle-preview`、`blk-preview-wrap`、`blk-preview-frame`、`blk-immersive`、`blk-site-head`、`blk-site-foot`

## 2. 更新测试断言

- [x] 2.1 更新 `tests/blocks_wysiwyg_test.php`：整页预览断言改为 `data-open-canvas` + `blk-fp-frame`，并断言 `blocks.js` 不再含 `blk-preview-wrap`
- [x] 2.2 更新 `tests/blocks_design_test.php`：移除 immersive / `.blk-site-head` 断言，改为统一页面头与整页浮层结构断言

## 3. 验证

- [x] 3.1 对改动的 PHP 文件运行 `php -l` 语法检查
- [x] 3.2 运行 `php tests/blocks_test.php`、`tests/blocks_render_test.php`、`tests/blocks_editor_test.php`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php` 全部通过
- [x] 3.3 核对 `views/pages/entry_blocks.php` 未提交重构与 proposal/design 描述一致（dirty worktree 归因）

## 4. verify-fail 回补：预存测试文案漂移（扩范围）

- [x] 4.1 修 `tests/entry_page_test.php`：右栏状态断言 `发布状态` → `状态`（视图实际用 `发布` 标题 + `状态` 行标签）
- [x] 4.2 修 `tests/template_tags_test.php`：`新建标签分身` → `新建标签版本`（视图已改用「版本」术语）
- [x] 4.3 修 `tests/soul_test.php`：`保存灵魂` → `保存受众`（视图已改用「受众」术语）

## 5. verify-fail 回补：灵魂条件接管逻辑 bug（扩范围）

- [x] 5.1 `app/Variants.php` `create()`：引用灵魂时自身条件落库统一清成空表达式（与 `update()` 的 `soulTakesOver` 一致），避免「灵魂条件 AND 自身条件」造成不可满足
- [x] 5.2 `app/Variants.php` `conditionsFor()`：灵魂可用时只返回灵魂条件（标签 `soul`），不再 AND 自身条件
- [x] 5.3 写回 delta spec：`specs/variant-snapshot/spec.md`「分身引用灵魂时条件归灵魂管」
- [x] 5.4 全量 `bash scripts/verify.sh` 通过（soul_test 49/0、entry_page_test 49/0、template_tags_test 全绿、e2e 156/0）
