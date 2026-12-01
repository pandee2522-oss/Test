<?php

require __DIR__ . '/config.php';

$mode = $_GET['f'] ?? 'all';
$error = null;

try {
    $pdo = db();

    $products = $pdo->query("SELECT code, name, category, IFNULL(name_brands, '') AS brand, qty, alert_qty FROM products")->fetchAll();

    $totalQty = 0; $outCount = 0; $lowCount = 0;
    foreach ($products as $p) {
        $totalQty += (int)$p['qty'];
        if ((int)$p['qty'] <= 0)                       $outCount++;
        elseif ((int)$p['qty'] <= (int)$p['alert_qty'])  $lowCount++;
    }

    usort($products, function ($a, $b) {
        $rank = function ($p) {
            $q = (int)$p['qty'];
            if ($q <= 0) return 0;
            if ($q <= (int)$p['alert_qty']) return 1;
            return 2;
        };
        $ra = $rank($a); $rb = $rank($b);
        if ($ra !== $rb) return $ra - $rb;
        return (int)$a['qty'] - (int)$b['qty'];
    });

    $moves = [];
    if ($mode === 'report') {
        $moves = $pdo->query(
            "SELECT code, name, type, qty_change AS qty, done_by, note,
                    DATE_FORMAT(moved_at, '%d/%m/%Y') AS d,
                    DATE_FORMAT(moved_at, '%H:%i')    AS t
               FROM movements
              ORDER BY moved_at DESC, id DESC
              LIMIT 60"
        )->fetchAll();
    }

} catch (Throwable $e) {
    $error    = $e->getMessage();
    $products = []; $moves = [];
    $totalQty = $outCount = $lowCount = 0;
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function status_of($p) {
    $q = (int)$p['qty'];
    if ($q <= 0)                  return ['out', 'หมด'];
    if ($q <= (int)$p['alert_qty']) return ['low', 'ใกล้หมด'];
    return ['ok', 'ปกติ'];
}

function thai_now() {
    $m = ['', 'ม.ค.','ก.พ.','มี.ค.','เม.ย.','พ.ค.','มิ.ย.','ก.ค.','ส.ค.','ก.ย.','ต.ค.','พ.ย.','ธ.ค.'];
    return date('j') . ' ' . $m[(int)date('n')] . ' ' . (date('Y') + 543) . ' ' . date('H:i') . ' น.';
}

$shown = $mode === 'low'
    ? array_filter($products, fn($p) => (int)$p['qty'] <= (int)$p['alert_qty'])
    : $products;

$titles = [
    'all'    => ['📦 สต็อกสินค้าทั้งหมด', 'ข้อมูลล่าสุดจากคลัง'],
    'low'    => ['⚠️ สินค้าที่ต้องสั่งเพิ่ม', 'รายการที่ใกล้หมดและหมดสต็อก'],
    'report' => ['📄 ประวัติล่าสุด', 'การรับเข้า–รับออก 60 รายการล่าสุด'],
];
[$pageTitle, $pageSub] = $titles[$mode] ?? $titles['all'];
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta http-equiv="refresh" content="120" />
<meta name="theme-color" content="#0f172a" />
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet" />
<title><?= h($pageTitle) ?></title>

<style>
:root {
  --bg: #f4f6fa; --surface: #fff; --border: #e5e9f0; --text: #0f172a;
  --text-2: #475569; --muted: #8a97a8; --brand: #1d4ed8; --brand-soft: #eef4ff;
  --green: #047857; --green-soft: #e7f6f0;
  --amber: #b45309; --amber-soft: #fdf3e3;
  --red:   #b91c1c; --red-soft:   #fdeceb;
}
* { box-sizing: border-box; margin: 0; padding: 0; -webkit-tap-highlight-color: transparent; }
body {
  background: var(--bg); color: var(--text);
  font-family: "Sarabun", "IBM Plex Sans Thai", "Noto Sans Thai", "Leelawadee UI", "Segoe UI", Tahoma, sans-serif;
  font-size: 16px; line-height: 1.5; padding-bottom: 78px;
}

.top {
  background: linear-gradient(160deg, #101a2e, #0b1220); color: #fff;
  padding: 18px 18px 20px;
}
.top h1 { font-size: 20px; font-weight: 700; }
.top p  { font-size: 13px; color: #93a3b8; margin-top: 3px; }

.cards { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; padding: 14px; }
.card {
  background: var(--surface); border: 1px solid var(--border);
  border-radius: 14px; padding: 14px 15px;
}
.card.wide { grid-column: 1 / -1; display: flex; align-items: center; gap: 14px; }
.card .lab { font-size: 13px; color: var(--text-2); font-weight: 600; }
.card .val { font-size: 30px; font-weight: 700; letter-spacing: -.02em; margin-top: 4px; }
.card .val small { font-size: 14px; font-weight: 500; color: var(--muted); margin-left: 4px; }
.card.wide .val { font-size: 38px; margin: 0; }
.card.amber .val { color: var(--amber); }
.card.red   .val { color: var(--red); }

.list { padding: 0 14px; }
.item {
  background: var(--surface); border: 1px solid var(--border); border-left: 5px solid var(--border);
  border-radius: 12px; padding: 13px 15px; margin-bottom: 9px;
  display: flex; align-items: center; gap: 12px;
}
.item.ok  { border-left-color: #34d399; }
.item.low { border-left-color: #f59e0b; }
.item.out { border-left-color: #ef4444; }
.item .info { min-width: 0; flex: 1; }
.item .nm { font-size: 16px; font-weight: 600; }
.item .meta { font-size: 12px; color: var(--muted); margin-top: 2px; }
.item .qty { text-align: right; white-space: nowrap; }
.item .qty b { font-size: 22px; font-weight: 700; }
.item .qty span { font-size: 12px; color: var(--muted); margin-left: 3px; }

.pill {
  display: inline-block; margin-top: 5px; padding: 2px 10px; border-radius: 999px;
  font-size: 11.5px; font-weight: 700;
}
.pill.ok  { background: var(--green-soft); color: var(--green); }
.pill.low { background: var(--amber-soft); color: var(--amber); }
.pill.out { background: var(--red-soft);   color: var(--red); }

.mv { background: var(--surface); border: 1px solid var(--border); border-radius: 12px;
      padding: 12px 14px; margin-bottom: 8px; display: flex; gap: 11px; align-items: center; }
.mv .ico {
  width: 36px; height: 36px; border-radius: 10px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center; font-size: 15px; font-weight: 700;
}
.mv .ico.in     { background: var(--green-soft); color: var(--green); }
.mv .ico.out    { background: var(--red-soft);   color: var(--red); }
.mv .ico.edit   { background: var(--brand-soft); color: var(--brand); }
.mv .ico.delete { background: #eef1f5;           color: #64748b; }
.mv .info { flex: 1; min-width: 0; }
.mv .nm { font-size: 14.5px; font-weight: 600; }
.mv .meta { font-size: 11.5px; color: var(--muted); margin-top: 2px; }
.mv .num { font-size: 16px; font-weight: 700; white-space: nowrap; }
.mv .num.in     { color: var(--green); }
.mv .num.out    { color: var(--red); }
.mv .num.edit   { color: var(--brand); }
.mv .num.delete { color: var(--muted); }

.empty { text-align: center; color: var(--muted); padding: 50px 20px; }
.empty b { display: block; font-size: 17px; color: var(--text-2); margin-bottom: 6px; }

.err {
  margin: 14px; padding: 15px; background: var(--red-soft);
  border: 1px solid #f5c9c6; border-radius: 12px; color: #8f1a17; font-size: 14px; line-height: 1.7;
}

.updated { text-align: center; font-size: 12px; color: var(--muted); padding: 6px 0 18px; }

.nav {
  position: fixed; left: 0; right: 0; bottom: 0; z-index: 10;
  background: rgba(255,255,255,.97); border-top: 1px solid var(--border);
  display: flex; padding: 8px 6px calc(8px + env(safe-area-inset-bottom));
}
.nav a {
  flex: 1; text-align: center; text-decoration: none; color: var(--muted);
  font-size: 11.5px; padding: 5px 2px; border-radius: 10px;
}
.nav a i { display: block; font-size: 19px; font-style: normal; margin-bottom: 2px; }
.nav a.on { color: var(--brand); font-weight: 700; background: var(--brand-soft); }
</style>
</head>
<body>

<div class="top">
  <h1><?= h($pageTitle) ?></h1>
  <p><?= h($pageSub) ?></p>
</div>

<?php if ($error): ?>
  <div class="err">
    <b>⚠ เชื่อมต่อฐานข้อมูลไม่ได้</b><br>
    กรุณาตรวจสอบว่าเปิด MySQL ใน XAMPP Control Panel แล้ว<br>
    <span style="font-size:12px;opacity:.75"><?= h($error) ?></span>
  </div>

<?php elseif ($mode === 'report'): ?>
  <?php
    $typeInfo = [
      'in'     => ['↓', 'รับเข้า'],
      'out'    => ['↑', 'รับออก'],
      'edit'   => ['✎', 'แก้ไขข้อมูล'],
      'delete' => ['✕', 'ลบสินค้า'],
    ];
  ?>
  <div class="list" style="padding-top:14px">
    <?php if (!$moves): ?>
      <div class="empty"><b>ยังไม่มีประวัติ</b>เมื่อมีการรับเข้าหรือเบิกออก รายการจะแสดงที่นี่</div>
    <?php else: foreach ($moves as $m):
      [$ico, $label] = $typeInfo[$m['type']] ?? $typeInfo['in'];
      $q = (int)$m['qty'];
      $numText = $m['type'] === 'in'  ? '+' . number_format($q)
               : ($m['type'] === 'out' ? '−' . number_format($q)
               : ($q > 0 ? '+' . number_format($q) : ($q < 0 ? '−' . number_format(abs($q)) : '—')));
    ?>
      <div class="mv">
        <div class="ico <?= h($m['type']) ?>"><?= $ico ?></div>
        <div class="info">
          <div class="nm"><?= h($m['name']) ?></div>
          <div class="meta">
            <?= h($label) ?><?= $m['done_by'] ? ' โดย ' . h($m['done_by']) : '' ?>
            • <?= h($m['d']) ?> <?= h($m['t']) ?> น.
          </div>
        </div>
        <div class="num <?= h($m['type']) ?>"><?= h($numText) ?></div>
      </div>
    <?php endforeach; endif; ?>
  </div>

<?php else: ?>
  <div class="cards">
    <div class="card wide">
      <div>
        <div class="lab">📦 สินค้าคงเหลือทั้งหมด</div>
        <div class="val"><?= number_format($totalQty) ?><small>ชิ้น</small></div>
      </div>
      <div style="margin-left:auto;text-align:right">
        <div class="lab">รายการ</div>
        <div class="val" style="font-size:26px"><?= number_format(count($products)) ?></div>
      </div>
    </div>

    <div class="card amber">
      <div class="lab">⚠️ ใกล้หมด</div>
      <div class="val"><?= number_format($lowCount) ?><small>รายการ</small></div>
    </div>

    <div class="card red">
      <div class="lab">❌ หมดสต็อก</div>
      <div class="val"><?= number_format($outCount) ?><small>รายการ</small></div>
    </div>
  </div>

  <div class="list">
    <?php if (!$shown): ?>
      <div class="empty">
        <?php if ($mode === 'low'): ?>
          <b>ไม่มีสินค้าที่ต้องสั่งเพิ่ม</b>ทุกรายการมีจำนวนมากกว่าจุดแจ้งเตือน
        <?php else: ?>
          <b>ยังไม่มีสินค้าในคลัง</b>เพิ่มสินค้าได้จากหน้าจัดการคลัง
        <?php endif; ?>
      </div>
    <?php else: foreach ($shown as $p): [$key, $label] = status_of($p); ?>
      <div class="item <?= $key ?>">
        <div class="info">
          <div class="nm"><?= h($p['name']) ?></div>
          <div class="meta"><?= h($p['code']) ?> • <?= h($p['category']) ?><?= $p['brand'] !== '' ? ' • ' . h($p['brand']) : '' ?> • เตือนที่ <?= (int)$p['alert_qty'] ?> ชิ้น</div>
        </div>
        <div class="qty">
          <b><?= number_format((int)$p['qty']) ?></b><span>ชิ้น</span>
          <div class="pill <?= $key ?>"><?= $label ?></div>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>
<?php endif; ?>

<div class="updated">ข้อมูล ณ <?= thai_now() ?> • หน้านี้อัปเดตเองทุก 2 นาที</div>

<nav class="nav">
  <a href="view.php"           class="<?= $mode === 'all'    ? 'on' : '' ?>"><i>📦</i>ทั้งหมด</a>
  <a href="view.php?f=low"     class="<?= $mode === 'low'    ? 'on' : '' ?>"><i>⚠️</i>ใกล้หมด</a>
  <a href="view.php?f=report"  class="<?= $mode === 'report' ? 'on' : '' ?>"><i>📄</i>ประวัติ</a>
  <a href="index.html#stock"><i>✏️</i>จัดการคลัง</a>
</nav>

</body>
</html>
