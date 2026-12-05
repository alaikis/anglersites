<?php
/** 统一空态组件
 * @var string $title
 * @var string $desc
 * @var ?array $cta  ['href'=>..., 'label'=>...]
 */
$title = $title ?? '暂无数据';
$desc = $desc ?? '';
$cta = $cta ?? null;
?>
<div class="card empty">
  <h3><?= Str::h($title) ?></h3>
  <?php if ($desc !== ''): ?><p><?= Str::h($desc) ?></p><?php endif; ?>
  <?php if (is_array($cta) && !empty($cta['href'])): ?>
    <p style="margin-top:var(--s3)"><a class="btn btn-sm btn-primary" href="<?= Str::h((string) $cta['href']) ?>"><?= Str::h((string) ($cta['label'] ?? '去添加')) ?></a></p>
  <?php endif; ?>
</div>
