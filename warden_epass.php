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

if (!function_exists('epassLoadAdvisorMap')) {
    function epassLoadAdvisorMap(PDO $conn, array ...$rowSets): array
    {
        $clsIds = [];
        foreach ($rowSets as $rows) {
            foreach ($rows as $r) {
                $cid = (int)($r['cls_id'] ?? 0);
                if ($cid > 0) {
                    $clsIds[$cid] = $cid;
                }
            }
        }
        if (empty($clsIds)) {
            return [];
        }
        $phs = implode(',', array_fill(0, count($clsIds), '?'));
        $stmt = $conn->prepare("SELECT cls_id, f_fname, f_lname FROM erp_faculty WHERE cls_id IN ($phs) AND LOWER(TRIM(COALESCE(f_status, ''))) = 'active' ORDER BY f_id ASC");
        $stmt->execute(array_values($clsIds));
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $cid = (int)$f['cls_id'];
            $name = preg_replace('/\s+/', ' ', trim(($f['f_fname'] ?? '') . ' ' . ($f['f_lname'] ?? '')));
            if ($name !== '') {
                $map[$cid][] = $name;
            }
        }
        $out = [];
        foreach ($map as $cid => $names) {
            $out[$cid] = implode(', ', array_unique($names));
        }
        return $out;
    }
}

if (!function_exists('epassRenderWardenRow')) {
    function epassRenderWardenRow(array $row, string $advisorName = ''): string
    {
        $initials = strtoupper(substr(trim((string)$row['student_name']), 0, 2));
        $durationBadge = epassRenderDurationBadge($row['out_date'] ?? '', $row['out_time'] ?? '', $row['return_date'] ?? '', $row['return_time'] ?? '');
        ob_start();
        ?>
                    <tr onclick="selectWardenRow(this)">
                        <td data-label="Student">
                            <div style="display:flex;align-items:flex-start;gap:10px;">
                                <span class="epass-avatar" style="flex-shrink:0;"><?php echo htmlspecialchars($initials); ?></span>
                                <div style="min-width:0;">
                                    <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($row['student_name']); ?></div>
                                    <div style="font-size:12px;color:var(--text-secondary);display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:2px;">
                                        <span><?php echo htmlspecialchars($row['reg_no']); ?></span>
                                        <?php if (!empty($row['room_no'])): ?>
                                            <span class="epass-badge epass-badge-neutral" style="font-size:11px;padding:2px 7px;">Room: <?php echo htmlspecialchars($row['room_no']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($row['address'])): ?>
                                        <div style="font-size:12px;color:var(--text-muted);margin-top:3px;line-height:1.35;">
                                            <i data-lucide="map-pin" style="width:12px;height:12px;vertical-align:-2px;"></i> <?php echo htmlspecialchars($row['address']); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td data-label="Reg No"><?php echo htmlspecialchars($row['reg_no']); ?></td>
                        <td data-label="Dept &amp; Year"><?php echo htmlspecialchars($row['department'] . " - Yr " . $row['current_year']); ?></td>
                        <td data-label="Advisor">
                            <?php if ($advisorName !== ''): ?>
                                <span style="font-weight:600;color:var(--text-heading);"><?php echo htmlspecialchars($advisorName); ?></span>
                            <?php else: ?>
                                <span class="muted-na">Not Assigned</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Purpose">
                            <?php
                            if (strpos((string)$row['purpose'], '[EMERGENCY]') !== false) {
                                echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> ' . htmlspecialchars($row['purpose']) . '</span>';
                            } else {
                                echo htmlspecialchars($row['purpose']);
                            }
                            ?>
                        </td>
                        <td data-label="Out &amp; Return">
                            <div style="display:flex;flex-direction:column;gap:3px;font-size:12.5px;">
                                <div><strong style="color:var(--text-secondary);">Out:</strong> <?php echo htmlspecialchars($row['out_date']) . " · " . safe_date('h:i A', $row['out_time']); ?></div>
                                <?php if (!empty($row['return_date'])): ?>
                                    <div><strong style="color:var(--text-secondary);">Return:</strong> <?php echo htmlspecialchars($row['return_date']) . (!empty($row['return_time']) ? " · " . safe_date('h:i A', $row['return_time']) : ''); ?></div>
                                <?php endif; ?>
                                <?php if ($durationBadge !== ''): ?>
                                    <div style="margin-top:2px;"><?php echo $durationBadge; ?></div>
                                <?php endif; ?>
                            </div>
                        </td>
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
        <?php
        return ob_get_clean();
    }
}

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
                $sql = "SELECT * FROM epass_hostel_request WHERE stu_hostel = 'Yes' AND stu_gender = ? AND warden_status = 0 AND hod_status = 0 AND cancel_status = 0";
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

                $advisorMap = epassLoadAdvisorMap($conn, $requests);
                ob_start();
                if (!$requests)
                    echo "<tr><td colspan='8' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending approvals found.</td></tr>";
                foreach ($requests as $row) {
                    echo epassRenderWardenRow($row, $advisorMap[(int)($row['cls_id'] ?? 0)] ?? '');
                }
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
        $conn->prepare("UPDATE epass_hostel_request SET warden_status=1, warden_remark=?, warden_action_date=? WHERE id=?")
            ->execute([$_POST['approve_remark'], $current_time, $_POST['approve_id']]);
    }

    /* Reject */
    if (isset($_POST['reject_id'])) {
        $conn->prepare("UPDATE epass_hostel_request SET warden_status=-1, rejected_reason=?, rejected_by='RT', warden_action_date=? WHERE id=?")
            ->execute([$_POST['reject_reason'], $current_time, $_POST['reject_id']]);
    }

    header("Location: warden_epass.php?filter_dept=" . ($_GET['filter_dept'] ?? '') . "&filter_year=" . ($_GET['filter_year'] ?? ''));
    exit;
}

