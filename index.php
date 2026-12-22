<?php
require_once "config/db.php";

if (isset($_GET['logout'])) {
    session_unset();
    session_destroy();
    header("Location: index.php");
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login_id = trim($_POST['login_id'] ?? '');

    if ($login_id === '') {
        $error = 'Please enter your Student Reg No or Faculty ID.';
    } else {
        // Clear previous session identity before bridging new user
        unset(
            $_SESSION['user_id'],
            $_SESSION['student_id'],
            $_SESSION['student_regno'],
            $_SESSION['student_name'],
            $_SESSION['student_dept'],
            $_SESSION['faculty_id'],
            $_SESSION['advisor_id'],
            $_SESSION['hod_id'],
            $_SESSION['warden_id'],
            $_SESSION['head_warden_id'],
            $_SESSION['principal_id']
        );

        // 1. Check Student by stu_regno
        $stmt = $conn->prepare("SELECT * FROM erp_student WHERE stu_regno = ? LIMIT 1");
        $stmt->execute([$login_id]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($student) {
            if (isset($student['stu_status']) && strcasecmp(trim($student['stu_status']), 'Discontinued') === 0) {
                $error = 'This student account is marked as Discontinued.';
            } else {
                $_SESSION['user_id'] = $student['stu_regno'];
                $_SESSION['student_id'] = $student['stu_id'];
                $_SESSION['student_regno'] = $student['stu_regno'];
                $_SESSION['student_name'] = trim($student['stu_fname'] . ' ' . $student['stu_lname']);

                $mapped_dept = 'Unknown';
                if (strlen($student['stu_regno']) >= 9) {
                    $branchCode = substr($student['stu_regno'], 6, 3);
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
                        $mapped_dept = $mapping[$branchCode];
                    }
                }
                if ($mapped_dept === 'Unknown' && !empty($student['stu_dept'])) {
                    $mapped_dept = $student['stu_dept'];
                }
                $_SESSION['student_dept'] = $mapped_dept;
                session_write_close();

                header("Location: student_epass.php");
                exit;
            }
        } else {
            // 2. Check Faculty by f_id
            $stmt = $conn->prepare("SELECT * FROM erp_faculty WHERE f_id = ? LIMIT 1");
            $stmt->execute([$login_id]);
            $fac = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($fac) {
                $facStatus = strtolower(trim((string)($fac['f_status'] ?? '')));
                if ($facStatus === 'discontinued' || $facStatus === 'inactive') {
                    $error = 'This faculty account is marked as ' . htmlspecialchars(trim((string)$fac['f_status'])) . ' and is not allowed to sign in.';
                } else {
                $_SESSION['user_id'] = $fac['f_id'];
                $_SESSION['faculty_id'] = $fac['f_id'];

                if (!empty($fac['cls_id']) && (int)$fac['cls_id'] > 0) {
                    $_SESSION['advisor_id'] = $fac['f_id'];
                }
                if (($fac['f_designation'] ?? '') === 'HOD' || ($fac['f_role'] ?? '') == 1) {
                    $_SESSION['hod_id'] = $fac['f_id'];
                }
                if (epassGetRtGender((string)($fac['f_id'] ?? '')) !== null) {
                    $_SESSION['warden_id'] = $fac['f_id'];
                }

                $isHeadWarden = (($fac['f_id'] ?? '') === 'headwarden' || strcasecmp(trim((string)($fac['f_designation'] ?? '')), 'Head warden') === 0);
                if ($isHeadWarden) {
                    $_SESSION['head_warden_id'] = $fac['f_id'];
                }

                $allowed_as_principal = false;
                if (!$isHeadWarden) {
                    $role_candidates = ['role', 'f_role', 'designation', 'f_designation', 'user_type', 'type', 'position', 'f_position', 'is_principal', 'isPrincipal'];
                    foreach ($role_candidates as $rk) {
                        if (isset($fac[$rk]) && $fac[$rk] !== null) {
                            $lv = strtolower(trim((string)$fac[$rk]));
                            if ($lv === 'principal' || strpos($lv, 'principal') !== false || $lv === '1' || $lv === 'yes' || $lv === 'y') {
                                $allowed_as_principal = true;
                                break;
                            }
                        }
                    }
                }
                if ($allowed_as_principal) {
                    $_SESSION['principal_id'] = $fac['f_id'];
                }

                $desig = $fac['f_designation'] ?? '';
                session_write_close();
                if ($desig === 'Gate Security' || $desig === 'Gate Staff') {
                    header("Location: gate_verification.php");
                } elseif (isset($_SESSION['head_warden_id'])) {
                    header("Location: head_warden_epass.php");
                } elseif (isset($_SESSION['principal_id'])) {
                    header("Location: principal_epass.php");
                } elseif (isset($_SESSION['warden_id'])) {
                    header("Location: warden_epass.php");
                } elseif (isset($_SESSION['hod_id'])) {
                    header("Location: hod_epass.php");
                } elseif (isset($_SESSION['advisor_id'])) {
                    header("Location: advisor_epass.php");
                } else {
                    header("Location: gate_report.php");
                }
                exit;
                }
            } else {
                $error = 'No Student Reg No or Faculty ID found for "' . htmlspecialchars($login_id) . '".';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Grace E-Pass — Sign In</title>
    <link rel="icon" type="image/png" href="assets/images/epass-logo.png">
    <link rel="stylesheet" href="assets/css/epass-theme.css">
    <style>
        .login-shell {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .login-main {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 24px;
        }
        .login-grid {
            width: 100%;
            max-width: 1120px;
            display: grid;
            grid-template-columns: 1.15fr 0.85fr;
            gap: 48px;
            align-items: center;
        }
        .login-hero {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }
        .login-hero-logo {
            width: 105px;
            height: auto;
            object-fit: contain;
            margin-bottom: 18px;
            animation: epassFadeIn 320ms ease both;
            transition: transform var(--transition);
        }
        .login-hero-logo:hover {
            transform: scale(1.03);
        }
        .login-hero-title {
            margin: 0 0 12px;
            font-size: 34px;
            font-weight: 700;
            color: var(--text-heading);
            letter-spacing: -0.025em;
            line-height: 1.15;
        }
        .login-hero-desc {
            margin: 0 0 28px;
            font-size: 16px;
            color: var(--text-secondary);
            max-width: 460px;
            line-height: 1.6;
        }
        .campus-illustration {
            width: 100%;
            max-width: 440px;
            height: auto;
            opacity: 0.42;
            color: var(--primary);
        }
        .login-card {
            width: 100%;
            max-width: 410px;
            justify-self: end;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-md);
            padding: 34px 30px;
        }
        .login-card-title {
            margin: 0 0 6px;
            font-size: 22px;
            font-weight: 700;
            color: var(--text-heading);
        }
        .login-card-sub {
            margin: 0 0 22px;
            font-size: 14px;
            color: var(--text-secondary);
        }
        .login-alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 14px;
            border-radius: var(--radius-sm);
            background: var(--danger-bg);
            color: var(--danger);
            border: 1px solid rgba(220, 38, 38, 0.25);
            font-size: 13.5px;
            font-weight: 500;
            margin-bottom: 18px;
        }
        .login-alert svg {
            width: 18px;
            height: 18px;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .login-label {
            display: block;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--text-heading);
            margin-bottom: 8px;
        }
        .login-submit {
            width: 100%;
            margin-top: 16px;
        }
        .session-bridge {
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
        }
        .session-bridge-title {
            font-size: 12.5px;
            color: var(--text-secondary);
            margin-bottom: 10px;
        }
        .session-bridge-links {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        @media (max-width: 900px) {
            .login-grid {
                grid-template-columns: 1fr;
                gap: 24px;
                text-align: center;
            }
            .login-hero {
                align-items: center;
            }
            .login-hero-logo {
                width: 78px;
                margin-bottom: 12px;
            }
            .login-hero-title {
                font-size: 24px;
            }
            .login-hero-desc {
                font-size: 14px;
                margin-bottom: 16px;
            }
            .campus-illustration {
                max-width: 280px;
            }
            .login-card {
                max-width: 100%;
                justify-self: center;
                padding: 24px 20px;
                text-align: left;
            }
        }
        @media (max-width: 480px) {
            .login-main {
                padding: 20px 14px;
            }
        }
    </style>
</head>
<body>
<div class="login-shell">
    <header class="epass-navbar">
        <div class="epass-navbar-inner">
            <a href="index.php" class="epass-brand">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass Logo" class="epass-brand-logo">
                <span class="epass-brand-text">
                    <span class="epass-brand-title">Grace E-Pass</span>
                    <span class="epass-brand-sub">Grace College of Engineering</span>
                </span>
            </a>
        </div>
    </header>

    <main class="login-main">
        <div class="login-grid">
            <section class="login-hero">
                <img src="assets/images/epass-logo.png" alt="Grace E-Pass" class="login-hero-logo">
                <h1 class="login-hero-title">Grace E-Pass</h1>
                <p class="login-hero-desc">
                    Apply for college outpasses, track approvals, and manage your e-pass requests with ease.
                </p>
                <!-- Minimal burgundy college campus line illustration -->
                <svg class="campus-illustration" viewBox="0 0 460 150" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <!-- Ground line -->
                    <line x1="12" y1="138" x2="448" y2="138" />
                    <!-- Left trees -->
                    <path d="M52 138 v-24" />
                    <circle cx="52" cy="98" r="16" />
                    <path d="M84 138 v-18" />
                    <circle cx="84" cy="108" r="12" />
                    <!-- Left wing -->
                    <rect x="114" y="74" width="66" height="64" rx="2" />
                    <line x1="126" y1="88" x2="126" y2="98" />
                    <line x1="142" y1="88" x2="142" y2="98" />
                    <line x1="158" y1="88" x2="158" y2="98" />
                    <line x1="126" y1="110" x2="126" y2="120" />
                    <line x1="142" y1="110" x2="142" y2="120" />
                    <line x1="158" y1="110" x2="158" y2="120" />
                    <!-- Main central building -->
                    <rect x="180" y="48" width="100" height="90" rx="2" />
                    <polygon points="174,48 230,22 286,48" />
                    <circle cx="230" cy="39" r="4" />
                    <line x1="230" y1="14" x2="230" y2="22" />
                    <path d="M230 14 l12 4 l-12 4" />
                    <!-- Pillars & entrance -->
                    <rect x="214" y="102" width="32" height="36" rx="2" />
                    <line x1="230" y1="102" x2="230" y2="138" />
                    <rect x="194" y="64" width="14" height="18" rx="1" />
                    <rect x="223" y="64" width="14" height="18" rx="1" />
                    <rect x="252" y="64" width="14" height="18" rx="1" />
                    <!-- Right wing -->
                    <rect x="280" y="74" width="66" height="64" rx="2" />
                    <line x1="296" y1="88" x2="296" y2="98" />
                    <line x1="312" y1="88" x2="312" y2="98" />
                    <line x1="328" y1="88" x2="328" y2="98" />
                    <line x1="296" y1="110" x2="296" y2="120" />
                    <line x1="312" y1="110" x2="312" y2="120" />
                    <line x1="328" y1="110" x2="328" y2="120" />
                    <!-- Right trees -->
                    <path d="M376 138 v-20" />
                    <circle cx="376" cy="106" r="13" />
                    <path d="M408 138 v-25" />
                    <circle cx="408" cy="96" r="16" />
                </svg>
            </section>

            <section class="login-card">
                <h2 class="login-card-title">Sign in to Grace E-Pass</h2>
                <p class="login-card-sub">Enter your Student Reg No or Faculty ID to continue.</p>

                <?php if ($error !== ''): ?>
                    <div class="login-alert" role="alert">
                        <i data-lucide="triangle-alert"></i>
                        <span><?= $error ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" action="index.php" autocomplete="off">
                    <label for="login_id" class="login-label">Student Reg No / Faculty ID</label>
                    <div class="epass-input-wrap">
                        <span class="epass-input-icon"><i data-lucide="circle-user-round"></i></span>
                        <input
                            type="text"
                            class="epass-input"
                            id="login_id"
                            name="login_id"
                            placeholder="e.g. 950323243003 or GCOE008"
                            value="<?= htmlspecialchars($_POST['login_id'] ?? '') ?>"
                            required
                            autofocus
                        >
                    </div>
                    <button type="submit" class="epass-btn epass-btn-primary epass-btn-login login-submit">
                        <span>Login</span>
                        <i data-lucide="log-in"></i>
                    </button>
                </form>

                <?php if (isset($_SESSION['user_id'])): ?>
                    <div class="session-bridge">
                        <div class="session-bridge-title">
                            Signed in as <strong><?= htmlspecialchars($_SESSION['user_id']) ?></strong>
                        </div>
                        <div class="session-bridge-links">
                            <?php if (isset($_SESSION['student_regno'])): ?>
                                <a href="student_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="graduation-cap"></i> Student ePass
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['advisor_id'])): ?>
                                <a href="advisor_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="users-round"></i> Advisor
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['hod_id'])): ?>
                                <a href="hod_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="network"></i> HOD
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['warden_id'])): ?>
                                <a href="warden_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="building-2"></i> RT
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['head_warden_id'])): ?>
                                <a href="head_warden_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="shield-check"></i> Head Warden
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['principal_id'])): ?>
                                <a href="principal_epass.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="landmark"></i> Principal
                                </a>
                            <?php endif; ?>
                            <?php if (isset($_SESSION['faculty_id'])): ?>
                                <a href="gate_report.php" class="epass-btn epass-btn-secondary epass-btn-sm">
                                    <i data-lucide="chart-column"></i> Gate Report
                                </a>
                            <?php endif; ?>
                            <a href="index.php?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout">
                                <i data-lucide="log-out"></i> Logout
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>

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
<script src="assets/js/epass-ui.js"></script>
</body>
</html>
