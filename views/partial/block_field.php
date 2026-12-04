<?php
/** @var array $f 字段定义 @var mixed $val 当前值 */
$key = (string) $f['key'];
$type = (string) $f['type'];
$label = (string) ($f['label'] ?? $key);
$name = ($prefix ?? 'data') . '[' . $key . ']';
$val = $val ?? '';
?>
<label class="blk-field">
  <span class="blk-field-label"><?= Str::h($label) ?><?php if (!empty($f['required'])): ?><em class="blk-req">必填</em><?php endif; ?></span>
  <?php if ($type === 'textarea' || $type === 'richtext' || $type === 'html'): ?>
    <textarea name="<?= Str::h($name) ?>" rows="<?= $type === 'textarea' ? 3 : 6 ?>" spellcheck="false"><?= Str::h(is_string($val) ? $val : '') ?></textarea>
    <?php if ($type !== 'textarea'): ?><span class="blk-hint">可以写 HTML，保存时按白名单净化</span><?php endif; ?>
  <?php elseif ($type === 'boolean'): ?>
    <select name="<?= Str::h($name) ?>">
      <option value="0"<?= empty($val) ? ' selected' : '' ?>>否</option>
      <option value="1"<?= !empty($val) ? ' selected' : '' ?>>是</option>
    </select>
  <?php elseif ($type === 'select'): ?>
    <select name="<?= Str::h($name) ?>">
      <?php foreach ((array) ($f['options'] ?? []) as $ov => $ol): ?>
        <option value="<?= Str::h((string) $ov) ?>"<?= (string) $val === (string) $ov ? ' selected' : '' ?>><?= Str::h((string) $ol) ?></option>
      <?php endforeach; ?>
    </select>
  <?php elseif ($type === 'number'): ?>
    <input type="number" name="<?= Str::h($name) ?>" value="<?= Str::h(is_scalar($val) ? (string) $val : '') ?>"
           min="<?= (int) ($f['min'] ?? 0) ?>" max="<?= (int) ($f['max'] ?? 999) ?>">
  <?php elseif ($type === 'list'): ?>
    <?php
    $item = (array) ($f['item'] ?? []);
    $order = implode(' | ', array_map(static fn($x): string => (string) $x['label'], $item));
    $lines = [];
    if (is_array($val)) {
        foreach ($val as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($item as $sub) {
                $cells[] = (string) ($row[(string) $sub['key']] ?? '');
            }
            $lines[] = implode(' | ', $cells);
        }
    }
    ?>
    <textarea name="<?= Str::h($name) ?>" rows="3" spellcheck="false" placeholder="一行一条：<?= Str::h($order) ?>"><?= Str::h(implode("\n", $lines)) ?></textarea>
    <span class="blk-hint">一行一条，按这个顺序填：<?= Str::h($order) ?></span>
  <?php else: ?>
    <input type="text" name="<?= Str::h($name) ?>" value="<?= Str::h(is_scalar($val) ? (string) $val : '') ?>"
           <?php if ($type === 'image' || $type === 'url'): ?>placeholder="<?= $type === 'image' ? '图片地址，或在媒体库里复制链接' : 'https://… 或 /page' ?>"<?php endif; ?>>
  <?php endif; ?>
</label>
