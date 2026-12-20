<?php
/** @var array $site */ /** @var array $settings */ /** @var array $tokens */ /** @var array $scopes */ /** @var ?string $newToken */
/** @var array $update */ /** @var array $dicts */
$base = '/admin/s/' . $site['slug'];
$val = fn(string $k, string $dflt = '') => Str::h((string) ($settings[$k] ?? $dflt));

$up = (array) ($update ?? []);
$upCurrent = (string) ($up['current'] ?? '0.0.0');
$upAuto = (bool) ($up['auto'] ?? false);
$upZip = (bool) ($up['zip_ok'] ?? false);
$upReleases = (string) ($up['releases_url'] ?? '');
$upCli = 'php bin/update.php --auto';
$last = $up['last'] ?? null;
$lastOk = is_array($last) && !empty($last['ok']);
$lastHas = $lastOk && !empty($last['update_available']);
$lastVer = $lastOk ? (string) ($last['latest'] ?? '') : '';
$lastZip = $lastOk ? (string) ($last['zip_url'] ?? '') : '';
$lastSha = $lastOk ? (string) ($last['sha_url'] ?? '') : '';
$lastRelease = $lastOk ? (string) ($last['release_url'] ?? $upReleases) : $upReleases;
$lastChecked = is_array($last) && !empty($last['checked_at']) ? (string) $last['checked_at'] : '';

// 本地化字典（服务端按天缓存；接口不可用时用内置兜底）
$dicts = (array) ($dicts ?? []);
$langs = (array) ($dicts['languages'] ?? []);
$countries = (array) ($dicts['countries'] ?? []);
$currencies = (array) ($dicts['currencies'] ?? []);
$curLocale = (string) ($settings['locale'] ?? 'zh-CN');
$curCountry = strtoupper((string) ($settings['site_country'] ?? ''));
$curCurrency = strtoupper((string) ($settings['site_currency'] ?? ''));

