<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

if (!isEmployee()) {
    header('Location: index.php');
    exit();
}

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();
$employeeId = $user['emp_id'];

// Get filter parameters
$month = $_GET['month'] ?? date('Y-m');
$year = date('Y', strtotime($month . '-01'));
$monthNum = date('m', strtotime($month . '-01'));

// Get attendance logs for selected month
$query = "SELECT * FROM attendance_logs 
          WHERE employee_id = :emp_id 
              AND YEAR(attendance_date) = :year 
              AND MONTH(attendance_date) = :month
          ORDER BY attendance_date DESC";

$stmt = $conn->prepare($query);
$stmt->execute([
    ':emp_id' => $employeeId,
    ':year' => $year,
    ':month' => $monthNum
]);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get employee name
$empStmt = $conn->prepare("SELECT name, department_id FROM employees WHERE employee_id = :emp_id");
$empStmt->execute([':emp_id' => $employeeId]);
$empInfo = $empStmt->fetch(PDO::FETCH_ASSOC);

// Calculate statistics
$totalDays = count($logs);
$presentDays = 0;
$absentDays = 0;
$lateDays = 0;
$totalHours = 0;

foreach ($logs as $log) {
    if ($log['status'] === 'present') $presentDays++;
    if ($log['status'] === 'absent') $absentDays++;
    if ($log['status'] === 'late') $lateDays++;
    $totalHours += $log['work_hours'];
}

$workingDays = getWorkingDaysInMonth($year, $monthNum);
$attendanceRate = calculateAttendanceRate($presentDays, $workingDays);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Attendance</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body { background-color: #f4f6f9; }
        .stats-card {
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <a class="navbar-brand" href="employee_dashboard.php">
            <i class="fas fa-fingerprint"></i> Attendance System
        </a>
        <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ml-auto">
                <li class="nav-item">
                    <a class="nav-link" href="employee_dashboard.php">
                        <i class="fas fa-home"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item active">
                    <a class="nav-link" href="employee_attendance.php">
                        <i class="fas fa-calendar-alt"></i> My Attendance
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="employee_notifications.php">
                        <i class="fas fa-calendar-alt"></i> Notifications
                    </a>
                </li>
                   <li class="nav-item">
                    <a class="nav-link" href="employee_requests.php">
                        <i class="fas fa-calendar-alt"></i> My requests
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-toggle="dropdown">
                        <i class="fas fa-user"></i> <?php echo htmlspecialchars($empInfo['name']); ?>
                    </a>
                    <div class="dropdown-menu dropdown-menu-right">
                        <a class="dropdown-item" href="employee_profile.php">
                            <i class="fas fa-user-circle"></i> My Profile
                        </a>
                        <div class="dropdown-divider"></div>
                        <a class="dropdown-item" href="logout.php">
                            <i class="fas fa-sign-out-alt"></i> Logout
                        </a>
                    </div>
                </li>
            </ul>
        </div>
    </nav>

    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="fas fa-calendar-check"></i> My Attendance Records</h2>
            
            <form method="GET" class="form-inline">
                <label class="mr-2">Select Month:</label>
                <input type="month" name="month" value="<?php echo $month; ?>" 
                       class="form-control mr-2" max="<?php echo date('Y-m'); ?>">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-filter"></i> Filter
                </button>
            </form>
        </div>

        <!-- Statistics -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="card stats-card bg-success text-white">
                    <div class="card-body text-center">
                        <h3><?php echo $presentDays; ?></h3>
                        <p class="mb-0">Present Days</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-danger text-white">
                    <div class="card-body text-center">
                        <h3><?php echo $absentDays; ?></h3>
                        <p class="mb-0">Absent Days</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-warning text-white">
                    <div class="card-body text-center">
                        <h3><?php echo $lateDays; ?></h3>
                        <p class="mb-0">Late Days</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-info text-white">
                    <div class="card-body text-center">
                        <h3><?php echo number_format($attendanceRate, 1); ?>%</h3>
                        <p class="mb-0">Attendance Rate</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Attendance Table -->
        <div class="card">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">
                    <i class="fas fa-list"></i> Attendance for <?php echo date('F Y', strtotime($month . '-01')); ?>
                </h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Day</th>
                                <th>Check In</th>
                                <th>Check Out</th>
                                <th>Work Hours</th>
                                <th>Status</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($logs) > 0): ?>
                                <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><?php echo formatDateOnly($log['attendance_date']); ?></td>
                                    <td><?php echo date('l', strtotime($log['attendance_date'])); ?></td>
                                    <td>
                                        <?php if ($log['check_in']): ?>
                                            <i class="fas fa-sign-in-alt text-success"></i>
                                            <?php echo date('h:i A', strtotime($log['check_in'])); ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($log['check_out']): ?>
                                            <i class="fas fa-sign-out-alt text-danger"></i>
                                            <?php echo date('h:i A', strtotime($log['check_out'])); ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo number_format($log['work_hours'], 2); ?> hrs</td>
                                    <td><?php echo getStatusBadge($log['status']); ?></td>
                                    <td><?php echo htmlspecialchars($log['remarks'] ?? '-'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="text-center">
                                        <i class="fas fa-info-circle"></i> No attendance records for this month
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr class="font-weight-bold">
                                <td colspan="4" class="text-right">Total Work Hours:</td>
                                <td colspan="3"><?php echo number_format($totalHours, 2); ?> hours</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
