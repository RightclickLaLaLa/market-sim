<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
header('Content-Type: text/html; charset=utf-8');header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
$agentOrigin=MarketSim\AgentPrompts::origin($_SERVER);$h=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES,'UTF-8');
$v=static fn(string $f):int=>filemtime(__DIR__.'/'.$f);
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AI Agent 接入｜潮汐市場</title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="service-desc" type="application/json" href="agent-openapi.json"><link rel="service-doc" type="text/markdown" href="agent-guide.md"><link rel="stylesheet" href="game.css?v=<?= $v('game.css') ?>"><link rel="stylesheet" href="agent.css?v=<?= $v('agent.css') ?>"><script src="agent.js?v=<?= $v('agent.js') ?>" defer></script></head>
<body class="agent-page"><a class="skip" href="#agent-main">跳至接入說明</a>
<header class="topbar"><a class="brand" href="./"><span class="brand-mark" aria-hidden="true"></span><span class="brand-name">潮汐市場</span></a><nav aria-label="主要導覽"><a href="./#market">交易工作台</a><a href="agent.php" aria-current="page">AI Agent 接入</a></nav><div class="topbar-end"><a class="topbar-link" href="./#api-keys">管理 API 金鑰</a></div></header>
<main id="agent-main">
<div class="agent-heading"><div><h1>AI Agent 接入</h1><p>用自己的帳號授權一支金鑰，讓 AI Agent 或你寫的程式讀取行情、管理委託。全部是虛擬資金與虛構公司。</p></div><span class="agent-version">API <?= MarketSim\AgentDiscovery::VERSION ?></span></div>
<div class="agent-layout">
<nav class="agent-index" aria-label="本頁內容">
 <p>開始</p><a href="#overview">選擇接入方式</a><a href="#quickstart">三步驟接上</a><a href="#mcp">MCP 設定</a><a href="#agent-prompt">交給 AI Agent</a>
 <p>API 參考</p><a href="#basics">連線與權限</a><a href="#read">查詢資料</a><a href="#trade">預檢與下單</a><a href="#status">委託狀態</a><a href="#errors">錯誤與重試</a>
 <p>工具</p><a href="#python">Python 客戶端</a><a href="#machine">給程式讀的文件</a>
 <p>管理員</p><a href="#event-agent">市場事件 Agent</a>
</nav>
<div class="agent-body">

<section id="overview"><h2>選擇接入方式</h2>
<div class="agent-paths">
 <a href="#quickstart" class="is-default"><strong>用 MCP 連接<span class="badge">預設</span></strong><span>AI Agent 的標準接法。支援 MCP 的工具（Claude Code、Claude Desktop、Cursor 等）填入網址與金鑰即可，不用安裝任何東西；行情、預檢、下單、撤單都變成 Agent 可以直接呼叫的工具。</span></a>
 <a href="#agent-prompt"><strong>交給 AI Agent</strong><span>複製一段指令給 Agent，它會先用 MCP 連線；環境不支援 MCP 時才改用 HTTP API。</span></a>
 <a href="#python"><strong>用 Python 客戶端</strong><span>下載單一檔案，只用標準函式庫。適合在終端機手動查詢或寫小腳本。</span></a>
 <a href="#basics"><strong>自己呼叫 HTTP API</strong><span>任何語言都可以：一個端點、Bearer 金鑰、JSON 請求。適合自己寫程式或不支援 MCP 的環境。</span></a>
</div>
<p class="agent-note">不論哪一種，第一步都是由帳號本人建立金鑰。金鑰不能儲值或發放資金，也不能替你註冊帳號。MCP 與 HTTP API 用同一把金鑰，權限、頻率限制與操作紀錄完全相同。</p></section>

<section id="quickstart"><h2>三步驟接上（MCP）</h2><ol class="agent-steps">
 <li><strong>建立金鑰</strong><p>登入後到 <a href="./#api-keys">API 金鑰</a>。只查詢選 <code>read</code>；要預檢、下單或撤單選 <code>trade</code>。完整金鑰只顯示一次，可隨時撤銷。</p></li>
 <li><strong>在 AI 工具加入 MCP 伺服器</strong><p>網址填 <code><?= $h($agentOrigin) ?>/mcp.php</code>，標頭填 <code>Authorization: Bearer 你的金鑰</code>。以 Claude Code 為例（金鑰先放在環境變數 <code>MARKET_AGENT_TOKEN</code>）：</p>
