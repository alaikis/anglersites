<?php
/**
 * 前台搜索结果页：/search?q=keyword
 * @var array $site @var string $q @var array $entries @var array $media @var bool $fts
 */
$resBase = 'https://' . (string) (($_SERVER['HTTP_HOST'] ?? '') ?: ($site['slug'] ?? ''));
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= Str::h($q) ?> - 搜索 - <?= Str::h((string) $site['name']) ?></title>
<meta name="description" content="搜索「<?= Str::h($q) ?>」在 <?= Str::h((string) $site['name']) ?> 的站内结果">
<?php if (($site['indexable'] ?? '1') === '0'): ?><meta name="robots" content="noindex"><?php endif; ?>
<style>
  body{font:15px/1.7 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif;margin:0;background:#f6f7f9;color:#1a1d21}
  .wrap{max-width:760px;margin:0 auto;padding:32px 16px}
  h1{font-size:22px;margin:0 0 4px}
  .sub{color:#6b7280;font-size:13px;margin:0 0 24px}
  .result{background:#fff;border:1px solid #e6e8eb;border-radius:10px;padding:16px 18px;margin-bottom:12px}
  .result h2{font-size:16px;margin:0 0 4px}
  .result h2 a{color:#2563eb;text-decoration:none}
  .result h2 a:hover{text-decoration:underline}
  .result .snip{color:#4b5563;font-size:13.5px;margin:4px 0}
  .result .meta{color:#9ca3af;font-size:12px}
  .media{display:flex;align-items:center;gap:10px}
  mark{background:#fef08a;color:inherit;padding:0 2px;border-radius:2px}
  .empty{text-align:center;color:#6b7280;padding:40px 0}
  .badge{display:inline-block;font-size:11px;padding:2px 8px;border-radius:10px;background:#eef2ff;color:#4338ca;margin-left:8px}
</style>
</head>
<body>
<div class="wrap">
  <h1>搜索“<?= Str::h($q) ?>”<?php if ($fts): ?><span class="badge">全文索引</span><?php else: ?><span class="badge">兼容模式</span><?php endif; ?></h1>
  <p class="sub"><?= count($entries) ?> 条内容 · <?= count($media) ?> 个媒体资产（<?= Str::h((string) $site['name']) ?>）</p>

  <?php if (!$entries && !$media): ?>
    <div class="empty">没有与“<?= Str::h($q) ?>”相关的内容。</div>
  <?php endif; ?>

  <?php foreach ($entries as $i => $e): $data = json_decode((string) $e['data_json'], true) ?: []; $title = (string) ($data['title'] ?? $e['slug']); $slug = (string) ($e['slug'] ?? ''); $href = $slug !== '' ? '/' . rawurlencode($slug) : '#'; ?>
    <div class="result">
      <h2><a href="<?= Str::h($href) ?>"><?= Str::h($title) ?></a></h2>
      <?php if (!empty($e['snip'])): ?><div class="snip"><?= Str::h((string) $e['snip']) ?></div><?php endif; ?>
      <div class="meta">/<?= Str::h((string) $e['slug']) ?> · <?= $e['status'] ?></div>
    </div>
  <?php endforeach; ?>

  <?php if ($media): ?>
    <h2 style="font-size:15px;margin:24px 0 12px;color:#374151">媒体资产</h2>
    <?php foreach ($media as $m): ?>
      <div class="result media">
        <div style="flex:1">
          <div style="font-weight:500"><?= Str::h((string) $m['name']) ?></div>
          <?php if (!empty($m['snip'])): ?><div class="snip"><?= Str::h((string) $m['snip']) ?></div><?php endif; ?>
          <div class="meta"><?= Str::h((string) $m['mime']) ?> · /<?= Str::h((string) $m['ref']) ?></div>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

  <p style="margin-top:32px;text-align:center"><a href="/" style="color:#6b7280;font-size:13px">返回首页</a></p>
</div>
</body>
</html>
