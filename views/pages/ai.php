<?php
/** @var array $site @var bool $enabled @var array $ready @var array $providers @var array $agents
 *  @var array $tools @var array $materials @var array $runsCount @var array $recent
 */
$base = '/admin/s/' . $site['slug'];
$ok = (bool) ($ready['ok'] ?? false);
$why = (string) ($ready['error'] ?? '');
$total = is_array($runsCount) ? array_sum($runsCount) : 0;
$failed = is_array($runsCount) ? (int) ($runsCount['failed'] ?? 0) : 0;
$toolLabels = [];
foreach ($tools as $t) {
    $toolLabels[(string) $t['name']] = (string) $t['label'];
}
?>
<div class="page-head">
  <div>
    <h1>AI 助手</h1>
    <div class="sub">让它写初稿、改文字、给配色，产出都落成你能接着改的块，不替你发布。</div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>选题库与一键成文</h2>
  </div>
  <div class="card-pad">
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/ai/topics">管理选题库 →</a>
    <span class="muted" style="margin-left:var(--s3);font-size:13px">存一句话选题，一键让 AI 生成完整初稿（大纲 + 正文块），直接落草稿箱。</span>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>开关与状态</h2>
    <?php if ($enabled): ?>
      <span class="badge badge-success"><span class="dot"></span>已开启</span>
    <?php else: ?>
      <span class="badge badge-muted"><span class="dot"></span>已关闭（默认）</span>
    <?php endif; ?>
  </div>
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label>能不能用</label>
        <?php if ($ok): ?>
          <div>当前模型：<span class="mono"><?= Str::h((string) ($ready['provider']['model'] ?? '')) ?></span></div>
          <div class="hint">助手：<?= Str::h((string) ($ready['agent']['name'] ?? '')) ?></div>
        <?php else: ?>
          <div class="muted"><?= Str::h($why !== '' ? $why : '还没配好') ?></div>
          <div class="hint">下面填一个模型接口就能跑，OpenAI 兼容的都行。</div>
        <?php endif; ?>
      </div>
      <div class="field">
        <label>提醒一句</label>
        <div class="hint" style="font-size:12.5px">
          打开后，你点生成时会把页面内容和你的要求发到外部模型服务（你填的那个地址）。
          涉及公司内部资料的页面，自己判断该不该发。
        </div>
        <form method="post" action="<?= Str::h($base) ?>/ai/toggle" style="margin-top:var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
          <button class="btn <?= $enabled ? 'btn-outline' : 'btn-primary' ?> btn-sm" type="submit">
            <?= $enabled ? '关掉 AI' : '打开 AI' ?>
          </button>
        </form>
      </div>
    </div>
    <div class="row" style="gap:var(--s3);margin-top:var(--s2);flex-wrap:wrap">
      <span class="muted" style="font-size:12.5px">累计运行 <?= (int) $total ?> 次<?= $failed > 0 ? '，失败 ' . $failed . ' 次' : '' ?></span>
      <a class="btn btn-sm btn-outline" href="<?= Str::h($base) ?>/ai/runs">看运行记录</a>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>模型接口</h2>
    <span class="muted" style="font-size:12.5px">Key 加密存库，页面上只显示尾号</span>
  </div>
  <div class="card-pad">
    <?php if ($providers === []): ?>
      <p class="muted" style="margin-top:0">还没有模型。填一个：地址写 <span class="mono">https://api.xxx.com/v1</span> 这种，模型名照服务商文档抄。</p>
    <?php else: ?>
      <table class="table" style="width:100%;margin-bottom:var(--s3)">
        <thead><tr><th>名称</th><th>地址</th><th>模型</th><th>Key</th><th>状态</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($providers as $p): ?>
          <tr>
            <td><?= Str::h((string) $p['name']) ?><?= $p['site_id'] === null ? ' <span class="muted">（全站）</span>' : '' ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) $p['base_url']) ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) $p['model']) ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) ($p['key_hint'] ?? '—')) ?></td>
            <td>
              <?php if ((string) $p['status'] === 'active'): ?>
                <span class="badge badge-success"><span class="dot"></span>启用</span>
              <?php else: ?>
                <span class="badge badge-muted"><span class="dot"></span>停用</span>
              <?php endif; ?>
            </td>
            <td>
              <form method="post" action="<?= Str::h($base) ?>/ai/providers/<?= Str::h((string) $p['id']) ?>/delete" onsubmit="return confirm('删掉这个模型配置？')" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-outline" type="submit">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="row" style="gap:var(--s2);margin-bottom:var(--s3)">
        <form method="post" action="<?= Str::h($base) ?>/ai/test" style="margin:0">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-sm" type="submit">测一下通不通</button>
        </form>
      </div>
    <?php endif; ?>

    <form method="post" action="<?= Str::h($base) ?>/ai/providers/save">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="grid-2">
        <div class="field">
          <label>给它起个名</label>
          <input type="text" name="name" placeholder="比如 主力模型" maxlength="40">
        </div>
        <div class="field">
          <label>接口地址</label>
          <input type="text" name="base_url" placeholder="https://api.deepseek.com/v1" required>
          <div class="hint">OpenAI 兼容的 /chat/completions，结尾带不带 /v1 都行</div>
        </div>
        <div class="field">
          <label>模型名</label>
          <input type="text" name="model" placeholder="deepseek-chat" required>
        </div>
        <div class="field">
          <label>API Key</label>
          <input type="password" name="api_key" placeholder="sk-..." autocomplete="off">
          <div class="hint">改配置时留空表示不改 Key</div>
        </div>
        <div class="field">
          <label>超时（秒）</label>
          <input type="number" name="timeout" value="60" min="10" max="300">
        </div>
        <div class="field">
          <label>JSON 模式</label>
          <select name="json_mode">
            <option value="1">开（更稳，服务商支持才选）</option>
            <option value="0">关（不支持就选这个）</option>
          </select>
        </div>
      </div>
      <button class="btn btn-primary btn-sm" type="submit">保存模型</button>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>三个内置助手</h2>
    <span class="muted" style="font-size:12.5px">提示词可以直接改，改坏了删掉重进会恢复默认</span>
  </div>
  <div class="card-pad">
    <?php foreach ($agents as $a): ?>
      <details class="card" style="margin-bottom:var(--s2)" <?= (string) $a['slug'] === 'writer' ? 'open' : '' ?>>
        <summary style="cursor:pointer;padding:var(--s2)">
          <strong><?= Str::h((string) $a['name']) ?></strong>
          <span class="mono muted" style="font-size:12px;margin-left:var(--s1)"><?= Str::h((string) $a['slug']) ?></span>
          <?php if ((string) $a['status'] !== 'active'): ?>
            <span class="badge badge-warn" style="margin-left:var(--s1)"><span class="dot"></span>停用</span>
          <?php endif; ?>
        </summary>
        <form method="post" action="<?= Str::h($base) ?>/ai/agents/save" style="padding:0 var(--s2) var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="id" value="<?= Str::h((string) $a['id']) ?>">
          <input type="hidden" name="slug" value="<?= Str::h((string) $a['slug']) ?>">
          <div class="grid-2">
            <div class="field">
              <label>名字</label>
              <input type="text" name="name" value="<?= Str::h((string) $a['name']) ?>" maxlength="60">
            </div>
            <div class="field">
              <label>温度 / 上限</label>
              <div class="row" style="gap:var(--s2)">
                <input type="number" name="temperature" value="<?= Str::h((string) $a['temperature']) ?>" step="0.1" min="0" max="1.5" style="width:90px">
                <input type="number" name="max_tokens" value="<?= (int) $a['max_tokens'] ?>" min="128" max="16000" style="width:120px">
              </div>
            </div>
          </div>
          <div class="field">
            <label>提示词</label>
            <textarea name="system_prompt" rows="6" style="width:100%"><?= Str::h((string) $a['system_prompt']) ?></textarea>
          </div>
          <div class="field">
            <label>可用工具</label>
            <div class="row" style="gap:var(--s2);flex-wrap:wrap">
              <?php foreach ($toolLabels as $tname => $tlabel): ?>
                <label style="display:inline-flex;align-items:center;gap:6px;font-size:12.5px">
                  <input type="checkbox" name="tools[]" value="<?= Str::h($tname) ?>" <?= in_array($tname, (array) $a['tools'], true) ? 'checked' : '' ?>>
                  <?= Str::h($tlabel) ?>
                </label>
              <?php endforeach; ?>
            </div>
            <div class="hint">只读工具，不会改你的库；写操作永远要你自己点。</div>
          </div>
          <details style="margin-top:var(--s2)">
            <summary class="muted" style="cursor:pointer;font-size:13px">高级：输出结构样例（给 AI 看的，通常不用改）</summary>
            <div class="hint" style="margin-top:var(--s1)">这只是示范 AI 该按什么形状回话。想换回系统默认，清空后保存再来一次即可。</div>
            <textarea name="output_schema_json" rows="3" style="width:100%;margin-top:var(--s2)" class="mono"><?= Str::h((string) $a['output_schema_json']) ?></textarea>
          </details>
          <div class="field">
            <label>状态</label>
            <select name="status">
              <option value="active" <?= (string) $a['status'] === 'active' ? 'selected' : '' ?>>启用</option>
              <option value="paused" <?= (string) $a['status'] !== 'active' ? 'selected' : '' ?>>停用</option>
            </select>
          </div>
          <div class="row" style="gap:var(--s2)">
            <button class="btn btn-primary btn-sm" type="submit">保存</button>
          </div>
        </form>
        <?php if (empty($a['builtin'])): ?>
          <form method="post" action="<?= Str::h($base) ?>/ai/agents/<?= Str::h((string) $a['id']) ?>/delete" onsubmit="return confirm('删掉这个助手？')" style="padding:0 var(--s2) var(--s2)">
            <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
            <button class="btn btn-sm btn-outline" type="submit">删除</button>
          </form>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>素材卡</h2>
    <span class="muted" style="font-size:12.5px">在「文件」页对 PDF / Word / 文本点「读成素材」，这里就能看到</span>
  </div>
  <div class="card-pad">
    <?php if ($materials === []): ?>
      <p class="muted" style="margin:0">还没有素材。上传一份资料，让 AI 先读成摘要，写初稿时勾上它当参考。</p>
    <?php else: ?>
      <table class="table" style="width:100%">
        <thead><tr><th>文件</th><th>类型</th><th>字数</th><th>摘要</th><th>时间</th></tr></thead>
        <tbody>
        <?php foreach ($materials as $m): ?>
          <tr>
            <td><?= Str::h((string) $m['title']) ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) $m['kind']) ?></td>
            <td><?= (int) $m['chars'] ?></td>
            <td style="max-width:360px"><?= Str::h(mb_substr((string) $m['summary'], 0, 120)) ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h(Views::time((string) $m['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-head">
    <h2>最近几次运行</h2>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($base) ?>/ai/runs">全部</a>
  </div>
  <div class="card-pad">
    <?php if ($recent === []): ?>
      <p class="muted" style="margin:0">还没跑过。去任意一页的「页面编辑」里点「让 AI 写初稿」试试。</p>
    <?php else: ?>
      <ul style="margin:0;padding-left:18px;font-size:13px">
        <?php foreach ($recent as $r): ?>
          <li>
            <span class="mono" style="font-size:12px"><?= Str::h((string) $r['agent_slug']) ?></span>
            · <?= Str::h((string) ($r['action'] !== '' ? $r['action'] : 'run')) ?>
            · <?= Str::h((string) $r['status']) ?>
            · <?= Str::h(Views::time((string) $r['created_at'])) ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>
