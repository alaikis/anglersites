<?php
/** Elementor 常规模板库 + HTML 媒体分析/替换/修正 + 表单单选多选测试：php tests/element_presets_html_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/Support.php';
require_once $root . '/app/Repo.php';
require_once $root . '/app/Context.php';
require_once $root . '/app/Conditions.php';
require_once $root . '/app/Templates.php';
require_once $root . '/app/Render.php';
require_once $root . '/app/Blocks.php';
require_once $root . '/app/DesignTokens.php';
require_once $root . '/app/ElementDocument.php';
require_once $root . '/app/ElementRenderer.php';
require_once $root . '/app/ElementTemplates.php';
require_once $root . '/app/ElementPresets.php';
require_once $root . '/app/HtmlAssets.php';

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

// 1. 常规模板库预设
$presets = ElementPresets::all();
ok('常规模板库返回至少 8 个预设', count($presets) >= 8, 'count=' . count($presets));
$ids = array_column($presets, 'id');
ok('预设 ID 唯一', count($ids) === count(array_unique($ids)));
$required = ['hero-split', 'features-3', 'pricing-3', 'faq-list', 'contact-section'];
$foundIds = array_values(array_intersect($required, $ids));
ok('包含核心预设（Hero/卖点/价格/FAQ/联系）', count($foundIds) === count($required), implode(',', $ids));
$hero = ElementPresets::get('hero-split');
ok('预设 get 可取到 hero', $hero !== null && ($hero['type'] ?? '') === 'section' && !empty($hero['doc']['sections']));
$render = ElementRenderer::render($hero['doc'], [
    'site' => ['id' => 's1', 'slug' => 's', 'name' => 'S'],
    'siteId' => 's1', 'ctx' => [], 'entry' => null, 'tokens' => [], 'docSettings' => [],
], ['mode' => 'page', 'editor' => true]);
ok('预设文档可被统一渲染器渲染出 HTML', str_contains($render, 'pd-section') && str_contains($render, 'data-el-id'));
ok('预设 get 不存在返回 null', ElementPresets::get('not-exists') === null);

// 2. HTML 媒体扫描 / 替换 / 修正
$html = '<section style="background-image:url(\'https://cdn.test/bg.jpg\')">'
    . '<img src="//cdn.test/a.jpg">'
    . '<video src="/media/abc123" poster="/img/p.jpg"><source src="/media/clip.mp4" type="video/mp4"></video>'
    . '<div style="background:url(/img/bg2.png)"></div>'
    . '<img src="data:image/png;base64,AAAA"><img src="[[tag:cover]]"></section>';
$scan = HtmlAssets::scan($html);
$byUrl = [];
foreach ($scan['assets'] as $a) { $byUrl[$a['kind'] . '|' . $a['url']] = $a; }
ok('扫描识别 img 图片', isset($byUrl['image|//cdn.test/a.jpg']));
ok('扫描识别 video 与 source 视频', isset($byUrl['video|/media/abc123']) && isset($byUrl['video|/media/clip.mp4']), json_encode(array_keys($byUrl), JSON_UNESCAPED_UNICODE));
ok('扫描识别 poster 图片', isset($byUrl['image|/img/p.jpg']));
ok('扫描识别内联背景（style / background-image）', isset($byUrl['background|https://cdn.test/bg.jpg']) && isset($byUrl['background|/img/bg2.png']));
ok('扫描忽略 data: 与模板短代码地址', !isset($byUrl['image|data:image/png;base64,AAAA']) && count(array_filter(array_keys($byUrl), static fn($k) => str_contains($k, '[['))) === 0);
ok('扫描识别 /media/{id} 的 media_id', ($byUrl['video|/media/abc123']['media_id'] ?? '') === 'abc123');
ok('扫描统计 total/unique 一致', $scan['unique'] === count($scan['assets']) && $scan['total'] >= $scan['unique']);

$fix = HtmlAssets::fix($html);
ok('自动修正：补 alt', str_contains($fix['html'], '<img loading="lazy" decoding="async" alt="" src="https://cdn.test/a.jpg">') || (str_contains($fix['html'], 'alt=""') && str_contains($fix['html'], 'https://cdn.test/a.jpg')), $fix['html']);
ok('自动修正：协议相对地址补 https://', !str_contains($fix['html'], 'src="//cdn.test/a.jpg"'));
ok('自动修正：video 增加 preload/playsinline', str_contains($fix['html'], 'preload="metadata"') && str_contains($fix['html'], 'playsinline'));
ok('自动修正：返回 changes 列表', count($fix['changes']) >= 3, json_encode($fix['changes'], JSON_UNESCAPED_UNICODE));

$rep = HtmlAssets::replace($fix['html'], [
    '/media/abc123' => '/media/new123',
    'https://cdn.test/a.jpg' => '/media/img777',
    'javascript:alert(1)' => '/media/x',
]);
ok('替换指定媒体地址', str_contains($rep['html'], '/media/new123') && str_contains($rep['html'], '/media/img777') && !str_contains($rep['html'], 'cdn.test/a.jpg'));
ok('替换计数正确', $rep['replaced'] === 2, 'replaced=' . $rep['replaced']);
ok('非法替换目标地址被拒绝（不写入）', !str_contains($rep['html'], '/media/x'));

// 3. 选项解析与单选/多选校验
$choices = Collections::parseChoices("red|红色, blue|蓝色\nplain");
ok('parseChoices 解析逗号/换行/值|标签', count($choices) === 3 && $choices[0]['value'] === 'red' && $choices[0]['label'] === '红色' && $choices[2]['label'] === 'plain');
$fieldSel = ['slug' => 'color', 'label' => '颜色', 'type' => 'select', 'required' => 1, 'options_json' => json_encode(['choices' => $choices])];
$fieldMulti = ['slug' => 'tags', 'label' => '标签', 'type' => 'multi_select', 'required' => 1, 'options_json' => json_encode(['choices' => $choices])];
$col = ['id' => 'c1', 'slug' => 'demo', 'name' => 'Demo', 'fields' => [$fieldSel, $fieldMulti]];
$v1 = Entries::validate($col, ['color' => 'red', 'tags' => ['red', 'blue']]);
ok('select 单选校验通过', ($v1['color'] ?? '') === 'red');
ok('multi_select 多选保存为数组', ($v1['tags'] ?? []) === ['red', 'blue']);
$v2 = Entries::validate($col, ['color' => 'red', 'tags' => 'red, plain']);
ok('multi_select 接受逗号分隔字符串', ($v2['tags'] ?? []) === ['red', 'plain']);
$bad = false;
try { Entries::validate($col, ['color' => 'nope', 'tags' => ['red']]); } catch (HttpError $e) { $bad = $e->status === 422; }
ok('select 非法取值 422', $bad);
$bad2 = false;
try { Entries::validate($col, ['color' => 'red', 'tags' => ['nope']]); } catch (HttpError $e) { $bad2 = $e->status === 422; }
ok('multi_select 非法取值 422', $bad2);

// 4. 源码断言：编辑器控件 / 预设 / HTML 工具 / 通道
$js = (string) file_get_contents($root . '/public/assets/elementor.js');
$css = (string) file_get_contents($root . '/public/assets/elementor.css');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');
$view = (string) file_get_contents($root . '/views/pages/elementor_editor.php');
$entryForm = (string) file_get_contents($root . '/views/partial/entry_form.php');
$fieldEditor = (string) file_get_contents($root . '/views/partial/field_editor.php');
ok('JS 支持 radio / multi_select 控件', str_contains($js, "fieldType === 'radio'") && str_contains($js, "fieldType === 'multi_select'") && str_contains($js, 'data-el-multi-option') && str_contains($js, 'el-radio-group'));
ok('JS 列表字段使用重复项编辑器（非纯 JSON 文本框）', str_contains($js, 'renderRepeater') && str_contains($js, 'data-repeater-add') && str_contains($js, 'readRepeaterItems'));
ok('JS 模板面板含常规模板与我的模板', str_contains($js, '常规模板') && str_contains($js, '我的模板') && str_contains($js, 'data-insert-preset') && str_contains($js, 'insertPreset'));
ok('JS 模板面板支持编辑/预览/删除', str_contains($js, '/templates/library/') && str_contains($js, 'deleteTemplateFromLibrary') && str_contains($js, 'data-delete-template'));
ok('JS HTML 媒体工具：分析/替换/自动修正', str_contains($js, 'scanSelectedHtml') && str_contains($js, 'replaceSelectedHtmlAsset') && str_contains($js, 'fixSelectedHtml') && str_contains($js, '/elementor/html'));
ok('CSS 含重复项/单选多选/HTML 媒体面板样式', str_contains($css, '.el-repeater') && str_contains($css, '.el-radio-group') && str_contains($css, '.el-html-assets'));
ok('Admin::elementorConfig 下发 presets 与 collections', str_contains($admin, "'presets' => ElementPresets::all()") && str_contains($admin, "'collections' => \$collections") && str_contains($admin, 'Collections::listOf'));
ok('Admin::elementorHtml 路由已注册', str_contains($index, "/elementor/html'") && str_contains($index, "'elementorHtml'"));
ok('Admin::elementorHtml 支持 scan/fix/replace 并返回媒体库列表', str_contains($admin, 'function elementorHtml') && str_contains($admin, "action === 'fix'") && str_contains($admin, "action === 'replace'") && str_contains($admin, 'Media::listOf'));
ok('视图模板库页签 + HTML 工具挂载', str_contains($view, 'data-el-panel="templates"'));
ok('集合字段编辑器含选项配置列与单选/多选类型', str_contains($fieldEditor, '[choices]') && str_contains($fieldEditor, 'multi_select') && str_contains($fieldEditor, 'radio'));
ok('条目表单支持 select/radio/multi_select 与多选复选框', str_contains($entryForm, "'multi_select'") && str_contains($entryForm, 'type="radio"') && str_contains($entryForm, 'type="checkbox"') && str_contains($entryForm, '[]"'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