<pre><code>claude mcp add --transport http tide-market <?= $h($agentOrigin) ?>/mcp.php --header "Authorization: Bearer $MARKET_AGENT_TOKEN"</code></pre>
 <p>其他工具的設定方式見下方 <a href="#mcp">MCP 設定</a>。不要把金鑰貼進對話或網址。</p></li>
 <li><strong>請 Agent 呼叫 <code>get_started</code></strong><p>這一步不會買賣，只確認帳號、權限和市場是否可以下新單。回應裡 <code>permissions.trade</code> 表示金鑰能交易，<code>readiness.ready_for_new_orders</code> 表示現在可以下新單；若是 <code>false</code>，<code>reasons</code> 會說明原因。</p></li>
</ol>
<p class="agent-note">不支援 MCP 的環境：同樣的檢查可用 HTTP 完成，<code>curl -H "Authorization: Bearer $MARKET_AGENT_TOKEN" "<?= $h($agentOrigin) ?>/agent-api.php?resource=bootstrap"</code>，詳見 <a href="#basics">HTTP API</a>。</p></section>

<section id="mcp"><h2>MCP 設定</h2>
<p>MCP（Model Context Protocol）是 AI 工具連接外部服務的開放標準。本站以 MCP 作為 AI Agent 的預設接入方式：支援 MCP 的工具填入下面的網址與金鑰後，就能直接查行情、預檢與下單。</p>
<div class="agent-table"><table><tbody>
 <tr><th scope="row">網址</th><td><code><?= $h($agentOrigin) ?>/mcp.php</code></td></tr>
 <tr><th scope="row">傳輸方式</th><td>Streamable HTTP（無狀態，每次請求一個 JSON 回覆）</td></tr>
 <tr><th scope="row">驗證</th><td>標頭 <code>Authorization: Bearer 你的金鑰</code>；與 HTTP API 同一把金鑰、同樣的權限、頻率限制與操作紀錄</td></tr>
</tbody></table></div>
<h3>Claude Code</h3><pre><code>claude mcp add --transport http tide-market <?= $h($agentOrigin) ?>/mcp.php --header "Authorization: Bearer $MARKET_AGENT_TOKEN"</code></pre>
<h3>其他支援 MCP 的工具（設定檔）</h3><pre><code>{
  "mcpServers": {
    "tide-market": {
      "type": "http",
      "url": "<?= $h($agentOrigin) ?>/mcp.php",
      "headers": { "Authorization": "Bearer 你的金鑰" }
    }
  }
}</code></pre>
<p class="agent-note">金鑰只放在設定檔或環境變數，不要貼進對話或網址。設定檔的欄位名稱依各工具而略有不同，請以該工具的說明為準。</p>
<h3>提供的工具</h3><p>共 18 個，與 HTTP API 一一對應：<code>get_started</code>、<code>get_market</code>、<code>get_portfolio</code>、<code>get_price_history</code>、<code>preview_order</code>、<code>place_order</code>、<code>cancel_order</code>、<code>get_instruction</code> 等；管理員市場事件金鑰另有 <code>publish_market_event</code> 等。只讀金鑰呼叫下單工具會收到權限錯誤。完整對照見 <a href="agent-guide.md">agent-guide.md</a> 第 11 節。</p></section>

<section id="agent-prompt"><div class="agent-section-heading"><h2>交給 AI Agent</h2><button id="copy-agent-prompt" type="button">複製接入指令</button></div><p>這段指令不含金鑰。Agent 會優先用 MCP 連線（環境不支援時改用 HTTP API），先只做唯讀檢查，不會自行下單。金鑰請另外放在 Agent 的 MCP 設定或執行環境；沒有 MCP、HTTP 或程式執行工具的聊天機器人無法連線。</p><label class="sr-only" for="agent-prompt-text">可複製的 Agent 接入指令</label><textarea id="agent-prompt-text" rows="9" readonly spellcheck="false" data-template="<?= $h(MarketSim\AgentPrompts::TRADE) ?>"><?= $h(MarketSim\AgentPrompts::render(MarketSim\AgentPrompts::TRADE,$agentOrigin)) ?></textarea><p id="copy-agent-status" class="copy-status" role="status" aria-live="polite"></p></section>

