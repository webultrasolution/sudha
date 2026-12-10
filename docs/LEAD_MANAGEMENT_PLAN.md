# Lead Management — Plan

Goal: turn today's "Website Enquiries" page into a full lead CRM (like the Web Ultra CRM panels):
every lead has an owner, a stage, follow-ups, a call log and a timeline, and it converts into
Client → Proposal → Booking → Invoice/Quotation inside this app.

## 1. Today

- Table `contact_leads` (name, email, phone, subject, message, status pending/contacted/closed).
- Filled only by the website form (`index.php`, `pioneer.php`); page `modules/admin/enquiries.php`.
- No owner, no follow-up, no call log, no link to clients/proposals/bookings. Many entries are spam.

## 2. Data (new tables — additive, nothing existing is changed or dropped)

**`leads`**
- `lead_code` (L-00001), `name`, `company`, `phone`, `alt_phone`, `email`, `city`, `district`, `state`
- `source`: website, phone call, walk-in, referral, WhatsApp, Meta ads, Google, existing client, other
- `source_detail` (campaign/ad name, referred by…)
- **Requirement:** `media_type`, `locations` (text), `budget`, `start_date`, `duration_days`, `requirement` (notes)
- `stage`: new → contacted → interested → proposal_sent → negotiation → won / lost
- `temperature`: hot / warm / cold
- `score` (0–100, computed)
- `assigned_to` (user)
- `next_followup_at`, `last_contacted_at`
- `lost_reason`
- **Links:** `partner_id` (client after conversion), `proposal_id`, `booking_id`
- `entity_id`, `created_by`, `created_at`, `updated_at`, `is_spam`

**`lead_activities`** — one timeline for everything
- `type`: note, call, whatsapp, email, stage_change, assigned, followup_done, proposal, booking, quotation, edit
- `outcome` (for calls): not_picked, busy, switched_off, connected, interested, call_back_later, not_interested, wrong_number
- `duration_sec`, `remark`, `meta` (JSON), `user_id`, `created_at`

**`lead_followups`**
- `type`: call, meeting, site_visit, whatsapp, email
- `due_at`, `priority`, `assigned_to`, `remark`
- `status`: pending / done / missed / cancelled
- `outcome`, `done_at`, `done_by`

**Existing data:** old `contact_leads` rows are copied into `leads` (source = website). `contact_leads` itself stays as it is.

## 3. Screens

1. **Leads list** (replaces Enquiries; menu "Leads")
   - Stage tabs with counts.
   - Quick chips: Hot / Warm / Cold, Follow-up today, Overdue, Upcoming, Unassigned, My leads, Won, Lost.
   - Search (name / phone / company); filters: source, assigned to, city, date range.
   - Bulk actions: assign, change stage, mark spam, delete (to trash). Export CSV.
   - Phase 3: import CSV.
2. **Add / Edit lead** form
   - Duplicate check on phone/email; also matches existing clients ("already a client: X").
3. **Lead detail** (like the screenshots)
   - **Header:** Call (tel:), WhatsApp (wa.me with a template), Email (SMTP), Follow-up, Create Proposal, Convert to Client, Mark Lost.
   - **Left:** lead info and requirement, editable inline.
   - **Right:** next scheduled action, stage pills, score, and call-result buttons.
     - One click logs the call.
     - It also suggests the next follow-up: not picked → retry in 2 h; call back later → pick a time; interested → hot plus a follow-up tomorrow.
   - **Tabs:** Overview, Timeline, Follow-ups, Calls, Proposals, Bookings, Quotations/Invoices, Files, Notes.
4. **Follow-ups page**: Today / Overdue / Upcoming / Done, for me or for all (admin), with quick "done + next".
5. **Dashboard widget + header bell**: my follow-ups due today and overdue counts.
6. **Kanban board** (phase 2): drag a lead between stages (logs a stage change).
7. **Reports** (phase 3):
   - source-wise conversion
   - user-wise leads, calls and conversions
   - follow-up compliance (done on time vs missed)
   - lost reasons
   - stage funnel

## 4. Conversion flow (uses what already exists)

- **Lead → Client:** create a `partners` row (type client) prefilled from the lead, or link an existing client.
- **Lead → Proposal:** open the existing proposal create, prefilled with client, campaign, media type and dates.
  - The proposal id is saved on the lead.
  - Stage becomes `proposal_sent`.
- **Proposal → Booking → Tax invoice / Quotation:** the existing flows.
  - When a booking is created from a proposal linked to a lead, the lead becomes `won` and the booking id is saved.
- Each step writes a timeline entry, so the lead page shows the whole story.

## 5. Rules (server side)

- **Stage changes:** always logged. `lost` needs a reason. `won` needs a booking or an admin.
- **Follow-ups:**
  - Saving one updates `leads.next_followup_at` (earliest pending).
  - Pending follow-ups past due show as overdue.
  - A daily job marks ones older than 1 day as missed.
- **Score:** source, temperature, budget, stage, recency of contact, number of connected calls.
- **Permissions:** new module `leads` in role permissions (view/add/edit/delete).
  - Staff see only leads assigned to them or created by them.
  - Manager and admin see all.
- **Website form:**
  - Spam guard: honeypot field, time-to-submit check, phone format check, rate limit per IP.
  - Spam goes to `is_spam = 1`, not to the list.
- **Every write:** checks permission, prepared SQL, CSRF token on forms, activity log.

## 6. Phases and split

| Phase | Claude (logic) | Antigravity (UI) |
|---|---|---|
| **1. Core** | Migration + copy old enquiries; `includes/lead_functions.php` (create with dedupe, update, stage change, assign, log call with outcome rules, follow-up add/complete, score, permissions); JSON endpoints `ajax/leads/*.php`; website form writes to `leads` with spam guard | Leads list, add/edit form, lead detail page (info, call-result buttons, follow-up modal, timeline, notes), menu item |
| **2. Flow** | Convert to client, proposal prefill + auto stage, booking → won hook, follow-up page queries, bell/dashboard counts, missed-follow-up job | Follow-ups page, dashboard widget, bell dropdown, proposals/bookings/quotation tabs on lead page, kanban board |
| **3. Grow** | Reports queries, CSV import with dedupe, auto-assign (round robin), WhatsApp/email templates, Meta lead-ads webhook (if wanted) | Reports pages, import screen, template editor |

Every phase: test locally, I review Antigravity's work, then deploy to sudhacreative.com with a DB backup and your approval.

## 7. Decisions needed

1. Stages as listed (new, contacted, interested, proposal_sent, negotiation, won, lost)?
2. Staff see only their own leads?
3. Meta (Facebook/Instagram) lead ads integration in phase 3, or not needed?
4. Menu name: "Leads" (replacing "Enquiries / Leads")?
