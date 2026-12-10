Godown Flex Stock: new module, UI work only (the backend is done). Do not commit.

What it is: a register of flex kept in the godown. Stock IN = flex put into the godown (size, number of flex, campaign,
display, who brought it, date). Stock OUT = flex taken out of a stock-in lot (how many, why, where, who took it, date);
it is subtracted from what is left. Reports show, for any date range, what came in and went out by user, campaign, size
and reason, plus opening and closing stock.

Backend by Claude (do NOT edit): includes/flex_stock_functions.php, ajax/flex_stock.php. If you need something more from
the API, write it in your report.

API: ajax/flex_stock.php. GET for reads, POST + CSRF for writes (header.php's fetch wrapper adds the X-CSRF-Token header).
Errors come back as {success:false, message} (HTTP 200 for normal mistakes, so show the message).
Sizes are in feet (decimals allowed). sq.ft = length x width x number of flex (the server works it out; show a live
preview in the form too).

GET action=meta
  {users:[{id,name,role}], reasons:[{key,label}], campaigns:[...], sizes:["40x20",...], me, today, can:{add, delete}}

POST action=stock_in
  entry_date (YYYY-MM-DD, default today, not in the future), length_ft, width_ft, pieces (number of flex, default 1),
  campaign (required unless booking_id is given; then the booking's campaign is used), display_name (which display /
  creative), booking_id (optional), handled_by (registered user who brought it in; default me), remarks
  -> {success, id, total_sqft, message}
GET action=booking_search&q=... (min 2 chars) -> {bookings:[{id, booking_number, campaign_name, client_name}]}

POST action=stock_out
  source_entry_id (the stock-in lot, chosen from the Stock list), pieces, entry_date (not before the lot's in-date,
  not in the future), reason (a key from meta.reasons), site_name (where it went, optional), handled_by (who took it
  out; default me), remarks (required when reason = other)
  -> {success, id, total_sqft, left_in_lot, message}. Size, campaign and display are copied from the lot.

POST action=delete, id   (only when meta.can.delete; a stock-in that already has stock-outs is refused with a message)

GET action=stock: current godown stock
  as_on (date, default today), campaign, size ("40x20"), booking_id, q, include_empty=1 (also fully taken-out lots)
  -> {as_on, totals:{lots, pieces, sqft},
      by_size:[{size_label, length_ft, width_ft, pieces, sqft, lots}],
      lots:[row + {pieces_out, pieces_left, sqft_left, days_in_godown}]}

GET action=list: register of all entries, newest first
  from, to, type (in|out), handled_by, campaign, size, reason, booking_id, q, page, per_page (max 500)
  -> {rows:[row], total, page, per_page, totals:{in_pieces, in_sqft, out_pieces, out_sqft}}

GET action=report
  from, to (default: this month), handled_by, campaign, size, reason, booking_id
  -> {from, to, totals:{in_pieces, in_sqft, out_pieces, out_sqft, in_entries, out_entries},
      opening_stock:{pieces, sqft}, closing_stock:{pieces, sqft},
      by_user:[{handled_by, user_name, in_*, out_*}], by_campaign:[{campaign, in_*, out_*}],
      by_size:[{size_label, length_ft, width_ft, in_*, out_*}], by_reason:[{reason, reason_label, out_pieces, out_sqft, out_entries}]}

GET action=export (same filters as list) -> CSV download (open with window.location).

row = {id, entry_type ('in'|'out'), entry_date, source_entry_id, length_ft, width_ft, size_label ("40 x 20 ft"), pieces,
       sqft_each, total_sqft, campaign, display_name, booking_id, booking_number, client_name, reason, reason_label,
       site_name, remarks, handled_by, handled_by_name, created_by_name, created_at}

What to build (files you own):
1. modules/operations/godown_flex.php (new page)
   - Guard: requirePermission('godown_flex', 'view') before header.php (same as other operations pages);
     $activePage = 'godown_flex'; title "Godown Flex Stock".
   - Top cards: Stock now (flex, sq.ft, lots), In this month (sq.ft), Out this month (sq.ft).
   - Buttons "+ Stock In" and "− Stock Out" (when meta.can.add).
   - Tab "Stock": as-on date, campaign/size filters, a size summary (by_size chips or a small table) and the lots table:
     in-date, size, flex in / out / left, sq.ft left, campaign, display, booking, brought by, days in godown, and a
     "Take out" button that opens Stock Out with that lot already chosen.
   - Tab "Register": date range (default this month), In/Out filter, user, campaign, size, reason, search; table with
     date, IN/OUT badge (green/red), size, flex, sq.ft, campaign, display, reason / site (for out), handled by,
     entered by, remarks; footer totals from `totals`; Export CSV; delete icon only when meta.can.delete (confirm first).
   - Tab "Reports": date range + filters; opening stock, in, out, closing stock cards; tables by user, by campaign,
     by size and by reason (pieces and sq.ft). Quick ranges: Today, This week, This month, Last month.
   - Stock In modal: date, length (ft), width (ft), number of flex, a live "Total = L x W x N = ... sq.ft" line,
     campaign (text with suggestions from meta.campaigns) or "Link booking" search (fills the campaign), display,
     handled by (users dropdown, default me), remarks.
   - Stock Out modal: choose a lot (searchable list from action=stock: "40 x 20 ft · Diwali · Display A · 3 left"),
     number of flex (max = pieces_left), live sq.ft, date, reason (dropdown), site / where it went, handled by
     (default me), remarks (required for "Other").
   - Escape all text (htmlspecialchars in PHP; escape in JS before innerHTML). Mobile: tables scroll sideways.
2. includes/header.php: in the Operations submenu, the "Fabrication" item becomes
   "Godown Flex Stock" (icon fa-warehouse) -> modules/operations/godown_flex.php, shown when canView('godown_flex').
   Keep the old tool: add a separate item "GPS Watermark" (fa-map-marker-alt) -> modules/operations/fabrication.php,
   still shown when canView('fabrication'). Add 'godown_flex' to the activePage arrays that open the Operations submenu,
   and add canView('godown_flex') to the condition that shows the Operations menu. Change nothing else.
3. modules/users/permissions.php: add
   'godown_flex' => ['name' => 'Godown Flex Stock', 'icon' => 'fa-warehouse', 'desc' => 'Flex stock in / out in the godown and its reports.'],
   and rename the 'fabrication' entry's name to 'GPS Watermark Tool'.

Default rights (created by the backend on first use): manager / sales / staff can view and add; only admin deletes.
Do not change the database, do not edit the two backend files, do not commit. When done, send a short report with the
files you changed.
