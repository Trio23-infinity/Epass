<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
session_start();
require_once "config/db.php";

$is_authorized_gate = false;
if (isset($_SESSION['faculty_id'])) {
    $stmt_gate = $conn->prepare("SELECT f_designation FROM erp_faculty WHERE f_id = ?");
    $stmt_gate->execute([$_SESSION['faculty_id']]);
    $fac_gate = $stmt_gate->fetch(PDO::FETCH_ASSOC);
    if ($fac_gate && ($fac_gate['f_designation'] == 'Gate Security' || $fac_gate['f_designation'] == 'Gate Staff')) {
        $is_authorized_gate = true;
    }
}

if (!$is_authorized_gate) {
    header("Location: index.php");
    exit;
}
if (!function_exists('safe_date')) {
    function safe_date($format, $time_str) {
        if (empty($time_str)) return '';
        $ts = is_numeric($time_str) ? $time_str : strtotime($time_str);
        return $ts !== false ? date($format, $ts) : '';
    }
}
date_default_timezone_set('Asia/Kolkata');

// ── Environment Detection ────────────────────────────────────────────────────
// $is_local = true  â†’ XAMPP / local dev  â†’ Python + camera + translation all work
// $is_local = false â†’ InfinityFree / hosting â†’ QR mode + manual tick only
$_host    = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
$is_local = (
    strpos($_host, 'localhost') !== false ||
    strpos($_host, '127.0.0.1') !== false ||
    strpos($_host, '::1') !== false ||
    (isset($_SERVER['SERVER_ADDR']) && in_array($_SERVER['SERVER_ADDR'], ['127.0.0.1', '::1', '0.0.0.0']))
);

// LOCAL API URL - Unified Daemon Server (Port 4433)
$API_URL = "http://127.0.0.1:4433";

// Handle Face Verification via Native Python Script
// Handle Manual Verification Success
if (isset($_POST['verify_success']) || isset($_POST['manual_verify'])) {
    [$req_table, $req_id] = epassSplitCompositeId($_POST['req_id']);
    $current_time = date("Y-m-d H:i:s");
    
    $verify_status = isset($_POST['qr_mode']) ? 3 : 2; // Default to manual (2) unless QR (3)
    
    $stmt = $conn->prepare("UPDATE {$req_table} SET final_verified_status = ?, out_going_time = ? WHERE id = ?");
    $stmt->execute([$verify_status, $current_time, $req_id]);
    
    if (isset($_POST['manual_verify'])) {
        $reg_no = $_POST['reg_no'] ?? '';
        header("Location: gate_verification.php?verified=1&reg_no=" . urlencode($reg_no));
        exit;
    }
    
    echo json_encode(["status" => "success"]);
    exit;
}

