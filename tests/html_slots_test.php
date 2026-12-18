<?php
/** 条目 HTML 元素化编辑（命名槽位）核心测试：php tests/html_slots_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/Support.php';
require_once $root . '/app/HtmlAssets.php';
require_once $root . '/app/HtmlSlots.php';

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

// 真实 hero-fb 条目 body（.h5l-* 命名空间；卡片/价格/标签为叶子，social-text 含嵌套 strong/span）
$hero = <<<'HTML'
<section class="h5l-hero">
    <div class="h5l-wrap h5l-hero-grid">
      <div class="h5l-hero-copy">
        <p class="h5l-eyebrow"><span class="h5l-dot"></span>[[site:name]] · GET THE APP</p>
        <h1 class="h5l-title">Your next favourite piece is one tap away.</h1>
        <p class="h5l-lead">The vintedl app is ready for you — list your pieces in seconds.</p>
        <div class="h5l-actions">
          <a class="h5l-btn h5l-btn-primary" href="#get">Get the app <span class="h5l-arrow">→</span></a>
          <a class="h5l-btn h5l-btn-line" href="#how">How it works</a>
        </div>
        <div class="h5l-social">
          <p class="h5l-social-text"><strong>Loved by 5M+ members</strong><span>4.8 member rating</span></p>
        </div>
      </div>
      <div class="h5l-art">
        <article class="h5l-card h5l-card-1">
          <div class="h5l-card-img h5l-img-1"><span class="h5l-tag">VINTAGE</span></div>
          <div class="h5l-card-meta"><span class="h5l-card-name">90s denim jacket</span><span class="h5l-card-price">£24</span></div>
        </article>
        <article class="h5l-card h5l-card-2">
          <div class="h5l-card-img h5l-img-2"><span class="h5l-tag">LIKE NEW</span></div>
          <div class="h5l-card-meta"><span class="h5l-card-name">satin slip dress</span><span class="h5l-card-price">£32</span></div>
        </article>
        <article class="h5l-card h5l-card-3">
          <div class="h5l-card-img h5l-img-3"><span class="h5l-tag">RARE FIND</span></div>
          <div class="h5l-card-meta"><span class="h5l-card-name">pleated midi skirt</span><span class="h5l-card-price">£18</span></div>
        </article>
      </div>
    </div>
  </section>
HTML;

// --- 1. extract：命中全部 h5l 叶子槽位（eyebrow/social 含嵌套子标签 → 按设计跳过） ---
$ex = HtmlSlots::extract($hero);
$keys = [];
foreach ($ex['slots'] as $s) { $keys[] = $s['key']; }
$expected = ['title','lead','btn1','btn2','card1_tag','card1_name','card1_price','card2_tag','card2_name','card2_price','card3_tag','card3_name','card3_price'];
ok('extract 命中 h5l-hero 全部叶子命名槽位', count(array_intersect($expected, $keys)) === count($expected) && count($keys) === count($expected), 'got: ' . implode(',', $keys));
ok('eyebrow（含嵌套 span）被跳过——不产生槽位', !in_array('eyebrow', $keys, true));

$byKey = [];
foreach ($ex['slots'] as $s) { $byKey[$s['key']] = $s; }
ok('title 取到 h1 文本', ($byKey['title']['value'] ?? '') === 'Your next favourite piece is one tap away.');
ok('btn1 是 link 类且带 href', ($byKey['btn1']['kind'] ?? '') === 'link' && in_array('href', $byKey['btn1']['attrs'] ?? [], true));
ok('card1_price 取到 £24', ($byKey['card1_price']['value'] ?? '') === '£24');
ok('social（含嵌套）被跳过——不产生 text 槽位', !isset($byKey['social']) || $byKey['social']['kind'] !== 'text');
ok('html_anchored 注入了 data-as-slot="title"', str_contains($ex['html_anchored'], 'data-as-slot="title"'));
ok('html_anchored 注入了 data-as-slot="card1_price"', str_contains($ex['html_anchored'], 'data-as-slot="card1_price"'));

// --- 2. apply：只改目标槽位，其余原样 ---
$ap = HtmlSlots::apply($ex['html_anchored'], ['title' => 'NEW TITLE']);
ok('apply 改 title，changed=1', $ap['changed'] === 1, 'changed=' . $ap['changed']);
ok('apply 结果含新 title', str_contains($ap['html'], 'NEW TITLE'));
ok('apply 结果保留未改的 h5l-lead', str_contains($ap['html'], 'h5l-lead'));
ok('apply 结果保留未改的 card1_price £24', str_contains($ap['html'], '£24'));

// --- 3. apply：link 同时改 href 与文字 ---
$ap2 = HtmlSlots::apply($ex['html_anchored'], ['btn1' => ['text' => '下载应用', 'href' => '/dl']]);
ok('apply link 改 href 为 /dl', str_contains($ap2['html'], 'href="/dl"'));
ok('apply link 改文字为 下载应用', str_contains($ap2['html'], '下载应用') && !str_contains($ap2['html'], 'Get the app'));

// --- 4. apply：缺失 key 记 missing，html 不变 ---
$ap3 = HtmlSlots::apply($ex['html_anchored'], ['nope' => 'x']);
ok('apply 缺失 key 进 missing', in_array('nope', $ap3['missing'], true), 'missing=' . implode(',', $ap3['missing']));
ok('apply 缺失 key 不改动 html', $ap3['html'] === $ex['html_anchored']);

// --- 5. 幂等：二次 apply 不重复加锚点 ---
$once = HtmlSlots::apply($ex['html_anchored'], ['title' => 'A']);
$twice = HtmlSlots::apply($once['html'], ['title' => 'B']);
ok('二次 apply 结果含 B', str_contains($twice['html'], '>B<') || str_contains($twice['html'], 'B</h1>'));
ok('全文 data-as-slot="title" 只出现 1 次（幂等）', substr_count($twice['html'], 'data-as-slot="title"') === 1, 'count=' . substr_count($twice['html'], 'data-as-slot="title"'));

// --- 6. 剥锚后仍可 apply（重注入） ---
$stripped = str_replace(' data-as-slot="title"', '', $ex['html_anchored']);
$ap4 = HtmlSlots::apply($stripped, ['title' => 'Z']);
ok('对已剥锚点的 HTML apply 仍能改中 title', str_contains($ap4['html'], 'Z</h1>') || str_contains($ap4['html'], 'Z <') || str_contains($ap4['html'], '>Z<'));

// --- 7. 注入安全：值经 Str::h 转义 ---
$ap5 = HtmlSlots::apply($ex['html_anchored'], ['title' => '<script>x</script>']);
ok('apply 值被转义，不含 <script>', !str_contains($ap5['html'], '<script>'));

// --- 8. 通用兜底：无 h5l 命名空间时提取叶子 h1/p/a/img ---
$plain = '<h1>Hi</h1><p>Line one</p><a href="/x">Go</a><img src="/m/1" alt="p">';
$exP = HtmlSlots::extract($plain);
$pkeys = [];
$imgSlot = null;
foreach ($exP['slots'] as $s) {
    $pkeys[] = $s['key'];
    if ($s['key'] === 'img_1') { $imgSlot = $s; }
}
ok('通用兜底提取 title/lead/link/image', count(array_intersect(['title','lead','link_1','img_1'], $pkeys)) >= 3, 'got: ' . implode(',', $pkeys));
ok('通用兜底图片槽位含 src 与 alt 属性', $imgSlot !== null && ($imgSlot['value'] ?? '') === '/m/1' && ($imgSlot['alt'] ?? '') === 'p', json_encode($imgSlot, JSON_UNESCAPED_UNICODE));
$imgAp = HtmlSlots::apply($exP['html_anchored'], ['img_1' => ['src' => '/m/2', 'alt' => '新图']]);
ok('apply 图片槽位改 src 与 alt', str_contains($imgAp['html'], 'src="/m/2"') && str_contains($imgAp['html'], 'alt="新图"'));

// 源码断言：Elementor 编辑器 HTML 模块内的元素化编辑 UI
$jsSrc = (string) file_get_contents($root . '/public/assets/elementor.js');
ok('editor JS HTML 模块含元素化编辑面板与套用动作', str_contains($jsSrc, 'el-html-slot-list') && str_contains($jsSrc, 'html-slots-apply') && str_contains($jsSrc, 'slots_apply') && str_contains($jsSrc, 'loadHtmlSlotsForNode'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
