---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_4ca39f04ee9a11f1961f525400f8a581
    ReservedCode1: yOlv/o7O0uXdVpyCB/FpSJfJ3xZiE08aiUoEmslglNlLDI1aOhUVA6iXeKggjVqENt0/Wm6AgS5JkGDHNP+PyEvXhvL0gjg+zu8ovsa1BHpVHj9J6FME0FfEE9wc+cvgTw6a1TWHgEX33GtUwsnIf7EJoSyrAEY3SG43VeMciYSUKgWRiDGM54ZztRY=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_4ca39f04ee9a11f1961f525400f8a581
    ReservedCode2: yOlv/o7O0uXdVpyCB/FpSJfJ3xZiE08aiUoEmslglNlLDI1aOhUVA6iXeKggjVqENt0/Wm6AgS5JkGDHNP+PyEvXhvL0gjg+zu8ovsa1BHpVHj9J6FME0FfEE9wc+cvgTw6a1TWHgEX33GtUwsnIf7EJoSyrAEY3SG43VeMciYSUKgWRiDGM54ZztRY=
---

# 验证报告：影分身（doppelganger）

- 日期：2026-12-03
- 命令：`bash scripts/verify.sh 8126`
- 结论：**VERIFY PASSED**（全量 503 断言，0 失败）

## 一、套件结果

| 套件 | 结果 |
| --- | --- |
| compliance_test | PASS 40 / FAIL 0 |
| variant_test | PASS 68 / FAIL 0 |
| entry_page_test | PASS 49 / FAIL 0 |
| response_test | PASS 87 / FAIL 0 |
| doppel_test（新增） | PASS 71 / FAIL 0 |
| admin_test | 32 passed / 0 failed |
| e2e | PASS 156 / FAIL 0 |

## 二、doppel_test 覆盖面

1. **结构**：`responses.parent_id / fail_count / fail_streak / degraded_until / last_ok_at`、`response_groups.policy`、`response_slots.seed_json`、`doppel_sticky` 表与 `ux_doppel_sticky`、`idx_responses_parent`、`idx_responses_health` 均存在。
2. **不飘**：同一 `dfid` 连续 5 次拿到同一分身；换 IP / 换 UA / 改权重都不换。
3. **降级**：`cookie` 缺席时按 `ip`、`lang` 重算；IPv4 归一 `/24`、IPv6 归一 `/64`，末位变动不换分身。
4. **策略**：`weighted` 400 次采样两条都出现且高权重占多数；`failover` 主备切换；`least_fail` 绕开常挂的。
5. **熔断**：连续 3 次失败进入降级、300 秒内不被选、成功后清零、全池降级仍返回候选不出空白。
6. **来源**：`utm_source=google`、`referrer_host in [google.com,...]` 各自命中对应池；都不中时走兜底池。
7. **血缘**：自指、二层派生、跨槽挂靠均被拒；分身删除自动解绑；手动解绑生效；90 天过期绑定可清理。
8. **配置规范化**：`cookie` 自动提到种子链首；非法维度被丢弃；空数组回落 `cookie`；非法 policy 回落 `weighted`。

## 三、过程中修复的缺陷

| 缺陷 | 表现 | 修复 |
| --- | --- | --- |
| 时间口径不一致 | `degraded_until`（`Y-m-d H:i:s`）与 `Str::now()`（ISO）字符串比较恒错，熔断永不生效 | `healthy()` 改 `strtotime` 统一按时间戳比较；`markFail()` 写 ISO |
| explain 只看分身条件 | 池条件未开的池也被标命中，诊断误导 | `explain()` 补 `group_exists / group_status / group_open / group_policy / hit / group_explain` |
| status 类型判断 | 用 `(int)` 比 `'active'` 恒为假 | 改字符串比较 |
| Db::update 参数混用 | `'id = ?'` + 位置参数与命名参数混绑，写入被吞（防飘设置保存无效） | `slotSeed()` 与 `bin/response.php` 统一改 `id = :id` 命名参数 |

## 四、遗留说明

- `response_test` 中媒体附件 / Range 两项在本地存储环境 SKIP，与本次改动无关。
*（内容由AI生成，仅供参考）*
