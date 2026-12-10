/**
 * Duplicate vendor PO warning. Call before saving a vendor PO:
 *   if (!(await confirmPoOverlap(payload, baseUrl))) return;   // user cancelled
 * payload: {booking_id, vendor_id} or {items:[{site_id,start_date,end_date}], campaign_id?, client_id?}
 * Resolves true when there is nothing to warn about, the check failed, or the user chose to continue.
 */
async function confirmPoOverlap(payload, baseUrl) {
    let rows = [];
    try {
        const r = await fetch((baseUrl || '../../') + 'ajax/check_po_overlap.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
        });
        rows = (await r.json()).overlaps || [];
    } catch (e) { return true; }
    if (!rows.length) return true;

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmt = d => { if (!d) return ''; const p = d.split('-'); return p.length === 3 ? `${p[2]}/${p[1]}/${p[0]}` : d; };
    const sameClient = rows.some(r => r.same_client);
    const body = rows.map(r => `
        <tr style="background:${r.same_client ? '#fef2f2' : '#fffbeb'}">
            <td style="padding:6px 8px;font-weight:700">${esc(r.site_code)}<div style="font-weight:400;color:#64748b;font-size:.72rem">${esc(r.site_name)}</div></td>
            <td style="padding:6px 8px">${esc(r.po_number)}${r.approval_status === 'pending_approval' ? '<div style="color:#b45309;font-size:.7rem">pending approval</div>' : ''}</td>
            <td style="padding:6px 8px;white-space:nowrap">${fmt(r.start_date)} - ${fmt(r.end_date)}</td>
            <td style="padding:6px 8px">${esc(r.client_name || '-')}${r.same_client ? '<div style="color:#dc2626;font-weight:800;font-size:.7rem">SAME CLIENT</div>' : ''}</td>
        </tr>`).join('');
    const res = await Swal.fire({
        icon: 'warning',
        title: sameClient ? 'Possible duplicate PO' : 'Site already has a PO for these dates',
        width: 760,
        html: `<div style="text-align:left;font-size:.82rem;color:#334155;margin-bottom:8px">
                 ${sameClient ? 'A vendor PO already exists for the <b>same traded site, same client and an overlapping period</b>.'
                              : 'These traded sites already have a vendor PO for an overlapping period (another client).'}
                 Check before raising another one.</div>
               <div style="max-height:300px;overflow:auto;border:1px solid #e2e8f0;border-radius:8px">
               <table style="width:100%;border-collapse:collapse;font-size:.78rem;text-align:left">
                 <thead><tr style="background:#f8fafc;color:#64748b;font-size:.68rem;text-transform:uppercase">
                   <th style="padding:6px 8px">Site</th><th style="padding:6px 8px">Existing PO</th><th style="padding:6px 8px">Period</th><th style="padding:6px 8px">Client</th>
                 </tr></thead><tbody>${body}</tbody></table></div>`,
        showCancelButton: true,
        confirmButtonText: 'Raise PO anyway',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#64748b',
        focusCancel: true
    });
    return res.isConfirmed;
}
