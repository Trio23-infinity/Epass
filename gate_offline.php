<?php
session_start();
require_once "config/db.php";
date_default_timezone_set('Asia/Kolkata');

$is_authorized_gate = false;
if (isset($_SESSION['faculty_id'])) {
    $stmt_gate = $conn->prepare("SELECT f_designation FROM erp_faculty WHERE f_id = ?");
    $stmt_gate->execute([$_SESSION['faculty_id']]);
    $fac_gate = $stmt_gate->fetch(PDO::FETCH_ASSOC);
    if ($fac_gate && in_array($fac_gate['f_designation'], ['Gate Security', 'Gate Staff'], true)) {
        $is_authorized_gate = true;
    }
}
if (!$is_authorized_gate) {
    header("Location: index.php");
    exit;
}

// Daily time at which the snapshot of approved e-passes is downloaded automatically (24h, IST)
$AUTO_DOWNLOAD_TIME = "11:30";
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Offline Gate Verification — Grace E-Pass</title>
<link rel="icon" type="image/png" href="assets/images/epass-logo.png">
<link rel="stylesheet" href="assets/css/epass-theme.css">
<style>
    .gate-shell { min-height: 100vh; display: flex; flex-direction: column; }
    .gate-main { flex: 1; }
    .gate-offline-stack { display: grid; gap: 20px; max-width: 1120px; margin: 0 auto; }
    .pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 12px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 700;
    }
    .pill.on { background: var(--success-bg); color: var(--success); }
    .pill.off { background: var(--danger-bg); color: var(--danger); }
    .pill.warn { background: var(--warning-bg); color: var(--warning); }
    .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        min-height: 40px;
        padding: 8px 15px;
        border-radius: 10px;
        border: 1px solid transparent;
        font-family: inherit;
        font-size: 13.5px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
    }
    .btn-primary, button {
        background: linear-gradient(135deg, #801553, #91145F);
        color: #fff;
        border: 1px solid transparent;
        border-radius: 10px;
        min-height: 42px;
        padding: 9px 16px;
        font-family: inherit;
        font-size: 13.5px;
        font-weight: 600;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 7px;
    }
    button:disabled { opacity: 0.55; cursor: not-allowed; }
    button.secondary, .btn-secondary {
        background: var(--surface);
        color: var(--primary);
        border: 1px solid var(--border);
    }
    button.secondary:hover:not(:disabled), .btn-secondary:hover:not(:disabled) {
        border-color: var(--primary);
        background: var(--surface-hover);
    }
    button.success { background: var(--success); color: #fff; }
    .card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-sm);
        padding: 22px;
    }
    .status-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
        gap: 12px;
        margin-bottom: 16px;
    }
    .stat {
        background: var(--background-soft);
        border: 1px solid var(--border);
        border-radius: var(--radius-md);
        padding: 12px 14px;
    }
    .stat .label { font-size: 12px; color: var(--text-secondary); font-weight: 600; margin-bottom: 4px; }
    .stat .value { font-size: 15px; font-weight: 700; color: var(--text-heading); }
    .pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 700;
    }
    .pill.on { background: var(--success-bg); color: var(--success); }
    .pill.off { background: var(--warning-bg); color: var(--warning); }
    .actions { display: flex; gap: 10px; flex-wrap: wrap; }
    .msg { display: none; margin-top: 12px; padding: 11px 14px; border-radius: 10px; font-size: 13.5px; font-weight: 600; }
    .msg.ok { display: block; background: var(--success-bg); color: var(--success); }
    .msg.warn { display: block; background: var(--warning-bg); color: var(--warning); }
    .msg.err { display: block; background: var(--danger-bg); color: var(--danger); }
    #regInput {
        width: 100%;
        min-height: 46px;
        margin-top: 12px;
        padding: 10px 14px;
        border: 1px solid var(--border);
        border-radius: 10px;
        font-family: inherit;
        font-size: 16px;
    }
    #regInput:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(128,21,83,0.12); }
    .switch-row { display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; color: var(--text-secondary); cursor: pointer; }
    .student {
        display: none;
        gap: 18px;
        margin-top: 16px;
        padding-top: 16px;
        border-top: 1px solid var(--border);
        align-items: flex-start;
    }
    .student img { width: 110px; height: 110px; object-fit: cover; border-radius: 12px; border: 2px solid var(--primary); }
    .student .details { flex: 1; }
    .student .details p { margin: 0 0 7px; font-size: 14px; }
    table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
    th { background: #F5EFF7; color: var(--text-heading); text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--border); }
    td { padding: 10px 12px; border-bottom: 1px solid var(--border); }
    #successModal {
        display: none;
        position: fixed;
        inset: 0;
        z-index: 3000;
        background: rgba(50,27,59,0.55);
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    #successModal .box {
        background: #fff;
        border-radius: 16px;
        padding: 28px;
        text-align: center;
        max-width: 390px;
        width: 100%;
    }
    #successModal .icon { font-size: 54px; color: var(--success); margin-bottom: 10px; }
    .gate-screen-border {
        display: none;
        position: fixed;
        inset: 0;
        pointer-events: none;
        z-index: 9999;
    }
    .gate-screen-border.is-green {
        display: block;
        border: 9px solid #16a34a;
        box-shadow: inset 0 0 44px rgba(22, 163, 74, 0.58);
        animation: gateGreenPulse 1.2s ease-in-out infinite;
    }
    .gate-screen-border.is-red {
        display: block;
        border: 9px solid #dc2626;
        box-shadow: inset 0 0 48px rgba(220, 38, 38, 0.65);
        animation: gateRedPulse 0.9s ease-in-out infinite;
    }
    @keyframes gateGreenPulse {
        0%, 100% { border-color: #16a34a; box-shadow: inset 0 0 44px rgba(22, 163, 74, 0.58); }
        50% { border-color: #22c55e; box-shadow: inset 0 0 64px rgba(34, 197, 94, 0.78); }
    }
    @keyframes gateRedPulse {
        0%, 100% { border-color: #dc2626; box-shadow: inset 0 0 48px rgba(220, 38, 38, 0.65); }
        50% { border-color: #ef4444; box-shadow: inset 0 0 72px rgba(239, 68, 68, 0.85); }
    }
    @media (max-width: 600px) {
        .student { flex-direction: column; }
        .student img { width: 100%; height: auto; max-height: 220px; }
        .actions button { flex: 1; justify-content: center; }
    }
</style>
</head>
<body>
<div id="gateScreenBorder" class="gate-screen-border"></div>
<div class="gate-shell">
<div id="successModal">
    <div class="box">
        <div class="icon">✔</div>
        <h1 style="margin:0 0 8px;font-size:21px;color:var(--text-heading);">STUDENT VERIFIED (OFFLINE)</h1>
        <p style="color:var(--text-secondary);margin:0;font-size:14px;">Outgoing time saved on this system. It will sync to the server automatically.</p>
    </div>
</div>

<header class="epass-navbar">
    <div class="epass-navbar-inner">
        <a href="gate_offline.php" class="epass-brand">
            <img src="assets/images/epass-logo.png" onerror="this.style.display='none'" alt="Grace E-Pass" class="epass-brand-logo">
            <span class="epass-brand-text">
                <span class="epass-brand-title">Grace E-Pass</span>
                <span class="epass-brand-sub">Offline Gate Verification</span>
            </span>
        </a>
        <div class="epass-nav-actions">
            <span class="pill off"><i data-lucide="wifi-off"></i> Offline Mode</span>
            <a href="gate_verification.php" class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="wifi"></i> Online Mode</a>
            <a href="gate_report.php?dept=&type=gate" class="epass-btn epass-btn-secondary epass-btn-sm"><i data-lucide="chart-column"></i> Reports</a>
            <a href="index.php?logout=1" class="epass-btn epass-btn-danger epass-btn-sm epass-btn-logout"><i data-lucide="log-out"></i> Logout</a>
        </div>
    </div>
</header>

<main class="gate-main epass-container">
    <div class="epass-page-header">
        <div class="epass-page-title-wrap">
            <div class="epass-heading-icon"><i data-lucide="wifi-off"></i></div>
            <div>
                <h1 class="epass-page-title">Offline Gate Verification</h1>
                <p class="epass-page-subtitle">Download approved passes and verify students even without internet</p>
            </div>
        </div>
    </div>
    <div class="gate-offline-stack">
    <div class="card">
        <div class="status-grid">
            <div class="stat"><div class="label">Network</div><div class="value"><span id="netPill" class="pill off">Checking…</span></div></div>
            <div class="stat"><div class="label">Offline data downloaded</div><div class="value" id="snapTime">Not downloaded</div></div>
            <div class="stat"><div class="label">Approved passes stored</div><div class="value" id="snapCount">0</div></div>
            <div class="stat"><div class="label">Verified offline (pending sync)</div><div class="value" id="pendingCount">0</div></div>
            <div class="stat"><div class="label">Next auto download</div><div class="value" id="nextAuto">—</div></div>
        </div>
        <div class="actions">
            <button id="btnDownload">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                Download Approved Passes
            </button>
            <button id="btnSync" class="secondary">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>
                Sync Verifications
            </button>
            <button id="btnSaveFile" class="secondary">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/></svg>
                Save JSON
            </button>
            <button id="btnImport" class="secondary">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
                Load JSON
            </button>
            <input type="file" id="importFile" accept=".json,application/json" style="display:none">
        </div>
        <div id="dataMsg" class="msg"></div>
    </div>

    <div class="card">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap">
            <h3 style="margin:0;color:var(--text-heading);">Scan / Enter Register Number</h3>
            <label class="switch-row"><input type="checkbox" id="autoVerify"> Auto-verify after 3 seconds (scanner mode)</label>
        </div>
        <form id="scanForm" autocomplete="off">
            <input type="text" id="regInput" maxlength="20" placeholder="Enter 12 Digit Register Number" autofocus>
        </form>
        <div id="scanMsg" class="msg"></div>

        <div class="student" id="studentCard">
            <img id="stuPhoto" src="../assets/img/profile/nouser.png" alt="Student Photo">
            <div class="details">
                <p><b>Name:</b> <span id="stuName"></span></p>
                <p><b>Reg No:</b> <span id="stuReg"></span></p>
                <p><b>Department / Year:</b> <span id="stuDept"></span></p>
                <p><b>Hostel:</b> <span id="stuHostel"></span></p>
                <p><b>Purpose:</b> <span id="stuPurpose"></span></p>
                <p><b>Out Time:</b> <span id="stuOut"></span> &nbsp; <b>Valid till:</b> <span id="stuValid"></span></p>
                <p><b>Status:</b> <span id="stuStatus"></span></p>
                <div id="autoBox" class="msg ok"></div>
                <div class="actions" id="verifyActions" style="margin-top:12px;">
                    <button class="success" id="btnVerify">Verify &amp; Allow Exit</button>
                    <button class="secondary" id="btnClear">Clear</button>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0;color:var(--text-heading);">Offline Verifications on this System</h3>
        <div style="overflow-x:auto">
            <table>
                <thead><tr><th>Time</th><th>Reg No</th><th>Name</th><th>Sync</th></tr></thead>
                <tbody id="logBody"><tr><td colspan="4" style="color:var(--text-muted)">No verifications yet.</td></tr></tbody>
            </table>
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
<script src="assets/js/epass-ui.js"></script>

<script>
const API = 'gate_offline_api.php';
const AUTO_TIME = '<?= $AUTO_DOWNLOAD_TIME ?>';   // HH:MM, local time of the security PC
const SYNC_EVERY_MS = 30000;
const RECENT_VERIFY_MS = 10 * 60 * 1000;           // show "already verified" for 10 minutes, like online page

/* ---------------- IndexedDB storage (photos make the snapshot too big for localStorage) ---------------- */
const DB_NAME = 'grace_epass_offline';
let dbPromise = null;
function db() {
    if (!dbPromise) {
        dbPromise = new Promise((resolve, reject) => {
            const req = indexedDB.open(DB_NAME, 1);
            req.onupgradeneeded = () => {
                const d = req.result;
                d.createObjectStore('meta');                         // key 'snapshot' -> snapshot JSON
                d.createObjectStore('verifications', { keyPath: 'id' }); // pass id -> local verification
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
    }
    return dbPromise;
}
async function idb(store, mode, fn) {
    const d = await db();
    return new Promise((resolve, reject) => {
        const tx = d.transaction(store, mode);
        const r = fn(tx.objectStore(store));
        tx.oncomplete = () => resolve(r && 'result' in r ? r.result : undefined);
        tx.onerror = () => reject(tx.error);
    });
}
const getSnapshot = () => idb('meta', 'readonly', s => s.get('snapshot'));
const putSnapshot = (snap) => idb('meta', 'readwrite', s => s.put(snap, 'snapshot'));
const getVerifications = () => idb('verifications', 'readonly', s => s.getAll());
const putVerification = (v) => idb('verifications', 'readwrite', s => s.put(v));

/* ---------------- State & helpers ---------------- */
let snapshot = null;          // {generated_at, for_date, passes:[...]}
let byReg = new Map();        // reg_no -> [passes]
let verifications = new Map();// pass id -> {id, reg_no, name, verified_at, synced, sync_result}
let online = false;
let current = null;           // pass currently on screen
let autoTimer = null;

const $ = (id) => document.getElementById(id);
const pad = (n) => String(n).padStart(2, '0');
function nowStr(d = new Date()) {
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}
function todayStr(d = new Date()) { return nowStr(d).slice(0, 10); }
function parseDT(s) { return s ? new Date(s.replace(' ', 'T')) : null; }
function fmt(s) {
    const d = parseDT(s);
    if (!d || isNaN(d)) return '—';
    return d.toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', hour12: true });
}
function showMsg(el, type, text) { el.className = 'msg ' + type; el.textContent = text; }
function hideMsg(el) { el.className = 'msg'; el.textContent = ''; }

function indexSnapshot() {
    byReg = new Map();
    for (const p of (snapshot?.passes || [])) {
        const k = String(p.reg_no).trim().toUpperCase();
        if (!byReg.has(k)) byReg.set(k, []);
        byReg.get(k).push(p);
    }
}

function autoDownloadDue(now = new Date()) {
    const [h, m] = AUTO_TIME.split(':').map(Number);
    const due = new Date(now); due.setHours(h, m, 0, 0);
    if (now < due) return false;
    // Due if we have no snapshot taken after today's auto time
    const gen = parseDT(snapshot?.generated_at);
    return !gen || gen < due;
}
function nextAutoLabel() {
    const [h, m] = AUTO_TIME.split(':').map(Number);
    const now = new Date(); const due = new Date(now); due.setHours(h, m, 0, 0);
    if (autoDownloadDue(now)) return 'Due now';
    if (now >= due) due.setDate(due.getDate() + 1);
    return fmt(nowStr(due));
}

async function renderStatus() {
    $('netPill').className = 'pill ' + (online ? 'on' : 'off');
    $('netPill').textContent = online ? 'Online' : 'Offline';
    $('snapTime').textContent = snapshot ? fmt(snapshot.generated_at) : 'Not downloaded';
    $('snapTime').style.color = snapshot && snapshot.for_date === todayStr() ? '' : 'var(--danger)';
    $('snapCount').textContent = snapshot ? snapshot.passes.length : 0;
    const pending = [...verifications.values()].filter(v => !v.synced).length;
    $('pendingCount').textContent = pending;
    $('nextAuto').textContent = nextAutoLabel();
    $('btnSync').disabled = !online || pending === 0;
    $('btnDownload').disabled = !online;

    const rows = [...verifications.values()].sort((a, b) => b.verified_at.localeCompare(a.verified_at));
    $('logBody').innerHTML = '';
    if (!rows.length) {
        $('logBody').innerHTML = '<tr><td colspan="4" style="color:#888">No verifications yet.</td></tr>';
        return;
    }
    for (const v of rows.slice(0, 200)) {
        const tr = document.createElement('tr');
        let sync = v.synced ? 'Synced' : 'Pending';
        if (v.sync_result === 'cancelled') sync = 'Pass was cancelled on server';
        else if (v.sync_result === 'already_verified') sync = '✅ Already verified online';
        else if (v.sync_result && !['synced', 'already_verified'].includes(v.sync_result)) sync = '' + v.sync_result;
        [fmt(v.verified_at), v.reg_no, v.name, sync].forEach(t => {
            const td = document.createElement('td'); td.textContent = t; tr.appendChild(td);
        });
        $('logBody').appendChild(tr);
    }
}

/* ---------------- Network: ping, download snapshot, sync ---------------- */
async function ping() {
    try {
        const r = await fetch(API + '?action=ping', { cache: 'no-store', credentials: 'same-origin' });
        online = r.ok;
    } catch (e) { online = false; }
    return online;
}

function saveJsonFile(snap) {
    const blob = new Blob([JSON.stringify(snap)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `epass_offline_${snap.for_date}_${snap.generated_at.slice(11, 16).replace(':', '')}.json`;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}

async function downloadSnapshot(auto = false) {
    $('btnDownload').disabled = true;
    showMsg($('dataMsg'), 'warn', 'Downloading approved e-passes…');
    try {
        const r = await fetch(API + '?action=export', { cache: 'no-store', credentials: 'same-origin' });
        if (r.status === 401) throw new Error('Session expired — please log in again, then download.');
        if (!r.ok) throw new Error('Server error ' + r.status);
        const snap = await r.json();
        if (snap.type !== 'grace_epass_offline_snapshot') throw new Error('Unexpected response from server.');
        snapshot = snap;
        await putSnapshot(snap);
        indexSnapshot();
        // Keep a copy as a .json file on the security PC as well
        if (auto) saveJsonFile(snap);
        showMsg($('dataMsg'), 'ok', `${auto ? 'Auto-download' : 'Download'} complete: ${snap.count} approved e-passes saved for offline verification (${fmt(snap.generated_at)}).`);
    } catch (e) {
        showMsg($('dataMsg'), 'err', 'Download failed: ' + e.message + (snapshot ? ' Using previously downloaded data.' : ''));
    }
    renderStatus();
}

let syncing = false;
async function syncPending() {
    if (syncing) return;
    const pending = [...verifications.values()].filter(v => !v.synced);
    if (!pending.length || !online) return;
    syncing = true;
    try {
        const r = await fetch(API + '?action=sync', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ verifications: pending.map(v => ({ id: v.id, reg_no: v.reg_no, verified_at: v.verified_at })) })
        });
        if (!r.ok) throw new Error('HTTP ' + r.status);
        const data = await r.json();
        for (const res of (data.results || [])) {
            const v = verifications.get(res.id);
            if (!v) continue;
            v.sync_result = res.result;
            // 'invalid' / 'not_found' / 'rejected' stay visible but are not retried forever
            v.synced = true;
            await putVerification(v);
        }
        const problems = (data.results || []).filter(x => !['synced', 'already_verified'].includes(x.result));
        if (problems.length) showMsg($('dataMsg'), 'warn', `${problems.length} offline verification(s) could not be applied on the server — see the list below.`);
    } catch (e) {
        // stay pending; retried on next cycle
    } finally {
        syncing = false;
        renderStatus();
    }
}

async function tick() {
    await ping();
    if (online && autoDownloadDue()) await downloadSnapshot(true);
    if (online) await syncPending();
    renderStatus();
}

/* ---------------- Verification ---------------- */
function findPass(reg) {
    const list = byReg.get(reg.trim().toUpperCase()) || [];
    const now = new Date();
    // Prefer an active, not-yet-used pass; otherwise one verified in the last 10 minutes
    let usable = null, recent = null, expired = null;
    for (const p of list) {
        const local = verifications.get(p.id);
        const usedAt = local ? parseDT(local.verified_at) : (p.verified_status > 0 ? parseDT(p.out_going_time) : null);
        if (usedAt) {
            if (now - usedAt <= RECENT_VERIFY_MS && (!recent || usedAt > recent.usedAt)) recent = { p, usedAt };
            continue;
        }
        const until = parseDT(p.valid_until);
        if (until && now <= until) { if (!usable || p.id > usable.id) usable = p; }
        else expired = p;
    }
    return { usable, recent, expired, any: list.length > 0 };
}

function clearStudent() {
    clearTimeout(autoTimer); autoTimer = null;
    current = null;
    $('studentCard').style.display = 'none';
    $('regInput').value = '';
    $('regInput').focus();
}

function showStudent(p, statusHtml, canVerify) {
    current = canVerify ? p : null;
    $('stuPhoto').src = p.photo || '../assets/img/profile/nouser.png';
    $('stuName').textContent = p.student_name || '';
    $('stuReg').textContent = p.reg_no;
    $('stuDept').textContent = [p.department, p.year ? 'Year ' + p.year : ''].filter(Boolean).join(' / ');
    $('stuHostel').textContent = p.hostel || '—';
    $('stuPurpose').textContent = p.purpose || '';
    $('stuOut').textContent = fmt(p.out_date + ' ' + p.out_time);
    $('stuValid').textContent = fmt(p.valid_until);
    $('stuStatus').innerHTML = statusHtml;
    $('btnVerify').style.display = canVerify ? '' : 'none';
    hideMsg($('autoBox'));
    $('studentCard').style.display = 'flex';
}

let lightTimer = null;
function setScreenLight(mode, durationMs = 0) {
    const b = $('gateScreenBorder');
    if (!b) return;
    clearTimeout(lightTimer);
    b.classList.remove('is-green', 'is-red');
    if (mode === 'green') b.classList.add('is-green');
    else if (mode === 'red') b.classList.add('is-red');
    if (durationMs > 0) {
        lightTimer = setTimeout(() => { b.classList.remove('is-green', 'is-red'); }, durationMs);
    }
}

function lookup(reg) {
    reg = reg.trim();
    hideMsg($('scanMsg'));
    setScreenLight('');
    clearTimeout(autoTimer);
    if (!reg) return;
    if (!snapshot) {
        showMsg($('scanMsg'), 'err', 'No offline data on this system. Download approved e-passes first.');
        setScreenLight('red');
        playWarningSound(); return;
    }
    const { usable, recent, expired, any } = findPass(reg);
    if (usable) {
        showStudent(usable, '<span style="color:var(--success);font-weight:bold">Approved</span>', true);
        playSuccessSound();
        if ($('autoVerify').checked) {
            let t = 3;
            showMsg($('autoBox'), 'ok', `Auto verification in ${t} seconds...`);
            autoTimer = setInterval(() => {
                t--;
                if (t <= 0) { clearInterval(autoTimer); verifyCurrent(); }
                else showMsg($('autoBox'), 'ok', `Auto verification in ${t} seconds...`);
            }, 1000);
        }
        return;
    }
    if (recent) {
        showStudent(recent.p, `<span style="color:var(--danger);font-weight:bold;background:#ffebee;padding:5px 10px;border-radius:5px;border:1px solid #ffcdd2">ALREADY VERIFIED</span> <small>at ${fmt(nowStr(recent.usedAt))}</small>`, false);
        setScreenLight('red');
        playWarningSound(); return;
    }
    $('studentCard').style.display = 'none';
    if (expired) showMsg($('scanMsg'), 'err', `E-pass for ${expired.student_name} (${reg}) has expired (valid till ${fmt(expired.valid_until)}).`);
    else if (any) showMsg($('scanMsg'), 'err', `No active approved e-pass for ${reg}.`);
    else showMsg($('scanMsg'), 'err', `No approved e-pass found for ${reg} in offline data downloaded at ${fmt(snapshot.generated_at)}.`);
    setScreenLight('red');
    playWarningSound();
}

async function verifyCurrent() {
    if (!current) return;
    const p = current;
    const v = { id: p.id, reg_no: p.reg_no, name: p.student_name, verified_at: nowStr(), synced: false, sync_result: null };
    verifications.set(p.id, v);
    await putVerification(v);
    current = null;
    $('successModal').style.display = 'flex';
    setScreenLight('green', 7000);
    playSuccessSound();
    renderStatus();
    if (online) syncPending();
    setTimeout(() => { $('successModal').style.display = 'none'; clearStudent(); }, 7000);
}

/* ---------------- Import / export file ---------------- */
$('btnSaveFile').onclick = () => {
    if (!snapshot) { showMsg($('dataMsg'), 'err', 'Nothing to save yet — download first.'); return; }
    saveJsonFile(snapshot);
};
$('btnImport').onclick = () => $('importFile').click();
$('importFile').onchange = async (e) => {
    const f = e.target.files[0]; e.target.value = '';
    if (!f) return;
    try {
        const snap = JSON.parse(await f.text());
        if (snap.type !== 'grace_epass_offline_snapshot' || !Array.isArray(snap.passes)) throw new Error('Not an e-pass offline file.');
        snapshot = snap; await putSnapshot(snap); indexSnapshot();
        showMsg($('dataMsg'), snap.for_date === todayStr() ? 'ok' : 'warn',
            `Loaded ${snap.passes.length} e-passes from file (downloaded ${fmt(snap.generated_at)}).` + (snap.for_date === todayStr() ? '' : ' Warning: this file is not from today.'));
    } catch (err) {
        showMsg($('dataMsg'), 'err', 'Could not load file: ' + err.message);
    }
    renderStatus();
};

/* ---------------- Wiring ---------------- */
$('btnDownload').onclick = () => downloadSnapshot(false);
$('btnSync').onclick = () => syncPending();
$('btnVerify').onclick = () => { clearTimeout(autoTimer); verifyCurrent(); };
$('btnClear').onclick = clearStudent;
$('scanForm').onsubmit = (e) => { e.preventDefault(); lookup($('regInput').value); $('regInput').select(); };
$('regInput').addEventListener('input', function () {
    if (this.value.trim().length >= 12) setTimeout(() => { lookup(this.value); this.select(); }, 200);
});
document.addEventListener('click', (e) => {
    if (!['INPUT', 'BUTTON', 'A', 'LABEL'].includes(e.target.tagName)) $('regInput').focus();
});
try {
    $('autoVerify').checked = localStorage.getItem('offlineAutoVerify') !== 'false';
    $('autoVerify').onchange = function () { localStorage.setItem('offlineAutoVerify', this.checked); };
} catch (e) { $('autoVerify').checked = true; }
window.addEventListener('online', tick);
window.addEventListener('offline', () => { online = false; renderStatus(); });

/* ---------------- Sounds (same tones as online gate page) ---------------- */
function playWarningSound() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const o = ctx.createOscillator(), g = ctx.createGain(), now = ctx.currentTime, d = 3;
        o.type = 'sawtooth'; o.frequency.setValueAtTime(300, now);
        for (let i = 0; i < d; i++) { o.frequency.exponentialRampToValueAtTime(800, now + i + .5); o.frequency.exponentialRampToValueAtTime(300, now + i + 1); }
        g.gain.setValueAtTime(1, now); g.gain.linearRampToValueAtTime(0, now + d);
        o.connect(g); g.connect(ctx.destination); o.start(); o.stop(now + d);
        setTimeout(() => ctx.close(), (d + 1) * 1000);
    } catch (e) {}
}
function playSuccessSound() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)(), now = ctx.currentTime;
        [[523.25, 0], [659.25, .2], [783.99, .4], [1046.5, .6]].forEach(([f, t]) => {
            const o = ctx.createOscillator(), g = ctx.createGain();
            o.type = 'triangle'; o.frequency.setValueAtTime(f, now + t);
            g.gain.setValueAtTime(0, now + t); g.gain.linearRampToValueAtTime(1, now + t + .1);
            g.gain.exponentialRampToValueAtTime(.01, now + t + 2);
            o.connect(g); g.connect(ctx.destination); o.start(now + t); o.stop(now + t + 2);
        });
        setTimeout(() => ctx.close(), 4000);
    } catch (e) {}
}

/* ---------------- Boot ---------------- */
(async function init() {
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('gate_offline_sw.js').catch(() => {});
    }
    try {
        snapshot = (await getSnapshot()) || null;
        indexSnapshot();
        const cutoff = nowStr(new Date(Date.now() - 7 * 86400000));
        for (const v of (await getVerifications()) || []) {
            // Drop synced records older than 7 days so storage doesn't grow forever
            if (v.synced && v.verified_at < cutoff) idb('verifications', 'readwrite', s => s.delete(v.id));
            else verifications.set(v.id, v);
        }
    } catch (e) {
        showMsg($('dataMsg'), 'err', 'Browser storage unavailable: offline mode cannot save data on this browser.');
    }
    renderStatus();
    await tick();
    if (online && !snapshot) await downloadSnapshot(false);
    setInterval(tick, SYNC_EVERY_MS);
    $('regInput').focus();
})();
</script>
</body>
</html>