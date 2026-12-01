<?php

header('Content-Type: application/json; charset=utf-8');

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/php_error.log');

require __DIR__ . '/config.php';
require __DIR__ . '/notify.php';

$DEFERRED = [];

function defer_notify(PDO $pdo, $productId) {
    global $DEFERRED;
    $DEFERRED[] = $productId;
}

function ok($data = []) {
    global $DEFERRED;

    $json = json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE);

    ignore_user_abort(true);
    set_time_limit(60);

    if (!headers_sent()) {
        header('Content-Length: ' . strlen($json));
        header('Connection: close');
    }
    echo $json;

    while (ob_get_level() > 0) @ob_end_flush();
    @flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

    if ($DEFERRED) {
        try {
            $pdo = db();
            foreach ($DEFERRED as $productId) notify_check($pdo, $productId);
        } catch (Throwable $e) {
            @file_put_contents(__DIR__ . '/notify_log.txt',
                date('Y-m-d H:i:s') . ' | แจ้งเตือนผิดพลาด | ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
        }
    }
    exit;
}

function fail($msg, $extra = [])     { echo json_encode(['ok' => false, 'error' => $msg] + $extra, JSON_UNESCAPED_UNICODE); exit; }

$input  = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? $_GET['action'] ?? 'list';

function str_in($key, $max = 255) { global $input; return mb_substr(trim((string)($input[$key] ?? '')), 0, $max); }
function int_in($key)             { global $input; return (int)($input[$key] ?? 0); }
function key_in($key, $max = 30)  { $v = str_in($key, $max); return $v === '0' ? '' : $v; }

