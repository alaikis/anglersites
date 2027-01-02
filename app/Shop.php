<?php
declare(strict_types=1);

require_once __DIR__ . '/ShopPayment.php';

/**
 * 电商能力（WooCommerce 式）：商品目录 / 购物车 / 优惠券。
 *
 * 金额一律整数分；全部按 site_id 隔离；查询必须带 site_id。
 * 商品是独立实体（shop_products），不复用 entries 内容模型。
 * 购物车：游客签名 cookie 携带 cart token → shop_carts（items_json）。
 *
 * 订单/结算在后续交付拆分中接入（见 docs/superpowers/specs/2026-12-29-woo-cart-design.md）。
 *
 * 依赖：Support（Db/Str/Req/Res/HttpError）、Notifications、Render（sanitizeHtml）。
 */
final class Shop
{
    private const CART_COOKIE = 'ac_shop_cart';
    private const CART_TTL = 30 * 86400;

    /* ---------------- 站点商城设置（键值） ---------------- */

    /** 取站点商城设置（未设置给默认值） */
    public static function settings(string $siteId): array
    {
        $rows = Db::all('SELECT `key`, `value` FROM shop_settings WHERE site_id = ?', [$siteId]);
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['key']] = (string) $r['value'];
        }
        $def = [
            'enabled' => '1',
            'currency' => 'CNY',
            'shipping_mode' => 'flat', // free | flat | per_item | weight | threshold_free
            'shipping_flat_cents' => '0',
            'shipping_per_item_cents' => '0',
            'shipping_weight_per_kg_cents' => '0',
            'free_threshold_cents' => '0',
            'notify_on_order' => '1',
            'shop_email_enabled' => '1',
            'tax_enabled' => '0',
            'tax_rate' => '0',
            'tax_inclusive' => '0',
            'payment_gateway' => 'manual',
            'abandoned_remind_enabled' => '1',
            'wishlist_price_drop_enabled' => '1',
            'market_currencies' => '',
            'fx_rates' => '',
            // 线上支付网关凭据（站点隔离，打码显示；空 = 网关不可用）
            'stripe_secret_key' => '',
            'stripe_webhook_secret' => '',
            'paypal_client_id' => '',
            'paypal_client_secret' => '',
            'paypal_sandbox' => '0',
            'alipay_app_id' => '',
            'alipay_private_key' => '',
            'alipay_public_key' => '',
            'alipay_sandbox' => '0',
            'wechat_mch_id' => '',
            'wechat_app_id' => '',
            'wechat_api_key' => '',
            'wechat_sandbox' => '0',
            'public_base_url' => '',
        ];
        foreach ($def as $k => $v) {
            if (!array_key_exists($k, $map)) {
                $map[$k] = $v;
            }
        }
        return $map;
    }

    /* ---------------- 多币种 / 汇率（展示层） ---------------- */

    /** 市场货币列表（主币 + 市场外币）；未配置则取站点币种 + 已配置汇率的币种。 */
    public static function marketCurrencies(string $siteId): array
    {
        $s = self::settings($siteId);
        $primary = strtoupper(trim((string) ($s['currency'] ?? 'CNY'))) ?: 'CNY';
        $list = [
            'market_currencies' => array_map('strval', json_decode((string) ($s['market_currencies'] ?? ''), true) ?: []),
            'fx_rates' => array_map('floatval', json_decode((string) ($s['fx_rates'] ?? ''), true) ?: []),
        ];
        $out = [$primary];
        foreach ($list['market_currencies'] as $c) {
            $c = strtoupper(trim($c));
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        foreach (array_keys($list['fx_rates']) as $c) {
            $c = strtoupper(trim((string) $c));
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** 汇率：基础币（主币）→ 目标币。未配置目标币或目标为主币返回 1.0；$rates 可选覆盖。 */
    public static function fxRate(string $siteId, string $toCurrency, ?array $ratesOverride = null): float
    {
        $to = strtoupper(trim($toCurrency));
        if ($to === '') {
            return 1.0;
        }
        $primary = strtoupper(trim((string) (self::settings($siteId)['currency'] ?? 'CNY'))) ?: 'CNY';
        if ($to === $primary) {
            return 1.0;
        }
        $rates = $ratesOverride;
        if ($rates === null) {
            $rates = json_decode((string) (self::settings($siteId)['fx_rates'] ?? ''), true) ?: [];
            $rates = array_map('floatval', $rates);
        }
        $v = (float) ($rates[$to] ?? 0);
        return $v > 0 ? $v : 1.0;
    }

    /**
     * 跨币换算（展示层）：把 $from 币种的「分」换算为 $to 币种的「分」。
     * 主币 → 目标币：cents × fxRate(to)；目标币 → 主币：cents / fxRate(from)。
     * 未配置目标币汇率时按 1:1（不换算），避免误算。
     */
    public static function convertCents(string $siteId, int $fromCents, string $fromCurrency, string $toCurrency, ?array $ratesOverride = null): int
    {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));
        if ($from === '' || $to === '' || $from === $to) {
            return $fromCents;
        }
        $primary = strtoupper(trim((string) (self::settings($siteId)['currency'] ?? 'CNY'))) ?: 'CNY';
        $rates = $ratesOverride;
        if ($rates === null) {
            $rates = json_decode((string) (self::settings($siteId)['fx_rates'] ?? ''), true) ?: [];
            $rates = array_map('floatval', $rates);
        }
        // 主币为基准：rate[X] = 1 主币 = X 外币（分）
        if ($from === $primary) {
            $rate = (float) ($rates[$to] ?? 0);
            if ($rate <= 0) {
                return $fromCents; // 无汇率不换算
            }
            return (int) round($fromCents * $rate);
        }
        if ($to === $primary) {
            $rate = (float) ($rates[$from] ?? 0);
            if ($rate <= 0) {
                return $fromCents;
            }
            return (int) round($fromCents / $rate);
        }
        // 非主币互转：先 from→主币（cents/rateFrom），再 主币→to（×rateTo）
        $rateFrom = (float) ($rates[$from] ?? 0);
        $rateTo = (float) ($rates[$to] ?? 0);
        if ($rateFrom <= 0 || $rateTo <= 0) {
            return $fromCents;
        }
        $inPrimaryCents = (int) round($fromCents / $rateFrom);
        return (int) round($inPrimaryCents * $rateTo);
    }

    public static function setSetting(string $siteId, string $key, string $value): void
    {
        $now = Str::now();
        Db::q(
            'INSERT INTO shop_settings (site_id, `key`, `value`, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(site_id, `key`) DO UPDATE SET `value` = excluded.`value`, updated_at = excluded.updated_at',
            [$siteId, $key, $value, $now]
        );
    }

    /** 站点下单开关（shop_settings.enabled，默认开） */
    public static function enabled(string $siteId): bool
    {
        return self::settings($siteId)['enabled'] === '1';
    }

    /* ---------------- 商品 ---------------- */

    /** 站点商品（含已停用/已删；前台展示再过滤 enabled 与 deleted_at）。$filters 支持 tag/vendor/type/q */
    public static function list(string $siteId, bool $includeDeleted = false, bool $onlyEnabled = false, string $categoryId = '', array $filters = []): array
    {
        $sql = 'SELECT * FROM shop_products WHERE site_id = ?';
        $args = [$siteId];
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        if ($categoryId !== '') {
            $ids = self::categoryDescendants($siteId, $categoryId);
            $sql .= ' AND category_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = array_merge($args, $ids);
        }
        $sql .= ' ORDER BY sort_order ASC, created_at DESC';
        $rows = Db::all($sql, $args);
        $tag = trim((string) ($filters['tag'] ?? ''));
        $vendor = trim((string) ($filters['vendor'] ?? ''));
        $type = trim((string) ($filters['type'] ?? ''));
        $q = trim((string) ($filters['q'] ?? ''));
        $min = isset($filters['min_price_cents']) && $filters['min_price_cents'] !== '' ? (int) $filters['min_price_cents'] : null;
        $max = isset($filters['max_price_cents']) && $filters['max_price_cents'] !== '' ? (int) $filters['max_price_cents'] : null;
        $sort = trim((string) ($filters['sort'] ?? ''));
        if ($tag !== '' || $vendor !== '' || $type !== '' || $q !== '' || $min !== null || $max !== null) {
            $rows = array_values(array_filter($rows, static function (array $p) use ($tag, $vendor, $type, $q, $min, $max): bool {
                if ($tag !== '' && !in_array(mb_strtolower($tag), array_map('mb_strtolower', self::tags($p)), true)) {
                    return false;
                }
                if ($vendor !== '' && mb_strtolower((string) ($p['vendor'] ?? '')) !== mb_strtolower($vendor)) {
                    return false;
                }
                if ($type !== '' && mb_strtolower((string) ($p['product_type'] ?? '')) !== mb_strtolower($type)) {
                    return false;
                }
                if ($q !== '') {
                    $needle = mb_strtolower($q);
                    $hay = mb_strtolower((string) $p['name'] . ' ' . (string) ($p['sku'] ?? '') . ' ' . (string) ($p['summary'] ?? ''));
                    if (!str_contains($hay, $needle)) {
                        return false;
                    }
                }
                if ($min !== null || $max !== null) {
                    $price = self::effectivePriceCents($p);
                    if ($min !== null && $price < $min) {
                        return false;
                    }
                    if ($max !== null && $price > $max) {
                        return false;
                    }
                }
                return true;
            }));
        }
        if (in_array($sort, ['price_asc', 'price_desc', 'newest', 'name'], true)) {
            $priceMap = [];
            foreach ($rows as $p) {
                $priceMap[(string) $p['id']] = self::effectivePriceCents($p);
            }
            usort($rows, static function (array $a, array $b) use ($sort, $priceMap): int {
                if ($sort === 'price_asc' || $sort === 'price_desc') {
                    $cmp = ($priceMap[(string) $a['id']] ?? 0) <=> ($priceMap[(string) $b['id']] ?? 0);
                    if ($sort === 'price_desc') {
                        $cmp = -$cmp;
                    }
                    return $cmp !== 0 ? $cmp : ((int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0));
                }
                if ($sort === 'newest') {
                    return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
                }
                return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
            });
        }
        return $rows;
    }

    /** 商品有效价（分）：有启用变体取最低变体价（继承=商品价），否则商品价 */
    public static function effectivePriceCents(array $product): int
    {
        $base = (int) ($product['price_cents'] ?? 0);
        if (self::options($product) === []) {
            return $base;
        }
        $min = null;
        foreach (self::variants((string) ($product['site_id'] ?? ''), (string) ($product['id'] ?? ''), true) as $v) {
            $p = (int) $v['price_cents'] >= 0 ? (int) $v['price_cents'] : $base;
            if ($min === null || $p < $min) {
                $min = $p;
            }
        }
        return $min ?? $base;
    }

    /** 按 slug 取商品（未删；$enabledOnly 时要求上架） */
    public static function bySlug(string $siteId, string $slug, bool $enabledOnly = false): ?array
    {
        $sql = 'SELECT * FROM shop_products WHERE site_id = ? AND slug = ? AND deleted_at IS NULL';
        if ($enabledOnly) {
            $sql .= ' AND enabled = 1';
        }
        return Db::one($sql, [$siteId, $slug]);
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM shop_products WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    /** 建商品。返回新行；slug 冲突时自动加序号。 */
    public static function create(string $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('商品名称不能为空', 422, 'SHOP_NAME_REQUIRED');
        }
        $price = self::toInt((string) ($in['price_cents'] ?? '0'));
        if ($price < 0) {
            throw new HttpError('价格不能为负', 422, 'SHOP_PRICE_INVALID');
        }
        $stock = self::toInt((string) ($in['stock'] ?? '-1'));
        if ($stock < -1) {
            $stock = -1;
        }
        $sku = strtoupper(trim((string) ($in['sku'] ?? '')));
        $currency = strtoupper(trim((string) ($in['currency'] ?? ''))) !== ''
            ? strtoupper(trim((string) $in['currency'])) : self::settings($siteId)['currency'];

        $baseSlug = Str::slug((string) ($in['slug'] ?? ''));
        if ($baseSlug === '') {
            $baseSlug = Str::slug($name);
        }
        $slug = $baseSlug;
        $i = 1;
        while (Db::one('SELECT id FROM shop_products WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$siteId, $slug])) {
            $slug = $baseSlug . '-' . (++$i);
        }

        $id = Str::ulid();
        Db::insert('shop_products', [
            'id' => $id,
            'site_id' => $siteId,
            'slug' => $slug,
            'name' => mb_substr($name, 0, 200),
            'summary' => mb_substr(trim((string) ($in['summary'] ?? '')), 0, 500),
            'body_html' => (string) ($in['body_html'] ?? ''),
            'price_cents' => $price,
            'currency' => $currency !== '' ? $currency : 'CNY',
            'sku' => mb_substr($sku, 0, 64),
            'stock' => $stock,
            'weight_g' => max(0, self::toInt((string) ($in['weight_g'] ?? '0'))),
            'attrs_json' => json_encode(self::cleanAttrs($in['attrs'] ?? []), JSON_UNESCAPED_UNICODE),
            'images_json' => json_encode(self::cleanImages($in['images'] ?? []), JSON_UNESCAPED_UNICODE),
            'category_id' => self::cleanCategoryId($siteId, $in['category_id'] ?? ''),
            'product_type' => mb_substr(trim((string) ($in['product_type'] ?? '')), 0, 40),
            'tags_json' => json_encode(self::cleanTags($in['tags'] ?? []), JSON_UNESCAPED_UNICODE),
            'vendor' => mb_substr(trim((string) ($in['vendor'] ?? '')), 0, 60),
            'low_stock_threshold' => max(0, self::toInt((string) ($in['low_stock_threshold'] ?? '0'))),
            'allow_backorder' => !empty($in['allow_backorder']) ? 1 : 0,
            'meta_title' => mb_substr(trim((string) ($in['meta_title'] ?? '')), 0, 160),
            'meta_description' => mb_substr(trim((string) ($in['meta_description'] ?? '')), 0, 300),
            'related_ids' => json_encode(self::cleanRelated($in['related'] ?? []), JSON_UNESCAPED_UNICODE),
            'enabled' => array_key_exists('enabled', $in) ? (empty($in['enabled']) ? 0 : 1) : 1,
            'sort_order' => self::toInt((string) ($in['sort_order'] ?? '0')),
            'digital' => !empty($in['digital']) ? '1' : '0',
            'digital_media_id' => mb_substr(trim((string) ($in['digital_media_id'] ?? '')), 0, 64),
            'download_limit' => max(0, self::toInt((string) ($in['download_limit'] ?? '5'))),
        ]);
        if (array_key_exists('options', $in)) {
            Db::q('UPDATE shop_products SET options_json = ?, updated_at = ? WHERE id = ? AND site_id = ?',
                [json_encode(self::cleanOptions($in['options']), JSON_UNESCAPED_UNICODE), Str::now(), $id, $siteId]);
        }
        if (array_key_exists('variants', $in) && is_array($in['variants'])) {
            self::saveVariants($siteId, $id, $in['variants']);
        }
        if (array_key_exists('translations', $in) && is_array($in['translations'])) {
            self::saveTranslations($siteId, $id, $in['translations']);
        }
        return (array) self::get($siteId, $id);
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $row = self::get($siteId, $id);
        if (!$row) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        $patch = [];
        if (array_key_exists('name', $in)) {
            $n = trim((string) $in['name']);
            if ($n === '') {
                throw new HttpError('商品名称不能为空', 422, 'SHOP_NAME_REQUIRED');
            }
            $patch['name'] = mb_substr($n, 0, 200);
        }
        if (array_key_exists('summary', $in)) {
            $patch['summary'] = mb_substr(trim((string) $in['summary']), 0, 500);
        }
        if (array_key_exists('body_html', $in)) {
            $patch['body_html'] = (string) $in['body_html'];
        }
        if (array_key_exists('price_cents', $in)) {
            $p = self::toInt((string) $in['price_cents']);
            if ($p < 0) {
                throw new HttpError('价格不能为负', 422, 'SHOP_PRICE_INVALID');
            }
            $patch['price_cents'] = $p;
        }
        if (array_key_exists('currency', $in)) {
            $c = strtoupper(trim((string) $in['currency']));
            if ($c !== '') {
                $patch['currency'] = $c;
            }
        }
        if (array_key_exists('sku', $in)) {
            $patch['sku'] = mb_substr(strtoupper(trim((string) $in['sku'])), 0, 64);
        }
        if (array_key_exists('stock', $in)) {
            $s = self::toInt((string) $in['stock']);
            $patch['stock'] = $s < -1 ? -1 : $s;
        }
        if (array_key_exists('weight_g', $in)) {
            $patch['weight_g'] = max(0, self::toInt((string) $in['weight_g']));
        }
        if (array_key_exists('attrs', $in)) {
            $patch['attrs_json'] = json_encode(self::cleanAttrs($in['attrs']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('images', $in)) {
            $patch['images_json'] = json_encode(self::cleanImages($in['images']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('category_id', $in)) {
            $patch['category_id'] = self::cleanCategoryId($siteId, $in['category_id']);
        }
        if (array_key_exists('enabled', $in)) {
            $patch['enabled'] = empty($in['enabled']) ? 0 : 1;
        }
        if (array_key_exists('sort_order', $in)) {
            $patch['sort_order'] = self::toInt((string) $in['sort_order']);
        }
        if (array_key_exists('options', $in)) {
            $patch['options_json'] = json_encode(self::cleanOptions($in['options']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('product_type', $in)) {
            $patch['product_type'] = mb_substr(trim((string) $in['product_type']), 0, 40);
        }
        if (array_key_exists('tags', $in)) {
            $patch['tags_json'] = json_encode(self::cleanTags($in['tags']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('vendor', $in)) {
            $patch['vendor'] = mb_substr(trim((string) $in['vendor']), 0, 60);
        }
        if (array_key_exists('low_stock_threshold', $in)) {
            $patch['low_stock_threshold'] = max(0, self::toInt((string) $in['low_stock_threshold']));
        }
        if (array_key_exists('allow_backorder', $in)) {
            $patch['allow_backorder'] = empty($in['allow_backorder']) ? 0 : 1;
        }
        if (array_key_exists('meta_title', $in)) {
            $patch['meta_title'] = mb_substr(trim((string) $in['meta_title']), 0, 160);
        }
        if (array_key_exists('meta_description', $in)) {
            $patch['meta_description'] = mb_substr(trim((string) $in['meta_description']), 0, 300);
        }
        if (array_key_exists('related', $in)) {
            $patch['related_ids'] = json_encode(self::cleanRelated($in['related']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('digital', $in)) {
            $patch['digital'] = empty($in['digital']) ? '0' : '1';
        }
        if (array_key_exists('digital_media_id', $in)) {
            $patch['digital_media_id'] = mb_substr(trim((string) $in['digital_media_id']), 0, 64);
        }
        if (array_key_exists('download_limit', $in)) {
            $patch['download_limit'] = max(0, self::toInt((string) $in['download_limit']));
        }
        if ($patch !== []) {
            $patch['updated_at'] = Str::now();
            Db::update('shop_products', $patch, 'id = :id AND site_id = :site_id', ['id' => $id, 'site_id' => $siteId]);
        }
        // 心愿单：降价（或补货）→ 触发该商品的心愿单提醒（门控 shop_email_enabled）
        if (isset($patch['price_cents']) || isset($patch['stock'])) {
            $s = self::settings($siteId);
            if ((string) ($s['wishlist_price_drop_enabled'] ?? '1') === '1') {
                $newPrice = isset($patch['price_cents']) ? (int) $patch['price_cents'] : (int) $row['price_cents'];
                self::wishlistRemind($siteId, $id, $newPrice);
            }
        }
        if (array_key_exists('variants', $in) && is_array($in['variants'])) {
            self::saveVariants($siteId, $id, $in['variants']);
        }
        if (array_key_exists('translations', $in) && is_array($in['translations'])) {
            self::saveTranslations($siteId, $id, $in['translations']);
        }
        return (array) self::get($siteId, $id);
    }

    public static function delete(string $siteId, string $id): void
    {
        if (!self::get($siteId, $id)) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        Db::q('UPDATE shop_products SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
    }

    public static function toggle(string $siteId, string $id): array
    {
        $row = self::get($siteId, $id);
        if (!$row) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        $next = empty($row['enabled']) ? 1 : 0;
        Db::q('UPDATE shop_products SET enabled = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$next, Str::now(), $id, $siteId]);
        $fresh = self::get($siteId, $id);
        return $fresh !== null ? $fresh : $row;
    }

    /* ---------------- 商品多语言翻译 ---------------- */

    /** 可翻译字段（基表默认语言版 + 翻译行） */
    private const PRODUCT_I18N_FIELDS = ['name', 'summary', 'meta_title', 'meta_description'];

    /** @return array<string,array<string,string>> locale => {name,summary,meta_title,meta_description} */
    public static function translations(string $siteId, string $productId): array
    {
        $rows = Db::all('SELECT locale, name, summary, meta_title, meta_description FROM shop_product_translations WHERE site_id = ? AND product_id = ? AND deleted_at IS NULL', [$siteId, $productId]);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['locale']] = [
                'name' => (string) $r['name'],
                'summary' => (string) $r['summary'],
                'meta_title' => (string) $r['meta_title'],
                'meta_description' => (string) $r['meta_description'],
            ];
        }
        return $out;
    }

    /** 保存某语言翻译（upsert；仅写非空字段；全空则删该行） */
    public static function saveTranslations(string $siteId, string $productId, array $translations): array
    {
        if (!is_array($translations)) {
            return self::translations($siteId, $productId);
        }
        foreach ($translations as $locale => $fields) {
            if (!is_array($fields)) {
                continue;
            }
            $loc = strtolower(trim((string) $locale));
            if ($loc === '') {
                continue;
            }
            $clean = [];
            $hasContent = false;
            foreach (self::PRODUCT_I18N_FIELDS as $f) {
                $v = mb_substr(trim((string) ($fields[$f] ?? '')), 0, $f === 'name' ? 200 : ($f === 'summary' ? 500 : ($f === 'meta_title' ? 160 : 300)));
                $clean[$f] = $v;
                if ($v !== '') {
                    $hasContent = true;
                }
            }
            $existing = Db::one('SELECT id FROM shop_product_translations WHERE site_id = ? AND product_id = ? AND lower(locale) = ? AND deleted_at IS NULL', [$siteId, $productId, $loc]);
            if (!$hasContent) {
                if ($existing) {
                    Db::q('UPDATE shop_product_translations SET deleted_at = ?, updated_at = ? WHERE id = ?', [Str::now(), Str::now(), (string) $existing['id']]);
                }
                continue;
            }
            if ($existing) {
                Db::q('UPDATE shop_product_translations SET name = ?, summary = ?, meta_title = ?, meta_description = ?, deleted_at = NULL, updated_at = ? WHERE id = ?',
                    [$clean['name'], $clean['summary'], $clean['meta_title'], $clean['meta_description'], Str::now(), (string) $existing['id']]);
            } else {
                Db::insert('shop_product_translations', [
                    'id' => Str::ulid(),
                    'site_id' => $siteId,
                    'product_id' => $productId,
                    'locale' => $loc,
                    'name' => $clean['name'],
                    'summary' => $clean['summary'],
                    'meta_title' => $clean['meta_title'],
                    'meta_description' => $clean['meta_description'],
                    'created_at' => Str::now(),
                    'updated_at' => Str::now(),
                ]);
            }
        }
        return self::translations($siteId, $productId);
    }

    /**
     * 按语言取本地化商品：请求语言 → 默认语言（基表）回退。
     * 将命中行的 name/summary/meta_title/meta_description 覆盖到 $product（其余字段不变）。
     */
    public static function localizedProduct(string $siteId, array $product, string $locale): array
    {
        $loc = strtolower(trim($locale));
        if ($loc === '') {
            return $product;
        }
        $row = Db::one('SELECT locale, name, summary, meta_title, meta_description FROM shop_product_translations WHERE site_id = ? AND product_id = ? AND lower(locale) = ? AND deleted_at IS NULL', [$siteId, (string) $product['id'], $loc]);
        if (!$row) {
            return $product; // 无该语言版 → 用基表默认语言
        }
        foreach (self::PRODUCT_I18N_FIELDS as $f) {
            if ((string) $row[$f] !== '') {
                $product[$f] = (string) $row[$f];
            }
        }
        $product['display_locale'] = $loc;
        return $product;
    }

    /** 当前访客语言（cookie lang_pref → Accept-Language 首标签 → 站点默认）；供前台路由解析 */
    public static function visitorLocale(string $siteId, array $site): string
    {
        $cookie = (string) (Req::cookie('lang_pref') ?? '');
        if (preg_match('/^[a-z]{2,3}(-[a-z]{2,8})?$/i', $cookie)) {
            return strtolower($cookie);
        }
        $accept = (string) (Req::header('accept-language') ?? '');
        if (preg_match('/^\s*([a-z]{2,3}(-[a-z]{2,8})?)/i', $accept, $m)) {
            return strtolower($m[1]);
        }
        $default = Sites::defaultTag($siteId);
        return $default !== '' ? $default : 'zh-CN';
    }

    /** 规格键值清洗：最多 12 项，key/value 各 64 字 */
    public static function cleanAttrs(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        $n = 0;
        foreach ($in as $k => $v) {
            if ($n >= 12) {
                break;
            }
            $k = trim((string) $k);
            $v = trim((string) (is_array($v) ? ($v['value'] ?? '') : $v));
            if ($k === '' || mb_strlen($k) > 64) {
                continue;
            }
            $out[mb_substr($k, 0, 64)] = mb_substr($v, 0, 64);
            $n++;
        }
        return $out;
    }

    /** 商品图片清洗：接受 [{id, alt}] 或 id 字符串数组；id 需匹配媒体 id 格式；去重；最多 20 张 */
    public static function cleanImages(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($in as $item) {
            $id = '';
            $alt = '';
            if (is_string($item)) {
                $id = trim($item);
            } elseif (is_array($item)) {
                $id = trim((string) ($item['id'] ?? ''));
                $alt = trim((string) ($item['alt'] ?? ''));
            }
            if ($id === '' || !preg_match('/^[A-Za-z0-9]{6,40}$/', $id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'alt' => mb_substr($alt, 0, 200)];
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    /** 商品图片列表（images_json 解码；首张为主图） */
    public static function images(array $product): array
    {
        $raw = $product['images_json'] ?? '[]';
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        return self::cleanImages($list);
    }

    /* ---------------- 相关推荐 ---------------- */

    /** 推荐 id 清洗：数组或逗号分隔；去重；最多 12 */
    public static function cleanRelated(mixed $in): array
    {
        if (is_string($in)) {
            $in = preg_split('/[,，\s]+/u', $in) ?: [];
        }
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        foreach ($in as $id) {
            $id = trim((string) $id);
            if ($id !== '' && !in_array($id, $out, true)) {
                $out[] = $id;
            }
            if (count($out) >= 12) {
                break;
            }
        }
        return $out;
    }

    public static function relatedIds(array $product): array
    {
        $raw = $product['related_ids'] ?? '[]';
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        return self::cleanRelated($list);
    }

    /** 相关商品：手动推荐优先，不足按同分类补足；不含自身；仅上架 */
    public static function related(string $siteId, array $product, int $limit = 4): array
    {
        $limit = max(1, min(12, $limit));
        $selfId = (string) ($product['id'] ?? '');
        $out = [];
        foreach (self::relatedIds($product) as $rid) {
            if ($rid === $selfId) {
                continue;
            }
            $p = self::get($siteId, $rid);
            if ($p !== null && (int) $p['enabled'] === 1) {
                $out[$rid] = $p;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        if (count($out) < $limit) {
            $catId = (string) ($product['category_id'] ?? '');
            if ($catId !== '') {
                foreach (self::list($siteId, false, true, $catId) as $p) {
                    $pid = (string) $p['id'];
                    if ($pid === $selfId || isset($out[$pid])) {
                        continue;
                    }
                    $out[$pid] = $p;
                    if (count($out) >= $limit) {
                        break;
                    }
                }
            }
        }
        return array_slice(array_values($out), 0, $limit);
    }

    /** 相关推荐区块 HTML（商品详情页 / [[shop:related product=slug]]） */
    public static function relatedHtml(array $site, string $slug, array $args = []): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $p = self::bySlug($siteId, $slug, true);
        if ($p === null) {
            return '';
        }
        $limit = isset($args['list']) ? (int) $args['list'] : 4;
        $items = self::related($siteId, $p, $limit);
        if ($items === []) {
            return '';
        }
        $html = '<section class="shop-related" style="margin-top:28px;border-top:1px solid #e5e7eb;padding-top:16px">'
            . '<h2 style="font-size:16px;margin:0 0 10px">相关推荐</h2>'
            . '<ul style="list-style:none;margin:0;padding:0;display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(160px,1fr))">';
        foreach ($items as $it) {
            $html .= '<li><a href="/shop/' . rawurlencode((string) $it['slug']) . '" style="text-decoration:none;color:inherit">'
                . '<div style="font-size:14px">' . Str::h((string) $it['name']) . '</div>'
                . '<div style="font-size:13px;color:#6b7280">' . Str::h(self::priceFromLabel($it)) . '</div>'
                . '</a></li>';
        }
        return $html . '</ul></section>';
    }

    /* ---------------- 商品评价（评分 + 审核） ---------------- */

    /** 评价统计（仅 approved）：count + avg（1 位小数） */
    public static function reviewStats(string $siteId, string $productId): array
    {
        $row = Db::one(
            "SELECT COUNT(*) AS n, AVG(rating) AS a FROM shop_reviews WHERE site_id = ? AND product_id = ? AND status = 'approved' AND deleted_at IS NULL",
            [$siteId, $productId]
        );
        $n = (int) ($row['n'] ?? 0);
        return ['count' => $n, 'avg' => $n > 0 ? round((float) ($row['a'] ?? 0), 1) : 0.0];
    }

    /** 评价列表（按创建倒序）；$status 为空=全部 */
    public static function reviews(string $siteId, string $productId = '', string $status = 'approved'): array
    {
        $sql = 'SELECT * FROM shop_reviews WHERE site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($productId !== '') {
            $sql .= ' AND product_id = ?';
            $args[] = $productId;
        }
        if ($status !== '' && in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $sql .= ' AND status = ?';
            $args[] = $status;
        }
        $sql .= ' ORDER BY created_at DESC';
        return Db::all($sql, $args);
    }

    public static function review(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM shop_reviews WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    /** 新增评价（默认待审核）；评分 1..5 */
    public static function addReview(string $siteId, string $productId, string $buyerName, int $rating, string $content, string $status = 'pending'): array
    {
        $p = self::get($siteId, $productId);
        if (!$p) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        $name = mb_substr(trim($buyerName), 0, 60);
        if ($name === '') {
            throw new HttpError('请填写昵称', 422, 'SHOP_REVIEW_NAME_REQUIRED');
        }
        $rating = max(1, min(5, $rating));
        $content = mb_substr(trim($content), 0, 1000);
        if ($content === '') {
            throw new HttpError('请填写评价内容', 422, 'SHOP_REVIEW_CONTENT_REQUIRED');
        }
        $id = Str::ulid();
        $now = Str::now();
        Db::insert('shop_reviews', [
            'id' => $id,
            'site_id' => $siteId,
            'product_id' => (string) $p['id'],
            'buyer_name' => $name,
            'rating' => $rating,
            'content' => $content,
            'status' => in_array($status, ['pending', 'approved', 'rejected'], true) ? $status : 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (array) self::review($siteId, $id);
    }

    /** 审核评价：pending / approved / rejected */
    public static function setReviewStatus(string $siteId, string $id, string $status): array
    {
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            throw new HttpError('无效的审核状态', 422, 'SHOP_REVIEW_STATUS_INVALID');
        }
        $row = self::review($siteId, $id);
        if (!$row) {
            throw new HttpError('评价不存在', 404, 'SHOP_REVIEW_NOT_FOUND');
        }
        Db::q('UPDATE shop_reviews SET status = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$status, Str::now(), (string) $row['id'], $siteId]);
        return (array) self::review($siteId, (string) $row['id']);
    }

    public static function deleteReview(string $siteId, string $id): void
    {
        $row = self::review($siteId, $id);
        if (!$row) {
            throw new HttpError('评价不存在', 404, 'SHOP_REVIEW_NOT_FOUND');
        }
        $now = Str::now();
        Db::q('UPDATE shop_reviews SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$now, $now, (string) $row['id'], $siteId]);
    }

    /** 前台提交评价（待审核），成功后 303 回商品页 */
    public static function submitReview(array $site, string $slug, string $name, int $rating, string $content): never
    {
        $siteId = (string) ($site['id'] ?? '');
        $p = $siteId !== '' ? self::bySlug($siteId, $slug, true) : null;
        if (!$p) {
            Res::redirect('/shop');
        }
        self::addReview($siteId, (string) $p['id'], $name, $rating, $content, 'pending');
        Res::redirect('/shop/' . rawurlencode($slug));
    }

    /** 评价区块 HTML（评分汇总 + 已通过评价 + 提交表单） */
    public static function reviewSectionHtml(string $siteId, array $p): string
    {
        $pid = (string) ($p['id'] ?? '');
        if ($pid === '') {
            return '';
        }
        $stats = self::reviewStats($siteId, $pid);
        $list = self::reviews($siteId, $pid, 'approved');
        $html = '<section class="shop-reviews" style="margin-top:28px;border-top:1px solid #e5e7eb;padding-top:16px">'
            . '<h2 style="font-size:16px;margin:0 0 6px">评价' . ($stats['count'] > 0 ? '（' . $stats['count'] . '）' : '') . '</h2>';
        if ($stats['count'] > 0) {
            $html .= '<div style="font-size:14px;margin-bottom:8px">★ ' . number_format($stats['avg'], 1) . ' / 5</div>';
        } else {
            $html .= '<div style="font-size:13px;color:#6b7280">暂无评价。</div>';
        }
        foreach ($list as $rv) {
            $r = (int) $rv['rating'];
            $html .= '<div style="border-bottom:1px solid #f3f4f6;padding:8px 0">'
                . '<div style="font-size:13px"><strong>' . Str::h((string) $rv['buyer_name']) . '</strong> · '
                . str_repeat('★', $r) . str_repeat('☆', 5 - $r) . ' · ' . Str::h((string) $rv['created_at']) . '</div>'
                . '<div style="font-size:14px;margin-top:4px">' . Str::h((string) $rv['content']) . '</div>'
                . '</div>';
        }
        $opts = '';
        for ($i = 5; $i >= 1; $i--) {
            $opts .= '<option value="' . $i . '">' . str_repeat('★', $i) . '</option>';
        }
        $html .= '<form method="post" action="/shop/review" style="margin-top:14px;display:grid;gap:8px">'
            . '<input type="hidden" name="shop_review" value="1">'
            . '<input type="hidden" name="slug" value="' . Str::h((string) $p['slug']) . '">'
            . '<label style="font-size:13px">昵称<input type="text" name="name" required maxlength="60" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">评分<select name="rating" style="width:100%;margin-top:4px">' . $opts . '</select></label>'
            . '<label style="font-size:13px">评价<textarea name="content" rows="3" required maxlength="1000" style="width:100%;margin-top:4px"></textarea></label>'
            . '<button type="submit" class="btn btn-primary" style="border:0;cursor:pointer;justify-self:start">提交评价</button>'
            . '</form>'
            . '</section>';
        return $html;
    }

    /* ---------------- 商品 SEO ---------------- */

    /** 商品 SEO 元数据（title/description/canonical/JSON-LD 数据） */
    public static function productMeta(array $product): array
    {
        $name = (string) ($product['name'] ?? '');
        $title = trim((string) ($product['meta_title'] ?? '')) ?: $name;
        $desc = trim((string) ($product['meta_description'] ?? ''));
        if ($desc === '') {
            $desc = trim((string) ($product['summary'] ?? ''));
        }
        if ($desc === '') {
            $desc = trim(strip_tags((string) ($product['body_html'] ?? '')));
        }
        $desc = mb_substr($desc, 0, 160);
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $path = '/shop/' . rawurlencode((string) ($product['slug'] ?? ''));
        $canonical = $host !== '' ? '//' . $host . $path : $path;
        $price = self::effectivePriceCents($product);
        $stock = (int) ($product['stock'] ?? 0);
        $jsonld = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $name,
            'description' => $desc,
            'sku' => (string) ($product['sku'] ?? ''),
            'image' => array_map(static fn(array $im): string => '/media/' . $im['id'], self::images($product)),
            'offers' => [
                '@type' => 'Offer',
                'price' => number_format($price / 100, 2, '.', ''),
                'priceCurrency' => (string) ($product['currency'] ?? 'CNY'),
                'availability' => $stock === 0 ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock',
                'url' => $canonical,
            ],
        ];
        return ['title' => $title, 'description' => $desc, 'canonical' => $canonical, 'jsonld' => $jsonld];
    }

    /** SEO head HTML（meta description / canonical / JSON-LD） */
    public static function metaHeadHtml(array $meta): string
    {
        $h = '';
        if ((string) ($meta['description'] ?? '') !== '') {
            $h .= '<meta name="description" content="' . Str::h((string) $meta['description']) . '">';
        }
        if ((string) ($meta['canonical'] ?? '') !== '') {
            $h .= '<link rel="canonical" href="' . Str::h((string) $meta['canonical']) . '">';
        }
        if (!empty($meta['jsonld'])) {
            $h .= '<script type="application/ld+json">' . json_encode($meta['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>';
        }
        return $h;
    }

    /* ---------------- 商品分类（树形，商品单归属） ---------------- */

    /** 站点分类列表（未删；$onlyEnabled 只看启用） */
    public static function categories(string $siteId, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM shop_categories WHERE site_id = ? AND deleted_at IS NULL';
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, name ASC';
        return Db::all($sql, [$siteId]);
    }

    /** 按 id 或 slug 取分类（未删） */
    public static function category(string $siteId, string $idOrSlug): ?array
    {
        return Db::one(
            'SELECT * FROM shop_categories WHERE site_id = ? AND (id = ? OR slug = ?) AND deleted_at IS NULL',
            [$siteId, $idOrSlug, $idOrSlug]
        );
    }

    public static function categoryBySlug(string $siteId, string $slug, bool $enabledOnly = false): ?array
    {
        $sql = 'SELECT * FROM shop_categories WHERE site_id = ? AND slug = ? AND deleted_at IS NULL';
        if ($enabledOnly) {
            $sql .= ' AND enabled = 1';
        }
        return Db::one($sql, [$siteId, $slug]);
    }

    /** 分类树展平（父子顺序，depth 从 0 起）；用于后台列表与前台导航 */
    public static function categoryFlat(string $siteId, bool $onlyEnabled = false): array
    {
        $rows = self::categories($siteId, $onlyEnabled);
        $byParent = [];
        foreach ($rows as $r) {
            $byParent[(string) $r['parent_id']][] = $r;
        }
        $out = [];
        $seen = [];
        $walk = static function (string $pid, int $depth) use (&$walk, &$out, &$seen, $byParent): void {
            foreach ($byParent[$pid] ?? [] as $r) {
                $id = (string) $r['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $r['depth'] = $depth;
                $out[] = $r;
                $walk($id, $depth + 1);
            }
        };
        $walk('', 0);
        // 孤儿（父级缺失/环）兜底：附在末尾，depth 0
        foreach ($rows as $r) {
            if (!isset($seen[(string) $r['id']])) {
                $r['depth'] = 0;
                $out[] = $r;
            }
        }
        return $out;
    }

    /** 分类及其子孙 id 集合（含自身；用于按分类过滤商品） */
    public static function categoryDescendants(string $siteId, string $id): array
    {
        $byParent = [];
        foreach (self::categories($siteId, false) as $r) {
            $byParent[(string) $r['parent_id']][] = (string) $r['id'];
        }
        $out = [$id];
        $stack = [$id];
        while ($stack !== []) {
            $cur = array_pop($stack);
            foreach ($byParent[$cur] ?? [] as $child) {
                if (!in_array($child, $out, true)) {
                    $out[] = $child;
                    $stack[] = $child;
                }
            }
        }
        return $out;
    }

    /** 规整分类 id：不存在（或空）返回 ''，存在返回规范化 id */
    public static function cleanCategoryId(string $siteId, mixed $in): string
    {
        $raw = trim((string) $in);
        if ($raw === '') {
            return '';
        }
        $c = self::category($siteId, $raw);
        return $c !== null ? (string) $c['id'] : '';
    }

    public static function createCategory(string $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('分类名称不能为空', 422, 'SHOP_CATEGORY_NAME_REQUIRED');
        }
        $parentId = self::cleanCategoryId($siteId, $in['parent_id'] ?? '');
        $baseSlug = Str::slug((string) ($in['slug'] ?? ''));
        if ($baseSlug === '') {
            $baseSlug = Str::slug($name);
        }
        $slug = $baseSlug;
        $i = 1;
        while (Db::one('SELECT id FROM shop_categories WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$siteId, $slug])) {
            $slug = $baseSlug . '-' . (++$i);
        }
        $id = Str::ulid();
        Db::insert('shop_categories', [
            'id' => $id,
            'site_id' => $siteId,
            'parent_id' => $parentId,
            'slug' => $slug,
            'name' => mb_substr($name, 0, 100),
            'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 500),
            'sort_order' => self::toInt((string) ($in['sort_order'] ?? '0')),
            'enabled' => array_key_exists('enabled', $in) ? (empty($in['enabled']) ? 0 : 1) : 1,
        ]);
        return (array) self::category($siteId, $id);
    }

    public static function updateCategory(string $siteId, string $id, array $in): array
    {
        $row = self::category($siteId, $id);
        if (!$row) {
            throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
        }
        $patch = [];
        if (array_key_exists('name', $in)) {
            $n = trim((string) $in['name']);
            if ($n === '') {
                throw new HttpError('分类名称不能为空', 422, 'SHOP_CATEGORY_NAME_REQUIRED');
            }
            $patch['name'] = mb_substr($n, 0, 100);
        }
        if (array_key_exists('parent_id', $in)) {
            $pid = trim((string) $in['parent_id']);
            if ($pid === '') {
                $patch['parent_id'] = '';
            } else {
                $parent = self::category($siteId, $pid);
                if (!$parent) {
                    throw new HttpError('父分类不存在', 422, 'SHOP_CATEGORY_PARENT_INVALID');
                }
                if ((string) $parent['id'] === (string) $row['id']) {
                    throw new HttpError('父分类不能是自己', 422, 'SHOP_CATEGORY_PARENT_INVALID');
                }
                if (in_array((string) $parent['id'], self::categoryDescendants($siteId, (string) $row['id']), true)) {
                    throw new HttpError('父分类不能是子孙分类', 422, 'SHOP_CATEGORY_PARENT_INVALID');
                }
                $patch['parent_id'] = (string) $parent['id'];
            }
        }
        if (array_key_exists('slug', $in)) {
            $s = Str::slug((string) $in['slug']);
            if ($s !== '' && $s !== (string) $row['slug']) {
                $clash = Db::one('SELECT id FROM shop_categories WHERE site_id = ? AND slug = ? AND deleted_at IS NULL AND id != ?', [$siteId, $s, (string) $row['id']]);
                if ($clash) {
                    throw new HttpError('分类路径标识已存在', 422, 'SHOP_CATEGORY_SLUG_EXISTS');
                }
                $patch['slug'] = $s;
            }
        }
        if (array_key_exists('description', $in)) {
            $patch['description'] = mb_substr(trim((string) $in['description']), 0, 500);
        }
        if (array_key_exists('sort_order', $in)) {
            $patch['sort_order'] = self::toInt((string) $in['sort_order']);
        }
        if (array_key_exists('enabled', $in)) {
            $patch['enabled'] = empty($in['enabled']) ? 0 : 1;
        }
        if ($patch !== []) {
            $patch['updated_at'] = Str::now();
            Db::update('shop_categories', $patch, 'id = :id AND site_id = :site_id', ['id' => $id, 'site_id' => $siteId]);
        }
        return (array) self::category($siteId, (string) $row['id']);
    }

    public static function toggleCategory(string $siteId, string $id): array
    {
        $row = self::category($siteId, $id);
        if (!$row) {
            throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
        }
        $next = empty($row['enabled']) ? 1 : 0;
        Db::q('UPDATE shop_categories SET enabled = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$next, Str::now(), (string) $row['id'], $siteId]);
        return (array) self::category($siteId, (string) $row['id']);
    }

    /** 软删分类：子分类上移到被删节点的父级；商品 category_id 置空 */
    public static function deleteCategory(string $siteId, string $id): void
    {
        $row = self::category($siteId, $id);
        if (!$row) {
            throw new HttpError('分类不存在', 404, 'SHOP_CATEGORY_NOT_FOUND');
        }
        $cid = (string) $row['id'];
        $now = Str::now();
        Db::q('UPDATE shop_categories SET parent_id = ?, updated_at = ? WHERE site_id = ? AND parent_id = ? AND deleted_at IS NULL', [(string) $row['parent_id'], $now, $siteId, $cid]);
        Db::q('UPDATE shop_categories SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$now, $now, $cid, $siteId]);
        Db::q('UPDATE shop_products SET category_id = ?, updated_at = ? WHERE site_id = ? AND category_id = ?', ['', $now, $siteId, $cid]);
    }

    /* ---------------- 商品变体（选项定义 + 变体矩阵） ---------------- */

    /** 标签清洗：接受数组或逗号分隔字符串；去重；最多 20 个；每个 ≤ 40 字 */
    public static function cleanTags(mixed $in): array
    {
        if (is_string($in)) {
            $in = preg_split('/[,，]/u', $in) ?: [];
        }
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        foreach ($in as $t) {
            $t = trim((string) $t);
            if ($t === '') {
                continue;
            }
            $t = mb_substr($t, 0, 40);
            if (!in_array($t, $out, true)) {
                $out[] = $t;
            }
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    /** 商品标签（tags_json 解码） */
    public static function tags(array $product): array
    {
        $raw = $product['tags_json'] ?? '[]';
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        return self::cleanTags($list);
    }

    /** 选项定义清洗：最多 3 个选项；每项 name + values（去重，最多 10 个值，各 40 字） */
    public static function cleanOptions(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        $seenName = [];
        foreach ($in as $opt) {
            if (!is_array($opt)) {
                continue;
            }
            $name = trim((string) ($opt['name'] ?? ''));
            if ($name === '' || isset($seenName[$name]) || mb_strlen($name) > 40) {
                continue;
            }
            $vals = $opt['values'] ?? [];
            if (is_string($vals)) {
                $vals = preg_split('/[,，]/u', $vals) ?: [];
            }
            if (!is_array($vals)) {
                $vals = [];
            }
            $cleanVals = [];
            foreach ($vals as $v) {
                $v = trim((string) $v);
                if ($v === '' || in_array($v, $cleanVals, true)) {
                    continue;
                }
                $cleanVals[] = mb_substr($v, 0, 40);
                if (count($cleanVals) >= 10) {
                    break;
                }
            }
            if ($cleanVals === []) {
                continue;
            }
            $seenName[$name] = true;
            $out[] = ['name' => mb_substr($name, 0, 40), 'values' => $cleanVals];
            if (count($out) >= 3) {
                break;
            }
        }
        return $out;
    }

    /** 商品选项定义（options_json 解码） */
    public static function options(array $product): array
    {
        $raw = $product['options_json'] ?? '[]';
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        return self::cleanOptions($list);
    }

    /** 变体标签：按选项定义顺序拼接选项值（如「红 / M」） */
    public static function variantLabel(array $optionsDef, array $opts): string
    {
        $parts = [];
        foreach ($optionsDef as $o) {
            $n = (string) ($o['name'] ?? '');
            if ($n !== '' && array_key_exists($n, $opts)) {
                $parts[] = (string) $opts[$n];
            }
        }
        return implode(' / ', $parts);
    }

    /** 选项签名：按选项定义顺序拼接值（用于变体匹配） */
    public static function optionSig(array $optionsDef, array $opts): string
    {
        $parts = [];
        foreach ($optionsDef as $o) {
            $n = (string) ($o['name'] ?? '');
            $parts[] = array_key_exists($n, $opts) ? (string) $opts[$n] : '';
        }
        return implode("\x1F", $parts);
    }

    /** 变体列表（未删；$onlyEnabled 只看启用） */
    public static function variants(string $siteId, string $productId, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM shop_product_variants WHERE site_id = ? AND product_id = ? AND deleted_at IS NULL';
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, created_at ASC';
        $rows = Db::all($sql, [$siteId, $productId]);
        foreach ($rows as $i => $r) {
            $rows[$i]['options'] = json_decode((string) ($r['options_json'] ?? '{}'), true) ?: [];
        }
        return $rows;
    }

    public static function variant(string $siteId, string $variantId): ?array
    {
        $r = Db::one('SELECT * FROM shop_product_variants WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$variantId, $siteId]);
        if ($r) {
            $r['options'] = json_decode((string) ($r['options_json'] ?? '{}'), true) ?: [];
        }
        return $r;
    }

    /** 按选项值解析变体（需覆盖商品全部选项；找不到返回 null） */
    public static function variantByOptions(string $siteId, string $productId, array $opts): ?array
    {
        $product = self::get($siteId, $productId);
        if (!$product) {
            return null;
        }
        $optionsDef = self::options($product);
        if ($optionsDef === []) {
            return null;
        }
        $need = [];
        foreach ($opts as $k => $v) {
            $k = trim((string) $k);
            if ($k !== '') {
                $need[$k] = trim((string) $v);
            }
        }
        $sig = self::optionSig($optionsDef, $need);
        foreach (self::variants($siteId, $productId, true) as $v) {
            if (self::optionSig($optionsDef, $v['options'] ?? []) === $sig) {
                return $v;
            }
        }
        return null;
    }

    /** 变体矩阵：按选项定义笛卡尔积生成行，合并已存变体（按选项签名匹配）；无选项返回 [] */
    public static function variantMatrix(array $product): array
    {
        $siteId = (string) ($product['site_id'] ?? '');
        $productId = (string) ($product['id'] ?? '');
        $optionsDef = self::options($product);
        if ($optionsDef === [] || $productId === '') {
            return [];
        }
        $existing = [];
        foreach (self::variants($siteId, $productId) as $v) {
            $existing[self::optionSig($optionsDef, $v['options'] ?? [])] = $v;
        }
        $combos = [[]];
        foreach ($optionsDef as $o) {
            $next = [];
            foreach ($combos as $c) {
                foreach ($o['values'] as $val) {
                    $nc = $c;
                    $nc[$o['name']] = $val;
                    $next[] = $nc;
                }
            }
            $combos = $next;
        }
        $out = [];
        foreach ($combos as $combo) {
            $v = $existing[self::optionSig($optionsDef, $combo)] ?? null;
            $out[] = [
                'id' => $v ? (string) $v['id'] : '',
                'options' => $combo,
                'label' => self::variantLabel($optionsDef, $combo),
                'price_cents' => $v ? (int) $v['price_cents'] : -1,
                'sku' => $v ? (string) $v['sku'] : '',
                'stock' => $v ? (int) $v['stock'] : -1,
                'weight_g' => $v ? (int) $v['weight_g'] : 0,
                'enabled' => $v ? ((int) $v['enabled'] === 1) : true,
            ];
        }
        return $out;
    }

    /** 保存变体矩阵（按 id upsert；未出现在提交列表的旧变体软删）。返回最新变体列表。 */
    public static function saveVariants(string $siteId, string $productId, array $in): array
    {
        $product = self::get($siteId, $productId);
        if (!$product) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        $optionsDef = self::options($product);
        $names = array_column($optionsDef, 'name');
        $existing = [];
        foreach (self::variants($siteId, $productId) as $v) {
            $existing[(string) $v['id']] = $v;
        }
        $kept = [];
        $order = 0;
        $now = Str::now();
        foreach ($in as $v) {
            if (!is_array($v) || !empty($v['remove'])) {
                continue;
            }
            $opts = [];
            $rawOpts = is_array($v['options'] ?? null) ? $v['options'] : [];
            foreach ($rawOpts as $k => $val) {
                $k = trim((string) $k);
                if ($k !== '' && in_array($k, $names, true)) {
                    $opts[$k] = trim((string) $val);
                }
            }
            if ($opts === [] || count($opts) !== count($names)) {
                continue;
            }
            $price = array_key_exists('price_cents', $v) && $v['price_cents'] !== '' && $v['price_cents'] !== null
                ? self::toInt((string) $v['price_cents']) : -1;
            if ($price < -1) {
                $price = -1;
            }
            $stock = self::toInt((string) ($v['stock'] ?? '-1'));
            if ($stock < -1) {
                $stock = -1;
            }
            $row = [
                'options_json' => json_encode($opts, JSON_UNESCAPED_UNICODE),
                'label' => mb_substr(self::variantLabel($optionsDef, $opts), 0, 200),
                'price_cents' => $price,
                'sku' => mb_substr(strtoupper(trim((string) ($v['sku'] ?? ''))), 0, 64),
                'stock' => $stock,
                'weight_g' => max(0, self::toInt((string) ($v['weight_g'] ?? '0'))),
                'enabled' => array_key_exists('enabled', $v) ? (empty($v['enabled']) ? 0 : 1) : 1,
                'sort_order' => $order++,
                'updated_at' => $now,
            ];
            $id = trim((string) ($v['id'] ?? ''));
            if ($id !== '' && isset($existing[$id])) {
                Db::update('shop_product_variants', $row, 'id = :id AND site_id = :site_id', ['id' => $id, 'site_id' => $siteId]);
                $kept[] = $id;
            } else {
                $id = Str::ulid();
                Db::insert('shop_product_variants', array_merge($row, [
                    'id' => $id,
                    'site_id' => $siteId,
                    'product_id' => $productId,
                    'created_at' => $now,
                ]));
                $kept[] = $id;
            }
        }
        foreach ($existing as $id => $_v) {
            if (!in_array($id, $kept, true)) {
                Db::q('UPDATE shop_product_variants SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$now, $now, $id, $siteId]);
            }
        }
        return self::variants($siteId, $productId);
    }

    /** 变体商品起价（最低变体价；继承商品价的按商品价算）；无变体退回商品价 */
    public static function priceFromLabel(array $product, ?string $currency = null): string
    {
        $c = $currency ?: (string) ($product['currency'] ?? 'CNY');
        $variants = self::variants((string) ($product['site_id'] ?? ''), (string) ($product['id'] ?? ''), true);
        if ($variants === []) {
            return self::priceLabel($product, $c);
        }
        $min = null;
        foreach ($variants as $v) {
            $p = (int) $v['price_cents'] >= 0 ? (int) $v['price_cents'] : (int) ($product['price_cents'] ?? 0);
            if ($min === null || $p < $min) {
                $min = $p;
            }
        }
        $from = self::fromLabel((string) ($product['display_locale'] ?? ''));
        return $c . ' ' . number_format(((int) $min) / 100, 2) . ' ' . $from;
    }

    /** 价格“起”字本地化：未指定语言（默认）保留「起」；非 CJK 语言用 "from"。 */
    private static function fromLabel(string $locale): string
    {
        $locale = strtolower(trim($locale));
        if ($locale === '') {
            return '起';
        }
        $short = explode('-', $locale)[0] ?? '';
        return in_array($short, ['zh', 'ja', 'ko'], true) ? '起' : 'from';
    }

    /** 商品金额展示：分 → 币符 + 两位小数 */
    public static function priceLabel(array $product, ?string $currency = null): string
    {
        $c = $currency ?: (string) ($product['currency'] ?? 'CNY');
        $cents = (int) ($product['price_cents'] ?? 0);
        return $c . ' ' . number_format($cents / 100, 2);
    }

    /* ---------------- 购物车 ---------------- */

    /** 当前请求的购物车（无则返回空车；siteId 限定本站） */
    public static function cartOf(string $siteId): array
    {
        $token = trim((string) (Req::cookie(self::CART_COOKIE) ?? ''));
        $cart = null;
        if ($token !== '') {
            $cart = Db::one('SELECT * FROM shop_carts WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$token, $siteId]);
        }
        if (!$cart) {
            return ['id' => '', 'items' => [], 'lines' => [], 'count' => 0, 'total_cents' => 0, 'currency' => self::settings($siteId)['currency'], 'buyer_email' => ''];
        }
        return self::hydrate((array) $cart);
    }

    /** 建/取得一个可写购物车（游客），并签 cookie。返回车数据 + cookie 是否变更 */
    public static function ensureCart(string $siteId): array
    {
        $cur = self::cartOf($siteId);
        if ($cur['id'] !== '') {
            return ['cart' => $cur, 'changed' => false];
        }
        $id = Str::ulid();
        Db::insert('shop_carts', ['id' => $id, 'site_id' => $siteId, 'items_json' => '[]', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
        self::writeCartCookie($id);
        return ['cart' => self::hydrate(['id' => $id, 'site_id' => $siteId, 'items_json' => '[]']), 'changed' => true];
    }

    /** 为 cookie 车绑定买家邮箱（弃单提醒用；空邮箱忽略） */
    public static function setCartEmail(string $siteId, string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return self::cartOf($siteId);
        }
        $cur = self::cartOf($siteId);
        if ($cur['id'] !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Db::q('UPDATE shop_carts SET buyer_email = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$email, Str::now(), $cur['id'], $siteId]);
        }
        return self::cartOf($siteId);
    }

    /** 为指定车（无 cookie）绑定买家邮箱（弃单提醒用） */
    public static function setCartEmailBy(string $siteId, string $cartId, string $email): array
    {
        $email = strtolower(trim($email));
        $cartId = trim($cartId);
        if ($cartId !== '' && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Db::q('UPDATE shop_carts SET buyer_email = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$email, Str::now(), $cartId, $siteId]);
        }
        return self::apiCart($siteId, $cartId);
    }

    /* ---------------- 无状态购物车（REST API） ---------------- */

    /** 取指定车（无 cookie）；$cartId 为空返回空车结构 */
    public static function apiCart(string $siteId, string $cartId): array
    {
        $cartId = trim($cartId);
        if ($cartId === '') {
            return ['id' => '', 'items' => [], 'lines' => [], 'count' => 0, 'total_cents' => 0, 'currency' => self::settings($siteId)['currency'], 'buyer_email' => ''];
        }
        $cart = Db::one('SELECT * FROM shop_carts WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$cartId, $siteId]);
        if (!$cart) {
            return ['id' => '', 'items' => [], 'lines' => [], 'count' => 0, 'total_cents' => 0, 'currency' => self::settings($siteId)['currency'], 'buyer_email' => ''];
        }
        return self::hydrate((array) $cart);
    }

    /** 新建空车（无 cookie），返回车数据 */
    public static function apiCartCreate(string $siteId): array
    {
        $id = Str::ulid();
        Db::insert('shop_carts', ['id' => $id, 'site_id' => $siteId, 'items_json' => '[]', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
        return self::hydrate(['id' => $id, 'site_id' => $siteId, 'items_json' => '[]']);
    }

    /** 指定车加购（无 cookie）：返回更新后的车数据 */
    public static function apiCartAdd(string $siteId, string $cartId, string $productId, int $qty = 1, string $variantId = ''): array
    {
        $qty = max(1, min(99, $qty));
        $cid = trim($cartId);
        if ($cid === '') {
            $cid = Str::ulid();
            Db::insert('shop_carts', ['id' => $cid, 'site_id' => $siteId, 'items_json' => '[]', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
        }
        self::setCartForRequest($cid);
        self::add($siteId, $productId, $qty, $variantId);
        $_COOKIE[self::CART_COOKIE] = '';
        return self::apiCart($siteId, $cid);
    }

    private static function setCartForRequest(string $cartId): void
    {
        $_COOKIE[self::CART_COOKIE] = $cartId;
    }

    /** 指定车下单（无 cookie）：$in 同 checkout；返回订单 */
    public static function apiCheckout(string $siteId, string $cartId, array $in): array
    {
        self::setCartForRequest($cartId);
        $order = self::checkout($siteId, $in);
        $_COOKIE[self::CART_COOKIE] = '';
        return $order;
    }

    /* ---------------- 弃单挽回 ---------------- */

    /**
     * 弃车列表：deleted_at IS NULL + 有商品行 + 无 live 订单指向该 cart。
     * @return array<int,array> 每行含 id/items/total_cents/currency/count/buyer_email/created_at/updated_at/reminder_status
     */
    public static function abandonedCarts(string $siteId, int $minAgeMinutes = 0, int $limit = 100, ?string $search = null): array
    {
        $limit = max(1, min(500, $limit));
        $minAgeMinutes = max(0, $minAgeMinutes);
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $minAgeMinutes * 60);
        $sql = "SELECT c.*, r.status AS reminder_status
                FROM shop_carts c
                LEFT JOIN shop_cart_reminders r ON r.site_id = c.site_id AND r.cart_id = c.id AND r.deleted_at IS NULL
                WHERE c.site_id = ? AND c.deleted_at IS NULL
                AND c.items_json <> '[]' AND c.updated_at >= ?
                AND NOT EXISTS (SELECT 1 FROM shop_orders o WHERE o.cart_id = c.id AND o.site_id = c.site_id AND o.deleted_at IS NULL)";
        $args = [$siteId, $minAgeMinutes > 0 ? $cutoff : '1970-01-01T00:00:00Z'];
        $rows = Db::all($sql . " ORDER BY c.updated_at DESC LIMIT " . $limit, $args);
        foreach ($rows as $i => $r) {
            $cart = self::hydrate((array) $r);
            $rows[$i] = [
                'id' => (string) $r['id'],
                'items' => $cart['items'],
                'lines' => $cart['lines'],
                'count' => (int) $cart['count'],
                'total_cents' => (int) $cart['total_cents'],
                'currency' => (string) $cart['currency'],
                'buyer_email' => (string) ($r['buyer_email'] ?? ''),
                'created_at' => (string) $r['created_at'],
                'updated_at' => (string) $r['updated_at'],
                'reminder_status' => (string) ($r['reminder_status'] ?? 'new'),
            ];
        }
        if (trim((string) $search) !== '') {
            $s = strtolower(trim((string) $search));
            $rows = array_values(array_filter($rows, static fn(array $r) => str_contains((string) $r['buyer_email'], $s) || str_contains((string) $r['id'], $s)));
        }
        return $rows;
    }

    /** 取某弃车的挽回状态（无记录返回 'new'） */
    public static function abandonedReminderStatus(string $siteId, string $cartId): string
    {
        $row = Db::one('SELECT status FROM shop_cart_reminders WHERE site_id = ? AND cart_id = ? AND deleted_at IS NULL', [$siteId, $cartId]);
        return (string) ($row['status'] ?? 'new');
    }

    /** 标记弃车挽回状态：reminded/converted/ignored（幂等 upsert） */
    public static function setAbandonedStatus(string $siteId, string $cartId, string $status): string
    {
        if (!in_array($status, ['new', 'reminded', 'converted', 'ignored'], true)) {
            $status = 'new';
        }
        $now = Str::now();
        $existing = Db::one('SELECT id, status FROM shop_cart_reminders WHERE site_id = ? AND cart_id = ? AND deleted_at IS NULL', [$siteId, $cartId]);
        if ($existing) {
            $ts = $status === 'reminded' ? 'reminded_at' : ($status === 'converted' ? 'converted_at' : ($status === 'ignored' ? 'ignored_at' : null));
            $sets = "status = ?, updated_at = ?";
            $args = [$status, $now];
            if ($ts !== null && empty($existing[$ts])) {
                $sets .= ", {$ts} = ?";
                $args[] = $now;
            }
            Db::q("UPDATE shop_cart_reminders SET {$sets} WHERE id = ?", array_merge($args, [(string) $existing['id']]));
        } else {
            Db::insert('shop_cart_reminders', [
                'id' => Str::ulid(),
                'site_id' => $siteId,
                'cart_id' => $cartId,
                'status' => $status,
                'reminded_at' => $status === 'reminded' ? $now : null,
                'converted_at' => $status === 'converted' ? $now : null,
                'ignored_at' => $status === 'ignored' ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        return $status;
    }

    /**
     * 给弃车发挽回邮件：收件人 = 车 buyer_email（或显式 $emailOverride）。
     * 无收件人返回 ok=false。成功后状态置 reminded 并 dispatch `shop.cart.abandoned`。
     * @return array{ok:bool,error:string,sent:bool}
     */
    public static function remindAbandonedCart(string $siteId, string $cartId, ?string $emailOverride = null): array
    {
        $cart = self::apiCart($siteId, $cartId);
        if ($cart['id'] === '') {
            return ['ok' => false, 'sent' => false, 'error' => '购物车不存在或已清空'];
        }
        $email = strtolower(trim((string) ($emailOverride ?? $cart['buyer_email'] ?? '')));
        if ($email === '') {
            return ['ok' => true, 'sent' => false, 'error' => '该购物车未留邮箱，无法发送提醒'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'sent' => false, 'error' => '邮箱格式不正确'];
        }
        $s = self::settings($siteId);
        if ((string) ($s['abandoned_remind_enabled'] ?? '1') !== '1') {
            return ['ok' => false, 'sent' => false, 'error' => '弃单提醒开关未开启'];
        }
        self::setAbandonedStatus($siteId, $cartId, 'reminded');
        $sent = false;
        try {
            $results = Notifications::dispatch($siteId, 'shop.cart.abandoned', [
                'order' => [
                    'buyer_email' => $email,
                    'cart_id' => $cartId,
                    'total_cents' => (int) $cart['total_cents'],
                    'currency' => (string) $cart['currency'],
                    'count' => (int) $cart['count'],
                ],
            ], [], ['shop_email' => (string) $s['shop_email_enabled'] === '1']);
            $sent = (bool) array_filter($results, static fn(array $r) => ($r['status'] ?? '') === 'sent');
        } catch (Throwable) {
            $sent = false;
        }
        return ['ok' => true, 'sent' => $sent, 'error' => $sent ? '' : '未配置可用的买家邮件渠道或未发送'];
    }

    /** 加购。$productId 必须属于该站点且未删；qty 1..99。$variantId 可选（变体商品）。返回新购物车。 */
    public static function add(string $siteId, string $productId, int $qty = 1, string $variantId = ''): array
    {
        $qty = max(1, min(99, $qty));
        $product = self::get($siteId, $productId);
        if (!$product) {
            throw new HttpError('商品不存在或已删除', 404, 'SHOP_NOT_FOUND');
        }
        if ((int) $product['enabled'] !== 1) {
            throw new HttpError('商品已下架，不可加购', 422, 'SHOP_PRODUCT_UNAVAILABLE');
        }
        if ($variantId !== '') {
            $v = self::variant($siteId, $variantId);
            if (!$v || (string) $v['product_id'] !== $productId || (int) $v['enabled'] !== 1) {
                throw new HttpError('变体不存在或已停用', 422, 'SHOP_VARIANT_UNAVAILABLE');
            }
        }
        $r = self::ensureCart($siteId);
        $cart = $r['cart'];
        $items = [];
        $found = false;
        foreach ($cart['items'] as $line) {
            if ((string) ($line['product_id'] ?? '') === $productId && (string) ($line['variant_id'] ?? '') === $variantId) {
                $line['qty'] = min(99, (int) ($line['qty'] ?? 1) + $qty);
                $items[] = $line;
                $found = true;
            } else {
                $items[] = $line;
            }
        }
        if (!$found) {
            $items[] = ['product_id' => $productId, 'variant_id' => $variantId, 'qty' => $qty];
        }
        return self::putItems($siteId, $cart['id'], $items);
    }

    /** 改某行数量；qty=0 表示删除该行（按商品 + 变体定位） */
    public static function setQty(string $siteId, string $productId, int $qty, string $variantId = ''): array
    {
        $r = self::ensureCart($siteId);
        $cart = $r['cart'];
        $items = [];
        foreach ($cart['items'] as $line) {
            if ((string) ($line['product_id'] ?? '') !== $productId || (string) ($line['variant_id'] ?? '') !== $variantId) {
                $items[] = $line;
                continue;
            }
            if ($qty > 0) {
                $line['qty'] = max(1, min(99, $qty));
                $items[] = $line;
            }
        }
        return self::putItems($siteId, $cart['id'], $items);
    }

    public static function remove(string $siteId, string $productId, string $variantId = ''): array
    {
        return self::setQty($siteId, $productId, 0, $variantId);
    }

    /** 清空（软删当前车） */
    public static function clear(string $siteId): array
    {
        $cur = self::cartOf($siteId);
        if ($cur['id'] !== '') {
            Db::q('UPDATE shop_carts SET deleted_at = ?, items_json = ?, updated_at = ? WHERE id = ? AND site_id = ?',
                [Str::now(), '[]', Str::now(), $cur['id'], $siteId]);
        }
        self::writeCartCookie('');
        return ['id' => '', 'items' => [], 'lines' => [], 'count' => 0, 'total_cents' => 0, 'currency' => self::settings($siteId)['currency']];
    }

    /** 车数据 + 商品行 + 合计（金额分） */
    private static function putItems(string $siteId, string $cartId, array $items): array
    {
        $clean = [];
        foreach ($items as $it) {
            $pid = (string) ($it['product_id'] ?? '');
            $q = max(1, min(99, (int) ($it['qty'] ?? 1)));
            if ($pid !== '') {
                $clean[] = ['product_id' => $pid, 'variant_id' => (string) ($it['variant_id'] ?? ''), 'qty' => $q];
            }
        }
        Db::q('UPDATE shop_carts SET items_json = ?, updated_at = ? WHERE id = ? AND site_id = ?',
            [json_encode($clean, JSON_UNESCAPED_UNICODE), Str::now(), $cartId, $siteId]);
        $r = self::hydrate(['id' => $cartId, 'site_id' => $siteId, 'items_json' => json_encode($clean)]);
        // 前台加购/改量后刷新 cookie 值（新 token 或保持）
        self::writeCartCookie($cartId);
        return $r;
    }

    /** 写购物车 cookie（Web 下发 Set-Cookie；同时同步 $_COOKIE 供 CLI/测试复用同一车） */
    private static function writeCartCookie(string $cartId): void
    {
        $_COOKIE[self::CART_COOKIE] = $cartId;
        if (PHP_SAPI !== 'cli') {
            if ($cartId === '') {
                setcookie(self::CART_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
            } else {
                setcookie(self::CART_COOKIE, $cartId, [
                    'expires' => time() + self::CART_TTL,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }
    }

    /** 把 cart 行展开为带商品信息的行 + 合计 */
    public static function hydrate(array $cart): array
    {
        $siteId = (string) ($cart['site_id'] ?? '');
        $raw = json_decode((string) ($cart['items_json'] ?? '[]'), true);
        if (!is_array($raw)) {
            $raw = [];
        }
        $lines = [];
        $count = 0;
        $total = 0;
        foreach ($raw as $it) {
            $pid = (string) ($it['product_id'] ?? '');
            $vid = (string) ($it['variant_id'] ?? '');
            $qty = max(1, min(99, (int) ($it['qty'] ?? 1)));
            $p = $pid !== '' ? self::get($siteId, $pid) : null;
            if (!$p) {
                continue; // 商品被删/下架：静默剔除
            }
            $variant = null;
            if ($vid !== '') {
                $variant = self::variant($siteId, $vid);
                if (!$variant || (string) $variant['product_id'] !== $pid || (int) $variant['enabled'] !== 1) {
                    continue; // 变体被删/停用：静默剔除
                }
            }
            $unit = $variant !== null && (int) $variant['price_cents'] >= 0
                ? (int) $variant['price_cents']
                : (int) $p['price_cents'];
            $sku = $variant !== null && (string) $variant['sku'] !== '' ? (string) $variant['sku'] : (string) $p['sku'];
            $weight = $variant !== null ? (int) $variant['weight_g'] : (int) $p['weight_g'];
            $lineTotal = $unit * $qty;
            $lines[] = [
                'product_id' => $pid,
                'variant_id' => $vid,
                'variant_label' => $variant !== null ? (string) $variant['label'] : '',
                'slug' => (string) $p['slug'],
                'name' => (string) $p['name'],
                'sku' => $sku,
                'unit_price_cents' => $unit,
                'weight_g' => $weight,
                'currency' => (string) $p['currency'],
                'qty' => $qty,
                'line_total_cents' => $lineTotal,
                'attrs' => json_decode((string) $p['attrs_json'], true) ?: [],
            ];
            $count += $qty;
            $total += $lineTotal;
        }
        return [
            'id' => (string) ($cart['id'] ?? ''),
            'items' => $lines,
            'lines' => $lines,
            'count' => $count,
            'total_cents' => $total,
            'currency' => self::settings($siteId)['currency'],
            'buyer_email' => (string) ($cart['buyer_email'] ?? ''),
        ];
    }

    /* ---------------- 优惠券（校验 + 核销；后台管理在后续拆分） ---------------- */

    /** 校验优惠券：返回 ['ok'=>bool,'code'=>?string,'type'=>?string,'value'=>int,'discount_cents'=>int] */
    /** 券类型集合 */
    public const COUPON_TYPES = ['percent', 'fixed', 'free_shipping'];

    /** 适用范围清洗：all | product | category + ids */
    public static function cleanCouponScope(mixed $to, mixed $ids): array
    {
        $to = (string) $to;
        if (!in_array($to, ['all', 'product', 'category'], true)) {
            $to = 'all';
        }
        if (is_string($ids)) {
            $ids = preg_split('/[,，\s]+/u', $ids) ?: [];
        }
        $list = [];
        if (is_array($ids)) {
            foreach ($ids as $id) {
                $id = trim((string) $id);
                if ($id !== '' && !in_array($id, $list, true)) {
                    $list[] = $id;
                }
            }
        }
        return [$to, $to === 'all' ? [] : array_slice($list, 0, 200)];
    }

    /** 券对购物车行的可折扣小计（分）：all 全部；product/category 仅范围内 */
    public static function couponEligibleCents(array $coupon, array $lines): int
    {
        $to = (string) ($coupon['applies_to'] ?? 'all');
        if ($to === 'all') {
            $sum = 0;
            foreach ($lines as $l) {
                $sum += (int) ($l['line_total_cents'] ?? 0);
            }
            return $sum;
        }
        $ids = json_decode((string) ($coupon['applies_ids'] ?? '[]'), true) ?: [];
        $siteId = (string) ($coupon['site_id'] ?? '');
        $sum = 0;
        foreach ($lines as $l) {
            $pid = (string) ($l['product_id'] ?? '');
            $hit = false;
            if ($to === 'product') {
                $hit = in_array($pid, $ids, true);
            } elseif ($to === 'category' && $pid !== '') {
                $p = Db::one('SELECT category_id FROM shop_products WHERE id = ? AND site_id = ?', [$pid, $siteId]);
                $hit = $p !== null && in_array((string) $p['category_id'], $ids, true);
            }
            if ($hit) {
                $sum += (int) ($l['line_total_cents'] ?? 0);
            }
        }
        return $sum;
    }

    /** 校验优惠券：$ctx 可带 lines / shipping_cents / email */
    public static function validateCoupon(string $siteId, string $code, int $itemsTotalCents, array $ctx = []): array
    {
        $code = strtoupper(trim($code));
        $empty = ['ok' => false, 'code' => $code, 'type' => '', 'value' => 0, 'discount_cents' => 0, 'free_shipping' => false];
        if ($code === '') {
            return $empty;
        }
        $row = Db::one('SELECT * FROM shop_coupons WHERE site_id = ? AND upper(code) = ? AND enabled = 1 AND deleted_at IS NULL', [$siteId, $code]);
        if (!$row) {
            return $empty;
        }
        return self::evalCoupon($row, $itemsTotalCents, $ctx, $empty);
    }

    /** 评估一张券（validateCoupon 与 autoCoupon 共用） */
    private static function evalCoupon(array $row, int $itemsTotalCents, array $ctx, array $empty): array
    {
        $code = (string) $row['code'];
        $now = gmdate('Y-m-d H:i:s');
        if (!empty($row['starts_at']) && (string) $row['starts_at'] > $now) {
            return $empty;
        }
        if (!empty($row['ends_at']) && (string) $row['ends_at'] <= $now) {
            return $empty;
        }
        $minTotal = (int) ($row['min_total_cents'] ?? 0);
        if ($itemsTotalCents < $minTotal) {
            return $empty;
        }
        $maxUses = (int) ($row['max_uses'] ?? 0);
        if ($maxUses > 0 && (int) ($row['used_count'] ?? 0) >= $maxUses) {
            return $empty;
        }
        $limit = (int) ($row['per_customer_limit'] ?? 0);
        if ($limit > 0) {
            $email = strtolower(trim((string) ($ctx['email'] ?? '')));
            if ($email === '') {
                return $empty;
            }
            $used = (int) Db::val(
                "SELECT COUNT(*) FROM shop_orders WHERE site_id = ? AND lower(buyer_email) = ? AND upper(coupon_code) = ? AND status != 'cancelled' AND deleted_at IS NULL",
                [(string) $row['site_id'], $email, $code]
            );
            if ($used >= $limit) {
                return $empty;
            }
        }
        $type = (string) $row['type'];
        $value = (int) $row['value'];
        $lines = is_array($ctx['lines'] ?? null) ? $ctx['lines'] : [];
        $eligible = $lines !== [] ? self::couponEligibleCents($row, $lines) : $itemsTotalCents;
        if ($type === 'free_shipping') {
            $shipping = max(0, (int) ($ctx['shipping_cents'] ?? 0));
            return ['ok' => $shipping > 0, 'code' => $code, 'type' => $type, 'value' => $value, 'discount_cents' => 0, 'free_shipping' => $shipping > 0];
        }
        if ($type === 'percent') {
            $value = max(0, min(100, $value));
            $discount = intdiv($eligible * $value, 100);
        } else {
            $discount = min($value, $eligible);
        }
        return ['ok' => $discount > 0, 'code' => $code, 'type' => $type, 'value' => $value, 'discount_cents' => $discount, 'free_shipping' => false];
    }

    /** 自动折扣：返回当前购物车最优的自动券（无则 ok=false） */
    public static function autoCoupon(string $siteId, int $itemsTotalCents, array $ctx = []): array
    {
        $empty = ['ok' => false, 'code' => '', 'type' => '', 'value' => 0, 'discount_cents' => 0, 'free_shipping' => false];
        $rows = Db::all('SELECT * FROM shop_coupons WHERE site_id = ? AND auto = 1 AND enabled = 1 AND deleted_at IS NULL ORDER BY created_at ASC', [$siteId]);
        $best = $empty;
        $bestScore = -1;
        foreach ($rows as $row) {
            $cv = self::evalCoupon($row, $itemsTotalCents, $ctx, $empty);
            if (!$cv['ok']) {
                continue;
            }
            $score = (int) $cv['discount_cents'] + (!empty($cv['free_shipping']) ? (int) ($ctx['shipping_cents'] ?? 0) : 0);
            if ($score > $bestScore) {
                $best = $cv;
                $bestScore = $score;
            }
        }
        return $best;
    }

    /* ---------------- 优惠券管理（拆分 4/6：后台 CRUD） ---------------- */

    /** 站点全部优惠券（未删；含停用） */
    public static function coupons(string $siteId): array
    {
        return Db::all('SELECT * FROM shop_coupons WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC', [$siteId]);
    }

    public static function coupon(string $siteId, string $idOrCode): ?array
    {
        $row = Db::one('SELECT * FROM shop_coupons WHERE site_id = ? AND ((id = ?) OR (upper(code) = upper(?))) AND deleted_at IS NULL',
            [$siteId, $idOrCode, $idOrCode]);
        return $row;
    }

    /** 建券。type ∈ {percent,fixed,free_shipping}；value：percent 0-100，fixed 为分；auto=1 自动折扣（无券码时生成 AUTO- 内部码）。 */
    public static function createCoupon(string $siteId, array $in): array
    {
        $auto = !empty($in['auto']) ? 1 : 0;
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if ($code === '' && $auto) {
            $code = 'AUTO-' . strtoupper(bin2hex(random_bytes(4)));
        }
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,32}$/', $code)) {
            throw new HttpError('券码需为 3-32 位大写字母/数字/-/_', 422, 'SHOP_COUPON_CODE_INVALID');
        }
        if (Db::one('SELECT id FROM shop_coupons WHERE site_id = ? AND upper(code) = ? AND deleted_at IS NULL', [$siteId, $code])) {
            throw new HttpError('券码已存在', 422, 'SHOP_COUPON_EXISTS');
        }
        $type = (string) ($in['type'] ?? 'fixed');
        if (!in_array($type, self::COUPON_TYPES, true)) {
            throw new HttpError('券类型需为 percent / fixed / free_shipping', 422, 'SHOP_COUPON_TYPE_INVALID');
        }
        $value = self::toInt((string) ($in['value'] ?? '0'));
        if ($type === 'percent') {
            $value = max(0, min(100, $value));
        } elseif ($type === 'free_shipping') {
            $value = 0;
        } else {
            $value = max(0, $value);
        }
        $minTotal = max(0, self::toInt((string) ($in['min_total_cents'] ?? '0')));
        $maxUses = max(0, self::toInt((string) ($in['max_uses'] ?? '0')));
        $perCustomer = max(0, self::toInt((string) ($in['per_customer_limit'] ?? '0')));
        [$appliesTo, $appliesIds] = self::cleanCouponScope($in['applies_to'] ?? 'all', $in['applies_ids'] ?? []);
        $id = Str::ulid();
        Db::insert('shop_coupons', [
            'id' => $id,
            'site_id' => $siteId,
            'code' => $code,
            'type' => $type,
            'value' => $value,
            'min_total_cents' => $minTotal,
            'max_uses' => $maxUses,
            'per_customer_limit' => $perCustomer,
            'applies_to' => $appliesTo,
            'applies_ids' => json_encode($appliesIds, JSON_UNESCAPED_UNICODE),
            'auto' => $auto,
            'starts_at' => trim((string) ($in['starts_at'] ?? '')) ?: null,
            'ends_at' => trim((string) ($in['ends_at'] ?? '')) ?: null,
            'enabled' => array_key_exists('enabled', $in) ? (empty($in['enabled']) ? 0 : 1) : 1,
            'created_at' => Str::now(),
            'updated_at' => Str::now(),
        ]);
        return (array) self::coupon($siteId, $id);
    }

    public static function updateCoupon(string $siteId, string $id, array $in): array
    {
        $row = self::coupon($siteId, $id);
        if (!$row) {
            throw new HttpError('优惠券不存在', 404, 'SHOP_COUPON_NOT_FOUND');
        }
        $patch = ['updated_at' => Str::now()];
        if (array_key_exists('type', $in)) {
            $type = (string) $in['type'];
            if (!in_array($type, self::COUPON_TYPES, true)) {
                throw new HttpError('券类型需为 percent / fixed / free_shipping', 422, 'SHOP_COUPON_TYPE_INVALID');
            }
            $patch['type'] = $type;
        }
        if (array_key_exists('value', $in)) {
            $v = self::toInt((string) $in['value']);
            $patch['value'] = ($patch['type'] ?? (string) $row['type']) === 'percent' ? max(0, min(100, $v)) : max(0, $v);
        }
        if (array_key_exists('min_total_cents', $in)) {
            $patch['min_total_cents'] = max(0, self::toInt((string) $in['min_total_cents']));
        }
        if (array_key_exists('max_uses', $in)) {
            $patch['max_uses'] = max(0, self::toInt((string) $in['max_uses']));
        }
        if (array_key_exists('per_customer_limit', $in)) {
            $patch['per_customer_limit'] = max(0, self::toInt((string) $in['per_customer_limit']));
        }
        if (array_key_exists('applies_to', $in) || array_key_exists('applies_ids', $in)) {
            [$appliesTo, $appliesIds] = self::cleanCouponScope(
                $in['applies_to'] ?? (string) ($row['applies_to'] ?? 'all'),
                $in['applies_ids'] ?? (string) ($row['applies_ids'] ?? '[]')
            );
            $patch['applies_to'] = $appliesTo;
            $patch['applies_ids'] = json_encode($appliesIds, JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('auto', $in)) {
            $patch['auto'] = empty($in['auto']) ? 0 : 1;
        }
        if (array_key_exists('starts_at', $in)) {
            $patch['starts_at'] = trim((string) $in['starts_at']) ?: null;
        }
        if (array_key_exists('ends_at', $in)) {
            $patch['ends_at'] = trim((string) $in['ends_at']) ?: null;
        }
        if (array_key_exists('enabled', $in)) {
            $patch['enabled'] = empty($in['enabled']) ? 0 : 1;
        }
        Db::update('shop_coupons', $patch, 'id = :id AND site_id = :site_id', ['id' => (string) $row['id'], 'site_id' => $siteId]);
        return (array) self::coupon($siteId, (string) $row['id']);
    }

    public static function toggleCoupon(string $siteId, string $id): array
    {
        $row = self::coupon($siteId, $id);
        if (!$row) {
            throw new HttpError('优惠券不存在', 404, 'SHOP_COUPON_NOT_FOUND');
        }
        $next = empty($row['enabled']) ? 1 : 0;
        Db::q('UPDATE shop_coupons SET enabled = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$next, Str::now(), (string) $row['id'], $siteId]);
        return (array) self::coupon($siteId, (string) $row['id']);
    }

    public static function deleteCoupon(string $siteId, string $id): void
    {
        $row = self::coupon($siteId, $id);
        if (!$row) {
            throw new HttpError('优惠券不存在', 404, 'SHOP_COUPON_NOT_FOUND');
        }
        Db::q('UPDATE shop_coupons SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), (string) $row['id'], $siteId]);
    }

    /** 下单成功后核销（used_count +1） */
    public static function redeemCoupon(string $siteId, string $code): void
    {
        if (trim($code) === '') {
            return;
        }
        Db::q('UPDATE shop_coupons SET used_count = used_count + 1 WHERE site_id = ? AND upper(code) = ? AND enabled = 1 AND deleted_at IS NULL',
            [$siteId, strtoupper(trim($code))]);
    }

    /* ---------------- S25a 礼品卡 ---------------- */

    /** 创建/生成礼品卡码（批量）。@return array<int,array> */
    public static function createGiftCards(string $siteId, int $amountCents, int $count = 1, array $in = []): array
    {
        $amountCents = max(0, $amountCents);
        $count = max(1, min(500, $count));
        $ownerEmail = mb_substr(trim((string) ($in['owner_email'] ?? '')), 0, 120);
        $expiresAt = $in['expires_at'] ?? null;
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper('GC-' . Str::rand(12));
            $id = Str::ulid();
            Db::insert('shop_gift_cards', [
                'id' => $id,
                'site_id' => $siteId,
                'code' => $code,
                'balance_cents' => $amountCents,
                'initial_cents' => $amountCents,
                'status' => 'active',
                'issued_by' => mb_substr(trim((string) ($in['issued_by'] ?? '')), 0, 64),
                'owner_email' => $ownerEmail,
                'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 200),
                'expires_at' => $expiresAt,
                'created_at' => Str::now(),
                'updated_at' => Str::now(),
            ]);
            $out[] = ['id' => $id, 'code' => $code, 'balance_cents' => $amountCents];
        }
        return $out;
    }

    /** 取礼品卡（按码或 id，站点隔离） */
    public static function giftCard(string $siteId, string $codeOrId): ?array
    {
        $key = strtoupper(trim($codeOrId));
        if ($key === '') {
            return null;
        }
        $row = Db::one('SELECT * FROM shop_gift_cards WHERE site_id = ? AND upper(code) = ? AND deleted_at IS NULL', [$siteId, $key])
            ?: Db::one('SELECT * FROM shop_gift_cards WHERE site_id = ? AND id = ? AND deleted_at IS NULL', [$siteId, $codeOrId]);
        return $row ? (array) $row : null;
    }

    /** 礼品卡列表（含已核销，供后台对账） */
    public static function giftCards(string $siteId, string $status = ''): array
    {
        $where = 'site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($status !== '') {
            $where .= ' AND status = ?';
            $args[] = $status;
        }
        return Db::all('SELECT * FROM shop_gift_cards WHERE ' . $where . ' ORDER BY created_at DESC LIMIT 500', $args);
    }

    /** 礼品卡校验：可用 + 余额 + 未过期。返回可抵扣额（分，封顶 $cap）。 */
    public static function validateGiftCard(string $siteId, string $code, int $capCents = 0): array
    {
        $empty = ['ok' => false, 'code' => '', 'discount_cents' => 0, 'card_id' => ''];
        $card = self::giftCard($siteId, $code);
        if (!$card || (string) $card['status'] !== 'active') {
            return $empty;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (!empty($card['expires_at']) && (string) $card['expires_at'] <= $now) {
            return $empty + ['code' => (string) $card['code']];
        }
        $balance = max(0, (int) $card['balance_cents']);
        $discount = $capCents > 0 ? min($balance, $capCents) : $balance;
        return ['ok' => $balance > 0, 'code' => (string) $card['code'], 'card_id' => (string) $card['id'], 'discount_cents' => $discount];
    }

    /** 核销礼品卡余额（下单成功后调用；$spend 为实际抵扣分）。 */
    public static function redeemGiftCard(string $siteId, string $cardId, int $spendCents): void
    {
        if (trim($cardId) === '' || $spendCents <= 0) {
            return;
        }
        $upd = Db::pdo()->prepare('UPDATE shop_gift_cards SET balance_cents = balance_cents - ?, status = CASE WHEN balance_cents - ? <= 0 THEN "depleted" ELSE "active" END, updated_at = ? WHERE id = ? AND site_id = ? AND balance_cents >= ?');
        $upd->execute([$spendCents, $spendCents, Str::now(), $cardId, $siteId, $spendCents]);
    }

    /* ---------------- S25b 数字商品交付 ---------------- */

    /** 前台数字下载路由（/shop/dl/{order}/{item}）：校验+记账+302 到媒体附件代理。永不返回。 */
    public static function digitalDownloadRoute(array $site, string $orderNo, string $itemId): never
    {
        $siteId = (string) $site['id'];
        // 路由传订单号（SOx）或订单 id（ULID）：先解析出订单，再按订单 id（ULID）查订单行
        $order = self::order($siteId, $orderNo);
        if (!$order) {
            Res::securityHeaders();
            http_response_code(404);
            exit;
        }
        $orderId = (string) $order['id'];
        $email = (string) ($order['buyer_email'] ?? '');
        $res = self::digitalDownload($siteId, $orderId, $itemId, $email);
        if (!$res || !$res['media']) {
            Res::securityHeaders();
            http_response_code(404);
            echo '<!doctype html><meta charset="utf-8"><title>404</title><body style="font:14px/1.6 system-ui;background:#0f1115;color:#e5e7eb;padding:48px;text-align:center"><h1 style="font-size:18px;margin:0 0 12px">下载不可用</h1><p style="color:#9aa4b2;margin:0 0 20px">该数字商品链接不存在或下载次数已用完。如已购买请回到订单详情页重试。</p><p><a style="color:#4b9dff" href="/account/orders">返回我的订单</a></p></body>';
            exit;
        }
        self::logDownload($siteId, (string) $res['item']['id'], $email, substr(hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 16));
        $mediaId = (string) $res['media']['id'];
        Res::header('Location', '/media/' . rawurlencode($mediaId) . '/file');
        Res::header('Cache-Control', 'no-store');
        http_response_code(302);
        exit;
    }

    /** 生成订单行的限时下载 token（下单成功后，数字商品行）。返回 token。 */
    public static function issueDownloadToken(string $orderId, string $itemId): string
    {
        $tok = Str::rand(24);
        Db::q('UPDATE shop_order_items SET download_token = ? WHERE id = ? AND order_id = ?', [$tok, $itemId, $orderId]);
        return $tok;
    }

    /**
     * 取数字商品下载项：校验订单属于 $email（或客户）+ 商品为数字 + 未超下载次数。
     * @return array{item:array,media:array|null,remaining:int}|null
     */
    public static function digitalDownload(string $siteId, string $orderId, string $itemId, string $email = ''): ?array
    {
        $item = Db::one('SELECT * FROM shop_order_items WHERE order_id = ? AND id = ?', [$orderId, $itemId]);
        if (!$item) {
            return null;
        }
        $order = self::order($siteId, $orderId);
        if (!$order) {
            return null;
        }
        // $email 为空 → 信任订单归属；非空 → 必须与订单 buyer_email 一致
        if (trim($email) !== '' && strtolower(trim((string) ($order['buyer_email'] ?? ''))) !== strtolower(trim($email))) {
            return null;
        }
        $product = $item['product_id'] !== '' ? self::get($siteId, (string) $item['product_id']) : null;
        if (!$product || (int) ($product['digital'] ?? 0) !== 1) {
            return null;
        }
        $mediaId = (string) ($product['digital_media_id'] ?? '');
        $media = $mediaId !== '' ? Db::one("SELECT * FROM media WHERE id = ? AND status = 'ready'", [$mediaId]) : null;
        $limit = max(1, (int) ($product['download_limit'] ?? 5));
        $used = (int) Db::val('SELECT COUNT(*) FROM shop_download_logs WHERE order_item_id = ?', [$itemId]);
        if ($used >= $limit) {
            return null;
        }
        return [
            'item' => (array) $item,
            'media' => $media ? (array) $media : null,
            'remaining' => $limit - $used,
        ];
    }

    /** 记录一次数字下载（限次 + 审计）。 */
    public static function logDownload(string $siteId, string $itemId, string $email, string $ipHash): void
    {
        Db::insert('shop_download_logs', [
            'id' => Str::ulid(),
            'site_id' => $siteId,
            'order_item_id' => $itemId,
            'email' => $email,
            'ip_hash' => $ipHash,
            'created_at' => Str::now(),
        ]);
        Db::q('UPDATE shop_order_items SET delivered_at = ? WHERE id = ?', [Str::now(), $itemId]);
    }

    /* ---------------- S25c 捆绑销售 ---------------- */

    /** 创建/更新捆绑（主商品 + 子商品组合，组合价/折扣） */
    public static function createBundle(string $siteId, array $in): array
    {
        $main = trim((string) ($in['main_product_id'] ?? ''));
        if ($main === '') {
            throw new HttpError('缺少捆绑主商品', 422, 'SHOP_BUNDLE_NO_MAIN');
        }
        $mainP = self::get($siteId, $main);
        if (!$mainP) {
            throw new HttpError('捆绑主商品不存在', 404, 'SHOP_BUNDLE_MAIN_NOT_FOUND');
        }
        $ids = self::cleanProductIds($in['child_product_ids'] ?? []);
        $id = Str::ulid();
        Db::insert('shop_bundles', [
            'id' => $id,
            'site_id' => $siteId,
            'main_product_id' => $main,
            'child_product_ids' => json_encode($ids, JSON_UNESCAPED_UNICODE),
            'bundle_price_cents' => max(0, (int) ($in['bundle_price_cents'] ?? 0)),
            'discount_cents' => max(0, (int) ($in['discount_cents'] ?? 0)),
            'name' => mb_substr(trim((string) ($in['name'] ?? '')), 0, 120),
            'enabled' => !empty($in['enabled']) ? 1 : 0,
            'created_at' => Str::now(),
            'updated_at' => Str::now(),
        ]);
        return (array) Db::one('SELECT * FROM shop_bundles WHERE id = ?', [$id]);
    }

    /** 清洗商品 id 数组（去空去重，最多 20 个） */
    public static function cleanProductIds(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($in as $x) {
            $v = strtoupper(trim((string) $x));
            if ($v === '' || isset($seen[$v])) {
                continue;
            }
            $seen[$v] = true;
            $out[] = $v;
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    public static function bundles(string $siteId): array
    {
        return Db::all('SELECT * FROM shop_bundles WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC', [$siteId]);
    }

    public static function bundle(string $siteId, string $idOrMainProduct): ?array
    {
        $key = trim($idOrMainProduct);
        if ($key === '') {
            return null;
        }
        $row = Db::one('SELECT * FROM shop_bundles WHERE site_id = ? AND id = ? AND deleted_at IS NULL', [$siteId, $key])
            ?: Db::one('SELECT * FROM shop_bundles WHERE site_id = ? AND main_product_id = ? AND enabled = 1 AND deleted_at IS NULL', [$siteId, $key]);
        return $row ? (array) $row : null;
    }

    public static function deleteBundle(string $siteId, string $id): void
    {
        Db::q('UPDATE shop_bundles SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
    }

    /* ---------------- S25d 订阅 ---------------- */

    /** 创建订阅（绑定数字/周期商品 + 周期） */
    public static function createSubscription(string $siteId, array $in): array
    {
        $productId = trim((string) ($in['product_id'] ?? ''));
        $product = $productId !== '' ? self::get($siteId, $productId) : null;
        if (!$product) {
            throw new HttpError('订阅商品不存在', 404, 'SHOP_SUB_PLAN_NOT_FOUND');
        }
        $interval = in_array((string) ($in['interval'] ?? ''), ['day', 'week', 'month', 'year'], true)
            ? (string) $in['interval'] : 'month';
        $amount = max(0, (int) ($in['amount_cents'] ?? 0));
        if ($amount <= 0) {
            $amount = (int) $product['price_cents'];
        }
        $id = Str::ulid();
        $now = Str::now();
        $next = self::nextPeriod($interval, $now);
        Db::insert('shop_subscriptions', [
            'id' => $id,
            'site_id' => $siteId,
            'product_id' => $productId,
            'customer_email' => strtolower(trim((string) ($in['customer_email'] ?? ''))),
            'customer_name' => mb_substr(trim((string) ($in['customer_name'] ?? '')), 0, 100),
            'amount_cents' => $amount,
            'currency' => (string) ($product['currency'] ?? 'CNY'),
            'interval' => $interval,
            'status' => 'active',
            'current_period_end' => $next,
            'next_charge_at' => $next,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (array) Db::one('SELECT * FROM shop_subscriptions WHERE id = ?', [$id]);
    }

    /** 周期下一到期时间（ISO）。$graceDays 为宽限缓冲，使「到期扫描」能命中刚续费的订阅。 */
    private static function nextPeriod(string $interval, string $fromIso, int $graceDays = 0): string
    {
        $ts = strtotime($fromIso);
        $base = match ($interval) {
            'day' => $ts + 86400,
            'week' => $ts + 7 * 86400,
            'year' => $ts + 365 * 86400,
            default => $ts + 30 * 86400,
        };
        return gmdate('Y-m-d\TH:i:s\Z', $base + ($graceDays * 86400));
    }

    public static function subscriptions(string $siteId, string $status = ''): array
    {
        $where = 'site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($status !== '') {
            $where .= ' AND status = ?';
            $args[] = $status;
        }
        return Db::all('SELECT * FROM shop_subscriptions WHERE ' . $where . ' ORDER BY created_at DESC', $args);
    }

    public static function subscription(string $siteId, string $id): ?array
    {
        $row = Db::one('SELECT * FROM shop_subscriptions WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
        return $row ? (array) $row : null;
    }

    /** 订阅生命周期：active/paused/cancelled/ended */
    public static function setSubscriptionStatus(string $siteId, string $id, string $status): array
    {
        if (!in_array($status, ['active', 'paused', 'cancelled', 'ended'], true)) {
            throw new HttpError('非法订阅状态', 422, 'SHOP_SUB_STATUS_INVALID');
        }
        $row = self::subscription($siteId, $id);
        if (!$row) {
            throw new HttpError('订阅不存在', 404, 'SHOP_SUB_NOT_FOUND');
        }
        Db::q('UPDATE shop_subscriptions SET status = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$status, Str::now(), $id, $siteId]);
        return self::subscription($siteId, $id);
    }

    /**
     * 续费一个订阅：造单 + 复用 checkout 下单（周期金额），回写 next_charge_at / current_period_end。
     * 无网关时回落到 manual（订单 pending）。返回订单。
     */
    public static function renewSubscription(string $siteId, string $subId): array
    {
        $sub = self::subscription($siteId, $subId);
        if (!$sub || (string) $sub['status'] !== 'active') {
            throw new HttpError('订阅不可续费（非 active）', 422, 'SHOP_SUB_NOT_ACTIVE');
        }
        $product = self::get($siteId, (string) $sub['product_id']);
        if (!$product) {
            throw new HttpError('订阅商品不存在', 404, 'SHOP_SUB_PLAN_NOT_FOUND');
        }
        $email = (string) ($sub['customer_email'] ?? '');
        if ($email === '') {
            throw new HttpError('订阅缺少客户邮箱，无法扣费', 422, 'SHOP_SUB_NO_EMAIL');
        }
        // 用独立购物车下单（无 cookie 隔离）
        $cartId = Str::ulid();
        Db::insert('shop_carts', ['id' => $cartId, 'site_id' => $siteId, 'items_json' => json_encode([
            ['product_id' => (string) $sub['product_id'], 'qty' => 1, 'variant_id' => ''],
        ]), 'created_at' => Str::now(), 'updated_at' => Str::now()]);
        $order = self::apiCheckout($siteId, $cartId, [
            'name' => (string) ($sub['customer_name'] !== '' ? $sub['customer_name'] : $email),
            'email' => $email,
            'note' => '订阅续费 ' . $subId,
        ]);
        $now = Str::now();
        $next = self::nextPeriod((string) $sub['interval'], $now, 1);
        Db::q('UPDATE shop_subscriptions SET next_charge_at = ?, current_period_end = ?, updated_at = ? WHERE id = ? AND site_id = ?',
            [$next, $next, $now, $subId, $siteId]);
        $order['subscription_id'] = $subId;
        return $order;
    }

    /** 到期续费扫描：所有 next_charge_at <= now 且 active 的订阅。 */
    public static function dueSubscriptions(string $siteId): array
    {
        $now = Str::now();
        return Db::all('SELECT * FROM shop_subscriptions WHERE site_id = ? AND status = "active" AND deleted_at IS NULL AND next_charge_at IS NOT NULL AND next_charge_at <= ?', [$siteId, $now]);
    }

    /* ---------------- 运费 ---------------- */

    /** 按站点设置算运费（分）。$itemsTotalCents 为商品小计。 */
    /* ---------------- 运费分区 ---------------- */

    public const SHIPPING_MODES = ['free', 'flat', 'per_item', 'weight', 'threshold_free'];

    /** 城市列表清洗：逗号分隔，去空去重，逗号连接 */
    public static function cleanCities(mixed $in): string
    {
        if (is_array($in)) {
            $in = implode(',', array_map(static fn($v): string => (string) $v, $in));
        }
        $parts = preg_split('/[,，]/u', (string) $in) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return implode(',', $out);
    }

    /** 站点运费分区（未删；$onlyEnabled 只看启用；按 sort_order 升序） */
    public static function shippingZones(string $siteId, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM shop_shipping_zones WHERE site_id = ? AND deleted_at IS NULL';
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, created_at ASC';
        return Db::all($sql, [$siteId]);
    }

    public static function shippingZone(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM shop_shipping_zones WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    public static function createShippingZone(string $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('分区名称不能为空', 422, 'SHOP_ZONE_NAME_REQUIRED');
        }
        $mode = (string) ($in['mode'] ?? 'flat');
        if (!in_array($mode, self::SHIPPING_MODES, true)) {
            $mode = 'flat';
        }
        $id = Str::ulid();
        Db::insert('shop_shipping_zones', [
            'id' => $id,
            'site_id' => $siteId,
            'name' => mb_substr($name, 0, 60),
            'cities' => mb_substr(self::cleanCities($in['cities'] ?? ''), 0, 1000),
            'mode' => $mode,
            'flat_cents' => max(0, self::toInt((string) ($in['flat_cents'] ?? '0'))),
            'per_item_cents' => max(0, self::toInt((string) ($in['per_item_cents'] ?? '0'))),
            'per_kg_cents' => max(0, self::toInt((string) ($in['per_kg_cents'] ?? '0'))),
            'free_threshold_cents' => max(0, self::toInt((string) ($in['free_threshold_cents'] ?? '0'))),
            'sort_order' => self::toInt((string) ($in['sort_order'] ?? '0')),
            'enabled' => array_key_exists('enabled', $in) ? (empty($in['enabled']) ? 0 : 1) : 1,
        ]);
        return (array) self::shippingZone($siteId, $id);
    }

    public static function updateShippingZone(string $siteId, string $id, array $in): array
    {
        $row = self::shippingZone($siteId, $id);
        if (!$row) {
            throw new HttpError('分区不存在', 404, 'SHOP_ZONE_NOT_FOUND');
        }
        $patch = [];
        if (array_key_exists('name', $in)) {
            $n = trim((string) $in['name']);
            if ($n === '') {
                throw new HttpError('分区名称不能为空', 422, 'SHOP_ZONE_NAME_REQUIRED');
            }
            $patch['name'] = mb_substr($n, 0, 60);
        }
        if (array_key_exists('cities', $in)) {
            $patch['cities'] = mb_substr(self::cleanCities($in['cities']), 0, 1000);
        }
        if (array_key_exists('mode', $in)) {
            $m = (string) $in['mode'];
            $patch['mode'] = in_array($m, self::SHIPPING_MODES, true) ? $m : 'flat';
        }
        foreach (['flat_cents', 'per_item_cents', 'per_kg_cents', 'free_threshold_cents'] as $k) {
            if (array_key_exists($k, $in)) {
                $patch[$k] = max(0, self::toInt((string) $in[$k]));
            }
        }
        if (array_key_exists('sort_order', $in)) {
            $patch['sort_order'] = self::toInt((string) $in['sort_order']);
        }
        if (array_key_exists('enabled', $in)) {
            $patch['enabled'] = empty($in['enabled']) ? 0 : 1;
        }
        if ($patch !== []) {
            $patch['updated_at'] = Str::now();
            Db::update('shop_shipping_zones', $patch, 'id = :id AND site_id = :site_id', ['id' => $id, 'site_id' => $siteId]);
        }
        return (array) self::shippingZone($siteId, (string) $row['id']);
    }

    public static function toggleShippingZone(string $siteId, string $id): array
    {
        $row = self::shippingZone($siteId, $id);
        if (!$row) {
            throw new HttpError('分区不存在', 404, 'SHOP_ZONE_NOT_FOUND');
        }
        $next = empty($row['enabled']) ? 1 : 0;
        Db::q('UPDATE shop_shipping_zones SET enabled = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$next, Str::now(), (string) $row['id'], $siteId]);
        return (array) self::shippingZone($siteId, (string) $row['id']);
    }

    public static function deleteShippingZone(string $siteId, string $id): void
    {
        $row = self::shippingZone($siteId, $id);
        if (!$row) {
            throw new HttpError('分区不存在', 404, 'SHOP_ZONE_NOT_FOUND');
        }
        $now = Str::now();
        Db::q('UPDATE shop_shipping_zones SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$now, $now, (string) $row['id'], $siteId]);
    }

    /** 解析运费分区：先按城市匹配（有城市列表的区），再回落默认区（城市列表为空）；都没有返回 null */
    public static function resolveShippingZone(string $siteId, string $city = ''): ?array
    {
        $city = trim($city);
        $default = null;
        foreach (self::shippingZones($siteId, true) as $zone) {
            $cities = self::cleanCities((string) ($zone['cities'] ?? ''));
            if ($cities === '') {
                if ($default === null) {
                    $default = $zone;
                }
                continue;
            }
            if ($city === '') {
                continue;
            }
            foreach (explode(',', $cities) as $zc) {
                $zc = trim($zc);
                if ($zc === '') {
                    continue;
                }
                if (mb_stripos($city, $zc) !== false || mb_stripos($zc, $city) !== false) {
                    return $zone;
                }
            }
        }
        return $default;
    }

    /** 分区/全局运费计算（分）。$weightGrams 为订单总重量（克）；$itemCount 为总件数 */
    public static function shippingCents(string $siteId, int $itemsTotalCents, int $itemCount = 1, int $weightGrams = 0, string $city = ''): int
    {
        $zone = self::resolveShippingZone($siteId, $city);
        if ($zone !== null) {
            return self::zoneShippingCents($zone, $itemsTotalCents, $itemCount, $weightGrams);
        }
        $s = self::settings($siteId);
        $cfg = [
            'mode' => (string) $s['shipping_mode'],
            'flat_cents' => (int) $s['shipping_flat_cents'],
            'per_item_cents' => (int) $s['shipping_per_item_cents'],
            'per_kg_cents' => (int) $s['shipping_weight_per_kg_cents'],
            'free_threshold_cents' => (int) $s['free_threshold_cents'],
        ];
        return self::zoneShippingCents($cfg, $itemsTotalCents, $itemCount, $weightGrams);
    }

    /** 按配置（分区或站点设置）算运费 */
    private static function zoneShippingCents(array $cfg, int $itemsTotalCents, int $itemCount, int $weightGrams): int
    {
        $mode = (string) ($cfg['mode'] ?? 'flat');
        switch ($mode) {
            case 'free':
                return 0;
            case 'per_item':
                return (int) ($cfg['per_item_cents'] ?? 0) * max(1, $itemCount);
            case 'weight':
                if ($weightGrams <= 0) {
                    return (int) ($cfg['flat_cents'] ?? 0);
                }
                return (int) round($weightGrams / 1000 * (int) ($cfg['per_kg_cents'] ?? 0));
            case 'threshold_free':
                $threshold = (int) ($cfg['free_threshold_cents'] ?? 0);
                if ($threshold > 0 && $itemsTotalCents >= $threshold) {
                    return 0;
                }
                return (int) ($cfg['flat_cents'] ?? 0);
            case 'flat':
            default:
                return (int) ($cfg['flat_cents'] ?? 0);
        }
    }

    /** 运费模式（分区或站点设置），用于下单后按折后小计复算 threshold_free */
    private static function shippingModeFor(string $siteId, string $city, int &$thresholdOut): string
    {
        $zone = self::resolveShippingZone($siteId, $city);
        if ($zone !== null) {
            $thresholdOut = (int) ($zone['free_threshold_cents'] ?? 0);
            return (string) ($zone['mode'] ?? 'flat');
        }
        $s = self::settings($siteId);
        $thresholdOut = (int) ($s['free_threshold_cents'] ?? 0);
        return (string) ($s['shipping_mode'] ?? 'flat');
    }

    /* ---------------- 支付网关（可插拔） ---------------- */

    /** 已注册网关：id => 实现类（新增网关只需在此注册） */
    public const PAYMENT_GATEWAYS = [
        'manual' => ShopPaymentManual::class,
        'cod' => ShopPaymentCod::class,
        'stripe' => ShopPaymentStripe::class,
        'paypal' => ShopPaymentPaypal::class,
        'alipay' => ShopPaymentAlipay::class,
        'wechat' => ShopPaymentWechat::class,
    ];

    /** 站点可用网关（id => 实例）；$siteId 为空时返回全部已注册实现 */
    public static function gateways(string $siteId = ''): array
    {
        $out = [];
        foreach (self::PAYMENT_GATEWAYS as $id => $class) {
            if (class_exists($class)) {
                $gw = new $class();
                if ($siteId === '' || $gw->available($siteId)) {
                    $out[$id] = $gw;
                }
            }
        }
        return $out;
    }

    public static function gateway(string $siteId, string $id): ?ShopPaymentGateway
    {
        $gw = self::gateways($siteId)[$id] ?? null;
        return $gw instanceof ShopPaymentGateway ? $gw : null;
    }

    /**
     * 网关回调按 ref 匹配订单：先比 payment_json.ref，再比订单号（Alipay/WeChat 的 out_trade_no 即 order_no）。
     * 命中返回订单行，否则 null。
     */
    public static function orderByGatewayRef(string $siteId, string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        $rows = Db::all('SELECT id, order_no, payment_json, status FROM shop_orders WHERE site_id = ? AND deleted_at IS NULL', [$siteId]);
        foreach ($rows as $o) {
            $pj = json_decode((string) $o['payment_json'], true) ?: [];
            if ((string) ($pj['ref'] ?? '') === $ref || (string) $o['order_no'] === $ref) {
                return $o;
            }
        }
        return null;
    }

    /** 站点当前支付网关（设置值不可用时回落 manual） */
    public static function currentGateway(string $siteId): ShopPaymentGateway
    {
        $id = (string) (self::settings($siteId)['payment_gateway'] ?? 'manual');
        return self::gateway($siteId, $id) ?? (self::gateway($siteId, 'manual') ?? new ShopPaymentManual());
    }

    /* ---------------- 税费 ---------------- */

    /** 税率（百分比，如 13 表示 13%）；未启用税返回 0 */
    public static function taxRate(string $siteId): float
    {
        $s = self::settings($siteId);
        if ((string) ($s['tax_enabled'] ?? '0') !== '1') {
            return 0.0;
        }
        return max(0.0, (float) ($s['tax_rate'] ?? '0'));
    }

    /** 税额（分）：$baseCents = 折后商品小计。含税模式从价内拆出；不含税模式按税率外加。 */
    public static function taxCents(string $siteId, int $baseCents): int
    {
        $rate = self::taxRate($siteId);
        if ($rate <= 0 || $baseCents <= 0) {
            return 0;
        }
        if ((string) (self::settings($siteId)['tax_inclusive'] ?? '0') === '1') {
            return (int) round($baseCents * $rate / (100 + $rate));
        }
        return (int) round($baseCents * $rate / 100);
    }

    /** 是否含税模式（价内税） */
    public static function taxInclusive(string $siteId): bool
    {
        return (string) (self::settings($siteId)['tax_inclusive'] ?? '0') === '1';
    }

    /** 合计（分）：商品小计 - 折扣 +（不含税模式）税额 + 运费 */
    public static function orderTotalCents(string $siteId, int $itemsTotalCents, int $discountCents, int $shippingCents): int
    {
        $base = max(0, $itemsTotalCents - $discountCents);
        $tax = self::taxCents($siteId, $base);
        return max(0, $base + (self::taxInclusive($siteId) ? 0 : $tax) + $shippingCents);
    }

    /* ---------------- 订单 / 结算（拆分 3/6） ---------------- */

    /** 结算下单（事务）：校验商品与库存 → 算折扣/运费/合计 → 原子扣库存 → 建订单 → 清车。
     *  幂等：同 cart + 同 buyer_email 一小时内重复结算不重复建单（直接返回既有单）。
     *  库存超卖防护：UPDATE ... WHERE stock = -1 OR stock >= ?，rows=0 视为库存不足。
     */
    public static function checkout(string $siteId, array $in): array
    {
        $cart = self::cartOf($siteId);
        if ($cart['count'] === 0) {
            throw new HttpError('购物车为空', 422, 'SHOP_CART_EMPTY');
        }
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 100);
        if ($name === '') {
            throw new HttpError('请填写收货人姓名', 422, 'SHOP_BUYER_NAME_REQUIRED');
        }
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError('邮箱格式不正确', 422, 'SHOP_EMAIL_INVALID');
        }
        $phone = mb_substr(trim((string) ($in['phone'] ?? '')), 0, 32);
        $addr = mb_substr(trim((string) ($in['address'] ?? '')), 0, 500);
        $city = mb_substr(trim((string) ($in['city'] ?? '')), 0, 64);
        $prov = mb_substr(trim((string) ($in['province'] ?? '')), 0, 64);
        $country = mb_substr(trim((string) ($in['country'] ?? '')), 0, 64);
        $post = mb_substr(trim((string) ($in['postcode'] ?? '')), 0, 16);
        $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 500);

        // 幂等：已有同车同邮箱的 pending 单（1h 内）直接返回
        if ($email !== '') {
            $cutoff = gmdate('Y-m-d H:i:s', time() - 3600);
            $dup = Db::one(
                'SELECT * FROM shop_orders WHERE site_id = ? AND cart_id = ? AND buyer_email = ? AND status = "pending" AND created_at >= ?',
                [$siteId, (string) $cart['id'], $email, $cutoff]
            );
            if ($dup) {
                return (array) $dup;
            }
        }

        // 金额与运费
        $itemsTotal = (int) $cart['total_cents'];
        $itemCount = 0;
        $weightGrams = 0;
        foreach ($cart['lines'] as $line) {
            $itemCount += (int) $line['qty'];
            $weightGrams += (int) ($line['weight_g'] ?? 0) * (int) $line['qty'];
        }
        $shipping = self::shippingCents($siteId, $itemsTotal, $itemCount, $weightGrams, $city);
        $coupon = strtoupper(trim((string) ($in['coupon'] ?? '')));
        $ctx = ['lines' => $cart['lines'], 'shipping_cents' => $shipping, 'email' => $email];
        $cv = $coupon !== ''
            ? self::validateCoupon($siteId, $coupon, $itemsTotal, $ctx)
            : self::autoCoupon($siteId, $itemsTotal, $ctx);
        if ($coupon !== '' && !$cv['ok']) {
            throw new HttpError('优惠券不可用（已过期/未达门槛/已用完/不存在）', 422, 'SHOP_COUPON_INVALID');
        }
        $discount = (int) $cv['discount_cents'];
        if (!empty($cv['free_shipping'])) {
            $shipping = 0;
        }
        // S25a 礼品卡抵扣（与优惠券叠加，封顶商品小计）
        $giftCents = 0;
        $giftCardId = '';
        $giftCode = '';
        $giftCard = strtoupper(trim((string) ($in['gift_card'] ?? '')));
        if ($giftCard !== '') {
            $gv = self::validateGiftCard($siteId, $giftCard, $itemsTotal);
            if (!$gv['ok']) {
                throw new HttpError('礼品卡不可用（不存在/已用完/已过期）', 422, 'SHOP_GIFT_CARD_INVALID');
            }
            $giftCents = $gv['discount_cents'];
            $giftCardId = $gv['card_id'];
            $giftCode = $gv['code'];
            $discount = min($itemsTotal, $discount + $giftCents);
        }
        // 免邮门槛按折后小计再算一次（threshold_free 模式）
        $th = 0;
        $mode = self::shippingModeFor($siteId, $city, $th);
        if ($mode === 'threshold_free' && $th > 0 && ($itemsTotal - $discount) >= $th) {
            $shipping = 0;
        }
        $tax = self::taxCents($siteId, max(0, $itemsTotal - $discount));
        $total = max(0, $itemsTotal - $discount + (self::taxInclusive($siteId) ? 0 : $tax) + $shipping);

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // 原子扣库存 + 建单（SQLite 事务内串行，防超卖）
            foreach ($cart['lines'] as $line) {
                $pid = (string) $line['product_id'];
                $vid = (string) ($line['variant_id'] ?? '');
                $qty = (int) $line['qty'];
                $p = self::get($siteId, $pid);
                if (!$p || (int) $p['enabled'] !== 1) {
                    throw new HttpError('商品已下架或不存在：' . $line['name'], 422, 'SHOP_PRODUCT_UNAVAILABLE');
                }
                // S25b 数字商品不扣实体库存
                $isDigital = (int) ($p['digital'] ?? 0) === 1;
                if ($vid !== '') {
                    $v = self::variant($siteId, $vid);
                    if (!$v || (string) $v['product_id'] !== $pid || (int) $v['enabled'] !== 1) {
                        throw new HttpError('变体不可用：' . $line['name'], 422, 'SHOP_VARIANT_UNAVAILABLE');
                    }
                    if ((int) $v['stock'] >= 0) {
                        if ((int) ($p['allow_backorder'] ?? 0) === 1) {
                            $pdo->prepare('UPDATE shop_product_variants SET stock = stock - ?, updated_at = ? WHERE id = ? AND site_id = ?')
                                ->execute([$qty, Str::now(), $vid, $siteId]);
                        } else {
                            $upd = $pdo->prepare('UPDATE shop_product_variants SET stock = stock - ?, updated_at = ? WHERE id = ? AND site_id = ? AND (stock = -1 OR stock >= ?)');
                            $upd->execute([$qty, Str::now(), $vid, $siteId, $qty]);
                            if ((int) $upd->rowCount() === 0) {
                                throw new HttpError('库存不足：' . $line['name'], 422, 'SHOP_STOCK_SHORT');
                            }
                        }
                    }
                    continue;
                }
                $st = (int) $p['stock'];
                if (!$isDigital && $st >= 0) {
                    if ((int) ($p['allow_backorder'] ?? 0) === 1) {
                        $pdo->prepare('UPDATE shop_products SET stock = stock - ?, updated_at = ? WHERE id = ? AND site_id = ?')
                            ->execute([$qty, Str::now(), $pid, $siteId]);
                    } else {
                        $upd = $pdo->prepare('UPDATE shop_products SET stock = stock - ?, updated_at = ? WHERE id = ? AND site_id = ? AND (stock = -1 OR stock >= ?)');
                        $upd->execute([$qty, Str::now(), $pid, $siteId, $qty]);
                        if ((int) $upd->rowCount() === 0) {
                            throw new HttpError('库存不足：' . $line['name'], 422, 'SHOP_STOCK_SHORT');
                        }
                    }
                }
            }

            // 订单号：SO + 站点序列
            $seqRow = Db::one('SELECT last_no FROM shop_seq WHERE site_id = ?', [$siteId]);
            $no = (int) ($seqRow['last_no'] ?? 0) + 1;
            if ($seqRow) {
                Db::q('UPDATE shop_seq SET last_no = ? WHERE site_id = ?', [$no, $siteId]);
            } else {
                Db::insert('shop_seq', ['site_id' => $siteId, 'last_no' => $no]);
            }
            $orderId = Str::ulid();
            $orderNo = 'SO' . $no;
            $gw = self::currentGateway($siteId);
            $gwStart = $gw->start($siteId, ['id' => $orderId, 'order_no' => $orderNo, 'total_cents' => $total, 'currency' => (string) $cart['currency']]);
            Db::insert('shop_orders', [
                'id' => $orderId,
                'site_id' => $siteId,
                'order_no' => $orderNo,
                'cart_id' => (string) $cart['id'],
                'buyer_name' => $name,
                'buyer_email' => $email,
                'buyer_phone' => $phone,
                'ship_address' => $addr,
                'ship_city' => $city,
                'ship_province' => $prov,
                'ship_country' => $country,
                'ship_postcode' => $post,
                'ship_note' => $note,
                'coupon_code' => $cv['ok'] ? (string) $cv['code'] : '',
                'gift_card_code' => $giftCode,
                'items_total_cents' => $itemsTotal,
                'discount_cents' => $discount,
                'shipping_cents' => $shipping,
                'tax_cents' => $tax,
                'total_cents' => $total,
                'status' => 'pending',
                'payment_json' => json_encode([
                    'gateway' => $gw->id(),
                    'gateway_name' => $gw->name(),
                    'type' => (string) ($gwStart['type'] ?? 'manual'),
                    'status' => (string) ($gwStart['type'] ?? 'manual') === 'redirect' ? 'redirect' : 'pending',
                    'message' => (string) ($gwStart['message'] ?? ''),
                    'url' => $gwStart['url'] ?? null,
                    'ref' => (string) ($gwStart['ref'] ?? ''),
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $oid = Str::ulid();
            foreach ($cart['lines'] as $line) {
                $linePid = (string) $line['product_id'];
                $lineP = self::get($siteId, $linePid);
                $lineDigital = $lineP !== null && (int) ($lineP['digital'] ?? 0) === 1;
                Db::insert('shop_order_items', [
                    'id' => $oid,
                    'order_id' => $orderId,
                    'site_id' => $siteId,
                    'product_id' => $linePid,
                    'variant_id' => (string) ($line['variant_id'] ?? ''),
                    'variant_label' => (string) ($line['variant_label'] ?? ''),
                    'product_name' => (string) $line['name'],
                    'sku' => (string) ($line['sku'] ?? ''),
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'qty' => (int) $line['qty'],
                    'line_total_cents' => (int) $line['line_total_cents'],
                    'attrs_json' => json_encode($line['attrs'] ?? [], JSON_UNESCAPED_UNICODE),
                    'download_token' => $lineDigital ? Str::rand(24) : '',
                ]);
                $oid = Str::ulid();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof HttpError) {
                throw $e;
            }
            throw new HttpError('下单失败：' . $e->getMessage(), 500, 'SHOP_CHECKOUT_FAILED');
        }

        // 核销优惠券 + 清车（车数据保留订单快照在 items）
        if ($cv['ok']) {
            self::redeemCoupon($siteId, (string) $cv['code']);
        }
        // 弃单挽回：下单成功 → 该车置 converted，并把买家邮箱落到车上（便于回溯/报表）
        $cartIdForRemind = (string) $cart['id'];
        if ($cartIdForRemind !== '' && $email !== '') {
            Db::q('UPDATE shop_carts SET buyer_email = ? WHERE id = ? AND site_id = ?', [$email, $cartIdForRemind, $siteId]);
        }
        if ($cartIdForRemind !== '') {
            self::setAbandonedStatus($siteId, $cartIdForRemind, 'converted');
        }
        self::clear($siteId);

        // S25a 核销礼品卡余额（下单成功后）
        if ($giftCents > 0 && $giftCardId !== '') {
            self::redeemGiftCard($siteId, $giftCardId, $giftCents);
        }
        // S25b 数字商品：为数字行发下载 token + 记录交付
        foreach (Db::all('SELECT id, download_token FROM shop_order_items WHERE order_id = ?', [$orderId]) as $oi) {
            if ((string) ($oi['download_token'] ?? '') !== '') {
                self::logDownload($siteId, (string) $oi['id'], $email, '');
            }
        }

        // 通知（手动收款：新订单通知）
        $orderNo2 = $orderNo;
        try {
            $orderCtx = [
                'order_no' => $orderNo2,
                'buyer' => $name,
                'buyer_email' => $email,
                'total_cents' => $total,
                'currency' => (string) $cart['currency'],
            ];
            $gates = ['shop_email' => (string) self::settings($siteId)['shop_email_enabled'] === '1'];
            if ((string) self::settings($siteId)['notify_on_order'] === '1') {
                Notifications::dispatch($siteId, 'shop.order.created', ['order' => $orderCtx], [], $gates);
            }
        } catch (Throwable) { /* 通知失败不阻断下单 */ }

        return self::order($siteId, $orderId);
    }

    public static function order(string $siteId, string $idOrNo): ?array
    {
        $row = Db::one('SELECT * FROM shop_orders WHERE site_id = ? AND ((id = ?) OR (order_no = ?)) AND deleted_at IS NULL', [$siteId, $idOrNo, $idOrNo]);
        if (!$row) {
            return null;
        }
        $row['items'] = Db::all('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY created_at ASC', [(string) $row['id']]);
        return $row;
    }

    public static function orders(string $siteId, string $status = '', int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT * FROM shop_orders WHERE site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($status !== '') {
            $sql .= ' AND status = ?';
            $args[] = $status;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;
        $rows = Db::all($sql, $args);
        foreach ($rows as $i => $r) {
            $rows[$i]['items_count'] = (int) Db::val('SELECT COUNT(*) FROM shop_order_items WHERE order_id = ?', [(string) $r['id']]);
        }
        return $rows;
    }

    /** 订单状态机：pending→paid→shipped→(refunded)；cancelled 仅可从 pending。返回新状态。 */
    public static function setOrderStatus(string $siteId, string $id, string $to, string $ref = ''): array
    {
        $row = self::order($siteId, $id);
        if (!$row) {
            throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        $from = (string) $row['status'];
        $allowed = [
            'pending' => ['paid', 'cancelled'],
            'paid' => ['shipped', 'refunded'],
            'shipped' => ['refunded'],
            'cancelled' => [],
            'refunded' => [],
        ];
        if (!in_array($to, $allowed[$from] ?? [], true)) {
            throw new HttpError("订单状态 {$from} 不能流转到 {$to}", 422, 'SHOP_ORDER_STATUS_INVALID');
        }
        Db::q('UPDATE shop_orders SET status = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$to, Str::now(), $id, $siteId]);
        if ($to === 'shipped' && $ref !== '') {
            Db::q('UPDATE shop_orders SET tracking_no = ? WHERE id = ? AND site_id = ?', [mb_substr($ref, 0, 64), $id, $siteId]);
        }
        if ($to === 'paid' && $ref !== '') {
            $pj = json_decode((string) $row['payment_json'], true) ?: [];
            $pj['ref'] = $ref;
            Db::q('UPDATE shop_orders SET payment_json = ? WHERE id = ? AND site_id = ?', [json_encode($pj, JSON_UNESCAPED_UNICODE), $id, $siteId]);
        }
        // 取消：库存回补
        if ($to === 'cancelled') {
            foreach ($row['items'] as $it) {
                $vid = (string) ($it['variant_id'] ?? '');
                if ($vid !== '') {
                    Db::q('UPDATE shop_product_variants SET stock = CASE WHEN stock = -1 THEN -1 ELSE stock + ? END WHERE id = ? AND site_id = ?',
                        [(int) $it['qty'], $vid, $siteId]);
                } elseif ((string) $it['product_id'] !== '') {
                    Db::q('UPDATE shop_products SET stock = CASE WHEN stock = -1 THEN -1 ELSE stock + ? END WHERE id = ? AND site_id = ?',
                        [(int) $it['qty'], (string) $it['product_id'], $siteId]);
                }
            }
        }
        // 通知
        $email = (string) ($row['buyer_email'] ?? '');
        $gates = ['shop_email' => (string) self::settings($siteId)['shop_email_enabled'] === '1'];
        try {
            if ($to === 'paid') {
                Notifications::dispatch($siteId, 'shop.order.paid', ['order' => ['order_no' => (string) $row['order_no'], 'buyer_email' => $email]], [], $gates);
            } elseif ($to === 'shipped') {
                Notifications::dispatch($siteId, 'shop.order.shipped', ['order' => ['order_no' => (string) $row['order_no'], 'tracking' => $ref, 'buyer_email' => $email, 'total_cents' => (int) ($row['total_cents'] ?? 0), 'currency' => (string) (self::settings($siteId)['currency'] ?? '')]], [], $gates);
            }
        } catch (Throwable) { /* 通知失败不阻断 */ }
        return self::order($siteId, $id);
    }

    /* ---------------- 销售报表 ---------------- */

    /**
     * 销售报表（纯读，不影响下单）。
     * @param string $range  '7d' | '30d' | '90d' | 'all'
     * @param string $groupBy 'day' | 'week' | 'month'（趋势聚合粒度）
     * @return array{
     *   kpi:array{revenue_cents:int,orders:int,avg_cents:int,refunded_cents:int,discount_cents:int},
     *   status_breakdown:array<string,int>,
     *   gateway_breakdown:array<string,int>,
     *   top_products:array<int,array{product_id:string,name:string,qty:int,revenue_cents:int}>,
     *   trend:array<int,array{key:string,label:string,orders:int,revenue_cents:int}>,
     *   currency:string
     * }
     */
    public static function salesReport(string $siteId, string $range = '30d', string $groupBy = 'day'): array
    {
        $from = self::rangeFrom($range);
        $where = 'site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($from !== null) {
            $where .= ' AND created_at >= ?';
            $args[] = $from;
        }
        $kpiSql = "SELECT COUNT(*) AS orders,
                COALESCE(SUM(CASE WHEN status IN ('paid','shipped','refunded') THEN total_cents ELSE 0 END),0) AS revenue,
                COALESCE(SUM(refunded_cents),0) AS refunded,
                COALESCE(SUM(discount_cents),0) AS discount
                FROM shop_orders WHERE {$where}";
        $k = (array) Db::one($kpiSql, $args);
        $orders = (int) ($k['orders'] ?? 0);
        $revenue = (int) ($k['revenue'] ?? 0);
        $avg = $orders > 0 ? intdiv($revenue, $orders) : 0;

        // 状态拆分
        $statusBreakdown = [];
        foreach (Db::all("SELECT status, COUNT(*) AS c FROM shop_orders WHERE {$where} GROUP BY status", $args) as $r) {
            $statusBreakdown[(string) $r['status']] = (int) $r['c'];
        }

        // 支付网关拆分（从 payment_json 提取 gateway_name）
        $gatewayBreakdown = [];
        foreach (Db::all("SELECT payment_json, COUNT(*) AS c FROM shop_orders WHERE {$where} GROUP BY payment_json", $args) as $r) {
            $pj = json_decode((string) $r['payment_json'], true) ?: [];
            $key = (string) ($pj['gateway_name'] ?? '未选择');
            $gatewayBreakdown[$key] = ($gatewayBreakdown[$key] ?? 0) + (int) $r['c'];
        }

        // 商品排行（销量/销售额 Top 10）
        $topSql = "SELECT i.product_id, i.product_name, SUM(i.qty) AS qty, SUM(i.line_total_cents) AS rev
                   FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id
                   WHERE {$where} AND i.product_id <> '' GROUP BY i.product_id ORDER BY rev DESC LIMIT 10";
        $topArgs = $args;
        if ($from !== null) {
            $topSql = "SELECT i.product_id, i.product_name, SUM(i.qty) AS qty, SUM(i.line_total_cents) AS rev
                       FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id
                       WHERE o.site_id = ? AND o.deleted_at IS NULL AND o.created_at >= ? AND i.product_id <> ''
                       GROUP BY i.product_id ORDER BY rev DESC LIMIT 10";
            $topArgs = [$siteId, $from];
        } else {
            $topSql = "SELECT i.product_id, i.product_name, SUM(i.qty) AS qty, SUM(i.line_total_cents) AS rev
                       FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id
                       WHERE o.site_id = ? AND o.deleted_at IS NULL AND i.product_id <> ''
                       GROUP BY i.product_id ORDER BY rev DESC LIMIT 10";
            $topArgs = [$siteId];
        }
        $topProducts = [];
        foreach (Db::all($topSql, $topArgs) as $r) {
            $topProducts[] = [
                'product_id' => (string) $r['product_id'],
                'name' => (string) ($r['product_name'] ?? ''),
                'qty' => (int) $r['qty'],
                'revenue_cents' => (int) $r['rev'],
            ];
        }

        // 趋势（按 groupBy 聚合）
        $trend = self::salesTrend($siteId, $range, $groupBy);

        return [
            'kpi' => [
                'revenue_cents' => $revenue,
                'orders' => $orders,
                'avg_cents' => $avg,
                'refunded_cents' => (int) ($k['refunded'] ?? 0),
                'discount_cents' => (int) ($k['discount'] ?? 0),
            ],
            'status_breakdown' => $statusBreakdown,
            'gateway_breakdown' => $gatewayBreakdown,
            'top_products' => $topProducts,
            'trend' => $trend,
            'currency' => (string) (self::settings($siteId)['currency'] ?? 'CNY'),
        ];
    }

    /** @return string|null 起始 ISO8601；'all' 返回 null */
    private static function rangeFrom(string $range): ?string
    {
        $days = match ($range) {
            '7d' => 7,
            '90d' => 90,
            'all' => null,
            default => 30,
        };
        if ($days === null) {
            return null;
        }
        $from = new DateTime('today -' . $days . ' days', new DateTimeZone('UTC'));
        return $from->format('Y-m-d H:i:s');
    }

    /** @return array<int,array{key:string,label:string,orders:int,revenue_cents:int}> */
    private static function salesTrend(string $siteId, string $range, string $groupBy): array
    {
        $from = self::rangeFrom($range);
        $where = 'site_id = ? AND deleted_at IS NULL AND status IN (\'paid\',\'shipped\',\'refunded\')';
        $args = [$siteId];
        if ($from !== null) {
            $where .= ' AND created_at >= ?';
            $args[] = $from;
        }
        $bucket = match ($groupBy) {
            'week' => "strftime('%Y-W%W', created_at)",
            'month' => "strftime('%Y-%m', created_at)",
            default => "strftime('%Y-%m-%d', created_at)",
        };
        $rows = Db::all("SELECT {$bucket} AS bucket, COUNT(*) AS orders, SUM(total_cents) AS rev FROM shop_orders WHERE {$where} GROUP BY bucket ORDER BY bucket", $args);
        $out = [];
        foreach ($rows as $r) {
            $key = (string) ($r['bucket'] ?? '');
            $out[] = [
                'key' => $key,
                'label' => self::bucketLabel($key, $groupBy),
                'orders' => (int) $r['orders'],
                'revenue_cents' => (int) $r['rev'],
            ];
        }
        return $out;
    }

    private static function bucketLabel(string $key, string $groupBy): string
    {
        return match ($groupBy) {
            'week' => '第 ' . substr($key, -2, 2) . ' 周',
            'month' => $key,
            default => $key,
        };
    }

    /** @return array<int,string[]> CSV 行（含表头） */
    public static function salesReportCsv(string $siteId, string $range = '30d'): array
    {
        $rep = self::salesReport($siteId, $range, 'day');
        $rows = [['销售报表', '站点', '货币', '区间', '销售额(分)', '订单数', '客单价(分)', '退款额(分)', '折扣额(分)']];
        $rows[] = ['汇总', $siteId, $rep['currency'], $range, (string) $rep['kpi']['revenue_cents'], (string) $rep['kpi']['orders'], (string) $rep['kpi']['avg_cents'], (string) $rep['kpi']['refunded_cents'], (string) $rep['kpi']['discount_cents']];
        foreach ($rep['trend'] as $t) {
            $rows[] = ['趋势', $t['key'], $t['label'], 'day', (string) $t['revenue_cents'], (string) $t['orders'], '', '', ''];
        }
        $head = ['商品排行', 'product_id', '名称', '销量', '销售额(分)'];
        $rows[] = $head;
        foreach ($rep['top_products'] as $p) {
            $rows[] = ['top', (string) $p['product_id'], $p['name'], (string) $p['qty'], (string) $p['revenue_cents']];
        }
        // 订单明细
        $rows[] = ['订单明细', 'order_no', '状态', '总额(分)', '商品额(分)', '运费(分)', '税(分)', '折扣(分)', '退款(分)', '买家', '创建于'];
        $orders = self::orders($siteId, '', 200);
        foreach ($orders as $o) {
            $rows[] = [
                'order',
                (string) $o['order_no'],
                (string) $o['status'],
                (string) $o['total_cents'],
                (string) $o['items_total_cents'],
                (string) $o['shipping_cents'],
                (string) ($o['tax_cents'] ?? 0),
                (string) $o['discount_cents'],
                (string) ($o['refunded_cents'] ?? 0),
                (string) $o['buyer_name'],
                (string) $o['created_at'],
            ];
        }
        return $rows;
    }

    /* ---------------- 退款 ---------------- */

    /** 订单退款记录（倒序） */
    public static function refunds(string $siteId, string $orderId): array
    {
        return Db::all('SELECT * FROM shop_order_refunds WHERE site_id = ? AND order_id = ? ORDER BY created_at DESC', [$siteId, $orderId]);
    }

    /** 创建退款：仅 paid/shipped 可退；金额 ≤ 剩余可退；可选回补库存；全额退完自动置 refunded */
    public static function createRefund(string $siteId, string $orderId, int $amountCents, string $reason = '', bool $restock = false, string $createdBy = ''): array
    {
        $order = self::order($siteId, $orderId);
        if (!$order) {
            throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        $status = (string) $order['status'];
        if (!in_array($status, ['paid', 'shipped'], true)) {
            throw new HttpError('仅已付款/已发货订单可退款', 422, 'SHOP_REFUND_STATUS_INVALID');
        }
        if ($amountCents <= 0) {
            throw new HttpError('退款金额必须大于 0', 422, 'SHOP_REFUND_AMOUNT_INVALID');
        }
        $refunded = (int) ($order['refunded_cents'] ?? 0);
        $remaining = (int) $order['total_cents'] - $refunded;
        if ($amountCents > $remaining) {
            throw new HttpError('退款金额超过可退金额', 422, 'SHOP_REFUND_AMOUNT_EXCEEDED');
        }
        $id = Str::ulid();
        $now = Str::now();
        // 网关退款：在线网关且有支付事务号 → 调 provider 退款，gateway_ref 落退款记录
        $pj = json_decode((string) ($order['payment_json'] ?? ''), true) ?: [];
        $gwId = (string) ($pj['gateway'] ?? '');
        $gwRef = (string) ($pj['ref'] ?? '');
        $gatewayRefId = '';
        $gatewayErr = '';
        if ($gwId !== '' && $gwRef !== '' && in_array($gwId, ['stripe', 'paypal'], true)) {
            $gw = self::gateway($siteId, $gwId);
            if ($gw !== null) {
                // 网关 refund() 读 $order['ref']（标量），传入解码后的 ref + 订单上下文
                $gwOrder = $order + ['ref' => $gwRef];
                $r = $gw->refund($siteId, $gwOrder, $amountCents, $reason);
                if (!empty($r['ok'])) {
                    $gatewayRefId = (string) ($r['gateway_ref'] ?? '');
                } else {
                    $gatewayErr = (string) ($r['error'] ?? '网关退款失败');
                }
            }
        }
        Db::insert('shop_order_refunds', [
            'id' => $id,
            'site_id' => $siteId,
            'order_id' => $orderId,
            'order_no' => (string) $order['order_no'],
            'amount_cents' => $amountCents,
            'reason' => mb_substr(trim($reason), 0, 200),
            'restock' => $restock ? 1 : 0,
            'created_by' => mb_substr($createdBy, 0, 100),
            'gateway_ref' => $gatewayRefId,
            'created_at' => $now,
        ]);
        if ($gatewayErr !== '') {
            Db::q('UPDATE shop_order_refunds SET reason = ? WHERE id = ?', ['[网关退款失败：' . mb_substr($gatewayErr, 0, 120) . '] ' . mb_substr(trim($reason), 0, 80), $id]);
        }
        $newRefunded = $refunded + $amountCents;
        Db::q('UPDATE shop_orders SET refunded_cents = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$newRefunded, $now, $orderId, $siteId]);
        if ($restock) {
            foreach ((array) $order['items'] as $it) {
                $vid = (string) ($it['variant_id'] ?? '');
                if ($vid !== '') {
                    Db::q('UPDATE shop_product_variants SET stock = CASE WHEN stock = -1 THEN -1 ELSE stock + ? END WHERE id = ? AND site_id = ?',
                        [(int) $it['qty'], $vid, $siteId]);
                } elseif ((string) $it['product_id'] !== '') {
                    Db::q('UPDATE shop_products SET stock = CASE WHEN stock = -1 THEN -1 ELSE stock + ? END WHERE id = ? AND site_id = ?',
                        [(int) $it['qty'], (string) $it['product_id'], $siteId]);
                }
            }
        }
        if ($newRefunded >= (int) $order['total_cents']) {
            Db::q('UPDATE shop_orders SET status = ?, updated_at = ? WHERE id = ? AND site_id = ?', ['refunded', $now, $orderId, $siteId]);
        }
        try {
            $gates = ['shop_email' => (string) self::settings($siteId)['shop_email_enabled'] === '1'];
            Notifications::dispatch($siteId, 'shop.order.refunded', [
                'order' => [
                    'order_no' => (string) $order['order_no'],
                    'buyer_email' => (string) ($order['buyer_email'] ?? ''),
                    'refund_cents' => $amountCents,
                    'reason' => mb_substr(trim($reason), 0, 200),
                    'currency' => (string) (self::settings($siteId)['currency'] ?? ''),
                ],
            ], [], $gates);
        } catch (Throwable) { /* 通知失败不阻断退款 */ }
        return (array) Db::one('SELECT * FROM shop_order_refunds WHERE id = ?', [$id]);
    }

    /* ---------------- 订单备注 / 时间线 / 编辑 ---------------- */

    /** 订单备注（时间线，倒序） */
    public static function orderNotes(string $siteId, string $orderId): array
    {
        return Db::all('SELECT * FROM shop_order_notes WHERE site_id = ? AND order_id = ? ORDER BY created_at DESC', [$siteId, $orderId]);
    }

    /** 添加订单备注（时间线） */
    public static function addOrderNote(string $siteId, string $orderId, string $note, string $createdBy = ''): array
    {
        $order = self::order($siteId, $orderId);
        if (!$order) {
            throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        $note = mb_substr(trim($note), 0, 500);
        if ($note === '') {
            throw new HttpError('备注不能为空', 422, 'SHOP_NOTE_EMPTY');
        }
        $id = Str::ulid();
        Db::insert('shop_order_notes', [
            'id' => $id,
            'site_id' => $siteId,
            'order_id' => (string) $order['id'],
            'order_no' => (string) $order['order_no'],
            'note' => $note,
            'created_by' => mb_substr($createdBy, 0, 100),
            'created_at' => Str::now(),
        ]);
        return (array) Db::one('SELECT * FROM shop_order_notes WHERE id = ?', [$id]);
    }

    /** 修改订单收件信息（后台编辑） */
    public static function updateOrderShipping(string $siteId, string $orderId, array $in): array
    {
        $order = self::order($siteId, $orderId);
        if (!$order) {
            throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        $patch = [];
        foreach (['buyer_name', 'buyer_email', 'buyer_phone', 'ship_city', 'ship_province', 'ship_country', 'ship_postcode', 'ship_address', 'ship_note'] as $k) {
            if (array_key_exists($k, $in)) {
                $patch[$k] = mb_substr(trim((string) $in[$k]), 0, 200);
            }
        }
        if ($patch !== []) {
            $patch['updated_at'] = Str::now();
            Db::update('shop_orders', $patch, 'id = :id AND site_id = :site_id', ['id' => (string) $order['id'], 'site_id' => $siteId]);
        }
        return self::order($siteId, (string) $order['id']);
    }

    /* ---------------- 库存调整 / 流水 / 低库存 ---------------- */

    /** 调整库存（商品或变体），写流水；返回 log / stock_after / target */
    public static function adjustStock(string $siteId, string $productId, int $delta, string $reason = '', string $createdBy = '', string $variantId = ''): array
    {
        if ($delta === 0) {
            throw new HttpError('库存变动量不能为 0', 422, 'SHOP_STOCK_DELTA_INVALID');
        }
        $now = Str::now();
        if ($variantId !== '') {
            $v = self::variant($siteId, $variantId);
            if (!$v || (string) $v['product_id'] !== $productId) {
                throw new HttpError('变体不存在', 404, 'SHOP_VARIANT_NOT_FOUND');
            }
            $base = (int) $v['stock'] < 0 ? 0 : (int) $v['stock'];
            $after = $base + $delta;
            Db::q('UPDATE shop_product_variants SET stock = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$after, $now, $variantId, $siteId]);
            $target = 'variant:' . $variantId;
        } else {
            $p = self::get($siteId, $productId);
            if (!$p) {
                throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
            }
            $base = (int) $p['stock'] < 0 ? 0 : (int) $p['stock'];
            $after = $base + $delta;
            Db::q('UPDATE shop_products SET stock = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$after, $now, $productId, $siteId]);
            $target = 'product';
        }
        $id = Str::ulid();
        Db::insert('shop_inventory_logs', [
            'id' => $id,
            'site_id' => $siteId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'delta' => $delta,
            'stock_after' => $after,
            'reason' => mb_substr(trim($reason), 0, 200),
            'created_by' => mb_substr($createdBy, 0, 100),
            'created_at' => $now,
        ]);
        return [
            'log' => (array) Db::one('SELECT * FROM shop_inventory_logs WHERE id = ?', [$id]),
            'stock_after' => $after,
            'target' => $target,
        ];
    }

    /** 库存调整流水（倒序） */
    public static function inventoryLogs(string $siteId, string $productId): array
    {
        return Db::all('SELECT * FROM shop_inventory_logs WHERE site_id = ? AND product_id = ? ORDER BY created_at DESC', [$siteId, $productId]);
    }

    /** 低库存商品（阈值 > 0 且 0 <= stock <= 阈值） */
    public static function lowStockProducts(string $siteId): array
    {
        return Db::all(
            'SELECT * FROM shop_products WHERE site_id = ? AND deleted_at IS NULL AND low_stock_threshold > 0 AND stock >= 0 AND stock <= low_stock_threshold ORDER BY stock ASC',
            [$siteId]
        );
    }

    /** 订单分页查询（状态/关键词），返回 items/total/page/pages */
    public static function ordersPage(string $siteId, string $status = '', string $q = '', int $page = 1, int $perPage = 20): array
    {
        $where = 'site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($status !== '' && in_array($status, ['pending', 'paid', 'shipped', 'cancelled', 'refunded'], true)) {
            $where .= ' AND status = ?';
            $args[] = $status;
        }
        $q = trim($q);
        if ($q !== '') {
            $where .= ' AND (order_no LIKE ? OR buyer_name LIKE ? OR buyer_email LIKE ?)';
            $like = '%' . $q . '%';
            $args = array_merge($args, [$like, $like, $like]);
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM shop_orders WHERE {$where}", $args);
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $rows = Db::all("SELECT * FROM shop_orders WHERE {$where} ORDER BY created_at DESC LIMIT {$perPage} OFFSET {$offset}", $args);
        return ['items' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /* ---------------- 前台渲染（模板标签拆分 5/6） ---------------- */

    /** 分类导航 HTML（[[shop:categories]] 用） */
    public static function categoriesHtml(array $site, array $args = []): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $tree = self::categoryFlat($siteId, true);
        if ($tree === []) {
            return '';
        }
        $html = '<ul class="shop-categories" style="list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:8px">';
        foreach ($tree as $c) {
            $depth = (int) ($c['depth'] ?? 0);
            $style = $depth > 0 ? ' style="margin-left:' . ($depth * 14) . 'px"' : '';
            $html .= '<li class="shop-category-link"' . $style . '>'
                . '<a href="/shop/category/' . rawurlencode((string) $c['slug']) . '">' . Str::h((string) $c['name']) . '</a></li>';
        }
        return $html . '</ul>';
    }

    /** 分类页 HTML（/shop/category/{slug}）：分类名 + 描述 + 该分类（含子分类）商品 */
    public static function categoryPageHtml(array $site, string $slug, array $args = []): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $cat = self::categoryBySlug($siteId, $slug, true);
        if (!$cat) {
            return '<p style="color:#6b7280">分类不存在或已停用。</p>';
        }
        $desc = (string) ($cat['description'] ?? '') !== ''
            ? '<p style="color:#6b7280;font-size:14px;margin:0 0 12px">' . Str::h((string) $cat['description']) . '</p>'
            : '';
        $listArgs = ['list' => 50, 'category' => (string) $cat['id']];
        if (array_key_exists('locale', $args)) {
            $listArgs['locale'] = $args['locale'];
        }
        return '<section class="shop-category" style="max-width:960px;margin:0 auto">'
            . '<h1 style="font-size:22px;margin:0 0 4px">' . Str::h((string) $cat['name']) . '</h1>'
            . $desc
            . self::productsListHtml($site, $listArgs)
            . '</section>';
    }

    /** 商品列表 HTML（[[shop:products list=8]] 用）。$args 支持 list / as / class / locale。 */
    public static function productsListHtml(array $site, array $args = []): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $locale = strtolower(trim((string) ($args['locale'] ?? '')));
        $apply = static function (array $p) use ($siteId, $locale, $site): array {
            return $locale !== '' ? self::localizedProduct($siteId, $p, $locale) : $p;
        };
        $limit = isset($args['list']) ? max(1, min(50, (int) $args['list'])) : 8;
        $catArg = trim((string) ($args['category'] ?? ''));
        $cat = $catArg !== '' ? self::category($siteId, $catArg) : null;
        $filters = [
            'tag' => trim((string) ($args['tag'] ?? '')),
            'vendor' => trim((string) ($args['vendor'] ?? '')),
            'type' => trim((string) ($args['type'] ?? '')),
            'q' => trim((string) ($args['q'] ?? '')),
            'sort' => trim((string) ($args['sort'] ?? '')),
        ];
        $minCents = null;
        $maxCents = null;
        if (isset($args['min_price_cents']) && is_numeric($args['min_price_cents'])) {
            $minCents = (int) $args['min_price_cents'];
        } elseif (isset($args['min']) && is_numeric($args['min'])) {
            $minCents = self::yuanToCents((string) $args['min']);
        }
        if (isset($args['max_price_cents']) && is_numeric($args['max_price_cents'])) {
            $maxCents = (int) $args['max_price_cents'];
        } elseif (isset($args['max']) && is_numeric($args['max'])) {
            $maxCents = self::yuanToCents((string) $args['max']);
        }
        if ($minCents !== null) {
            $filters['min_price_cents'] = $minCents;
        }
        if ($maxCents !== null) {
            $filters['max_price_cents'] = $maxCents;
        }
        $items = array_slice(self::list($siteId, false, true, $cat !== null ? (string) $cat['id'] : '', $filters), 0, $limit);
        $items = array_map($apply, $items);
        $controls = '';
        if (!empty($args['controls'])) {
            $hidden = '';
            if ($cat !== null) {
                $hidden .= '<input type="hidden" name="category" value="' . Str::h((string) $cat['slug']) . '">';
            }
            foreach (['tag', 'vendor', 'type'] as $fk) {
                if ($filters[$fk] !== '') {
                    $hidden .= '<input type="hidden" name="' . $fk . '" value="' . Str::h($filters[$fk]) . '">';
                }
            }
            $sortOpts = ['default' => '默认排序', 'newest' => '最新', 'price_asc' => '价格从低到高', 'price_desc' => '价格从高到低', 'name' => '名称'];
            $sortSel = '';
            foreach ($sortOpts as $sv => $sl) {
                $sortSel .= '<option value="' . $sv . '"' . (($filters['sort'] === $sv || ($sv === 'default' && $filters['sort'] === '')) ? ' selected' : '') . '>' . Str::h($sl) . '</option>';
            }
            $controls = '<form method="get" action="/shop" class="shop-controls" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">'
                . $hidden
                . '<input type="text" name="q" value="' . Str::h($filters['q']) . '" placeholder="搜索商品" style="min-width:180px">'
                . '<input type="number" name="min" value="' . ($minCents !== null ? number_format($minCents / 100, 2, '.', '') : '') . '" min="0" step="0.01" placeholder="最低价" style="width:100px">'
                . '<input type="number" name="max" value="' . ($maxCents !== null ? number_format($maxCents / 100, 2, '.', '') : '') . '" min="0" step="0.01" placeholder="最高价" style="width:100px">'
                . '<select name="sort">' . $sortSel . '</select>'
                . '<button type="submit" class="btn">筛选</button>'
                . '</form>';
        }
        if ($items === []) {
            return $controls . ($cat !== null ? '<p style="color:#6b7280">该分类下暂无商品。</p>' : '');
        }
        $catMap = [];
        foreach (self::categories($siteId, false) as $c) {
            $catMap[(string) $c['id']] = $c;
        }
        $html = '<ul class="shop-products" style="list-style:none;margin:0;padding:0;display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(220px,1fr))">';
        foreach ($items as $p) {
            $attrs = json_decode((string) ($p['attrs_json'] ?? '{}'), true) ?: [];
            $attrHtml = '';
            if ($attrs !== []) {
                $pairs = [];
                foreach ($attrs as $k => $v) {
                    $pairs[] = Str::h((string) $k) . '=' . Str::h((string) $v);
                }
                $attrHtml = '<div class="shop-product__attrs" style="font-size:12px;color:#6b7280;margin-top:4px">' . implode(' · ', $pairs) . '</div>';
            }
            $imgs = self::images($p);
            $imgHtml = '';
            if ($imgs !== []) {
                $main = $imgs[0];
                $imgHtml = '<div class="shop-product__img" style="aspect-ratio:4/3;overflow:hidden;border-radius:8px;background:#f3f4f6;margin-bottom:10px">'
                    . '<img src="/media/' . rawurlencode($main['id']) . '" alt="' . Str::h($main['alt'] !== '' ? $main['alt'] : (string) $p['name']) . '" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block">'
                    . '</div>';
            }
            $catLink = '';
            $pc = $catMap[(string) ($p['category_id'] ?? '')] ?? null;
            if ($pc !== null) {
                $catLink = '<div class="shop-product__cat" style="font-size:12px;color:#6b7280;margin-top:4px">'
                    . '<a href="/shop/category/' . rawurlencode((string) $pc['slug']) . '" style="color:inherit">' . Str::h((string) $pc['name']) . '</a></div>';
            }
            $metaParts = [];
            if ((string) ($p['vendor'] ?? '') !== '') {
                $metaParts[] = Str::h((string) $p['vendor']);
            }
            if ((string) ($p['product_type'] ?? '') !== '') {
                $metaParts[] = Str::h((string) $p['product_type']);
            }
            $pTags = self::tags($p);
            if ($pTags !== []) {
                $metaParts[] = '#' . implode(' #', array_map(static fn(string $t): string => Str::h($t), $pTags));
            }
            $metaHtml = $metaParts !== []
                ? '<div class="shop-product__meta" style="font-size:12px;color:#6b7280;margin-top:4px">' . implode(' · ', $metaParts) . '</div>'
                : '';
            $html .= '<li class="shop-product" style="border:1px solid #e5e7eb;border-radius:12px;padding:14px">'
                . '<a href="/shop/' . rawurlencode((string) $p['slug']) . '" style="text-decoration:none;color:inherit;display:block">'
                . $imgHtml
                . '<h3 style="margin:0 0 4px;font-size:15px">' . Str::h((string) $p['name']) . '</h3>'
                . ($p['summary'] !== '' ? '<p style="margin:0 0 8px;font-size:13px;color:#6b7280">' . Str::h((string) $p['summary']) . '</p>' : '')
                . $attrHtml
                . $catLink
                . $metaHtml
                . '<div style="font-weight:600;margin-top:6px">' . Str::h(self::priceFromLabel($p)) . '</div>'
                . '</a></li>';
        }
        $html .= '</ul>';
        return $controls . $html;
    }

    /** 商品详情 HTML（[[shop:product <slug>]] 用），含加购按钮。$args 支持 locale。 */
    public static function productDetailHtml(array $site, string $slug, array $args = []): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $locale = strtolower(trim((string) ($args['locale'] ?? '')));
        $p = self::bySlug($siteId, $slug, true);
        if (!$p) {
            return '<p style="color:#6b7280">商品不存在或已下架。</p>';
        }
        if ($locale !== '') {
            $p = self::localizedProduct($siteId, $p, $locale);
        }
        $attrs = json_decode((string) ($p['attrs_json'] ?? '{}'), true) ?: [];
        $attrHtml = '';
        if ($attrs !== []) {
            $pairs = [];
            foreach ($attrs as $k => $v) {
                $pairs[] = '<span>' . Str::h((string) $k) . '：' . Str::h((string) $v) . '</span>';
            }
            $attrHtml = '<div class="shop-product__attrs" style="font-size:13px;color:#6b7280;margin:8px 0">' . implode(' · ', $pairs) . '</div>';
        }
        $body = Render::sanitizeHtml((string) $p['body_html']);
        $stock = (int) $p['stock'];
        $stockHtml = $stock === 0 ? '<div style="color:#dc2626;font-size:13px;margin:6px 0">库存不足</div>'
            : ($stock > 0 ? '<div style="color:#6b7280;font-size:12px;margin:6px 0">库存 ' . $stock . '</div>' : '');
        $imgs = self::images($p);
        $pc = self::category($siteId, (string) ($p['category_id'] ?? ''));
        $catHtml = $pc !== null
            ? '<div class="shop-product__cat" style="font-size:13px;margin:4px 0"><a href="/shop/category/' . rawurlencode((string) $pc['slug']) . '">' . Str::h((string) $pc['name']) . '</a></div>'
            : '';
        $metaParts = [];
        if ((string) ($p['vendor'] ?? '') !== '') {
            $metaParts[] = Str::h((string) $p['vendor']);
        }
        if ((string) ($p['product_type'] ?? '') !== '') {
            $metaParts[] = Str::h((string) $p['product_type']);
        }
        $pTags = self::tags($p);
        if ($pTags !== []) {
            $metaParts[] = '#' . implode(' #', array_map(static fn(string $t): string => Str::h($t), $pTags));
        }
        $metaHtml = $metaParts !== []
            ? '<div class="shop-product__meta" style="font-size:13px;color:#6b7280;margin:4px 0">' . implode(' · ', $metaParts) . '</div>'
            : '';
        $optionsDef = self::options($p);
        $variants = $optionsDef !== [] ? self::variants($siteId, (string) $p['id'], true) : [];
        $optHtml = '';
        if ($optionsDef !== [] && $variants !== []) {
            $optHtml = '<div class="shop-product__options" style="display:grid;gap:8px;margin:10px 0">';
            foreach ($optionsDef as $o) {
                $oname = (string) $o['name'];
                $optHtml .= '<label style="font-size:13px">' . Str::h($oname)
                    . '<select name="option[' . Str::h($oname) . ']" style="width:100%;margin-top:4px">';
                foreach ($o['values'] as $val) {
                    $optHtml .= '<option value="' . Str::h((string) $val) . '">' . Str::h((string) $val) . '</option>';
                }
                $optHtml .= '</select></label>';
            }
            $optHtml .= '</div>';
        }
        $galleryHtml = '';
        if ($imgs !== []) {
            $main = $imgs[0];
            $thumbs = '';
            if (count($imgs) > 1) {
                $thumbs = '<div class="shop-gallery__thumbs" style="display:flex;gap:8px;margin-top:8px;overflow-x:auto">';
                foreach ($imgs as $im) {
                    $thumbs .= '<a href="/media/' . rawurlencode($im['id']) . '" target="_blank" rel="noopener" style="flex:0 0 auto">'
                        . '<img src="/media/' . rawurlencode($im['id']) . '" alt="' . Str::h($im['alt'] !== '' ? $im['alt'] : (string) $p['name']) . '" loading="lazy" style="width:64px;height:64px;object-fit:cover;border-radius:6px;border:1px solid #e5e7eb;display:block">'
                        . '</a>';
                }
                $thumbs .= '</div>';
            }
            $galleryHtml = '<div class="shop-gallery" style="margin:10px 0">'
                . '<img src="/media/' . rawurlencode($main['id']) . '" alt="' . Str::h($main['alt'] !== '' ? $main['alt'] : (string) $p['name']) . '" style="max-width:100%;border-radius:10px;display:block">'
                . $thumbs
                . '</div>';
        }
        return '<section class="shop-product-detail" style="max-width:680px;margin:0 auto">'
            . $galleryHtml
            . '<h1 style="font-size:22px;margin:0 0 6px">' . Str::h((string) $p['name']) . '</h1>'
            . $catHtml
            . $metaHtml
            . ($p['sku'] !== '' ? '<div class="mono" style="font-size:12px;color:#6b7280">SKU ' . Str::h((string) $p['sku']) . '</div>' : '')
            . '<div style="font-size:20px;font-weight:700;margin:10px 0">' . Str::h(self::priceFromLabel($p)) . '</div>'
            . $stockHtml
            . $attrHtml
            . '<form method="post" action="/shop/cart/add" style="display:flex;gap:10px;margin:14px 0;flex-wrap:wrap;align-items:flex-end">'
            . '<input type="hidden" name="shop_cart_add" value="1">'
            . '<input type="hidden" name="slug" value="' . Str::h((string) $p['slug']) . '">'
            . $optHtml
            . '<label style="display:flex;align-items:center;gap:6px;font-size:14px">数量 <input type="number" name="qty" value="1" min="1" max="99" style="width:70px"></label>'
            . '<button type="submit" class="btn btn-primary" style="border:0;cursor:pointer">加入购物车</button>'
            . '</form>'
            . '<form method="post" action="/wishlist" style="display:flex;gap:10px;align-items:center;margin:0 0 6px">'
            . '<input type="hidden" name="shop_wishlist_add" value="1">'
            . '<input type="hidden" name="slug" value="' . Str::h((string) $p['slug']) . '">'
            . '<button type="submit" class="btn btn-sm" style="border:0;cursor:pointer;color:#2563eb">＋ 加入心愿单</button>'
            . '<a href="/wishlist" style="font-size:13px;color:#6b7280">我的心愿单</a>'
            . '</form>'
            . ($body !== '' ? '<div class="shop-product__body" style="margin-top:16px">' . $body . '</div>' : '')
            . '<p style="margin-top:18px"><a href="/cart">查看购物车</a> · <a href="/shop">全部商品</a></p>'
            . self::reviewSectionHtml($siteId, $p)
            . self::relatedHtml($site, (string) $p['slug'], ['list' => 4])
            . '</section>';
    }

    /** 购物车页 HTML（[[shop:cart]] / /cart 页） */
    public static function cartHtml(array $site): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $cart = self::cartOf($siteId);
        if ($cart['count'] === 0) {
            return '<div class="shop-cart" style="max-width:640px;margin:0 auto"><h1 style="font-size:20px">购物车</h1>'
                . '<p style="color:#6b7280">购物车是空的。<a href="/shop">去逛逛</a></p></div>';
        }
        $rows = '';
        foreach ($cart['lines'] as $line) {
            $vlabel = (string) ($line['variant_label'] ?? '');
            $rows .= '<tr>'
                . '<td style="padding:8px 0"><a href="/shop/' . rawurlencode((string) $line['slug']) . '">' . Str::h((string) $line['name']) . '</a>'
                . ($vlabel !== '' ? '<div class="muted" style="font-size:12px">' . Str::h($vlabel) . '</div>' : '')
                . '</td>'
                . '<td class="mono" style="text-align:right">' . number_format(((int) $line['unit_price_cents']) / 100, 2) . '</td>'
                . '<td style="text-align:center"><form method="post" action="/shop/cart/qty" style="display:inline">'
                . '<input type="hidden" name="shop_cart_qty" value="1"><input type="hidden" name="slug" value="' . Str::h((string) $line['slug']) . '">'
                . '<input type="hidden" name="variant_id" value="' . Str::h((string) ($line['variant_id'] ?? '')) . '">'
                . '<input type="number" name="qty" value="' . (int) $line['qty'] . '" min="0" max="99" style="width:60px">'
                . '<button type="submit" class="btn" style="border:0;cursor:pointer">改</button></form></td>'
                . '<td class="mono" style="text-align:right">' . number_format(((int) $line['line_total_cents']) / 100, 2) . '</td>'
                . '</tr>';
        }
        return '<div class="shop-cart" style="max-width:640px;margin:0 auto"><h1 style="font-size:20px">购物车</h1>'
            . '<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid #e5e7eb;text-align:left">'
            . '<th style="padding:8px 0">商品</th><th style="text-align:right">单价</th><th style="text-align:center">数量</th><th style="text-align:right">小计</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>'
            . '<div style="display:flex;justify-content:space-between;align-items:center;margin:14px 0">'
            . '<strong>合计（' . Str::h((string) $cart['currency']) . '）：' . number_format(((int) $cart['total_cents']) / 100, 2) . '</strong>'
            . '<a class="btn btn-primary" href="/checkout" style="border:0;text-decoration:none;cursor:pointer">去结算</a></div>'
            . '<form method="post" action="/shop/cart/clear"><input type="hidden" name="shop_cart_clear" value="1">'
            . '<button type="submit" class="btn" style="border:0;cursor:pointer">清空购物车</button></form>'
            . '</div>';
    }

    /** 结算页 HTML（/checkout），含收件表单 + 优惠券 + 运费预估 */
    public static function checkoutHtml(array $site): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $cart = self::cartOf($siteId);
        if ($cart['count'] === 0) {
            return '<div style="max-width:560px;margin:0 auto"><h1 style="font-size:20px">结算</h1><p style="color:#6b7280">购物车为空，<a href="/shop">先去逛逛</a>。</p></div>';
        }
        $s = self::settings($siteId);
        $shipping = self::shippingCents($siteId, (int) $cart['total_cents'], $cart['count']);
        $tax = self::taxCents($siteId, (int) $cart['total_cents']);
        $inclusive = self::taxInclusive($siteId);
        $taxLine = $tax > 0
            ? '<div style="display:flex;justify-content:space-between;font-size:14px"><span>税费' . ($inclusive ? '（已含）' : '') . '（' . Str::h((string) $cart['currency']) . '）</span><span>' . number_format($tax / 100, 2) . '</span></div>'
            : '';
        $grandTotal = (int) $cart['total_cents'] + ($inclusive ? 0 : $tax) + $shipping;
        return '<div class="shop-checkout" style="max-width:560px;margin:0 auto"><h1 style="font-size:20px">结算</h1>'
            . '<form method="post" action="/checkout" style="display:grid;gap:10px">'
            . '<input type="hidden" name="shop_checkout" value="1">'
            . '<label style="font-size:13px">收货人<input type="text" name="name" required maxlength="100" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">邮箱（用于订单查询，可空）<input type="email" name="email" maxlength="200" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">电话<input type="text" name="phone" maxlength="32" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">城市<input type="text" name="city" maxlength="64" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">省 / 州（可空）<input type="text" name="province" maxlength="64" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">国家 / 地区（可空）<input type="text" name="country" maxlength="64" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">详细地址<input type="text" name="address" required maxlength="500" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">邮编（可空）<input type="text" name="postcode" maxlength="16" style="width:100%;margin-top:4px"></label>'
             . '<label style="font-size:13px">优惠券（可空）<input type="text" name="coupon" maxlength="32" style="width:100%;margin-top:4px"></label>'
             . '<label style="font-size:13px">礼品卡（可空，抵扣余额）<input type="text" name="gift_card" maxlength="32" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">备注（可空）<textarea name="note" rows="2" maxlength="500" style="width:100%;margin-top:4px"></textarea></label>'
            . '<div style="display:flex;justify-content:space-between;font-size:14px"><span>运费（' . Str::h((string) $cart['currency']) . '）</span><span>' . number_format($shipping / 100, 2) . '</span></div>'
            . $taxLine
            . '<div style="display:flex;justify-content:space-between;font-size:16px;font-weight:700"><span>合计</span><span>' . number_format($grandTotal / 100, 2) . ' ' . Str::h((string) $cart['currency']) . '</span></div>'
            . '<div style="font-size:13px;color:#6b7280">支付方式：' . Str::h(self::currentGateway($siteId)->name()) . '</div>'
            . (($autoCv = self::autoCoupon($siteId, (int) $cart['total_cents'], ['lines' => $cart['lines'], 'shipping_cents' => $shipping, 'email' => '']))['ok']
                ? '<div style="font-size:13px;color:#059669">自动折扣已应用：' . Str::h((string) $autoCv['code']) . '（' . (!empty($autoCv['free_shipping']) ? '免运费' : '-' . number_format(((int) $autoCv['discount_cents']) / 100, 2)) . '）</div>'
                : '')
            . '<button type="submit" class="btn btn-primary" style="border:0;cursor:pointer;width:100%">提交订单（线下收款）</button>'
            . '</form></div>';
    }

    /** 订单状态文案 */
    public static function orderStatusLabel(string $status): string
    {
        return match ($status) {
            'pending' => '待付款',
            'paid' => '已付款',
            'shipped' => '已发货',
            'cancelled' => '已取消',
            'refunded' => '已退款',
            default => $status,
        };
    }

    /** 游客订单查询：按订单号 + 下单邮箱校验（不匹配返回 null，不泄露订单是否存在） */
    public static function orderLookup(string $siteId, string $orderNo, string $email): ?array
    {
        $no = trim($orderNo);
        $em = strtolower(trim($email));
        if ($no === '' || $em === '') {
            return null;
        }
        $row = Db::one(
            'SELECT * FROM shop_orders WHERE site_id = ? AND (order_no = ? OR id = ?) AND lower(buyer_email) = ? AND deleted_at IS NULL',
            [$siteId, $no, $no, $em]
        );
        return $row ? self::order($siteId, (string) $row['id']) : null;
    }

    /** 订单查询表单 HTML */
    public static function orderLookupFormHtml(array $site, string $err = ''): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || !self::enabled($siteId)) {
            return '';
        }
        $errHtml = $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 12px">' . Str::h($err) . '</p>' : '';
        return '<div class="shop-order-lookup" style="max-width:480px;margin:0 auto">'
            . '<h1 style="font-size:20px;margin:0 0 8px">订单查询</h1>'
            . $errHtml
            . '<form method="post" action="/order-lookup" style="display:grid;gap:10px">'
            . '<label style="font-size:13px">订单号<input type="text" name="order_no" required maxlength="32" style="width:100%;margin-top:4px"></label>'
            . '<label style="font-size:13px">下单邮箱<input type="email" name="email" required maxlength="200" style="width:100%;margin-top:4px"></label>'
            . '<button type="submit" class="btn btn-primary" style="border:0;cursor:pointer;width:100%">查询</button>'
            . '</form></div>';
    }

    /** 订单详情 HTML（游客查询结果页） */
    public static function orderLookupHtml(array $site, array $order): string
    {
        $cur = self::settings((string) ($site['id'] ?? ''))['currency'];
        $items = '';
        foreach ((array) ($order['items'] ?? []) as $it) {
            $vl = (string) ($it['variant_label'] ?? '');
            $items .= '<tr>'
                . '<td style="padding:6px 0">' . Str::h((string) $it['product_name']) . ($vl !== '' ? '（' . Str::h($vl) . '）' : '') . '</td>'
                . '<td class="mono" style="text-align:right">' . number_format(((int) $it['unit_price_cents']) / 100, 2) . '</td>'
                . '<td style="text-align:center">' . (int) $it['qty'] . '</td>'
                . '<td class="mono" style="text-align:right">' . number_format(((int) $it['line_total_cents']) / 100, 2) . '</td>'
                . '</tr>';
        }
        $tracking = (string) ($order['tracking_no'] ?? '');
        $money = '<div style="display:grid;gap:4px;margin:12px 0;font-size:14px">'
            . '<div style="display:flex;justify-content:space-between"><span>商品小计</span><span class="mono">' . number_format(((int) $order['items_total_cents']) / 100, 2) . '</span></div>'
            . ((int) ($order['discount_cents'] ?? 0) > 0 ? '<div style="display:flex;justify-content:space-between"><span>折扣</span><span class="mono">-' . number_format(((int) $order['discount_cents']) / 100, 2) . '</span></div>' : '')
            . '<div style="display:flex;justify-content:space-between"><span>运费</span><span class="mono">' . number_format(((int) $order['shipping_cents']) / 100, 2) . '</span></div>'
            . ((int) ($order['tax_cents'] ?? 0) > 0 ? '<div style="display:flex;justify-content:space-between"><span>税费</span><span class="mono">' . number_format(((int) $order['tax_cents']) / 100, 2) . '</span></div>' : '')
            . '<div style="display:flex;justify-content:space-between;font-weight:700"><span>合计</span><span class="mono">' . number_format(((int) $order['total_cents']) / 100, 2) . ' ' . Str::h((string) $cur) . '</span></div>'
            . ((int) ($order['refunded_cents'] ?? 0) > 0 ? '<div style="display:flex;justify-content:space-between;color:#6b7280"><span>已退款</span><span class="mono">' . number_format(((int) $order['refunded_cents']) / 100, 2) . '</span></div>' : '')
            . '</div>';
        return '<section class="shop-order-lookup" style="max-width:640px;margin:0 auto">'
            . '<h1 style="font-size:20px;margin:0 0 6px">订单 <span class="mono">' . Str::h((string) $order['order_no']) . '</span></h1>'
            . '<div style="font-size:14px;margin:4px 0">状态：<strong>' . Str::h(self::orderStatusLabel((string) $order['status'])) . '</strong></div>'
            . '<div style="font-size:13px;color:#6b7280">下单时间 ' . Str::h((string) $order['created_at']) . '</div>'
            . ($tracking !== '' ? '<div style="font-size:13px;margin-top:4px">物流单号：<span class="mono">' . Str::h($tracking) . '</span></div>' : '')
            . '<table style="width:100%;border-collapse:collapse;margin-top:12px"><thead><tr style="border-bottom:1px solid #e5e7eb;text-align:left">'
            . '<th style="padding:6px 0">商品</th><th style="text-align:right">单价</th><th style="text-align:center">数量</th><th style="text-align:right">小计</th></tr></thead>'
            . '<tbody>' . $items . '</tbody></table>'
            . $money
            . '<div style="font-size:13px;color:#6b7280">收货人：' . Str::h((string) ($order['buyer_name'] ?? '')) . ' · ' . Str::h((string) ($order['ship_country'] ?? '')) . ' ' . Str::h((string) ($order['ship_province'] ?? '')) . ' ' . Str::h((string) ($order['ship_city'] ?? '')) . ' ' . Str::h((string) ($order['ship_address'] ?? '')) . '</div>'
            . '<p style="margin-top:18px"><a href="/order-lookup">重新查询</a> · <a href="/shop">继续购物</a></p>'
            . '</section>';
    }

    /** 下单成功页 */
    public static function orderPlacedHtml(array $site, array $order): string
    {
        $cur = Shop::settings((string) ($site['id'] ?? ''))['currency'];
        $items = '';
        foreach ((array) ($order['items'] ?? []) as $it) {
            $vl = (string) ($it['variant_label'] ?? '');
            $items .= '<div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #f3f4f6">'
                . '<span>' . Str::h((string) $it['product_name']) . ($vl !== '' ? '（' . Str::h($vl) . '）' : '') . ' × ' . (int) $it['qty'] . '</span>'
                . '<span class="mono">' . number_format(((int) $it['line_total_cents']) / 100, 2) . '</span></div>';
        }
        $pj = json_decode((string) ($order['payment_json'] ?? ''), true) ?: [];
        $payMsg = (string) ($pj['message'] ?? '');
        if ($payMsg === '') {
            $payMsg = '请在店铺页面完成线下收款，发货后我们会通知你。';
        }
        $gwName = (string) ($pj['gateway_name'] ?? '');
        return '<div class="shop-order-placed" style="max-width:560px;margin:0 auto;text-align:center">'
            . '<h1 style="font-size:22px;margin:0 0 8px">订单已提交</h1>'
            . '<p style="font-size:14px;color:#6b7280">订单号 <span class="mono" style="font-weight:700">' . Str::h((string) $order['order_no']) . '</span>'
            . ($gwName !== '' ? ' · ' . Str::h($gwName) : '') . '，' . Str::h($payMsg) . '</p>'
            . '<div style="text-align:left;margin:16px 0">' . $items . '</div>'
            . (((int) ($order['tax_cents'] ?? 0)) > 0
                ? '<div style="display:flex;justify-content:space-between;font-size:14px;margin:4px 0"><span>其中税费（' . Str::h($cur) . '）</span><span>' . number_format(((int) $order['tax_cents']) / 100, 2) . '</span></div>'
                : '')
            . '<div style="display:flex;justify-content:space-between;font-size:16px;font-weight:700;margin:8px 0"><span>应付合计（' . Str::h($cur) . '）</span><span>' . number_format(((int) $order['total_cents']) / 100, 2) . '</span></div>'
            . '<p style="font-size:14px"><a href="/order-lookup?order=' . rawurlencode((string) $order['order_no']) . '">查询订单</a> · <a href="/shop">继续购物</a></p>'
            . '</div>';
    }

    /** 前台加购（slug + qty + 选项），成功后 303 回 /cart */
    public static function cartAdd(array $site, string $slug, int $qty = 1, array $options = []): never
    {
        $siteId = (string) ($site['id'] ?? '');
        $p = $siteId !== '' ? self::bySlug($siteId, $slug, true) : null;
        if (!$p) {
            Res::redirect('/cart');
        }
        $variantId = '';
        if (self::options($p) !== []) {
            $v = $options !== [] ? self::variantByOptions($siteId, (string) $p['id'], $options) : null;
            if ($v === null) {
                Res::redirect('/shop/' . rawurlencode($slug));
            }
            $variantId = (string) $v['id'];
        }
        self::add($siteId, (string) $p['id'], $qty, $variantId);
        Res::redirect('/cart');
    }

    /** 前台改量（slug + qty + variant_id，0=删除行），成功后 303 回 /cart */
    public static function cartSetQty(array $site, string $slug, int $qty, string $variantId = ''): never
    {
        $siteId = (string) ($site['id'] ?? '');
        $p = $qty > 0 && $siteId !== '' ? self::bySlug($siteId, $slug, false) : null;
        if ($p) {
            self::setQty($siteId, (string) $p['id'], $qty, $variantId);
        }
        Res::redirect('/cart');
    }

    /** 前台清空车，303 回 /cart */
    public static function cartClear(array $site): never
    {
        self::clear((string) ($site['id'] ?? ''));
        Res::redirect('/cart');
    }

    /** 前台结算（POST /checkout），成功后 303 到 /order-placed?order=单号 */
    public static function checkoutForm(array $site, array $in): never
    {
        $siteId = (string) ($site['id'] ?? '');
        try {
            $order = self::checkout($siteId, $in);
            Res::redirect('/order-placed?order=' . rawurlencode((string) $order['order_no']));
        } catch (HttpError $e) {
            Res::redirect('/checkout?err=' . rawurlencode($e->getMessage()));
        }
    }

    /* ---------------- 内部 ---------------- */

    /** 价格：元（两位小数或整数）→ 整数分。非数字回 0。 */
    public static function yuanToCents(string $yuan): int
    {
        $y = trim($yuan);
        if (!is_numeric($y)) {
            return 0;
        }
        return (int) round((float) $y * 100);
    }

    /* ---------------- 商品 / 订单 CSV 导入导出 ---------------- */

    /** 商品导出表头 */
    public const PRODUCT_CSV_COLUMNS = [
        'slug', 'name', 'summary', 'price_yuan', 'currency', 'sku', 'stock',
        'category', 'product_type', 'tags', 'vendor', 'low_stock_threshold',
        'allow_backorder', 'meta_title', 'meta_description', 'translations', 'enabled',
    ];

    /**
     * 商品导出为 CSV 行（含表头）。价格为元（分/100），tags 逗号分隔，translations 为 JSON。
     * @return array<int,string[]>
     */
    public static function exportProductsCsv(string $siteId, string $categorySlug = '', array $filters = []): array
    {
        $products = self::list($siteId, false, false, $categorySlug, $filters);
        $catMap = [];
        foreach (self::categoryFlat($siteId, true) as $c) {
            $catMap[(string) $c['id']] = (string) $c['slug'];
        }
        $rows = [self::PRODUCT_CSV_COLUMNS];
        foreach ($products as $p) {
            $cid = (string) ($p['category_id'] ?? '');
            $tags = self::tags($p);
            $trans = self::translations($siteId, (string) $p['id']);
            $rows[] = [
                (string) ($p['slug'] ?? ''),
                (string) ($p['name'] ?? ''),
                (string) ($p['summary'] ?? ''),
                number_format((int) ($p['price_cents'] ?? 0) / 100, 2, '.', ''),
                (string) ($p['currency'] ?? 'CNY'),
                (string) ($p['sku'] ?? ''),
                (string) ($p['stock'] ?? '-1'),
                $cid !== '' ? ($catMap[$cid] ?? '') : '',
                (string) ($p['product_type'] ?? ''),
                implode(',', $tags),
                (string) ($p['vendor'] ?? ''),
                (string) ($p['low_stock_threshold'] ?? '0'),
                (int) ($p['allow_backorder'] ?? 0) === 1 ? '1' : '0',
                (string) ($p['meta_title'] ?? ''),
                (string) ($p['meta_description'] ?? ''),
                $trans !== [] ? json_encode($trans, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
                (int) ($p['enabled'] ?? 1) === 1 ? '1' : '0',
            ];
        }
        return $rows;
    }

    /**
     * 商品导入：CSV 行（首行表头可选）→ 逐行创建或更新。
     * 匹配键：优先 slug（精确，未命中则按 name 匹配更新），否则按 sku（非空且站点唯一）更新，否则新建。
     * @return array{created:int,updated:int,skipped:int,errors:array<int,array{row:int,message:string}>}
     */
    public static function importProductsCsv(string $siteId, array $rows): array
    {
        if ($rows === []) {
            return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
        }
        $first = array_values($rows)[0];
        $headerIsData = true;
        foreach ($first as $v) {
            $v = trim((string) $v);
            if ($v !== 'slug' && $v !== 'name' && $v !== 'price_yuan' && $v !== 'sku') {
                $headerIsData = false;
                break;
            }
        }
        $data = $headerIsData ? array_slice($rows, 1) : $rows;

        // 预载索引
        $bySlug = [];
        $bySku = [];
        foreach (self::list($siteId, false, false) as $p) {
            $bySlug[(string) $p['slug']] = (string) $p['id'];
            $sku = (string) $p['sku'];
            if ($sku !== '') {
                $bySku[$sku] = (string) $p['id'];
            }
        }
        // 分类 slug → id
        $catBySlug = [];
        foreach (self::categoryFlat($siteId, true) as $c) {
            $catBySlug[(string) $c['slug']] = (string) $c['id'];
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $rowNo = 0;
        foreach ($data as $rec) {
            $rowNo++;
            $r = self::productCsvRow($rec);
            $name = trim($r['name']);
            if ($name === '') {
                $skipped++;
                $errors[] = ['row' => $rowNo, 'message' => '缺少商品名称（name 列）'];
                continue;
            }
            $slug = $r['slug'] !== '' ? Str::slug($r['slug']) : Str::slug($name);
            $catId = '';
            if ($r['category'] !== '' && isset($catBySlug[$r['category']])) {
                $catId = $catBySlug[$r['category']];
            }
            $in = [
                'name' => $name,
                'slug' => $slug,
                'summary' => $r['summary'],
                'price_cents' => (string) self::yuanToCents($r['price_yuan']),
                'currency' => $r['currency'],
                'sku' => $r['sku'],
                'stock' => $r['stock'],
                'category_id' => $catId,
                'product_type' => $r['product_type'],
                'tags' => $r['tags'],
                'vendor' => $r['vendor'],
                'low_stock_threshold' => $r['low_stock_threshold'],
                'allow_backorder' => $r['allow_backorder'] === '1',
                'meta_title' => $r['meta_title'],
                'meta_description' => $r['meta_description'],
                'translations' => self::parseTranslationsCsv((string) ($rec['translations'] ?? '')),
                'enabled' => $r['enabled'] === '1',
            ];
            try {
                // 匹配：slug 精确 → sku → 新建
                $id = $bySlug[$slug] ?? null;
                if ($id === null && $r['sku'] !== '' && isset($bySku[$r['sku']])) {
                    $id = $bySku[$r['sku']];
                }
                if ($id !== null) {
                    unset($in['slug']); // update 不接受 slug
                    self::update($siteId, $id, $in);
                    $updated++;
                    $bySku[trim($r['sku'])] = $id;
                    $bySlug[$slug] = $id;
                } else {
                    $createdRow = self::create($siteId, $in);
                    $created++;
                    if ($r['sku'] !== '') {
                        $bySku[$r['sku']] = (string) $createdRow['id'];
                    }
                    $bySlug[$slug] = (string) $createdRow['id'];
                }
            } catch (HttpError $e) {
                $skipped++;
                $errors[] = ['row' => $rowNo, 'message' => $e->getMessage()];
            }
        }
        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** 将一条 CSV 记录规整为 importProductsCsv 用的字段（缺列补空）。 */
    private static function productCsvRow(array $rec): array
    {
        $get = static function (string $k) use ($rec): string {
            return trim((string) (array_key_exists($k, $rec) ? $rec[$k] : ''));
        };
        return [
            'slug' => $get('slug'),
            'name' => $get('name'),
            'summary' => $get('summary'),
            'price_yuan' => $get('price_yuan'),
            'currency' => $get('currency'),
            'sku' => strtoupper($get('sku')),
            'stock' => $get('stock') !== '' ? $get('stock') : '-1',
            'category' => $get('category'),
            'product_type' => $get('product_type'),
            'tags' => $get('tags'),
            'vendor' => $get('vendor'),
            'low_stock_threshold' => $get('low_stock_threshold'),
            'allow_backorder' => $get('allow_backorder'),
            'meta_title' => $get('meta_title'),
            'meta_description' => $get('meta_description'),
            'translations' => $get('translations'),
            'enabled' => $get('enabled') !== '' ? $get('enabled') : '1',
        ];
    }

    /** 解析 CSV 里的 translations 列（JSON：{locale:{name,summary,meta_title,meta_description}}） */
    private static function parseTranslationsCsv(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $locale => $fields) {
            if (!is_array($fields)) {
                continue;
            }
            $loc = strtolower(trim((string) $locale));
            if ($loc === '') {
                continue;
            }
            $row = [];
            foreach (self::PRODUCT_I18N_FIELDS as $f) {
                $v = trim((string) ($fields[$f] ?? ''));
                if ($v !== '') {
                    $row[$f] = $v;
                }
            }
            if ($row !== []) {
                $out[$loc] = $row;
            }
        }
        return $out;
    }

    /** 订单导出为 CSV 行（含表头；金额元）。 */
    public static function exportOrdersCsv(string $siteId, string $status = '', int $limit = 500): array
    {
        $orders = self::ordersPage($siteId, $status, '', 1, max(1, min(1000, $limit)))['items'];
        $rows = [['order_no', 'status', 'buyer_name', 'buyer_email', 'ship_province', 'ship_country', 'ship_city', 'ship_address', 'total_yuan', 'items_yuan', 'shipping_yuan', 'tax_yuan', 'discount_yuan', 'refunded_yuan', 'coupon', 'created_at']];
        $fmt = static fn(int $c): string => number_format($c / 100, 2, '.', '');
        foreach ($orders as $o) {
            $rows[] = [
                (string) $o['order_no'],
                (string) $o['status'],
                (string) ($o['buyer_name'] ?? ''),
                (string) ($o['buyer_email'] ?? ''),
                (string) ($o['ship_province'] ?? ''),
                (string) ($o['ship_country'] ?? ''),
                (string) ($o['ship_city'] ?? ''),
                (string) ($o['ship_address'] ?? ''),
                $fmt((int) $o['total_cents']),
                $fmt((int) $o['items_total_cents']),
                $fmt((int) $o['shipping_cents']),
                $fmt((int) ($o['tax_cents'] ?? 0)),
                $fmt((int) $o['discount_cents']),
                $fmt((int) ($o['refunded_cents'] ?? 0)),
                (string) ($o['coupon_code'] ?? ''),
                (string) $o['created_at'],
            ];
        }
        return $rows;
    }

    /* ---------------- 客户账户（前台注册/登录/地址簿/我的订单） ---------------- */

    private const CUSTOMER_COOKIE = 'ac_shop_customer';
    private const CUSTOMER_SESSION_TTL = 86400 * 30; // 30 天

    /** 注册客户：站点内邮箱唯一；密码强哈希。返回客户行。 */
    public static function registerCustomer(string $siteId, array $in): array
    {
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpError('邮箱格式不正确', 422, 'SHOP_CUST_EMAIL_INVALID');
        }
        $pw = (string) ($in['password'] ?? '');
        if (strlen($pw) < 6) {
            throw new HttpError('密码至少 6 位', 422, 'SHOP_CUST_PASSWORD_WEAK');
        }
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 100);
        $phone = mb_substr(trim((string) ($in['phone'] ?? '')), 0, 32);
        $dup = Db::one('SELECT id FROM shop_customers WHERE site_id = ? AND lower(email) = ? AND deleted_at IS NULL', [$siteId, $email]);
        if ($dup) {
            throw new HttpError('该邮箱已注册', 409, 'SHOP_CUST_EXISTS');
        }
        $id = Str::ulid();
        Db::insert('shop_customers', [
            'id' => $id,
            'site_id' => $siteId,
            'email' => $email,
            'name' => $name,
            'phone' => $phone,
            'password_hash' => Auth::hashPassword($pw),
            'status' => 'active',
            'created_at' => Str::now(),
            'updated_at' => Str::now(),
        ]);
        return (array) Db::one('SELECT * FROM shop_customers WHERE id = ?', [$id]);
    }

    /** 登录：邮箱 + 密码校验，签发独立客户会话（cookie `ac_shop_customer`）。 */
    public static function loginCustomer(string $siteId, string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $row = Db::one('SELECT * FROM shop_customers WHERE site_id = ? AND lower(email) = ? AND deleted_at IS NULL', [$siteId, $email]);
        if (!$row || !password_verify($password, (string) $row['password_hash'])) {
            throw new HttpError('邮箱或密码不正确', 401, 'SHOP_CUST_BAD_CREDENTIALS');
        }
        if ((string) $row['status'] !== 'active') {
            throw new HttpError('账户已停用', 403, 'SHOP_CUST_DISABLED');
        }
        $token = Str::rand(32);
        $secure = (($_SERVER['HTTPS'] ?? '') === 'on') || Env::bool('COOKIE_SECURE', false);
        Db::insert('shop_customer_sessions', [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'customer_id' => (string) $row['id'],
            'token_hash' => hash('sha256', $token),
            'ip_hash' => Req::ipHash(),
            'ua_hash' => substr(hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 32),
            'created_at' => Str::now(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + self::CUSTOMER_SESSION_TTL),
        ]);
        setcookie(self::CUSTOMER_COOKIE, $token, [
            'expires' => time() + self::CUSTOMER_SESSION_TTL,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);
        return self::publicCustomer($row);
    }

    public static function logoutCustomer(string $siteId = ''): void
    {
        $token = Req::cookie(self::CUSTOMER_COOKIE);
        if ($token !== null && $token !== '') {
            Db::q('DELETE FROM shop_customer_sessions WHERE token_hash = ?', [hash('sha256', (string) $token)]);
        }
        setcookie(self::CUSTOMER_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }

    /** 取当前登录客户（cookie → 会话 → 客户行）；未登录返回 null */
    public static function currentCustomer(string $siteId): ?array
    {
        $token = trim((string) Req::cookie(self::CUSTOMER_COOKIE));
        if ($token === '') {
            return null;
        }
        $row = Db::one(
            'SELECT c.* FROM shop_customer_sessions s JOIN shop_customers c ON c.id = s.customer_id
                 WHERE s.token_hash = ? AND s.site_id = ? AND s.expires_at >= ? AND c.deleted_at IS NULL AND c.status = "active"',
            [hash('sha256', $token), $siteId, Str::now()]
        );
        if (!$row) {
            return null;
        }
        return self::publicCustomer((array) $row);
    }

    private static function publicCustomer(array $c): array
    {
        return [
            'id' => (string) $c['id'],
            'site_id' => (string) ($c['site_id'] ?? ''),
            'email' => (string) $c['email'],
            'name' => (string) ($c['name'] ?? ''),
            'phone' => (string) ($c['phone'] ?? ''),
            'created_at' => (string) ($c['created_at'] ?? ''),
        ];
    }

    /** 客户列表（后台只读；按创建倒序） */
    public static function customers(string $siteId, string $q = '', int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $where = 'site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (email LIKE ? OR name LIKE ? OR phone LIKE ?)';
            $args = array_merge($args, [$like, $like, $like]);
        }
        return Db::all('SELECT id, site_id, email, name, phone, status, created_at FROM shop_customers WHERE ' . $where . ' ORDER BY created_at DESC LIMIT ' . $limit, $args);
    }

    /** 我的订单：按客户邮箱聚合该站点订单（倒序，含商品行） */
    public static function myOrders(string $siteId, string $customerEmail, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $orders = Db::all(
            'SELECT * FROM shop_orders WHERE site_id = ? AND lower(buyer_email) = ? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT ' . $limit,
            [$siteId, strtolower(trim($customerEmail))]
        );
        foreach ($orders as $i => $o) {
            $orders[$i]['items'] = Db::all('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY created_at ASC', [(string) $o['id']]);
        }
        return $orders;
    }

    /* ---------------- 地址簿 ---------------- */

    public static function addresses(string $siteId, string $customerId): array
    {
        return Db::all('SELECT * FROM shop_addresses WHERE site_id = ? AND customer_id = ? AND deleted_at IS NULL ORDER BY is_default DESC, updated_at DESC', [$siteId, $customerId]);
    }

    /** 增/改地址。$id 空 = 新增；设默认会清同客户其他默认。 */
    public static function saveAddress(string $siteId, string $customerId, array $in, string $id = ''): array
    {
        $recipient = mb_substr(trim((string) ($in['recipient'] ?? '')), 0, 100);
        if ($recipient === '') {
            throw new HttpError('请填写收件人', 422, 'SHOP_ADDR_RECIPIENT_REQUIRED');
        }
        $fields = [
            'recipient' => $recipient,
            'phone' => mb_substr(trim((string) ($in['phone'] ?? '')), 0, 32),
            'address' => mb_substr(trim((string) ($in['address'] ?? '')), 0, 500),
            'city' => mb_substr(trim((string) ($in['city'] ?? '')), 0, 64),
            'postcode' => mb_substr(trim((string) ($in['postcode'] ?? '')), 0, 16),
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500),
            'is_default' => !empty($in['is_default']) ? 1 : 0,
        ];
        $now = Str::now();
        if ($id === '') {
            $id = Str::ulid();
            Db::insert('shop_addresses', array_merge(['id' => $id, 'site_id' => $siteId, 'customer_id' => $customerId, 'created_at' => $now, 'updated_at' => $now], $fields));
        } else {
            $existing = Db::one('SELECT id FROM shop_addresses WHERE id = ? AND site_id = ? AND customer_id = ? AND deleted_at IS NULL', [$id, $siteId, $customerId]);
            if (!$existing) {
                throw new HttpError('地址不存在', 404, 'SHOP_ADDR_NOT_FOUND');
            }
            Db::q('UPDATE shop_addresses SET recipient = ?, phone = ?, address = ?, city = ?, postcode = ?, note = ?, is_default = ?, updated_at = ? WHERE id = ? AND site_id = ?',
                [$fields['recipient'], $fields['phone'], $fields['address'], $fields['city'], $fields['postcode'], $fields['note'], $fields['is_default'], $now, $id, $siteId]);
        }
        if ($fields['is_default'] === 1) {
            Db::q('UPDATE shop_addresses SET is_default = 0, updated_at = ? WHERE site_id = ? AND customer_id = ? AND id <> ? AND deleted_at IS NULL', [$now, $siteId, $customerId, $id]);
            Db::q('UPDATE shop_addresses SET is_default = 1 WHERE id = ? AND site_id = ? AND customer_id = ?', [$id, $siteId, $customerId]);
        }
        return (array) Db::one('SELECT * FROM shop_addresses WHERE id = ? AND site_id = ?', [$id, $siteId]);
    }

    public static function deleteAddress(string $siteId, string $customerId, string $id): void
    {
        $row = Db::one('SELECT id FROM shop_addresses WHERE id = ? AND site_id = ? AND customer_id = ? AND deleted_at IS NULL', [$id, $siteId, $customerId]);
        if (!$row) {
            throw new HttpError('地址不存在', 404, 'SHOP_ADDR_NOT_FOUND');
        }
        Db::q('UPDATE shop_addresses SET deleted_at = ? WHERE id = ?', [Str::now(), $id]);
    }

    /* ---------------- 心愿单 ---------------- */

    /**
     * 心愿单条目：owner = 已登录客户（customer_id）或游客（buyer_email）。
     * 返回 JOIN 商品后的行（含 name/price_cents/sku/stock/enabled + 心愿单 id/status）。
     */
    public static function wishlistItems(string $siteId, string $customerId = '', string $buyerEmail = '', int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $buyerEmail = strtolower(trim($buyerEmail));
        $where = 'w.site_id = ? AND w.deleted_at IS NULL AND (w.customer_id = ? OR lower(w.buyer_email) = ?)';
        $args = [$siteId, $customerId, $buyerEmail !== '' ? $buyerEmail : null];
        $rows = Db::all(
            "SELECT w.id AS wlist_id, w.status AS wlist_status, w.created_at AS wlist_created_at,
                    w.product_id, p.name AS product_name, p.slug, p.price_cents, p.currency, p.sku, p.stock, p.enabled, p.meta_title
             FROM shop_wishlist w LEFT JOIN shop_products p ON p.id = w.product_id
             WHERE {$where} ORDER BY w.created_at DESC LIMIT {$limit}",
            $args
        );
        foreach ($rows as $i => $r) {
            $rows[$i]['total_cents'] = null;
            if ((int) $r['price_cents'] > 0) {
                $rows[$i]['total_cents'] = (int) $r['price_cents'];
            }
            $rows[$i]['added_price_cents'] = (int) $r['price_cents'];
            $rows[$i]['on_sale'] = (int) $r['price_cents'] > 0 && (int) $r['price_cents'] < (int) ($r['added_price_cents'] ?? 0);
            $rows[$i]['in_stock'] = (int) $r['stock'] < 0 || (int) $r['stock'] > 0;
        }
        return $rows;
    }

    /** 取某商品在某 owner 的心愿单条目；无返回 null */
    public static function wishlistEntry(string $siteId, string $productId, string $customerId = '', string $buyerEmail = ''): ?array
    {
        $buyerEmail = strtolower(trim($buyerEmail));
        $row = Db::one(
            'SELECT * FROM shop_wishlist WHERE site_id = ? AND product_id = ? AND deleted_at IS NULL AND (customer_id = ? OR lower(buyer_email) = ?)',
            [$siteId, $productId, $customerId, $buyerEmail !== '' ? $buyerEmail : '']
        );
        if (!$row && $buyerEmail === '') {
            $row = Db::one('SELECT * FROM shop_wishlist WHERE site_id = ? AND product_id = ? AND deleted_at IS NULL AND customer_id = ?', [$siteId, $productId, $customerId]);
        }
        return $row;
    }

    /** 加入心愿单（幂等：已存在则刷新 added_price 并置 new） */
    public static function wishlistAdd(string $siteId, string $productId, string $customerId = '', string $buyerEmail = ''): array
    {
        $buyerEmail = strtolower(trim($buyerEmail));
        $product = self::get($siteId, $productId);
        if (!$product) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        $now = Str::now();
        $existing = self::wishlistEntry($siteId, $productId, $customerId, $buyerEmail);
        if ($existing) {
            Db::q('UPDATE shop_wishlist SET status = ?, reminded_at = NULL, added_price_cents = ?, updated_at = ? WHERE id = ?',
                ['new', (int) $product['price_cents'], $now, (string) $existing['id']]);
            $existing = Db::one('SELECT * FROM shop_wishlist WHERE id = ?', [(string) $existing['id']]);
        } else {
            $id = Str::ulid();
            Db::insert('shop_wishlist', [
                'id' => $id,
                'site_id' => $siteId,
                'customer_id' => (string) $customerId,
                'buyer_email' => $buyerEmail,
                'product_id' => $productId,
                'price_cents' => (int) $product['price_cents'],
                'added_price_cents' => (int) $product['price_cents'],
                'status' => 'new',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $existing = Db::one('SELECT * FROM shop_wishlist WHERE id = ?', [$id]);
        }
        return (array) $existing;
    }

    public static function wishlistRemove(string $siteId, string $entryId): void
    {
        $row = Db::one('SELECT id FROM shop_wishlist WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$entryId, $siteId]);
        if (!$row) {
            throw new HttpError('心愿单条目不存在', 404, 'SHOP_WISHLIST_NOT_FOUND');
        }
        Db::q('UPDATE shop_wishlist SET deleted_at = ? WHERE id = ?', [Str::now(), $entryId]);
    }

    /** 商品降价/补货时，批量触发心愿单提醒事件（返回受影响条目数） */
    public static function wishlistRemind(string $siteId, string $productId, int $curPriceCents): int
    {
        $product = self::get($siteId, $productId);
        if (!$product) {
            return 0;
        }
        $curPriceCents = $curPriceCents > 0 ? $curPriceCents : (int) $product['price_cents'];
        $entries = Db::all(
            "SELECT w.id, w.customer_id, w.buyer_email FROM shop_wishlist w
             WHERE w.site_id = ? AND w.product_id = ? AND w.deleted_at IS NULL AND w.status = 'new' AND w.added_price_cents > ? AND lower(w.buyer_email) <> ''",
            [$siteId, $productId, $curPriceCents]
        );
        if ($entries === []) {
            return 0;
        }
        $s = self::settings($siteId);
        $gates = ['shop_email' => (string) $s['shop_email_enabled'] === '1'];
        $count = 0;
        try {
            foreach ($entries as $e) {
                $email = strtolower(trim((string) $e['buyer_email']));
                if ($email === '') {
                    continue;
                }
                Notifications::dispatch($siteId, 'shop.wishlist.price_drop', [
                    'order' => [
                        'buyer_email' => $email,
                        'product_name' => (string) $product['name'],
                        'product_slug' => (string) $product['slug'],
                        'price_cents' => $curPriceCents,
                        'currency' => (string) ($product['currency'] ?? $s['currency']),
                    ],
                ], [], $gates);
                Db::q('UPDATE shop_wishlist SET status = ?, reminded_at = ?, updated_at = ? WHERE id = ?', ['reminded', Str::now(), Str::now(), (string) $e['id']]);
                $count++;
            }
        } catch (Throwable) { /* 通知失败不阻断 */ }
        return $count;
    }

    /* ---------------- 心愿单视图（HTML） ---------------- */

    /** @return string */
    public static function wishlistHtml(array $site, ?array $customer, string $guestEmail = '', ?string $err = null): string
    {
        $siteId = (string) $site['id'];
        $cid = $customer !== null ? (string) $customer['id'] : '';
        $email = $customer !== null ? (string) $customer['email'] : $guestEmail;
        $items = self::wishlistItems($siteId, $cid, $email, 100);
        $errHtml = $err !== null && $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 10px">' . Str::h($err) . '</p>' : '';
        $cur = (string) ($site['currency'] ?? self::settings($siteId)['currency']);
        $list = '';
        foreach ($items as $it) {
            $price = number_format((int) $it['price_cents'] / 100, 2);
            $sale = !empty($it['on_sale']) ? '<span style="color:#16a34a;font-size:12px">已降价</span>' : '';
            $oos = empty($it['in_stock']) ? '<span style="color:#dc2626;font-size:12px">缺货</span>' : '';
            $list .= '<div style="display:flex;gap:12px;align-items:center;border:1px solid #e5e7eb;border-radius:10px;padding:12px;margin-bottom:10px">'
                . '<div style="flex:1"><div style="font-weight:600;font-size:15px">' . Str::h((string) $it['product_name']) . '</div>'
                . '<div style="font-size:12px;color:#6b7280">' . Str::h((string) $it['sku']) . ' · ' . Str::h((string) $it['wlist_created_at']) . '</div>'
                . ($sale . $oos) . '</div>'
                . '<div style="font-weight:700;font-size:16px">' . $price . ' ' . Str::h($cur) . '</div>'
                . '<div style="display:flex;flex-direction:column;gap:6px">'
                . '<a class="btn btn-sm" style="padding:5px 10px;font-size:13px" href="/shop/' . rawurlencode((string) $it['slug']) . '">查看</a>'
                . '<form method="post" action="/wishlist" style="display:inline"><input type="hidden" name="shop_wishlist_remove" value="1"><input type="hidden" name="wishlist_id" value="' . Str::h((string) $it['wlist_id']) . '"><button type="submit" style="font-size:12px;color:#dc2626;background:none;border:none;cursor:pointer">移除</button></form>'
                . '</div></div>';
        }
        $guestForm = '';
        if ($customer === null) {
            $guestForm = '<form method="post" action="/wishlist" style="margin:8px 0 16px;display:flex;gap:8px">'
                . '<input type="hidden" name="shop_wishlist_add" value="1">'
                . '<input type="email" name="email" value="' . Str::h($email) . '" placeholder="邮箱（游客心愿单识别用）" style="padding:6px 9px;border:1px solid #d1d5db;border-radius:6px;min-width:220px">'
                . '<span class="muted" style="font-size:12px;align-self:center">登录后可同步多设备；游客按邮箱识别</span></form>';
        }
        return $errHtml . $guestForm
            . '<div style="font-size:16px;font-weight:600;margin:8px 0">' . ($customer !== null ? '我的心愿单（' . count($items) . '）' : '我的心愿单') . '</div>'
            . ($list !== '' ? $list : '<div style="font-size:14px;color:#6b7280;margin:8px 0">心愿单为空。在商品详情页点「加入心愿单」即可收藏。</div>')
            . '<div style="margin-top:14px"><a href="/account" style="color:#2563eb;font-size:14px">返回账户</a></div>';
    }

    /* ---------------- 客户账户视图（HTML） ---------------- */

    /** @return string */
    public static function accountLoginHtml(array $site, ?string $err = null): string
    {
        $siteId = (string) $site['id'];
        $cur = self::currentCustomer($siteId);
        if ($cur !== null) {
            return '<div style="padding:16px">已登录（' . Str::h($cur['email']) . '）<br><a href="/account" style="color:#2563eb">进入我的账户</a><br><form method="post" style="margin-top:10px"><button type="submit" name="shop_customer_logout" style="cursor:pointer">退出登录</button></form></div>';
        }
        $errHtml = $err !== null && $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 10px">' . Str::h($err) . '</p>' : '';
        return $errHtml
            . '<form method="post" action="/account/login" style="display:grid;gap:10px;max-width:340px">'
            . '<input type="hidden" name="shop_customer_login" value="1">'
            . '<input type="email" name="email" required placeholder="邮箱" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="password" name="password" required placeholder="密码" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<button type="submit" style="padding:8px 14px;background:#2563eb;color:#fff;border:none;border-radius:6px;cursor:pointer">登录</button>'
            . '<div style="font-size:13px;color:#6b7280">还没有账户？<a href="/account/register" style="color:#2563eb">注册</a></div>'
            . '</form>';
    }

    /** @return string */
    public static function accountRegisterHtml(array $site, ?string $err = null): string
    {
        $errHtml = $err !== null && $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 10px">' . Str::h($err) . '</p>' : '';
        return $errHtml
            . '<form method="post" action="/account/register" style="display:grid;gap:10px;max-width:340px">'
            . '<input type="hidden" name="shop_customer_register" value="1">'
            . '<input type="text" name="name" placeholder="姓名（可选）" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="email" name="email" required placeholder="邮箱" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="tel" name="phone" placeholder="电话（可选）" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="password" name="password" required minlength="6" placeholder="密码（至少 6 位）" style="padding:8px 10px;border:1px solid #d1d5db;border-radius:6px">'
            . '<button type="submit" style="padding:8px 14px;background:#2563eb;color:#fff;border:none;border-radius:6px;cursor:pointer">注册</button>'
            . '<div style="font-size:13px;color:#6b7280">已有账户？<a href="/account/login" style="color:#2563eb">登录</a></div>'
            . '</form>';
    }

    /** @return string */
    public static function accountPageHtml(array $site, array $customer): string
    {
        $siteId = (string) $site['id'];
        $orders = self::myOrders($siteId, (string) $customer['email'], 5);
        $n = count($orders);
        $rows = '';
        $statusLabel = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
        foreach ($orders as $o) {
            $rows .= '<div style="display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid #eef0f1;font-size:14px">'
                . '<div><div style="font-weight:600">' . Str::h((string) $o['order_no']) . '</div><div style="font-size:12px;color:#6b7280">' . Str::h($statusLabel[(string) $o['status']] ?? (string) $o['status']) . ' · ' . Str::h((string) $o['created_at']) . '</div></div>'
                . '<div style="font-weight:600">' . number_format((int) $o['total_cents'] / 100, 2) . ' ' . Str::h(self::settings($siteId)['currency']) . '</div></div>';
        }
        return '<div style="max-width:560px">'
            . '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px"><div><div style="font-size:16px;font-weight:600">' . Str::h((string) ($customer['name'] !== '' ? $customer['name'] : $customer['email'])) . '</div><div style="font-size:13px;color:#6b7280">' . Str::h((string) $customer['email']) . '</div></div>'
            . '<form method="post" style="display:inline"><button type="submit" name="shop_customer_logout" style="font-size:13px;color:#6b7280;background:none;border:none;cursor:pointer">退出</button></form></div>'
            . '<div style="display:flex;gap:16px;margin:14px 0;font-size:14px"><a href="/account/orders" style="color:#2563eb">我的订单</a><a href="/account/addresses" style="color:#2563eb">地址簿</a><a href="/wishlist" style="color:#2563eb">心愿单</a></div>'
            . '<div style="font-size:14px;font-weight:600;margin-bottom:6px">最近订单（' . $n . '）</div>'
            . ($n > 0 ? $rows : '<div style="font-size:14px;color:#6b7280;padding:10px 0">暂无订单。</div>')
            . '</div>';
    }

    /** @return string */
    public static function accountOrdersHtml(array $site, array $customer): string
    {
        $siteId = (string) $site['id'];
        $orders = self::myOrders($siteId, (string) $customer['email'], 50);
        $statusLabel = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
        $cur = self::settings($siteId)['currency'];
        if ($orders === []) {
            return '<div style="max-width:640px"><div style="font-size:14px;color:#6b7280;margin:10px 0">暂无订单。</div><a href="/account" style="color:#2563eb;font-size:14px">返回账户</a></div>';
        }
        $out = '<div style="max-width:720px"><div style="font-size:14px;font-weight:600;margin:10px 0">我的订单（' . count($orders) . '）</div>';
        foreach ($orders as $o) {
            $items = '';
            foreach ((array) ($o['items'] ?? []) as $it) {
                $items .= '<div style="font-size:13px;color:#374151">· ' . Str::h((string) ($it['product_name'] ?? '')) . ' × ' . (int) $it['qty'] . '</div>';
            }
            $out .= '<div style="border:1px solid #eef0f1;border-radius:8px;padding:12px;margin-bottom:10px">'
                . '<div style="display:flex;justify-content:space-between;font-size:14px"><div style="font-weight:600">' . Str::h((string) $o['order_no']) . '</div><div style="font-weight:600">' . number_format((int) $o['total_cents'] / 100, 2) . ' ' . Str::h($cur) . '</div></div>'
                . '<div style="font-size:12px;color:#6b7280;margin:4px 0">' . Str::h($statusLabel[(string) $o['status']] ?? (string) $o['status']) . ' · ' . Str::h((string) $o['created_at']) . '</div>'
                . $items
                . '</div>';
        }
        $out .= '<a href="/account" style="color:#2563eb;font-size:14px">返回账户</a></div>';
        return $out;
    }

    /** @return string */
    public static function accountAddressesHtml(array $site, array $customer, ?string $err = null): string
    {
        $siteId = (string) $site['id'];
        $cid = (string) $customer['id'];
        $addrs = self::addresses($siteId, $cid);
        $errHtml = $err !== null && $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 10px">' . Str::h($err) . '</p>' : '';
        $list = '';
        foreach ($addrs as $a) {
            $def = (int) $a['is_default'] === 1 ? '<span style="font-size:12px;color:#2563eb">默认</span>' : '';
            $list .= '<div style="border:1px solid #eef0f1;border-radius:8px;padding:12px;margin-bottom:10px;font-size:14px">'
                . '<div style="font-weight:600">' . Str::h((string) $a['recipient']) . ' ' . $def . '</div>'
                . '<div style="color:#374151">' . Str::h((string) $a['address']) . ' ' . Str::h((string) $a['city']) . ' ' . Str::h((string) $a['postcode']) . '</div>'
                . '<div style="color:#6b7280;font-size:13px">' . Str::h((string) $a['phone']) . '</div>'
                . '<form method="post" style="margin-top:8px;display:inline"><input type="hidden" name="shop_address_delete" value="1"><input type="hidden" name="id" value="' . Str::h((string) $a['id']) . '"><button type="submit" style="font-size:13px;color:#dc2626;background:none;border:none;cursor:pointer">删除</button></form>'
                . '</div>';
        }
        $form = '<div style="border:1px dashed #d1d5db;border-radius:8px;padding:12px;margin-top:6px">'
            . '<div style="font-size:14px;font-weight:600;margin-bottom:8px">新增 / 编辑地址</div>'
            . '<form method="post" action="/account/addresses" style="display:grid;gap:8px;grid-template-columns:1fr 1fr">'
            . '<input type="hidden" name="shop_address_save" value="1">'
            . '<input type="hidden" name="id" value="">'
            . '<input type="text" name="recipient" required placeholder="收件人" style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="tel" name="phone" placeholder="电话" style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="text" name="address" placeholder="街道地址" style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px;grid-column:span 2">'
            . '<input type="text" name="city" placeholder="城市" style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px">'
            . '<input type="text" name="postcode" placeholder="邮编" style="padding:7px 9px;border:1px solid #d1d5db;border-radius:6px">'
            . '<label style="grid-column:span 2;font-size:13px;color:#6b7280"><input type="checkbox" name="is_default" value="1"> 设为默认</label>'
            . '<button type="submit" style="justify-self:start;padding:7px 14px;background:#2563eb;color:#fff;border:none;border-radius:6px;cursor:pointer">保存地址</button>'
            . '</form></div>';
        return '<div style="max-width:560px">' . $errHtml
            . '<div style="font-size:14px;font-weight:600;margin:10px 0">地址簿（' . count($addrs) . '）</div>'
            . ($list !== '' ? $list : '<div style="font-size:14px;color:#6b7280;margin-bottom:10px">暂无地址。</div>')
            . $form
            . '<div style="margin-top:14px"><a href="/account" style="color:#2563eb;font-size:14px">返回账户</a></div></div>';
    }

    private static function toInt(string $v): int
    {
        $v = preg_replace('/[^0-9-]/', '', $v) ?? '';
        if ($v === '' || $v === '-') {
            return 0;
        }
        return (int) $v;
    }
}
