Purchase Orders: correct & resubmit a rejected PO, reject reason required, delete only for admin. UI work only
(backend is done). Do not commit.

Backend by Claude (do NOT edit): includes/po_workflow_functions.php, ajax/po_workflow.php, ajax/approve_entity.php,
and the two POST handlers at the top of modules/financials/purchase_orders.php (delete / resubmit, lines 1-40).
If you need more from the backend, write it in your report.

Rules now (already enforced by the backend):
- Admin rejects a PO -> reason is required; PO gets approval_status 'rejected' and status 'draft' (no longer 'cancelled').
- A rejected PO can be corrected by its maker, a Financials-edit user or admin: change each line's period (start/end)
  and amount, then it goes back to 'pending_approval' in admin's Approvals queue; purchase_orders.revision_count + 1.
- Delete: admin only; not allowed when the vendor invoice is approved or the PO is paid. The PO goes to Trash
  (Admin > Trash can restore it). Non-admin calls get 403.

API: ajax/po_workflow.php (POST needs CSRF; header.php's fetch wrapper adds it)
- GET action=get&id=PO_ID -> {po:{id, po_number, type, po_date, status, approval_status, rejection_reason, revision_count,
  vendor_name, vendor_gstin, remarks, created_by_name, po_amount, cgst_amount, sgst_amount, igst_amount, total_amount},
  items:[{id, site_id, site_code, site_name, description, start_date, end_date, days, monthly_rate, cost}],
  can_rectify, rectify_block, can_delete, delete_block}
- POST JSON {action:'rectify', id, items:[{id, start_date:'YYYY-MM-DD', end_date, cost}], remarks?, note?}
  -> {success, message, po_number, revision, po_amount, total_amount, changes[]}; errors come as {success:false, message}
- POST action=delete&id=PO_ID -> admin only -> {success, message}

Files you own: modules/financials/purchase_orders.php (only the page below the PHP POST handlers: table + JS),
modules/admin/approvals.php. Nothing else.

Build:
1. purchase_orders.php list
   a. Rejected PO (approval_status 'rejected'): keep the red "Rejected" badge + Reason; add a button
      "Correct & Resubmit" (fa-redo) in Actions, shown when the user is admin, or canEdit('financials'),
      or $_SESSION['user_id'] == $p['created_by'].
      Click -> modal: load GET action=get; show PO no, vendor, reason "Admin: <rejection_reason>" (red box);
      a table of lines: site code + name, Start date, End date, Amount (inputs), days auto (end - start + 1);
      Remarks textarea (prefilled), optional "Note for admin"; live Base / GST / Total preview
      (GST pattern from the PO: igst>0 -> 18% IGST, cgst>0 -> 9%+9%, else none). Button "Resubmit for approval"
      -> POST rectify; toast message; reload. If can_rectify is false show rectify_block and no button.
   b. When revision_count > 0 show a small grey chip "Rev N" under the PO number.
   c. Delete (trash) button: only when $_SESSION['user_role'] === 'admin' (not canDelete), and not when
      vendor_invoice_approval_status is 'approved' or status is 'paid'. Confirm: "Are you sure you want to delete
      this PO? It moves to Trash and can be restored." -> POST ajax/po_workflow.php action=delete; show message.
      Replace the old deletePO() call to the page with this API.
   d. The old resubmitPO() JS can be removed or pointed to the modal.
2. approvals.php
   a. rejectEntity(): for entity 'purchase_order' the reason is required (Swal inputValidator: "Write the reason,
      so the PO can be corrected"); placeholder "Reason for rejection (required)". Other entities stay as they are.
   b. In the pending PO card, when revision_count > 0 show "Resubmitted · Rev N".
3. Escape everything you print. Mobile: the modal table must scroll sideways.

Test locally: as admin reject a PO without reason (blocked) and with reason; as the maker correct the period and
amount and resubmit (back in Approvals, Rev 1); non-admin sees no delete button; admin delete -> PO appears in
Admin > Trash; paid / invoice-approved PO shows no delete. Clean up any test POs you create (also from Trash).
Do not change the database, do not edit backend files, do not commit. Report: files changed, tests with actual results.
