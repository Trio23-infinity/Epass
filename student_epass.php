<?php
ini_set('session.gc_maxlifetime', 86400);
ini_set('session.cookie_lifetime', 86400);
session_set_cookie_params(86400);
session_start();
require_once "config/db.php";
date_default_timezone_set("Asia/Kolkata");

function getStudentDept($student) {
    $regno = $student['stu_regno'] ?? '';
    if (strlen($regno) >= 9) {
        $branchCode = substr($regno, 6, 3);
        $mapping = [
            '243' => 'AI&DS',
            '104' => 'CSE',
            '105' => 'EEE',
            '106' => 'ECE',
            '114' => 'MECH',
            '103' => 'CIVIL',
            '631' => 'MBA',
            '405' => 'M.E. Computer Engineering',
            '401' => 'M.E. Applied Electronic Engineering',
            '411' => 'M.E. Power System and Engineering'
        ];
        if (isset($mapping[$branchCode])) {
            return $mapping[$branchCode];
        }
    }
    return !empty($student['stu_dept']) ? $student['stu_dept'] : 'Unknown';
}

function safe_date($format, $time_str) {
    if (empty($time_str)) return '';
    $ts = is_numeric($time_str) ? $time_str : strtotime($time_str);
    return $ts !== false ? date($format, $ts) : '';
}

function formatFacultyFullName(array $row): string {
    $full = trim(($row['f_fname'] ?? '') . ' ' . ($row['f_lname'] ?? ''));
    return preg_replace('/\s+/', ' ', $full);
}

function getEpassApproverNames(PDO $conn, array $request): array {
    $isFemale = strcasecmp(trim((string)($request['stu_gender'] ?? '')), 'Female') === 0;
    $rtFacultyId = $isFemale ? 'GCOE214' : 'GCOE111';
    $clsId = (int)($request['cls_id'] ?? 0);
    $yr = trim((string)($request['current_year'] ?? ''));
    $dept = ($yr === 'I' || $yr === '1') ? 'H&S' : trim((string)($request['department'] ?? ''));
    $normDept = strtoupper(str_replace(['&', ' '], '', $dept));

    $cacheKey = $clsId . '|' . $normDept . '|' . $rtFacultyId;
    if (
        isset($_SESSION['approver_names_cache'][$cacheKey]) &&
        (time() - ($_SESSION['approver_names_cache'][$cacheKey]['ts'] ?? 0)) < 600
    ) {
        return $_SESSION['approver_names_cache'][$cacheKey]['data'];
    }

    $names = [
        'warden' => '',
        'advisor' => '',
        'hod' => '',
        'principal' => '',
    ];

    try {
        // Single query to fetch RT, Advisor(s), HOD, Head Warden, and Principal at once
        $stmt = $conn->prepare(
            "SELECT f_id, f_fname, f_lname, f_designation, f_dept, f_role, cls_id
             FROM erp_faculty
             WHERE f_id != 'TESTEPASS'
               AND LOWER(TRIM(COALESCE(f_status, ''))) = 'active'
               AND (
                   f_id IN (?, 'headwarden')
                   OR cls_id = ?
                   OR f_designation IN ('Principal', 'HOD', 'Head warden', 'Deputy Warden')
                   OR f_role = 1
               )
             ORDER BY f_id ASC"
        );
        $stmt->execute([$rtFacultyId, $clsId]);

        $isHostelReq = strtolower(trim((string)($request['stu_hostel'] ?? ''))) === 'yes';
        $isBoysHostel = $isHostelReq && !$isFemale;
        $advList = [];
        $hodFallback = '';
        $headWardenName = '';
        $principalName = '';
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $full = formatFacultyFullName($row);
            if ($full === '') continue;

            $desig = trim((string)($row['f_designation'] ?? ''));
            $fid = trim((string)($row['f_id'] ?? ''));
            if ($names['warden'] === '' && strtoupper($fid) === $rtFacultyId) {
                $names['warden'] = $full;
            }
            if ($clsId > 0 && (int)($row['cls_id'] ?? 0) === $clsId) {
                $advList[] = $full;
            }
            if ($headWardenName === '' && ($fid === 'headwarden' || strcasecmp($desig, 'Head warden') === 0 || strcasecmp($desig, 'Deputy Warden') === 0)) {
                $headWardenName = $full;
            }
            if ($principalName === '' && $desig === 'Principal') {
                $principalName = $full;
            }
            if ($normDept !== '' && ($desig === 'HOD' || (int)($row['f_role'] ?? 0) === 1)) {
                $rowNormDept = strtoupper(str_replace(['&', ' '], '', (string)($row['f_dept'] ?? '')));
                if ($rowNormDept === $normDept) {
                    if ($desig === 'HOD' && $names['hod'] === '') {
                        $names['hod'] = $full;
                    } elseif ($hodFallback === '') {
                        $hodFallback = $full;
                    }
                }
            }
        }
        $names['principal'] = $isBoysHostel ? $headWardenName : $principalName;

        if (!empty($advList)) {
            $names['advisor'] = implode(', ', $advList);
        }
        if ($names['hod'] === '' && $hodFallback !== '') {
            $names['hod'] = $hodFallback;
        }

        $_SESSION['approver_names_cache'][$cacheKey] = [
            'ts' => time(),
            'data' => $names,
        ];
    } catch (Throwable $e) {
        // Gracefully fall back to empty names if lookup fails
    }

    return $names;
}

function renderTimelineItems(array $request, bool $is_hostel, array $approvers, string $submittedLabel = 'Done'): void {
    $stages = [];
    if ($is_hostel) {
        $stages[] = [
            'label' => 'RT',
            'faculty' => $approvers['warden'] ?? '',
            'done' => ($request['warden_status'] == 1),
            'rej' => ($request['warden_status'] == -1),
            'pend' => ($request['warden_status'] == 0),
        ];
    }
    $stages[] = [
        'label' => 'Advisor',
        'faculty' => $approvers['advisor'] ?? '',
        'done' => ($request['advisor_status'] == 1),
        'rej' => ($request['advisor_status'] == -1),
        'pend' => ($request['advisor_status'] == 0 && (!$is_hostel || $request['warden_status'] == 1)),
    ];
    $stages[] = [
        'label' => 'HOD',
        'faculty' => $approvers['hod'] ?? '',
        'done' => ($request['hod_status'] == 1),
        'rej' => ($request['hod_status'] == -1),
        'pend' => ($request['hod_status'] == 0 && $request['advisor_status'] == 1),
    ];
    $isBoysHostel = $is_hostel && strcasecmp(trim((string)($request['stu_gender'] ?? '')), 'Male') === 0;
    $stages[] = [
        'label' => $isBoysHostel ? 'Deputy Warden' : 'Principal',
        'faculty' => $approvers['principal'] ?? '',
        'done' => ($request['principal_status'] == 1),
        'rej' => ($request['principal_status'] == -1),
        'pend' => ($request['principal_status'] == 0 && $request['hod_status'] == 1),
    ];
    ?>
    <div class="stu-tl-item is-done">
        <div class="stu-tl-dot"><i data-lucide="check"></i></div>
        <div class="stu-tl-body">
            <div class="stu-tl-info">
                <span class="stu-tl-name">Submitted</span>
                <?php if (!empty($request['student_name'])): ?>
                    <span class="stu-tl-faculty"><i data-lucide="user"></i> Submitted by <?= htmlspecialchars($request['student_name']) ?></span>
                <?php endif; ?>
            </div>
            <span class="epass-badge epass-badge-success"><i data-lucide="circle-check"></i> <?= htmlspecialchars($submittedLabel) ?></span>
        </div>
    </div>

    <?php foreach ($stages as $st):
        $done = $st['done'];
        $rej = $st['rej'];
        $pend = $st['pend'];
        $itemClass = $done ? 'is-done' : ($rej ? 'is-rej' : ($pend ? 'is-pend' : 'is-wait'));
        $dotIcon = $done ? 'check' : ($rej ? 'x' : ($pend ? 'clock-3' : 'circle'));
        $badgeClass = $done ? 'epass-badge-success' : ($rej ? 'epass-badge-danger' : ($pend ? 'epass-badge-warning' : 'epass-badge-waiting'));
        $badgeText = $done ? 'Approved' : ($rej ? 'Rejected' : ($pend ? 'Pending' : 'Waiting'));
        $facPrefix = $done ? 'Approved by' : ($rej ? 'Rejected by' : 'Waiting for');
        $facIcon = $done ? 'user-check' : ($rej ? 'user-x' : 'clock-3');
    ?>
    <div class="stu-tl-item <?= $itemClass ?>">
        <div class="stu-tl-dot"><i data-lucide="<?= $dotIcon ?>"></i></div>
        <div class="stu-tl-body">
            <div class="stu-tl-info">
                <span class="stu-tl-name"><?= htmlspecialchars($st['label']) ?></span>
                <?php if (!empty($st['faculty'])): ?>
                    <span class="stu-tl-faculty"><i data-lucide="<?= $facIcon ?>"></i> <?= $facPrefix ?> <?= htmlspecialchars($st['faculty']) ?></span>
                <?php endif; ?>
            </div>
            <span class="epass-badge <?= $badgeClass ?>"><?= $badgeText ?></span>
        </div>
    </div>
    <?php endforeach;
}

