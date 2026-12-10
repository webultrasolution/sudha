/**
 * Campaign & Booking Attachments / Confirmation Manager
 * Unified modal for Campaign Confirmation, Tax Invoice generation, PO & Date editing, and Multi-file attachments.
 */

window.toggleConfFieldsGlobal = function() {
    const typeEl = document.getElementById('confirmation_type');
    if (!typeEl) return;
    const type = typeEl.value;
    const poFields = document.getElementById('po_fields');
    const emailFields = document.getElementById('email_fields');
    if (poFields) poFields.style.display = type === 'po' ? 'block' : 'none';
    if (emailFields) emailFields.style.display = type === 'email' ? 'block' : 'none';
};

function openInvoicePopup(bookingId) {
    Swal.fire({
        title: 'Loading Details...',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_booking_attachments.php?action=get&booking_id=' + bookingId;
            fetch(ajaxUrl)
                .then(r => r.json())
                .then(data => {
                    if (!data.success) {
                        Swal.fire('Error', data.message || 'Could not load booking details', 'error');
                        return;
                    }
                    renderInvoiceConfirmationModal(data);
                })
                .catch(err => {
                    Swal.fire('Error', 'Network error while loading booking details.', 'error');
                });
        }
    });
}

function openAttachmentsModal(bookingId) {
    openInvoicePopup(bookingId);
}

