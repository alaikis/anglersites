<?php
/** @var array $site */ /** @var array $settings */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$on = static fn(string $k) => ((string) ($settings[$k] ?? '') === '1') ? ' checked' : '';
$mask = static fn(string $k) => ((string) ($settings[$k] ?? '') !== '' ? '********' : '');
?>
<div class="page-head">
  <div>
    <h1>商城设置</h1>
    <div class="sub">站点级电商开关、货币与运费策略；下单通知走通知中心（事件 shop.order.*）。</div>
  </div>
</div>

<form method="post" action="<?= $base ?>/shop/settings" class="card">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="enabled" value="1"<?= $on('enabled') ?>>
        <span>启用商城（下单与前台商品可见）</span>
      </label>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="notify_on_order" value="1"<?= $on('notify_on_order') ?>>
        <span>新订单 / 收款 / 发货 推送通知</span>
      </label>
    </div>
      <div class="field">
        <label class="row" style="gap:var(--s2)">
          <input type="checkbox" name="shop_email_enabled" value="1"<?= $on('shop_email_enabled') ?>>
          <span>向买家发送订单确认 / 发货 / 退款邮件（需先配置 SMTP）</span>
        </label>
      </div>
      <div class="field">
        <label class="row" style="gap:var(--s2)">
          <input type="checkbox" name="abandoned_remind_enabled" value="1"<?= $on('abandoned_remind_enabled') ?>>
          <span>允许对弃单购物车发挽回邮件（依赖买家邮件开关与 SMTP）</span>
        </label>
      </div>
      <div class="field">
        <label class="row" style="gap:var(--s2)">
          <input type="checkbox" name="wishlist_price_drop_enabled" value="1"<?= $on('wishlist_price_drop_enabled') ?>>
          <span>商品降价 / 补货时自动通知心愿单里的买家</span>
        </label>
      </div>
    <div class="grid-2">
      <div class="field">
        <label for="ss-currency">主币种（结算/报表基准）</label>
        <input type="text" id="ss-currency" name="currency" value="<?= Str::h((string) ($settings['currency'] ?? 'CNY')) ?>" maxlength="8">
        <div class="hint">结算、报表、CSV 导出以此币为基准；各商品可单独覆盖币种。</div>
      </div>
      <div class="field">
        <label for="ss-mode">运费策略</label>
        <select id="ss-mode" name="shipping_mode">
          <option value="free" <?= $settings['shipping_mode'] === 'free' ? 'selected' : '' ?>>包邮</option>
          <option value="flat" <?= $settings['shipping_mode'] === 'flat' ? 'selected' : '' ?>>固定运费</option>
          <option value="per_item" <?= $settings['shipping_mode'] === 'per_item' ? 'selected' : '' ?>>按件计</option>
          <option value="weight" <?= $settings['shipping_mode'] === 'weight' ? 'selected' : '' ?>>按重量</option>
          <option value="threshold_free" <?= $settings['shipping_mode'] === 'threshold_free' ? 'selected' : '' ?>>满额免邮</option>
        </select>
      </div>
    </div>

    <div class="field">
      <label for="ss-mkc">市场货币（逗号分隔，主币 + 外币）</label>
      <input type="text" id="ss-mkc" name="market_currencies" value="<?= Str::h((string) ($settings['market_currencies'] ?? '')) ?>" placeholder="例如：EUR,USD">
      <div class="hint">在「主币种」基础上额外展示/结算的外币；留空仅用主币种。当前市场货币：<?= Str::h(implode(', ', (array) ($settings['market_currencies_list'] ?? []))) ?>。</div>
    </div>

    <div class="field">
      <label>汇率（1 主币 = X 外币，按市场货币逐行）</label>
      <div class="hint" style="margin-bottom:var(--s2)">仅用于展示与报表换算；不改变下单/库存逻辑。未填按 1:1。</div>
      <?php
      $primary = strtoupper((string) ($settings['currency'] ?? 'CNY'));
      $rates = (array) ($settings['fx_rates_arr'] ?? []);
      $fxRows = [];
      foreach ((array) ($settings['market_currencies_list'] ?? []) as $code) {
          $codeU = strtoupper((string) $code);
          if ($codeU !== '' && $codeU !== $primary) {
              $fxRows[] = $codeU;
          }
      }
      ?>
      <?php if ($fxRows === []): ?>
        <div class="hint">暂无外币；在「市场货币」添加非主币种（如 EUR,USD）后会在此出现对应汇率输入行。</div>
      <?php else: ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:var(--s3)">
          <?php foreach ($fxRows as $codeU): ?>
            <div class="field">
              <label for="ss-fx-<?= Str::h($codeU) ?>">1 主币 = ?（<?= Str::h($codeU) ?>）</label>
              <input type="number" id="ss-fx-<?= Str::h($codeU) ?>" name="fx_<?= Str::h($codeU) ?>" value="<?= Str::h((string) ($rates[$codeU] ?? '')) ?>" min="0" step="0.0001" placeholder="例如 7.1">
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="grid-2">
      <div class="field">
        <label for="ss-flat">固定运费（元）</label>
        <input type="number" id="ss-flat" name="shipping_flat_yuan" value="<?= number_format(((float) ($settings['shipping_flat_cents'] ?? '0')) / 100, 2, '.', '') ?>" min="0" step="0.01">
      </div>
      <div class="field">
        <label for="ss-per">单件运费（元）</label>
        <input type="number" id="ss-per" name="shipping_per_item_yuan" value="<?= number_format(((float) ($settings['shipping_per_item_cents'] ?? '0')) / 100, 2, '.', '') ?>" min="0" step="0.01">
      </div>
    </div>
    <div class="field">
      <label for="ss-th">满额免邮门槛（元，0 = 不启用）</label>
      <input type="number" id="ss-th" name="free_threshold_yuan" value="<?= number_format(((float) ($settings['free_threshold_cents'] ?? '0')) / 100, 2, '.', '') ?>" min="0" step="0.01">
      <div class="hint">仅「满额免邮」策略生效：折后小计 ≥ 门槛则运费为 0，否则收固定运费。</div>
    </div>
    <div class="field">
      <label for="ss-wkg">按重量运费（元/公斤）</label>
      <input type="number" id="ss-wkg" name="shipping_weight_per_kg_yuan" value="<?= number_format(((float) ($settings['shipping_weight_per_kg_cents'] ?? '0')) / 100, 2, '.', '') ?>" min="0" step="0.01">
      <div class="hint">仅「按重量」策略生效：运费 = 订单总重量(克)/1000 × 该值；商品无重量时回落固定运费。分区配置见「运费分区」。</div>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="tax_enabled" value="1"<?= $on('tax_enabled') ?>>
        <span>启用税费</span>
      </label>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="ss-tax-rate">税率（%）</label>
        <input type="number" id="ss-tax-rate" name="tax_rate" value="<?= Str::h((string) ($settings['tax_rate'] ?? '0')) ?>" min="0" step="0.01">
      </div>
      <div class="field">
        <label class="row" style="gap:var(--s2);margin-top:22px">
          <input type="checkbox" name="tax_inclusive" value="1"<?= $on('tax_inclusive') ?>>
          <span>商品价含税（价内税，合计不变）</span>
        </label>
      </div>
    </div>
    <div class="field">
      <label for="ss-gw">支付方式</label>
      <select id="ss-gw" name="payment_gateway">
        <?php foreach (Shop::gateways((string) $site['id']) as $gid => $gw): ?>
          <option value="<?= Str::h($gid) ?>" <?= (string) ($settings['payment_gateway'] ?? 'manual') === $gid ? 'selected' : '' ?>><?= Str::h($gw->name()) ?></option>
        <?php endforeach; ?>
      </select>
      <div class="hint">线下收款：订单待付款，后台核销；货到付款：发货时收款；Stripe/PayPal：在线支付（需配置密钥，密钥打码显示，留空保留原值）。</div>
    </div>

    <div class="card" style="margin-top:var(--s3)">
      <div class="card-head"><strong>线上支付网关密钥</strong><span class="muted" style="font-size:12px">仅在线支付（Stripe/PayPal/支付宝/微信）需要；打码显示，保存时留空/占位符保留原值</span></div>
      <div class="card-pad">
        <div class="grid-2">
          <div class="field">
            <label for="ss-stripe-key">Stripe Secret Key</label>
            <input type="password" id="ss-stripe-key" name="stripe_secret_key" value="<?= Str::h($mask('stripe_secret_key')) ?>" placeholder="sk_live_… / sk_test_…（打码，留空保留）" autocomplete="off">
            <div class="hint">当前：<?= $settings['stripe_secret_key'] !== '' ? '已配置（' . Str::h(substr((string) $settings['stripe_secret_key'], 0, 8)) . '…）' : '未配置' ?></div>
          </div>
          <div class="field">
            <label for="ss-stripe-wh">Stripe Webhook Secret</label>
            <input type="password" id="ss-stripe-wh" name="stripe_webhook_secret" value="<?= Str::h($mask('stripe_webhook_secret')) ?>" placeholder="whsec_…（入站 Webhook 自动核销；留空保留）" autocomplete="off">
          </div>
          <div class="field">
            <label for="ss-paypal-cid">PayPal Client ID</label>
            <input type="text" id="ss-paypal-cid" name="paypal_client_id" value="<?= Str::h($mask('paypal_client_id')) ?>" placeholder="Axxx / Cxxx（留空保留）" autocomplete="off">
          </div>
          <div class="field">
            <label for="ss-paypal-cs">PayPal Client Secret</label>
            <input type="password" id="ss-paypal-cs" name="paypal_client_secret" value="<?= Str::h($mask('paypal_client_secret')) ?>" placeholder="Exxxx（留空保留）" autocomplete="off">
          </div>
        </div>
        <div class="field">
          <label class="row" style="gap:var(--s2)">
            <input type="checkbox" name="paypal_sandbox" value="1"<?= $on('paypal_sandbox') ?>>
            <span>PayPal 沙箱模式（sandbox-m.paypal.com）</span>
          </label>
        </div>

        <div class="row" style="gap:var(--s2);align-items:center;margin:var(--s3) 0 var(--s2);border-top:1px solid var(--c-border)">
          <strong style="font-size:13px">支付宝（当面付/网站支付）</strong>
          <label class="row" style="gap:6px;font-size:12px"><input type="checkbox" name="alipay_sandbox" value="1"<?= $on('alipay_sandbox') ?>> 沙箱</label>
          <label class="row" style="gap:6px;font-size:12px"><input type="checkbox" name="wechat_sandbox" value="1"<?= $on('wechat_sandbox') ?>> 微信沙箱（开发联调）</label>
        </div>
        <div class="grid-2">
          <div class="field">
            <label for="ss-ali-app">支付宝 App ID</label>
            <input type="text" id="ss-ali-app" name="alipay_app_id" value="<?= Str::h($mask('alipay_app_id')) ?>" placeholder="2021xxxx（打码，留空保留）" autocomplete="off">
          </div>
          <div class="field">
            <label for="ss-ali-key">支付宝应用私钥（RSA2）</label>
            <textarea id="ss-ali-key" name="alipay_private_key" rows="3" placeholder="MIIEv…（完整 PEM 或 base64，打码）" autocomplete="off"><?= Str::h($mask('alipay_private_key')) ?></textarea>
          </div>
          <div class="field">
            <label for="ss-ali-pub">支付宝公钥（验签 Webhook 用，可空=不验签）</label>
            <textarea id="ss-ali-pub" name="alipay_public_key" rows="3" placeholder="MIGfMA0…（完整 PEM 或 base64）" autocomplete="off"><?= Str::h($mask('alipay_public_key')) ?></textarea>
          </div>
          <div class="field">
            <label for="ss-wx-mch">微信商户号（mch_id）</label>
            <input type="text" id="ss-wx-mch" name="wechat_mch_id" value="<?= Str::h($mask('wechat_mch_id')) ?>" placeholder="1900000000（打码，留空保留）" autocomplete="off">
          </div>
          <div class="field">
            <label for="ss-wx-appid">微信 AppID（公众号/开放平台）</label>
            <input type="text" id="ss-wx-appid" name="wechat_app_id" value="<?= Str::h($mask('wechat_app_id')) ?>" placeholder="wx123456（留空保留）" autocomplete="off">
          </div>
          <div class="field">
            <label for="ss-wx-key">微信 API 密钥（APIv2 key / 证书序列号，视签名方式）</label>
            <input type="password" id="ss-wx-key" name="wechat_api_key" value="<?= Str::h($mask('wechat_api_key')) ?>" placeholder="32 位密钥（打码，留空保留）" autocomplete="off">
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">保存商城设置</button>
  </div>
</form>
