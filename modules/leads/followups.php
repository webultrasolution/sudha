<?php
$activePage = 'lead_followups';
$pageTitle = 'Lead Follow-ups';
include_once __DIR__ . '/../../includes/header.php';

if (!canView('leads') && !in_array($_SESSION['user_role'] ?? '', ['admin', 'manager'])) {
    echo '<script>window.location.href = ' . json_encode(BASE_URL . 'dashboard.php') . ';</script>';
    exit;
}
?>
<style>
.fu-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1rem; }
.fu-tab {
    display: inline-flex; align-items: center; gap: 6px; padding: 0.45rem 0.9rem; border-radius: 999px;
    border: 1px solid #e2e8f0; background: #fff; color: #475569; font-size: 0.82rem; font-weight: 700; cursor: pointer;
}
.fu-tab.active { background: #0f172a; color: #fff; border-color: #0f172a; }
.fu-tab.fu-overdue { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
.fu-tab.fu-overdue.active { background: #dc2626; color: #fff; border-color: #dc2626; }
.fu-filters {
    display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: flex-end; background: #f8fafc;
    border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.85rem 1rem; margin-bottom: 1rem;
}
.fu-filters .f-col { display: flex; flex-direction: column; gap: 3px; }
.fu-filters label { font-size: 0.7rem; font-weight: 800; color: #64748b; text-transform: uppercase; }
.fu-filters input, .fu-filters select {
    padding: 0.48rem 0.7rem; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.84rem; background: #fff; font-family: inherit;
}
</style>

<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.75rem;">
        <h2 style="font-size: 1.3rem; margin: 0;"><i class="fas fa-bell" style="color: #0d9488;"></i> Lead Follow-ups <span id="fuTotalLabel" style="font-size: 0.85rem; color: #64748b; font-weight: 600;"></span></h2>
        <a href="index.php" class="btn" style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 0.5rem 0.95rem; border-radius: 8px; font-weight: 700; font-size: 0.82rem; text-decoration: none;">
            <i class="fas fa-user-tie"></i> All Leads
        </a>
    </div>

    <div id="fuTabs" class="fu-tabs"></div>

    <div class="fu-filters">
        <div class="f-col" style="flex: 1.4; min-width: 200px;">
            <label>Search</label>
            <input type="text" id="fu_q" placeholder="Lead name, code, company, phone...">
        </div>
        <div class="f-col" id="fu_assigned_wrap" style="min-width: 160px; display: none;">
            <label>Assigned To</label>
            <select id="fu_assigned_to">
                <option value="">Everyone</option>
                <option value="mine">Mine</option>
            </select>
        </div>
        <div class="f-col" style="min-width: 140px;">
            <label>Type</label>
            <select id="fu_type"><option value="">All Types</option></select>
        </div>
        <div class="f-col">
            <button type="button" onclick="resetFuFilters()" class="btn" style="background: #fff; border: 1px solid #cbd5e1; color: #475569; padding: 0.48rem 0.9rem; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer;">Reset</button>
        </div>
    </div>

    <div style="overflow-x: auto; -webkit-overflow-scrolling: touch;">
        <table class="table" style="width: 100%; min-width: 820px; border-collapse: collapse;">
            <thead>
                <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                    <th>Due Time</th>
                    <th>Lead</th>
                    <th>Company</th>
                    <th>Phone</th>
                    <th>Type</th>
                    <th>Remark</th>
                    <th>Assigned To</th>
                    <th style="text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody id="fuTableBody">
                <tr><td colspan="8" style="text-align: center; padding: 2rem; color: #64748b;">Loading follow-ups...</td></tr>
            </tbody>
        </table>
    </div>
    <div id="fuPagination" style="display: flex; justify-content: flex-end; gap: 0.4rem; margin-top: 1rem; flex-wrap: wrap;"></div>
</div>

<script src="<?php echo BASE_URL; ?>assets/js/leads.js?v=<?php echo @filemtime(__DIR__ . '/../../assets/js/leads.js'); ?>"></script>
<script>
let leadsMeta = null;
let fuState = { scope: 'today', assigned_to: '', type: '', q: '', page: 1, per_page: 30 };
let fuTimer = null;

function readFuUrl() {
    const p = new URLSearchParams(window.location.search);
    fuState.scope = p.get('scope') || 'today';
    fuState.assigned_to = p.get('assigned_to') || '';
    fuState.type = p.get('type') || '';
    fuState.q = p.get('q') || '';
    fuState.page = Math.max(1, parseInt(p.get('page') || '1', 10) || 1);
}

function syncFuUrl() {
    const p = new URLSearchParams();
    if (fuState.scope && fuState.scope !== 'today') p.set('scope', fuState.scope);
    if (fuState.assigned_to) p.set('assigned_to', fuState.assigned_to);
    if (fuState.type) p.set('type', fuState.type);
    if (fuState.q) p.set('q', fuState.q);
    if (fuState.page > 1) p.set('page', String(fuState.page));
    const qs = p.toString();
    history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
}

function renderFuTabs(counts) {
    const c = counts || {};
    const defs = [
        { key: 'today', label: 'Today' },
        { key: 'overdue', label: 'Overdue', cls: 'fu-overdue' },
        { key: 'upcoming', label: 'Upcoming' },
        { key: 'done', label: 'Done' }
    ];
    document.getElementById('fuTabs').innerHTML = defs.map(d => `
        <button type="button" class="fu-tab ${d.cls || ''} ${fuState.scope === d.key ? 'active' : ''}" onclick="setFuScope('${d.key}')">
            ${d.label} <span>(${c[d.key] || 0})</span>
        </button>
    `).join('');
}

function renderFuRows(rows) {
    const esc = LeadsApp.esc;
    const tbody = document.getElementById('fuTableBody');
    if (!rows || !rows.length) {
        tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;padding:2rem;color:#64748b;">No follow-ups found.</td></tr>';
        return;
    }
    const canEdit = !!leadsMeta.can?.edit;
    tbody.innerHTML = rows.map(r => {
        const digits = (r.phone_digits || '').replace(/\D/g, '');
        const waNum = digits.length === 10 ? '91' + digits : digits;
        const phoneHtml = r.phone
            ? `<a href="tel:${esc(r.phone)}" style="color:#0f172a;font-weight:700;text-decoration:none;">${esc(r.phone)}</a>` +
              (waNum ? ` <a href="https://wa.me/${esc(waNum)}" target="_blank" style="color:#16a34a;margin-left:4px;"><i class="fab fa-whatsapp"></i></a>` : '')
            : '-';
        const dueCol = r.is_overdue && r.status === 'pending' ? '#dc2626' : '#0f172a';
        const actions = (r.status === 'pending' && canEdit)
            ? `<button type="button" onclick="markFuDone(${parseInt(r.id, 10)})" style="background:#10b981;color:#fff;border:none;padding:4px 9px;border-radius:6px;font-size:0.75rem;font-weight:700;cursor:pointer;margin-right:4px;">Done</button>
               <button type="button" onclick="markFuCancel(${parseInt(r.id, 10)})" style="background:#fff;color:#475569;border:1px solid #cbd5e1;padding:4px 9px;border-radius:6px;font-size:0.75rem;font-weight:700;cursor:pointer;">Cancel</button>`
            : `<span style="font-size:0.74rem;color:#64748b;font-weight:700;">${esc(r.outcome_label || r.status)}</span>`;
        return `
            <tr>
                <td style="white-space:nowrap;font-weight:700;color:${dueCol};">${esc(LeadsApp.formatDateTime(r.due_at))}</td>
                <td>
                    <a href="view.php?id=${parseInt(r.lead_id, 10)}" style="font-weight:800;color:#0f172a;text-decoration:none;">${esc(r.lead_name)}</a>
                    <div style="font-size:0.73rem;color:#64748b;">${esc(r.lead_code)}</div>
                </td>
                <td>${esc(r.company || '-')}</td>
                <td style="white-space:nowrap;">${phoneHtml}</td>
                <td><span style="background:#eff6ff;color:#1d4ed8;padding:2px 7px;border-radius:6px;font-size:0.74rem;font-weight:700;">${esc(r.type_label || r.type)}</span></td>
                <td style="max-width:220px;font-size:0.8rem;color:#334155;">${esc(r.remark || '-')}</td>
                <td>${esc(r.assigned_name || 'Unassigned')}</td>
                <td style="text-align:right;white-space:nowrap;">${actions}</td>
            </tr>
        `;
    }).join('');
}

function renderFuPagination(total, page, perPage) {
    const pages = Math.max(1, Math.ceil((total || 0) / (perPage || 30)));
    const el = document.getElementById('fuPagination');
    if (pages <= 1) { el.innerHTML = ''; return; }
    let html = '';
    for (let p = 1; p <= pages; p++) {
        if (p === 1 || p === pages || Math.abs(p - page) <= 2) {
            const active = p === page ? 'background:#0f172a;color:#fff;border-color:#0f172a;' : 'background:#fff;color:#334155;border-color:#cbd5e1;';
            html += `<button type="button" onclick="goFuPage(${p})" style="padding:0.35rem 0.7rem;border:1px solid;border-radius:6px;font-weight:700;font-size:0.8rem;cursor:pointer;${active}">${p}</button>`;
        }
    }
    el.innerHTML = html;
}

async function fetchFollowups() {
    syncFuUrl();
    const res = await LeadsApp.apiGet('followups', fuState);
    if (!res.success) { Swal.fire('Error', res.message || 'Could not load follow-ups.', 'error'); return; }
    document.getElementById('fuTotalLabel').textContent = `(${res.total || 0})`;
    renderFuTabs(res.counts);
    renderFuRows(res.rows);
    renderFuPagination(res.total, res.page, res.per_page);
}

function setFuScope(s) { fuState.scope = s; fuState.page = 1; fetchFollowups(); }
function goFuPage(p) { fuState.page = p; fetchFollowups(); }
function resetFuFilters() {
    fuState = { scope: 'today', assigned_to: '', type: '', q: '', page: 1, per_page: 30 };
    document.getElementById('fu_q').value = '';
    document.getElementById('fu_type').value = '';
    const a = document.getElementById('fu_assigned_to');
    if (a) a.value = '';
    fetchFollowups();
}
function markFuDone(fid) { LeadsApp.openFollowupDoneModal(leadsMeta, fid, fetchFollowups); }
async function markFuCancel(fid) {
    const res = await LeadsApp.apiPost('followup_cancel', { followup_id: fid, remark: 'Cancelled' });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not cancel.', 'error'); return; }
    LeadsApp.toast('Follow-up cancelled');
    fetchFollowups();
}

document.addEventListener('DOMContentLoaded', async () => {
    readFuUrl();
    try { leadsMeta = await LeadsApp.loadMeta(); } catch (e) { Swal.fire('Error', e.message, 'error'); return; }

    if (leadsMeta.can?.see_all) {
        document.getElementById('fu_assigned_wrap').style.display = 'flex';
        const ass = document.getElementById('fu_assigned_to');
        (leadsMeta.users || []).forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = `${u.name} (${u.role})`;
            ass.appendChild(opt);
        });
        ass.value = fuState.assigned_to;
        ass.addEventListener('change', () => { fuState.assigned_to = ass.value; fuState.page = 1; fetchFollowups(); });
    }
    const typeSel = document.getElementById('fu_type');
    (leadsMeta.followup_types || []).forEach(t => {
        const opt = document.createElement('option');
        opt.value = t.key;
        opt.textContent = t.label;
        typeSel.appendChild(opt);
    });
    typeSel.value = fuState.type;
    typeSel.addEventListener('change', () => { fuState.type = typeSel.value; fuState.page = 1; fetchFollowups(); });

    const qInp = document.getElementById('fu_q');
    qInp.value = fuState.q;
    qInp.addEventListener('input', () => {
        clearTimeout(fuTimer);
        fuTimer = setTimeout(() => { fuState.q = qInp.value.trim(); fuState.page = 1; fetchFollowups(); }, 300);
    });

    fetchFollowups();
});
</script>
<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
