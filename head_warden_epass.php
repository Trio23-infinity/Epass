<?php
ini_set('session.gc_maxlifetime', 86400);
ini_set('session.cookie_lifetime', 86400);
session_set_cookie_params(86400);
session_start();
require_once "config/db.php";
if (!function_exists('safe_date')) {
    function safe_date($format, $time_str)
    {
        if (empty($time_str))
            return '';
        $ts = is_numeric($time_str) ? $time_str : strtotime($time_str);
        return $ts !== false ? date($format, $ts) : '';
    }
}
date_default_timezone_set('Asia/Kolkata');

/* ================= AJAX HANDLER ================= */
if (isset($_GET['ajax_action'])) {
    header('Content-Type: application/json');
    if ($_GET['ajax_action'] === 'check_updates' && isset($_SESSION['head_warden_id'])) {
        try {
            $f_dept = $_GET['dept'] ?? "";
            $f_year = $_GET['year'] ?? "";
            
            $sql = "SELECT *, 'epass_hostel_request' AS req_table FROM epass_hostel_request WHERE LOWER(TRIM(stu_hostel))='yes' AND LOWER(TRIM(stu_gender))='male' AND hod_status = 1 AND principal_status = 0 AND cancel_status = 0";
            $params = [];
            
            if ($f_dept === "H&S") {
                $sql .= " AND current_year = 1 AND course IN ('B.E', 'B.Tech')";
            } elseif ($f_dept !== "") {
                $sql .= " AND (department = ? OR department LIKE ?)";
                $params[] = $f_dept;
                $params[] = "%" . str_replace('&', '%', $f_dept) . "%";
            }
            if ($f_year !== "") {
                $sql .= " AND current_year = ?";
                $params[] = $f_year;
            }
            $sql .= " ORDER BY id DESC";
            
            $q = $conn->prepare($sql);
            $q->execute($params);
            $students = $q->fetchAll(PDO::FETCH_ASSOC);

            ob_start();
            if (!$students)
                echo "<tr><td colspan='7' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending requests found</td></tr>";
            foreach ($students as $r) {
                $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
                $is_h = (strtolower(trim($r['stu_hostel'] ?? '')) === 'yes');
                $w_st = (int)($r['warden_status'] ?? 0);
                $a_st = (int)($r['advisor_status'] ?? 0);
                $h_st = (int)($r['hod_status'] ?? 0);
            ?>
                <tr>
                    <?php $compId = htmlspecialchars($r['req_table'] . ':' . $r['id']); ?><td><input type="checkbox" name="selected[]" value="<?php echo $compId; ?>" class="stu-cb epass-cb" onchange="toggleRowSelection(this)"></td>
                    <td data-label="Student">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                            <div>
                                <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($r['student_name']); ?></div>
                                <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($r['reg_no']); ?></div>
                            </div>
                        </div>
                    </td>
                    <td data-label="Dept / Year"><?php echo htmlspecialchars($r['department'] . " · Year " . $r['current_year']); ?></td>
                    <td data-label="Purpose">
                        <?php
                        if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                            echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                        } else {
                            echo htmlspecialchars($r['purpose']);
                        }
                        ?>
                    </td>
                    <td data-label="Out Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                        <?php if (!empty($r['return_date'])): ?>
                            <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                            <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Approvals">
                        <div class="pri-stages">
                            <?php if ($is_h): ?>
                                <span class="epass-badge <?= $w_st===1?'epass-badge-success':($w_st===-1?'epass-badge-danger':'epass-badge-waiting') ?>" title="Warden"><i data-lucide="<?= $w_st===1?'circle-check':($w_st===-1?'circle-x':'clock-3') ?>"></i> W</span>
                            <?php endif; ?>
                            <span class="epass-badge <?= $a_st===1?'epass-badge-success':($a_st===-1?'epass-badge-danger':'epass-badge-waiting') ?>" title="Advisor"><i data-lucide="<?= $a_st===1?'circle-check':($a_st===-1?'circle-x':'circle') ?>"></i> A</span>
                            <span class="epass-badge <?= $h_st===1?'epass-badge-success':($h_st===-1?'epass-badge-danger':'epass-badge-warning') ?>" title="HOD"><i data-lucide="<?= $h_st===1?'circle-check':($h_st===-1?'circle-x':'clock-3') ?>"></i> H</span>
                        </div>
                    </td>
                    <td data-label="Action">
                        <div class="pri-actions">
                            <button type="submit" name="approve_one" value="<?php echo $compId; ?>" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                            <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                        </div>
                    </td>
                </tr>
            <?php }
            $students_html = ob_get_clean();

            $max_id = 0;
            foreach ($students as $s) if ($s['id'] > $max_id) $max_id = $s['id'];
            $count = count($students);

            echo json_encode([
                'max_id' => (int) $max_id,
                'count' => (int) $count,
                'students_html' => $students_html
            ]);
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }
    if ($_GET['ajax_action'] === 'keep_alive') {
        echo json_encode(['status' => 'alive', 'time' => date('Y-m-d H:i:s')]);
        exit;
    }
}

