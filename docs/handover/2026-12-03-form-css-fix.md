# 2026-12-03 多页表单无 CSS 样式：逐页分析与修复

## 一、症状

后台多个页面（`/admin/s/<slug>/...`）里，表单输入框显示为浏览器默认外观：无边框、无内边距、无圆角，与页面其它已样式化控件明显割裂。

## 二、根因（三处叠加，均落在 `public/assets/app.css`）

| 编号 | 根因 | 说明 |
| --- | --- | --- |
| R1 | `.input` 类未定义 | 模板里 34 处 `<input class="input">` / `class="input mono"` 是项目约定的类名，但 CSS 从未写过 `.input` 规则，等于类名空转 |
| R2 | 无 `type` 属性的 `<input>` 不匹配属性选择器 | 基础样式写成 `input[type=text],input[type=email],...`，属性选择器**不会**匹配"没写 type"的 input（浏览器默认行为是 text，但 CSS 选择器不认），共 14 处 |
| R3 | 部分控件类型无兜底 | `input[type=checkbox]`、`input[type=file]`、`input[type=color]` 只在 `.checkbox input`、`.field-chk input`、`.be-img-row input` 等容器内才有规则，裸用（如 settings 页确认框、media 页上传框）无样式 |

R1 与 R2 在响应式上重叠：出问题的 14 个控件**同时**带 `class="input"` 又没写 `type`，两道口子都漏，所以彻底裸奔。

## 三、逐页分析

| 页面 | 受影响控件 | 结论 |
| --- | --- | --- |
| `views/pages/responses.php` | 7 | R1+R2：分身/槽位/分身池内联表单的主输入全部无样式，这是最明显的一页 |
| `views/pages/taxonomy.php` | 5 | R1+R2：分类/标签新增表单输入无样式 |
| `views/pages/routes.php` | 2 | R1+R2：路由重定向目标输入无样式 |
| `views/pages/entries.php` | 0 | textarea 走元素选择器已覆盖；label 内 input 均显式 `type="text"`，无需改 |
| `views/pages/template_edit.php` | 0 | 主输入显式 `type="text"`，`.tpl-field` 已定义；color/range 由本次兜底规则统一尺寸 |
| `views/pages/settings.php` | 0 | 字段全在 `.field` 内，仅裸 checkbox 靠本次兜底 |
| `views/pages/media.php` | 0 | file input 业务上 `display:none`，本次补 `input[type=file]` 兜底 |
| `views/pages/collections.php` | 0 | 全部显式 `type="text"` |
| `views/pages/collection_edit.php` | 0 | 同上 |
| `views/pages/domains.php` | 0 | 同上 |
| `views/pages/analytics.php` | 0 | 仅一个 select，元素选择器已覆盖 |
| `views/pages/dashboard.php` | 0 | 无表单控件 |
| `views/pages/templates.php` | 0 | 仅 hidden input 与按钮 |
| `views/pages/entry_edit.php` | 0 | 表单在 `views/partial/entry_form.php`，控件均带 `.input` 且显式 type |
| `views/partial/entry_form.php`、`field_editor.php`、`block_editor.php`、`rich_text.php` | 0 | 无 type 缺失；类名均已定义 |
| `views/auth.php`、`views/onboarding.php` | 0 | 引用同一份 `app.css`，控件显式 type |

> 说明：`views/pages/docs.php` 的 `doc-*` 类由该文件内联 `<style>` 提供，不在本次范围。

## 四、修复内容

`public/assets/app.css` 第 36 行起的基础输入规则组做了三件事：

1. 选择器组补 `input:not([type])` 与 `.input`，并补齐常用 type（`tel`/`search`/`date`/`time`/`datetime-local`/`month`/`week`）；
2. 统一 `box-sizing:border-box;max-width:100%;min-width:0`，保证窄屏与表格内不撑破布局；
3. 新增 `checkbox`/`radio`/`file`/`color` 兜底、`disabled/readonly` 态与 `::placeholder` 颜色。

提交：`6f8d6d6 fix(admin): 修复多页表单无样式——补齐 .input 类、无 type 属性的 input 与 checkbox/file/color 兜底`

## 五、验证

1. 静态覆盖审计：遍历 `views/**/*.php` 全部 `input|select|textarea`，按修复后的选择器判定，**未覆盖控件 = 0**；
2. 渲染核对：用 `temp/form-css-harness.html` 复刻五类真实写法（`.input`、无 type、`type=text` 对照、checkbox/file/color/range、表格内联表单），引用修复后的 `app.css` 截图比对，五区块控件外观一致，无浏览器默认外观残留；
3. PHP 语法自检：`views/**` 全部文件语法错误 0（CSS 改动不涉及 PHP，仍做回归）。

## 六、上线状态

- 已 push 到 `origin/main`（`6f8d6d6`）。
- 线上 `https://sites.elstella.net/assets/app.css` 回源实测 22622 字节（= 修复前的仓库版本，含 `side-toggle`，不含 `input:not([type])`），说明**线上仍是修复前版本**；带缓存参数的探测本来就应 MISS，需发布后复验。
- Jenkins job `sites_elstella_net` 自动发布仍处断链状态，本次需走 `scripts/deploy-demo.ps1` 直连发布（`$env:DEMO_SSH_PASS`）。

### 发布后复验清单

```
# 1. 回源确认新规则已上线（应包含 input:not([type]) 与 .input）
curl -s "https://sites.elstella.net/assets/app.css?probe=$RANDOM" | grep -c "input:not(\[type\])"

# 2. 确认页面引用的 v 值已变化（filemtime 版本串）
curl -s https://sites.elstella.net/login | grep -o 'app.css?v=[0-9]*'

# 3. 登录后台逐页目视：responses / taxonomy / routes
```

回滚：`cp /www/wwwroot/sites.elstella.net/app/public/assets/app.css` 的发布前备份即可，静态文件无状态。
