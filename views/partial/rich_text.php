<?php
declare(strict_types=1);
/**
 * 富文本编辑区：可视化工具条 + contenteditable，提交时把 HTML 同步到隐藏域。
 * 变量：$name 表单字段名；$value 现有内容（字符串）
 */
$rtName = (string) ($name ?? 'content');
$rtValue = $value ?? '';
if (is_array($rtValue)) {
    $rtValue = (string) json_encode($rtValue, JSON_UNESCAPED_UNICODE);
}
$rtValue = (string) $rtValue;
$looksHtml = (bool) preg_match('#</?(p|h2|h3|h4|ul|ol|li|blockquote|strong|em|a|br|code|pre)\b#i', $rtValue);
$rtHtml = $rtValue === ''
    ? ''
    : ($looksHtml ? $rtValue : nl2br(Str::h($rtValue)));
?>
<div class="rich-text" data-rich-text>
  <div class="rt-toolbar">
    <button type="button" class="rt-btn" data-rt-cmd="bold" title="粗体"><b>B</b></button>
    <button type="button" class="rt-btn" data-rt-cmd="italic" title="斜体"><i>I</i></button>
    <button type="button" class="rt-btn" data-rt-cmd="formatBlock:h2" title="二级标题">H2</button>
    <button type="button" class="rt-btn" data-rt-cmd="formatBlock:p" title="正文段落">P</button>
    <button type="button" class="rt-btn" data-rt-cmd="insertUnorderedList" title="无序列表">• 列表</button>
    <button type="button" class="rt-btn" data-rt-cmd="link" title="插入链接">链接</button>
    <button type="button" class="rt-btn" data-rt-cmd="removeFormat" title="清除格式">清除</button>
    <span class="hint">粘贴进来的样式会被服务端白名单清洗，只保留基础标签。</span>
  </div>
  <div class="rt-body" contenteditable="true" spellcheck="false" data-rt-body><?= $rtHtml ?></div>
  <input type="hidden" name="<?= Str::h($rtName) ?>" value="<?= Str::h($rtValue) ?>" data-rt-input>
</div>
