// Draws the report's ER figures (crow's-foot notation) as SVG from a schema dump.
// Usage: node docs/er/render-er.cjs <schema.json> <out-dir>
//   schema.json comes from bin/er-diagram.php --json (live information_schema, read-only).
// Relationships, keys and cardinality come from the schema; only the layout below is hand-placed.
const fs = require('fs'), path = require('path');
const [schemaFile, outDir] = process.argv.slice(2);
const S = JSON.parse(fs.readFileSync(schemaFile, 'utf8'));
const { figures, gloss } = require('./figures.cjs');

const cols = {}; for (const c of S.columns) (cols[c.t] ??= []).push(c);
const uniques = {}; for (const u of S.uniques) (uniques[u.t] ??= []).push(u.cs);
const fkCols = {}, fkTarget = {}; for (const f of S.fks) for (const c of f.c.split(',')) { (fkCols[f.t] ??= new Set()).add(c); ((fkTarget[f.t] ??= {})[c] ??= []).push(f.rt); }
for (const t of S.tables) if (!gloss[t]) throw new Error('no gloss for ' + t);

const FONT = `'Microsoft JhengHei','Noto Sans TC',sans-serif`, MONO = `Consolas,'Cascadia Mono',monospace`;
const width = s => [...s].reduce((w, ch) => w + (ch.charCodeAt(0) > 0x2e80 ? 13 : 7.2), 0);
const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;');
const HEAD = 40, ROW = 18;

