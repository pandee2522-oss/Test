<?php

if (php_sapi_name() !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "ไฟล์นี้ใช้สำหรับให้ Windows Task Scheduler เรียกเท่านั้น\n";
    echo "ถ้าต้องการทดสอบ ให้ดับเบิลคลิกไฟล์ daily_summary.bat แทน\n";
    exit;
}

require __DIR__ . '/config.php';
require __DIR__ . '/notify.php';

$preview = in_array('preview', $argv ?? [], true);

try {
    $pdo = db();
    $products = $pdo->query('SELECT code, name, qty, alert_qty FROM products ORDER BY qty ASC, code')->fetchAll();

    $y = $pdo->query(
        "SELECT type, SUM(qty) AS total, COUNT(*) AS times
           FROM movements
          WHERE DATE(moved_at) = CURDATE() - INTERVAL 1 DAY AND type IN ('in','out')
          GROUP BY type"
    )->fetchAll();

} catch (Throwable $e) {
    echo "เชื่อมต่อฐานข้อมูลไม่ได้ : " . $e->getMessage() . "\n";
    exit(1);
}

$totalQty = 0;
$outList  = [];
$lowList  = [];

foreach ($products as $p) {
    $qty = (int)$p['qty'];
    $totalQty += $qty;

    if ($qty <= 0)                       $outList[] = $p['name'];
    elseif ($qty <= (int)$p['alert_qty'])  $lowList[] = $p['name'] . ' ' . $qty;
}

$yIn = $yOut = 0;
foreach ($y as $row) {
    if ($row['type'] === 'in')  $yIn  = (int)$row['total'];
    if ($row['type'] === 'out') $yOut = (int)$row['total'];
}

$lines = [
    '📊 สรุปสต็อกประจำวัน',
    '────────────────────',
    'วันที่ : ' . thai_datetime(),
    '',
    'คงเหลือรวม : ' . number_format($totalQty) . ' ชิ้น จาก ' . count($products) . ' รายการ',
    'เมื่อวาน : รับเข้า ' . number_format($yIn) . ' ชิ้น / เบิกออก ' . number_format($yOut) . ' ชิ้น',
];

if ($outList) {
    $lines[] = '';
    $lines[] = '❌ หมดสต็อก ' . count($outList) . ' รายการ';
    $lines[] = '• ' . implode("\n• ", array_slice($outList, 0, 15));
    if (count($outList) > 15) $lines[] = '• (และอีก ' . (count($outList) - 15) . ' รายการ)';
}

if ($lowList) {
    $lines[] = '';
    $lines[] = '⚠️ ใกล้หมด ' . count($lowList) . ' รายการ (เหลือกี่ชิ้น)';
    $lines[] = '• ' . implode("\n• ", array_slice($lowList, 0, 15));
    if (count($lowList) > 15) $lines[] = '• (และอีก ' . (count($lowList) - 15) . ' รายการ)';
}

if (!$outList && !$lowList) {
    $lines[] = '';
    $lines[] = '✅ ทุกรายการมีของเพียงพอ ไม่มีรายการที่ต้องสั่งเพิ่ม';
}

$text    = implode("\n", $lines);
$subject = '📊 สรุปสต็อกประจำวัน ' . date('d/m/') . (date('Y') + 543);

if ($preview) {
    echo "===== ตัวอย่างข้อความ (ยังไม่ส่งออกไปไหน) =====\n\n";
    echo $text . "\n\n";
    echo "===== จบตัวอย่าง =====\n";
    exit;
}

$cfg = notify_config();
if (empty($cfg['enabled'])) {
    echo "ระบบแจ้งเตือนปิดอยู่ (notify_config.php) จึงไม่ได้ส่งอะไรออกไป\n";
    exit;
}

$res = notify_broadcast($cfg, $subject, $text);

foreach ($res as $channel => $r) {
    $name = $channel === 'line' ? 'LINE' : 'อีเมล';
    echo $name . ' : ' . (!empty($r['ok']) ? 'ส่งสำเร็จ' : 'ไม่สำเร็จ - ' . ($r['error'] ?? '')) . "\n";
}
