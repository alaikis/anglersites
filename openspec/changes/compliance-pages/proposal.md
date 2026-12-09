# Proposal: compliance-pages

## Problem

建站合规（GDPR/CCPA）要求提供「隐私政策」「服务条款」页面，但当前 CMS **无合规页面实体**——`Compliance.php` 的 `Privacy` 类只做 DPO/geo 合规判定，不生成页面；前台无 `/privacy`/`/terms` 路由，访客无处查看。

## Goals

1. 站点级合规页面：`settings` 预置 `privacy_page` / `terms_page` 键（存 portableText 正文）
2. 后台「合规」管理页：编辑隐私政策 / 服务条款正文（块编辑器复用）
3. 前台路由 `/privacy` / `/terms`：渲染对应页面（noindex 可配）
4. 合规判定联动：`Privacy` 类按 geo/DPO 决定显示哪份政策（多国站点出对应法域版本）
5. 页脚自动挂链：站点页脚加「隐私」「条款」链接

## Non-Goals

- 不做法律文案生成（AI 生成另开变更，本变更只管页面承载与展示）
- 不做多法域版本管理（`settings.privacy_page` 存单份；多法域按 geo 选 settings 键，简化）

## Scope

- `Settings` 预置 `privacy_page` / `terms_page`（portableText JSON，可空）
- `public/index.php`：`/privacy` `/terms` 路由 → `PublicSite::compliancePage`
- `views/compliance.php`：政策页模板（标题 + portableText 渲染 + noindex 门控）
- 后台 `Admin::compliance` 页 + `views/pages/compliance.php`：编辑表单（块编辑器）
- `Render` 页脚：加隐私/条款链接（站点开关）
- `Compliance::Privacy` 联动：按 geo 选 `privacy_page_{country}` 或默认
- 测试 `tests/compliance_pages_test.php`：路由 + 渲染 + 页脚链接 + 合规联动

## Success

- 站点访问 `/privacy` 显示隐私政策（有则渲染，无则 404/隐藏）
- 页脚出现「隐私」「条款」链接
- 后台可编辑两份政策正文（块编辑器）
