<?php
/** @var array $site */ /** @var ?array $product */ /** @var string $currency */ /** @var array $attrs */ /** @var array $images */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$isEdit = $product !== null;
$slug = (string) ($product['slug'] ?? '');
$name = (string) ($product['name'] ?? '');
$summary = (string) ($product['summary'] ?? '');
$body = (string) ($product['body_html'] ?? '');
$price = (string) ($product['price_cents'] ?? '0');
$cus = (string) ($product['currency'] ?? $currency);
$sku = (string) ($product['sku'] ?? '');
$stock = (string) ($product['stock'] ?? '-1');
$weight = (string) ($product['weight_g'] ?? '0');
$sort = (string) ($product['sort_order'] ?? '0');
$enabled = empty($product['enabled']) ? false : true;
$images = is_array($images ?? null) ? $images : [];
$categories = is_array($categories ?? null) ? $categories : [];
$categoryId = (string) ($product['category_id'] ?? '');
$options = is_array($options ?? null) ? $options : [];
$matrix = is_array($matrix ?? null) ? $matrix : [];
$logs = is_array($logs ?? null) ? $logs : [];
$languages = is_array($languages ?? null) ? $languages : [];
$translations = is_array($translations ?? null) ? $translations : [];
?>
<div class="page-head">
  <div>
    <h1><?= $isEdit ? '编辑商品' : '新建商品' ?></h1>
    <div class="sub"><?= $isEdit ? '保存后前台 /shop/' . Str::h($slug) . ' 即刻生效。' : '独立商品模型：SKU / 价格 / 库存 / 规格。购物车与订单在后续拆分中接入。' ?></div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/products">← 返回商品</a>
  </div>
</div>

