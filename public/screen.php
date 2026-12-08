<?php
declare(strict_types=1);
/* 教室大螢幕：掃 QR code 加入、比賽中的地圖和排名、最後的頒獎台。不用登入；開局由管理員的手機控制。 */
require dirname(__DIR__).'/src/bootstrap.php';
pageHeaders("form-action 'none'");
?><!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>潮汐市場大螢幕</title><?= assets('company.css', 'round.css', 'screen.css', 'vendor/qrcode/qrcode.js', 'parts.js', 'motion.js', 'screen.js') ?></head>
<body data-scene="lobby"><header id="head"></header><section id="join"><div id="qr" role="img" aria-label="加入的 QR code"></div><p id="address"></p></section><div id="map" class="map" aria-label="十家公司今天的漲跌"></div><section id="race"><ol id="standings" class="holders"></ol></section><section id="result"></section><section id="crowd"><p id="count"></p><ul id="players"></ul></section><p id="ticker"></p><button type="button" id="full">全螢幕</button></body></html>
