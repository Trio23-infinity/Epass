<?php
ini_set('session.gc_maxlifetime', 86400);
ini_set('session.cookie_lifetime', 86400);
session_set_cookie_params(86400);
session_start();
require_once "config/db.php";
date_default_timezone_set('Asia/Kolkata');

/* ================= AJAX HANDLER ================= */
if (isset($_GET['ajax_action'])) {
    header('Content-Type: application/json');
    if ($_GET['ajax_action'] === 'check_updates' && !empty($_SESSION['advisor_id'])) {
        try {
            $faculty_id = $_SESSION['advisor_id'];
            $stmt = $conn->prepare("SELECT cls_id FROM erp_faculty WHERE f_id = ?");
            $stmt->execute([$faculty_id]);
            $faculty = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if($faculty) {
                $cls_id = $faculty['cls_id'];
                
                // Get pending students
                $unionSql = epassUnionSubquery();
                $q = $conn->prepare("SELECT * FROM $unionSql AS r WHERE cls_id = ? AND advisor_status = 0 AND hod_status = 0 AND cancel_status = 0 AND ((LOWER(TRIM(stu_hostel))='yes' AND warden_status=1) OR LOWER(TRIM(stu_hostel))!='yes') ORDER BY applied_at DESC, id DESC");
                $q->execute([$cls_id]);
                $students = $q->fetchAll(PDO::FETCH_ASSOC);
                
                $max_id = 0;
                foreach($students as $s) if($s['id'] > $max_id) $max_id = $s['id'];
                $count = count($students);

                // Build Pending HTML
                ob_start();
                if(!$students){ ?>
                    <tr><td colspan="6" style="text-align:center; padding:48px 20px; color:var(--text-muted); font-weight:600;">No pending students</td></tr>
                <?php } else {
                    foreach($students as $row){
                        $initials = strtoupper(substr(trim($row['student_name']), 0, 2));
                ?>
                    <tr>
                        <td data-label="Student">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                <span style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($row['student_name']); ?></span>
                            </div>
                        </td>
                        <td data-label="Reg"><?php echo htmlspecialchars($row['reg_no']); ?></td>
                        <td data-label="Purpose">
                            <?php 
                                if(strpos($row['purpose'], '[EMERGENCY]') !== false) {
                                    echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> '.htmlspecialchars($row['purpose']).'</span>';
                                } else {
                                    echo htmlspecialchars($row['purpose']);
                                }
                            ?>
                        </td>
                        <td data-label="Out Time"><?php echo htmlspecialchars($row['out_date'])." · ".date('h:i A', strtotime($row['out_time'])); ?>
                            <?php if (!empty($row['return_date'])): ?>
                                <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($row['return_date']) . (!empty($row['return_time']) ? " · " . date('h:i A', strtotime($row['return_time'])) : ''); ?></div>
                                <div><?php echo epassRenderDurationBadge($row['out_date'] ?? '', $row['out_time'] ?? '', $row['return_date'] ?? '', $row['return_time'] ?? ''); ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Parent Contacts">
                            <div class="adv-contacts">
                                <?php if(!empty($row['student_father_no']) && $row['student_father_no'] != 'Number Not Updated'){ ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($row['student_father_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">F: N/A</span>
                                <?php } ?>
                                <?php if(!empty($row['mother_no']) && $row['mother_no'] != 'Number Not Updated'){ ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($row['mother_no']); ?></a>
                                <?php } else { ?>
                                    <span class="muted-na">M: N/A</span>
                                <?php } ?>
                                <?php if(!empty($row['changed_number'])){ ?>
                                    <a href="tel:<?php echo htmlspecialchars($row['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($row['changed_number']); ?></a>
                                <?php } ?>
                            </div>
                        </td>
                        <td data-label="Action">
                            <div class="adv-actions">
                                <?php $compId = htmlspecialchars($row['req_table'] . ':' . $row['id']); ?>
                                <button type="button" class="epass-btn epass-btn-success epass-btn-sm" onclick="openApprove('<?php echo $compId; ?>')"><i data-lucide="check"></i> Approve</button>
                                <button type="button" class="epass-btn epass-btn-danger epass-btn-sm" onclick="openReject('<?php echo $compId; ?>')"><i data-lucide="x"></i> Reject</button>
                            </div>
                        </td>
                    </tr>
                <?php } }
                $pending_html = ob_get_clean();

                // Get cancellations
                $qc = $conn->prepare("SELECT * FROM $unionSql AS r WHERE cls_id = ? AND cancel_status = 1 AND (advisor_student_cancellation_response IS NULL OR advisor_student_cancellation_response = '') ORDER BY applied_at DESC, id DESC");
                $qc->execute([$cls_id]);
                $cancelled = $qc->fetchAll(PDO::FETCH_ASSOC);

                ob_start();
                if($cancelled){ ?>
                    <h3 class="epass-card-title" style="margin-top:24px;"><i data-lucide="ban"></i> Student Cancellation Status</h3>
                    <div class="epass-table-wrap">
                    <table class="epass-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Reg</th>
                                <th>Purpose</th>
                                <th>Applied Date</th>
                                <th>Cancel Reason</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="cancelledTableBody">
                            <?php foreach($cancelled as $c){ ?>
                            <tr>
                                <td data-label="Name" style="font-weight:700;"><?php echo htmlspecialchars($c['student_name']); ?></td>
                                <td data-label="Reg"><?php echo htmlspecialchars($c['reg_no']); ?></td>
                                <td data-label="Purpose"><?php echo htmlspecialchars($c['purpose']); ?></td>
                                <td data-label="Applied Date"><?php echo date('d M, Y', strtotime($c['applied_at'])); ?></td>
                                <td data-label="Cancel Reason" style="color:var(--danger);font-style:italic;"><?php echo htmlspecialchars($c['cancel_reason']); ?></td>
                                <td data-label="Action">
                                    <form method="POST">
                                        <input type="hidden" name="noted_cancel_id" value="<?php echo htmlspecialchars($c['req_table'] . ':' . $c['id']); ?>">
                                        <button class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="check"></i> Noted</button>
                                    </form>
                                </td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                    </div>
                <?php }
                $cancel_html = ob_get_clean();

                echo json_encode([
                    'max_id' => (int)$max_id,
                    'count' => (int)$count,
                    'pending_html' => $pending_html,
                    'cancel_html' => $cancel_html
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
if(isset($_GET['logout'])){
    session_destroy();
    header("Location: advisor_epass.php");
    exit;
}

/* ================= LOGIN ================= */
if (empty($_SESSION['advisor_id'])) {
    header("Location: index.php");
    exit;
}


/* ================= FETCH FACULTY ================= */
$faculty_id = $_SESSION['advisor_id'];

$stmt=$conn->prepare("SELECT f_fname,f_lname,cls_id FROM erp_faculty WHERE f_id=?");
$stmt->execute([$faculty_id]);
$faculty=$stmt->fetch(PDO::FETCH_ASSOC);
if(!$faculty) die("Invalid Faculty ID");

$cls_id=$faculty['cls_id'];

$class_stmt=$conn->prepare("SELECT cls_dept,cls_sem FROM erp_class WHERE cls_id=?");
$class_stmt->execute([$cls_id]);
$class=$class_stmt->fetch(PDO::FETCH_ASSOC);

$dept=$class['cls_dept'];
$sem=$class['cls_sem'];

if(in_array($sem,[1,2])) $year="1st Year";
elseif(in_array($sem,[3,4])) $year="2nd Year";
elseif(in_array($sem,[5,6])) $year="3rd Year";
elseif(in_array($sem,[7,8])) $year="4th Year";
else $year="";

/* ================= ACTION ================= */
if($_SERVER["REQUEST_METHOD"]=="POST"){

$current_time=date("Y-m-d H:i:s");

/* APPROVE */
if(isset($_POST['approve_id'])){
[$tbl, $reqId] = epassSplitCompositeId($_POST['approve_id']);
$conn->prepare("UPDATE {$tbl} 
SET advisor_status=1,
advisor_remark=?,
advisor_action_date=? 
WHERE id=?")
->execute([$_POST['approve_remark'],$current_time,$reqId]);
}

/* REJECT */
if(isset($_POST['reject_id'])){
[$tbl, $reqId] = epassSplitCompositeId($_POST['reject_id']);
$conn->prepare("UPDATE {$tbl} 
SET advisor_status=-1,
rejected_reason=?,
rejected_by='Advisor',
advisor_action_date=? 
WHERE id=?")
->execute([$_POST['reject_reason'],$current_time,$reqId]);
}

/* NOTED CANCELLATION */
if(isset($_POST['noted_cancel_id'])){
[$tbl, $reqId] = epassSplitCompositeId($_POST['noted_cancel_id']);
$conn->prepare("UPDATE {$tbl} 
SET advisor_student_cancellation_response='Noted'
WHERE id=?")
->execute([$reqId]);
}

header("Location: advisor_epass.php");
exit;
}

$unionSql = epassUnionSubquery();

/* ================= FETCH PENDING ================= */
$stmt=$conn->prepare("
SELECT * FROM $unionSql AS r 
WHERE cls_id=? 
AND advisor_status=0 
AND hod_status=0 
AND cancel_status=0 
AND ((LOWER(TRIM(stu_hostel))='yes' AND warden_status=1) OR LOWER(TRIM(stu_hostel))!='yes') 
ORDER BY id DESC
");
$stmt->execute([$cls_id]);
$students=$stmt->fetchAll(PDO::FETCH_ASSOC);
$pending=count($students);

$maxId = 0;
if($students){
    foreach($students as $s) if($s['id'] > $maxId) $maxId = $s['id'];
}


/* ================= FETCH CANCELLED ================= */
$stmt=$conn->prepare("
SELECT * FROM $unionSql AS r 
WHERE cls_id=? 
AND cancel_status=1 
AND (advisor_student_cancellation_response IS NULL OR advisor_student_cancellation_response = '') 
ORDER BY id DESC
");
$stmt->execute([$cls_id]);
$cancelled=$stmt->fetchAll(PDO::FETCH_ASSOC);

/* ================= FETCH COMPLETED (TODAY) ================= */
$stmt=$conn->prepare("
SELECT * FROM $unionSql AS r 
WHERE cls_id=? 
AND advisor_status!=0 
AND advisor_student_cancellation_response IS NULL
AND DATE(advisor_action_date)=? 
ORDER BY advisor_action_date DESC
");
$stmt->execute([$cls_id, date("Y-m-d")]);

/* ================= TRACK ================= */
$approved=[];
$rejected=[];
$showModal=false;

if(isset($_GET['track_date']) && $_GET['track_date']!=""){
$date=$_GET['track_date'];
$showModal=true;

$hist=$conn->prepare("
SELECT * FROM $unionSql AS r
WHERE cls_id=?
AND DATE(advisor_action_date)=?
AND advisor_status!=0
ORDER BY advisor_action_date DESC
");
$hist->execute([$cls_id,$date]);
$data=$hist->fetchAll(PDO::FETCH_ASSOC);

foreach($data as $row){
if($row['advisor_status']==1) $approved[]=$row;
if($row['advisor_status']==-1) $rejected[]=$row;
}
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advisor Dashboard — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .adv-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .adv-main { flex: 1; }
        .adv-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }
        .adv-search { flex: 1; min-width: 220px; max-width: 420px; }
        .adv-track-form {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 4px 8px;
        }
        .adv-track-form input[type="date"] {
            border: 0;
            background: transparent;
            color: var(--text-primary);
            font-family: inherit;
            font-size: 13.5px;
            font-weight: 600;
            outline: none;
        }
        .adv-contacts {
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
        .adv-actions { display: flex; gap: 8px; flex-wrap: wrap; }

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
            .adv-search { max-width: 100%; width: 100%; }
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
            .adv-actions { width: 100%; }
            .adv-actions .epass-btn { flex: 1; }
        }
    </style>
</head>
<body>
<div class="adv-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="advisor_epass.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <a href="gate_report.php?type=advisor&name=<?php echo urlencode($faculty['f_fname'].' '.$faculty['f_lname']); ?>" class="epass-btn epass-btn-secondary epass-btn-sm">
                    <i data-lucide="chart-column"></i>
                    <span>View Reports</span>
                </a>
                <?php if (!empty($_SESSION['hod_id'])): ?>
                <a href="hod_epass.php" class="epass-btn epass-btn-ghost epass-btn-sm">
                    <i data-lucide="shield-check"></i>
                    <span>HOD View</span>
                </a>
                <?php endif; ?>
                <a href="?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                    <i data-lucide="log-out"></i>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </header>

    <main class="adv-main epass-container">
        <div class="epass-page-header">
            <div class="epass-page-title-wrap">
                <div class="epass-heading-icon"><i data-lucide="users-round"></i></div>
                <div>
                    <h1 class="epass-page-title">Advisor Dashboard</h1>
                    <p class="epass-page-subtitle"><?php echo htmlspecialchars($faculty['f_fname']." ".$faculty['f_lname']); ?> &middot; <?php echo htmlspecialchars($dept." Advisor - ".$year); ?></p>
                </div>
            </div>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-warning" id="pendingBadge">Pending: <?php echo $pending; ?></span>
                <form method="GET" class="adv-track-form">
                    <i data-lucide="calendar-days" style="width:16px;height:16px;color:var(--primary);"></i>
                    <input type="date" name="track_date" value="<?php echo htmlspecialchars($_GET['track_date'] ?? date('Y-m-d')); ?>" required>
                    <button type="submit" class="epass-btn epass-btn-primary epass-btn-sm" style="min-height:32px;padding:4px 10px;">Track</button>
                </form>
            </div>
        </div>

        <nav class="epass-tabs" role="tablist">
            <button type="button" class="epass-tab active" onclick="switchAdvTab('pending')">
                <i data-lucide="clock-3"></i>
                <span>Pending</span>
                <span class="epass-tab-badge"><?php echo $pending; ?></span>
            </button>
            <button type="button" class="epass-tab" onclick="switchAdvTab('cancelled')">
                <i data-lucide="ban"></i>
                <span>Cancelled</span>
                <span class="epass-tab-badge"><?php echo count($cancelled); ?></span>
            </button>
            <button type="button" class="epass-tab" onclick="document.getElementById('trackModal').style.display='flex'">
                <i data-lucide="layers"></i>
                <span>Tracking</span>
            </button>
        </nav>

        <div class="adv-toolbar">
            <div class="epass-input-wrap adv-search">
                <span class="epass-input-icon"><i data-lucide="search"></i></span>
                <input type="text" id="advisorSearch" class="epass-input" placeholder="Search student name, reg no, purpose..." oninput="filterAdvTable()">
            </div>
        </div>

        <div id="advPendingPanel" class="epass-tab-panel">
            <div class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Reg</th>
                            <th>Purpose</th>
                            <th>Outgoing Time</th>
                            <th>Parent Mobile Number</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="pendingTableBody">
                        <?php if(!$students){ ?>
                            <tr><td colspan="6" style="text-align:center; padding:48px 20px; color:var(--text-muted); font-weight:600;">No pending students</td></tr>
                        <?php } ?>
                        <?php foreach($students as $row){
                            $initials = strtoupper(substr(trim($row['student_name']), 0, 2));
                        ?>
                        <tr>
                            <td data-label="Student">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <span class="epass-avatar"><?php echo htmlspecialchars($initials); ?></span>
                                    <span style="font-weight:700;color:var(--text-heading);"><?php echo htmlspecialchars($row['student_name']); ?></span>
                                </div>
                            </td>
                            <td data-label="Reg"><?php echo htmlspecialchars($row['reg_no']); ?></td>
                            <td data-label="Purpose">
                                <?php 
                                    if(strpos($row['purpose'], '[EMERGENCY]') !== false) {
                                        echo '<span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> '.htmlspecialchars($row['purpose']).'</span>';
                                    } else {
                                        echo htmlspecialchars($row['purpose']);
                                    }
                                ?>
                            </td>
                            <td data-label="Out Time"><?php echo htmlspecialchars($row['out_date'])." · ".date('h:i A', strtotime($row['out_time'])); ?>
                                <?php if (!empty($row['return_date'])): ?>
                                    <div style="font-size:12px;color:var(--text-secondary);margin-top:2px;">Return: <?php echo htmlspecialchars($row['return_date']) . (!empty($row['return_time']) ? " · " . date('h:i A', strtotime($row['return_time'])) : ''); ?></div>
                                    <div><?php echo epassRenderDurationBadge($row['out_date'] ?? '', $row['out_time'] ?? '', $row['return_date'] ?? '', $row['return_time'] ?? ''); ?></div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Parent Contacts">
                                <div class="adv-contacts">
                                    <?php if(!empty($row['student_father_no']) && $row['student_father_no'] != 'Number Not Updated'){ ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['student_father_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> F: <?php echo htmlspecialchars($row['student_father_no']); ?></a>
                                    <?php } else { ?>
                                        <span class="muted-na">F: N/A</span>
                                    <?php } ?>
                                    <?php if(!empty($row['mother_no']) && $row['mother_no'] != 'Number Not Updated'){ ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['mother_no']); ?>" class="epass-phone-link"><i data-lucide="phone"></i> M: <?php echo htmlspecialchars($row['mother_no']); ?></a>
                                    <?php } else { ?>
                                        <span class="muted-na">M: N/A</span>
                                    <?php } ?>
                                    <?php if(!empty($row['changed_number'])){ ?>
                                        <a href="tel:<?php echo htmlspecialchars($row['changed_number']); ?>" class="epass-phone-link alt"><i data-lucide="phone"></i> Alt: <?php echo htmlspecialchars($row['changed_number']); ?></a>
                                    <?php } ?>
                                </div>
                            </td>
                            <td data-label="Action">
                                <div class="adv-actions">
                                    <?php $compId = htmlspecialchars($row['req_table'] . ':' . $row['id']); ?>
                                    <button type="button" class="epass-btn epass-btn-success epass-btn-sm" onclick="openApprove('<?php echo $compId; ?>')"><i data-lucide="check"></i> Approve</button>
                                    <button type="button" class="epass-btn epass-btn-danger epass-btn-sm" onclick="openReject('<?php echo $compId; ?>')"><i data-lucide="x"></i> Reject</button>
                                </div>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="cancellationContainer" class="epass-tab-panel">
            <?php if($cancelled){ ?>
            <h3 class="epass-card-title" style="margin-top:24px;"><i data-lucide="ban"></i> Student Cancellation Status</h3>
            <div class="epass-table-wrap">
                <table class="epass-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Reg</th>
                            <th>Purpose</th>
                            <th>Applied Date</th>
                            <th>Cancel Reason</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="cancelledTableBody">
                        <?php foreach($cancelled as $c){ ?>
                        <tr>
                            <td data-label="Name" style="font-weight:700;"><?php echo htmlspecialchars($c['student_name']); ?></td>
                            <td data-label="Reg"><?php echo htmlspecialchars($c['reg_no']); ?></td>
                            <td data-label="Purpose"><?php echo htmlspecialchars($c['purpose']); ?></td>
                            <td data-label="Applied Date"><?php echo date('d M, Y', strtotime($c['applied_at'])); ?></td>
                            <td data-label="Cancel Reason" style="color:var(--danger);font-style:italic;"><?php echo htmlspecialchars($c['cancel_reason']); ?></td>
                            <td data-label="Action">
                                <form method="POST">
                                    <input type="hidden" name="noted_cancel_id" value="<?php echo htmlspecialchars($c['req_table'] . ':' . $c['id']); ?>">
                                    <button class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="check"></i> Noted</button>
                                </form>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>
    </main>

    <!-- TRACK MODAL -->
    <div class="epass-modal-overlay" id="trackModal" style="<?php echo $showModal ? 'display:flex;' : ''; ?>">
        <div class="epass-modal-card" style="max-width:540px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;">
                <h3 style="margin:0;color:var(--text-heading);display:flex;align-items:center;gap:8px;"><i data-lucide="layers"></i> Tracking: <?php echo date('d M Y', strtotime($date ?? 'today')); ?></h3>
                <button onclick="copyTrack()" class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="clipboard-list"></i> Copy</button>
            </div>
            <div id="trackContent" style="max-height:380px;overflow-y:auto;margin-bottom:16px;">
                <p style="color:var(--success);font-weight:700;margin:0 0 8px;">Approved (<?php echo count($approved); ?>)</p>
                <?php
                    foreach($approved as $a) {
                        $p_display = (strpos($a['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($a['purpose']) . "</strong>" : htmlspecialchars($a['purpose']);
                        $yrLabel = epassFormatStudentYear($a['current_year'] ?? 0);
                        $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                        echo "<div class='track-item'><strong>" . htmlspecialchars($a['student_name']) . "</strong> (" . htmlspecialchars($a['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Remark: " . htmlspecialchars($a['advisor_remark'] ?? 'Approved') . "</span></div>";
                    }
                    if(!$approved) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
                <p style="color:var(--danger);font-weight:700;margin:16px 0 8px;">Rejected (<?php echo count($rejected); ?>)</p>
                <?php
                    foreach($rejected as $r) {
                        $p_display = (strpos($r['purpose'], '[EMERGENCY]') !== false) ? "<strong style='color:var(--danger);'>" . htmlspecialchars($r['purpose']) . "</strong>" : htmlspecialchars($r['purpose']);
                        $yrLabel = epassFormatStudentYear($r['current_year'] ?? 0);
                        $yrText = $yrLabel !== '' ? " &middot; " . htmlspecialchars($yrLabel) : "";
                        echo "<div class='track-item'><strong>" . htmlspecialchars($r['student_name']) . "</strong> (" . htmlspecialchars($r['reg_no']) . "$yrText)<br><span style='color:var(--text-secondary);font-size:12.5px;'>Purpose: $p_display &middot; Reason: " . htmlspecialchars($r['rejected_reason'] ?? 'Rejected') . "</span></div>";
                    }
                    if(!$rejected) echo "<div style='color:var(--text-muted);font-size:13px;padding:6px 0;'>None</div>";
                ?>
            </div>
            <button onclick="window.location='advisor_epass.php?faculty_id=<?php echo $faculty_id; ?>'" class="epass-btn epass-btn-primary" style="width:100%;">Close</button>
        </div>
    </div>

    <!-- APPROVE MODAL -->
    <div class="epass-modal-overlay" id="approveModal">
        <div class="epass-modal-card">
            <h3 style="color:var(--success);margin:0 0 12px;display:flex;align-items:center;gap:8px;"><i data-lucide="circle-check"></i> Approve E-Pass</h3>
            <form method="POST" id="approveForm">
                <input type="hidden" name="approve_id" id="approve_id">
                <label style="font-size:13px;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:6px;">Select Remark</label>
                <select name="approve_dropdown" id="approve_dropdown" class="epass-select" onchange="toggleOther('approve')">
                    <option value="Informed to father">Informed to father</option>
                    <option value="Informed to mother">Informed to mother</option>
                    <option value="Informed to guardian">Informed to guardian</option>
                    <option value="Contacted via message">Contacted via message</option>
                    <option value="Other">Other</option>
                </select>
                <input type="text" name="approve_other" id="approve_other" class="epass-input" placeholder="Type other message..." style="margin-top:10px;display:none;">
                <input type="hidden" name="approve_remark" id="approve_remark_final">
                <div style="display:flex;gap:10px;margin-top:20px;">
                    <button type="button" onclick="closeModal('approveModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="button" onclick="submitApprove()" class="epass-btn epass-btn-success" style="flex:1;"><i data-lucide="check"></i> Save Here</button>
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
                <label style="font-size:13px;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:6px;">Select Reason</label>
                <select name="reject_dropdown" id="reject_dropdown" class="epass-select" onchange="toggleOther('reject')">
                    <option value="No Responce">No Responce</option>
                    <option value="No ID Card">No ID Card</option>
                    <option value="Improper Hair">Improper Hair</option>
                    <option value="Other">Other</option>
                </select>
                <input type="text" name="reject_other" id="reject_other" class="epass-input" placeholder="Type reason..." style="margin-top:10px;display:none;">
                <input type="hidden" name="reject_reason" id="reject_reason_final">
                <div style="display:flex;gap:10px;margin-top:20px;">
                    <button type="button" onclick="closeModal('rejectModal')" class="epass-btn epass-btn-secondary" style="flex:1;">Cancel</button>
                    <button type="button" onclick="submitReject()" class="epass-btn epass-btn-danger-solid" style="flex:1;"><i data-lucide="x"></i> Save Here</button>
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
function switchAdvTab(tab) {
    const p = document.getElementById('advPendingPanel');
    const c = document.getElementById('cancellationContainer');
    if (tab === 'cancelled') {
        if (p) p.style.display = 'none';
        if (c) c.style.display = 'block';
    } else {
        if (p) p.style.display = 'block';
        if (c) c.style.display = 'block';
    }
}

function filterAdvTable() {
    const q = (document.getElementById('advisorSearch')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#pendingTableBody tr').forEach(tr => {
        if (!q) { tr.style.display = ''; return; }
        tr.style.display = tr.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
}

function openApprove(id){
    document.getElementById("approveModal").style.display="flex";
    document.getElementById("approve_id").value=id;
}
function openReject(id){
    document.getElementById("rejectModal").style.display="flex";
    document.getElementById("reject_id").value=id;
}
function closeModal(mid){
    document.getElementById(mid).style.display="none";
}
function toggleOther(type){
    let dropdown = document.getElementById(type + "_dropdown");
    let otherBox = document.getElementById(type + "_other");
    if(!dropdown || !otherBox) return;
    if(dropdown.value === "Other"){
        otherBox.style.display = "block";
        otherBox.required = true;
    } else {
        otherBox.style.display = "none";
        otherBox.required = false;
    }
}
function submitApprove(){
    let dropdown = document.getElementById("approve_dropdown");
    let other = document.getElementById("approve_other");
    let final = document.getElementById("approve_remark_final");
    if(dropdown.value === "Other"){
        if(other.value.trim() === ""){ alert("Please enter other remark"); return; }
        final.value = other.value;
    } else {
        final.value = dropdown.value;
    }
    document.getElementById("approveForm").submit();
}
function submitReject(){
    let dropdown = document.getElementById("reject_dropdown");
    let other = document.getElementById("reject_other");
    let final = document.getElementById("reject_reason_final");
    if(dropdown.value === "Other"){
        if(other.value.trim() === ""){ alert("Please enter other reason"); return; }
        final.value = other.value;
    } else {
        final.value = dropdown.value;
    }
    document.getElementById("rejectForm").submit();
}
function closeTrack(){
    window.location="advisor_epass.php?faculty_id=<?php echo $faculty_id; ?>";
}
function copyTrack(){
    let text=document.getElementById("trackContent").innerText;
    navigator.clipboard.writeText(text);
    alert("Copied");
}
<?php if($showModal){ ?>
document.getElementById("trackModal").style.display="flex";
<?php } ?>

let currentMaxId = <?php echo $maxId; ?>;
let currentCount = <?php echo $pending; ?>;
let pollPaused = false;

function checkUpdates() {
    if (pollPaused) return;
    fetch('?ajax_action=check_updates')
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            if (data.max_id > currentMaxId || data.count !== currentCount || data.pending_html) {
                if (document.getElementById('pendingBadge'))
                    document.getElementById('pendingBadge').innerText = "Pending: " + data.count;
                if (document.getElementById('pendingTableBody'))
                    document.getElementById('pendingTableBody').innerHTML = data.pending_html;
                if (document.getElementById('cancellationContainer'))
                    document.getElementById('cancellationContainer').innerHTML = data.cancel_html;
                filterAdvTable();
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
