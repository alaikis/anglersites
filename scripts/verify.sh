#!/usr/bin/env bash
# 本地验证脚本：全量 PHP 语法检查 + 起内置服务器跑专项与端到端测试
# 用法：bash scripts/verify.sh [port]
set -u

cd "$(dirname "$0")/.." || exit 1
PORT="${1:-${PORT:-8100}}"
BASE="http://127.0.0.1:${PORT}"
FAIL=0

echo "== 1/5 PHP 语法检查 =="
if command -v php >/dev/null 2>&1; then
  # 只认真正的语法错误，忽略 PHP startup 阶段的扩展加载警告
  LINT_BAD=$(find app views public bin tests -name '*.php' -print0 2>/dev/null | xargs -0 -n1 php -l 2>&1 | grep -Ei 'parse error|errors parsing' || true)
  if [ -n "$LINT_BAD" ]; then
    echo "$LINT_BAD"
    FAIL=1
  else
    echo "lint ok"
  fi
else
  echo "php not found"
  exit 1
fi

echo "== 2/5 迁移 =="
php bin/migrate.php >/dev/null 2>&1 && echo "migrate ok" || echo "migrate skipped"

echo "== 3/5 启动内置服务器 ${BASE} 并跑测试 =="
php -S "127.0.0.1:${PORT}" -t public public/index.php >/dev/null 2>&1 &
SRV=$!
cleanup() { kill "$SRV" >/dev/null 2>&1 || true; }
trap cleanup EXIT INT TERM

for i in 1 2 3 4 5 6 7 8 9 10; do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${BASE}/healthz" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

