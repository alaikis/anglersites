<?php
declare(strict_types=1);
/**
 * 块编辑器（类似古登堡的区块式正文编辑）
 * 变量：$name 表单字段名；$value 现有内容（blocks 数组 / JSON 字符串 / 老纯文本）
 * 提交格式：隐藏域里放 blocks JSON，前端由 admin.js 实时同步
 */
$beName = (string) ($name ?? 'blocks');
$beValue = $value ?? [];
if (is_string($beValue)) {
    $decoded = json_decode(trim($beValue), true);
    if (is_array($decoded)) {
        $beValue = $decoded;
    } elseif (trim($beValue) !== '') {
        $beValue = [['type' => 'paragraph', 'text' => $beValue]];
    } else {
        $beValue = [];
    }
}
if (!is_array($beValue)) {
    $beValue = [];
}
$beValue = array_values($beValue);
$beJson = (string) json_encode($beValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<div class="block-editor" data-block-editor>
  <input type="hidden" name="<?= Str::h($beName) ?>" value="<?= Str::h($beJson) ?>" data-be-input>
  <div class="be-blocks" data-be-blocks></div>
  <div class="be-foot">
    <button class="btn btn-sm" type="button" data-be-add>+ 添加区块</button>
    <div class="be-menu" data-be-menu hidden>
      <button type="button" class="be-menu-item" data-be-new="paragraph"><b>段落</b><span>普通正文</span></button>
      <button type="button" class="be-menu-item" data-be-new="h2"><b>二级标题</b><span>章节标题</span></button>
      <button type="button" class="be-menu-item" data-be-new="h3"><b>三级标题</b><span>小节标题</span></button>
      <button type="button" class="be-menu-item" data-be-new="quote"><b>引用</b><span>引述一段话</span></button>
      <button type="button" class="be-menu-item" data-be-new="ul"><b>无序列表</b><span>一行一项</span></button>
      <button type="button" class="be-menu-item" data-be-new="ol"><b>有序列表</b><span>一行一项</span></button>
      <button type="button" class="be-menu-item" data-be-new="code"><b>代码块</b><span>等宽显示</span></button>
      <button type="button" class="be-menu-item" data-be-new="image"><b>图片</b><span>用媒体库 ID</span></button>
      <button type="button" class="be-menu-item" data-be-new="hr"><b>分隔线</b><span>视觉分隔</span></button>
    </div>
    <span class="hint">行内富文本：<code>**粗体**</code> <code>*斜体*</code> <code>`代码`</code> <code>[文字](链接)</code>；空段落里输入 <code>/h2</code> 可直接切换区块类型。</span>
  </div>
</div>