/* ================= AJAX HANDLER ================= */
if (isset($_GET['ajax_action'])) {
    header('Content-Type: application/json');
    if ($_GET['ajax_action'] === 'check_updates' && isset($_SESSION['student_regno'])) {
        try {
            $regno = $_SESSION['student_regno'];
            $is_hostel_sess = !empty($_SESSION['student_is_hostel']);
            $req_table = $is_hostel_sess ? 'epass_hostel_request' : 'erp_epass_requests';
            $q = $conn->prepare("SELECT * FROM {$req_table} WHERE reg_no = ? ORDER BY id DESC LIMIT 1");
            $q->execute([$regno]);
            $request = $q->fetch(PDO::FETCH_ASSOC);

            $status_hash = '';
            $status_html = '';

            if ($request) {
                $expiry_time = strtotime($request['out_date'] . ' ' . $request['out_time']) + 3600;
                $is_expired = ($request['principal_status'] == 1 && time() > $expiry_time) ? 1 : 0;
                $status_hash = $request['warden_status'].'_'.$request['advisor_status'].'_'.$request['hod_status'].'_'.$request['principal_status'].'_'.$request['cancel_status'].'_'.($request['final_verified_status'] ?? 0).'_'.$is_expired;
                
                // Helper variables for HTML generation
                $is_hostel = ($request['stu_hostel'] == 'Yes');
                $rejected = ($request['warden_status'] == -1 || $request['advisor_status'] == -1 || $request['hod_status'] == -1 || $request['principal_status'] == -1);
                $active = ($request['cancel_status'] == 0 && ($request['final_verified_status'] ?? 0) == 0 && !$is_expired);
                
                ob_start(); ?>
                <?php if($rejected){
                    $rej_by = "Staff"; $rej_reason = "Rejected";
                    if($request['warden_status'] == -1) { $rej_by = "RT"; $rej_reason = $request['rejected_reason']; }
                    elseif($request['advisor_status'] == -1) { $rej_by = "Advisor"; $rej_reason = $request['rejected_reason']; }
                    elseif($request['hod_status'] == -1) { $rej_by = "HOD"; $rej_reason = $request['rejected_reason']; }
                    elseif($request['principal_status'] == -1) { $rej_by = ($is_hostel && strcasecmp(trim((string)($request['stu_gender'] ?? '')), 'Male') === 0) ? "Deputy Warden" : "Principal"; $rej_reason = $request['rejected_reason']; }
                ?>
                <div class="stu-reject-banner">
                    <div class="stu-reject-title"><i data-lucide="circle-x"></i> Rejected by: <?= htmlspecialchars($rej_by) ?></div>
                    <div class="stu-reject-reason"><strong>Reason:</strong> <?= htmlspecialchars($rej_reason ?? '') ?></div>
                </div>
                <?php } ?>

                <?php if(!$active || $rejected){ ?>
                <div class="epass-card stu-apply-card">
                    <h2 class="epass-card-title"><i data-lucide="square-pen"></i> Apply for E-Pass</h2>
                    <form method="POST" onsubmit="return validateApplication()">
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="calendar-days"></i> Departure &amp; Reason</div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Out Date</label>
                                    <input type="date" class="epass-input" name="date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Out Time</label>
                                    <input type="time" class="epass-input" name="time" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="briefcase-business"></i> Purpose of Leave</label>
                                    <select class="epass-select" name="purpose_type" id="purposeSelect" onchange="toggleOtherPurpose()" required>
                                        <option value="" disabled selected>Select Reason</option>
                                        <option value="Semester Study Holiday">Semester Study Holiday</option>
                                        <option value="Sem Leave">Sem Leave</option>
                                        <option value="Sick">Sick</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                            </div>
                            <div class="stu-field" id="otherPurposeGroup" style="display: none; margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="file-text"></i> Describe Reason</label>
                                <textarea class="epass-textarea" name="purpose_other" id="purposeOther" placeholder="Enter your specific reason for leave..."></textarea>
                            </div>
                        </div>
                        <?php if ($is_hostel_sess): ?>
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="building-2"></i> Hostel &amp; Return Details <span style="font-size:12px;font-weight:600;color:#dc2626;margin-left:6px;">(* Mandatory)</span></div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="bed-double"></i> Room No. <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="text" class="epass-input" name="room_no" placeholder="e.g. B-204" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Return Date <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="date" class="epass-input" name="return_date" min="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Return Time <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="time" class="epass-input" name="return_time" required>
                                </div>
                            </div>
                            <div class="stu-field" style="margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="map-pin"></i> Address <span style="color:#dc2626;font-weight:700;">*</span></label>
                                <textarea class="epass-textarea" name="address" rows="2" placeholder="Enter destination / home address..." required></textarea>
                            </div>
                        </div>
                        <?php endif; ?>
                        <label class="stu-emergency-toggle">
                            <input type="checkbox" name="emergency" id="emergencyCheck">
                            <span class="stu-emergency-box"><i data-lucide="triangle-alert"></i> This is an Emergency Request</span>
                        </label>
                        <button type="submit" name="apply" class="epass-btn epass-btn-primary stu-submit-btn"><i data-lucide="square-pen"></i> Submit E-Pass Request</button>
                    </form>
                </div>
                <?php } else { ?>
                <div class="stu-two-col">
                    <div class="epass-card">
                        <h3 class="epass-card-title"><i data-lucide="file-text"></i> Current Request</h3>
                        <div class="stu-detail-list">
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="briefcase-business"></i> Reason</span><span class="stu-detail-v"><?= htmlspecialchars($request['purpose'] ?? '') ?></span></div>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="calendar-days"></i> Out Date</span><span class="stu-detail-v"><?= htmlspecialchars($request['out_date'] ?? '') ?></span></div>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="clock-3"></i> Out Time</span><span class="stu-detail-v"><?= htmlspecialchars($request['out_time'] ?? '') ?></span></div>
                            <?php if ($is_hostel): ?>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="bed-double"></i> Room No.</span><span class="stu-detail-v"><?= htmlspecialchars($request['room_no'] ?? '') ?></span></div>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="map-pin"></i> Address</span><span class="stu-detail-v"><?= htmlspecialchars($request['address'] ?? '') ?></span></div>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="calendar-days"></i> Return Date</span><span class="stu-detail-v"><?= htmlspecialchars(safe_date('d M, Y', $request['return_date'] ?? '')) ?></span></div>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="clock-3"></i> Return Time</span><span class="stu-detail-v"><?= htmlspecialchars(safe_date('h:i A', $request['return_time'] ?? '')) ?></span></div>
                            <?php $stuDur = epassRenderDurationBadge($request['out_date'] ?? '', $request['out_time'] ?? '', $request['return_date'] ?? '', $request['return_time'] ?? ''); if ($stuDur !== ''): ?>
                            <div class="stu-detail-row"><span class="stu-detail-k"><i data-lucide="calendar-range"></i> Duration</span><span class="stu-detail-v"><?= $stuDur ?></span></div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if($request['principal_status'] != 1): ?>
                        <form method="POST" id="cancelPendingForm" style="margin-top: 20px;">
                            <input type="hidden" name="cancel" value="1">
                            <input type="hidden" name="cancel_reason" id="actualCancelReason" value="Cancelled by Student">
                            <button type="button" onclick="document.getElementById('confirmCancelModal').style.display='flex';" class="epass-btn epass-btn-danger" style="width: 100%;">
                                <i data-lucide="ban"></i> Cancel Request
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <div class="epass-card">
                        <h3 class="epass-card-title"><i data-lucide="network"></i> Approval Timeline</h3>
                        <div class="stu-timeline">
                            <?php renderTimelineItems($request, (bool)$is_hostel, getEpassApproverNames($conn, $request), 'Completed'); ?>
                        </div>
                    </div>
                </div>
                <?php }
                $status_html = ob_get_clean();
            } else {
                $status_hash = 'no_request';
                ob_start(); ?>
                <div class="epass-card stu-apply-card">
                    <h2 class="epass-card-title"><i data-lucide="square-pen"></i> Apply for E-Pass</h2>
                    <form method="POST" onsubmit="return validateApplication()">
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="calendar-days"></i> Departure &amp; Reason</div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Out Date</label>
                                    <input type="date" class="epass-input" name="date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Out Time</label>
                                    <input type="time" class="epass-input" name="time" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="briefcase-business"></i> Purpose of Leave</label>
                                    <select class="epass-select" name="purpose_type" id="purposeSelect" onchange="toggleOtherPurpose()" required>
                                        <option value="" disabled selected>Select Reason</option>
                                        <option value="Semester Study Holiday">Semester Study Holiday</option>
                                        <option value="Sem Leave">Sem Leave</option>
                                        <option value="Sick">Sick</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                            </div>
                            <div class="stu-field" id="otherPurposeGroup" style="display: none; margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="file-text"></i> Describe Reason</label>
                                <textarea class="epass-textarea" name="purpose_other" id="purposeOther" placeholder="Enter your specific reason for leave..."></textarea>
                            </div>
                        </div>
                        <?php if ($is_hostel_sess): ?>
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="building-2"></i> Hostel &amp; Return Details <span style="font-size:12px;font-weight:600;color:#dc2626;margin-left:6px;">(* Mandatory)</span></div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="bed-double"></i> Room No. <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="text" class="epass-input" name="room_no" placeholder="e.g. B-204" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Return Date <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="date" class="epass-input" name="return_date" min="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Return Time <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="time" class="epass-input" name="return_time" required>
                                </div>
                            </div>
                            <div class="stu-field" style="margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="map-pin"></i> Address <span style="color:#dc2626;font-weight:700;">*</span></label>
                                <textarea class="epass-textarea" name="address" rows="2" placeholder="Enter destination / home address..." required></textarea>
                            </div>
                        </div>
                        <?php endif; ?>
                        <label class="stu-emergency-toggle">
                            <input type="checkbox" name="emergency" id="emergencyCheck">
                            <span class="stu-emergency-box"><i data-lucide="triangle-alert"></i> This is an Emergency Request</span>
                        </label>
                        <button type="submit" name="apply" class="epass-btn epass-btn-primary stu-submit-btn"><i data-lucide="square-pen"></i> Submit E-Pass Request</button>
                    </form>
                </div>
                <?php $status_html = ob_get_clean();
            }
            echo json_encode(['status_hash' => $status_hash, 'status_html' => $status_html]);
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

/* ================= LOGOUT LOGIC ================= */
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: student_epass.php");
    exit();
}

$error = "";

/* ================= LOGIN LOGIC ================= */
$is_logged_in = isset($_SESSION['student_regno']) || isset($_SESSION['user_id']);

if (!$is_logged_in) {
    header("Location: index.php");
    exit();
}

if ($is_logged_in) {
    $reg_no = $_SESSION['student_regno'] ?? $_SESSION['user_id'];
    /* ================= FETCH STUDENT ================= */
    $stmt = $conn->prepare("SELECT s.* FROM erp_student s LEFT JOIN erp_class c ON s.cls_id = c.cls_id WHERE (s.stu_regno = ? OR s.stu_id = ?) ORDER BY COALESCE(c.cls_acdstyr, 0) DESC, CASE WHEN LOWER(TRIM(COALESCE(s.stu_status,''))) IN ('discontinued','dropout') THEN 1 ELSE 0 END ASC, CASE WHEN LOWER(TRIM(COALESCE(s.stu_status,''))) = 'active' THEN 0 ELSE 1 END ASC, s.cls_id DESC LIMIT 1");
    $stmt->execute([$reg_no, $reg_no]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$student) { session_destroy(); header("Location: student_epass.php"); exit(); }
    $reg_no = !empty($student['stu_regno']) ? $student['stu_regno'] : $student['stu_id'];
    $_SESSION['student_regno'] = $reg_no;

    /* ================= SYNC DEPARTMENT ================= */
    $mapped_dept = getStudentDept($student);
    if (!empty($mapped_dept)) {
        $upd = $conn->prepare("UPDATE erp_epass_requests SET department = ? WHERE reg_no = ? AND department != ?");
        $upd->execute([$mapped_dept, $reg_no, $mapped_dept]);
    }

    /* ================= FETCH CLASS ================= */
    $classStmt = $conn->prepare("SELECT * FROM erp_class WHERE cls_id = ?");
    $classStmt->execute([$student['cls_id']]);
    $class = $classStmt->fetch(PDO::FETCH_ASSOC);

    if (!$class) { die("Class not found."); }

    /* ================= SEM & YEAR ================= */
    $current_sem = (int)$class['cls_sem'];
    $current_year = ceil($current_sem / 2);
    $course = $class['cls_course'];
    $is_hostel = strtolower(trim($student['stu_hostel'] ?? '')) === "yes";
    $_SESSION['student_is_hostel'] = $is_hostel;
    $req_table = $is_hostel ? 'epass_hostel_request' : 'erp_epass_requests';

    /* ================= SYNC PENDING REQUEST CLASS & SEMESTER ================= */
    $syncClsId = (int)($student['cls_id'] ?? 0);
    if ($syncClsId > 0) {
        $syncStmt = $conn->prepare("
            UPDATE {$req_table}
            SET cls_id = ?, department = ?, course = ?, current_year = ?, current_sem = ?
            WHERE reg_no = ?
              AND advisor_status = 0
              AND hod_status = 0
              AND cancel_status = 0
              AND (
                  cls_id != ?
                  OR department != ?
                  OR course != ?
                  OR current_year != ?
                  OR current_sem != ?
              )
        ");
        $syncStmt->execute([
            $syncClsId, $mapped_dept, $course, $current_year, $current_sem,
            $reg_no,
            $syncClsId, $mapped_dept, $course, $current_year, $current_sem,
        ]);
    }
}

/* ================= APPLY LOGIC (IF LOGGED IN) ================= */
if($is_logged_in && isset($_POST['apply'])){
    $date = $_POST['date'];
    $purpose_type = $_POST['purpose_type'];
    $purpose_other = $_POST['purpose_other'];
    $time = $_POST['time'];

    $final_purpose = ($purpose_type === 'Other') ? $purpose_other : $purpose_type;

    if(strtotime($date) < strtotime(date('Y-m-d'))){
        $_SESSION['msg'] = "Past dates are not allowed!";
        $_SESSION['type'] = "danger";
        header("Location: student_epass.php");
        exit;
    }

    $room_no = trim($_POST['room_no'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $return_date = trim($_POST['return_date'] ?? '');
    $return_time = trim($_POST['return_time'] ?? '');

    if ($is_hostel) {
        if ($room_no === '' || $address === '' || $return_date === '' || $return_time === '') {
            $_SESSION['msg'] = "Please fill Room No, Address, Return Date, and Return Time.";
            $_SESSION['type'] = "danger";
            header("Location: student_epass.php");
            exit;
        }
        if (strtotime($return_date) < strtotime($date) || ($return_date === $date && strtotime("$return_date $return_time") < strtotime("$date $time"))) {
            $_SESSION['msg'] = "Return date/time cannot be earlier than Out date/time!";
            $_SESSION['type'] = "danger";
            header("Location: student_epass.php");
            exit;
        }
    }

    $is_emergency = isset($_POST['emergency']) ? true : false;
    if (!$is_hostel && !$is_emergency) {
        $out_timestamp = strtotime($date . ' ' . $time);
        $current_timestamp = time();
        $four_hours_later = $current_timestamp + (4 * 3600);
        if ($out_timestamp < $four_hours_later) {
            $applied_time = date('h:i A', $current_timestamp);
            $required_time = date('h:i A', $out_timestamp - (4 * 3600));
            $_SESSION['msg'] = "Day scholars cannot apply within 4 hours of departure. You applied at $applied_time. For a $time departure, you should have applied by $required_time.";
            $_SESSION['type'] = "danger";
            header("Location: student_epass.php");
            exit;
        }
    }

    if ($is_hostel && !$is_emergency) {
        $deadline_timestamp = strtotime($date . ' 21:30:00') - (24 * 3600);
        if (time() > $deadline_timestamp) {
            $applied_time = date('d M, h:i A');
            $deadline_str = date('d M, 09:30 PM', $deadline_timestamp);
            $_SESSION['msg'] = "Hostel students must apply by 9:30 PM of the previous day. You applied at $applied_time. For a departure on ".safe_date('d M', $date).", you should have applied by $deadline_str.";
            $_SESSION['type'] = "danger";
            header("Location: student_epass.php");
            exit;
        }
    }
    
    $final_purpose = $is_emergency ? "[EMERGENCY] " . $final_purpose : $final_purpose;
    $f_no = $student['stu_fmobile'] ?? '';
    $m_no = $student['stu_mmobile'] ?? '';
    $c_no = $_POST['changed_number'] ?? null;

    $check = $conn->prepare("SELECT id FROM {$req_table} WHERE reg_no = ? AND cancel_status = 0 AND principal_status = 0 AND warden_status != -1 AND advisor_status != -1 AND hod_status != -1 LIMIT 1");
    $check->execute([$reg_no]);

    if($check->fetch()){
        $_SESSION['msg'] = "You already have active request!";
        $_SESSION['type'] = "danger";
    } else {
        $applied_at = date("Y-m-d H:i:s");
        $stu_gender = $student['stu_gender'] ?? '';
        $stu_hostel = $student['stu_hostel'] ?? '';
        $stu_dept = getStudentDept($student);
        if ($is_hostel) {
            $insert = $conn->prepare("INSERT INTO epass_hostel_request (reg_no, cls_id, student_name, stu_gender, stu_hostel, room_no, address, department, course, current_year, current_sem, purpose, out_date, out_time, return_date, return_time, student_father_no, mother_no, changed_number, applied_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $insert->execute([$reg_no, $student['cls_id'], $student['stu_fname']." ".$student['stu_lname'], $stu_gender, $stu_hostel, $room_no, $address, $stu_dept, $course, $current_year, $current_sem, $final_purpose, $date, $time, $return_date, $return_time, $f_no, $m_no, $c_no, $applied_at]);
        } else {
            $insert = $conn->prepare("INSERT INTO erp_epass_requests (reg_no, cls_id, student_name, stu_gender, stu_hostel, department, course, current_year, current_sem, purpose, out_date, out_time, student_father_no, mother_no, changed_number, applied_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $insert->execute([$reg_no, $student['cls_id'], $student['stu_fname']." ".$student['stu_lname'], $stu_gender, $stu_hostel, $stu_dept, $course, $current_year, $current_sem, $final_purpose, $date, $time, $f_no, $m_no, $c_no, $applied_at]);
        }
        $_SESSION['msg'] = "Request Submitted Successfully!";
        $_SESSION['type'] = "success";
    }
    header("Location: student_epass.php");
    exit();
}

/* ================= CANCEL LOGIC ================= */
if($is_logged_in && isset($_POST['cancel'])){
    $reason = $_POST['cancel_reason'];
    $update = $conn->prepare("UPDATE {$req_table} SET cancel_status = 1, cancel_reason = ? WHERE reg_no = ? AND cancel_status = 0");
    $update->execute([$reason,$reg_no]);
    $_SESSION['msg'] = "Request Cancelled!";
    $_SESSION['type'] = "danger";
    header("Location: student_epass.php");
    exit();
}

/* ================= STATUS TRACKING ================= */
$request = null;
$is_expired = false;
$rejected = false;
$rejected_by = "";
$rejected_reason = "";
$active = false;

if ($is_logged_in) {
    $stmt = $conn->prepare("SELECT * FROM {$req_table} WHERE reg_no = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$reg_no]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($request && $request['principal_status'] == 1 && $request['cancel_status'] == 0) {
        $expiry_time = strtotime($request['out_date'] . ' ' . $request['out_time']) + 3600;
        if (time() > $expiry_time) { $is_expired = true; }
    }

    if(isset($_POST['dismiss_approval']) && isset($_POST['req_id'])){
        $_SESSION['dismissed_request_'.$_POST['req_id']] = true;
        header("Location: student_epass.php");
        exit();
    }

    if (isset($_POST['dismiss_approved_pass']) && isset($_POST['req_id'])) {
        $update = $conn->prepare("UPDATE {$req_table} SET cancel_status = 1, cancel_reason = 'User re-applied after approval' WHERE id = ?");
        $update->execute([$_POST['req_id']]);
        $_SESSION['msg'] = "Previous E-Pass cancelled. You can apply again.";
        $_SESSION['type'] = "success";
        header("Location: student_epass.php");
        exit();
    }

    if($request && $request['hod_status'] == 1){
        $request['advisor_status'] = 1;
        $request['warden_status'] = 1;
    }

    if($request){
        if($request['warden_status']==-1){ $rejected=true; $rejected_by="RT"; }
        elseif($request['advisor_status']==-1){ $rejected=true; $rejected_by="Advisor"; }
        elseif($request['hod_status']==-1){ $rejected=true; $rejected_by="HOD"; }
        elseif($request['principal_status']==-1){ $rejected=true; $rejected_by=($is_hostel && strcasecmp(trim((string)($request['stu_gender'] ?? '')), 'Male') === 0) ? "Deputy Warden" : "Principal"; }
        $rejected_reason = $request['rejected_reason'] ?? '';
    }

    if($request && $request['cancel_status']==0 && !$is_expired && ($request['final_verified_status'] ?? 0) == 0){
        if(!isset($_SESSION['dismissed_request_'.$request['id']])){ $active=true; }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student E-Pass Portal — Grace E-Pass</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .stu-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .stu-main { flex: 1; }
        .stu-greeting-bar {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 18px 22px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            box-shadow: var(--shadow-sm);
        }
        .stu-hostel-pill {
            flex-shrink: 0;
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 700;
            border: 1px solid rgba(122, 24, 72, 0.2);
        }
        .stu-profile-row {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }
        .stu-photo {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--primary);
            background: var(--primary-light);
            flex-shrink: 0;
        }
        .stu-greet-name {
            margin: 0;
            font-size: 20px;
            font-weight: 700;
            color: var(--text-heading);
        }
        .stu-greet-meta {
            margin: 3px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary);
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }
        .stu-greet-meta span {
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .stu-greet-meta svg { width: 15px; height: 15px; color: var(--primary); }

        .stu-two-col {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            align-items: start;
        }
        @media (max-width: 900px) {
            .stu-two-col { grid-template-columns: 1fr; }
        }

        .stu-detail-list { display: flex; flex-direction: column; }
        .stu-detail-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 0;
            border-bottom: 1px solid var(--border);
        }
        .stu-detail-row:last-child { border-bottom: 0; }
        .stu-detail-k {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13.5px;
            color: var(--text-secondary);
            font-weight: 500;
        }
        .stu-detail-k svg { width: 16px; height: 16px; color: var(--primary); }
        .stu-detail-v {
            font-size: 14.5px;
            font-weight: 600;
            color: var(--text-primary);
            text-align: right;
        }

        .stu-timeline {
            position: relative;
            display: flex;
            flex-direction: column;
            gap: 18px;
            padding-left: 6px;
        }
        .stu-timeline::before {
            content: "";
            position: absolute;
            left: 21px;
            top: 18px;
            bottom: 18px;
            width: 2px;
            background: var(--border);
        }
        .stu-tl-item {
            position: relative;
            display: flex;
            align-items: center;
            gap: 14px;
            z-index: 1;
        }
        .stu-tl-dot {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            background: var(--waiting-bg);
            color: var(--waiting);
            border: 2px solid var(--border);
        }
        .stu-tl-dot svg { width: 16px; height: 16px; }
        .stu-tl-item.is-done .stu-tl-dot {
            background: var(--success);
            color: #ffffff;
            border-color: var(--success);
        }
        .stu-tl-item.is-pend .stu-tl-dot {
            background: var(--warning-bg);
            color: var(--warning);
            border-color: var(--warning);
            animation: epassPendingPulse 2.2s ease-in-out infinite;
        }
        .stu-tl-item.is-rej .stu-tl-dot {
            background: var(--danger);
            color: #ffffff;
            border-color: var(--danger);
        }
        .stu-tl-body {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 14px;
            border-radius: var(--radius-md);
            background: var(--background-soft);
            border: 1px solid var(--border);
        }
        .stu-tl-info {
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }
        .stu-tl-name {
            font-size: 14.5px;
            font-weight: 700;
            color: var(--text-heading);
        }
        .stu-tl-faculty {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--text-secondary);
            word-break: break-word;
        }
        .stu-tl-faculty svg {
            width: 13px;
            height: 13px;
            flex-shrink: 0;
            color: var(--primary);
        }

        .stu-form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .stu-form-grid-3 {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
        }
        .stu-apply-card {
            max-width: 840px;
            margin: 0 auto;
        }
        .stu-section-box {
            background: var(--background-soft);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            padding: 16px 18px;
            margin-bottom: 16px;
        }
        .stu-section-title {
            display: flex;
            align-items: center;
            gap: 7px;
            font-size: 13px;
            font-weight: 700;
            color: var(--primary);
            margin: 0 0 12px;
        }
        .stu-section-title svg { width: 15px; height: 15px; }
        @media (max-width: 768px) {
            .stu-form-grid, .stu-form-grid-3 { grid-template-columns: 1fr; }
        }
        @media (max-width: 640px) {
            .stu-form-grid { grid-template-columns: 1fr; }
        }
        .stu-field { margin-bottom: 16px; }
        .stu-label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--text-heading);
            margin-bottom: 7px;
        }
        .stu-label svg { width: 16px; height: 16px; color: var(--primary); }

        .stu-emergency-toggle {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 16px;
            border-radius: var(--radius-md);
            background: var(--background-soft);
            border: 1px solid var(--border);
            cursor: pointer;
            margin-bottom: 18px;
            transition: border-color var(--transition), background var(--transition);
        }
        .stu-emergency-toggle:hover { border-color: var(--primary); background: var(--surface-hover); }
        .stu-emergency-toggle input { width: 18px; height: 18px; accent-color: var(--danger); cursor: pointer; }
        .stu-emergency-box {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-weight: 600;
            font-size: 14px;
            color: var(--danger);
        }
        .stu-emergency-box svg { width: 18px; height: 18px; }

        .stu-parent-box {
            background: var(--background-soft);
            border: 1px dashed var(--border);
            border-radius: var(--radius-md);
            padding: 18px;
            margin-bottom: 20px;
        }
        .stu-submit-btn { width: 100%; }

        .stu-alert {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 13px 16px;
            border-radius: var(--radius-md);
            margin-bottom: 16px;
            font-size: 14px;
            font-weight: 600;
            border: 1px solid transparent;
        }
        .stu-alert.success { background: var(--success-bg); color: var(--success); border-color: rgba(21,128,61,0.25); }
        .stu-alert.danger { background: var(--danger-bg); color: var(--danger); border-color: rgba(220,38,38,0.25); }
        .stu-alert.warning { background: var(--warning-bg); color: var(--warning); border-color: rgba(180,83,9,0.25); }
        .stu-alert svg { width: 18px; height: 18px; flex-shrink: 0; }

        .stu-reject-banner {
            background: var(--danger-bg);
            border: 1px solid rgba(220, 38, 38, 0.25);
            border-radius: var(--radius-md);
            padding: 16px;
            margin-bottom: 18px;
            color: var(--danger);
        }
        .stu-reject-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            margin-bottom: 4px;
        }
        .stu-reject-title svg { width: 18px; height: 18px; }
        .stu-reject-reason { font-size: 14px; color: #991b1b; }

        .pass-modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 2500;
            background: rgba(50, 27, 59, 0.52);
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .pass-card {
            width: 100%;
            max-width: 420px;
            background: var(--surface);
            border-radius: var(--radius-lg);
            border: 1px solid var(--border);
            box-shadow: var(--shadow-md);
            overflow: hidden;
            animation: epassModalIn 220ms var(--ease-smooth) both;
        }
        .pass-header {
            background: linear-gradient(135deg, #801553, #91145F);
            color: #ffffff;
            padding: 22px 24px;
            text-align: center;
        }
        .pass-header-logo {
            width: 54px;
            height: auto;
            object-fit: contain;
            margin-bottom: 8px;
        }
        .pass-header h2 { margin: 0 0 4px; font-size: 20px; font-weight: 700; }
        .pass-header p { margin: 0; font-size: 13px; opacity: 0.9; }
        .pass-body { padding: 22px 24px; text-align: center; }
        .timer-wrapper {
            position: relative;
            width: 138px;
            height: 138px;
            margin: 0 auto 18px;
        }
        .timer-svg { width: 100%; height: 100%; transform: rotate(-90deg); }
        .circle-bg { fill: none; stroke: var(--border); stroke-width: 7; }
        .circle-progress {
            fill: none;
            stroke: var(--primary);
            stroke-width: 7;
            stroke-linecap: round;
            stroke-dasharray: 283;
            transition: stroke-dashoffset 0.5s ease;
        }
        .timer-content {
            position: absolute;
            inset: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .timer-digits { font-size: 20px; font-weight: 700; color: var(--text-heading); }
        .timer-label { font-size: 11px; font-weight: 600; color: var(--text-secondary); }
        .pass-info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 14px;
            text-align: left;
        }
        .info-box, .expiry-full {
            background: var(--background-soft);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 10px 12px;
        }
        .expiry-full { grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: center; }
        .info-box label, .expiry-full label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .info-box span, .expiry-full span {
            font-size: 14px;
            font-weight: 700;
            color: var(--text-heading);
        }
        .safe-quote {
            font-size: 13px;
            color: var(--text-secondary);
            font-style: italic;
            margin: 8px 0 16px;
        }

        .epass-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 3000;
            background: rgba(50, 27, 59, 0.48);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .epass-modal-card {
            width: 100%;
            max-width: 390px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 26px 24px;
            text-align: center;
            box-shadow: var(--shadow-md);
            animation: epassModalIn 200ms var(--ease-smooth) both;
        }
        .epass-modal-icon {
            width: 54px;
            height: 54px;
            border-radius: 50%;
            background: var(--danger-bg);
            color: var(--danger);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 14px;
        }
        .epass-modal-icon svg { width: 26px; height: 26px; }
    </style>
</head>
<body>
<div class="stu-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="student_epass.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
            <div class="epass-nav-actions">
                <span class="epass-badge epass-badge-primary epass-profile-trigger">
                    <i data-lucide="graduation-cap"></i>
                    <?= htmlspecialchars($student['stu_regno']) ?>
                </span>
                <a href="?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                    <i data-lucide="log-out"></i>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </header>

    <main class="stu-main epass-container">
        <?php
            $stu_pic = !empty($student['stu_img']) ? $student['stu_img'] : 'nouser.png';
            $stu_pic_path = "../assets/img/profile/" . $stu_pic;
        ?>
        <section class="stu-greeting-bar">
            <div class="stu-profile-row">
                <img src="<?= htmlspecialchars($stu_pic_path) ?>" onerror="this.style.display='none'" alt="Student Photo" class="stu-photo">
                <div>
                    <h1 class="stu-greet-name">Hello, <?= htmlspecialchars(trim($student['stu_fname'] . ' ' . $student['stu_lname'])) ?></h1>
                    <div class="stu-greet-meta">
                        <span><i data-lucide="id-card"></i> <?= htmlspecialchars($student['stu_regno']) ?></span>
                        <span><i data-lucide="building"></i> <?= htmlspecialchars($student['stu_dept']) ?></span>
                        <span><i data-lucide="calendar-days"></i> Sem <?= htmlspecialchars((string)$current_sem) ?></span>
                    </div>
                </div>
            </div>
            <?php if ($is_hostel): ?>
                <span class="epass-badge epass-badge-primary stu-hostel-pill">
                    <i data-lucide="building-2"></i> Hostel E-Pass
                </span>
            <?php endif; ?>
        </section>

        <nav class="epass-tabs" role="tablist" aria-label="Student E-Pass Sections">
            <button type="button" class="epass-tab <?= $active ? 'active' : '' ?>" data-tab-target="mypass" onclick="switchStuTab('mypass', this)">
                <i data-lucide="calendar-days"></i>
                <span>My Pass</span>
            </button>
            <button type="button" class="epass-tab <?= !$active ? 'active' : '' ?>" data-tab-target="apply" onclick="switchStuTab('apply', this)">
                <i data-lucide="square-pen"></i>
                <span>Apply</span>
            </button>
            <button type="button" class="epass-tab" data-tab-target="track" onclick="switchStuTab('track', this)">
                <i data-lucide="layers"></i>
                <span>Track</span>
            </button>
        </nav>

        <?php if(($request['final_verified_status'] ?? 0) > 0): ?>
            <div class="stu-alert danger">
                <i data-lucide="triangle-alert"></i>
                <span>No active approved e-pass found, or the pass expired 10 minutes ago.</span>
            </div>
        <?php endif; ?>

        <?php if($is_expired): ?>
            <div class="stu-alert danger">
                <i data-lucide="triangle-alert"></i>
                <span>Your E-Pass was approved but expired due to the 1-hour time limit.</span>
            </div>
        <?php endif; ?>

        <?php
        if(isset($_SESSION['msg'])){
            echo "<div class='stu-alert " . htmlspecialchars($_SESSION['type']) . "'><i data-lucide='info'></i><span>{$_SESSION['msg']}</span></div>";
            unset($_SESSION['msg'], $_SESSION['type']);
        }
        ?>

        <div id="studentStatusContainer" class="epass-tab-panel">
            <?php if($rejected){ ?>
                <div class="stu-reject-banner">
                    <div class="stu-reject-title"><i data-lucide="circle-x"></i> Rejected by: <?= htmlspecialchars($rejected_by) ?></div>
                    <div class="stu-reject-reason"><strong>Reason:</strong> <?= htmlspecialchars($rejected_reason ?? '') ?></div>
                </div>
            <?php } ?>

            <?php if(!$active){ ?>
                <div class="epass-card stu-apply-card" id="stuApplyCard">
                    <h2 class="epass-card-title"><i data-lucide="square-pen"></i> Apply for E-Pass</h2>
                    <form method="POST" onsubmit="return validateApplication()">
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="calendar-days"></i> Departure &amp; Reason</div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Out Date</label>
                                    <input type="date" class="epass-input" name="date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Out Time</label>
                                    <input type="time" class="epass-input" name="time" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="briefcase-business"></i> Purpose of Leave</label>
                                    <select class="epass-select" name="purpose_type" id="purposeSelect" onchange="toggleOtherPurpose()" required>
                                        <option value="" disabled selected>Select Reason</option>
                                        <option value="Semester Study Holiday">Semester Study Holiday</option>
                                        <option value="Sem Leave">Sem Leave</option>
                                        <option value="Sick">Sick</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                            </div>
                            <div class="stu-field" id="otherPurposeGroup" style="display: none; margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="file-text"></i> Describe Reason</label>
                                <textarea class="epass-textarea" name="purpose_other" id="purposeOther" placeholder="Enter your specific reason for leave..."></textarea>
                            </div>
                        </div>

                        <?php if ($is_hostel): ?>
                        <div class="stu-section-box">
                            <div class="stu-section-title"><i data-lucide="building-2"></i> Hostel &amp; Return Details <span style="font-size:12px;font-weight:600;color:#dc2626;margin-left:6px;">(* Mandatory)</span></div>
                            <div class="stu-form-grid-3">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="bed-double"></i> Room No. <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="text" class="epass-input" name="room_no" placeholder="e.g. B-204" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="calendar-days"></i> Return Date <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="date" class="epass-input" name="return_date" min="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="clock-3"></i> Return Time <span style="color:#dc2626;font-weight:700;">*</span></label>
                                    <input type="time" class="epass-input" name="return_time" required>
                                </div>
                            </div>
                            <div class="stu-field" style="margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="map-pin"></i> Address <span style="color:#dc2626;font-weight:700;">*</span></label>
                                <textarea class="epass-textarea" name="address" rows="2" placeholder="Enter destination / home address..." required></textarea>
                            </div>
                        </div>
                        <?php endif; ?>

                        <label class="stu-emergency-toggle">
                            <input type="checkbox" name="emergency" id="emergencyCheck">
                            <span class="stu-emergency-box"><i data-lucide="triangle-alert"></i> This is an Emergency Request</span>
                        </label>

                        <?php
                        $f_val = !empty($student['stu_fmobile']) ? $student['stu_fmobile'] : 'Number Not Updated';
                        $m_val = !empty($student['stu_mmobile']) ? $student['stu_mmobile'] : 'Number Not Updated';
                        ?>
                        <div class="stu-parent-box">
                            <div class="stu-form-grid">
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="phone"></i> Father's Mobile No.</label>
                                    <input type="text" class="epass-input" value="<?= htmlspecialchars($f_val) ?>" readonly style="color: <?= $f_val=='Number Not Updated' ? 'var(--danger)' : 'var(--text-secondary)' ?>;">
                                </div>
                                <div class="stu-field">
                                    <label class="stu-label"><i data-lucide="phone"></i> Mother's Mobile No.</label>
                                    <input type="text" class="epass-input" value="<?= htmlspecialchars($m_val) ?>" readonly style="color: <?= $m_val=='Number Not Updated' ? 'var(--danger)' : 'var(--text-secondary)' ?>;">
                                </div>
                            </div>
                            <div class="stu-field" style="margin-bottom: 0;">
                                <label class="stu-label"><i data-lucide="phone"></i> Alternate Number (Optional)</label>
                                <input type="text" class="epass-input" name="changed_number" placeholder="Enter if using a different number...">
                            </div>
                        </div>

                        <button type="submit" name="apply" class="epass-btn epass-btn-primary stu-submit-btn">
                            <i data-lucide="square-pen"></i> Submit E-Pass Request
                        </button>
                    </form>
                </div>

                <div class="epass-card" id="stuEmptyStateCard" style="display:none; text-align:center; padding:32px 20px;">
                    <h3 class="epass-card-title" id="stuEmptyTitle" style="justify-content:center;"><i data-lucide="info"></i> No Active E-Pass</h3>
                    <p id="stuEmptyDesc" style="color:var(--text-secondary); margin:0 0 18px;">You don't have an active E-Pass request right now.</p>
                    <button type="button" class="epass-btn epass-btn-primary" onclick="switchStuTab('apply')">
                        <i data-lucide="square-pen"></i> Apply for E-Pass
                    </button>
                </div>
            <?php } else { ?>
                <div class="stu-two-col" id="stuActiveGrid">
                    <div class="epass-card" id="stuCurrentCard">
                        <h3 class="epass-card-title"><i data-lucide="file-text"></i> Current Request</h3>
                        <div class="stu-detail-list">
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="briefcase-business"></i> Reason</span>
                                <span class="stu-detail-v"><?= htmlspecialchars($request['purpose'] ?? '') ?></span>
                            </div>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="calendar-days"></i> Out Date</span>
                                <span class="stu-detail-v"><?= htmlspecialchars(safe_date('d M, Y', $request['out_date'] ?? '')) ?></span>
                            </div>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="clock-3"></i> Out Time</span>
                                <span class="stu-detail-v"><?= htmlspecialchars(safe_date('h:i A', $request['out_time'] ?? '')) ?></span>
                            </div>
                            <?php if ($is_hostel): ?>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="bed-double"></i> Room No.</span>
                                <span class="stu-detail-v"><?= htmlspecialchars($request['room_no'] ?? '') ?></span>
                            </div>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="map-pin"></i> Address</span>
                                <span class="stu-detail-v"><?= htmlspecialchars($request['address'] ?? '') ?></span>
                            </div>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="calendar-days"></i> Return Date</span>
                                <span class="stu-detail-v"><?= htmlspecialchars(safe_date('d M, Y', $request['return_date'] ?? '')) ?></span>
                            </div>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="clock-3"></i> Return Time</span>
                                <span class="stu-detail-v"><?= htmlspecialchars(safe_date('h:i A', $request['return_time'] ?? '')) ?></span>
                            </div>
                            <?php $stuDur = epassRenderDurationBadge($request['out_date'] ?? '', $request['out_time'] ?? '', $request['return_date'] ?? '', $request['return_time'] ?? ''); if ($stuDur !== ''): ?>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="calendar-range"></i> Duration</span>
                                <span class="stu-detail-v"><?= $stuDur ?></span>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php if(!empty($request['is_emergency'])): ?>
                            <div class="stu-detail-row">
                                <span class="stu-detail-k"><i data-lucide="triangle-alert"></i> Priority</span>
                                <span class="epass-badge epass-badge-danger"><i data-lucide="triangle-alert"></i> Emergency</span>
                            </div>
                            <?php endif; ?>
                        </div>

                        <div style="margin-top: 20px;">
                            <?php if($rejected){ ?>
                                <form method="POST">
                                    <input type="hidden" name="req_id" value="<?= $request['id'] ?>">
                                    <button type="submit" name="dismiss_approval" class="epass-btn epass-btn-secondary" style="width: 100%;">
                                        <i data-lucide="refresh-cw"></i> Acknowledge & Re-apply
                                    </button>
                                </form>
                            <?php } else if(isset($request) && $request['principal_status'] != 1) { ?>
                                <form method="POST" id="cancelPendingForm">
                                    <input type="hidden" name="cancel" value="1">
                                    <input type="hidden" name="cancel_reason" id="actualCancelReason" value="Cancelled by Student">
                                    <button type="button" onclick="document.getElementById('confirmCancelModal').style.display='flex';" class="epass-btn epass-btn-danger" style="width: 100%;">
                                        <i data-lucide="ban"></i> Cancel Request
                                    </button>
                                </form>
                            <?php } ?>
                        </div>
                    </div>

                    <div class="epass-card" id="stuTimelineCard">
                        <h3 class="epass-card-title"><i data-lucide="network"></i> Approval Timeline</h3>
                        <div class="stu-timeline">
                            <?php renderTimelineItems($request, (bool)$is_hostel, getEpassApproverNames($conn, $request), 'Done'); ?>
                        </div>
                    </div>
                </div>

                <div class="epass-card" id="stuAlreadyActiveCard" style="display:none; text-align:center; padding:32px 20px;">
                    <h3 class="epass-card-title" style="justify-content:center;"><i data-lucide="info"></i> Active Request in Progress</h3>
                    <p style="color:var(--text-secondary); margin:0 0 18px;">You already have an active E-Pass request. View your current pass or track its approval status.</p>
                    <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
                        <button type="button" class="epass-btn epass-btn-primary" onclick="switchStuTab('mypass')">
                            <i data-lucide="calendar-days"></i> View My Pass
                        </button>
                        <button type="button" class="epass-btn epass-btn-secondary" onclick="switchStuTab('track')">
                            <i data-lucide="layers"></i> Track Status
                        </button>
                    </div>
                </div>
            <?php } ?>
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
function switchStuTab(tab, btn) {
    const tabsEl = document.querySelector('.epass-tabs');
    if (tabsEl) {
        const targetBtn = btn || tabsEl.querySelector('.epass-tab[data-tab-target="' + tab + '"]');
        if (targetBtn) {
            tabsEl.querySelectorAll('.epass-tab').forEach((t) => t.classList.remove('active'));
            targetBtn.classList.add('active');
            if (typeof window.epassUpdateTabIndicator === 'function') {
                window.epassUpdateTabIndicator(tabsEl);
            }
        }
    }

    const applyCard = document.getElementById('stuApplyCard');
    const emptyCard = document.getElementById('stuEmptyStateCard');
    const emptyTitle = document.getElementById('stuEmptyTitle');
    const emptyDesc = document.getElementById('stuEmptyDesc');

    const activeGrid = document.getElementById('stuActiveGrid');
    const curCard = document.getElementById('stuCurrentCard');
    const tlCard = document.getElementById('stuTimelineCard');
    const alreadyCard = document.getElementById('stuAlreadyActiveCard');

    if (applyCard && emptyCard) {
        if (tab === 'apply') {
            applyCard.style.display = '';
            emptyCard.style.display = 'none';
        } else {
            applyCard.style.display = 'none';
            emptyCard.style.display = '';
            if (emptyTitle && emptyDesc) {
                if (tab === 'track') {
                    emptyTitle.innerHTML = '<i data-lucide="layers"></i> Nothing to Track';
                    emptyDesc.textContent = 'Submit an E-Pass request first to track its approval status.';
                } else {
                    emptyTitle.innerHTML = '<i data-lucide="calendar-days"></i> No Active E-Pass';
                    emptyDesc.textContent = 'You do not have an active E-Pass right now.';
                }
            }
        }
        return;
    }

    if (activeGrid && curCard && tlCard && alreadyCard) {
        if (tab === 'apply') {
            activeGrid.style.display = 'none';
            alreadyCard.style.display = '';
        } else if (tab === 'track') {
            alreadyCard.style.display = 'none';
            activeGrid.style.display = '';
            curCard.style.display = 'none';
            tlCard.style.display = '';
            activeGrid.style.gridTemplateColumns = '1fr';
        } else {
            alreadyCard.style.display = 'none';
            activeGrid.style.display = '';
            curCard.style.display = '';
            tlCard.style.display = '';
            activeGrid.style.gridTemplateColumns = '';
        }
    }
}

function toggleOtherPurpose() {
    const select = document.getElementById('purposeSelect');
    const group = document.getElementById('otherPurposeGroup');
    const textarea = document.getElementById('purposeOther');
    if (!select || !group || !textarea) return;
    if (select.value === 'Other') {
        group.style.display = 'block';
        textarea.setAttribute('required', 'required');
    } else {
        group.style.display = 'none';
        textarea.removeAttribute('required');
    }
}

function validateApplication() {
    const select = document.getElementById('purposeSelect');
    if (!select || !select.value) {
        alert('Please select a purpose of leave.');
        return false;
    }
    return true;
}
</script>

<div id="confirmCancelModal" class="epass-modal-overlay">
    <div class="epass-modal-card">
        <div class="epass-modal-icon"><i data-lucide="circle-x"></i></div>
        <h3 style="margin: 0 0 8px; font-size: 20px; color: var(--text-heading);">Cancel Request</h3>
        <p style="margin: 0 0 14px; font-size: 14px; color: var(--text-secondary);">Please provide a reason for cancellation.</p>
        <textarea id="typedCancelReason" class="epass-textarea" placeholder="Enter reason here..." required style="height: 84px; margin-bottom: 16px;"></textarea>
        <div style="display: flex; gap: 10px;">
            <button type="button" onclick="document.getElementById('confirmCancelModal').style.display='none'" class="epass-btn epass-btn-secondary" style="flex: 1;">Go Back</button>
            <button type="button" onclick="submitCancelPending()" class="epass-btn epass-btn-danger-solid" style="flex: 1;">Cancel Pass</button>
        </div>
    </div>
</div>

<script>
function submitCancelPending() {
    let reason = document.getElementById('typedCancelReason').value.trim();
    if (!reason) {
        alert("Please enter a cancellation reason.");
        return;
    }
    document.getElementById('actualCancelReason').value = reason;
    document.getElementById('cancelPendingForm').submit();
}
</script>

<?php if ($request && $request['principal_status'] == 1 && $request['cancel_status'] == 0 && !$is_expired && ($request['final_verified_status'] ?? 0) == 0): ?>
<div class="pass-modal-overlay" id="passModal">
    <div class="pass-card">
        <div class="pass-header">
            <img src="assets/images/epass-logo.png" alt="Grace E-Pass" class="pass-header-logo">
            <h2>E-Pass Approved</h2>
            <p><?= htmlspecialchars(trim($student['stu_fname'] . ' ' . $student['stu_lname'])) ?> &middot; <?= htmlspecialchars($student['stu_regno']) ?></p>
        </div>
        <div class="pass-body">
            <div class="timer-wrapper">
                <svg class="timer-svg" viewBox="0 0 100 100">
                    <circle class="circle-bg" cx="50" cy="50" r="45"></circle>
                    <circle class="circle-progress" id="progressCircle" cx="50" cy="50" r="45" style="stroke-dashoffset: 283;"></circle>
                </svg>
                <div class="timer-content">
                    <span class="timer-digits" id="passCountdown">00:00:00</span>
                    <span class="timer-label">VALID FOR</span>
                </div>
            </div>

            <div class="pass-info-grid">
                <div class="info-box">
                    <label>DEPARTURE</label>
                    <span><?= safe_date('h:i A', $request['out_time']) ?></span>
                </div>
                <div class="info-box">
                    <label>PERMIT DATE</label>
                    <span><?= safe_date('d M, Y', $request['out_date']) ?></span>
                </div>
                <div class="expiry-full">
                    <label>E-PASS EXPIRES AT</label>
                    <span id="expiryTimeDisplay"><?= safe_date('h:i A', strtotime($request['out_date'] . ' ' . $request['out_time']) + 3600) ?></span>
                </div>
            </div>

            <p class="safe-quote">"Reach home safe - From Grace family"</p>

            <form method="POST" id="reapplyForm">
                <input type="hidden" name="req_id" value="<?= $request['id'] ?>">
                <input type="hidden" name="dismiss_approved_pass" value="1">
                <button type="button" onclick="const modal = document.getElementById('confirmReapplyModal'); modal.dataset.target='reapplyForm'; modal.style.display='flex';" class="epass-btn epass-btn-secondary" style="width: 100%;">
                    <i data-lucide="refresh-cw"></i> Apply Again
                </button>
            </form>
        </div>
    </div>
</div>

<div id="confirmReapplyModal" class="epass-modal-overlay">
    <div class="epass-modal-card">
        <div class="epass-modal-icon"><i data-lucide="triangle-alert"></i></div>
        <h3 style="margin: 0 0 8px; font-size: 20px; color: var(--text-heading);">Are you sure?</h3>
        <p style="margin: 0 0 18px; font-size: 14px; color: var(--text-secondary);">Your current E-Pass will be permanently cancelled, and you will need to start a new application.</p>
        <div style="display: flex; gap: 10px;">
            <button type="button" onclick="document.getElementById('confirmReapplyModal').style.display='none'" class="epass-btn epass-btn-secondary" style="flex: 1;">Cancel</button>
            <button type="button" onclick="submitReapply()" class="epass-btn epass-btn-danger-solid" style="flex: 1;">Yes, Apply Again</button>
        </div>
    </div>
</div>

<script>
function submitReapply() {
    let modal = document.getElementById('confirmReapplyModal');
    let targetId = modal.dataset.target || 'reapplyForm';
    document.getElementById(targetId).submit();
}

const expiryTimestamp = <?= (strtotime($request['out_date'] . ' ' . $request['out_time']) + 3600) * 1000 ?>;
const startTimestamp = <?= strtotime($request['out_date'] . ' ' . $request['out_time']) * 1000 ?>;
const totalDuration = 3600000;

function updatePassTimer() {
    const now = new Date().getTime();
    const countdownEl = document.getElementById("passCountdown");
    const labelEl = document.querySelector(".timer-label");
    const circleEl = document.getElementById("progressCircle");
    const circumference = 2 * Math.PI * 45;

    if (now < startTimestamp) {
        const waitDist = startTimestamp - now;
        const days = Math.floor(waitDist / (1000 * 60 * 60 * 24));
        const hours = Math.floor((waitDist % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
        const minutes = Math.floor((waitDist % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((waitDist % (1000 * 60)) / 1000);
        const hDisplay = hours.toString().padStart(2, '0');
        const mDisplay = minutes.toString().padStart(2, '0');
        const sDisplay = seconds.toString().padStart(2, '0');

        if (labelEl) labelEl.textContent = "STARTS IN";
        if (countdownEl) {
            countdownEl.textContent = days > 0 ? `${days}d ${hDisplay}h ${mDisplay}m` : `${hDisplay}:${mDisplay}:${sDisplay}`;
        }
        if (circleEl) circleEl.style.strokeDashoffset = "0";
        return;
    }

    const distance = expiryTimestamp - now;
    if (distance < 0) {
        if (countdownEl) countdownEl.innerHTML = "EXPIRED";
        if (circleEl) circleEl.style.strokeDashoffset = "283";
        location.reload();
        return;
    }

    const hours = Math.floor(distance / (1000 * 60 * 60));
    const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
    const seconds = Math.floor((distance % (1000 * 60)) / 1000);

    const hDisplay = hours.toString().padStart(2, '0');
    const mDisplay = minutes.toString().padStart(2, '0');
    const sDisplay = seconds.toString().padStart(2, '0');

    if (labelEl) labelEl.textContent = "VALID FOR (1 HR)";
    if (countdownEl) countdownEl.innerHTML = `${hDisplay}:${mDisplay}:${sDisplay}`;
    const offset = circumference - Math.min(1, distance / totalDuration) * circumference;
    if (circleEl) circleEl.style.strokeDashoffset = offset;
}

updatePassTimer();
setInterval(updatePassTimer, 1000);
</script>
<?php endif; ?>

<script>
let currentRequestStatus = "<?php echo isset($request) && $request ? $request['warden_status'].'_'.$request['advisor_status'].'_'.$request['hod_status'].'_'.$request['principal_status'].'_'.$request['cancel_status'].'_'.($request['final_verified_status'] ?? 0).'_'.($is_expired?1:0) : '0_0_0_0_0_0_0'; ?>";

function checkStudentUpdates() {
    fetch('?ajax_action=check_updates')
        .then(response => response.json())
        .then(data => {
            if (data.error || !data.status_hash) return;
            if (currentRequestStatus !== '' && data.status_hash !== currentRequestStatus) {
                if (data.status_html) {
                    document.getElementById('studentStatusContainer').innerHTML = data.status_html;
                }
                currentRequestStatus = data.status_hash;
                let parts = data.status_hash.split('_');
                if (parts[3] === '1' || parts[5] !== '0' || parts[6] === '1') {
                    location.reload();
                }
            }
        })
        .catch(err => console.error('Poll failed:', err));
}
<?php if(isset($active) && $active): ?>
setInterval(() => {
    if (!document.hidden) checkStudentUpdates();
}, 8000);
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) checkStudentUpdates();
});
<?php endif; ?>

setInterval(() => {
    fetch('?ajax_action=keep_alive').catch(e => {});
}, 60000);
</script>
<script src="assets/js/epass-ui.js"></script>
</body>
</html>
