<?php
session_start();
require_once "config/db.php";

if (empty($_SESSION['faculty_id']) && empty($_SESSION['principal_id']) && empty($_SESSION['head_warden_id'])) {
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

// ── Detect logged-in role & set defaults ─────────────────────────────────────
$role_dept       = '';   // Default department for HOD/Advisor (empty = all dept)
$role_label      = '';   // Display label for the badge
$is_dept_locked  = false; // HOD/Advisor â†’ true; Principal/Warden/Gate â†’ false

// Check HOD session
if (isset($_SESSION['hod_id'])) {
    $fstmt = $conn->prepare("SELECT f_dept FROM erp_faculty WHERE f_id = ?");
    $fstmt->execute([$_SESSION['hod_id']]);
    $faculty = $fstmt->fetch(PDO::FETCH_ASSOC);
    if ($faculty) {
        $role_dept      = $faculty['f_dept'] ?? '';
        $role_label     = 'HOD';
        $is_dept_locked = true;
    }
}
// Check Advisor session
elseif (isset($_SESSION['advisor_id'])) {
    $fstmt = $conn->prepare("SELECT f_dept, f_designation FROM erp_faculty WHERE f_id = ?");
    $fstmt->execute([$_SESSION['advisor_id']]);
    $faculty = $fstmt->fetch(PDO::FETCH_ASSOC);
    if ($faculty) {
        $role_dept      = $faculty['f_dept'] ?? '';
        $role_label     = $faculty['f_designation'] ?? 'Advisor';
        $is_dept_locked = true;
    }
}
// Check Gate Staff / Faculty session
elseif (isset($_SESSION['faculty_id'])) {
    $fstmt = $conn->prepare("SELECT f_dept, f_designation FROM erp_faculty WHERE f_id = ?");
    $fstmt->execute([$_SESSION['faculty_id']]);
    $faculty = $fstmt->fetch(PDO::FETCH_ASSOC);
    if ($faculty) {
        $role_dept      = $faculty['f_dept'] ?? '';
        $role_label     = 'Gate Staff (' . ($faculty['f_designation'] ?? 'Staff') . ')';
    } else {
        $role_label     = 'Gate Staff';
    }
}
// Deputy Warden
elseif (isset($_SESSION['head_warden_id'])) {
    $role_label  = 'Deputy Warden';
}
// Principal
elseif (isset($_SESSION['principal_id'])) {
    $role_label  = 'Principal';
}
// RT (Hostel)
elseif (isset($_SESSION['warden_id'])) {
    $role_label  = 'RT';
}
else {
    $role_label = 'Gate Staff';
}

// ── Filter: dept defaults to role_dept ONLY for HOD/Advisor ──────────────────
// Principal/Warden start with all departments (role_dept=''), but can still
// change via URL param.
if (!isset($_GET['dept']) && $is_dept_locked && $role_dept !== '') {
    $filter_dept = trim(strtoupper($role_dept));
} else {
    $filter_dept = trim(strtoupper($_GET['dept'] ?? ''));
}

// Normalize edge cases
if ($filter_dept === 'AIDS') $filter_dept = 'AI&DS';
if ($filter_dept === 'H&S' || $filter_dept === 'H AND S') $filter_dept = 'H&S';
if ($role_dept !== '') {
    $role_dept = trim(strtoupper($role_dept));
    if ($role_dept === 'AIDS') $role_dept = 'AI&DS';
    if ($role_dept === 'H AND S') $role_dept = 'H&S';
}

$from_date       = $_GET['from_date']     ?? date('Y-m-d');
$to_date         = $_GET['to_date']       ?? date('Y-m-d');
$report_type     = $_GET['type']          ?? 'Gate';
$downloader_name = $_GET['name']          ?? $role_label;
$report_title    = strtoupper(str_replace('_', ' ', $report_type)) . " REPORT";
$filter_year     = $_GET['year'] ?? '';
$filter_status   = $_GET['status'] ?? 'all'; // default to all records
$filter_stu_type = $_GET['student_type'] ?? 'all'; // all | dayscholar | hosteller
if (!in_array($filter_stu_type, ['all', 'dayscholar', 'hosteller'], true)) {
    $filter_stu_type = 'all';
}

/* ──────────────────────────────────────────────────────────
 * AJAX POLLING ENDPOINT — returns JSON summary for live update
 * Called every 3 s by JS to check if new records arrived
 * ────────────────────────────────────────────────────────── */
if (isset($_GET['ajax_poll'])) {
    header('Content-Type: application/json');
    $f_s  = $from_date . ' 00:00:00';
    $t_e  = $to_date   . ' 23:59:59';
    $pq   = "SELECT COUNT(*) as total,
                    SUM(CASE WHEN final_verified_status > 0 THEN 1 ELSE 0 END) as verified,
                    SUM(CASE WHEN final_verified_status = 0 AND principal_status = 1 THEN 1 ELSE 0 END) as pending,
                    MAX(id) as max_id,
                    MD5(GROUP_CONCAT(CONCAT(id, ':', final_verified_status) ORDER BY id ASC)) as status_hash
             FROM " . epassUnionSubquery() . " AS r
             WHERE ((out_going_time >= ? AND out_going_time <= ?) OR (applied_at >= ? AND applied_at <= ?))";
    $pp = [$f_s, $t_e, $f_s, $t_e];
    if ($filter_dept === 'H&S') {
        $pq .= " AND current_year = 1 AND (LOWER(TRIM(course)) LIKE 'b.e%' OR LOWER(TRIM(course)) LIKE 'b.tech%')";
    } elseif ($filter_dept) {
        $pq .= " AND (department = ? OR department LIKE ?) AND (current_year != 1 OR (LOWER(TRIM(course)) NOT LIKE 'b.e%' AND LOWER(TRIM(course)) NOT LIKE 'b.tech%'))";
        $pp[] = $filter_dept;
        $pp[] = "%" . str_replace('&', '%', $filter_dept) . "%";
    }

    // Student Type Filter for AJAX Poll
    if ($filter_stu_type === 'hosteller') {
        $pq .= " AND LOWER(TRIM(stu_hostel)) = 'yes'";
    } elseif ($filter_stu_type === 'dayscholar') {
        $pq .= " AND LOWER(TRIM(stu_hostel)) != 'yes'";
    }

    // Status Filter for AJAX Poll
    if ($filter_status === 'approved') {
        $pq .= " AND principal_status = 1 AND cancel_status = 0";
    } elseif ($filter_status === 'pending') {
        $pq .= " AND principal_status = 0 AND cancel_status = 0 AND warden_status >= 0 AND advisor_status >= 0 AND hod_status >= 0";
    } elseif ($filter_status === 'rejected') {
        $pq .= " AND (warden_status = -1 OR advisor_status = -1 OR hod_status = -1 OR principal_status = -1)";
    } elseif ($filter_status === 'cancelled') {
        $pq .= " AND cancel_status = 1";
    }
    try {
        $ps = $conn->prepare($pq);
        $ps->execute($pp);
        echo json_encode($ps->fetch(PDO::FETCH_ASSOC));
    } catch (Exception $e) { echo json_encode(['error' => $e->getMessage()]); }
    exit;
}

// ── Build main query (FIFO — oldest applied first) ────────────────────────────
$f_start = $from_date . ' 00:00:00';
$t_end   = $to_date   . ' 23:59:59';

$unionSql = epassUnionSubquery();
$query  = "SELECT * FROM $unionSql AS r
           WHERE ( (out_going_time >= ? AND out_going_time <= ?)
                OR (applied_at    >= ? AND applied_at    <= ?) )";
$params = [$f_start, $t_end, $f_start, $t_end];

if ($filter_dept === "H&S") {
    $query .= " AND current_year = 1 AND (LOWER(TRIM(course)) LIKE 'b.e%' OR LOWER(TRIM(course)) LIKE 'b.tech%')";
} elseif ($filter_dept) {
    $query .= " AND (department = ? OR department LIKE ?) AND (current_year != 1 OR (LOWER(TRIM(course)) NOT LIKE 'b.e%' AND LOWER(TRIM(course)) NOT LIKE 'b.tech%'))";
    $params[] = $filter_dept;
    $params[] = "%" . str_replace('&', '%', $filter_dept) . "%";
}
if ($filter_year) {
    $query .= " AND current_year = ?";
    $params[] = $filter_year;
}
if ($filter_stu_type === 'hosteller') {
    $query .= " AND LOWER(TRIM(stu_hostel)) = 'yes'";
} elseif ($filter_stu_type === 'dayscholar') {
    $query .= " AND LOWER(TRIM(stu_hostel)) != 'yes'";
}

// Status Filter for Main Query
if ($filter_status === 'approved') {
    $query .= " AND principal_status = 1 AND cancel_status = 0";
} elseif ($filter_status === 'pending') {
    $query .= " AND principal_status = 0 AND cancel_status = 0 AND warden_status >= 0 AND advisor_status >= 0 AND hod_status >= 0";
} elseif ($filter_status === 'rejected') {
    $query .= " AND (warden_status = -1 OR advisor_status = -1 OR hod_status = -1 OR principal_status = -1)";
} elseif ($filter_status === 'cancelled') {
    $query .= " AND cancel_status = 1";
}

// FIFO: oldest applied_at first (First In, First Out)
$query .= " ORDER BY applied_at ASC, id ASC";

try {
    $stmt = $conn->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $records = [];
    $db_error = $e->getMessage();
}

// Department option map
$dept_options = [
    'UG Programs' => [
        'H&S'   => '1st Year (H&S)',
        'AI&DS' => 'AI&DS',
        'CSE'   => 'CSE',
        'EEE'   => 'EEE',
        'ECE'   => 'ECE',
        'MECH'  => 'MECH',
        'CIVIL' => 'CIVIL',
    ],
    'PG Programs' => [
        'MBA'   => 'MBA',
        'M.E. Computer Engineering' => 'M.E. Computer Engineering',
        'M.E. Applied Electronic Engineering' => 'M.E. Applied Electronic Engineering',
        'M.E. Power System and Engineering' => 'M.E. Power System and Engineering',
    ],
];

function getStatusBadge($status, $specific_date = null) {
    $dot = static function (string $color): string {
        return '<span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:' . $color . ';vertical-align:middle;margin-right:5px;"></span>';
    };
    if ($status == 1) {
        $text = $dot('#2e7d32') . 'Approved';
        if ($specific_date && $specific_date !== '0000-00-00 00:00:00') {
            $text .= "<br><span style='font-size: 10px; font-weight: normal; color: #666;'>" . safe_date('d/m H:i', $specific_date) . "</span>";
        }
        return '<span style="color: #2e7d32; font-weight: 700; white-space: nowrap;">' . $text . '</span>';
    }
    if ($status == -1 || $status == 2) {
        $text = $dot('#c62828') . 'Rejected';
        if ($specific_date && $specific_date !== '0000-00-00 00:00:00') {
            $text .= "<br><span style='font-size: 10px; font-weight: normal; color: #666;'>" . safe_date('d/m H:i', $specific_date) . "</span>";
        }
        return '<span style="color: #c62828; font-weight: 700; white-space: nowrap;">' . $text . '</span>';
    }
    return '<span style="color: #d97706; font-weight: 700; white-space: nowrap;">' . $dot('#d97706') . 'Pending</span>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($report_title); ?> — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <style>
        .rep-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .rep-main { flex: 1; }
        .rep-toolbar {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }
        .rep-filters {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
            flex: 1;
        }
        .rep-filter-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 150px;
        }
        .rep-filter-group label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .rep-summary {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }
        .rep-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--border);
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .rep-chip-count { font-size: 15px; font-weight: 700; color: var(--text-heading); }
        .report-paper {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 28px;
            box-shadow: var(--shadow-sm);
        }
        .report-header {
            text-align: center;
            border-bottom: 2px solid var(--primary);
            padding-bottom: 16px;
            margin-bottom: 18px;
        }
        .report-header img { width: 58px; height: auto; object-fit: contain; margin-bottom: 6px; }
        .report-header h1 { margin: 0 0 4px; font-size: 22px; color: var(--text-heading); }
        .report-header p { margin: 2px 0; font-size: 13px; color: var(--text-secondary); font-weight: 600; }
        .report-meta {
            display: flex;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            font-size: 13px;
            color: var(--text-secondary);
            margin-bottom: 18px;
        }
        .sign-container {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
            margin-top: 42px;
        }
        .pdf-mode {
            box-sizing: border-box !important;
            width: 1050px !important;
            max-width: 1050px !important;
            margin: 0 !important;
            padding: 16px 20px 20px !important;
            border: 0 !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            background: #ffffff !important;
        }
        .pdf-mode .report-header {
            padding-bottom: 12px !important;
            margin-bottom: 12px !important;
        }
        .pdf-mode .report-meta {
            margin-bottom: 12px !important;
        }
        .pdf-mode .epass-table-wrap { overflow: visible !important; }
        .pdf-mode .epass-table {
            width: 100% !important;
            table-layout: auto !important;
        }
        .pdf-mode .epass-table th,
        .pdf-mode .epass-table td {
            padding: 7px 6px !important;
            font-size: 11px !important;
            white-space: normal !important;
            word-break: break-word !important;
        }
        .pdf-mode .sign-container {
            grid-template-columns: repeat(3, 1fr) !important;
            gap: 20px !important;
            margin-top: 24px !important;
            page-break-inside: avoid !important;
        }
        .pdf-mode .sign-container > div > div:first-child {
            margin-bottom: 24px !important;
        }
        @media (max-width: 768px) {
            .rep-filter-group { width: 100%; min-width: 0; }
            .report-paper { padding: 16px; }
            .sign-container { grid-template-columns: 1fr; gap: 28px; }
        }
        @media print {
            .epass-navbar, .rep-toolbar, .rep-summary, .epass-footer, .no-print { display: none !important; }
            .report-paper { border: 0; box-shadow: none; padding: 0; }
        }
    </style>