$langCodes = array_map(static fn(array $x): string => strtolower((string) ($x['code'] ?? '')), $langs);
if ($curLocale !== '' && !in_array(strtolower($curLocale), $langCodes, true)) {
    array_unshift($langs, ['code' => $curLocale, 'label' => $curLocale, 'name_en' => '']);
}
$countryCodes = array_map(static fn(array $x): string => strtoupper((string) ($x['code'] ?? '')), $countries);
if ($curCountry !== '' && !in_array($curCountry, $countryCodes, true)) {
    array_unshift($countries, ['code' => $curCountry, 'label' => $curCountry, 'name' => $curCountry]);
}
$currencyCodes = array_map(static fn(array $x): string => strtoupper((string) ($x['code'] ?? '')), $currencies);
if ($curCurrency !== '' && !in_array($curCurrency, $currencyCodes, true)) {
    array_unshift($currencies, ['code' => $curCurrency, 'label' => $curCurrency, 'name' => $curCurrency, 'symbol' => '']);
}
?>
<style>
  .settings-tabs { display: flex; gap: 6px; flex-wrap: wrap; border-bottom: 1px solid var(--c-border); margin: 0 0 var(--s4); }
  .settings-tab { appearance: none; border: 1px solid transparent; border-bottom: none; background: transparent; padding: 9px 14px; border-radius: 8px 8px 0 0; font-size: 13.5px; color: #667; cursor: pointer; }
  .settings-tab:hover { color: inherit; }
  .settings-tab.active { background: #fff; border-color: var(--c-border); color: inherit; font-weight: 600; margin-bottom: -1px; }
  .settings-panel[hidden] { display: none; }
  .dict-meta { font-size: 12px; color: #8a9099; margin-top: 4px; }
</style>

<div class="page-head">
  <div>
    <h1>设置</h1>
    <div class="sub">站点配置、本地化字典、广告跟踪、API 令牌与实例更新。</div>
  </div>
</div>

<div class="settings-tabs" role="tablist">
  <button type="button" class="settings-tab active" data-tab="basic" role="tab">基础</button>
  <button type="button" class="settings-tab" data-tab="localization" role="tab">本地化</button>
  <button type="button" class="settings-tab" data-tab="ads" role="tab">广告</button>
  <button type="button" class="settings-tab" data-tab="notify" role="tab">通知</button>
  <button type="button" class="settings-tab" data-tab="tokens" role="tab">API 令牌</button>
  <button type="button" class="settings-tab" data-tab="update" role="tab">版本与更新</button>
</div>

<!-- 基础 -->
<section class="settings-panel" data-panel="basic">
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head"><h2>基本设置</h2></div>
    <form method="post" action="<?= Str::h($base) ?>/settings" class="card-pad">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="field">
        <label for="s-name">站点名</label>
        <input type="text" id="s-name" name="site_name" value="<?= Str::h((string) $site['name']) ?>" required>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="s-seo-title">SEO 标题</label>
          <input type="text" id="s-seo-title" name="seo_title" value="<?= $val('seo_title') ?>" placeholder="品牌名 · 一句话定位">
        </div>
        <div class="field">
          <label for="s-canonical">Canonical 域名</label>
          <input type="text" id="s-canonical" name="canonical_base" value="<?= $val('canonical_base') ?>" placeholder="https://example.com（留空按访问域名）">
        </div>
      </div>
      <div class="field">
        <label for="s-seo-desc">SEO 描述</label>
        <textarea id="s-seo-desc" name="seo_description" rows="3"><?= $val('seo_description') ?></textarea>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="s-og-image">默认社交图</label>
          <input type="text" id="s-og-image" name="default_og_image" value="<?= $val('default_og_image') ?>" placeholder="媒体 ref 或图片绝对 URL">
        </div>
        <div class="field">
          <label for="s-twitter">Twitter 账号</label>
          <input type="text" id="s-twitter" name="twitter_site" value="<?= $val('twitter_site') ?>" placeholder="@site">
        </div>
      </div>
      <div class="field">
        <label for="s-robots-extra">robots 附加</label>
        <input type="text" id="s-robots-extra" name="robots_extra" value="<?= $val('robots_extra') ?>" placeholder="如 Disallow: /private">
      </div>
      <h3 style="font-size:14px;margin:var(--s4) 0 var(--s3)">路径 slug 规则</h3>
      <div class="grid-2">
        <div class="field">
          <label for="s-slug-sep">分隔符</label>
          <select id="s-slug-sep" name="slug_separator">
            <option value="-" <?= ($settings['slug_separator'] ?? '-') === '-' ? 'selected' : '' ?>>连字符 -</option>
            <option value="_" <?= ($settings['slug_separator'] ?? '-') === '_' ? 'selected' : '' ?>>下划线 _</option>
          </select>
        </div>
        <div class="field">
          <label for="s-slug-max">最大长度</label>
          <input type="number" id="s-slug-max" name="slug_max_length" min="10" max="200" value="<?= Str::h((string) ($settings['slug_max_length'] ?? '80')) ?>">
        </div>
      </div>
      <div class="field">
        <label class="checkbox"><input type="checkbox" name="slug_lowercase" value="1" <?= ($settings['slug_lowercase'] ?? '1') !== '0' ? 'checked' : '' ?>> 转小写</label>
      </div>
      <div class="field">
        <label class="checkbox">
          <input type="checkbox" name="indexable" value="1" <?= ($settings['indexable'] ?? '1') === '1' ? 'checked' : '' ?>>
          允许搜索引擎收录（关闭后输出 noindex）
        </label>
      </div>
      <div style="height:1px;background:var(--c-border);margin:var(--s4) 0"></div>
      <h3 style="font-size:14px;margin:0 0 var(--s3)">合规页面</h3>
      <p class="muted" style="font-size:12.5px;margin:0 0 var(--s3);line-height:1.7">
        隐私政策与服务条款正文，前台 <code>/privacy</code> 与 <code>/terms</code> 自动渲染；页脚自动挂链。留空则对应路由 404。
      </p>
      <div class="field">
        <label for="s-privacy-page">隐私政策正文</label>
        <textarea id="s-privacy-page" name="privacy_page" rows="6" class="input" placeholder="支持富文本 HTML 或纯文本（空行分段 / ## 标题 / &gt; 引用）"><?= Str::h((string) ($settings['privacy_page'] ?? '')) ?></textarea>
      </div>
      <div class="field">
        <label for="s-terms-page">服务条款正文</label>
        <textarea id="s-terms-page" name="terms_page" rows="6" class="input" placeholder="支持富文本 HTML 或纯文本"><?= Str::h((string) ($settings['terms_page'] ?? '')) ?></textarea>
      </div>
      <div style="height:1px;background:var(--c-border);margin:var(--s4) 0"></div>
      <h3 style="font-size:14px;margin:0 0 var(--s3)">内容分级与合规</h3>
      <p class="muted" style="font-size:12.5px;margin:0 0 var(--s3);line-height:1.7">
        非「通用」分级不允许跑在共享 SaaS 层，需先切到租户自带域名或独立部署。地理规则决定不同国家 / 地区的展示策略；访客位置无法识别时按最严格策略处理，宁可挡住也不放行。
      </p>
      <div class="grid-2">
        <div class="field">
          <label for="s-rating">内容分级</label>
          <select id="s-rating" name="rating">
            <?php foreach (Rating::options() as $rk => $rl): ?>
              <option value="<?= Str::h($rk) ?>" <?= Rating::normalize((string) ($site['rating'] ?? '')) === $rk ? 'selected' : '' ?>><?= Str::h($rl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="s-mode">部署模式</label>
          <select id="s-mode" name="deployment_mode">
            <?php foreach (Deployment::options() as $mk => $ml): ?>
              <option value="<?= Str::h($mk) ?>" <?= Deployment::normalize((string) ($site['deployment_mode'] ?? '')) === $mk ? 'selected' : '' ?>><?= Str::h($ml) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="field">
        <label for="s-geo">地理策略</label>
        <select id="s-geo" name="geo_mode">
          <?php foreach (GeoPolicy::options() as $gk => $gl): ?>
            <option value="<?= Str::h($gk) ?>" <?= GeoPolicy::normalize((string) ($site['geo_mode'] ?? '')) === $gk ? 'selected' : '' ?>><?= Str::h($gl) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="muted" style="font-size:12.5px">
          当前有 <?= count(GeoRules::listOf((string) $site['id'])) ?> 条地理规则；用
          <code>php bin/compliance.php rule:add</code> 添加，<code>php bin/compliance.php log</code> 查决策记录。
        </span>
      </div>
      <button class="btn btn-primary" type="submit">保存设置</button>
    </form>
  </div>
</section>

<!-- 本地化 -->
<section class="settings-panel" data-panel="localization" hidden>
  <div class="card" id="localization" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>本地化</h2>
      <span class="muted" style="font-size:12.5px">语言 / 国家 / 货币字典来自 hottol 接口，服务端按天缓存</span>
    </div>
    <form method="post" action="<?= Str::h($base) ?>/settings" class="card-pad">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input type="hidden" name="l10n_form" value="1">
      <div class="field">
        <label for="s-locale-search">搜索语言</label>
        <input type="search" id="s-locale-search" class="dict-search" data-target="s-locale" placeholder="输入语言名或代码筛选…" autocomplete="off">
        <label for="s-locale">默认语言</label>
        <select id="s-locale" name="locale" size="8">
          <option value="" <?= $curLocale === '' ? 'selected' : '' ?>>未指定（站点默认）</option>
          <?php foreach ($langs as $l): $code = (string) ($l['code'] ?? ''); ?>
            <option value="<?= Str::h($code) ?>" <?= strtolower($curLocale) === strtolower($code) ? 'selected' : '' ?> data-search="<?= Str::h(strtolower(((string) ($l['label'] ?? '')) . ' ' . $code)) ?>">
              <?= Str::h((string) ($l['label'] ?? $code)) ?>（<?= Str::h($code) ?>）
            </option>
          <?php endforeach; ?>
        </select>
        <div class="dict-meta">共 <?= count($langs) ?> 种语言可选（含子语言）；当前默认 <?= Str::h($curLocale) ?>。可在上方搜索框输入筛选。</div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="s-country-search">搜索国家</label>
          <input type="search" id="s-country-search" class="dict-search" data-target="s-country" placeholder="输入国家名或代码筛选…" autocomplete="off">
          <label for="s-country">站点国家 / 地区</label>
          <select id="s-country" name="site_country" size="8">
            <option value="" data-search="未指定 unspecified" <?= $curCountry === '' ? 'selected' : '' ?>>未指定</option>
            <?php foreach ($countries as $cc): $code = strtoupper((string) ($cc['code'] ?? '')); ?>
              <option value="<?= Str::h($code) ?>" data-search="<?= Str::h(strtolower(((string) ($cc['label'] ?? '')) . ' ' . $code)) ?>" <?= $curCountry === $code ? 'selected' : '' ?>>
                <?= Str::h((string) ($cc['label'] ?? $code)) ?>（<?= Str::h($code) ?>）
              </option>
            <?php endforeach; ?>
          </select>
          <div class="dict-meta">共 <?= count($countries) ?> 个国家 / 地区。可在上方搜索框输入筛选。</div>
        </div>
        <div class="field">
          <label for="s-currency-search">搜索货币</label>
          <input type="search" id="s-currency-search" class="dict-search" data-target="s-currency" placeholder="输入货币名 / 代码 / 符号筛选…" autocomplete="off">
          <label for="s-currency">站点货币</label>
          <select id="s-currency" name="site_currency" size="8">
            <option value="" data-search="未指定 unspecified" <?= $curCurrency === '' ? 'selected' : '' ?>>未指定</option>
            <?php foreach ($currencies as $cu): $code = strtoupper((string) ($cu['code'] ?? '')); $sym = (string) ($cu['symbol'] ?? ''); ?>
              <option value="<?= Str::h($code) ?>" data-search="<?= Str::h(strtolower(((string) ($cu['label'] ?? '')) . ' ' . $code . ' ' . $sym)) ?>" <?= $curCurrency === $code ? 'selected' : '' ?>>
                <?= Str::h($code) ?> · <?= Str::h((string) ($cu['label'] ?? $code)) ?><?= $sym !== '' ? ' ' . Str::h($sym) : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
          <div class="dict-meta">共 <?= count($currencies) ?> 种货币；用于广告转化金额的默认货币。可在上方搜索框输入筛选。</div>
        </div>
      </div>
      <button class="btn btn-primary" type="submit">保存本地化</button>
    </form>
    <script>
      // 本地化字典搜索：语言/国家/货币列表较长，加搜索框筛选 <option>
      (function () {
        document.querySelectorAll('input.dict-search').forEach(function (input) {
          var select = document.getElementById(input.dataset.target);
          if (!select) return;
          input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            Array.prototype.slice.call(select.options).forEach(function (opt) {
              if (opt.value === '') { opt.hidden = false; return; } // 「未指定」始终可见
              var hay = (opt.getAttribute('data-search') || opt.textContent || '').toLowerCase();
              opt.hidden = q !== '' && hay.indexOf(q) === -1;
            });
            select.size = q !== '' ? Math.min(20, 8) : 8;
          });
        });
      })();
    </script>
  </div>
</section>

<!-- 广告 -->
<section class="settings-panel" data-panel="ads" hidden>
  <div class="card" id="ads" style="margin-bottom:var(--s4)">
    <?php
    $adsMetaReady = AdsMeta::ready();
    $adsMetaConnected = AdsMeta::isConnected((string) $site['id']);
    $adsMetaPixel = trim((string) ($settings['ads_meta_pixel_id'] ?? ''));
    $adsMetaPixelName = trim((string) ($settings['ads_meta_pixel_name'] ?? ''));
    $adsMetaCallback = AdsMeta::redirectUri();
    $adsMetaTok = AdsMeta::tokenState((string) $site['id']);
    $adsTrackingOn = !empty($settings['ads_tracking_enabled']);
    $adsConsentOn = !empty($settings['ads_require_consent']);
    $metaStatusText = $adsMetaConnected ? ($adsMetaTok['expired'] ? '令牌已过期' : ($adsMetaTok['soon'] ? '令牌临期' : '已连接')) : ($adsMetaReady ? '已配置，未连接' : '未配置 Meta 应用');
    ?>
    <div class="card-head"><h2>广告投放</h2><span class="muted" style="font-size:12.5px">先看清状态，再点下一步；复杂配置默认折叠</span></div>

    <div class="card-pad" style="border-bottom:1px solid var(--c-border)">
      <div class="grid-3" style="gap:12px">
        <div style="border:1px solid var(--c-border);border-radius:8px;padding:12px">
          <div class="muted" style="font-size:12px">Meta 状态</div>
          <div style="font-weight:700;margin-top:4px"><?= Str::h($metaStatusText) ?></div>
          <div class="hint" style="margin-top:4px"><?= $adsMetaConnected ? 'Pixel：' . Str::h($adsMetaPixel !== '' ? $adsMetaPixel : '已发现') : ($adsMetaReady ? '配置已就绪，可一键接入' : '需要填写 Meta 应用配置') ?></div>
        </div>
        <div style="border:1px solid var(--c-border);border-radius:8px;padding:12px">
          <div class="muted" style="font-size:12px">广告跟踪</div>
          <div style="font-weight:700;margin-top:4px"><?= $adsTrackingOn ? '已开启' : '已关闭' ?></div>
          <div class="hint" style="margin-top:4px">关闭后前台不会加载任何广告像素/脚本</div>
        </div>
        <div style="border:1px solid var(--c-border);border-radius:8px;padding:12px">
          <div class="muted" style="font-size:12px">访客同意</div>
          <div style="font-weight:700;margin-top:4px"><?= $adsConsentOn ? '需要同意' : '不需同意' ?></div>
          <div class="hint" style="margin-top:4px">合规建议默认开启，再按需调整</div>
        </div>
      </div>
    </div>

    <div class="card-pad" style="border-bottom:1px solid var(--c-border)">
      <div style="font-weight:700;margin-bottom:8px">下一步操作</div>
      <div class="row" style="gap:8px;flex-wrap:wrap">
        <?php if (!$adsMetaReady): ?>
          <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta/wizard">配置 Meta 应用 →</a>
        <?php elseif (!$adsMetaConnected): ?>
          <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta/oauth/start">一键接入 Meta 广告 →</a>
        <?php else: ?>
          <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta">管理 Meta 广告 →</a>
          <?php if ($adsMetaTok['expired'] || $adsMetaTok['soon']): ?>
            <a class="btn" href="<?= Str::h($base) ?>/ads/meta/oauth/start">重新接入 Meta →</a>
          <?php endif; ?>
        <?php endif; ?>
        <a class="btn" href="<?= Str::h($base) ?>/ads/meta">管理多账户 / 多 Pixel →</a>
        <button type="button" class="btn" onclick="document.getElementById('ads-advanced').open = true;document.getElementById('ads-advanced').scrollIntoView({behavior:'smooth',block:'start'})">高级设置</button>
      </div>
    </div>

    <details id="ads-advanced" style="padding:14px" ontoggle="">
      <summary style="cursor:pointer;font-weight:700">高级设置（默认折叠）</summary>
      <div class="hint muted" style="font-size:12.5px;margin:8px 0 12px">这里放的是低频参数：Meta / GA4 / Google Ads 的站点级字段、平台级 Meta 应用配置、热点采集。除非你明确知道要改，否则通常保持默认。</div>
      <form method="post" action="<?= Str::h($base) ?>/settings" class="card-pad" style="background:transparent">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input type="hidden" name="ads_form" value="1">
      <div class="field">
        <label style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="ads_tracking_enabled" value="1" <?= !empty($settings['ads_tracking_enabled']) ? 'checked' : '' ?> style="width:auto">
          启用广告跟踪（关闭后前台不加载任何像素/收集脚本）
        </label>
      </div>
      <div class="field">
        <label style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="ads_require_consent" value="1" <?= !empty($settings['ads_require_consent']) ? 'checked' : '' ?> style="width:auto">
          需访客同意后加载（合规默认；关闭则直接加载，可能违反隐私法规）
        </label>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="ads-meta-pixel">Meta Pixel ID</label>
          <input type="text" id="ads-meta-pixel" name="ads_meta_pixel_id" value="<?= Str::h((string) ($settings['ads_meta_pixel_id'] ?? '')) ?>" placeholder="1234567890">
        </div>
        <div class="field">
          <label for="ads-meta-capi">Meta Conversions API 令牌</label>
          <input type="password" id="ads-meta-capi" name="ads_meta_capi_token" value="<?= Str::h((string) ($settings['ads_meta_capi_token'] ?? '')) ?>" placeholder="EAAG…（留空保持不变）" autocomplete="off">
          <div class="hint">服务端转化回传用；仅哈希后传输 PII。</div>
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label style="display:flex;align-items:center;gap:8px">
            <input type="checkbox" name="ads_meta_capi_enabled" value="1" <?= !empty($settings['ads_meta_capi_enabled']) ? 'checked' : '' ?> style="width:auto">
            启用 Meta CAPI 服务端转发
          </label>
        </div>
        <div class="field">
          <label for="ads-meta-test">Meta test_event_code（测试用，可空）</label>
          <input type="text" id="ads-meta-test" name="ads_meta_test_event_code" value="<?= Str::h((string) ($settings['ads_meta_test_event_code'] ?? '')) ?>">
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="ads-ga4">GA4 Measurement ID</label>
          <input type="text" id="ads-ga4" name="ads_ga4_id" value="<?= Str::h((string) ($settings['ads_ga4_id'] ?? '')) ?>" placeholder="G-XXXXXXX">
        </div>
        <div class="field">
          <label for="ads-ga4-secret">GA4 API Secret</label>
          <input type="password" id="ads-ga4-secret" name="ads_ga4_api_secret" value="<?= Str::h((string) ($settings['ads_ga4_api_secret'] ?? '')) ?>" placeholder="（留空保持不变）" autocomplete="off">
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="ads-aw">Google Ads 转化 ID</label>
          <input type="text" id="ads-aw" name="ads_google_ads_id" value="<?= Str::h((string) ($settings['ads_google_ads_id'] ?? '')) ?>" placeholder="AW-123456789">
        </div>
        <div class="field">
          <label for="ads-aw-label">Google Ads 转化标签</label>
          <input type="text" id="ads-aw-label" name="ads_google_ads_label" value="<?= Str::h((string) ($settings['ads_google_ads_label'] ?? '')) ?>" placeholder="abcDEF...">
        </div>
      </div>
      <div class="field">
        <label style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="heat_tracking_enabled" value="1" <?= !empty($settings['heat_tracking_enabled']) ? 'checked' : '' ?> style="width:auto">
          启用页面热点采集（前台点击/滚动/停留，无 PII；关闭后前台不加载 heat.js）
        </label>
      </div>
      <div class="hint muted" style="margin-bottom:var(--s3)">转化金额的默认货币取「本地化」里的站点货币。</div>
      <button class="btn btn-primary" type="submit">保存广告设置</button>
      </form>

      <?php
      // 平台级 Meta 应用配置（settings site_id='0'）：.env 未配时的兜底凭据
      $plat = (array) ($platform ?? []);
      $platEnv = (array) ($platformEnv ?? []);
      $canEditPlatform = (bool) ($canEditPlatform ?? false);
      $platSecretSet = !empty($plat['meta_app_secret_set']);
      $platSecretMasked = (string) ($plat['meta_app_secret_masked'] ?? '');
      $platRedirect = (string) ($plat['meta_redirect_uri'] ?? '');
      $platAppId = (string) ($plat['meta_app_id'] ?? '');
      ?>
      <div class="card" id="meta-platform" style="margin:16px 0 0">
        <div class="card-head">
          <h2>平台级 Meta 应用配置</h2>
          <span class="muted" style="font-size:12.5px">平台级配置 · 所有站点共用 · 作为 .env 未配置时的兜底凭据</span>
        </div>
        <form method="post" action="<?= Str::h($base) ?>/settings/meta/platform" class="card-pad">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <div class="hint muted" style="font-size:12.5px;margin-bottom:var(--s3);line-height:1.7">
            优先级：<b>.env 已配置则 .env 赢</b>；否则用这里填的平台级值；再否则为空（一键接入不可用）。
            当前实例 .env：Meta App ID <?= !empty($platEnv['app_id']) ? '已配置' : '未配置' ?> ·
            App Secret <?= !empty($platEnv['app_secret']) ? '已配置' : '未配置' ?> ·
            Redirect URI <?= !empty($platEnv['redirect_uri']) ? '已配置' : '未配置' ?>。
          </div>
          <?php if (!$canEditPlatform): ?>
            <div class="hint" style="font-size:12.5px;margin-bottom:var(--s3);color:var(--c-warn)">
              你当前是<?= Str::h((string) ($platformRole ?? '')) ?>角色，平台级配置仅站点所有者/管理员可修改。下方为只读展示。
            </div>
          <?php endif; ?>
          <div class="grid-2">
            <div class="field">
              <label for="plat-app-id">Meta App ID</label>
              <input type="text" id="plat-app-id" name="meta_app_id" value="<?= Str::h($platAppId) ?>"
                     placeholder="1234567890" autocomplete="off" <?= $canEditPlatform ? '' : 'disabled' ?>>
              <div class="hint">Meta 开发者应用的 App ID（数字串）。</div>
            </div>
            <div class="field">
              <label for="plat-app-secret">Meta App Secret</label>
              <input type="password" id="plat-app-secret" name="meta_app_secret" value=""
                     placeholder="<?= $platSecretSet ? '已保存（' . Str::h($platSecretMasked) . '，留空保持不变）' : '未设置' ?>"
                     autocomplete="new-password" <?= $canEditPlatform ? '' : 'disabled' ?>>
              <div class="hint"><?= $platSecretSet ? '已打码显示；留空保存则保持原值，填入新值则覆盖。' : '填入 App Secret 后保存。' ?></div>
            </div>
          </div>
          <div class="field">
            <label for="plat-redirect">Meta OAuth 回调地址（可选）</label>
            <input type="text" id="plat-redirect" name="meta_redirect_uri" value="<?= Str::h($platRedirect) ?>"
                   placeholder="<?= Str::h(AdsMeta::redirectUri()) ?>" autocomplete="off" <?= $canEditPlatform ? '' : 'disabled' ?>>
            <div class="hint">多域名/反代场景写死回调地址；留空则按访问域名自动算（当前默认 <?= Str::h(AdsMeta::redirectUri()) ?>）。</div>
          </div>
          <?php if ($canEditPlatform): ?>
            <button class="btn btn-primary" type="submit">保存平台级 Meta 配置</button>
          <?php endif; ?>
        </form>
      </div>
      </details>
    </div>
  </div>
</section>

<!-- 通知（系统 SMTP） -->
<section class="settings-panel" data-panel="notify" hidden>
  <?php $sm = (array) ($smtp ?? []); ?>
  <div class="card" id="notify" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>通知（系统 SMTP 发信）</h2>
      <span class="muted" style="font-size:12.5px">系统级配置 · 所有站点共用 · <a href="<?= Str::h($base) ?>/notifications">通知中心</a></span>
    </div>
    <form method="post" action="<?= Str::h($base) ?>/settings" class="card-pad">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input type="hidden" name="notify_form" value="1">
      <input type="hidden" name="smtp_enabled" value="0">
      <label class="checkbox" style="margin-bottom:var(--s3)"><input type="checkbox" name="smtp_enabled" value="1" style="width:auto" <?= !empty($sm['enabled']) ? 'checked' : '' ?>> 启用系统 SMTP 发信</label>
      <div class="grid-2">
        <div class="field">
          <label for="smtp-host">SMTP 主机</label>
          <input class="input" type="text" id="smtp-host" name="smtp_host" value="<?= Str::h((string) ($sm['host'] ?? '')) ?>" placeholder="smtp.example.com">
        </div>
        <div class="field">
          <label for="smtp-port">端口</label>
          <input class="input" type="number" id="smtp-port" name="smtp_port" value="<?= (int) ($sm['port'] ?? 587) ?>" min="1" max="65535">
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="smtp-enc">加密方式</label>
          <select class="input" id="smtp-enc" name="smtp_encryption">
            <?php foreach (['tls' => 'STARTTLS（587）', 'ssl' => 'SSL/TLS（465）', 'none' => '不加密（25）'] as $k => $lbl): ?>
              <option value="<?= $k ?>" <?= (string) ($sm['encryption'] ?? 'tls') === $k ? 'selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="smtp-from">发件邮箱</label>
          <input class="input" type="email" id="smtp-from" name="smtp_from_email" value="<?= Str::h((string) ($sm['from_email'] ?? '')) ?>" placeholder="no-reply@example.com">
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="smtp-user">用户名</label>
          <input class="input" type="text" id="smtp-user" name="smtp_username" value="<?= Str::h((string) ($sm['username'] ?? '')) ?>" autocomplete="off">
        </div>
        <div class="field">
          <label for="smtp-pass">密码 / 授权码（留空保持不变）</label>
          <input class="input" type="password" id="smtp-pass" name="smtp_password" value="" placeholder="<?= !empty($sm['password']) ? '已保存（留空保持不变）' : '' ?>" autocomplete="new-password">
        </div>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="smtp-fromname">发件人显示名（可选）</label>
          <input class="input" type="text" id="smtp-fromname" name="smtp_from_name" value="<?= Str::h((string) ($sm['from_name'] ?? '')) ?>" placeholder="vintedl">
        </div>
        <div class="field">
          <label for="smtp-timeout">连接超时（秒）</label>
          <input class="input" type="number" id="smtp-timeout" name="smtp_timeout" value="<?= (int) ($sm['timeout'] ?? 10) ?>" min="3" max="30">
        </div>
      </div>
      <div class="hint muted" style="margin-bottom:var(--s3)">
        <?= !empty($smtpReady)
            ? 'SMTP 已就绪：通知渠道的「邮件」类型会走这里发信。'
            : '尚未就绪：需启用并填写主机与发件邮箱。' ?>
        保存后到 <a href="<?= Str::h($base) ?>/notifications">通知中心</a> 建渠道并「发送测试」。
      </div>
      <button class="btn btn-primary" type="submit">保存通知设置</button>
    </form>
  </div>
</section>

<!-- API 令牌 -->
<section class="settings-panel" data-panel="tokens" hidden>
  <div class="card" id="tokens" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>API 令牌</h2>
      <span class="muted" style="font-size:12.5px">令牌绑定到当前站点，不能跨站使用</span>
    </div>

    <?php if (!empty($newToken)): ?>
      <div class="card-pad" style="background:#e9f7ef;border-bottom:1px solid var(--c-border)">
        <div style="font-weight:600;margin-bottom:var(--s2)">新令牌已创建，只显示这一次：</div>
        <div class="mono" style="background:#fff;border:1px solid var(--c-border);border-radius:6px;padding:10px;word-break:break-all"><?= Str::h($newToken) ?></div>
        <div class="hint muted" style="margin-top:var(--s2);font-size:12px">用法：<span class="mono">Authorization: Bearer &lt;token&gt;</span>；创建后自动停在「API 令牌」页</div>
      </div>
    <?php endif; ?>

    <?php if (!$tokens): ?>
      <div class="empty"><p>还没有令牌。创建一个，给智能体或脚本用。</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>名称</th><th style="width:220px">权限</th><th style="width:130px">最近使用</th><th style="width:120px">操作</th></tr></thead>
        <tbody>
        <?php foreach ($tokens as $t): ?>
          <tr>
            <td>
              <div><?= Str::h((string) $t['name']) ?></div>
              <div class="mono muted" style="font-size:11.5px"><?= Str::h((string) $t['prefix']) ?>… · 创建于 <?= Views::time((string) $t['created_at']) ?></div>
            </td>
            <td class="mono" style="font-size:11.5px"><?= Str::h(str_replace(' ', ', ', (string) $t['scopes'])) ?></td>
            <td class="muted"><?= $t['last_used_at'] ? Views::time((string) $t['last_used_at']) : '从未使用' ?></td>
            <td>
              <form method="post" action="<?= Str::h($base) ?>/settings/tokens/<?= Str::h((string) $t['id']) ?>/revoke" style="margin:0"
                    onsubmit="return confirm('吊销这个令牌？已接入的智能体会立即失去权限。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">吊销</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <form method="post" action="<?= Str::h($base) ?>/settings/tokens" class="card-pad" style="border-top:1px solid var(--c-border)">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="grid-2">
        <div class="field">
          <label for="t-name">令牌名称</label>
          <input type="text" id="t-name" name="name" placeholder="内容助手 / CI 脚本" required>
        </div>
        <div class="field">
          <label>权限范围</label>
          <div style="display:flex;flex-wrap:wrap;gap:var(--s3);padding-top:6px;align-items:center">
            <label class="checkbox" style="font-weight:500;margin-right:var(--s1)">
              <input type="checkbox" id="scope-all">
              <span style="font-size:12px">全选</span>
            </label>
            <?php foreach ($scopes as $sc): ?>
              <label class="checkbox"><input type="checkbox" class="scope-cb" name="scopes[]" value="<?= Str::h($sc) ?>" checked>
                <span class="mono" style="font-size:12px"><?= Str::h($sc) ?></span></label>
            <?php endforeach; ?>
          </div>
          <script>
            // 全选联动：勾「全选」→ 勾全部；取消任一 scope → 取消「全选」
            (function () {
              var all = document.getElementById('scope-all');
              var cbs = Array.prototype.slice.call(document.querySelectorAll('.scope-cb'));
              if (!all || !cbs.length) return;
              all.addEventListener('change', function () {
                cbs.forEach(function (cb) { cb.checked = all.checked; });
              });
              cbs.forEach(function (cb) {
                cb.addEventListener('change', function () {
                  all.checked = cbs.every(function (x) { return x.checked; });
                });
              });
            })();
          </script>
        </div>
      </div>
      <button class="btn btn-primary" type="submit">创建令牌</button>
    </form>
  </div>

  <div class="card">
    <div class="card-head"><h2>开发者文档</h2></div>
    <div class="card-pad" style="font-size:13px;line-height:1.95">
      <div>REST：<span class="mono">/api/v1/*</span>，需 <span class="mono">Authorization: Bearer</span> 与站点头 <span class="mono">X-Site-Id</span>。</div>
      <div>MCP：<span class="mono">POST /mcp</span>，JSON-RPC 2.0，工具清单见 <span class="mono">tools/list</span>。</div>
      <div>所有写操作先 <span class="mono">dry_run: true</span> 预演，再正式提交；每次响应都带 <span class="mono">X-Request-Id</span> 便于排查。</div>
    </div>
  </div>
</section>

<!-- 版本与更新 -->
<section class="settings-panel" data-panel="update" hidden>
  <div class="card" id="version" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>系统版本与更新</h2>
      <span class="muted" style="font-size:12.5px">实例级功能，与当前站点配置无关</span>
    </div>
    <div class="card-pad">
      <div class="grid-2">
        <div class="field">
          <label>当前版本</label>
          <div class="mono" style="font-size:15px;font-weight:600">v<?= Str::h($upCurrent) ?></div>
          <div class="hint">版本号取自仓库根目录 <span class="mono">VERSION</span>，与发布标签一一对应</div>
        </div>
        <div class="field">
          <label>自动安装</label>
          <div>
            <?php if ($upAuto): ?>
              <span class="badge badge-warn"><span class="dot"></span>已开启</span>
              <div class="hint">cron 调用更新命令时会自动安装新版本</div>
            <?php else: ?>
              <span class="badge badge-muted"><span class="dot"></span>已关闭（默认）</span>
              <div class="hint">cron 只检查不安装；如需开启，在 .env 设 <span class="mono">UPDATE_AUTO_INSTALL=true</span></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div style="display:flex;gap:var(--s2);flex-wrap:wrap;align-items:center;margin:var(--s2) 0 var(--s3)">
        <form method="post" action="<?= Str::h($base) ?>/settings/update-check" style="margin:0">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-primary btn-sm" type="submit">检查更新</button>
        </form>
        <a class="btn btn-sm" href="<?= Str::h($upReleases) ?>" target="_blank" rel="noopener">查看全部版本</a>
        <?php if ($lastChecked !== ''): ?>
          <span class="muted" style="font-size:12px">上次检查：<?= Str::h(str_replace(['T', '+00:00'], [' ', ' UTC'], $lastChecked)) ?></span>
        <?php endif; ?>
      </div>

      <?php if (!is_array($last)): ?>
        <div class="hint muted" style="margin-bottom:var(--s3)">点击「检查更新」从 GitHub Releases 读取最新版本、更新说明与下载入口。该操作只读，不会修改任何文件。</div>
      <?php elseif (!$lastOk): ?>
        <div style="background:#fdeaea;border:1px solid #f0c9c9;border-radius:8px;padding:var(--s3);margin-bottom:var(--s3)">
          <div style="color:var(--c-danger);font-weight:600;margin-bottom:var(--s1)">检查失败</div>
          <div style="font-size:13px"><?= Str::h((string) ($last['error'] ?? '未知错误')) ?></div>
        </div>
      <?php else: ?>
        <div style="border:1px solid var(--c-border);border-radius:8px;padding:var(--s3);margin-bottom:var(--s3)">
          <div style="display:flex;align-items:center;gap:var(--s2);flex-wrap:wrap;margin-bottom:var(--s2)">
            <strong>最新版本 v<?= Str::h($lastVer) ?></strong>
            <?php if ($lastHas): ?>
              <span class="badge badge-warn"><span class="dot"></span>有新版本可用</span>
            <?php else: ?>
              <span class="badge badge-success"><span class="dot"></span>已是最新</span>
            <?php endif; ?>
            <?php if (!empty($last['prerelease'])): ?>
              <span class="badge badge-muted">预发布</span>
            <?php endif; ?>
            <?php if (!empty($last['published_at'])): ?>
              <span class="muted" style="font-size:12px">发布于 <?= Str::h(substr((string) $last['published_at'], 0, 10)) ?></span>
            <?php endif; ?>
          </div>

          <?php if (trim((string) ($last['notes'] ?? '')) !== ''): ?>
            <div style="font-size:12.5px;font-weight:600;margin:var(--s2) 0 var(--s1)">更新说明</div>
            <div class="mono" style="background:#f7f8f9;border:1px solid var(--c-border);border-radius:6px;padding:10px;max-height:260px;overflow:auto;font-size:12px;line-height:1.6;white-space:pre-wrap"><?= Str::h((string) $last['notes']) ?></div>
          <?php endif; ?>

          <div style="display:flex;gap:var(--s2);flex-wrap:wrap;margin-top:var(--s3)">
            <?php if ($lastRelease !== ''): ?>
              <a class="btn btn-sm" href="<?= Str::h($lastRelease) ?>" target="_blank" rel="noopener">查看 Release 页面</a>
            <?php endif; ?>
            <?php if ($lastZip !== ''): ?>
              <a class="btn btn-sm" href="<?= Str::h($lastZip) ?>" rel="noopener">下载安装包<?php if (!empty($last['zip_size'])): ?>（<?= Str::h(Update::humanBytes((int) $last['zip_size'])) ?>）<?php endif; ?></a>
            <?php endif; ?>
            <?php if ($lastSha !== ''): ?>
              <a class="btn btn-sm" href="<?= Str::h($lastSha) ?>" rel="noopener">下载 SHA256 校验文件</a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <div style="background:#fdf4e7;border:1px solid #f2ddc0;border-radius:8px;padding:var(--s3);margin-bottom:var(--s3)">
        <div style="color:var(--c-warn);font-weight:600;margin-bottom:var(--s1)">覆盖风险提示（务必先读）</div>
        <div style="font-size:13px;line-height:1.7">
          安装更新会<strong>直接覆盖程序文件</strong>（<span class="mono">app/ views/ public/ bin/ migrations/ VERSION</span> 等）。
          系统会在安装前自动备份代码到 <span class="mono">backups/</span>、校验 SHA256、并在覆盖后执行数据库迁移；<strong>失败时只回滚代码</strong>，
          <strong>数据库结构变更不会自动回退</strong>。请先在低峰期手工备份 <span class="mono">data/app.sqlite</span>，再执行更新。
          如果你改动过源码或做过本地定制，更新会把它们覆盖掉。
        </div>
      </div>

      <?php if ($lastHas && $upZip): ?>
        <form method="post" action="<?= Str::h($base) ?>/settings/update-apply" style="margin:0"
              onsubmit="return confirm('将把 v<?= Str::h($upCurrent) ?> 覆盖升级到 v<?= Str::h($lastVer) ?>：程序文件会被覆盖（保留 .env 与 data/），确定继续？');">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <label class="checkbox" style="margin-bottom:var(--s2)">
            <input type="checkbox" name="confirm" value="yes" required>
            我已知晓<strong>覆盖风险</strong>，并已手工备份 <span class="mono">data/app.sqlite</span>
          </label>
          <button class="btn btn-danger btn-sm" type="submit">安装更新到 v<?= Str::h($lastVer) ?></button>
        </form>
      <?php elseif ($lastHas && !$upZip): ?>
        <div class="hint muted">服务器未启用 PHP zip 扩展，无法在后台安装更新，请在服务器上使用命令行更新。</div>
      <?php endif; ?>

      <div style="border-top:1px solid var(--c-border);margin-top:var(--s3);padding-top:var(--s3);font-size:12.5px;line-height:1.8">
        <div style="font-weight:600;margin-bottom:var(--s1)">服务器端更新（cron）</div>
        <div>
          只检查不安装（默认安全模式）：<span class="mono"> php bin/update.php --auto</span><br>
          手动安装最新版：<span class="mono"> php bin/update.php --apply --yes</span><br>
          自动安装需先在 .env 显式开启：<span class="mono">UPDATE_AUTO_INSTALL=true</span>
        </div>
        <div class="hint muted" style="margin-top:var(--s1)">
          cron 示例（每天 03:00 检查，开启自动安装后才会真正覆盖）：
          <span class="mono">0 3 * * * cd <?= Str::h(str_replace('\\', '/', (string) (defined('APP_ROOT') ? APP_ROOT : ''))) ?> &amp;&amp; <?= Str::h($upCli) ?> &gt;&gt; data/logs/update-cron.log 2&gt;&amp;1</span>
        </div>
      </div>
    </div>
  </div>
</section>

<script>
(function () {
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.settings-tab'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('.settings-panel'));
  function show(name) {
    tabs.forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === name); });
    panels.forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
  }
  tabs.forEach(function (b) {
    b.addEventListener('click', function () {
      var name = b.getAttribute('data-tab');
      show(name);
      if (history.replaceState) { history.replaceState(null, '', '#' + name); }
    });
  });
  var hash = (location.hash || '').replace('#', '');
  var alias = { version: 'update' };
  hash = alias[hash] || hash;
  var valid = hash && document.querySelector('.settings-panel[data-panel="' + hash + '"]');
  show(valid ? hash : 'basic');
})();
</script>
