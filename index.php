<?php
session_start();

// Prevent caching to avoid blank screen
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

try {
    // Get dashboard statistics with error handling
    $statsQuery = "SELECT 
        (SELECT COUNT(*) FROM employees WHERE status = 'active') as total_employees,
        (SELECT COUNT(*) FROM employees WHERE biometric_enrolled = 1) as enrolled_employees,
        (SELECT COUNT(DISTINCT employee_id) FROM attendance_logs WHERE attendance_date = CURDATE()) as today_present,
        (SELECT COUNT(*) FROM employees WHERE status = 'active') - (SELECT COUNT(DISTINCT employee_id) FROM attendance_logs WHERE attendance_date = CURDATE()) as today_absent";

    $stmt = $conn->query($statsQuery);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Ensure stats are not null
    if (!$stats) {
        $stats = [
            'total_employees' => 0,
            'enrolled_employees' => 0,
            'today_present' => 0,
            'today_absent' => 0
        ];
    }
} catch (PDOException $e) {
    error_log('Dashboard stats error: ' . $e->getMessage());
    $stats = [
        'total_employees' => 0,
        'enrolled_employees' => 0,
        'today_present' => 0,
        'today_absent' => 0
    ];
}

try {
    // Get today's attendance
    $todayQuery = "SELECT a.*, e.name, e.email, e.department_id, e.profile_photo, d.department_name as department
                   FROM attendance_logs a 
                   JOIN employees e ON a.employee_id = e.employee_id 
                   LEFT JOIN departments d ON e.department_id = d.id
                   WHERE a.attendance_date = CURDATE() 
                   ORDER BY a.check_in DESC 
                   LIMIT 10";
    $todayStmt = $conn->query($todayQuery);
    $todayAttendance = $todayStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Dashboard attendance error: ' . $e->getMessage());
    $todayAttendance = [];
}

try {
    // Get recent employees
    $recentQuery = "SELECT * FROM employees WHERE status = 'active' ORDER BY created_at DESC LIMIT 5";
    $recentStmt = $conn->query($recentQuery);
    $recentEmployees = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Dashboard recent employees error: ' . $e->getMessage());
    $recentEmployees = [];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance System - Dashboard</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        /* Prevent blank screen during load */
        body {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        
        .container-fluid {
            flex: 1;
        }
    </style>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-10 ml-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="fas fa-tachometer-alt"></i> Dashboard</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button type="button" class="btn btn-primary" onclick="syncDevice()">
                            <i class="fas fa-sync-alt"></i> Sync Device
                        </button>
                    </div>
                </div>

                <?php
                $flash = getFlashMessage();
                if ($flash):
                ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show" role="alert">
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- Statistics Cards -->
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="card text-white bg-primary mb-3">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="card-title">Total Employees</h6>
                                        <h2 class="mb-0"><?php echo $stats['total_employees']; ?></h2>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-users fa-3x"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card text-white bg-success mb-3">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="card-title">Enrolled</h6>
                                        <h2 class="mb-0"><?php echo $stats['enrolled_employees']; ?></h2>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-fingerprint fa-3x"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card text-white bg-info mb-3">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="card-title">Present Today</h6>
                                        <h2 class="mb-0"><?php echo $stats['today_present']; ?></h2>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-user-check fa-3x"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card text-white bg-danger mb-3">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="card-title">Absent Today</h6>
                                        <h2 class="mb-0"><?php echo $stats['today_absent']; ?></h2>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-user-times fa-3x"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Today's Attendance -->
                <div class="row">
                    <div class="col-md-8">
                        <div class="card mb-4">
                            <div class="card-header">
                                <h5><i class="fas fa-calendar-check"></i> Today's Attendance</h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Employee</th>
                                                <th>Department</th>
                                                <th>Check In</th>
                                                <th>Check Out</th>
                                                <th>Work Hours</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (count($todayAttendance) > 0): ?>
                                                <?php foreach ($todayAttendance as $att): ?>
                                                <tr>
                                                    <td>
                                                        <div class="d-flex align-items-center">
                                                            <?php if (!empty($att['profile_photo'])): ?>
                                                                <img src="uploads/profiles/<?php echo htmlspecialchars($att['profile_photo']); ?>" 
                                                                     class="rounded-circle mr-2" 
                                                                     width="32" height="32" 
                                                                     alt="<?php echo htmlspecialchars($att['name']); ?>">
                                                            <?php else: ?>
                                                                <div class="avatar-placeholder mr-2">
                                                                    <?php echo strtoupper(substr($att['name'], 0, 1)); ?>
                                                                </div>
                                                            <?php endif; ?>
                                                            <div>
                                                                <strong><?php echo htmlspecialchars($att['name']); ?></strong><br>
                                                                <small class="text-muted"><?php echo htmlspecialchars($att['employee_id']); ?></small>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($att['department'] ?? 'N/A'); ?></td>
                                                    <td><?php echo formatDate($att['check_in'], 'h:i A'); ?></td>
                                                    <td><?php echo $att['check_out'] ? formatDate($att['check_out'], 'h:i A') : '-'; ?></td>
                                                    <td><?php echo htmlspecialchars($att['work_hours']); ?> hrs</td>
                                                    <td><?php echo getStatusBadge($att['status']); ?></td>
                                                </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="6" class="text-center">No attendance records for today</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <div class="card mb-4">
                            <div class="card-header">
                                <h5><i class="fas fa-user-plus"></i> Recent Employees</h5>
                            </div>
                            <div class="card-body">
                                <?php if (count($recentEmployees) > 0): ?>
                                <div class="list-group list-group-flush">
                                    <?php foreach ($recentEmployees as $emp): ?>
                                    <div class="list-group-item px-0">
                                        <div class="d-flex align-items-center">
                                            <?php if (!empty($emp['profile_photo'])): ?>
                                                <img src="uploads/profiles/<?php echo htmlspecialchars($emp['profile_photo']); ?>" 
                                                     class="rounded-circle mr-3" 
                                                     width="48" height="48" 
                                                     alt="<?php echo htmlspecialchars($emp['name']); ?>">
                                            <?php else: ?>
                                                <div class="avatar-placeholder-lg mr-3">
                                                    <?php echo strtoupper(substr($emp['name'], 0, 1)); ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="flex-grow-1">
                                                <strong><?php echo htmlspecialchars($emp['name']); ?></strong><br>
                                                <small class="text-muted"><?php echo htmlspecialchars($emp['email']); ?></small><br>
                                                <?php echo getEnrollmentBadge($emp['biometric_enrolled']); ?>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php else: ?>
                                <div class="alert alert-info mb-0">
                                    <i class="fas fa-info-circle"></i> No employees added yet
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/main.js"></script>
    <script>
    function syncDevice() {
        if (confirm('Sync attendance data from ZKTeco device?')) {
            window.location.href = 'actions/sync_device.php';
        }
    }
    
    // Prevent blank screen on navigation
    $(document).ready(function() {
        // Force reload on back button
        if (window.performance && window.performance.navigation.type === window.performance.navigation.TYPE_BACK_FORWARD) {
            window.location.reload(true);
        }
        
        // Clear any stale cache
        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
    });
    </script>
</body>
</html>
