<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/upload_validator.php';
include_once __DIR__ . '/../includes/quotation_functions.php';

header('Content-Type: application/json');

$isAdmin = hasRole('admin') || (($_SESSION['user_role'] ?? '') === 'admin');

$action = $_REQUEST['action'] ?? 'get';
$booking_id = intval($_REQUEST['booking_id'] ?? 0);

if (!$booking_id) {
    echo json_encode(['success' => false, 'message' => 'Booking ID is required.']);
    exit;
}

if ($action !== 'get' && !$isAdmin) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Access Denied: Only administrators can modify campaign attachments.'
    ]);
    exit;
}

try {
    // 1. Fetch booking info with partner details
    $stmt = $pdo->prepare("
        SELECT b.id, b.booking_number, b.campaign_name, b.confirmation_type, b.customer_po_no, b.customer_po_date, b.email_date, b.billing_gstin, b.customer_po_file, b.client_id,
               c.name as client_name, c.gstin as client_primary_gstin, c.state as client_state, c.address as client_address, c.additional_gst
        FROM bookings b
        LEFT JOIN partners c ON b.client_id = c.id
        WHERE b.id = ?
    ");
    $stmt->execute([$booking_id]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        throw new Exception("Booking not found.");
    }

    $currentUrls = getAttachmentUrls($booking['customer_po_file'] ?? '');

    if ($action === 'get') {
        $attachmentDetails = [];
        foreach ($currentUrls as $url) {
            $localPath = __DIR__ . '/../' . $url;
            $ext = strtolower(pathinfo($url, PATHINFO_EXTENSION));
            $sizeFormatted = file_exists($localPath) ? formatBytes(filesize($localPath)) : 'N/A';
            $attachmentDetails[] = [
                'path'     => $url,
                'full_url' => BASE_URL . $url,
                'filename' => basename($url),
                'ext'      => $ext,
                'size'     => $sizeFormatted,
                'exists'   => file_exists($localPath)
            ];
        }

        // Collect all GST options for this client
        $gsts = [];
        if (!empty($booking['client_primary_gstin'])) {
            $gsts[] = [
                'gstin'   => $booking['client_primary_gstin'],
                'state'   => !empty($booking['client_state']) ? $booking['client_state'] : 'Primary',
                'address' => $booking['client_address'] ?? ''
            ];
        }
        if (!empty($booking['additional_gst'])) {
            $add = json_decode($booking['additional_gst'], true);
            if (is_array($add)) {
                foreach ($add as $g) {
                    if (!empty($g['gstin'])) {
                        $isDup = false;
                        foreach ($gsts as $existingGst) {
                            if (strcasecmp($existingGst['gstin'], $g['gstin']) === 0) {
                                $isDup = true;
                                break;
                            }
                        }
                        if (!$isDup) {
                            $gsts[] = [
                                'gstin'   => $g['gstin'],
                                'state'   => $g['state'] ?? '',
                                'address' => $g['address'] ?? ''
                            ];
                        }
                    }
                }
            }
        }

        // Fetch existing tax invoice if any
        $qtnReady = quotationColumnReady($pdo);
        $stmtInv = $pdo->prepare("SELECT id, invoice_number, invoice_date, created_at, approval_status" . ($qtnReady ? ", is_quotation" : ", 0 AS is_quotation") . " FROM invoices WHERE booking_id = ? AND type = 'tax' LIMIT 1");
        $stmtInv->execute([$booking_id]);
        $existingInvoice = $stmtInv->fetch(PDO::FETCH_ASSOC);

        $nextInvoiceNumber = getPreviewSequenceNumber($pdo, 'invoice');
        $lastInvoiceNumber = getLastSequenceNumber($pdo, 'invoice');
        $nextQuotationNumber = $qtnReady ? previewQuotationNumber($pdo) : null;
        $lastQuotationNumber = $qtnReady ? lastQuotationNumber($pdo) : null;

        echo json_encode([
            'success'               => true,
            'is_admin'              => $isAdmin,
            'booking_id'            => $booking['id'],
            'booking_number'        => $booking['booking_number'] ?: ('BK-' . str_pad($booking['id'], 4, '0', STR_PAD_LEFT)),
            'campaign_name'         => $booking['campaign_name'] ?: 'N/A',
            'client_name'           => $booking['client_name'] ?? '',
            'confirmation_type'     => !empty($booking['confirmation_type']) ? $booking['confirmation_type'] : 'po',
            'customer_po_no'        => $booking['customer_po_no'] ?? '',
            'customer_po_date'      => (!empty($booking['customer_po_date']) && $booking['customer_po_date'] !== '0000-00-00') ? $booking['customer_po_date'] : '',
            'email_date'            => (!empty($booking['email_date']) && $booking['email_date'] !== '0000-00-00') ? $booking['email_date'] : '',
            'billing_gstin'         => !empty($booking['billing_gstin']) ? $booking['billing_gstin'] : ($booking['client_primary_gstin'] ?? ''),
            'client_gsts'           => $gsts,
            'existing_invoice'      => $existingInvoice ? [
                'id'              => $existingInvoice['id'],
                'invoice_number'  => $existingInvoice['invoice_number'],
                'invoice_date'    => !empty($existingInvoice['invoice_date']) ? $existingInvoice['invoice_date'] : date('Y-m-d', strtotime($existingInvoice['created_at'] ?? 'now')),
                'approval_status' => $existingInvoice['approval_status'],
                'bill_kind'       => !empty($existingInvoice['is_quotation']) ? 'quotation' : 'tax'
            ] : null,
            'next_invoice_number'   => $nextInvoiceNumber,
            'last_invoice_number'   => $lastInvoiceNumber,
            'quotation_enabled'     => $qtnReady,
            'next_quotation_number' => $nextQuotationNumber,
            'last_quotation_number' => $lastQuotationNumber,
            'attachments'           => $attachmentDetails
        ]);
        exit;
    }

    if ($action === 'upload') {
        $upload_dir = __DIR__ . '/../uploads/customer_pos/';
        UploadValidator::ensureUploadDir($upload_dir);

        $newUploadedPaths = [];

        // Support single or multiple files in $_FILES['attachments'] or $_FILES['files']
        $fileKey = isset($_FILES['attachments']) ? 'attachments' : (isset($_FILES['files']) ? 'files' : (isset($_FILES['customer_po_file']) ? 'customer_po_file' : null));

        if (!$fileKey || empty($_FILES[$fileKey]['name'])) {
            throw new Exception("No files selected for upload.");
        }

        $names = is_array($_FILES[$fileKey]['name']) ? $_FILES[$fileKey]['name'] : [$_FILES[$fileKey]['name']];
        $tmpNames = is_array($_FILES[$fileKey]['tmp_name']) ? $_FILES[$fileKey]['tmp_name'] : [$_FILES[$fileKey]['tmp_name']];
        $sizes = is_array($_FILES[$fileKey]['size']) ? $_FILES[$fileKey]['size'] : [$_FILES[$fileKey]['size']];
        $errors = is_array($_FILES[$fileKey]['error']) ? $_FILES[$fileKey]['error'] : [$_FILES[$fileKey]['error']];

        for ($i = 0; $i < count($names); $i++) {
            if ($errors[$i] !== UPLOAD_ERR_OK || empty($tmpNames[$i])) {
                continue;
            }

            $singleFile = [
                'name'     => $names[$i],
                'tmp_name' => $tmpNames[$i],
                'size'     => $sizes[$i],
                'error'    => $errors[$i]
            ];

            $ext = UploadValidator::validate($singleFile);
            $safeName = 'ATT_' . $booking_id . '_' . time() . '_' . $i . '_' . bin2hex(random_bytes(2)) . '.' . $ext;
            $target = $upload_dir . $safeName;

            if (move_uploaded_file($tmpNames[$i], $target)) {
                $newUploadedPaths[] = 'uploads/customer_pos/' . $safeName;
            } else {
                throw new Exception("Failed to save uploaded file: " . htmlspecialchars($names[$i]));
            }
        }

        if (empty($newUploadedPaths)) {
            throw new Exception("No valid files were uploaded.");
        }

        // Merge existing and new
        $mergedUrls = array_values(array_unique(array_merge($currentUrls, $newUploadedPaths)));
        $dbValue = count($mergedUrls) > 1 ? json_encode($mergedUrls) : ($mergedUrls[0] ?? null);

        $updateStmt = $pdo->prepare("UPDATE bookings SET customer_po_file = ? WHERE id = ?");
        $updateStmt->execute([$dbValue, $booking_id]);

        logActivity('uploaded additional attachments for booking', 'bookings', $booking_id, "Added " . count($newUploadedPaths) . " file(s)");

        // Prepare updated list
        $attachmentDetails = [];
        foreach ($mergedUrls as $url) {
            $localPath = __DIR__ . '/../' . $url;
            $ext = strtolower(pathinfo($url, PATHINFO_EXTENSION));
            $sizeFormatted = file_exists($localPath) ? formatBytes(filesize($localPath)) : 'N/A';
            $attachmentDetails[] = [
                'path'     => $url,
                'full_url' => BASE_URL . $url,
                'filename' => basename($url),
                'ext'      => $ext,
                'size'     => $sizeFormatted,
                'exists'   => file_exists($localPath)
            ];
        }

        echo json_encode([
            'success'     => true,
            'message'     => count($newUploadedPaths) . ' attachment(s) uploaded successfully.',
            'attachments' => $attachmentDetails
        ]);
        exit;
    }

    if ($action === 'delete') {
        $deletePath = trim($_POST['file_path'] ?? '');
        if (empty($deletePath)) {
            throw new Exception("File path to delete is required.");
        }

        $filteredUrls = [];
        foreach ($currentUrls as $url) {
            if ($url !== $deletePath && ltrim($url, '/') !== ltrim($deletePath, '/')) {
                $filteredUrls[] = $url;
            }
        }

        $dbValue = count($filteredUrls) > 1 ? json_encode($filteredUrls) : ($filteredUrls[0] ?? null);

        $updateStmt = $pdo->prepare("UPDATE bookings SET customer_po_file = ? WHERE id = ?");
        $updateStmt->execute([$dbValue, $booking_id]);

        // Delete physical file if inside uploads/customer_pos/
        $localPath = __DIR__ . '/../' . ltrim($deletePath, '/');
        if (file_exists($localPath) && is_file($localPath) && strpos(realpath($localPath), realpath(__DIR__ . '/../uploads/customer_pos/')) === 0) {
            @unlink($localPath);
        }

        logActivity('deleted attachment from booking', 'bookings', $booking_id, "Deleted $deletePath");

        $attachmentDetails = [];
        foreach ($filteredUrls as $url) {
            $localP = __DIR__ . '/../' . $url;
            $ext = strtolower(pathinfo($url, PATHINFO_EXTENSION));
            $sizeFormatted = file_exists($localP) ? formatBytes(filesize($localP)) : 'N/A';
            $attachmentDetails[] = [
                'path'     => $url,
                'full_url' => BASE_URL . $url,
                'filename' => basename($url),
                'ext'      => $ext,
                'size'     => $sizeFormatted,
                'exists'   => file_exists($localP)
            ];
        }

        echo json_encode([
            'success'     => true,
            'message'     => 'Attachment removed successfully.',
            'attachments' => $attachmentDetails
        ]);
        exit;
    }

    throw new Exception("Invalid action specified.");

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    exit;
}

function formatBytes($bytes, $precision = 2) {
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}