try {
    $pdo = db();

    switch ($action) {

        case 'list':
            ok(fetch_all($pdo));

        case 'add_product':
            $code   = str_in('code', 30);
            $name   = str_in('name', 150);
            $cat    = str_in('category', 80);
            $brand  = clean_name(str_in('brand', 80));
            $qty    = max(0, int_in('qty'));
            $minQty = max(0, int_in('min_qty'));
            $person = str_in('person', 100);
            $note   = str_in('note');

            if ($name === '' || $cat === '') fail('กรุณาเลือกสีและกรอกหมวดหมู่ให้ครบ');

            $name = clean_name($name);

            $pdo->beginTransaction();

            $st = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
            $st->execute([$code]);
            $exist = $st->fetch();

            if ($exist) {
                $pdo->prepare('UPDATE products SET qty = qty + ? WHERE code = ?')
                    ->execute([$qty, $exist['code']]);

                add_movement($pdo, $exist, 'in', $qty, $person, $note ?: 'รับสินค้าเข้าคลัง');
                $pdo->commit();

                defer_notify($pdo, $exist['code']);
                ok(['mode' => 'receive', 'name' => $exist['name']] + fetch_all($pdo));
            }

            if ($dup = find_by_name($pdo, $name, 0, $cat, $brand)) {
                $pdo->rollBack();
                fail('มีสินค้าสี "' . $name . '" หมวด ' . $cat . ($brand !== '' ? ' แบรนด์ ' . $brand : '') . ' อยู่แล้วในรหัส ' . $dup['code'] .
                     ' (คงเหลือ ' . $dup['qty'] . ' ชิ้น)' . "\n\n" .
                     'ถ้าต้องการเพิ่มจำนวนให้สินค้าตัวเดิม ให้ใช้แท็บ "เติมสต็อกรหัสเดิม" แล้วเลือกรหัส ' . $dup['code'],
                     ['duplicate' => $dup['code']]);
            }

            $brandKey = brand_key_for($pdo, $brand);
            if ($code === '') $code = next_code($pdo);
            $pdo->prepare('INSERT INTO products (code, name, category, name_brands, qty, alert_qty, note) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$code, $name, category_key_for($pdo, $cat), $brandKey, $qty, $minQty, $note]);

            $product = ['code' => $code, 'name' => $name, 'category' => $cat, 'name_brands' => $brandKey];

            if ($qty > 0) add_movement($pdo, $product, 'in', $qty, $person, $note ?: 'เพิ่มสินค้าใหม่เข้าคลัง');

            $pdo->commit();

            defer_notify($pdo, $code);
            ok(['mode' => 'create', 'name' => $name, 'code' => $code] + fetch_all($pdo));

        case 'issue':
            $id     = str_in('product_id', 30);
            $qty    = max(1, int_in('qty'));
            $person = str_in('person', 100);
            $note   = str_in('note');

            if ($person === '') fail('กรุณาระบุชื่อผู้เบิกสินค้า');

            $pdo->beginTransaction();

            $st = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
            $st->execute([$id]);
            $p = $st->fetch();

            if (!$p) { $pdo->rollBack(); fail('ไม่พบสินค้าที่ต้องการเบิก'); }

            if ($qty > (int)$p['qty']) {
                $pdo->rollBack();
                fail('สินค้าในคลังมีเพียง ' . $p['qty'] . ' ชิ้น ไม่สามารถนำออก ' . $qty . ' ชิ้นได้',
                     ['available' => (int)$p['qty']]);
            }

            $pdo->prepare('UPDATE products SET qty = qty - ? WHERE code = ?')->execute([$qty, $id]);
            add_movement($pdo, $p, 'out', $qty, $person, $note ?: 'เบิกสินค้าออกจากคลัง');

            $pdo->commit();

            defer_notify($pdo, $id);
            ok(['name' => $p['name']] + fetch_all($pdo));

        case 'update_product':
            $id     = key_in('id');
            $code   = str_in('code', 30);
            $name   = str_in('name', 150);
            $cat    = str_in('category', 80);
            $brand  = clean_name(str_in('brand', 80));
            $qty    = max(0, int_in('qty'));
            $minQty = max(0, int_in('min_qty'));
            $person = str_in('person', 100);
            $note   = str_in('note');

            $pdo->beginTransaction();

            $st = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
            $st->execute([$id]);
            $p = $st->fetch();
            if (!$p) { $pdo->rollBack(); fail('ไม่พบสินค้าที่ต้องการแก้ไข'); }
            $code = $p['code'];


            $name = clean_name($name);
            if ($dup = find_by_name($pdo, $name, $id, $cat, $brand)) {
                $pdo->rollBack();
                fail('มีสินค้าสี "' . $name . '" หมวด ' . $cat . ($brand !== '' ? ' แบรนด์ ' . $brand : '') . ' อยู่แล้วในรหัส ' . $dup['code'] .
                     ' กรุณาเลือกสี หมวดหมู่ หรือแบรนด์ให้ต่างกัน เพื่อไม่ให้ข้อมูลในคลังซ้ำซ้อน',
                     ['duplicate' => $dup['code']]);
            }

            $changes = [];
            if ($p['code']     !== $code)          $changes[] = 'รหัส ' . $p['code'] . ' ➜ ' . $code;
            if ($p['name']     !== $name)          $changes[] = 'ชื่อ ' . $p['name'] . ' ➜ ' . $name;
            if ($p['category'] !== $cat)           $changes[] = 'หมวดหมู่ ' . $p['category'] . ' ➜ ' . $cat;
            $oldBrand = (string)($p['name_brands'] ?? '');
            if (name_key($oldBrand) !== name_key($brand)) $changes[] = 'แบรนด์ ' . ($oldBrand !== '' ? $oldBrand : 'ไม่ระบุ') . ' ➜ ' . ($brand !== '' ? $brand : 'ไม่ระบุ');
            if ((int)$p['qty'] !== $qty)           $changes[] = 'จำนวน ' . $p['qty'] . ' ➜ ' . $qty . ' ชิ้น';
            if ((int)$p['alert_qty'] !== $minQty)  $changes[] = 'จุดแจ้งเตือน ' . $p['alert_qty'] . ' ➜ ' . $minQty;

            if ($p['note'] !== $note) {
                $changes[] = $p['note'] === '' ? 'เพิ่มหมายเหตุ "' . $note . '"'
                           : ($note === ''     ? 'ลบหมายเหตุ "' . $p['note'] . '" ออก'
                                               : 'หมายเหตุ "' . $p['note'] . '" ➜ "' . $note . '"');
            }

            if (empty($changes)) { $pdo->rollBack(); ok(['unchanged' => true] + fetch_all($pdo)); }

            $brandKey = brand_key_for($pdo, $brand);
            $pdo->prepare('UPDATE products SET name = ?, category = ?, name_brands = ?, qty = ?, alert_qty = ?, note = ? WHERE code = ?')
                ->execute([$name, category_key_for($pdo, $cat), $brandKey, $qty, $minQty, $note, $id]);

            $diff = $qty - (int)$p['qty'];
            $snap = ['code' => $code, 'name' => $name, 'category' => $cat, 'name_brands' => $brandKey];
            add_movement($pdo, $snap, 'edit', $diff, $person, 'แก้ไข: ' . implode(' , ', $changes));

            $pdo->commit();

            defer_notify($pdo, $id);
            ok(fetch_all($pdo));

        case 'delete_product':
            $id     = key_in('id');
            $person = str_in('person', 100);

            $pdo->beginTransaction();

            $st = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
            $st->execute([$id]);
            $p = $st->fetch();
            if (!$p) { $pdo->rollBack(); fail('ไม่พบสินค้าที่ต้องการลบ'); }

            add_movement($pdo, $p, 'delete', (int)$p['qty'], $person,
                         'ลบสินค้าออกจากคลัง (ตอนลบมีคงเหลือ ' . $p['qty'] . ' ชิ้น)');

            $pdo->prepare('DELETE FROM products WHERE code = ?')->execute([$id]);

            $pdo->commit();
            ok(['name' => $p['name']] + fetch_all($pdo));

        case 'order_add':
            $person = str_in('person', 100);
            $note   = str_in('note');
            $eta    = str_in('eta', 10);

            if ($person === '') fail('กรุณาระบุชื่อผู้บันทึกการสั่งซื้อ');
            if ($eta !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eta)) $eta = '';

            $items = order_items_in($pdo);

            $now = date('Y-m-d H:i:s');
            $pdo->beginTransaction();

            $supplierId = pick_supplier($pdo, str_in('supplier_id', 10));
            $poNo       = next_doc_no($pdo, 'purchase_orders', 'po_no', 'PO-');

            save_order_items($pdo, $poNo, $items, [$supplierId, 'ordered', $person, emp_code($pdo, $person), $note, $now,
                                                    $eta !== '' ? $eta : null]);
            $pdo->commit();

            ok(['po'    => $poNo,
                'name'  => $items[0]['name'],
                'count' => count($items)] + fetch_all($pdo));

        case 'order_update':
            $id     = key_in('id');
            $eta    = str_in('eta', 10);
            $person = str_in('person', 100);
            if ($person === '') fail('กรุณาระบุชื่อผู้บันทึกการสั่งซื้อ');
            if ($eta !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eta)) $eta = '';

            $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_no = ?');
            $st->execute([$id]);
            $o = $st->fetch();
            if (!$o) fail('ไม่พบใบสั่งซื้อที่ต้องการแก้ไข');
            if (!in_array($o['status'], ['ordered', 'shipping'], true))
                fail('ใบสั่งซื้อนี้ปิดไปแล้ว จึงแก้ไขไม่ได้');

            $items = order_items_in($pdo);

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM purchase_orders WHERE po_no = ?')->execute([$id]);
            save_order_items($pdo, $id, $items, [pick_supplier($pdo, str_in('supplier_id', 10)), $o['status'], $person,
                                                 emp_code($pdo, $person), str_in('note'), $o['ordered_at'],
                                                 $eta !== '' ? $eta : null]);
            $pdo->commit();

            ok(['po' => $o['po_no'], 'count' => count($items)] + fetch_all($pdo));

        case 'order_status':
            $id     = key_in('id');
            $status = str_in('status', 20);
            if (!in_array($status, ['ordered', 'shipping', 'cancelled'], true))
                fail('สถานะไม่ถูกต้อง');

            $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_no = ?');
            $st->execute([$id]);
            $o = $st->fetch();
            if (!$o) fail('ไม่พบใบสั่งซื้อ');
            if ($o['status'] === 'received')
                fail('ใบสั่งซื้อนี้รับของเข้าคลังไปแล้ว จึงเปลี่ยนสถานะไม่ได้');

            $pdo->prepare('UPDATE purchase_orders SET status = ? WHERE po_no = ?')
                ->execute([$status, $id]);

            ok(['po' => $o['po_no'], 'status' => $status, 'name' => order_label($pdo, $id)] + fetch_all($pdo));

        case 'order_receive':
            $id     = key_in('id');
            $person = str_in('person', 100);
            $note   = str_in('note');
            $want   = $input['items'] ?? [];

            if ($person === '') fail('กรุณาระบุชื่อผู้รับของเข้าคลัง');
            if (!is_array($want) || !$want) fail('กรุณาระบุจำนวนที่ได้รับจริงอย่างน้อย 1 รายการ');

            $recvOf = [];
            foreach ($want as $w) $recvOf[(int)($w['id'] ?? 0)] = max(0, (int)($w['qty'] ?? 0));
            if (array_sum($recvOf) < 1) fail('กรุณากรอกจำนวนที่ได้รับจริงให้มากกว่า 0 อย่างน้อย 1 รายการ');

            $pdo->beginTransaction();

            $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_no = ? FOR UPDATE');
            $st->execute([$id]);
            $o = $st->fetch();
            if (!$o) { $pdo->rollBack(); fail('ไม่พบใบสั่งซื้อ'); }
            if ($o['status'] === 'received')  { $pdo->rollBack(); fail('ใบสั่งซื้อนี้รับเข้าคลังไปแล้ว'); }
            if ($o['status'] === 'cancelled') { $pdo->rollBack(); fail('ใบสั่งซื้อนี้ถูกยกเลิกไปแล้ว'); }

            $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_no = ? ORDER BY line_no');
            $st->execute([$id]);
            $lines = $st->fetchAll();
            if (!$lines) { $pdo->rollBack(); fail('ใบสั่งซื้อนี้ไม่มีรายการสินค้า'); }

            $now   = date('Y-m-d H:i:s');
            $rcNo  = next_doc_no($pdo, 'purchase_orders', 'receipt_no', 'RC-');

            $touched  = [];
            $gotNames = [];
            $gotTotal = 0;
            $newCount = 0;

            foreach ($lines as $line) {
                $recv = $recvOf[(int)$line['line_no']] ?? 0;
                if ($recv < 1) continue;

                $p = null;
                if ($line['product_code'] !== null) {
                    $q = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
                    $q->execute([$line['product_code']]);
                    $p = $q->fetch() ?: null;
                }
                if (!$p && ($hit = find_by_name($pdo, $line['name'], 0, $line['category'], $line['name_brands'] ?? ''))) {
                    $q = $pdo->prepare('SELECT * FROM products WHERE code = ? FOR UPDATE');
                    $q->execute([$hit['code']]);
                    $p = $q->fetch() ?: null;
                }

                $created = false;
                if (!$p) {
                    $code = next_code($pdo);
                    $brandKey = $line['name_brands'];

                    $pdo->prepare('INSERT INTO products (code, name, category, name_brands, qty, alert_qty) VALUES (?, ?, ?, ?, 0, ?)')
                        ->execute([$code, $line['name'], category_key_for($pdo, $line['category']), $brandKey, (int)$line['alert_qty']]);

                    $p = ['code' => $code, 'name' => $line['name'], 'category' => $line['category'], 'name_brands' => $brandKey, 'qty' => 0];
                    $created = true;
                    $newCount++;

                }

                $pdo->prepare('UPDATE products SET qty = qty + ? WHERE code = ?')->execute([$recv, $p['code']]);

                $short = 'รับของเข้าคลังตามใบสั่งซื้อ ' . $o['po_no'] . ' / ใบรับของ ' . $rcNo;
                if ($recv < (int)$line['qty_ordered'])
                    $short .= ' (สั่ง ' . $line['qty_ordered'] . ' ได้รับจริง ' . $recv . ')';
                if ($created)                  $short .= ' [สร้างรายการสินค้าใหม่]';
                if ($note !== '')              $short .= ' • ' . $note;

                add_movement($pdo, $p, 'in', $recv, $person, $short);


                $pdo->prepare('UPDATE purchase_orders SET qty_received = ?, product_code = ?, name_brands = ? WHERE po_no = ? AND line_no = ?')
                    ->execute([$recv, $p['code'], $p['name_brands'] ?? null, $id, $line['line_no']]);

                $touched[]  = $p['code'];
                $gotNames[] = $p['name'];
                $gotTotal  += $recv;
            }

            $pdo->prepare(
                'UPDATE purchase_orders
                    SET status = ?, received_by = ?, received_by_code = ?, received_at = ?,
                        receipt_no = ?, receipt_date = ?, receipt_note = ?
                  WHERE po_no = ?'
            )->execute(['received', $person, emp_code($pdo, $person), $now, $rcNo, date('Y-m-d'), $note, $id]);

            $pdo->commit();

            foreach ($touched as $tid) defer_notify($pdo, $tid);

            ok(['po'      => $o['po_no'],
                'receipt' => $rcNo,
                'name'    => implode(' , ', $gotNames),
                'qty'     => $gotTotal,
                'lines'   => count($gotNames),
                'created' => $newCount] + fetch_all($pdo));

        case 'order_delete':
            $id = key_in('id');
            $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_no = ?');
            $st->execute([$id]);
            $o = $st->fetch();
            if (!$o) fail('ไม่พบใบสั่งซื้อที่ต้องการลบ');

            $label = order_label($pdo, $id);

            $pdo->prepare('DELETE FROM purchase_orders WHERE po_no = ?')->execute([$id]);
            ok(['po' => $o['po_no'], 'name' => $label] + fetch_all($pdo));

        case 'supplier_save':
            $sid  = key_in('id', 10);
            $name = clean_name(str_in('name', 150));
            if ($name === '') fail('กรุณากรอกชื่อร้านค้า');

            $dup = $pdo->prepare('SELECT code FROM suppliers WHERE name = ? AND code <> ?');
            $dup->execute([$name, $sid]);
            if ($dup->fetchColumn() !== false) fail('มีร้าน "' . $name . '" อยู่แล้ว');

            if ($sid !== '') {
                $pdo->prepare('UPDATE suppliers SET name = ?, phone = ?, line_id = ?, note = ?, active = ? WHERE code = ?')
                    ->execute([$name, str_in('phone', 30), str_in('line_id', 50),
                               str_in('note'), int_in('active') ? 1 : 0, $sid]);
            } else {
                $sid = next_doc_no($pdo, 'suppliers', 'code', 'SUP', 2);
                $pdo->prepare('INSERT INTO suppliers (code, name, phone, line_id, note, active)
                               VALUES (?, ?, ?, ?, ?, 1)')
                    ->execute([$sid, $name, str_in('phone', 30),
                               str_in('line_id', 50), str_in('note')]);
            }
            ok(['id' => $sid, 'name' => $name] + fetch_all($pdo));

        case 'supplier_delete':
            $sid = key_in('id', 10);
            $st  = $pdo->prepare('SELECT name FROM suppliers WHERE code = ?');
            $st->execute([$sid]);
            $sname = $st->fetchColumn();
            if ($sname === false) fail('ไม่พบร้านค้าที่ต้องการลบ');

            $used = $pdo->prepare('SELECT COUNT(*) FROM purchase_orders WHERE supplier_code = ?');
            $used->execute([$sid]);
            if ((int)$used->fetchColumn() > 0)
                fail('ร้าน "' . $sname . '" มีใบสั่งซื้อหรือใบรับของอยู่ จึงลบไม่ได้' . "\n\n" .
                     'ถ้าเลิกใช้ร้านนี้แล้ว ให้กดปิดการใช้งานแทน เอกสารเก่าจะยังอยู่ครบ');

            $pdo->prepare('DELETE FROM suppliers WHERE code = ?')->execute([$sid]);
            ok(['name' => $sname] + fetch_all($pdo));

        case 'employee_save':
            $eid  = key_in('id', 10);
            $name = clean_name(str_in('name', 100));
            if ($name === '') fail('กรุณากรอกชื่อพนักงาน');

            $dup = $pdo->prepare('SELECT code FROM employees WHERE name = ? AND code <> ?');
            $dup->execute([$name, $eid]);
            if ($dup->fetchColumn() !== false) fail('มีพนักงานชื่อ "' . $name . '" อยู่แล้ว');

            $role = in_array(str_in('role', 10), ['admin', 'staff', 'viewer'], true) ? str_in('role', 10) : 'staff';

            if ($eid !== '') {
                $pdo->prepare('UPDATE employees SET name = ?, active = ?, role = ? WHERE code = ?')
                    ->execute([$name, int_in('active') ? 1 : 0, $role, $eid]);
            } else {
                $eid = next_doc_no($pdo, 'employees', 'code', 'EMP', 2);
                $pdo->prepare('INSERT INTO employees (code, name, active, role) VALUES (?, ?, 1, ?)')
                    ->execute([$eid, $name, $role]);
            }
            ok(['id' => $eid, 'name' => $name] + fetch_all($pdo));

        case 'employee_delete':
            $eid = key_in('id', 10);
            $st  = $pdo->prepare('SELECT name FROM employees WHERE code = ?');
            $st->execute([$eid]);
            $ename = $st->fetchColumn();
            if ($ename === false) fail('ไม่พบพนักงานที่ต้องการลบ');

            $used = $pdo->prepare('SELECT (SELECT COUNT(*) FROM movements       WHERE done_by_code = ?)
                                        + (SELECT COUNT(*) FROM purchase_orders WHERE ordered_by_code = ? OR received_by_code = ?)');
            $used->execute([$eid, $eid, $eid]);
            if ((int)$used->fetchColumn() > 0)
                fail('"' . $ename . '" เคยทำรายการในระบบไว้ จึงลบไม่ได้' . "\n\n" .
                     'ถ้าลาออกแล้ว ให้กดปิดการใช้งานแทน ประวัติที่เคยทำไว้จะยังอยู่ครบ');

            $pdo->prepare('DELETE FROM employees WHERE code = ?')->execute([$eid]);
            ok(['name' => $ename] + fetch_all($pdo));

        case 'stamp':
            ok(['stamp' => data_stamp($pdo)]);

        case 'test_notify':
            $res = notify_test();
            if (empty($res['ok'])) fail($res['error'] ?? $res['detail'] ?? 'ส่งข้อความทดสอบไม่สำเร็จ');
            ok(['detail' => $res['detail'] ?? 'ส่งข้อความทดสอบเรียบร้อย']);

        case 'clear_all':
            $pdo->exec('DELETE FROM purchase_orders');
            $pdo->exec('DELETE FROM movements');
            $pdo->exec('DELETE FROM products');
            $pdo->exec('ALTER TABLE movements AUTO_INCREMENT = 1');
            ok(fetch_all($pdo));

        default:
            fail('ไม่รู้จักคำสั่ง: ' . $action);
    }

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();

    $msg = $e->getMessage();
    if (str_contains($msg, 'Unknown database'))              $msg = 'ยังไม่ได้สร้างฐานข้อมูล stock_db กรุณา import ไฟล์ database.sql ใน phpMyAdmin ก่อน';
    elseif (str_contains($msg, "doesn't exist"))             $msg = 'ยังไม่ได้สร้างตารางในฐานข้อมูล กรุณา import ไฟล์ database.sql ใน phpMyAdmin ก่อน';
    elseif (str_contains($msg, 'Connection refused')
         || str_contains($msg, "Can't connect"))             $msg = 'เชื่อมต่อ MySQL ไม่ได้ กรุณาเปิด MySQL ใน XAMPP Control Panel';
    elseif (str_contains($msg, 'Access denied'))             $msg = 'ชื่อผู้ใช้หรือรหัสผ่านฐานข้อมูลไม่ถูกต้อง กรุณาตรวจสอบไฟล์ config.php';

    http_response_code(500);
    fail($msg);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    fail($e->getMessage());
}

function add_movement(PDO $pdo, array $product, $type, $qty, $person, $note, $movedAt = null) {
    $sql = 'INSERT INTO movements (product_code, code, name, category, brand, type, qty_change, done_by, done_by_code, note, moved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $pdo->prepare($sql)->execute([
        $product['code'],
        $product['code'],
        $product['name'],
        $product['category'],
        $product['name_brands'] ?? '',
        $type,
        $qty,
        $person,
        emp_code($pdo, $person),
        $note,
        $movedAt ?: date('Y-m-d H:i:s'),
    ]);
}