<form method="post" class="card" enctype="multipart/form-data" action="<?= $isEdit ? $base . '/shop/products/' . rawurlencode((string) $product['id']) : $base . '/shop/products/new' ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label for="p-name">名称</label>
        <input type="text" id="p-name" name="name" value="<?= Str::h($name) ?>" required maxlength="200">
      </div>
      <div class="field">
        <label for="p-slug">路径标识</label>
        <input type="text" id="p-slug" name="slug" value="<?= Str::h($slug) ?>" pattern="[a-z0-9\-]+" <?= $isEdit ? 'disabled' : 'required' ?>>
        <div class="hint">小写字母、数字、连字符；留空按名称生成。<?= $isEdit ? '创建后不可改' : '' ?></div>
      </div>
    </div>
    <div class="field">
      <label for="p-summary">摘要</label>
      <textarea id="p-summary" name="summary" rows="2" maxlength="500"><?= Str::h($summary) ?></textarea>
    </div>
    <div class="field">
      <label for="p-body">图文正文</label>
      <textarea id="p-body" name="body_html" rows="6" class="mono"><?= Str::h($body) ?></textarea>
      <div class="hint">支持 HTML；渲染前过 sanitizeHtml。</div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="p-price">价格（单位：元，内部存分）</label>
        <input type="number" id="p-price" name="price_cents" value="<?= $price === '0' ? '' : number_format(((float) $price) / 100, 2, '.', '') ?>" min="0" step="0.01">
        <div class="hint">提交值将 ×100 存为整数分。</div>
      </div>
      <div class="field">
        <label for="p-currency">币种</label>
        <input type="text" id="p-currency" name="currency" value="<?= Str::h($cus) ?>" maxlength="8" placeholder="CNY">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="p-sku">SKU</label>
        <input type="text" id="p-sku" name="sku" value="<?= Str::h($sku) ?>" maxlength="64" placeholder="SP-001">
      </div>
      <div class="field">
        <label for="p-stock">库存（-1 = 不限量）</label>
        <input type="number" id="p-stock" name="stock" value="<?= Str::h($stock) ?>" min="-1">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="p-sort">排序（小先出）</label>
        <input type="number" id="p-sort" name="sort_order" value="<?= Str::h($sort) ?>">
      </div>
      <div class="field">
        <label for="p-low">低库存预警阈值（0 = 不预警）</label>
        <input type="number" id="p-low" name="low_stock_threshold" value="<?= (int) ($product['low_stock_threshold'] ?? 0) ?>" min="0">
      </div>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="allow_backorder" value="1" <?= !empty($product['allow_backorder']) ? 'checked' : '' ?>>
        <span>允许缺货下单（backorder，库存可为负）</span>
      </label>
    </div>
    <div class="card" style="border:1px solid var(--line,rgba(128,128,128,.2));border-radius:8px;padding:14px;margin-top:14px">
      <div class="row" style="gap:var(--s2);margin-bottom:10px;font-weight:600">数字商品（虚拟交付）</div>
      <div class="field">
        <label class="row" style="gap:var(--s2)">
          <input type="checkbox" name="digital" value="1" <?= !empty($product['digital']) ? 'checked' : '' ?>>
          <span>数字商品（不占实体库存，下单后发放下载链接）</span>
        </label>
      </div>
      <div class="row" style="gap:var(--s2)">
        <div class="field" style="flex:1">
          <label for="p-dmedia">可下载文件（媒体库 ID，空格分隔，取第一个）</label>
          <input type="text" id="p-dmedia" name="digital_media_id" value="<?= Str::h((string) ($product['digital_media_id'] ?? '')) ?>" placeholder="媒体库文件 ID">
        </div>
        <div class="field">
          <label for="p-dl">下载次数上限（0 = 不限）</label>
          <input type="number" id="p-dl" name="download_limit" value="<?= (int) ($product['download_limit'] ?? 5) ?>" min="0">
        </div>
      </div>
    </div>
      <div class="field">
        <label for="p-sort">排序（小先出）</label>
        <input type="number" id="p-sort" name="sort_order" value="<?= Str::h($sort) ?>">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="p-vendor">品牌 / 厂商</label>
        <input type="text" id="p-vendor" name="vendor" value="<?= Str::h((string) ($product['vendor'] ?? '')) ?>" maxlength="60" placeholder="如 森田">
      </div>
      <div class="field">
        <label for="p-type">商品类型</label>
        <input type="text" id="p-type" name="product_type" value="<?= Str::h((string) ($product['product_type'] ?? '')) ?>" maxlength="40" placeholder="如 数码/服饰">
      </div>
    </div>
    <div class="field">
      <label for="p-tags">标签</label>
      <input type="text" id="p-tags" name="tags" value="<?= Str::h(implode(',', Shop::tags(is_array($product) ? $product : []))) ?>" maxlength="500" placeholder="逗号分隔，如 新品,热卖">
      <div class="hint">逗号分隔；最多 20 个；前台可用 ?tag= 过滤。</div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="p-meta-title">SEO 标题（留空用商品名）</label>
        <input type="text" id="p-meta-title" name="meta_title" value="<?= Str::h((string) ($product['meta_title'] ?? '')) ?>" maxlength="160">
      </div>
      <div class="field">
        <label for="p-meta-desc">SEO 描述（留空用摘要/正文）</label>
        <input type="text" id="p-meta-desc" name="meta_description" value="<?= Str::h((string) ($product['meta_description'] ?? '')) ?>" maxlength="300">
      </div>
    </div>
    <div class="field">
      <label for="p-related">相关推荐 id（逗号分隔，可留空=按同分类自动推荐）</label>
      <input type="text" id="p-related" name="related" value="<?= Str::h(implode(',', Shop::relatedIds(is_array($product) ? $product : []))) ?>" maxlength="1000">
      <div class="hint">手动推荐优先，不足按同分类补足；最多 12 个。</div>
    </div>
    <?php if ($languages !== []): ?>
      <div class="card" style="margin-top:var(--s3)">
        <div class="card-head"><strong>多语言翻译</strong><span class="muted" style="font-size:12px">未填字段回退默认语言（基表）；站点已注册语言：<?= Str::h(implode(', ', $languages)) ?></span></div>
        <div class="card-pad">
          <?php foreach ($languages as $langTag): $lt = strtolower($langTag); $tl = $translations[$lt] ?? []; ?>
            <div style="border:1px solid var(--c-border);border-radius:var(--r-md);padding:var(--s3);margin-bottom:var(--s2)">
              <div class="row" style="margin-bottom:var(--s2);font-weight:600;<?= $lt === 'zh-cn' ? 'color:var(--c-primary)' : '' ?>"><?= Str::h($langTag) ?><?= $lt === 'zh-cn' ? '（默认）' : '' ?></div>
              <div class="grid-2">
                <div class="field">
                  <label>名称（<?= Str::h($langTag) ?>）</label>
                  <input type="text" name="translations[<?= Str::h($lt) ?>][name]" value="<?= Str::h((string) ($tl['name'] ?? '')) ?>" maxlength="200">
                </div>
                <div class="field">
                  <label>摘要（<?= Str::h($langTag) ?>）</label>
                  <input type="text" name="translations[<?= Str::h($lt) ?>][summary]" value="<?= Str::h((string) ($tl['summary'] ?? '')) ?>" maxlength="500">
                </div>
                <div class="field">
                  <label>SEO 标题</label>
                  <input type="text" name="translations[<?= Str::h($lt) ?>][meta_title]" value="<?= Str::h((string) ($tl['meta_title'] ?? '')) ?>" maxlength="160">
                </div>
                <div class="field">
                  <label>SEO 描述</label>
                  <input type="text" name="translations[<?= Str::h($lt) ?>][meta_description]" value="<?= Str::h((string) ($tl['meta_description'] ?? '')) ?>" maxlength="300">
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
    <div class="field">
      <label for="p-category">分类</label>
      <select id="p-category" name="category_id">
        <option value="">（未分类）</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= Str::h((string) $c['id']) ?>" <?= (string) $c['id'] === $categoryId ? 'selected' : '' ?>>
            <?= Str::h(str_repeat('　', (int) ($c['depth'] ?? 0)) . (string) $c['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>商品图片</label>
      <div class="hint" style="margin-top:0;margin-bottom:var(--s2)">首张为主图；排序小先出；最多 20 张。可上传新图（落媒体库）或填写媒体库 ID（逗号分隔）。</div>
      <?php foreach ($images as $i => $im): ?>
        <div class="row" style="gap:var(--s2);align-items:center;margin-bottom:var(--s2)">
          <img src="/media/<?= Str::h((string) $im['id']) ?>" alt="" style="width:56px;height:56px;object-fit:cover;border-radius:6px;border:1px solid var(--line)">
          <input type="hidden" name="images[<?= $i ?>][id]" value="<?= Str::h((string) $im['id']) ?>">
          <input type="text" name="images[<?= $i ?>][alt]" value="<?= Str::h((string) ($im['alt'] ?? '')) ?>" placeholder="alt 文本（可选）" maxlength="200">
          <input type="number" name="images[<?= $i ?>][sort]" value="<?= $i ?>" min="0" style="width:70px" title="排序（小先出）">
          <label class="row" style="gap:4px"><input type="checkbox" name="images[<?= $i ?>][remove]" value="1"> 删除</label>
        </div>
      <?php endforeach; ?>
      <?php if ($images === []): ?><div class="muted">（暂无图片）</div><?php endif; ?>
      <div class="row" style="gap:var(--s2);margin-top:var(--s2);flex-wrap:wrap">
        <input type="file" name="images_upload[]" accept="image/*" multiple>
        <input type="text" name="images_add" placeholder="或填媒体库 ID（逗号分隔）" style="min-width:220px">
      </div>
    </div>
    <div class="field">
      <label>选项 / 变体</label>
      <div class="hint" style="margin-top:0;margin-bottom:var(--s2)">最多 3 个选项，值用逗号分隔；保存后按选项生成变体矩阵，再填各变体价格/SKU/库存。无选项=普通商品。</div>
      <?php for ($oi = 0; $oi < 3; $oi++): $o = $options[$oi] ?? null; ?>
        <div class="grid-2" style="gap:var(--s2);margin-bottom:var(--s2)">
          <input type="text" name="options[<?= $oi ?>][name]" value="<?= Str::h((string) ($o['name'] ?? '')) ?>" placeholder="选项名（如 颜色）" maxlength="40">
          <input type="text" name="options[<?= $oi ?>][values]" value="<?= Str::h(implode(',', (array) ($o['values'] ?? []))) ?>" placeholder="选项值（逗号分隔，如 红,蓝）">
        </div>
      <?php endfor; ?>
      <?php if ($matrix !== []): ?>
        <table>
          <thead>
            <tr>
              <th>变体</th>
              <th style="width:120px">价格（元，留空=商品价）</th>
              <th style="width:120px">SKU</th>
              <th style="width:80px">库存</th>
              <th style="width:80px">重量(g)</th>
              <th style="width:60px">启用</th>
              <th style="width:60px">删除</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($matrix as $vi => $row): ?>
            <tr>
              <td>
                <?= Str::h((string) $row['label']) ?>
                <input type="hidden" name="variants[<?= $vi ?>][id]" value="<?= Str::h((string) $row['id']) ?>">
                <?php foreach ((array) $row['options'] as $ok => $ov): ?>
                  <input type="hidden" name="variants[<?= $vi ?>][options][<?= Str::h((string) $ok) ?>]" value="<?= Str::h((string) $ov) ?>">
                <?php endforeach; ?>
              </td>
              <td><input type="number" name="variants[<?= $vi ?>][price_cents]" value="<?= (int) $row['price_cents'] >= 0 ? number_format(((int) $row['price_cents']) / 100, 2, '.', '') : '' ?>" min="0" step="0.01" placeholder="继承"></td>
              <td><input type="text" name="variants[<?= $vi ?>][sku]" value="<?= Str::h((string) $row['sku']) ?>" maxlength="64"></td>
              <td><input type="number" name="variants[<?= $vi ?>][stock]" value="<?= (int) $row['stock'] ?>" min="-1"></td>
              <td><input type="number" name="variants[<?= $vi ?>][weight_g]" value="<?= (int) $row['weight_g'] ?>" min="0"></td>
              <td><input type="checkbox" name="variants[<?= $vi ?>][enabled]" value="1" <?= !empty($row['enabled']) ? 'checked' : '' ?>></td>
              <td><input type="checkbox" name="variants[<?= $vi ?>][remove]" value="1"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <div class="field">
      <label>规格（attrs）</label>
      <div class="hint" style="margin-top:0;margin-bottom:var(--s2)">键值对；行序即展示顺序，最多 12 项。留空则无规格。</div>
      <?php foreach ($attrs as $k => $v): ?>
        <div class="grid-2" style="gap:var(--s2)">
          <input type="text" name="attrs[<?= Str::h((string) $k) ?>][key]" value="<?= Str::h((string) $k) ?>" disabled>
          <input type="text" name="attrs[<?= Str::h((string) $k) ?>][value]" value="<?= Str::h((string) $v) ?>">
        </div>
      <?php endforeach; ?>
      <?php if ($attrs === []): ?><div class="muted">（空）</div><?php endif; ?>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
        <span>上架（前台可见 / 可加购）</span>
      </label>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit"><?= $isEdit ? '保存商品' : '创建商品' ?></button>
    <a class="btn" href="<?= $base ?>/shop/products">取消</a>
  </div>
</form>

<?php if ($isEdit): ?>
<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>库存调整</h2></div>
  <div class="card-pad">
    <form method="post" action="<?= $base ?>/shop/products/<?= rawurlencode((string) $product['id']) ?>/stock" class="row" style="gap:var(--s2);align-items:flex-end;flex-wrap:wrap">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <label class="field" style="min-width:120px">变动量（+/-）
        <input type="number" name="delta" required step="1" placeholder="如 10 或 -3">
      </label>
      <label class="field" style="min-width:200px">原因
        <input type="text" name="reason" maxlength="200" placeholder="如 采购入库 / 盘点">
      </label>
      <button class="btn btn-primary btn-sm" type="submit">调整库存</button>
    </form>
    <?php if ($logs): ?>
      <table style="margin-top:var(--s3)">
        <thead><tr><th>时间</th><th style="width:80px">变动</th><th style="width:80px">结余</th><th>原因</th><th style="width:120px">操作人</th></tr></thead>
        <tbody>
        <?php foreach ($logs as $lg): ?>
          <tr>
            <td class="mono muted" style="font-size:12px"><?= Str::h((string) $lg['created_at']) ?></td>
            <td class="mono"><?= ((int) $lg['delta']) > 0 ? '+' : '' ?><?= (int) $lg['delta'] ?></td>
            <td class="mono"><?= (int) $lg['stock_after'] ?></td>
            <td><?= Str::h((string) $lg['reason']) ?: '—' ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h((string) $lg['created_by']) ?: '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <div class="muted" style="font-size:13px;margin-top:var(--s3)">暂无库存调整记录。</div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