/* ================= LOGOUT ================= */
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: head_warden_epass.php");
    exit;
}

/* ================= LOGIN ================= */
if (!isset($_SESSION['head_warden_id'])) {
    header("Location: index.php");
    exit;
}

/* ================= PRINCIPAL INFO ================= */
$head_warden_id = $_SESSION['head_warden_id'];

$stmt = $conn->prepare("SELECT * FROM erp_faculty WHERE f_id=?");
$stmt->execute([$head_warden_id]);
$head_warden = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$head_warden || !epassIsDeputyWarden($head_warden)) {
    unset($_SESSION['head_warden_id']);
    header("Location: index.php");
    exit;
}

$head_warden_name = $head_warden['f_fname'] . " " . $head_warden['f_lname'];

/* ================= FILTERS ================= */
$filter_dept = isset($_GET['filter_dept']) ? trim($_GET['filter_dept']) : '';
$filter_year = isset($_GET['filter_year']) ? trim($_GET['filter_year']) : '';
$trackDate = $_GET['track_date'] ?? date('Y-m-d');

$params = [];
if ($filter_dept != "")
    $params[] = "filter_dept=" . urlencode($filter_dept);
if ($filter_year != "")
    $params[] = "filter_year=" . urlencode($filter_year);

$baseUrl = "head_warden_epass.php" . (!empty($params) ? "?" . implode("&", $params) : "");

/* ================= ACTION ================= */
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $time = date("Y-m-d H:i:s");

    /* Single Approve */
    if (isset($_POST['approve_one'])) {
        [$tbl, $reqId] = epassSplitCompositeId($_POST['approve_one']);
        $conn->prepare("UPDATE {$tbl} SET principal_status=1, principal_action_date=? WHERE id=?")
            ->execute([$time, $reqId]);
    }

    /* Single Reject */
    if (isset($_POST['reject_one'])) {
        [$tbl, $reqId] = epassSplitCompositeId($_POST['reject_one']);
        $remark = !empty($_POST['reject_reason']) ? $_POST['reject_reason'] : 'Rejected';
        $conn->prepare("UPDATE {$tbl} SET principal_status=-1, rejected_reason=?, rejected_by='Deputy Warden', principal_action_date=? WHERE id=?")
            ->execute([$remark, $time, $reqId]);
    }

    /* Bulk Approve */
    if (isset($_POST['bulk_approve']) && isset($_POST['selected'])) {
        $byTable = [];
        foreach ((array)$_POST['selected'] as $raw) {
            [$tbl, $reqId] = epassSplitCompositeId($raw);
            if ($reqId > 0) $byTable[$tbl][] = $reqId;
        }
        foreach ($byTable as $tbl => $ids) {
            $phs = implode(',', array_fill(0, count($ids), '?'));
            $conn->prepare("UPDATE {$tbl} SET principal_status=1, principal_action_date=? WHERE id IN ($phs)")
                ->execute(array_merge([$time], $ids));
        }
    }

    /* Bulk Reject */
    if (isset($_POST['bulk_reject']) && isset($_POST['selected'])) {
        $remark = !empty($_POST['reject_reason']) ? $_POST['reject_reason'] : 'Bulk Rejected';
        $byTable = [];
        foreach ((array)$_POST['selected'] as $raw) {
            [$tbl, $reqId] = epassSplitCompositeId($raw);
            if ($reqId > 0) $byTable[$tbl][] = $reqId;
        }
        foreach ($byTable as $tbl => $ids) {
            $phs = implode(',', array_fill(0, count($ids), '?'));
            $conn->prepare("UPDATE {$tbl} SET principal_status=-1, rejected_reason=?, rejected_by='Deputy Warden', principal_action_date=? WHERE id IN ($phs)")
                ->execute(array_merge([$remark, $time], $ids));
        }
    }

    $hasQs = strpos($baseUrl, '?') !== false;
    $separator = $hasQs ? "&" : "?";
    header("Location: " . $baseUrl . (isset($_GET['track_date']) ? $separator . "track_date=" . $_GET['track_date'] : ""));
    exit;
}

