'use strict';
const $ = (id) => document.getElementById(id);
const labels = { market: '全市場', sector: '產業', company: '公司', positive: '利多', negative: '利空', neutral: '中性', low: '低', medium: '中', high: '高', none: '無' };
const time = (value) => new Intl.DateTimeFormat('zh-TW', { timeZone: 'Asia/Taipei', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(new Date(value));
let state = null;
let offset = 0;
let busy = false;
let renderingKey = null;
let lastFetch = 0;
function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}
function render() {
  if (!state) return;
  const now = Date.now() + offset;
  const activeEvents = state.events.filter((e) => Date.parse(e.active_at) <= now && Date.parse(e.expires_at) > now);
  $('total').textContent = state.total_generated.toLocaleString('zh-TW');
  $('active').textContent = activeEvents.length;
  const stale = Date.now() - lastFetch > 7000;
  const workerOnline = state.worker_heartbeat_at && now - Date.parse(state.worker_heartbeat_at) <= 8000 && !stale;
  $('worker-status').textContent = stale ? '連線中斷' : workerOnline ? '背景排程運作中' : '背景排程未啟動';
  $('status-dot').classList.toggle('online', Boolean(workerOnline));
  $('clock').textContent = '台北時間 ' + time(now);
  const remaining = state.next_event_at ? Math.max(0, Math.ceil((Date.parse(state.next_event_at) - now) / 1000)) : 0;
  $('countdown').textContent = !workerOnline ? '已暫停' : remaining ? `${remaining}s` : '產生中';
  $('interval').textContent = `每 ${state.interval_seconds} 秒自動產生`;
  $('record-count').textContent = `顯示 ${state.events.length} 筆 / 最多 100 筆`;
  const key = state.events.map((e) => `${e.id}:${Date.parse(e.expires_at) > now}`).join(',');
  if (key === renderingKey && $('events').children.length) return;
  renderingKey = key;
  const fragment = document.createDocumentFragment();
  if (!state.events.length) fragment.append(element('div', 'empty', '目前沒有事件。按下「產生事件」，或啟動背景排程。'));
  state.events.forEach((event) => {
    const expired = Date.parse(event.expires_at) <= now;
    const row = element('article', `event ${event.sentiment}${expired ? ' expired' : ''}`);
    const stamp = element('div', 'stamp');
    stamp.append(element('time', '', time(event.created_at)), element('span', '', event.trigger === 'scheduled' ? '自動產生' : '手動產生'));
    const content = element('div', 'event-content');
    const tags = element('div', 'tags');
    tags.append(element('span', `tag ${event.sentiment}`, labels[event.sentiment]), element('span', 'scope-tag', `${labels[event.scope]} · ${event.target_name}`));
    content.append(tags, element('h3', '', event.title));
    const details = element('p', 'details', `${event.affected_symbols.join(' / ')}　·　強度：${labels[event.strength]}　·　持續 ${event.duration_ticks * event.tick_seconds} 秒`);
    content.append(details);
    const impact = element('div', 'impact');
    impact.append(element('strong', '', `${event.impact_bps > 0 ? '+' : ''}${(event.impact_bps / 100).toFixed(2)}%`), element('span', '', '每次價格更新偏移'), element('small', '', expired ? '已到期' : `有效至 ${time(event.expires_at)}`));
    row.append(stamp, content, impact); fragment.append(row);
  });
  $('events').replaceChildren(fragment);
}
async function refresh() {
  if (busy) return;
  busy = true;
  try {
    const response = await fetch('api.php', { cache: 'no-store' });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || '無法讀取事件');
    state = data; offset = Date.parse(data.server_time) - Date.now(); lastFetch = Date.now();
    $('error').hidden = true; render();
  } catch (error) {
    $('error').textContent = `${error.message}。系統會自動重試。`;
    $('error').hidden = false;
    $('worker-status').textContent = '連線中斷'; $('status-dot').classList.remove('online');
  } finally { busy = false; }
}
$('generator-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const button = $('generate'); button.disabled = true;
  $('feedback').textContent = '正在產生…';
  try {
    const response = await fetch('api.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
      body: JSON.stringify({ scope: $('scope').value || null, sentiment: $('sentiment').value || null }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || '無法產生事件');
    $('feedback').textContent = `已產生${labels[data.event.sentiment]}事件。`;
    await refresh();
  } catch (error) { $('feedback').textContent = error.message; }
  finally { button.disabled = false; }
});
refresh();
setInterval(refresh, 2000);
setInterval(render, 1000);