function box(spec) {
  const t = spec.t, all = cols[t];
  let rows = [];
  if (!spec.stub) {
    const keys = all.filter(c => c.k === 'PRI' || fkCols[t]?.has(c.c));
    const extra = spec.cols === 'all' ? all.filter(c => !keys.includes(c)) : all.filter(c => (spec.cols || []).includes(c.c) && !keys.includes(c));
    rows = [...keys, ...extra].map(c => {
      const tags = [c.k === 'PRI' ? 'PK' : '', fkCols[t]?.has(c.c) ? 'FK' : '', c.k === 'UNI' ? 'UK' : ''].filter(Boolean).join(',');
      const target = fkTarget[t]?.[c.c]; const type = target ? '→ ' + [...new Set(target)].join('/') : c.ty.replace(/\(.*$/, '').replace(' unsigned', '');
      return { tags, name: c.c, type, fk: !!target, nullable: c.n === 'YES' };
    });
    const hidden = all.length - rows.length;
    if (hidden > 0) rows.push({ more: `… 另 ${hidden} 個欄位` });
  }
  const tagW = Math.max(0, ...rows.map(r => (r.tags || '').length * 6.2)) + 8;
  const w = Math.max(width(t) + 16, width(gloss[t] + (spec.stub ? '（見他圖）' : '')) + 18, ...rows.map(r => r.more ? width(r.more) + 20 : 8 + tagW + width(r.name) + 16 + width(r.type) * 0.95 + 10), 120);
  const h = HEAD + (rows.length ? rows.length * ROW + 8 : 0);
  return { ...spec, w: Math.ceil(w), h, rows, tagW };
}

// Point where the segment from a box's centre toward (tx,ty) leaves the box.
function exitPoint(b, tx, ty) {
  const cx = b.x + b.w / 2, cy = b.y + b.h / 2, dx = tx - cx, dy = ty - cy;
  const sx = dx ? (b.w / 2) / Math.abs(dx) : Infinity, sy = dy ? (b.h / 2) / Math.abs(dy) : Infinity, s = Math.min(sx, sy);
  return { x: cx + dx * s, y: cy + dy * s, side: sx < sy ? (dx > 0 ? 'r' : 'l') : (dy > 0 ? 'b' : 't') };
}

// Crow's-foot end marker at p, the line arriving from direction (ux,uy) (unit vector pointing into the box).
function marker(p, ux, uy, kind) {
  const px = -uy, py = ux, at = (d, o) => [p.x - ux * d + px * o, p.y - uy * d + py * o];
  const line = (a, b) => `<line x1="${a[0].toFixed(1)}" y1="${a[1].toFixed(1)}" x2="${b[0].toFixed(1)}" y2="${b[1].toFixed(1)}"/>`;
  const bar = d => line(at(d, -6), at(d, 6));
  const circle = d => { const c = at(d, 0); return `<circle cx="${c[0].toFixed(1)}" cy="${c[1].toFixed(1)}" r="4" fill="#fff"/>`; };
  const crow = () => line(at(10, 0), at(0, -7)) + line(at(10, 0), at(0, 0)) + line(at(10, 0), at(0, 7));
  return { one: bar(6) + bar(11), zeroOne: bar(6) + circle(15), many: crow() + bar(14), zeroMany: crow() + circle(16) }[kind];
}

function render(fig) {
  const boxes = {}; for (const spec of fig.tables) boxes[spec.t] = box(spec);
  // Layout: x, y are given per table; 'below' stacks under another table.
  for (const b of Object.values(boxes)) if (b.below) { const a = boxes[b.below]; b.x = a.x + (b.dx || 0); b.y = a.y + a.h + (b.gap ?? 36); }
  const full = new Set(fig.tables.filter(t => !t.stub).map(t => t.t));
  const edges = S.fks.filter(f => boxes[f.t] && boxes[f.rt] && full.has(f.t) && !(fig.skip || []).includes(`${f.t}.${f.c}`) && !(fig.hubs || []).includes(f.rt));
  // Parallel FKs between the same pair are drawn side by side.
  const pairCount = {}, pairIndex = {};
  for (const e of edges) { const k = [e.t, e.rt].sort().join('|'); pairCount[k] = (pairCount[k] || 0) + 1; }
  let svgEdges = '', svgLabels = '';
  for (const e of edges) {
    const k = [e.t, e.rt].sort().join('|'), i = (pairIndex[k] = (pairIndex[k] || 0) + 1) - 1, n = pairCount[k];
    const c = boxes[e.t], p = boxes[e.rt];
    let ccx = c.x + c.w / 2, ccy = c.y + c.h / 2, pcx = p.x + p.w / 2, pcy = p.y + p.h / 2;
    let dx = pcx - ccx, dy = pcy - ccy, len = Math.hypot(dx, dy), off = (i - (n - 1) / 2) * 18 * (e.t < e.rt ? 1 : -1); // same side for either direction
    const ox = -dy / len * off, oy = dx / len * off;
    const route = fig.routes?.[`${e.t}.${e.c}`];
    const a = exitPoint({ ...c, x: c.x + ox, y: c.y + oy }, pcx + ox, pcy + oy), b = exitPoint({ ...p, x: p.x + ox, y: p.y + oy }, ccx + ox, ccy + oy);
    const pts = route ? [a, ...route.map(([x, y]) => ({ x, y })), b] : [a, b];
    if (route) { // re-aim the end points at the first/last waypoint
      Object.assign(pts[0], exitPoint(c, route[0][0], route[0][1]));
      Object.assign(pts[pts.length - 1], exitPoint(p, route.at(-1)[0], route.at(-1)[1]));
    }
    const nullable = e.c.split(',').some(cn => cols[e.t].find(x => x.c === cn)?.n === 'YES');
    const one = (uniques[e.t] || []).includes(e.c);
    const u = (from, to) => { const L = Math.hypot(to.x - from.x, to.y - from.y); return [(to.x - from.x) / L, (to.y - from.y) / L]; };
    const [cux, cuy] = u(pts[1], pts[0]), [pux, puy] = u(pts.at(-2), pts.at(-1));
    const d = 'M' + pts.map(q => `${q.x.toFixed(1)},${q.y.toFixed(1)}`).join(' L');
    svgEdges += `<g class="edge"><path d="${d}" fill="none"/>${marker(pts[0], cux, cuy, one ? 'zeroOne' : 'zeroMany')}${marker(pts.at(-1), pux, puy, nullable ? 'zeroOne' : 'one')}</g>\n`;
    if (fig.labels === 'all' || n > 1 || (fig.label || []).includes(`${e.t}.${e.c}`)) {
      const m = pts.length > 2 ? pts[Math.floor(pts.length / 2)] : { x: (pts[0].x + pts[1].x) / 2, y: (pts[0].y + pts[1].y) / 2 };
      const lab = e.c.split(',').length > 1 ? '(' + e.c.replace(/,/g, ', ') + ')' : e.c;
      svgLabels += `<text class="lbl" x="${m.x.toFixed(1)}" y="${(m.y - 3).toFixed(1)}" text-anchor="middle">${esc(lab)}</text>\n`;
    }
  }
  for (const d of fig.derived || []) { // trigger-maintained, not a foreign key
    const a = boxes[d.from], b = boxes[d.to];
    const p = exitPoint(a, b.x + b.w / 2, b.y + b.h / 2), q = exitPoint(b, a.x + a.w / 2, a.y + a.h / 2);
    svgEdges += `<g class="derived"><line x1="${p.x}" y1="${p.y}" x2="${q.x}" y2="${q.y}" marker-end="url(#arrow)"/></g>\n`;
    svgLabels += `<text class="lbl derived-lbl" x="${(p.x + q.x) / 2}" y="${(p.y + q.y) / 2 - 4}" text-anchor="middle">${esc(d.label)}</text>\n`;
  }
  let svgBoxes = '';
  for (const b of Object.values(boxes)) {
    const area = fig.areaOf?.(b.t) || 'core';
    svgBoxes += `<g class="box ${b.stub ? 'stub' : ''} a-${area}"><rect x="${b.x}" y="${b.y}" width="${b.w}" height="${b.h}" rx="6"/>`;
    svgBoxes += `<path class="head" d="M${b.x},${b.y + 6} a6,6 0 0 1 6,-6 h${b.w - 12} a6,6 0 0 1 6,6 v${HEAD - 6} h${-b.w} z"/>`;
    svgBoxes += `<text class="tname" x="${b.x + 8}" y="${b.y + 17}">${esc(b.t)}</text><text class="gloss" x="${b.x + 8}" y="${b.y + 33}">${esc(gloss[b.t])}${b.stub ? '（見他圖）' : ''}</text>`;
    b.rows.forEach((r, i) => {
      const y = b.y + HEAD + 4 + (i + 1) * ROW - 5;
      if (r.more) { svgBoxes += `<text class="more" x="${b.x + 8}" y="${y}">${esc(r.more)}</text>`; return; }
      svgBoxes += `<text class="tag" x="${b.x + 8}" y="${y}">${r.tags}</text><text class="col ${r.tags.includes('PK') ? 'pk' : ''}" x="${b.x + 8 + b.tagW}" y="${y}">${esc(r.name)}</text><text class="ty ${r.fk ? 'fk' : ''}" x="${b.x + b.w - 8}" y="${y}" text-anchor="end">${esc(r.type)}${r.nullable ? '?' : ''}</text>`;
    });
    svgBoxes += '</g>\n';
  }
  const W = Math.max(...Object.values(boxes).map(b => b.x + b.w)) + 30, H = Math.max(...Object.values(boxes).map(b => b.y + b.h)) + 80;
  const hubNote = fig.hubs?.length ? `指向 ${fig.hubs.join('、')} 的外鍵只在欄位旁標「→」，不畫線。` : '';
  const legend = `<g class="legend"><text x="20" y="${H - 38}">PK 主鍵　FK 外鍵　UK 唯一鍵　型別後的 ? 表示可為 NULL　藍字「→ 表」是外鍵指向的表　${hubNote}</text>`
    + `<text x="20" y="${H - 18}">線的兩端（鴉爪表示法）：‖ 恰好一個　o| 零或一個　o&lt; 零或多個；平行的兩條線旁標外鍵欄位${fig.derived ? '　｜　紫色虛線箭頭：觸發器在同一筆交易中維護的衍生資料（不是外鍵）' : ''}</text></g>`;
  const css = `
    text{font-family:${FONT};font-size:12px;fill:#1f2937}
    .box rect{fill:#fff;stroke:#475569;stroke-width:1.2}
    .box .head{fill:#e2e8f0}
    .a-core .head{fill:#dbeafe}.a-market .head{fill:#dcfce7}.a-access .head{fill:#fef3c7}.a-event .head{fill:#fce7f3}.a-dw .head{fill:#ede9fe}.a-corp .head{fill:#ffedd5}
    .stub rect{stroke-dasharray:4 3;fill:#f8fafc}
    .tname{font-family:${MONO};font-weight:700;font-size:13px}
    .gloss{font-size:11.5px;fill:#475569}
    .tag{font-family:${MONO};font-size:10px;fill:#b45309;font-weight:700}
    .col{font-family:${MONO};font-size:12px}.col.pk{font-weight:700;text-decoration:underline}
    .ty{font-family:${MONO};font-size:11px;fill:#64748b}.ty.fk{fill:#1d4ed8}
    .more{font-size:11px;fill:#94a3b8;font-style:italic}
    .edge path,.edge line,.edge circle{stroke:#334155;stroke-width:1.2}
    .derived line{stroke:#7c3aed;stroke-width:1.4;stroke-dasharray:6 4}
    .lbl{font-family:${MONO};font-size:10.5px;fill:#334155;paint-order:stroke;stroke:#fff;stroke-width:4px}
    .derived-lbl{fill:#6d28d9;font-family:${FONT}}
    .legend text{font-size:11.5px;fill:#475569}
    .title{font-size:17px;font-weight:700}`;
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}">
<defs><marker id="arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" fill="#7c3aed"/></marker></defs>
<style>${css}</style><rect width="100%" height="100%" fill="#fff"/>
<text class="title" x="20" y="28">${esc(fig.title)}</text>
${svgEdges}${svgBoxes}${svgLabels}${legend}
</svg>\n`;
}

function renderOverview(fig) {
  const refs = {}; for (const f of S.fks) refs[f.rt] = (refs[f.rt] || 0) + 1;
  const PW = 470, CH = 30, GAP = 26;
  let svg = '', x0 = 20, y = 60, rowH = 0, col = 0;
  for (const a of fig.areas) {
    const h = 56 + a.tables.length * CH + 10, x = 20 + col * (PW + GAP);
    svg += `<g class="area a-${a.key}"><rect x="${x}" y="${y}" width="${PW}" height="${h}" rx="10"/><path class="head" d="M${x},${y + 10} a10,10 0 0 1 10,-10 h${PW - 20} a10,10 0 0 1 10,10 v34 h${-PW} z"/>`;
    svg += `<text class="aname" x="${x + 14}" y="${y + 28}">${esc(a.name)}</text><text class="afig" x="${x + PW - 14}" y="${y + 28}" text-anchor="end">${esc(a.figure)}</text>`;
    a.tables.forEach((t, i) => { const ty = y + 56 + i * CH;
      svg += `<rect class="chip" x="${x + 12}" y="${ty}" width="${PW - 24}" height="${CH - 6}" rx="5"/><text class="cname" x="${x + 22}" y="${ty + 17}">${esc(t)}</text><text class="cgloss" x="${x + 205}" y="${ty + 17}">${esc(gloss[t])}</text>`
        + (refs[t] >= 5 ? `<text class="hub" x="${x + PW - 22}" y="${ty + 17}" text-anchor="end">被 ${refs[t]} 個外鍵參照</text>` : ''); });
    svg += '</g>\n'; rowH = Math.max(rowH, h);
    if (++col === fig.columns) { col = 0; y += rowH + GAP; rowH = 0; }
  }
  if (col) y += rowH + GAP;
  const W = 20 + fig.columns * (PW + GAP), H = y + 40;
  const css = `text{font-family:${FONT};font-size:12px;fill:#1f2937}.area rect{fill:#fff;stroke:#475569;stroke-width:1.2}.area .chip{fill:#f8fafc;stroke:#cbd5e1;stroke-width:1}
    .a-core .head{fill:#dbeafe}.a-market .head{fill:#dcfce7}.a-access .head{fill:#fef3c7}.a-event .head{fill:#fce7f3}.a-dw .head{fill:#ede9fe}.a-corp .head{fill:#ffedd5}
    .aname{font-size:15px;font-weight:700}.afig{font-size:12px;fill:#475569}.cname{font-family:${MONO};font-size:12.5px;font-weight:600}.cgloss{font-size:12px;fill:#475569}.hub{font-size:11px;fill:#b45309}
    .note{font-size:12px;fill:#475569}.title{font-size:17px;font-weight:700}`;
  const total = fig.areas.reduce((n, a) => n + a.tables.length, 0);
  if (total !== S.tables.length) throw new Error(`overview lists ${total} of ${S.tables.length} tables`);
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}"><style>${css}</style><rect width="100%" height="100%" fill="#fff"/>
<text class="title" x="20" y="34">${esc(fig.title)}</text>${svg}<text class="note" x="20" y="${H - 16}">${esc(fig.note.replace('{tables}', S.tables.length).replace('{fks}', S.fks.length))}</text></svg>\n`;
}

fs.mkdirSync(outDir, { recursive: true });
const drawn = new Set();
for (const fig of figures) {
  fs.writeFileSync(path.join(outDir, fig.file + '.svg'), fig.areas ? renderOverview(fig) : render(fig));
  if (fig.areas) { console.log('wrote', fig.file + '.svg'); continue; }
  for (const f of S.fks) if (fig.tables.some(t => t.t === f.t && !t.stub) && fig.tables.some(t => t.t === f.rt) && !(fig.skip || []).includes(`${f.t}.${f.c}`)) drawn.add(`${f.t}.${f.n}`);
  console.log('wrote', fig.file + '.svg');
}
const shown = new Set(figures.filter(f => f.tables).flatMap(f => f.tables.filter(t => !t.stub).map(t => t.t)));
const annotated = S.fks.filter(f => !drawn.has(`${f.t}.${f.n}`) && shown.has(f.t)); // hub FKs: written as "→ table" in the row
const missing = S.fks.filter(f => !drawn.has(`${f.t}.${f.n}`) && !shown.has(f.t));
console.log(`foreign keys: ${drawn.size} drawn as lines, ${annotated.length} to hub tables written beside the column, ${missing.length} missing; tables with a full box: ${shown.size}/${S.tables.length}`);
for (const f of missing) console.log('  missing:', f.t, '(' + f.c + ') ->', f.rt);
for (const t of S.tables) if (!shown.has(t)) console.log('  table without a full box:', t);
