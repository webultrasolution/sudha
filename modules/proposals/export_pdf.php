<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
checkAuth();

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

$stmt = $pdo->prepare("
    SELECT p.*, c.name as client_name, c.address as client_address, c.city as client_city, c.email as client_email, c.phone as client_phone,
    c.gstin as client_gstin, c.contact_person,
    COALESCE(u.name, u.full_name) as creator_name
    FROM proposals p
    JOIN partners c ON p.client_id = c.id
    LEFT JOIN users u ON p.created_by = u.id
    WHERE p.id = ?
");
$stmt->execute([$id]);
$proposal = $stmt->fetch();

if (!$proposal) {
    die("Proposal not found.");
}

// Fetch Items for the table
$items = $pdo->prepare("
    SELECT pi.*, COALESCE(pi.custom_site_name, s.name) as site_name, s.site_code, COALESCE(pi.custom_location, s.location) as location, s.city as site_city, s.type as site_type, s.width, s.height, s.light_type
    FROM proposal_items pi
    JOIN sites s ON pi.site_id = s.id
    WHERE pi.proposal_id = ?
    ORDER BY pi.sort_order ASC, pi.id ASC
");
$items->execute([$id]);
$items = $items->fetchAll();

// Fetch All Images for the visual plan (One per site)
$images_stmt = $pdo->prepare("
    SELECT pi.*, s.site_code, COALESCE(pi.custom_location, s.location) as location, s.city as site_city, s.type as site_type, s.width, s.height, s.light_type,
    COALESCE(pi.selected_image, (SELECT filename FROM site_images WHERE site_id = s.id LIMIT 1)) as image
    FROM proposal_items pi
    JOIN sites s ON pi.site_id = s.id
    WHERE pi.proposal_id = ?
    ORDER BY pi.sort_order ASC, pi.id ASC
");
$images_stmt->execute([$id]);
$visual_data = $images_stmt->fetchAll();
foreach ($visual_data as &$row) $row['image'] = proposalItemPhotos($pdo, $row['site_id'], $row['image']);
unset($row);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Proposal - <?php echo $proposal['proposal_number']; ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;800;900&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0d9488;
            --accent: #dc2626;
            --dark: #0f172a;
            --slate: #64748b;
        }

        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact;
        }

        body {
            font-family: 'Outfit', sans-serif;
            color: var(--dark);
            margin: 0;
            padding: 40px;
            line-height: 1.5;
            font-size: 14px;
            background: white;
        }

        .page-break {
            page-break-before: always;
            padding-top: 20px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            margin-bottom: 50px;
            border-bottom: 4px solid var(--primary);
            padding-bottom: 20px;
        }

        .logo-area img {
            height: 60px;
            width: auto;
        }

        .proposal-info {
            text-align: right;
        }

        .proposal-info h2 {
            margin: 0;
            font-size: 24px;
            color: var(--primary);
            font-weight: 800;
        }

        .proposal-info p {
            margin: 5px 0 0;
            font-weight: 600;
            color: var(--slate);
        }

        .details-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            margin-bottom: 40px;
        }

        .detail-box h3 {
            font-size: 12px;
            text-transform: uppercase;
            color: var(--slate);
            margin-bottom: 10px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 5px;
        }

        .detail-box p {
            margin: 2px 0;
            font-weight: 500;
        }

        .detail-box strong {
            color: var(--dark);
            font-weight: 800;
            font-size: 16px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 30px;
        }

        th {
            background: #f8fafc;
            padding: 12px 10px;
            text-align: left;
            font-size: 11px;
            text-transform: uppercase;
            color: var(--slate);
            border-bottom: 2px solid #e2e8f0;
        }

        td {
            padding: 15px 10px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
        }

        .total-section {
            margin-left: auto;
            width: 300px;
            margin-top: 20px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 10px 0;
            border-bottom: 1px solid #f1f5f9;
        }

        .total-row.grand {
            border-bottom: none;
            color: var(--primary);
            font-size: 22px;
            font-weight: 900;
            margin-top: 10px;
        }

        /* Visual Plan Styling */
        .visual-heading {
            background: var(--dark);
            color: white;
            padding: 15px 25px;
            font-size: 20px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 2px;
            margin: 40px 0;
            border-radius: 4px;
            text-align: center;
        }

        .asset-slide {
            margin-bottom: 60px;
            page-break-inside: avoid;
        }

        .image-box {
            width: 100%;
            height: 500px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
        }

        .image-box img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .image-box {
            text-align: center;
        }

        .caption-box {
            padding: 25px 0;
            text-align: center;
        }

        .caption-text {
            font-size: 24px;
            font-weight: 900;
            color: #dc2626;
            text-decoration: underline;
            text-underline-offset: 8px;
            text-decoration-thickness: 3px;
        }

        .footer {
            margin-top: 80px;
            font-size: 12px;
            color: var(--slate);
            border-top: 1px solid #e2e8f0;
            padding-top: 20px;
            text-align: center;
        }

        @media print {
            body {
                padding: 0;
            }

            .no-print {
                display: none;
            }

            .asset-slide {
                page-break-after: always;
                margin-bottom: 0;
                padding: 40px;
            }
        }
    </style>
