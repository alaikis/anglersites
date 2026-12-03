---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_51164d35eefd11f1a20652540072b1e8
    ReservedCode1: eia2xo3dvXcBa0hoLoJkTdIYuD8cE7e8B+0CMcj3+uza9yK1ZJzZUPoDp2FPmLIAbCLuk/gywoAhV/UGpWWahbRyPlgpcEvD6FwvKkipyUw4o2gP+NLkkOsP9lJMVH04p3u+x5xDxR99vXUFskupGl4A1QtjT/DqViXHkPGaxUwNb/f2JMXyBD2X+KY=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_51164d35eefd11f1a20652540072b1e8
    ReservedCode2: eia2xo3dvXcBa0hoLoJkTdIYuD8cE7e8B+0CMcj3+uza9yK1ZJzZUPoDp2FPmLIAbCLuk/gywoAhV/UGpWWahbRyPlgpcEvD6FwvKkipyUw4o2gP+NLkkOsP9lJMVH04p3u+x5xDxR99vXUFskupGl4A1QtjT/DqViXHkPGaxUwNb/f2JMXyBD2X+KY=
---

# 任务：分身作用域扩展

## 已完成（随 2026-12-03 那次发布一并上线）
- [x] 条目分身独立页 `/admin/s/{site}/entries/{id}/variants`
- [x] 灵魂条件组独立页 `/admin/s/{site}/souls`
- [x] 新建分身的条件改 字段 / 操作符 / 值 行式表单（`Variants::conditionsFromRows`）
- [x] 新建分身的替换内容按集合 fields 动态生成（`Variants::payloadFromFields`）
- [x] 高级 `conditions_json` / `payload_json` 保留为覆盖项

## 状态备注（2026-12-04 更新）

media / term / template 三类的分身在设计上已被 `2026-12-03-template-tags` 吸收，不再按本文件的方案单独实施：

- 原计划的 media 分身（第 4 项）→ 改为模板标签 `[[media:ref variant=名字]]` + 标签分身，只覆盖 alt/title 等属性；
- 原计划的 term 分身（第 5 项）→ 改为 `[[term:category/xxx variant=名字]]` 与归档页自定义骨架，文案差异走分身；
- 原计划的 template 分身（第 6 项）→ 改为模板骨架 + `variant=` 属性覆盖，不再单独维护 template 作用域；
- 合并顺序（第 7 项）落定为 `entry → block → tag`，写在 `PublicSite::build()` 与 `app/TemplateTags.php` 注释里；
- 索引（第 1 项）由 `012_variant_scope_index.sql`（soul-unify）与 `013_template_body.sql` 覆盖，`Variants::TARGETS` 现为 `entry/block/tag`。

下面保留原始计划，仅作历史参考，勾选状态不再更新。

## 待实施
- [ ] 1. `migrations/012_variant_scope_index.sql`：`(site_id, target, target_ref)` 索引
- [ ] 2. `Variants::forTarget()` + target/ref 归属校验，target 白名单收敛为 entry/media/term/template
- [ ] 3. `Variants::applyTo()` 按白名单过滤 payload 键，越界键丢弃并记日志
- [ ] 4. `PublicSite` 接入 media（alt / title / filename）
- [ ] 5. 归档页接入 term（name / slug / description / SEO）
- [ ] 6. 模板渲染接入 template（tokens 覆盖）
- [ ] 7. 固定合并顺序 entry → media → term → template
- [ ] 8. `views/pages/entry_variants.php` 泛化为 `views/pages/variants.php`
- [ ] 9. 新增路由 `GET /admin/s/{site}/variants/{target}/{ref}` 与后台三处「分身 N」入口
- [ ] 10. `tests/variant_scope_test.php`：四类对象各自命中 / 兜底 / 优先级 / 跨站拒绝 / 白名单越界丢弃
- [ ] 11. `tests/variant_test.php` + `entry_page_test.php` 回归不被影响
- [ ] 12. 纳入 `scripts/verify.sh`，verify-report 回填
*（内容由AI生成，仅供参考）*
