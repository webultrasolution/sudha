<?php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flex_stock_functions.php';
flexEnsureSchema($pdo); // table + default role rights exist before the permission check
requirePermission('godown_flex', 'view');

$activePage = 'godown_flex';
$pageTitle = 'Godown Flex Stock';
include_once __DIR__ . '/../../includes/header.php';
?>
<style>
.gf-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 1rem; margin-bottom: 1.25rem; }
.gf-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 1rem 1.2rem;
    box-shadow: 0 2px 6px rgba(15,23,42,0.03);
}
.gf-card .lbl { font-size: 0.72rem; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.04em; }
.gf-card .val { font-size: 1.45rem; font-weight: 800; color: #0f172a; margin-top: 4px; }
.gf-card .sub { font-size: 0.78rem; color: #475569; margin-top: 2px; font-weight: 600; }
.gf-tabs { display: flex; gap: 0.5rem; border-bottom: 2px solid #e2e8f0; margin-bottom: 1rem; flex-wrap: wrap; }
.gf-tab {
    padding: 0.55rem 1.1rem; border: none; background: none; font-size: 0.88rem; font-weight: 800;
    color: #64748b; cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -2px;
}
.gf-tab.active { color: #0d9488; border-bottom-color: #0d9488; }
.gf-filters {
    display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: flex-end; background: #f8fafc;
    border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.85rem 1rem; margin-bottom: 1rem;
}
.gf-filters .f-col { display: flex; flex-direction: column; gap: 3px; }
.gf-filters label { font-size: 0.7rem; font-weight: 800; color: #64748b; text-transform: uppercase; }
.gf-filters input, .gf-filters select {
    padding: 0.48rem 0.7rem; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.84rem; background: #fff; font-family: inherit;
}
.gf-size-chips { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1rem; }
.gf-size-chip {
    background: #f0fdfa; border: 1px solid #99f6e4; color: #0f766e; border-radius: 8px;
    padding: 0.35rem 0.7rem; font-size: 0.78rem; font-weight: 700; cursor: pointer;
}
.gf-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.gf-report-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1rem; margin-top: 1rem; }
.gf-report-box { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 1rem; overflow-x: auto; }
.gf-report-box h4 { margin: 0 0 0.75rem; font-size: 0.86rem; font-weight: 800; color: #0f172a; text-transform: uppercase; }
.gf-quick-btn {
    padding: 0.35rem 0.75rem; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff;
    color: #334155; font-size: 0.76rem; font-weight: 700; cursor: pointer;
}
.gf-quick-btn:hover { background: #f0fdfa; border-color: #0d9488; color: #0f766e; }
</style>

<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.15rem; flex-wrap: wrap; gap: 0.75rem;">
        <h2 style="font-size: 1.3rem; margin: 0;"><i class="fas fa-warehouse" style="color: #0d9488;"></i> Godown Flex Stock</h2>
        <div id="gfActionBtns" style="display: none; gap: 0.5rem; flex-wrap: wrap;">
            <button type="button" onclick="openStockInModal()" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; padding: 0.55rem 1.1rem; border-radius: 8px; font-weight: 700; font-size: 0.85rem;">
                <i class="fas fa-plus"></i> Stock In
            </button>
            <button type="button" onclick="openStockOutModal()" class="btn" style="background: #0f172a; color: #fff; border: none; padding: 0.55rem 1.1rem; border-radius: 8px; font-weight: 700; font-size: 0.85rem; cursor: pointer;">
                <i class="fas fa-minus"></i> Stock Out
            </button>
        </div>
    </div>

    <div class="gf-cards">
        <div class="gf-card" style="border-left: 4px solid #0d9488;">
            <div class="lbl">Stock Now</div>
            <div class="val" id="cardStockSqft">-</div>
            <div class="sub" id="cardStockSub">Loading...</div>
        </div>
        <div class="gf-card" style="border-left: 4px solid #10b981;">
            <div class="lbl">In This Month</div>
            <div class="val" id="cardInMonth">-</div>
            <div class="sub" id="cardInMonthSub">-</div>
        </div>
        <div class="gf-card" style="border-left: 4px solid #ef4444;">
            <div class="lbl">Out This Month</div>
            <div class="val" id="cardOutMonth">-</div>
            <div class="sub" id="cardOutMonthSub">-</div>
        </div>
    </div>

    <div class="gf-tabs">
        <button type="button" class="gf-tab active" data-tab="stock" onclick="switchGfTab('stock')"><i class="fas fa-boxes"></i> Stock</button>
        <button type="button" class="gf-tab" data-tab="register" onclick="switchGfTab('register')"><i class="fas fa-list-alt"></i> Register</button>
        <button type="button" class="gf-tab" data-tab="reports" onclick="switchGfTab('reports')"><i class="fas fa-chart-bar"></i> Reports</button>
    </div>

    <!-- STOCK TAB -->
    <div id="tab_stock">
        <div class="gf-filters">
            <div class="f-col">
                <label>As On Date</label>
                <input type="date" id="st_as_on">
            </div>
            <div class="f-col" style="min-width: 170px;">
                <label>Campaign</label>
                <input type="text" id="st_campaign" list="gfCampaignDatalist" placeholder="All campaigns">
            </div>
            <div class="f-col" style="min-width: 120px;">
                <label>Size</label>
                <select id="st_size"><option value="">All Sizes</option></select>
            </div>
            <div class="f-col" style="flex: 1; min-width: 180px;">
                <label>Search</label>
                <input type="text" id="st_q" placeholder="Campaign, display, booking, remarks...">
            </div>
            <div class="f-col" style="justify-content: center; padding-bottom: 4px;">
                <label style="display:flex;align-items:center;gap:5px;cursor:pointer;text-transform:none;font-size:0.8rem;">
                    <input type="checkbox" id="st_include_empty"> Include empty lots
                </label>
            </div>
            <div class="f-col">
                <button type="button" onclick="loadStock()" class="btn btn-primary" style="background:#0f172a;border-color:#0f172a;padding:0.48rem 0.95rem;border-radius:8px;font-size:0.82rem;">Filter</button>
            </div>
        </div>

        <div id="stSizeChips" class="gf-size-chips"></div>

        <div class="gf-table-wrap">
            <table class="table" style="width: 100%; min-width: 920px; border-collapse: collapse;">
                <thead>
                    <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                        <th>In Date</th>
                        <th>Size</th>
                        <th>In / Out / Left</th>
                        <th>Sq.ft Left</th>
                        <th>Campaign</th>
                        <th>Display</th>
                        <th>Booking</th>
                        <th>Brought By</th>
                        <th>Days in Godown</th>
                        <th style="text-align: right;">Action</th>
                    </tr>
                </thead>
                <tbody id="stTableBody">
                    <tr><td colspan="10" style="text-align:center;padding:2rem;color:#64748b;">Loading stock...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- REGISTER TAB -->
    <div id="tab_register" style="display: none;">
        <div class="gf-filters">
            <div class="f-col"><label>From</label><input type="date" id="rg_from"></div>
            <div class="f-col"><label>To</label><input type="date" id="rg_to"></div>
            <div class="f-col">
                <label>Type</label>
                <select id="rg_type"><option value="">All</option><option value="in">Stock IN</option><option value="out">Stock OUT</option></select>
            </div>
            <div class="f-col"><label>User</label><select id="rg_user"><option value="">All Users</option></select></div>
            <div class="f-col"><label>Campaign</label><input type="text" id="rg_campaign" list="gfCampaignDatalist" placeholder="Campaign"></div>
            <div class="f-col"><label>Size</label><select id="rg_size"><option value="">All Sizes</option></select></div>
            <div class="f-col"><label>Reason</label><select id="rg_reason"><option value="">All Reasons</option></select></div>
            <div class="f-col" style="min-width: 160px;"><label>Search</label><input type="text" id="rg_q" placeholder="Search..."></div>
            <div class="f-col" style="flex-direction: row; gap: 0.4rem;">
                <button type="button" onclick="rgPage=1; loadRegister();" class="btn btn-primary" style="background:#0f172a;border-color:#0f172a;padding:0.48rem 0.9rem;border-radius:8px;font-size:0.82rem;">Filter</button>
                <button type="button" onclick="exportRegisterCsv()" class="btn" style="background:#fff;border:1px solid #cbd5e1;color:#334155;padding:0.48rem 0.85rem;border-radius:8px;font-size:0.82rem;font-weight:700;cursor:pointer;"><i class="fas fa-file-csv"></i> Export CSV</button>
            </div>
        </div>

        <div class="gf-table-wrap">
            <table class="table" style="width: 100%; min-width: 980px; border-collapse: collapse;">
                <thead>
                    <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                        <th>Date</th>
                        <th>Type</th>
                        <th>Size</th>
                        <th>Flex</th>
                        <th>Sq.ft</th>
                        <th>Campaign</th>
                        <th>Display</th>
                        <th>Reason / Site</th>
                        <th>Handled By</th>
                        <th>Entered By</th>
                        <th>Remarks</th>
                        <th style="text-align: right;">Action</th>
                    </tr>
                </thead>
                <tbody id="rgTableBody">
                    <tr><td colspan="12" style="text-align:center;padding:2rem;color:#64748b;">Loading register...</td></tr>
                </tbody>
                <tfoot id="rgTableFoot"></tfoot>
            </table>
        </div>
        <div id="rgPagination" style="display:flex;justify-content:flex-end;gap:0.4rem;margin-top:0.85rem;flex-wrap:wrap;"></div>
    </div>

    <!-- REPORTS TAB -->
    <div id="tab_reports" style="display: none;">
        <div class="gf-filters">
            <div class="f-col"><label>From</label><input type="date" id="rp_from"></div>
            <div class="f-col"><label>To</label><input type="date" id="rp_to"></div>
            <div class="f-col"><label>User</label><select id="rp_user"><option value="">All Users</option></select></div>
            <div class="f-col"><label>Campaign</label><input type="text" id="rp_campaign" list="gfCampaignDatalist" placeholder="Campaign"></div>
            <div class="f-col"><label>Size</label><select id="rp_size"><option value="">All Sizes</option></select></div>
            <div class="f-col"><label>Reason</label><select id="rp_reason"><option value="">All Reasons</option></select></div>
            <div class="f-col">
                <button type="button" onclick="loadReport()" class="btn btn-primary" style="background:#0d9488;border-color:#0d9488;padding:0.48rem 0.95rem;border-radius:8px;font-size:0.82rem;">Apply</button>
            </div>
            <div class="f-col" style="flex-direction: row; gap: 0.35rem; flex-wrap: wrap;">
                <button type="button" class="gf-quick-btn" onclick="setReportRange('today')">Today</button>
                <button type="button" class="gf-quick-btn" onclick="setReportRange('week')">This week</button>
                <button type="button" class="gf-quick-btn" onclick="setReportRange('month')">This month</button>
                <button type="button" class="gf-quick-btn" onclick="setReportRange('last_month')">Last month</button>
            </div>
        </div>

        <div class="gf-cards" id="rpSummaryCards"></div>
        <div class="gf-report-grid" id="rpBreakdownGrid"></div>
    </div>
</div>

<datalist id="gfCampaignDatalist"></datalist>

<script>
const GF_API = '<?php echo BASE_URL; ?>ajax/flex_stock.php';
let gfMeta = null;
let rgPage = 1;
let activeGfTab = 'stock';

function gfEsc(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}

function gfToast(title, icon = 'success') {
    Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 2500 }).fire({ icon, title });
}

function gfNum(v, dec = 0) {
    return Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: dec, maximumFractionDigits: dec });
}

function gfDate(d) {
    if (!d) return '-';
    const dt = new Date(d + 'T00:00:00');
    if (isNaN(dt.getTime())) return d;
    return dt.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

async function gfGet(action, params = {}) {
    const qs = new URLSearchParams({ action });
    Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') qs.set(k, v);
    });
    const r = await fetch(GF_API + '?' + qs.toString(), { method: 'GET' });
    return await r.json();
}

async function gfPost(action, data = {}) {
    const fd = new FormData();
    Object.entries(data).forEach(([k, v]) => {
        if (v !== undefined && v !== null) fd.append(k, v);
    });
    fd.set('action', action);
    const r = await fetch(GF_API, { method: 'POST', body: fd });
    return await r.json();
}

function switchGfTab(tab) {
    activeGfTab = tab;
    document.querySelectorAll('.gf-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
    ['stock', 'register', 'reports'].forEach(t => {
        document.getElementById('tab_' + t).style.display = t === tab ? 'block' : 'none';
    });
    if (tab === 'stock') loadStock();
    else if (tab === 'register') loadRegister();
    else if (tab === 'reports') loadReport();
}

async function refreshSummaryCards() {
    const today = gfMeta.today;
    const monthStart = today.slice(0, 7) + '-01';
    const [stRes, rpRes] = await Promise.all([
        gfGet('stock', { as_on: today }),
        gfGet('report', { from: monthStart, to: today })
    ]);
    if (stRes.success && stRes.totals) {
        document.getElementById('cardStockSqft').textContent = `${gfNum(stRes.totals.sqft, 0)} sq.ft`;
        document.getElementById('cardStockSub').textContent = `${gfNum(stRes.totals.pieces)} flex across ${gfNum(stRes.totals.lots)} lots`;
    }
    if (rpRes.success && rpRes.totals) {
        document.getElementById('cardInMonth').textContent = `${gfNum(rpRes.totals.in_sqft, 0)} sq.ft`;
        document.getElementById('cardInMonthSub').textContent = `${gfNum(rpRes.totals.in_pieces)} flex (${rpRes.totals.in_entries || 0} entries)`;
        document.getElementById('cardOutMonth').textContent = `${gfNum(rpRes.totals.out_sqft, 0)} sq.ft`;
        document.getElementById('cardOutMonthSub').textContent = `${gfNum(rpRes.totals.out_pieces)} flex (${rpRes.totals.out_entries || 0} entries)`;
    }
}

async function loadStock() {
    const res = await gfGet('stock', {
        as_on: document.getElementById('st_as_on').value,
        campaign: document.getElementById('st_campaign').value.trim(),
        size: document.getElementById('st_size').value,
        q: document.getElementById('st_q').value.trim(),
        include_empty: document.getElementById('st_include_empty').checked ? 1 : 0
    });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not load stock.', 'error'); return; }

    document.getElementById('stSizeChips').innerHTML = (res.by_size || []).map(s =>
        `<span class="gf-size-chip" onclick="document.getElementById('st_size').value='${gfEsc(s.length_ft + 'x' + s.width_ft)}';loadStock();">${gfEsc(s.size_label)}: ${gfNum(s.pieces)} flex (${gfNum(s.sqft)} sq.ft)</span>`
    ).join('');

    const tbody = document.getElementById('stTableBody');
    const lots = res.lots || [];
    if (!lots.length) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:2rem;color:#64748b;">No stock lots found.</td></tr>';
        return;
    }
    const canAdd = !!gfMeta.can?.add;
    tbody.innerHTML = lots.map(l => {
        const takeOutBtn = (canAdd && parseInt(l.pieces_left, 10) > 0)
            ? `<button type="button" onclick="openStockOutModal(${parseInt(l.id, 10)})" style="background:#0f172a;color:#fff;border:none;padding:4px 10px;border-radius:6px;font-size:0.75rem;font-weight:700;cursor:pointer;">Take out</button>`
            : '-';
        return `
            <tr>
                <td style="white-space:nowrap;">${gfEsc(gfDate(l.entry_date))}</td>
                <td style="white-space:nowrap;font-weight:700;">${gfEsc(l.size_label)}</td>
                <td style="white-space:nowrap;">${gfNum(l.pieces)} / ${gfNum(l.pieces_out)} / <strong style="color:${l.pieces_left > 0 ? '#0d9488' : '#94a3b8'};">${gfNum(l.pieces_left)}</strong></td>
                <td style="white-space:nowrap;font-weight:700;">${gfNum(l.sqft_left)}</td>
                <td>${gfEsc(l.campaign || '-')}</td>
                <td>${gfEsc(l.display_name || '-')}</td>
                <td>${l.booking_number ? `<a href="view_booking.php?id=${parseInt(l.booking_id, 10)}" style="color:#0d9488;font-weight:700;text-decoration:none;">${gfEsc(l.booking_number)}</a>` : '-'}</td>
                <td>${gfEsc(l.handled_by_name || '-')}</td>
                <td>${parseInt(l.days_in_godown || 0, 10)}d</td>
                <td style="text-align:right;white-space:nowrap;">${takeOutBtn}</td>
            </tr>
        `;
    }).join('');
}

async function loadRegister() {
    const res = await gfGet('list', {
        from: document.getElementById('rg_from').value,
        to: document.getElementById('rg_to').value,
        type: document.getElementById('rg_type').value,
        handled_by: document.getElementById('rg_user').value,
        campaign: document.getElementById('rg_campaign').value.trim(),
        size: document.getElementById('rg_size').value,
        reason: document.getElementById('rg_reason').value,
        q: document.getElementById('rg_q').value.trim(),
        page: rgPage,
        per_page: 50
    });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not load register.', 'error'); return; }

    const tbody = document.getElementById('rgTableBody');
    const rows = res.rows || [];
    const canDel = !!gfMeta.can?.delete;
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:2rem;color:#64748b;">No entries found.</td></tr>';
    } else {
        tbody.innerHTML = rows.map(r => {
            const isIn = r.entry_type === 'in';
            const badge = isIn
                ? '<span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:999px;font-size:0.72rem;font-weight:800;">IN</span>'
                : '<span style="background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:999px;font-size:0.72rem;font-weight:800;">OUT</span>';
            const reasonSite = isIn ? '-' : gfEsc([r.reason_label || r.reason, r.site_name].filter(Boolean).join(' · ') || '-');
            const delBtn = canDel
                ? `<button type="button" onclick="deleteEntry(${parseInt(r.id, 10)})" title="Delete" style="background:none;border:none;color:#ef4444;cursor:pointer;font-size:0.9rem;"><i class="fas fa-trash-alt"></i></button>`
                : '';
            return `
                <tr>
                    <td style="white-space:nowrap;">${gfEsc(gfDate(r.entry_date))}</td>
                    <td>${badge}</td>
                    <td style="white-space:nowrap;font-weight:700;">${gfEsc(r.size_label)}</td>
                    <td><strong>${gfNum(r.pieces)}</strong></td>
                    <td style="white-space:nowrap;">${gfNum(r.total_sqft)}</td>
                    <td>${gfEsc(r.campaign || '-')}</td>
                    <td>${gfEsc(r.display_name || '-')}</td>
                    <td>${reasonSite}</td>
                    <td>${gfEsc(r.handled_by_name || '-')}</td>
                    <td>${gfEsc(r.created_by_name || '-')}</td>
                    <td style="max-width:180px;font-size:0.78rem;color:#475569;">${gfEsc(r.remarks || '-')}</td>
                    <td style="text-align:right;">${delBtn}</td>
                </tr>
            `;
        }).join('');
    }

    const t = res.totals || {};
    document.getElementById('rgTableFoot').innerHTML = `
        <tr style="background:#f1f5f9;font-weight:800;font-size:0.82rem;">
            <td colspan="3">Totals</td>
            <td colspan="2">IN: ${gfNum(t.in_pieces)} flex (${gfNum(t.in_sqft)} sq.ft) · OUT: ${gfNum(t.out_pieces)} flex (${gfNum(t.out_sqft)} sq.ft)</td>
            <td colspan="7"></td>
        </tr>
    `;

    const pages = Math.max(1, Math.ceil((res.total || 0) / (res.per_page || 50)));
    const pag = document.getElementById('rgPagination');
    pag.innerHTML = pages <= 1 ? '' : Array.from({ length: pages }, (_, i) => i + 1)
        .filter(p => p === 1 || p === pages || Math.abs(p - rgPage) <= 2)
        .map(p => `<button type="button" onclick="rgPage=${p};loadRegister();" style="padding:0.35rem 0.7rem;border:1px solid ${p===rgPage?'#0f172a':'#cbd5e1'};border-radius:6px;background:${p===rgPage?'#0f172a':'#fff'};color:${p===rgPage?'#fff':'#334155'};font-weight:700;cursor:pointer;">${p}</button>`)
        .join('');
}

