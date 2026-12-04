
var CFG, RECORDS = [], ACTIVITY = [], SHEET_URL = '';
var VIEW = 'dashboard', FILTER = {stage: 'ACTIVE', dept: '', assigned: '', req: ''}, SORT = {k: 'HIRING DATE', d: 1};
var CUR = null, DRAFT = null, TAB = 'overview', ALLOW_DUP = false;
var ACTOR = '', ACTIVE = [], PENDING = 0;
try { ACTOR = localStorage.getItem('obt_actor') || ''; } catch (e) {}

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function jsq(s) { return esc(String(s == null ? '' : s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")); }
function cls(s) { return String(s || '').replace(/[^A-Za-z0-9]+/g, '-'); }
function title(s) { s = String(s || '').toLowerCase(); return s.charAt(0).toUpperCase() + s.slice(1); }
function toast(msg, err) {
  var t = $('toast'); t.textContent = msg; t.className = 'toast on' + (err ? ' err' : '');
  clearTimeout(toast._t); toast._t = setTimeout(function () { t.className = 'toast'; }, err ? 6500 : 3200);
}
var API = {
  waBootstrap: function () { return ['GET', 'bootstrap']; },
  waListApplicants: function () { return ['GET', 'list']; },
  extractColumns: function () { return ['GET', 'extractColumns']; },
  waGetHistory: function (id) { return ['GET', 'history&id=' + encodeURIComponent(id)]; },
  batchCreate: function (rows, actor, allowDuplicates) { return ['POST', 'batchCreate', {rows: rows, actor: actor, allowDuplicates: !!allowDuplicates}]; },
  waSaveApplicant: function (id, patch, expectedUpdatedAt, actor) {
    return ['POST', 'save', {id: id, patch: patch, expectedUpdatedAt: expectedUpdatedAt, actor: actor}];
  }
};
function call(fn, args, ok, fail) {
  var spec = API[fn].apply(null, args || []);
  var opts = {method: spec[0], headers: {'Accept': 'application/json'}, credentials: 'same-origin'};
  if (spec[2]) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(spec[2]); }
  function failed(e) { if (!fail || fail(e) !== 'handled') toast((e && e.message) || String(e), true); }
  fetch('api.php?fn=' + spec[1], opts).then(function (r) {
    return r.text().then(function (t) {
      var data; try { data = JSON.parse(t); } catch (x) { throw new Error('The server sent an unexpected reply (' + r.status + '). Please try again.'); }
      if (!r.ok || data.error) throw new Error(data.error || ('Server error ' + r.status));
      return data;
    });
  }, function () { throw new Error('Cannot reach the server. Check your internet connection and try again.'); })
    .then(ok, failed);
}
function setSync(busy) {
  $('syncDot').className = 'sync-dot' + (busy ? ' busy' : '');
  $('syncText').textContent = busy ? 'Saving to Google Sheets…' : 'Synced with Google Sheets';
}
var AV_COLORS = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#059669', '#0891b2', '#4f46e5', '#b45309'];
function initials(name) {
  var n = String(name || '').split(',');
  var last = (n[0] || '').trim(), first = (n[1] || '').trim();
  if (!first) { var p = last.split(/\s+/); return (((p[0] || '?')[0] || '?') + (p[1] ? p[1][0] : '')).toUpperCase(); }
  return ((first[0] || '') + (last[0] || '')).toUpperCase();
}
function displayName(name) {
  var n = String(name || '').split(',');
  if (n.length < 2) return name || '';
  var f = n[1].trim().split(/\s+/).slice(0, 2).join(' ');
  return (f + ' ' + n[0].trim()).replace(/\w\S*/g, function (w) { return w.charAt(0).toUpperCase() + w.slice(1).toLowerCase(); });
}
function avatar(name, lg) {
  var h = 0; String(name).split('').forEach(function (c) { h = (h * 31 + c.charCodeAt(0)) >>> 0; });
  return '<span class="avatar' + (lg ? ' lg' : '') + '" style="background:' + AV_COLORS[h % AV_COLORS.length] + '">' + esc(initials(name)) + '</span>';
}
function parseD(s) { if (!/^\d{4}-\d{2}-\d{2}$/.test(s || '')) return null; var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
function fmtD(s) { var d = parseD(s); return d ? d.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) : esc(s || '—'); }
function daysUntil(s) { var d = parseD(s); if (!d) return null; var t = new Date(); t.setHours(0, 0, 0, 0); return Math.round((d - t) / 86400000); }
function rel(s, rec) {
  var d = daysUntil(s); if (d == null || (rec && !isActive(rec))) return '';
  if (d === 0) return '<div class="rel soon">Today</div>';
  if (d < 0) return '<div class="rel late">' + (-d) + ' day' + (d === -1 ? '' : 's') + ' ago</div>';
  return '<div class="rel' + (d <= 7 ? ' soon' : '') + '">in ' + d + ' day' + (d === 1 ? '' : 's') + '</div>';
}
function ago(iso) {
  var d = new Date(iso); if (isNaN(d)) return '';
  var m = Math.round((Date.now() - d) / 60000);
  if (m < 1) return 'just now'; if (m < 60) return m + ' min ago';
  var h = Math.round(m / 60); if (h < 24) return h + ' h ago';
  return d.toLocaleDateString('en-US', {month: 'short', day: 'numeric'});
}
function isActive(r) { return ACTIVE.indexOf(r.STAGE) !== -1 || CFG.stages.indexOf(r.STAGE) === -1; }
function isExit(r) { return CFG.exitStages.indexOf(r.STAGE) !== -1; }
function reqP(r) {
  var t = 0, d = 0, any = false;
  CFG.requirements.forEach(function (q) { if (r[q]) any = true; if (r[q] === 'N/A') return; t++; if (r[q] === 'COMPLETE') d++; });
  if (!any && r['REQUIREMENTS STATUS'] === 'COMPLETE') d = t;
  return {d: d, t: t, pct: t ? Math.round(d * 100 / t) : 100};
}
function progHtml(r) {
  var p = reqP(r), c = p.pct >= 100 ? '' : p.pct >= 50 ? 'mid' : 'low';
  return '<div class="prog"><div class="bar"><i class="' + c + '" style="width:' + p.pct + '%"></i></div><span>' + p.d + '/' + p.t + '</span></div>';
}
function stageChip(s) { return '<span class="chip st-' + cls(s) + '">' + esc(title(s || 'No stage')) + '</span>'; }
function find(id) { return RECORDS.find(function (r) { return r['APPLICANT ID'] === id; }); }
function pretty(s) { return title(s).replace(/\b(nbi|tin|sss|prc|id|cv|nso|psa|bir|hdmf|phic)\b/gi, function (m) { return m.toUpperCase(); }); }

// ---------- boot ----------
call('waBootstrap', [], function (res) {
  CFG = res.config; SHEET_URL = res.sheetUrl; SHEET = res.sheet || SHEET;
  $('sheetLink').href = SHEET_URL;
  $('brandTitle').textContent = CFG.title || 'Onboarding';
  document.title = CFG.title || 'Onboarding Tracker';
  ACTIVE = CFG.stages.filter(function (s) { return s !== 'DEPLOYED' && CFG.exitStages.indexOf(s) === -1; });
  if (res.setupNeeded) {
    $('content').innerHTML = '<div class="card card-b" style="max-width:560px"><h3>Almost ready</h3><p style="color:var(--muted)">The APPLICANTS tab doesn\'t exist yet. The owner needs to open the <a href="setup.php">setup page</a> once to copy everyone into it, then reload this page.</p></div>';
    return;
  }
  RECORDS = res.records; ACTIVITY = res.activity || [];
  if (res.demo) showDemoBanner();
  showMe();
  var names = {}; (CFG.lists['ASSIGNED TO'] || []).concat(CFG.lists['ENCODED BY'] || []).forEach(function (n) { names[n] = 1; });
  $('nameList').innerHTML = Object.keys(names).map(function (n) { return '<option value="' + esc(n) + '">'; }).join('');
  if (!ACTOR) setTimeout(askName, 400);
  go('dashboard');
}, function (e) { $('content').innerHTML = '<div class="card card-b">Could not load: ' + esc((e && e.message) || e) + '</div>'; return 'handled'; });

function reload(silent) {
  call('waListApplicants', [], function (res) { RECORDS = res.records; ACTIVITY = res.activity || ACTIVITY; SHEET = res.sheet || SHEET; render(); if (!silent) toast('Up to date'); });
}
setInterval(function () { if (!DRAFT && !PENDING && document.visibilityState === 'visible' && CFG) reload(true); }, 120000);

// ---------- your name (not a sign-in) ----------
function showMe() {
  $('meName').textContent = ACTOR || 'Set your name';
  $('meAv').textContent = ACTOR ? initials(ACTOR.indexOf(',') === -1 ? ACTOR.split(' ').reverse().join(', ') : ACTOR) : '?';
}
function askName() { $('nameInput').value = ACTOR; $('nameModal').className = 'modal on'; setTimeout(function () { $('nameInput').focus(); }, 50); }
function saveName(e) {
  e.preventDefault(); ACTOR = $('nameInput').value.trim();
  try { localStorage.setItem('obt_actor', ACTOR); } catch (err) {}
  closeModal('nameModal'); showMe();
}
function closeModal(id) { $(id).className = 'modal'; }

// ---------- navigation ----------
document.querySelectorAll('#nav a').forEach(function (a) { a.onclick = function () { go(a.getAttribute('data-view')); }; });
document.querySelectorAll('#nav2 a').forEach(function (a) { a.onclick = function () { FILTER.stage = a.getAttribute('data-quick'); go('applicants'); }; });
$('q').addEventListener('input', function () { if (VIEW === 'dashboard' && this.value) { VIEW = 'applicants'; FILTER.stage = 'ALL'; } render(); });

function go(v) { VIEW = v; render(); $('main').scrollTop = 0; }
function render() {
  if (!CFG) return;
  document.querySelectorAll('#nav a').forEach(function (a) { a.classList.toggle('on', a.getAttribute('data-view') === VIEW); });
  document.querySelectorAll('#nav2 a').forEach(function (a) { a.classList.toggle('on', VIEW === 'applicants' && FILTER.stage === a.getAttribute('data-quick')); });
  $('navCountAll').textContent = RECORDS.length;
  $('navCountActive').textContent = RECORDS.filter(isActive).length;
  $('navCountDeployed').textContent = RECORDS.filter(function (r) { return r.STAGE === 'DEPLOYED'; }).length;
  $('navCountExit').textContent = RECORDS.filter(isExit).length;
  $('navCountExtract').textContent = RECORDS.filter(function (r) { return r.STAGE === 'DEPLOYED'; }).length;
  $('navCountMissing').textContent = mRows('').length || '';
  if (VIEW === 'dashboard') renderDashboard();
  else if (VIEW === 'pipeline') renderPipeline();
  else if (VIEW === 'extract') renderExtract();
  else if (VIEW === 'missing') renderMissing();
  else renderApplicants();
}

// ---------- dashboard ----------
function byDate(a, b) { return (a['HIRING DATE'] || '') < (b['HIRING DATE'] || '') ? -1 : 1; }
function renderDashboard() {
  $('pageTitle').textContent = 'Dashboard';
  var today = new Date();
  $('pageSub').textContent = today.toLocaleDateString('en-US', {weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'});
  var active = RECORDS.filter(isActive);
  var week = active.filter(function (r) { var d = daysUntil(r['HIRING DATE']); return d != null && d >= 0 && d <= 7; });
  var incomplete = active.filter(function (r) { return reqP(r).pct < 100; });
  var monthKey = today.getFullYear() + '-' + ('0' + (today.getMonth() + 1)).slice(-2);
  var deployedMonth = RECORDS.filter(function (r) { return r.STAGE === 'DEPLOYED' && String(r['HIRING DATE']).indexOf(monthKey) === 0; });

  function kpi(label, n, sub, color, soft, icon, click) {
    return '<div class="card kpi" onclick="' + click + '"><div class="l"><span class="ic" style="background:' + soft + ';color:' + color + '">' + icon + '</span>' + label + '</div><div class="n">' + n + '</div><div class="s">' + sub + '</div></div>';
  }
  var I = {
    users: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>',
    cal: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
    doc: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M9 15l2 2 4-4"/></svg>',
    ok: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="M22 4 12 14.01l-3-3"/></svg>'
  };
  var html = '<div class="kpis">' +
    kpi('In progress', active.length, 'applicants in the pipeline', '#2563eb', '#eff6ff', I.users, "FILTER.stage='ACTIVE';FILTER.req='';go('applicants')") +
    kpi('Starting this week', week.length, 'hiring date in the next 7 days', '#d97706', '#fef3c7', I.cal, "FILTER.stage='ACTIVE';SORT={k:'HIRING DATE',d:1};go('applicants')") +
    kpi('Missing requirements', incomplete.length, 'of ' + active.length + ' in progress', '#dc2626', '#fee2e2', I.doc, "FILTER.stage='ACTIVE';FILTER.req='INCOMPLETE';go('applicants')") +
    kpi('Deployed this month', deployedMonth.length, today.toLocaleDateString('en-US', {month: 'long'}) + ' hires', '#16a34a', '#dcfce7', I.ok, "FILTER.stage='DEPLOYED';FILTER.req='';go('applicants')") +
    '</div>';

  var flow = ACTIVE.concat(['DEPLOYED']);
  var counts = flow.map(function (s) { return RECORDS.filter(function (r) { return r.STAGE === s; }).length; });
  var max = Math.max.apply(null, counts.concat([1]));
  var funnel = flow.map(function (s, i) {
    return '<div class="funnel-row" onclick="FILTER.stage=\'' + s + '\';go(\'applicants\')"><span class="lbl">' + esc(title(s)) + '</span><div class="fbar"><i class="stage-color-' + CFG.stages.indexOf(s) + '" style="width:' + Math.max(2, counts[i] * 100 / max) + '%"></i></div><span class="num">' + counts[i] + '</span></div>';
  }).join('');

  var upcoming = active.filter(function (r) { var d = daysUntil(r['HIRING DATE']); return d != null && d >= -3 && d <= 21; }).sort(byDate).slice(0, 8);
  var upHtml = upcoming.length ? upcoming.map(function (r) {
    return '<div class="list-row" onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\')">' + avatar(r['FULL NAME']) +
      '<div style="min-width:0"><div class="nm">' + esc(displayName(r['FULL NAME'])) + '</div><div class="meta">' + esc(r.POSITION || '—') + ' · ' + esc(title(r.STAGE)) + '</div></div>' +
      '<div class="right"><div style="color:var(--ink);font-weight:600">' + fmtD(r['HIRING DATE']) + '</div><div class="when">' + rel(r['HIRING DATE'], r) + '</div></div>' + progHtml(r) + '</div>';
  }).join('') : '<div class="empty-note">No hiring dates in the next 3 weeks.</div>';

  var attention = active.filter(function (r) { var d = daysUntil(r['HIRING DATE']); return d != null && d <= 7 && reqP(r).pct < 100; }).sort(byDate).slice(0, 6);
  var attHtml = attention.length ? attention.map(function (r) {
    var p = reqP(r);
    return '<div class="list-row" onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\',\'requirements\')">' + avatar(r['FULL NAME']) +
      '<div style="min-width:0"><div class="nm">' + esc(displayName(r['FULL NAME'])) + '</div><div class="meta">' + (p.t - p.d) + ' requirement' + (p.t - p.d === 1 ? '' : 's') + ' missing</div></div>' +
      '<div class="right when">' + rel(r['HIRING DATE'], r) + '</div></div>';
  }).join('') : '<div class="empty-note">Everyone starting this week has complete requirements.</div>';

  var acts = ACTIVITY.filter(function (a) { return a.action !== 'SYNC'; });
  var actHtml = acts.length ? acts.slice(0, 10).map(function (a) {
    var what = a.action === 'CREATE' ? 'was added' : a.action === 'STAGE' ? 'moved: ' + esc(a.change) :
      a.action === 'SYNC' ? '<span style="color:var(--muted)">' + esc(a.change) + '</span>' : 'updated ' + esc(pretty(a.field || 'details'));
    return '<div class="act"><span class="dot ' + esc(a.action) + '"></span><div><b onclick="openRec(\'' + jsq(a.id) + '\')">' + esc(displayName(a.name) || a.id) + '</b> ' + what +
      '<div class="t">' + esc(a.user || '') + ' · ' + ago(a.when) + '</div></div></div>';
  }).join('') : '<div class="empty-note">No changes yet.</div>';

  html += '<div class="grid-2"><div class="stack">' +
    '<div class="card"><div class="card-h"><h3>Pipeline</h3><span class="hint">· click a stage to see who\'s in it</span></div><div class="card-b">' + funnel + '</div></div>' +
    '<div class="card"><div class="card-h"><h3>Upcoming start dates</h3><span class="grow"></span><button class="btn sm ghost" onclick="FILTER.stage=\'ACTIVE\';go(\'applicants\')">View all</button></div><div class="card-b">' + upHtml + '</div></div>' +
    '</div><div class="stack">' +
    '<div class="card"><div class="card-h"><h3>Needs attention</h3><span class="hint">· starts within 7 days, requirements missing</span></div><div class="card-b">' + attHtml + '</div></div>' +
    '<div class="card"><div class="card-h"><h3>Recent activity</h3></div><div class="card-b">' + actHtml + '</div></div>' +
    '</div></div>';
  $('content').innerHTML = html;
}

// ---------- applicants ----------
function stageMatch(r, s) {
  if (s === 'ALL') return true;
  if (s === 'ACTIVE') return isActive(r);
  if (s === 'EXIT') return isExit(r);
  return r.STAGE === s;
}
function filtered() {
  var q = $('q').value.trim().toLowerCase();
  return RECORDS.filter(function (r) {
    if (!stageMatch(r, FILTER.stage)) return false;
    if (FILTER.dept && r.DEPARTMENT !== FILTER.dept) return false;
    if (FILTER.assigned && r['ASSIGNED TO'] !== FILTER.assigned) return false;
    if (FILTER.req && (reqP(r).pct >= 100 ? 'COMPLETE' : 'INCOMPLETE') !== FILTER.req) return false;
    if (q && [r['FULL NAME'], r.POSITION, r.DEPARTMENT, r['APPLICANT ID'], r['CONTACT NO.'], r['EMAIL ADDRESS']].join(' ').toLowerCase().indexOf(q) === -1) return false;
    return true;
  });
}
function renderApplicants() {
  $('pageTitle').textContent = 'Applicants';
  $('pageSub').textContent = 'Everyone in your onboarding pipeline';
  var pills = [['ACTIVE', 'In progress'], ['ALL', 'All']].concat(CFG.stages.map(function (s) { return [s, title(s)]; }));
  var uniq = function (k) { var m = {}; RECORDS.forEach(function (r) { if (r[k]) m[r[k]] = 1; }); return Object.keys(m).sort(); };
  var opt = function (list, v, lbl) { return '<option value="">' + lbl + '</option>' + list.map(function (x) { return '<option value="' + esc(x) + '"' + (x === v ? ' selected' : '') + '>' + esc(x) + '</option>'; }).join(''); };
  var list = filtered();
  list.sort(function (a, b) {
    var k = SORT.k, x, y;
    if (k === '__req') { x = reqP(a).pct; y = reqP(b).pct; }
    else if (k === 'STAGE') { x = CFG.stages.indexOf(a.STAGE); y = CFG.stages.indexOf(b.STAGE); }
    else { x = String(a[k] || '').toLowerCase(); y = String(b[k] || '').toLowerCase(); if (!x && y) return 1; if (x && !y) return -1; }
    return x < y ? -SORT.d : x > y ? SORT.d : 0;
  });
  var th = function (k, l, extra) { return '<th class="' + (extra || '') + '" onclick="sortBy(\'' + k + '\')">' + l + (SORT.k === k ? ' <span class="ar">' + (SORT.d > 0 ? '↑' : '↓') + '</span>' : '') + '</th>'; };
  var rows = list.map(function (r) {
    return '<tr onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\')"><td><div class="who-cell">' + avatar(r['FULL NAME']) + '<div><div class="nm">' + esc(displayName(r['FULL NAME'])) + '</div><div class="meta">' + esc(r.POSITION || '—') + '</div></div></div></td>' +
      '<td class="hide-sm">' + esc(r.DEPARTMENT || '—') + '<div class="meta">' + esc(title(r['EMPLOYMENT STATUS'])) + '</div></td>' +
      '<td class="when">' + fmtD(r['HIRING DATE']) + rel(r['HIRING DATE'], r) + '</td>' +
      '<td>' + stageChip(r.STAGE) + '</td><td class="hide-sm">' + progHtml(r) + '</td>' +
      '<td class="hide-sm">' + esc(r['ASSIGNED TO'] || '—') + '</td></tr>';
  }).join('');
  $('content').innerHTML =
    '<div class="pills">' + pills.map(function (p) {
      var n = RECORDS.filter(function (r) { return stageMatch(r, p[0]); }).length;
      return '<button class="pill' + (FILTER.stage === p[0] ? ' on' : '') + '" onclick="FILTER.stage=\'' + p[0] + '\';render()">' + esc(p[1]) + '<span class="c">' + n + '</span></button>';
    }).join('') + '</div>' +
    '<div class="card"><div class="filters">' +
    '<select onchange="FILTER.dept=this.value;render()">' + opt(uniq('DEPARTMENT'), FILTER.dept, 'All departments') + '</select>' +
    '<select onchange="FILTER.assigned=this.value;render()">' + opt(uniq('ASSIGNED TO'), FILTER.assigned, 'Anyone assigned') + '</select>' +
    '<select onchange="FILTER.req=this.value;render()"><option value="">Any requirements</option><option value="INCOMPLETE"' + (FILTER.req === 'INCOMPLETE' ? ' selected' : '') + '>Requirements missing</option><option value="COMPLETE"' + (FILTER.req === 'COMPLETE' ? ' selected' : '') + '>Requirements complete</option></select>' +
    ((FILTER.dept || FILTER.assigned || FILTER.req || $('q').value) ? '<button class="btn sm ghost" onclick="clearFilters()">Clear filters</button>' : '') +
    '<span class="count">' + list.length + ' applicant' + (list.length === 1 ? '' : 's') + '</span>' +
    '<button class="btn sm" onclick="reload()" title="Load the latest data">↻ Refresh</button></div>' +
    (list.length ? '<div class="tbl-wrap"><table class="tbl"><thead><tr>' + th('FULL NAME', 'Name') + th('DEPARTMENT', 'Department', 'hide-sm') + th('HIRING DATE', 'Hiring date') + th('STAGE', 'Stage') + th('__req', 'Requirements', 'hide-sm') + th('ASSIGNED TO', 'Assigned to', 'hide-sm') + '</tr></thead><tbody>' + rows + '</tbody></table></div>'
      : '<div class="empty-note" style="padding:48px">No applicants match. <a href="#" onclick="clearFilters();return false">Clear filters</a></div>') +
    '</div>';
}
function sortBy(k) { SORT = {k: k, d: SORT.k === k ? -SORT.d : 1}; render(); }
function clearFilters() { FILTER.dept = FILTER.assigned = FILTER.req = ''; $('q').value = ''; render(); }

// ---------- pipeline board ----------
function renderPipeline() {
  $('pageTitle').textContent = 'Pipeline';
  $('pageSub').textContent = 'Drag a card to another stage to move someone';
  var q = $('q').value.trim().toLowerCase();
  var cols = ACTIVE.concat(['DEPLOYED']);
  $('content').innerHTML = '<div class="board">' + cols.map(function (s) {
    var items = RECORDS.filter(function (r) { return r.STAGE === s && (!q || (r['FULL NAME'] + ' ' + r.POSITION + ' ' + r.DEPARTMENT).toLowerCase().indexOf(q) !== -1); });
    items.sort(byDate); if (s === 'DEPLOYED') items.reverse();
    var shown = s === 'DEPLOYED' ? items.slice(0, 15) : items;
    return '<div class="col" data-stage="' + s + '"><div class="col-h"><span class="sw stage-color-' + CFG.stages.indexOf(s) + '"></span>' + esc(title(s)) + '<span class="n">' + items.length + '</span></div>' +
      shown.map(function (r) {
        return '<div class="kcard" draggable="true" data-id="' + esc(r['APPLICANT ID']) + '" onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\')">' +
          '<div style="display:flex;gap:10px;align-items:center;margin-bottom:8px">' + avatar(r['FULL NAME']) + '<div style="min-width:0"><div class="nm">' + esc(displayName(r['FULL NAME'])) + '</div><div class="meta">' + esc(r.POSITION || '—') + '</div></div></div>' +
          '<div class="row"><span class="when">' + fmtD(r['HIRING DATE']) + rel(r['HIRING DATE'], r) + '</span>' + progHtml(r) + '</div></div>';
      }).join('') +
      (items.length > shown.length ? '<div class="more" onclick="FILTER.stage=\'DEPLOYED\';go(\'applicants\')">+ ' + (items.length - shown.length) + ' more</div>' : '') +
      (items.length ? '' : '<div class="empty-note">Nobody here</div>') + '</div>';
  }).join('') + '</div>';
  var dragId = null;
  document.querySelectorAll('.kcard').forEach(function (c) {
    c.addEventListener('dragstart', function (e) { dragId = c.getAttribute('data-id'); c.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', dragId); } catch (x) {} });
    c.addEventListener('dragend', function () { c.classList.remove('dragging'); });
  });
  document.querySelectorAll('.col').forEach(function (col) {
    col.addEventListener('dragover', function (e) { e.preventDefault(); col.classList.add('drop'); });
    col.addEventListener('dragleave', function () { col.classList.remove('drop'); });
    col.addEventListener('drop', function (e) {
      e.preventDefault(); col.classList.remove('drop');
      var r = find(dragId), s = col.getAttribute('data-stage');
      if (r && r.STAGE !== s) quickSave(r, {STAGE: s}, displayName(r['FULL NAME']) + ' moved to ' + title(s));
    });
  });
}

// ---------- saving ----------
var QUEUE = {};
function sheetNote(res) {
  var m = res.notice && res.notice.match(/NOT COMPLETE: ([^.]*\.)/);
  if (m) return '. But ' + m[1].charAt(0).toLowerCase() + m[1].slice(1) + ' Ask the sheet owner to unlock it.';
  return res.notice && /^Sheet tabs/.test(res.notice) ? ' · Google Sheet updated' : '';
}
function quickSave(rec, patch, okMsg) {
  var id = rec['APPLICANT ID'];
  var before = Object.assign({}, rec);
  Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
  render();
  PENDING++; setSync(true);
  var prev = QUEUE[id] || Promise.resolve();
  QUEUE[id] = prev.then(function () {
    return new Promise(function (resolve) {
      var latest = find(id) || rec;
      call('waSaveApplicant', [id, patch, latest['UPDATED AT'], ACTOR], function (res) {
        PENDING--; setSync(PENDING > 0);
        if (res.ok) { replaceRec(res.record, 'STAGE', patch.STAGE ? title(before.STAGE) + ' → ' + title(patch.STAGE) : ''); toast(okMsg + sheetNote(res), /could not|NOT COMPLETE/i.test(res.notice || '')); }
        else if (res.conflict) { replaceRec(res.record); toast(res.message, true); }
        render(); resolve();
      }, function (e) {
        PENDING--; setSync(PENDING > 0);
        Object.keys(before).forEach(function (k) { rec[k] = before[k]; });
        render(); toast((e && e.message) || String(e), true); resolve(); return 'handled';
      });
    });
  });
}
function replaceRec(fresh, action, change) {
  var i = RECORDS.findIndex(function (r) { return r['APPLICANT ID'] === fresh['APPLICANT ID']; });
  if (i === -1) RECORDS.push(fresh); else RECORDS[i] = fresh;
  if (action) ACTIVITY.unshift({when: new Date().toISOString(), user: ACTOR || 'Web app', id: fresh['APPLICANT ID'], name: fresh['FULL NAME'], action: action, field: '', change: change || ''});
}

// ---------- applicant profile panel ----------
function openRec(id, tab) {
  var r = find(id); if (!r) return;
  CUR = r; DRAFT = Object.assign({}, r); TAB = tab || 'overview'; ALLOW_DUP = false;
  $('panelWrap').className = 'panel-open';
  $('pBody').scrollTop = 0;
  drawPanel();
}
function openNew() {
  CUR = null; ALLOW_DUP = false; TAB = 'overview';
  DRAFT = {STAGE: CFG.stages[0], 'DATE ENCODED': new Date().toISOString().slice(0, 10), 'ENCODED BY': ''};
  CFG.requirements.forEach(function (q) { DRAFT[q] = 'PENDING'; });
  $('panelWrap').className = 'panel-open';
  drawPanel();
  setTimeout(function () { var el = document.querySelector('[data-k="FULL NAME"]'); if (el) el.focus(); }, 250);
}
function closePanel(force) {
  if (!force && CUR && dirtyCount() && !window.confirm('You have unsaved changes. Close without saving?')) return;
  $('panelWrap').className = ''; CUR = null; DRAFT = null;
}
function changes() {
  var out = {}, base = CUR || {};
  Object.keys(DRAFT).forEach(function (k) { if (k.indexOf('__') === 0) return; if ((DRAFT[k] || '') !== (base[k] || '')) out[k] = DRAFT[k] || ''; });
  return out;
}
function dirtyCount() { return DRAFT ? Object.keys(changes()).length : 0; }

var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
/** Same rule as the server: the 8th-22nd, or the 23rd to the 7th of the next month. */
var SHEET = {linked: {}, problems: [], waiting: []};
/** The RECRUITMENT row this person is typed on (encoders own those columns), or 0. */
function sheetRow(r) {
  if (!r || !SHEET.linked) return 0;
  var ids = [r['APPLICANT ID']].concat(String(r['OTHER IDS'] || '').split(',').map(function (x) { return x.trim(); }));
  for (var i = 0; i < ids.length; i++) if (ids[i] && SHEET.linked[ids[i]]) return SHEET.linked[ids[i]];
  return 0;
}
function sheetLocked(key) { return CUR && sheetRow(CUR) && (CFG.sheetOwned || []).indexOf(key) !== -1; }
function cutOffFor(ymd) {
  var d = parseD(ymd); if (!d) return '';
  var day = d.getDate(), m = d.getMonth();
  if (day >= 8 && day <= 22) return MONTHS[m] + ' 8-22';
  var start = day >= 23 ? m : (m + 11) % 12;
  return MONTHS[start] + ' 23-' + MONTHS[(start + 1) % 12] + ' 7';
}
function fld(key, label, o) {
  o = o || {};
  var v = DRAFT[key] || '', ch = CUR && v !== (CUR[key] || '') ? ' changed' : '';
  var list = o.list || CFG.lists[key], input;
  if (sheetLocked(key)) {
    return '<div class="f' + (o.full ? ' full' : '') + '"><label>' + esc(label) + ' <span class="lock" title="Typed by the encoders in the RECRUITMENT tab">🔒 sheet</span></label><input value="' + esc(v) + '" readonly tabindex="-1" title="Edit this in the RECRUITMENT tab, row ' + sheetRow(CUR) + '" style="background:#f8fafc;color:var(--muted)"></div>';
  }
  if (o.auto) {
    var c = cutOffFor(DRAFT['HIRING DATE']) || v;
    return '<div class="f"><label>' + esc(label) + '</label><input value="' + esc(c) + '" readonly tabindex="-1" placeholder="Set when a hiring date is entered" style="background:#f8fafc;color:var(--muted)"></div>';
  }
  if (list) {
    var all = list.slice(); if (v && all.indexOf(v) === -1) all.unshift(v);
    input = '<select data-k="' + esc(key) + '"><option value="">—</option>' + all.map(function (x) { return '<option value="' + esc(x) + '"' + (x === v ? ' selected' : '') + '>' + esc(o.raw ? x : title(x)) + '</option>'; }).join('') + '</select>';
  } else if (o.area) input = '<textarea data-k="' + esc(key) + '" placeholder="' + esc(o.ph || '') + '">' + esc(v) + '</textarea>';
  else {
    var isDate = CFG.dateFields.indexOf(key) !== -1 && (!v || parseD(v));
    input = '<input data-k="' + esc(key) + '" type="' + (isDate ? 'date' : (o.type || 'text')) + '" value="' + esc(v) + '" placeholder="' + esc(o.ph || '') + '">';
  }
  return '<div class="f' + ch + (o.full ? ' full' : '') + '"><label>' + esc(label) + '</label>' + input + '</div>';
}

function drawPanel() {
  var r = DRAFT, exit = isExit(r), flow = ACTIVE.concat(['DEPLOYED']), idx = flow.indexOf(r.STAGE);
  var savedStage = CUR ? CUR.STAGE : null, savedIdx = flow.indexOf(savedStage);
  var next = CUR && !isExit(CUR) && savedIdx > -1 && savedIdx < flow.length - 1 ? flow[savedIdx + 1] : null;
  var p = reqP(r);
  var head = '<div class="p-top">' + avatar(r['FULL NAME'] || 'New', true) +
    '<div style="flex:1;min-width:0"><h2>' + esc(CUR ? displayName(CUR['FULL NAME']) : 'New applicant') + '</h2>' +
    '<div class="meta">' + (CUR ? esc([CUR.POSITION, CUR.DEPARTMENT].filter(Boolean).join(' · ') || '—') + ' · Hiring ' + fmtD(CUR['HIRING DATE']) : 'Fill in the details, then save. They are tracked here only; to have them in the Google Sheet, type them in the RECRUITMENT tab instead.') + '</div></div>' +
    stageChip(r.STAGE) + '<button class="btn ghost sm" onclick="closePanel()" title="Close">✕</button></div>';
  if (CUR) {
    head += '<div class="stepper">' + flow.map(function (s, i) {
      return '<div class="' + (s === r.STAGE ? 'cur' : (!exit && idx > i ? 'done' : '')) + '" onclick="setStage(\'' + s + '\')" title="Set stage: ' + esc(title(s)) + '">' + esc(title(s.replace(/^FOR /, ''))) + '</div>';
    }).join('') + '</div>' +
    '<div class="p-actions">' +
    (next ? '<button class="btn primary sm" onclick="advance(\'' + next + '\')">Move to ' + esc(title(next)) + ' →</button>' : '') +
    (isExit(CUR) ? '<button class="btn sm" onclick="advance(\'' + ACTIVE[0] + '\')">Bring back to pipeline</button>' : '<button class="btn sm danger" onclick="openExit()">Withdraw / cancel</button>') +
    '</div>';
  }
  if (CUR && sheetRow(CUR)) head += '<div class="sheet-note">🔒 Name, job, contact and pay details come from the RECRUITMENT tab (row ' + sheetRow(CUR) + '). Change them there; stage, requirements and verification are saved here and copied to the sheet.</div>';
  head += '<div class="tabs">' + [['overview', 'Overview'], ['requirements', 'Requirements <span class="badge">' + p.d + '/' + p.t + '</span>'], ['approvals', 'Approvals & contract']]
    .concat(CUR ? [['activity', 'Activity']] : []).map(function (t) {
      return '<button class="' + (TAB === t[0] ? 'on' : '') + '" onclick="TAB=\'' + t[0] + '\';drawPanel()">' + t[1] + '</button>';
    }).join('') + '</div>';
  $('pHead').innerHTML = head;

  var b = '';
  if (TAB === 'overview') {
    b += '<div class="section"><h4>Personal & job details</h4><div class="form">' +
      fld('FULL NAME', 'Full name (Last, First Middle)', {full: true, ph: 'Dela Cruz, Juan Santos'}) +
      fld('POSITION', 'Position') + fld('DEPARTMENT', 'Department') +
      fld('EMPLOYMENT STATUS', 'Employment type') + fld('HIRING DATE', 'Hiring date') +
      fld('BASIC SALARY', 'Salary offer', {ph: 'Php 20,000.00'}) + fld('ALLOWANCES', 'Allowance') +
      '</div></div><div class="section"><h4>Contact</h4><div class="form">' +
      fld('CONTACT NO.', 'Contact number', {type: 'tel', ph: '0917 123 4567'}) + fld('EMAIL ADDRESS', 'Email', {type: 'email'}) +
      '</div></div><div class="section"><h4>Tracking</h4><div class="form">' +
      fld('ASSIGNED TO', 'Assigned to', {raw: true}) + fld('CUT OFF', 'Cut off (from hiring date)', {auto: true}) +
      fld('DATE ENCODED', 'Date encoded') + fld('ENCODED BY', 'Encoded by', {raw: true}) +
      (exit ? fld('EXIT REASON', 'Reason for ' + title(r.STAGE).toLowerCase(), {full: true, area: true}) : '') +
      fld('NOTES', 'Notes', {full: true, area: true, ph: 'Anything the team should know'}) +
      '</div></div>';
  } else if (TAB === 'requirements') {
    var C = 2 * Math.PI * 26, off = C * (1 - p.pct / 100);
    b += '<div class="section"><div class="req-summary"><svg class="ring" viewBox="0 0 64 64"><circle cx="32" cy="32" r="26" fill="none" stroke="#eef2f7" stroke-width="7"/><circle cx="32" cy="32" r="26" fill="none" stroke="' + (p.pct >= 100 ? '#16a34a' : '#f59e0b') + '" stroke-width="7" stroke-linecap="round" stroke-dasharray="' + C + '" stroke-dashoffset="' + off + '" transform="rotate(-90 32 32)"/><text x="32" y="37" text-anchor="middle" font-size="14" font-weight="700" fill="#0f172a">' + p.pct + '%</text></svg>' +
      '<div style="flex:1"><div class="big">' + p.d + ' of ' + p.t + ' complete</div><div style="color:var(--muted);font-size:13px">' + (p.t - p.d ? (p.t - p.d) + ' still missing' : 'All requirements submitted') + '</div></div>' +
      '<button class="btn sm" onclick="allReqs()">Mark all complete</button></div>' +
      '<div class="req-list">' + CFG.requirements.map(function (q) {
        var v = r[q] || '', chg = CUR && v !== (CUR[q] || '') ? ' style="box-shadow:0 0 0 2px #f59e0b"' : '';
        return '<div class="req-item ' + cls(v) + '"' + chg + '><span class="nm">' + esc(pretty(q)) + '</span><span class="tog">' +
          CFG.requirementValues.map(function (o) { return '<button class="v-' + cls(o) + (v === o ? ' on' : '') + '" onclick="setReq(\'' + jsq(q) + '\',\'' + o + '\')">' + (o === 'COMPLETE' ? '✓ Done' : o === 'PENDING' ? 'Pending' : 'N/A') + '</button>'; }).join('') +
          '</span></div>';
      }).join('') + '</div></div>' +
      '<div class="section"><h4>Follow-ups</h4><div class="form">' +
      fld('LAST SUBMISSION RECEIVED', 'Last submission received') + fld('LAST FOLLOW-UP SENT', 'Last follow-up sent') +
      fld('FOLLOW-UP COUNT', 'Follow-up count', {type: 'number'}) + '</div></div>';
  } else if (TAB === 'approvals') {
    b += '<div class="section"><h4>Approvals</h4><div class="form">' +
      fld('SUPERVISOR APPROVAL', 'Supervisor') + fld('MS. JAM APPROVAL', 'Ms. Jam') + '</div></div>' +
      '<div class="section"><h4>Contract & verification</h4><div class="form">' +
      fld('CONTRACT STATUS', 'Contract status') + fld('VERIFIED BY', 'Verified by', {raw: true}) + fld('DATE VERIFIED', 'Date verified') +
      '</div></div>';
  } else {
    b += '<div class="section"><h4>Activity</h4><div class="timeline" id="tl"><div class="empty-note"><div class="spinner"></div></div></div>' +
      '<div style="color:var(--faint);font-size:11px;margin-top:12px">Applicant ID ' + esc(CUR['APPLICANT ID']) + '</div></div>';
    call('waGetHistory', [CUR['APPLICANT ID']], function (res) {
      var el = $('tl'); if (!el) return;
      var items = (res && res.items) || [];
      el.innerHTML = items.length ? items.map(function (h) {
        return '<div class="it">' + avatar(h.user || '?') + '<div><div>' + (h.field ? '<b>' + esc(pretty(h.field)) + '</b>: ' : '') + esc(h.change) + '</div><div class="t">' + esc(h.user) + ' · ' + esc(h.when) + '</div></div></div>';
      }).join('') : '<div class="empty-note">No changes recorded yet.</div>';
    });
  }
  var body = $('pBody'), st = body.scrollTop; body.innerHTML = b; body.scrollTop = st;
  body.querySelectorAll('[data-k]').forEach(function (el) {
    var h = function () {
      var k = el.getAttribute('data-k'); DRAFT[k] = el.value;
      if (CUR) el.parentNode.classList.toggle('changed', (el.value || '') !== (CUR[k] || ''));
      if (k === 'HIRING DATE') { var co = document.querySelector('#pBody input[readonly]'); if (co) co.value = cutOffFor(el.value); }
      footMsg();
    };
    el.addEventListener('input', h); el.addEventListener('change', h);
  });
  footMsg();
}
function footMsg() {
  var n = dirtyCount(), m = $('pMsg');
  m.className = 'msg' + (n ? ' dirty' : '');
  m.textContent = CUR ? (n ? n + ' unsaved change' + (n === 1 ? '' : 's') : 'All changes saved to Google Sheets') : 'New applicant';
  $('saveBtn').textContent = CUR ? 'Save changes' : 'Add applicant';
  $('saveBtn').disabled = CUR ? !n : false;
}
function setStage(s) { DRAFT.STAGE = s; drawPanel(); }
function setReq(q, v) { DRAFT[q] = v; drawPanel(); }
function allReqs() { CFG.requirements.forEach(function (q) { if (DRAFT[q] !== 'N/A') DRAFT[q] = 'COMPLETE'; }); drawPanel(); }
function advance(s) {
  if (!CUR) return;
  DRAFT.STAGE = s;
  saveDraft(null, displayName(CUR['FULL NAME']) + ' moved to ' + title(s));
}

var EXIT_STAGE = null;
function openExit() {
  EXIT_STAGE = CFG.exitStages[0];
  $('exitName').textContent = displayName(CUR['FULL NAME']);
  $('exitReason').value = '';
  drawExitSeg();
  $('exitModal').className = 'modal on';
}
function drawExitSeg() {
  $('exitSeg').innerHTML = CFG.exitStages.map(function (s) { return '<button type="button" class="' + (s === EXIT_STAGE ? 'on' : '') + '" onclick="EXIT_STAGE=\'' + s + '\';drawExitSeg()">' + esc(title(s)) + '</button>'; }).join('');
}
function confirmExit() {
  var reason = $('exitReason').value.trim();
  if (!reason) { toast('Please add a reason.', true); return; }
  closeModal('exitModal');
  DRAFT.STAGE = EXIT_STAGE; DRAFT['EXIT REASON'] = reason;
  saveDraft(null, displayName(CUR['FULL NAME']) + ' marked ' + title(EXIT_STAGE).toLowerCase());
}

function saveDraft(_unused, okMsg) {
  var patch = changes();
  if (!Object.keys(patch).length) return;
  if (!CUR && !(DRAFT['FULL NAME'] || '').trim()) { toast('Please enter the full name.', true); return; }
  if (CFG.exitStages.indexOf(DRAFT.STAGE) !== -1 && !(DRAFT['EXIT REASON'] || '').trim()) { TAB = 'overview'; drawPanel(); toast('Please add a reason for ' + title(DRAFT.STAGE).toLowerCase() + '.', true); return; }
  if (!CUR && ALLOW_DUP) patch.__allowDuplicate = true;
  var oldStage = CUR ? CUR.STAGE : '';
  var btn = $('saveBtn'); btn.disabled = true; btn.textContent = 'Saving…'; setSync(true);
  call('waSaveApplicant', [CUR ? CUR['APPLICANT ID'] : null, patch, CUR ? CUR['UPDATED AT'] : null, ACTOR], function (res) {
    setSync(false);
    if (res.ok) {
      var wasNew = !CUR;
      replaceRec(res.record, wasNew ? 'CREATE' : patch.STAGE ? 'STAGE' : 'UPDATE', patch.STAGE && !wasNew ? title(oldStage) + ' → ' + title(patch.STAGE) : '');
      if (!wasNew && !patch.STAGE) ACTIVITY[0].field = Object.keys(patch).length === 1 ? Object.keys(patch)[0] : Object.keys(patch).length + ' fields';
      CUR = res.record; DRAFT = Object.assign({}, res.record);
      drawPanel(); render();
      toast((okMsg || (wasNew ? displayName(res.record['FULL NAME']) + ' added' : 'Changes saved')) + sheetNote(res), /could not|NOT COMPLETE/i.test(res.notice || ''));
    } else if (res.conflict) {
      replaceRec(res.record); CUR = res.record; DRAFT = Object.assign({}, res.record); drawPanel(); render(); toast(res.message, true);
    } else if (res.duplicate) {
      ALLOW_DUP = true; footMsg(); toast(res.message + ' Press Add applicant again to add anyway.', true);
    } else { footMsg(); toast(res.message || 'Could not save.', true); }
  }, function (e) { setSync(false); footMsg(); toast((e && e.message) || String(e), true); return 'handled'; });
}

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') { if ($('exitModal').className.indexOf('on') > -1) closeModal('exitModal'); else if ($('nameModal').className.indexOf('on') > -1) closeModal('nameModal'); else if (DRAFT) closePanel(); }
  if ((e.ctrlKey || e.metaKey) && e.key === 's' && DRAFT) { e.preventDefault(); saveDraft(); }
  if (e.key === '/' && ['INPUT', 'TEXTAREA', 'SELECT'].indexOf(document.activeElement.tagName) === -1) { e.preventDefault(); $('q').focus(); }
});

function showDemoBanner() {
  var b = document.createElement('div');
  b.className = 'demo-banner';
  b.innerHTML = '<b>Demo mode.</b> These are sample people in a practice copy. Connect your Google Sheet (see DEPLOY.md) to use real data.';
  var main = document.querySelector('main'); main.insertBefore(b, main.firstChild);
}

// ---------- extract: deployed employees, laid out like the DIRECT EMPLOYEES 2026 tab ----------
var XCOLS = null, XF = {cut: '', month: '', dept: ''};
function xCols(done) {
  if (XCOLS) return done();
  call('extractColumns', [], function (res) { XCOLS = res.columns; done(); });
}
function xVal(r, f) {
  if (!f) return '';
  if (f === 'STAGE') return 'DEPLOYED';
  var v = r[f] == null ? '' : String(r[f]);
  if (CFG.dateFields.indexOf(f) !== -1 && parseD(v)) return parseD(v).toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'});
  return v;
}
function xRows() {
  var q = ($('q').value || '').toLowerCase();
  var list = RECORDS.filter(function (r) {
    if (r.STAGE !== 'DEPLOYED') return false;
    if (XF.cut && (r['CUT OFF'] || '(no cut-off)') !== XF.cut) return false;
    if (XF.month && String(r['HIRING DATE'] || '').slice(0, 7) !== XF.month) return false;
    if (XF.dept && r.DEPARTMENT !== XF.dept) return false;
    if (q && [r['FULL NAME'], r.POSITION, r.DEPARTMENT, r['CUT OFF']].join(' ').toLowerCase().indexOf(q) === -1) return false;
    return true;
  });
  // Group by CUT OFF (groups in order of their earliest hiring date), then hiring date, then name.
  var first = {};
  list.forEach(function (r) { var k = r['CUT OFF'] || ''; var d = r['HIRING DATE'] || '9999'; if (!(k in first) || d < first[k]) first[k] = d; });
  list.sort(function (a, b) {
    var ka = a['CUT OFF'] || '', kb = b['CUT OFF'] || '';
    if (ka !== kb) { if (!ka) return 1; if (!kb) return -1; return first[ka] < first[kb] ? -1 : first[ka] > first[kb] ? 1 : (ka < kb ? -1 : 1); }
    var da = a['HIRING DATE'] || '9999', db = b['HIRING DATE'] || '9999';
    if (da !== db) return da < db ? -1 : 1;
    return String(a['FULL NAME']).localeCompare(String(b['FULL NAME']));
  });
  return list;
}
function xGroups(list) {
  var groups = [];
  list.forEach(function (r) {
    var k = r['CUT OFF'] || '';
    var g = groups[groups.length - 1];
    if (!g || g.key !== k) groups.push(g = {key: k, rows: []});
    g.rows.push(r);
  });
  return groups;
}
function renderExtract() {
  $('pageTitle').textContent = 'Extract';
  $('pageSub').textContent = 'Deployed employees, in the same layout as the DIRECT EMPLOYEES 2026 tab';
  if (!XCOLS) { $('content').innerHTML = '<div class="loading"><div><div class="spinner"></div>Loading columns…</div></div>'; return xCols(render); }
  var dep = RECORDS.filter(function (r) { return r.STAGE === 'DEPLOYED'; });
  var uniq = function (fn) { var m = {}; dep.forEach(function (r) { var v = fn(r); if (v) m[v] = 1; }); return Object.keys(m).sort(); };
  var opt = function (list, v, lbl, fmt) { return '<option value="">' + lbl + '</option>' + list.map(function (x) { return '<option value="' + esc(x) + '"' + (x === v ? ' selected' : '') + '>' + esc(fmt ? fmt(x) : x) + '</option>'; }).join(''); };
  var monthName = function (m) { var p = m.split('-'); return new Date(+p[0], +p[1] - 1, 1).toLocaleDateString('en-US', {month: 'long', year: 'numeric'}); };
  var list = xRows();
  var body = xGroups(list).map(function (g) {
    return g.rows.map(function (r, i) {
      return '<tr onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\')">' + XCOLS.map(function (c, ci) {
        if (ci === 0) return i === 0 ? '<td class="cut" rowspan="' + g.rows.length + '">' + esc(g.key) + '</td>' : '';
        return '<td>' + esc(xVal(r, c.field)) + '</td>';
      }).join('') + '</tr>';
    }).join('');
  }).join('');
  $('content').innerHTML =
    '<div class="card"><div class="filters">' +
    '<select onchange="XF.cut=this.value;render()">' + opt(uniq(function (r) { return r['CUT OFF'] || '(no cut-off)'; }), XF.cut, 'All cut-offs') + '</select>' +
    '<select onchange="XF.month=this.value;render()">' + opt(uniq(function (r) { return String(r['HIRING DATE'] || '').slice(0, 7).match(/^\d{4}-\d{2}$/) ? String(r['HIRING DATE']).slice(0, 7) : ''; }).reverse(), XF.month, 'Any hiring month', monthName) + '</select>' +
    '<select onchange="XF.dept=this.value;render()">' + opt(uniq(function (r) { return r.DEPARTMENT; }), XF.dept, 'All departments') + '</select>' +
    ((XF.cut || XF.month || XF.dept || $('q').value) ? '<button class="btn sm ghost" onclick="XF={cut:\'\',month:\'\',dept:\'\'};$(\'q\').value=\'\';render()">Clear filters</button>' : '') +
    '<span class="count">' + list.length + ' employee' + (list.length === 1 ? '' : 's') + '</span>' +
    '<button class="btn sm" onclick="xPrint()" ' + (list.length ? '' : 'disabled') + '>🖨 Print / PDF</button>' +
    '<button class="btn sm primary" onclick="xExcel()" ' + (list.length ? '' : 'disabled') + '>⬇ Download Excel</button></div>' +
    (list.length ? '<div class="tbl-wrap"><table class="xtbl"><thead><tr>' + XCOLS.map(function (c) { return '<th>' + esc(c.title) + '</th>'; }).join('') + '</tr></thead><tbody>' + body + '</tbody></table></div>'
      : '<div class="empty-note" style="padding:48px">No deployed employees match these filters.</div>') +
    '</div>';
}
function xTitle() {
  var parts = ['DIRECT EMPLOYEES'];
  if (XF.cut) parts.push(XF.cut);
  if (XF.month) { var p = XF.month.split('-'); parts.push(new Date(+p[0], +p[1] - 1, 1).toLocaleDateString('en-US', {month: 'long', year: 'numeric'}).toUpperCase()); }
  if (XF.dept) parts.push(XF.dept);
  return parts.join(' - ');
}
function loadScript(src, done) {
  if (loadScript[src]) return done();
  var s = document.createElement('script'); s.src = src;
  s.onload = function () { loadScript[src] = 1; done(); };
  s.onerror = function () { toast('Could not load the Excel tool. Please reload the page and try again.', true); };
  document.head.appendChild(s);
}
function xExcel() {
  loadScript('assets/vendor/xlsx.full.min.js', function () {
    var list = xRows(), groups = xGroups(list);
    var title = xTitle();
    var aoa = [[title], ['Extracted ' + new Date().toLocaleDateString('en-US', {month: 'long', day: 'numeric', year: 'numeric'}) + ' · ' + list.length + ' employees'], [],
      XCOLS.map(function (c) { return c.title; })];
    var merges = [{s: {r: 0, c: 0}, e: {r: 0, c: XCOLS.length - 1}}, {s: {r: 1, c: 0}, e: {r: 1, c: XCOLS.length - 1}}];
    groups.forEach(function (g) {
      var start = aoa.length;
      g.rows.forEach(function (r, i) {
        aoa.push(XCOLS.map(function (c, ci) {
          if (ci === 0) return i === 0 ? g.key : '';
          var v = r[c.field];
          if (c.field && CFG.dateFields.indexOf(c.field) !== -1 && parseD(v)) {
            var p = String(v).split('-');   // Excel date number, independent of the computer's time zone
            return {t: 'n', v: (Date.UTC(+p[0], +p[1] - 1, +p[2]) - Date.UTC(1899, 11, 30)) / 86400000, z: 'mmm d, yyyy'};
          }
          if (/^(BASIC SALARY|ALLOWANCES)$/.test(c.field) && /^[\d,]+(\.\d+)?$/.test(String(v || ''))) return Number(String(v).replace(/,/g, ''));
          return xVal(r, c.field);
        }));
      });
      if (g.rows.length > 1) merges.push({s: {r: start, c: 0}, e: {r: start + g.rows.length - 1, c: 0}});
    });
    var ws = XLSX.utils.aoa_to_sheet(aoa);
    ws['!merges'] = merges;
    ws['!cols'] = XCOLS.map(function (c) { return {wch: c.field === 'FULL NAME' ? 32 : c.field === 'EMAIL ADDRESS' ? 28 : /POSITION|DEPARTMENT/.test(c.field) ? 22 : 15}; });
    ws['!freeze'] = {xSplit: 0, ySplit: 4};
    var wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'DIRECT EMPLOYEES');
    XLSX.writeFile(wb, title.replace(/[^\w -]+/g, '').replace(/\s+/g, ' ').trim() + '.xlsx');
    toast('Excel file downloaded');
  });
}
function xPrint() {
  var list = xRows();
  var head = XCOLS.map(function (c) { return '<th>' + esc(c.title) + '</th>'; }).join('');
  var body = xGroups(list).map(function (g) {
    return g.rows.map(function (r, i) {
      return '<tr>' + XCOLS.map(function (c, ci) {
        if (ci === 0) return i === 0 ? '<td class="cut" rowspan="' + g.rows.length + '">' + esc(g.key) + '</td>' : '';
        return '<td>' + esc(xVal(r, c.field)) + '</td>';
      }).join('') + '</tr>';
    }).join('');
  }).join('');
  var w = window.open('', '_blank');
  if (!w) { toast('Allow pop-ups for this site to print.', true); return; }
  w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(xTitle()) + '</title><style>' +
    '@page{size:legal landscape;margin:10mm}body{font:9px Arial,sans-serif;color:#111}h1{font-size:14px;margin:0 0 2px}p{margin:0 0 8px;color:#555}' +
    'table{border-collapse:collapse;width:100%}th{background:#1f3a5f;color:#fff;font-weight:bold;padding:4px;border:1px solid #94a3b8;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact}' +
    'td{border:1px solid #cbd5e1;padding:3px 4px;vertical-align:middle}td.cut{font-weight:bold;text-align:center;background:#eef2ff;-webkit-print-color-adjust:exact;print-color-adjust:exact}tr{page-break-inside:avoid}' +
    '</style></head><body><h1>' + esc(xTitle()) + '</h1><p>Extracted ' + esc(new Date().toLocaleDateString('en-US', {month: 'long', day: 'numeric', year: 'numeric'})) + ' · ' + list.length + ' employees</p>' +
    '<table><thead><tr>' + head + '</tr></thead><tbody>' + body + '</tbody></table></body></html>');
  w.document.close();
  setTimeout(function () { w.focus(); w.print(); }, 300);
}

// ---------- missing info ----------
var MFIELDS = ['HIRING DATE', 'CUT OFF', 'POSITION', 'DEPARTMENT', 'EMPLOYMENT STATUS', 'BASIC SALARY', 'CONTACT NO.', 'EMAIL ADDRESS', 'DATE ENCODED', 'ENCODED BY', 'ASSIGNED TO'];
var MF = {scope: 'OPEN', field: ''};
function mBlank(v) { v = String(v == null ? '' : v).trim(); return !v || /^(-+|—|none|tbd|tba|\?+)$/i.test(v); }
function mMissing(r) { return MFIELDS.filter(function (f) { return mBlank(r[f]) || (f === 'EMAIL ADDRESS' && String(r[f]).indexOf('@') === -1); }); }
function mScope(r, scope) {
  if (scope === 'ACTIVE') return isActive(r);
  if (scope === 'DEPLOYED') return r.STAGE === 'DEPLOYED';
  if (scope === 'ALL') return true;
  return !isExit(r);   // OPEN = in progress + deployed
}
function mRows(field, scope) {
  var q = VIEW === 'missing' ? ($('q').value || '').toLowerCase() : '';
  scope = scope || (VIEW === 'missing' ? MF.scope : 'OPEN');
  return RECORDS.filter(function (r) {
    if (!mScope(r, scope)) return false;
    var m = mMissing(r);
    if (!m.length || (field && m.indexOf(field) === -1)) return false;
    if (q && [r['FULL NAME'], r.POSITION, r.DEPARTMENT, r.STAGE].join(' ').toLowerCase().indexOf(q) === -1) return false;
    return true;
  }).sort(function (a, b) { return mMissing(b).length - mMissing(a).length || String(a['FULL NAME']).localeCompare(String(b['FULL NAME'])); });
}
function renderMissing() {
  $('pageTitle').textContent = 'Missing info';
  $('pageSub').textContent = 'People with blank fields. Details marked 🔒 sheet are fixed in the RECRUITMENT tab; the rest can be filled in here.';
  var all = mRows('');
  var counts = MFIELDS.map(function (f) { return all.filter(function (r) { return mMissing(r).indexOf(f) !== -1; }).length; });
  var list = MF.field ? all.filter(function (r) { return mMissing(r).indexOf(MF.field) !== -1; }) : all;
  var scopes = [['OPEN', 'In progress + deployed'], ['ACTIVE', 'In progress'], ['DEPLOYED', 'Deployed'], ['ALL', 'Everyone (incl. withdrawn)']];
  var tiles = MFIELDS.map(function (f, i) {
    return '<button class="mtile' + (MF.field === f ? ' on' : '') + (counts[i] ? '' : ' zero') + '" onclick="MF.field=MF.field===\'' + jsq(f) + '\'?\'\':\'' + jsq(f) + '\';render()"><b>' + counts[i] + '</b><span>' + esc(pretty(f)) + '</span></button>';
  }).join('');
  var rows = list.slice(0, 500).map(function (r) {
    var m = mMissing(r);
    return '<tr onclick="openRec(\'' + jsq(r['APPLICANT ID']) + '\')"><td><div class="who-cell">' + avatar(r['FULL NAME']) + '<div><div class="nm">' + esc(displayName(r['FULL NAME']) || '(no name)') + '</div><div class="meta">' + esc(r.POSITION || '—') + '</div></div></div></td>' +
      '<td>' + stageChip(r.STAGE) + '</td><td>' + (r['HIRING DATE'] ? fmtD(r['HIRING DATE']) : '<span class="miss">—</span>') + '</td>' +
      '<td>' + m.map(function (f) { return '<span class="mchip' + (f === MF.field ? ' hl' : '') + '">' + esc(pretty(f)) + '</span>'; }).join(' ') + '</td><td class="num">' + m.length + '</td></tr>';
  }).join('');
  var sp = (SHEET.problems || []).concat(SHEET.waiting || []);
  var sheetCard = sp.length ? '<div class="card sheet-issues"><div class="filters"><b>RECRUITMENT rows the system can\'t read yet (' + sp.length + ')</b>' +
    (SHEET_URL ? '<a class="btn sm" target="_blank" rel="noopener" href="' + esc(SHEET_URL) + '">Open the Google Sheet</a>' : '') + '</div>' +
    '<div class="tbl-wrap"><table class="tbl"><thead><tr><th class="num">Row</th><th>Name in the sheet</th><th>What to fix</th></tr></thead><tbody>' +
    sp.slice().sort(function (a, b) { return a.row - b.row; }).map(function (p) { return '<tr><td class="num">' + p.row + '</td><td>' + esc(p.name) + '</td><td>' + esc(p.reason) + '</td></tr>'; }).join('') +
    '</tbody></table></div><div class="mnote">These rows are left alone until they are fixed in the sheet. Nothing is copied from them.</div></div>' : '';
  $('content').innerHTML = sheetCard +
    '<div class="mtiles">' + tiles + '</div>' +
    '<div class="card"><div class="filters">' +
    '<select onchange="MF.scope=this.value;render()">' + scopes.map(function (s) { return '<option value="' + s[0] + '"' + (s[0] === MF.scope ? ' selected' : '') + '>' + s[1] + '</option>'; }).join('') + '</select>' +
    (MF.field ? '<button class="btn sm ghost" onclick="MF.field=\'\';render()">Show all fields</button>' : '') +
    '<span class="count">' + list.length + ' ' + (list.length === 1 ? 'person' : 'people') + (MF.field ? ' missing ' + esc(pretty(MF.field)) : ' with missing info') + '</span>' +
    '<button class="btn sm primary" onclick="mExcel()" ' + (list.length ? '' : 'disabled') + '>⬇ Download Excel</button></div>' +
    (MF.field === 'CUT OFF' || (!MF.field && counts[1]) ? '<div class="mnote">Cut off is filled in automatically from the hiring date, so entering the hiring date fixes both.</div>' : '') +
    (list.length ? '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Name</th><th>Stage</th><th>Hiring date</th><th>Missing</th><th class="num">#</th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
      (list.length > 500 ? '<div class="empty-note">Showing the first 500. Use the filters or search to narrow it down.</div>' : '')
      : '<div class="empty-note" style="padding:48px">Nothing missing here. 🎉</div>') +
    '</div>';
}
function mExcel() {
  loadScript('assets/vendor/xlsx.full.min.js', function () {
    var list = MF.field ? mRows(MF.field) : mRows('');
    var aoa = [['APPLICANT ID', 'FULL NAME', 'STAGE', 'POSITION', 'DEPARTMENT', 'HIRING DATE', 'MISSING FIELDS', 'HOW MANY']];
    list.forEach(function (r) { var m = mMissing(r); aoa.push([r['APPLICANT ID'], r['FULL NAME'], r.STAGE, r.POSITION, r.DEPARTMENT, r['HIRING DATE'], m.join(', '), m.length]); });
    var ws = XLSX.utils.aoa_to_sheet(aoa);
    ws['!cols'] = [{wch: 38}, {wch: 32}, {wch: 18}, {wch: 22}, {wch: 22}, {wch: 12}, {wch: 60}, {wch: 9}];
    var wb = XLSX.utils.book_new(); XLSX.utils.book_append_sheet(wb, ws, 'MISSING INFO');
    XLSX.writeFile(wb, 'Missing info' + (MF.field ? ' - ' + pretty(MF.field) : '') + '.xlsx');
    toast('Excel file downloaded');
  });
}

// ---------- batch upload ----------
var BCOLS = [
  ['HIRING DATE', 'HIRING DATE', /^(HIRINGDATE|DATEHIRED|HIRED)$/],
  ['EMPLOYMENT STATUS', 'EMPLOYMENT STATUS', /^EMPLOYMENTSTATUS$/],
  ['FULL NAME (Last, First, Middle)', 'FULL NAME', /^(FULLNAME|NAME|EMPLOYEENAME|APPLICANTNAME)/],
  ['POSITION', 'POSITION', /^POSITION$/],
  ['CONTACT NO.', 'CONTACT NO.', /^(CONTACTNO|CONTACTNUMBER|CONTACT|MOBILENO|MOBILENUMBER|PHONE)$/],
  ['EMAIL ADDRESS', 'EMAIL ADDRESS', /^(EMAILADDRESS|EMAIL)$/],
  ['APPLICATION STATUS', 'STAGE', /^(APPLICATIONSTATUS|STATUS|STAGE)$/],
  ['DEPARTMENT', 'DEPARTMENT', /^(DEPARTMENT|DEPT)$/],
  ['BASIC SALARY', 'BASIC SALARY', /^(BASICSALARY|SALARY)$/],
  ['ALLOWANCES/DE-MINIMIS', 'ALLOWANCES', /^(ALLOWANCES?|DEMINIMIS|ALLOWANCESDEMINIMIS|ALLOWANCEDEMINIMIS)/],
  ['DATE ENCODED', 'DATE ENCODED', /^DATEENCODED$/],
  ['ENCODED BY', 'ENCODED BY', /^ENCODEDBY$/]
];
var BATCH = null;   // {rows: [{data, problems, dup}], allowDup}
function bKey(h) { return String(h || '').toUpperCase().replace(/\(.*?\)/g, '').replace(/[^A-Z]/g, ''); }
function bDate(v) {
  if (v == null || v === '') return '';
  if (typeof v === 'number' && v > 20000 && v < 80000) { var d = new Date(Date.UTC(1899, 11, 30) + Math.round(v) * 86400000); return d.toISOString().slice(0, 10); }
  if (v instanceof Date && !isNaN(v)) return v.getFullYear() + '-' + ('0' + (v.getMonth() + 1)).slice(-2) + '-' + ('0' + v.getDate()).slice(-2);
  var s = String(v).trim(), m;
  if ((m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})/))) return m[1] + '-' + ('0' + m[2]).slice(-2) + '-' + ('0' + m[3]).slice(-2);
  if ((m = s.match(/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})$/))) { var y = m[3].length === 2 ? '20' + m[3] : m[3]; return y + '-' + ('0' + m[1]).slice(-2) + '-' + ('0' + m[2]).slice(-2); }   // M/D/YYYY
  var mon = {JAN:1,FEB:2,MAR:3,APR:4,MAY:5,JUN:6,JUL:7,AUG:8,SEP:9,SEPT:9,OCT:10,NOV:11,DEC:12};
  if ((m = s.match(/^(\d{1,2})[\s-]+([A-Za-z]{3,})\.?[\s,-]+(\d{4})$/)) && mon[m[2].slice(0, 3).toUpperCase()]) return m[3] + '-' + ('0' + mon[m[2].slice(0, 3).toUpperCase()]).slice(-2) + '-' + ('0' + m[1]).slice(-2);
  if ((m = s.match(/^([A-Za-z]{3,})\.?\s+(\d{1,2}),?\s+(\d{4})$/)) && mon[m[1].slice(0, 3).toUpperCase()]) return m[3] + '-' + ('0' + mon[m[1].slice(0, 3).toUpperCase()]).slice(-2) + '-' + ('0' + m[2]).slice(-2);
  return '?' + s;
}
function bStage(v) {
  var s = String(v || '').trim().toUpperCase();
  if (!s) return '';
  if (CFG.stages.indexOf(s) !== -1) return s;
  if (/^WITHDRAW/.test(s)) return 'WITHDRAWN'; if (/^RESIGN/.test(s)) return 'RESIGNED'; if (/^CANCEL/.test(s)) return 'CANCELLED';
  if (s.indexOf('DEPLOYED') !== -1) return 'DEPLOYED'; if (s.indexOf('DEPLOYMENT') !== -1) return 'FOR DEPLOYMENT';
  if (s.indexOf('CONTRACT') !== -1) return 'FOR CONTRACT SIGNING'; if (s.indexOf('ORIENTATION') !== -1) return 'FOR ORIENTATION';
  if (s.indexOf('REQUIREMENT') !== -1) return 'FOR REQUIREMENTS';
  return '?' + v;
}
function openBatch() {
  BATCH = null;
  $('batchModal').className = 'modal on';
  bStep1();
}
function bStep1(msg) {
  $('batchBody').innerHTML =
    '<p>Add many applicants at once. Use the template, or copy rows straight from a Google Sheet. Each person is added to the system, the same as <b>Add applicant</b>. They are not added to the Google Sheet; the encoders type people into the RECRUITMENT tab.</p>' +
    '<div class="bcols">' + BCOLS.map(function (c) { return '<span>' + esc(c[0]) + '</span>'; }).join('') + '</div>' +
    '<div class="bopts"><button class="btn" onclick="bTemplate()">⬇ Download template</button>' +
    '<label class="btn primary">⬆ Choose Excel or CSV file<input type="file" accept=".xlsx,.xls,.csv" style="display:none" onchange="bFile(this.files[0])"></label></div>' +
    '<div class="bor">or paste rows copied from a sheet</div>' +
    '<textarea id="bPaste" rows="6" placeholder="Copy the rows in Google Sheets (with or without the header row) and paste them here"></textarea>' +
    '<div class="acts"><button class="btn" onclick="closeModal(\'batchModal\')">Cancel</button><button class="btn primary" onclick="bPasted()">Check rows</button></div>' +
    (msg ? '<div class="bmsg bad">' + esc(msg) + '</div>' : '');
}
function bTemplate() {
  loadScript('assets/vendor/xlsx.full.min.js', function () {
    var ws = XLSX.utils.aoa_to_sheet([BCOLS.map(function (c) { return c[0]; })]);
    ws['!cols'] = BCOLS.map(function (c) { return {wch: c[1] === 'FULL NAME' ? 34 : c[1] === 'EMAIL ADDRESS' ? 28 : 18}; });
    var wb = XLSX.utils.book_new(); XLSX.utils.book_append_sheet(wb, ws, 'APPLICANTS');
    var notes = XLSX.utils.aoa_to_sheet([['How to fill in'], ['HIRING DATE and DATE ENCODED: a date, e.g. 12/14/2026 or 14-Dec-2026.'], ['APPLICATION STATUS: ' + CFG.stages.join(', ') + ' (blank = ' + CFG.stages[0] + ').'],
      ['FULL NAME is required. CUT OFF is filled in automatically from the hiring date.'], ['Leave cells blank if unknown; you can fill them in later on the Missing info page.']]);
    notes['!cols'] = [{wch: 110}];
    XLSX.utils.book_append_sheet(wb, notes, 'HOW TO');
    XLSX.writeFile(wb, 'Applicants batch upload template.xlsx');
  });
}
function bFile(file) {
  if (!file) return;
  loadScript('assets/vendor/xlsx.full.min.js', function () {
    var r = new FileReader();
    r.onload = function () {
      try {
        var wb = XLSX.read(new Uint8Array(r.result), {type: 'array', cellDates: false});
        var ws = wb.Sheets[wb.SheetNames[0]];
        bParse(XLSX.utils.sheet_to_json(ws, {header: 1, raw: true, defval: ''}));
      } catch (e) { bStep1('Could not read that file: ' + e.message); }
    };
    r.readAsArrayBuffer(file);
  });
}
function bPasted() {
  var t = ($('bPaste').value || '').replace(/\r/g, '');
  if (!t.trim()) return bStep1('Paste some rows first, or choose a file.');
  bParse(t.split('\n').map(function (l) { return l.split('\t'); }));
}
function bParse(aoa) {
  aoa = aoa.filter(function (r) { return r.some(function (c) { return String(c).trim() !== ''; }); });
  if (!aoa.length) return bStep1('No rows found.');
  // Find a header row in the first 6 rows; otherwise use the template order.
  var map = null, start = 0;
  for (var h = 0; h < Math.min(6, aoa.length) && !map; h++) {
    var m = {}, hits = 0;
    aoa[h].forEach(function (cell, ci) { var k = bKey(cell); BCOLS.forEach(function (c) { if (k && c[2].test(k) && !(c[1] in m)) { m[c[1]] = ci; hits++; } }); });
    if (hits >= 3 && 'FULL NAME' in m) { map = m; start = h + 1; }
  }
  if (!map) { map = {}; BCOLS.forEach(function (c, i) { map[c[1]] = i; }); }
  var seen = {}, rows = [];
  aoa.slice(start).forEach(function (r) {
    var d = {}, problems = [];
    BCOLS.forEach(function (c) { var ci = map[c[1]]; d[c[1]] = ci == null ? '' : (r[ci] == null ? '' : r[ci]); });
    ['HIRING DATE', 'DATE ENCODED'].forEach(function (f) { d[f] = bDate(d[f]); if (d[f].charAt(0) === '?') { problems.push(pretty(f) + ' "' + d[f].slice(1) + '" is not a date'); d[f] = ''; } });
    d.STAGE = bStage(d.STAGE); if (d.STAGE.charAt(0) === '?') { problems.push('Status "' + d.STAGE.slice(1) + '" is unknown, ' + title(CFG.stages[0]) + ' will be used'); d.STAGE = ''; }
    Object.keys(d).forEach(function (k) { d[k] = String(d[k]).trim(); });
    if (d['EMPLOYMENT STATUS']) d['EMPLOYMENT STATUS'] = d['EMPLOYMENT STATUS'].toUpperCase();
    if (d['EMAIL ADDRESS'] && d['EMAIL ADDRESS'].indexOf('@') === -1) problems.push('Email has no @');
    var err = !d['FULL NAME'] ? 'Full name is missing' : '';
    var key = d['FULL NAME'].toUpperCase().replace(/[^A-Z]/g, '') + '|' + d['HIRING DATE'];
    var dup = '';
    if (!err && seen[key]) dup = 'Listed twice in this upload';
    if (!err && !dup) {
      var nk = d['FULL NAME'].toUpperCase().replace(/[^A-Z]/g, '');
      var hit = RECORDS.find(function (x) { return String(x['FULL NAME']).toUpperCase().replace(/[^A-Z]/g, '') === nk && (!d['HIRING DATE'] || !x['HIRING DATE'] || x['HIRING DATE'] === d['HIRING DATE']); });
      if (hit) dup = 'Already in the system (' + title(hit.STAGE) + ')';
    }
    seen[key] = 1;
    rows.push({data: d, problems: problems, err: err, dup: dup, result: null});
  });
  if (!rows.length) return bStep1('Only a header row was found.');
  BATCH = {rows: rows, allowDup: false, running: false};
  bPreview();
}
function bWillAdd(r) { return !r.err && (!r.dup || (BATCH.allowDup && r.dup.indexOf('twice') === -1)); }
function bPreview() {
  var rows = BATCH.rows, add = rows.filter(bWillAdd).length;
  var nErr = rows.filter(function (r) { return r.err; }).length, nDup = rows.filter(function (r) { return !r.err && r.dup; }).length;
  var done = rows.some(function (r) { return r.result; });
  var body = rows.map(function (r, i) {
    var st = r.result ? (r.result.ok ? '<span class="bst ok">Added</span>' : '<span class="bst ' + (r.result.status === 'duplicate' ? 'warn' : 'bad') + '">' + esc(r.result.message) + '</span>')
      : r.err ? '<span class="bst bad">' + esc(r.err) + '</span>' : r.dup ? '<span class="bst warn">' + esc(r.dup) + (bWillAdd(r) ? ', will add anyway' : ', skipped') + '</span>' : '<span class="bst ok">Ready</span>';
    var p = r.problems.length ? '<div class="bprob">' + r.problems.map(esc).join('<br>') + '</div>' : '';
    var d = r.data;
    return '<tr><td class="num">' + (i + 1) + '</td><td>' + st + p + '</td><td><b>' + esc(d['FULL NAME']) + '</b><div class="meta">' + esc(d.POSITION) + '</div></td><td>' + (d['HIRING DATE'] ? fmtD(d['HIRING DATE']) : '<span class="miss">—</span>') +
      '<div class="meta">' + esc(d['HIRING DATE'] ? cutOffFor(d['HIRING DATE']) : '') + '</div></td><td>' + esc(d['EMPLOYMENT STATUS']) + '</td><td>' + esc(d.DEPARTMENT) + '</td><td>' + esc(d['CONTACT NO.']) + '<div class="meta">' + esc(d['EMAIL ADDRESS']) + '</div></td><td>' + esc(title(d.STAGE || CFG.stages[0])) + '</td><td>' + esc(d['BASIC SALARY']) + (d.ALLOWANCES ? '<div class="meta">+ ' + esc(d.ALLOWANCES) + '</div>' : '') + '</td><td>' + esc(d['ENCODED BY']) + '<div class="meta">' + (d['DATE ENCODED'] ? fmtD(d['DATE ENCODED']) : '') + '</div></td></tr>';
  }).join('');
  $('batchBody').innerHTML =
    '<div class="bsum"><b>' + rows.length + '</b> rows · <b class="okc">' + add + '</b> ready to add' + (nDup ? ' · <b class="warnc">' + nDup + '</b> duplicate' + (nDup > 1 ? 's' : '') : '') + (nErr ? ' · <b class="badc">' + nErr + '</b> with errors (skipped)' : '') + '</div>' +
    (nDup && !done ? '<label class="bchk"><input type="checkbox" ' + (BATCH.allowDup ? 'checked' : '') + ' onchange="BATCH.allowDup=this.checked;bPreview()"> Add people who are already in the system anyway</label>' : '') +
    '<div class="tbl-wrap bwrap"><table class="tbl"><thead><tr><th>#</th><th>Check</th><th>Name / position</th><th>Hiring date / cut off</th><th>Employment</th><th>Department</th><th>Contact / email</th><th>Status</th><th>Salary</th><th>Encoded by</th></tr></thead><tbody>' + body + '</tbody></table></div>' +
    '<div class="bmsg" id="bProg"></div>' +
    '<div class="acts">' + (done ? '<button class="btn primary" onclick="closeModal(\'batchModal\')">Close</button>'
      : '<button class="btn" onclick="bStep1()">Back</button><button class="btn primary" id="bGo" onclick="bRun()" ' + (add ? '' : 'disabled') + '>Add ' + add + ' applicant' + (add === 1 ? '' : 's') + '</button>') + '</div>';
}
function bRun() {
  if (BATCH.running) return;
  BATCH.running = true;
  var todo = BATCH.rows.filter(bWillAdd), chunks = [];
  for (var i = 0; i < todo.length; i += 20) chunks.push(todo.slice(i, i + 20));
  var added = 0, failed = 0;
  $('bGo').disabled = true;
  (function next(k) {
    if (k >= chunks.length) {
      BATCH.running = false; bPreview();
      $('bProg').innerHTML = '<span class="okc">' + added + ' added</span>' + (failed ? ' · <span class="badc">' + failed + ' not added (see the list)</span>' : '') + '. The Google Sheet has been updated.';
      reload(true); toast(added + ' applicant' + (added === 1 ? '' : 's') + ' added');
      return;
    }
    $('bProg').textContent = 'Adding… ' + added + ' of ' + todo.length + ' done. Keep this window open.';
    var ch = chunks[k];
    call('batchCreate', [ch.map(function (r) { var o = {}; Object.keys(r.data).forEach(function (f) { if (r.data[f] !== '') o[f] = r.data[f]; }); return o; }), ACTOR, BATCH.allowDup], function (res) {
      res.results.forEach(function (x, j) { ch[j].result = x; if (x.ok) added++; else failed++; });
      next(k + 1);
    }, function (e) {
      ch.forEach(function (r) { r.result = {ok: false, status: 'error', message: (e && e.message) || 'Failed'}; failed++; });
      next(k + 1); return 'handled';
    });
  })(0);
}
