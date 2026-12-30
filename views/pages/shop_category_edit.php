<?php
/** @var array $site */ /** @var ?array $category */ /** @var array $parents */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$isEdit = $category !== null;
$name = (string) ($category['name'] ?? '');
$slug = (string) ($category['slug'] ?? '');
$parentId = (string) ($category['parent_id'] ?? '');
$desc = (string) ($category['description'] ?? '');
$sort = (string) ($category['sort_order'] ?? '0');
$enabled = $isEdit ? !empty($category['enabled']) : true;
$parents = is_array($parents ?? null) ? $parents : [];
$selfId = (string) ($category['id'] ?? '');
?>
<div class="page-head">
  <div>
    <h1><?= $isEdit ? '编辑分类' : '新建分类' ?></h1>
    <div class="sub"><?= $isEdit ? '保存后前台 /shop/category/' . Str::h($slug) . ' 即刻生效。' : '分类树（父子关系）；商品单归属一个分类。' ?></div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/categories">← 返回分类</a>
  </div>
</div>

<form method="post" class="card" action="<?= $isEdit ? $base . '/shop/categories/' . rawurlencode($selfId) : $base . '/shop/categories/new' ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label for="c-name">名称</label>
        <input type="text" id="c-name" name="name" value="<?= Str::h($name) ?>" required maxlength="100">
      </div>
      <div class="field">
        <label for="c-slug">路径标识</label>
        <input type="text" id="c-slug" name="slug" value="<?= Str::h($slug) ?>" pattern="[a-z0-9\-]+" placeholder="留空按名称生成">
        <div class="hint">小写字母、数字、连字符；留空按名称生成；冲突自动加序号。</div>
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="c-parent">父分类</label>
        <select id="c-parent" name="parent_id">
          <option value="">（顶级分类）</option>
          <?php foreach ($parents as $p): ?>
            <?php if ((string) $p['id'] === $selfId) { continue; } ?>
            <option value="<?= Str::h((string) $p['id']) ?>" <?= (string) $p['id'] === $parentId ? 'selected' : '' ?>>
              <?= Str::h(str_repeat('　', (int) ($p['depth'] ?? 0)) . (string) $p['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="c-sort">排序（小先出）</label>
        <input type="number" id="c-sort" name="sort_order" value="<?= Str::h($sort) ?>">
      </div>
    </div>
    <div class="field">
      <label for="c-desc">描述</label>
      <textarea id="c-desc" name="description" rows="3" maxlength="500"><?= Str::h($desc) ?></textarea>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
        <span>启用（前台可见）</span>
      </label>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit"><?= $isEdit ? '保存分类' : '创建分类' ?></button>
    <a class="btn" href="<?= $base ?>/shop/categories">取消</a>
  </div>
</form>
