<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 86400); // 24 hours
    ini_set('session.cookie_lifetime', 86400);
    session_set_cookie_params(86400);
    session_start();
}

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
    $pdo = $conn;
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Session Bridging: Automatically login users who are already logged in via main GracER portal
if (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    
    // Check if Student
    if (!isset($_SESSION['student_regno'])) {
        $stmt = $conn->prepare("SELECT * FROM erp_student WHERE stu_regno = ?");
        $stmt->execute([$userId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($student && (!isset($student['stu_status']) || strcasecmp(trim($student['stu_status']), 'Discontinued') !== 0)) {
            $_SESSION['student_id'] = $student['stu_id'];
            $_SESSION['student_regno'] = $student['student_regno'] = $student['stu_regno'];
            $_SESSION['student_name'] = $student['stu_fname'] . " " . $student['stu_lname'];
            
            // Replicate student department mapping
            $mapped_dept = 'Unknown';
            if (strlen($userId) >= 9) {
                $branchCode = substr($userId, 6, 3);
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
                    $mapped_dept = $mapping[$branchCode];
                }
            }
            if ($mapped_dept === 'Unknown' && !empty($student['stu_dept'])) {
                $mapped_dept = $student['stu_dept'];
            }
            $_SESSION['student_dept'] = $mapped_dept;
        }
    }
    
    // Check if Faculty
    if (isset($conn)) {
        $stmt = $conn->prepare("SELECT * FROM erp_faculty WHERE f_id = ?");
        $stmt->execute([$userId]);
        $fac = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($fac) {
            $_SESSION['faculty_id'] = $fac['f_id'];
            
            // 1. Advisor Check (must have a class assignment)
            if (!isset($_SESSION['advisor_id']) && !empty($fac['cls_id'])) {
                $_SESSION['advisor_id'] = $fac['f_id'];
            }
            
            // 2. HOD Check (designation is HOD or role is 1)
            if (!isset($_SESSION['hod_id']) && ($fac['f_designation'] == 'HOD' || $fac['f_role'] == 1)) {
                $_SESSION['hod_id'] = $fac['f_id'];
            }
            
            // 3. Warden Check
            if (!isset($_SESSION['warden_id']) && ($fac['f_designation'] == 'Boys Warden' || $fac['f_designation'] == 'Girls Warden')) {
                $_SESSION['warden_id'] = $fac['f_id'];
            }
            
            // 4. Principal Check
            if (!isset($_SESSION['principal_id'])) {
                $allowed_as_principal = false;
                $role_candidates = ['role', 'f_role', 'designation', 'f_designation', 'user_type', 'type', 'position', 'f_position', 'is_principal', 'isPrincipal'];
                foreach ($role_candidates as $rk) {
                    if (isset($fac[$rk]) && $fac[$rk] !== null) {
                        $v = trim((string) $fac[$rk]);
                        $lv = strtolower($v);
                        if ($lv === 'principal' || strpos($lv, 'principal') !== false || $lv === '1' || $lv === 'yes' || $lv === 'y') {
                            $allowed_as_principal = true;
                            break;
                        }
                    }
                }
                if ($allowed_as_principal) {
                    $_SESSION['principal_id'] = $fac['f_id'];
                }
            }
        }
    }
}
?>
