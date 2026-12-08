<?php
declare(strict_types=1);
/* AI 幫你玩（AI Agent 接入）：3 步驟超簡單教學，技術細節收在最下面摺疊區。 */
require dirname(__DIR__).'/src/bootstrap.php';
pageHeaders();
$origin = MarketSim\AgentPrompts::origin($_SERVER);
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$mcp = $h($origin).'/mcp.php';
$table = static function (array $heads, array ...$rows): string {
    $cells = static fn(array $row, string $tag): string => '<tr>'.implode('', array_map(static fn(string $x): string => "<$tag>$x</$tag>", $row)).'</tr>';
    return '<div class="agent-table"><table>'.($heads ? '<thead>'.$cells($heads, 'th').'</thead>' : '').'<tbody>'.implode('', array_map(static fn(array $r): string => $cells($r, 'td'), $rows)).'</tbody></table></div>';
};
$prompt = static fn(string $id, string $name, string $text, int $rows): string => "<textarea id=\"$id\" rows=\"$rows\" readonly spellcheck=\"false\" aria-label=\"$name\" data-template=\"".$h($text).'">'.$h(MarketSim\AgentPrompts::render($text, $origin)).'</textarea><p class="copy-status" role="status"></p>';
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AI 幫你玩｜潮汐市場</title><link rel="service-desc" type="application/json" href="agent-openapi.json"><link rel="service-doc" type="text/markdown" href="agent-guide.md"><?= assets('game.css', 'agent.css', 'parts.js', 'agent.js') ?></head>
<body class="agent-page"><a class="skip" href="#agent-main">跳至內容</a>
<header class="topbar"><a class="brand" href="./"><span class="brand-mark" aria-hidden="true"></span><span class="brand-name">潮汐市場</span></a><nav aria-label="主要導覽"><a href="./#market">行情</a><a href="agent.php" aria-current="page">AI 幫你玩</a></nav><div class="topbar-end"><a class="topbar-link" href="./#api-keys">管理金鑰</a></div></header>
<main id="agent-main">
<div class="agent-heading"><div><h1>讓 AI 幫你玩股票</h1><p>貼一個網址給你的 AI（Claude、Cursor、VS Code），就能直接用說話查行情、買賣股票，完全不用寫程式。</p></div><span class="agent-version">API <?= MarketSim\AgentDiscovery::VERSION ?></span></div>
<div class="agent-layout">
<nav class="agent-index" aria-label="本頁內容">
 <p>快速上手</p><a href="#quickstart">3 步驟接上</a><a href="#examples">可以直接這樣說</a><a href="#clients">各工具貼法</a><a href="#agent-prompt">一鍵指令</a>
 <p>更多</p><a href="#dev-docs">開發者文件</a>
</nav>
<div class="agent-body">

<section id="quickstart"><h2>3 步驟接上 AI（30 秒完成）</h2>
<div class="agent-url"><span>連接網址</span><code id="mcp-url"><?= $mcp ?></code><button type="button" class="primary" data-copy-url>一鍵複製網址</button></div>
<p id="copy-url-status" class="copy-status" role="status"></p>
<ol class="agent-steps">
 <li><strong>貼上網址</strong><p>在你的 AI 工具裡找到「連接器」或「MCP」設定，新增一個並貼上上面這串網址（不知道在哪看下方<a href="#clients">各工具貼法</a>）。</p></li>
 <li><strong>登入並按「允許」</strong><p>瀏覽器會自動跳出潮汐市場授權頁。選「只能查看」或「查看與交易」，按「允許」就好。在同一個瀏覽器玩的人不用再登入；換了瀏覽器才需要密碼帳號（<a href="./?auth=register">另外註冊一個</a>）。</p></li>
 <li><strong>直接跟 AI 聊天</strong><p>回到 AI 對話框打字就能查行情或下單，不想用了隨時去<a href="./#api-keys">管理金鑰</a>一鍵撤銷。</p></li>
</ol>
</section>