function emp_code(PDO $pdo, $name) {
    static $cache = [];
    $name = trim((string)$name);
    if ($name === '') return null;
    if (array_key_exists($name, $cache)) return $cache[$name];

    $st = $pdo->prepare('SELECT code FROM employees WHERE name = ?');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    return $cache[$name] = ($id === false ? null : $id);
}

function next_doc_no(PDO $pdo, $table, $column, $prefix, $pad = 4) {
    $max = 0;
    $pattern = '^' . $prefix . '[0-9]+$';
    $q = $pdo->prepare("SELECT $column AS n FROM $table WHERE $column REGEXP ?");
    $q->execute([$pattern]);
    foreach ($q as $row) {
        $max = max($max, (int)substr($row['n'], strlen($prefix)));
    }
    do {
        $max++;
        $no  = $prefix . str_pad((string)$max, $pad, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
        $chk->execute([$no]);
    } while ((int)$chk->fetchColumn() > 0);

    return $no;
}

function pick_supplier(PDO $pdo, $code) {
    $code = trim((string)$code);
    if ($code !== '') {
        $st = $pdo->prepare('SELECT code FROM suppliers WHERE code = ?');
        $st->execute([$code]);
        if ($st->fetchColumn() !== false) return $code;
    }
    $rows = $pdo->query('SELECT code FROM suppliers WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
    return count($rows) === 1 ? $rows[0] : null;
}

function clean_name($name) {
    return trim(preg_replace('/\s+/u', ' ', $name));
}

function brand_key_for(PDO $pdo, $name, $strict = true) {
    $name = clean_name((string)$name);
    if ($name === '') return null;
    $st = $pdo->prepare('SELECT name_brands FROM brands WHERE name_brands = ?');
    $st->execute([$name]);
    $key = $st->fetchColumn();
    if ($key !== false) return $key;
    if ($strict) fail('ไม่พบแบรนด์ "' . $name . '" ในระบบ กรุณาเลือกจากรายการ' . "\n\n" .
                      'ถ้าเป็นแบรนด์ใหม่ ให้เพิ่มในตาราง brands ของฐานข้อมูลก่อน');
    return null;
}

function category_key_for(PDO $pdo, $name) {
    $name = clean_name((string)$name);
    if ($name === '') return '';
    $st = $pdo->prepare('SELECT name FROM categories WHERE name = ?');
    $st->execute([$name]);
    $key = $st->fetchColumn();
    if ($key !== false) return $key;
    $pdo->prepare('INSERT INTO categories (name) VALUES (?)')->execute([$name]);
    return $name;
}

function name_key($s) {
    return mb_strtolower(preg_replace('/\s+/u', '', $s));
}

function find_by_name(PDO $pdo, $name, $exceptCode = '', $cat = null, $brand = null) {
    $key = name_key($name);
    if ($key === '') return null;

    $rows = $pdo->query("SELECT code, name, category, IFNULL(name_brands, '') AS brand, qty FROM products");
    foreach ($rows as $row) {
        if ($exceptCode && $row['code'] === $exceptCode) continue;
        if (name_key($row['name']) !== $key) continue;
        if ($cat !== null && name_key($row['category']) !== name_key($cat)) continue;
        if ($brand !== null && name_key($row['brand']) !== name_key($brand)) continue;
        return $row;
    }
    return null;
}

function next_code(PDO $pdo) {
    $max = 0;
    foreach ($pdo->query("SELECT code FROM products WHERE code REGEXP '^P[0-9]+$'") as $row) {
        $max = max($max, (int)substr($row['code'], 1));
    }
    do {
        $max++;
        $code = 'P' . str_pad((string)$max, 4, '0', STR_PAD_LEFT);
        $chk  = $pdo->prepare('SELECT COUNT(*) FROM products WHERE code = ?');
        $chk->execute([$code]);
    } while ((int)$chk->fetchColumn() > 0);

    return $code;
}

function fetch_all(PDO $pdo) {
    $products = $pdo->query(
        "SELECT p.code AS id, p.code, p.name, p.category,
                IFNULL(p.name_brands, '') AS brand, p.qty, p.alert_qty AS minQty, p.note
           FROM products p
          ORDER BY p.code"
    )->fetchAll();

    $movements = $pdo->query(
        "SELECT id, product_code AS productId, code, name, category, brand, type, qty_change AS qty,
                done_by AS person, done_by_code AS employeeId, note,
                DATE_FORMAT(moved_at, '%Y-%m-%dT%H:%i:%s') AS date
           FROM movements
          ORDER BY moved_at"
    )->fetchAll();

    $rows = $pdo->query(
        "SELECT po_no, line_no, supplier_code, status, ordered_by, ordered_by_code, received_by, received_by_code, note,
                DATE_FORMAT(ordered_at,  '%Y-%m-%dT%H:%i:%s') AS orderedAt,
                DATE_FORMAT(received_at, '%Y-%m-%dT%H:%i:%s') AS receivedAt,
                DATE_FORMAT(expected_date, '%Y-%m-%d')        AS eta,
                receipt_no, DATE_FORMAT(receipt_date, '%Y-%m-%d') AS receiptDate, receipt_note,
                product_code, name, category, IFNULL(name_brands, '') AS brand,
                qty_ordered, qty_received, alert_qty
           FROM purchase_orders
          ORDER BY FIELD(status, 'shipping', 'ordered', 'received', 'cancelled'), ordered_at DESC, po_no DESC, line_no"
    )->fetchAll();

    $orders   = [];
    $receipts = [];
    foreach ($rows as $r) {
        $no = $r['po_no'];
        if (!isset($orders[$no])) {
            $orders[$no] = ['id' => $no, 'no' => $no, 'supplierId' => $r['supplier_code'], 'status' => $r['status'],
                            'person' => $r['ordered_by'], 'employeeId' => $r['ordered_by_code'],
                            'receiver' => $r['received_by'], 'receiverId' => $r['received_by_code'], 'note' => $r['note'],
                            'orderedAt' => $r['orderedAt'], 'receivedAt' => $r['receivedAt'], 'eta' => $r['eta'],
                            'items' => [], 'qty' => 0, 'qtyReceived' => 0];
        }
        $orders[$no]['items'][] = ['id' => $r['line_no'], 'orderId' => $no, 'productId' => $r['product_code'],
                                   'code' => (string)$r['product_code'], 'name' => $r['name'],
                                   'category' => $r['category'], 'brand' => $r['brand'], 'qty' => $r['qty_ordered'],
                                   'qtyReceived' => $r['qty_received'], 'minQty' => $r['alert_qty']];
        $orders[$no]['qty']         += (int)$r['qty_ordered'];
        $orders[$no]['qtyReceived'] += (int)$r['qty_received'];

        $rc = $r['receipt_no'];
        if ($rc === null) continue;
        if (!isset($receipts[$rc])) {
            $receipts[$rc] = ['id' => $rc, 'no' => $rc, 'supplierId' => $r['supplier_code'],
                              'employeeId' => $r['received_by_code'], 'orderId' => $no,
                              'date' => $r['receiptDate'], 'note' => $r['receipt_note'], 'items' => []];
        }
        if ((int)$r['qty_received'] > 0) {
            $receipts[$rc]['items'][] = ['id' => $r['line_no'], 'receiptId' => $rc, 'productId' => $r['product_code'],
                                         'code' => (string)$r['product_code'], 'name' => $r['name'],
                                         'category' => $r['category'], 'brand' => $r['brand'], 'qty' => $r['qty_received']];
        }
    }
    $orders   = array_values($orders);
    $receipts = array_values($receipts);
    usort($receipts, fn($a, $b) => [$b['date'], $b['no']] <=> [$a['date'], $a['no']]);

    $suppliers = $pdo->query(
        'SELECT code AS id, code, name, phone, line_id AS lineId, note, active
           FROM suppliers ORDER BY active DESC, name'
    )->fetchAll();

    $categories = $pdo->query(
        'SELECT c.name AS id, c.name,
                (SELECT COUNT(*) FROM products p WHERE p.category = c.name) AS used
           FROM categories c ORDER BY c.name'
    )->fetchAll();

    $brands = $pdo->query(
        'SELECT b.name_brands AS name, b.contact,
                (SELECT COUNT(*) FROM products p WHERE p.name_brands = b.name_brands) AS used
           FROM brands b ORDER BY b.name_brands'
    )->fetchAll();

    $colors = $pdo->query(
        'SELECT DISTINCT name FROM products ORDER BY name'
    )->fetchAll();

    $employees = $pdo->query(
        'SELECT code AS id, code, name, active, role
           FROM employees
          ORDER BY active DESC, code'
    )->fetchAll();

    return [
        'products'   => $products,
        'movements'  => $movements,
        'orders'     => $orders,
        'receipts'   => $receipts,
        'suppliers'  => $suppliers,
        'categories' => $categories,
        'brands'     => $brands,
        'colors'     => $colors,
        'employees'  => $employees,
        'stamp'      => data_stamp($pdo),
        'notify'     => notify_status(),
    ];
}

function order_items_in(PDO $pdo) {
    global $input;
    $raw = $input['items'] ?? [];
    if (!is_array($raw) || !$raw) fail('กรุณาเพิ่มรายการสินค้าที่ต้องการสั่งอย่างน้อย 1 รายการ');
    if (count($raw) > 50)         fail('ใบสั่งซื้อ 1 ใบ ใส่ได้ไม่เกิน 50 รายการ');

    $out = [];
    $seenProduct = [];
    $seenName    = [];

    foreach (array_values($raw) as $n => $it) {
        $at  = 'รายการที่ ' . ($n + 1) . ' : ';
        $qty = max(0, (int)($it['qty'] ?? 0));
        if ($qty < 1) fail($at . 'กรุณากรอกจำนวนให้มากกว่า 0');

        if (($it['mode'] ?? 'existing') !== 'new') {
            $st = $pdo->prepare('SELECT * FROM products WHERE code = ?');
            $st->execute([(string)($it['product_id'] ?? '')]);
            $p = $st->fetch();
            if (!$p) fail($at . 'ไม่พบสินค้าที่เลือก กรุณาเลือกใหม่อีกครั้ง');

            if (isset($seenProduct[$p['code']]))
                fail($at . 'มี "' . $p['name'] . '" อยู่ในใบนี้แล้ว กรุณารวมเป็นรายการเดียวแล้วใส่จำนวนรวม');
            $seenProduct[$p['code']] = true;

            $out[] = ['product_code' => $p['code'], 'name' => $p['name'],
                      'category'   => $p['category'], 'qty' => $qty,
                      'name_brands' => $p['name_brands'],
                      'alert_qty'  => (int)$p['alert_qty']];

        } else {
            $name = clean_name(mb_substr(trim((string)($it['name'] ?? '')), 0, 150));
            $cat  = mb_substr(trim((string)($it['category'] ?? '')), 0, 80);
            $brandName = clean_name(mb_substr(trim((string)($it['brand'] ?? '')), 0, 80));
            if ($name === '' || $cat === '') fail($at . 'กรุณากรอกชื่อสินค้าและหมวดหมู่ให้ครบ');

            if ($dup = find_by_name($pdo, $name, 0, $cat, $brandName)) {
                fail($at . 'มีสินค้าสี "' . $name . '" หมวด ' . $cat . ($brandName !== '' ? ' แบรนด์ ' . $brandName : '') . ' อยู่แล้วในคลัง (รหัส ' . $dup['code'] .
                     ' คงเหลือ ' . $dup['qty'] . ' ชิ้น)' . "\n\n" .
                     'ถ้าเป็นของตัวเดียวกัน ให้เปลี่ยนรายการนี้เป็นแบบ "สินค้าที่มีอยู่แล้ว" แล้วเลือกรายการนี้',
                     ['duplicate' => $dup['code']]);
            }

            $key = name_key($name) . '|' . name_key($cat) . '|' . name_key($brandName);
            if (isset($seenName[$key])) fail($at . 'สี "' . $name . '" หมวดและแบรนด์เดียวกัน ซ้ำกับรายการอื่นในใบเดียวกัน');
            $seenName[$key] = true;

            $brandKey = $brandName !== '' ? brand_key_for($pdo, $brandName) : null;

            $out[] = ['product_code' => null, 'name' => $name,
                      'category'   => category_key_for($pdo, $cat), 'qty' => $qty,
                      'name_brands' => $brandKey,
                      'alert_qty'  => max(0, (int)($it['min_qty'] ?? 0))];
        }
    }
    return $out;
}

function order_label(PDO $pdo, $orderId) {
    $st = $pdo->prepare('SELECT name FROM purchase_orders WHERE po_no = ? ORDER BY line_no');
    $st->execute([$orderId]);
    $names = $st->fetchAll(PDO::FETCH_COLUMN);

    if (!$names)             return '(ไม่มีรายการ)';
    if (count($names) === 1) return $names[0];
    return $names[0] . ' และอีก ' . (count($names) - 1) . ' รายการ';
}

function save_order_items(PDO $pdo, $poNo, array $items, array $head) {
    $sql = $pdo->prepare(
        'INSERT INTO purchase_orders
            (po_no, line_no, supplier_code, status, ordered_by, ordered_by_code, note, ordered_at, expected_date,
             product_code, name, category, qty_ordered, alert_qty, name_brands)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach (array_values($items) as $n => $it) {
        $sql->execute(array_merge([$poNo, $n + 1], $head,
                                  [$it['product_code'], $it['name'], $it['category'],
                                   $it['qty'], $it['alert_qty'], $it['name_brands'] ?? null]));
    }
}

function data_stamp(PDO $pdo) {
    $sql = "SELECT CONCAT_WS('-',
              (SELECT COUNT(*) FROM products),
              (SELECT IFNULL(SUM(qty), 0) FROM products),
              (SELECT IFNULL(SUM(CRC32(CONCAT_WS('|', code, name, category, IFNULL(name_brands,''),
                                                 qty, alert_qty, note))), 0) FROM products),
              (SELECT COUNT(*) FROM movements),
              (SELECT IFNULL(MAX(id), 0) FROM movements),
              (SELECT COUNT(*) FROM purchase_orders),
              -- ใส่ทุกคอลัมน์ที่แก้ไขได้จากหน้าเว็บ เปลี่ยนช่องไหนก็ตาม เครื่องอื่นจะรู้ทันที
              (SELECT IFNULL(SUM(CRC32(CONCAT_WS('|', po_no, line_no, IFNULL(supplier_code,0), status,
                                                 ordered_by, received_by, IFNULL(expected_date,''), note,
                                                 name, qty_ordered, qty_received, IFNULL(receipt_no,'')))), 0)
                 FROM purchase_orders),
              -- ข้อมูลหลัก : แก้ชื่อร้าน หมวดหมู่ หรือพนักงาน เครื่องอื่นต้องเห็นด้วย
              (SELECT IFNULL(SUM(CRC32(CONCAT_WS('|', code, name, phone, line_id, note, active))), 0)
                 FROM suppliers),
              (SELECT IFNULL(SUM(CRC32(name)), 0) FROM categories),
              (SELECT IFNULL(SUM(CRC32(CONCAT_WS('|', name_brands, contact))), 0) FROM brands),
              (SELECT IFNULL(SUM(CRC32(CONCAT_WS('|', code, name, active, role))), 0)
                 FROM employees)
            ) AS stamp";
    return (string)$pdo->query($sql)->fetchColumn();
}

