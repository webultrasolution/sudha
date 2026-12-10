<?php
$activePage = 'leads';
$pageTitle = 'Lead Details';
include_once __DIR__ . '/../../includes/header.php';

if (!canView('leads') && !in_array($_SESSION['user_role'] ?? '', ['admin', 'manager'])) {
    // header.php has already printed the page top, so redirect from the browser
    echo '<script>window.location.href = ' . json_encode(BASE_URL . 'dashboard.php') . ';</script>';
    exit;
}

$leadId = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($leadId <= 0) {
    echo '<div class="card" style="padding:2rem;text-align:center;"><h3>Invalid Lead ID</h3><a href="index.php" class="btn btn-primary">Back to Leads</a></div>';
    include_once __DIR__ . '/../../includes/footer.php';
    exit;
}
?>
<style>
.lead-top-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 1.25rem 1.5rem; margin-bottom: 1.25rem;
    box-shadow: 0 2px 8px rgba(15,23,42,0.04); display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap;
}
.lead-avatar {
    width: 52px; height: 52px; border-radius: 14px; background: linear-gradient(135deg, #0d9488, #0f766e);
    color: #fff; font-weight: 800; font-size: 1.15rem; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.lead-actions { display: flex; gap: 0.45rem; flex-wrap: wrap; align-items: center; }
.lead-btn {
    display: inline-flex; align-items: center; gap: 5px; padding: 0.45rem 0.85rem; border-radius: 8px;
    font-size: 0.8rem; font-weight: 700; border: 1px solid #cbd5e1; background: #fff; color: #334155;
    cursor: pointer; text-decoration: none;
}
.lead-btn:hover { background: #f8fafc; }
.lead-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.lead-grid { display: grid; grid-template-columns: 1.25fr 1fr; gap: 1.25rem; align-items: start; }
.lead-panel {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 1.15rem 1.25rem; margin-bottom: 1.1rem;
    box-shadow: 0 2px 6px rgba(15,23,42,0.03);
}
.lead-panel h4 { margin: 0 0 0.85rem; font-size: 0.9rem; font-weight: 800; color: #0f172a; text-transform: uppercase; letter-spacing: 0.03em; }
.lead-kv { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; font-size: 0.84rem; }
.lead-kv .lbl { font-size: 0.7rem; font-weight: 800; color: #94a3b8; text-transform: uppercase; }
.lead-kv .val { font-weight: 600; color: #1e293b; margin-top: 2px; word-break: break-word; }
.stage-pill-btn {
    padding: 0.35rem 0.75rem; border-radius: 999px; border: 1px solid #e2e8f0; background: #f8fafc;
    font-size: 0.76rem; font-weight: 700; color: #475569; cursor: pointer;
}
.stage-pill-btn.active { color: #fff; border-color: transparent; }
.outcome-btn {
    padding: 0.4rem 0.75rem; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff;
    font-size: 0.78rem; font-weight: 700; color: #334155; cursor: pointer;
}
.outcome-btn:hover { background: #f0fdfa; border-color: #0d9488; color: #0f766e; }
.lead-tabs { display: flex; gap: 0.5rem; border-bottom: 2px solid #e2e8f0; margin-bottom: 1rem; flex-wrap: wrap; }
.lead-tab {
    padding: 0.5rem 0.9rem; border: none; background: none; font-size: 0.84rem; font-weight: 700; color: #64748b;
    cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -2px;
}
.lead-tab.active { color: #0d9488; border-bottom-color: #0d9488; }
.lead-more-wrap { position: relative; display: inline-block; }
.lead-more-menu {
    display: none; position: absolute; right: 0; top: 100%; margin-top: 4px; background: #fff;
    border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.12); min-width: 150px; z-index: 50; overflow: hidden;
}
.lead-more-menu button {
    display: block; width: 100%; text-align: left; padding: 0.55rem 0.85rem; border: none; background: #fff;
    font-size: 0.8rem; font-weight: 700; color: #334155; cursor: pointer;
}
.lead-more-menu button:hover { background: #f8fafc; }
@media (max-width: 900px) {
    .lead-grid { grid-template-columns: 1fr; }
    .lead-kv { grid-template-columns: 1fr; }
}
</style>

<div style="margin-bottom: 0.85rem;">
    <a href="index.php" style="text-decoration: none; color: #475569; font-weight: 700; font-size: 0.85rem;"><i class="fas fa-arrow-left"></i> Back to Leads</a>
</div>

<div id="leadDetailRoot">
    <div class="card" style="padding: 2rem; text-align: center; color: #64748b;">Loading lead details...</div>
</div>

<script src="<?php echo BASE_URL; ?>assets/js/leads.js?v=<?php echo @filemtime(__DIR__ . '/../../assets/js/leads.js'); ?>"></script>
<script>
const leadId = <?php echo $leadId; ?>;
let leadsMeta = null;
let leadData = null;
let activeTab = 'timeline';

function activityIcon(type) {
    const map = {
        created: ['fa-plus-circle', '#0d9488'],
        assigned: ['fa-user-check', '#6366f1'],
        edit: ['fa-edit', '#0284c7'],
        call: ['fa-phone-alt', '#059669'],
        whatsapp: ['fa-whatsapp', '#16a34a', 'fab'],
        email: ['fa-envelope', '#ea4335'],
        note: ['fa-sticky-note', '#f59e0b'],
        stage_change: ['fa-exchange-alt', '#7c3aed'],
        followup_scheduled: ['fa-calendar-plus', '#0284c7'],
        followup_done: ['fa-check-circle', '#10b981'],
        followup_cancelled: ['fa-times-circle', '#94a3b8'],
        marked_spam: ['fa-ban', '#ef4444'],
        unmarked_spam: ['fa-check', '#10b981'],
        converted: ['fa-user-check', '#0d9488'],
        proposal: ['fa-file-contract', '#2563eb'],
        booking: ['fa-calendar-check', '#059669']
    };
    const [ic, col, fam] = map[type] || ['fa-circle', '#64748b', 'fas'];
    return `<i class="${fam || 'fas'} ${ic}" style="color:${col};"></i>`;
}

function renderTopCard(l) {
    const esc = LeadsApp.esc;
    const initials = (l.name || '?').trim().split(/\s+/).slice(0, 2).map(w => w[0]?.toUpperCase() || '').join('') || '?';
    const digits = (l.phone_digits || '').replace(/\D/g, '');
    const waNum = digits.length === 10 ? '91' + digits : digits;
    const waText = encodeURIComponent(`Hi ${l.name || ''}, this is Sudha Creative regarding your outdoor advertising requirement.`);
    const waUrl = waNum ? `https://wa.me/${waNum}?text=${waText}` : '#';
    const canEdit = !!leadsMeta.can?.edit;
    const canDel = !!leadsMeta.can?.delete;
    const canConvert = !!leadsMeta.can?.convert && !l.partner_id;
    const canCreateProp = !!leadsMeta.can?.create_proposal && !!l.partner_id && !!l.proposal_create_url;
    const clientChip = l.partner_id
        ? ` · Client: <a href="../partners/client_view.php?id=${parseInt(l.partner_id, 10)}" style="background:#f0fdfa;color:#0f766e;border:1px solid #99f6e4;padding:1px 8px;border-radius:999px;font-weight:700;text-decoration:none;"><i class="fas fa-building"></i> ${esc(l.partner_name || 'View Client')}</a>`
        : '';

    return `
        <div class="lead-top-card">
            <div style="display:flex; gap:0.9rem; align-items:flex-start;">
                <div class="lead-avatar">${esc(initials)}</div>
                <div>
                    <div style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
                        <h2 style="margin:0; font-size:1.25rem; color:#0f172a;">${esc(l.name)}</h2>
                        <span style="background:${esc(l.stage_color || '#64748b')}20; color:${esc(l.stage_color || '#475569')}; padding:2px 9px; border-radius:999px; font-size:0.74rem; font-weight:800;">
                            ${esc(l.stage_label || l.stage)}
                        </span>
                        <span style="display:inline-flex; align-items:center; gap:4px; font-size:0.76rem; font-weight:700; color:#475569;">
                            <span style="width:8px;height:8px;border-radius:50%;background:${LeadsApp.tempDot(l.temperature)};display:inline-block;"></span>
                            ${esc(l.temperature_label || l.temperature)}
                        </span>
                        ${l.is_spam ? '<span style="background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:999px;font-size:0.72rem;font-weight:800;">SPAM</span>' : ''}
                    </div>
                    <div style="font-size:0.82rem; color:#64748b; margin-top:4px;">
                        <strong>${esc(l.lead_code)}</strong>
                        ${l.company ? ' · ' + esc(l.company) : ''}
                        ${l.phone ? ' · <i class="fas fa-phone-alt"></i> ' + esc(l.phone) : ''}
                        · Added ${esc(LeadsApp.timeAgo(l.created_at))}
                        · Assigned: <strong>${esc(l.assigned_name || 'Unassigned')}</strong>${clientChip}
                    </div>
                </div>
            </div>
            <div class="lead-actions">
                ${l.phone ? `<a href="tel:${esc(l.phone)}" onclick="handleCallClick()" class="lead-btn" style="background:#059669;color:#fff;border-color:#059669;"><i class="fas fa-phone-alt"></i> Call</a>` : ''}
                ${waNum ? `<a href="${esc(waUrl)}" target="_blank" onclick="logQuickContact('whatsapp')" class="lead-btn" style="background:#16a34a;color:#fff;border-color:#16a34a;"><i class="fab fa-whatsapp"></i> WhatsApp</a>` : ''}
                ${l.email ? `<a href="mailto:${esc(l.email)}" onclick="logQuickContact('email')" class="lead-btn" style="background:#ea4335;color:#fff;border-color:#ea4335;"><i class="fas fa-envelope"></i> Email</a>` : ''}
                ${canEdit ? `
                    <button type="button" class="lead-btn" onclick="openFuAdd()"><i class="fas fa-calendar-plus" style="color:#0284c7;"></i> Follow-up</button>
                    <button type="button" class="lead-btn" onclick="openEditLead()"><i class="fas fa-edit" style="color:#0d9488;"></i> Edit</button>
                    ${l.stage !== 'lost' ? `<button type="button" class="lead-btn" onclick="openMarkLost()" style="color:#dc2626;border-color:#fecaca;"><i class="fas fa-times-circle"></i> Mark Lost</button>` : ''}
                    <div class="lead-more-wrap">
                        <button type="button" class="lead-btn" onclick="toggleMoreMenu()"><i class="fas fa-ellipsis-v"></i> More</button>
                        <div id="leadMoreMenu" class="lead-more-menu">
                            <button type="button" onclick="toggleSpam(${l.is_spam ? 0 : 1})">${l.is_spam ? 'Remove from Spam' : 'Mark as Spam'}</button>
                            ${canDel ? `<button type="button" onclick="deleteLead()" style="color:#dc2626;">Delete Lead</button>` : ''}
                        </div>
                    </div>
                ` : ''}
                ${canConvert ? `<button type="button" class="lead-btn" onclick="openConvertLead()" style="background:#0d9488;color:#fff;border-color:#0d9488;"><i class="fas fa-user-plus"></i> Convert to Client</button>` : ''}
                ${canCreateProp ? `<a href="${esc(LeadsApp.baseUrl() + l.proposal_create_url)}" class="lead-btn" style="background:#4f46e5;color:#fff;border-color:#4f46e5;"><i class="fas fa-file-contract"></i> Create Proposal</a>` : ''}
            </div>
        </div>
    `;
}

function renderDuplicateBanner() {
    const esc = LeadsApp.esc;
    const dups = leadData.duplicates || [];
    const cm = leadData.client_match;
    if (!dups.length && !cm) return '';
    let html = '<div style="background:#fffbeb;border:1px solid #fcd34d;color:#92400e;border-radius:10px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.82rem;"><strong><i class="fas fa-exclamation-triangle"></i> Possible Matches:</strong><div style="margin-top:4px;">';
    if (cm) {
        html += `<div>Existing Client: <strong>${esc(cm.name)}</strong> — <a href="../partners/client_view.php?id=${parseInt(cm.id, 10)}" target="_blank" style="color:#0d9488;font-weight:700;">Open Client</a></div>`;
    }
    dups.forEach(d => {
        html += `<div>Lead <strong>${esc(d.lead_code)}</strong>: ${esc(d.name)} (${esc(d.phone || d.email || '')}) · ${esc(d.stage)} — <a href="view.php?id=${parseInt(d.id, 10)}" style="color:#2563eb;font-weight:700;">Open</a></div>`;
    });
    return html + '</div></div>';
}

function renderTimelineHtml(acts) {
    const esc = LeadsApp.esc;
    if (!acts || !acts.length) return '<div style="color:#94a3b8;font-size:0.84rem;">No activity recorded yet.</div>';
    return acts.map(a => `
        <div style="display:flex;gap:0.75rem;padding:0.65rem 0;border-bottom:1px solid #f1f5f9;">
            <div style="width:28px;height:28px;border-radius:50%;background:#f8fafc;border:1px solid #e2e8f0;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                ${activityIcon(a.type)}
            </div>
            <div style="flex:1;font-size:0.83rem;">
                <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                    <div>
                        <strong style="text-transform:capitalize;color:#0f172a;">${esc((a.type || '').replace(/_/g, ' '))}</strong>
                        ${a.meta && a.meta.auto ? `<span style="background:#f3e8ff;color:#7e22ce;padding:1px 6px;border-radius:999px;font-size:0.68rem;font-weight:800;margin-left:4px;">auto</span>` : ''}
                        ${a.outcome_label ? `<span style="background:#eff6ff;color:#1d4ed8;padding:1px 7px;border-radius:999px;font-size:0.72rem;font-weight:700;margin-left:4px;">${esc(a.outcome_label)}</span>` : ''}
                        ${a.duration_sec ? `<span style="color:#64748b;font-size:0.74rem;margin-left:4px;">(${parseInt(a.duration_sec, 10)}s)</span>` : ''}
                    </div>
                    <span style="font-size:0.74rem;color:#94a3b8;">${esc(LeadsApp.formatDateTime(a.created_at))} · ${esc(a.user_name || 'System')}</span>
                </div>
                ${a.type === 'converted' && a.meta ? `<div style="color:#0f766e;font-size:0.78rem;margin-top:2px;">Client: <strong>${esc(a.meta.partner_name || '')}</strong> (${esc(a.meta.mode || '')})</div>` : ''}
                ${a.remark ? `<div style="color:#334155;margin-top:3px;">${esc(a.remark)}</div>` : ''}
            </div>
        </div>
    `).join('');
}

function renderFollowupsTab() {
    const esc = LeadsApp.esc;
    const fus = (leadData.followups || []).slice().sort((a, b) => (a.status === 'pending' ? -1 : 1) - (b.status === 'pending' ? -1 : 1));
    const canEdit = !!leadsMeta.can?.edit;
    let html = canEdit ? `<div style="margin-bottom:0.75rem;"><button type="button" class="lead-btn" onclick="openFuAdd()" style="background:#0d9488;color:#fff;border-color:#0d9488;"><i class="fas fa-plus"></i> Follow-up</button></div>` : '';
    if (!fus.length) return html + '<div style="color:#94a3b8;font-size:0.84rem;">No follow-ups scheduled.</div>';
    return html + fus.map(f => {
        const isPending = f.status === 'pending';
        const badgeCol = isPending ? (f.is_overdue ? '#dc2626' : '#0284c7') : (f.status === 'done' ? '#10b981' : '#94a3b8');
        return `
            <div style="border:1px solid #e2e8f0;border-radius:10px;padding:0.7rem 0.9rem;margin-bottom:0.6rem;display:flex;justify-content:space-between;align-items:center;gap:0.75rem;flex-wrap:wrap;">
                <div style="font-size:0.83rem;">
                    <div>
                        <strong>${esc(f.type_label || f.type)}</strong>
                        <span style="color:${badgeCol};font-weight:800;font-size:0.74rem;margin-left:6px;text-transform:uppercase;">${isPending && f.is_overdue ? 'OVERDUE' : esc(f.status)}</span>
                        <span style="color:#64748b;font-size:0.74rem;margin-left:6px;">Priority: ${esc(f.priority)}</span>
                    </div>
                    <div style="color:#475569;font-size:0.78rem;margin-top:2px;">Due: <strong>${esc(LeadsApp.formatDateTime(f.due_at))}</strong> · Assigned: ${esc(f.assigned_name || '-')}</div>
                    ${f.remark ? `<div style="color:#334155;margin-top:3px;">${esc(f.remark)}</div>` : ''}
                </div>
                ${(isPending && canEdit) ? `<div style="display:flex;gap:0.4rem;">
                    <button type="button" class="lead-btn" onclick="openFuDone(${parseInt(f.id, 10)})" style="background:#10b981;color:#fff;border-color:#10b981;">Done</button>
                    <button type="button" class="lead-btn" onclick="cancelFu(${parseInt(f.id, 10)})">Cancel</button>
                </div>` : ''}
            </div>
        `;
    }).join('');
}

function renderNotesTab() {
    const esc = LeadsApp.esc;
    const notes = (leadData.activities || []).filter(a => a.type === 'note');
    const canEdit = !!leadsMeta.can?.edit;
    const form = canEdit ? `
        <div style="display:flex;gap:0.5rem;margin-bottom:1rem;">
            <input type="text" id="quickNoteInput" placeholder="Write a note about this lead..." style="flex:1;padding:0.55rem 0.8rem;border:1px solid #cbd5e1;border-radius:8px;font-size:0.84rem;">
            <button type="button" onclick="saveQuickNote()" class="lead-btn" style="background:#0d9488;color:#fff;border-color:#0d9488;">Add Note</button>
        </div>
    ` : '';
    return form + renderTimelineHtml(notes);
}

function renderProposalsTab(list) {
    const esc = LeadsApp.esc;
    if (!list || !list.length) return '<div style="color:#94a3b8;font-size:0.84rem;">No proposals linked yet.</div>';
    return list.map(p => `
        <div style="border:1px solid #e2e8f0;border-radius:10px;padding:0.7rem 0.9rem;margin-bottom:0.55rem;display:flex;justify-content:space-between;align-items:center;gap:0.75rem;flex-wrap:wrap;">
            <div>
                <a href="../proposals/view.php?id=${parseInt(p.id, 10)}" style="font-weight:800;color:#2563eb;text-decoration:none;">${esc(p.proposal_number)}</a>
                <div style="font-size:0.8rem;color:#334155;">${esc(p.campaign_name || '-')}</div>
                <div style="font-size:0.74rem;color:#94a3b8;">${esc(LeadsApp.formatDate(p.created_at))} · ${esc(p.approval_status || p.status || '')}</div>
            </div>
            <div style="font-weight:800;color:#0f172a;">₹${Number(p.grand_total || 0).toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2})}</div>
        </div>
    `).join('');
}

function renderBookingsTab(list) {
    const esc = LeadsApp.esc;
    if (!list || !list.length) return '<div style="color:#94a3b8;font-size:0.84rem;">No bookings linked yet.</div>';
    return list.map(b => `
        <div style="border:1px solid #e2e8f0;border-radius:10px;padding:0.7rem 0.9rem;margin-bottom:0.55rem;display:flex;justify-content:space-between;align-items:center;gap:0.75rem;flex-wrap:wrap;">
            <div>
                <a href="../operations/view_booking.php?id=${parseInt(b.id, 10)}" style="font-weight:800;color:#059669;text-decoration:none;">${esc(b.booking_number)}</a>
                <div style="font-size:0.8rem;color:#334155;">${esc(b.campaign_name || '-')}</div>
                <div style="font-size:0.74rem;color:#94a3b8;">${esc(LeadsApp.formatDate(b.start_date))} to ${esc(LeadsApp.formatDate(b.end_date))}</div>
            </div>
            <div style="font-weight:800;color:#0f172a;">₹${Number(b.grand_total || 0).toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2})}</div>
        </div>
    `).join('');
}

function renderInvoicesTab(list) {
    const esc = LeadsApp.esc;
    if (!list || !list.length) return '<div style="color:#94a3b8;font-size:0.84rem;">No invoices linked yet.</div>';
    return list.map(inv => {
        const script = inv.type === 'ro' ? 'generate_ro_invoice.php' : 'generate_invoice.php';
        const qtnBadge = inv.is_quotation == 1 ? '<span style="background:#f3e8ff;color:#7e22ce;padding:1px 6px;border-radius:4px;font-size:0.68rem;font-weight:800;margin-left:5px;">Quotation</span>' : '';
        return `
            <div style="border:1px solid #e2e8f0;border-radius:10px;padding:0.7rem 0.9rem;margin-bottom:0.55rem;display:flex;justify-content:space-between;align-items:center;gap:0.75rem;flex-wrap:wrap;">
                <div>
                    <a href="../operations/${script}?booking_id=${parseInt(inv.booking_id, 10)}" target="_blank" style="font-weight:800;color:#0f172a;text-decoration:none;">${esc(inv.invoice_number)}</a>${qtnBadge}
                    <div style="font-size:0.74rem;color:#94a3b8;margin-top:2px;">${esc(LeadsApp.formatDate(inv.invoice_date))} · ${esc(inv.payment_status || '')}</div>
                </div>
                <div style="font-weight:800;color:#0f172a;">₹${Number(inv.total_amount || 0).toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2})}</div>
            </div>
        `;
    }).join('');
}

function renderDetail() {
    const esc = LeadsApp.esc;
    const l = leadData.lead;
    const rel = leadData.related || { proposals: [], bookings: [], invoices: [] };
    const nf = leadData.next_followup;
    const canEdit = !!leadsMeta.can?.edit;
    const score = Math.max(0, Math.min(100, parseInt(l.score || 0, 10)));

    const stagePills = (leadsMeta.stages || []).map(s => {
        const active = l.stage === s.key;
        const style = active ? `background:${esc(s.color)};color:#fff;border-color:${esc(s.color)};` : '';
        return `<button type="button" class="stage-pill-btn ${active ? 'active' : ''}" style="${style}" ${canEdit ? `onclick="changeStage('${esc(s.key)}')"` : 'disabled'}>${esc(s.label)}</button>`;
    }).join('');

    const outcomeBtns = (leadsMeta.outcomes || []).map(o =>
        `<button type="button" class="outcome-btn" ${canEdit ? `onclick="quickCallOutcome('${esc(o.key)}')"` : 'disabled'}>${esc(o.label)}</button>`
    ).join('');

    const tabContent = activeTab === 'timeline'
        ? renderTimelineHtml(leadData.activities)
        : (activeTab === 'followups'
            ? renderFollowupsTab()
            : (activeTab === 'calls'
                ? renderTimelineHtml((leadData.activities || []).filter(a => a.type === 'call'))
                : (activeTab === 'proposals'
                    ? renderProposalsTab(rel.proposals)
                    : (activeTab === 'bookings'
                        ? renderBookingsTab(rel.bookings)
                        : (activeTab === 'invoices'
                            ? renderInvoicesTab(rel.invoices)
                            : renderNotesTab())))));

    document.getElementById('leadDetailRoot').innerHTML = `
        ${renderTopCard(l)}
        ${renderDuplicateBanner()}
        <div class="lead-grid">
            <div>
                <div class="lead-panel">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.75rem;">
                        <h4 style="margin:0;">Lead Info & Requirement</h4>
                        ${canEdit ? `<button type="button" class="lead-btn" onclick="openEditLead()"><i class="fas fa-edit"></i> Edit</button>` : ''}
                    </div>
                    <div class="lead-kv">
                        <div><div class="lbl">Phone</div><div class="val">${esc(l.phone || '-')} ${l.alt_phone ? ' / ' + esc(l.alt_phone) : ''}</div></div>
                        <div><div class="lbl">Email</div><div class="val">${esc(l.email || '-')}</div></div>
                        <div><div class="lbl">City / State</div><div class="val">${esc([l.city, l.district, l.state].filter(Boolean).join(', ') || '-')}</div></div>
                        <div><div class="lbl">Source</div><div class="val">${esc(l.source_label || l.source || '-')}${l.source_detail ? ' (' + esc(l.source_detail) + ')' : ''}</div></div>
                        <div><div class="lbl">Media Type</div><div class="val">${esc(l.media_type || '-')}</div></div>
                        <div><div class="lbl">Locations</div><div class="val">${esc(l.locations || '-')}</div></div>
                        <div><div class="lbl">Budget</div><div class="val">${l.budget ? '₹' + Number(l.budget).toLocaleString('en-IN') : '-'}</div></div>
                        <div><div class="lbl">Start / Duration</div><div class="val">${esc(LeadsApp.formatDate(l.start_date))}${l.duration_days ? ' (' + parseInt(l.duration_days, 10) + ' days)' : ''}</div></div>
                    </div>
                    <div style="margin-top:0.85rem;padding-top:0.75rem;border-top:1px solid #f1f5f9;">
                        <div style="font-size:0.7rem;font-weight:800;color:#94a3b8;text-transform:uppercase;">Requirement</div>
                        <div style="font-size:0.84rem;color:#1e293b;margin-top:3px;white-space:pre-line;">${esc(l.requirement || '-')}</div>
                    </div>
                </div>

                <div class="lead-panel">
                    <div class="lead-tabs">
                        <button type="button" class="lead-tab ${activeTab === 'timeline' ? 'active' : ''}" onclick="switchTab('timeline')">Timeline (${(leadData.activities || []).length})</button>
                        <button type="button" class="lead-tab ${activeTab === 'followups' ? 'active' : ''}" onclick="switchTab('followups')">Follow-ups (${(leadData.followups || []).length})</button>
                        <button type="button" class="lead-tab ${activeTab === 'calls' ? 'active' : ''}" onclick="switchTab('calls')">Calls (${leadData.call_stats?.total || 0})</button>
                        <button type="button" class="lead-tab ${activeTab === 'proposals' ? 'active' : ''}" onclick="switchTab('proposals')">Proposals (${(rel.proposals || []).length})</button>
                        <button type="button" class="lead-tab ${activeTab === 'bookings' ? 'active' : ''}" onclick="switchTab('bookings')">Bookings (${(rel.bookings || []).length})</button>
                        <button type="button" class="lead-tab ${activeTab === 'invoices' ? 'active' : ''}" onclick="switchTab('invoices')">Invoices (${(rel.invoices || []).length})</button>
                        <button type="button" class="lead-tab ${activeTab === 'notes' ? 'active' : ''}" onclick="switchTab('notes')">Notes</button>
                    </div>
                    <div>${tabContent}</div>
                </div>
            </div>

            <div>
                <div class="lead-panel" style="${nf && nf.is_overdue ? 'border-color:#fca5a5;background:#fef2f2;' : ''}">
                    <h4>Next Scheduled Action</h4>
                    ${nf ? `
                        <div style="font-size:0.86rem;">
                            <div style="font-weight:800;color:${nf.is_overdue ? '#dc2626' : '#0f172a'};">${esc(nf.type_label || nf.type)} · ${esc(LeadsApp.formatDateTime(nf.due_at))} ${nf.is_overdue ? '(OVERDUE)' : ''}</div>
                            ${nf.remark ? `<div style="color:#475569;margin-top:4px;">${esc(nf.remark)}</div>` : ''}
                            ${canEdit ? `<div style="display:flex;gap:0.45rem;margin-top:0.75rem;">
                                <button type="button" class="lead-btn" onclick="openFuDone(${parseInt(nf.id, 10)})" style="background:#10b981;color:#fff;border-color:#10b981;">Done</button>
                                <button type="button" class="lead-btn" onclick="openFuAdd()">Reschedule</button>
                            </div>` : ''}
                        </div>
                    ` : `<div style="font-size:0.84rem;color:#64748b;">No pending follow-up. ${canEdit ? `<button type="button" class="lead-btn" style="margin-left:6px;" onclick="openFuAdd()">+ Schedule</button>` : ''}</div>`}
                </div>

                <div class="lead-panel">
                    <h4>Stage & Score (${score}/100)</h4>
                    <div style="height:8px;background:#e2e8f0;border-radius:999px;overflow:hidden;margin-bottom:0.9rem;">
                        <div style="height:100%;width:${score}%;background:linear-gradient(90deg,#0d9488,#10b981);"></div>
                    </div>
                    <div style="display:flex;gap:0.4rem;flex-wrap:wrap;">${stagePills}</div>
                </div>

                <div class="lead-panel">
                    <h4>Quick Call Result</h4>
                    <div style="display:flex;gap:0.45rem;flex-wrap:wrap;">${outcomeBtns}</div>
                </div>
            </div>
        </div>
    `;
}

async function loadDetail() {
    const res = await LeadsApp.apiGet('get', { id: leadId });
    if (!res.success) {
        document.getElementById('leadDetailRoot').innerHTML = `<div class="card" style="padding:2rem;text-align:center;color:#ef4444;"><h3>${LeadsApp.esc(res.message || 'Lead not found')}</h3><a href="index.php" class="btn btn-primary">Back to Leads</a></div>`;
        return;
    }
    leadData = res;
    renderDetail();
}

function switchTab(t) { activeTab = t; renderDetail(); }
function toggleMoreMenu() {
    const m = document.getElementById('leadMoreMenu');
    if (m) m.style.display = m.style.display === 'block' ? 'none' : 'block';
}
function handleCallClick() {
    setTimeout(() => LeadsApp.openCallModal(leadsMeta, leadId, null, loadDetail), 300);
}
async function logQuickContact(channel) {
    await LeadsApp.apiPost('log_contact', { id: leadId, channel, remark: `Opened ${channel}` });
    setTimeout(loadDetail, 400);
}
async function quickCallOutcome(outcomeKey) {
    const out = (leadsMeta.outcomes || []).find(o => o.key === outcomeKey);
    if (!out) return;
    if (out.ask_time) {
        await LeadsApp.openCallModal(leadsMeta, leadId, out, loadDetail);
    } else {
        await LeadsApp.submitCallOutcome(leadsMeta, leadId, out.key, '', '', '', loadDetail);
    }
}
async function changeStage(stageKey) {
    if (stageKey === leadData.lead.stage) return;
    if (stageKey === 'lost') {
        await LeadsApp.openLostModal(leadsMeta, leadId, loadDetail);
        return;
    }
    const res = await LeadsApp.apiPost('stage', { id: leadId, stage: stageKey });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not change stage.', 'error'); return; }
    LeadsApp.toast('Stage updated');
    loadDetail();
}
function openEditLead() { LeadsApp.openLeadModal(leadsMeta, leadData.lead, loadDetail); }
function openConvertLead() { LeadsApp.openConvertModal(leadsMeta, leadData.lead, loadDetail); }
function openFuAdd() { LeadsApp.openFollowupAddModal(leadsMeta, leadId, loadDetail); }
function openFuDone(fid) { LeadsApp.openFollowupDoneModal(leadsMeta, fid, loadDetail); }
function openMarkLost() { LeadsApp.openLostModal(leadsMeta, leadId, loadDetail); }

async function cancelFu(fid) {
    const res = await LeadsApp.apiPost('followup_cancel', { followup_id: fid, remark: 'Cancelled' });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not cancel.', 'error'); return; }
    LeadsApp.toast('Follow-up cancelled');
    loadDetail();
}
async function saveQuickNote() {
    const inp = document.getElementById('quickNoteInput');
    const txt = inp ? inp.value.trim() : '';
    if (!txt) { LeadsApp.toast('Enter a note first', 'warning'); return; }
    const res = await LeadsApp.apiPost('log_contact', { id: leadId, channel: 'note', remark: txt });
    if (!res.success) { Swal.fire('Error', res.message || 'Could not save note.', 'error'); return; }
    LeadsApp.toast('Note added');
    loadDetail();
}
async function toggleSpam(isSpam) {
    const res = await LeadsApp.apiPost('spam', { ids: String(leadId), is_spam: isSpam });
    if (!res.success) { Swal.fire('Error', res.message || 'Failed.', 'error'); return; }
    LeadsApp.toast(isSpam ? 'Marked as Spam' : 'Removed from Spam');
    loadDetail();
}
async function deleteLead() {
    const c = await Swal.fire({
        icon: 'warning', title: 'Delete this lead?', text: 'This cannot be undone.',
        showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Delete'
    });
    if (!c.isConfirmed) return;
    const res = await LeadsApp.apiPost('delete', { ids: String(leadId) });
    if (!res.success) { Swal.fire('Error', res.message || 'Delete failed.', 'error'); return; }
    window.location.href = 'index.php';
}

document.addEventListener('DOMContentLoaded', async () => {
    try {
        leadsMeta = await LeadsApp.loadMeta();
        await loadDetail();
    } catch (e) {
        Swal.fire('Error', e.message, 'error');
    }
});
</script>
<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
