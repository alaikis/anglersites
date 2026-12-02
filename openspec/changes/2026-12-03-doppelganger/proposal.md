# 提案：影分身（doppelganger）—— 分身池 / 粘性防飘 / 来源分身

## 背景
上一版响应池已经能按条件分池、按权重轮换、兜底回落。但真实场景里还差三件事：

1. **同一访客会飘**。按 IP 或纯随机的“轮换”，手机切基站、Wi‑Fi 换移动网络、IPv6 临时地址一刷新就落到另一个分身，落地页前后不一致，数据也没法归因。
2. **池内挑法单一**。只有权重轮换，做不了“主备故障转移”和“少出错的先上”。
3. **来源无法单独分池**。搜索流量、广告 UTM 流量想各自看一套分身，当前只能写死条件且没有诊断手段。

## 目标
- 命名口径：底层代码/迁移注释沿用 response pool，控制台与对外统一叫「影分身」；池叫「影分身池」，条目叫「分身」（无 `parent_id` 为本体，有 `parent_id` 为替身）。
- 「随机」的语义收窄为**访客之间随机、同一访客稳定**：签名粘性 cookie `dfid` 做主锚点，缺 cookie 才按降级链取标识重算。
- 池级可选挑法 `policy`：`weighted | failover | least_fail | random`。
- 槽级可选种子维度 `seed_json`：`cookie | ip | ua | lang | session`，cookie 永远排第一。
- 分身健康熔断：连续 3 次失败降级 300 秒，成功后清零；整池不可用必须回落，不许出空白页。
- 来源分身：UTM 与搜索域名都能作为池条件、也能作为诊断维度，用于归因与落地页一致性，**不用于规避审核**。

## 非目标
- 不做审核模式、不做识别审核员/爬虫后换内容、不存 `is_reviewer/user_agent_raw` 之类判定字段。
- 不引入深度浏览器指纹；`fp_light` 维度本轮不实现。
- 不新建第二套 CMS；分身复用 `responses`，池复用 `response_groups`。

## 影响面
- 迁移：`migrations/007_doppelganger.sql`（加列 + `doppel_sticky` 表）
- 代码：`app/Doppelganger.php`（新）、`app/ResponsePool.php`、`app/Controllers/Admin.php`、`public/index.php`、`bin/response.php`
- 视图：`views/pages/responses.php`（分身池表格/挑法下拉/防飘设置/血缘列）
- 测试：`tests/doppel_test.php`（新，67 断言），纳入 `scripts/verify.sh`
