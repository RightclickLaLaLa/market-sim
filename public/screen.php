<?php
declare(strict_types=1);
// The big screen for a room (2026-12-08): scan to join, the market and the ranking during a round, then the podium.
// Public and without an account; everything on it is in the public snapshot. A round is started from an administrator's phone.
require dirname(__DIR__).'/src/bootstrap.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
$v=static fn(string $f): string=>$f.'?v='.filemtime(__DIR__.'/'.$f);
?><!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>潮汐市場大螢幕</title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="<?= $v('company.css') ?>"><link rel="stylesheet" href="<?= $v('round.css') ?>"><link rel="stylesheet" href="<?= $v('screen.css') ?>"><script src="vendor/qrcode/qrcode.js?v=1.4.4" defer></script><script src="<?= $v('parts.js') ?>" defer></script><script src="<?= $v('motion.js') ?>" defer></script><script src="<?= $v('screen.js') ?>" defer></script></head>
<body data-scene="lobby"><header id="head"></header><section id="join"><div id="qr" role="img" aria-label="加入的 QR code"></div><p id="address"></p></section><div id="map" class="map" aria-label="十家公司今天的漲跌"></div><section id="race"><ol id="standings" class="holders"></ol></section><section id="result"></section><section id="crowd"><p id="count"></p><ul id="players"></ul></section><p id="ticker" aria-live="off"></p><button type="button" id="full" aria-label="全螢幕">全螢幕</button></body></html>
