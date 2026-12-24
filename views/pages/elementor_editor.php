<?php
/** @var string $mode */
/** @var array $entity */
/** @var array $doc */
/** @var array $settings */
/** @var array $tokens */
/** @var int $rev */
/** @var string $saveUrl */
/** @var string $renderUrl */
/** @var string $configUrl */
/** @var string $previewUrl */
/** @var string $revisionsUrl */
/** @var string $backUrl */
/** @var string $title */
/** @var string $csrf */
/** @var bool $canPublish */
/** @var array $previewUrls */
/** @var array $site */
/** @var array $context */
/** @var ?string $canvasHtml */

$mode = isset($mode) && is_string($mode) ? $mode : 'page_design';
$entity = is_array($entity ?? null) ? $entity : [];
$doc = is_array($doc ?? null) ? $doc : ['version' => 2, 'sections' => []];
$settings = is_array($settings ?? null) ? $settings : [];
$site = is_array($site ?? null) ? $site : ['id' => '', 'slug' => '', 'name' => ''];
$siteId = (string) ($site['id'] ?? '');
$base = (string) ($site['slug'] ?? '') !== '' ? '/admin/s/' . rawurlencode((string) $site['slug']) : '';
$tokens = is_array($tokens ?? null)
    ? $tokens
    : (class_exists('DesignTokens') ? DesignTokens::resolve($siteId, $settings) : []);
$rev = isset($rev) && is_numeric($rev) ? (int) $rev : 1;
$saveUrl = isset($saveUrl) && is_string($saveUrl) ? $saveUrl : ($base !== '' ? $base . ($mode === 'entry_blocks' ? '/entries/' . rawurlencode((string) ($entity['id'] ?? '')) . '/blocks' : '') : '');
$publishUrl = isset($publishUrl) && is_string($publishUrl) ? $publishUrl : ($base !== '' && $mode === 'entry_blocks' && (string) ($entity['id'] ?? '') !== '' ? $base . '/entries/' . rawurlencode((string) ($entity['id'] ?? '')) . '/publish' : '');
$renderUrl = isset($renderUrl) && is_string($renderUrl) ? $renderUrl : ($base !== '' ? $base . '/elementor/render' : '');
$configUrl = isset($configUrl) && is_string($configUrl) ? $configUrl : ($base !== '' ? $base . '/elementor/config' : '');
$previewUrl = isset($previewUrl) && is_string($previewUrl) ? $previewUrl : '';
$revisionsUrl = isset($revisionsUrl) && is_string($revisionsUrl) ? $revisionsUrl : ($base !== '' ? $base . '/elementor/revisions' : '');
$backUrl = isset($backUrl) && is_string($backUrl) ? $backUrl : ($base !== '' ? $base . '/page-designs' : '');
$title = isset($title) && is_string($title) && $title !== '' ? $title : 'Elementor 编辑器';
$variants = is_array($variants ?? null) ? $variants : ['total' => 0, 'items' => [], 'url' => '', 'direct' => '', 'entry' => '', 'new' => ''];
$editVariant = is_array($editVariant ?? null) ? $editVariant : null;
$csrf = isset($csrf) && is_string($csrf) ? $csrf : (class_exists('Auth') ? Auth::csrf() : '');
$canPublish = !isset($canPublish) || (bool) $canPublish;
$previewUrls = is_array($previewUrls ?? null) ? $previewUrls : [];
$context = is_array($context ?? null) ? $context : [];
$templateMeta = is_array($templateMeta ?? null) ? $templateMeta : null;

// 画布真实样式：当前生效模板 CSS（tokens + 自定义 CSS）与 design tokens 限定到画布表面，
// 让中间区域呈现线上真实结果，同时不污染后台界面。（预览/画布内容由 ElementRenderer 生成）
$canvasThemeCss = '';
if ($siteId !== '' && class_exists('CssScope')) {
    $rawThemeCss = '';
    try {
        if (class_exists('Templates')) {
            $activeTpl = Templates::active($siteId);
            $rawThemeCss .= Templates::css($activeTpl['tokens'] ?? [], (string) ($activeTpl['css'] ?? ''));
        }
    } catch (Throwable $e) {
        $rawThemeCss .= '';
    }
    if (class_exists('DesignTokens')) {
        $rawThemeCss .= "\n" . DesignTokens::css($tokens);
    }
    if (trim($rawThemeCss) !== '') {
        $canvasThemeCss = str_ireplace('</style', '<\\/style', CssScope::scope($rawThemeCss, '.el-canvas-surface'));
    }
}