/* ================= FILTERS & FETCH ================= */

$departments = [];
try {
    $dstmt = $conn->prepare("SELECT DISTINCT department FROM epass_hostel_request WHERE department IS NOT NULL AND department!='' ORDER BY department");
    $dstmt->execute();
    $departments = $dstmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    $departments = [];
}

$years = ['1', '2', '3', '4'];
$filter_dept = isset($_GET['filter_dept']) ? trim($_GET['filter_dept']) : '';
$filter_year = isset($_GET['filter_year']) ? trim($_GET['filter_year']) : '';
$track_date = $_GET['track_date'] ?? date('Y-m-d');

$sql = "SELECT * FROM epass_hostel_request WHERE stu_hostel='Yes' AND stu_gender=? AND warden_status=0 AND hod_status=0 AND cancel_status=0";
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
$maxId = $conn->query("SELECT MAX(id) FROM epass_hostel_request")->fetchColumn() ?: 0;

$active_tab = $_GET['tab'] ?? 'pending';
if (!in_array($active_tab, ['pending', 'late', 'arrival', 'history'], true)) {
    $active_tab = 'pending';
}

/* ================= LATE TRACKING (1 HR GRACE AFTER PROMISED RETURN) ================= */
$lateStmt = $conn->prepare("
    SELECT *,
           DATE_ADD(CONCAT(return_date, ' ', return_time), INTERVAL 1 HOUR) AS grace_deadline
    FROM epass_hostel_request
    WHERE stu_hostel = 'Yes'
      AND stu_gender = ?
      AND principal_status = 1
      AND cancel_status = 0
      AND final_verified_status > 0
      AND return_date IS NOT NULL
      AND return_time IS NOT NULL
      AND (
          (return_status = 1 AND return_actual_time > DATE_ADD(CONCAT(return_date, ' ', return_time), INTERVAL 1 HOUR))
          OR
          (return_status = 0 AND NOW() > DATE_ADD(CONCAT(return_date, ' ', return_time), INTERVAL 1 HOUR))
      )
    ORDER BY COALESCE(return_actual_time, NOW()) DESC, id DESC
");
$lateStmt->execute([$gender]);
$late_requests = $lateStmt->fetchAll(PDO::FETCH_ASSOC);
$late_count = count($late_requests);

/* ================= NEXT ARRIVAL TRACKING & PAST HISTORY ================= */
$today = date('Y-m-d');
$parseFilterDate = static function (?string $raw) use ($today): string {
    $val = trim((string)$raw);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : $today;
};

// Next Arrival Tracking (students expected to return in date range, default today)
$arrival_from = $parseFilterDate($_GET['arrival_from'] ?? $today);
$arrival_to   = $parseFilterDate($_GET['arrival_to'] ?? $today);
if ($arrival_from > $arrival_to) {
    [$arrival_from, $arrival_to] = [$arrival_to, $arrival_from];
}
$arrival_q = trim((string)($_GET['arrival_q'] ?? ''));
$arrSql = "SELECT * FROM epass_hostel_request
           WHERE stu_hostel = 'Yes'
             AND stu_gender = ?
             AND return_status = 0
             AND cancel_status = 0
             AND warden_status != -1
             AND advisor_status != -1
             AND hod_status != -1
             AND principal_status != -1
             AND return_date BETWEEN ? AND ?";
$arrParams = [$gender, $arrival_from, $arrival_to];
if ($arrival_q !== '') {
    $arrSql .= " AND (reg_no LIKE ? OR student_name LIKE ? OR department LIKE ? OR room_no LIKE ?)";
    $arrLike = '%' . $arrival_q . '%';
    array_push($arrParams, $arrLike, $arrLike, $arrLike, $arrLike);
}
$arrSql .= " ORDER BY return_date ASC, return_time ASC, id DESC LIMIT 100";
$arrStmt = $conn->prepare($arrSql);
$arrStmt->execute($arrParams);
$arrival_rows = $arrStmt->fetchAll(PDO::FETCH_ASSOC);
$arrival_count = count($arrival_rows);

// Past History (returned, rejected, or cancelled records in date range, default today)
$history_from = $parseFilterDate($_GET['history_from'] ?? $today);
$history_to   = $parseFilterDate($_GET['history_to'] ?? $today);
if ($history_from > $history_to) {
    [$history_from, $history_to] = [$history_to, $history_from];
}
$history_q = trim((string)($_GET['history_q'] ?? ''));
$histSql = "SELECT * FROM epass_hostel_request
            WHERE stu_hostel = 'Yes'
              AND stu_gender = ?
              AND (
                  return_status = 1
                  OR cancel_status = 1
                  OR warden_status = -1
                  OR advisor_status = -1
                  OR hod_status = -1
                  OR principal_status = -1
              )
              AND (
                  (return_date BETWEEN ? AND ?)
                  OR (DATE(return_actual_time) BETWEEN ? AND ?)
                  OR (out_date BETWEEN ? AND ?)
              )";
$histParams = [$gender, $history_from, $history_to, $history_from, $history_to, $history_from, $history_to];
if ($history_q !== '') {
    $histSql .= " AND (reg_no LIKE ? OR student_name LIKE ? OR department LIKE ? OR room_no LIKE ?)";
    $like = '%' . $history_q . '%';
    array_push($histParams, $like, $like, $like, $like);
}
$histSql .= " ORDER BY id DESC LIMIT 100";
$histStmt = $conn->prepare($histSql);
$histStmt->execute($histParams);
$history_rows = $histStmt->fetchAll(PDO::FETCH_ASSOC);
$advisorMap = epassLoadAdvisorMap($conn, $requests, $late_requests, $arrival_rows, $history_rows);

if (!function_exists('renderRtPassRows')) {
    function renderRtPassRows(array $rows, string $emptyMsg, array $advisorMap = []): void {
        if (!$rows) {
            echo "<tr><td colspan='6' style='text-align:center;padding:42px 20px;color:var(--text-muted);font-weight:600;'>" . htmlspecialchars($emptyMsg) . "</td></tr>";
            return;
        }
        foreach ($rows as $hr) {
            $h_init = strtoupper(substr(trim((string)$hr['student_name']), 0, 2));
            $advName = $advisorMap[(int)($hr['cls_id'] ?? 0)] ?? '';
            $promised_ts = (!empty($hr['return_date']) && !empty($hr['return_time'])) ? strtotime($hr['return_date'] . ' ' . $hr['return_time']) : 0;
            $grace_ts = $promised_ts ? ($promised_ts + 3600) : 0;
            $actual_ts = !empty($hr['return_actual_time']) ? strtotime($hr['return_actual_time']) : 0;
            ?>
            <tr>
                <td data-label="Student">
                    <div style="display:flex;align-items:center;gap:10px;">
                        <span class="epass-avatar"><?php echo htmlspecialchars($h_init); ?></span>
                        <div>
                            <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($hr['student_name']); ?></div>
                            <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($hr['reg_no']); ?> &middot; <?php echo htmlspecialchars($hr['department']); ?><?php if (!empty($hr['room_no'])): ?> &middot; Room: <?php echo htmlspecialchars($hr['room_no']); ?><?php endif; ?></div>
                            <?php if ($advName !== ''): ?>
                                <div style="font-size:11.5px;color:var(--text-secondary);margin-top:2px;"><strong>Advisor:</strong> <?php echo htmlspecialchars($advName); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </td>
                <td data-label="Purpose">
                    <div><?php echo htmlspecialchars($hr['purpose']); ?></div>
                    <?php if (!empty($hr['address'])): ?><div style="font-size:11.5px;color:var(--text-muted);"><?php echo htmlspecialchars($hr['address']); ?></div><?php endif; ?>
                </td>
                <td data-label="Outgoing Time">
                    <?php echo !empty($hr['out_going_time']) ? safe_date('d M Y, h:i A', $hr['out_going_time']) : '<span class="muted-na">Not Exited</span>'; ?>
                </td>
                <td data-label="Promised Return">
                    <?php echo $promised_ts ? (safe_date('d M Y', $hr['return_date']) . '<br><small style="color:var(--text-secondary);">' . safe_date('h:i A', $hr['return_time']) . '</small>') : '<span class="muted-na">N/A</span>'; ?>
                    <?php $hrDur = epassRenderDurationBadge($hr['out_date'] ?? '', $hr['out_time'] ?? '', $hr['return_date'] ?? '', $hr['return_time'] ?? ''); ?>
                    <?php if ($hrDur !== ''): ?><div><?php echo $hrDur; ?></div><?php endif; ?>
                </td>
                <td data-label="Came Inside Time">
                    <?php if ((int)$hr['return_status'] === 1 && $actual_ts): ?>
                        <span style="font-weight:600;color:var(--text-heading);"><?php echo safe_date('d M Y, h:i A', $hr['return_actual_time']); ?></span>
                    <?php else: ?>
                        <span class="muted-na">Not Returned</span>
                    <?php endif; ?>
                </td>
                <td data-label="Status">
                    <?php
                        if ((int)$hr['cancel_status'] === 1) {
                            echo '<span class="epass-badge epass-badge-waiting">Cancelled</span>';
                        } elseif ((int)$hr['warden_status'] === -1 || (int)$hr['advisor_status'] === -1 || (int)$hr['hod_status'] === -1 || (int)$hr['principal_status'] === -1) {
                            echo '<span class="epass-badge epass-badge-danger">Rejected</span>';
                        } elseif ((int)$hr['final_verified_status'] > 0) {
                            if ((int)$hr['return_status'] === 1) {
                                if ($grace_ts && $actual_ts > $grace_ts) {
                                    echo '<span class="epass-badge epass-badge-warning">Returned Late</span>';
                                } else {
                                    echo '<span class="epass-badge epass-badge-success">Returned On Time</span>';
                                }
                            } elseif ($grace_ts && time() > $grace_ts) {
                                echo '<span class="epass-badge epass-badge-danger">Still Outside (Late)</span>';
                            } else {
                                echo '<span class="epass-badge epass-badge-primary">Out on Pass</span>';
                            }
                        } elseif ((int)$hr['principal_status'] === 1) {
                            echo '<span class="epass-badge epass-badge-success">Approved (Not Exited)</span>';
                        } else {
                            echo '<span class="epass-badge epass-badge-warning">Pending Approval</span>';
                        }
                    ?>
                </td>
            </tr>
            <?php
        }
    }
}

/* ================= TRACK ================= */
$approved = [];
$rejected = [];
$showModal = false;
if (isset($_GET['track_date']) && !empty($_GET['track_date'])) {
    $showModal = true;
    $start = $track_date . " 00:00:00";
    $end = $track_date . " 23:59:59";
    $hist = $conn->prepare("SELECT * FROM epass_hostel_request WHERE stu_hostel='Yes' AND stu_gender=? AND warden_action_date BETWEEN ? AND ? AND cancel_status=0 ORDER BY warden_action_date DESC");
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
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js" defer></script>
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

        <nav class="epass-tabs" role="tablist" aria-label="RT Dashboard Sections" style="margin-bottom:20px;">
            <button type="button" class="epass-tab <?php echo $active_tab === 'pending' ? 'active' : ''; ?>" data-tab-target="pending" onclick="switchRtTab('pending', this)">
                <i data-lucide="clock-3"></i>
                <span>Pending Approvals</span>
                <span class="epass-tab-count"><?php echo $pending; ?></span>
            </button>
            <button type="button" class="epass-tab <?php echo $active_tab === 'late' ? 'active' : ''; ?>" data-tab-target="late" onclick="switchRtTab('late', this)">
                <i data-lucide="triangle-alert"></i>
                <span>Late Tracking</span>
                <span class="epass-tab-count"><?php echo $late_count; ?></span>
            </button>
            <button type="button" class="epass-tab <?php echo $active_tab === 'arrival' ? 'active' : ''; ?>" data-tab-target="arrival" onclick="switchRtTab('arrival', this)">
                <i data-lucide="calendar-check"></i>
                <span>Next Arrival Tracking</span>
                <span class="epass-tab-count"><?php echo $arrival_count; ?></span>
            </button>
            <button type="button" class="epass-tab <?php echo $active_tab === 'history' ? 'active' : ''; ?>" data-tab-target="history" onclick="switchRtTab('history', this)">
                <i data-lucide="layers"></i>
                <span>Past History</span>
            </button>
        </nav>

        <div id="rtPendingPanel" style="<?php echo $active_tab !== 'pending' ? 'display:none;' : ''; ?>">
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
                        <th>Advisor</th>
                        <th>Purpose</th>
                        <th>Out &amp; Return</th>
                        <th>Parent Contact</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="wardenTableBody">
                    <?php if (!$requests)
                        echo "<tr><td colspan='8' style='text-align:center;padding:48px 20px;color:var(--text-muted);font-weight:600;'>No pending approvals found.</td></tr>"; ?>
                    <?php foreach ($requests as $row) {
                        echo epassRenderWardenRow($row, $advisorMap[(int)($row['cls_id'] ?? 0)] ?? '');
                    } ?>
                </tbody>
            </table>
        </section>
        </div>

        <!-- LATE TRACKING PANEL -->
        <div id="rtLatePanel" style="<?php echo $active_tab !== 'late' ? 'display:none;' : ''; ?>">
            <section class="epass-card" style="margin-bottom:16px;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
                <div>
                    <h3 class="epass-card-title" style="margin:0 0 4px;"><i data-lucide="triangle-alert"></i> Late Return Tracking (1-Hour Grace Exceeded)</h3>
                    <p style="margin:0;font-size:13px;color:var(--text-secondary);">Students who returned after promised return time + 1 hour grace, or are still outside past their grace deadline.</p>
                </div>
                <span class="epass-badge epass-badge-danger">Late / Overdue: <?php echo $late_count; ?></span>
            </section>
            <section class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Dept &amp; Yr</th>
                            <th>Went Out</th>
                            <th>Promised Return (+1h Grace)</th>
                            <th>Actual Return / Status</th>
                            <th>Parent Contact</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$late_requests): ?>
                            <tr><td colspan="6" style="text-align:center;padding:42px 20px;color:var(--text-muted);font-weight:600;">No late or overdue hostel students!</td></tr>
                        <?php endif; ?>
                        <?php foreach ($late_requests as $lr):
                            $l_init = strtoupper(substr(trim($lr['student_name']), 0, 2));
                            $grace_ts = strtotime($lr['grace_deadline']);
                            $actual_ts = !empty($lr['return_actual_time']) ? strtotime($lr['return_actual_time']) : time();
                            $diff_sec = max(0, $actual_ts - $grace_ts);
                            $l_hrs = floor($diff_sec / 3600);
                            $l_mins = floor(($diff_sec % 3600) / 60);
                            $late_str = $l_hrs > 0 ? "{$l_hrs}h {$l_mins}m" : "{$l_mins}m";
                        ?>
                        <tr>
                            <td data-label="Student">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <span class="epass-avatar"><?php echo htmlspecialchars($l_init); ?></span>
                                    <div>
                                        <div style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($lr['student_name']); ?></div>
                                        <div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($lr['reg_no']); ?><?php if (!empty($lr['room_no'])): ?> &middot; Room: <?php echo htmlspecialchars($lr['room_no']); ?><?php endif; ?></div>
                                    </div>
                                </div>
                            </td>
                            <td data-label="Dept &amp; Yr">
                                <div><?php echo htmlspecialchars($lr['department']); ?> &middot; <?php echo htmlspecialchars($lr['current_year']); ?> Yr</div>
                                <?php $lrAdv = $advisorMap[(int)($lr['cls_id'] ?? 0)] ?? ''; if ($lrAdv !== ''): ?>
                                    <div style="font-size:11.5px;color:var(--text-secondary);margin-top:2px;"><strong>Advisor:</strong> <?php echo htmlspecialchars($lrAdv); ?></div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Went Out"><?php echo safe_date('d M, h:i A', $lr['out_going_time']); ?></td>
                            <td data-label="Promised Return">
                                <div><?php echo safe_date('d M, Y', $lr['return_date']) . ' &middot; ' . safe_date('h:i A', $lr['return_time']); ?></div>
                                <div style="font-size:11.5px;color:var(--text-muted);">Grace until: <?php echo date('d M, h:i A', $grace_ts); ?></div>
                                <?php echo epassRenderDurationBadge($lr['out_date'] ?? '', $lr['out_time'] ?? '', $lr['return_date'] ?? '', $lr['return_time'] ?? ''); ?>
                            </td>
                            <td data-label="Actual Return">
                                <?php if ((int)$lr['return_status'] === 1): ?>
                                    <div style="font-weight:700;color:var(--text-heading);"><?php echo safe_date('d M, h:i A', $lr['return_actual_time']); ?></div>
                                    <span class="epass-badge epass-badge-warning" style="margin-top:4px;"><i data-lucide="clock-3"></i> Returned Late by <?php echo $late_str; ?></span>
                                <?php else: ?>
                                    <span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> Still Outside (Overdue <?php echo $late_str; ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Parent Contact">
                                <div class="warden-contacts">
                                    <?php if (!empty($lr['student_father_no']) && $lr['student_father_no'] != 'Number Not Updated'): ?>
                                        <a href="tel:<?php echo htmlspecialchars($lr['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($lr['student_father_no']); ?></a>
                                    <?php endif; ?>
                                    <?php if (!empty($lr['mother_no']) && $lr['mother_no'] != 'Number Not Updated'): ?>
                                        <a href="tel:<?php echo htmlspecialchars($lr['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($lr['mother_no']); ?></a>
                                    <?php endif; ?>
                                    <?php if (!empty($lr['changed_number'])): ?>
                                        <a href="tel:<?php echo htmlspecialchars($lr['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($lr['changed_number']); ?></a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        </div>

        <!-- NEXT ARRIVAL TRACKING PANEL -->
        <div id="rtArrivalPanel" style="<?php echo $active_tab !== 'arrival' ? 'display:none;' : ''; ?>">
            <section class="epass-card warden-toolbar">
                <form method="GET" class="warden-filters" style="width:100%;">
                    <input type="hidden" name="tab" value="arrival">
                    <div class="warden-filter-group" style="flex:1;min-width:220px;">
                        <label class="warden-filter-label" for="arrivalQInput">Search Expected Arrivals</label>
                        <div class="epass-input-wrap">
                            <span class="epass-input-icon"><i data-lucide="search"></i></span>
                            <input type="text" id="arrivalQInput" name="arrival_q" class="epass-input" value="<?php echo htmlspecialchars($arrival_q); ?>" placeholder="Type Reg No, Student Name, Dept, or Room No..." oninput="filterRtArrivalTable()">
                        </div>
                    </div>
                    <div class="warden-filter-group">
                        <label class="warden-filter-label" for="arrivalFromInput">From Date</label>
                        <input type="date" id="arrivalFromInput" name="arrival_from" class="epass-input" value="<?php echo htmlspecialchars($arrival_from); ?>" onchange="this.form.submit()">
                    </div>
                    <div class="warden-filter-group">
                        <label class="warden-filter-label" for="arrivalToInput">To Date</label>
                        <input type="date" id="arrivalToInput" name="arrival_to" class="epass-input" value="<?php echo htmlspecialchars($arrival_to); ?>" onchange="this.form.submit()">
                    </div>
                    <div class="warden-filter-group" style="align-self:flex-end;">
                        <button type="button" onclick="downloadArrivalPDF()" class="epass-btn epass-btn-secondary"><i data-lucide="file-down"></i> Download PDF</button>
                    </div>
                    <?php if ($arrival_q !== '' || $arrival_from !== $today || $arrival_to !== $today): ?>
                    <div class="warden-filter-group" style="align-self:flex-end;">
                        <a href="warden_epass.php?tab=arrival" class="epass-btn epass-btn-secondary">Reset</a>
                    </div>
                    <?php endif; ?>
                </form>
            </section>
            <section class="epass-table-wrap" id="arrivalReportContent">
                <div id="arrivalPdfHeader" style="display:none;padding:0 0 12px;border-bottom:2px solid #7f1d1d;margin-bottom:14px;">
                    <div style="font-size:18px;font-weight:700;color:#7f1d1d;">Grace College of Engineering</div>
                    <div style="font-size:14px;font-weight:700;color:#111827;margin-top:2px;"><?php echo htmlspecialchars($warden_role); ?> &mdash; Next Arrival Tracking Report</div>
                    <div style="font-size:12px;color:#4b5563;margin-top:6px;">
                        <strong>RT:</strong> <?php echo htmlspecialchars($warden_name); ?> &nbsp;&middot;&nbsp;
                        <strong>From:</strong> <?php echo htmlspecialchars($arrival_from); ?> &nbsp;&middot;&nbsp;
                        <strong>To:</strong> <?php echo htmlspecialchars($arrival_to); ?> &nbsp;&middot;&nbsp;
                        <strong>Total Expected Arrivals:</strong> <?php echo $arrival_count; ?> &nbsp;&middot;&nbsp;
                        <strong>Generated:</strong> <?php echo date('d M Y, h:i A'); ?>
                    </div>
                </div>
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Purpose</th>
                            <th>Outgoing Time</th>
                            <th>Promised Return</th>
                            <th>Came Inside Time</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="rtArrivalTableBody">
                        <?php renderRtPassRows($arrival_rows, 'No expected arrivals found for the selected date range.', $advisorMap); ?>
                    </tbody>
                </table>
            </section>
        </div>

        <!-- PAST HISTORY SEARCH PANEL -->
        <div id="rtHistoryPanel" style="<?php echo $active_tab !== 'history' ? 'display:none;' : ''; ?>">
            <section class="epass-card warden-toolbar">
                <form method="GET" class="warden-filters" style="width:100%;">
                    <input type="hidden" name="tab" value="history">
                    <div class="warden-filter-group" style="flex:1;min-width:220px;">
                        <label class="warden-filter-label" for="historyQInput">Search Student Past E-Pass History</label>
                        <div class="epass-input-wrap">
                            <span class="epass-input-icon"><i data-lucide="search"></i></span>
                            <input type="text" id="historyQInput" name="history_q" class="epass-input" value="<?php echo htmlspecialchars($history_q); ?>" placeholder="Type Reg No, Student Name, Dept, or Room No..." oninput="filterRtHistoryTable()">
                        </div>
                    </div>
                    <div class="warden-filter-group">
                        <label class="warden-filter-label" for="historyFromInput">From Date</label>
                        <input type="date" id="historyFromInput" name="history_from" class="epass-input" value="<?php echo htmlspecialchars($history_from); ?>" onchange="this.form.submit()">
                    </div>
                    <div class="warden-filter-group">
                        <label class="warden-filter-label" for="historyToInput">To Date</label>
                        <input type="date" id="historyToInput" name="history_to" class="epass-input" value="<?php echo htmlspecialchars($history_to); ?>" onchange="this.form.submit()">
                    </div>
                    <?php if ($history_q !== '' || $history_from !== $today || $history_to !== $today): ?>
                    <div class="warden-filter-group" style="align-self:flex-end;">
                        <a href="warden_epass.php?tab=history" class="epass-btn epass-btn-secondary">Reset</a>
                    </div>
                    <?php endif; ?>
                </form>
            </section>
            <section class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Purpose</th>
                            <th>Outgoing Time</th>
                            <th>Promised Return</th>
                            <th>Came Inside Time</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="rtHistoryTableBody">
                        <?php renderRtPassRows($history_rows, 'No past hostel e-pass records found.', $advisorMap); ?>
                    </tbody>
                </table>
            </section>
        </div>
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
                    $yrLabel = epassFormatStudentYear($a['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($a['student_name']) . "</strong> (" . htmlspecialchars($a['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Remark: " . htmlspecialchars($a['warden_remark'] ?? 'Approved') . "</span></div>";
                }
                if (!$approved) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
                <p style="color:var(--danger);font-weight:700;margin:16px 0 8px;">Rejected (<?php echo count($rejected); ?>)</p>
                <?php
                foreach ($rejected as $r) {
                    $p_display = (strpos($r['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($r['purpose']) . "</strong>" : htmlspecialchars($r['purpose']);
                    $yrLabel = epassFormatStudentYear($r['current_year'] ?? 0);
                    $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                    echo "<div class='track-item'><strong>" . htmlspecialchars($r['student_name']) . "</strong> (" . htmlspecialchars($r['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Reason: " . htmlspecialchars($r['rejected_reason'] ?? 'Rejected') . "</span></div>";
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
                <span>Developed by <strong>R. Mohanprashad</strong>, <strong>A. Sherwin</strong>, <strong>M. Harishkumar</strong>, <strong>S. Grasan Mahil Raj</strong> <span class="epass-footer-batch">(2023&ndash;2027 Batch &middot; AI &amp; DS)</span> &middot; Tested by <strong>Karthikeyan T</strong>, <strong>Akash</strong> <span class="epass-footer-batch">(2025&ndash;2029 Batch &middot; B.Tech AI &amp; DS)</span></span>
            </div>
        </div>
    </footer>
</div>

<script>
function switchRtTab(tab, btn) {
    const p = document.getElementById('rtPendingPanel');
    const l = document.getElementById('rtLatePanel');
    const a = document.getElementById('rtArrivalPanel');
    const h = document.getElementById('rtHistoryPanel');
    if (p) p.style.display = (tab === 'pending') ? '' : 'none';
    if (l) l.style.display = (tab === 'late') ? '' : 'none';
    if (a) a.style.display = (tab === 'arrival') ? '' : 'none';
    if (h) h.style.display = (tab === 'history') ? '' : 'none';
    const tabsEl = document.querySelector('.epass-tabs');
    if (tabsEl) {
        const target = btn || tabsEl.querySelector('.epass-tab[data-tab-target="' + tab + '"]');
        if (target) {
            tabsEl.querySelectorAll('.epass-tab').forEach(t => t.classList.remove('active'));
            target.classList.add('active');
            if (typeof window.epassUpdateTabIndicator === 'function') {
                window.epassUpdateTabIndicator(tabsEl);
            }
        }
    }
}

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

function filterRtArrivalTable() {
    const q = (document.getElementById('arrivalQInput')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#rtArrivalTableBody tr').forEach(tr => {
        if (!q) { tr.style.display = ''; return; }
        tr.style.display = tr.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
}

function filterRtHistoryTable() {
    const q = (document.getElementById('historyQInput')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#rtHistoryTableBody tr').forEach(tr => {
        if (!q) { tr.style.display = ''; return; }
        tr.style.display = tr.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
}

function downloadArrivalPDF() {
    const source = document.getElementById('arrivalReportContent');
    if (!source) return;
    if (typeof html2pdf !== 'function') {
        window.print();
        return;
    }
    const wrapper = document.createElement('div');
    wrapper.style.cssText = 'background:#ffffff;padding:16px 18px;width:100%;box-sizing:border-box;color:#111827;';
    const clone = source.cloneNode(true);
    clone.classList.remove('epass-table-wrap');
    clone.style.cssText = 'background:#ffffff;border:none;box-shadow:none;border-radius:0;overflow:visible;margin:0;padding:0;width:100%;';
    clone.querySelectorAll('tbody tr').forEach(tr => {
        if (tr.style.display === 'none') tr.remove();
    });
    const hdr = clone.querySelector('#arrivalPdfHeader');
    if (hdr) hdr.style.display = 'block';
    const tbl = clone.querySelector('table');
    if (tbl) {
        tbl.style.cssText = 'width:100%;border-collapse:collapse;font-size:12px;margin:0;';
        tbl.querySelectorAll('th, td').forEach(cell => {
            cell.style.padding = '9px 10px';
            cell.style.border = '1px solid #e5e7eb';
            cell.style.textAlign = 'left';
            cell.style.verticalAlign = 'middle';
        });
        tbl.querySelectorAll('th').forEach(th => {
            th.style.background = '#fdf2f4';
            th.style.color = '#7f1d1d';
            th.style.fontWeight = '700';
        });
    }
    wrapper.appendChild(clone);
    const fromVal = document.getElementById('arrivalFromInput')?.value || '<?php echo date("Y-m-d"); ?>';
    const toVal = document.getElementById('arrivalToInput')?.value || '<?php echo date("Y-m-d"); ?>';
    html2pdf().set({
        margin: [0.35, 0.35, 0.35, 0.35],
        filename: 'Next_Arrival_Tracking_' + fromVal + '_to_' + toVal + '.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, scrollX: 0, scrollY: 0, backgroundColor: '#ffffff' },
        jsPDF: { unit: 'in', format: 'a4', orientation: 'landscape' }
    }).from(wrapper).save();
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