<section id="examples"><h2>接好後可以直接這樣說</h2>
<ul class="agent-examples">
 <li>「現在哪一支股票漲最多？櫻島麻衣跟牧之原翔子誰比較強？」</li>
 <li>「幫我看我的帳戶剩多少現金、目前賺多少？」</li>
 <li>「幫我用市價買 10 股潮汐大盤ETF。」</li>
 <li>「幫我掛單：55 元買 20 股櫻島麻衣，如果沒成交晚點再說。」</li>
</ul>
<p class="agent-note">放心：AI 不能替你儲值、發錢或動別人的帳號，而且下單前大多數 AI 工具會先跳出確認問你。</p></section>

<section id="clients"><h2>各工具要貼在哪裡？</h2>
<details class="agent-client" open><summary>Claude（網頁版／桌面版，最簡單）</summary>
<ol><li>打開右上角「設定」→「連接器」→ 按「新增自訂連接器」。</li><li>名稱打「潮汐市場」，網址貼上 <code><?= $mcp ?></code>，按新增。</li><li>按「連接」，在跳出的網頁登入並按「允許」就完成了！</li></ol></details>
<details class="agent-client"><summary>Claude Code</summary>
<pre><code>claude mcp add --transport http tide-market <?= $mcp ?></code></pre>
<p>貼進終端機後，在 Claude Code 輸入 <code>/mcp</code> 選 <code>tide-market</code> 登入即可。</p></details>
<details class="agent-client"><summary>Cursor</summary>
<p>「Settings」→「MCP」→「Add new MCP server」，或在 <code>~/.cursor/mcp.json</code> 加入：</p>
<pre><code>{
  "mcpServers": {
    "tide-market": { "url": "<?= $mcp ?>" }
  }
}</code></pre></details>
<details class="agent-client"><summary>VS Code（GitHub Copilot）</summary>
<p>在專案的 <code>.vscode/mcp.json</code> 加入後按「Start」登入：</p>
<pre><code>{
  "servers": {
    "tide-market": { "type": "http", "url": "<?= $mcp ?>" }
  }
}</code></pre></details>
<details class="agent-client"><summary>常見問題</summary>
<?= $table([],
 ['AI 說權限不足不能下單', '剛剛授權時選到「只能查看」。到 <a href="./#api-keys">管理金鑰</a> 撤銷後重新連接，改選「查看與交易」。'],
 ['連線失敗或說沒登記', '確認網址結尾是 <code>/mcp.php</code>，移除連接器後重新新增一次。'],
 ['不支援跳出網頁登入的工具', '去 <a href="./#api-keys">管理金鑰</a> 建一把金鑰，在設定加上標頭 <code>Authorization: Bearer 你的金鑰</code>（不要貼進聊天視窗）。']) ?>
</details>
</section>

<section id="agent-prompt"><div class="agent-section-heading"><h2>懶得自己設？直接複製這段丟給 AI</h2><button data-copy="agent-prompt-text" type="button">複製給 AI 的指令</button></div>
<p>如果你用的是 Claude Code、Codex 等會操作電腦的 AI，直接複製貼給它，它會自動幫你檢查連線（一開始只會唯讀查看，不會亂下單）。</p>
<?= $prompt('agent-prompt-text', 'Agent 接入指令', MarketSim\AgentPrompts::TRADE, 7) ?></section>

<section id="dev-docs">
<details class="agent-dev"><summary>進階開發者文件（自己寫程式呼叫 HTTP API、Python 腳本、錯誤代碼、管理員事件）</summary>

<div id="basics"><h3>連線與權限（HTTP API）</h3>
<?= $table([],
 ['端點', '<code>GET /agent-api.php?resource=…</code> 查詢；<code>POST /agent-api.php</code> 送出 JSON <code>{"action": …}</code>'],
 ['認證', '<code>Authorization: Bearer &lt;金鑰&gt;</code>；POST 加 <code>Content-Type: application/json</code>（上限 8 KB）'],
 ['金額與股數', '金額一律整數「分」（<code>5000</code> = 50.00 元）；股數為 1–1,000,000 整數'],
 ['頻率限制', '每把金鑰每 60 秒 60 次；收到 429 依 <code>Retry-After</code> 等待']) ?>
