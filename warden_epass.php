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
    if ($_GET['ajax_action'] === 'check_updates' && isset($_SESSION['warden_id'])) {
        try {
            $warden_id = $_SESSION['warden_id'];
            $gender = epassGetRtGender((string)$warden_id);

            if ($gender !== null) {
                $f_dept = $_GET['dept'] ?? "";
                $f_year = $_GET['year'] ?? "";
                
                // Get requests with filters
                $sql = "SELECT * FROM epass_hostel_requests WHERE stu_hostel = 'Yes' AND stu_gender = ? AND warden_status = 0 AND hod_status = 0 AND cancel_status = 0";
                $params = [$gender];
                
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
                $requests = $q->fetchAll(PDO::FETCH_ASSOC);

                ob_start();
                if (!$requests)
                    echo "<tr><td colspan='7' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending approvals found.</td></tr>";
                foreach ($requests as $row) {
                    $initials = strtoupper(substr(trim($row['student_name']), 0, 2));
                ?>
                    <tr onclick="selectWardenRow(this)">
                        <td data-label="Student">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                <div>
                                    <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($row['student_name']); ?></div>
                                    <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($row['reg_no']); ?><?php if (!empty($row['room_no'])): ?> &middot; Room: <?php echo htmlspecialchars($row['room_no']); ?><?php endif; ?></div>
                                    <?php if (!empty($row['address'])): ?><div style="font-size:11.5px;color:var(--text-muted);"><?php echo htmlspecialchars($row['address']); ?></div><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td data-label="Reg No"><?php echo htmlspecialchars($row['reg_no']); ?></td>
                        <td data-label="Dept / Year"><?php echo htmlspecialchars($row['department'] . " - Yr " . $row['current_year']); ?></td>
                        <td data-label="Purpose">
                            <?php
                            if (strpos($row['purpose'], '[EMERGENCY]') !== false) {
                                echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($row['purpose']) . '</span>';
                            } else {
                                echo htmlspecialchars($row['purpose']);
                            }
                            ?>
                        </td>
                        <td data-label="Out Time"><?php echo htmlspecialchars($row['out_date']) . " · " . safe_date('h:i A', $row['out_time']); ?></td>
                        <td data-label="Parent Contact">
                            <div class="warden-contacts">
                                <?php if (!empty($row['student_father_no']) && $row['student_father_no'] != 'Number Not Updated') { ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($row['student_father_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">F: N/A</span>
                                <?php } ?>
                                <?php if (!empty($row['mother_no']) && $row['mother_no'] != 'Number Not Updated') { ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($row['mother_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">M: N/A</span>
                                <?php } ?>
                                <?php if (!empty($row['changed_number'])) { ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($row['changed_number']); ?></a>
                                <?php } ?>
                            </div>
                        </td>
                        <td data-label="Action">
                            <div class="warden-actions">
                                <button type="button" onclick="event.stopPropagation(); openApproveModal(<?php echo $row['id']; ?>)" class="epass-btn epass-btn-primary epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                <button type="button" onclick="event.stopPropagation(); openRejectModal(<?php echo $row['id']; ?>)" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                            </div>
                        </td>
                    </tr>
                <?php }
                $requests_html = ob_get_clean();

                $max_id = 0;
                foreach($requests as $r) if($r['id'] > $max_id) $max_id = $r['id'];
                $count = count($requests);

                echo json_encode([
                    'max_id' => (int) $max_id,
                    'count' => (int) $count,
                    'requests_html' => $requests_html
                ]);
            }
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
    header("Location: warden_epass.php");
    exit();
}

/* ================= LOGIN ================= */
if (!isset($_SESSION['warden_id'])) {
    header("Location: index.php");
    exit;
}

/* ================= DASHBOARD ================= */

$warden_id = $_SESSION['warden_id'];
$gender = epassGetRtGender((string)$warden_id);
if ($gender === null) {
    unset($_SESSION['warden_id']);
    header("Location: index.php");
    exit;
}

$stmt = $conn->prepare("SELECT * FROM erp_faculty WHERE f_id=?");
$stmt->execute([$warden_id]);
$warden = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$warden) {
    session_destroy();
    die("Invalid RT");
}

$warden_name = $warden['f_fname'] . " " . $warden['f_lname'];
$warden_role = ($gender === "Male") ? "Boys RT" : "Girls RT";

/* ================= ACTION ================= */

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    $current_time = date("Y-m-d H:i:s");

    /* Approve */
    if (isset($_POST['approve_id'])) {
        $conn->prepare("UPDATE epass_hostel_requests SET warden_status=1, warden_remark=?, warden_action_date=? WHERE id=?")
            ->execute([$_POST['approve_remark'], $current_time, $_POST['approve_id']]);
    }

    /* Reject */
    if (isset($_POST['reject_id'])) {
        $conn->prepare("UPDATE epass_hostel_requests SET warden_status=-1, rejected_reason=?, rejected_by='RT', warden_action_date=? WHERE id=?")
            ->execute([$_POST['reject_reason'], $current_time, $_POST['reject_id']]);
    }

    header("Location: warden_epass.php?filter_dept=" . ($_GET['filter_dept'] ?? '') . "&filter_year=" . ($_GET['filter_year'] ?? ''));
    exit;
}

/* ================= FILTERS & FETCH ================= */

$departments = [];
try {
    $dstmt = $conn->prepare("SELECT DISTINCT department FROM epass_hostel_requests WHERE department IS NOT NULL AND department!='' ORDER BY department");
    $dstmt->execute();
    $departments = $dstmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    $departments = [];
}

$years = ['1', '2', '3', '4'];
$filter_dept = isset($_GET['filter_dept']) ? trim($_GET['filter_dept']) : '';
$filter_year = isset($_GET['filter_year']) ? trim($_GET['filter_year']) : '';
$track_date = $_GET['track_date'] ?? date('Y-m-d');

$sql = "SELECT * FROM epass_hostel_requests WHERE stu_hostel='Yes' AND stu_gender=? AND warden_status=0 AND hod_status=0 AND cancel_status=0";
$params = [$gender];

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
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
$pending = count($requests);
$maxId = $conn->query("SELECT MAX(id) FROM epass_hostel_requests")->fetchColumn() ?: 0;


/* ================= TRACK ================= */
$approved = [];
$rejected = [];
$showModal = false;
if (isset($_GET['track_date']) && !empty($_GET['track_date'])) {
    $showModal = true;
    $start = $track_date . " 00:00:00";
    $end = $track_date . " 23:59:59";
    $hist = $conn->prepare("SELECT * FROM epass_hostel_requests WHERE stu_hostel='Yes' AND stu_gender=? AND warden_action_date BETWEEN ? AND ? AND cancel_status=0 ORDER BY warden_action_date DESC");
    $hist->execute([$gender, $start, $end]);
    $data = $hist->fetchAll(PDO::FETCH_ASSOC);
    foreach ($data as $row) {
        if ($row['warden_status'] == 1)
            $approved[] = $row;
        if ($row['warden_status'] == -1)
            $rejected[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>RT Dashboard — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .warden-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .warden-main { flex: 1; }
        .warden-toolbar {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }
        .warden-filters {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
            flex: 1;
        }
        .warden-filter-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 170px;
        }
        .warden-filter-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .warden-contacts {
            display: flex;
            flex-direction: column;
            gap: 4px;
            font-size: 12.5px;
        }
        .epass-phone-link {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        .epass-phone-link svg { width: 14px; height: 14px; transition: transform 180ms ease; }
        .epass-phone-link.alt { color: var(--danger); }
        .muted-na { color: var(--text-muted); font-size: 12px; }
        .warden-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .warden-live-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 999px;
            background: var(--background-soft);
            border: 1px solid var(--border);
            font-size: 12px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .warden-track-form {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 4px 8px;
        }
        .warden-track-form input[type="date"] {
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
            position: relative;
        }
        .track-item {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border);
            font-size: 13.5px;
        }
        @media (max-width: 768px) {
            .warden-filter-group { width: 100%; min-width: 0; }
            .epass-table thead { display: none; }
            .epass-table, .epass-table tbody, .epass-table tr, .epass-table td {
                display: block;
                width: 100%;
            }
            .epass-table tr {
                border-bottom: 1px solid var(--border);
                padding: 12px 14px;
            }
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
            .warden-actions { width: 100%; }
            .warden-actions .epass-btn { flex: 1; }
        }
    </style>
</head>
<body>
<div class="warden-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="warden_epass.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <a href="gate_report.php?type=warden&name=<?php echo urlencode($warden_name); ?>" class="epass-btn epass-btn-secondary epass-btn-sm">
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

    <main class="warden-main epass-container">
        <div class="epass-page-header">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="building-2"></i></div>
                <div>
                    <h1 class="epass-page-title">RT Dashboard</h1>
                    <p class="epass-page-subtitle"><?php echo htmlspecialchars($warden_name); ?> &middot; <?php echo htmlspecialchars($warden_role); ?> Hostel Outpass Requests</p>
                </div>
            </div>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-warning" id="pendingBadge">Pending: <?php echo $pending; ?></span>
                <span class="warden-live-pill" id="poll-badge">
                    <span id="poll-dot" style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--success);"></span>
                    <span id="poll-label">Live</span>
                </span>
                <form method="GET" class="warden-track-form">
                    <i data-lucide="calendar-days" style="width:16px;height:16px;color:var(--primary);"></i>
                    <input type="date" name="track_date" value="<?php echo htmlspecialchars($track_date); ?>" onchange="this.form.submit()">
                    <button type="submit" class="epass-btn epass-btn-primary epass-btn-sm" style="min-height:32px;padding:4px 10px;">Track</button>
                </form>
            </div>
        </div>

        <section class="epass-card warden-toolbar">
            <form method="GET" class="warden-filters">
                <div class="warden-filter-group">
                    <label class="warden-filter-label">Department</label>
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
                            <option value="M.E. Computer Engineering" <?= $filter_dept == 'M.E. Computer Engineering' ? 'selected' : '' ?>>M.E. Computer Engineering</option>
                            <option value="M.E. Applied Electronic Engineering" <?= $filter_dept == 'M.E. Applied Electronic Engineering' ? 'selected' : '' ?>>M.E. Applied Electronic Engineering</option>
                            <option value="M.E. Power System and Engineering" <?= $filter_dept == 'M.E. Power System and Engineering' ? 'selected' : '' ?>>M.E. Power System and Engineering</option>
                        </optgroup>
                    </select>
                </div>
                <div class="warden-filter-group">
                    <label class="warden-filter-label">Year Filter</label>
                    <select name="filter_year" class="epass-select" onchange="this.form.submit()">
                        <option value="">All Years</option>
                        <option value="1" <?php echo ($filter_year == "1") ? 'selected' : ''; ?>>1st Year</option>
                        <option value="2" <?php echo ($filter_year == "2") ? 'selected' : ''; ?>>2nd Year</option>
                        <option value="3" <?php echo ($filter_year == "3") ? 'selected' : ''; ?>>3rd Year</option>
                        <option value="4" <?php echo ($filter_year == "4") ? 'selected' : ''; ?>>4th Year</option>
                    </select>
                </div>
                <div class="warden-filter-group" style="flex:1;min-width:210px;">
                    <label class="warden-filter-label">Search Student</label>
                    <div class="epass-input-wrap">
                        <span class="epass-input-icon"><i data-lucide="search"></i></span>
                        <input type="text" id="wardenSearch" class="epass-input" placeholder="Search name, reg no, purpose..." oninput="filterWardenTable()">
                    </div>
                </div>
            </form>
            <?php if ($showModal && ((isset($approved) && count($approved) > 0) || (isset($rejected) && count($rejected) > 0))) { ?>
                <button type="button" class="epass-btn epass-btn-secondary epass-btn-sm" onclick="copyTrack()">
                    <i data-lucide="clipboard-list"></i> Copy Summary
                </button>
            <?php } ?>
        </section>

        <section class="epass-table-wrap">
            <table class="epass-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Reg No</th>
                        <th>Dept &amp; Year</th>
                        <th>Purpose</th>
                        <th>Outgoing Time</th>
                        <th>Parent Contact</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="wardenTableBody">
                    <?php if (!$requests)
                        echo "<tr><td colspan='7' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending approvals found.</td></tr>"; ?>
                    <?php foreach ($requests as $row) {
                        $initials = strtoupper(substr(trim($row['student_name']), 0, 2));
                    ?>
                        <tr onclick="selectWardenRow(this)">
                            <td data-label="Student">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                    <div>
                                        <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($row['student_name']); ?></div>
                                        <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($row['reg_no']); ?></div>
                                    </div>
                                </div>
                            </td>
                            <td data-label="Reg No"><?php echo htmlspecialchars($row['reg_no']); ?></td>
                            <td data-label="Dept / Year"><?php echo htmlspecialchars($row['department'] . " - Yr " . $row['current_year']); ?></td>
                            <td data-label="Purpose">
                                <?php
                                if (strpos($row['purpose'], '[EMERGENCY]') !== false) {
                                    echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($row['purpose']) . '</span>';
                                } else {
                                    echo htmlspecialchars($row['purpose']);
                                }
                                ?>
                            </td>
                            <td data-label="Out Time"><?php echo htmlspecialchars($row['out_date']) . " · " . safe_date('h:i A', $row['out_time']); ?></td>
                            <td data-label="Parent Contact">
                                <div class="warden-contacts">
                                    <?php if (!empty($row['student_father_no']) && $row['student_father_no'] != 'Number Not Updated') { ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($row['student_father_no']); ?></a>
                                    <?php } else { ?>
                                        <span class="muted-na">F: N/A</span>
                                    <?php } ?>
                                    <?php if (!empty($row['mother_no']) && $row['mother_no'] != 'Number Not Updated') { ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($row['mother_no']); ?></a>
                                    <?php } else { ?>
                                        <span class="muted-na">M: N/A</span>
                                    <?php } ?>
                                    <?php if (!empty($row['changed_number'])) { ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($row['changed_number']); ?></a>
                                    <?php } ?>
                                </div>
                            </td>
                            <td data-label="Action">
                                <div class="warden-actions">
                                    <button type="button" onclick="event.stopPropagation(); openApproveModal(<?php echo $row['id']; ?>)" class="epass-btn epass-btn-primary epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                    <button type="button" onclick="event.stopPropagation(); openRejectModal(<?php echo $row['id']; ?>)" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                                </div>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </section>
    </main>

    <!-- TRACK MODAL -->
    <div class="epass-modal-overlay" id="trackModal" style="<?php echo $showModal ? 'display:flex;' : ''; ?>">
        <div class="epass-modal-card" style="max-width:540px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;">
                <h3 style="margin:0;color:var(--text-heading);display:flex;align-items:center;gap:8px;"><i data-lucide="layers"></i> Tracking: <?php echo safe_date('d M Y', $track_date); ?></h3>
                <button onclick="copyTrack()" class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="clipboard-list"></i> Copy</button>
            </div>
            <div id="trackContent" style="max-height:380px;overflow-y:auto;margin-bottom:16px;">
                <p style="color:var(--success);font-weight:700;margin:0 0 8px;">Approved (<?php echo count($approved); ?>)</p>
                <?php
                foreach ($approved as $a) {
                    $p_display = (strpos($a['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($a['purpose']) . "</strong>" : htmlspecialchars($a['purpose']);
                    echo "<div class='track-item'><strong>" . htmlspecialchars($a['student_name']) . "</strong> (" . htmlspecialchars($a['reg_no']) . ")<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Remark: " . htmlspecialchars($a['warden_remark'] ?? 'Approved') . "</span></div>";
                }
                if (!$approved) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
                <p style="color:var(--danger);font-weight:700;margin:16px 0 8px;">Rejected (<?php echo count($rejected); ?>)</p>
                <?php
                foreach ($rejected as $r) {
                    $p_display = (strpos($r['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($r['purpose']) . "</strong>" : htmlspecialchars($r['purpose']);
                    echo "<div class='track-item'><strong>" . htmlspecialchars($r['student_name']) . "</strong> (" . htmlspecialchars($r['reg_no']) . ")<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Reason: " . htmlspecialchars($r['rejected_reason'] ?? 'Rejected') . "</span></div>";
                }
                if (!$rejected) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
            </div>
            <button onclick="window.location='warden_epass.php'" class="epass-btn epass-btn-primary" style="width:100%;">Close</button>
        </div>
    </div>

    <!-- APPROVE MODAL -->
    <div class="epass-modal-overlay" id="approveModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--success);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-check"></i> Approve E-Pass</h3>
            <form method="POST" id="approveForm">
                <input type="hidden" name="approve_id" id="approve_id">
                <label class="warden-filter-label" style="display:block;margin-bottom:6px;">Approval Remark</label>
                <select name="approve_dropdown" id="approve_dropdown" class="epass-select" onchange="toggleBox('approve')">
                    <option value="Informed to father">Informed to father</option>
                    <option value="Informed to mother">Informed to mother</option>
                    <option value="Informed to guardian">Informed to guardian</option>
                    <option value="Other">Other</option>
                </select>
                <input type="text" id="approve_other" class="epass-input" placeholder="Type custom remark..." style="margin-top:10px;display:none;">
                <input type="hidden" name="approve_remark" id="approve_final">
                <div style="display:flex;gap:10px;margin-top:20px;">
                    <button type="button" onclick="closeModal('approveModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="button" onclick="submitApprove()" class="epass-btn epass-btn-success" style="flex:1;"><i data-lucide="check"></i> Approve</button>
                </div>
            </form>
        </div>
    </div>

    <!-- REJECT MODAL -->
    <div class="epass-modal-overlay" id="rejectModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--danger);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-x"></i> Reject E-Pass</h3>
            <form method="POST" id="rejectForm">
                <input type="hidden" name="reject_id" id="reject_id">
                <label class="warden-filter-label" style="display:block;margin-bottom:6px;">Rejection Reason</label>
                <select name="reject_dropdown" id="reject_dropdown" class="epass-select" onchange="toggleBox('reject')">
                    <option value="Not take the phone">Not take the phone</option>
                    <option value="No ID Card">No ID Card</option>
                    <option value="Improper Hair">Improper Hair</option>
                    <option value="Other">Other</option>
                </select>
                <input type="text" id="reject_other" class="epass-input" placeholder="Type custom reason..." style="margin-top:10px;display:none;">
                <input type="hidden" name="reject_reason" id="reject_final">
                <div style="display:flex;gap:10px;margin-top:20px;">
                    <button type="button" onclick="closeModal('rejectModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="button" onclick="submitReject()" class="epass-btn epass-btn-danger-solid" style="flex:1;"><i data-lucide="x"></i> Reject</button>
                </div>
            </form>
        </div>
    </div>

    <footer class="epass-footer">
        <div class="epass-footer-inner">
            <div class="epass-footer-main">Grace E-Pass &middot; Grace College of Engineering</div>
            <div class="epass-footer-credits">
                <svg class="epass-footer-icon" xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 16 4-4-4-4"/><path d="m6 8-4 4 4 4"/><path d="m14.5 4-5 16"/></svg>
                <span>Developed by <strong>R. Mohanprashad</strong>, <strong>A. Sherwin</strong>, <strong>M. Harishkumar</strong>, <strong>S. Ariharasuthan</strong>, <strong>S. Grasan Mahil Raj</strong> <span class="epass-footer-batch">(2023&ndash;2027 Batch &middot; AI &amp; DS)</span></span>
            </div>
        </div>
    </footer>
</div>

<script>
function selectWardenRow(tr) {
    document.querySelectorAll('#wardenTableBody tr').forEach(r => r.classList.remove('is-selected'));
    if (tr) tr.classList.add('is-selected');
}

function filterWardenTable() {
    const q = (document.getElementById('wardenSearch')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#wardenTableBody tr').forEach(tr => {
        if (!q) { tr.style.display = ''; return; }
        tr.style.display = tr.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
}

function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function openApproveModal(id) { document.getElementById('approve_id').value = id; document.getElementById('approveModal').style.display = 'flex'; }
function openRejectModal(id) { document.getElementById('reject_id').value = id; document.getElementById('rejectModal').style.display = 'flex'; }

function toggleBox(type) {
    let dropdown = document.getElementById(type + '_dropdown');
    let box = document.getElementById(type + '_other');
    box.style.display = (dropdown.value === 'Other') ? 'block' : 'none';
}

function copyTrack() {
    let content = document.getElementById('trackContent').innerText;
    navigator.clipboard.writeText(content).then(() => { alert("Track details copied to clipboard!"); });
}

function submitApprove() {
    let dropdown = document.getElementById('approve_dropdown');
    let other = document.getElementById('approve_other');
    let final = document.getElementById('approve_final');
    if (dropdown.value === 'Other') {
        if (other.value.trim() === "") { alert("Please type your remark"); return; }
        final.value = other.value;
    } else {
        final.value = dropdown.value;
    }
    document.getElementById('approveForm').submit();
}

function submitReject() {
    let dropdown = document.getElementById('reject_dropdown');
    let other = document.getElementById('reject_other');
    let final = document.getElementById('reject_final');
    if (dropdown.value === 'Other') {
        if (other.value.trim() === "") { alert("Please type your reason"); return; }
        final.value = other.value;
    } else {
        final.value = dropdown.value;
    }
    document.getElementById('rejectForm').submit();
}

let currentMaxId = <?php echo $maxId; ?>;
let currentCount = <?php echo $pending; ?>;
let pollPaused = false;

function checkUpdates() {
    if (pollPaused) return;
    const dept = document.querySelector('select[name="filter_dept"]')?.value || "";
    const year = document.querySelector('select[name="filter_year"]')?.value || "";
    const pollDot = document.getElementById('poll-dot');
    const pollLabel = document.getElementById('poll-label');

    fetch(`?ajax_action=check_updates&dept=${encodeURIComponent(dept)}&year=${encodeURIComponent(year)}`)
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            if (pollLabel) pollLabel.innerText = "Live · " + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            if (pollDot) pollDot.style.background = "var(--success)";

            if (data.max_id !== currentMaxId || data.count !== currentCount) {
                if (document.getElementById('pendingBadge'))
                    document.getElementById('pendingBadge').innerText = "Pending: " + data.count;
                if (document.getElementById('wardenTableBody'))
                    document.getElementById('wardenTableBody').innerHTML = data.requests_html;
                filterWardenTable();
                currentMaxId = data.max_id;
                currentCount = data.count;
            }
        })
        .catch(() => {
            if (pollDot) pollDot.style.background = "var(--danger)";
            if (pollLabel) pollLabel.innerText = "Offline";
        });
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
