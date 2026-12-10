<?php
/**
 * Non-GST "Quotation" bills.
 *
 * A quotation is a row in `invoices` (type = 'tax', is_quotation = 1) with zero GST and its own number
 * series per entity, e.g. SCA/QTN/26-27/001. Keeping type = 'tax' lets approval, the client ledger,
 * outstanding and payments treat it like any other bill; GST reports must skip is_quotation = 1.
 */
include_once __DIR__ . '/functions.php';

/** Whether the invoices.is_quotation column exists on this server. */
function quotationColumnReady(PDO $pdo) {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)$pdo->query("SHOW COLUMNS FROM invoices LIKE 'is_quotation'")->fetch();
        } catch (Exception $e) {
            $ready = false;
        }
    }
    return $ready;
}

function quotationEntityId(PDO $pdo, $entityId = null) {
    if ($entityId) return intval($entityId);
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!empty($_SESSION['active_entity_id'])) return intval($_SESSION['active_entity_id']);
    return intval($pdo->query("SELECT id FROM entities ORDER BY id LIMIT 1")->fetchColumn());
}

/** document_sequences key of the quotation series of one entity. */
function quotationSequenceKey(PDO $pdo, $entityId = null) {
    return 'quotation_' . quotationEntityId($pdo, $entityId);
}

/**
 * Make sure this FY's quotation sequence row exists. Its prefix is the entity's invoice prefix with
 * QTN added (SCA/{FY}/ -> SCA/QTN/{FY}/), so both entities get readable, distinct numbers.
 */
function ensureQuotationSequence(PDO $pdo, $entityId = null, $date = null) {
    $entityId = quotationEntityId($pdo, $entityId);
    $key = 'quotation_' . $entityId;
    $fy = getFinancialYear($date);
    $st = $pdo->prepare("SELECT id FROM document_sequences WHERE module_key = ? AND financial_year = ?");
    $st->execute([$key, $fy]);
    if ($st->fetchColumn()) return $key;

    $st = $pdo->prepare("SELECT prefix, padding FROM document_sequences WHERE module_key = ? ORDER BY financial_year DESC LIMIT 1");
    $st->execute([$key]);
    $tpl = $st->fetch(PDO::FETCH_ASSOC);
    if (!$tpl) {
        $st = $pdo->prepare("SELECT prefix FROM document_sequences WHERE module_key = ? ORDER BY financial_year DESC LIMIT 1");
        $st->execute(['invoice_' . $entityId]);
        $invPrefix = $st->fetchColumn() ?: ($entityId == 1 ? 'SCA/{FY}/' : 'SCR/{FY}/');
        $head = explode('/', $invPrefix)[0] ?: 'SC';
        $tpl = ['prefix' => $head . '/QTN/{FY}/', 'padding' => 3];
    }
    $pdo->prepare("INSERT INTO document_sequences (module_key, financial_year, prefix, next_value, padding) VALUES (?, ?, ?, 1, ?)")
        ->execute([$key, $fy, $tpl['prefix'], intval($tpl['padding']) ?: 3]);
    return $key;
}

/** Next quotation number to prefill (does not consume it). */
function previewQuotationNumber(PDO $pdo, $entityId = null) {
    return getPreviewSequenceNumber($pdo, ensureQuotationSequence($pdo, $entityId));
}

/** Last quotation number used this FY, or "None". */
function lastQuotationNumber(PDO $pdo, $entityId = null) {
    return getLastSequenceNumber($pdo, ensureQuotationSequence($pdo, $entityId));
}

/** Move the series past a number the user typed (same as the invoice series does). */
function syncQuotationSequence(PDO $pdo, $number, $entityId = null) {
    syncSequenceNextValue($pdo, ensureQuotationSequence($pdo, $entityId), $number);
}

/** True when the number is already used by another bill (any type, any entity). */
function billNumberTaken(PDO $pdo, $number, $exceptInvoiceId = 0) {
    $st = $pdo->prepare("SELECT id FROM invoices WHERE invoice_number = ? AND id <> ? LIMIT 1");
    $st->execute([trim($number), intval($exceptInvoiceId)]);
    return (bool)$st->fetchColumn();
}

/** Whether a booking's tax invoice row is a quotation. */
function bookingHasQuotation(PDO $pdo, $bookingId) {
    if (!quotationColumnReady($pdo)) return false;
    $st = $pdo->prepare("SELECT is_quotation FROM invoices WHERE booking_id = ? AND type = 'tax' LIMIT 1");
    $st->execute([intval($bookingId)]);
    return (bool)$st->fetchColumn();
}
