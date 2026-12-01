<?php

function notify_check(PDO $pdo, $productId) {
    $cfg = notify_config();
    if (empty($cfg['enabled'])) return;

    $st = $pdo->prepare('SELECT * FROM products WHERE code = ?');
    $st->execute([$productId]);
    $p = $st->fetch();
    if (!$p) return;

    $qty    = (int)$p['qty'];
    $min    = (int)$p['alert_qty'];
    $status = $qty <= 0 ? 'out' : ($qty <= $min ? 'low' : 'ok');

    $prev  = $p['alert_status'] ?: 'ok';
    $rank  = ['ok' => 0, 'low' => 1, 'out' => 2];

    if ($status === 'ok') {
        if ($prev !== 'ok') {
            $pdo->prepare('UPDATE products SET alert_status = ?, alert_at = NULL WHERE code = ?')
                ->execute(['ok', $productId]);
        }
        return;
    }

    if ($rank[$status] <= $rank[$prev]) {
        $gap = (int)($cfg['min_gap_minutes'] ?? 60);
        if (!$p['alert_at'] || (time() - strtotime($p['alert_at'])) < $gap * 60) return;
    }

    $sent = notify_send_stock_alert($cfg, $p, $status);

    $pdo->prepare('UPDATE products SET alert_status = ?, alert_at = ? WHERE code = ?')
        ->execute([$status, date('Y-m-d H:i:s'), $productId]);

    return $sent;
}

function notify_send_stock_alert(array $cfg, array $p, $status) {
    $isOut = ($status === 'out');

    $title = $isOut ? '❌ สินค้าหมดสต็อก' : '⚠️ แจ้งเตือนสินค้าใกล้หมด';

    $lines = [
        $title,
        '────────────────────',
        'สินค้า : ' . $p['name'] . ' (' . $p['code'] . ')',
        'หมวดหมู่ : ' . $p['category'],
        'คงเหลือ : ' . number_format((int)$p['qty']) . ' ชิ้น',
        'เวลา : ' . thai_datetime(),
        '',
        $isOut ? 'กรุณาสั่งซื้อเพิ่มโดยด่วน' : 'ควรเตรียมสั่งซื้อเพิ่ม',
    ];

    $text    = implode("\n", $lines);
    $subject = $title . ' : ' . $p['name'];

    return notify_broadcast($cfg, $subject, $text);
}

function notify_broadcast(array $cfg, $subject, $text) {
    $result = [];

    if (!empty($cfg['line']['enabled'])) {
        $result['line'] = line_push($cfg['line'], $text);
    }
    if (!empty($cfg['mail']['enabled'])) {
        $result['mail'] = smtp_send($cfg['mail'], $subject, $text);
    }

    notify_log($subject, $result);
    return $result;
}

function line_push(array $line, $text) {
    if (empty($line['token'])) return ['ok' => false, 'error' => 'ยังไม่ได้ใส่ Channel Access Token'];

    $to  = trim($line['to'] ?? '');
    $url = $to !== '' ? 'https://api.line.me/v2/bot/message/push'
                      : 'https://api.line.me/v2/bot/message/broadcast';

    $payload = ['messages' => [['type' => 'text', 'text' => mb_substr($text, 0, 4900)]]];
    if ($to !== '') $payload['to'] = $to;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TCP_NODELAY    => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $line['token'],
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err)          return ['ok' => false, 'error' => 'ต่อ LINE ไม่ได้: ' . $err];
    if ($code !== 200) return ['ok' => false, 'error' => 'LINE ตอบกลับรหัส ' . $code . ' : ' . $body];
    return ['ok' => true];
}

