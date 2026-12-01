<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
session_start(webSessionOptions());
$legacyUser=isset($_SESSION['user_id'])?(new MarketSim\Users(gameDb()))->get((int)$_SESSION['user_id']):null;
if(!$legacyUser||$legacyUser['is_demo']||$legacyUser['username']===null){session_write_close();http_response_code(401);echo '請先註冊個人帳號並登入。';exit;}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
session_write_close();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
?>
<!doctype html>
<html lang="zh-Hant">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
  <title>市場事件實驗室｜模擬投資競賽</title>
  <link rel="stylesheet" href="style.css">
  <script src="app.js" defer></script>
</head>
<body>
  <header class="masthead"><a class="brand" href="./"><span class="brand-mark" aria-hidden="true">波</span><span>波段實驗室<small>模擬投資競賽 / 開發原型</small></span></a><span class="edition">EVENT LAB <span>v0.1</span></span></header>
  <main>
    <section class="intro"><div><p class="eyebrow">市場，從一則消息開始。</p><h1>市場事件實驗室</h1><p class="lead">觀察一則事件如何影響整個市場、一個產業，或一家公司。</p></div><div class="system-status"><span id="status-dot" class="dot"></span><span id="worker-status">連線中</span><small id="clock">—</small></div></section>
    <section class="summary" aria-label="市場事件統計">
      <div><span class="stat-label">累計事件</span><strong id="total">—</strong><small>包含已到期事件</small></div>
      <div><span class="stat-label">目前有效</span><strong id="active">—</strong><small>期限內持續產生影響</small></div>
      <div><span class="stat-label">下一則自動事件</span><strong id="countdown">—</strong><small id="interval">背景排程載入中</small></div>
    </section>
    <div class="workspace">
      <aside class="controls">
        <p class="eyebrow">手動測試</p><h2>產生下一則事件</h2><p class="muted">指定情境，或交給系統隨機抽選。手動操作不會延後自動排程。</p>
        <form id="generator-form">
          <label for="scope">影響範圍</label><select id="scope" name="scope"><option value="">隨機範圍</option><option value="market">全市場</option><option value="sector">單一產業</option><option value="company">個別公司</option></select>
          <label for="sentiment">事件方向</label><select id="sentiment" name="sentiment"><option value="">隨機方向</option><option value="positive">利多</option><option value="negative">利空</option><option value="neutral">中性</option></select>
          <button id="generate" type="submit">產生事件 <span aria-hidden="true">↗</span></button>
        </form>
        <p id="feedback" role="status" aria-live="polite"></p>
        <div class="rule-note"><h3>事件怎麼運作？</h3><p>目前使用預設模板，尚未連接 AI。事件偏移介於每次更新 −1.00% 至 +1.00%，有效期限 15–40 秒。</p><p>偏移是價格模型的輸入，並非保證漲跌幅。本頁尚未計算股價。</p></div>
        <a class="download" href="api.php?download=1" download>下載近期事件 JSON <span aria-hidden="true">↓</span></a>
      </aside>
      <section class="feed" aria-labelledby="feed-title"><div class="feed-heading"><div><p class="eyebrow">共用市場動態</p><h2 id="feed-title">事件時間線</h2></div><span id="record-count">保留最近 100 筆</span></div><div id="error" role="alert" hidden></div><div id="events"><div class="empty">正在讀取市場事件…</div></div></section>
    </div>
    <section class="universe"><div><p class="eyebrow">虛構市場</p><h2>6 家公司，3 個產業</h2></div><div class="company-group"><span>科技</span><p>星河科技 <b>NOVA</b> ／ 晶禾電子 <b>CHIP</b></p></div><div class="company-group"><span>能源</span><p>日曜能源 <b>SUN</b> ／ 綠川電力 <b>GRID</b></p></div><div class="company-group"><span>消費</span><p>森日生活 <b>MORI</b> ／ 味境食品 <b>TASTE</b></p></div></section>
  </main>
  <footer><span>僅供課程模擬，所有公司與消息均屬虛構。</span><span>事件引擎 → 價格引擎 → 交易 → 排名</span></footer>
</body>
</html>
