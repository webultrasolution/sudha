Lead Management Phase 2: UI work (backend is done; you build only the UI). Do not commit.

Context: Phase 1 (modules/leads/index.php, view.php, assets/js/leads.js) is live. Claude added the Phase 2 backend
in includes/lead_functions.php and ajax/leads.php. Do NOT edit those two files; if you need something from the API, write it down
in your report.

API: everything goes to ajax/leads.php (same as Phase 1). GET for reads; POST + CSRF (header.php's fetch wrapper adds it) for writes.
Errors come back as HTTP 200 with {success:false, message}.

1. Convert to client (POST action=convert)
   Params: id (lead id), mode = 'new' | 'existing'
   - existing: partner_id
   - new (all optional; the server fills them from the lead): name (company, falls back to lead name), contact_person,
     phone, email, gstin (15 chars), address, city, district, state, pincode, force=1 (create even if a similar client exists)
   Success: {success:true, partner_id, partner_name, proposal_create_url}
   Duplicate: {success:false, duplicate:true, client_match:{id,name}, message}. Show the message with two buttons:
   "Link this client" (mode=existing, partner_id=client_match.id) and "Create anyway" (same form + force=1).
   Client search for the "existing" option: GET action=client_search&q=... (min 2 chars) -> {clients:[{id,name,city,phone,gstin}]}

2. Lead detail (GET action=get, already used) now also returns:
   - lead.partner_id / lead.partner_name / lead.converted_at
   - lead.proposal_create_url (null until converted). It is relative to BASE_URL.
   - related: {proposals:[{id,proposal_number,campaign_name,grand_total,status,approval_status,created_at}],
               bookings:[{id,booking_number,campaign_name,start_date,end_date,grand_total,status,created_at}],
               invoices:[{id,invoice_number,type,is_quotation,sub_total,total_amount,payment_status,approval_status,invoice_date,booking_id}]}
   - new timeline activity types: 'converted' (meta.partner_name, meta.mode), 'proposal' (remark "Proposal X created",
     meta.proposal_id), 'booking' (remark "Booking X created", meta.booking_id); stage_change can have meta.auto=true
     (show "auto").
   The stage moves by itself: the client's first proposal after conversion -> "Proposal Sent", first booking -> "Won".
   meta.can now has: convert, create_proposal.

3. Follow-ups list (GET action=followups)
   Params: scope = today | overdue | upcoming | done | all (default today), assigned_to = '' | 'mine' | user id (admin/manager
   only), type (call|whatsapp|email|meeting|site_visit|other), q, page, per_page (max 200)
   Returns {rows:[{id, lead_id, lead_code, lead_name, company, phone, phone_digits, stage, stage_label, stage_color, temperature,
            type, type_label, due_at, priority, status, remark, outcome_label, assigned_name, done_at, done_by_name, is_overdue}],
            total, page, per_page, scope, counts:{today, overdue, upcoming, done}}
   Done/cancel use the Phase 1 actions followup_done / followup_cancel.

4. Counts for a badge (GET action=counts)
   {mine:{overdue, today, next_7_days, new_leads}, all:{overdue, today, next_7_days, unassigned, new_today}}
   "all" is there only for admin/manager. "today" = still due later today (overdue is not counted twice).

5. Board (GET action=board), same filters as list: q, source, assigned_to, temperature
   {columns:[{key, label, color, total, rows:[same row shape as action=list]}]}. 7 columns; open stages up to 100 rows,
   won/lost latest 20. Drag between columns = POST action=stage (Phase 1; lost still needs lost_reason, so open the Lost modal).

What to build (files you own):
A. modules/leads/view.php + assets/js/leads.js
   - "Convert to Client" button (when meta.can.convert and no partner_id): a modal with a "New client" / "Link existing" toggle,
     the new-client fields prefilled from the lead, and handling for the duplicate response as described above.
   - Once converted: a client chip that links to the client page, and a "Create Proposal" button
     (BASE_URL + lead.proposal_create_url, shown only when meta.can.create_proposal).
   - Tabs or cards for Proposals / Bookings / Invoices from `related`, each linking to its existing page
     (proposals/view.php?id=, operations/view_booking.php?id=, operations/generate_invoice.php?id= — check the real URLs
     used elsewhere). Quotation invoices (is_quotation=1) show "Quotation".
   - Timeline labels/icons for converted, proposal and booking.
B. modules/leads/followups.php (new page; same guard style as index.php: canView('leads') or admin/manager, JS redirect)
   - Tabs Today / Overdue / Upcoming / Done with counts, filters (assigned to: Mine / everyone / user, for admin and manager),
     type, search.
   - Each row: due time (red when is_overdue), lead code + name (link to view.php), company, phone with call and WhatsApp
     links (phone_digits), type, remark, assigned to. "Done" and "Cancel" buttons.
C. Board view: a List / Board toggle in index.php (or modules/leads/board.php), with columns from action=board. Card =
   lead code, name, company, temperature, next follow-up, owner. Drag and drop changes the stage.
D. includes/header.php: under the Leads menu, add "Follow-ups". Add a small red badge on the Leads menu with
   counts.mine.overdue + counts.mine.today (admin/manager: counts.all.overdue + counts.all.today), loaded once per page
   with fetch(action=counts). Hide it when 0, and fail silently.
E. dashboard.php: a small "Lead follow-ups" card (Overdue / Today / Next 7 days / New today), linking to followups.php;
   only for users who can view leads.
F. modules/proposals/create.php: if the URL has ?client_id=N, preselect that client in #client_id (and trigger
   handleClientChange() so the contact etc. load). If ?campaign=... is given and #campaign_name is empty, fill it.
   Escape the values; touch nothing else in that file.

Rules: escape every lead/client text with LeadsApp.esc (or htmlspecialchars in PHP). Keep the Phase 1 look.
Mobile: the follow-up list and board should scroll horizontally, not break. Do not change the database, do not edit
lead_functions.php / ajax/leads.php, do not commit. When done, send a short report listing the files changed and anything
you needed from the API.