function renderInvoiceConfirmationModal(data) {
    const bookingId = data.booking_id;
    const bookingNumber = data.booking_number;
    const campaignName = data.campaign_name;
    const clientName = data.client_name;
    const confType = data.confirmation_type || 'po';
    const poNo = data.customer_po_no || '';
    const poDate = data.customer_po_date || '';
    const emailDate = data.email_date || '';
    const selectedGstin = data.billing_gstin || '';
    const gsts = data.client_gsts || [];
    const existingInvoice = data.existing_invoice;
    const isEditMode = existingInvoice !== null;
    const quotationEnabled = !!data.quotation_enabled;
    const existingBillKind = (existingInvoice && existingInvoice.bill_kind) ? existingInvoice.bill_kind : 'tax';
    const initialBillKind = quotationEnabled ? existingBillKind : 'tax';
    const nextInvNo = data.next_invoice_number || '';
    const nextQtnNo = data.next_quotation_number || '';
    const lastInvLabel = data.last_invoice_number ? `(Last Used: ${data.last_invoice_number})` : '';
    const lastQtnLabel = data.last_quotation_number ? `(Last Used: ${data.last_quotation_number})` : '';
    const getNumberForKind = (kind) => {
        if (isEditMode && existingBillKind === kind) {
            return existingInvoice.invoice_number || '';
        }
        return kind === 'quotation' ? nextQtnNo : nextInvNo;
    };
    const invNo = getNumberForKind(initialBillKind);
    const invDate = isEditMode ? existingInvoice.invoice_date : new Date().toLocaleDateString('en-CA');
    const attachments = data.attachments || [];
    const hasExistingAtt = attachments.length > 0;
    const isAdmin = data.is_admin || window.IS_ADMIN;

    // Bill Type Dropdown HTML (only when quotation_enabled)
    let billTypeHtml = '';
    if (quotationEnabled) {
        billTypeHtml = `
            <div style="margin-bottom: 0.85rem;">
                <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">BILL TYPE</label>
                <select id="invoice_bill_kind" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;" onchange="window.toggleBillKindFields()">
                    <option value="tax" ${initialBillKind === 'tax' ? 'selected' : ''}>Tax Invoice (GST)</option>
                    <option value="quotation" ${initialBillKind === 'quotation' ? 'selected' : ''}>Quotation (Non-GST)</option>
                </select>
            </div>
        `;
    }

    // GSTIN Dropdown HTML if multiple GSTINs
    let gstinHtml = '';
    if (gsts && gsts.length > 1) {
        let optHtml = '';
        gsts.forEach(g => {
            const isSel = (selectedGstin === g.gstin) ? 'selected' : '';
            optHtml += `<option value="${g.gstin}" ${isSel}>${g.gstin} - ${g.state}</option>`;
        });
        gstinHtml = `
            <div id="billing_gstin_group" style="margin-bottom: 0.85rem; ${initialBillKind === 'quotation' ? 'display:none;' : ''}">
                <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">BILLING GSTIN / STATE</label>
                <select id="invoice_billing_gstin" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                    ${optHtml}
                </select>
            </div>
        `;
    }

    // Existing Attachments list HTML (if any)
    let attachedFilesHtml = '';
    if (attachments.length > 0) {
        attachedFilesHtml = `
            <div style="margin-bottom: 0.85rem;">
                <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">
                    CURRENT ATTACHMENTS (${attachments.length})
                </label>
                <div style="display: flex; flex-direction: column; gap: 0.4rem; max-height: 140px; overflow-y: auto; padding-right: 4px;">
        `;
        attachments.forEach(att => {
            let iconClass = 'fa-file';
            let iconColor = '#64748b';
            let iconBg = '#f1f5f9';
            if (att.ext === 'pdf') { iconClass = 'fa-file-pdf'; iconColor = '#ef4444'; iconBg = '#fef2f2'; }
            else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(att.ext)) { iconClass = 'fa-file-image'; iconColor = '#0284c7'; iconBg = '#f0f9ff'; }
            else if (['xls', 'xlsx', 'csv'].includes(att.ext)) { iconClass = 'fa-file-excel'; iconColor = '#10b981'; iconBg = '#ecfdf5'; }
            else if (['doc', 'docx'].includes(att.ext)) { iconClass = 'fa-file-word'; iconColor = '#2563eb'; iconBg = '#eff6ff'; }

            attachedFilesHtml += `
                <div style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0.4rem 0.65rem;">
                    <div style="display: flex; align-items: center; gap: 0.5rem; overflow: hidden;">
                        <div style="width: 26px; height: 26px; border-radius: 6px; background: ${iconBg}; color: ${iconColor}; display: flex; align-items: center; justify-content: center; font-size: 0.85rem; flex-shrink: 0;">
                            <i class="fas ${iconClass}"></i>
                        </div>
                        <a href="${att.full_url}" target="_blank" style="font-weight: 700; font-size: 0.78rem; color: #0f172a; text-decoration: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 210px;" title="${att.filename}">
                            ${att.filename}
                        </a>
                    </div>
                    <div style="display: flex; align-items: center; gap: 4px; flex-shrink: 0;">
                        <a href="${att.full_url}" target="_blank" style="background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; padding: 2px 7px; border-radius: 4px; font-size: 0.7rem; font-weight: 700; text-decoration: none;">
                            <i class="fas fa-external-link-alt"></i>
                        </a>
                        ${isAdmin ? `<button type="button" onclick="deleteBookingAttachmentInsideModal(${bookingId}, '${att.path.replace(/'/g, "\\'")}')" style="background: #fef2f2; color: #ef4444; border: 1px solid #fecaca; padding: 2px 6px; border-radius: 4px; font-size: 0.7rem; cursor: pointer;"><i class="fas fa-trash"></i></button>` : ''}
                    </div>
                </div>
            `;
        });
        attachedFilesHtml += `
                </div>
            </div>
        `;
    }

    window.toggleBillKindFields = function () {
        const sel = document.getElementById('invoice_bill_kind');
        const kind = sel ? sel.value : 'tax';
        const isQtn = kind === 'quotation';
        const numLabel = document.getElementById('custom_invoice_number_label');
        const numInput = document.getElementById('custom_invoice_number');
        const dateLabel = document.getElementById('custom_invoice_date_label');
        const gstinGroup = document.getElementById('billing_gstin_group');
        const confirmBtn = Swal.getConfirmButton();

        if (numLabel) {
            numLabel.textContent = isQtn
                ? `QUOTATION NUMBER ${lastQtnLabel}`.trim()
                : `INVOICE NUMBER ${lastInvLabel}`.trim();
        }
        if (numInput) {
            numInput.value = getNumberForKind(kind);
            numInput.placeholder = isQtn ? 'SCA/QTN/26-27/001' : 'SCR/26-27/001';
        }
        if (dateLabel) {
            dateLabel.textContent = isQtn ? 'QUOTATION DATE' : 'INVOICE DATE';
        }
        if (gstinGroup) {
            gstinGroup.style.display = isQtn ? 'none' : 'block';
        }
        if (confirmBtn) {
            confirmBtn.textContent = isQtn ? 'Save & Generate Quotation' : 'Save & Generate Invoice';
        }
    };

    Swal.fire({
        title: '<div style="font-size: 1.55rem; font-weight: 800; color: #334155; margin-top: 0.25rem;">Campaign Confirmation</div>',
        width: '460px',
        html: `
            <div style="text-align: left; padding: 0.25rem 0.1rem 0;">
                ${billTypeHtml}
                ${gstinHtml}

                <div style="margin-bottom: 0.85rem;">
                    <label id="custom_invoice_number_label" style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">${initialBillKind === 'quotation' ? `QUOTATION NUMBER ${lastQtnLabel}`.trim() : `INVOICE NUMBER ${lastInvLabel}`.trim()}</label>
                    <input id="custom_invoice_number" value="${invNo}" placeholder="${initialBillKind === 'quotation' ? 'SCA/QTN/26-27/001' : 'SCR/26-27/001'}" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #93c5fd; border-radius: 8px; font-size: 0.95rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                </div>

                <div style="margin-bottom: 0.85rem;">
                    <label id="custom_invoice_date_label" style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">${initialBillKind === 'quotation' ? 'QUOTATION DATE' : 'INVOICE DATE'}</label>
                    <input id="custom_invoice_date" type="date" value="${invDate}" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                </div>

                <div style="margin-bottom: 0.85rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">CONFIRMATION TYPE</label>
                    <select id="confirmation_type" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;" onchange="window.toggleConfFieldsGlobal()">
                        <option value="po" ${confType === 'po' ? 'selected' : ''}>Customer Purchase Order (PO)</option>
                        <option value="email" ${confType === 'email' ? 'selected' : ''}>Email Confirmation</option>
                    </select>
                </div>

                <div id="po_fields" style="${confType === 'po' ? 'display:block;' : 'display:none;'}">
                    <div style="margin-bottom: 0.85rem;">
                        <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">CUSTOMER PO NUMBER</label>
                        <input id="customer_po_no" value="${poNo}" placeholder="Enter PO ID" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                    </div>
                    
                    <div style="margin-bottom: 0.85rem;">
                        <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">PO DATE</label>
                        <input id="customer_po_date" type="date" value="${poDate}" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                    </div>
                </div>

                <div id="email_fields" style="${confType === 'email' ? 'display:block;' : 'display:none;'}">
                    <div style="margin-bottom: 0.85rem;">
                        <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">EMAIL CONFIRMATION DATE</label>
                        <input id="email_date" type="date" value="${emailDate}" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                    </div>
                </div>

                ${attachedFilesHtml}
                
                <div style="margin-bottom: 0.5rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">UPLOAD ATTACHMENT(S) (PDF, Images, Word, Excel, CSV)</label>
                    <div style="border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 6px 10px; background: #ffffff;">
                        <input id="customer_po_file" type="file" accept=".pdf,image/*,.doc,.docx,.xls,.xlsx,.csv" multiple style="width: 100%; box-sizing: border-box; font-size: 0.88rem; color: #475569; border: none; background: transparent; cursor: pointer;">
                    </div>
                    <small style="color: #64748b; font-size: 0.72rem; display: block; margin-top: 4px;">Hold Ctrl / Shift to select multiple files.</small>
                </div>
            </div>
        `,
        focusConfirm: false,
        showCancelButton: true,
        confirmButtonText: initialBillKind === 'quotation' ? 'Save & Generate Quotation' : 'Save & Generate Invoice',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#6366f1',
        cancelButtonColor: '#64748b',
        customClass: {
            confirmButton: 'swal2-styled',
            cancelButton: 'swal2-styled'
        },
        preConfirm: () => {
            const type = document.getElementById('confirmation_type').value;
            const po_no = document.getElementById('customer_po_no') ? document.getElementById('customer_po_no').value.trim() : '';
            const po_date = document.getElementById('customer_po_date') ? document.getElementById('customer_po_date').value : '';
            const email_date = document.getElementById('email_date') ? document.getElementById('email_date').value : '';
            const po_file_input = document.getElementById('customer_po_file');
            const po_files = po_file_input ? po_file_input.files : [];
            const billKindEl = document.getElementById('invoice_bill_kind');
            const billKind = billKindEl ? billKindEl.value : 'tax';
            const customInvoiceNo = document.getElementById('custom_invoice_number').value.trim();
            const customInvoiceDate = document.getElementById('custom_invoice_date').value;

            if (!customInvoiceNo) {
                Swal.showValidationMessage(billKind === 'quotation' ? 'Quotation Number is mandatory' : 'Invoice Number is mandatory');
                return false;
            }

            if (type === 'po') {
                if (!po_no) { Swal.showValidationMessage(`Customer PO Number is mandatory`); return false; }
                if (!po_date) { Swal.showValidationMessage(`PO Date is mandatory`); return false; }
            }
            if (type === 'email') {
                if (!email_date) { Swal.showValidationMessage(`Email Confirmation Date is mandatory`); return false; }
            }
            if (!hasExistingAtt && !isEditMode && (!po_files || po_files.length === 0)) {
                Swal.showValidationMessage(`Please upload at least one attachment`);
                return false;
            }

            let formData = new FormData();
            formData.append('booking_id', bookingId);
            formData.append('bill_kind', billKind);
            formData.append('confirmation_type', type);
            formData.append('customer_po_no', po_no);
            formData.append('customer_po_date', po_date);
            formData.append('email_date', email_date);
            formData.append('custom_invoice_number', customInvoiceNo);
            formData.append('custom_invoice_date', customInvoiceDate);
            
            if (po_files && po_files.length > 0) {
                for (let i = 0; i < po_files.length; i++) {
                    formData.append('customer_po_file[]', po_files[i]);
                }
            }
            
            const billingGstinSelect = document.getElementById('invoice_billing_gstin');
            if (billingGstinSelect && billKind !== 'quotation') {
                formData.append('billing_gstin', billingGstinSelect.value);
            }

            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/upload_customer_po.php';
            return fetch(ajaxUrl, {
                method: 'POST',
                body: formData
            }).then(response => response.json())
                .then(respData => {
                    if (!respData.success) {
                        throw new Error(respData.message || 'Operation failed');
                    }
                    return respData;
                }).catch(error => {
                    Swal.showValidationMessage(error.message || 'Request failed');
                });
        }
    }).then((result) => {
        if (result.isConfirmed) {
            const resp = result.value;
            const savedKind = resp.bill_kind || (document.getElementById('invoice_bill_kind') ? document.getElementById('invoice_bill_kind').value : initialBillKind);
            const isQtn = savedKind === 'quotation';
            if (resp.approval_status === 'pending_approval' && !resp.is_admin) {
                Swal.fire({
                    icon: 'success',
                    title: 'Approval Sent to Admin!',
                    text: isQtn ? 'Quotation saved and sent for admin approval.' : 'Invoice saved and sent for admin approval.',
                    confirmButtonColor: '#10b981'
                }).then(() => {
                    location.reload();
                });
            } else {
                if (!isEditMode) {
                    const invoiceViewUrl = (window.BASE_URL || '../../') + `modules/operations/generate_invoice.php?booking_id=${bookingId}`;
                    window.open(invoiceViewUrl, '_blank');
                }
                Swal.fire({
                    icon: 'success',
                    title: isQtn ? 'Quotation saved' : 'Invoice saved',
                    timer: 1500,
                    showConfirmButton: false
                }).then(() => {
                    location.reload();
                });
            }
        }
    });
}

function deleteBookingAttachmentInsideModal(bookingId, filePath) {
    Swal.fire({
        title: 'Delete Attachment?',
        text: 'Are you sure you want to remove this attached file?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Delete'
    }).then(res => {
        if (res.isConfirmed) {
            let formData = new FormData();
            formData.append('action', 'delete');
            formData.append('booking_id', bookingId);
            formData.append('file_path', filePath);

            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_booking_attachments.php';
            fetch(ajaxUrl, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    openInvoicePopup(bookingId);
                } else {
                    Swal.fire('Error', data.message || 'Failed to delete attachment', 'error');
                }
            })
            .catch(err => {
                Swal.fire('Error', 'Network error during deletion', 'error');
            });
        }
    });
}

function showInvoiceAttachments(files, invoiceNo, bookingId) {
    if (!files || files.length === 0) {
        if (bookingId) {
            openInvoicePopup(bookingId);
        }
        return;
    }
    if (typeof files === 'string') {
        try { files = JSON.parse(files); } catch (e) { files = [files]; }
    }
    if (!Array.isArray(files)) {
        files = [files];
    }
    if (files.length === 1 && (!bookingId || !window.IS_ADMIN)) {
        const url = (files[0].indexOf('http') === 0) ? files[0] : ((window.BASE_URL || '../../') + files[0]);
        window.open(url, '_blank');
        return;
    }

    let listHtml = '<div style="display: flex; flex-direction: column; gap: 0.5rem; text-align: left; max-height: 300px; overflow-y: auto; padding-right: 4px;">';
    files.forEach((f, idx) => {
        const url = (f.indexOf('http') === 0) ? f : ((window.BASE_URL || '../../') + f);
        const name = f.split('/').pop();
        const ext = name.split('.').pop().toLowerCase();
        let iconClass = 'fa-file';
        let iconColor = '#64748b';
        let iconBg = '#f1f5f9';
        if (ext === 'pdf') { iconClass = 'fa-file-pdf'; iconColor = '#ef4444'; iconBg = '#fef2f2'; }
        else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) { iconClass = 'fa-file-image'; iconColor = '#0284c7'; iconBg = '#f0f9ff'; }
        else if (['xls', 'xlsx', 'csv'].includes(ext)) { iconClass = 'fa-file-excel'; iconColor = '#10b981'; iconBg = '#ecfdf5'; }
        else if (['doc', 'docx'].includes(ext)) { iconClass = 'fa-file-word'; iconColor = '#2563eb'; iconBg = '#eff6ff'; }

        listHtml += `
            <a href="${url}" target="_blank" style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0.6rem 0.85rem; text-decoration: none; color: inherit; transition: all 0.2s;" onmouseover="this.style.borderColor='#3b82f6'; this.style.background='#f8fafc';" onmouseout="this.style.borderColor='#e2e8f0'; this.style.background='#ffffff';">
                <div style="display: flex; align-items: center; gap: 0.75rem; overflow: hidden;">
                    <div style="width: 32px; height: 32px; border-radius: 6px; background: ${iconBg}; color: ${iconColor}; display: flex; align-items: center; justify-content: center; font-size: 1rem; flex-shrink: 0;">
                        <i class="fas ${iconClass}"></i>
                    </div>
                    <div style="overflow: hidden;">
                        <div style="font-weight: 700; font-size: 0.82rem; color: #0f172a; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;">
                            ${name}
                        </div>
                        <div style="font-size: 0.7rem; color: #94a3b8; font-weight: 600; text-transform: uppercase;">
                            ${ext} Document
                        </div>
                    </div>
                </div>
                <div style="color: #2563eb; font-size: 0.8rem; flex-shrink: 0;">
                    <i class="fas fa-external-link-alt"></i>
                </div>
            </a>
        `;
    });
    listHtml += '</div>';

    let adminManageHtml = '';
    if (bookingId && (window.IS_ADMIN || typeof openInvoicePopup === 'function')) {
        adminManageHtml = `
            <div style="margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end;">
                <button type="button" onclick="openInvoicePopup(${bookingId})" style="background: #4f46e5; color: white; border: none; padding: 6px 14px; border-radius: 8px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-edit"></i> Edit Invoice / PO & Files (Admin)
                </button>
            </div>
        `;
    }

    Swal.fire({
        title: `<div style="font-size: 1.1rem; font-weight: 800; color: #0f172a; text-align: left; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-paperclip" style="color: #2563eb;"></i> Attached Files (${files.length})
        </div>`,
        html: `
            <div style="text-align: left; font-size: 0.78rem; color: #64748b; margin-bottom: 0.75rem;">
                Documents attached to <strong>${invoiceNo || 'Booking'}</strong>:
            </div>
            ${listHtml}
            ${adminManageHtml}
        `,
        showConfirmButton: false,
        showCloseButton: true,
        width: '500px'
    });
}

/**
 * =========================================================================
 * VENDOR PURCHASE ORDER (PO) INVOICE & ATTACHMENTS CRUD MANAGER (ADMIN)
 * =========================================================================
 */

function openVendorInvoiceModal(poId) {
    Swal.fire({
        title: 'Loading PO Details...',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_po_invoice.php?action=get&po_id=' + poId;
            fetch(ajaxUrl)
                .then(r => r.json())
                .then(data => {
                    if (!data.success) {
                        Swal.fire('Error', data.message || 'Could not load PO details', 'error');
                        return;
                    }
                    renderVendorInvoiceModal(data);
                })
                .catch(err => {
                    Swal.fire('Error', 'Network error while loading PO details.', 'error');
                });
        }
    });
}

function renderVendorInvoiceModal(data) {
    const poId = data.po_id;
    const poNumber = data.po_number;
    const vendorName = data.vendor_name;
    const campaignName = data.campaign_name;
    const invNo = data.vendor_invoice_no || '';
    const invDate = data.vendor_invoice_date || new Date().toLocaleDateString('en-CA');
    const invAmount = data.vendor_invoice_amount || data.total_amount || 0;
    const attachments = data.attachments || [];
    const isAdmin = data.is_admin || window.IS_ADMIN;
    const isApproved = data.vendor_invoice_status === 'approved';

    // Existing Attachments list HTML (if any)
    let attachedFilesHtml = '';
    if (attachments.length > 0) {
        attachedFilesHtml = `
            <div style="margin-bottom: 0.85rem;">
                <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">
                    CURRENT ATTACHMENTS (${attachments.length})
                </label>
                <div style="display: flex; flex-direction: column; gap: 0.4rem; max-height: 140px; overflow-y: auto; padding-right: 4px;">
        `;
        attachments.forEach(att => {
            let iconClass = 'fa-file';
            let iconColor = '#64748b';
            let iconBg = '#f1f5f9';
            if (att.ext === 'pdf') { iconClass = 'fa-file-pdf'; iconColor = '#ef4444'; iconBg = '#fef2f2'; }
            else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(att.ext)) { iconClass = 'fa-file-image'; iconColor = '#0284c7'; iconBg = '#f0f9ff'; }
            else if (['xls', 'xlsx', 'csv'].includes(att.ext)) { iconClass = 'fa-file-excel'; iconColor = '#10b981'; iconBg = '#ecfdf5'; }
            else if (['doc', 'docx'].includes(att.ext)) { iconClass = 'fa-file-word'; iconColor = '#2563eb'; iconBg = '#eff6ff'; }

            attachedFilesHtml += `
                <div style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0.4rem 0.65rem;">
                    <div style="display: flex; align-items: center; gap: 0.5rem; overflow: hidden;">
                        <div style="width: 26px; height: 26px; border-radius: 6px; background: ${iconBg}; color: ${iconColor}; display: flex; align-items: center; justify-content: center; font-size: 0.85rem; flex-shrink: 0;">
                            <i class="fas ${iconClass}"></i>
                        </div>
                        <a href="${att.full_url}" target="_blank" style="font-weight: 700; font-size: 0.78rem; color: #0f172a; text-decoration: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 210px;" title="${att.filename}">
                            ${att.filename}
                        </a>
                    </div>
                    <div style="display: flex; align-items: center; gap: 4px; flex-shrink: 0;">
                        <a href="${att.full_url}" target="_blank" style="background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; padding: 2px 7px; border-radius: 4px; font-size: 0.7rem; font-weight: 700; text-decoration: none;" title="View File">
                            <i class="fas fa-external-link-alt"></i>
                        </a>
                        ${isAdmin ? `<button type="button" onclick="deletePoAttachmentInsideModal(${poId}, ${att.id})" style="background: #fef2f2; color: #ef4444; border: 1px solid #fecaca; padding: 2px 6px; border-radius: 4px; font-size: 0.7rem; cursor: pointer;" title="Delete File"><i class="fas fa-trash"></i></button>` : ''}
                    </div>
                </div>
            `;
        });
        attachedFilesHtml += `
                </div>
            </div>
        `;
    }

    let resetInvoiceHtml = '';
    if (isAdmin && invNo) {
        resetInvoiceHtml = `
            <div style="margin-top: 1rem; padding-top: 0.6rem; border-top: 1px solid #f1f5f9; display: flex; justify-content: space-between; align-items: center;">
                <button type="button" onclick="clearPoInvoice(${poId})" style="background: none; border: none; color: #ef4444; font-size: 0.75rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; padding: 0;">
                    <i class="fas fa-trash-alt"></i> Clear / Reset Vendor Invoice
                </button>
            </div>
        `;
    }

    Swal.fire({
        title: `
            <div style="font-size: 1.4rem; font-weight: 800; color: #1e293b; margin-top: 0.25rem;">Vendor Invoice & Attachments</div>
            <div style="font-size: 0.78rem; color: #64748b; margin-top: 4px; font-weight: 600;">
                PO: <strong style="color:#0f172a;">${poNumber}</strong> &nbsp;•&nbsp; Vendor: <strong style="color:#0f172a;">${vendorName}</strong>
            </div>
        `,
        width: '460px',
        html: `
            <div style="text-align: left; padding: 0.25rem 0.1rem 0;">
                <div style="margin-bottom: 0.85rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">VENDOR INVOICE NUMBER *</label>
                    <input id="v_modal_inv_no" value="${invNo}" placeholder="e.g. 040/SAA/26-27" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #93c5fd; border-radius: 8px; font-size: 0.95rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                </div>

                <div style="margin-bottom: 0.85rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">VENDOR INVOICE DATE *</label>
                    <input id="v_modal_inv_date" type="date" value="${invDate}" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.92rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                </div>

                <div style="margin-bottom: 0.85rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">INVOICE AMOUNT (₹) *</label>
                    <input id="v_modal_inv_amount" type="number" step="0.01" value="${invAmount}" placeholder="e.g. 9440.00" style="width: 100%; box-sizing: border-box; height: 42px; padding: 6px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 0.95rem; color: #1e293b; background: #ffffff; outline: none; font-family: inherit;">
                </div>

                ${attachedFilesHtml}
                
                <div style="margin-bottom: 0.5rem;">
                    <label style="display:block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.02em; margin-bottom: 5px;">
                        UPLOAD ATTACHMENT(S) (PDF, Images, Word, Excel, CSV) ${attachments.length === 0 ? '<span style="color:#ef4444; font-size: 0.95rem;">*</span>' : ''}
                    </label>
                    <div style="border: 1.5px solid ${attachments.length === 0 ? '#fca5a5' : '#cbd5e1'}; border-radius: 8px; padding: 6px 10px; background: #ffffff;">
                        <input id="v_modal_po_files" type="file" accept=".pdf,image/*,.doc,.docx,.xls,.xlsx,.csv" multiple style="width: 100%; box-sizing: border-box; font-size: 0.88rem; color: #475569; border: none; background: transparent; cursor: pointer;">
                    </div>
                    ${attachments.length === 0 
                        ? '<small style="color: #dc2626; font-size: 0.73rem; font-weight: 700; display: block; margin-top: 4px;">* Attachment is required. Please upload at least 1 invoice file / scan.</small>' 
                        : '<small style="color: #64748b; font-size: 0.72rem; display: block; margin-top: 4px;">Hold Ctrl / Shift to select multiple files.</small>'}
                </div>

                ${resetInvoiceHtml}
            </div>
        `,
        focusConfirm: false,
        showCancelButton: true,
        confirmButtonText: isAdmin ? 'Save & Update Invoice' : 'Submit for Approval',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#4f46e5',
        cancelButtonColor: '#64748b',
        customClass: {
            confirmButton: 'swal2-styled',
            cancelButton: 'swal2-styled'
        },
        preConfirm: () => {
            const no = document.getElementById('v_modal_inv_no').value.trim();
            const dt = document.getElementById('v_modal_inv_date').value;
            const amt = parseFloat(document.getElementById('v_modal_inv_amount').value);
            const fileInput = document.getElementById('v_modal_po_files');
            const files = fileInput ? fileInput.files : [];

            if (!no) { Swal.showValidationMessage('Vendor Invoice Number is required.'); return false; }
            if (!dt) { Swal.showValidationMessage('Vendor Invoice Date is required.'); return false; }
            if (!amt || amt <= 0) { Swal.showValidationMessage('Please enter a valid Invoice Amount.'); return false; }
            if (attachments.length === 0 && (!files || files.length === 0)) {
                Swal.showValidationMessage('Upload Attachment(s) is required. Please select at least one document/file.');
                return false;
            }

            let formData = new FormData();
            formData.append('action', 'save');
            formData.append('po_id', poId);
            formData.append('vendor_invoice_no', no);
            formData.append('vendor_invoice_date', dt);
            formData.append('vendor_invoice_amount', amt);

            if (files && files.length > 0) {
                for (let i = 0; i < files.length; i++) {
                    formData.append('attachments[]', files[i]);
                }
            }

            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_po_invoice.php';
            return fetch(ajaxUrl, {
                method: 'POST',
                body: formData
            }).then(r => r.json())
                .then(resp => {
                    if (!resp.success) {
                        throw new Error(resp.message || 'Operation failed');
                    }
                    return resp;
                }).catch(err => {
                    Swal.showValidationMessage(`Request failed: ${err.message || err}`);
                });
        }
    }).then(result => {
        if (result.isConfirmed) {
            Swal.fire({
                icon: 'success',
                title: 'Saved Successfully!',
                text: result.value.message || 'Vendor invoice updated.',
                timer: 1500,
                showConfirmButton: false
            }).then(() => {
                location.reload();
            });
        }
    });
}

function deletePoAttachmentInsideModal(poId, attId) {
    Swal.fire({
        title: 'Delete Attachment?',
        text: 'Are you sure you want to remove this attached file from the PO?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Delete'
    }).then(res => {
        if (res.isConfirmed) {
            let formData = new FormData();
            formData.append('action', 'delete_attachment');
            formData.append('po_id', poId);
            formData.append('attachment_id', attId);

            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_po_invoice.php';
            fetch(ajaxUrl, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    // Remove from DOM if present on po_view.php page
                    const rowEl = document.getElementById('att-item-' + attId);
                    if (rowEl) {
                        rowEl.remove();
                    }
                    
                    // Check if on po_view.php or inside modal
                    if (document.getElementById('v_modal_inv_no')) {
                        // Modal is open, reload modal
                        openVendorInvoiceModal(poId);
                    } else {
                        // On po_view page directly
                        Swal.fire({
                            icon: 'success',
                            title: 'Attachment Removed',
                            text: 'The attachment has been removed successfully.',
                            timer: 1200,
                            showConfirmButton: false
                        }).then(() => {
                            // Reload to refresh counters
                            location.reload();
                        });
                    }
                } else {
                    Swal.fire('Error', data.message || 'Failed to delete attachment', 'error');
                }
            })
            .catch(err => {
                Swal.fire('Error', 'Network error during deletion', 'error');
            });
        }
    });
}

function clearPoInvoice(poId) {
    Swal.fire({
        title: 'Reset Vendor Invoice?',
        text: 'This will remove the recorded vendor invoice number, date, and amount from this PO (Admin Only).',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Reset Invoice'
    }).then(res => {
        if (res.isConfirmed) {
            let formData = new FormData();
            formData.append('action', 'delete_invoice');
            formData.append('po_id', poId);

            const ajaxUrl = (window.BASE_URL || '../../') + 'ajax/manage_po_invoice.php';
            fetch(ajaxUrl, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Reset!', 'Vendor invoice details removed.', 'success').then(() => location.reload());
                } else {
                    Swal.fire('Error', data.message || 'Failed to clear invoice', 'error');
                }
            })
            .catch(err => {
                Swal.fire('Error', 'Network error during reset', 'error');
            });
        }
    });
}

function showPoAttachments(files, poNumber, poId) {
    if (!files || files.length === 0) {
        if (poId) {
            openVendorInvoiceModal(poId);
        }
        return;
    }
    if (typeof files === 'string') {
        try { files = JSON.parse(files); } catch (e) {
            files = files.indexOf('||') !== -1 ? files.split('||') : [files];
        }
    }
    if (!Array.isArray(files)) {
        files = [files];
    }
    if (files.length === 1 && (!poId || !window.IS_ADMIN)) {
        const url = (files[0].indexOf('http') === 0) ? files[0] : ((window.BASE_URL || '../../') + files[0]);
        window.open(url, '_blank');
        return;
    }

    let listHtml = '<div style="display: flex; flex-direction: column; gap: 0.5rem; text-align: left; max-height: 300px; overflow-y: auto; padding-right: 4px;">';
    files.forEach((f, idx) => {
        const url = (f.indexOf('http') === 0) ? f : ((window.BASE_URL || '../../') + f);
        const name = f.split('/').pop();
        const ext = name.split('.').pop().toLowerCase();
        let iconClass = 'fa-file';
        let iconColor = '#64748b';
        let iconBg = '#f1f5f9';
        if (ext === 'pdf') { iconClass = 'fa-file-pdf'; iconColor = '#ef4444'; iconBg = '#fef2f2'; }
        else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) { iconClass = 'fa-file-image'; iconColor = '#0284c7'; iconBg = '#f0f9ff'; }
        else if (['xls', 'xlsx', 'csv'].includes(ext)) { iconClass = 'fa-file-excel'; iconColor = '#10b981'; iconBg = '#ecfdf5'; }
        else if (['doc', 'docx'].includes(ext)) { iconClass = 'fa-file-word'; iconColor = '#2563eb'; iconBg = '#eff6ff'; }

        listHtml += `
            <a href="${url}" target="_blank" style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0.6rem 0.85rem; text-decoration: none; color: inherit; transition: all 0.2s;" onmouseover="this.style.borderColor='#3b82f6'; this.style.background='#f8fafc';" onmouseout="this.style.borderColor='#e2e8f0'; this.style.background='#ffffff';">
                <div style="display: flex; align-items: center; gap: 0.75rem; overflow: hidden;">
                    <div style="width: 32px; height: 32px; border-radius: 6px; background: ${iconBg}; color: ${iconColor}; display: flex; align-items: center; justify-content: center; font-size: 1rem; flex-shrink: 0;">
                        <i class="fas ${iconClass}"></i>
                    </div>
                    <div style="overflow: hidden;">
                        <div style="font-weight: 700; font-size: 0.82rem; color: #0f172a; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;">
                            ${name}
                        </div>
                        <div style="font-size: 0.7rem; color: #94a3b8; font-weight: 600; text-transform: uppercase;">
                            ${ext} Document
                        </div>
                    </div>
                </div>
                <div style="color: #2563eb; font-size: 0.8rem; flex-shrink: 0;">
                    <i class="fas fa-external-link-alt"></i>
                </div>
            </a>
        `;
    });
    listHtml += '</div>';

    let adminManageHtml = '';
    if (poId && window.IS_ADMIN) {
        adminManageHtml = `
            <div style="margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end;">
                <button type="button" onclick="openVendorInvoiceModal(${poId})" style="background: #4f46e5; color: white; border: none; padding: 6px 14px; border-radius: 8px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-edit"></i> Edit Invoice / Attachments (Admin)
                </button>
            </div>
        `;
    }

    Swal.fire({
        title: `<div style="font-size: 1.1rem; font-weight: 800; color: #0f172a; text-align: left; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-paperclip" style="color: #2563eb;"></i> Attached Files (${files.length})
        </div>`,
        html: `
            <div style="text-align: left; font-size: 0.78rem; color: #64748b; margin-bottom: 0.75rem;">
                Documents attached to <strong>${poNumber || 'Purchase Order'}</strong>:
            </div>
            ${listHtml}
            ${adminManageHtml}
        `,
        showConfirmButton: false,
        showCloseButton: true,
        width: '500px'
    });
}

