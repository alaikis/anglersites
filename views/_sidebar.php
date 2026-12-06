<?php
/**
 * 后台侧边栏菜单渲染（分组 + 图标）
 * 依赖：$active（当前页 key）、$navTop / $navGroups（来自 views/_nav.php）
 * 图标：<use href="#i-<icon>"> 引用 views/_icons.php 的 sprite
 */
?>
  <aside class="sidebar" id="sidebar">
    <?php foreach ($navTop as $n): ?>
      <a class="nav-item <?= $active === $n['key'] ? 'active' : '' ?>" href="<?= Str::h($n['href']) ?>" title="<?= Str::h($n['label']) ?>">
        <svg class="nav-icon" aria-hidden="true" focusable="false"><use href="#i-<?= Str::h($n['icon']) ?>"></use></svg>
        <span class="nav-text"><?= Str::h($n['label']) ?></span>
      </a>
    <?php endforeach; ?>
    <?php foreach ($navGroups as $g): ?>
      <?php
        $groupActive = false;
        foreach ($g['items'] as $n) {
            if ($active === $n['key']) { $groupActive = true; break; }
        }
      ?>
      <div class="nav-group<?= $groupActive ? ' has-active' : '' ?>" data-group="<?= Str::h($g['key']) ?>">
        <button class="nav-group-head" type="button" aria-expanded="true" title="<?= Str::h($g['label']) ?>">
          <svg class="nav-icon nav-group-icon" aria-hidden="true" focusable="false"><use href="#i-<?= Str::h($g['icon'] ?? 'file') ?>"></use></svg>
          <span class="nav-group-label"><?= Str::h($g['label']) ?></span>
          <span class="nav-group-chev" aria-hidden="true">▾</span>
        </button>
        <div class="nav-group-body">
          <?php foreach ($g['items'] as $n): ?>
            <a class="nav-item <?= $active === $n['key'] ? 'active' : '' ?>" href="<?= Str::h($n['href']) ?>" title="<?= Str::h($n['label']) ?>"<?= !empty($n['external']) ? ' target="_blank" rel="noopener"' : '' ?>>
              <svg class="nav-icon" aria-hidden="true" focusable="false"><use href="#i-<?= Str::h($n['icon']) ?>"></use></svg>
              <span class="nav-text"><?= Str::h($n['label']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </aside>