/* ================= FETCH DATA ================= */
$filter_dept = $_GET['filter_dept'] ?? "";
$filter_year = $_GET['filter_year'] ?? "";
$trackDate = $_GET['track_date'] ?? date('Y-m-d');

// Departments
$departments = [];
$dstmt = $conn->prepare("SELECT DISTINCT department FROM epass_hostel_request WHERE LOWER(TRIM(stu_hostel))='yes' AND LOWER(TRIM(stu_gender))='male' AND department IS NOT NULL AND department!='' ORDER BY department");
$dstmt->execute();
$departments = $dstmt->fetchAll(PDO::FETCH_COLUMN);

// Pending Requests
$sql = "SELECT *, 'epass_hostel_request' AS req_table FROM epass_hostel_request WHERE LOWER(TRIM(stu_hostel))='yes' AND LOWER(TRIM(stu_gender))='male' AND hod_status=1 AND principal_status=0 AND cancel_status=0";
$params = [];
if ($filter_dept === "H&S") {
    $sql .= " AND current_year = 1 AND course IN ('B.E', 'B.Tech')";
} elseif ($filter_dept !== "") {
    $sql .= " AND (department = ? OR department LIKE ?)";
    $params[] = $filter_dept;
    $params[] = "%" . str_replace('&', '%', $filter_dept) . "%";
}
if ($filter_year !== "") {
    $sql .= " AND current_year = ?";
    $params[] = $filter_year;
}
$sql .= " ORDER BY id DESC";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

$maxId = 0;
if ($students) {
    foreach ($students as $s)
        if ($s['id'] > $maxId)
            $maxId = $s['id'];
}


