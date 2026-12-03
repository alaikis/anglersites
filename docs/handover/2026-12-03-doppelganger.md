---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_4b690590ee9a11f1961f525400f8a581
    ReservedCode1: ZMyXChvSvPWO80xIHcwkhA3PO/3eo23CBmzidOZL9P0w8FELUGBBvf/ChG7xW5nS58LP/bVRSsbm+5ciYMnlJNFDyCLp+g9x/qlojG8JR885pI34leTYTMFR/LX9r4SL90c0Nkd6CKjC/DsJ1oxmB4vrbzuV/qjbhSGyD8a/G1L0OkpyX6WTXh6EElw=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_4b690590ee9a11f1961f525400f8a581
    ReservedCode2: ZMyXChvSvPWO80xIHcwkhA3PO/3eo23CBmzidOZL9P0w8FELUGBBvf/ChG7xW5nS58LP/bVRSsbm+5ciYMnlJNFDyCLp+g9x/qlojG8JR885pI34leTYTMFR/LX9r4SL90c0Nkd6CKjC/DsJ1oxmB4vrbzuV/qjbhSGyD8a/G1L0OkpyX6WTXh6EElw=
---

# 交付说明：影分身（分身池 / 粘性防飘 / 来源分身）

- 日期：2026-12-03
- 分支：`main`
- 迁移：`007_doppelganger.sql`（已 apply，schema 32 表）
- 验证：`bash scripts/verify.sh 8123` → **VERIFY PASSED**，合计 499 断言

| 套件 | 断言 |
| --- | --- |
| compliance_test | 40 |
| variant_test | 68 |
| entry_page_test | 49 |
| response_test | 87 |
| doppel_test（新） | 67 |
| admin_test | 32 |
| e2e | 156 |

## 一、概念

| 对外/控制台 | 底层 | 说明 |
| --- | --- | --- |
| 响应槽 | `response_slots` | 容器，配防飘维度 `seed_json` |
| 影分身池 | `response_groups` | 一道池条件 + 一种挑法 `policy` |
| 分身・本体 | `responses`（`parent_id` 空） | 原始内容 |
| 分身・替身 | `responses`（`parent_id` 有值） | 只允许一层血缘 |

## 二、核心规则

### 1. 同一访客不飘

- 首次访问：无 `dfid` → 按降级链取标识 → 哈希定分身 → 绑定 `doppel_sticky` → 下发签名 cookie `dfid`（`HttpOnly`、`SameSite=Lax`、1 年）。
- 再次访问：`dfid` 验签通过直接复用，**不重算**；切换 Wi‑Fi / 移动网络 / IPv6 变化都不影响。
- cookie 丢失：按降级链重算，事件记 `seed_degraded`。
- 降级链：`cookie` → `ip`（IPv4 `/24`、IPv6 `/64`）→ `ua`（UA+语言+时区）→ `lang` → `session`。
- `dfid` 内容是「分身 ID + HMAC + 有效期」，不落明文 IP/UA；`sticky_key` 只存种子哈希。

### 2. 挑法 policy

| policy | 行为 | 场景 |
| --- | --- | --- |
| `weighted` | 按 `weight` 稳定轮换 | 默认，日常分流 |
| `failover` | 按 `priority` 取第一台健康的 | 主备、灰度 |
| `least_fail` | 先比熔断，再比 `fail_streak`，再比 `priority` | 镜像/上游稳定性参差 |
| `random` | 纯随机不粘 | 只用于压测 |

### 3. 健康熔断

连续失败 3 次 → 降级 300 秒；成功一次清零；整池都降级时仍返回候选（含兜底/本体），不出空白页。

### 4. 解析链路

```
站点门禁 → 条目门禁 → 池排序 → 池条件
  → 粘性命中且条件成立 → 直接用
  → 否则按 policy 在池内挑 → 分身条件 → 健康检查
  → 命中 bind → 兜底池 → 本体 → none
```

## 三、来源分身（搜索 / UTM）

可以做，推荐**当池条件**，不要当种子维度。

| 需求 | 池条件写法 |
| --- | --- |
| 谷歌搜索 | `{"all":[{"field":"referrer_host","op":"in","value":["google.com","www.google.com"]}]}` |
| 必应搜索 | `{"all":[{"field":"referrer_host","op":"in","value":["bing.com","cn.bing.com"]}]}` |
| Facebook 广告 | `{"all":[{"field":"utm_source","op":"eq","value":"facebook"}]}` |
| Google Ads | `{"all":[{"field":"utm_source","op":"eq","value":"google"}]}` |
| 某活动 | `{"all":[{"field":"utm_campaign","op":"eq","value":"autumn2026"}]}` |
| 来源+设备叠加 | `{"all":[{"field":"utm_source","op":"eq","value":"google"},{"field":"os","op":"eq","value":"ios"}]}` |

**为什么来源不当种子**：来源描述「这次怎么进来的」，不是「这个人是谁」。同一人从广告进、再从搜索进，若拿来源当种子就会换分身，与防飘直接冲突。粘性 cookie 永远优先。

**合规边界**：来源分身用于归因、落地页一致性、正常分流与统计；不用于识别审核员/爬虫后换内容，不引入深度指纹。

## 四、后台用法

路径：`/admin/s/{site}/responses?slot={ref}`

1. **建分身池**：填池标识、名称、优先级、挑法，池条件 JSON。
2. **防飘设置**：卡片里勾选种子维度（`cookie` 推荐常开），下方显示当前生效链。
3. **建分身**：填名称/类型/内容；做替身时在「本体ID」填本体响应 ID。
4. **诊断**：响应页「一致性自查 / explain」会给出 `group_open`、`group_policy`、`hit`、`group_explain`，能看清是池没开还是分身条件没中。

## 五、CLI

```bash
php bin/response.php doppel:seed --site=xxx --slot=r-abc        # 看当前种子与维度
php bin/response.php doppel:sticky --site=xxx --slot=r-abc --dfid=xxx
php bin/response.php slot:seed --site=xxx --slot=r-abc --seeds=cookie,ip
php bin/response.php group:policy --site=xxx --slot=r-abc --group=google --policy=failover
```

## 六、变更文件

| 文件 | 变更 |
| --- | --- |
| `migrations/007_doppelganger.sql` | 新增 |
| `app/Doppelganger.php` | 新增（种子/粘性/策略/熔断） |
| `app/ResponsePool.php` | `resolve` 接入粘性策略；`slotSeed`；`parentOf`；`explain` 池级诊断 |
| `app/Controllers/Admin.php` | `policy`/`parent_id` 透传；新增 `responseSlotSeed` |
| `public/index.php` | 加载 `Doppelganger`；新增 seed 路由 |
| `views/pages/responses.php` | 分身池表、挑法下拉、防飘设置卡、血缘列 |
| `bin/response.php` | 4 个子命令 |
| `tests/doppel_test.php` | 新增 67 断言 |
| `scripts/verify.sh` | 纳入 doppel_test |

## 七、已知限制

- Safari ITP 可能把 `dfid` 砍到 7 天，过期后走降级链。
- 隐私模式拿不到 cookie，必然重算；不为它引入深度指纹。
- 替身只允许一层，不支持「替身再派生」。
*（内容由AI生成，仅供参考）*