echo "-- 专项：compliance_test --"
php tests/compliance_test.php "${BASE}" || FAIL=1
echo "-- 专项：variant_test --"
php tests/variant_test.php "${BASE}" || FAIL=1
echo "-- 专项：entry_page_test --"
php tests/entry_page_test.php "${BASE}" || FAIL=1
echo "-- 专项：response_test（响应池/资产/镜像/slug 路由）--"
php tests/response_test.php "${BASE}" || FAIL=1
echo "-- 专项：analytics_variant_log_test（访问日志记本体/分身与命中规则）--"
php tests/analytics_variant_log_test.php "${BASE}" || FAIL=1
echo "-- 专项：analytics_prune_test（日志保留期/手动清理/CSRF）--"
php tests/analytics_prune_test.php "${BASE}" || FAIL=1
echo "-- 专项：plugins_test（扩展：Hooks/清单/启停/前台扩展点）--"
php tests/plugins_test.php "${BASE}" || FAIL=1
echo "-- 专项：block_code_test（HTML 源码/自定义 JS/原样输出）--"
php tests/block_code_test.php || FAIL=1
echo "-- 专项：entries_publish_test（有未发布改动：单条/批量/一键发布）--"
php tests/entries_publish_test.php "${BASE}" || FAIL=1
echo "-- 专项：responses_collapse_test（本体/分身折叠与编辑页）--"
php tests/responses_collapse_test.php "${BASE}" || FAIL=1
echo "-- 专项：entry_variants_inline_test（内容列表变体内联分组展开）--"
php tests/entry_variants_inline_test.php "${BASE}" || FAIL=1
echo "-- 专项：entry_variant_edit_test（编辑页分身入口/变体编辑/预览）--"
php tests/entry_variant_edit_test.php "${BASE}" || FAIL=1
echo "-- 专项：page_tag_variant_test（[[page:x]] 认条目级变体）--"
php tests/page_tag_variant_test.php || FAIL=1
echo "-- 专项：doppel_test（影分身粘性/策略/熔断/来源分池）--"
php tests/doppel_test.php "${BASE}" || FAIL=1
echo "-- 专项：bot_test（机器判定档位/条件隔离/统计口径）--"
php tests/bot_test.php "${BASE}" || FAIL=1
echo "-- 专项：risk_test（风险分分档/可解释/弱指纹/条件隔离）--"
php tests/risk_test.php "${BASE}" || FAIL=1
echo "-- 专项：soul_test（灵魂条件组/条目级分身后台）--"
php tests/soul_test.php "${BASE}" || FAIL=1
echo "-- 专项：naming_terms_test（术语统一/迁移改名/兼容视图与别名）--"
php tests/naming_terms_test.php || FAIL=1
echo "-- 专项：admin_test（后台动态响应/分类标签/短链路由）--"
php tests/admin_test.php "${BASE}" || FAIL=1
echo "-- 专项：onboarding_test（新建站点入口/已有站点用户可建新站）--"
php tests/onboarding_test.php "${BASE}" || FAIL=1
echo "-- 专项：sidebar_menu_test（后台侧边栏菜单：无障碍/折叠态交互/状态恢复）--"
php tests/sidebar_menu_test.php || FAIL=1
echo "-- 专项：shop_products_test（WooCommerce 式电商：商品/购物车/优惠券/订单/运费/前台路由/模板标签）--"
php tests/shop_products_test.php "${BASE}" || FAIL=1
echo "-- 专项：analytics_test（埋点/PV upsert/UV 去重/机器人隔离）--"
php tests/analytics_test.php "${BASE}" || FAIL=1
echo "-- 专项：template_tags_test（模板源 body/标签展开/标签分身/净化）--"
php tests/template_tags_test.php "${BASE}" || FAIL=1
echo "-- 专项：i18n_test（多语言注册/语言解析/按语言取版本/hreflang/零变化回归）--"
php tests/i18n_test.php "${BASE}" || FAIL=1
echo "-- 专项：ads_test（广告配置门控/同意/CAPI+MP 载荷/event_id 去重/PII 哈希）--"
php tests/ads_test.php "${BASE}" || FAIL=1
echo "-- 专项：ads_meta_test（Meta 广告一键接入 OAuth/Pixel 发现/配置写入）--"
php tests/ads_meta_test.php || FAIL=1
echo "-- 专项：page_design_test（整页设计器 CRUD/嵌套渲染/兼容/全局样式）--"
php tests/page_design_test.php || FAIL=1
echo "-- 专项：home_design_test（首页设计文档优先/条件区块/回退零回归）--"
php tests/home_design_test.php || FAIL=1
echo "-- 专项：notifications_test（通知体系：SMTP/渠道/投递/联系表单单元）--"
php tests/notifications_test.php || FAIL=1
echo "-- 专项：notify_http_test（联系表单提交 + 通知中心/设置页 HTTP）--"
php tests/notify_http_test.php "${BASE}" || FAIL=1
echo "-- 专项：trust_signals_test（严格信任信号：真人/时区对齐/机器字段禁区）--"
php tests/trust_signals_test.php || FAIL=1
echo "-- 专项：page_hero_test（[[page:slug]] 引用 pages body / when soul / 发布快照）--"
php tests/page_hero_test.php || FAIL=1
echo "-- 专项：blocks_elementor_standard_test（45 个 Elementor 标准组件 + 统一渲染器）--"
php tests/blocks_elementor_standard_test.php || FAIL=1
echo "-- 专项：elementor 文档/令牌/渲染/绑定/模板/导入导出（单元）--"
php tests/elementor_document_test.php || FAIL=1
php tests/elementor_tokens_test.php || FAIL=1
php tests/elementor_render_test.php || FAIL=1
php tests/elementor_binding_test.php || FAIL=1
php tests/elementor_template_test.php || FAIL=1
php tests/elementor_import_export_test.php || FAIL=1
echo "-- 专项：elementor_editor_test（统一编辑器/后台 JSON/旧入口退役）--"
php tests/elementor_editor_test.php "${BASE}" || FAIL=1
echo "-- 专项：elementor_mcp_test（MCP 工具/文档章节）--"
php tests/elementor_mcp_test.php "${BASE}" || FAIL=1
echo "-- 专项：api_shop_test（商城 REST API + Webhook 出站 + MCP 下单）--"
php tests/api_shop_test.php "${BASE}" || FAIL=1
echo "-- 专项：customer_account_test（客户账户：注册/登录/会话/我的订单/地址簿/MCP）--"
php tests/customer_account_test.php "${BASE}" || FAIL=1
echo "-- 专项：shop_abandoned_test（弃单挽回：识别/状态/提醒/成交转化/MCP）--"
php tests/shop_abandoned_test.php "${BASE}" || FAIL=1
echo "-- 专项：shop_wishlist_test（心愿单：CRUD/降价提醒/前台/MCP）--"
php tests/shop_wishlist_test.php "${BASE}" || FAIL=1
echo "-- 专项：payment_test（线上支付网关：Stripe/PayPal/支付宝/微信 + 退款 + Webhook + MCP 凭据）--"
php tests/payment_test.php "${BASE}" || FAIL=1
echo "-- 专项：shop_s25_test（S25 扩展：礼品卡/数字商品/捆绑销售/订阅 + 前台下载 + 后台路由 + MCP）--"
php tests/shop_s25_test.php "${BASE}" || FAIL=1
echo "-- 专项：element_presets_html_test（常规模板库/HTML 媒体分析替换/多选控件）--"
php tests/element_presets_html_test.php || FAIL=1
echo "-- 专项：css_scope_editor_test（编辑器画布注入站点模板真实样式）--"
php tests/css_scope_editor_test.php || FAIL=1
echo "-- 专项：html_slots_test（条目 HTML 元素化编辑：命名槽位提取/写回）--"
php tests/html_slots_test.php || FAIL=1
echo "-- 专项：html_slots_admin_test（元素化编辑后台端点 HTTP）--"
php tests/html_slots_admin_test.php "${BASE}" || FAIL=1
echo "-- 专项：mcp_slots_test（MCP entry_slots_extract/entry_slots_apply）--"
php tests/mcp_slots_test.php "${BASE}" || FAIL=1
echo "-- 专项：canvas_direct_edit_test（画布双击改字/点击换媒体）--"
php tests/canvas_direct_edit_test.php "${BASE}" || FAIL=1
echo "-- 专项：preview_layout_test（预览错乱根治：自由布局高度/CSS作用域/受控草稿预览）--"
php tests/preview_layout_test.php || FAIL=1
echo "-- 基线：e2e --"
php tests/e2e.php "${BASE}" || FAIL=1

if [ "$FAIL" -eq 0 ]; then
  echo "VERIFY PASSED"
else
  echo "VERIFY FAILED"
fi
exit "$FAIL"