function exportRegisterCsv() {
    const qs = new URLSearchParams({ action: 'export' });
    [['from', 'rg_from'], ['to', 'rg_to'], ['type', 'rg_type'], ['handled_by', 'rg_user'], ['campaign', 'rg_campaign'], ['size', 'rg_size'], ['reason', 'rg_reason'], ['q', 'rg_q']].forEach(([k, id]) => {
        const v = document.getElementById(id).value.trim();
        if (v) qs.set(k, v);
    });
    window.location = GF_API + '?' + qs.toString();
}

function setReportRange(kind) {
    const today = gfMeta.today;
    const d = new Date(today + 'T00:00:00');
    const pad = n => String(n).padStart(2, '0');
    const fmt = dt => `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`;
    let from = today, to = today;
    if (kind === 'week') {
        const day = d.getDay() || 7;
        const mon = new Date(d); mon.setDate(d.getDate() - day + 1);
        from = fmt(mon);
    } else if (kind === 'month') {
        from = today.slice(0, 7) + '-01';
    } else if (kind === 'last_month') {
        const first = new Date(d.getFullYear(), d.getMonth() - 1, 1);
        const last = new Date(d.getFullYear(), d.getMonth(), 0);
        from = fmt(first); to = fmt(last);
    }
    document.getElementById('rp_from').value = from;
    document.getElementById('rp_to').value = to;
    loadReport();
}

