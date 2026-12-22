<?php
/**
 * Gate Offline API
 *
 *   GET  ?action=export  -> JSON snapshot of every approved, un-cancelled e-pass
 *                           for today (plus any not-yet-expired pass from earlier),
 *                           used by gate_offline.php to verify students without network.
 *   POST ?action=sync    -> body: {"verifications":[{"id":..,"reg_no":"..","verified_at":"Y-m-d H:i:s"}]}
 *                           uploads verifications made while offline.
 *   GET  ?action=ping    -> {"status":"ok"} – lets the page detect the server is reachable.
 *
 * Only Gate Security / Gate Staff may call it.
 */
session_start();
require_once "config/db.php";
date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond($code, $data) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$is_authorized_gate = false;
if (isset($_SESSION['faculty_id'])) {
    $stmt = $conn->prepare("SELECT f_designation FROM erp_faculty WHERE f_id = ?");
    $stmt->execute([$_SESSION['faculty_id']]);
    $fac = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($fac && in_array($fac['f_designation'], ['Gate Security', 'Gate Staff'], true)) {
        $is_authorized_gate = true;
    }
}
if (!$is_authorized_gate) {
    respond(401, ["status" => "error", "message" => "Not logged in as gate security."]);
}

// Offline verifications are stored with this code (1=Camera, 2=Manual, 3=QR, 4=Offline)
const OFFLINE_VERIFIED_STATUS = 4;
// Same validity window the online gate page uses: pass is usable until 1 hour after out time
const PASS_VALID_SECONDS = 3600;

$action = $_GET['action'] ?? '';

if ($action === 'ping') {
    respond(200, ["status" => "ok", "server_time" => date('Y-m-d H:i:s')]);
}

function photoDataUri($reg_no, $stu_img) {
    $candidates = [];
    if (!empty($stu_img)) {
        $candidates[] = __DIR__ . "/../assets/img/profile/" . basename($stu_img);
    }
    $dir = __DIR__ . "/face_mapping/student_photo/";
    if (is_dir($dir)) {
        foreach (scandir($dir) as $f) {
            if (strpos($f, $reg_no) === 0) { $candidates[] = $dir . $f; break; }
        }
    }
    foreach ($candidates as $path) {
        // Skip very large photos so the snapshot stays small enough for browser storage
        if (is_file($path) && filesize($path) <= 200 * 1024) {
            $mime = function_exists('mime_content_type') ? mime_content_type($path) : 'image/jpeg';
            if (strpos((string)$mime, 'image/') !== 0) continue;
            return "data:$mime;base64," . base64_encode(file_get_contents($path));
        }
    }
    return null;
}