</head>

<body>
    <div class="no-print"
        style="position: fixed; top: 20px; right: 20px; background: #fff; padding: 10px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); border: 1px solid #e2e8f0; z-index: 100;">
        <button onclick="window.print()"
            style="background: var(--primary); color: #fff; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer; font-weight: 800; font-family: inherit;">PRINT
            PROPOSAL</button>
    </div>

    <?php
    $company = resolveCompanyDetails();
    $logoUrl = !empty($company['logo']) ? BASE_URL . 'assets/images/' . $company['logo'] : BASE_URL . 'assets/img/LOGO.png';
    ?>
    <!-- Cover Page Info -->
    <div class="header">
        <div class="logo-area">
            <img src="<?php echo $logoUrl; ?>" alt="Logo" style="max-height: 60px; object-fit: contain;">
        </div>
        <div class="proposal-info">
            <h2>PROPOSAL</h2>
            <p>#<?php echo $proposal['proposal_number']; ?></p>
            <p><?php echo date('d F Y'); ?></p>
        </div>
    </div>

    <div class="details-grid">
        <div class="detail-box">
            <h3>From: <?php echo htmlspecialchars($company['name']); ?></h3>
            <strong><?php echo htmlspecialchars($company['name']); ?></strong>
            <p><?php echo nl2br(htmlspecialchars($company['address'])); ?></p>
            <p style="margin-top: 8px; font-weight: 800; color: var(--primary);">GSTIN: <?php echo htmlspecialchars($company['gstin']); ?></p>
            <?php if (!empty($company['phone'])): ?>
                <p>Ph: <?php echo htmlspecialchars($company['phone']); ?></p>
            <?php endif; ?>
        </div>
        <div class="detail-box">
            <h3>Prepared For</h3>
            <strong><?php echo $proposal['client_name']; ?></strong>
            <p><?php echo $proposal['client_address']; ?></p>
            <p><?php echo $proposal['client_city']; ?></p>
            <?php if ($proposal['client_gstin']): ?>
                <p style="margin-top: 8px; font-weight: 800; color: var(--primary);">GSTIN:
                    <?php echo $proposal['client_gstin']; ?></p>
            <?php endif; ?>
            <p>Attn: <?php echo $proposal['contact_person'] ?? 'Concerned Person'; ?></p>
        </div>
    </div>

    <div
        style="background: #f8fafc; padding: 25px; border-radius: 12px; border: 1px solid #e2e8f0; margin-bottom: 40px;">
        <div style="display: flex; justify-content: space-between; align-items: center;">
            <div>
                <span
                    style="font-size: 11px; color: var(--slate); text-transform: uppercase; font-weight: 800; letter-spacing: 1px;">Campaign
                    Name</span>
                <div style="font-weight: 900; font-size: 24px; color: var(--dark);">
                    <?php echo $proposal['campaign_name']; ?></div>
            </div>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 40px;">#</th>
                <th>Asset Details</th>
                <th>Location / City</th>
                <th>Size</th>
                <th>Start Date</th>
                <th>End Date</th>
                <th style="text-align: right;">Total (INR)</th>
            </tr>
        </thead>
        <tbody>
            <?php $sn = 1;
            foreach ($items as $item): ?>
                <tr>
                    <td><?php echo $sn++; ?></td>
                    <td>
                        <div style="font-weight: 800; color: var(--dark); font-size: 15px;">
                            <?php echo $item['site_type']; ?></div>
                        <div style="font-size: 11px; color: var(--slate); font-weight: 700;">CODE:
                            <?php echo $item['site_code']; ?></div>
                    </td>
                    <td>
                        <div style="font-weight: 700;"><?php echo htmlspecialchars($item['site_name'] ?? ''); ?></div>
                        <div style="font-size: 11px; color: var(--slate); font-weight: 600;">
                            <?php echo htmlspecialchars($item['site_city'] ?? ''); ?></div>
                    </td>
                    <td style="font-weight: 600;"><?php echo (int) $item['width']; ?>' x <?php echo (int) $item['height']; ?>'
                    </td>
                    <td style="font-size: 12px; color: var(--slate);">
                        <?php 
                        $sDate = (!empty($item['start_date']) && $item['start_date'] != '0000-00-00') ? $item['start_date'] : $proposal['start_date'];
                        if (!empty($sDate) && $sDate !== '0000-00-00') {
                            echo date('d M Y', strtotime($sDate));
                        } else {
                            echo '-';
                        }
                        ?>
                    </td>
                    <td style="font-size: 12px; color: var(--slate);">
                        <?php 
                        $eDate = (!empty($item['end_date']) && $item['end_date'] != '0000-00-00') ? $item['end_date'] : $proposal['end_date'];
                        if (!empty($eDate) && $eDate !== '0000-00-00') {
                            echo date('d M Y', strtotime($eDate));
                        } else {
                            echo '-';
                        }
                        ?>
                    </td>
                     <td style="text-align: right; font-weight: 800; color: var(--dark);">
                        ₹<?php echo number_format($item['amount'], 2); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="total-section">
        <div class="total-row">
            <span style="font-weight: 600; color: var(--slate);">Subtotal</span>
            <strong style="font-size: 16px;">₹<?php echo number_format($proposal['total_amount'], 2); ?></strong>
        </div>
        <div class="total-row">
            <span style="font-weight: 600; color: var(--slate);">Tax (GST 18%)</span>
            <strong style="font-size: 16px;">₹<?php echo number_format($proposal['tax_amount'], 2); ?></strong>
        </div>
        <div class="total-row grand">
            <span>Grand Total</span>
            <span>₹<?php echo number_format($proposal['grand_total'], 2); ?></span>
        </div>
    </div>

    <!-- Visual Media Plan Section -->
    <div class="page-break"></div>
    <div class="visual-heading">Visual Media Plan & Site Details</div>

    <?php
    foreach ($visual_data as $v):
        $dim = (int) $v['width'] . "X" . (int) $v['height'];
        $rateVal = floatval($v['amount']); // the offer rate, same as the table above and the PPT; sale_rate is the original card rate
        $rateFormatted = number_format($rateVal, 0, '.', '');
        $caption = "{$v['site_city']} {$dim}. {$v['light_type']} ( {$v['site_type']} ) . Rs.{$rateFormatted} PM";
        ?>
        <div class="asset-slide">
            <div
                style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 2px solid #f1f5f9; padding-bottom: 10px;">
                <img src="../../assets/img/LOGO.png" style="height: 40px; width: auto;">
                <div style="font-weight: 800; color: var(--slate); text-transform: uppercase; font-size: 12px;">
                    <?php echo $proposal['campaign_name']; ?></div>
            </div>

            <div class="image-box">
                <?php 
                $images = array_filter(explode(',', $v['image'] ?? ''));
                $imgCount = count($images);
                if ($imgCount > 0): 
                    $cols = 1;
                    if ($imgCount >= 10) $cols = 4;
                    elseif ($imgCount >= 5) $cols = 3;
                    elseif ($imgCount >= 2) $cols = 2;

                    $rows = ceil($imgCount / $cols);
                    $cellWidth = 100 / $cols;
                    $cellHeight = 480 / $rows;
                ?>
                    <table style="width: 100%; height: 100%; border-collapse: collapse; border: none; table-layout: fixed; margin: 0; padding: 0;">
                        <?php for ($r = 0; $r < $rows; $r++): ?>
                            <tr>
                                <?php for ($c = 0; $c < $cols; $c++): 
                                    $idx = $r * $cols + $c;
                                    $hasImg = isset($images[$idx]);
                                ?>
                                    <td style="width: <?php echo $cellWidth; ?>%; padding: 5px; border: none; vertical-align: middle; height: <?php echo $cellHeight; ?>px; box-sizing: border-box;">
                                        <?php if ($hasImg): ?>
                                            <img src="../../uploads/sites/<?php echo trim($images[$idx]); ?>" alt="Site" style="width: 100%; height: 100%; object-fit: <?php echo $imgCount === 1 ? 'contain' : 'cover'; ?>; border-radius: 8px; max-width: 100%; max-height: 100%;">
                                        <?php endif; ?>
                                    </td>
                                <?php endfor; ?>
                            </tr>
                        <?php endfor; ?>
                    </table>
                <?php else: ?>
                    <div style="color: #94a3b8; font-weight: 800; font-size: 20px;">NO IMAGE AVAILABLE</div>
                <?php endif; ?>
            </div>

            <div class="caption-box">
                <div class="caption-text"><?php echo $caption; ?></div>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="footer">
        <p>This is a computer generated proposal. For any queries, please contact our support team.</p>
        <p>Thank you for choosing Sudha Creative!</p>
    </div>

    <script>
        window.onload = function () {
            setTimeout(() => { window.print(); }, 800);
        }
    </script>
</body>

</html>