function renderReportTable(title, headers, rowsHtml) {
    return `
        <div class="gf-report-box">
            <h4>${gfEsc(title)}</h4>
            <table class="table" style="width:100%;font-size:0.8rem;">
                <thead><tr>${headers.map(h => `<th>${gfEsc(h)}</th>`).join('')}</tr></thead>
                <tbody>${rowsHtml || `<tr><td colspan="${headers.length}" style="text-align:center;color:#94a3b8;">No data</td></tr>`}</tbody>
            </table>
        </div>
    `;
}

async function loadReport() {
    const res = await gfGet('report', {
        from: document.getElementById('rp_from').value,
        to: document.getElementById('rp_to').value,
        handled_by: document.getElementById('rp_user').value,
        campaign: document.getElementById('rp_campaign').value.trim(),
        size: document.getElementById('rp_size').value,
        reason: document.getElementById('rp_reason').value
    });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not load report.', 'error'); return; }

    const op = res.opening_stock || {}, cl = res.closing_stock || {}, t = res.totals || {};
    document.getElementById('rpSummaryCards').innerHTML = `
        <div class="gf-card"><div class="lbl">Opening Stock</div><div class="val">${gfNum(op.sqft)} sq.ft</div><div class="sub">${gfNum(op.pieces)} flex</div></div>
        <div class="gf-card" style="border-left:4px solid #10b981;"><div class="lbl">Stock In</div><div class="val">${gfNum(t.in_sqft)} sq.ft</div><div class="sub">${gfNum(t.in_pieces)} flex (${t.in_entries || 0} entries)</div></div>
        <div class="gf-card" style="border-left:4px solid #ef4444;"><div class="lbl">Stock Out</div><div class="val">${gfNum(t.out_sqft)} sq.ft</div><div class="sub">${gfNum(t.out_pieces)} flex (${t.out_entries || 0} entries)</div></div>
        <div class="gf-card" style="border-left:4px solid #0d9488;"><div class="lbl">Closing Stock</div><div class="val">${gfNum(cl.sqft)} sq.ft</div><div class="sub">${gfNum(cl.pieces)} flex</div></div>
    `;

    const byUser = (res.by_user || []).map(u => `<tr><td><strong>${gfEsc(u.user_name || '-')}</strong></td><td>${gfNum(u.in_pieces)} (${gfNum(u.in_sqft)})</td><td>${gfNum(u.out_pieces)} (${gfNum(u.out_sqft)})</td></tr>`).join('');
    const byCamp = (res.by_campaign || []).map(c => `<tr><td><strong>${gfEsc(c.campaign || '-')}</strong></td><td>${gfNum(c.in_pieces)} (${gfNum(c.in_sqft)})</td><td>${gfNum(c.out_pieces)} (${gfNum(c.out_sqft)})</td></tr>`).join('');
    const bySize = (res.by_size || []).map(s => `<tr><td><strong>${gfEsc(s.size_label)}</strong></td><td>${gfNum(s.in_pieces)} (${gfNum(s.in_sqft)})</td><td>${gfNum(s.out_pieces)} (${gfNum(s.out_sqft)})</td></tr>`).join('');
    const byReason = (res.by_reason || []).map(r => `<tr><td><strong>${gfEsc(r.reason_label || r.reason)}</strong></td><td>${gfNum(r.out_pieces)}</td><td>${gfNum(r.out_sqft)}</td></tr>`).join('');

    document.getElementById('rpBreakdownGrid').innerHTML =
        renderReportTable('By User', ['User', 'In (Flex / Sq.ft)', 'Out (Flex / Sq.ft)'], byUser) +
        renderReportTable('By Campaign', ['Campaign', 'In (Flex / Sq.ft)', 'Out (Flex / Sq.ft)'], byCamp) +
        renderReportTable('By Size', ['Size', 'In (Flex / Sq.ft)', 'Out (Flex / Sq.ft)'], bySize) +
        renderReportTable('By Reason', ['Reason', 'Out Flex', 'Out Sq.ft'], byReason);
}

