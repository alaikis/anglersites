<?php
/**
 * Elementor 标准组件补齐测试：php tests/blocks_elementor_standard_test.php
 * 覆盖：44+ 组件定义存在 / 新增 29 个组件渲染与字段清洗 / 危险 URL 拒绝 /
 *       ElementDocument + ElementRenderer 统一管线可用。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Shortcodes', 'Render', 'Blocks', 'Templates', 'TemplateTags', 'DesignTokens', 'ElementDocument', 'ElementBindings', 'ElementTemplates', 'ElementRenderer', 'Auth', 'Access', 'Storage', 'Doppelganger', 'ResponsePool', 'Migrator'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$defs = Blocks::defs();
ok('组件总数 >= 45', count($defs) >= 45, 'count=' . count($defs));
$expected = ['button', 'spacer', 'icon', 'image_box', 'icon_box', 'icon_list', 'star_rating', 'text_path', 'menu_anchor', 'progress', 'counter', 'accordion', 'toggle', 'tabs', 'table_of_contents', 'image_carousel', 'slides', 'embed', 'google_map', 'price_list', 'price_table', 'testimonial', 'team_member', 'flip_box', 'countdown', 'share_buttons', 'social_icons', 'contact_form', 'shortcode'];
$missing = array_values(array_filter($expected, static fn(string $t): bool => !isset($defs[$t])));
ok('29 个 Elementor 标准组件定义齐全', $missing === [], 'missing=' . implode(',', $missing));

/** 规范化 + 渲染 */
function rnd(string $type, array $data): string
{
    $block = Blocks::normalize(['id' => 'blk_' . $type, 'type' => $type, 'data' => $data]);
    if ($block === null) {
        return '';
    }
    return Blocks::renderBlock($block, []);
}

$samples = [
    'button' => [['text' => 'Buy now', 'url' => '/buy', 'style' => 'outline', 'size' => 'lg', 'align' => 'center'], 'blk-btn--outline'],
    'spacer' => [['height' => 88], 'height:88px'],
    'icon' => [['symbol' => '★', 'size' => 44, 'align' => 'center', 'link' => '/a'], 'blk-icon-glyph'],
    'image_box' => [['image' => '/assets/brand/mark.svg', 'title' => 'Box Title', 'text' => 'Box text', 'link' => '/x', 'link_text' => 'More'], 'blk-image-box-media'],
    'icon_box' => [['symbol' => '✓', 'title' => 'IB', 'text' => 'Icon box text'], 'blk-icon-box-badge'],
    'icon_list' => [['items' => [['symbol' => '✓', 'text' => 'Point A', 'link' => '/p'], ['symbol' => '•', 'text' => 'Point B']]], 'blk-icon-list-icon'],
    'star_rating' => [['rating' => 4, 'label' => '4 of 5'], 'is-on'],
    'text_path' => [['text' => 'BIG WORDS', 'size' => 72, 'align' => 'center'], 'blk-text-path-text'],
    'menu_anchor' => [['anchor' => 'faq-anchor'], 'id="faq-anchor"'],
    'progress' => [['title' => 'Done', 'percent' => 72, 'show_percent' => true, 'tone' => 'success'], 'width:72%'],
    'counter' => [['end' => 12000, 'suffix' => '+', 'title' => 'Members'], '12,000+'],
    'accordion' => [['items' => [['title' => 'Q1', 'content' => 'A1'], ['title' => 'Q2', 'content' => 'A2']], 'open_first' => true], '<details class="blk-accordion-item" open>'],
    'toggle' => [['items' => [['title' => 'T1', 'content' => 'Body']]], 'blk-toggle-item'],
    'tabs' => [['items' => [['title' => 'Tab A', 'content' => 'Content A'], ['title' => 'Tab B', 'content' => 'Content B']]], 'blk-tabs-radio'],
    'table_of_contents' => [['title' => 'Contents', 'items' => [['label' => 'Intro', 'anchor' => 'intro'], ['label' => 'FAQ', 'anchor' => 'faq']]], 'href="#intro"'],
    'image_carousel' => [['visible' => 3, 'items' => [['src' => '/a.png', 'alt' => 'A', 'caption' => 'Cap A'], ['src' => '/b.png', 'alt' => 'B']]], '--blk-cols:3'],
    'slides' => [['items' => [['image' => '/hero.png', 'title' => 'Slide 1', 'text' => 'Slide text', 'button_text' => 'Go', 'button_url' => '/go']]], 'blk-slide-body'],
    'embed' => [['url' => 'https://example.com/embed', 'ratio' => '4x3'], 'blk-embed--4x3'],
    'google_map' => [['query' => 'London Bridge', 'zoom' => 13, 'height' => 300], 'google.com/maps?q=London%20Bridge'],
    'price_list' => [['items' => [['title' => 'Coat', 'description' => 'Wool', 'price' => '£40', 'image' => '/c.png']]], 'blk-price-list-price'],
    'price_table' => [['title' => 'Pro', 'price' => '£9', 'period' => '/mo', 'features' => [['text' => 'All features']], 'button_text' => 'Choose', 'button_url' => '/buy', 'featured' => true], 'is-featured'],
    'testimonial' => [['quote' => 'Great app', 'author' => 'Ann', 'role' => 'Seller', 'avatar' => '/a.png', 'rating' => 5], 'blk-testimonial-quote'],
    'team_member' => [['image' => '/t.png', 'name' => 'Bo', 'role' => 'Designer', 'bio' => 'Bio text', 'link' => '/team', 'link_text' => 'Profile'], 'blk-team-role'],
    'flip_box' => [['front_title' => 'Front', 'front_text' => 'F', 'back_title' => 'Back', 'back_text' => 'B', 'back_button_text' => 'More', 'back_button_url' => '/more'], 'blk-flip-back'],
    'countdown' => [['until' => date('Y-m-d H:i', time() + 9000), 'title' => 'Starts in', 'days_label' => 'Days'], 'blk-countdown-grid'],
    'share_buttons' => [['items' => [['network' => 'facebook'], ['network' => 'telegram', 'label' => 'TG']]], 'facebook.com/sharer'],
    'social_icons' => [['items' => [['network' => 'instagram', 'url' => 'https://instagram.com/x'], ['network' => 'x', 'url' => 'https://x.com/x']]], 'blk-social--instagram'],
    'contact_form' => [['title' => 'Write to us'], '[[contact:form]]'],
    'shortcode' => [['code' => '[[slot:main label="Get"]]'], '[[slot:main'],
];
foreach ($samples as $type => [$data, $needle]) {
    $html = rnd($type, $data);
    ok("render $type", $html !== '' && str_contains($html, $needle), mb_substr($html, 0, 140));
}

