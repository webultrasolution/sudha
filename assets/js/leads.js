/**
 * Shared Lead Management UI helpers & modals (Phase 1).
 * Depends on SweetAlert2 and header.php's fetch CSRF wrapper.
 */
window.LeadsApp = (function () {
    let cachedMeta = null;

    function baseUrl() {
        return (window.BASE_URL || '../../').replace(/\/?$/, '/');
    }

    function apiUrl(query) {
        return baseUrl() + 'ajax/leads.php' + (query ? '?' + query : '');
    }

    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[m]));
    }

    function toast(title, icon = 'success') {
        return Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 2500,
            timerProgressBar: true
        }).fire({ icon, title });
    }

    async function apiGet(action, params = {}) {
        const qs = new URLSearchParams({ action });
        Object.entries(params).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') qs.set(k, v);
        });
        const resp = await fetch(apiUrl(qs.toString()), { method: 'GET' });
        return await resp.json();
    }

    async function apiPost(action, data = {}) {
        const fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) {
            Object.entries(data).forEach(([k, v]) => {
                if (v === undefined || v === null) return;
                if (Array.isArray(v)) {
                    v.forEach(item => fd.append(k + '[]', item));
                } else {
                    fd.append(k, v);
                }
            });
        }
        fd.set('action', action);
        const resp = await fetch(apiUrl(), { method: 'POST', body: fd });
        return await resp.json();
    }

    async function loadMeta(force = false) {
        if (cachedMeta && !force) return cachedMeta;
        const res = await apiGet('meta');
        if (!res.success) throw new Error(res.message || 'Failed to load leads metadata');
        cachedMeta = res;
        return cachedMeta;
    }

    function formatDateTime(dtStr) {
        if (!dtStr) return '-';
        const d = new Date(String(dtStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return dtStr;
        return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + ' ' +
            d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true });
    }

    function formatDate(dStr) {
        if (!dStr || dStr === '0000-00-00') return '-';
        const d = new Date(String(dStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return dStr;
        return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
    }

    function timeAgo(dtStr) {
        if (!dtStr) return '';
        const d = new Date(String(dtStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        const sec = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
        if (sec < 60) return 'just now';
        const min = Math.floor(sec / 60);
        if (min < 60) return `${min}m ago`;
        const hr = Math.floor(min / 60);
        if (hr < 24) return `${hr}h ago`;
        const days = Math.floor(hr / 24);
        if (days < 30) return `${days}d ago`;
        return formatDate(dtStr);
    }

    function toDatetimeLocal(dtStr) {
        if (!dtStr) {
            // Two hours from now, kept inside calling hours (10 am – 7 pm)
            const d = new Date(Date.now() + 2 * 3600 * 1000);
            d.setMinutes(0, 0, 0);
            if (d.getHours() < 10) d.setHours(10);
            else if (d.getHours() > 19) { d.setDate(d.getDate() + 1); d.setHours(10); }
            const pad = n => String(n).padStart(2, '0');
            return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
        }
        return String(dtStr).replace(' ', 'T').slice(0, 16);
    }

    function tempDot(temp) {
        if (temp === 'hot') return '#ef4444';
        if (temp === 'warm') return '#f59e0b';
        return '#3b82f6';
    }

    function renderDupHtml(dups, clientMatch) {
        let html = '';
        if (clientMatch) {
            html += `<div style="margin-bottom:6px;">Existing Client: <strong>${esc(clientMatch.name)}</strong> <a href="${baseUrl()}modules/partners/client_view.php?id=${parseInt(clientMatch.id, 10)}" target="_blank" style="color:#0d9488;font-weight:700;">Open</a></div>`;
        }
        if (dups && dups.length) {
            html += dups.map(d =>
                `<div style="margin-bottom:4px;"><strong>${esc(d.lead_code)}</strong> ${esc(d.name)} (${esc(d.phone || d.email || '')}) · <em>${esc(d.stage)}</em> — <a href="${baseUrl()}modules/leads/view.php?id=${parseInt(d.id, 10)}" target="_blank" style="color:#2563eb;font-weight:700;">Open</a></div>`
            ).join('');
        }
        return html;
    }

    async function openLeadModal(meta, lead = null, onSaved = null) {
        const isEdit = !!(lead && lead.id);
        const srcOpts = (meta.sources || []).map(s => `<option value="${esc(s.key)}" ${(lead?.source || (meta.sources?.[0]?.key || '')) === s.key ? 'selected' : ''}>${esc(s.label)}</option>`).join('');
        const tmpOpts = (meta.temperatures || []).map(t => `<option value="${esc(t.key)}" ${(lead?.temperature || 'warm') === t.key ? 'selected' : ''}>${esc(t.label)}</option>`).join('');
        const userOpts = `<option value="">Unassigned</option>` + (meta.users || []).map(u => `<option value="${u.id}" ${String(lead?.assigned_to || '') === String(u.id) ? 'selected' : ''}>${esc(u.name)} (${esc(u.role)})</option>`).join('');

        const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;font-family:inherit;background:#fff;';
        const lblStyle = 'display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:3px;';

        const html = `
            <div style="text-align:left;font-size:13px;color:#1e293b;max-height:70vh;overflow-y:auto;padding-right:4px;">
                <div id="leadDupAlert" style="display:none;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;border-radius:8px;padding:8px 10px;margin-bottom:10px;font-size:12px;"></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                    <div><label style="${lblStyle}">Name *</label><input id="lf_name" value="${esc(lead?.name || '')}" style="${inpStyle}" placeholder="Contact person"></div>
                    <div><label style="${lblStyle}">Company</label><input id="lf_company" value="${esc(lead?.company || '')}" style="${inpStyle}" placeholder="Company / Brand"></div>
                    <div><label style="${lblStyle}">Phone *</label><input id="lf_phone" value="${esc(lead?.phone || '')}" style="${inpStyle}" placeholder="10-digit mobile"></div>
                    <div><label style="${lblStyle}">Alt Phone</label><input id="lf_alt_phone" value="${esc(lead?.alt_phone || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">Email</label><input id="lf_email" type="email" value="${esc(lead?.email || '')}" style="${inpStyle}" placeholder="name@company.com"></div>
                    <div><label style="${lblStyle}">City</label><input id="lf_city" value="${esc(lead?.city || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">District</label><input id="lf_district" value="${esc(lead?.district || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">State</label><input id="lf_state" value="${esc(lead?.state || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">Source</label><select id="lf_source" style="${inpStyle}">${srcOpts}</select></div>
                    <div><label style="${lblStyle}">Source Detail</label><input id="lf_source_detail" value="${esc(lead?.source_detail || '')}" style="${inpStyle}" placeholder="Campaign / referrer"></div>
                    <div><label style="${lblStyle}">Temperature</label><select id="lf_temperature" style="${inpStyle}">${tmpOpts}</select></div>
                    ${meta.can?.assign ? `<div><label style="${lblStyle}">Assigned To</label><select id="lf_assigned_to" style="${inpStyle}">${userOpts}</select></div>` : '<div></div>'}
                    <div><label style="${lblStyle}">Media Type</label><input id="lf_media_type" value="${esc(lead?.media_type || '')}" style="${inpStyle}" placeholder="Billboard, Unipole..."></div>
                    <div><label style="${lblStyle}">Locations</label><input id="lf_locations" value="${esc(lead?.locations || '')}" style="${inpStyle}" placeholder="Malda, Siliguri..."></div>
                    <div><label style="${lblStyle}">Budget (₹)</label><input id="lf_budget" type="number" step="0.01" value="${esc(lead?.budget || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">Start Date</label><input id="lf_start_date" type="date" value="${esc(lead?.start_date || '')}" style="${inpStyle}"></div>
                    <div><label style="${lblStyle}">Duration (Days)</label><input id="lf_duration_days" type="number" value="${esc(lead?.duration_days || '')}" style="${inpStyle}"></div>
                </div>
                <div>
                    <label style="${lblStyle}">Requirement / Notes</label>
                    <textarea id="lf_requirement" rows="2" style="${inpStyle}">${esc(lead?.requirement || '')}</textarea>
                </div>
            </div>
        `;

        const collectFormData = (force = false) => {
            const fd = new FormData();
            if (isEdit) fd.append('id', lead.id);
            ['name', 'company', 'phone', 'alt_phone', 'email', 'city', 'district', 'state', 'source', 'source_detail',
                'temperature', 'media_type', 'locations', 'budget', 'start_date', 'duration_days', 'requirement'].forEach(f => {
                const el = document.getElementById('lf_' + f);
                if (el) fd.append(f, el.value.trim());
            });
            const assEl = document.getElementById('lf_assigned_to');
            if (assEl) fd.append('assigned_to', assEl.value);
            if (force) fd.append('force', '1');
            return fd;
        };

        const runDupCheck = async () => {
            const ph = document.getElementById('lf_phone')?.value.trim() || '';
            const em = document.getElementById('lf_email')?.value.trim() || '';
            const box = document.getElementById('leadDupAlert');
            if (!box || (!ph && !em)) { if (box) box.style.display = 'none'; return; }
            try {
                const r = await apiGet('check_duplicate', { phone: ph, email: em, id: isEdit ? lead.id : '' });
                if (r.success && ((r.duplicates && r.duplicates.length) || r.client_match)) {
                    box.innerHTML = '<strong>Possible duplicate found:</strong><div style="margin-top:4px;">' + renderDupHtml(r.duplicates, r.client_match) + '</div>';
                    box.style.display = 'block';
                } else {
                    box.style.display = 'none';
                }
            } catch (e) {}
        };

        let pendingForceFd = null;
        const result = await Swal.fire({
            title: isEdit ? `Edit Lead (${esc(lead.lead_code)})` : 'Add New Lead',
            html,
            width: '680px',
            showCancelButton: true,
            confirmButtonColor: '#0d9488',
            confirmButtonText: isEdit ? 'Update Lead' : 'Save Lead',
            showLoaderOnConfirm: true,
            didOpen: () => {
                document.getElementById('lf_phone')?.addEventListener('blur', runDupCheck);
                document.getElementById('lf_email')?.addEventListener('blur', runDupCheck);
            },
            preConfirm: async () => {
                const name = document.getElementById('lf_name').value.trim();
                const phone = document.getElementById('lf_phone').value.trim();
                const email = document.getElementById('lf_email').value.trim();
                if (!name) { Swal.showValidationMessage('Name is required.'); return false; }
                if (!phone && !email) { Swal.showValidationMessage('Enter at least a phone number or email.'); return false; }
                const fd = collectFormData(false);
                try {
                    const res = await apiPost('save', fd);
                    if (res.success) return { saved: res };
                    if (res.duplicate) {
                        pendingForceFd = fd;
                        return { duplicate: res };
                    }
                    Swal.showValidationMessage(res.message || 'Could not save lead.');
                    return false;
                } catch (err) {
                    Swal.showValidationMessage(err.message || 'Network error.');
                    return false;
                }
            }
        });

        if (!result.isConfirmed || !result.value) return null;
        if (result.value.duplicate && pendingForceFd) {
            const dup = result.value.duplicate;
            const conf = await Swal.fire({
                icon: 'warning',
                title: 'Duplicate Lead Found',
                html: `<div style="text-align:left;font-size:13px;">
                    <p style="margin:0 0 8px;">${esc(dup.message || 'A matching lead or client already exists:')}</p>
                    <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:8px 10px;">${renderDupHtml(dup.duplicates, dup.client_match)}</div>
                </div>`,
                showCancelButton: true,
                confirmButtonColor: '#0d9488',
                confirmButtonText: 'Save anyway',
                cancelButtonText: 'Cancel'
            });
            if (!conf.isConfirmed) return null;
            pendingForceFd.set('force', '1');
            const res2 = await apiPost('save', pendingForceFd);
            if (!res2.success) {
                await Swal.fire('Error', res2.message || 'Could not save lead.', 'error');
                return null;
            }
            toast(isEdit ? 'Lead updated' : `Lead ${res2.lead_code || ''} added`);
            if (onSaved) onSaved(res2);
            return res2;
        }

        toast(isEdit ? 'Lead updated' : `Lead ${result.value.saved.lead_code || ''} added`);
        if (onSaved) onSaved(result.value.saved);
        return result.value.saved;
    }

    async function openLostModal(meta, leadId, onSaved = null) {
        const opts = '<option value="">— Choose a reason —</option>' + (meta.lost_reasons || []).map(r => `<option value="${esc(r)}">${esc(r)}</option>`).join('');
        const { isConfirmed, value } = await Swal.fire({
            title: 'Mark Lead as Lost',
            html: `<div style="text-align:left;font-size:13px;">
                <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Reason *</label>
                <select id="lost_reason_sel" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;margin-bottom:10px;">${opts}</select>
                <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Remark (optional)</label>
                <textarea id="lost_remark_txt" rows="2" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;"></textarea>
            </div>`,
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Mark Lost',
            preConfirm: () => {
                const reason = document.getElementById('lost_reason_sel').value;
                if (!reason) { Swal.showValidationMessage('Select a lost reason.'); return false; }
                return { reason, remark: document.getElementById('lost_remark_txt').value.trim() };
            }
        });
        if (!isConfirmed || !value) return;
        const res = await apiPost('stage', { id: leadId, stage: 'lost', lost_reason: value.reason, remark: value.remark });
        if (!res.success) { Swal.fire('Error', res.message || 'Failed to update stage.', 'error'); return; }
        toast('Lead marked as Lost');
        if (onSaved) onSaved(res);
    }

    async function submitCallOutcome(meta, leadId, outcomeKey, remark, durationSec, nextFollowupAt, onSaved) {
        const res = await apiPost('log_call', {
            id: leadId,
            outcome: outcomeKey,
            remark: remark || '',
            duration_sec: durationSec || '',
            next_followup_at: nextFollowupAt ? nextFollowupAt.replace('T', ' ') : ''
        });
        if (!res.success) {
            Swal.fire('Error', res.message || 'Could not log call.', 'error');
            return null;
        }
        if (res.followup_created && res.followup_created.due_at) {
            toast('Next call: ' + formatDateTime(res.followup_created.due_at));
        } else {
            toast('Call logged');
        }
        if (res.suggest === 'mark_lost') {
            const c = await Swal.fire({
                icon: 'question',
                title: 'Mark Lead as Lost?',
                text: 'This outcome suggests closing the lead as Lost.',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                confirmButtonText: 'Mark Lost',
                cancelButtonText: 'Keep Open'
            });
            if (c.isConfirmed) {
                await openLostModal(meta, leadId, onSaved);
                return res;
            }
        }
        if (onSaved) onSaved(res);
        return res;
    }

    async function openCallModal(meta, leadId, presetOutcome = null, onSaved = null) {
        const outcomes = meta.outcomes || [];
        const selectedOutcome = presetOutcome || outcomes[0];
        const outOpts = outcomes.map(o => `<option value="${esc(o.key)}" data-ask="${o.ask_time ? 1 : 0}" ${selectedOutcome && selectedOutcome.key === o.key ? 'selected' : ''}>${esc(o.label)}</option>`).join('');
        const showTimeInit = !!(selectedOutcome && selectedOutcome.ask_time);

        const { isConfirmed, value } = await Swal.fire({
            title: presetOutcome ? `Log Call: ${esc(presetOutcome.label)}` : 'Log Call Result',
            html: `<div style="text-align:left;font-size:13px;">
                <div style="margin-bottom:10px;${presetOutcome ? 'display:none;' : ''}">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Outcome *</label>
                    <select id="call_outcome_sel" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">${outOpts}</select>
                </div>
                <div id="call_next_time_wrap" style="margin-bottom:10px;display:${showTimeInit ? 'block' : 'none'};">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Next Follow-up Date & Time *</label>
                    <input id="call_next_time" type="datetime-local" value="${toDatetimeLocal()}" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">
                </div>
                <div style="margin-bottom:10px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Duration (seconds, optional)</label>
                    <input id="call_duration_sec" type="number" min="0" placeholder="e.g. 90" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Remark (optional)</label>
                    <textarea id="call_remark_txt" rows="2" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;"></textarea>
                </div>
            </div>`,
            showCancelButton: true,
            confirmButtonColor: '#0d9488',
            confirmButtonText: 'Save Call',
            didOpen: () => {
                const sel = document.getElementById('call_outcome_sel');
                const wrap = document.getElementById('call_next_time_wrap');
                if (sel && wrap) {
                    sel.addEventListener('change', () => {
                        const opt = sel.options[sel.selectedIndex];
                        wrap.style.display = opt && opt.dataset.ask === '1' ? 'block' : 'none';
                    });
                }
            },
            preConfirm: () => {
                const sel = document.getElementById('call_outcome_sel');
                const key = presetOutcome ? presetOutcome.key : sel.value;
                const ask = presetOutcome ? !!presetOutcome.ask_time : (sel.options[sel.selectedIndex]?.dataset.ask === '1');
                const nextTime = document.getElementById('call_next_time').value;
                if (ask && !nextTime) { Swal.showValidationMessage('Please pick the next follow-up date and time.'); return false; }
                return {
                    outcome: key,
                    nextTime: ask ? nextTime : '',
                    duration: document.getElementById('call_duration_sec').value,
                    remark: document.getElementById('call_remark_txt').value.trim()
                };
            }
        });
        if (!isConfirmed || !value) return;
        await submitCallOutcome(meta, leadId, value.outcome, value.remark, value.duration, value.nextTime, onSaved);
    }

    async function openFollowupAddModal(meta, leadId, onSaved = null) {
        const typeOpts = (meta.followup_types || []).map(t => `<option value="${esc(t.key)}">${esc(t.label)}</option>`).join('');
        const prioOpts = (meta.priorities || []).map(p => `<option value="${esc(p.key)}" ${p.key === 'normal' ? 'selected' : ''}>${esc(p.label)}</option>`).join('');
        const userOpts = `<option value="">Current / Default</option>` + (meta.users || []).map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('');

        const { isConfirmed, value } = await Swal.fire({
            title: 'Schedule Follow-up',
            html: `<div style="text-align:left;font-size:13px;">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                    <div>
                        <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Type</label>
                        <select id="fu_type" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">${typeOpts}</select>
                    </div>
                    <div>
                        <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Priority</label>
                        <select id="fu_priority" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">${prioOpts}</select>
                    </div>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Due Date & Time *</label>
                    <input id="fu_due_at" type="datetime-local" value="${toDatetimeLocal()}" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">
                </div>
                ${meta.can?.assign ? `<div style="margin-bottom:10px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Assign To</label>
                    <select id="fu_assigned_to" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">${userOpts}</select>
                </div>` : ''}
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Remark</label>
                    <textarea id="fu_remark" rows="2" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;"></textarea>
                </div>
            </div>`,
            showCancelButton: true,
            confirmButtonColor: '#0d9488',
            confirmButtonText: 'Schedule',
            preConfirm: () => {
                const due = document.getElementById('fu_due_at').value;
                if (!due) { Swal.showValidationMessage('Due date and time is required.'); return false; }
                return {
                    lead_id: leadId,
                    type: document.getElementById('fu_type').value,
                    priority: document.getElementById('fu_priority').value,
                    due_at: due.replace('T', ' '),
                    assigned_to: document.getElementById('fu_assigned_to')?.value || '',
                    remark: document.getElementById('fu_remark').value.trim()
                };
            }
        });
        if (!isConfirmed || !value) return;
        const res = await apiPost('followup_add', value);
        if (!res.success) { Swal.fire('Error', res.message || 'Could not add follow-up.', 'error'); return; }
        toast('Follow-up scheduled');
        if (onSaved) onSaved(res);
    }

    async function openFollowupDoneModal(meta, followupId, onSaved = null) {
        const outOpts = `<option value="">-- Optional --</option>` + (meta.outcomes || []).map(o => `<option value="${esc(o.key)}">${esc(o.label)}</option>`).join('');
        const typeOpts = (meta.followup_types || []).map(t => `<option value="${esc(t.key)}">${esc(t.label)}</option>`).join('');

        const { isConfirmed, value } = await Swal.fire({
            title: 'Complete Follow-up',
            html: `<div style="text-align:left;font-size:13px;">
                <div style="margin-bottom:10px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Outcome (optional)</label>
                    <select id="fud_outcome" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:7px;">${outOpts}</select>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:4px;">Remark</label>
                    <textarea id="fud_remark" rows="2" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #cbd5e1;border-radius:7px;"></textarea>
                </div>
                <div style="border-top:1px dashed #cbd5e1;padding-top:10px;margin-top:8px;">
                    <div style="font-size:11px;font-weight:800;color:#0d9488;text-transform:uppercase;margin-bottom:6px;">Schedule Next Follow-up (optional)</div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                        <input id="fud_next_due" type="datetime-local" style="width:100%;box-sizing:border-box;padding:7px;border:1px solid #cbd5e1;border-radius:7px;">
                        <select id="fud_next_type" style="width:100%;padding:7px;border:1px solid #cbd5e1;border-radius:7px;">${typeOpts}</select>
                    </div>
                </div>
            </div>`,
            showCancelButton: true,
            confirmButtonColor: '#10b981',
            confirmButtonText: 'Mark Done',
            preConfirm: () => ({
                followup_id: followupId,
                outcome: document.getElementById('fud_outcome').value,
                remark: document.getElementById('fud_remark').value.trim(),
                next_due_at: document.getElementById('fud_next_due').value ? document.getElementById('fud_next_due').value.replace('T', ' ') : '',
                next_type: document.getElementById('fud_next_type').value
            })
        });
        if (!isConfirmed || !value) return;
        const res = await apiPost('followup_done', value);
        if (!res.success) { Swal.fire('Error', res.message || 'Could not complete follow-up.', 'error'); return; }
        toast(res.next_followup_id ? 'Follow-up done & next scheduled' : 'Follow-up marked done');
        if (onSaved) onSaved(res);
    }

    async function openConvertModal(meta, lead, onConverted = null) {
        const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;font-family:inherit;background:#fff;';
        const lblStyle = 'display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;margin-bottom:3px;';
        const defName = lead.company || lead.name || '';
        let mode = 'new';
        let selectedPartnerId = 0;
        let searchTimer = null;

        const html = `
            <div style="text-align:left;font-size:13px;color:#1e293b;">
                <div style="display:flex;gap:8px;margin-bottom:12px;">
                    <button type="button" id="convModeNewBtn" style="flex:1;padding:8px;border-radius:8px;border:1.5px solid #0d9488;background:#0d9488;color:#fff;font-weight:700;cursor:pointer;">New Client</button>
                    <button type="button" id="convModeExistBtn" style="flex:1;padding:8px;border-radius:8px;border:1.5px solid #cbd5e1;background:#fff;color:#334155;font-weight:700;cursor:pointer;">Link Existing Client</button>
                </div>

                <div id="convNewWrap" style="max-height:58vh;overflow-y:auto;padding-right:4px;">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div><label style="${lblStyle}">Client / Company Name *</label><input id="cv_name" value="${esc(defName)}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">Contact Person</label><input id="cv_contact" value="${esc(lead.name || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">Phone</label><input id="cv_phone" value="${esc(lead.phone || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">Email</label><input id="cv_email" value="${esc(lead.email || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">GSTIN (15 chars, optional)</label><input id="cv_gstin" maxlength="15" style="${inpStyle}" placeholder="e.g. 19AAAAA0000A1Z5"></div>
                        <div><label style="${lblStyle}">City</label><input id="cv_city" value="${esc(lead.city || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">District</label><input id="cv_district" value="${esc(lead.district || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">State</label><input id="cv_state" value="${esc(lead.state || '')}" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">Pincode</label><input id="cv_pincode" style="${inpStyle}"></div>
                        <div><label style="${lblStyle}">Address</label><input id="cv_address" style="${inpStyle}"></div>
                    </div>
                </div>

                <div id="convExistWrap" style="display:none;">
                    <label style="${lblStyle}">Search Existing Client (min 2 chars)</label>
                    <input id="cv_client_search" placeholder="Type client name, phone, city or GSTIN..." style="${inpStyle}margin-bottom:8px;">
                    <div id="cv_client_results" style="max-height:220px;overflow-y:auto;border:1px solid #e2e8f0;border-radius:8px;padding:6px;color:#64748b;font-size:12.5px;">
                        Type at least 2 characters to search clients...
                    </div>
                </div>
            </div>
        `;

        const collectNewPayload = (force = 0) => ({
            id: lead.id,
            mode: 'new',
            name: document.getElementById('cv_name').value.trim(),
            contact_person: document.getElementById('cv_contact').value.trim(),
            phone: document.getElementById('cv_phone').value.trim(),
            email: document.getElementById('cv_email').value.trim(),
            gstin: document.getElementById('cv_gstin').value.trim().toUpperCase(),
            city: document.getElementById('cv_city').value.trim(),
            district: document.getElementById('cv_district').value.trim(),
            state: document.getElementById('cv_state').value.trim(),
            pincode: document.getElementById('cv_pincode').value.trim(),
            address: document.getElementById('cv_address').value.trim(),
            force
        });

        let pendingNewPayload = null;

        const result = await Swal.fire({
            title: `Convert Lead (${esc(lead.lead_code)}) to Client`,
            html,
            width: '620px',
            showCancelButton: true,
            confirmButtonColor: '#0d9488',
            confirmButtonText: 'Convert to Client',
            showLoaderOnConfirm: true,
            didOpen: () => {
                const btnNew = document.getElementById('convModeNewBtn');
                const btnEx = document.getElementById('convModeExistBtn');
                const wNew = document.getElementById('convNewWrap');
                const wEx = document.getElementById('convExistWrap');

                const setMode = (m) => {
                    mode = m;
                    wNew.style.display = m === 'new' ? 'block' : 'none';
                    wEx.style.display = m === 'existing' ? 'block' : 'none';
                    btnNew.style.background = m === 'new' ? '#0d9488' : '#fff';
                    btnNew.style.color = m === 'new' ? '#fff' : '#334155';
                    btnNew.style.borderColor = m === 'new' ? '#0d9488' : '#cbd5e1';
                    btnEx.style.background = m === 'existing' ? '#0d9488' : '#fff';
                    btnEx.style.color = m === 'existing' ? '#fff' : '#334155';
                    btnEx.style.borderColor = m === 'existing' ? '#0d9488' : '#cbd5e1';
                };
                btnNew.addEventListener('click', () => setMode('new'));
                btnEx.addEventListener('click', () => setMode('existing'));

                const searchInp = document.getElementById('cv_client_search');
                const resBox = document.getElementById('cv_client_results');
                searchInp.addEventListener('input', () => {
                    clearTimeout(searchTimer);
                    const q = searchInp.value.trim();
                    if (q.length < 2) {
                        resBox.innerHTML = 'Type at least 2 characters to search clients...';
                        return;
                    }
                    resBox.innerHTML = 'Searching...';
                    searchTimer = setTimeout(async () => {
                        try {
                            const r = await apiGet('client_search', { q });
                            const list = r.clients || [];
                            if (!list.length) {
                                resBox.innerHTML = 'No matching clients found.';
                                return;
                            }
                            resBox.innerHTML = list.map(c => `
                                <label style="display:flex;align-items:center;gap:8px;padding:6px 8px;border-bottom:1px solid #f1f5f9;cursor:pointer;">
                                    <input type="radio" name="cv_exist_partner" value="${parseInt(c.id, 10)}" ${selectedPartnerId === parseInt(c.id, 10) ? 'checked' : ''}>
                                    <div>
                                        <div style="font-weight:700;color:#0f172a;">${esc(c.name)}</div>
                                        <div style="font-size:11.5px;color:#64748b;">${esc([c.city, c.phone, c.gstin].filter(Boolean).join(' · ') || '-')}</div>
                                    </div>
                                </label>
                            `).join('');
                            resBox.querySelectorAll('input[name="cv_exist_partner"]').forEach(rb => {
                                rb.addEventListener('change', () => { selectedPartnerId = parseInt(rb.value, 10); });
                            });
                        } catch (e) {
                            resBox.innerHTML = 'Search failed.';
                        }
                    }, 250);
                });
            },
            preConfirm: async () => {
                let payload;
                if (mode === 'existing') {
                    if (!selectedPartnerId) {
                        Swal.showValidationMessage('Please select an existing client.');
                        return false;
                    }
                    payload = { id: lead.id, mode: 'existing', partner_id: selectedPartnerId };
                } else {
                    payload = collectNewPayload(0);
                    if (!payload.name) {
                        Swal.showValidationMessage('Client / Company Name is required.');
                        return false;
                    }
                    if (payload.gstin && payload.gstin.length !== 15) {
                        Swal.showValidationMessage('GSTIN must be 15 characters if entered.');
                        return false;
                    }
                    pendingNewPayload = payload;
                }

                try {
                    const res = await apiPost('convert', payload);
                    if (res.success) return { converted: res };
                    if (res.duplicate && res.client_match) return { duplicate: res };
                    Swal.showValidationMessage(res.message || 'Conversion failed.');
                    return false;
                } catch (err) {
                    Swal.showValidationMessage(err.message || 'Network error.');
                    return false;
                }
            }
        });

        if (!result.isConfirmed || !result.value) return null;

        if (result.value.duplicate && pendingNewPayload) {
            const dup = result.value.duplicate;
            const cm = dup.client_match;
            const choice = await Swal.fire({
                icon: 'warning',
                title: 'Similar Client Exists',
                html: `<div style="text-align:left;font-size:13px;">
                    <p style="margin:0 0 8px;">${esc(dup.message || 'A matching client already exists:')}</p>
                    <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:8px 10px;">
                        <strong>${esc(cm.name)}</strong>
                    </div>
                </div>`,
                showCancelButton: true,
                showDenyButton: true,
                confirmButtonColor: '#0d9488',
                denyButtonColor: '#3b82f6',
                confirmButtonText: 'Link this client',
                denyButtonText: 'Create anyway',
                cancelButtonText: 'Cancel'
            });
            let res2 = null;
            if (choice.isConfirmed) {
                res2 = await apiPost('convert', { id: lead.id, mode: 'existing', partner_id: cm.id });
            } else if (choice.isDenied) {
                res2 = await apiPost('convert', Object.assign({}, pendingNewPayload, { force: 1 }));
            } else {
                return null;
            }
            if (!res2 || !res2.success) {
                await Swal.fire('Error', (res2 && res2.message) || 'Conversion failed.', 'error');
                return null;
            }
            toast(`Linked to ${res2.partner_name || 'client'}`);
            if (onConverted) onConverted(res2);
            return res2;
        }

        const conv = result.value.converted;
        toast(`Converted to ${conv.partner_name || 'client'}`);
        if (onConverted) onConverted(conv);
        return conv;
    }

    return {
        esc, toast, apiGet, apiPost, loadMeta,
        formatDateTime, formatDate, timeAgo, tempDot, baseUrl,
        openLeadModal, openLostModal, openCallModal, submitCallOutcome,
        openFollowupAddModal, openFollowupDoneModal, openConvertModal
    };
})();
