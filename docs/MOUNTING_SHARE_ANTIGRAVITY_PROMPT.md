Flex Mounting: send payment details to the labour contractor (WhatsApp / Email). UI work only (backend is done). Do not commit.

Goal: when a contractor is paid (one entry or several ticked entries in one payment), he gets the full description of
the work that payment covers: each entry's date, sites, brand, sq.ft x rate = labour, food, travel, misc, the entry's
note/description, total, paid now and still due, the overall totals (sq.ft, work amount, paid now, due), and the
payment voucher (the attachment uploaded with the payment).
- Email: sent AUTOMATICALLY by the server when the payment is approved (admin pays, or admin approves a staff payment)
  and the contractor has an email saved. Can be re-sent from the page.
- WhatsApp: cannot be sent by the server (that needs the paid WhatsApp Business API). The page opens WhatsApp with the
  contractor's number and the ready message; the user only presses Send. The voucher link is inside the message.

Backend by Claude (do NOT edit): includes/mounting_share_functions.php, includes/mounting_functions.php,
ajax/mounting_trip_api.php, ajax/approve_entity.php. If you need more from the API, write it in your report.

API: ajax/mounting_trip_api.php (same endpoint the page already uses; POST bodies are JSON with "action").
header.php's fetch wrapper adds the CSRF header; share_email / share_whatsapp are refused without it.

1. Contractor email
   contractor_save now accepts "email" (optional, validated). Contractor rows (contractors / contractor_ledger) include
   c.email. Add an Email field to the contractor add/edit form and show it in the contractor list.

2. After a payment (actions pay and bulk_pay)
   When the payer is admin (payment approved at once) the response has
     share: {payment_number, contractor, whatsapp_number ("9198..." or null), email, email_sent (bool), email_error}
   - If email_sent: add "Details emailed to <email>" to the success message.
   - Then show the WhatsApp dialog (below) for that payment_number straight away, with a "Skip" button.
   Staff payments go for approval first: no share block; say "Details will be sent after admin approval."

3. GET action=share_info&payment_number=FMP/26-27/0012
   {payment:{payment_number, paid_date, payment_mode, payment_ref, notes, amount, attachment, attachment_url},
    contractor:{id, name, mobile, email, whatsapp_number},
    entries:[{trip_number, trip_date, mounting_date, brand_campaign, sites:[{code, name, location, sqft}], sqft, rate,
              labour, food, travel, misc, total, description, paid_now, balance}],
    totals:{sqft, labour, food, travel, misc, total, paid_now, balance},
    whatsapp_text (ready message, plain text with *bold*), email_subject,
    history:[{channel, recipient, status ('sent'|'failed'|'opened'), auto (1 = sent automatically), error, sent_at, sent_by_name}]}
   Refused (message) when the payment is pending approval, rejected or reverted.

4. POST {action:'share_email', payment_number, to (optional; empty = contractor's saved email; up to 5, comma separated)}
   -> {success, message, sent:[...], failed:[...], history}. Takes a few seconds: show a loader.

5. POST {action:'share_whatsapp', payment_number, phone} -> {success, whatsapp_number, history}. Call it when the user
   opens WhatsApp (records the share).

What to build (file you own: modules/operations/flex_mounting.php; only that file):
A. "Send to contractor" dialog for one payment_number (SweetAlert2 is fine):
   - A readable preview of the work table (entries + totals) and the voucher (thumbnail if image, link if PDF).
   - WhatsApp block: number (prefilled +91..., editable, 10 digits), message (whatsapp_text, editable textarea),
     buttons "WhatsApp Web" -> open https://web.whatsapp.com/send?phone=<n>&text=<encoded> in a new tab, and
     "WhatsApp App / Mobile" -> if the voucher is an image/PDF and navigator.canShare({files}) works, share the file +
     text with navigator.share; else open https://api.whatsapp.com/send?phone=<n>&text=<encoded>. If the voucher is an
     image, also try to copy it to the clipboard (ClipboardItem image/png) and say "Voucher copied: press Ctrl+V in
     WhatsApp to add it". Always call share_whatsapp.
   - Email block: To (prefilled with contractor.email, editable), "Send Email" button -> share_email.
     If there is no email, show "No email saved for this contractor" and a link to edit the contractor.
   - Last few history rows (channel, to, status, auto, when, by).
B. Where to open it:
   - automatically after an admin payment (section 2);
   - a WhatsApp/Send icon on each row of the Payments tab (payment groups list) and in the entry's payment history
     popup, only for active approved payments;
   - optionally in the contractor ledger for each payment.
C. Escape everything you put into HTML (contractor names, notes, descriptions, site names). Do not change how
   payments are saved, approved or calculated. Do not change the database, do not edit the backend files, do not
   commit. Test emails only with your own address, never a real contractor's. When done, send a short report.
