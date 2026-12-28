# Tasks: fix-new-site-entry

## 1. 修复新建站点入口

- [x] 1.1 移除 `AuthPages::onboarding()` 中「已有站点即重定向回首个站点」的早退逻辑（`app/Controllers/AuthPages.php:108-111`），保持未登录跳转与 POST 创建/跳转行为不变
- [x] 1.2 适配 `views/onboarding.php` 文案与返回入口（标题/副文案覆盖「再建新站」场景，增加返回后台链接），保持表单字段、CSRF 与 POST `/onboarding` 目标不变

## 2. 测试

- [x] 2.1 新增 onboarding 回归测试：已有站点的登录用户 `GET /onboarding` 返回建站表单（不再 302 到首个站点）；`POST /onboarding` 创建新站点并 302 到新站后台；未登录访问 `/onboarding` 仍跳登录
- [x] 2.2 运行相关测试（onboarding 回归 + 现有 auth/admin 测试）并确认通过

## 3. 验证收尾

- [x] 3.1 记录验证证据（onboarding_test 15 passed；admin_test 34 passed；build 命令 BUILD_OK）并更新 VERSION（1.3.045 → 1.3.046，第三位小版本 +1）
