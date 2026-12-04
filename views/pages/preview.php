<?php
/** @var array $site */
/** @var array $user */
/** @var bool $enabled */
/** @var bool $canPreview */
/** @var array $presets */
/** @var array $overrides */
/** @var string $path */
/** @var string $previewUrl */
/** @var array $diag */
$base = '/admin/s/' . $site['slug'];
$geoBits = [];
foreach (['country' => '国家', 'region' => '省/州', 'city' => '城市'] as $k => $label) {
    if (!empty($overrides[$k])) {
        $geoBits[] = $label . ' ' . $overrides[$k];
    }
}
$groups = [
    'souls' => '灵魂（访客人格）',
    'entry' => '整页分身',
    'block' => '块级分身',
    'tag' => '模板标签分身',
    'field' => '字段变体',
];
$renderItems = static function (array $items): void {
    foreach ($items as $it) {
        $conditional = !empty($it['conditional']);
        $matched = !empty($it['matched']);
        $status = (string) ($it['status'] ?? '');
        $tone = 'badge-muted';
        $word = '无条件生效';
        if ($conditional) {
            $tone = $matched ? 'badge-success' : 'badge-muted';
            $word = $matched ? '命中' : '未命中';
        }
        if ($status !== '' && $status !== 'active' && $status !== 'enabled') {
            $tone = 'badge-warn';
            $word .= ' · ' . $status;
        }
        $fails = [];
        foreach ((array) ($it['detail'] ?? []) as $d) {
            if (empty($d['hit'])) {
                $fails[] = (string) $d['field'] . ' ' . (string) $d['op'] . ' ' . (string) $d['want'] . '（实际 ' . (string) $d['got'] . '）';
            }
        }
        echo '<div style="padding:10px 0;border-bottom:1px solid var(--c-border)">';
        echo '<div class="row" style="justify-content:space-between;gap:var(--s2)"><strong>' . Str::h((string) ($it['label'] ?? '')) . '</strong>';
        echo '<span class="badge ' . $tone . '">' . Str::h($word) . '</span></div>';
        if (!empty($it['text'])) {
            echo '<div class="hint" style="white-space:pre-wrap;margin-top:4px"><code>' . Str::h((string) $it['text']) . '</code></div>';
        }
        if ($fails !== []) {
            echo '<div class="hint" style="margin-top:4px">卡在：' . Str::h(implode('；', $fails)) . '</div>';
        }
        echo '</div>';
    }
};
?>
<div class="page-head">
  <div>
    <h1>测试面板</h1>
    <p class="sub">用模拟访客的身份看前台会渲染成哪一版，只读复算，不写统计、不动真实实验桶。</p>
  </div>
  <span class="badge <?= $enabled ? 'badge-success' : 'badge-muted' ?>"><?= $enabled ? '已开启' : '未开启' ?></span>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="row" style="justify-content:space-between;gap:var(--s4);align-items:flex-start">
    <div>
      <h2 style="margin-top:0">面板开关</h2>
      <p class="hint" style="margin-bottom:0">默认关闭。开启后只有站点所有者和管理员带签名链接才能进入预览态，访客拿不到也不会被影响。</p>
    </div>
    <form method="post" action="<?= $base ?>/preview/toggle">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
      <button class="btn <?= $enabled ? 'btn-danger' : 'btn-primary' ?>" type="submit"><?= $enabled ? '关闭面板' : '开启面板' ?></button>
    </form>
  </div>
</div>

<?php if (!$enabled): ?>
  <div class="alert alert-error">面板还没开。开启后才能生成预览链接看渲染结果。</div>
