<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';

requirePermission('financials', 'view');

$activePage = 'gst_reconciliation';
$pageTitle = 'GST Reconciliation (GSTR-2B vs Purchase Register)';
include_once __DIR__ . '/../../includes/header.php';
?>
<style>
.gr-wrap { padding: 16px; max-width: 1400px; margin: 0 auto; }
.gr-head { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
.gr-head h2 { margin: 0; font-size: 1.3rem; font-weight: 800; color: #0f172a; }
.gr-head p { margin: 4px 0 0; font-size: .8rem; color: #64748b; }
.gr-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; margin-bottom: 14px; }
.gr-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.gr-bar input, .gr-bar select, .gr-upload input, .gr-upload select {
    padding: .45rem .65rem; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; font-size: .82rem; background: #f8fafc;
}
.gr-btn { border: none; border-radius: 8px; padding: .48rem .85rem; font-weight: 700; font-size: .8rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
.gr-btn.primary { background: #0f766e; color: #fff; }
.gr-btn.ghost { background: #f1f5f9; color: #334155; }
.gr-btn.green { background: #16a34a; color: #fff; }
.gr-btn.blue { background: #2563eb; color: #fff; }
.gr-btn.sm { padding: .32rem .6rem; font-size: .74rem; }
.gr-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 10px; margin-bottom: 14px; }
.gr-stat { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px 14px; cursor: pointer; transition: border-color .15s, box-shadow .15s; text-align: left; }
.gr-stat:hover { border-color: #94a3b8; }
.gr-stat.active { border-color: #0f766e; box-shadow: 0 0 0 2px rgba(15, 118, 110, .15); }
.gr-stat .lbl { font-size: .68rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .04em; }
.gr-stat .val { font-size: 1.3rem; font-weight: 800; color: #0f172a; margin-top: 4px; }
.gr-stat .sub { font-size: .72rem; margin-top: 2px; font-weight: 700; }
.gr-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; align-items: center; }
.gr-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 9px; border-radius: 999px; font-size: .73rem; font-weight: 700; background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }
.gr-chip.ok { background: #ecfdf5; color: #065f46; border-color: #a7f3d0; }
.gr-chip.miss { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.gr-chip button { background: none; border: none; color: #dc2626; cursor: pointer; font-weight: 800; padding: 0 2px; font-size: .8rem; line-height: 1; }
.gr-tabs { display: flex; gap: 6px; margin-bottom: 12px; flex-wrap: wrap; }
.gr-table-wrap { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; overflow-x: auto; }
.gr-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
.gr-table th { text-align: left; font-size: .67rem; text-transform: uppercase; color: #64748b; font-weight: 800; padding: .65rem .6rem; border-bottom: 1px solid #e2e8f0; white-space: nowrap; background: #f8fafc; }
.gr-table td { padding: .6rem; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
.gr-table td.num, .gr-table th.num { text-align: right; white-space: nowrap; }
.gr-pill { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: .68rem; font-weight: 800; white-space: nowrap; }
.gr-pill.matched { background: #dcfce7; color: #166534; }
.gr-pill.value_mismatch { background: #fef3c7; color: #92400e; }
.gr-pill.probable { background: #e0e7ff; color: #3730a3; }
.gr-pill.not_filed { background: #fee2e2; color: #991b1b; }
.gr-pill.no_2b { background: #f1f5f9; color: #475569; }
.gr-pill.no_gstin { background: #ffedd5; color: #9a3412; }
.gr-pill.no_gst { background: #f1f5f9; color: #64748b; }
.gr-empty { text-align: center; padding: 2.2rem 1rem; color: #94a3b8; font-size: .85rem; }
.gr-need-box { border: 1px solid #fde68a; background: #fffbeb; color: #92400e; border-radius: 8px; padding: 8px 10px; font-size: .78rem; margin-top: 8px; display: none; }
</style>

<div class="gr-wrap">
    <div class="gr-head">
        <div>
            <h2>GST Reconciliation (GSTR-2B vs Purchase Register)</h2>
            <p>Download GSTR-2B from GST portal &gt; Returns &gt; GSTR-2B &gt; Download (JSON or Excel), upload it here every month.</p>
        </div>
        <div id="grFyBadge" style="font-size:.78rem;font-weight:700;color:#0f766e;background:#f0fdfa;border:1px solid #99f6e4;padding:5px 10px;border-radius:8px;"></div>
    </div>

    <!-- Filters -->
    <div class="gr-card">
        <div class="gr-bar">
            <select id="fEntity"><option value="">All Companies</option></select>
            <input type="date" id="fFrom" title="From Date">
            <span style="color:#94a3b8;font-size:.8rem">to</span>
            <input type="date" id="fTo" title="To Date">
            <button type="button" class="gr-btn ghost sm" onclick="quickPeriod('this_month')">This month</button>
            <button type="button" class="gr-btn ghost sm" onclick="quickPeriod('last_month')">Last month</button>
            <button type="button" class="gr-btn ghost sm" onclick="quickPeriod('this_fy')">This FY</button>
            <button type="button" class="gr-btn primary sm" onclick="loadReport()"><i class="fas fa-filter"></i> Apply</button>
            <a id="btnExportCsv" href="#" class="gr-btn ghost sm" style="margin-left:auto"><i class="fas fa-file-csv"></i> Export CSV</a>
        </div>
    </div>

    <!-- Upload GSTR-2B -->
    <div class="gr-card gr-upload" id="uploadCard" hidden>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
            <div style="font-size:.9rem;font-weight:800;color:#0f172a;"><i class="fas fa-cloud-upload-alt" style="color:#0f766e;"></i> Upload GSTR-2B (.zip, .json, .xlsx)</div>
            <span style="font-size:.74rem;color:#64748b;">Re-uploading a month replaces that month's previous 2B import cleanly.</span>
        </div>
        <div class="gr-bar">
            <input type="file" id="uFile" accept=".zip,.json,.xlsx" style="max-width:290px;">
            <select id="uGstin" title="Company GSTIN (auto-detected from file if present)">
                <option value="">Auto-detect company</option>
            </select>
            <input type="month" id="uMonth" title="Return period (auto-detected from file if present)">
            <button type="button" class="gr-btn primary" id="uBtn" onclick="upload2B()"><i class="fas fa-upload"></i> Upload GSTR-2B</button>
        </div>
        <div id="uNeedPrompt" class="gr-need-box"></div>
        <div id="uploadedMonthsWrap" style="margin-top:10px;"></div>
        <div id="missingMonthsWrap" style="margin-top:6px;"></div>
    </div>

    <!-- Summary Cards -->
    <div class="gr-cards" id="summaryCards">
        <button type="button" class="gr-stat" data-status="matched" onclick="filterByCard('matched')">
            <div class="lbl">Filed (Matched)</div>
            <div class="val" id="sMatched" style="color:#16a34a">0</div>
            <div class="sub" id="sMatchedGst" style="color:#15803d">₹0 GST</div>
        </button>
        <button type="button" class="gr-stat" data-status="not_filed" onclick="filterByCard('not_filed')">
            <div class="lbl">Not Filed by Vendor</div>
            <div class="val" id="sNotFiled" style="color:#dc2626">0</div>
            <div class="sub" id="sRiskGst" style="color:#dc2626">₹0 at risk</div>
        </button>
        <button type="button" class="gr-stat" data-status="value_mismatch" onclick="filterByCard('value_mismatch')">
            <div class="lbl">Value Differs</div>
            <div class="val" id="sMismatch" style="color:#d97706">0</div>
        </button>
        <button type="button" class="gr-stat" data-status="probable" onclick="filterByCard('probable')">
            <div class="lbl">Probably Filed</div>
            <div class="val" id="sProbable" style="color:#4f46e5">0</div>
        </button>
        <button type="button" class="gr-stat" data-status="no_2b" onclick="filterByCard('no_2b')">
            <div class="lbl">2B Not Uploaded</div>
            <div class="val" id="sNo2b" style="color:#475569">0</div>
        </button>
        <button type="button" class="gr-stat" data-status="no_gstin" onclick="filterByCard('no_gstin')">
            <div class="lbl">Vendor GSTIN Missing</div>
            <div class="val" id="sNoGstin" style="color:#ea580c">0</div>
        </button>
        <button type="button" class="gr-stat" data-status="no_gst" onclick="filterByCard('no_gst')">
            <div class="lbl">No GST Charged</div>
            <div class="val" id="sNoGst" style="color:#64748b">0</div>
        </button>
        <button type="button" class="gr-stat" data-status="not_in_books" onclick="filterByCard('not_in_books')">
            <div class="lbl">In 2B, Not in Books</div>
            <div class="val" id="sNotInBooks" style="color:#0f766e">0</div>
        </button>
    </div>

    <!-- Tabs -->
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
        <div class="gr-tabs" style="margin-bottom:0">
            <button type="button" class="gr-btn primary sm" id="tabBills" onclick="showTab('bills')"><i class="fas fa-file-invoice"></i> Bills (<span id="cntBills">0</span>)</button>
            <button type="button" class="gr-btn ghost sm" id="tabVendors" onclick="showTab('vendors')"><i class="fab fa-whatsapp"></i> Vendor Follow-up (<span id="cntVendors">0</span>)</button>
            <button type="button" class="gr-btn ghost sm" id="tabExtra" onclick="showTab('extra')"><i class="fas fa-exclamation-circle"></i> In 2B, Not in Our Books (<span id="cntExtra">0</span>)</button>
        </div>
        <div id="billsFilterBar" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <select id="bStatusFilter" onchange="renderBills()" style="padding:.4rem .6rem;border:1px solid #cbd5e1;border-radius:8px;font-size:.8rem;background:#fff;">
                <option value="">All Statuses</option>
                <option value="matched">Filed</option>
                <option value="value_mismatch">Filed – value differs</option>
                <option value="probable">Probably filed – check number</option>
                <option value="not_filed">Not filed by vendor</option>
                <option value="no_2b">Upload 2B of this month</option>
                <option value="no_gstin">Vendor GSTIN missing</option>
                <option value="no_gst">No GST charged</option>
            </select>
            <input type="text" id="bSearch" placeholder="Search vendor, bill no, PO…" oninput="renderBills()" style="padding:.4rem .65rem;border:1px solid #cbd5e1;border-radius:8px;font-size:.8rem;background:#fff;min-width:210px;">
        </div>
    </div>

    <!-- Panel: Bills -->
    <div id="panelBills" class="gr-table-wrap">
        <table class="gr-table">
            <thead><tr>
                <th>Status</th>
                <th>PO No</th>
                <th>Vendor / GSTIN</th>
                <th>Bill No / Date</th>
                <th class="num">Bill Value</th>
                <th class="num">GST</th>
                <th>2B Doc No / Date / Value</th>
                <th>2B Month</th>
                <th>Vendor Filed On</th>
                <th>ITC</th>
            </tr></thead>
            <tbody id="billsRows"><tr><td colspan="10" class="gr-empty">Loading…</td></tr></tbody>
        </table>
    </div>

    <!-- Panel: Vendor follow-up -->
    <div id="panelVendors" class="gr-table-wrap" hidden>
        <table class="gr-table">
            <thead><tr>
                <th>Vendor</th>
                <th>GSTIN</th>
                <th class="num">Bills</th>
                <th class="num">Filed</th>
                <th class="num">Not Filed</th>
                <th class="num">Issues</th>
                <th class="num">GST at Risk</th>
                <th>Follow-up</th>
            </tr></thead>
            <tbody id="vendorsRows"></tbody>
        </table>
    </div>

    <!-- Panel: In 2B, not in books -->
    <div id="panelExtra" class="gr-table-wrap" hidden>
        <table class="gr-table">
            <thead><tr>
                <th>Our GSTIN</th>
                <th>Supplier / GSTIN</th>
                <th>Doc No</th>
                <th>Doc Date</th>
                <th class="num">Doc Value</th>
                <th class="num">GST</th>
                <th>2B Month</th>
                <th>ITC</th>
            </tr></thead>
            <tbody id="extraRows"></tbody>
        </table>
    </div>
</div>

<script>
const GR_API = '<?php echo BASE_URL; ?>ajax/gst_recon.php';
const VENDOR_VIEW_URL = '<?php echo BASE_URL; ?>modules/partners/vendor_view.php?id=';

let META = {companies: [], imports: [], from: '', to: '', fy_label: '', can_edit: false, is_admin: false};
let REPORT = {bills: [], not_in_books: [], summary: {}, vendors: [], months: {}};
let ACTIVE_TAB = 'bills';

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const inr = v => '₹' + Number(v || 0).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const fmtDate = d => {
    if (!d) return '-';
    const dt = new Date(String(d).slice(0, 10) + 'T00:00:00');
    return isNaN(dt) ? esc(d) : dt.toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'});
};
const fmtPeriod = mmYyyy => {
    if (!mmYyyy || !/^\d{6}$/.test(mmYyyy)) return mmYyyy || '-';
    const m = parseInt(mmYyyy.slice(0, 2), 10) - 1;
    const y = mmYyyy.slice(2);
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return (months[m] || mmYyyy.slice(0, 2)) + ' ' + y;
};
const statusLabel = st => ({
    matched: 'Filed',
    value_mismatch: 'Filed – value differs',
    probable: 'Probably filed – check number',
    not_filed: 'Not filed by vendor',
    no_2b: 'Upload 2B of this month',
    no_gstin: 'Vendor GSTIN missing',
    no_gst: 'No GST charged'
}[st] || st);
const howLabel = how => ({
    number: 'Exact invoice number',
    number_tail: 'Same number written differently',
    value_date: 'Same value, date within 7 days'
}[how] || how || '');

function toastGr(icon, title) {
    if (window.Swal) Swal.fire({icon, title, toast: icon === 'success', position: icon === 'success' ? 'top-end' : 'center', timer: icon === 'success' ? 2200 : undefined, showConfirmButton: icon !== 'success'});
    else alert(title);
}

function updateExportLink() {
    const qs = new URLSearchParams({
        action: 'export',
        from: fFrom.value,
        to: fTo.value,
        entity_id: fEntity.value
    });
    btnExportCsv.href = GR_API + '?' + qs.toString();
}

function quickPeriod(type) {
    const now = new Date();
    const y = now.getFullYear(), m = now.getMonth();
    const iso = dt => dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
    if (type === 'this_month') {
        fFrom.value = iso(new Date(y, m, 1));
        fTo.value = iso(new Date(y, m + 1, 0));
    } else if (type === 'last_month') {
        fFrom.value = iso(new Date(y, m - 1, 1));
        fTo.value = iso(new Date(y, m, 0));
    } else {
        fFrom.value = META.from || '';
        fTo.value = META.to || '';
    }
    loadReport();
}

function renderImportsAndMissing() {
    if (!META.can_edit) return;
    const imps = META.imports || [];
    const byComp = {};
    imps.forEach(im => {
        const key = im.company || im.our_gstin || 'Company';
        if (!byComp[key]) byComp[key] = [];
        byComp[key].push(im);
    });

    if (!imps.length) {
        uploadedMonthsWrap.innerHTML = '<div style="font-size:.76rem;color:#94a3b8;">No GSTR-2B files uploaded yet.</div>';
    } else {
        uploadedMonthsWrap.innerHTML = '<div style="font-size:.74rem;font-weight:700;color:#475569;margin-bottom:4px;">Uploaded months:</div>' +
            Object.entries(byComp).map(([comp, list]) => {
                const chips = list.map(im => `<span class="gr-chip ok">${esc(fmtPeriod(im.return_period))} · ${+im.line_count} docs${META.is_admin ? ` <button type="button" title="Delete this import" onclick="deleteImport(${im.id}, '${esc(fmtPeriod(im.return_period))}')">&times;</button>` : ''}</span>`).join('');
                return `<div class="gr-chips"><span style="font-size:.74rem;font-weight:700;color:#0f172a;">${esc(comp)}:</span>${chips}</div>`;
            }).join('');
    }

    // Missing months in selected period
    const from = fFrom.value, to = fTo.value;
    if (!from || !to) { missingMonthsWrap.innerHTML = ''; return; }
    const start = new Date(from.slice(0, 7) + '-01T00:00:00');
    const end = new Date(to.slice(0, 7) + '-01T00:00:00');
    const nowCap = new Date();
    const maxDt = end < nowCap ? end : new Date(nowCap.getFullYear(), nowCap.getMonth(), 1);
    const expected = [];
    for (let dt = new Date(start); dt <= maxDt; dt.setMonth(dt.getMonth() + 1)) {
        const mm = String(dt.getMonth() + 1).padStart(2, '0');
        expected.push(mm + String(dt.getFullYear()));
    }
    if (!expected.length) { missingMonthsWrap.innerHTML = ''; return; }

    const selId = fEntity.value;
    const comps = (META.companies || []).filter(c => !selId || String(c.id) === String(selId));
    const monthsMap = REPORT.months || {};
    const missRows = comps.map(c => {
        const have = new Set(monthsMap[c.gstin] || []);
        const missing = expected.filter(p => !have.has(p));
        if (!missing.length) return '';
        const chips = missing.map(p => `<span class="gr-chip miss">${esc(fmtPeriod(p))}</span>`).join('');
        return `<div class="gr-chips"><span style="font-size:.74rem;font-weight:700;color:#92400e;">Not uploaded (${esc(c.name)}):</span>${chips}</div>`;
    }).filter(Boolean);
    missingMonthsWrap.innerHTML = missRows.join('');
}

async function upload2B() {
    if (!uFile.files || !uFile.files[0]) { toastGr('warning', 'Please choose a GSTR-2B file (.zip, .json, or .xlsx).'); return; }
    const fd = new FormData();
    fd.append('action', 'import');
    fd.append('file', uFile.files[0]);
    if (uGstin.value) fd.append('our_gstin', uGstin.value);
    if (uMonth.value) {
        const [yy, mm] = uMonth.value.split('-');
        if (yy && mm) fd.append('return_period', mm + yy);
    }

    uBtn.disabled = true;
    uBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading…';
    uNeedPrompt.style.display = 'none';
    try {
        const res = await fetch(GR_API, {method: 'POST', body: fd});
        const d = await res.json();
        if (!d.success) {
            const msg = d.message || 'Upload failed.';
            if (/company|gstin|month|period/i.test(msg)) {
                uNeedPrompt.textContent = msg + ' Please select Company and Return Month above and click Upload again.';
                uNeedPrompt.style.display = 'block';
            }
            throw new Error(msg);
        }
        toastGr('success', d.message || 'GSTR-2B uploaded.');
        uFile.value = '';
        if (d.imports) META.imports = d.imports;
        await loadMeta(false);
        await loadReport();
    } catch (e) {
        toastGr('error', e.message);
    }
    uBtn.disabled = false;
    uBtn.innerHTML = '<i class="fas fa-upload"></i> Upload GSTR-2B';
}

async function deleteImport(id, label) {
    if (window.Swal) {
        const r = await Swal.fire({
            title: `Delete ${label} GSTR-2B?`,
            text: 'This removes the uploaded 2B lines for that month.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Delete',
            confirmButtonColor: '#dc2626'
        });
        if (!r.isConfirmed) return;
    } else if (!confirm(`Delete ${label} GSTR-2B?`)) return;

    try {
        const fd = new FormData();
        fd.append('action', 'delete_import');
        fd.append('id', id);
        const res = await fetch(GR_API, {method: 'POST', body: fd});
        const d = await res.json();
        if (!d.success) throw new Error(d.message || 'Delete failed.');
        toastGr('success', d.message || 'Deleted.');
        await loadMeta(false);
        await loadReport();
    } catch (e) { toastGr('error', e.message); }
}

function showTab(tab) {
    ACTIVE_TAB = tab;
    tabBills.className = 'gr-btn sm ' + (tab === 'bills' ? 'primary' : 'ghost');
    tabVendors.className = 'gr-btn sm ' + (tab === 'vendors' ? 'primary' : 'ghost');
    tabExtra.className = 'gr-btn sm ' + (tab === 'extra' ? 'primary' : 'ghost');
    panelBills.hidden = tab !== 'bills';
    panelVendors.hidden = tab !== 'vendors';
    panelExtra.hidden = tab !== 'extra';
    billsFilterBar.style.display = tab === 'bills' ? 'flex' : 'none';
}

function filterByCard(status) {
    document.querySelectorAll('.gr-stat').forEach(el => el.classList.remove('active'));
    if (status === 'not_in_books') {
        document.querySelector('.gr-stat[data-status="not_in_books"]')?.classList.add('active');
        showTab('extra');
        return;
    }
    showTab('bills');
    if (bStatusFilter.value === status) {
        bStatusFilter.value = '';
    } else {
        bStatusFilter.value = status;
        document.querySelector(`.gr-stat[data-status="${status}"]`)?.classList.add('active');
    }
    renderBills();
}

function renderSummary() {
    const s = REPORT.summary || {};
    sMatched.textContent = +s.matched || 0;
    sMatchedGst.textContent = inr(s.gst_matched || 0) + ' GST';
    sNotFiled.textContent = +s.not_filed || 0;
    sRiskGst.textContent = inr(s.gst_at_risk || 0) + ' at risk';
    sMismatch.textContent = +s.value_mismatch || 0;
    sProbable.textContent = +s.probable || 0;
    sNo2b.textContent = +s.no_2b || 0;
    sNoGstin.textContent = +s.no_gstin || 0;
    sNoGst.textContent = +s.no_gst || 0;
    sNotInBooks.textContent = +s.not_in_books || 0;

    cntBills.textContent = (REPORT.bills || []).length;
    cntVendors.textContent = (REPORT.vendors || []).length;
    cntExtra.textContent = (REPORT.not_in_books || []).length;
}

function renderBills() {
    const stFilter = bStatusFilter.value;
    const q = bSearch.value.trim().toLowerCase();
    const hasImports = (META.imports || []).length > 0;
    const rows = (REPORT.bills || []).filter(b => {
        if (stFilter && b.status !== stFilter) return false;
        if (q) {
            const hay = [b.po_number, b.vendor_name, b.vendor_gstin, b.vendor_invoice_no, b.match?.doc_no].join(' ').toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    if (!rows.length) {
        billsRows.innerHTML = `<tr><td colspan="10" class="gr-empty">${(REPORT.bills || []).length ? 'No bills match the current filter.' : (hasImports ? 'No vendor bills found in this date range.' : 'No vendor bills found in this date range. Upload monthly GSTR-2B files above to reconcile.')}</td></tr>`;
        return;
    }

    billsRows.innerHTML = rows.map(b => {
        const m = b.match;
        let noteHtml = '';
        if (b.status === 'value_mismatch' && m && m.value_diff !== undefined) {
            noteHtml = `<div style="font-size:.7rem;color:#b45309;margin-top:3px">Diff: ${inr(m.value_diff)}</div>`;
        } else if (b.status === 'probable' && m && m.how) {
            noteHtml = `<div style="font-size:.7rem;color:#3730a3;margin-top:3px">${esc(howLabel(m.how))}</div>`;
        } else if (b.status === 'no_gstin' && b.vendor_id) {
            noteHtml = `<div style="margin-top:3px"><a href="${VENDOR_VIEW_URL}${encodeURIComponent(b.vendor_id)}" style="font-size:.71rem;color:#2563eb;font-weight:700;">Add GSTIN &rarr;</a></div>`;
        }

        const mDoc = m ? `<b>${esc(m.doc_no || '-')}</b><div style="font-size:.7rem;color:#64748b">${fmtDate(m.doc_date)} · ${inr(m.doc_value)}</div>` : '<span style="color:#94a3b8">-</span>';
        const mMonth = m && m.return_period ? esc(fmtPeriod(m.return_period)) : '<span style="color:#94a3b8">-</span>';
        const filedOn = m && m.supplier_filed_on ? fmtDate(m.supplier_filed_on) : '<span style="color:#94a3b8">-</span>';
        const itc = m ? (String(m.itc_available || '').toUpperCase().startsWith('Y') ? '<span style="color:#16a34a;font-weight:800">Y</span>' : `<span style="color:#dc2626;font-weight:800">${esc(m.itc_available || 'N')}</span>`) : '<span style="color:#94a3b8">-</span>';

        return `<tr>
            <td><span class="gr-pill ${esc(b.status)}">${esc(statusLabel(b.status))}</span>${noteHtml}</td>
            <td><b>${esc(b.po_number || '-')}</b></td>
            <td>
                <a href="${VENDOR_VIEW_URL}${encodeURIComponent(b.vendor_id || '')}" style="color:#0f766e;font-weight:700;text-decoration:none;">${esc(b.vendor_name || '-')}</a>
                <div style="font-size:.7rem;color:#64748b;font-family:monospace">${esc(b.vendor_gstin || 'No GSTIN')}</div>
            </td>
            <td><b>${esc(b.vendor_invoice_no || '-')}</b><div style="font-size:.7rem;color:#64748b">${fmtDate(b.bill_date)}</div></td>
            <td class="num"><b>${inr(b.bill_value)}</b></td>
            <td class="num">${inr(b.gst)}</td>
            <td>${mDoc}</td>
            <td>${mMonth}</td>
            <td>${filedOn}</td>
            <td>${itc}</td>
        </tr>`;
    }).join('');
}

function buildFollowupText(v) {
    const bills = (REPORT.bills || []).filter(b => +b.vendor_id === +v.vendor_id && b.status === 'not_filed');
    const lines = bills.map((b, i) => `${i + 1}. Bill ${b.vendor_invoice_no || b.po_number} dated ${fmtDate(b.bill_date)} — ${inr(b.bill_value)} (GST ${inr(b.gst)})`);
    return `Hi ${v.vendor_name || 'Team'},\n\nAs per our GSTR-2B reconciliation, the following bill(s) are not yet reflecting in GSTR-2B (GST at risk: ${inr(v.gst_at_risk)}):\n` +
        (lines.length ? lines.join('\n') : `${v.not_filed} bill(s) pending in GSTR-1.`) +
        `\n\nPlease file these in your GSTR-1 at the earliest so we can claim ITC.\nThank you.`;
}

async function followupVendor(vendorId) {
    const v = (REPORT.vendors || []).find(x => +x.vendor_id === +vendorId);
    if (!v) return;
    const text = buildFollowupText(v);
    const rawPhone = (String(v.vendor_phone || '').split(/[,\/;|]/)[0] || '').replace(/\D+/g, '').replace(/^0+/, '');
    if (rawPhone.length >= 10) {
        const waPhone = rawPhone.length === 10 ? '91' + rawPhone : rawPhone;
        window.open(`https://wa.me/${encodeURIComponent(waPhone)}?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
        return;
    }
    try {
        await navigator.clipboard.writeText(text);
        toastGr('success', 'Follow-up message copied to clipboard (no phone on file).');
    } catch (_) {
        if (window.Swal) Swal.fire({title: 'Copy Follow-up Message', html: `<textarea readonly style="width:100%;height:150px;font-size:.8rem">${esc(text)}</textarea>`});
        else prompt('Copy follow-up message:', text);
    }
}

function renderVendors() {
    const list = [...(REPORT.vendors || [])].sort((a, b) => (+b.gst_at_risk || 0) - (+a.gst_at_risk || 0) || (+b.issues || 0) - (+a.issues || 0));
    if (!list.length) {
        vendorsRows.innerHTML = '<tr><td colspan="8" class="gr-empty">No vendor bills in the selected period.</td></tr>';
        return;
    }
    vendorsRows.innerHTML = list.map(v => {
        const canFollow = +v.not_filed > 0;
        const gstinHtml = v.vendor_gstin ? `<span style="font-family:monospace">${esc(v.vendor_gstin)}</span>` : `<a href="${VENDOR_VIEW_URL}${encodeURIComponent(v.vendor_id)}" style="color:#ea580c;font-weight:700;">Missing — add GSTIN</a>`;
        return `<tr>
            <td><a href="${VENDOR_VIEW_URL}${encodeURIComponent(v.vendor_id)}" style="color:#0f766e;font-weight:700;text-decoration:none;">${esc(v.vendor_name || '-')}</a></td>
            <td>${gstinHtml}</td>
            <td class="num">${+v.bills || 0}</td>
            <td class="num" style="color:#16a34a;font-weight:700">${+v.matched || 0}</td>
            <td class="num" style="color:${+v.not_filed ? '#dc2626' : '#64748b'};font-weight:700">${+v.not_filed || 0}</td>
            <td class="num">${+v.issues || 0}</td>
            <td class="num" style="color:${+v.gst_at_risk > 0 ? '#dc2626' : '#16a34a'};font-weight:800">${inr(v.gst_at_risk)}</td>
            <td>${canFollow ? `<button type="button" class="gr-btn green sm" onclick="followupVendor(${v.vendor_id})"><i class="fab fa-whatsapp"></i> Follow up</button>` : '<span style="color:#94a3b8;font-size:.74rem">-</span>'}</td>
        </tr>`;
    }).join('');
}

function renderExtra() {
    const list = REPORT.not_in_books || [];
    const hasImports = (META.imports || []).length > 0;
    if (!list.length) {
        extraRows.innerHTML = `<tr><td colspan="8" class="gr-empty">${hasImports ? 'Every GSTR-2B invoice is accounted for in our books.' : 'Upload a GSTR-2B file above to see invoices missing from our Purchase Register.'}</td></tr>`;
        return;
    }
    extraRows.innerHTML = list.map(r => `<tr>
        <td style="font-family:monospace;font-size:.74rem">${esc(r.our_gstin || '-')}</td>
        <td><b>${esc(r.supplier_name || '-')}</b><div style="font-size:.7rem;color:#64748b;font-family:monospace">${esc(r.supplier_gstin || '-')}</div></td>
        <td><b>${esc(r.doc_no || '-')}</b></td>
        <td>${fmtDate(r.doc_date)}</td>
        <td class="num"><b>${inr(r.doc_value)}</b></td>
        <td class="num">${inr(r.gst)}</td>
        <td>${esc(fmtPeriod(r.return_period))}</td>
        <td>${String(r.itc_available || '').toUpperCase().startsWith('Y') ? '<span style="color:#16a34a;font-weight:800">Y</span>' : esc(r.itc_available || '-')}</td>
    </tr>`).join('');
}

async function loadReport() {
    updateExportLink();
    billsRows.innerHTML = '<tr><td colspan="10" class="gr-empty">Loading…</td></tr>';
    try {
        const qs = new URLSearchParams({
            action: 'report',
            from: fFrom.value,
            to: fTo.value,
            entity_id: fEntity.value
        });
        const res = await fetch(GR_API + '?' + qs.toString());
        const d = await res.json();
        if (!d.success) throw new Error(d.message || 'Failed to load reconciliation report.');
        REPORT = d;
        renderSummary();
        renderBills();
        renderVendors();
        renderExtra();
        renderImportsAndMissing();
    } catch (e) {
        billsRows.innerHTML = `<tr><td colspan="10" class="gr-empty" style="color:#dc2626">${esc(e.message)}</td></tr>`;
    }
}

async function loadMeta(setDates = true) {
    try {
        const res = await fetch(GR_API + '?action=meta');
        const d = await res.json();
        if (!d.success) throw new Error(d.message || 'Failed to load metadata.');
        META = d;
        grFyBadge.textContent = d.fy_label ? `Header: ${d.fy_label}` : '';
        if (setDates) {
            fFrom.value = d.from || '';
            fTo.value = d.to || '';
            const curEnt = fEntity.value;
            fEntity.innerHTML = '<option value="">All Companies</option>' +
                (d.companies || []).map(c => `<option value="${esc(c.id)}">${esc(c.name)}${c.gstin ? ' (' + esc(c.gstin) + ')' : ''}</option>`).join('');
            fEntity.value = curEnt;
        }
        uploadCard.hidden = !d.can_edit;
        if (d.can_edit) {
            const curG = uGstin.value;
            uGstin.innerHTML = '<option value="">Auto-detect company</option>' +
                (d.companies || []).filter(c => c.gstin).map(c => `<option value="${esc(c.gstin)}">${esc(c.name)} (${esc(c.gstin)})</option>`).join('');
            uGstin.value = curG;
        }
        renderImportsAndMissing();
    } catch (e) {
        toastGr('error', e.message);
    }
}

(async function init() {
    await loadMeta(true);
    await loadReport();
})();
</script>
<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
