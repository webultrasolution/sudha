/**
 * Invoice Email (SMTP) & WhatsApp Share UI
 * Used by modules/operations/generate_invoice.php and generate_ro_invoice.php.
 */
(function () {
    function cfg() {
        return window.INVOICE_SHARE_CONFIG || {};
    }

    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[m]));
    }

    async function shareGet(action, params = {}) {
        const c = cfg();
        const qs = new URLSearchParams({ action, ...params });
        const r = await fetch(c.apiUrl + '?' + qs.toString(), { method: 'GET' });
        return await r.json();
    }

    async function sharePost(action, data = {}) {
        const c = cfg();
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => {
            if (v !== undefined && v !== null) fd.append(k, v);
        });
        fd.set('action', action);
        fd.set('csrf_token', c.csrf || '');
        const r = await fetch(c.apiUrl, {
            method: 'POST',
            headers: { 'X-CSRF-Token': c.csrf || '' },
            body: fd
        });
        return await r.json();
    }

    async function renderInvoiceCanvas() {
        const target = document.querySelector('.invoice-wrapper');
        if (!target) throw new Error('Invoice wrapper not found.');
        return await html2canvas(target, {
            scale: 2,
            useCORS: true,
            logging: false,
            backgroundColor: '#ffffff'
        });
    }

    function canvasToPdfBlob(canvas) {
        const JsPdfCtor = (window.jspdf && window.jspdf.jsPDF)
            ? window.jspdf.jsPDF
            : (window.jsPDF || (typeof jsPDF !== 'undefined' ? jsPDF : null));
        if (!JsPdfCtor) throw new Error('jsPDF library not loaded.');

        const pdf = new JsPdfCtor({
            orientation: 'portrait',
            unit: 'mm',
            format: 'a4',
            compress: true
        });
        const pageWidth = 210;
        const pageHeight = 297;
        const imgWidth = pageWidth;
        const imgHeight = (canvas.height * imgWidth) / canvas.width;
        const imgData = canvas.toDataURL('image/jpeg', 0.85);

        let heightLeft = imgHeight;
        let position = 0;

        pdf.addImage(imgData, 'JPEG', 0, position, imgWidth, imgHeight, undefined, 'FAST');
        heightLeft -= pageHeight;

        while (heightLeft > 5) {
            position = heightLeft - imgHeight;
            pdf.addPage('a4', 'portrait');
            pdf.addImage(imgData, 'JPEG', 0, position, imgWidth, imgHeight, undefined, 'FAST');
            heightLeft -= pageHeight;
        }
        return pdf.output('blob');
    }

    function blobToBase64(blob) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onloadend = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsDataURL(blob);
        });
    }

    function triggerDownload(blob, filename) {
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename || 'invoice.pdf';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 4000);
    }

    function normalizeWaPhone(raw) {
        const d = String(raw || '').replace(/\D/g, '');
        if (d.length === 10) return '91' + d;
        return d;
    }

    function renderHistoryHtml(history) {
        if (!history || !history.length) return '';
        const rows = history.slice(0, 4).map(h => {
            const badgeCol = h.status === 'failed' ? '#dc2626' : (h.channel === 'whatsapp' ? '#16a34a' : '#2563eb');
            return `<div style="font-size:11.5px;color:#475569;padding:3px 0;border-bottom:1px dashed #e2e8f0;display:flex;justify-content:space-between;gap:8px;">
                <span><strong style="color:${badgeCol};text-transform:uppercase;">${esc(h.channel)}</strong> → ${esc(h.recipient)} (${esc(h.status)})</span>
                <span style="color:#94a3b8;white-space:nowrap;">${esc(h.sent_at)}</span>
            </div>`;
        }).join('');
        return `<div style="margin-top:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:7px 10px;">
            <div style="font-size:10.5px;font-weight:800;color:#64748b;text-transform:uppercase;margin-bottom:3px;">Recent Share History</div>
            ${rows}
        </div>`;
    }

    async function loadShareInfo() {
        const c = cfg();
        if (!c.invoiceId) {
            Swal.fire('Unavailable', 'This invoice has not been saved yet.', 'info');
            return null;
        }
        Swal.fire({ title: 'Loading...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        try {
            const res = await shareGet('info', { invoice_id: c.invoiceId });
            Swal.close();
            if (!res.success) {
                Swal.fire('Cannot Share', res.message || 'Could not load share info.', 'error');
                return null;
            }
            return res;
        } catch (e) {
            Swal.close();
            Swal.fire('Error', e.message || 'Network error.', 'error');
            return null;
        }
    }

    window.openInvoiceEmailModal = async function () {
        const info = await loadShareInfo();
        if (!info) return;

        const emails = (info.client && info.client.emails) ? info.client.emails : [];
        const preTo = emails.join(', ');
        const def = info.defaults || {};
        const pdfName = def.pdf_name || 'invoice.pdf';
        const invLabel = info.invoice ? `${info.invoice.kind_label} ${info.invoice.invoice_number}` : 'Invoice';
        const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;font-family:inherit;';
        const lblStyle = 'display:block;font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;margin-bottom:3px;';

        const { isConfirmed, value } = await Swal.fire({
            title: `Email ${esc(invLabel)}`,
            width: '560px',
            html: `<div style="text-align:left;font-size:13px;color:#1e293b;">
                <div style="margin-bottom:9px;">
                    <label style="${lblStyle}">To (up to 5, comma separated) *</label>
                    <input id="sh_email_to" value="${esc(preTo)}" placeholder="client@example.com" style="${inpStyle}">
                    ${!preTo ? '<div style="font-size:11.5px;color:#b45309;margin-top:2px;">No email saved for this client</div>' : ''}
                </div>
                <div style="margin-bottom:9px;">
                    <label style="${lblStyle}">Subject *</label>
                    <input id="sh_email_sub" value="${esc(def.subject || '')}" style="${inpStyle}">
                </div>
                <div style="margin-bottom:9px;">
                    <label style="${lblStyle}">Message *</label>
                    <textarea id="sh_email_msg" rows="6" style="${inpStyle}">${esc(def.message || '')}</textarea>
                </div>
                <div style="font-size:12px;color:#0f766e;background:#f0fdfa;border:1px solid #99f6e4;border-radius:7px;padding:6px 10px;">
                    <i class="fas fa-paperclip"></i> Attachment: <strong>${esc(pdfName)}</strong>
                </div>
                ${renderHistoryHtml(info.history)}
            </div>`,
            showCancelButton: true,
            confirmButtonColor: '#ea4335',
            confirmButtonText: 'Send Email',
            showLoaderOnConfirm: true,
            preConfirm: async () => {
                const to = document.getElementById('sh_email_to').value.trim();
                const subject = document.getElementById('sh_email_sub').value.trim();
                const message = document.getElementById('sh_email_msg').value.trim();
                if (!to) { Swal.showValidationMessage('Enter at least one recipient email.'); return false; }
                if (!subject) { Swal.showValidationMessage('Subject is required.'); return false; }
                if (!message) { Swal.showValidationMessage('Message is required.'); return false; }

                try {
                    const canvas = await renderInvoiceCanvas();
                    const pdfBlob = canvasToPdfBlob(canvas);
                    const pdfBase64 = await blobToBase64(pdfBlob);
                    const res = await sharePost('send_email', {
                        invoice_id: cfg().invoiceId,
                        to, subject, message,
                        pdf_base64: pdfBase64,
                        pdf_name: pdfName
                    });
                    if (!res.success) {
                        Swal.showValidationMessage(res.message || 'Email sending failed.');
                        return false;
                    }
                    return res;
                } catch (e) {
                    Swal.showValidationMessage(e.message || 'Failed to build/send PDF.');
                    return false;
                }
            }
        });

        if (isConfirmed && value) {
            const sentList = (value.sent || []).map(esc).join(', ');
            const failList = (value.failed || []).map(esc).join(', ');
            Swal.fire({
                icon: 'success',
                title: 'Email Sent',
                html: `<div style="font-size:13px;text-align:left;">
                    <p>${esc(value.message || 'Email sent successfully.')}</p>
                    ${sentList ? `<div><strong>Sent:</strong> ${sentList}</div>` : ''}
                    ${failList ? `<div style="color:#dc2626;margin-top:4px;"><strong>Failed:</strong> ${failList}</div>` : ''}
                </div>`
            });
        }
    };

    window.openInvoiceWhatsAppModal = async function () {
        const info = await loadShareInfo();
        if (!info) return;

        const waNumRaw = info.client && info.client.whatsapp_number ? '+' + info.client.whatsapp_number : '';
        const def = info.defaults || {};
        const pdfName = def.pdf_name || 'invoice.pdf';
        const invLabel = info.invoice ? `${info.invoice.kind_label} ${info.invoice.invoice_number}` : 'Invoice';
        const inpStyle = 'width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px;font-family:inherit;';
        const lblStyle = 'display:block;font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;margin-bottom:3px;';

        const res = await Swal.fire({
            title: `WhatsApp ${esc(invLabel)}`,
            width: '520px',
            html: `<div style="text-align:left;font-size:13px;color:#1e293b;">
                <div style="margin-bottom:9px;">
                    <label style="${lblStyle}">WhatsApp Number *</label>
                    <input id="sh_wa_phone" value="${esc(waNumRaw)}" placeholder="+919830012345" style="${inpStyle}">
                    ${!waNumRaw ? '<div style="font-size:11.5px;color:#b45309;margin-top:2px;">No phone saved for this client</div>' : ''}
                </div>
                <div style="margin-bottom:9px;">
                    <label style="${lblStyle}">Message</label>
                    <textarea id="sh_wa_msg" rows="5" style="${inpStyle}">${esc(def.whatsapp_text || '')}</textarea>
                </div>
                ${renderHistoryHtml(info.history)}
            </div>`,
            showCancelButton: true,
            showDenyButton: true,
            confirmButtonColor: '#16a34a',
            denyButtonColor: '#0d9488',
            confirmButtonText: 'WhatsApp Web',
            denyButtonText: 'WhatsApp App / Mobile',
            cancelButtonText: 'Cancel',
            preConfirm: () => {
                const phone = document.getElementById('sh_wa_phone').value.trim();
                const msg = document.getElementById('sh_wa_msg').value.trim();
                if (!normalizeWaPhone(phone)) { Swal.showValidationMessage('Enter a valid phone number.'); return false; }
                return { mode: 'web', phone, msg };
            },
            preDeny: () => {
                const phone = document.getElementById('sh_wa_phone').value.trim();
                const msg = document.getElementById('sh_wa_msg').value.trim();
                if (!normalizeWaPhone(phone)) { Swal.showValidationMessage('Enter a valid phone number.'); return false; }
                return { mode: 'mobile', phone, msg };
            }
        });

        const choice = res.isConfirmed ? res.value : (res.isDenied ? res.value : null);
        if (!choice) return;

        Swal.fire({ title: 'Preparing Invoice...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        try {
            const canvas = await renderInvoiceCanvas();
            const pdfBlob = canvasToPdfBlob(canvas);
            const digits = normalizeWaPhone(choice.phone);

            await sharePost('log_whatsapp', { invoice_id: cfg().invoiceId, phone: digits }).catch(() => {});

            if (choice.mode === 'web') {
                let copied = false;
                if (navigator.clipboard && window.ClipboardItem) {
                    try {
                        const pngBlob = await new Promise(r => canvas.toBlob(r, 'image/png'));
                        if (pngBlob) {
                            await navigator.clipboard.write([new ClipboardItem({ 'image/png': pngBlob })]);
                            copied = true;
                        }
                    } catch (e) { copied = false; }
                }
                triggerDownload(pdfBlob, pdfName);
                const waUrl = `https://web.whatsapp.com/send?phone=${encodeURIComponent(digits)}&text=${encodeURIComponent(choice.msg)}`;
                window.open(waUrl, '_blank');
                Swal.fire({
                    icon: 'success',
                    title: copied ? 'Invoice Copied & PDF Downloaded' : 'PDF Downloaded',
                    text: copied
                        ? 'Invoice copied. In WhatsApp press Ctrl+V to paste it, or attach the downloaded PDF, then press Send.'
                        : 'Clipboard copy was blocked by the browser. Attach the downloaded PDF in WhatsApp Web, then press Send.'
                });
            } else {
                const pdfFile = new File([pdfBlob], pdfName, { type: 'application/pdf' });
                if (navigator.canShare && navigator.canShare({ files: [pdfFile] })) {
                    Swal.close();
                    await navigator.share({ files: [pdfFile], text: choice.msg });
                } else {
                    triggerDownload(pdfBlob, pdfName);
                    const waUrl = `https://api.whatsapp.com/send?phone=${encodeURIComponent(digits)}&text=${encodeURIComponent(choice.msg)}`;
                    window.open(waUrl, '_blank');
                    Swal.fire({
                        icon: 'success',
                        title: 'WhatsApp Opened & PDF Downloaded',
                        text: 'Attach the downloaded PDF in WhatsApp if needed, then press Send.'
                    });
                }
            }
        } catch (e) {
            Swal.fire('Error', e.message || 'Could not prepare invoice.', 'error');
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        const shareMode = new URLSearchParams(window.location.search).get('share');
        if (shareMode === 'email' && cfg().canShare) {
            openInvoiceEmailModal();
        } else if (shareMode === 'whatsapp' && cfg().canShare) {
            openInvoiceWhatsAppModal();
        }
    });
})();
