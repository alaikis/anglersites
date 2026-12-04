<?php
/** @var string $mode login|register */
/** @var ?string $error */
/** @var string $next */
$isReg = $mode === 'register';
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $isReg ? '注册站点' : '登录' ?> · 渔夫建站</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon-180.png">
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="brand" style="margin-bottom:var(--s5)"><img src="/assets/brand/mark.svg" class="brand-logo" alt="渔夫建站" width="26" height="26"> 渔夫建站</div>
    <h1><?= $isReg ? '注册并创建你的站点' : '登录你的站点' ?></h1>
    <p class="sub"><?= $isReg ? '邮箱 + 密码 + 一个站点名，剩下的交给我们。' : '一个账号管理多个站点。' ?></p>

    <?php if (!empty($error)): ?>
      <div class="alert alert-error"><?= Str::h($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= $isReg ? '/register' : '/login' ?>">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf ?? '') ?>">
      <input type="hidden" name="next" value="<?= Str::h($next ?? '') ?>">
      <div class="field">
        <label for="email">邮箱</label>
        <input type="email" id="email" name="email" autocomplete="email" required value="<?= Str::h($email ?? '') ?>">
      </div>
      <div class="field">
        <label for="password">密码</label>
        <input type="password" id="password" name="password" autocomplete="<?= $isReg ? 'new-password' : 'current-password' ?>" required>
        <?php if ($isReg): ?><div class="hint">至少 12 位，建议用一句你记得住的长句。</div><?php endif; ?>
      </div>
      <?php if ($isReg): ?>
        <div class="field">
          <label for="site_name">站点名</label>
          <input type="text" id="site_name" name="site_name" placeholder="例如：北岸手冲咖啡" required value="<?= Str::h($site_name ?? '') ?>">
          <div class="hint">注册后立刻拥有一个可发布的站点，随时可以改。</div>
        </div>
        <div class="field">
          <label for="invite">邀请码（如管理员已关闭公开注册）</label>
          <input type="text" id="invite" name="invite_code" placeholder="选填">
        </div>
      <?php endif; ?>
      <?php if (!$isReg): ?>
        <div class="field">
          <label for="unlock_code">解锁码（被地区限制挡住时填写）</label>
          <input type="text" id="unlock_code" name="unlock_code" placeholder="选填，由站点管理员生成" autocomplete="one-time-code">
          <div class="hint">如果你在异地/出差时被拦下，可让管理员在「访问控制」生成一次性解锁码。</div>
        </div>
      <?php endif; ?>
      <button class="btn btn-primary" type="submit" style="width:100%;justify-content:center;padding:9px">
        <?= $isReg ? '创建站点' : '登录' ?>
      </button>
    </form>

    <div class="auth-foot">
      <?php if ($isReg): ?>
        已有账号？<a href="/login">直接登录</a>
      <?php else: ?>
        还没有账号？<a href="/register">注册并创建站点</a>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
