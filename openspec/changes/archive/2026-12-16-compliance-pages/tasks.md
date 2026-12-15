# Tasks: compliance-pages

- [x] Settings 预置 `privacy_page` / `terms_page` 键（portableText/HTML 正文）
- [x] `PublicSite::compliancePage` 渲染 `/privacy` / `/terms`（空正文 404，noindex 可配）
- [x] 后台设置页「合规页面」区块编辑两份正文（复用基础表单）
- [x] 前台页脚自动挂链（有正文才显示隐私/条款链接）
- [x] 合规联动：`Privacy` 类按 geo 选法域版本
- [x] 测试 `tests/compliance_pages_test.php` 7/7 通过
