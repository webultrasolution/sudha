GST Reconciliation page (vendor filed our bill in GSTR-1 or not). UI work only (backend is done). Do not commit.

How it works (zero API cost): every month accounts downloads GSTR-2B from the GST portal (JSON zip, JSON or Excel)
and uploads it here. Each vendor bill in the Purchase Register (approved vendor POs with vendor invoice no / date /
amount) is matched with the 2B by vendor GSTIN + invoice number. Late filing shows in a later month's 2B, so bills are
matched against all uploaded months.

Backend by Claude (do NOT edit): includes/gst_recon_functions.php, ajax/gst_recon.php. If you need more, write it in
your report.

Files you own: NEW modules/financials/gst_reconciliation.php; includes/header.php (add one menu link under Financials:
"GST Reconciliation", visible when canView('financials') or admin, $activePage 'gst_reconciliation'). Nothing else.
Page: include config/db.php, includes/functions.php, requirePermission('financials', 'view'), then includes/header.php
(its fetch wrapper adds the CSRF header to POSTs, FormData included). Never use header('Location') after header.php.

API: ajax/gst_recon.php
- GET action=meta -> {companies:[{id,name,gstin}], imports:[{id, our_gstin, company, return_period 'MMYYYY', source,
  file_name, line_count, created_at, uploaded_by}], from, to, fy_label (FY in header), can_edit, is_admin}
- GET action=report&from=&to=&entity_id= -> {
    bills:[{id, po_number, entity_id, vendor_id, vendor_name, vendor_gstin, vendor_invoice_no, bill_date, bill_value, gst,
            status, match:null|{doc_no, doc_date, doc_value, gst, return_period, supplier_filed_on, itc_available, how, value_diff}}],
    not_in_books:[{our_gstin, supplier_gstin, supplier_name, doc_no, doc_date, doc_value, gst, return_period, itc_available}],
    summary:{bills, matched, value_mismatch, probable, not_filed, no_gstin, no_2b, not_in_books, gst_at_risk, gst_matched},
    vendors:[{vendor_id, vendor_name, vendor_gstin, bills, matched, not_filed, issues, gst_at_risk}],
    months:{<our_gstin>:[return_period...]} }
  status: matched | value_mismatch | probable | not_filed | no_gstin | no_2b
  how (for match): number | number_tail (same number written differently) | value_date (same value, date within 7 days)
- GET action=export&from=&to=&entity_id= -> CSV download (use a normal link).
- POST action=import (FormData: file = .zip/.json/.xlsx, our_gstin optional, return_period optional 'MMYYYY')
  -> {success, message, import_id, our_gstin, company, return_period, lines, imports}. If the file does not say the
  company or month the message asks for it: then show the company + month selects and resend with them.
- POST action=delete_import (id) -> admin only.

Build:
1. Top: title "GST Reconciliation (GSTR-2B vs Purchase Register)", a one-line how-to ("Download GSTR-2B from GST portal
   > Returns > GSTR-2B > Download (JSON or Excel), upload it here every month").
2. Filters: company select (All + companies), From / To (default meta.from/to = header FY), quick buttons This month /
   Last month / This FY, Apply, Export CSV.
3. Upload card (only if can_edit): file input (.zip,.json,.xlsx), optional company + month (month picker -> MMYYYY),
   Upload button with loader; toast the message; refresh imports and the report.
   Below: "Uploaded months" chips per company (e.g. "Sep 2026 · 42 docs"); admin sees a small x to delete (confirm).
   Also show which months of the selected period are NOT uploaded yet (from months + the date range), in amber.
4. Summary cards: Filed (matched) count, Not filed by vendor (count + ₹gst_at_risk in red), Value differs, Probable,
   2B not uploaded (no_2b), Vendor GSTIN missing, In 2B but not in books. Clicking a card filters the table.
5. Tabs:
   a. "Bills" table: Status pill, PO No, Vendor (+GSTIN), Bill No / Date, Bill value, GST, 2B doc no / date / value,
      2B month, vendor filed on, ITC (Y/N). For value_mismatch show the difference; for probable say why (how).
      Status labels: matched "Filed", value_mismatch "Filed – value differs", probable "Probably filed – check number",
      not_filed "Not filed by vendor", no_2b "Upload 2B of this month", no_gstin "Vendor GSTIN missing" (link to the
      vendor's page modules/partners/vendor_view.php?id=vendor_id to add it).
   b. "Vendor follow-up": vendors table sorted by GST at risk; a WhatsApp button that opens wa.me with a ready text
      listing that vendor's not-filed bills (bill no, date, value) asking him to file GSTR-1. (No number on file -> just
      copy the text.)
   c. "In 2B, not in our books": not_in_books table (bills we have not entered).
6. Escape everything you put in HTML. Empty states for no uploads / no bills.

Do not change the database, do not edit backend files, do not commit. Test: upload works with a .json and an .xlsx,
filters, export, delete (admin). When done, send a short report: files changed, tests with actual results.
