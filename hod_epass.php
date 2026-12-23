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

function getHodProfileCached(PDO $conn, string $facultyId): ?array {
    if (isset($_SESSION['hod_profile'][$facultyId])) {
        return $_SESSION['hod_profile'][$facultyId];
    }
    $stmt = $conn->prepare("SELECT f_fname,f_lname,f_dept,f_designation,f_role,f_status FROM erp_faculty WHERE f_id=? LIMIT 1");
    $stmt->execute([$facultyId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $_SESSION['hod_profile'][$facultyId] = $row;
        return $row;
    }
    return null;
}

function matchesYearFilter(array $row, string $y): bool {
    if ($y === '' || $y === 'all') return true;
    $cy = (int)($row['current_year'] ?? 0);
    $cs = (int)($row['cls_sem'] ?? 0);
    if ($y === '1') return ($cy === 1 || in_array($cs, [1, 2], true));
    if ($y === '2') return ($cy === 2 || in_array($cs, [3, 4], true));
    if ($y === '3') return ($cy === 3 || in_array($cs, [5, 6], true));
    if ($y === '4') return ($cy === 4 || in_array($cs, [7, 8], true));
    return true;
}

function buildHodCondition(string $dept): array {
    if ($dept === 'H&S') {
        return [
            "e.current_year = 1 AND (LOWER(TRIM(e.course)) LIKE 'b.e%' OR LOWER(TRIM(e.course)) LIKE 'b.tech%')",
            []
        ];
    }
    $match_arr = [$dept];
    $upper = strtoupper($dept);
    if ($upper === 'CSE') {
        $match_arr = ['CSE', 'B.E. Computer Science and Engineering', 'M.E. Computer Science', 'M.E. Computer Science & Engineering', 'M.E. Computer Engineering'];
    } elseif ($upper === 'ECE') {
        $match_arr = ['ECE', 'B.E. Electronics and Communication Engineering', 'M.E. Applied Electronics', 'M.E. Applied Electronic Engineering'];
    } elseif ($upper === 'EEE') {
        $match_arr = ['EEE', 'B.E. Electrical and Electronics Engineering', 'M.E. Applied Power System Engineering', 'M.E. Power System and Engineering'];
    } elseif ($upper === 'MECH') {
        $match_arr = ['MECH', 'B.E. Mechanical Engineering'];
    } elseif ($upper === 'CIVIL') {
        $match_arr = ['CIVIL', 'B.E. Civil Engineering'];
    } elseif ($upper === 'AI&DS' || $upper === 'AIDS') {
        $match_arr = ['AI&DS', 'B.Tech AI&DS'];
    } elseif ($upper === 'MBA') {
        $match_arr = ['MBA'];
    }
    $phs = implode(',', array_fill(0, count($match_arr), '?'));
    $cond = "(e.department IN ($phs) OR e.department LIKE ?) AND (e.current_year != 1 OR (LOWER(TRIM(e.course)) NOT LIKE 'b.e%' AND LOWER(TRIM(e.course)) NOT LIKE 'b.tech%'))";
    $params = $match_arr;
    $params[] = "%" . str_replace('&', '%', $dept) . "%";
    return [$cond, $params];
}

/* ================= AJAX HANDLER ================= */
if (isset($_GET['ajax_action'])) {
    header('Content-Type: application/json');
    if ($_GET['ajax_action'] === 'check_updates' && !empty($_SESSION['hod_id'])) {
        try {
            $faculty_id = $_SESSION['hod_id'];
            $faculty = getHodProfileCached($conn, $faculty_id);

            if ($faculty) {
                $dept = $faculty['f_dept'];
                [$local_cond, $local_params] = buildHodCondition($dept);

                $f_direct = $_GET['direct_year'] ?? "all";
                $f_verified = $_GET['verified_year'] ?? "all";

                // Single query for both Direct (advisor_status=0) and Verified (advisor_status=1) across day-scholar & hostel tables
                $unionSql = epassUnionSubquery();
                $q = $conn->prepare("SELECT e.*, c.cls_sem FROM $unionSql e LEFT JOIN erp_class c ON e.cls_id=c.cls_id WHERE $local_cond AND e.advisor_status IN (0, 1) AND e.hod_status=0 AND e.warden_status != -1 AND e.cancel_status=0 ORDER BY e.applied_at DESC, e.id DESC");
                $q->execute($local_params);
                $allPending = $q->fetchAll(PDO::FETCH_ASSOC);

                $direct = [];
                $verified = [];
                foreach ($allPending as $r) {
                    if ((int)$r['advisor_status'] === 0 && matchesYearFilter($r, $f_direct)) {
                        $direct[] = $r;
                    } elseif ((int)$r['advisor_status'] === 1 && matchesYearFilter($r, $f_verified)) {
                        $verified[] = $r;
                    }
                }

                ob_start();
                if (!$direct)
                    echo "<tr><td colspan='5' style='text-align:center;padding:40px 20px;color:var(--text-muted);font-weight:600;'>No pending direct requests</td></tr>";
                foreach ($direct as $r) {
                    $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
                ?>
                    <tr>
                        <td data-label="Student">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                <div>
                                    <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($r['student_name']); ?></div>
                                    <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($r['reg_no']); ?></div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Purpose">
                            <?php
                            if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                                echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                            } else {
                                echo htmlspecialchars($r['purpose']);
                            }
                            ?>
                        </td>
                        <td data-label="Parent Contacts">
                            <div class="hod-contacts">
                                <?php if (!empty($r['student_father_no']) && $r['student_father_no'] != 'Number Not Updated') { ?>
                                    <a href="tel:<?php echo htmlspecialchars($r['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($r['student_father_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">F: N/A</span>
                                <?php } ?>
                                <?php if (!empty($r['mother_no']) && $r['mother_no'] != 'Number Not Updated') { ?>
                                    <a href="tel:<?php echo htmlspecialchars($r['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($r['mother_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">M: N/A</span>
                                <?php } ?>
                                <?php if (!empty($r['changed_number'])) { ?>
                                    <a href="tel:<?php echo htmlspecialchars($r['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($r['changed_number']); ?></a>
                                <?php } ?>
                            </div>
                        </td>
                        <td data-label="Out Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                            <?php if (!empty($r['return_date'])): ?>
                                <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                                <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Action">
                            <div class="hod-actions">
                                <?php $compId = htmlspecialchars($r['req_table'] . ':' . $r['id']); ?>
                                <button type="button" onclick="openApproveDirect('<?php echo $compId; ?>')" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                            </div>
                        </td>
                    </tr>
                <?php }
                $direct_html = ob_get_clean();

                ob_start();
                if (!$verified)
                    echo "<tr><td colspan='5' style='text-align:center;padding:40px 20px;color:var(--text-muted);font-weight:600;'>No verified requests</td></tr>";
                foreach ($verified as $r) {
                    $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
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
                        <td data-label="Purpose">
                            <?php
                            if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                                echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                            } else {
                                echo htmlspecialchars($r['purpose']);
                            }
                            ?>
                        </td>
                        <td data-label="Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                            <?php if (!empty($r['return_date'])): ?>
                                <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                                <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Action">
                            <div class="hod-actions">
                                <button type="button" onclick="openApproveVerified('<?php echo $compId; ?>')" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                            </div>
                        </td>
                    </tr>
                <?php }
                $verified_html = ob_get_clean();

                $max_id = 0;
                foreach(array_merge($direct, $verified) as $s) if($s['id'] > $max_id) $max_id = $s['id'];
                $count = count($direct) + count($verified);

                echo json_encode([
                    'max_id' => (int)$max_id,
                    'count' => (int)$count,
                    'direct_html' => $direct_html,
                    'verified_html' => $verified_html,
                    'verified_count' => count($verified)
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
    header("Location: hod_epass.php");
    exit;
}

/* ================= LOGIN ================= */
if (empty($_SESSION['hod_id'])) {
    header("Location: index.php");
    exit;
}


/* ================= FETCH HOD ================= */
$faculty_id = $_SESSION['hod_id'];
$hod = getHodProfileCached($conn, $faculty_id);

if (!$hod || !epassIsHod($hod)) {
    unset($_SESSION['hod_id'], $_SESSION['hod_profile'][$faculty_id]);
    header("Location: index.php");
    exit;
}

$dept = $hod['f_dept'];

/* ================= FILTERS ================= */
$directYear = $_GET['direct_year'] ?? "all";
$verifiedYear = $_GET['verified_year'] ?? "all";
$trackDate = $_GET['track_date'] ?? date('Y-m-d');
$baseUrl = "hod_epass.php?direct_year=" . $directYear . "&verified_year=" . $verifiedYear;

/* ================= ACTION ================= */
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $time = date("Y-m-d H:i:s");

    /* Approve Direct */
    if (isset($_POST['approve_direct'])) {
        [$tbl, $reqId] = epassSplitCompositeId($_POST['approve_direct']);
        $remark = !empty($_POST['approve_reason']) ? $_POST['approve_reason'] : 'Approved';
        $conn->prepare("UPDATE {$tbl} SET hod_status=1, advisor_status=1, warden_status=1, hod_remark=?, hod_action_date=? WHERE id=?")
            ->execute([$remark, $time, $reqId]);
    }

    /* Approve Verified */
    if (isset($_POST['approve_verified'])) {
        [$tbl, $reqId] = epassSplitCompositeId($_POST['approve_verified']);
        $remark = !empty($_POST['approve_reason']) ? $_POST['approve_reason'] : 'Approved';
        $conn->prepare("UPDATE {$tbl} SET hod_status=1, advisor_status=1, warden_status=1, hod_remark=?, hod_action_date=? WHERE id=?")
            ->execute([$remark, $time, $reqId]);
    }

    /* Single Reject */
    if (isset($_POST['reject_one'])) {
        [$tbl, $reqId] = epassSplitCompositeId($_POST['reject_one']);
        $remark = !empty($_POST['reject_reason']) ? $_POST['reject_reason'] : 'Rejected';
        $conn->prepare("UPDATE {$tbl} SET hod_status=-1, hod_remark=?, rejected_reason=?, rejected_by='HOD', hod_action_date=? WHERE id=?")
            ->execute([$remark, $remark, $time, $reqId]);
    }

    /* Bulk Approve (grouped by table) */
    if (isset($_POST['bulk_approve']) && !empty($_POST['selected'])) {
        $byTable = [];
        foreach ((array)$_POST['selected'] as $raw) {
            [$tbl, $reqId] = epassSplitCompositeId($raw);
            if ($reqId > 0) $byTable[$tbl][] = $reqId;
        }
        foreach ($byTable as $tbl => $ids) {
            $phs = implode(',', array_fill(0, count($ids), '?'));
            $conn->prepare("UPDATE {$tbl} SET hod_status=1, advisor_status=1, warden_status=1, hod_remark='Verified by Advisor', hod_action_date=? WHERE id IN ($phs)")
                ->execute(array_merge([$time], $ids));
        }
    }

    /* Bulk Reject (grouped by table) */
    if (isset($_POST['bulk_reject']) && !empty($_POST['selected'])) {
        $byTable = [];
        foreach ((array)$_POST['selected'] as $raw) {
            [$tbl, $reqId] = epassSplitCompositeId($raw);
            if ($reqId > 0) $byTable[$tbl][] = $reqId;
        }
        foreach ($byTable as $tbl => $ids) {
            $phs = implode(',', array_fill(0, count($ids), '?'));
            $conn->prepare("UPDATE {$tbl} SET hod_status=-1, hod_remark='Bulk Rejected', rejected_reason='Bulk Rejected', rejected_by='HOD', hod_action_date=? WHERE id IN ($phs)")
                ->execute(array_merge([$time], $ids));
        }
    }

    header("Location: " . $baseUrl);
    exit;
}

[$hod_cond, $hod_params] = buildHodCondition($dept);
$unionSql = epassUnionSubquery();

// Single query for both Direct (advisor_status=0) and Verified (advisor_status=1)
$q = $conn->prepare("SELECT e.*, c.cls_sem FROM $unionSql e LEFT JOIN erp_class c ON e.cls_id=c.cls_id WHERE $hod_cond AND e.advisor_status IN (0, 1) AND e.hod_status=0 AND e.warden_status != -1 AND e.cancel_status=0 ORDER BY e.applied_at DESC, e.id DESC");
$q->execute($hod_params);
$allPending = $q->fetchAll(PDO::FETCH_ASSOC);

$direct = [];
$verified = [];
foreach ($allPending as $s) {
    if ((int)$s['advisor_status'] === 0 && matchesYearFilter($s, $directYear)) {
        $direct[] = $s;
    } elseif ((int)$s['advisor_status'] === 1 && matchesYearFilter($s, $verifiedYear)) {
        $verified[] = $s;
    }
}

$maxId = 0;
foreach ($direct as $s)
    if ($s['id'] > $maxId)
        $maxId = $s['id'];
foreach ($verified as $s)
    if ($s['id'] > $maxId)
        $maxId = $s['id'];


/* ================= TRACK ================= */
$trackApproved = [];
$trackRejected = [];
$showModal = false;
if (isset($_GET['track_date']) && !empty($_GET['track_date'])) {
    $showModal = true;

    $q = $conn->prepare("SELECT e.* FROM $unionSql e LEFT JOIN erp_class c ON e.cls_id=c.cls_id WHERE $hod_cond AND e.hod_status IN (1, -1) AND DATE(e.hod_action_date)=? AND e.cancel_status=0 ORDER BY e.hod_action_date DESC");
    $q->execute(array_merge($hod_params, [$trackDate]));
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $tr) {
        if ((int)$tr['hod_status'] === 1) {
            $trackApproved[] = $tr;
        } else {
            $trackRejected[] = $tr;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HOD Dashboard — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .hod-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .hod-main { flex: 1; }
        .hod-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 24px;
            align-items: start;
        }
        .hod-grid > * {
            min-width: 0;
        }
        .hod-grid .epass-table-wrap {
            overflow-x: auto;
        }
        .hod-grid .epass-table td,
        .hod-grid .epass-table th {
            vertical-align: middle;
        }
        .hod-col-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }
        .hod-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }
        .hod-contacts {
            display: flex;
            flex-direction: column;
            gap: 3px;
            font-size: 12.5px;
        }
        .epass-phone-link {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
            white-space: nowrap;
        }
        .epass-phone-link svg { width: 14px; height: 14px; flex-shrink: 0; transition: transform 180ms ease; }
        .epass-phone-link.alt { color: var(--danger); }
        .muted-na { color: var(--text-muted); font-size: 12px; white-space: nowrap; }
        .hod-actions { display: flex; gap: 8px; flex-wrap: nowrap; white-space: nowrap; }
        .epass-cb { width: 18px; height: 18px; accent-color: var(--primary); cursor: pointer; }
        .hod-track-form {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 4px 8px;
        }
        .hod-track-form input[type="date"] {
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
            .hod-actions { width: 100%; }
            .hod-actions .epass-btn { flex: 1; }
        }
    </style>
</head>
<body>
<div class="hod-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="hod_epass.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <a href="gate_report.php?type=hod&name=<?php echo urlencode($hod['f_fname'] . ' ' . $hod['f_lname']); ?>" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="chart-column"></i>
                    <span>View Reports</span>
                </a>
                <?php if (!empty($_SESSION['advisor_id'])): ?>
                <a href="advisor_epass.php" class="epass-btn epass-btn-ghost epass-btn-sm">
                    <i data-lucide="users"></i>
                    <span>Advisor View</span>
                </a>
                <?php endif; ?>
                <a href="?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                    <i data-lucide="log-out"></i>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </header>

    <main class="hod-main epass-container">
        <?php
        $display_dept = $dept;
        if (strtoupper($dept) == 'CSE') {
            $display_dept = 'CSE & M.E. Computer Science';
        } elseif (strtoupper($dept) == 'ECE') {
            $display_dept = 'ECE & M.E. Applied Electronics';
        } elseif (strtoupper($dept) == 'EEE') {
            $display_dept = 'EEE & M.E. Applied Power System Engineering';
        } elseif (strtoupper($dept) == 'MECH') {
            $display_dept = 'MECH';
        } elseif (strtoupper($dept) == 'CIVIL') {
            $display_dept = 'CIVIL';
        } elseif (strtoupper($dept) == 'AI&DS' || strtoupper($dept) == 'AIDS') {
            $display_dept = 'AI&DS';
        } elseif (strtoupper($dept) == 'MBA') {
            $display_dept = 'MBA';
        } elseif ($dept == 'H&S') {
            $display_dept = '1st Year (H&S)';
        }
        ?>
        <div class="epass-page-header">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="network"></i></div>
                <div>
                    <h1 class="epass-page-title">HOD Dashboard</h1>
                    <p class="epass-page-subtitle"><?php echo htmlspecialchars($hod['f_fname'] . " " . $hod['f_lname']); ?> &middot; <?php echo htmlspecialchars($display_dept); ?></p>
                </div>
            </div>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-warning" id="pendingBadge">Pending: <?php echo count($direct) + count($verified); ?></span>
                <form method="GET" class="hod-track-form">
                    <i data-lucide="calendar-days" style="width:16px;height:16px;color:var(--primary);"></i>
                    <input type="date" name="track_date" value="<?php echo htmlspecialchars($_GET['track_date'] ?? date('Y-m-d')); ?>" id="trackInput" required>
                    <button type="submit" class="epass-btn epass-btn-primary epass-btn-sm" style="min-height:32px;padding:4px 10px;">Track</button>
                </form>
            </div>
        </div>

        <nav class="epass-tabs" role="tablist">
            <button type="button" class="epass-tab active" onclick="switchHodTab('all')">
                <i data-lucide="layout-dashboard"></i>
                <span>All Requests</span>
                <span class="epass-tab-badge"><?php echo count($direct) + count($verified); ?></span>
            </button>
            <button type="button" class="epass-tab" onclick="switchHodTab('direct')">
                <i data-lucide="clock-3"></i>
                <span>Direct Requests</span>
                <span class="epass-tab-badge"><?php echo count($direct); ?></span>
            </button>
            <button type="button" class="epass-tab" onclick="switchHodTab('verified')">
                <i data-lucide="circle-check"></i>
                <span>Advisor Approved</span>
                <span class="epass-tab-badge"><?php echo count($verified); ?></span>
            </button>
        </nav>

        <div class="hod-grid">
            <!-- DIRECT REQUESTS -->
            <section class="epass-card" id="hodDirectSection">
                <div class="hod-col-head">
                    <h2 class="epass-card-title" style="margin:0;"><i data-lucide="clock-3"></i> Direct Requests <span class="epass-tab-badge"><?php echo count($direct); ?></span></h2>
                    <form method="GET">
                        <input type="hidden" name="verified_year" value="<?php echo htmlspecialchars($verifiedYear); ?>">
                        <select name="direct_year" class="epass-select" onchange="this.form.submit()" style="min-height:36px;padding:6px 12px;font-size:13.5px;">
                            <option value="all">All Years</option>
                            <option value="1" <?php if ($directYear == "1") echo "selected"; ?>>1st Year</option>
                            <option value="2" <?php if ($directYear == "2") echo "selected"; ?>>2nd Year</option>
                            <option value="3" <?php if ($directYear == "3") echo "selected"; ?>>3rd Year</option>
                            <option value="4" <?php if ($directYear == "4") echo "selected"; ?>>4th Year</option>
                        </select>
                    </form>
                </div>
                <div class="epass-table-wrap">
                    <table class="epass-table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Purpose</th>
                                <th>Parent Contacts</th>
                                <th>Out Time</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="directTableBody">
                            <?php if (!$direct)
                                echo "<tr><td colspan='5' style='text-align:center;padding:40px 20px;color:var(--text-muted);font-weight:600;'>No pending direct requests</td></tr>"; ?>
                            <?php foreach ($direct as $r) {
                                $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
                            ?>
                                <tr>
                                    <td data-label="Student">
                                        <div style="display:flex;align-items:center;gap:10px;">
                                            <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                            <div>
                                                <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($r['student_name']); ?></div>
                                                <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($r['reg_no']); ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Purpose">
                                        <?php
                                        if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                                            echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                                        } else {
                                            echo htmlspecialchars($r['purpose']);
                                        }
                                        ?>
                                    </td>
                                    <td data-label="Parent Contacts">
                                        <div class="hod-contacts">
                                            <?php if (!empty($r['student_father_no']) && $r['student_father_no'] != 'Number Not Updated') { ?>
                                                <a href="tel:<?php echo htmlspecialchars($r['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($r['student_father_no']); ?></a>
                                            <?php } else { ?>
                                                <span class="muted-na">F: N/A</span>
                                            <?php } ?>
                                            <?php if (!empty($r['mother_no']) && $r['mother_no'] != 'Number Not Updated') { ?>
                                                <a href="tel:<?php echo htmlspecialchars($r['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($r['mother_no']); ?></a>
                                            <?php } else { ?>
                                                <span class="muted-na">M: N/A</span>
                                            <?php } ?>
                                            <?php if (!empty($r['changed_number'])) { ?>
                                                <a href="tel:<?php echo htmlspecialchars($r['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($r['changed_number']); ?></a>
                                            <?php } ?>
                                        </div>
                                    </td>
                                    <td data-label="Out Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                                        <?php if (!empty($r['return_date'])): ?>
                                            <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                                            <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Action">
                                        <div class="hod-actions">
                                            <?php $compId = htmlspecialchars($r['req_table'] . ':' . $r['id']); ?>
                                            <button type="button" onclick="openApproveDirect('<?php echo $compId; ?>')" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                            <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- ADVISOR APPROVED -->
            <section class="epass-card" id="hodVerifiedSection">
                <div class="hod-col-head">
                    <h2 class="epass-card-title" style="margin:0;"><i data-lucide="circle-check"></i> Advisor Approved <span class="epass-tab-badge"><?php echo count($verified); ?></span></h2>
                    <select class="epass-select" style="width:auto;min-height:36px;padding:6px 12px;font-size:13.5px;"
                        onchange="window.location='hod_epass.php?direct_year=<?php echo urlencode($directYear); ?>&verified_year='+this.value">
                        <option value="all">All Years</option>
                        <option value="1" <?php if ($verifiedYear == "1") echo "selected"; ?>>1st Year</option>
                        <option value="2" <?php if ($verifiedYear == "2") echo "selected"; ?>>2nd Year</option>
                        <option value="3" <?php if ($verifiedYear == "3") echo "selected"; ?>>3rd Year</option>
                        <option value="4" <?php if ($verifiedYear == "4") echo "selected"; ?>>4th Year</option>
                    </select>
                </div>

                <form method="POST" id="verifiedForm">
                    <div class="hod-toolbar" id="bulkActionContainer" style="display:<?php echo (count($verified) >= 2) ? 'flex' : 'none'; ?>;">
                        <label style="display:inline-flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;color:var(--primary);cursor:pointer;">
                            <input type="checkbox" id="selectAllCb" class="epass-cb" onclick="toggleAll(this)">
                            <span>Select All</span>
                        </label>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <button type="submit" name="bulk_approve" class="epass-btn epass-btn-primary epass-btn-sm" onclick="return confirmBulk()">
                                <i data-lucide="check-check"></i> Approve Selected
                            </button>
                            <button type="button" class="epass-btn epass-btn-danger epass-btn-sm" onclick="openBulkReject()">
                                <i data-lucide="x"></i> Bulk Reject
                            </button>
                        </div>
                    </div>

                    <div class="epass-table-wrap">
                        <table class="epass-table">
                            <thead>
                                <tr>
                                    <th style="width:36px;">#</th>
                                    <th>Student</th>
                                    <th>Purpose</th>
                                    <th>Time</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody id="verifiedTableBody">
                                <?php if (!$verified)
                                    echo "<tr><td colspan='5' style='text-align:center;padding:40px 20px;color:var(--text-muted);font-weight:600;'>No verified requests</td></tr>"; ?>
                                <?php foreach ($verified as $r) {
                                    $initials = strtoupper(substr(trim($r['student_name']), 0, 2));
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
                                        <td data-label="Purpose">
                                            <?php
                                            if (strpos($r['purpose'], '[EMERGENCY]') !== false) {
                                                echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($r['purpose']) . '</span>';
                                            } else {
                                                echo htmlspecialchars($r['purpose']);
                                            }
                                            ?>
                                        </td>
                                        <td data-label="Time"><?php echo htmlspecialchars($r['out_date']) . " · " . safe_date('h:i A', $r['out_time']); ?>
                                            <?php if (!empty($r['return_date'])): ?>
                                                <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($r['return_date']) . (!empty($r['return_time']) ? " · " . safe_date('h:i A', $r['return_time']) : ''); ?></div>
                                                <div><?php echo epassRenderDurationBadge($r['out_date'] ?? '', $r['out_time'] ?? '', $r['return_date'] ?? '', $r['return_time'] ?? ''); ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Action">
                                            <div class="hod-actions">
                                                <button type="button" onclick="openApproveVerified('<?php echo $compId; ?>')" class="epass-btn epass-btn-success epass-btn-sm"><i data-lucide="check"></i> Approve</button>
                                                <button type="button" onclick="openReject('<?php echo $compId; ?>')" class="epass-btn epass-btn-danger epass-btn-sm"><i data-lucide="x"></i> Reject</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            </section>
        </div>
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
                <?php
                foreach ($trackApproved as $a) {
                    $p_display = (strpos($a['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($a['purpose']) . "</strong>" : htmlspecialchars($a['purpose']);
                    $yrLabel = epassFormatStudentYear($a['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($a['student_name']) . "</strong> (" . htmlspecialchars($a['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Remark: " . htmlspecialchars($a['hod_remark'] ?? 'Approved') . "</span></div>";
                }
                if (!$trackApproved) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
                <p style="color:var(--danger);font-weight:700;margin:16px 0 8px;">Rejected (<?php echo count($trackRejected); ?>)</p>
                <?php
                foreach ($trackRejected as $r) {
                    $p_display = (strpos($r['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($r['purpose']) . "</strong>" : htmlspecialchars($r['purpose']);
                    $yrLabel = epassFormatStudentYear($r['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($r['student_name']) . "</strong> (" . htmlspecialchars($r['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Reason: " . htmlspecialchars($r['rejected_reason'] ?? 'Rejected') . "</span></div>";
                }
                if (!$trackRejected) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
            </div>
            <button onclick="window.location='hod_epass.php'" class="epass-btn epass-btn-primary" style="width:100%;">Close</button>
        </div>
    </div>

    <!-- APPROVE DIRECT MODAL -->
    <div class="epass-modal-overlay" id="approveDirectModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--success);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-check"></i> Approve (Direct)</h3>
            <form method="POST" id="formDirect">
                <input type="hidden" name="approve_direct" id="idDirect">
                <select name="approve_reason" class="epass-select" style="margin-bottom:18px;">
                    <option value="Informed to father">Informed to father</option>
                    <option value="Informed to mother">Informed to mother</option>
                    <option value="Informed to guardian">Informed to guardian</option>
                    <option value="Verified and Permitted">Verified and Permitted</option>
                </select>
                <div style="display:flex;gap:10px;">
                    <button type="button" onclick="closeModal('approveDirectModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="submit" class="epass-btn epass-btn-success" style="flex:1;"><i data-lucide="check"></i> Confirm</button>
                </div>
            </form>
        </div>
    </div>

    <!-- APPROVE VERIFIED MODAL -->
    <div class="epass-modal-overlay" id="approveVerifiedModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--success);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-check"></i> Approve (Verified)</h3>
            <form method="POST" id="formVerified">
                <input type="hidden" name="approve_verified" id="idVerified">
                <select name="approve_reason" class="epass-select" style="margin-bottom:18px;">
                    <option value="Verified by Advisor">Verified by Advisor</option>
                    <option value="Informed to father">Informed to father</option>
                    <option value="Informed to mother">Informed to mother</option>
                    <option value="Permitted by HOD">Permitted by HOD</option>
                </select>
                <div style="display:flex;gap:10px;">
                    <button type="button" onclick="closeModal('approveVerifiedModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="submit" class="epass-btn epass-btn-success" style="flex:1;"><i data-lucide="check"></i> Confirm</button>
                </div>
            </form>
        </div>
    </div>

    <!-- REJECT MODAL -->
    <div class="epass-modal-overlay" id="rejectModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--danger);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-x"></i> Reject Request</h3>
            <form method="POST" id="formReject">
                <input type="hidden" name="reject_one" id="idReject">
                <select name="reject_reason" class="epass-select" style="margin-bottom:18px;">
                    <option value="Invalid Reason">Invalid Reason</option>
                    <option value="Attendance shortage">Attendance shortage</option>
                    <option value="Parent consent not verified">Parent consent not verified</option>
                    <option value="Internal disciplinary action">Internal disciplinary action</option>
                    <option value="Other">Other</option>
                </select>
                <div style="display:flex;gap:10px;">
                    <button type="button" onclick="closeModal('rejectModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="submit" class="epass-btn epass-btn-danger-solid" style="flex:1;"><i data-lucide="x"></i> Reject Now</button>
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
            <h3 style="color:var(--text-heading);margin:0 0 8px;">Approve all students?</h3>
            <p style="color:var(--text-secondary);font-size:14px;margin:0 0 20px;">This will approve all currently listed pending requests.</p>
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
function switchHodTab(tab) {
    const d = document.getElementById('hodDirectSection');
    const v = document.getElementById('hodVerifiedSection');
    if (!d || !v) return;
    if (tab === 'direct') { d.style.display = 'block'; v.style.display = 'none'; }
    else if (tab === 'verified') { d.style.display = 'none'; v.style.display = 'block'; }
    else { d.style.display = 'block'; v.style.display = 'block'; }
}

function toggleRowSelection(cb) {
    const tr = cb.closest('tr');
    if (tr) tr.classList.toggle('is-selected', cb.checked);
}

function closeModal(id) { document.getElementById(id).style.display = 'none'; }
function openApproveDirect(id) { document.getElementById('idDirect').value = id; document.getElementById('approveDirectModal').style.display = 'flex'; }
function openApproveVerified(id) { document.getElementById('idVerified').value = id; document.getElementById('approveVerifiedModal').style.display = 'flex'; }
function openReject(id) { document.getElementById('idReject').value = id; document.getElementById('rejectModal').style.display = 'flex'; }
function openBulkReject() {
    let checked = document.querySelectorAll('.stu-cb:checked');
    if (checked.length === 0) { alert('Select students first'); return; }
    if (confirm('Reject all ' + checked.length + ' selected requests?')) {
        let f = document.getElementById('verifiedForm');
        let inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'bulk_reject';
        inp.value = '1';
        f.appendChild(inp);
        f.submit();
    }
}
function copyTrack() {
    let content = document.getElementById('trackContent').innerText;
    navigator.clipboard.writeText(content).then(() => { alert("Track details copied to clipboard!"); });
}
function doTrack() {
    let date = document.getElementById('trackInput').value;
    if (!date) { alert('Select date'); return; }
    window.location.href = "hod_epass.php?faculty_id=<?php echo $faculty_id; ?>&track_date=" + date;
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
    let form = document.getElementById('verifiedForm');
    let inp = document.createElement('input');
    inp.type = 'hidden';
    inp.name = 'bulk_approve';
    inp.value = '1';
    form.appendChild(inp);
    form.submit();
}

let currentMaxId = <?php echo $maxId; ?>;
let currentCount = <?php echo count($direct) + count($verified); ?>;
let pollPaused = false;

function checkUpdates() {
    if (pollPaused) return;
    const dy = document.querySelector('select[name="direct_year"]')?.value || "all";
    const vy = document.querySelector('select[name="verified_year"]')?.value || "all";
    fetch(`?ajax_action=check_updates&direct_year=${dy}&verified_year=${vy}`)
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            if (data.max_id > currentMaxId || data.count !== currentCount || data.direct_html) {
                if (document.getElementById('pendingBadge'))
                    document.getElementById('pendingBadge').innerText = "Pending: " + data.count;
                if (document.getElementById('directTableBody'))
                    document.getElementById('directTableBody').innerHTML = data.direct_html;
                if (document.getElementById('verifiedTableBody'))
                    document.getElementById('verifiedTableBody').innerHTML = data.verified_html;
                if (data.hasOwnProperty('verified_count')) {
                    let bulkContainer = document.getElementById('bulkActionContainer');
                    if (bulkContainer) {
                        bulkContainer.style.display = (data.verified_count >= 2) ? 'flex' : 'none';
                    }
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