echo "== dangerous input / clamp ==\n";
$safeBtn = rnd('button', ['text' => 'X', 'url' => 'javascript:alert(1)']);
ok('button javascript: URL 被拒', !str_contains($safeBtn, 'javascript:'));
$safeLink = rnd('button', ['text' => 'X', 'url' => 'javascript:alert(2)']);
ok('button 危险 URL 不输出 href', !str_contains($safeLink, 'href="javascript'));
$embBad = rnd('embed', ['url' => 'javascript:alert(1)']);
ok('embed 非 http URL 拒绝', $embBad === '');
$pClamp = Blocks::normalize(['type' => 'progress', 'data' => ['percent' => 999, 'title' => 'P']]);
ok('progress percent 钳制 100', (int) ($pClamp['data']['percent'] ?? -1) === 100);
$spClamp = Blocks::normalize(['type' => 'spacer', 'data' => ['height' => 9999]]);
ok('spacer height 钳制 300', (int) ($spClamp['data']['height'] ?? -1) === 300);
$rtClamp = Blocks::normalize(['type' => 'star_rating', 'data' => ['rating' => 9]]);
ok('star_rating rating 钳制 5', (int) ($rtClamp['data']['rating'] ?? -1) === 5);

echo "== ElementDocument + ElementRenderer 统一管线 ==\n";
$tmpDir = Env::get('TEMP_DIR') ?: 'data/tmp';
if (!str_starts_with($tmpDir, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $tmpDir)) {
    $tmpDir = $root . '/' . ltrim($tmpDir, './');
}
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/blkstd_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
(new Migrator($root, $tmp))->run();
$site = Sites::create('u_blkstd', 'blkstd-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
$doc = ['sections' => [[
    'id' => 'sec_std', 'settings' => [], 'columns' => [[
        'id' => 'col_std', 'width' => 1, 'blocks' => [
            ['id' => 'blk_ib', 'type' => 'image_box', 'data' => ['title' => 'Doc Image Box', 'text' => 'Body']],
            ['id' => 'blk_pt', 'type' => 'price_table', 'data' => ['title' => 'Doc Plan', 'price' => '£5', 'featured' => true]],
            ['id' => 'blk_tabs', 'type' => 'tabs', 'data' => ['items' => [['title' => 'One', 'content' => 'First'], ['title' => 'Two', 'content' => 'Second']]]],
            ['id' => 'blk_cnt', 'type' => 'contact_form', 'data' => ['title' => 'Doc Contact']],
        ],
    ]],
]]];
$norm = ElementDocument::normalizeDoc($doc);
ok('ElementDocument 接受新组件', count($norm['sections'][0]['columns'][0]['blocks'] ?? []) === 4);
$rendered = ElementRenderer::render($norm, ['site' => ['id' => $sid, 'name' => 'Test'], 'siteId' => $sid, 'ctx' => []]);
ok('ElementRenderer 渲染新组件', str_contains($rendered, 'Doc Image Box') && str_contains($rendered, 'Doc Plan') && str_contains($rendered, 'blk-tabs-radio') && str_contains($rendered, '[[contact:form]]'));
@unlink($tmp);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) { fwrite(STDOUT, "  x {$f}\n"); }
    exit(1);
}
exit(0);
