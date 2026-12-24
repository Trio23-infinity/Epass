<?php
// TiDB Cloud database configuration (epass)
$host = 'gateway01.ap-northeast-1.prod.aws.tidbcloud.com';
$port = 4000;
$db_name = 'epass';
$user = '4Z4SvxrbLwrFUoA.root';
$password = 'bgbUyHJy89iepnkr';

$caCandidates = array_filter([
    'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt',
    'C:\\xampp\\phpMyAdmin\\vendor\\composer\\ca-bundle\\res\\cacert.pem',
    ini_get('openssl.cafile'),
    ini_get('curl.cainfo'),
    '/etc/ssl/certs/ca-certificates.crt',
    '/etc/pki/tls/certs/ca-bundle.crt',
]);

$sslCa = null;
foreach ($caCandidates as $candidate) {
    if ($candidate && file_exists($candidate)) {
        $sslCa = $candidate;
        break;
    }
}

$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_PERSISTENT => true,
    PDO::ATTR_EMULATE_PREPARES => true,
];
if ($sslCa !== null) {
    $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
    $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
} else {
    $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
}

try {
    $conn = new PDO(
        "mysql:host=$host;port=$port;dbname=$db_name;charset=utf8mb4",
        $user,
        $password,
        $pdoOptions
    );
    $conn->exec("SET time_zone = '+05:30'");
    $pdo = $conn;
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// TiDB-backed session handler so sessions persist across serverless/Vercel Lambdas
if (!class_exists('EpassDbSessionHandler')) {
    class EpassDbSessionHandler implements SessionHandlerInterface {
        private PDO $pdo;
        private ?string $lastId = null;
        private ?string $lastData = null;
        private int $lastUpdatedAt = 0;

        public function __construct(PDO $pdo) {
            $this->pdo = $pdo;
        }
        public function open(string $path, string $name): bool { return true; }
        public function close(): bool { return true; }
        public function read(string $id): string|false {
            try {
                $stmt = $this->pdo->prepare("SELECT data, updated_at FROM epass_sessions WHERE id = ? LIMIT 1");
                $stmt->execute([$id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $this->lastId = $id;
                    $this->lastData = (string)$row['data'];
                    $this->lastUpdatedAt = (int)($row['updated_at'] ?? 0);
                    return $this->lastData;
                }
                return '';
            } catch (Throwable $e) {
                return '';
            }
        }
        public function write(string $id, string $data): bool {
            try {
                $now = time();
                // Skip redundant TiDB write on read-only polls when session data hasn't changed recently
                if ($id === $this->lastId && $data === $this->lastData && ($now - $this->lastUpdatedAt) < 300) {
                    return true;
                }
                $stmt = $this->pdo->prepare(
                    "INSERT INTO epass_sessions (id, data, updated_at) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)"
                );
                $ok = $stmt->execute([$id, $data, $now]);
                if ($ok) {
                    $this->lastId = $id;
                    $this->lastData = $data;
                    $this->lastUpdatedAt = $now;
                }
                return $ok;
            } catch (Throwable $e) {
                return false;
            }
        }
        public function destroy(string $id): bool {
            try {
                $stmt = $this->pdo->prepare("DELETE FROM epass_sessions WHERE id = ?");
                return $stmt->execute([$id]);
            } catch (Throwable $e) {
                return false;
            }
        }
        public function gc(int $max_lifetime): int|false {
            try {
                $stmt = $this->pdo->prepare("DELETE FROM epass_sessions WHERE updated_at < ?");
                $stmt->execute([time() - $max_lifetime]);
                return $stmt->rowCount();
            } catch (Throwable $e) {
                return false;
            }
        }
    }
}

$existingSid = null;
if (session_status() === PHP_SESSION_ACTIVE) {
    $existingSid = session_id();
    session_write_close();
}

ini_set('session.gc_maxlifetime', 86400); // 24 hours
ini_set('session.cookie_lifetime', 86400);
if (!headers_sent()) {
    session_set_cookie_params([
        'lifetime' => 86400,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
session_set_save_handler(new EpassDbSessionHandler($conn), true);
if ($existingSid) {
    session_id($existingSid);
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('epassIsActiveStatus')) {
    function epassIsActiveStatus(?string $status): bool {
        return strcasecmp(trim((string)$status), 'Active') === 0;
    }
}

if (!function_exists('epassIsStudentAllowed')) {
    function epassIsStudentAllowed(?string $status): bool {
        return strcasecmp(trim((string)$status), 'Discontinued') !== 0;
    }
}

if (!function_exists('epassIsHod')) {
    function epassIsHod(array $fac): bool {
        return epassIsActiveStatus($fac['f_status'] ?? '')
            && strcasecmp(trim((string)($fac['f_designation'] ?? '')), 'HOD') === 0;
    }
}

if (!function_exists('epassIsDeputyWarden')) {
    function epassIsDeputyWarden(array $fac): bool {
        if (!epassIsActiveStatus($fac['f_status'] ?? '')) {
            return false;
        }
        $fid = strtolower(trim((string)($fac['f_id'] ?? '')));
        $desig = strtolower(trim((string)($fac['f_designation'] ?? '')));
        return $fid === 'headwarden'
            || $desig === 'deputy warden'
            || $desig === 'head warden';
    }
}

if (!function_exists('epassIsPrincipal')) {
    function epassIsPrincipal(array $fac): bool {
        if (!epassIsActiveStatus($fac['f_status'] ?? '') || epassIsDeputyWarden($fac)) {
            return false;
        }
        $desig = strtolower(trim((string)($fac['f_designation'] ?? $fac['designation'] ?? '')));
        if ($desig === 'principal') {
            return true;
        }
        $role = strtolower(trim((string)($fac['f_role'] ?? $fac['role'] ?? '')));
        return $role === 'principal';
    }
}

if (!function_exists('epassResolveStudentDept')) {
    function epassResolveStudentDept(array $student, string $fallbackClsDept = ''): string {
        $regno = trim((string)($student['stu_regno'] ?? ''));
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
                '411' => 'M.E. Power System and Engineering',
            ];
            if (isset($mapping[$branchCode])) {
                return $mapping[$branchCode];
            }
        }
        $rawDept = trim((string)($student['stu_dept'] ?? ''));
        if ($rawDept !== '' && stripos($rawDept, 'select') === false) {
            return $rawDept;
        }
        $clsDept = trim($fallbackClsDept);
        if ($clsDept !== '' && strtoupper($clsDept) !== 'H&S') {
            return $clsDept;
        }
        return 'Unknown';
    }
}

// Session Bridging: Automatically login users who are already logged in via main GracER portal
if (isset($_SESSION['user_id']) && !isset($_SESSION['student_regno']) && !isset($_SESSION['faculty_id'])) {
    $userId = $_SESSION['user_id'];
    
    // Check if Student
    if (!isset($_SESSION['student_regno'])) {
        $stmt = $conn->prepare("SELECT s.* FROM erp_student s LEFT JOIN erp_class c ON s.cls_id = c.cls_id WHERE s.stu_regno = ? ORDER BY COALESCE(c.cls_acdstyr, 0) DESC, CASE WHEN LOWER(TRIM(COALESCE(s.stu_status,''))) IN ('discontinued','dropout') THEN 1 ELSE 0 END ASC, CASE WHEN LOWER(TRIM(COALESCE(s.stu_status,''))) = 'active' THEN 0 ELSE 1 END ASC, s.cls_id DESC LIMIT 1");
        $stmt->execute([$userId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($student && epassIsStudentAllowed($student['stu_status'] ?? '')) {
            $_SESSION['student_id'] = $student['stu_id'];
            $_SESSION['student_regno'] = $student['student_regno'] = $student['stu_regno'];
            $_SESSION['student_name'] = $student['stu_fname'] . " " . $student['stu_lname'];
            
            $_SESSION['student_dept'] = epassResolveStudentDept($student);
        }
    }
    
    // Check if Faculty
    if (isset($conn)) {
        $stmt = $conn->prepare("SELECT * FROM erp_faculty WHERE f_id = ?");
        $stmt->execute([$userId]);
        $fac = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($fac && epassIsActiveStatus($fac['f_status'] ?? '')) {
            $_SESSION['faculty_id'] = $fac['f_id'];
            
            // 1. Advisor Check (must have a class assignment)
            if (!isset($_SESSION['advisor_id']) && !empty($fac['cls_id'])) {
                $_SESSION['advisor_id'] = $fac['f_id'];
            }
            
            // 2. HOD Check (designation is HOD and status is Active)
            if (!isset($_SESSION['hod_id']) && epassIsHod($fac)) {
                $_SESSION['hod_id'] = $fac['f_id'];
            }
            
            // 3. RT (Hostel) Check: GCOE111 (Boys RT), GCOE214 (Girls RT)
            if (!isset($_SESSION['warden_id']) && epassGetRtGender((string)$fac['f_id']) !== null) {
                $_SESSION['warden_id'] = $fac['f_id'];
            }
            
            // 4. Deputy Warden Check (Boys Hostel final approver)
            if (!isset($_SESSION['head_warden_id']) && epassIsDeputyWarden($fac)) {
                $_SESSION['head_warden_id'] = $fac['f_id'];
            }

            // 5. Principal Check (exclude Deputy Warden and non-Principal designations/roles)
            if (!isset($_SESSION['principal_id']) && epassIsPrincipal($fac)) {
                $_SESSION['principal_id'] = $fac['f_id'];
            }
        }
    }
}

if (!function_exists('epassUnionSubquery')) {
    function epassUnionSubquery(): string {
        $common = "id, reg_no, cls_id, student_name, stu_gender, stu_hostel, department, course, current_year, current_sem, "
                . "student_father_no, mother_no, changed_number, purpose, out_date, out_time, "
                . "warden_status, warden_remark, warden_action_date, "
                . "advisor_status, advisor_remark, advisor_action_date, "
                . "hod_status, hod_remark, hod_action_date, "
                . "principal_status, principal_action_date, "
                . "rejected_by, rejected_reason, applied_at, cancel_status, cancel_reason, "
                . "advisor_student_cancellation_response, final_verified_status, out_going_time";
        return "(SELECT $common, NULL AS room_no, NULL AS address, NULL AS return_date, NULL AS return_time, 0 AS return_status, NULL AS return_actual_time, 'erp_epass_requests' AS req_table FROM erp_epass_requests "
             . "UNION ALL "
             . "SELECT $common, room_no, address, return_date, return_time, return_status, return_actual_time, 'epass_hostel_request' AS req_table FROM epass_hostel_request)";
    }

    function epassResolveTable(?string $table): string {
        return $table === 'epass_hostel_request' ? 'epass_hostel_request' : 'erp_epass_requests';
    }

    function epassGetRtGender(string $facultyId): ?string {
        $fid = strtoupper(trim($facultyId));
        if ($fid === 'GCOE111') return 'Male';   // Boys RT (Mr. VENITH PRABU P)
        if ($fid === 'GCOE214') return 'Female'; // Girls RT (Ms. Shilpa Punitha S)
        return null;
    }

    function epassSplitCompositeId($raw): array {
        $str = (string)$raw;
        if (strpos($str, ':') !== false) {
            [$tbl, $id] = explode(':', $str, 2);
            return [epassResolveTable($tbl), (int)$id];
        }
        return ['erp_epass_requests', (int)$str];
    }

    function epassFormatDuration(?string $outDate, ?string $outTime, ?string $retDate, ?string $retTime): string {
        $od = trim((string)$outDate);
        $rd = trim((string)$retDate);
        if ($od === '' || $rd === '') {
            return '';
        }
        try {
            $ot = trim((string)$outTime) !== '' ? trim((string)$outTime) : '00:00:00';
            $rt = trim((string)$retTime) !== '' ? trim((string)$retTime) : '00:00:00';
            $start = new DateTime(substr($od, 0, 10) . ' ' . $ot);
            $end = new DateTime(substr($rd, 0, 10) . ' ' . $rt);
            if ($end < $start) {
                return '';
            }
            $diff = $start->diff($end);
            $months = ($diff->y * 12) + $diff->m;
            $weeks = intdiv($diff->d, 7);
            $days = $diff->d % 7;
            $hrs = $diff->h;
            $mins = $diff->i;

            $parts = [];
            if ($months > 0) {
                $parts[] = $months . ($months === 1 ? ' Month' : ' Months');
            }
            if ($weeks > 0) {
                $parts[] = $weeks . ($weeks === 1 ? ' Week' : ' Weeks');
            }
            if ($days > 0) {
                $parts[] = $days . ($days === 1 ? ' Day' : ' Days');
            }
            if ($hrs > 0) {
                $parts[] = $hrs . ($hrs === 1 ? ' hr' : ' hrs');
            }
            if ($mins > 0 && $months === 0 && $weeks === 0) {
                $parts[] = $mins . ($mins === 1 ? ' min' : ' mins');
            }
            if (empty($parts)) {
                $parts[] = '0 mins';
            }
            $label = implode(' ', $parts);
            if (substr($od, 0, 10) === substr($rd, 0, 10)) {
                return 'Same Day · ' . $label;
            }
            return $label;
        } catch (Throwable $e) {
            return '';
        }
    }

    function epassRenderDurationBadge(?string $outDate, ?string $outTime, ?string $retDate, ?string $retTime): string {
        $label = epassFormatDuration($outDate, $outTime, $retDate, $retTime);
        if ($label === '') {
            return '';
        }
        return '<span class="epass-duration-box"><i data-lucide="calendar-range" style="width:12px;height:12px;flex-shrink:0;"></i> ' . htmlspecialchars($label) . '</span>';
    }

    function epassFormatStudentYear($year): string {
        $y = (int)$year;
        if ($y === 1) return '1st Year';
        if ($y === 2) return '2nd Year';
        if ($y === 3) return '3rd Year';
        if ($y === 4) return '4th Year';
        return $y > 0 ? ($y . 'th Year') : '';
    }
}
?>