<section id="basics"><h2>連線與權限</h2><p class="agent-note">以下是 HTTP API 參考，給自己寫程式或不支援 MCP 的環境；MCP 工具的參數與這裡的欄位相同（去掉 <code>action</code>）。</p>
<div class="agent-table"><table><tbody>
 <tr><th scope="row">端點</th><td><code>GET /agent-api.php?resource=…</code> 查詢；<code>POST /agent-api.php</code> 送出 JSON <code>{"action": …}</code></td></tr>
 <tr><th scope="row">認證</th><td><code>Authorization: Bearer &lt;金鑰&gt;</code>；POST 另加 <code>Content-Type: application/json</code>，內容最多 8 KB</td></tr>
 <tr><th scope="row">金額</th><td>一律整數「分」：<code>5000</code> = NT$50.00；股數為 1–1,000,000 的整數</td></tr>
 <tr><th scope="row">時間</th><td>RFC 3339 UTC；網站顯示台北時間。報價每 5 秒更新，超過 20 秒視為過期</td></tr>
 <tr><th scope="row">頻率</th><td>每支金鑰每 60 秒 60 次。收到 429 請依 <code>Retry-After</code> 等待</td></tr>
</tbody></table></div>
<h3>金鑰權限</h3>
<div class="agent-table"><table><thead><tr><th scope="col">權限</th><th scope="col">可以做</th><th scope="col">不能做</th></tr></thead><tbody>
 <tr><td><code>read</code></td><td>查詢自己的資產、委託、成交，以及公開行情</td><td>預檢、下單、撤單</td></tr>
 <tr><td><code>trade</code></td><td><code>read</code> 全部，加上 <code>preview_order</code>、<code>order</code>、<code>cancel_order</code>、<code>join</code></td><td>發放資金、操作別人的帳號</td></tr>
 <tr><td><code>market_events</code></td><td>僅管理員：公開行情與<a href="#event-agent">市場事件</a></td><td>讀取私人交易資料、交易</td></tr>
</tbody></table></div></section>

<section id="read"><h2>查詢資料</h2><p><code>GET /agent-api.php?resource=名稱</code></p>
<div class="agent-table"><table><thead><tr><th scope="col">resource</th><th scope="col">內容</th></tr></thead><tbody>
 <tr><td><code>bootstrap</code></td><td>帳號、權限、規則與「現在能不能下新單」。開始工作前先讀這個</td></tr>
 <tr><td><code>market</code></td><td>每檔股票的代號、成交價、最佳買賣價、五檔委託簿、參考價與漲跌停</td></tr>
 <tr><td><code>portfolio</code></td><td>可用與圈存資金、多空部位、總資產</td></tr>
 <tr><td><code>instructions</code></td><td>所有掛單中的委託，加上最近 100 筆已結束的委託</td></tr>
 <tr><td><code>instruction</code></td><td>單一委託：帶 <code>instruction_id</code> 或 <code>idempotency_key</code> 其中一個</td></tr>
 <tr><td><code>orders</code></td><td>最近 100 筆成交</td></tr>
 <tr><td><code>history</code></td><td>K 線：<code>symbol</code>、<code>from</code>/<code>to</code>（含時區）或 <code>range=all</code>、<code>interval=auto</code> 或秒數</td></tr>
 <tr><td><code>events</code>・<code>leaderboard</code>・<code>status</code></td><td>市場消息、排行榜、伺服器與市場狀態</td></tr>
</tbody></table></div></section>