$modeLabels = [
    'entry_blocks' => '内容块',
    'page_design' => '整页设计',
    'template_library' => '模板库模板',
    'theme_template' => '主题模板',
    'site_theme' => '站点主题',
];
$modeLabel = $modeLabels[$mode] ?? $mode;
$status = isset($entity['status']) && is_string($entity['status']) ? $entity['status'] : 'draft';

if (!isset($canvasHtml) || !is_string($canvasHtml)) {
    $canvasHtml = '';
    if ($mode !== 'site_theme' && class_exists('ElementRenderer')) {
        $renderModeMap = [
            'page_design' => 'page',
            'entry_blocks' => 'entry',
            'template_library' => 'template',
            'theme_template' => 'template',
        ];
        try {
            $result = ElementRenderer::renderResult($doc, [
                'site' => $site,
                'siteId' => $siteId,
                'ctx' => class_exists('Context') ? Context::collect() : [],
                'entry' => ($mode === 'entry_blocks' && is_array($entity) && isset($entity['data'])) ? $entity : null,
                'loopItem' => null,
                'term' => null,
                'locale' => '',
                'tokens' => $tokens,
                'docSettings' => $settings,
            ], ['mode' => $renderModeMap[$mode] ?? 'page', 'editor' => true]);
            $canvasHtml = (string) ($result['html'] ?? '');
        } catch (Throwable $e) {
            $canvasHtml = '';
        }
    }
}