async function openStockInModal() {
    const userOpts = (gfMeta.users || []).map(u => `<option value="${u.id}" ${String(u.id) === String(gfMeta.me) ? 'selected' : ''}>${gfEsc(u.name)} (${gfEsc(u.role)})</option>`).join('');
    const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;';
    const lblStyle = 'display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:3px;';
    let selectedBookingId = '';
    let bkTimer = null;

    const { isConfirmed, value } = await Swal.fire({
        title: 'Stock In (Add Flex)',
        width: '580px',
        html: `<div style="text-align:left;font-size:13px;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                <div><label style="${lblStyle}">Date *</label><input id="si_date" type="date" value="${gfEsc(gfMeta.today)}" max="${gfEsc(gfMeta.today)}" style="${inpStyle}"></div>
                <div><label style="${lblStyle}">Brought By *</label><select id="si_user" style="${inpStyle}">${userOpts}</select></div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:6px;">
                <div><label style="${lblStyle}">Length (ft) *</label><input id="si_len" type="number" step="0.01" min="0.1" style="${inpStyle}" placeholder="40"></div>
                <div><label style="${lblStyle}">Width (ft) *</label><input id="si_wid" type="number" step="0.01" min="0.1" style="${inpStyle}" placeholder="20"></div>
                <div><label style="${lblStyle}">No. of Flex *</label><input id="si_pcs" type="number" min="1" value="1" style="${inpStyle}"></div>
            </div>
            <div id="si_sqft_preview" style="background:#f0fdfa;color:#0f766e;padding:6px 10px;border-radius:7px;font-weight:800;font-size:12.5px;margin-bottom:10px;">Total = 0 sq.ft</div>
            <div style="margin-bottom:10px;">
                <label style="${lblStyle}">Link Booking (optional, auto-fills campaign)</label>
                <input id="si_bk_search" placeholder="Search booking no or campaign (min 2 chars)..." style="${inpStyle}">
                <div id="si_bk_results" style="display:none;max-height:110px;overflow-y:auto;border:1px solid #cbd5e1;border-radius:7px;margin-top:4px;background:#fff;"></div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                <div><label style="${lblStyle}">Campaign *</label><input id="si_camp" list="gfCampaignDatalist" style="${inpStyle}" placeholder="Campaign name"></div>
                <div><label style="${lblStyle}">Display / Creative</label><input id="si_disp" style="${inpStyle}" placeholder="Display name"></div>
            </div>
            <div><label style="${lblStyle}">Remarks</label><textarea id="si_rem" rows="2" style="${inpStyle}"></textarea></div>
        </div>`,
        showCancelButton: true,
        confirmButtonColor: '#0d9488',
        confirmButtonText: 'Save Stock In',
        showLoaderOnConfirm: true,
        didOpen: () => {
            const recalc = () => {
                const l = parseFloat(document.getElementById('si_len').value) || 0;
                const w = parseFloat(document.getElementById('si_wid').value) || 0;
                const n = parseInt(document.getElementById('si_pcs').value, 10) || 0;
                document.getElementById('si_sqft_preview').textContent = `Total = ${l} × ${w} × ${n} = ${gfNum(l * w * n, 2)} sq.ft`;
            };
            ['si_len', 'si_wid', 'si_pcs'].forEach(id => document.getElementById(id).addEventListener('input', recalc));
            const bkInp = document.getElementById('si_bk_search');
            const bkRes = document.getElementById('si_bk_results');
            bkInp.addEventListener('input', () => {
                clearTimeout(bkTimer);
                const q = bkInp.value.trim();
                if (q.length < 2) { bkRes.style.display = 'none'; return; }
                bkTimer = setTimeout(async () => {
                    const r = await gfGet('booking_search', { q });
                    const list = r.bookings || [];
                    if (!list.length) { bkRes.innerHTML = '<div style="padding:6px;color:#64748b;font-size:12px;">No bookings found</div>'; bkRes.style.display = 'block'; return; }
                    bkRes.innerHTML = list.map(b => `<div class="bk-opt" data-id="${b.id}" data-camp="${gfEsc(b.campaign_name)}" style="padding:6px 8px;border-bottom:1px solid #f1f5f9;cursor:pointer;font-size:12px;"><strong>${gfEsc(b.booking_number)}</strong> · ${gfEsc(b.campaign_name)} (${gfEsc(b.client_name)})</div>`).join('');
                    bkRes.style.display = 'block';
                    bkRes.querySelectorAll('.bk-opt').forEach(el => el.addEventListener('click', () => {
                        selectedBookingId = el.dataset.id;
                        document.getElementById('si_camp').value = el.dataset.camp;
                        bkInp.value = el.textContent;
                        bkRes.style.display = 'none';
                    }));
                }, 250);
            });
        },
        preConfirm: async () => {
            const payload = {
                entry_date: document.getElementById('si_date').value,
                handled_by: document.getElementById('si_user').value,
                length_ft: document.getElementById('si_len').value,
                width_ft: document.getElementById('si_wid').value,
                pieces: document.getElementById('si_pcs').value,
                booking_id: selectedBookingId,
                campaign: document.getElementById('si_camp').value.trim(),
                display_name: document.getElementById('si_disp').value.trim(),
                remarks: document.getElementById('si_rem').value.trim()
            };
            const res = await gfPost('stock_in', payload);
            if (!res.success) { Swal.showValidationMessage(res.message || 'Could not save Stock In.'); return false; }
            return res;
        }
    });
    if (isConfirmed && value) {
        gfToast(value.message || 'Stock In saved');
        await refreshSummaryCards();
        switchGfTab(activeGfTab);
    }
}

