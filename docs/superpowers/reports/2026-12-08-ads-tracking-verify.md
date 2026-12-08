# 验证报告：ads-tracking

- 日期：2026-12-08
- 变更：ads-tracking（Google Ads + Meta 广告投放跟踪整合）
- 验证级别：full（13 任务 / 21 变更文件 / 1 capability delta spec）
- Base：00fb734 ｜ HEAD：f257ccc ｜ 分支：main（本变更直接在 main 提交，未推送）

## 1. 任务完成度

`openspec/changes/ads-tracking/tasks.md` 全部任务 `- [x]`（13 项）。构建门禁 `tasks.md all tasks checked` PASS。

## 2. 构建（build_command）

`find app views public bin tests -name '*.php' | xargs -n1 php -l` → **BUILD_LINT_OK**（含新增 `app/Ads.php`、`views/_ads_head.php`、`views/_consent.php`、`bin/ads-forward.php`、`tests/ads_test.php`）。

## 3. 测试（verify_command）

`bash scripts/verify.sh 8100` → **VERIFY PASSED**：

- `tests/ads_test.php`：**28 断言全过**（配置读取/总开关关→isEnabled false/consent 门控/event_id 生成唯一/PII 归一 SHA-256（email 小写、phone 去非数字）/Meta CAPI 载荷（graph.facebook.com URL、access_token、event_name、event_id 去重、action_source=website、user_data.em 哈希、custom_data 透传、test_event_code）/GA4 MP（mp/collect、measurement_id、api_secret、client_id、event_id）/CAPI 关闭不转发/令牌 password 打码/ads_form 门控）。
- 既有全量 e2e：**156 项 PASS，0 fail**（未回归）。

> 修复记录：首次 verify 出现前台 500（`Class "Ads" not found`）——`public/index.php` 未 require `app/Ads.php`；补 require 后复跑 **VERIFY PASSED**。

## 4. 实现评审门禁（impetus-review）

- 运行目录：`openspec/changes/ads-tracking/.impetus/review/run-20261208-064958/`
- 产物：`bundle.json` / `findings.json` / `report.md` / `report.html`
- **gate: PASS**（无 SQL 注入 / XSS / 越权 / 明文 PII 传输阻断问题）
- 1 条 low (P2) **deferred** 发现 **ADS-1**：Meta CAPI 令牌 / GA4 secret 明文存站点 settings（SQLite）；DB 与代码同机，泄露面等同 `.env`；v2 可改环境变量注入或加密列。

## 5. 验收场景对账（delta spec）

| 需求场景 | 结果 |
|---|---|
| 未开启总开关则不加载/不收集跟踪 | ✅（isEnabled false；/ads/collect 拒收；_ads_head return） |
| 未同意不加载像素/gtag，仅注册队列 | ✅（loader 门控） |
| 同意后加载并回放队列 | ✅（Ads.consent() → initPixels + 回放 AdsQ） |
| 转化双通道 event_id 去重 | ✅（客户端 fbq/gtag + 服务端 CAPI/MP 同 event_id） |
| `/ads/collect` 未启用拒收 / 启用持久化并转发 | ✅ |
| CAPI 载荷（action_source=website、user_data 哈希、test_event_code） | ✅ |
| GA4 MP 载荷（measurement_id、api_secret、client_id、event_id） | ✅ |
| PII 归一 SHA-256（email 小写、phone 去非数字），不明文传输 | ✅ |
| 后台广告配置（令牌打码、ads_form 隔离、Audit） | ✅ |

## 6. 分支处理

`issue-siblings = 0`（独立变更，无同 issue 兄弟）。本变更直接在 `main` 提交（未推送），部署走「push main → release.yml 自动发 v1.0.2 → 目标机自动更新」，并在此过程中再次验证系统自动更新链路。

## 结论

全部验证项 PASS，无 CRITICAL 阻断问题。verify_result=pass（待 guard 确认）。