$elConfig = [
    'mode' => $mode,
    'entity' => $entity,
    'doc' => $doc,
    'settings' => $settings,
    'tokens' => $tokens,
    'rev' => $rev,
    'saveUrl' => $saveUrl,
    'publishUrl' => $publishUrl,
    'renderUrl' => $renderUrl,
    'configUrl' => $configUrl,
    'previewUrl' => $previewUrl,
    'revisionsUrl' => $revisionsUrl,
    'backUrl' => $backUrl,
    'title' => $title,
    'csrf' => $csrf,
    'canPublish' => $canPublish,
    'previewUrls' => $previewUrls,
    'context' => $context,
    'templateMeta' => $templateMeta,
    'site' => ['id' => $siteId, 'slug' => (string) ($site['slug'] ?? ''), 'name' => (string) ($site['name'] ?? '')],
    'limits' => [
        'history' => 50,
        'containerDepth' => class_exists('ElementDocument') ? ElementDocument::MAX_CONTAINER_DEPTH : 3,
    ],
];
$elJson = json_encode($elConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$metaKind = $templateMeta !== null ? (string) ($templateMeta['kind'] ?? 'library') : 'library';
$metaTypes = $metaKind === 'theme'
    ? ['header' => 'Header 页头', 'footer' => 'Footer 页脚', 'single' => 'Single 文章页', 'archive' => 'Archive 归档页', 'page' => 'Page 页面', '404' => '404 页面']
    : ['page' => 'Page 整页', 'section' => 'Section 区块', 'container' => 'Container 容器', 'widget' => 'Widget 组件'];
$metaType = $templateMeta !== null ? (string) ($templateMeta['type'] ?? '') : '';
$metaStatus = $templateMeta !== null ? (string) ($templateMeta['status'] ?? 'draft') : 'draft';
?>
<link rel="stylesheet" href="<?= Str::asset('/assets/elementor.css') ?>">
<?php if ($canvasThemeCss !== ''): ?><style id="el-canvas-theme-css"><?= $canvasThemeCss ?></style><?php endif; ?>
<?php if ($templateMeta !== null): ?>
<div id="el-template-meta-form" class="el-template-meta" data-kind="<?= Str::h($metaKind) ?>">
  <input type="hidden" data-meta-key="kind" value="<?= Str::h($metaKind) ?>">
  <label class="el-meta-field"><span>模板名称</span>
    <input type="text" id="el-meta-name" class="el-input" data-meta-key="name" maxlength="80" value="<?= Str::h((string) ($templateMeta['name'] ?? '')) ?>" placeholder="模板名称">
  </label>
  <label class="el-meta-field"><span>模板类型</span>
    <select id="el-meta-type" class="el-input" data-meta-key="type">
      <?php foreach ($metaTypes as $tVal => $tLabel): ?>
        <option value="<?= Str::h($tVal) ?>" <?= $metaType === $tVal ? 'selected' : '' ?>><?= Str::h($tLabel) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="el-meta-field"><span>状态</span>
    <select id="el-meta-status" class="el-input" data-meta-key="status">
      <option value="draft" <?= $metaStatus === 'draft' ? 'selected' : '' ?>>草稿</option>
      <option value="published" <?= $metaStatus === 'published' ? 'selected' : '' ?>>已发布</option>
    </select>
  </label>
  <label class="el-meta-field"><span>优先级（小者先）</span>
    <input type="number" id="el-meta-priority" class="el-input" data-meta-key="priority" min="0" max="999" value="<?= (int) ($templateMeta['priority'] ?? 100) ?>">
  </label>
  <?php if ($metaKind === 'theme'): ?>
    <label class="el-meta-field el-meta-field--wide"><span>显示条件 JSON（targets / collections / entries / languages / when）</span>
      <textarea id="el-meta-conditions" class="el-input" data-meta-key="conditions_json" rows="2" placeholder='{"targets":["front"]}'><?= Str::h((string) ($templateMeta['conditions_json'] ?? '{}')) ?></textarea>
    </label>
  <?php else: ?>
    <input type="hidden" data-meta-key="conditions_json" value="{}">
  <?php endif; ?>
</div>
<?php endif; ?>
<div id="el-app" class="el-editor" data-mode="<?= Str::h($mode) ?>" data-rev="<?= (int) $rev ?>" data-device="desktop">
  <input type="hidden" id="el-csrf" name="_csrf" value="<?= Str::h($csrf) ?>">

  <div id="el-topbar" class="el-topbar">
    <div class="el-topbar-left">
      <?php if ($backUrl !== ''): ?>
        <a class="el-back" href="<?= Str::h($backUrl) ?>" aria-label="返回列表">←</a>
      <?php endif; ?>
      <span class="el-title"><?= Str::h($title) ?></span>
      <?php if ($editVariant !== null && (string) ($editVariant['id'] ?? '') !== ''): ?>
        <span class="el-badge" style="background:#ffedd5;color:#9a3412;border-color:#fed7aa">分身：<?= Str::h((string) $editVariant['name']) ?></span>
        <a class="el-icon-btn" href="<?= Str::h($base . '/entries/' . rawurlencode((string) ($entity['id'] ?? ''))) ?>" title="回到本体编辑">回到本体</a>
      <?php endif; ?>
      <span class="el-badge"><?= Str::h($modeLabel) ?></span>
      <span class="el-badge el-badge-status" data-el-status-badge><?= Str::h($status === 'published' ? '已发布' : '草稿') ?></span>
      <span id="el-status" class="el-status" aria-live="polite">已保存</span>
      <?php if ($mode === 'entry_blocks' && $base !== '' && (string) ($entity['id'] ?? '') !== ''): ?>
        <a class="el-icon-btn" href="<?= Str::h($base . '/entries/' . rawurlencode((string) $entity['id']) . '?basic=1') ?>" title="标题 / 字段 / SEO">基础信息</a>
      <?php endif; ?>
      <?php if ($mode === 'entry_blocks' && $base !== '' && (string) ($entity['id'] ?? '') !== ''): ?>
        <details style="position:relative">
          <summary class="el-icon-btn" style="list-style:none;cursor:pointer;background:#fef3c7;color:#92400e;border-color:#fcd34d"
                   title="本体 / 分身（内容变体）：可切换、新建、直接进编辑器">分身 <?= (int) ($variants['total'] ?? 0) ?> ▾</summary>
          <div style="position:absolute;top:calc(100% + 6px);left:0;z-index:60;min-width:250px;background:#fff;border:1px solid #e5e7eb;border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,.14);padding:6px">
            <a href="<?= Str::h((string) ($variants['entry'] ?? '')) ?>" style="display:block;padding:7px 10px;border-radius:6px;text-decoration:none;color:#111827;font-size:13px">
              本体（当前） <span style="color:#9ca3af;font-size:11px">原始内容</span>
            </a>
            <?php foreach ((array) ($variants['items'] ?? []) as $vv): ?>
              <a href="<?= Str::h((string) (($vv['editor'] ?? '') !== '' ? $vv['editor'] : ($vv['edit'] ?? ''))) ?>"
                 style="display:block;padding:7px 10px;border-radius:6px;text-decoration:none;color:#111827;font-size:13px">
                <span style="display:inline-block;padding:1px 6px;border-radius:999px;background:#ffedd5;color:#9a3412;font-size:10px;margin-right:6px">分身</span>
                <?= Str::h((string) ($vv['name'] ?? '')) ?>
                <?php if ((string) ($vv['soul'] ?? '') !== ''): ?><span style="color:#9ca3af;font-size:11px"> · <?= Str::h((string) $vv['soul']) ?></span><?php endif; ?>
                <?php if ((string) ($vv['status'] ?? '') !== 'active'): ?><span style="color:#9ca3af;font-size:11px"> · 停用</span><?php endif; ?>
              </a>
            <?php endforeach; ?>
            <div style="height:1px;background:#e5e7eb;margin:6px 4px"></div>
            <a href="<?= Str::h((string) ($variants['new'] ?? '')) ?>" style="display:block;padding:7px 10px;border-radius:6px;text-decoration:none;color:#0f766e;font-size:13px;font-weight:600">＋ 新建分身</a>
            <a href="<?= Str::h((string) ($variants['url'] ?? '')) ?>" style="display:block;padding:7px 10px;border-radius:6px;text-decoration:none;color:#6b7280;font-size:12px">管理变体</a>
          </div>
        </details>
      <?php endif; ?>
    </div>
    <div class="el-topbar-tools">
      <div class="el-device-group" role="group" aria-label="设备预览">
        <button type="button" class="el-icon-btn is-active" data-el-action="device-desktop" data-device="desktop" title="桌面">桌面</button>
        <button type="button" class="el-icon-btn" data-el-action="device-tablet" data-device="tablet" title="平板">平板</button>
        <button type="button" class="el-icon-btn" data-el-action="device-mobile" data-device="mobile" title="手机">手机</button>
      </div>
      <button type="button" class="el-icon-btn" data-el-action="undo" title="撤销 (Ctrl+Z)" disabled>撤销</button>
      <button type="button" class="el-icon-btn" data-el-action="redo" title="重做 (Ctrl+Shift+Z)" disabled>重做</button>
      <button type="button" class="el-icon-btn" data-el-action="preview" data-open-canvas title="整页预览">预览</button>
      <button type="button" class="el-icon-btn" data-el-action="fullscreen" title="全屏">全屏</button>
      <button type="button" class="el-icon-btn" data-el-action="save-template" title="存为模板">存为模板</button>
      <?php if ($canPublish): ?>
        <button type="button" class="el-icon-btn" data-el-action="publish" title="发布">发布</button>
      <?php endif; ?>
      <button type="button" class="el-btn el-btn-primary" data-el-action="save" title="保存 (Ctrl+S)">保存</button>
    </div>
  </div>

  <div class="el-body">
    <aside id="el-panel-left" class="el-panel el-panel-left" aria-label="组件与模板面板">
      <div class="el-panel-tabs" role="tablist">
        <button type="button" class="el-panel-tab is-active" data-el-panel="widgets">组件</button>
        <button type="button" class="el-panel-tab" data-el-panel="structure">结构</button>
        <button type="button" class="el-panel-tab" data-el-panel="templates">模板库</button>
      </div>
      <div class="el-panel-section" data-el-panel-pane="widgets">
        <input type="search" id="el-widget-search" class="el-input" placeholder="搜索组件…" aria-label="搜索组件">
        <div id="el-widgets-list" class="el-widgets-list">
          <div class="el-placeholder">加载组件目录…</div>
        </div>
      </div>
      <div class="el-panel-section" data-el-panel-pane="structure" hidden>
        <div id="el-navigator" class="el-navigator" aria-label="导航器">
          <div class="el-placeholder">暂无结构</div>
        </div>
      </div>
      <div class="el-panel-section" data-el-panel-pane="templates" hidden>
        <input type="search" id="el-template-search" class="el-input" placeholder="搜索模板…" aria-label="搜索模板">
        <div id="el-template-library" class="el-template-library">
          <div class="el-placeholder">加载模板库…</div>
        </div>
      </div>
    </aside>

    <div id="el-canvas" class="el-canvas">
      <div class="el-canvas-toolbar">
        <span class="el-canvas-hint">点击节点选中 · 双击文字直接编辑 · 点击图片/视频替换媒体</span>
        <div class="el-canvas-tools">
          <button type="button" class="el-icon-btn" data-el-action="zoom-out" title="缩小">−</button>
          <span id="el-zoom-label" class="el-zoom-label">100%</span>
          <button type="button" class="el-icon-btn" data-el-action="zoom-in" title="放大">＋</button>
          <button type="button" class="el-icon-btn" data-el-action="zoom-reset" title="复位">复位</button>
        </div>
      </div>
      <div id="el-canvas-viewport" class="el-canvas-viewport">
        <div id="el-canvas-surface" class="el-canvas-surface" data-device="desktop" data-zoom="1">
          <?php if ($canvasHtml !== ''): ?>
            <?= $canvasHtml ?>
          <?php else: ?>
            <div class="el-canvas-empty">画布内容加载中…</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <aside id="el-inspector" class="el-inspector" aria-label="属性检查器">
      <div id="el-tabs" class="el-tabs" role="tablist">
        <button type="button" class="el-tab is-active" data-el-tab="content" role="tab">Content</button>
        <button type="button" class="el-tab" data-el-tab="style" role="tab">Style</button>
        <button type="button" class="el-tab" data-el-tab="advanced" role="tab">Advanced</button>
        <button type="button" class="el-tab" data-el-tab="tokens" role="tab">全局样式</button>
      </div>
      <div id="el-props-empty" class="el-props-empty">
        在画布中选择一个节点（section / column / container / 组件 / template_ref / loop）后编辑属性。
      </div>
      <div id="el-props-body" class="el-props-body" hidden></div>
      <div id="el-tokens-panel" class="el-tokens-panel" hidden></div>
    </aside>
  </div>

  <div id="el-conflict-modal" class="el-modal" hidden role="dialog" aria-modal="true" aria-labelledby="el-conflict-title">
    <div class="el-modal-card">
      <h2 id="el-conflict-title" class="el-modal-title">版本冲突</h2>
      <p id="el-conflict-message" class="el-modal-text">内容已被其他会话更新，请刷新后重试。</p>
      <div class="el-modal-actions">
        <button type="button" class="el-btn" data-el-action="conflict-discard">放弃本地修改</button>
        <button type="button" class="el-btn el-btn-primary" data-el-action="conflict-reload">重新加载最新版本</button>
      </div>
    </div>
  </div>

  <div id="el-save-template-modal" class="el-modal" hidden role="dialog" aria-modal="true" aria-labelledby="el-save-template-title">
    <div class="el-modal-card">
      <h2 id="el-save-template-title" class="el-modal-title">存为模板</h2>
      <label class="el-field-label" for="el-tpl-name">模板名称</label>
      <input type="text" id="el-tpl-name" class="el-input" maxlength="80" placeholder="例如：Hero 横幅">
      <label class="el-field-label" for="el-tpl-type">模板类型</label>
      <select id="el-tpl-type" class="el-input">
        <option value="section">区块 section</option>
        <option value="container">容器 container</option>
        <option value="widget">组件 widget</option>
        <option value="page">整页 page</option>
      </select>
      <label class="el-field-label" for="el-tpl-scope">范围</label>
      <select id="el-tpl-scope" class="el-input">
        <option value="selection">选中节点</option>
        <option value="doc">整份文档</option>
      </select>
      <div class="el-modal-actions">
        <button type="button" class="el-btn" data-el-action="save-template-cancel">取消</button>
        <button type="button" class="el-btn el-btn-primary" data-el-action="save-template-confirm">保存模板</button>
      </div>
    </div>
  </div>

  <div id="el-history-drawer" class="el-drawer" hidden role="dialog" aria-modal="true" aria-label="历史版本">
    <div class="el-drawer-card">
      <div class="el-drawer-head">
        <span class="el-drawer-title">历史版本</span>
        <button type="button" class="el-icon-btn" data-el-action="history-close">关闭</button>
      </div>
      <div id="el-history-list" class="el-history-list"></div>
    </div>
  </div>

  <div id="el-fp" class="el-fp" hidden>
    <div class="el-fp-bar">
      <span class="el-fp-title">整页预览</span>
      <button type="button" class="el-icon-btn" data-el-action="preview-close">关闭预览</button>
    </div>
    <iframe id="el-fp-frame" class="el-fp-frame" title="整页预览"></iframe>
  </div>
</div>
<script>
window.__ELEMENTOR = <?= $elJson ?>;
</script>
<script src="<?= Str::asset('/assets/elementor.js') ?>"></script>
