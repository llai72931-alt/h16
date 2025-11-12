<?php
require_once '../config/config.php';

// Require admin login
if (!isset($_SESSION['admin_id']) || $_SESSION['user_type'] !== 'admin') {
    header('Location: ../login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
    exit();
}

$admin_id   = $_SESSION['admin_id'];
$report_type = $_GET['type'] ?? 'overview';
$date_from   = $_GET['date_from'] ?? date('Y-m-01');
$date_to     = $_GET['date_to']   ?? date('Y-m-d');

$total_patients = $total_doctors = $total_appointments = $active_users = $inactive_users = 0;
$appointments_by_status = $appointments_by_doctor = $daily_appointments = $recent_feedback = [];
$feedback_stats = ['avg_rating'=>0,'total_feedback'=>0];
$daily_start = date('Y-m-d', strtotime('-6 days'));
$daily_end   = date('Y-m-d');
$appointment_outcome = [
    'requested'         => 0,
    'confirmed'         => 0,
    'cancelled_patient' => 0,
    'cancelled_staff'   => 0,
    'completed'         => 0,
];
$receptionist_totals = [];
$receptionist_daily  = [];
$receptionist_weekly = [];
$doctor_change_stats = [];
$user_modifications  = [];
$feedback_by_doctor   = [];
$feedback_by_department = [];
$feedback_highlights = [];

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients"); $stmt->execute(); $total_patients = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM doctors");  $stmt->execute(); $total_doctors  = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) BETWEEN ? AND ?");
    $stmt->execute([$date_from,$date_to]); $total_appointments = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status = 'active'");   $stmt->execute(); $active_users   = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status = 'inactive'"); $stmt->execute(); $inactive_users = (int)$stmt->fetchColumn();

    // status
    $stmt = $pdo->prepare("SELECT LOWER(status) status, COUNT(*) count
                           FROM appointments
                           WHERE DATE(appointment_date) BETWEEN ? AND ?
                           GROUP BY LOWER(status)");
    $stmt->execute([$date_from,$date_to]);
    $appointments_by_status = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // by doctor
    $stmt = $pdo->prepare("SELECT d.name doctor_name, d.specialization, COUNT(a.id) appointment_count
                           FROM doctors d
                           LEFT JOIN appointments a ON d.id=a.doctor_id
                                AND DATE(a.appointment_date) BETWEEN ? AND ?
                           GROUP BY d.id,d.name,d.specialization
                           ORDER BY appointment_count DESC");
    $stmt->execute([$date_from,$date_to]);
    $appointments_by_doctor = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // last 7 days
    $date_from_ts = strtotime($date_from) ?: strtotime(date('Y-m-01'));
    $date_to_ts   = strtotime($date_to)   ?: strtotime(date('Y-m-d'));
    if ($date_from_ts > $date_to_ts) {
        [$date_from_ts, $date_to_ts] = [$date_to_ts, $date_from_ts];
    }
    $today_ts      = strtotime(date('Y-m-d'));
    $daily_end_ts  = min($date_to_ts, $today_ts);
    $daily_start_ts = max($date_from_ts, strtotime('-6 days', $daily_end_ts));
    $daily_start   = date('Y-m-d', $daily_start_ts);
    $daily_end     = date('Y-m-d', $daily_end_ts);
    $stmt = $pdo->prepare("SELECT DATE(appointment_date) date, COUNT(*) count
                           FROM appointments
                           WHERE DATE(appointment_date) BETWEEN ? AND ?
                           GROUP BY DATE(appointment_date)
                           ORDER BY date ASC");
    $stmt->execute([$daily_start, $daily_end]);
    $daily_appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // feedback summary
    $stmt = $pdo->prepare("SELECT AVG(rating) avg_rating, COUNT(*) total_feedback
                           FROM feedback
                           WHERE DATE(created_at) BETWEEN ? AND ?");
    $stmt->execute([$date_from,$date_to]);
    $feedback_stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['avg_rating'=>0,'total_feedback'=>0];

    $stmt = $pdo->prepare("SELECT f.*, p.name patient_name, d.name doctor_name, COALESCE(dep.name, d.specialization) AS department_name
                           FROM feedback f
                           JOIN patients p ON f.patient_id=p.id
                           JOIN doctors d  ON f.doctor_id=d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           WHERE DATE(f.created_at) BETWEEN ? AND ?
                           ORDER BY f.created_at DESC
                           LIMIT 10");
    $stmt->execute([$date_from,$date_to]);
    $recent_feedback = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // appointment outcome comparison
    $stmt = $pdo->prepare("SELECT
                               SUM(CASE WHEN LOWER(status)='pending' THEN 1 ELSE 0 END)   AS requested,
                               SUM(CASE WHEN LOWER(status)='confirmed' THEN 1 ELSE 0 END) AS confirmed,
                               SUM(CASE WHEN LOWER(status)='cancelled' THEN 1 ELSE 0 END) AS cancelled_total,
                               SUM(CASE WHEN LOWER(status)='cancelled' AND handled_by_receptionist_id IS NULL THEN 1 ELSE 0 END) AS cancelled_patient,
                               SUM(CASE WHEN LOWER(status)='cancelled' AND handled_by_receptionist_id IS NOT NULL THEN 1 ELSE 0 END) AS cancelled_staff,
                               SUM(CASE WHEN LOWER(status)='completed' THEN 1 ELSE 0 END) AS completed
                           FROM appointments
                           WHERE DATE(appointment_date) BETWEEN ? AND ?");
    $stmt->execute([$date_from,$date_to]);
    $outcome_row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($outcome_row) {
        foreach ($outcome_row as $key => $value) {
            if ($value !== null) {
                $appointment_outcome[$key] = (int)$value;
            }
        }
    }

    // receptionist handled activity
    $stmt = $pdo->prepare("SELECT r.id, r.name,
                                  SUM(CASE WHEN LOWER(a.status) IN ('confirmed','rejected') THEN 1 ELSE 0 END) AS total_actions,
                                  SUM(CASE WHEN LOWER(a.status)='confirmed' THEN 1 ELSE 0 END) AS confirmed_actions,
                                  SUM(CASE WHEN LOWER(a.status)='rejected' THEN 1 ELSE 0 END) AS rejected_actions
                           FROM receptionists r
                           LEFT JOIN appointments a
                                  ON a.handled_by_receptionist_id = r.id
                                 AND a.handled_at IS NOT NULL
                                 AND LOWER(a.status) IN ('confirmed','rejected')
                                 AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY r.id, r.name
                           ORDER BY total_actions DESC, r.name ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT DATE(a.handled_at) AS handled_date,
                                  SUM(CASE WHEN LOWER(a.status) IN ('confirmed','rejected') THEN 1 ELSE 0 END) AS total_actions,
                                  SUM(CASE WHEN LOWER(a.status)='confirmed' THEN 1 ELSE 0 END) AS confirmed_actions,
                                  SUM(CASE WHEN LOWER(a.status)='rejected' THEN 1 ELSE 0 END) AS rejected_actions
                           FROM appointments a
                           WHERE a.handled_at IS NOT NULL
                           AND LOWER(a.status) IN ('confirmed','rejected')
                             AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY DATE(a.handled_at)
                           ORDER BY handled_date ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_daily = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT DATE_FORMAT(a.handled_at, '%x-W%v') AS week_key,
                                  MIN(DATE(a.handled_at)) AS week_start,
                                  MAX(DATE(a.handled_at)) AS week_end,
                                  SUM(CASE WHEN LOWER(a.status) IN ('confirmed','rejected') THEN 1 ELSE 0 END) AS total_actions
                           FROM appointments a
                           WHERE a.handled_at IS NOT NULL
                           AND LOWER(a.status) IN ('confirmed','rejected')
                             AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY week_key
                           ORDER BY week_start DESC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_weekly = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT r.id, COUNT(p.id) AS registrations
                           FROM receptionists r
                           LEFT JOIN patients p
                                  ON p.registered_by_receptionist_id = r.id
                                 AND DATE(p.created_at) BETWEEN ? AND ?
                           GROUP BY r.id");
    $stmt->execute([$date_from,$date_to]);
    $registration_map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $registration_map[$row['id']] = (int)$row['registrations'];
    }
    foreach ($receptionist_totals as &$row) {
        $rid = (int)$row['id'];
        $row['registrations'] = $registration_map[$rid] ?? 0;
    }
    unset($row);

    // doctor cancellations & reschedules frequency
    $stmt = $pdo->prepare("SELECT d.id, d.name, COALESCE(dep.name, d.specialization) AS department_name,
                                  SUM(
                                      CASE
                                          WHEN LOWER(a.status) = 'cancelled'
                                               AND a.status_updated_by_role = 'doctor'
                                               AND DATE(COALESCE(a.status_updated_at, a.updated_at)) BETWEEN ? AND ?
                                          THEN 1 ELSE 0 END
                                  ) AS cancelled_by_doctor,
                                  SUM(
                                      CASE
                                          WHEN a.appointment_updated_by_role = 'doctor'
                                               AND DATE(COALESCE(a.appointment_updated_at, a.updated_at)) BETWEEN ? AND ?
                                          THEN 1 ELSE 0 END
                                  ) AS rescheduled_by_doctor
                           FROM doctors d
                           LEFT JOIN appointments a
                                  ON a.doctor_id = d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           GROUP BY d.id, d.name, department_name
                           ORDER BY cancelled_by_doctor DESC, rescheduled_by_doctor DESC, d.name ASC");
    $stmt->execute([$date_from,$date_to,$date_from,$date_to]);
    $doctor_change_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // user modification log across profiles
    $mod_sql = "SELECT role, entity_id, name, email, updated_at, created_at FROM (
                    SELECT 'Patient' AS role, id AS entity_id, name, email, updated_at, created_at
                    FROM patients
                    WHERE updated_at IS NOT NULL AND updated_at > created_at AND DATE(updated_at) BETWEEN ? AND ?
                    UNION ALL
                    SELECT 'Doctor' AS role, id AS entity_id, name, email, updated_at, created_at
                    FROM doctors
                    WHERE updated_at IS NOT NULL AND updated_at > created_at AND DATE(updated_at) BETWEEN ? AND ?
                    UNION ALL
                    SELECT 'Receptionist' AS role, id AS entity_id, name, email, updated_at, created_at
                    FROM receptionists
                    WHERE updated_at IS NOT NULL AND updated_at > created_at AND DATE(updated_at) BETWEEN ? AND ?
                    UNION ALL
                    SELECT 'Admin' AS role, id AS entity_id, name, email, updated_at, created_at
                    FROM admins
                    WHERE updated_at IS NOT NULL AND updated_at > created_at AND DATE(updated_at) BETWEEN ? AND ?
                ) AS logs
                ORDER BY updated_at DESC
                LIMIT 30";
    $stmt = $pdo->prepare($mod_sql);
    $stmt->execute([$date_from,$date_to,$date_from,$date_to,$date_from,$date_to,$date_from,$date_to]);
    $user_modifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // feedback reports grouped by doctor & department
    $stmt = $pdo->prepare("SELECT d.id, d.name, COALESCE(dep.name, d.specialization) AS department_name,
                                  AVG(f.rating) AS avg_rating,
                                  COUNT(*) AS total_feedback
                           FROM feedback f
                           JOIN doctors d ON f.doctor_id = d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           WHERE DATE(f.created_at) BETWEEN ? AND ?
                           GROUP BY d.id, d.name, department_name
                           ORDER BY total_feedback DESC, avg_rating DESC");
    $stmt->execute([$date_from,$date_to]);
    $feedback_by_doctor = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT COALESCE(dep.name, d.specialization) AS department_name,
                                  AVG(f.rating) AS avg_rating,
                                  COUNT(*) AS total_feedback
                           FROM feedback f
                           JOIN doctors d ON f.doctor_id = d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           WHERE DATE(f.created_at) BETWEEN ? AND ?
                           GROUP BY department_name
                           ORDER BY total_feedback DESC, department_name ASC");
    $stmt->execute([$date_from,$date_to]);
    $feedback_by_department = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT f.feedback_text, f.rating, f.created_at,
                                  p.name AS patient_name,
                                  d.name AS doctor_name,
                                  COALESCE(dep.name, d.specialization) AS department_name
                           FROM feedback f
                           JOIN patients p ON f.patient_id = p.id
                           JOIN doctors d ON f.doctor_id = d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           WHERE DATE(f.created_at) BETWEEN ? AND ?
                           ORDER BY f.created_at DESC
                           LIMIT 6");
    $stmt->execute([$date_from,$date_to]);
    $feedback_highlights = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = 'Error generating reports: '.$e->getMessage();
    $total_patients=$total_doctors=$total_appointments=$active_users=$inactive_users=0;
    $appointments_by_status=$appointments_by_doctor=$daily_appointments=$recent_feedback=[];
    $feedback_stats=['avg_rating'=>0,'total_feedback'=>0];
    $daily_start = date('Y-m-d', strtotime('-6 days'));
    $daily_end   = date('Y-m-d');
    $appointment_outcome = [
        'requested' => 0,
        'confirmed' => 0,
        'cancelled_patient' => 0,
        'cancelled_staff' => 0,
        'completed' => 0,
    ];
    $receptionist_totals = $receptionist_daily = $receptionist_weekly = [];
    $doctor_change_stats = $user_modifications = [];
    $feedback_by_doctor = $feedback_by_department = $feedback_highlights = [];
}

/* ---------- Chart payloads ---------- */
$fixed = ['pending'=>0,'confirmed'=>0,'cancelled'=>0,'rejected'=>0]; $others=0;
foreach ($appointments_by_status as $row) { $k=$row['status']; $c=(int)$row['count']; if(isset($fixed[$k])) $fixed[$k]=$c; else $others+=$c; }
$pie_labels = ['Pending','Confirmed','Cancelled','Rejected'];
$pie_values = array_values($fixed);
if ($others>0) { $pie_labels[]='Completed'; $pie_values[]=$others; }
$status_palette = [
    'pending'   => '#FFC107',
    'confirmed' => '#198754',
    'cancelled' => '#6C757D',
    'rejected'  => '#DC3545',
    'others'    => '#343A40'
];
$status_class = [
    'pending'   => 'warning',
    'confirmed' => 'success',
    'cancelled' => 'secondary',
    'rejected'  => 'danger',
    'others'    => 'dark'
];
$pie_colors = [];
foreach ($pie_labels as $label) {
    $pie_colors[] = $status_palette[strtolower($label)] ?? '#0D6EFD';
}

$map=[];
$daily_start_ts = strtotime($daily_start);
$daily_end_ts   = strtotime($daily_end);
if ($daily_start_ts !== false && $daily_end_ts !== false && $daily_start_ts <= $daily_end_ts) {
    for ($ts = $daily_start_ts; $ts <= $daily_end_ts; $ts += 86400) {
        $map[date('Y-m-d', $ts)] = 0;
    }
} else {
    $fallback_key = date('Y-m-d');
    $map[$fallback_key] = 0;
    $daily_start = $daily_end = $fallback_key;
}
foreach ($daily_appointments as $r){ if(isset($map[$r['date']])) $map[$r['date']]=(int)$r['count']; }
$daily_labels = array_map(fn($d)=>date('M j', strtotime($d)), array_keys($map));
$daily_values = array_values($map);
$outcome_labels = ['Requested','Cancelled by Patient'];
$outcome_values = [
    (int)($appointment_outcome['requested'] ?? 0),
    (int)($appointment_outcome['cancelled_patient'] ?? 0),
];
$outcome_colors = ['#2563EB','#DC2626'];

$receptionist_labels = [];
$receptionist_confirmed = [];
$receptionist_rejected = [];
$receptionist_registration_badges = [];
foreach ($receptionist_totals as $row) {
    $receptionist_labels[] = $row['name'];
    $confirmed = (int)($row['confirmed_actions'] ?? 0);
    $rejected  = (int)($row['rejected_actions'] ?? 0);
    $total     = (int)($row['total_actions'] ?? 0);
    $receptionist_confirmed[] = $confirmed;
    $receptionist_rejected[]  = $rejected;
    $receptionist_registration_badges[] = (int)($row['registrations'] ?? 0);
}

$receptionist_timeline = array_map(function($row) {
    return [
        'label'     => date('M j', strtotime($row['handled_date'] ?? 'now')),
        'total'     => (int)($row['total_actions'] ?? 0),
        'confirmed' => (int)($row['confirmed_actions'] ?? 0),
        'rejected'  => (int)($row['rejected_actions'] ?? 0),
    ];
}, $receptionist_daily);

$doctor_labels = [];
$doctor_cancelled = [];
$doctor_rescheduled = [];
$doctor_departments = [];
foreach ($doctor_change_stats as $row) {
    $doctor_labels[] = $row['name'];
    $doctor_departments[] = $row['department_name'] ?? '';
    $doctor_cancelled[] = (int)($row['cancelled_by_doctor'] ?? 0);
    $doctor_rescheduled[] = (int)($row['rescheduled_by_doctor'] ?? 0);
}

$feedback_doctor_labels = [];
$feedback_doctor_scores = [];
$feedback_doctor_counts = [];
foreach ($feedback_by_doctor as $row) {
    $feedback_doctor_labels[] = $row['name'];
    $feedback_doctor_scores[] = round((float)($row['avg_rating'] ?? 0), 2);
    $feedback_doctor_counts[] = (int)($row['total_feedback'] ?? 0);
}

$feedback_department_labels = [];
$feedback_department_scores = [];
$feedback_department_counts = [];
foreach ($feedback_by_department as $row) {
    $feedback_department_labels[] = $row['department_name'];
    $feedback_department_scores[] = round((float)($row['avg_rating'] ?? 0), 2);
    $feedback_department_counts[] = (int)($row['total_feedback'] ?? 0);
}

$outcome_total = array_sum($outcome_values);
$cancelled_staff_total = (int)($appointment_outcome['cancelled_staff'] ?? 0);
$completed_total = (int)($appointment_outcome['completed'] ?? 0);
$receptionist_total_actions = array_sum(array_map(fn($row) => (int)($row['total_actions'] ?? 0), $receptionist_totals));
$receptionist_total_registrations = array_sum($receptionist_registration_badges);
$doctor_total_cancelled = array_sum($doctor_cancelled);
$doctor_total_rescheduled = array_sum($doctor_rescheduled);
$patient_cancellation_rate = $outcome_total > 0
    ? round(($appointment_outcome['cancelled_patient'] ?? 0) / $outcome_total * 100, 1)
    : 0;
if (!function_exists('formatRelativeTime')) {
    function formatRelativeTime(?string $datetime): string {
        if (empty($datetime)) {
            return '—';
        }
        try {
            $target = new DateTimeImmutable($datetime);
        } catch (Exception $e) {
            return '—';
        }
        $now = new DateTimeImmutable('now', $target->getTimezone());
        $invert = $target > $now;
        $diff = $now->diff($target);

        $map = [
            'y' => 'year',
            'm' => 'month',
            'd' => 'day',
            'h' => 'hour',
            'i' => 'minute',
            's' => 'second',
        ];
        $parts = [];
        foreach ($map as $prop => $label) {
            $value = $diff->$prop;
            if ($value > 0) {
                $parts[] = $value . ' ' . $label . ($value !== 1 ? 's' : '');
            }
            if (count($parts) === 2) {
                break;
            }
        }
        if (empty($parts)) {
            return 'just now';
        }

        return implode(' ', $parts) . ($invert ? ' from now' : ' ago');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports - <?php echo APP_NAME; ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
<style>
:root{--primary-color:#2563EB;--secondary-color:#334155;--accent-color:#7C3AED;--background-color:#E5E7EB;--text-color:#111827;}
body{background:var(--background-color);color:var(--text-color);font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;}

/* Sidebar */
.sidebar{
  background:var(--secondary-color);
  width:250px; min-height:100vh; position:fixed; top:0; left:0; z-index:1040;
  transition:transform .25s ease-in-out;
}
.sidebar .nav-link{color:#fff;padding:12px 20px;border-radius:0;}
.sidebar .nav-link:hover,.sidebar .nav-link.active{background:var(--primary-color);color:#fff;}
        .logo { padding: 20px; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 20px; }
        .logo h4 { color: #fff; margin: 0; }
.sidebar .nav-link i{width:20px;margin-right:10px;}
/* Mobile: hidden by default, slide in when .open */
@media (max-width: 992px){
  .sidebar{transform:translateX(-100%);}
  .sidebar.open{transform:translateX(0);}
}

/* Main content */
.main-content{margin-left:250px; transition:margin-left .25s;}
@media (max-width: 992px){
  .main-content{margin-left:0;}
}

/* Top bar */
.top-navbar{background:var(--primary-color);color:#fff;padding:12px 16px;box-shadow:0 2px 4px rgba(0,0,0,.1);}
.top-navbar h3{font-size:1.1rem;}
/* hamburger only on mobile */
#sidebarToggle{display:none;}
@media (max-width: 992px){ #sidebarToggle{display:inline-flex;} }

/* Page content */
.content-area{padding:18px 16px;}
.report-card{background:#fff;border-radius:14px;padding:25px;box-shadow:0 4px 6px rgba(0,0,0,.05);border:none;margin-bottom:16px;}
/* Compact chart cards */
.report-card.compact{padding:14px 14px 16px;}
.report-card.compact h5{font-size:1rem;margin-bottom:.75rem;}

/* Charts */
.chart-wrap{width:100%;aspect-ratio:4/3;min-height:150px;max-height:220px;}
@media (max-width: 575.98px){ .chart-wrap{aspect-ratio:1/1;min-height:160px;max-height:220px;} }
.chart-wrap.tall{min-height:240px;max-height:300px;}

.metric-card{border-radius:14px;padding:14px 18px;color:#fff;display:flex;align-items:center;gap:12px;box-shadow:0 8px 20px rgba(15,23,42,.15);margin-bottom:12px;}
.metric-card .icon{width:42px;height:42px;border-radius:50%;display:grid;place-items:center;background:rgba(255,255,255,.25);font-size:1.2rem;}
.metric-card .value{font-size:1.6rem;font-weight:700;margin-bottom:2px;}
.metric-card .label{margin:0;font-size:.85rem;opacity:.9;text-transform:uppercase;letter-spacing:.5px;}
.metric-card.primary{background:linear-gradient(135deg,#2563EB,#1D4ED8);}
.metric-card.success{background:linear-gradient(135deg,#16A34A,#0F9D58);}
.metric-card.danger{background:linear-gradient(135deg,#EF4444,#DC2626);}
.metric-card.info{background:linear-gradient(135deg,#0EA5E9,#0284C7);}
.metric-card.soft{background:linear-gradient(135deg,rgba(37,99,235,.12),rgba(124,58,237,.12));color:var(--text-color);box-shadow:none;border:1px dashed rgba(37,99,235,.2);}
.metric-card.soft .icon{background:rgba(37,99,235,.12);color:var(--primary-color);}

.report-illustration{width:88px;max-width:32%;filter:drop-shadow(0 12px 24px rgba(37,99,235,.25));}

.pill-badge{display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:6px 12px;background:rgba(37,99,235,.12);color:var(--primary-color);font-weight:600;font-size:.85rem;}
.pill-badge .icon{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;background:#fff;color:var(--primary-color);box-shadow:0 4px 10px rgba(37,99,235,.12);}

.receptionist-table{max-height:260px;overflow:auto;}
.receptionist-name{font-weight:600;}
.badge-muted{background:rgba(15,23,42,.08);color:var(--secondary-color);}

.timeline-legend{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:8px;font-size:.85rem;}
.timeline-legend span{display:inline-flex;align-items:center;gap:6px;}
.legend-dot{width:10px;height:10px;border-radius:50%;display:inline-block;}

.feedback-highlight{position:relative;padding-left:16px;margin-bottom:16px;border-left:3px solid rgba(37,99,235,.35);}
.feedback-highlight:last-child{margin-bottom:0;}
.feedback-highlight .quote-icon{color:var(--accent-color);opacity:.6;margin-right:6px;}
.feedback-highlight p{margin-bottom:4px;}
.feedback-highlight small{color:#6B7280;}

.insight-list{list-style:none;padding:0;margin:0;}
.insight-list li{display:flex;align-items:center;justify-content:space-between;padding:8px 0;border-bottom:1px dashed rgba(15,23,42,.08);}
.insight-list li:last-child{border-bottom:none;}

.table-sm td,.table-sm th{padding:.45rem .65rem;}

@media (max-width: 991.98px){
  .report-illustration{display:none;}
}

/* Stats */
.stat-card{background:#fff;border-radius:15px;padding:18px;box-shadow:0 4px 6px rgba(0,0,0,.05);text-align:center;}
.stat-number{font-size:2rem;font-weight:700;color:var(--primary-color);}
.stat-label{color:#6B7280;font-size:.8rem;text-transform:uppercase;letter-spacing:.5px;}
.stat-icon{font-size:1.6rem;color:var(--accent-color);margin-bottom:10px;}
.table th{background:var(--background-color);border-top:none;font-weight:600;}
.progress{height:8px;}
.rating-stars{color:#FCD34D;}

/* Backdrop for mobile sidebar */
#sidebarBackdrop{
  display:none; position:fixed; inset:0; background:rgba(0,0,0,.35); z-index:1035;
}
#sidebarBackdrop.show{display:block;}
</style>
</head>
<body>

<!-- Sidebar -->
<div class="sidebar" id="appSidebar">
   <div class="logo">
            <h4><i class="fas fa-hospital-alt me-2"></i><?php echo APP_NAME; ?></h4>
        </div>
  <nav class="nav flex-column">
    <a class="nav-link" href="dashboard.php"><i class="fas fa-tachometer-alt"></i>Dashboard</a>
    <a class="nav-link" href="profile.php"><i class="fas fa-user"></i>Profile</a>
    <a class="nav-link" href="users.php"><i class="fas fa-users"></i>User Accounts</a>
    <a class="nav-link active" href="reports.php"><i class="fas fa-chart-bar"></i>Reports</a>
     <a class="nav-link" href="departments.php"><i class="fas fa-building"></i>Departments</a>
     <a class="nav-link" href="specializations.php"><i class="fas fa-building"></i>Specializations</a>
    <a class="nav-link" href="content.php"><i class="fas fa-edit"></i>Content Management</a>
    <a class="nav-link" href="../admin_logout.php">
                <i class="fas fa-sign-out-alt"></i>Logout
            </a>
  </nav>
</div>
<div id="sidebarBackdrop"></div>

<!-- Main -->
<div class="main-content">
  <!-- Top bar -->
  <div class="top-navbar d-flex justify-content-between align-items-center flex-wrap">
    <div class="d-flex align-items-center gap-2">
      <button class="btn btn-light btn-sm d-inline-flex align-items-center" id="sidebarToggle">
        <i class="fas fa-bars"></i>
      </button>
      <h3 class="mb-0"><i class="fas fa-chart-bar me-2"></i>Reports & Analytics</h3>
      
    </div>
    <form method="GET" class="d-flex align-items-center mt-2 mt-md-0 flex-wrap gap-2">
      <input type="hidden" name="type" value="<?php echo htmlspecialchars($report_type); ?>">
      <div class="d-flex align-items-center gap-2">
        <label class="text-white">From:</label>
        <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" class="form-control form-control-sm" style="width:150px;">
      </div>
      <div class="d-flex align-items-center gap-2">
        <label class="text-white">To:</label>
        <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" class="form-control form-control-sm" style="width:150px;">
      </div>
      <button class="btn btn-light btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
    </form>
  </div>

  <div class="content-area">
    <!-- Overview (unchanged) -->
    <div class="row g-3 mb-2">
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-user-injured"></i></div><div class="stat-number"><?php echo $total_patients; ?></div><div class="stat-label">Total Patients</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-user-md"></i></div><div class="stat-number"><?php echo $total_doctors; ?></div><div class="stat-label">Total Doctors</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-calendar-check"></i></div><div class="stat-number"><?php echo $total_appointments; ?></div><div class="stat-label">Appointments (Period)</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-users"></i></div><div class="stat-number"><?php echo $active_users; ?></div><div class="stat-label">Active Users</div><small class="text-muted"><?php echo $inactive_users; ?> inactive</small></div></div>
    </div>
     <!-- Appointment Outcome Report -->
    <div class="row g-3 mb-3 align-items-stretch">
      <div class="col-xl-7">
        <div class="report-card h-100">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-chart-area me-2 text-primary"></i>Appointment Outcome Report</h5>
              <p class="text-muted small mb-0">Requested appointments and patient self-cancellations for <?php echo date('M j, Y', strtotime($date_from)); ?> to <?php echo date('M j, Y', strtotime($date_to)); ?>.</p>
            </div>
            <img src="https://cdn-icons-png.flaticon.com/512/2966/2966483.png" alt="Appointments illustration" class="report-illustration">
          </div>
          <div class="row align-items-center mt-3 g-3">
            <div class="col-md-7">
              <div class="chart-wrap tall"><canvas id="outcomeChart"></canvas></div>
            </div>
            <div class="col-md-5">
              <div class="metric-card primary">
                <div class="icon"><i class="fas fa-envelope-open-text"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['requested'] ?? 0)); ?></p>
                  <p class="label mb-0">Requested</p>
                </div>
              </div>
              <div class="metric-card danger mb-0">
                <div class="icon"><i class="fas fa-user-slash"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['cancelled_patient'] ?? 0)); ?></p>
                  <p class="label mb-0">Cancelled by patients</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-xl-5">
        <div class="report-card h-100">
          <h6 class="text-muted text-uppercase small mb-3">Operational insights</h6>
          <ul class="insight-list mb-3">
            <li><span><i class="fas fa-inbox text-primary me-2"></i>Patient requests captured</span><strong><?php echo number_format((int)($appointment_outcome['requested'] ?? 0)); ?></strong></li>
            <li><span><i class="fas fa-user-slash text-danger me-2"></i>Self-cancellations</span><strong><?php echo number_format((int)($appointment_outcome['cancelled_patient'] ?? 0)); ?></strong></li>
            <li><span><i class="fas fa-percentage text-primary me-2"></i>Patient cancellation rate</span><strong><?php echo $patient_cancellation_rate; ?>%</strong></li>
            <li><span><i class="fas fa-percentage text-primary me-2"></i>Confirmation rate</span><strong><?php echo $outcome_total ? round(($appointment_outcome['confirmed'] ?? 0) / max(1,$outcome_total) * 100, 1) . '%': '0%'; ?></strong></li>
          </ul>
          <div class="metric-card soft">
            <div class="icon"><i class="fas fa-info"></i></div>
            <div>
              <p class="value mb-0"><?php echo number_format($outcome_total); ?></p>
              <p class="label mb-0">Total tracked</p>
            </div>
          </div>
          <p class="text-muted small mb-0"><i class="fas fa-circle-info me-1"></i>Staff-managed cancellations: <?php echo number_format($cancelled_staff_total); ?> · Completed visits: <?php echo number_format($completed_total); ?></p>
          <p class="text-muted small mb-0 mt-1"><i class="fas fa-circle-info me-1"></i>Patient cancellations exclude receptionist-handled updates for clearer self-service tracking.</p>
        </div>
      </div>
    </div>
    <!-- Compact Charts Row -->
    <div class="row g-3 mb-3">
      <div class="col-lg-6">
        <div class="report-card compact">
          <h5 class="mb-2"><i class="fas fa-chart-pie me-2"></i>Appointments by Status</h5>
          <div class="chart-wrap"><canvas id="statusChart"></canvas></div>
          <div class="mt-2">
            <?php
              $status_class=['pending'=>'warning','confirmed'=>'success','cancelled'=>'secondary','rejected'=>'danger','completed'=>'primary'];
              $display = array_combine(array_map('strtolower',$pie_labels), $pie_values);
              foreach($display as $label=>$count): ?>
              <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="badge bg-<?php echo $status_class[$label] ?? 'secondary'; ?>"><?php echo ucfirst($label); ?></span>
                <strong><?php echo (int)$count; ?></strong>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="report-card compact">
          <h5 class="mb-2"><i class="fas fa-chart-line me-2"></i>Daily Appointments (Last 7 Days)</h5>
          <small class="text-muted d-block mb-2">Showing <?php echo date('M j, Y', strtotime($daily_start)); ?><?php if ($daily_start !== $daily_end): ?> - <?php echo date('M j, Y', strtotime($daily_end)); ?><?php endif; ?></small>
          <div class="chart-wrap"><canvas id="dailyChart"></canvas></div>
          <div class="mt-2">
            <?php foreach (array_combine($daily_labels,$daily_values) as $label=>$val): ?>
              <div class="d-flex justify-content-between align-items-center mb-1">
                <span><?php echo htmlspecialchars($label); ?></span>
                <div class="d-flex align-items-center">
                  <div class="progress me-2" style="width:100px;">
                    <?php $maxDaily=max(1,max($daily_values)); $pct=min(100,($val/$maxDaily)*100); ?>
                    <div class="progress-bar bg-primary" style="width:<?php echo $pct; ?>%"></div>
                  </div>
                  <strong><?php echo (int)$val; ?></strong>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
<!-- Receptionist activity report -->
    <div class="row g-3 mb-3 align-items-stretch">
      <div class="col-xl-8">
        <div class="report-card h-100">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-headset me-2 text-primary"></i>Receptionist Activity</h5>
              <p class="text-muted small mb-0">Confirmed and rejected appointments handled per receptionist.</p>
            </div>
            <div class="pill-badge"><span class="icon"><i class="fas fa-calendar-check"></i></span><?php echo number_format($receptionist_total_actions); ?> total actions</div>
          </div>
          <div class="chart-wrap tall mt-3"><canvas id="receptionistChart"></canvas></div>
          <div class="timeline-legend mt-3">
            <span><span class="legend-dot" style="background:#2563EB;"></span>Confirmed</span>
            <span><span class="legend-dot" style="background:#DC2626;"></span>Rejected</span>
          </div>
          <div class="chart-wrap" style="max-height:220px;"><canvas id="receptionistTrendChart"></canvas></div>
        </div>
      </div>
      <div class="col-xl-4">
        <div class="report-card h-100">
          <h6 class="text-muted text-uppercase small mb-3">Leaders</h6>
          <div class="receptionist-table mb-3">
            <?php if (empty($receptionist_totals)): ?>
              <p class="text-muted small mb-0">No receptionist activity recorded for this range.</p>
            <?php else: ?>
              <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Receptionist</th><th class="text-end">Requests</th></tr></thead>
                <tbody>
                  <?php foreach ($receptionist_totals as $index => $row): ?>
                    <tr>
                      <td>
                        <div class="receptionist-name"><?php echo htmlspecialchars($row['name']); ?></div>
                        <div class="text-muted small"><?php echo number_format((int)($row['confirmed_actions'] ?? 0)); ?> confirmed · <?php echo number_format((int)($row['rejected_actions'] ?? 0)); ?> rejected</div>
                        <?php if (!empty($receptionist_registration_badges[$index])): ?>
                          <span class="badge badge-muted mt-1"><?php echo number_format($receptionist_registration_badges[$index]); ?> registrations</span>
                        <?php endif; ?>
                      </td>
                      <td class="text-end fw-bold"><?php echo number_format((int)($row['total_actions'] ?? 0)); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
          <h6 class="text-muted text-uppercase small mb-2">Recent weeks</h6>
          <?php if (empty($receptionist_weekly)): ?>
            <p class="text-muted small mb-0">No recorded actions yet.</p>
          <?php else: ?>
            <ul class="insight-list mb-2">
              <?php foreach (array_slice($receptionist_weekly, 0, 3) as $week): ?>
                <li>
                  <span><?php echo htmlspecialchars(date('M j', strtotime($week['week_start']))); ?> - <?php echo htmlspecialchars(date('M j', strtotime($week['week_end']))); ?></span>
                  <strong><?php echo number_format((int)($week['total_actions'] ?? 0)); ?></strong>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <p class="text-muted small mb-0"><i class="fas fa-user-plus me-1"></i><?php echo number_format($receptionist_total_registrations); ?> patients registered by reception staff in this period.</p>
        </div>
      </div>
    </div>

    <!-- Doctor cancellations & reschedules -->
    <div class="row g-3 mb-3 align-items-stretch">
      <div class="col-lg-8">
        <div class="report-card h-100">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-user-md me-2 text-primary"></i>Doctor Reschedules & Cancellations</h5>
              <p class="text-muted small mb-0">Frequency of doctor-initiated cancellations or reschedules per doctor.</p>
            </div>
            <div class="pill-badge"><span class="icon"><i class="fas fa-sync-alt"></i></span><?php echo number_format($doctor_total_cancelled + $doctor_total_rescheduled); ?> doctor-driven updates</div>
          </div>
          <div class="chart-wrap tall mt-3"><canvas id="doctorChangeChart"></canvas></div>
        </div>
      </div>
      <div class="col-lg-4">
        <div class="report-card h-100">
          <h6 class="text-muted text-uppercase small mb-3">Highlights</h6>
          <div class="metric-card soft">
            <div class="icon"><i class="fas fa-ban"></i></div>
            <div>
              <p class="value mb-0"><?php echo number_format($doctor_total_cancelled); ?></p>
              <p class="label mb-0">Cancelled by doctors</p>
            </div>
          </div>
          <div class="metric-card soft">
            <div class="icon"><i class="fas fa-calendar-alt"></i></div>
            <div>
              <p class="value mb-0"><?php echo number_format($doctor_total_rescheduled); ?></p>
              <p class="label mb-0">Rescheduled by doctors</p>
            </div>
          </div>
          <?php if (!empty($doctor_change_stats)): ?>
            <ul class="insight-list">
              <?php foreach (array_slice($doctor_change_stats, 0, 3) as $row): ?>
                <li>
                  <span><?php echo htmlspecialchars($row['name']); ?></span>
                 <strong>
                    <?php echo number_format((int)($row['cancelled_by_doctor'] ?? 0)); ?> cancelled ·
                    <?php echo number_format((int)($row['rescheduled_by_doctor'] ?? 0)); ?> rescheduled
                  </strong>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php else: ?>
            <p class="text-muted small mb-0">No appointment changes recorded.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <!-- Below stays the same -->
    <div class="row mb-4 g-3">
      <div class="col-lg-8">
        <div class="report-card">
          <h5 class="mb-4"><i class="fas fa-user-md me-2"></i>Appointments by Doctor</h5>
          <div class="table-responsive">
            <table class="table table-hover">
              <thead><tr><th>Doctor Name</th><th>Specialization</th><th>Appointments</th><th>Performance</th></tr></thead>
              <tbody>
              <?php if (empty($appointments_by_doctor)): ?>
                <tr><td colspan="4" class="text-center py-4">
                  <i class="fas fa-user-md fa-2x text-muted mb-2"></i>
                  <p class="text-muted">No appointment data found.</p>
                </td></tr>
              <?php else:
                $max_appointments = max(array_column($appointments_by_doctor,'appointment_count'));
                foreach ($appointments_by_doctor as $doctor): ?>
                  <tr>
                    <td><strong><?php echo htmlspecialchars($doctor['doctor_name']); ?></strong></td>
                    <td><?php echo htmlspecialchars($doctor['specialization']); ?></td>
                    <td><?php echo (int)$doctor['appointment_count']; ?></td>
                    <td><div class="progress" style="width:100px;">
                      <div class="progress-bar bg-primary" style="width:<?php echo $max_appointments>0?($doctor['appointment_count']/$max_appointments)*100:0; ?>%"></div>
                    </div></td>
                  </tr>
              <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="report-card">
          <h5 class="mb-4"><i class="fas fa-star me-2"></i>Feedback Overview</h5>
          <div class="text-center mb-4">
            <div class="stat-number text-warning"><?php echo number_format((float)$feedback_stats['avg_rating'],1); ?></div>
            <div class="rating-stars mb-2">
              <?php $r=(int)round((float)$feedback_stats['avg_rating']); for($i=1;$i<=5;$i++): ?>
                <i class="fas fa-star<?php echo $i <= $r ? '' : '-o'; ?>"></i>
              <?php endfor; ?>
            </div>
            <div class="stat-label">Average Rating</div>
            <small class="text-muted"><?php echo (int)$feedback_stats['total_feedback']; ?> reviews</small>
          </div>
          <h6 class="mb-3">Recent Feedback</h6>
          <div style="max-height:300px; overflow-y:auto;">
            <?php if (empty($recent_feedback)): ?>
              <div class="text-center py-3"><i class="fas fa-comments fa-2x text-muted mb-2"></i><p class="text-muted small">No feedback found.</p></div>
            <?php else: foreach ($recent_feedback as $fb): ?>
              <div class="border-bottom pb-2 mb-2">
                <div class="d-flex justify-content-between align-items-start">
                  <div>
                    <small class="text-muted"><?php echo htmlspecialchars($fb['patient_name']); ?></small>
                    <div class="rating-stars small">
                      <?php for($i=1;$i<=5;$i++): ?><i class="fas fa-star<?php echo $i <= (int)$fb['rating'] ? '' : '-o'; ?>"></i><?php endfor; ?>
                    </div>
                  </div>
                  <small class="text-muted"><?php echo date('M j', strtotime($fb['created_at'])); ?></small>
                </div>
                <p class="small mb-1"><?php echo htmlspecialchars(substr($fb['comment'] ?? '',0,100)) . (strlen($fb['comment'] ?? '')>100?'...':''); ?></p>
                <small class="text-muted"><?php echo htmlspecialchars($fb['doctor_name']); ?></small>
              </div>
            <?php endforeach; endif; ?>
          </div>
        </div>
      </div>
    </div>
  <div class="report-card mb-3">
      <div class="row g-3 align-items-stretch">
        <div class="col-xl-7">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-comments me-2 text-primary"></i>Patient Feedback Report</h5>
              <p class="text-muted small mb-0">Ratings and comments aggregated by doctor and department.</p>
            </div>
            <img src="https://cdn-icons-png.flaticon.com/512/4228/4228743.png" alt="Feedback" class="report-illustration">
          </div>
          <div class="chart-wrap tall mt-3"><canvas id="feedbackDoctorChart"></canvas></div>
        </div>
        <div class="col-xl-5">
          <div class="chart-wrap" style="max-height:260px;"><canvas id="feedbackDepartmentChart"></canvas></div>
          <div class="mt-3">
            <?php if (empty($feedback_highlights)): ?>
              <p class="text-muted small mb-0">No feedback submitted in this period.</p>
            <?php else: ?>
              <?php foreach ($feedback_highlights as $highlight): ?>
                <div class="feedback-highlight">
                  <p class="mb-1"><span class="quote-icon"><i class="fas fa-quote-left"></i></span><?php echo htmlspecialchars(substr($highlight['feedback_text'] ?? '',0,120)) . (strlen($highlight['feedback_text'] ?? '')>120 ? '…' : ''); ?></p>
                  <small><?php echo htmlspecialchars($highlight['patient_name']); ?> · <?php echo htmlspecialchars($highlight['doctor_name']); ?> (<?php echo htmlspecialchars($highlight['department_name']); ?>)</small>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="report-card mb-3">
      <h5 class="mb-3"><i class="fas fa-user-edit me-2"></i>User Modification Log</h5>
      <?php if (empty($user_modifications)): ?>
        <p class="text-muted mb-0">No profile updates were recorded for the selected date range.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead><tr><th>Role</th><th>Name</th><th>Email</th><th>Last Updated</th><th>When</th></tr></thead>
            <tbody>
              <?php foreach ($user_modifications as $log): ?>
                <tr>
                  <td><span class="badge bg-primary-subtle text-primary text-uppercase"><?php echo htmlspecialchars($log['role']); ?></span></td>
                  <td><?php echo htmlspecialchars($log['name']); ?></td>
                  <td><?php echo htmlspecialchars($log['email']); ?></td>
                  <td><?php echo $log['updated_at'] ? date('M j, Y g:i A', strtotime($log['updated_at'])) : '—'; ?></td>
                  <td><?php echo htmlspecialchars(formatRelativeTime($log['updated_at'] ?? null)); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="report-card text-center">
      <h5 class="mb-4"><i class="fas fa-download me-2"></i>Export Reports</h5>
      <div class="btn-group">
        <button class="btn btn-primary" onclick="window.print()"><i class="fas fa-print me-2"></i>Print Report</button>
        <button class="btn btn-accent" onclick="alert('CSV export functionality would be implemented here')"><i class="fas fa-file-csv me-2"></i>Export CSV</button>
        <button class="btn btn-outline-primary" onclick="alert('PDF export functionality would be implemented here')"><i class="fas fa-file-pdf me-2"></i>Export PDF</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
// Sidebar toggle for mobile
const sidebar   = document.getElementById('appSidebar');
const toggleBtn = document.getElementById('sidebarToggle');
const backdrop  = document.getElementById('sidebarBackdrop');
function closeSidebar(){ sidebar.classList.remove('open'); backdrop.classList.remove('show'); }
toggleBtn.addEventListener('click', () => {
  sidebar.classList.toggle('open');
  backdrop.classList.toggle('show');
});
backdrop.addEventListener('click', closeSidebar);
window.addEventListener('resize', ()=>{ if(window.innerWidth>992) closeSidebar(); });

// Chart data
const pieLabels    = <?php echo json_encode($pie_labels); ?>;
const pieValues    = <?php echo json_encode($pie_values, JSON_NUMERIC_CHECK); ?>;
const pieColors    = <?php echo json_encode($pie_colors); ?>;
const dailyLabels  = <?php echo json_encode($daily_labels); ?>;
const dailyValues  = <?php echo json_encode($daily_values, JSON_NUMERIC_CHECK); ?>;
const outcomeLabels = <?php echo json_encode($outcome_labels); ?>;
const outcomeValues = <?php echo json_encode($outcome_values, JSON_NUMERIC_CHECK); ?>;
const outcomeColors = <?php echo json_encode($outcome_colors); ?>;

const receptionistLabels   = <?php echo json_encode($receptionist_labels); ?>;
const receptionistConfirmed = <?php echo json_encode($receptionist_confirmed, JSON_NUMERIC_CHECK); ?>;
const receptionistRejected  = <?php echo json_encode($receptionist_rejected, JSON_NUMERIC_CHECK); ?>;
const receptionistTimeline  = <?php echo json_encode($receptionist_timeline, JSON_NUMERIC_CHECK); ?>;

const doctorLabels      = <?php echo json_encode($doctor_labels); ?>;
const doctorCancelled   = <?php echo json_encode($doctor_cancelled, JSON_NUMERIC_CHECK); ?>;
const doctorRescheduled = <?php echo json_encode($doctor_rescheduled, JSON_NUMERIC_CHECK); ?>;
const doctorDepartments = <?php echo json_encode($doctor_departments); ?>;

const feedbackDoctorLabels   = <?php echo json_encode($feedback_doctor_labels); ?>;
const feedbackDoctorCounts   = <?php echo json_encode($feedback_doctor_counts, JSON_NUMERIC_CHECK); ?>;
const feedbackDoctorScores   = <?php echo json_encode($feedback_doctor_scores, JSON_NUMERIC_CHECK); ?>;
const feedbackDepartmentLabels = <?php echo json_encode($feedback_department_labels); ?>;
const feedbackDepartmentCounts = <?php echo json_encode($feedback_department_counts, JSON_NUMERIC_CHECK); ?>;
const feedbackDepartmentScores = <?php echo json_encode($feedback_department_scores, JSON_NUMERIC_CHECK); ?>;

const palette = ['#2563EB','#7C3AED','#0EA5E9','#16A34A','#F97316','#DC2626','#9333EA','#0F172A','#F59E0B'];
const departmentColors = feedbackDepartmentLabels.map((_, idx) => palette[idx % palette.length]);

// Common small chart options
const smallFont = { size: 11 };
const commonOptions = {
  responsive: true, maintainAspectRatio: false,
  devicePixelRatio: Math.min(window.devicePixelRatio || 1, 1.5),
  plugins: { legend: { labels: { font: smallFont } }, tooltip: { bodyFont: smallFont, titleFont: smallFont } }
};

// Pie
new Chart(document.getElementById('statusChart').getContext('2d'), {
  type:'pie',
  data:{ labels: pieLabels, datasets:[{ data: pieValues, backgroundColor: pieColors, borderColor: pieColors, borderWidth: 1 }] },
  options:{ ...commonOptions, plugins:{ ...commonOptions.plugins, legend:{ position:'bottom', labels:{ font: smallFont, boxWidth:10 } } } }
});

// Line
new Chart(document.getElementById('dailyChart').getContext('2d'), {
  type:'line',
  data:{ labels: dailyLabels, datasets:[{ label:'Appointments', data: dailyValues, tension:.2, borderWidth:2, pointRadius:2, pointHoverRadius:4, fill:false }] },
  options:{
    ...commonOptions, plugins:{ ...commonOptions.plugins, legend:{ display:false } },
    scales:{ x:{ ticks:{ font: smallFont, maxRotation:0 } }, y:{ beginAtZero:true, ticks:{ precision:0, stepSize:1, font: smallFont } } }
  }
});
// Appointment outcome
new Chart(document.getElementById('outcomeChart').getContext('2d'), {
  type:'bar',
  data:{ labels: outcomeLabels, datasets:[{ data: outcomeValues, backgroundColor: outcomeColors, borderRadius:8 }] },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins, legend:{ display:false } },
    scales:{
      x:{ ticks:{ font: smallFont } },
      y:{ beginAtZero:true, ticks:{ stepSize:1, font: smallFont } }
    }
  }
});

// Receptionist stacked bar
new Chart(document.getElementById('receptionistChart').getContext('2d'), {
  type:'bar',
  data:{
    labels: receptionistLabels,
    datasets:[
      { label:'Confirmed', data: receptionistConfirmed, backgroundColor:'#2563EB', stack:'stack1', borderRadius:6 },
      { label:'Rejected', data: receptionistRejected, backgroundColor:'#DC2626', stack:'stack1', borderRadius:6 }
    ]
  },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins },
    scales:{
      x:{ stacked:true, ticks:{ font: smallFont } },
      y:{ stacked:true, beginAtZero:true, ticks:{ precision:0, font: smallFont } }
    }
  }
});

// Receptionist trend line
const trendLabels = receptionistTimeline.map(row => row.label);
const trendTotal = receptionistTimeline.map(row => row.total);
const trendConfirmed = receptionistTimeline.map(row => row.confirmed);
const trendRejected = receptionistTimeline.map(row => row.rejected);
new Chart(document.getElementById('receptionistTrendChart').getContext('2d'), {
  type:'line',
  data:{
    labels: trendLabels,
    datasets:[
      { label:'Total', data: trendTotal, borderColor:'#0EA5E9', backgroundColor:'rgba(14,165,233,.15)', fill:true, tension:.25, pointRadius:2 },
      { label:'Confirmed', data: trendConfirmed, borderColor:'#2563EB', backgroundColor:'rgba(37,99,235,.1)', fill:false, tension:.2, pointRadius:2 },
      { label:'Rejected', data: trendRejected, borderColor:'#DC2626', backgroundColor:'rgba(220,38,38,.1)', fill:false, tension:.2, pointRadius:2 }
    ]
  },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins },
    scales:{
      x:{ ticks:{ font: smallFont } },
      y:{ beginAtZero:true, ticks:{ precision:0, font: smallFont } }
    }
  }
});

// Doctor change chart
new Chart(document.getElementById('doctorChangeChart').getContext('2d'), {
  type:'bar',
  data:{
    labels: doctorLabels,
    datasets:[
      { label:'Cancelled', data: doctorCancelled, backgroundColor:'#DC2626', borderRadius:6 },
      { label:'Rescheduled', data: doctorRescheduled, backgroundColor:'#F97316', borderRadius:6 }
    ]
  },
  options:{
    ...commonOptions,
    indexAxis:'y',
    plugins:{
      ...commonOptions.plugins,
      tooltip:{
        callbacks:{
          afterLabel(context){
            const dept = doctorDepartments[context.dataIndex] || '';
            return dept ? 'Dept: ' + dept : '';
          }
        }
      }
    },
    scales:{
      x:{ beginAtZero:true, ticks:{ precision:0, font: smallFont } },
      y:{ ticks:{ font: smallFont } }
    }
  }
});

// Feedback by doctor chart
new Chart(document.getElementById('feedbackDoctorChart').getContext('2d'), {
  data:{
    labels: feedbackDoctorLabels,
    datasets:[
      { type:'bar', label:'Feedback Count', data: feedbackDoctorCounts, backgroundColor:'#7C3AED', borderRadius:6 },
      { type:'line', label:'Avg Rating', data: feedbackDoctorScores, borderColor:'#16A34A', backgroundColor:'rgba(22,163,74,.1)', yAxisID:'y1', tension:.2, pointRadius:3 }
    ]
  },
  options:{
    ...commonOptions,
    scales:{
      y:{ beginAtZero:true, ticks:{ precision:0, font: smallFont } },
      y1:{ position:'right', beginAtZero:true, min:0, max:5, ticks:{ stepSize:1, font: smallFont } },
      x:{ ticks:{ font: smallFont } }
    }
  }
});

// Feedback by department chart
new Chart(document.getElementById('feedbackDepartmentChart').getContext('2d'), {
  type:'polarArea',
  data:{ labels: feedbackDepartmentLabels, datasets:[{ data: feedbackDepartmentCounts, backgroundColor: departmentColors }] },
  options:{
    ...commonOptions,
    scales:{ r:{ ticks:{ display:false } } },
    plugins:{
      ...commonOptions.plugins,
      tooltip:{
        callbacks:{
          afterLabel(context){
            const rating = feedbackDepartmentScores[context.dataIndex] ?? 0;
            return 'Avg rating: ' + rating.toFixed(1);
          }
        }
      }
    }
  }
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
