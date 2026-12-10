<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';

checkAuth();
requireRole('admin');
include_once __DIR__ . '/../../includes/image_upload_guard.php';

$message = '';
$error = '';

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();
        
        $activeEntity = getActiveEntity();
        
        // Fetch current settings for fallback
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Handle File Uploads (Logo, Signature, Letterhead)
        $uploadDir = __DIR__ . '/../../assets/images/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

        $logoVal = $activeEntity ? $activeEntity['logo'] : ($settings['company_logo'] ?? '');
        if (!empty($_FILES['company_logo']['name'])) {
            $newName = safeImageUploadName($_FILES['company_logo'], $activeEntity ? 'entity_' : 'logo_');
            if ($newName && move_uploaded_file($_FILES['company_logo']['tmp_name'], $uploadDir . $newName)) {
                $logoVal = $newName;
            }
        }

        $sigVal = $activeEntity ? $activeEntity['signature'] : ($settings['company_signature'] ?? '');
        if (!empty($_FILES['company_signature']['name'])) {
            $newName = safeImageUploadName($_FILES['company_signature'], $activeEntity ? 'entity_sig_' : 'sig_');
            if ($newName && move_uploaded_file($_FILES['company_signature']['tmp_name'], $uploadDir . $newName)) {
                $sigVal = $newName;
            }
        }

        $lhVal = $activeEntity ? $activeEntity['letterhead'] : ($settings['company_letterhead'] ?? '');
        if (!empty($_FILES['company_letterhead']['name'])) {
            $newName = safeImageUploadName($_FILES['company_letterhead'], $activeEntity ? 'entity_lh_' : 'lh_');
            if ($newName && move_uploaded_file($_FILES['company_letterhead']['tmp_name'], $uploadDir . $newName)) {
                $lhVal = $newName;
            }
        }

        if ($activeEntity) {
            // Update Entity details
            $stmt = $pdo->prepare("UPDATE entities SET name = ?, gstin = ?, pan = ?, address = ?, bank_details = ?, terms_conditions = ?, invoice_terms = ?, msme_number = ?, logo = ?, letterhead = ?, signature = ?, cin = ?, tan = ? WHERE id = ?");
            $stmt->execute([
                $_POST['company_name'] ?? '',
                $_POST['company_gstin'] ?? '',
                $_POST['company_pan'] ?? '',
                $_POST['company_address'] ?? '',
                $_POST['company_bank_details'] ?? '',
                $_POST['po_terms'] ?? '',
                $_POST['invoice_terms'] ?? '',
                $_POST['company_msme_number'] ?? '',
                $logoVal,
                $lhVal,
                $sigVal,
                $_POST['company_cin'] ?? '',
                $_POST['company_tan'] ?? '',
                $activeEntity['id']
            ]);

            // Update other global settings in settings table
            $stmtGlobal = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
            $globalKeys = ['company_city', 'company_phone', 'company_email', 'po_important_note'];
            foreach ($globalKeys as $key) {
                if (isset($_POST[$key])) {
                    $stmtGlobal->execute([$_POST[$key], $key]);
                }
            }
        } else {
            // Update everything in settings table
            $stmtGlobal = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
            foreach ($_POST as $key => $value) {
                if ($key !== 'submit') {
                    $stmtGlobal->execute([$value, $key]);
                }
            }
            // Execute file updates in settings
            $stmtGlobal->execute([$logoVal, 'company_logo']);
            $stmtGlobal->execute([$lhVal, 'company_letterhead']);
            $stmtGlobal->execute([$sigVal, 'company_signature']);
        }

        $pdo->commit();
        $message = "Settings updated successfully!";
    } catch (Exception $e) {
        $pdo->rollBack();
        $error = "Error updating settings: " . $e->getMessage();
    }
}

// Fetch current settings
$stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
$settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

// If active entity is set, override relevant fields
$activeEntity = getActiveEntity();
if ($activeEntity) {
    $settings['company_name'] = $activeEntity['name'];
    $settings['company_gstin'] = $activeEntity['gstin'];
    $settings['company_pan'] = $activeEntity['pan'];
    $settings['company_address'] = $activeEntity['address'];
    $settings['company_msme_number'] = $activeEntity['msme_number'];
    $settings['company_bank_details'] = $activeEntity['bank_details'];
    $settings['po_terms'] = $activeEntity['terms_conditions'];
    $settings['invoice_terms'] = $activeEntity['invoice_terms'];
    $settings['company_logo'] = $activeEntity['logo'];
    $settings['company_letterhead'] = $activeEntity['letterhead'];
    $settings['company_signature'] = $activeEntity['signature'];
    $settings['company_cin'] = $activeEntity['cin'];
    $settings['company_tan'] = $activeEntity['tan'];
}

