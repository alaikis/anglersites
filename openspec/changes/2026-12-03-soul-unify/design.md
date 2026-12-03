# 设计：灵魂统一配置

## 一、核心决策：条件源唯一，失败即失效

条件解析从"回落"改为"三态"：

```
conditionsFor(row) -> [?array $conds, string $source]
  soul_id 有值:
     灵魂 active            -> [$soulConds, 'soul']
     灵魂 paused/deleted/跨站 -> [null,      'soul_unavailable']   // 该分身本次不参与解析
  soul_id 为空:
     -> [$rowConds, 'self']
```

`resolve()` 遇到 `null` 直接 `continue`，不进入 `Conditions::matches()`。
这样"灵魂暂停"的语义是**分身下线**，而不是"分身退回到自己那套条件"。原因：

- `Conditions::matches(['all'=>[]]) === true`，空条件即全员命中，回落必然放宽；
- 运营在后台选了灵魂后不再填自身条件，回落只会得到空条件，等于全站改内容；
- 内容分流的失败模式必须是"少生效"，不能是"多生效"。

`effectiveConditions()` 保留（返回值仍是数组，供历史调用方兼容），内部复用 `conditionsFor()`，`null` 时返回 `['all'=>[]]`；真正影响渲染的 `resolve()` 走 `conditionsFor()`。

## 二、写入侧收敛

`Variants::create()` / `update()`：

- `soul_id` 非空 → 传入的 `conditions_json` 一律丢弃，落库为 `{"all":[]}`，并写入 `Log` 一条 `variant.conditions_ignored_by_soul`，便于排查"我填的条件怎么没生效"。
- `soul_id` 为空 → 行为不变，条件照常校验 `Conditions::assert()`。
- `soul_id` 必须属于同一站点且存在，否则 422（已有校验保留）。

好处：数据库里不再存在"看起来有、其实不生效"的条件，后台与线上行为一致。

## 三、目标类型扩展

`TARGETS` 变为 `['entry','block','tag','field']`。

- `entry`：条目分身，要求 `entry_id` 且校验归属；
- `block`：块级分身，`entry_id` + `target_ref`（块 ref）；
- `tag`：标签分身，`entry_id` 可空，`target_ref` 为标签 ref（如 `field.title`、`media.cover`、`token.accent`）；
- `field`：字段级（历史保留）。

索引 `(site_id,target,target_ref)` 支撑 `forTag()` 一类查询，避免全表扫描。

**本轮只做收口，不做渲染**：`tag` 的解析入口（`TemplateTags::expand()` 内 `variant=` 参数）由 `2026-12-03-template-tags` 变更实现。本变更先把 `target` 值、索引、校验与后台入口准备好，避免两个变更互相等待。

## 四、删除护栏

`Souls::remove()`：

- 先用 `usageOf()` 统计未删除的引用分身；
- 有引用 → 抛 `HttpError('该灵魂还被 N 个分身使用，先解除引用再删除', 422)`；
- 无引用 → 软删 + `status='paused'`（不变）。

`Souls::usageOf()` 返回 `[{id,name,target,target_ref,status}, ...]`，后台灵魂池页直接展示"被谁用"，运营据此判断能否解绑。

## 五、后台交互

分身页（`entry_variants.php`）：

- 「对谁生效」整块包进 `#cond-block`；
- 选中灵魂时：条件行所有控件 `disabled`（disabled 不提交，服务端自然拿到空条件）、"再添一行条件"按钮隐藏、区块顶部显示"条件来自灵魂：XXX，改条件请去灵魂池"；
- 选回「不引用」时恢复可用；
- 高级条件 JSON 文本框同样在选中灵魂时禁用，防止绕过。

灵魂池页（`souls.php`）：

- 每个灵魂显示"被 N 个分身使用"；
- `N > 0` 时删除按钮 `disabled`，`title` 提示先解绑。

## 六、兼容与回滚

- 迁移对历史数据只做 `UPDATE ... SET conditions_json='{"all":[]}' WHERE soul_id IS NOT NULL`：这些行的条件本来就不生效（灵魂优先），改后语义不变，不会造成线上内容变化。
- 回滚：删除 012 索引即可；代码侧 `conditionsFor()` 的 `null` 分支退回 `self::conditions($row)` 即恢复旧的回落行为（但会重新引入放宽风险，不建议）。

## 七、风险

| 风险 | 处置 |
| --- | --- |
| 灵魂暂停导致分身整体下线，运营以为"内容没换" | 灵魂池页显示引用数；暂停按钮旁注明"暂停后 N 个分身将停止生效" |
| 老分身只在自身条件里填了条件、同时又挂了灵魂 | 迁移会把这类条件清空，页面提交时也会提示条件来自灵魂；变更说明里写明需先在灵魂池补条件 |
| tag 目标已入库但渲染未接 | `Variants::create()` 对 `tag` 只校验 ref 非空；渲染由后续变更接入，期间 tag 分身不参与任何解析（`forTag()` 尚未被调用），无副作用 |