function smtp_send(array $mail, $subject, $text) {
    if (empty($mail['to'])) return ['ok' => false, 'error' => 'ยังไม่ได้กรอกอีเมลผู้รับ (to) ในไฟล์ notify_config.php'];

    $host = $mail['host'] ?: 'smtp.gmail.com';
    $port = (int)($mail['port'] ?: 465);
    $user = trim($mail['user'] ?? '');
    $pass = (string)($mail['pass'] ?? '');

    if (stripos($host, 'gmail') !== false || stripos($host, 'google') !== false) {
        $pass = preg_replace('/\s+/', '', $pass);
    }
    $from = trim($mail['from'] ?? '') ?: $user;

    if ($from === '') return ['ok' => false, 'error' => 'ยังไม่ได้กรอกอีเมลผู้ส่ง (user หรือ from) ในไฟล์ notify_config.php'];

    $secure = strtolower(trim($mail['secure'] ?? ''));
    if ($secure === '') $secure = ($port === 465) ? 'ssl' : (($port === 25) ? 'none' : 'tls');

    $address = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;

    $fp = @stream_socket_client($address, $errno, $errstr, 15);
    if (!$fp) return ['ok' => false, 'error' => "เชื่อมต่อ $host:$port ไม่ได้ ($errstr)"];
    stream_set_timeout($fp, 15);

    $read = function () use ($fp) {
        $data = '';
        while ($line = fgets($fp, 515)) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = function ($c) use ($fp, $read) { fwrite($fp, $c . "\r\n"); return $read(); };

    $fail = function ($msg) use ($fp) { fclose($fp); return ['ok' => false, 'error' => $msg]; };

    $greet = $read();
    if (strpos($greet, '220') !== 0) return $fail('เซิร์ฟเวอร์ไม่ตอบรับ: ' . trim($greet));

    $caps = $cmd('EHLO stock-system');

    if ($secure === 'tls') {
        if (strpos($cmd('STARTTLS'), '220') !== 0) {
            return $fail('เซิร์ฟเวอร์ไม่รองรับ STARTTLS ลองเปลี่ยน secure เป็น ssl แล้วใช้พอร์ต 465');
        }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fail('เข้ารหัสการเชื่อมต่อ (STARTTLS) ไม่สำเร็จ');
        }
        $caps = $cmd('EHLO stock-system');
    }

    if ($user !== '' && $pass !== '') {
        $authRes = null;

        if (stripos($caps, 'PLAIN') !== false) {
            $authRes = $cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass));
        }

        if ($authRes === null || strpos($authRes, '235') !== 0) {
            if (strpos($cmd('AUTH LOGIN'), '334') === 0
             && strpos($cmd(base64_encode($user)), '334') === 0) {
                $authRes = $cmd(base64_encode($pass));
            }
        }

        if ($authRes === null || strpos($authRes, '235') !== 0) {
            $hint = stripos($host, 'gmail') !== false
                  ? ' (Gmail ต้องใช้ "รหัสผ่านสำหรับแอป" 16 หลัก ไม่ใช่รหัสผ่านปกติ)' : '';
            return $fail('ล็อกอินเมลไม่สำเร็จ' . $hint . ' : ' . trim((string)$authRes));
        }
    }

    $recipients = array_filter(array_map('trim', explode(',', $mail['to'])));

    $envelope = array_merge(
        ['MAIL FROM: <' . $from . '>'],
        array_map(fn($r) => 'RCPT TO: <' . $r . '>', $recipients),
        ['DATA']
    );

    if (stripos($caps, 'PIPELINING') !== false) {
        fwrite($fp, implode("\r\n", $envelope) . "\r\n");
        $replies = [];
        foreach ($envelope as $i => $ignore) $replies[$i] = $read();
    } else {
        $replies = [];
        foreach ($envelope as $i => $c) $replies[$i] = $cmd($c);
    }

    if (strpos($replies[0], '250') !== 0) return $fail('เซิร์ฟเวอร์ปฏิเสธอีเมลผู้ส่ง');
    foreach ($recipients as $i => $rcpt) {
        if (strpos($replies[$i + 1], '250') !== 0) return $fail('เซิร์ฟเวอร์ปฏิเสธผู้รับ: ' . $rcpt);
    }
    if (strpos(end($replies), '354') !== 0) return $fail('เซิร์ฟเวอร์ไม่ยอมรับเนื้อหาอีเมล');

    $enc     = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $headers = [
        'From: ' . $enc($mail['from_name'] ?: 'Stock System') . ' <' . $from . '>',
        'To: ' . implode(', ', $recipients),
        'Subject: ' . $enc($subject),
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Date: ' . date('r'),
    ];

    $body = chunk_split(base64_encode($text));
    fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");

    $sendRes = $read();

    @fwrite($fp, "QUIT\r\n");
    fclose($fp);

    if (strpos($sendRes, '250') !== 0) return ['ok' => false, 'error' => 'ส่งอีเมลไม่สำเร็จ: ' . trim($sendRes)];
    return ['ok' => true];
}