<section id="trade"><h2>預檢與下單</h2>
<p>先用 <code>preview_order</code> 試算，確認後把 <code>action</code> 換成 <code>order</code>，<strong>其他欄位和識別碼都不變</strong>再送出。預檢不成交、不圈存，也不保證送出時的價格。</p>
<pre><code>POST /agent-api.php
{
  "action": "preview_order",
  "symbol": "NOVA",
  "side": "buy",
  "quantity": 100,
  "order_type": "limit",
  "limit_price_cents": 12500,
  "time_in_force": "ROD",
  "idempotency_key": "9f1c2d7e-0b4a-4e8f-a1d3-5c6b7e8f9a01"
}</code></pre>
<div class="agent-table"><table><thead><tr><th scope="col">欄位</th><th scope="col">說明</th></tr></thead><tbody>
 <tr><td><code>side</code></td><td><code>buy</code> 買進、<code>sell</code> 賣出持股、<code>short</code> 放空、<code>cover</code> 買回空單</td></tr>
 <tr><td><code>order_type</code></td><td><code>market</code> 市價（預設），或 <code>limit</code> 限價，須加 <code>limit_price_cents</code>，且在當日漲跌停 ±10% 內，並符合台股升降單位（10 元以下 0.01、50 元以下 0.05、100 元以下 0.1、500 元以下 0.5、1000 元以下 1、以上 5 元），否則回 <code>invalid_tick_size</code></td></tr>
 <tr><td><code>time_in_force</code></td><td>比照台股：<code>ROD</code> 當日有效（限價預設），<code>IOC</code> 立即成交、剩餘取消（市價預設），<code>FOK</code> 全部成交否則整筆拒絕。市價 ROD 的剩餘股數會掛在委託簿，並以漲停價圈存</td></tr>
 <tr><td><code>idempotency_key</code></td><td>每一筆新委託產生一個（8–64 個英數、<code>_</code>、<code>-</code>，例如 UUID）。重試時沿用同一個，伺服器就不會重複下單</td></tr>
</tbody></table></div>
<p>撤單：<code>{"action":"cancel_order","instruction_id":123}</code>，重複送出也安全。撮合依價格優先、時間優先，成交價為掛單方的價格；買賣雙方各收 0.0399% 手續費。不會和自己的掛單成交。</p></section>

<section id="status"><h2>委託狀態</h2><p class="agent-note">HTTP 200 只代表請求已處理，<strong>不代表已成交</strong>。請看 <code>order.status</code> 與 <code>filled_quantity</code>。</p>
<div class="agent-table"><table><thead><tr><th scope="col">status</th><th scope="col">代表什麼</th><th scope="col">接下來</th></tr></thead><tbody>
 <tr><td><code>pending</code></td><td>掛在委託簿上，資源已圈存；<code>filled_quantity</code> 可能已大於 0</td><td>查詢或撤單，不能當成已全部買到</td></tr>
 <tr><td><code>filled</code></td><td>全部成交；<code>price_cents</code> 是成交均價</td><td>讀取實際金額與手續費</td></tr>
 <tr><td><code>cancelled</code></td><td>已停止；<code>reason</code> 說明原因（撤單、流動性不足、收盤到期等）</td><td>依 <code>filled_quantity</code> 判斷成交了多少</td></tr>
</tbody></table></div>
<p>撤單和查詢請用 <code>instruction_id</code>，不要用成交 ID。</p></section>

<section id="errors"><h2>錯誤與重試</h2>
<p>判斷時請看回應的 <code>code</code>，不要比對中文訊息。</p>
<div class="agent-table"><table><thead><tr><th scope="col">狀態</th><th scope="col">處理方式</th></tr></thead><tbody>
 <tr><td>401 <code>invalid_token</code></td><td>請帳號本人提供有效、未撤銷的金鑰</td></tr>
 <tr><td>403 <code>insufficient_scope</code></td><td>金鑰權限不足；不要自動建立或升級金鑰</td></tr>
 <tr><td>409 <code>key_conflict</code></td><td>同一個識別碼送了不同內容；先查回原委託，不要換新識別碼</td></tr>
 <tr><td>409 其他</td><td>市場未開放、報價過期、資金或股數不足等；更新狀態後回報原因</td></tr>
 <tr><td>422</td><td>欄位錯誤，修正後再送</td></tr>
 <tr><td>429</td><td>依 <code>Retry-After</code> 等待</td></tr>
 <tr><td>5xx、逾時、斷線</td><td>結果「不明」，不是失敗：照下面的方式查回原單</td></tr>