if (!function_exists('epassRecordHostelReturn')) {
    function epassRecordHostelReturn(PDO $conn, array $retRow, string $current_time): bool {
        $reqId = (int)($retRow['id'] ?? 0);
        if ($reqId <= 0 || strcasecmp(trim((string)($retRow['stu_hostel'] ?? '')), 'Yes') !== 0) {
            return false;
        }
        $stmt = $conn->prepare("UPDATE epass_hostel_request SET return_status = 1, return_actual_time = ? WHERE id = ? AND return_status = 0");
        $stmt->execute([$current_time, $reqId]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        if (!empty($retRow['return_date']) && !empty($retRow['return_time'])) {
            $promised_ts = strtotime($retRow['return_date'] . ' ' . $retRow['return_time']);
            if ($promised_ts && strtotime($current_time) > ($promised_ts + 3600)) {
                try {
                    require_once __DIR__ . '/mail/mailer.php';
                    sendLateReturnAlert($conn, $retRow, $current_time);
                } catch (Throwable $e) {
                    // Do not block gate check-in if mail fails
                }
            }
        }
        return true;
    }
}

// Handle Hostel Student Return (Check-In inside campus)
if (isset($_POST['verify_return'])) {
    [$req_table, $req_id] = epassSplitCompositeId($_POST['req_id'] ?? '');
    $current_time = date("Y-m-d H:i:s");
    if ($req_id > 0) {
        $qRow = $conn->prepare("SELECT * FROM epass_hostel_request WHERE id = ? LIMIT 1");
        $qRow->execute([$req_id]);
        $retRow = $qRow->fetch(PDO::FETCH_ASSOC);
        if ($retRow) {
            epassRecordHostelReturn($conn, $retRow, $current_time);
        }
    }
    $reg_no = $_POST['reg_no'] ?? '';
    header("Location: gate_verification.php?returned=1&reg_no=" . urlencode($reg_no));
    exit;
}

$daemon_running = true; // By default assume it's running or will be started by JS

/*
if (isset($_GET['action']) && $_GET['action'] == 'start_python') {
    // Only supported on local XAMPP – shared hosting blocks popen/fsockopen
    if (!$is_local || !function_exists('popen') || !function_exists('pclose')) {
        echo json_encode(["status" => "unsupported"]);
        exit;
    }

    $sock = @fsockopen('127.0.0.1', 4433, $errno, $errstr, 0.1);
    if ($sock) {
        fclose($sock);
        echo json_encode(["status" => "running"]);
    } else {
        $py_script = __DIR__ . "/face_mapping/face_mapping_daemon.py";
        if (file_exists($py_script)) {
            pclose(popen('start "Face Verification Server" cmd /c "python ' . escapeshellarg($py_script) . '"', "r"));
        }
        echo json_encode(["status" => "started"]);
    }
    exit;
}

// Handle Face Verification via Native Python Script (LOCAL ONLY)
if (isset($_POST['run_python_face'])) {
    $reg_no = $_POST['reg_no'];
    $req_id = $_POST['req_id'];

    // Online hosting does not have the Python daemon – return failure gracefully
    if (!$is_local) {
        echo json_encode(["status" => "failed", "output" => "Camera verification not available online. Use QR Mode or Manual Tick."]);
        exit;
    }

    // Ensure daemon is fully up
    $connected = false;
    for ($i = 0; $i < 10; $i++) {
        $sock = @fsockopen('127.0.0.1', 4433, $errno, $errstr, 1);
        if ($sock) {
            fclose($sock);
            $connected = true;
            break;
        }
        sleep(1);
    }

    if (!$connected) {
        echo json_encode(["status" => "failed", "output" => "Python daemon not responding."]);
        exit;
    }

    $output = @file_get_contents("http://127.0.0.1:4433/?reg=" . urlencode($reg_no));

    if ($output !== false && strpos($output, "VERIFIED") !== false) {
        $current_time = date("Y-m-d H:i:s");
        [$req_table, $real_req_id] = epassSplitCompositeId($req_id);
        $stmt = $conn->prepare("UPDATE {$req_table} SET final_verified_status = 1, out_going_time = ? WHERE id = ?");
        $stmt->execute([$current_time, $real_req_id]);
        echo json_encode(["status" => "success"]);
    } else {
        echo json_encode(["status" => "failed", "output" => $output]);
    }

    exit;
}
*/

$student = null;
$hostel_return = null;
$search_error = "";
$history_records = [];

if (isset($_GET['reg_no'])) {
    $reg_no = trim((string)$_GET['reg_no']);
    
    try {
        // Hosteller auto-return: if outgoing time was tracked >= 5 minutes ago and return_status = 0,
        // tapping/scanning the same Reg No automatically records incoming time (hostellers only),
        // unless the student already has a newer unverified active pass waiting for exit.
        if (!isset($_GET['verified']) && !isset($_GET['returned']) && $reg_no !== '') {
            $unionSqlCheck = epassUnionSubquery();
            $hasNewUnverified = $conn->prepare("
                SELECT 1 FROM $unionSqlCheck AS r
                WHERE reg_no = ? AND principal_status = 1 AND cancel_status = 0
                  AND final_verified_status = 0
                  AND TIMESTAMPDIFF(SECOND, CONCAT(out_date, ' ', out_time), NOW()) <= 3600
                LIMIT 1
            ");
            $hasNewUnverified->execute([$reg_no]);
            if (!$hasNewUnverified->fetchColumn()) {
                $autoRetStmt = $conn->prepare("
                    SELECT * FROM epass_hostel_request
                    WHERE reg_no = ?
                      AND LOWER(TRIM(COALESCE(stu_hostel, ''))) = 'yes'
                      AND principal_status = 1
                      AND cancel_status = 0
                      AND final_verified_status > 0
                      AND out_going_time IS NOT NULL
                      AND return_status = 0
                    ORDER BY id DESC LIMIT 1
                ");
                $autoRetStmt->execute([$reg_no]);
                $autoRetRow = $autoRetStmt->fetch(PDO::FETCH_ASSOC);
                if ($autoRetRow) {
                    $outTs = strtotime((string)$autoRetRow['out_going_time']);
                    if ($outTs !== false && (time() - $outTs) >= 300) {
                        $nowStr = date("Y-m-d H:i:s");
                        if (epassRecordHostelReturn($conn, $autoRetRow, $nowStr)) {
                            header("Location: gate_verification.php?returned=1&reg_no=" . urlencode($reg_no));
                            exit;
                        }
                    }
                }
            }
        }

        // Only allow showing an e-pass if it is NOT verified, 
        // OR if it IS verified but the outgoing time was within the last 5 minutes
        $unionSql = epassUnionSubquery();
        $stmt = $conn->prepare("
            SELECT * FROM $unionSql AS r 
            WHERE reg_no = ? AND principal_status = 1 AND cancel_status = 0
            AND (
                (final_verified_status = 0 AND TIMESTAMPDIFF(SECOND, CONCAT(out_date, ' ', out_time), NOW()) <= 3600)
                OR (final_verified_status IN (1,2,3) AND out_going_time >= DATE_SUB(NOW(), INTERVAL 5 MINUTE))
            )
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$reg_no]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$student) {
            // Check if this is a hostel student currently outside awaiting return check-in
            $retStmt = $conn->prepare("
                SELECT *, 'epass_hostel_request' AS req_table
                FROM epass_hostel_request
                WHERE reg_no = ? AND principal_status = 1 AND cancel_status = 0
                  AND final_verified_status > 0 AND return_status = 0
                ORDER BY id DESC LIMIT 1
            ");
            $retStmt->execute([$reg_no]);
            $hostel_return = $retStmt->fetch(PDO::FETCH_ASSOC);

            if (!$hostel_return && !isset($_GET['returned'])) {
                $search_error = "No active approved e-pass found, or the pass expired 10 minutes ago.";
                
                // Fetch history if no active pass found
                $history_stmt = $conn->prepare("SELECT * FROM $unionSql AS r WHERE reg_no = ? ORDER BY applied_at DESC, id DESC LIMIT 5");
                $history_stmt->execute([$reg_no]);
                $history_records = $history_stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } catch (PDOException $e) {
        $search_error = "Database Error: " . $e->getMessage();
    }
}

function translateToTamil($name) {
    if (empty($name)) return "";

    // Direct REST API call – 3-second timeout so it never hangs on hosting
    $url = "https://translate.googleapis.com/translate_a/single?client=gtx&sl=en&tl=ta&dt=t&q=" . urlencode($name);

    $context = stream_context_create([
        "http" => [
            "timeout" => 3,
            "ignore_errors" => true,
        ],
        "ssl" => [
            "verify_peer"      => false,
            "verify_peer_name" => false,
        ]
    ]);

    try {
        $result = @file_get_contents($url, false, $context);
        if ($result) {
            $json = json_decode($result, true);
            if (isset($json[0][0][0])) {
                return $json[0][0][0];
            }
        }
    } catch (Exception $e) {
        // Silently fail – translation is cosmetic, not critical
    }
    return $name;
}

// Fetch Faculty Role for Special Access
$is_principal = isset($_SESSION['principal_id']);
$is_hod = false;
$user_dept = "";

if (isset($_SESSION['faculty_id'])) {
    $stmt = $conn->prepare("SELECT f_designation, f_dept FROM erp_faculty WHERE f_id = ?");
    $stmt->execute([$_SESSION['faculty_id']]);
    $faculty = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($faculty && $faculty['f_designation'] == 'HOD') {
        $is_hod = true;
        $user_dept = $faculty['f_dept'];
    }
}

$show_special_access = $is_principal || $is_hod;

// Handle Faculty Filters
$filtered_students = [];
if ($show_special_access && (isset($_GET['f_year']) || isset($_GET['f_dept']))) {
    $f_year = $_GET['f_year'] ?? '';
    $f_dept = $_GET['f_dept'] ?? '';
    
    $unionSql = epassUnionSubquery();
    $f_sql = "SELECT * FROM $unionSql AS r WHERE principal_status = 1 AND cancel_status = 0 AND final_verified_status = 0";
    $f_params = [];
    
    if ($f_year) {
        $f_sql .= " AND current_year = ?";
        $f_params[] = $f_year;
    }
    
    // Principal can filter any dept, HOD is locked to their dept
    if ($is_principal && $f_dept) {
        $f_sql .= " AND department = ?";
        $f_params[] = $f_dept;
    } elseif ($is_hod) {
        // HOD routing logic (H&S for 1st years)
        if ($user_dept == 'H&S') {
            $f_sql .= " AND current_year = 1";
        } else {
            $f_sql .= " AND department LIKE ? AND current_year != 1";
            $f_params[] = "%" . str_replace('&', '%', $user_dept) . "%";
        }
    }
    
    $f_sql .= " ORDER BY student_name ASC";
    $f_stmt = $conn->prepare($f_sql);
    $f_stmt->execute($f_params);
    $filtered_students = $f_stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Function to find student photo from database (or fallback to local folder)
function getStudentPhoto($reg_no) {
    global $conn;
    try {
        $stmt = $conn->prepare("SELECT stu_img FROM erp_student WHERE stu_regno = ?");
        $stmt->execute([$reg_no]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['stu_img'])) {
            $db_pic = "../assets/img/profile/" . $row['stu_img'];
            return $db_pic;
        }
    } catch (Exception $e) {
        // Fallback on error
    }

    $dir = "face_mapping/student_photo/";
    if (is_dir($dir)) {
        $files = scandir($dir);
        foreach ($files as $file) {
            if (strpos($file, $reg_no) === 0) {
                return $dir . $file;
            }
        }
    }
    return "../assets/img/profile/nouser.png";
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gate Verification — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .gate-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .gate-main { flex: 1; }
        .gate-card { max-width: 780px; margin: 0 auto; }
        .gate-switch-wrap {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 12px;
            border-radius: 10px;
            background: var(--background-soft);
            border: 1px solid var(--border);
            font-size: 13px;
            font-weight: 600;
            color: var(--text-heading);
            cursor: pointer;
        }
        .gate-switch {
            position: relative;
            display: inline-block;
            width: 40px;
            height: 22px;
        }
        .gate-switch input { opacity: 0; width: 0; height: 0; }
        .gate-slider {
            position: absolute;
            inset: 0;
            background: var(--border);
            border-radius: 999px;
            transition: background var(--transition);
        }
        .gate-slider::before {
            content: "";
            position: absolute;
            width: 16px;
            height: 16px;
            left: 3px;
            bottom: 3px;
            background: #ffffff;
            border-radius: 50%;
            transition: transform var(--transition);
        }
        .gate-switch input:checked + .gate-slider { background: var(--primary); }
        .gate-switch input:checked + .gate-slider::before { transform: translateX(18px); }

        .gate-scan-box {
            position: relative;
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            background: var(--background-soft);
            padding: 18px;
            margin-bottom: 18px;
        }
        .gate-scan-line {
            position: absolute;
            left: 0;
            right: 0;
            height: 2px;
            background: linear-gradient(90deg, transparent, var(--primary), transparent);
            opacity: 0.45;
            animation: gateScanSweep 2.4s ease-in-out infinite;
            pointer-events: none;
        }
        @keyframes gateScanSweep {
            0%, 100% { top: 8%; }
            50% { top: 92%; }
        }
        .error {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 13px 16px;
            border-radius: var(--radius-md);
            background: var(--danger-bg);
            color: var(--danger);
            border: 1px solid rgba(220,38,38,0.25);
            font-weight: 600;
            margin-top: 14px;
        }
        .student-info {
            display: flex;
            gap: 20px;
            align-items: flex-start;
            flex-wrap: wrap;
            margin-top: 18px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
        }
        .student-photo {
            width: 112px;
            height: 112px;
            border-radius: var(--radius-md);
            object-fit: cover;
            border: 2px solid var(--primary);
            background: var(--background-soft);
        }
        .student-details { flex: 1; min-width: 240px; }
        .student-details p { margin: 0 0 8px; font-size: 14.5px; }
        .gate-history {
            margin-top: 18px;
            padding: 16px;
            border-radius: var(--radius-md);
            background: var(--warning-bg);
            border: 1px solid rgba(180,83,9,0.25);
        }
        #successModal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 3000;
            background: rgba(50, 27, 59, 0.55);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        #successModal .modal-content {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 32px 28px;
            text-align: center;
            max-width: 400px;
            width: 100%;
            box-shadow: var(--shadow-md);
            animation: epassModalIn 220ms var(--ease-smooth) both;
        }
        .success-icon {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            background: var(--success);
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            margin-bottom: 14px;
        }
        #returnSuccessModal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 3000;
            background: rgba(50, 27, 59, 0.55);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        #returnSuccessModal .modal-content {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 32px 28px;
            text-align: center;
            max-width: 420px;
            width: 100%;
            box-shadow: var(--shadow-md);
            animation: epassModalIn 220ms var(--ease-smooth) both;
        }
        .gate-screen-border {
            display: none;
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: 9999;
        }
        .gate-screen-border.is-green {
            display: block;
            border: 9px solid #16a34a;
            box-shadow: inset 0 0 44px rgba(22, 163, 74, 0.58);
            animation: gateGreenPulse 1.2s ease-in-out infinite;
        }
        .gate-screen-border.is-red {
            display: block;
            border: 9px solid #dc2626;
            box-shadow: inset 0 0 48px rgba(220, 38, 38, 0.65);
            animation: gateRedPulse 0.9s ease-in-out infinite;
        }
        @keyframes gateGreenPulse {
            0%, 100% { border-color: #16a34a; box-shadow: inset 0 0 44px rgba(22, 163, 74, 0.58); }
            50% { border-color: #22c55e; box-shadow: inset 0 0 64px rgba(34, 197, 94, 0.78); }
        }
        @keyframes gateRedPulse {
            0%, 100% { border-color: #dc2626; box-shadow: inset 0 0 48px rgba(220, 38, 38, 0.65); }
            50% { border-color: #ef4444; box-shadow: inset 0 0 72px rgba(239, 68, 68, 0.85); }
        }
    </style>
</head>
<body>
<div id="gateScreenBorder" class="gate-screen-border <?php echo !empty($search_error) ? 'is-red' : ((isset($_GET['verified']) || isset($_GET['returned'])) ? 'is-green' : ''); ?>"></div>
<div class="gate-shell">
    <div id="successModal">
        <div class="modal-content">
            <div class="success-icon"><i data-lucide="badge-check" style="width:32px;height:32px;"></i></div>
            <h1 style="margin:0 0 6px;font-size:22px;color:var(--text-heading);">STUDENT VERIFIED</h1>
            <p style="font-size:14.5px;color:var(--text-secondary);margin:0;">Outgoing Time recorded successfully.</p>
            <p style="color:var(--primary);font-weight:700;margin-top:14px;font-size:13.5px;">Next student in 7 seconds...</p>
            <button type="button" onclick="window.location.href='gate_verification.php'" class="epass-btn epass-btn-primary" style="margin-top:12px;width:100%;">
                <i data-lucide="arrow-right"></i> Next Student
            </button>
        </div>
    </div>

    <?php
        $returned_info = null;
        if (isset($_GET['returned']) && !empty($_GET['reg_no'])) {
            $rStmt = $conn->prepare("SELECT student_name, reg_no, room_no, return_date, return_time, return_actual_time FROM epass_hostel_request WHERE reg_no = ? AND return_status = 1 ORDER BY id DESC LIMIT 1");
            $rStmt->execute([$_GET['reg_no']]);
            $returned_info = $rStmt->fetch(PDO::FETCH_ASSOC);
        }
    ?>
    <div id="returnSuccessModal">
        <div class="modal-content">
            <div class="success-icon"><i data-lucide="circle-check" style="width:32px;height:32px;"></i></div>
            <h1 style="margin:0 0 6px;font-size:22px;color:var(--text-heading);">HOSTEL RETURN RECORDED</h1>
            <?php if ($returned_info): ?>
                <p style="font-size:16px;font-weight:800;color:var(--primary);margin:6px 0 2px;"><?php echo htmlspecialchars($returned_info['student_name']); ?></p>
                <p style="font-size:13px;color:var(--text-secondary);margin:0 0 12px;"><?php echo htmlspecialchars($returned_info['reg_no']); ?><?php if (!empty($returned_info['room_no'])): ?> &middot; Room <?php echo htmlspecialchars($returned_info['room_no']); ?><?php endif; ?></p>
                <div style="background:var(--background-soft);border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:14px;font-size:13.5px;">
                    <div><strong>Came Inside Time:</strong> <?php echo safe_date('d M Y, h:i A', $returned_info['return_actual_time']); ?></div>
                    <?php
                        $pTs = (!empty($returned_info['return_date']) && !empty($returned_info['return_time'])) ? strtotime($returned_info['return_date'] . ' ' . $returned_info['return_time']) : 0;
                        $gTs = $pTs ? ($pTs + 3600) : 0;
                        $aTs = !empty($returned_info['return_actual_time']) ? strtotime($returned_info['return_actual_time']) : time();
                        $wasLate = ($gTs > 0 && $aTs > $gTs);
                    ?>
                    <div style="margin-top:6px;">
                        <?php if ($wasLate): ?>
                            <span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> Returned Late (RT Notified)</span>
                        <?php else: ?>
                            <span class="epass-badge epass-badge-success"><i data-lucide="circle-check"></i> Returned On Time</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <p style="font-size:14.5px;color:var(--text-secondary);margin:0 0 12px;">Hostel student arrival time recorded successfully.</p>
            <?php endif; ?>
            <p style="color:var(--primary);font-weight:700;margin:0 0 12px;font-size:13.5px;">Next student in 7 seconds...</p>
            <button type="button" onclick="window.location.href='gate_verification.php'" class="epass-btn epass-btn-primary" style="width:100%;">
                <i data-lucide="arrow-right"></i> Next Student
            </button>
        </div>
    </div>

    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="gate_verification.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Gate Verification</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-success"><i data-lucide="wifi"></i> Online</span>
                <label class="gate-switch-wrap">
                    <i data-lucide="qr-code" style="width:16px;height:16px;color:var(--primary);"></i>
                    <span>QR Mode</span>
                    <span class="gate-switch">
                        <input type="checkbox" id="qrModeToggle">
                        <span class="gate-slider"></span>
                    </span>
                </label>
                <a href="gate_offline.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="wifi-off"></i> Offline Mode
                </a>
                <a href="gate_report.php?dept=&type=gate" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="chart-column"></i> View Reports
                </a>
                <a href="index.php?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                    <i data-lucide="log-out"></i> Logout
                </a>
            </div>
        </div>
    </header>

    <main class="gate-main epass-container">
        <div class="epass-page-header">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="scan-line"></i></div>
                <div>
                    <h1 class="epass-page-title">Gate Verification</h1>
                    <p class="epass-page-subtitle">Scan student QR code or enter 12-digit register number</p>
                </div>
            </div>
        </div>

        <section class="epass-card gate-card">
            <div class="gate-scan-box">
                <div class="gate-scan-line"></div>
                <h3 class="epass-card-title" style="margin-bottom:10px;"><i data-lucide="scan-face"></i> Find Student</h3>
                <form method="GET" id="searchForm">
                    <div class="epass-input-wrap">
                        <span class="epass-input-icon"><i data-lucide="id-card"></i></span>
                        <input type="text" class="epass-input" name="reg_no" id="regInput" placeholder="Enter 12 Digit Register Number"
                               maxlength="12" autofocus
                               value="<?php echo htmlspecialchars($_GET['reg_no'] ?? ''); ?>" required>
                    </div>
                </form>
            </div>

            <?php if ($search_error && !isset($_GET['returned']) && !isset($_GET['verified'])): ?>
                <p class="error"><i data-lucide="triangle-alert"></i> <span><?php echo $search_error; ?></span></p>
                <script>
                    window.onload = function() { playWarningSound(); };
                </script>

                <?php if (!empty($history_records)): ?>
                    <div class="gate-history">
                        <h4 style="margin:0 0 10px;color:var(--warning);display:flex;align-items:center;gap:6px;"><i data-lucide="clock-3"></i> Past E-Pass History</h4>
                        <?php
                            $first_record = $history_records[0];
                            $history_tamil_name = translateToTamil($first_record['student_name']);
                        ?>
                        <div style="font-size:15px;margin-bottom:12px;border-bottom:1px solid rgba(180,83,9,0.2);padding-bottom:8px;">
                            <strong>Name: <?php echo htmlspecialchars($first_record['student_name']); ?></strong><br>
                            <strong style="color:var(--primary);"><?php echo htmlspecialchars($history_tamil_name); ?></strong>
                        </div>
                        <ul style="list-style:none;padding:0;margin:0;">
                            <?php foreach ($history_records as $history): ?>
                                <li style="padding:8px 0;border-bottom:1px dashed rgba(180,83,9,0.25);font-size:13.5px;">
                                    <strong>Date Requested: <?php echo safe_date('d-M-Y', $history['applied_at']); ?></strong><br>
                                    Purpose: <?php echo htmlspecialchars($history['purpose']); ?><br>
                                    <?php if ($history['final_verified_status'] >= 1): ?>
                                        Status: <span class="epass-badge epass-badge-success">Verified (<?php echo safe_date('d-M-Y h:i A', $history['out_going_time']); ?>)</span>
                                    <?php elseif ($history['principal_status'] == 2 || $history['warden_status'] == 2): ?>
                                        Status: <span class="epass-badge epass-badge-danger">Denied</span>
                                    <?php else: ?>
                                        Status: <span class="epass-badge epass-badge-warning">Not Verified (Unused)</span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (isset($_GET['returned'])): ?>
                <script>
                    window.addEventListener('load', function() {
                        playSuccessSound();
                        document.getElementById('returnSuccessModal').style.display = 'flex';
                        setTimeout(() => {
                            const b = document.getElementById('gateScreenBorder');
                            if (b) b.classList.remove('is-green');
                            window.location.href = 'gate_verification.php';
                        }, 7000);
                    });
                </script>
            <?php endif; ?>

            <?php if ($hostel_return): ?>
                <?php
                    $promised_ts = strtotime(($hostel_return['return_date'] ?? '') . ' ' . ($hostel_return['return_time'] ?? ''));
                    $grace_ts = $promised_ts ? ($promised_ts + 3600) : 0;
                    $now_ts = time();
                    $is_late_return = ($grace_ts > 0 && $now_ts > $grace_ts);
                    $late_diff = $is_late_return ? ($now_ts - $grace_ts) : 0;
                    $late_hrs = floor($late_diff / 3600);
                    $late_mins = floor(($late_diff % 3600) / 60);
                ?>
                <div class="student-info" id="hostelReturnDetails">
                    <img src="<?php echo htmlspecialchars(getStudentPhoto($hostel_return['reg_no'])); ?>" class="student-photo" alt="Student Photo">
                    <div class="student-details">
                        <p><strong>Name:</strong> <?php echo htmlspecialchars($hostel_return['student_name']); ?></p>
                        <p><strong>Reg No:</strong> <?php echo htmlspecialchars($hostel_return['reg_no']); ?> <?php if (!empty($hostel_return['room_no'])): ?>&middot; <strong>Room:</strong> <?php echo htmlspecialchars($hostel_return['room_no']); ?><?php endif; ?></p>
                        <p><strong>Went Out:</strong> <?php echo safe_date('d-M-Y h:i A', $hostel_return['out_going_time']); ?></p>
                        <p><strong>Promised Return:</strong> <?php echo safe_date('d-M-Y', $hostel_return['return_date']) . ' ' . safe_date('h:i A', $hostel_return['return_time']); ?> <small style="color:var(--text-secondary);">(1 hr grace until <?php echo $grace_ts ? date('d-M h:i A', $grace_ts) : 'N/A'; ?>)</small></p>
                        <p><strong>Return Status:</strong>
                            <?php if ($is_late_return): ?>
                                <span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> LATE by <?php echo $late_hrs > 0 ? "{$late_hrs}h {$late_mins}m" : "{$late_mins}m"; ?></span>
                            <?php else: ?>
                                <span class="epass-badge epass-badge-success"><i data-lucide="circle-check"></i> On Time / Early (Within Grace)</span>
                            <?php endif; ?>
                        </p>
                        <div style="display:flex;gap:10px;margin-top:15px;">
                            <form method="POST" style="flex:1;width:100%;" onsubmit="return confirm('Confirm hostel student came back inside campus?')">
                                <input type="hidden" name="req_id" value="<?php echo htmlspecialchars('epass_hostel_request:' . $hostel_return['id']); ?>">
                                <input type="hidden" name="reg_no" value="<?php echo htmlspecialchars($hostel_return['reg_no']); ?>">
                                <button type="submit" name="verify_return" class="epass-btn epass-btn-primary" style="width:100%;">
                                    <i data-lucide="check"></i> Verify Return (Came Inside Campus)
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($student): ?>
                <script>
                    window.addEventListener('load', function() {
                        if (!window.location.search.includes('verified=')) {
                            playSuccessSound();
                        }
                    });
                </script>
                <div class="student-info" id="studentDetails">
                    <img src="<?php echo htmlspecialchars(getStudentPhoto($student['reg_no'])); ?>" class="student-photo" alt="Student Photo">
                    <div class="student-details">
                        <?php
                            $tamil_name = translateToTamil($student['student_name']);
                            $display_name = htmlspecialchars($student['student_name']);
                            if ($tamil_name && $tamil_name !== $student['student_name']) {
                                $display_name .= " <br><strong style='font-size:16px;color:var(--primary);'>" . htmlspecialchars($tamil_name) . "</strong>";
                            }
                        ?>
                        <p><strong>Name:</strong> <?php echo $display_name; ?></p>
                        <p><strong>Reg No:</strong> <?php echo htmlspecialchars($student['reg_no']); ?></p>
                        <p><strong>Purpose:</strong> <?php echo htmlspecialchars($student['purpose']); ?></p>
                        <p><strong>Status:</strong>
                            <?php if ($student['final_verified_status'] >= 1): ?>
                                <span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ALREADY VERIFIED</span><br>
                                <small style="display:inline-block;margin-top:4px;color:var(--text-secondary);">Outgoing Time: <?php echo safe_date('d-M-Y h:i A', $student['out_going_time']); ?></small>
                            <?php else: ?>
                                <span class="epass-badge epass-badge-success"><i data-lucide="badge-check"></i> Approved by Principal</span>
                            <?php endif; ?>
                        </p>

                        <?php if ($student['final_verified_status'] == 0): ?>
                        <div style="display:flex;gap:10px;margin-top:15px;">
                            <form method="POST" style="flex:1;width:100%;" onsubmit="return confirm('Verify this student manually?')">
                                <input type="hidden" name="req_id" value="<?php echo htmlspecialchars($student['req_table'] . ':' . $student['id']); ?>">
                                <input type="hidden" name="reg_no" value="<?php echo htmlspecialchars($student['reg_no']); ?>">
                                <button type="submit" name="manual_verify" class="epass-btn epass-btn-primary" style="width:100%;">
                                    <i data-lucide="check"></i> Manual Verify
                                </button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['verified'])): ?>
                <script>
                    window.addEventListener('load', function() {
                        playSuccessSound();
                        document.getElementById('successModal').style.display = 'flex';
                        setTimeout(() => {
                            const b = document.getElementById('gateScreenBorder');
                            if (b) b.classList.remove('is-green');
                            window.location.href = 'gate_verification.php';
                        }, 7000);
                    });
                </script>
            <?php endif; ?>
        </section>
    </main>

    <footer class="epass-footer">
        <div class="epass-footer-inner">
            <div class="epass-footer-main">Grace E-Pass &middot; Grace College of Engineering</div>
            <div class="epass-footer-credits">
                <svg class="epass-footer-icon" xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 16 4-4-4-4"/><path d="m6 8-4 4 4 4"/><path d="m14.5 4-5 16"/></svg>
                <span>Developed by <strong>R. Mohanprashad</strong>, <strong>A. Sherwin</strong>, <strong>M. Harishkumar</strong>, <strong>S. Grasan Mahil Raj</strong> <span class="epass-footer-batch">(2023&ndash;2027 Batch &middot; AI &amp; DS)</span> &middot; Tested by <strong>Karthikeyan T</strong>, <strong>Akash</strong> <span class="epass-footer-batch">(2025&ndash;2029 Batch &middot; B.Tech AI &amp; DS)</span></span>
            </div>
        </div>
    </footer>
</div>

<script>
function playWarningSound() {
    if (window.location.search.includes('returned=') || window.location.search.includes('verified=')) {
        return;
    }
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const oscillator = audioCtx.createOscillator();
        const gainNode = audioCtx.createGain();
        oscillator.type = 'sawtooth';
        const now = audioCtx.currentTime;
        const duration = 10;
        oscillator.frequency.setValueAtTime(300, now);
        for (let i = 0; i < duration; i++) {
            oscillator.frequency.exponentialRampToValueAtTime(800, now + i + 0.5);
            oscillator.frequency.exponentialRampToValueAtTime(300, now + i + 1.0);
        }
        gainNode.gain.setValueAtTime(1.0, now);
        gainNode.gain.setValueAtTime(1.0, now + duration - 0.1);
        gainNode.gain.linearRampToValueAtTime(0, now + duration);
        oscillator.connect(gainNode);
        gainNode.connect(audioCtx.destination);
        oscillator.start();
        oscillator.stop(now + duration);
        setTimeout(() => { audioCtx.close(); }, (duration + 1) * 1000);
    } catch (e) {}
}

function playSuccessSound() {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const now = audioCtx.currentTime;
        const duration = 5;
        function playNote(freq, startTime, duration, volume) {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(freq, startTime);
            gain.gain.setValueAtTime(0, startTime);
            gain.gain.linearRampToValueAtTime(volume, startTime + 0.1);
            gain.gain.exponentialRampToValueAtTime(0.01, startTime + duration);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(startTime);
            osc.stop(startTime + duration);
        }
        const vol = 1.0;
        playNote(523.25, now, 2, vol);
        playNote(659.25, now + 0.2, 2, vol);
        playNote(783.99, now + 0.4, 2, vol);
        playNote(1046.50, now + 0.6, 4, vol);
        const deepOsc = audioCtx.createOscillator();
        const deepGain = audioCtx.createGain();
        deepOsc.type = 'sine';
        deepOsc.frequency.setValueAtTime(261.63, now);
        deepGain.gain.setValueAtTime(0.5, now);
        deepGain.gain.exponentialRampToValueAtTime(0.01, now + duration);
        deepOsc.connect(deepGain);
        deepGain.connect(audioCtx.destination);
        deepOsc.start(now);
        deepOsc.stop(now + duration);
        setTimeout(() => { audioCtx.close(); }, (duration + 1) * 1000);
    } catch (e) {}
}

const API_URL = "<?php echo $API_URL; ?>";
let verificationInterval = null;
let matchCount = 0;
let isVerifying = false;

function startFaceVerification(regNo, reqId, btn) {
    if (isVerifying) return;
    isVerifying = true;
    if (btn) { btn.innerHTML = "Native Python Running..."; btn.disabled = true; }
    const formData = new FormData();
    formData.append('run_python_face', '1');
    formData.append('reg_no', regNo);
    formData.append('req_id', reqId);
    const getAutoVerfContainer = () => document.querySelector('.student-details > div[style*="rgb(232, 245, 233)"]') ||
                                      document.querySelector('.student-details > div[style*="#e8f5e9"]') ||
                                      Array.from(document.querySelectorAll('.student-details > div')).find(el => el.innerHTML.includes('Verifying...'));
    fetch('gate_verification.php', { method: 'POST', body: formData })
    .then(res => res.json())
    .then(data => {
        if (data.status === 'success') {
            const qrContainer = getAutoVerfContainer();
            if (qrContainer) qrContainer.innerHTML = 'Verification Successful!';
            playSuccessSound();
            document.getElementById('successModal').style.display = 'flex';
            setTimeout(() => { window.location.href = 'gate_verification.php'; }, 5000);
        } else {
            if (btn) { btn.innerHTML = "Retry Camera Verification"; btn.disabled = false; }
            else {
                const qrContainer = getAutoVerfContainer();
                if (qrContainer) {
                    qrContainer.innerHTML = 'Verification Failed / Cancelled. Please use Manual Actions.';
                    qrContainer.style.background = '#fee2e2';
                    qrContainer.style.color = '#dc2626';
                    const actionContainer = document.querySelector('.student-details div[style*="display: none"]');
                    if (actionContainer) actionContainer.style.display = 'flex';
                }
            }
            isVerifying = false;
        }
    }).catch(() => {
        if (btn) { btn.innerHTML = "Retry Camera Verification"; btn.disabled = false; }
        isVerifying = false;
    });
}

document.addEventListener('DOMContentLoaded', function() {
    const regInput = document.getElementById('regInput');
    const searchForm = document.getElementById('searchForm');
    if (regInput && searchForm) {
        document.addEventListener('click', function(e) {
            if (e.target.tagName !== 'INPUT' && e.target.tagName !== 'BUTTON' && e.target.tagName !== 'A') {
                regInput.focus();
            }
        });
        let scanBuffer = '';
        let scanTimer = null;
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (scanBuffer.length > 0) {
                    regInput.value = scanBuffer;
                    searchForm.submit();
                    scanBuffer = '';
                } else if (regInput.value.trim().length > 0) {
                    searchForm.submit();
                }
            } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
                scanBuffer += e.key;
                clearTimeout(scanTimer);
                scanTimer = setTimeout(() => { scanBuffer = ''; }, 70);
                if (document.activeElement !== regInput) regInput.focus();
            }
        });
        regInput.addEventListener('input', function() {
            if (this.value.trim().length >= 12) {
                setTimeout(() => { searchForm.submit(); }, 200);
            }
        });
    }
});

