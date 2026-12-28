<?php
/**
 * 后台侧边栏菜单渲染（分组 + 图标）
 * 依赖：$active（当前页 key）、$navTop / $navGroups（来自 views/_nav.php）
 * 图标：<use href="#i-<icon>"> 引用 views/_icons.php 的 sprite
 */

// 扩展经 Hooks::filter 注入后做轻量归一化：缺 key/href 的项丢弃，缺 icon/label 兜底，避免空白项/报错。
$sidebarCleanItems = static function ($items): array {
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    foreach ($items as $n) {
        if (!is_array($n)) {
            continue;
        }
        $key = trim((string) ($n['key'] ?? ''));
        $href = trim((string) ($n['href'] ?? ''));
        if ($key === '' || $href === '') {
            continue;
        }
        $label = trim((string) ($n['label'] ?? ''));
        $icon = trim((string) ($n['icon'] ?? ''));
        $n['key'] = $key;
        $n['href'] = $href;
        $n['label'] = $label !== '' ? $label : $key;
        $n['icon'] = $icon !== '' ? $icon : 'file';
        $out[] = $n;
    }
    return $out;
};

$sidebarTop = $sidebarCleanItems($navTop ?? []);
$sidebarGroups = [];
foreach (is_array($navGroups ?? []) ? $navGroups : [] as $g) {
    if (!is_array($g)) {
        continue;
    }
    $gKey = trim((string) ($g['key'] ?? ''));
    $items = $sidebarCleanItems($g['items'] ?? []);
    if ($gKey === '' || $items === []) {
        continue;
    }
    $gLabel = trim((string) ($g['label'] ?? ''));
    $gIcon = trim((string) ($g['icon'] ?? ''));
    $g['key'] = $gKey;
    $g['label'] = $gLabel !== '' ? $gLabel : $gKey;
    $g['icon'] = $gIcon !== '' ? $gIcon : 'file';
    $g['items'] = $items;
    $sidebarGroups[] = $g;
}

$sidebarRenderItem = static function (array $n) use ($active): string {
    $isActive = ($n['key'] === $active);
    $ext = !empty($n['external']) ? ' target="_blank" rel="noopener"' : '';
    return '<a class="nav-item' . ($isActive ? ' active' : '') . '"'
        . ' href="' . Str::h($n['href']) . '"'
        . ' title="' . Str::h($n['label']) . '"'
        . ' aria-label="' . Str::h($n['label']) . '"'
        . ($isActive ? ' aria-current="page"' : '')
        . $ext . '>'
        . '<svg class="nav-icon" aria-hidden="true" focusable="false"><use href="#i-' . Str::h($n['icon']) . '"></use></svg>'
        . '<span class="nav-text">' . Str::h($n['label']) . '</span>'
        . '</a>';
};
?>
  <aside class="sidebar" id="sidebar" aria-label="后台导航" data-site="<?= Str::h((string) ($site['slug'] ?? '')) ?>">
    <?php foreach ($sidebarTop as $n): ?>
      <?= $sidebarRenderItem($n) ?>

    <?php endforeach; ?>
    <?php foreach ($sidebarGroups as $g): ?>
      <?php
        $groupActive = false;
        foreach ($g['items'] as $n) {
            if ($active === $n['key']) { $groupActive = true; break; }
        }
        $bodyId = 'nav-group-body-' . preg_replace('/[^a-z0-9_-]/i', '-', $g['key']);
      ?>
      <div class="nav-group<?= $groupActive ? ' has-active' : '' ?>" data-group="<?= Str::h($g['key']) ?>">
        <button class="nav-group-head" type="button" aria-expanded="true" aria-controls="<?= Str::h($bodyId) ?>" aria-label="<?= Str::h($g['label']) ?>" title="<?= Str::h($g['label']) ?>">
          <svg class="nav-icon nav-group-icon" aria-hidden="true" focusable="false"><use href="#i-<?= Str::h($g['icon']) ?>"></use></svg>
          <span class="nav-group-label"><?= Str::h($g['label']) ?></span>
          <span class="nav-group-chev" aria-hidden="true">▾</span>
        </button>
        <div class="nav-group-body" id="<?= Str::h($bodyId) ?>">
          <?php foreach ($g['items'] as $n): ?>
            <?= $sidebarRenderItem($n) ?>

          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </aside>
