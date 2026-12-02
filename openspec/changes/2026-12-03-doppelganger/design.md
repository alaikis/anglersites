# 设计：影分身（分身池 / 粘性防飘 / 来源分身）

## 1. 概念层级

```
响应槽 response_slots          —— 一个可复用容器，配 seed（防飘维度）
  └─ 影分身池 response_groups  —— 一道池条件 + 一种挑法 policy
       └─ 分身 responses       —— 本体 (parent_id 空) / 替身 (parent_id 指向本体)
```

槽不动；`response_groups` 语义升级为「影分身池」；`responses` 语义升级为「分身」。不新增大表。

## 2. 数据模型改动（007_doppelganger.sql）

| 表 | 新列 | 说明 |
| --- | --- | --- |
| `responses` | `parent_id` | 空=本体；有值=替身。只允许一层，替身不能再当本体 |
| `responses` | `fail_count` / `fail_streak` / `degraded_until` / `last_ok_at` | 健康熔断 |
| `response_groups` | `policy` | 池内挑法 |
| `response_slots` | `seed_json` | 防飘种子维度，JSON 数组 |

新增表 `doppel_sticky(id, site_id, slot_id, sticky_key, response_id, created_at, updated_at)`，唯一索引 `(slot_id, sticky_key)`。`sticky_key` 存的是种子哈希，不存明文 IP/UA。

## 3. 挑法 policy

| policy | 行为 | 适用 |
| --- | --- | --- |
| `weighted` | 按 `weight` 稳定轮换（种子哈希取模） | 默认，常驻分流 |
| `failover` | 按 `priority` 从高到低取第一台健康的 | 主备、灰度回滚 |
| `least_fail` | 先比 `degraded`，再比 `fail_streak`，再比 `priority` | 稳定性参差的镜像/上游 |
| `random` | 纯随机，不保证稳定 | 仅压测；生产别用 |

## 4. 防飘：种子与粘性

降级链（**从上往下取第一个可用标识**，每次记录 `seed_source`）：

1. 粘性 cookie `dfid`（签名，`HttpOnly` + `SameSite=Lax`，一年）
2. `ip`：IPv4 取 `/24`，IPv6 取 `/64` 前缀
3. `ua`：UA + 语言 + 时区
4. `lang`：语言
5. `session`：会话级

流程：

- **首次访问**：无 `dfid` → 按降级链取标识 → 哈希出分身 → 写 `doppel_sticky` 绑定 → 下发签名 `dfid`。
- **再次访问**：`dfid` 验签通过 → 直接复用绑定，**不重算**；IP 漂、换网络都不影响。
- **cookie 丢失**：回退种子重算，可能落到别的分身，事件记 `seed_degraded`。

`dfid` 存的是「分身 ID + HMAC + 有效期」，不是身份信息。

## 5. 解析链路

```
站点门禁 → 条目门禁 → 池排序 → 池条件
  → 有 dfid 粘性且条件仍成立 → 直接用（并校验健康）
  → 否则按 policy 在池内挑 → 分身条件二次过滤 → 健康检查
  → 命中则 bind → 兜底池 → 回本体 → none
```

两层条件是 AND：池条件粗筛（来源/设备/地区），分身条件细筛。池级不满足整池跳过。

## 6. 来源分身（搜索 / UTM）

`Context` 已暴露：`utm_source`、`utm_medium`、`utm_campaign`、`referrer_host`、`gclid/fbclid`（视采集实现而定）。

- **作为池条件**（推荐）：
  - 搜索池：`{"all":[{"field":"referrer_host","op":"in","value":["google.com","www.google.com","bing.com"]}]}`
  - 广告池：`{"all":[{"field":"utm_source","op":"eq","value":"facebook"}]}`
- **不建议作为种子维度**：来源是“这一次怎么进来的”，不是“这个人是谁”。拿来源当种子会让同一人从广告进、再从搜索进时换分身，与防飘直接冲突。粘性 cookie 永远优先于来源。

合规边界不变：来源分身只用于归因、落地页一致性与正常分流，不做审核规避。

## 7. 后端接口（后台）

| 动作 | 路径 | 说明 |
| --- | --- | --- |
| 保存分身池 | `POST /admin/s/{site}/responses/slots/{ref}/groups` | 新增 `policy` |
| 保存防飘设置 | `POST /admin/s/{site}/responses/slots/{ref}/seed` | 新增，`seeds[]` 多选 |
| 新建分身 | `POST /admin/s/{site}/responses` | 新增 `parent_id` 可选 |

CLI：`doppel:seed`、`doppel:sticky`、`slot:seed --seeds=cookie,ip`、`group:policy`。

## 8. 已知限制

- Safari ITP 可能把 `dfid` 砍到 7 天，过期后走降级链。
- 隐私模式永远拿不到 cookie，必然重算；不为它引入深度指纹。
- 整池同时熔断时仍会返回候选（宁可返回旧内容也不出空白页），同时计 `degraded`。