</head>
<body>
<div class="rep-shell">
    <?php
        $origin_type = $_GET['type'] ?? '';
        if ($origin_type === 'principal')      $back_url = 'principal_epass.php';
        elseif ($origin_type === 'warden')     $back_url = 'warden_epass.php';
        elseif ($origin_type === 'hod')        $back_url = 'hod_epass.php';
        elseif ($origin_type === 'advisor')    $back_url = 'advisor_epass.php';
        elseif ($origin_type === 'gate')       $back_url = 'gate_verification.php';
        else {
            if (isset($_SESSION['principal_id']))    $back_url = 'principal_epass.php';
            elseif (isset($_SESSION['warden_id']))   $back_url = 'warden_epass.php';
            elseif (isset($_SESSION['hod_id']))      $back_url = 'hod_epass.php';
            elseif (isset($_SESSION['advisor_id']))  $back_url = 'advisor_epass.php';
            else                                     $back_url = 'gate_verification.php';
        }
    ?>
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="<?php echo htmlspecialchars($back_url); ?>" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-primary">
                    <?php echo htmlspecialchars($role_label); ?>
                    <?php if ($role_dept): ?>
                        &middot; <?php
                            $short = $role_dept;
                            foreach ($dept_options as $grp => $opts) {
                                if (isset($opts[$role_dept])) { $short = $opts[$role_dept]; break; }
                            }
                            echo htmlspecialchars($short);
                        ?>
                    <?php endif; ?>
                </span>
                <a href="<?php echo htmlspecialchars($back_url); ?>" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="corner-down-left"></i> Back
                </a>
            </div>
        </div>
    </header>

    <main class="rep-main epass-container">
        <div class="epass-page-header no-print">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="chart-column"></i></div>
                <div>
                    <h1 class="epass-page-title">E-Pass Reports</h1>
                    <p class="epass-page-subtitle">Filter, track, and export consolidated e-pass records</p>
                </div>
            </div>
            <div class="epass-nav-actions">
                <button type="button" onclick="window.print()" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="printer"></i> Print
                </button>
                <button type="button" onclick="generatePDF()" class="epass-btn epass-btn-primary epass-btn-sm epass-btn-download">
                    <i data-lucide="file-down"></i> Download PDF
                </button>
            </div>
        </div>

        <section class="epass-card rep-toolbar no-print">
            <form id="filterForm" method="GET" class="rep-filters">
                <div class="rep-filter-group">
                    <label>From Date</label>
                    <input type="date" class="epass-input" name="from_date" value="<?php echo htmlspecialchars($from_date); ?>" onchange="this.form.submit()">
                </div>
                <div class="rep-filter-group">
                    <label>To Date</label>
                    <input type="date" class="epass-input" name="to_date" value="<?php echo htmlspecialchars($to_date); ?>" onchange="this.form.submit()">
                </div>
                <div class="rep-filter-group" style="min-width:190px;">
                    <label>Department</label>
                    <select name="dept" class="epass-select" onchange="this.form.submit()">
                        <option value="">All Departments</option>
                        <?php foreach ($dept_options as $group_label => $options): ?>
                            <optgroup label="<?php echo htmlspecialchars($group_label); ?>">
                                <?php foreach ($options as $val => $lbl): ?>
                                    <option value="<?php echo htmlspecialchars($val); ?>" <?php echo ($filter_dept === $val) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($lbl); ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="rep-filter-group">
                    <label>Year</label>
                    <select name="year" class="epass-select" onchange="this.form.submit()">
                        <option value="">All Years</option>
                        <option value="1" <?php echo $filter_year=="1" ? 'selected' : ''; ?>>1st Year</option>
                        <option value="2" <?php echo $filter_year=="2" ? 'selected' : ''; ?>>2nd Year</option>
                        <option value="3" <?php echo $filter_year=="3" ? 'selected' : ''; ?>>3rd Year</option>
                        <option value="4" <?php echo $filter_year=="4" ? 'selected' : ''; ?>>4th Year</option>
                    </select>
                </div>
                <div class="rep-filter-group">
                    <label>Student Type</label>
                    <select name="student_type" class="epass-select" onchange="this.form.submit()">
                        <option value="all" <?php echo $filter_stu_type === 'all' ? 'selected' : ''; ?>>All Students</option>
                        <option value="dayscholar" <?php echo $filter_stu_type === 'dayscholar' ? 'selected' : ''; ?>>Day Scholar</option>
                        <option value="hosteller" <?php echo $filter_stu_type === 'hosteller' ? 'selected' : ''; ?>>Hosteller</option>
                    </select>
                </div>
                <div class="rep-filter-group">
                    <label>Status</label>
                    <select name="status" class="epass-select" onchange="this.form.submit()">
                        <option value="all" <?php echo $filter_status == 'all' ? 'selected' : ''; ?>>All Records</option>
                        <option value="approved" <?php echo $filter_status == 'approved' ? 'selected' : ''; ?>>Approved (Active)</option>
                        <option value="pending" <?php echo $filter_status == 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="rejected" <?php echo $filter_status == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        <option value="cancelled" <?php echo $filter_status == 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                    </select>
                </div>
                <input type="hidden" name="type" value="<?php echo htmlspecialchars($report_type); ?>">
                <input type="hidden" name="name" value="<?php echo htmlspecialchars($downloader_name); ?>">
            </form>
        </section>

        <?php
            $total   = count($records);
            $max_id  = 0;
            $status_hash = '';
            if (!empty($records)) {
                $max_id = max(array_column($records, 'id'));
                $hash_parts = [];
                foreach($records as $r) {
                    $hash_parts[] = $r['id'] . ':' . ($r['final_verified_status'] ?? 0);
                }
                $status_hash = md5(implode(',', $hash_parts));
            }
            $verified = array_filter($records, fn($r) => ($r['final_verified_status'] ?? 0) > 0);
            $pending  = array_filter($records, fn($r) => ($r['final_verified_status'] ?? 0) == 0 && ($r['principal_status'] ?? 0) == 1);
        ?>
        <div class="rep-summary no-print">
            <div class="rep-chip"><span class="rep-chip-count" id="cnt-total"><?php echo $total; ?></span> Total Records</div>
            <div class="rep-chip"><span class="rep-chip-count" style="color:var(--success)" id="cnt-verified"><?php echo count($verified); ?></span> Gate Verified</div>
            <div class="rep-chip"><span class="rep-chip-count" style="color:var(--warning)" id="cnt-pending"><?php echo count($pending); ?></span> Approved / Not Exited</div>
            <div id="poll-badge" style="margin-left:auto;font-size:12px;font-weight:600;color:var(--text-secondary);display:flex;align-items:center;gap:6px;">
                <span id="poll-dot" style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--success);"></span>
                <span id="poll-label">Live · checking…</span>
            </div>
        </div>

        <div class="report-paper" id="reportContent">
            <div class="report-header">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass">
                <h1><?php echo htmlspecialchars($report_title); ?></h1>
                <p>Digital E-Pass Tracking System &middot;
                    <?php if ($filter_dept): ?>
                        <?php
                            $short = $filter_dept;
                            foreach ($dept_options as $grp => $opts) {
                                if (isset($opts[$filter_dept])) { $short = $opts[$filter_dept]; break; }
                            }
                            echo htmlspecialchars($short);
                        ?> Department &middot;
                    <?php endif; ?>
                    <?php if ($filter_year): ?> Year <?php echo htmlspecialchars($filter_year); ?> &middot; <?php endif; ?>
                    <?php
                        echo match($filter_stu_type) {
                            'hosteller'  => 'Hosteller &middot; ',
                            'dayscholar' => 'Day Scholar &middot; ',
                            default      => ''
                        };
                    ?>
                    Consolidated Report
                </p>
                <p>GRACE COLLEGE OF ENGINEERING, TUTICORIN</p>
            </div>

            <div class="report-meta">
                <div>
                    Period: <strong><?php echo safe_date('d M Y', $from_date); ?></strong> to <strong><?php echo safe_date('d M Y', $to_date); ?></strong><br>
                    Generated by: <strong><?php echo htmlspecialchars($downloader_name ?: $report_type); ?></strong>
                </div>
                <div style="text-align:right;">
                    Print Date: <strong><?php echo date('d M Y, h:i A'); ?></strong><br>
                    Status: <strong><?php
                        echo match($filter_status) {
                            'approved' => 'Approved Records',
                            'pending'  => 'Pending Requests',
                            'rejected' => 'Rejected Requests',
                            'cancelled'=> 'Cancelled Requests',
                            default    => 'All Filtered Records'
                        };
                    ?></strong>
                </div>
            </div>

            <?php if (isset($db_error)): ?>
                <div style="background:var(--warning-bg);border:1px solid rgba(180,83,9,0.25);color:var(--warning);padding:14px;border-radius:10px;margin-bottom:18px;">
                    Database Error: <?php echo htmlspecialchars($db_error); ?>
                </div>
            <?php endif; ?>

            <div class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th style="width:42px;">S.No</th>
                            <th>Name / Reg.No</th>
                            <th>Dept &amp; Yr</th>
                            <th>Purpose</th>
                            <th>Out Time</th>
                            <?php $show_rt_col = ($filter_stu_type !== 'dayscholar'); ?>
                            <?php if ($show_rt_col): ?><th>RT</th><?php endif; ?>
                            <th>Advisor</th>
                            <th>HOD</th>
                            <th><?php echo $filter_stu_type === 'dayscholar' ? 'Principal' : 'Final Approval'; ?></th>
                            <th>Gate Exit</th>
                            <?php if ($show_rt_col): ?><th>Arrival Time</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$records): ?>
                            <tr><td colspan="<?php echo $show_rt_col ? 11 : 9; ?>" style="text-align:center;padding:42px;color:var(--text-muted);font-weight:600;">No records found for the selected period.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($records as $idx => $row): ?>
                        <tr>
                            <td data-label="S.No"><?php echo $idx + 1; ?></td>
                            <td data-label="Name / Reg">
                                <?php
                                    $is_h_row = (strtolower(trim((string)($row['stu_hostel'] ?? ''))) === 'yes');
                                    $is_m_row = (strtolower(trim((string)($row['stu_gender'] ?? ''))) === 'male');
                                ?>
                                <div style="font-weight:700;color:var(--text-heading);"><?php echo strtoupper(htmlspecialchars($row['student_name'])); ?></div>
                                <div style="font-size:12px;color:var(--text-secondary);">
                                    <?php echo htmlspecialchars($row['reg_no']); ?>
                                    &middot; <span style="font-weight:600;color:<?php echo $is_h_row ? 'var(--primary)' : 'var(--text-secondary)'; ?>;"><?php echo $is_h_row ? 'Hosteller' : 'Day Scholar'; ?></span>
                                    <?php if ($is_h_row && !empty($row['room_no'])): ?>
                                        &middot; Room: <?php echo htmlspecialchars($row['room_no']); ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td data-label="Dept / Yr">
                                <?php
                                    $disp_dept = $row['department'];
                                    $c_course = strtolower(trim($row['course'] ?? ''));
                                    if($row['current_year'] == 1 && (strpos($c_course, 'b.e') === 0 || strpos($c_course, 'b.tech') === 0)) {
                                        $disp_dept = 'H&S';
                                    }
                                    echo htmlspecialchars($disp_dept);
                                ?><br><?php echo htmlspecialchars($row['current_year']); ?> Yr
                            </td>
                            <td data-label="Purpose"><div style="font-weight:600;"><?php echo htmlspecialchars($row['purpose']); ?></div></td>
                            <td data-label="Out Time">
                                <?php
                                    if ($row['out_date']) {
                                        echo safe_date('d/m', $row['out_date']) . "<br>" . safe_date('h:i A', $row['out_time']);
                                    } else {
                                        echo "N/A";
                                    }
                                ?>
                            </td>
                            <?php if ($show_rt_col): ?>
                            <td data-label="RT">
                                <?php
                                    if ($is_h_row) {
                                        $war_direct = ($row['hod_status'] == 1 && (empty($row['warden_action_date']) || $row['warden_action_date'] == '0000-00-00 00:00:00'));
                                        $rt_role_lbl = $is_m_row ? 'Boys RT' : 'Girls RT';
                                        echo getStatusBadge($row['warden_status'], $row['warden_action_date']);
                                        if ($war_direct) {
                                            echo "<br><span style='color:var(--primary);font-size:10px;font-weight:700;'>(Approved by HOD)</span>";
                                        } else {
                                            echo "<br><span style='color:var(--text-secondary);font-size:10px;font-weight:600;'>($rt_role_lbl)</span>";
                                        }
                                    } else {
                                        echo '<span style="color:var(--text-muted);">N/A</span>';
                                    }
                                ?>
                            </td>
                            <?php endif; ?>
                            <td data-label="Advisor">
                                <?php
                                    $adv_direct = ($row['hod_status'] == 1 && (empty($row['advisor_action_date']) || $row['advisor_action_date'] == '0000-00-00 00:00:00'));
                                    echo getStatusBadge($row['advisor_status'], $row['advisor_action_date']);
                                    if ($adv_direct) {
                                        echo "<br><span style='color:var(--primary);font-size:10px;font-weight:700;'>(Approved by HOD)</span>";
                                    } else {
                                        echo "<br><span style='color:var(--text-secondary);font-size:10px;font-weight:600;'>(Class Advisor)</span>";
                                    }
                                ?>
                            </td>
                            <td data-label="HOD">
                                <?php
                                    echo getStatusBadge($row['hod_status'], $row['hod_action_date']);
                                    echo "<br><span style='color:var(--text-secondary);font-size:10px;font-weight:600;'>(HOD)</span>";
                                ?>
                            </td>
                            <td data-label="<?php echo $filter_stu_type === 'dayscholar' ? 'Principal' : 'Final Approval'; ?>">
                                <?php
                                    $final_role = ($is_h_row && $is_m_row) ? 'Deputy Warden' : 'Principal';
                                    echo getStatusBadge($row['principal_status'], $row['principal_action_date']);
                                    echo '<br><span style="color:var(--text-secondary);font-size:10px;font-weight:600;">(' . $final_role . ')</span>';
                                    if ($row['cancel_status'] == 1) {
                                        echo '<br><span style="color:var(--text-muted);font-size:10px;font-weight:700;">(CANCELLED)</span>';
                                    }
                                ?>
                            </td>
                            <td data-label="Gate Exit">
                                <?php
                                    if ($row['cancel_status'] == 1) {
                                        echo '<span class="epass-badge epass-badge-waiting">Cancelled</span>';
                                        if (!empty($row['cancel_reason'])) {
                                            echo '<br><span style="font-size:11px;color:var(--text-muted);">' . htmlspecialchars($row['cancel_reason']) . '</span>';
                                        }
                                    } else {
                                        $fvs = $row['final_verified_status'] ?? 0;
                                        if ($fvs > 0) {
                                            echo '<span class="epass-badge epass-badge-success"><i data-lucide="badge-check"></i> Verified</span>';
                                            echo '<br><span style="font-size:11px;color:var(--text-secondary);">' . safe_date('h:i A', $row['out_going_time']) . '</span>';
                                            if ($fvs == 1) echo ' <span style="font-size:10px;color:var(--primary);">(Camera)</span>';
                                            if ($fvs == 2) echo ' <span style="font-size:10px;color:var(--primary);">(Manual)</span>';
                                            if ($fvs == 3) echo ' <span style="font-size:10px;color:var(--primary);">(QR Code)</span>';
                                            if ($fvs == 4) echo ' <span style="font-size:10px;color:var(--primary);">(Offline)</span>';
                                        } else {
                                            $any_rej = ($row['warden_status'] == -1 || $row['advisor_status'] == -1 || $row['hod_status'] == -1 || $row['principal_status'] == -1);
                                            if ($any_rej) {
                                                echo '<span class="epass-badge epass-badge-danger">Rejected</span>';
                                                if (!empty($row['rejected_reason'])) {
                                                    echo '<br><span style="font-size:11px;color:var(--danger);">' . htmlspecialchars($row['rejected_reason']) . '</span>';
                                                }
                                            } else {
                                                echo '<span class="epass-badge epass-badge-warning">Not Verified</span>';
                                            }
                                        }
                                    }
                                ?>
                            </td>
                            <?php if ($show_rt_col): ?>
                            <td data-label="Arrival Time">
                                <?php
                                    if (!$is_h_row) {
                                        echo '<span style="color:var(--text-muted);">N/A</span>';
                                    } else {
                                        $prom_ts = (!empty($row['return_date']) && !empty($row['return_time'])) ? strtotime($row['return_date'] . ' ' . $row['return_time']) : 0;
                                        $grace_ts = $prom_ts ? ($prom_ts + 3600) : 0;
                                        if ((int)($row['return_status'] ?? 0) === 1 && !empty($row['return_actual_time'])) {
                                            $act_ts = strtotime($row['return_actual_time']);
                                            $is_late_ret = ($grace_ts > 0 && $act_ts > $grace_ts);
                                            echo '<div style="font-weight:700;color:var(--text-heading);">' . safe_date('d/m', $row['return_actual_time']) . '<br>' . safe_date('h:i A', $row['return_actual_time']) . '</div>';
                                            echo $is_late_ret
                                                ? '<span class="epass-badge epass-badge-danger" style="margin-top:3px;">Late</span>'
                                                : '<span class="epass-badge epass-badge-success" style="margin-top:3px;">On Time</span>';
                                        } else {
                                            if ((int)($row['final_verified_status'] ?? 0) > 0 && $grace_ts > 0 && time() > $grace_ts) {
                                                echo '<span class="epass-badge epass-badge-danger">Overdue (Late)</span>';
                                            } else {
                                                echo '<span class="epass-badge epass-badge-warning">Pending</span>';
                                            }
                                            if ($prom_ts) {
                                                echo '<br><small style="color:var(--text-secondary);">Exp: ' . safe_date('d/m', $row['return_date']) . ' ' . safe_date('h:i A', $row['return_time']) . '</small>';
                                            }
                                        }
                                        $durBadge = epassRenderDurationBadge($row['out_date'] ?? '', $row['out_time'] ?? '', $row['return_date'] ?? '', $row['return_time'] ?? '');
                                        if ($durBadge !== '') {
                                            echo '<br>' . $durBadge;
                                        }
                                    }
                                ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="sign-container">
                <div style="text-align:center;">
                    <div style="margin-bottom:40px;">_______________________</div>
                    <div style="font-weight:700;font-size:12.5px;">Office Seal</div>
                </div>
                <div style="text-align:center;">
                    <div style="margin-bottom:40px;">_______________________</div>
                    <div style="font-weight:700;font-size:12.5px;">Security Head</div>
                </div>
                <div style="text-align:center;">
                    <div style="margin-bottom:40px;">_______________________</div>
                    <div style="font-weight:700;font-size:12.5px;">Principal Signature</div>
                </div>
            </div>
        </div>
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
(function() {
    const POLL_MS  = 8000;
    let   knownMaxId = <?php echo (int)$max_id; ?>;
    let   knownHash  = '<?php echo $status_hash; ?>';
    let   pollFail   = 0;
    const pollUrl = new URL(window.location.href);
    pollUrl.searchParams.set('ajax_poll', '1');

    function updateDot(color, label) {
        const dot = document.getElementById('poll-dot');
        const lbl = document.getElementById('poll-label');
        if (dot) dot.style.background = color;
        if (lbl) lbl.textContent = label;
    }

    function doPoll() {
        fetch(pollUrl.toString())
            .then(r => r.json())
            .then(data => {
                pollFail = 0;
                updateDot('var(--success)', 'Live · updated ' + new Date().toLocaleTimeString('en-IN', {hour:'2-digit', minute:'2-digit', second:'2-digit'}));
                if (data.status_hash && data.status_hash !== knownHash) { location.reload(); return; }
                if (data.max_id && parseInt(data.max_id) > knownMaxId) { location.reload(); return; }
                const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v ?? '—'; };
                setTxt('cnt-total',    data.total);
                setTxt('cnt-verified', data.verified);
                setTxt('cnt-pending',  data.pending);
            })
            .catch(() => {
                pollFail++;
                if (pollFail >= 3) updateDot('var(--danger)', 'Offline');
                else               updateDot('var(--warning)', 'Retrying…');
            });
    }
    setInterval(() => { if (!document.hidden) doPoll(); }, POLL_MS);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) doPoll(); });
})();

function generatePDF() {
    const source = document.getElementById('reportContent');
    const clone = source.cloneNode(true);
    clone.classList.add('pdf-mode');

    const options = {
        margin: [0.25, 0.25, 0.25, 0.25],
        filename: '<?php echo addslashes($report_title); ?>_<?php echo date("Ymd_His"); ?>.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, scrollX: 0, scrollY: 0 },
        jsPDF: { unit: 'in', format: 'a4', orientation: 'landscape' }
    };
    html2pdf().set(options).from(clone).save();
}
</script>
<script src="assets/js/epass-ui.js"></script>
</body>
</html>