/* ================= TRACK ================= */
$trackApproved = [];
$trackRejected = [];
$showModal = false;
if (isset($_GET['track_date']) && !empty($_GET['track_date'])) {
    $showModal = true;
    $start = $trackDate . " 00:00:00";
    $end = $trackDate . " 23:59:59";

    $q = $conn->prepare("SELECT *, 'epass_hostel_request' AS req_table FROM epass_hostel_request WHERE LOWER(TRIM(stu_hostel))='yes' AND LOWER(TRIM(stu_gender))='male' AND principal_action_date BETWEEN ? AND ? AND cancel_status=0 ORDER BY principal_action_date DESC");
    $q->execute([$start, $end]);
    $history = $q->fetchAll(PDO::FETCH_ASSOC);

    foreach ($history as $row) {
        if ($row['principal_status'] == 1)
            $trackApproved[] = $row;
        if ($row['principal_status'] == -1)
            $trackRejected[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deputy Warden Dashboard — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .pri-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .pri-main { flex: 1; }
        .pri-toolbar {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }
        .pri-filters {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
            flex: 1;
        }
        .pri-filter-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 170px;
        }
        .pri-filter-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .pri-stages { display: flex; gap: 5px; flex-wrap: wrap; }
        .pri-actions { display: flex; gap: 6px; flex-wrap: wrap; }
        .epass-cb { width: 18px; height: 18px; accent-color: var(--primary); cursor: pointer; }
        .pri-track-form {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 4px 8px;
        }
        .pri-track-form input[type="date"] {
            border: 0;
            background: transparent;
            color: var(--text-primary);
            font-family: inherit;
            font-size: 13.5px;
            font-weight: 600;
            outline: none;
        }
        .epass-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 2500;
            background: rgba(50, 27, 59, 0.48);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .epass-modal-card {
            width: 100%;
            max-width: 440px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 24px;
            box-shadow: var(--shadow-md);
            animation: epassModalIn 200ms var(--ease-smooth) both;
        }
        .track-item {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border);
            font-size: 13.5px;
        }
        @media (max-width: 768px) {
            .pri-filter-group { width: 100%; min-width: 0; }
            .epass-table thead { display: none; }
            .epass-table, .epass-table tbody, .epass-table tr, .epass-table td { display: block; width: 100%; }
            .epass-table tr { border-bottom: 1px solid var(--border); padding: 12px 14px; }
            .epass-table td {
                border: 0;
                padding: 6px 0;
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 10px;
                text-align: right;
            }
            .epass-table td::before {
                content: attr(data-label);
                font-size: 12px;
                font-weight: 600;
                color: var(--text-secondary);
                text-align: left;
            }
            .epass-table td:first-child::before { display: none; }
            .epass-table td:first-child { text-align: left; }
            .pri-actions { width: 100%; }
            .pri-actions .epass-btn { flex: 1; }
        }
    </style>
</head>
<body>
<div class="pri-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="head_warden_epass.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <a href="gate_report.php?type=head_warden&name=<?php echo urlencode($head_warden_name); ?>" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="chart-column"></i>
                    <span>View Reports</span>
                </a>
                <a href="?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                    <i data-lucide="log-out"></i>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </header>

    <main class="pri-main epass-container">
        <div class="epass-page-header">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="landmark"></i></div>
                <div>
                    <h1 class="epass-page-title">Deputy Warden Dashboard</h1>
                    <p class="epass-page-subtitle"><?php echo htmlspecialchars($head_warden_name); ?> &middot; Final Approval &amp; Tracking</p>
                </div>
            </div>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-warning">Pending: <span id="pendingBadge"><?php echo count($students); ?></span></span>
                <form method="GET" class="pri-track-form">
                    <i data-lucide="calendar-days" style="width:16px;height:16px;color:var(--primary);"></i>
                    <input type="date" name="track_date" value="<?php echo htmlspecialchars($trackDate); ?>" id="trackInput" onchange="this.form.submit()">
                    <button type="submit" class="epass-btn epass-btn-primary epass-btn-sm" style="min-height:32px;padding:4px 10px;">Track</button>
                </form>
            </div>
        </div>

        <nav class="epass-tabs" role="tablist">
            <button type="button" class="epass-tab active">
                <i data-lucide="clock-3"></i>
                <span>Pending Approvals</span>
                <span class="epass-tab-badge"><?php echo count($students); ?></span>
            </button>
            <button type="button" class="epass-tab" onclick="document.getElementById('trackModal').style.display='flex'">
                <i data-lucide="layers"></i>
                <span>Tracking</span>
            </button>
        </nav>

        <section class="epass-card pri-toolbar">
            <form method="GET" class="pri-filters">
                <div class="pri-filter-group">
                    <label class="pri-filter-label">Department</label>
                    <select name="filter_dept" class="epass-select" onchange="this.form.submit()">
                        <option value="">All Departments</option>
                        <optgroup label="UG Programs">
                            <option value="H&S" <?= $filter_dept == 'H&S' ? 'selected' : '' ?>>1st Year (H&amp;S)</option>
                            <option value="AI&DS" <?= $filter_dept == 'AI&DS' ? 'selected' : '' ?>>AI&amp;DS</option>
                            <option value="CSE" <?= $filter_dept == 'CSE' ? 'selected' : '' ?>>CSE</option>
                            <option value="EEE" <?= $filter_dept == 'EEE' ? 'selected' : '' ?>>EEE</option>
                            <option value="ECE" <?= $filter_dept == 'ECE' ? 'selected' : '' ?>>ECE</option>
                            <option value="MECH" <?= $filter_dept == 'MECH' ? 'selected' : '' ?>>MECH</option>
                            <option value="CIVIL" <?= $filter_dept == 'CIVIL' ? 'selected' : '' ?>>CIVIL</option>
                        </optgroup>
                        <optgroup label="PG Programs">
                            <option value="MBA" <?= $filter_dept == 'MBA' ? 'selected' : '' ?>>MBA</option>
                            <option value="M.E. Computer Science" <?= $filter_dept == 'M.E. Computer Science' ? 'selected' : '' ?>>M.E. Computer Science</option>
                            <option value="M.E. Applied Electronics" <?= $filter_dept == 'M.E. Applied Electronics' ? 'selected' : '' ?>>M.E. Applied Electronics</option>
                            <option value="M.E. Applied Power System Engineering" <?= $filter_dept == 'M.E. Applied Power System Engineering' ? 'selected' : '' ?>>M.E. Applied Power System Eng.</option>
                        </optgroup>
                    </select>
                </div>
                <div class="pri-filter-group">
                    <label class="pri-filter-label">Year Filter</label>
                    <select name="filter_year" class="epass-select" onchange="this.form.submit()">
                        <option value="">All Years</option>
                        <option value="1" <?php echo $filter_year == "1" ? 'selected' : ''; ?>>1st Year</option>
                        <option value="2" <?php echo $filter_year == "2" ? 'selected' : ''; ?>>2nd Year</option>
                        <option value="3" <?php echo $filter_year == "3" ? 'selected' : ''; ?>>3rd Year</option>
                        <option value="4" <?php echo $filter_year == "4" ? 'selected' : ''; ?>>4th Year</option>
                    </select>
                </div>
            </form>
            <?php if ($showModal && (count($trackApproved) > 0 || count($trackRejected) > 0)) { ?>
                <button type="button" class="epass-btn epass-btn-secondary epass-btn-sm" onclick="copyTrack()">
                    <i data-lucide="clipboard-list"></i> Copy Summary
                </button>
            <?php } ?>
        </section>

        <form method="POST" id="mainForm">
            <div class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr style="background:var(--background-soft); display:<?php echo (count($students) >= 2) ? 'table-row' : 'none'; ?>;" id="bulkActionRow">
                            <td colspan="7" style="padding:12px 16px; border-bottom:1px solid var(--border);">
                                <div style="display:flex; align-items:center; gap:14px; flex-wrap:wrap;">
                                    <label style="font-size:13.5px; font-weight:700; color:var(--primary); cursor:pointer; display:inline-flex; align-items:center; gap:8px;">
                                        <input type="checkbox" id="selectAllCb" class="epass-cb" onclick="toggleAll(this)">
                                        <span>Select All Pending Students</span>
                                    </label>
                                    <div style="margin-left:auto; display:flex; gap:8px; flex-wrap:wrap;">
                                        <button type="button" class="epass-btn epass-btn-primary epass-btn-sm" onclick="return confirmBulk()">
                                            <i data-lucide="check-check"></i> Approve Selected
                                        </button>
                                        <button type="button" class="epass-btn epass-btn-danger epass-btn-sm" onclick="openBulkReject()">
                                            <i data-lucide="x"></i> Bulk Reject
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th style="width:36px;">#</th>
                            <th>Student</th>
                            <th>Dept / Year</th>
                            <th>Purpose</th>
                            <th>Out Time</th>
                            <th>Approvals</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="principalTableBody">
                        <?php if (!$students)
                            echo "<tr><td colspan='7' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending requests found</td></tr>"; ?>
                        <?php foreach ($students as $r) {
                            $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
                            $is_h = (strtolower(trim($r['stu_hostel'] ?? '')) === 'yes');
                            $w_st = (int)($r['warden_status'] ?? 0);
                            $a_st = (int)($r['advisor_status'] ?? 0);
                            $h_st = (int)($r['hod_status'] ?? 0);
                        ?>
                            <tr>
                                <?php $compId = htmlspecialchars($r['req_table'] . ':' . $r['id']); ?><td><input type="checkbox" name="selected[]" value="<?php echo $compId; ?>" class="stu-cb epass-cb" onchange="toggleRowSelection(this)"></td>
                                <td data-label="Student">
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                        <div>
                                            <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($r['student_name']); ?></div>
                                            <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($r['reg_no']); ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Dept / Year"><?php echo htmlspecialchars($r['department'] . " · Year " . $r['current_year']); ?></td>
                                <td data-label="Purpose">
                                    <?php
                                    if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                                        echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                                    } else {
                                        echo htmlspecialchars($r['purpose']);
                                    }
                                    ?>
                                </td>
                                <td data-label="Out Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                                    <?php if (!empty($r['return_date'])): ?>
                                        <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                                        <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Approvals">
                                    <div class="pri-stages">
                                        <?php if ($is_h): ?>
                                            <span class="epass-badge <?= $w_st===1?'epass-badge-success':($w_st===-1?'epass-badge-danger':'epass-badge-waiting') ?>" title="Warden"><i data-lucide="<?= $w_st===1?'circle-check':($w_st===-1?'circle-x':'clock-3') ?>"></i> W</span>
                                        <?php endif; ?>
                                        <span class="epass-badge <?= $a_st===1?'epass-badge-success':($a_st===-1?'epass-badge-danger':'epass-badge-waiting') ?>" title="Advisor"><i data-lucide="<?= $a_st===1?'circle-check':($a_st===-1?'circle-x':'circle') ?>"></i> A</span>
                                        <span class="epass-badge <?= $h_st===1?'epass-badge-success':($h_st===-1?'epass-badge-danger':'epass-badge-warning') ?>" title="HOD"><i data-lucide="<?= $h_st===1?'circle-check':($h_st===-1?'circle-x':'clock-3') ?>"></i> H</span>
                                    </div>
                                </td>
                                <td data-label="Action">
                                    <div class="pri-actions">
                                        <button type="submit" name="approve_one" value="<?php echo $compId; ?>" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                        <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                                    </div>
                                </td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </form>
    </main>

    <!-- TRACK MODAL -->
    <div class="epass-modal-overlay" id="trackModal" style="<?php echo $showModal ? 'display:flex;' : ''; ?>">
        <div class="epass-modal-card" style="max-width:540px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;">
                <h3 style="margin:0;color:var(--text-heading);display:flex;align-items:center;gap:8px;"><i data-lucide="layers"></i> Actions: <?php echo safe_date('d M Y', $trackDate); ?></h3>
                <button onclick="copyTrack()" class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="clipboard-list"></i> Copy</button>
            </div>
            <div id="trackContent" style="max-height:350px;overflow-y:auto;margin-bottom:16px;">
                <p style="color:var(--success);font-weight:700;margin:0 0 8px;">Approved (<?php echo count($trackApproved); ?>)</p>
                <?php foreach ($trackApproved as $a) {
                    $yrLabel = epassFormatStudentYear($a['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($a['student_name']) . "</strong> (" . htmlspecialchars($a['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Dept: " . htmlspecialchars($a['department']) . " &middot; Purpose: " . htmlspecialchars($a['purpose']) . "</span></div>";
                } ?>
                <?php if (!$trackApproved) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>"; ?>

                <p style="color:var(--danger);font-weight:700;margin:16px 0 8px;">Rejected (<?php echo count($trackRejected); ?>)</p>
                <?php foreach ($trackRejected as $r) {
                    $yrLabel = epassFormatStudentYear($r['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($r['student_name']) . "</strong> (" . htmlspecialchars($r['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Dept: " . htmlspecialchars($r['department']) . " &middot; Reason: " . htmlspecialchars($r['rejected_reason'] ?? 'Rejected') . "</span></div>";
                } ?>
                <?php if (!$trackRejected) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>"; ?>
            </div>
            <button onclick="window.location='<?php echo $baseUrl; ?>'" class="epass-btn epass-btn-primary" style="width:100%;">Close</button>
        </div>
    </div>

    <!-- REJECT MODAL -->
    <div class="epass-modal-overlay" id="rejectModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--danger);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-x"></i> Reject Request</h3>
            <form method="POST" id="formReject">
                <input type="hidden" name="reject_one" id="idReject">
                <select name="reject_reason" id="rejectReasonSelect" class="epass-select" onchange="toggleOther(this)" style="margin-bottom:12px;">
                    <option value="Purpose not satisfactory">Purpose not satisfactory</option>
                    <option value="Academic shortage">Academic shortage</option>
                    <option value="Disciplinary issues">Disciplinary issues</option>
                    <option value="Other">Other</option>
                </select>
                <input type="text" id="otherReason" class="epass-input" placeholder="Enter custom reason" style="margin-bottom:16px;display:none;">
                <div style="display:flex;gap:10px;">
                    <button type="button" onclick="closeModal('rejectModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="button" onclick="submitRejectForm()" class="epass-btn epass-btn-danger-solid" style="flex:1;"><i data-lucide="x"></i> Reject Now</button>
                </div>
            </form>
        </div>
    </div>

    <!-- BULK APPROVE CONFIRM MODAL -->
    <div class="epass-modal-overlay" id="bulkConfirmModal">
        <div class="epass-modal-card" style="text-align:center;">
            <div style="width:52px;height:52px;border-radius:50%;background:var(--success-bg);color:var(--success);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;">
                <i data-lucide="check-check"></i>
            </div>
            <h3 style="color:var(--text-heading);margin:0 0 8px;">Approve All Students?</h3>
            <p style="color:var(--text-secondary);font-size:14px;margin:0 0 20px;">You are approving all selected students for E-Pass. Confirm?</p>
            <div style="display:flex;gap:10px;">
                <button onclick="closeModal('bulkConfirmModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                <button onclick="executeBulkApprove()" class="epass-btn epass-btn-success" style="flex:1;">Yes, Approve All</button>
            </div>
        </div>
    </div>

    <!-- BULK SELECTION PROMPT MODAL -->
    <div class="epass-modal-overlay" id="selectionPromptModal">
        <div class="epass-modal-card" style="text-align:center;">
            <div style="width:52px;height:52px;border-radius:50%;background:var(--primary-light);color:var(--primary);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;">
                <i data-lucide="list-checks"></i>
            </div>
            <h3 style="color:var(--text-heading);margin:0 0 8px;">Selection Required</h3>
            <p style="color:var(--text-secondary);font-size:14px;margin:0 0 20px;">All students must be selected for bulk approval. Select all now?</p>
            <div style="display:flex;gap:10px;">
                <button onclick="closeModal('selectionPromptModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                <button onclick="autoSelectAndConfirm()" class="epass-btn epass-btn-primary" style="flex:1;">Select All</button>
            </div>
        </div>
    </div>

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
function toggleRowSelection(cb) {
    const tr = cb.closest('tr');
    if (tr) tr.classList.toggle('is-selected', cb.checked);
}

function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function openReject(id) { document.getElementById('idReject').value = id || ""; document.getElementById('rejectModal').style.display = 'flex'; }
function toggleOther(sel) { document.getElementById('otherReason').style.display = (sel.value === 'Other') ? 'block' : 'none'; }

function submitRejectForm() {
    let id = document.getElementById('idReject').value;
    let sel = document.getElementById('rejectReasonSelect').value;
    let reason = (sel === 'Other') ? document.getElementById('otherReason').value : sel;
    if (!reason) { alert('Please provide a reason'); return; }

    let form = document.createElement('form');
    form.method = 'POST';
    form.action = window.location.href;
    if (id) {
        let i1 = document.createElement('input'); i1.name = 'reject_one'; i1.value = id; i1.type = 'hidden';
        let i2 = document.createElement('input'); i2.name = 'reject_reason'; i2.value = reason; i2.type = 'hidden';
        form.appendChild(i1); form.appendChild(i2);
    } else {
        let checked = document.querySelectorAll('.stu-cb:checked');
        checked.forEach(cb => {
            let i = document.createElement('input'); i.name = 'selected[]'; i.value = cb.value; i.type = 'hidden';
            form.appendChild(i);
        });
        let i1 = document.createElement('input'); i1.name = 'bulk_reject'; i1.value = '1'; i1.type = 'hidden';
        let i2 = document.createElement('input'); i2.name = 'reject_reason'; i2.value = reason; i2.type = 'hidden';
        form.appendChild(i1); form.appendChild(i2);
    }
    document.body.appendChild(form);
    form.submit();
}

function openBulkReject() {
    let checked = document.querySelectorAll('.stu-cb:checked');
    if (checked.length === 0) { alert('Select students first'); return; }
    openReject(null);
}

function copyTrack() {
    let content = document.getElementById('trackContent').innerText;
    navigator.clipboard.writeText(content).then(() => { alert("Track details copied!"); });
}
function doTrack() {
    let date = document.getElementById('trackInput').value;
    if (!date) { alert('Select date'); return; }
    let url = new URL(window.location.href);
    url.searchParams.set('track_date', date);
    window.location.href = url.href;
}
function toggleAll(src) {
    document.querySelectorAll('.stu-cb').forEach(c => {
        c.checked = src.checked;
        toggleRowSelection(c);
    });
}
function confirmBulk() {
    let allCheckboxes = document.querySelectorAll('.stu-cb');
    let checkedCount = document.querySelectorAll('.stu-cb:checked').length;
    if (checkedCount < allCheckboxes.length) {
        document.getElementById('selectionPromptModal').style.display = 'flex';
        return false;
    }
    if (checkedCount === 0) { alert("No students available!"); return false; }
    document.getElementById('bulkConfirmModal').style.display = 'flex';
    return false;
}
function autoSelectAndConfirm() {
    document.querySelectorAll('.stu-cb').forEach(cb => {
        cb.checked = true;
        toggleRowSelection(cb);
    });
    let selectAll = document.getElementById('selectAllCb');
    if (selectAll) selectAll.checked = true;
    document.getElementById('selectionPromptModal').style.display = 'none';
    document.getElementById('bulkConfirmModal').style.display = 'flex';
}
function executeBulkApprove() {
    let form = document.getElementById('mainForm');
    let inp = document.createElement('input');
    inp.type = 'hidden';
    inp.name = 'bulk_approve';
    inp.value = '1';
    form.appendChild(inp);
    form.submit();
}

let currentMaxId = <?php echo $maxId; ?>;
let currentCount = <?php echo count($students); ?>;
let pollPaused = false;

function checkUpdates() {
    if (pollPaused) return;
    const dept = document.querySelector('select[name="filter_dept"]')?.value || "";
    const year = document.querySelector('select[name="filter_year"]')?.value || "";
    fetch(`?ajax_action=check_updates&dept=${encodeURIComponent(dept)}&year=${encodeURIComponent(year)}`)
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            if (data.max_id > currentMaxId || data.count !== currentCount || data.students_html) {
                if (document.getElementById('pendingBadge'))
                    document.getElementById('pendingBadge').innerText = data.count;
                if (document.getElementById('principalTableBody'))
                    document.getElementById('principalTableBody').innerHTML = data.students_html;
                let bulkRow = document.getElementById('bulkActionRow');
                if (bulkRow) {
                    bulkRow.style.display = (data.count >= 2) ? 'table-row' : 'none';
                }
                currentMaxId = data.max_id;
                currentCount = data.count;
            }
        })
        .catch(() => {});
}
setInterval(() => {
    if (!document.hidden) checkUpdates();
}, 8000);
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) checkUpdates();
});

document.querySelectorAll('form, select, textarea').forEach(el => {
    el.addEventListener('focusin', () => { pollPaused = true; });
    el.addEventListener('focusout', () => { setTimeout(() => { pollPaused = false; }, 3000); });
});

setInterval(() => {
    fetch('?ajax_action=keep_alive').catch(() => {});
}, 60000);
</script>
<script src="assets/js/epass-ui.js"></script>
</body>
</html>
