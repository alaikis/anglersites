<?php
/**
 * 可视化字段编辑器（内容类型里的字段结构）
 * 用法：Views::render('partial/field_editor', ['rows' => $collection['fields'] ?? [], 'types' => $types])
 * 提交方式：fields[i][slug] / [label] / [type] / [required]，后端走 Collections::syncFields()
 * @var array $rows
 * @var array $types
 */
$rows = $rows ?? [];
$types = $types ?: ['string', 'text', 'number', 'boolean', 'datetime', 'select', 'reference', 'slug', 'portableText', 'json', 'media'];
$types = array_values($types);

$typeLabels = [
    'string' => '字符串 string',
    'text' => '富文本 text',
    'number' => '数字 number',
    'boolean' => '布尔 boolean',
    'datetime' => '日期时间 datetime',
    'select' => '下拉单选 select',
    'radio' => '单选 radio',
    'multi_select' => '多选 multi_select',
    'reference' => '引用 reference',
    'slug' => '别名 slug',
    'portableText' => '块正文 portableText',
    'json' => 'JSON',
    'media' => '媒体 media',
];
$renderRow = static function (string $idx, array $f) use ($types, $typeLabels): string {
    $typeOpts = '';
    foreach ($types as $t) {
        $sel = ((string) ($f['type'] ?? '') === $t) ? ' selected' : '';
        $typeOpts .= '<option value="' . Str::h($t) . '"' . $sel . '>' . Str::h($typeLabels[$t] ?? $t) . '</option>';
    }
    $choicesRaw = '';
    if (!isset($f['choices']) && !empty($f['options_json'])) {
        $decodedOpts = json_decode((string) $f['options_json'], true);
        if (is_array($decodedOpts) && isset($decodedOpts['choices'])) {
            $f['choices'] = $decodedOpts['choices'];
        }
    }
    if (is_array($f['choices'] ?? null)) {
        $parts = [];
        foreach ($f['choices'] as $ch) {
            if (is_array($ch)) {
                $cv = (string) ($ch['value'] ?? '');
                $cl = (string) ($ch['label'] ?? $cv);
            } else {
                $cv = (string) $ch;
                $cl = $cv;
            }
            if ($cv !== '') {
                $parts[] = $cv === $cl ? $cv : ($cv . '|' . $cl);
            }
        }
        $choicesRaw = implode("\n", $parts);
    } elseif (is_string($f['choices'] ?? null)) {
        $choicesRaw = $f['choices'];
    }
    $isChoice = in_array((string) ($f['type'] ?? ''), ['select', 'radio', 'multi_select'], true);
    return '<div class="field-row" data-field-row>'
        . '<input type="text" name="fields[' . $idx . '][slug]" value="' . Str::h((string) ($f['slug'] ?? '')) . '" placeholder="field_slug" spellcheck="false">'
        . '<input type="text" name="fields[' . $idx . '][label]" value="' . Str::h((string) ($f['label'] ?? '')) . '" placeholder="显示名">'
        . '<select name="fields[' . $idx . '][type]">' . $typeOpts . '</select>'
        . '<input type="text" name="fields[' . $idx . '][choices]" value="' . Str::h($choicesRaw) . '" placeholder="' . ($isChoice ? '选项：值|标签，逗号分隔' : '选项（select/radio/multi_select 用）') . '" title="下拉/单选/多选的选项，多项用英文逗号分隔：值|标签">'
        . '<label class="field-chk"><input type="hidden" name="fields[' . $idx . '][required]" value="0">'
        . '<input type="checkbox" name="fields[' . $idx . '][required]" value="1"' . ((int) ($f['required'] ?? 0) === 1 ? ' checked' : '') . '> 必填</label>'
        . '<button type="button" class="btn btn-sm btn-ghost" data-field-up title="上移">↑</button>'
        . '<button type="button" class="btn btn-sm btn-ghost" data-field-down title="下移">↓</button>'
        . '<button type="button" class="btn btn-sm btn-ghost" data-field-del title="删除该字段">×</button>'
        . '</div>';
};
?>
<div class="field-editor" data-field-editor>
  <div class="field-editor-head">
    <span>字段标识</span><span>显示名</span><span>类型</span><span>选项（值|标签）</span><span>必填</span><span class="col-actions">顺序 / 删除</span>
  </div>
  <div data-field-rows>
    <?php if ($rows): ?>
      <?php $i = 0; foreach ($rows as $f): ?>
        <?= $renderRow((string) $i, $f) ?>
      <?php $i++; endforeach; ?>
    <?php endif; ?>
  </div>
  <div class="row" style="gap:var(--s2);margin-top:var(--s3)">
    <button type="button" class="btn btn-sm" data-field-add>+ 添加字段</button>
    <span class="hint" style="margin:0">字段标识建议用下划线；改标识等于新建字段，原数据仍留在文章里但不再显示。</span>
  </div>
  <template data-field-template><?= $renderRow('__i__', []) ?></template>
</div>
