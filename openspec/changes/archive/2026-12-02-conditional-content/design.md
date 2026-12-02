# Design — conditional-content

完整设计文档：`docs/design/2026-12-02-conditional-content-and-streaming-ssr.md`（v2）。本文件只保留落地决策摘要，避免两份文档漂移。

## 1. 为什么不做整页 Streaming SSR

现有前台链路是 `public/index.php` → Host 定位站点 → `PublicSite::render()` → `PublicSite::build()` → `Views::render('site')` → `Res::html()` 一次性输出。整页 streaming 只能优化首字节，无法解决「同一 URL 对不同访客展示不同内容」这个真问题，还会打断 SEO 抓取与缓存策略。因此选择「内容资源 + 条件变体」，在 `build()` 里做一次 resolve 即可。

## 2. 能力边界三分

| 类别 | 用途 | 是否实现 |
| --- | --- | --- |
| A 合规定向 | 按国家/州/城市决定展示、拒绝、年龄门 | 实现（P0） |
| B 按客户端分流 | 设备、语言、爬虫分类，用于 SEO 与防护 | 实现（P1） |
| C 规避审核 | 对平台审核方隐藏真实内容 | 不实现 |

判断准则：只服务 A 与 B。任何「识别审阅者/审核方」的字段一律不提供，`is_bot` 只用于 SEO 与防护分类。

## 3. 数据模型

- `sites.rating` / `sites.deployment_mode` / `sites.geo_mode`，`entries.rating` 为空即继承站点。
- `geo_rules(site_id, entry_id, effect, country, region, city, min_age, title, message, enabled)`，条目级优先。
- `compliance_log(month, site_id, entry_id, decision, reason, rating, country, region, city, geo_source, rule_id, ip_hash, path, created_at)`，只记非 allow。
- `variants(site_id, entry_id, collection_id, target, target_ref, name, priority, status, is_fallback, conditions_json, payload_json, hit_count)`。

## 4. 判定顺序

```
render(site, path)
  └─ Gate::forSite(site)            // 站点级：geo_mode / 站点 rating
       ├─ allow → 继续
       └─ block/age_gate/notice → 门禁页（不含真实内容，noindex）
  └─ build()
       ├─ 解析 entry
       ├─ Gate::forEntry(site, entry)   // 条目级规则覆盖站点级
       │    └─ 非 allow → 门禁页 + 审计
       └─ Variants::forEntry(...)       // 合规通过后才做内容变体
            ├─ 命中 → apply() 替换展示数据，写 X-Variant
            └─ 未命中 → 原内容，X-Variant: none
```

关键点：**合规先于变体**。先判断「这个访客能不能看」，再判断「给他看哪一版」，避免用变体绕开地理门禁。

## 5. 上下文与隐私

- `Context::collect()` 一次请求只计算一次，白名单字段固定，不落库。
- Geo 用本地 mmdb 查询，不调用外部 Geo API，避免把访客 IP 外发。
- IP 只在审计里存 HMAC 摘要，带月份分区，90 天清理。
- bucket 用 `ab_bucket` cookie（一年、Lax），不含个人信息。

## 6. 解析缓存

`Variants::$resolved` 是请求级静态缓存，key = `site|target|entry|ref|ctx指纹`。上下文进指纹，保证后台 `__ctx` 预览与真实请求不会串味；`create/update/remove` 内部自动 `flush()`，避免同请求内写入后读到旧结果。

## 7. 缓存与 SEO

- 有条件变体的页面不做公共缓存，`Cache-Control: private, max-age=0`。
- utm 不进缓存键。
- 差异较大的变体 canonical 指向主版本。
- `hit_count` 只做聚合计数，不落 IP/UA。