<?= $table(['權限', '可以做', '不能做'],
 ['<code>read</code>', '查行情、資產、委託與成交', '預檢、下單、撤單'],
 ['<code>trade</code>', '<code>read</code> 全部＋<code>preview_order</code>／<code>order</code>／<code>cancel_order</code>／<code>join</code>', '發錢、動別人帳號'],
 ['<code>market_events</code>', '僅管理員：發布與終止市場事件', '查私人資產、下單']) ?></div>

<div id="read"><h3>查詢資料（GET /agent-api.php?resource=名稱）</h3>
<?= $table(['resource', '內容'],
 ['<code>bootstrap</code>', '帳號、權限、規則與開市狀態'],
 ['<code>market</code>', '各股代號、現價、五檔委託簿與漲跌停'],
 ['<code>portfolio</code>', '可用資金、持股與空單'],
 ['<code>instructions</code>・<code>instruction</code>・<code>orders</code>', '掛單與最近 100 筆成交'],
 ['<code>history</code>・<code>events</code>・<code>leaderboard</code>・<code>status</code>', 'K 線、消息、排行榜、市場狀態']) ?></div>

<div id="trade"><h3>預檢與下單（POST /agent-api.php）</h3>
<pre><code>{
  "action": "preview_order",
  "symbol": "RCAI",
  "side": "buy",
  "quantity": 100,
  "order_type": "limit",
  "limit_price_cents": 12500,
  "time_in_force": "ROD",
  "idempotency_key": "9f1c2d7e-0b4a-4e8f-a1d3-5c6b7e8f9a01"
}</code></pre>
<p>試算無誤把 <code>action</code> 換成 <code>order</code>（同 <code>idempotency_key</code>）送出。撤單送 <code>{"action":"cancel_order","instruction_id":123}</code>。</p></div>

<div id="status"><h3>委託狀態與錯誤代碼</h3>
<?= $table(['代碼 / 狀態', '說明'],
 ['<code>pending</code> / <code>filled</code> / <code>cancelled</code>', '委託中 / 全部成交 / 已取消（依 <code>filled_quantity</code> 判斷實際成交量）'],
 ['401 <code>invalid_token</code> / 403 <code>insufficient_scope</code>', '金鑰無效或權限不足'],
 ['409 <code>key_conflict</code> / 5xx 逾時', '先用原本的 <code>idempotency_key</code> 查回原委託，不要換新識別碼重送']) ?></div>

<div id="python"><h3>Python 客戶端</h3>
<p>單一檔案（Python 3.10+，免裝套件）。先設環境變數 <code>MARKET_BASE_URL</code> 與 <code>MARKET_AGENT_TOKEN</code>：<a class="agent-download" href="downloads/market_agent.py" download>下載 market_agent.py</a></p>
<pre><code>python market_agent.py doctor
python market_agent.py market
python market_agent.py portfolio</code></pre></div>

<div id="machine"><h3>規格原始檔</h3>
<div class="agent-resources">
 <a href="agent-guide.md"><strong>agent-guide.md</strong><span>完整操作指南（Markdown）</span></a>
 <a href="agent-openapi.json"><strong>agent-openapi.json</strong><span>OpenAPI 3.1 規格</span></a>
 <a href="agent-info.php"><strong>agent-info.php</strong><span>公開能力清單（JSON）</span></a>
 <a href="llms.txt"><strong>llms.txt</strong><span>LLM 入口索引</span></a>
</div></div>

<div id="event-agent"><div class="agent-section-heading"><h3>管理員：市場事件 Agent</h3><button data-copy="event-agent-prompt-text" type="button">複製事件 Agent 指令</button></div>
<p>僅管理員可建 <code>market_events</code> 金鑰，讓外部 Agent 發布或終止市場新聞（價格影響由伺服器模型計算）。</p>
<?= $prompt('event-agent-prompt-text', '事件 Agent 接入指令', MarketSim\AgentPrompts::EVENT, 10) ?></div>

</details></section>

</div></div><footer><a href="./">回到潮汐市場</a></footer></main></body></html>
