<?php
/**
 * Before saving a vendor PO: list rental POs already raised for the same traded sites in an overlapping period.
 * POST JSON, one of:
 *   {booking_id, vendor_id}                              booking page "Generate PO"
 *   {items: [{site_id, start_date, end_date}], campaign_id?, client_id?}   PO create / vendor PO pages
 * Returns {success, overlaps: [...]} - see findOverlappingVendorPOs(). Read-only.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/po_overlap_functions.php';
header('Content-Type: application/json');

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!empty($data['booking_id']) && !empty($data['vendor_id'])) {
        $overlaps = findOverlapsForBookingPO($pdo, $data['booking_id'], $data['vendor_id']);
    } else {
        $clientId = !empty($data['client_id']) ? (int)$data['client_id'] : null;
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if (!empty($data['campaign_id'])) {
            // PO for a booking: its client, and the booking period for sites without their own dates
            $st = $pdo->prepare("SELECT client_id, start_date, end_date FROM bookings WHERE id = ?");
            $st->execute([(int)$data['campaign_id']]);
            if ($bk = $st->fetch(PDO::FETCH_ASSOC)) {
                $clientId = $clientId ?: ($bk['client_id'] ?: null);
                foreach ($items as &$it) {
                    if (empty($it['start_date']) || $it['start_date'] === '0000-00-00') $it['start_date'] = $bk['start_date'];
                    if (empty($it['end_date']) || $it['end_date'] === '0000-00-00') $it['end_date'] = $bk['end_date'];
                }
                unset($it);
            }
        }
        $overlaps = findOverlappingVendorPOs($pdo, $items, $clientId);
    }
    echo json_encode(['success' => true, 'overlaps' => $overlaps]);
} catch (Exception $e) {
    // Never block PO creation because the check itself failed
    echo json_encode(['success' => false, 'overlaps' => [], 'message' => $e->getMessage()]);
}