async function openStockOutModal(preselectedLotId = 0) {
    const stRes = await gfGet('stock', { as_on: gfMeta.today });
    const lots = (stRes.lots || []).filter(l => parseInt(l.pieces_left, 10) > 0);
    if (!lots.length) { Swal.fire('No Stock', 'There are no available flex lots in godown.', 'info'); return; }

    const lotMap = {};
    lots.forEach(l => { lotMap[l.id] = l; });
    const lotOpts = lots.map(l => {
        const lbl = `${l.size_label} · ${l.campaign || '-'} · ${l.display_name || '-'} · ${l.pieces_left} left`;
        return `<option value="${l.id}" ${String(l.id) === String(preselectedLotId) ? 'selected' : ''}>${gfEsc(lbl)}</option>`;
    }).join('');
    const reasonOpts = '<option value="">— Choose a reason —</option>' + (gfMeta.reasons || []).map(r => `<option value="${gfEsc(r.key)}">${gfEsc(r.label)}</option>`).join('');
    const userOpts = (gfMeta.users || []).map(u => `<option value="${u.id}" ${String(u.id) === String(gfMeta.me) ? 'selected' : ''}>${gfEsc(u.name)} (${gfEsc(u.role)})</option>`).join('');
    const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;';
    const lblStyle = 'display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:3px;';

    const { isConfirmed, value } = await Swal.fire({
        title: 'Stock Out (Take Flex)',
        width: '560px',
        html: `<div style="text-align:left;font-size:13px;">
            <div style="margin-bottom:10px;">
                <label style="${lblStyle}">Select Lot *</label>
                <input id="so_lot_filter" placeholder="Filter lots..." style="${inpStyle}margin-bottom:5px;">
                <select id="so_lot" style="${inpStyle}">${lotOpts}</select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:6px;">
                <div><label style="${lblStyle}">No. of Flex *</label><input id="so_pcs" type="number" min="1" value="1" style="${inpStyle}"></div>
                <div><label style="${lblStyle}">Date *</label><input id="so_date" type="date" value="${gfEsc(gfMeta.today)}" max="${gfEsc(gfMeta.today)}" style="${inpStyle}"></div>
            </div>
            <div id="so_sqft_preview" style="background:#fef2f2;color:#b91c1c;padding:6px 10px;border-radius:7px;font-weight:800;font-size:12.5px;margin-bottom:10px;"></div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                <div><label style="${lblStyle}">Reason *</label><select id="so_reason" style="${inpStyle}">${reasonOpts}</select></div>
                <div><label style="${lblStyle}">Taken By *</label><select id="so_user" style="${inpStyle}">${userOpts}</select></div>
            </div>
            <div style="margin-bottom:10px;"><label style="${lblStyle}">Site / Where it went</label><input id="so_site" style="${inpStyle}" placeholder="Site name or destination"></div>
            <div><label id="so_rem_lbl" style="${lblStyle}">Remarks</label><textarea id="so_rem" rows="2" style="${inpStyle}"></textarea></div>
        </div>`,
        showCancelButton: true,
        confirmButtonColor: '#0f172a',
        confirmButtonText: 'Save Stock Out',
        showLoaderOnConfirm: true,
        didOpen: () => {
            const lotSel = document.getElementById('so_lot');
            const pcsInp = document.getElementById('so_pcs');
            const dateInp = document.getElementById('so_date');
            const rsnSel = document.getElementById('so_reason');
            const syncLot = () => {
                const l = lotMap[lotSel.value];
                if (!l) return;
                pcsInp.max = l.pieces_left;
                dateInp.min = l.entry_date;
                const n = parseInt(pcsInp.value, 10) || 0;
                const sqft = n * parseFloat(l.sqft_each || 0);
                // never change the typed number silently; warn and let the server refuse it
                const over = n > parseInt(l.pieces_left, 10);
                document.getElementById('so_sqft_preview').textContent = over
                    ? `Only ${l.pieces_left} flex are left in this stock (you entered ${n}).`
                    : `Out = ${n} × ${l.sqft_each} = ${gfNum(sqft, 2)} sq.ft (max ${l.pieces_left} flex, in-date ${l.entry_date})`;
            };
            const syncReason = () => {
                document.getElementById('so_rem_lbl').textContent = rsnSel.value === 'other' ? 'Remarks * (required for Other)' : 'Remarks';
            };
            lotSel.addEventListener('change', syncLot);
            pcsInp.addEventListener('input', syncLot);
            rsnSel.addEventListener('change', syncReason);
            document.getElementById('so_lot_filter').addEventListener('input', e => {
                const q = e.target.value.toLowerCase();
                Array.from(lotSel.options).forEach(o => { o.hidden = q && !o.textContent.toLowerCase().includes(q); });
            });
            syncLot(); syncReason();
        },
        preConfirm: async () => {
            const payload = {
                source_entry_id: document.getElementById('so_lot').value,
                pieces: document.getElementById('so_pcs').value,
                entry_date: document.getElementById('so_date').value,
                reason: document.getElementById('so_reason').value,
                handled_by: document.getElementById('so_user').value,
                site_name: document.getElementById('so_site').value.trim(),
                remarks: document.getElementById('so_rem').value.trim()
            };
            if (!payload.reason) { Swal.showValidationMessage('Choose why the flex is taken out.'); return false; }
            const res = await gfPost('stock_out', payload);
            if (!res.success) { Swal.showValidationMessage(res.message || 'Could not save Stock Out.'); return false; }
            return res;
        }
    });
    if (isConfirmed && value) {
        gfToast(value.message || 'Stock Out saved');
        await refreshSummaryCards();
        switchGfTab(activeGfTab);
    }
}

