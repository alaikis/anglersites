---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_84974a5fee5211f1a20652540072b1e8
    ReservedCode1: bTuy0by5wlHew6Q7uKTyh4Wdd23p0J2UiTtmIHvAEdgMToufraD3zXM7waLQcld2hPJztDyJGC6N+iZnSjK/8bFQxA1Djd+7ZOpoSVFQ2Vf1Ehj5MsYHadH76TUf4VEP8hzY0JngboJZOgOgC+JBGmFja75AvKsNvhIjqjIPt2JRngyEpkmCYifweKQ=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_84974a5fee5211f1a20652540072b1e8
    ReservedCode2: bTuy0by5wlHew6Q7uKTyh4Wdd23p0J2UiTtmIHvAEdgMToufraD3zXM7waLQcld2hPJztDyJGC6N+iZnSjK/8bFQxA1Djd+7ZOpoSVFQ2Vf1Ehj5MsYHadH76TUf4VEP8hzY0JngboJZOgOgC+JBGmFja75AvKsNvhIjqjIPt2JRngyEpkmCYifweKQ=
---

# 交付说明：条件内容 + 合规底座（conditional-content）

- 变更编号：`conditional-content`
- 阶段：P0 合规底座 + P1 条件变体内核（阶段代码完成，P1.5 年龄门与后台变体页留待下一阶段）
- 归档目录：`openspec/changes/archive/2026-12-02-conditional-content/`
- 设计文档：`docs/design/2026-12-02-conditional-content-and-streaming-ssr.md`（v2）
- 验证结果：`bash scripts/verify.sh 8100` → VERIFY PASSED

## 一、这次做了什么

### P0 合规底座

| 文件 | 改动 |
| --- | --- |
| `migrations/003_compliance.sql` | 新增 `sites.rating` / `deployment_mode` / `geo_mode`、`entries.rating`、`geo_rules`、`compliance_log` 及索引 |
| `app/Compliance.php` | `Rating`、`Deployment`、`GeoPolicy`、`ComplianceException`、`Geo`、`GeoRules`、`Gate`、`ComplianceLog` |
| `app/Repo.php` | `Sites::create()` 写默认合规字段、`Sites::updateCompliance()`、`Entries::setRating()` |
| `app/Controllers/PublicSite.php` | `render()` 站点级门禁；`build()` 条目级门禁；后台预览绕过 |
| `app/Controllers/Admin.php` | 设置保存接合规字段，校验失败回显错误 |
| `views/pages/settings.php` | 「内容分级与合规」区块 |
| `bin/compliance.php` | site:set / site:show / rule:add / rule:list / rule:on / rule:off / rule:rm / log / prune / check / help |
| `tests/compliance_test.php` | 40 条断言 |

核心约束：`rating !== general` 且 `deployment_mode === saas_shared` 时 `Rating::assert()` 直接抛异常，站点和条目两个入口都拦。

### P1 条件变体内核

| 文件 | 改动 |
| --- | --- |
| `migrations/004_variants.sql` | `variants` 表 + 3 个索引 |
| `app/Context.php` | 白名单字段采集、请求级缓存、`ab_bucket` cookie、`preset()` |
| `app/Conditions.php` | 13 种操作符、单层 `all` + 值数组 OR、`validate/assert/matches/explain` |
| `app/Variants.php` | `forEntry` / `forBlock` / `resolve` / `apply` / `bump` / `create` / `update` / `remove` / `flush` |
| `app/Render.php` | `Render::entryBody()`，处理 `variant-slot` 块占位 |
| `views/site.php` | 两处详情正文改走 `Render::entryBody($entry)` |
| `app/Controllers/PublicSite.php` | 合规通过后应用变体，输出 `X-Variant` / `X-Variant-Source`；`context()` 支持 `__ctx` 预览注入 |
| `bin/variant.php` | add / list / on / off / rm / test / check |
| `tests/variant_test.php` | 68 条断言 |

判定顺序固定为：站点门禁 → 条目门禁 → 内容变体。合规先于变体，避免用变体绕开地理限制。

## 二、怎么用

### 1. 站点分级与部署模式

后台「设置 → 内容分级与合规」，或 CLI：

```bash
php bin/compliance.php site:set --site=demo --rating=restricted --deployment=tenant_domain --geo=strict
php bin/compliance.php site:show --site=demo
```

`deployment_mode=saas_shared` 时只能设 `general`，改不上去是预期行为。

### 2. 地理规则

```bash
php bin/compliance.php rule:add --site=demo --country=US --region=CA --effect=allow
php bin/compliance.php rule:add --site=demo --country=US --region=UT --effect=block --title=地区限制 --message=该内容在您所在地区不可用
php bin/compliance.php rule:list --site=demo
php bin/compliance.php log --site=demo --limit=50
```

`effect` 支持 `allow` / `block`（451） / `age_gate` / `notice`。条目级规则优先于站点级；GeoIP 无法定位时按最严格策略处理。

### 3. 条件变体

```bash
php bin/variant.php add --site=demo --entry=<entry_id> --name="西语版" \
  --conditions='{"all":[{"field":"language","op":"starts_with","value":"es"}]}' \
  --payload='{"title":"Guía de pesca"}'
php bin/variant.php test --site=demo --entry=<entry_id> --language=es-ES
php bin/variant.php check --conditions='{"all":[{"field":"device","op":"in","value":["mobile","tablet"]}]}'
```

正文块级变体：内容里放 `{"type":"variant-slot","ref":"cta"}`，配 `--target=block --ref=cta` 的变体，渲染时整块替换。

### 4. 后台预览指定上下文

模板预览 URL 追加 `__ctx=device=mobile&language=es-ES&country=ES`，仅白名单字段生效。

## 三、测试

```bash
bash scripts/verify.sh 8100
```

| 测试 | 结果 |
| --- | --- |
| lint | ok |
| migrate | ok（003、004 已应用） |
| compliance_test | PASS 40 / FAIL 0 |
| variant_test | PASS 68 / FAIL 0 |
| entry_page_test | PASS 49 / FAIL 0 |
| e2e | PASS 156 / FAIL 0 |

## 四、回滚

1. 代码回滚到改动前提交即可，两个迁移表留着不影响旧代码（旧代码不读这些表）。
2. 只想关功能不想回滚代码：站点 `geo_mode=off` 且删掉/暂停全部变体，行为回到改动前。
3. `compliance_log` 可随时清空，属纯审计数据。

## 五、还没做的

1. 后台变体管理页（列表 / 新建 / 条件体检 / 上下文预览），目前只有 CLI。
2. P1.5 年龄门：`AgeVerifier` 接口、L1 声明式校验、签名 cookie。当前 age_gate 只到门禁页与规则层。
3. 变体命中报表，`hit_count` 目前只累计不分日。

## 六、风险提示

1. 限制性内容只能走 `tenant_domain` 或 `self_hosted`；共享 SaaS 层被硬拦，别试图改前端绕。
2. GeoIP 库缺失会全部走最严格策略，上线前先确认 mmdb 文件就位，否则正常访客会被挡。
3. 有条件变体的页面不做公共缓存，`Cache-Control: private, max-age=0`，CDN 侧需要同步排除。
4. `X-Variant` 是调试头，生产可考虑按 UA 分类只在非 bot 请求返回。
*（内容由AI生成，仅供参考）*