<?php else: ?>
  <div class="card" style="margin-bottom:var(--s4)">
    <h2 style="margin-top:0">模拟访客</h2>
    <form method="get" action="<?= $base ?>/preview" id="pv-form">
      <div class="field">
        <label for="path">要预览的路径</label>
        <input type="text" id="path" name="path" value="<?= Str::h($path) ?>" placeholder="/">
        <div class="hint">例如首页 <code>/</code>、文章页 <code>/p/xxx</code>、分类页 <code>/t/tag/xxx</code>。</div>
      </div>

      <div class="field">
        <label>快捷预设（点一下填入下面字段）</label>
        <div class="row" style="gap:var(--s2);flex-wrap:wrap">
          <?php foreach ($presets as $key => $p): ?>
            <button type="button" class="btn btn-sm pv-preset" data-o="<?= Str::h(json_encode($p['o'], JSON_UNESCAPED_UNICODE)) ?>"><?= Str::h((string) $p['label']) ?></button>
          <?php endforeach; ?>
          <button type="button" class="btn btn-sm" id="pv-clear">清空</button>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:var(--s3)">
        <?php
          $inputs = [
              'address' => ['国家代码', 'country', 'US'],
              'region' => ['省 / 州', 'region', 'California'],
              'city' => ['城市', 'city', 'San Francisco'],
              'device' => ['设备', 'device', 'mobile'],
              'os' => ['系统', 'os', 'iOS'],
              'browser' => ['浏览器', 'browser', 'Safari'],
              'language' => ['语言', 'language', 'en-US'],
              'referrer_host' => ['来源域名', 'referrer_host', 'www.google.com'],
              'utm_source' => ['UTM source', 'utm_source', 'google'],
              'utm_medium' => ['UTM medium', 'utm_medium', 'cpc'],
              'utm_campaign' => ['UTM campaign', 'utm_campaign', ''],
              'entry_tag' => ['入口标签', 'entry_tag', ''],
              'bucket' => ['实验桶 0-99', 'bucket', '50'],
          ];
        ?>
        <?php foreach ($inputs as $meta): ?>
          <?php $name = 'o_' . $meta[1]; ?>
          <div class="field" data-field="<?= Str::h($meta[1]) ?>">
            <label for="<?= Str::h($name) ?>"><?= Str::h($meta[0]) ?></label>
            <input type="text" id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" value="<?= Str::h((string) ($overrides[$meta[1]] ?? '')) ?>" placeholder="<?= Str::h($meta[2]) ?>">
          </div>
        <?php endforeach; ?>
        <div class="field" data-field="is_new_visitor">
          <label for="o_is_new_visitor">新访客</label>
          <?php $nv = $overrides['is_new_visitor'] ?? null; ?>
          <select id="o_is_new_visitor" name="o_is_new_visitor">
            <option value="">不模拟</option>
            <option value="1" <?= $nv === true ? 'selected' : '' ?>>是新访客</option>
            <option value="0" <?= $nv === false ? 'selected' : '' ?>>是老访客</option>
          </select>
        </div>
      </div>

      <div class="row" style="gap:var(--s2);margin-top:var(--s3)">
        <button class="btn btn-primary" type="submit">重新诊断</button>
        <?php if ($previewUrl !== ''): ?>
          <a class="btn" href="<?= Str::h($previewUrl) ?>" target="_blank" rel="noopener">打开预览页</a>
        <?php endif; ?>
      </div>
      <p class="hint" style="margin-bottom:0">
        当前模拟：<?= $geoBits === [] ? '未指定地区' : Str::h(implode(' · ', $geoBits)) ?>
        <?= !empty($overrides['device']) ? ' · 设备 ' . Str::h((string) $overrides['device']) : '' ?>
        <?= !empty($overrides['language']) ? ' · 语言 ' . Str::h((string) $overrides['language']) : '' ?>
        · 预览链接 30 分钟有效
      </p>
    </form>
  </div>

  <?php if (!$canPreview): ?>
    <div class="alert alert-error">当前账号不是站点所有者或管理员，看不了诊断结果。</div>
  <?php elseif ($diag === []): ?>
    <div class="card"><p class="hint" style="margin:0">没有可诊断的内容。</p></div>
  <?php else: ?>
    <div class="card" style="margin-bottom:var(--s4)">
      <h2 style="margin-top:0">合规门禁</h2>
      <?php $gd = (string) ($diag['gate']['decision'] ?? 'allow'); ?>
      <p>
        <span class="badge <?= $gd === 'allow' ? 'badge-success' : 'badge-danger' ?>"><?= $gd === 'allow' ? '放行' : '拦截' ?></span>
        <span class="hint"><?= Str::h((string) ($diag['gate']['reason'] ?? '')) ?></span>
      </p>
      <p class="hint" style="margin-bottom:0">
        站点评级 <?= Str::h((string) (($diag['gate']['rating'] ?? '') ?: '未设置')) ?>
        · 地区策略 <?= Str::h((string) (($diag['gate']['geo_mode'] ?? '') ?: '未设置')) ?>
      </p>
    </div>

    <?php foreach ($groups as $key => $label): ?>
      <?php $items = (array) ($diag[$key] ?? []); ?>
      <div class="card" style="margin-bottom:var(--s4)">
        <h2 style="margin-top:0"><?= Str::h($label) ?><span class="hint"> · <?= count($items) ?> 条</span></h2>
        <?php if ($items === []): ?>
          <p class="hint" style="margin:0">这个站点还没有配置。</p>
        <?php else: ?>
          <?php $renderItems($items); ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>

<script>
(function () {
  var form = document.getElementById('pv-form');
  if (!form) return;
  var clearAll = function () {
    form.querySelectorAll('input[type=text], select').forEach(function (el) {
      if (el.id === 'path') return;
      el.value = '';
    });
  };
  form.querySelectorAll('.pv-preset').forEach(function (btn) {
    btn.addEventListener('click', function () {
      clearAll();
      var o = JSON.parse(btn.getAttribute('data-o') || '{}');
      Object.keys(o).forEach(function (k) {
        var el = document.getElementById('o_' + k);
        if (!el) return;
        if (k === 'is_new_visitor') {
          el.value = o[k] ? '1' : '0';
        } else {
          el.value = o[k];
        }
      });
    });
  });
  var c = document.getElementById('pv-clear');
  if (c) c.addEventListener('click', clearAll);
})();
</script>