const IS_LOCAL = <?php echo $is_local ? 'true' : 'false'; ?>;

document.addEventListener('DOMContentLoaded', function() {
    const qrModeToggle = document.getElementById('qrModeToggle');
    if (qrModeToggle) {
        const isQrMode = localStorage.getItem('qrMode') === null ? true : localStorage.getItem('qrMode') === 'true';
        qrModeToggle.checked = isQrMode;
        qrModeToggle.addEventListener('change', function() {
            localStorage.setItem('qrMode', this.checked);
            if (this.checked) {
                const regInput = document.getElementById('regInput');
                if (regInput) regInput.focus();
            }
        });
        const isStudentDisplayed = <?php echo ($student && $student['final_verified_status'] == 0) ? 'true' : 'false'; ?>;
        const hasError = document.querySelector('.error') !== null;
        if (isQrMode && isStudentDisplayed && !hasError) {
            let timeLeft = 5;
            const detailsDiv = document.querySelector('.student-details');
            if (detailsDiv) {
                const autoVerfContainer = document.createElement('div');
                autoVerfContainer.style.background = 'var(--success-bg)';
                autoVerfContainer.style.color = 'var(--success)';
                autoVerfContainer.style.padding = '12px';
                autoVerfContainer.style.borderRadius = '10px';
                autoVerfContainer.style.marginTop = '15px';
                autoVerfContainer.style.fontWeight = '700';
                autoVerfContainer.style.textAlign = 'center';
                autoVerfContainer.style.border = '1px solid rgba(21,128,61,0.25)';
                autoVerfContainer.innerHTML = 'QR Mode ON: Auto Verification in <span id="countdownText" style="font-size:1.15em;color:var(--primary);">' + timeLeft + '</span> seconds...';
                detailsDiv.appendChild(autoVerfContainer);

                const actionContainer = detailsDiv.querySelector('div[style*="display: flex; gap: 10px"]');
                if (actionContainer) actionContainer.style.display = 'none';

                const countdownInterval = setInterval(function() {
                    const currentQrMode = localStorage.getItem('qrMode') === null ? true : localStorage.getItem('qrMode') === 'true';
                    if (!currentQrMode) {
                        clearInterval(countdownInterval);
                        autoVerfContainer.innerHTML = 'Auto-verification aborted (QR Mode turned off).';
                        autoVerfContainer.style.color = 'var(--danger)';
                        autoVerfContainer.style.background = 'var(--danger-bg)';
                        if (actionContainer) actionContainer.style.display = 'flex';
                        return;
                    }
                    timeLeft--;
                    const countText = document.getElementById('countdownText');
                    if (countText) countText.innerText = timeLeft;
                    if (timeLeft <= 0) {
                        clearInterval(countdownInterval);
                        autoVerfContainer.innerHTML = 'Verifying... Please wait.';
                        const form = document.createElement('form');
                        form.method = 'POST';
                        const f1 = document.createElement('input'); f1.type = 'hidden'; f1.name = 'req_id'; f1.value = '<?php echo $student ? htmlspecialchars($student['req_table'] . ':' . $student['id']) : ''; ?>';
                        const f2 = document.createElement('input'); f2.type = 'hidden'; f2.name = 'reg_no'; f2.value = '<?php echo $student ? $student['reg_no'] : ''; ?>';
                        const f3 = document.createElement('input'); f3.type = 'hidden'; f3.name = 'manual_verify'; f3.value = '1';
                        const f4 = document.createElement('input'); f4.type = 'hidden'; f4.name = 'qr_mode'; f4.value = '1';
                        form.appendChild(f1); form.appendChild(f2); form.appendChild(f3); form.appendChild(f4);
                        document.body.appendChild(form);
                        form.submit();
                    }
                }, 1000);
            }
        }
    }
});
</script>
<script src="assets/js/epass-ui.js"></script>
</body>
</html>
