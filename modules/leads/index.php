<?php
$activePage = 'leads';
$pageTitle = 'Leads';
include_once __DIR__ . '/../../includes/header.php';

if (!canView('leads') && !in_array($_SESSION['user_role'] ?? '', ['admin', 'manager'])) {
    // header.php has already printed the page top, so redirect from the browser
    echo '<script>window.location.href = ' . json_encode(BASE_URL . 'dashboard.php') . ';</script>';
    exit;
}
?>
<style>
.leads-stage-tabs { display: flex; gap: 0.45rem; flex-wrap: wrap; margin-bottom: 0.85rem; }
.leads-stage-tab {
    display: inline-flex; align-items: center; gap: 6px; padding: 0.45rem 0.85rem; border-radius: 999px;
    border: 1px solid #e2e8f0; background: #fff; color: #475569; font-size: 0.8rem; font-weight: 700;
    cursor: pointer; transition: all 0.15s;
}
.leads-stage-tab:hover { border-color: #cbd5e1; background: #f8fafc; }
.leads-stage-tab.active { background: #0f172a; color: #fff; border-color: #0f172a; }
.leads-stage-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
.leads-chip-row { display: flex; gap: 0.45rem; flex-wrap: wrap; margin-bottom: 1rem; }
.leads-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 0.32rem 0.75rem; border-radius: 8px;
    border: 1px solid #e2e8f0; background: #f8fafc; color: #475569; font-size: 0.76rem; font-weight: 700; cursor: pointer;
}
.leads-chip.active { background: #0d9488; color: #fff; border-color: #0d9488; }
.leads-chip.chip-overdue { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
.leads-chip.chip-overdue.active { background: #dc2626; color: #fff; border-color: #dc2626; }
.leads-filters {
    display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: flex-end; background: #f8fafc;
    border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.9rem 1rem; margin-bottom: 1rem;
}
.leads-filters .f-col { display: flex; flex-direction: column; gap: 3px; }
.leads-filters label { font-size: 0.7rem; font-weight: 800; color: #64748b; text-transform: uppercase; }
.leads-filters input, .leads-filters select {
    padding: 0.48rem 0.7rem; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.84rem;
    background: #fff; font-family: inherit; color: #1e293b;
}
.leads-table tbody tr { cursor: pointer; transition: background 0.12s; }
.leads-table tbody tr:hover { background: #f8fafc; }
.leads-bulk-bar {
    display: none; position: fixed; bottom: 22px; left: 50%; transform: translateX(-50%);
    background: #0f172a; color: #fff; padding: 0.65rem 1.2rem; border-radius: 999px;
    box-shadow: 0 10px 25px rgba(0,0,0,0.3); z-index: 1500; align-items: center; gap: 0.65rem; flex-wrap: wrap;
}
.leads-bulk-bar button {
    border: none; padding: 0.4rem 0.85rem; border-radius: 999px; font-size: 0.78rem; font-weight: 700; cursor: pointer;
}
@media (max-width: 768px) {
    .leads-table thead { display: none; }
    .leads-table tbody tr {
        display: block; border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 0.75rem; padding: 0.5rem 0.75rem; background: #fff;
    }
    .leads-table tbody td {
        display: flex; justify-content: space-between; align-items: center; padding: 0.3rem 0 !important; border: none !important;
        font-size: 0.82rem;
    }
    .leads-table tbody td::before {
        content: attr(data-label); font-weight: 700; color: #64748b; font-size: 0.72rem; text-transform: uppercase; margin-right: 0.5rem;
    }
}
</style>

<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.75rem;">
        <div>
            <h2 style="font-size: 1.3rem; margin: 0;"><i class="fas fa-user-tie" style="color: #0d9488;"></i> Leads <span id="leadsTotalLabel" style="font-size: 0.85rem; color: #64748b; font-weight: 600;"></span></h2>
        </div>
        <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
            <button type="button" id="btnExportLeads" onclick="exportLeadsCsv()" class="btn" style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 0.55rem 1rem; border-radius: 8px; font-weight: 700; font-size: 0.84rem; cursor: pointer;">
                <i class="fas fa-file-csv"></i> Export CSV
            </button>
            <button type="button" id="btnAddLead" onclick="addNewLead()" class="btn btn-primary" style="display: none; background: #0d9488; border-color: #0d9488; padding: 0.55rem 1.1rem; border-radius: 8px; font-weight: 700; font-size: 0.84rem;">
                <i class="fas fa-plus"></i> Add Lead
            </button>
        </div>
    </div>

    <div id="stageTabs" class="leads-stage-tabs"></div>
    <div id="chipRow" class="leads-chip-row"></div>

    <div class="leads-filters">
        <div class="f-col" style="flex: 1.5; min-width: 210px;">
            <label>Search</label>
            <input type="text" id="f_q" placeholder="Name, company, phone, email, code, city...">
        </div>
        <div class="f-col" style="min-width: 140px;">
            <label>Source</label>
            <select id="f_source"><option value="">All Sources</option></select>
        </div>
        <div class="f-col" style="min-width: 120px;">
            <label>Temperature</label>
            <select id="f_temperature">
                <option value="">All</option>
                <option value="hot">Hot</option>
                <option value="warm">Warm</option>
                <option value="cold">Cold</option>
            </select>
        </div>
        <div class="f-col" id="f_assigned_wrap" style="min-width: 150px; display: none;">
            <label>Assigned To</label>
            <select id="f_assigned_to"><option value="">All Users</option><option value="none">Unassigned</option></select>
        </div>
        <div class="f-col">
            <label>From</label>
            <input type="date" id="f_from">
        </div>
        <div class="f-col">
            <label>To</label>
            <input type="date" id="f_to">
        </div>
        <div class="f-col" style="min-width: 140px;">
            <label>Sort</label>
            <select id="f_sort">
                <option value="recent">Most Recent</option>
                <option value="next_followup">Next Follow-up</option>
                <option value="score">Score (High-Low)</option>
                <option value="updated">Recently Updated</option>
            </select>
        </div>
        <div class="f-col">
            <button type="button" onclick="resetLeadFilters()" class="btn" style="background: #fff; border: 1px solid #cbd5e1; color: #475569; padding: 0.48rem 0.9rem; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer;">Reset</button>
        </div>
    </div>

    <div style="overflow-x: auto;">
        <table class="table leads-table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                    <th style="width: 34px; text-align: center;"><input type="checkbox" id="selectAllLeads" onchange="toggleAllLeads(this.checked)"></th>
                    <th>Lead</th>
                    <th>Phone</th>
                    <th>Source</th>
                    <th>Stage</th>
                    <th>Temp</th>
                    <th>Score</th>
                    <th>Assigned To</th>
                    <th>Next Follow-up</th>
                    <th>Created</th>
                </tr>
            </thead>
            <tbody id="leadsTableBody">
                <tr><td colspan="10" style="text-align: center; padding: 2rem; color: #64748b;">Loading leads...</td></tr>
            </tbody>
        </table>
    </div>
    <div id="leadsPagination" style="display: flex; justify-content: flex-end; gap: 0.4rem; margin-top: 1rem; flex-wrap: wrap;"></div>
</div>

<div id="leadsBulkBar" class="leads-bulk-bar">
    <span style="font-weight: 800; font-size: 0.82rem;"><span id="bulkLeadsCount">0</span> selected</span>
    <button type="button" id="bulkAssignBtn" onclick="bulkAssign()" style="display: none; background: #0d9488; color: #fff;">Assign to…</button>
    <button type="button" onclick="bulkStage()" style="background: #3b82f6; color: #fff;">Change Stage</button>
    <button type="button" id="bulkSpamBtn" onclick="bulkSpam(1)" style="background: #f59e0b; color: #fff;">Mark Spam</button>
    <button type="button" id="bulkUnspamBtn" onclick="bulkSpam(0)" style="display: none; background: #10b981; color: #fff;">Not Spam</button>
    <button type="button" id="bulkDeleteBtn" onclick="bulkDelete()" style="display: none; background: #ef4444; color: #fff;">Delete</button>
</div>

<script src="<?php echo BASE_URL; ?>assets/js/leads.js?v=<?php echo @filemtime(__DIR__ . '/../../assets/js/leads.js'); ?>"></script>
<script>
let leadsMeta = null;
let currentState = {
    stage: 'all',
    chip: '',
    q: '',
    source: '',
    temperature: '',
    assigned_to: '',
    from: '',
    to: '',
    sort: 'recent',
    page: 1,
    per_page: 25
};
let searchTimer = null;

function readStateFromUrl() {
    const p = new URLSearchParams(window.location.search);
    currentState.stage = p.get('stage') || 'all';
    currentState.chip = p.get('chip') || '';
    currentState.q = p.get('q') || '';
    currentState.source = p.get('source') || '';
    currentState.temperature = p.get('temperature') || '';
    currentState.assigned_to = p.get('assigned_to') || '';
    currentState.from = p.get('from') || '';
    currentState.to = p.get('to') || '';
    currentState.sort = p.get('sort') || 'recent';
    currentState.page = Math.max(1, parseInt(p.get('page') || '1', 10) || 1);
}

function syncUrlFromState() {
    const p = new URLSearchParams();
    if (currentState.stage && currentState.stage !== 'all') p.set('stage', currentState.stage);
    if (currentState.chip) p.set('chip', currentState.chip);
    if (currentState.q) p.set('q', currentState.q);
    if (currentState.source) p.set('source', currentState.source);
    if (currentState.temperature) p.set('temperature', currentState.temperature);
    if (currentState.assigned_to) p.set('assigned_to', currentState.assigned_to);
    if (currentState.from) p.set('from', currentState.from);
    if (currentState.to) p.set('to', currentState.to);
    if (currentState.sort && currentState.sort !== 'recent') p.set('sort', currentState.sort);
    if (currentState.page > 1) p.set('page', String(currentState.page));
    const qs = p.toString();
    history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
}

function syncInputsFromState() {
    document.getElementById('f_q').value = currentState.q;
    document.getElementById('f_source').value = currentState.source;
    document.getElementById('f_temperature').value = currentState.temperature;
    const ass = document.getElementById('f_assigned_to');
    if (ass) ass.value = currentState.assigned_to;
    document.getElementById('f_from').value = currentState.from;
    document.getElementById('f_to').value = currentState.to;
    document.getElementById('f_sort').value = currentState.sort;
}

function renderStageTabs(stageCounts) {
    const container = document.getElementById('stageTabs');
    const esc = LeadsApp.esc;
    const counts = stageCounts || {};
    let html = `<button type="button" class="leads-stage-tab ${currentState.stage === 'all' ? 'active' : ''}" onclick="setStage('all')">All <span>(${counts.all || 0})</span></button>`;
    (leadsMeta.stages || []).forEach(s => {
        const active = currentState.stage === s.key ? 'active' : '';
        html += `<button type="button" class="leads-stage-tab ${active}" onclick="setStage('${esc(s.key)}')">
            <span class="leads-stage-dot" style="background:${esc(s.color)};"></span>
            ${esc(s.label)} <span>(${counts[s.key] || 0})</span>
        </button>`;
    });
    container.innerHTML = html;
}

function renderChips(chipCounts) {
    const cc = chipCounts || {};
    const defs = [
        { key: 'hot', label: 'Hot' },
        { key: 'today', label: 'Follow-up Today' },
        { key: 'overdue', label: 'Overdue', cls: 'chip-overdue' },
        { key: 'upcoming', label: 'Upcoming' },
    ];
    if (leadsMeta.can?.see_all) defs.push({ key: 'unassigned', label: 'Unassigned' });
    defs.push({ key: 'mine', label: 'My Leads' });
    defs.push({ key: 'spam', label: 'Spam' });

    document.getElementById('chipRow').innerHTML = defs.map(d => {
        const active = currentState.chip === d.key ? 'active' : '';
        return `<button type="button" class="leads-chip ${d.cls || ''} ${active}" onclick="toggleChip('${d.key}')">${d.label} (${cc[d.key] || 0})</button>`;
    }).join('');
}

function renderRows(rows) {
    const tbody = document.getElementById('leadsTableBody');
    const esc = LeadsApp.esc;
    if (!rows || rows.length === 0) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:2rem;color:#64748b;">No leads found for the current filters.</td></tr>';
        updateBulkBar();
        return;
    }

    tbody.innerHTML = rows.map(r => {
        const phoneDigits = (r.phone_digits || '').replace(/\D/g, '');
        const waNum = phoneDigits.length === 10 ? '91' + phoneDigits : phoneDigits;
        const phoneHtml = r.phone
            ? `<a href="tel:${esc(r.phone)}" onclick="event.stopPropagation();" style="color:#0f172a;font-weight:700;text-decoration:none;">${esc(r.phone)}</a>` +
              (waNum ? ` <a href="https://wa.me/${esc(waNum)}" target="_blank" onclick="event.stopPropagation();" title="WhatsApp" style="color:#16a34a;margin-left:4px;"><i class="fab fa-whatsapp"></i></a>` : '')
            : '<span style="color:#94a3b8;">-</span>';
        const fuHtml = r.next_followup_at
            ? `<span style="font-weight:700;color:${r.next_followup_overdue ? '#dc2626' : '#334155'};">${esc(LeadsApp.formatDateTime(r.next_followup_at))}</span>`
            : '<span style="color:#94a3b8;">-</span>';
        const dotColor = LeadsApp.tempDot(r.temperature);

        return `
            <tr onclick="window.location.href='view.php?id=${parseInt(r.id, 10)}'">
                <td data-label="Select" style="text-align:center;" onclick="event.stopPropagation();">
                    <input type="checkbox" class="lead-chk" value="${parseInt(r.id, 10)}" onchange="updateBulkBar()">
                </td>
                <td data-label="Lead">
                    <div style="font-weight:800;color:#0f172a;">${esc(r.name)}</div>
                    <div style="font-size:0.74rem;color:#64748b;">${esc(r.lead_code)}${r.company ? ' · ' + esc(r.company) : ''}</div>
                </td>
                <td data-label="Phone">${phoneHtml}</td>
                <td data-label="Source">${esc(r.source_label || r.source || '-')}</td>
                <td data-label="Stage">
                    <span style="background:${esc(r.stage_color || '#64748b')}20;color:${esc(r.stage_color || '#475569')};padding:2px 8px;border-radius:999px;font-size:0.74rem;font-weight:800;">
                        ${esc(r.stage_label || r.stage)}
                    </span>
                </td>
                <td data-label="Temp">
                    <span style="display:inline-flex;align-items:center;gap:5px;font-weight:700;font-size:0.78rem;">
                        <span style="width:9px;height:9px;border-radius:50%;background:${dotColor};display:inline-block;"></span>
                        ${esc(r.temperature_label || r.temperature)}
                    </span>
                </td>
                <td data-label="Score"><strong>${parseInt(r.score || 0, 10)}</strong></td>
                <td data-label="Assigned">${esc(r.assigned_name || 'Unassigned')}</td>
                <td data-label="Next Follow-up">${fuHtml}</td>
                <td data-label="Created" style="font-size:0.78rem;color:#64748b;">${esc(LeadsApp.timeAgo(r.created_at))}</td>
            </tr>
        `;
    }).join('');
    document.getElementById('selectAllLeads').checked = false;
    updateBulkBar();
}

function renderPagination(total, page, perPage) {
    const pages = Math.max(1, Math.ceil((total || 0) / (perPage || 25)));
    const el = document.getElementById('leadsPagination');
    if (pages <= 1) { el.innerHTML = ''; return; }
    let html = '';
    for (let p = 1; p <= pages; p++) {
        if (p === 1 || p === pages || Math.abs(p - page) <= 2) {
            const active = p === page ? 'background:#0f172a;color:#fff;border-color:#0f172a;' : 'background:#fff;color:#334155;border-color:#cbd5e1;';
            html += `<button type="button" onclick="goPage(${p})" style="padding:0.35rem 0.7rem;border:1px solid;border-radius:6px;font-weight:700;font-size:0.8rem;cursor:pointer;${active}">${p}</button>`;
        } else if (Math.abs(p - page) === 3) {
            html += `<span style="padding:0.35rem;color:#94a3b8;">…</span>`;
        }
    }
    el.innerHTML = html;
}

async function fetchLeads() {
    syncUrlFromState();
    const res = await LeadsApp.apiGet('list', {
        stage: currentState.stage === 'all' ? '' : currentState.stage,
        chip: currentState.chip,
        q: currentState.q,
        source: currentState.source,
        temperature: currentState.temperature,
        assigned_to: currentState.assigned_to,
        from: currentState.from,
        to: currentState.to,
        sort: currentState.sort,
        page: currentState.page,
        per_page: currentState.per_page
    });
    if (!res.success) {
        Swal.fire('Error', res.message || 'Could not load leads.', 'error');
        return;
    }
    document.getElementById('leadsTotalLabel').textContent = `(${res.total || 0} found)`;
    renderStageTabs(res.stage_counts);
    renderChips(res.chip_counts);
    renderRows(res.rows);
    renderPagination(res.total, res.page, res.per_page);

    const isSpamView = currentState.chip === 'spam';
    document.getElementById('bulkSpamBtn').style.display = isSpamView ? 'none' : 'inline-block';
    document.getElementById('bulkUnspamBtn').style.display = isSpamView ? 'inline-block' : 'none';
}

function setStage(stage) { currentState.stage = stage; currentState.page = 1; fetchLeads(); }
function toggleChip(chip) { currentState.chip = (currentState.chip === chip) ? '' : chip; currentState.page = 1; fetchLeads(); }
function goPage(p) { currentState.page = p; fetchLeads(); }

function resetLeadFilters() {
    currentState = { stage: 'all', chip: '', q: '', source: '', temperature: '', assigned_to: '', from: '', to: '', sort: 'recent', page: 1, per_page: 25 };
    syncInputsFromState();
    fetchLeads();
}

function exportLeadsCsv() {
    const qs = new URLSearchParams({ action: 'export' });
    if (currentState.stage && currentState.stage !== 'all') qs.set('stage', currentState.stage);
    ['chip', 'q', 'source', 'temperature', 'assigned_to', 'from', 'to', 'sort'].forEach(k => {
        if (currentState[k]) qs.set(k, currentState[k]);
    });
    window.location = LeadsApp.baseUrl() + 'ajax/leads.php?' + qs.toString();
}

function toggleAllLeads(checked) {
    document.querySelectorAll('.lead-chk').forEach(c => { c.checked = checked; });
    updateBulkBar();
}

function getSelectedLeadIds() {
    return Array.from(document.querySelectorAll('.lead-chk:checked')).map(c => c.value);
}

function updateBulkBar() {
    const ids = getSelectedLeadIds();
    const bar = document.getElementById('leadsBulkBar');
    document.getElementById('bulkLeadsCount').textContent = ids.length;
    bar.style.display = ids.length > 0 ? 'flex' : 'none';
}

async function addNewLead() {
    await LeadsApp.openLeadModal(leadsMeta, null, () => fetchLeads());
}

async function bulkAssign() {
    const ids = getSelectedLeadIds();
    if (!ids.length) return;
    const opts = { '': 'Unassigned' };
    (leadsMeta.users || []).forEach(u => { opts[String(u.id)] = `${u.name} (${u.role})`; });
    const { isConfirmed, value } = await Swal.fire({
        title: `Assign ${ids.length} lead(s) to:`,
        input: 'select',
        inputOptions: opts,
        showCancelButton: true,
        confirmButtonColor: '#0d9488'
    });
    if (!isConfirmed) return;
    const res = await LeadsApp.apiPost('assign', { ids: ids.join(','), user_id: value });
    if (!res.success) { Swal.fire('Error', res.message || 'Assign failed.', 'error'); return; }
    LeadsApp.toast('Assigned ' + (res.updated || ids.length) + ' lead(s)');
    fetchLeads();
}

async function bulkStage() {
    const ids = getSelectedLeadIds();
    if (!ids.length) return;
    const opts = {};
    (leadsMeta.stages || []).forEach(s => { if (s.key !== 'lost') opts[s.key] = s.label; });
    const { isConfirmed, value } = await Swal.fire({
        title: `Change stage for ${ids.length} lead(s):`,
        input: 'select',
        inputOptions: opts,
        showCancelButton: true,
        confirmButtonColor: '#3b82f6'
    });
    if (!isConfirmed) return;
    for (const id of ids) {
        await LeadsApp.apiPost('stage', { id, stage: value, remark: 'Bulk stage update' });
    }
    LeadsApp.toast('Stage updated');
    fetchLeads();
}

async function bulkSpam(isSpam) {
    const ids = getSelectedLeadIds();
    if (!ids.length) return;
    const res = await LeadsApp.apiPost('spam', { ids: ids.join(','), is_spam: isSpam ? 1 : 0 });
    if (!res.success) { Swal.fire('Error', res.message || 'Action failed.', 'error'); return; }
    LeadsApp.toast(isSpam ? 'Marked as Spam' : 'Removed from Spam');
    fetchLeads();
}

async function bulkDelete() {
    const ids = getSelectedLeadIds();
    if (!ids.length) return;
    const c = await Swal.fire({
        icon: 'warning',
        title: `Delete ${ids.length} lead(s)?`,
        text: 'This action cannot be undone.',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        confirmButtonText: 'Yes, delete'
    });
    if (!c.isConfirmed) return;
    const res = await LeadsApp.apiPost('delete', { ids: ids.join(',') });
    if (!res.success) { Swal.fire('Error', res.message || 'Delete failed.', 'error'); return; }
    LeadsApp.toast('Deleted');
    fetchLeads();
}

document.addEventListener('DOMContentLoaded', async () => {
    readStateFromUrl();
    try {
        leadsMeta = await LeadsApp.loadMeta();
    } catch (e) {
        Swal.fire('Error', e.message, 'error');
        return;
    }

    if (leadsMeta.can?.add) document.getElementById('btnAddLead').style.display = 'inline-flex';
    if (leadsMeta.can?.assign) document.getElementById('bulkAssignBtn').style.display = 'inline-block';
    if (leadsMeta.can?.delete) document.getElementById('bulkDeleteBtn').style.display = 'inline-block';
    if (leadsMeta.can?.see_all) {
        document.getElementById('f_assigned_wrap').style.display = 'flex';
        const assSel = document.getElementById('f_assigned_to');
        (leadsMeta.users || []).forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = `${u.name} (${u.role})`;
            assSel.appendChild(opt);
        });
    }
    const srcSel = document.getElementById('f_source');
    (leadsMeta.sources || []).forEach(s => {
        const opt = document.createElement('option');
        opt.value = s.key;
        opt.textContent = s.label;
        srcSel.appendChild(opt);
    });

    syncInputsFromState();

    document.getElementById('f_q').addEventListener('input', e => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            currentState.q = e.target.value.trim();
            currentState.page = 1;
            fetchLeads();
        }, 300);
    });
    ['f_source', 'f_temperature', 'f_assigned_to', 'f_from', 'f_to', 'f_sort'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('change', () => {
            currentState[id.replace('f_', '')] = el.value;
            currentState.page = 1;
            fetchLeads();
        });
    });

    fetchLeads();
});
</script>
<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
