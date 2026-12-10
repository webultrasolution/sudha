Invoice share by Email (SMTP) and WhatsApp: UI work only (the backend is done). Do not commit.

Goal: from an invoice, send it to the client in one or two clicks.
- Email: goes through our SMTP to the client's email, with a ready message ("as per your requirement, please find
  attached ... Accounts Department, <company>") and ONLY the invoice PDF attached.
- WhatsApp: opens WhatsApp (Web on desktop, app on mobile) with the client's number and a ready message. The invoice
  is ready to paste (Ctrl+V) or attach.

Backend by Claude (do NOT edit): includes/invoice_share_functions.php, ajax/invoice_share.php. If you need more from the
API, write it in your report.

API: ajax/invoice_share.php. GET for reads, POST for writes. generate_invoice.php does NOT include header.php, so there is
no automatic CSRF header there: print the token in the page with
  <?php require_once __DIR__ . '/../../includes/csrf.php'; ?> const CSRF = <?php echo json_encode(CsrfToken::getToken()); ?>;
and send it as the X-CSRF-Token header (or a csrf_token field) on every POST.
Errors come back as {success:false, message} with HTTP 200: show the message.

GET action=info&invoice_id=N
  {invoice:{id, invoice_number, kind_label ("Tax Invoice" | "Quotation" | "RO Invoice"), is_quotation, invoice_date,
            total_amount, booking_id, booking_number, campaign_name, page_url},
   client:{id, name, contact_person, emails:[...], phone, whatsapp_number (e.g. "919830012345", or null)},
   defaults:{subject, message (plain text, several lines), whatsapp_text, pdf_name},
   history:[{channel ('email'|'whatsapp'), recipient, subject, status ('sent'|'failed'|'opened'), error, sent_at, sent_by_name}]}
  Invoices that are pending approval or rejected are refused with a message (they must not reach a client).

POST action=send_email
  invoice_id, to (comma separated, up to 5), subject, message (plain text; the server keeps line breaks and escapes it),
  pdf_base64 (the invoice PDF, required; "data:application/pdf;base64," prefix is fine), pdf_name
  -> {success, message, sent:[...], failed:[...], history}
  It can take 10-30 seconds: show a loader and disable the button.

POST action=log_whatsapp
  invoice_id, phone -> {success, whatsapp_number, history}. Call it when the user opens WhatsApp (it records the share).

GET action=last_sent&ids=1,2,3 -> {last_sent:{"<invoice_id>":{channel, recipient, sent_at}}} (for invoice lists)

What to build (files you own):
1. modules/operations/generate_invoice.php and modules/operations/generate_ro_invoice.php
   (both are the same as live right now; generate_ro_invoice.php has a small uncommitted local change: keep it)
   - Next to the existing PRINT button add two buttons: "Email" and "WhatsApp". Hide all of them in print
     (@media print), like the PRINT button.
   - Find the invoice id: the page already loads $invoiceData from the invoices table; use $invoiceData['id'].
     If there is no invoice row, or approval_status is pending_approval / rejected, do not show the buttons.
   - PDF: render the invoice area (the A4 sheet only, not the buttons) to a PDF in the browser with html2canvas + jsPDF
     (same libraries and approach as modules/financials/export_ledger_pdf.php, functions around line 1540).
     A4 portrait, good quality (scale 2), multiple pages when the invoice is long. Keep the PDF under ~5 MB (JPEG 0.85).
   - Email dialog (SweetAlert2 is fine): To (prefilled with client.emails joined by ", ", editable), Subject (defaults.subject),
     Message (textarea with defaults.message, editable), a line "Attachment: <pdf_name>", and the last few history rows.
     On Send: build the PDF, post send_email, show the result (sent / failed lists).
   - WhatsApp dialog: number (prefilled from client.whatsapp_number shown as +91..., editable; 10 digits accepted),
     message (defaults.whatsapp_text, editable). Two buttons:
       a) "WhatsApp Web": build the invoice, copy it to the clipboard as an IMAGE (PNG of the invoice; browsers cannot
          put a PDF on the clipboard) and also download the PDF (pdf_name). Then open
          https://web.whatsapp.com/send?phone=<number>&text=<encoded message> in a new tab, and show a short note:
          "Invoice copied. In WhatsApp press Ctrl+V to paste it, or attach the downloaded PDF, then press Send."
       b) "WhatsApp App / Mobile": if navigator.canShare({files:[pdfFile]}) use navigator.share({files:[pdfFile], text});
          otherwise open https://api.whatsapp.com/send?phone=<number>&text=... and download the PDF.
     In both cases call log_whatsapp. If clipboard copy fails, still download the PDF and say so.
   - If the client has no email / no phone, leave the field empty with a hint "No email saved for this client".
2. modules/financials/invoices.php (invoice list)
   - Per row, add small Email and WhatsApp icon buttons that open the invoice page with ?booking_id=..&share=email or
     &share=whatsapp; the invoice page opens that dialog on load when it sees ?share=.
   - Show a small "Sent" mark with a tooltip (channel, to, date) using GET action=last_sent for the rows on the page.
   - Only for approved invoices.

Rules: escape everything you put into HTML (client names, emails, history). Do not change any invoice numbers,
amounts or layout of the printed invoice. Do not change the database, do not edit the two backend files, do not
commit. Test with your own email address only, never a real client's. When done, send a short report listing the
files you changed.