$activePage = 'settings';
$pageTitle = $activeEntity ? 'Admin Settings - ' . htmlspecialchars($activeEntity['name']) : 'Global Admin Settings';
include_once __DIR__ . '/../../includes/header.php';
?>

<div style="max-width: 1000px; margin: 0 auto;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem;">
        <div>
            <h1 style="font-size: 1.75rem; font-weight: 800; color: #0f172a; margin: 0;">Admin Settings</h1>
            <p style="color: #64748b; margin-top: 0.25rem;">Manage company branding, contact details, and document defaults.</p>
        </div>
        <?php if ($message): ?>
            <div style="background: #dcfce7; color: #166534; padding: 0.75rem 1.5rem; border-radius: 12px; font-weight: 700; border: 1px solid #bbf7d0;">
                <i class="fas fa-check-circle"></i> <?php echo $message; ?>
            </div>
        <?php endif; ?>
    </div>

    <form method="POST" enctype="multipart/form-data">
        <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 2rem;">
            
            <!-- Company Information -->
            <div style="display: flex; flex-direction: column; gap: 2rem;">
                <div class="card" style="padding: 2rem; border-radius: 20px;">
                    <h3 style="font-size: 1.1rem; font-weight: 800; color: #0f172a; margin-bottom: 1.5rem; border-bottom: 1px solid #f1f5f9; padding-bottom: 1rem;">
                        <i class="fas fa-building" style="color: var(--primary);"></i> Company Profile
                    </h3>
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                        <div class="form-group">
                            <label>Company Display Name</label>
                            <input type="text" name="company_name" value="<?php echo htmlspecialchars($settings['company_name'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>GSTIN Number</label>
                            <input type="text" name="company_gstin" value="<?php echo htmlspecialchars($settings['company_gstin'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>PAN Number</label>
                            <input type="text" name="company_pan" value="<?php echo htmlspecialchars($settings['company_pan'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group" style="grid-column: span 2;">
                            <label>Registered Address</label>
                            <textarea name="company_address" rows="3"><?php echo htmlspecialchars($settings['company_address'] ?? ''); ?></textarea>
                        </div>
                        <div class="form-group">
                            <label>City & State</label>
                            <input type="text" name="company_city" value="<?php echo htmlspecialchars($settings['company_city'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>Contact Phone</label>
                            <input type="text" name="company_phone" value="<?php echo htmlspecialchars($settings['company_phone'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>Official Email</label>
                            <input type="email" name="company_email" value="<?php echo htmlspecialchars($settings['company_email'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label>MSME Number</label>
                            <input type="text" name="company_msme_number" value="<?php echo htmlspecialchars($settings['company_msme_number'] ?? ''); ?>" placeholder="e.g. UDYAM-WB-00-0000000">
                        </div>
                        <div class="form-group">
                            <label>CIN Number</label>
                            <input type="text" name="company_cin" value="<?php echo htmlspecialchars($settings['company_cin'] ?? ''); ?>" placeholder="e.g. U12345WB2026PTC123456">
                        </div>
                        <div class="form-group">
                            <label>TAN Number</label>
                            <input type="text" name="company_tan" value="<?php echo htmlspecialchars($settings['company_tan'] ?? ''); ?>" placeholder="e.g. CALS01234A">
                        </div>
                    </div>
                </div>

                <div class="card" style="padding: 2rem; border-radius: 20px;">
                    <h3 style="font-size: 1.1rem; font-weight: 800; color: #0f172a; margin-bottom: 1.5rem; border-bottom: 1px solid #f1f5f9; padding-bottom: 1rem;">
                        <i class="fas fa-file-contract" style="color: var(--primary);"></i> Document Preferences
                    </h3>
                    <p style="font-size: 0.85rem; color: #64748b; margin-bottom: 1.5rem;">These details will appear at the bottom of POs and Invoices.</p>
                    
                    <div class="form-group">
                        <label>Bank Account Details (for Invoices)</label>
                        <textarea name="company_bank_details" rows="3" placeholder="Account Name, Bank Name, A/c No, IFSC..."><?php echo htmlspecialchars($settings['company_bank_details'] ?? ''); ?></textarea>
                    </div>

                    <div class="form-group">
                        <label style="color: #ef4444;">PO Important Note (Red Box)</label>
                        <textarea name="po_important_note" rows="2"><?php echo htmlspecialchars($settings['po_important_note'] ?? ''); ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Purchase Order Terms & Conditions</label>
                        <textarea name="po_terms" rows="8"><?php echo htmlspecialchars($settings['po_terms'] ?? ''); ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Tax Invoice Terms & Conditions</label>
                        <textarea name="invoice_terms" rows="8"><?php echo htmlspecialchars($settings['invoice_terms'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Branding & Assets -->
            <div style="display: flex; flex-direction: column; gap: 2rem;">
                <div class="card" style="padding: 2rem; border-radius: 20px; text-align: center;">
                    <h3 style="font-size: 1rem; font-weight: 800; color: #0f172a; margin-bottom: 1.5rem; text-align: left;">
                        <i class="fas fa-palette" style="color: var(--primary);"></i> Logo Branding
                    </h3>
                    
                    <div style="margin-bottom: 1.5rem; padding: 1.5rem; background: #f8fafc; border: 2px dashed #e2e8f0; border-radius: 12px;">
                        <img src="<?php echo BASE_URL; ?>assets/images/<?php echo $settings['company_logo'] ?: 'placeholder.png'; ?>" 
                             style="max-width: 100%; max-height: 80px; object-fit: contain; margin-bottom: 1rem;" 
                             onerror="this.src='https://via.placeholder.com/200x80?text=NO+LOGO'">
                        <input type="file" name="company_logo" id="logo_input" style="display: none;" accept="image/*">
                        <button type="button" onclick="document.getElementById('logo_input').click()" class="btn" style="width: 100%; background: #f1f5f9; color: #475569; font-weight: 700; border: 1px solid #e2e8f0;">
                            Change Logo
                        </button>
                    </div>

                    <h3 style="font-size: 1rem; font-weight: 800; color: #0f172a; margin-bottom: 1.5rem; text-align: left; border-top: 1px solid #f1f5f9; padding-top: 1.5rem;">
                        <i class="fas fa-file-image" style="color: var(--primary);"></i> Full Letterhead
                    </h3>
                    
                    <div style="margin-bottom: 1.5rem; padding: 1rem; background: #f8fafc; border: 2px dashed #e2e8f0; border-radius: 12px;">
                        <?php 
                        $lh = $settings['company_letterhead'] ?? '';
                        if ($lh): ?>
                            <img src="<?php echo BASE_URL; ?>assets/images/<?php echo $lh; ?>" 
                                 style="max-width: 100%; max-height: 120px; object-fit: contain; margin-bottom: 1rem; border-radius: 4px;">
                        <?php else: ?>
                            <div style="height: 60px; display: flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 0.8rem; margin-bottom: 1rem;">
                                No letterhead uploaded
                            </div>
                        <?php endif; ?>
                        <input type="file" name="company_letterhead" id="lh_input" style="display: none;" accept="image/*">
                        <button type="button" onclick="document.getElementById('lh_input').click()" class="btn" style="width: 100%; background: #f1f5f9; color: #475569; font-weight: 700; border: 1px solid #e2e8f0;">
                            Change Letterhead
                        </button>
                    </div>

                    <h3 style="font-size: 1rem; font-weight: 800; color: #0f172a; margin-bottom: 1.5rem; text-align: left; border-top: 1px solid #f1f5f9; padding-top: 1.5rem;">
                        <i class="fas fa-signature" style="color: var(--primary);"></i> Digital Signature
                    </h3>
                    
                    <div style="margin-bottom: 1.5rem; padding: 1.5rem; background: #f8fafc; border: 2px dashed #e2e8f0; border-radius: 12px;">
                        <?php if (!empty($settings['company_signature'])): ?>
                            <img src="<?php echo BASE_URL; ?>assets/images/<?php echo $settings['company_signature']; ?>" 
                                 style="max-width: 100%; max-height: 60px; object-fit: contain; margin-bottom: 1rem;">
                        <?php else: ?>
                            <div style="height: 60px; display: flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 0.8rem; margin-bottom: 1rem;">
                                No signature uploaded
                            </div>
                        <?php endif; ?>
                        <input type="file" name="company_signature" id="sig_input" style="display: none;" accept="image/*">
                        <button type="button" onclick="document.getElementById('sig_input').click()" class="btn" style="width: 100%; background: #f1f5f9; color: #475569; font-weight: 700; border: 1px solid #e2e8f0;">
                            Upload Signature
                        </button>
                    </div>
                </div>

                <button type="submit" name="submit" class="btn btn-primary" style="width: 100%; padding: 1rem; font-size: 1.1rem; border-radius: 12px; box-shadow: 0 10px 15px -3px rgba(13, 148, 136, 0.2);">
                    <i class="fas fa-save"></i> Save All Settings
                </button>
            </div>

        </div>
    </form>

    <!-- Financial Year Settings (independent from company form) -->
    <div class="card" style="padding: 2rem; border-radius: 20px; margin-top: 2rem;" id="fySettingsCard">
        <h3 style="font-size: 1.1rem; font-weight: 800; color: #0f172a; margin: 0 0 1.25rem; border-bottom: 1px solid #f1f5f9; padding-bottom: 1rem;">
            <i class="fas fa-calendar-alt" style="color: var(--primary);"></i> Financial Year
        </h3>
        <div id="fyCardBody" style="color: #64748b; font-size: 0.9rem;">Loading financial year settings…</div>
    </div>
</div>

<script>
(function() {
    const FY_API = '<?php echo BASE_URL; ?>ajax/fy_settings.php';
    const escHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fyLabel = code => {
        if (!code || !/^\d{2}-\d{2}$/.test(code)) return code || '';
        const y1 = 2000 + parseInt(code.slice(0, 2), 10);
        return `FY ${y1}-${code.slice(3, 5)}`;
    };
    const nextFyCode = code => {
        if (!code || !/^\d{2}-\d{2}$/.test(code)) return '';
        const y1 = parseInt(code.slice(0, 2), 10) + 1;
        const y2 = (y1 + 1) % 100;
        return String(y1).padStart(2, '0') + '-' + String(y2).padStart(2, '0');
    };
    const toastFy = (icon, title) => {
        if (window.Swal) {
            Swal.fire({icon, title, toast: icon === 'success', position: icon === 'success' ? 'top-end' : 'center', timer: icon === 'success' ? 2200 : undefined, showConfirmButton: icon !== 'success'});
        } else {
            alert(title);
        }
    };

    function renderFyCard(d) {
        const body = document.getElementById('fyCardBody');
        const list = Array.isArray(d.list) ? d.list : [];
        const saved = d.saved_current || '';
        const nextCode = nextFyCode(d.last);
        const sysLabel = fyLabel(d.system);

        const opts = [`<option value="">Follow today's date (${escHtml(sysLabel)})</option>`]
            .concat(list.map(c => `<option value="${escHtml(c)}" ${c === saved ? 'selected' : ''}>${escHtml(fyLabel(c))}</option>`))
            .join('');

        const numRows = (d.numbering || []).length
            ? d.numbering.map(n => {
                const prefix = String(n.prefix || '').replace(/\{FY\}/g, n.financial_year || d.current || '');
                return `<tr>
                    <td style="padding: 0.5rem 0.65rem; border-bottom: 1px solid #f1f5f9; font-weight: 600; color: #0f172a;">${escHtml(n.module_key)}</td>
                    <td style="padding: 0.5rem 0.65rem; border-bottom: 1px solid #f1f5f9; font-family: monospace;">${escHtml(prefix)}</td>
                    <td style="padding: 0.5rem 0.65rem; border-bottom: 1px solid #f1f5f9; text-align: right; font-weight: 700;">${escHtml(n.next_value)}</td>
                </tr>`;
            }).join('')
            : `<tr><td colspan="3" style="padding: 0.75rem; text-align: center; color: #94a3b8;">No series started in ${escHtml(fyLabel(d.current))} yet — each will start at 1 on first use.</td></tr>`;

        body.innerHTML = `
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; align-items: start;">
                <div>
                    <div class="form-group" style="margin-bottom: 0.75rem;">
                        <label for="fyCurrentSelect">Company's current financial year</label>
                        <div style="display: flex; gap: 0.6rem; align-items: center;">
                            <select id="fyCurrentSelect" style="flex: 1; padding: 0.65rem 0.75rem; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 0.92rem; background: #fff;">${opts}</select>
                            <button type="button" id="fySaveBtn" class="btn btn-primary" style="padding: 0.65rem 1.1rem; border-radius: 8px; white-space: nowrap;">
                                <i class="fas fa-save"></i> Save
                            </button>
                        </div>
                    </div>
                    <p style="font-size: 0.8rem; color: #64748b; margin: 0 0 1.25rem; line-height: 1.45;">
                        Users start in this FY after login; new invoice / booking / PO numbers use the FY they are working in, and a new FY starts each series at 1.
                    </p>

                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 1rem;">
                        <div style="font-size: 0.75rem; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 0.35rem;">Financial years available</div>
                        <div style="font-size: 0.95rem; font-weight: 700; color: #0f172a; margin-bottom: 0.75rem;">
                            ${escHtml(fyLabel(d.first))} … ${escHtml(fyLabel(d.last))}
                        </div>
                        <button type="button" id="fyAddNextBtn" class="btn" style="background: #fff; color: #0f766e; border: 1px solid #99f6e4; font-weight: 700; padding: 0.55rem 0.95rem; border-radius: 8px;">
                            <i class="fas fa-plus"></i> Open next financial year (${escHtml(fyLabel(nextCode))})
                        </button>
                    </div>
                </div>

                <div>
                    <div style="font-size: 0.8rem; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 0.5rem;">
                        Numbering in ${escHtml(fyLabel(d.current))}
                    </div>
                    <div style="border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; background: #fff;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem;">
                            <thead style="background: #f8fafc;">
                                <tr>
                                    <th style="padding: 0.5rem 0.65rem; text-align: left; font-size: 0.72rem; color: #64748b; text-transform: uppercase;">Module</th>
                                    <th style="padding: 0.5rem 0.65rem; text-align: left; font-size: 0.72rem; color: #64748b; text-transform: uppercase;">Prefix</th>
                                    <th style="padding: 0.5rem 0.65rem; text-align: right; font-size: 0.72rem; color: #64748b; text-transform: uppercase;">Next No.</th>
                                </tr>
                            </thead>
                            <tbody>${numRows}</tbody>
                        </table>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('fySaveBtn').onclick = async () => {
            const btn = document.getElementById('fySaveBtn');
            btn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('action', 'save');
                fd.append('current', document.getElementById('fyCurrentSelect').value);
                const res = await fetch(FY_API, {method: 'POST', body: fd});
                const out = await res.json();
                if (!out.success) throw new Error(out.message || 'Failed to save financial year.');
                toastFy('success', out.message || 'Financial year settings saved.');
                renderFyCard(out);
            } catch (e) {
                toastFy('error', e.message || 'Failed to save.');
                btn.disabled = false;
            }
        };

        document.getElementById('fyAddNextBtn').onclick = async () => {
            const lbl = fyLabel(nextCode);
            if (window.Swal) {
                const r = await Swal.fire({
                    title: `Open ${lbl}?`,
                    text: 'This adds one more financial year at the end of the company list.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: `Open ${lbl}`
                });
                if (!r.isConfirmed) return;
            } else if (!confirm(`Open ${lbl}?`)) {
                return;
            }
            const btn = document.getElementById('fyAddNextBtn');
            btn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('action', 'save');
                fd.append('add_next', '1');
                const res = await fetch(FY_API, {method: 'POST', body: fd});
                const out = await res.json();
                if (!out.success) throw new Error(out.message || 'Failed to open next FY.');
                toastFy('success', out.message || `${lbl} opened.`);
                renderFyCard(out);
            } catch (e) {
                toastFy('error', e.message || 'Failed to open next FY.');
                btn.disabled = false;
            }
        };
    }

    fetch(FY_API + '?action=info')
        .then(r => r.json())
        .then(d => {
            if (!d.success) throw new Error(d.message || 'Could not load FY settings.');
            renderFyCard(d);
        })
        .catch(e => {
            const body = document.getElementById('fyCardBody');
            if (body) body.innerHTML = `<span style="color:#dc2626">${escHtml(e.message)}</span>`;
        });
})();
</script>

<style>
.card { background: white; border: 1px solid #f1f5f9; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); }
.form-group { margin-bottom: 1.25rem; }
.form-group label { display: block; font-size: 0.8rem; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 0.5rem; }
.form-group input, .form-group textarea { width: 100%; padding: 0.75rem; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 0.95rem; font-family: inherit; transition: all 0.2s; }
.form-group input:focus, .form-group textarea:focus { border-color: var(--primary); outline: none; box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.1); }
</style>

<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
