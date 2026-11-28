/* Catálogo estático sobre las 4 SQLite del export.
 * - Los índices (JSON) se generan en build con tool/build_from_db.php.
 * - Los enlaces se consultan EN EL NAVEGADOR con SQLite compilado a WASM
 *   (sql.js), abriendo el .db que corresponda solo cuando se abre una ficha.
 * - No hay backend, ni PHP, ni API: todo son archivos en GitHub.
 */
'use strict';

const DB_BASE = './db/';
const PAGE = 60;

const S = {
  catalog: [], byId: new Map(), sinopsis: {}, epNames: {}, dbIndex: {}, version: {},
  sqlPromise: null, dbs: new Map(), kind: 'ALL', query: '', shown: 0,
  epList: [], epRendered: 0, epBox: null, currentId: null,
};

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
  ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const norm = (s) => String(s ?? '').toLowerCase().normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9 ]/g, ' ').replace(/\s+/g, ' ').trim();
const sqlId = (s) => String(s).replace(/'/g, "''");

async function getJson(name) {
  const r = await fetch(name, { cache: 'force-cache' });
  if (!r.ok) throw new Error(name + ' HTTP ' + r.status);
  return r.json();
}

async function boot() {
  try {
    const [catalog, sinopsis, epNames, dbIndex, version] = await Promise.all([
      getJson('catalog-index.json'), getJson('sinopsis.json'),
      getJson('episode-names.json'), getJson('db-index.json'), getJson('version.json'),
    ]);
    S.catalog = catalog;
    S.sinopsis = sinopsis;
    S.epNames = epNames;
    S.dbIndex = dbIndex;
    S.version = version;
    for (const it of catalog) S.byId.set(it.id, it);
    $('status').textContent =
      `${catalog.length.toLocaleString('es')} títulos · v${version.version}`;
    $('loading').hidden = true;
    $('browse').hidden = false;
    renderGrid(true);
  } catch (e) {
    $('loading').innerHTML = 'No se pudo cargar el índice: ' + esc(e.message) +
      '<br><br>Comprobá que <code>catalog-index.json</code> esté junto a esta página.';
  }
}

function filtered() {
  const q = norm(S.query);
  const out = [];
  for (const it of S.catalog) {
    if (S.kind !== 'ALL' && it.k !== S.kind) continue;
    if (q) {
      const hay = norm(it.t) + ' ' + norm(it.g) + ' ' + norm(it.y);
      if (!q.split(' ').every((w) => hay.includes(w))) continue;
    }
    out.push(it);
  }
  out.sort((a, b) => {
    const ay = parseInt(a.y, 10) || 0, by = parseInt(b.y, 10) || 0;
    return by - ay || a.t.localeCompare(b.t, 'es');
  });
  return out;
}

function cardHtml(it) {
  const poster = it.p
    ? `<img class="ph" loading="lazy" src="${esc(it.p)}" alt="">`
    : `<div class="ph"></div>`;
  const kind = it.k === 'SERIES' ? 'Serie' : 'Película';
  return `<div class="card" data-id="${esc(it.id)}">${poster}
    <div class="ct"><b title="${esc(it.t)}">${esc(it.t)}</b>
    <span>${esc(it.y || '—')} · ${kind}</span></div></div>`;
}

function renderGrid(reset) {
  const list = filtered();
  const grid = $('grid');
  if (reset) { grid.innerHTML = ''; S.shown = 0; }
  const end = Math.min(S.shown + PAGE, list.length);
  if (S.shown === 0 && list.length === 0) {
    grid.innerHTML = '<p style="color:var(--muted)">Sin resultados.</p>';
  } else {
    grid.insertAdjacentHTML('beforeend', list.slice(S.shown, end).map(cardHtml).join(''));
  }
  S.shown = end;
  $('more').hidden = S.shown >= list.length;
  $('more').textContent = `Cargar más (${list.length - S.shown} restantes)`;
  $('status').textContent =
    `${list.length.toLocaleString('es')} resultados · v${S.version.version || '?'}`;
  grid.querySelectorAll('.card:not([data-bound])').forEach((el) => {
    el.dataset.bound = '1';
    el.addEventListener('click', () => openDetail(el.dataset.id));
  });
}

/* ---------- SQLite en el navegador (sin servidor) ---------- */

function getSQL() {
  if (!S.sqlPromise) {
    S.sqlPromise = initSqlJs({ locateFile: () => 'sql-wasm.wasm' });
  }
  return S.sqlPromise;
}

async function getDb(file) {
  if (S.dbs.has(file)) return S.dbs.get(file);
  const SQL = await getSQL();
  const r = await fetch(DB_BASE + file, { cache: 'force-cache' });
  if (!r.ok) throw new Error('No se pudo descargar ' + file + ' (HTTP ' + r.status + ')');
  const buf = await r.arrayBuffer();
  const db = new SQL.Database(new Uint8Array(buf));
  S.dbs.set(file, db);
  return db;
}

async function queryLinks(id) {
  const file = S.dbIndex[id];
  if (!file) return { rows: [], file: null };
  const db = await getDb(file);
  const q = `SELECT season, episode, name, url, type FROM content_enlaces
             WHERE content_id = '${sqlId(id)}'
             ORDER BY season, episode, name`;
  const res = db.exec(q);
  if (!res.length) return { rows: [], file };
  return {
    file,
    rows: res[0].values.map((v) => ({
      season: Number(v[0]), episode: Number(v[1]),
      name: String(v[2] || ''), url: String(v[3] || ''), type: String(v[4] || ''),
    })),
  };
}

/* ---------- Ficha ---------- */

async function openDetail(id) {
  const it = S.byId.get(id);
  if (!it) return;
  S.currentId = id;
  $('browse').hidden = true;
  const d = $('detail');
  d.hidden = false;
  window.scrollTo(0, 0);
  const genres = (it.g || '').split(',').filter(Boolean).slice(0, 6)
    .map((g) => `<span class="badge">${esc(g.trim())}</span>`).join('');
  const overview = S.sinopsis[id] || '';
  const kind = it.k === 'SERIES' ? 'Serie' : 'Película';

  d.innerHTML = `
    <button class="back" id="back">← Volver al catálogo</button>
    <div class="detail-head">
      ${it.p ? `<img loading="lazy" src="${esc(it.p)}" alt="">` : '<div class="detail-head img"></div>'}
      <div class="detail-info">
        <h1>${esc(it.t)}</h1>
        <div class="meta-line">${kind} · ${esc(it.y || '—')}
          ${it.r ? ` · ★ ${Number(it.r).toFixed(1)}` : ''}${it.a ? ' · Anime' : ''}</div>
        <div style="margin-top:9px">${genres}</div>
      </div>
    </div>
    <h2>Sinopsis</h2>
    <div class="synopsis ${overview ? '' : 'empty'}">${overview
      ? esc(overview)
      : 'Sinopsis no disponible para este título.'}</div>
    <div id="linksZone"><p class="meta-line">Cargando enlaces desde SQLite…</p></div>
    <div class="sql-badge">🗄️ Consultas SQL ejecutadas en tu navegador · sin servidor</div>`;
  $('back').addEventListener('click', closeDetail);

  try {
    const { rows, file } = await queryLinks(id);
    if (S.currentId !== id) return;
    if (it.k === 'SERIES') renderSeriesLinks(id, rows, file);
    else renderMovieLinks(rows, file);
  } catch (e) {
    $('linksZone').innerHTML =
      '<p class="meta-line">No se pudieron leer los enlaces: ' + esc(e.message) + '</p>';
  }
}

function closeDetail() {
  S.currentId = null;
  $('detail').hidden = true;
  $('browse').hidden = false;
}

function renderMovieLinks(rows, file) {
  const links = rows.filter((r) => r.url);
  if (!links.length) {
    $('linksZone').innerHTML = '<h2>Enlaces</h2><p class="meta-line">Sin enlaces disponibles.</p>';
    return;
  }
  $('linksZone').innerHTML = `<h2>Enlaces (${links.length})</h2>
    <div class="links-grid">${links.map((r) =>
      `<a href="${esc(r.url)}" target="_blank" rel="noopener noreferrer">▶ ${esc(r.name || 'Servidor')}</a>`).join('')}</div>
    <p class="meta-line" style="margin-top:10px">BD: ${esc(file || '—')}</p>`;
}

function renderSeriesLinks(id, rows, file) {
  const bySeason = new Map();
  for (const r of rows) {
    if (r.season < 0 || !r.url) continue;
    if (!bySeason.has(r.season)) bySeason.set(r.season, new Map());
    const eps = bySeason.get(r.season);
    if (!eps.has(r.episode)) eps.set(r.episode, []);
    eps.get(r.episode).push(r);
  }
  const seasons = [...bySeason.keys()].sort((a, b) => a - b);
  if (!seasons.length) {
    $('linksZone').innerHTML = '<h2>Capítulos</h2><p class="meta-line">Sin capítulos con enlaces.</p>';
    return;
  }
  $('linksZone').innerHTML = `
    <h2>Capítulos</h2>
    <div class="season-bar">
      <select id="seasonSelect">${seasons.map((n) =>
        `<option value="${n}">Temporada ${n} · ${bySeason.get(n).size} capítulos</option>`).join('')}</select>
      <span class="meta-line" id="epCount"></span>
    </div>
    <!-- Altura fija + scroll vertical: una temporada de 200 capítulos
         NO vuelve la página extensa. -->
    <div class="episodes-box" id="episodesBox"></div>
    <div class="hint" id="epHint">↕ Desliza dentro del recuadro para ver todos los capítulos</div>
    <p class="meta-line" style="margin-top:10px">BD: ${esc(file || '—')} · ${rows.length} enlaces</p>`;

  $('seasonSelect').addEventListener('change', () => {
    const n = Number($('seasonSelect').value);
    buildEpisodeList(id, bySeason.get(n), n);
  });
  buildEpisodeList(id, bySeason.get(seasons[0]), seasons[0]);
}

function buildEpisodeList(id, epsMap, season) {
  const nums = [...epsMap.keys()].sort((a, b) => a - b);
  S.epList = nums.map((n) => {
    const links = epsMap.get(n);
    const key = `${id}|${season}|${n}`;
    const name = S.epNames[key] || `Episodio ${n}`;
    return { n, name, links };
  });
  S.epBox = $('episodesBox');
  S.epBox.innerHTML = '';
  S.epBox.scrollTop = 0;
  S.epRendered = 0;
  $('epCount').textContent = `${S.epList.length} capítulos`;
  $('epHint').textContent = S.epList.length > 30
    ? `↕ Desliza dentro del recuadro para ver los ${S.epList.length} capítulos`
    : '↕ Desliza dentro del recuadro';
  S.epBox.onscroll = () => {
    if (S.epBox.scrollTop + S.epBox.clientHeight >= S.epBox.scrollHeight - 220) {
      appendEpisodes();
    }
  };
  appendEpisodes();
}

/* Render por tandas: aunque haya 500 capítulos solo se crean los visibles. */
function appendEpisodes() {
  if (!S.epBox || !S.epList.length) return;
  const end = Math.min(S.epRendered + 40, S.epList.length);
  if (end <= S.epRendered) return;
  let html = '';
  for (let i = S.epRendered; i < end; i++) {
    const e = S.epList[i];
    const links = e.links.length
      ? e.links.map((l) =>
          `<a href="${esc(l.url)}" target="_blank" rel="noopener noreferrer"
             title="${esc(l.name)}">▶ ${esc(l.name || 'Servidor')}</a>`).join('')
      : '<span class="none">Sin enlaces</span>';
    html += `<div class="ep-row"><div class="ep-no">${e.n}</div>
      <div class="ep-body"><b>${esc(e.name)}</b>
      <div class="ep-links">${links}</div></div></div>`;
  }
  S.epBox.insertAdjacentHTML('beforeend', html);
  S.epRendered = end;
}

/* ---------- Eventos ---------- */
$('q').addEventListener('input', (e) => { S.query = e.target.value; renderGrid(true); });
document.querySelectorAll('.tab').forEach((b) => b.addEventListener('click', () => {
  document.querySelectorAll('.tab').forEach((x) => x.classList.remove('on'));
  b.classList.add('on');
  S.kind = b.dataset.kind;
  renderGrid(true);
}));
$('more').addEventListener('click', () => renderGrid(false));

boot();