async function deleteEntry(id) {
    const c = await Swal.fire({
        icon: 'warning', title: 'Delete this entry?', text: 'It will be moved to Trash.',
        showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete'
    });
    if (!c.isConfirmed) return;
    const res = await gfPost('delete', { id });
    if (!res.success) { Swal.fire('Cannot Delete', res.message || 'Delete failed.', 'error'); return; }
    gfToast('Entry deleted');
    await refreshSummaryCards();
    loadRegister();
}

document.addEventListener('DOMContentLoaded', async () => {
    const res = await gfGet('meta');
    if (!res.success) { Swal.fire('Error', res.message || 'Failed to load metadata.', 'error'); return; }
    gfMeta = res;

    if (gfMeta.can?.add) document.getElementById('gfActionBtns').style.display = 'flex';
    const today = gfMeta.today;
    const monthStart = today.slice(0, 7) + '-01';
    document.getElementById('st_as_on').value = today;
    document.getElementById('rg_from').value = monthStart;
    document.getElementById('rg_to').value = today;
    document.getElementById('rp_from').value = monthStart;
    document.getElementById('rp_to').value = today;

    document.getElementById('gfCampaignDatalist').innerHTML = (gfMeta.campaigns || []).map(c => `<option value="${gfEsc(c)}">`).join('');
    ['st_size', 'rg_size', 'rp_size'].forEach(id => {
        const sel = document.getElementById(id);
        (gfMeta.sizes || []).forEach(s => { const o = document.createElement('option'); o.value = s; o.textContent = s; sel.appendChild(o); });
    });
    ['rg_user', 'rp_user'].forEach(id => {
        const sel = document.getElementById(id);
        (gfMeta.users || []).forEach(u => { const o = document.createElement('option'); o.value = u.id; o.textContent = u.name; sel.appendChild(o); });
    });
    ['rg_reason', 'rp_reason'].forEach(id => {
        const sel = document.getElementById(id);
        (gfMeta.reasons || []).forEach(r => { const o = document.createElement('option'); o.value = r.key; o.textContent = r.label; sel.appendChild(o); });
    });

    await refreshSummaryCards();
    loadStock();
});
</script>
<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