function notify_config() {
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/notify_config.php';
        $cfg  = is_file($file) ? require $file : ['enabled' => false];
    }
    return $cfg;
}

function thai_datetime($ts = null) {
    $ts = $ts ?: time();
    $months = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
                   'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    return date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . (date('Y', $ts) + 543)
         . ' ' . date('H:i', $ts) . ' น.';
}

function notify_log($subject, $result) {
    $file  = __DIR__ . '/notify_log.txt';
    $parts = [];
    foreach ($result as $channel => $r) {
        $parts[] = $channel . '=' . (!empty($r['ok']) ? 'สำเร็จ' : 'ล้มเหลว (' . ($r['error'] ?? '') . ')');
    }
    $line = date('Y-m-d H:i:s') . ' | ' . $subject . ' | ' . implode(' , ', $parts) . PHP_EOL;

    @file_put_contents($file, $line, FILE_APPEND);

    if (@filesize($file) > 200000) {
        $lines = @file($file);
        if ($lines) @file_put_contents($file, implode('', array_slice($lines, -200)));
    }
}

function notify_test() {
    $cfg = notify_config();
    if (empty($cfg['enabled'])) {
        return ['ok' => false, 'error' => 'ระบบแจ้งเตือนยังปิดอยู่ ให้เปิดโดยตั้ง enabled => true ในไฟล์ notify_config.php'];
    }
    if (empty($cfg['line']['enabled']) && empty($cfg['mail']['enabled'])) {
        return ['ok' => false, 'error' => 'ยังไม่ได้เปิดช่องทางใดเลย ให้ตั้ง enabled => true ในส่วน line หรือ mail'];
    }

    $text = implode("\n", [
        '🔔 ทดสอบการแจ้งเตือนจากระบบคลังสินค้า',
        '────────────────────',
        'ถ้าคุณเห็นข้อความนี้ แปลว่าตั้งค่าถูกต้องแล้ว',
        'ระบบจะแจ้งเตือนอัตโนมัติเมื่อมีสินค้าใกล้หมดหรือหมดสต็อก',
        'เวลา : ' . thai_datetime(),
    ]);

    $res = notify_broadcast($cfg, '🔔 ทดสอบการแจ้งเตือนจากระบบคลังสินค้า', $text);

    $okAll = true;
    $msgs  = [];
    foreach ($res as $channel => $r) {
        $name = $channel === 'line' ? 'LINE' : 'อีเมล';
        if (!empty($r['ok'])) { $msgs[] = $name . ' : ส่งสำเร็จ'; }
        else { $okAll = false; $msgs[] = $name . ' : ' . ($r['error'] ?? 'ส่งไม่สำเร็จ'); }
    }
    return ['ok' => $okAll, 'detail' => implode("\n", $msgs)];
}

function notify_status() {
    $cfg = notify_config();
    $channels = [];
    if (!empty($cfg['line']['enabled'])) $channels[] = 'LINE';
    if (!empty($cfg['mail']['enabled'])) $channels[] = 'อีเมล';

    $hint = '';
    if (!empty($cfg['line']['enabled']) && trim($cfg['line']['to'] ?? '') === '') {
        $hint = 'LINE กำลังส่งแบบ broadcast ซึ่ง LINE จะนำไปเข้าคิว ทำให้ข้อความถึงช้ากว่าปกติ '
              . 'ถ้าต้องการให้เร็วที่สุด ให้ใส่ User ID ในช่อง to ของไฟล์ notify_config.php';
    }

    return [
        'enabled'  => !empty($cfg['enabled']) && $channels,
        'channels' => $channels,
        'hint'     => $hint,
    ];
}
