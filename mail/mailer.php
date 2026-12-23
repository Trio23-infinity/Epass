<?php
require_once __DIR__ . '/late_return_template.php';

define('EPASS_SMTP_HOST', 'smtp.gmail.com');
define('EPASS_SMTP_PORT', 587);
define('EPASS_SMTP_USER', getenv('EPASS_SMTP_USER') ?: 'gcoeemailer@grace.edu.in');
define('EPASS_SMTP_PASS', getenv('EPASS_SMTP_PASS') ?: 'ulxphmznbimhgqif');
define('EPASS_SMTP_FROM_NAME', 'Grace E-Pass');

/**
 * Minimal SMTP STARTTLS mailer with inline CID image support (no external deps).
 */
function sendSmtpMail($recipients, string $subject, string $htmlBody, array $inlineImages = []): array {
    $toList = is_array($recipients) ? $recipients : [$recipients];
    $toList = array_values(array_filter(array_map('trim', $toList)));
    if (empty($toList)) {
        return ['ok' => false, 'error' => 'No recipients provided'];
    }

    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
        ],
    ]);

    $sock = @stream_socket_client(
        'tcp://' . EPASS_SMTP_HOST . ':' . EPASS_SMTP_PORT,
        $errno,
        $errstr,
        15,
        STREAM_CLIENT_CONNECT,
        $ctx
    );
    if (!$sock) {
        return ['ok' => false, 'error' => "SMTP connect failed: $errstr ($errno)"];
    }

    $read = static function () use ($sock): string {
        $resp = '';
        while (($line = fgets($sock, 515)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $resp;
    };

    $cmd = static function (string $command, array $expectedCodes) use ($sock, $read): array {
        fwrite($sock, $command . "\r\n");
        $resp = $read();
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            return [false, $resp];
        }
        return [true, $resp];
    };

    $greet = $read();
    if ((int)substr($greet, 0, 3) !== 220) {
        fclose($sock);
        return ['ok' => false, 'error' => "SMTP greeting error: $greet"];
    }

    [$ok, $resp] = $cmd('EHLO epass.grace.edu.in', [250]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "EHLO failed: $resp"]; }

    [$ok, $resp] = $cmd('STARTTLS', [220]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "STARTTLS failed: $resp"]; }

    if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        fclose($sock);
        return ['ok' => false, 'error' => 'TLS negotiation failed'];
    }

    [$ok, $resp] = $cmd('EHLO epass.grace.edu.in', [250]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "EHLO after TLS failed: $resp"]; }

    [$ok, $resp] = $cmd('AUTH LOGIN', [334]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "AUTH LOGIN failed: $resp"]; }

    [$ok, $resp] = $cmd(base64_encode(EPASS_SMTP_USER), [334]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "SMTP username rejected: $resp"]; }

    [$ok, $resp] = $cmd(base64_encode(EPASS_SMTP_PASS), [235]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "SMTP auth failed: $resp"]; }

    [$ok, $resp] = $cmd('MAIL FROM:<' . EPASS_SMTP_USER . '>', [250]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "MAIL FROM failed: $resp"]; }

    foreach ($toList as $rcpt) {
        [$ok, $resp] = $cmd('RCPT TO:<' . $rcpt . '>', [250, 251]);
        if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "RCPT TO ($rcpt) failed: $resp"]; }
    }

    [$ok, $resp] = $cmd('DATA', [354]);
    if (!$ok) { fclose($sock); return ['ok' => false, 'error' => "DATA failed: $resp"]; }

    $relBoundary = '=_epass_rel_' . bin2hex(random_bytes(10));
    $altBoundary = '=_epass_alt_' . bin2hex(random_bytes(10));
    $msgId = '<epass.' . bin2hex(random_bytes(8)) . '.' . time() . '@grace.edu.in>';
    $plainText = trim(preg_replace("/[ \t]+/", " ", html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</tr>', '</div>'], "\n", $htmlBody)), ENT_QUOTES, 'UTF-8')));
    $plainText = preg_replace("/\n{3,}/", "\n\n", $plainText);

    $headers = [
        'Date: ' . date('r'),
        'Message-ID: ' . $msgId,
        'From: ' . EPASS_SMTP_FROM_NAME . ' <' . EPASS_SMTP_USER . '>',
        'Reply-To: ' . EPASS_SMTP_FROM_NAME . ' <' . EPASS_SMTP_USER . '>',
        'To: ' . implode(', ', $toList),
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'MIME-Version: 1.0',
        'X-Mailer: Grace-EPass-Portal',
        'Content-Type: multipart/related; boundary="' . $relBoundary . '"',
    ];

    $body = "--$relBoundary\r\n"
          . "Content-Type: multipart/alternative; boundary=\"$altBoundary\"\r\n\r\n"
          . "--$altBoundary\r\n"
          . "Content-Type: text/plain; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($plainText)) . "\r\n"
          . "--$altBoundary\r\n"
          . "Content-Type: text/html; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($htmlBody)) . "\r\n"
          . "--$altBoundary--\r\n";

    foreach ($inlineImages as $cid => $imgPath) {
        if (!file_exists($imgPath)) continue;
        $raw = file_get_contents($imgPath);
        if ($raw === false) continue;
        $ext = strtolower(pathinfo($imgPath, PATHINFO_EXTENSION));
        $mime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : 'image/png';
        $body .= "--$relBoundary\r\n"
               . "Content-Type: $mime; name=\"" . basename($imgPath) . "\"\r\n"
               . "Content-Transfer-Encoding: base64\r\n"
               . "Content-ID: <$cid>\r\n"
               . "Content-Disposition: inline; filename=\"" . basename($imgPath) . "\"\r\n\r\n"
               . chunk_split(base64_encode($raw)) . "\r\n";
    }
    $body .= "--$relBoundary--\r\n";

    // Dot-stuff lines starting with '.'
    $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $rawMessage = preg_replace('/^\./m', '..', $rawMessage);
    fwrite($sock, $rawMessage . "\r\n.\r\n");

    $dataResp = $read();
    $cmd('QUIT', [221]);
    fclose($sock);

    if ((int)substr($dataResp, 0, 3) !== 250) {
        return ['ok' => false, 'error' => "SMTP send failed: $dataResp"];
    }
    return ['ok' => true, 'recipients' => $toList];
}

/**
 * Sends a late-return alert to the corresponding RT (Boys GCOE111 / Girls GCOE214).
 */
function sendLateReturnAlert(PDO $conn, array $request, string $actualReturnTime, ?array $overrideRecipients = null): array {
    $isFemale = strcasecmp(trim((string)($request['stu_gender'] ?? '')), 'Female') === 0;
    $rtId = $isFemale ? 'GCOE214' : 'GCOE111';
    $hostelLabel = $isFemale ? 'Girls Hostel' : 'Boys Hostel';

    $rtName = $isFemale ? 'Girls RT' : 'Boys RT';
    $rtEmail = '';
    try {
        $stmt = $conn->prepare("SELECT f_fname, f_lname, f_email FROM erp_faculty WHERE f_id = ? LIMIT 1");
        $stmt->execute([$rtId]);
        if ($rt = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rtName = trim(preg_replace('/\s+/', ' ', ($rt['f_fname'] ?? '') . ' ' . ($rt['f_lname'] ?? '')));
            $rtEmail = trim((string)($rt['f_email'] ?? ''));
        }
    } catch (Throwable $e) {
        // Fallback to default RT label
    }

    $promisedTs = strtotime(($request['return_date'] ?? '') . ' ' . ($request['return_time'] ?? ''));
    $graceTs = $promisedTs ? ($promisedTs + 3600) : 0;
    $actualTs = strtotime($actualReturnTime) ?: time();
    $delaySec = ($graceTs > 0 && $actualTs > $graceTs) ? ($actualTs - $graceTs) : 0;
    $dHrs = floor($delaySec / 3600);
    $dMins = floor(($delaySec % 3600) / 60);
    $delayText = $dHrs > 0 ? "{$dHrs} hr {$dMins} min" : "{$dMins} min";

    $fmt = static fn($f, $s) => (!empty($s) && ($t = strtotime($s))) ? date($f, $t) : 'N/A';

    $html = renderLateReturnEmailHtml([
        'rt_name' => $rtName,
        'hostel_label' => $hostelLabel,
        'request_id' => $request['id'] ?? '0',
        'student_name' => $request['student_name'] ?? '',
        'reg_no' => $request['reg_no'] ?? '',
        'department' => $request['department'] ?? '',
        'year' => $request['current_year'] ?? '',
        'room_no' => $request['room_no'] ?? '',
        'purpose' => $request['purpose'] ?? '',
        'went_out' => $fmt('d M Y, h:i A', $request['out_going_time'] ?? ''),
        'promised_return' => trim($fmt('d M Y', $request['return_date'] ?? '') . ' ' . $fmt('h:i A', $request['return_time'] ?? '')),
        'grace_until' => $graceTs ? date('d M Y, h:i A', $graceTs) : 'N/A',
        'actual_return' => date('d M Y, h:i A', $actualTs),
        'delay_text' => $delayText,
        'dashboard_url' => 'https://epass-theta.vercel.app/warden_epass.php?tab=late',
        'gcoe_logo_src' => 'cid:gcoe_logo',
        'epass_logo_src' => 'cid:epass_logo',
    ]);

    $recipients = $overrideRecipients ?: ($rtEmail !== '' ? [$rtEmail] : []);
    $subject = 'Late Return Alert: ' . ($request['student_name'] ?? 'Hostel Student') . ' (' . ($request['reg_no'] ?? '') . ')';

    $images = [
        'gcoe_logo' => dirname(__DIR__) . '/assets/images/gcoe_logo.png',
        'epass_logo' => dirname(__DIR__) . '/assets/images/epass-logo.png',
    ];

    return sendSmtpMail($recipients, $subject, $html, $images);
}