if ($action === 'export') {
    $with_photos = !isset($_GET['photos']) || $_GET['photos'] !== '0';
    $today = date('Y-m-d');

    $stmt = $conn->prepare("
        SELECT r.id, r.req_table, r.reg_no, r.student_name, r.stu_gender, r.stu_hostel, r.department, r.course,
               r.current_year, r.current_sem, r.purpose, r.out_date, r.out_time,
               r.student_father_no, r.mother_no, r.final_verified_status, r.out_going_time,
               s.stu_img
        FROM " . epassUnionSubquery() . " r
        LEFT JOIN erp_student s ON s.stu_regno = r.reg_no
        WHERE r.principal_status = 1 AND r.cancel_status = 0
          AND (
                r.out_date = ?
                OR (r.final_verified_status = 0
                    AND TIMESTAMPDIFF(SECOND, CONCAT(r.out_date, ' ', r.out_time), NOW()) <= ?)
              )
        ORDER BY r.out_date, r.out_time, r.student_name
    ");
    $stmt->execute([$today, PASS_VALID_SECONDS]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $passes = [];
    foreach ($rows as $r) {
        $out_ts = strtotime($r['out_date'] . ' ' . $r['out_time']);
        $passes[] = [
            "id"              => (int)$r['id'],
            "req_table"       => $r['req_table'],
            "reg_no"          => (string)$r['reg_no'],
            "student_name"    => $r['student_name'],
            "gender"          => $r['stu_gender'],
            "hostel"          => $r['stu_hostel'],
            "department"      => $r['department'],
            "course"          => $r['course'],
            "year"            => $r['current_year'],
            "sem"             => $r['current_sem'],
            "purpose"         => $r['purpose'],
            "out_date"        => $r['out_date'],
            "out_time"        => $r['out_time'],
            "valid_until"     => $out_ts ? date('Y-m-d H:i:s', $out_ts + PASS_VALID_SECONDS) : null,
            "father_no"       => $r['student_father_no'],
            "mother_no"       => $r['mother_no'],
            "verified_status" => (int)$r['final_verified_status'],
            "out_going_time"  => $r['out_going_time'],
            "photo"           => $with_photos ? photoDataUri($r['reg_no'], $r['stu_img']) : null,
        ];
    }

    $payload = [
        "type"         => "grace_epass_offline_snapshot",
        "version"      => 1,
        "generated_at" => date('Y-m-d H:i:s'),
        "for_date"     => $today,
        "valid_window_seconds" => PASS_VALID_SECONDS,
        "count"        => count($passes),
        "passes"       => $passes,
    ];
    // Checksum lets the page detect a hand-edited / corrupted JSON file on import
    $payload["checksum"] = hash('sha256', json_encode($passes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    respond(200, $payload);
}

if ($action === 'sync') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ["status" => "error", "message" => "POST required."]);
    }
    $body = json_decode(file_get_contents('php://input'), true);
    $items = $body['verifications'] ?? null;
    if (!is_array($items)) {
        respond(400, ["status" => "error", "message" => "Invalid body."]);
    }

    $upds = [
        'erp_epass_requests' => $conn->prepare("UPDATE erp_epass_requests SET final_verified_status = ?, out_going_time = ? WHERE id = ? AND reg_no = ? AND principal_status = 1 AND cancel_status = 0 AND final_verified_status = 0"),
        'epass_hostel_requests' => $conn->prepare("UPDATE epass_hostel_requests SET final_verified_status = ?, out_going_time = ? WHERE id = ? AND reg_no = ? AND principal_status = 1 AND cancel_status = 0 AND final_verified_status = 0"),
    ];
    $chks = [
        'erp_epass_requests' => $conn->prepare("SELECT final_verified_status, cancel_status FROM erp_epass_requests WHERE id = ? AND reg_no = ?"),
        'epass_hostel_requests' => $conn->prepare("SELECT final_verified_status, cancel_status FROM epass_hostel_requests WHERE id = ? AND reg_no = ?"),
    ];

    $results = [];
    foreach ($items as $it) {
        $id     = (int)($it['id'] ?? 0);
        $reg_no = (string)($it['reg_no'] ?? '');
        $tbl    = epassResolveTable($it['req_table'] ?? null);
        $ts     = strtotime((string)($it['verified_at'] ?? ''));
        if (!$id || $reg_no === '' || !$ts || $ts > time() + 300) {
            $results[] = ["id" => $id, "result" => "invalid"];
            continue;
        }
        $upds[$tbl]->execute([OFFLINE_VERIFIED_STATUS, date('Y-m-d H:i:s', $ts), $id, $reg_no]);
        if ($upds[$tbl]->rowCount() > 0) {
            $results[] = ["id" => $id, "result" => "synced"];
            continue;
        }
        $chks[$tbl]->execute([$id, $reg_no]);
        $row = $chks[$tbl]->fetch(PDO::FETCH_ASSOC);
        if (!$row)                                  $res = "not_found";
        elseif ((int)$row['cancel_status'] !== 0)   $res = "cancelled";
        elseif ((int)$row['final_verified_status'] > 0) $res = "already_verified";
        else                                        $res = "rejected";
        $results[] = ["id" => $id, "result" => $res];
    }
    respond(200, ["status" => "ok", "results" => $results]);
}

respond(400, ["status" => "error", "message" => "Unknown action."]);
