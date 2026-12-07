## ADDED Requirements

### Requirement: Site Ad Tracking Config

站点 SHALL 支持广告投放跟踪配置：Meta Pixel ID、Meta Conversions API 令牌、GA4 Measurement ID、Google Ads 转化 ID/标签，以及总开关 `ads_tracking_enabled`（默认关）、同意门控 `ads_require_consent`（默认开）、CAPI 开关。配置存站点 settings，后台「广告投放」区块可填；令牌/secret 后台回显 SHALL 打码且不进日志明文。

#### Scenario: 未开启总开关则不加载跟踪
- **WHEN** `ads_tracking_enabled` 关闭
- **THEN** 前台不注入任何像素/gtag/收集脚本

### Requirement: Consent-Gated Loading

当 `ads_require_consent` 开启时，像素/gtag SHALL 仅在访客同意后加载；未同意前 SHALL NOT 加载任何非必要第三方跟踪脚本。同意状态存第一方 cookie `ads_consent`。前台 SHALL 内置同意条（当前语言文案），同意后回放已排队事件。

#### Scenario: 未同意不加载
- **WHEN** `ads_require_consent` 开启且访客未同意
- **THEN** 不注入 Meta Pixel / gtag，仅注册事件队列

#### Scenario: 同意后加载并回放
- **WHEN** 访客点击同意
- **THEN** 写 `ads_consent` cookie，加载像素/gtag，并回放队列中的 PageView/转化事件

### Requirement: Conversion Event Dual-Channel

`window.Ads.track(name, params)` SHALL 生成唯一 `event_id` 并同时：(a) 客户端像素上报（Meta `fbq` 带 `event_id`、Google `gtag`）；(b) `sendBeacon` POST 到第一方 `/ads/collect`。服务端 SHALL 以同一 `event_id` 转发到 Meta CAPI / GA4 MP，平台侧据此去重。

#### Scenario: 转化双通道去重
- **WHEN** 调用 `Ads.track('app_download', {...})`
- **THEN** 客户端像素与服务端 CAPI/MP 携带相同 `event_id`，平台据 event_id 去重

### Requirement: First-Party Collection Endpoint

`POST /ads/collect` SHALL 接收转化事件并持久化到 `ads_events`（status=pending），仅当站点 `ads_tracking_enabled` 开启时接收；随后尽力转发到 Meta CAPI / GA4 MP，失败标 failed 并可由 `bin/ads-forward.php --retry` 重试。

#### Scenario: 未启用则拒收
- **WHEN** 站点 `ads_tracking_enabled` 关闭
- **THEN** `/ads/collect` 不持久化、不转发

#### Scenario: 持久化并转发
- **WHEN** 收到合法转化事件且站点已启用
- **THEN** 落 `ads_events` 并转发 CAPI/MP；失败标 failed 可重试

### Requirement: Server-Side Forwarding Payload

Meta CAPI 转发 SHALL POST 到 `graph.facebook.com/v19.0/{pixel_id}/events`，body 含 `event_name`/`event_id`/`action_source:"website"`/`user_data`（email/phone 归一后 SHA-256）/`custom_data`，可选 `test_event_code`。GA4 MP SHALL POST 到 `google-analytics.com/mp/collect`，body 含 `client_id`/`event_id`/`events`。

#### Scenario: CAPI 载荷正确
- **WHEN** 转发一条 Meta 事件
- **THEN** body 含 event_id、action_source=website、user_data 为 SHA-256 哈希、可选 test_event_code

### Requirement: User Data Hashing

转发前 SHALL 对 email（转小写去空格）、phone（去非数字，带国家码）做 SHA-256 哈希后放入 `user_data`，不得明文传输 PII。

#### Scenario: email 归一哈希
- **WHEN** user_data 含 `Email: User@Example.COM `
- **THEN** 哈希输入为 `user@example.com`，输出为其 SHA-256 十六进制