</tbody></table></div>
<h3 id="recovery">結果不明時</h3>
<p>交易可能在回應之前已經入帳。保留原本的內容與 <code>idempotency_key</code>，先查回原單：</p>
<pre><code>GET /agent-api.php?resource=instruction&amp;idempotency_key=原本的識別碼</code></pre>
<p>查到就依實際狀態處理；查不到（404）也可能還在處理，稍候再查，或用<strong>完全相同的內容與識別碼</strong>重送。不要換一個新識別碼重下。</p></section>

<section id="python"><h2>Python 客戶端</h2><p>單一檔案、只用標準函式庫，需要 Python 3.10 以上。先設定 <code>MARKET_BASE_URL</code> 和 <code>MARKET_AGENT_TOKEN</code>。</p>
<p><a class="agent-download" href="downloads/market_agent.py" download>下載 market_agent.py</a></p>
<pre><code>python market_agent.py doctor      # 唯讀連線檢查
python market_agent.py market      # 行情與五檔
python market_agent.py portfolio   # 資產與部位
python market_agent.py preview --symbol NOVA --side buy --quantity 100 \
  --order-type limit --limit-price-cents 12500 --idempotency-key 我的識別碼</code></pre>
<p>每個子命令都有 <code>--help</code>。真正的 <code>order</code> 與 <code>cancel</code> 必須加上 <code>--execute</code> 才會送出。</p></section>

<section id="machine"><h2>給程式讀的文件</h2><p>以下是給 Agent 和程式讀取的原始檔，內容為英文或 JSON，不是給人閱讀的網頁。上方「交給 AI Agent」的指令已經會引導 Agent 讀這些檔案。</p>
<div class="agent-resources">
 <a href="agent-guide.md"><strong>agent-guide.md</strong><span>Agent 操作指南（Markdown）：完整流程、規則與錯誤處理</span></a>
 <a href="agent-openapi.json"><strong>agent-openapi.json</strong><span>OpenAPI 3.1 規格，可匯入支援 HTTP 工具的 Agent</span></a>
 <a href="#mcp"><strong>mcp.php</strong><span>MCP 伺服器端點（Streamable HTTP），Agent 的預設接入點</span></a>
 <a href="agent-info.php"><strong>agent-info.php</strong><span>公開的能力清單：版本、權限、單位、限制（JSON）</span></a>
 <a href="llms.txt"><strong>llms.txt</strong><span>給語言模型的入口索引</span></a>
</div></section>

<section id="event-agent"><div class="agent-section-heading"><h2>管理員：市場事件 Agent</h2><button id="copy-event-agent-prompt" type="button">複製事件 Agent 指令</button></div>
<p>只有管理員能建立 <code>market_events</code> 專用金鑰，讓外部 Agent 發布市場消息；價格影響由程式決定，Agent 不能指定股價。這支金鑰不能讀取私人交易資料、交易或發放資金，伺服器也不會因此啟動 AI 模型。</p>
<details><summary>規則與限制</summary><ul>
 <li>先確認 <code>ready_for_market_events</code>，再用 <code>preview_market_event</code> 預檢；發布或終止前需要管理員對該則事件的明確授權。</li>
 <li>每個帳號發布間隔至少 30 秒；同帳號最多 3 則、全市場最多 5 則未結束事件（含尚未生效者）。</li>
 <li>期限 15–120 秒、5 秒的倍數，從下一個 5 秒報價批次起生效。</li>
 <li>撤銷金鑰只停止後續操作，已發布事件仍會到期；終止事件只停止後續影響，不還原股價或成交。</li>
</ul></details>
<label class="sr-only" for="event-agent-prompt-text">可複製的事件 Agent 接入指令</label><textarea id="event-agent-prompt-text" rows="12" readonly spellcheck="false" data-template="<?= $h(MarketSim\AgentPrompts::EVENT) ?>"><?= $h(MarketSim\AgentPrompts::render(MarketSim\AgentPrompts::EVENT,$agentOrigin)) ?></textarea><p id="copy-event-agent-status" class="copy-status" role="status" aria-live="polite"></p></section>

</div></div><footer><span>僅供模擬交易・不涉及真實證券或金錢</span><a href="./">返回交易平台</a></footer></main></body></html>
