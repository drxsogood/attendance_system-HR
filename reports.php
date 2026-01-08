<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

// Date range for reports
$startDate = isset($_GET['start_date']) ? sanitize($_GET['start_date']) : date('Y-m-01');
$endDate = isset($_GET['end_date']) ? sanitize($_GET['end_date']) : date('Y-m-d');

// Get summary statistics
$statsQuery = "SELECT 
    COUNT(DISTINCT employee_id) as total_employees_present,
    COUNT(*) as total_attendance_records,
    SUM(work_hours) as total_work_hours,
    AVG(work_hours) as avg_work_hours,
    SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as total_late,
    SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as total_absent,
    SUM(CASE WHEN status = 'half_day' THEN 1 ELSE 0 END) as total_half_day
FROM attendance_logs 
WHERE attendance_date BETWEEN :start_date AND :end_date";

$statsStmt = $conn->prepare($statsQuery);
$statsStmt->execute([':start_date' => $startDate, ':end_date' => $endDate]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Get employee-wise summary
$employeeQuery = "SELECT 
    e.employee_id,
    e.name,
    e.department_id,
    d.department_name as department,
    COUNT(a.id) as days_present,
    SUM(a.work_hours) as total_hours,
    AVG(a.work_hours) as avg_hours,
    SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) as late_count,
    SUM(CASE WHEN a.status = 'half_day' THEN 1 ELSE 0 END) as half_day_count
FROM employees e
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN attendance_logs a ON e.employee_id = a.employee_id 
    AND a.attendance_date BETWEEN :start_date AND :end_date
WHERE e.status = 'active'
GROUP BY e.employee_id, e.name, e.department_id, d.department_name
ORDER BY e.name";

$employeeStmt = $conn->prepare($employeeQuery);
$employeeStmt->execute([':start_date' => $startDate, ':end_date' => $endDate]);
$employeeStats = $employeeStmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate working days in the period
$start = new DateTime($startDate);
$end = new DateTime($endDate);
$interval = $start->diff($end);
$workingDays = $interval->days + 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance Reports</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include 'includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-10 ml-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="fas fa-chart-bar"></i> Attendance Reports</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button type="button" class="btn btn-success" onclick="window.print()">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                    </div>
                </div>

                <!-- Date Filter -->
                <div class="card mb-3">
                    <div class="card-body">
                        <form method="GET" action="" class="form-inline">
                            <div class="form-group mr-3">
                                <label for="start_date" class="mr-2">Start Date:</label>
                                <input type="date" class="form-control" id="start_date" name="start_date" 
                                       value="<?php echo $startDate; ?>">
                            </div>
                            
                            <div class="form-group mr-3">
                                <label for="end_date" class="mr-2">End Date:</label>
                                <input type="date" class="form-control" id="end_date" name="end_date" 
                                       value="<?php echo $endDate; ?>">
                            </div>
                            
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-search"></i> Generate Report
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Summary Statistics -->
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="card bg-primary text-white">
                            <div class="card-body text-center">
                                <h3><?php echo number_format($stats['total_work_hours'], 1); ?></h3>
                                <p class="mb-0">Total Work Hours</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card bg-success text-white">
                            <div class="card-body text-center">
                                <h3><?php echo $stats['total_employees_present']; ?></h3>
                                <p class="mb-0">Employees Present</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card bg-warning text-white">
                            <div class="card-body text-center">
                                <h3><?php echo $stats['total_late']; ?></h3>
                                <p class="mb-0">Late Arrivals</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-3">
                        <div class="card bg-info text-white">
                            <div class="card-body text-center">
                                <h3><?php echo number_format($stats['avg_work_hours'], 1); ?></h3>
                                <p class="mb-0">Avg Hours/Day</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Report Period Info -->
                <div class="alert alert-info">
                    <strong>Report Period:</strong> <?php echo formatDate($startDate, 'M d, Y'); ?> to <?php echo formatDate($endDate, 'M d, Y'); ?>
                    (<?php echo $workingDays; ?> days)
                </div>

                <!-- Employee-wise Attendance Summary -->
                <div class="card">
                    <div class="card-header">
                        <h5><i class="fas fa-users"></i> Employee-wise Attendance Summary</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover">
                                <thead>
                                    <tr>
                                        <th>Employee ID</th>
                                        <th>Name</th>
                                        <th>Department</th>
                                        <th>Days Present</th>
                                        <th>Total Hours</th>
                                        <th>Avg Hours</th>
                                        <th>Late Count</th>
                                        <th>Half Days</th>
                                        <th>Attendance %</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($employeeStats as $empStat): ?>
                                    <?php 
                                    $attendancePercent = ($empStat['days_present'] / $workingDays) * 100;
                                    $percentClass = $attendancePercent >= 90 ? 'success' : ($attendancePercent >= 75 ? 'warning' : 'danger');
                                    ?>
                                    <tr>
                                        <td><?php echo $empStat['employee_id']; ?></td>
                                        <td><strong><?php echo $empStat['name']; ?></strong></td>
                                        <td><?php echo $empStat['department'] ?? 'N/A'; ?></td>
                                        <td><?php echo $empStat['days_present']; ?> / <?php echo $workingDays; ?></td>
                                        <td><?php echo number_format($empStat['total_hours'], 2); ?></td>
                                        <td><?php echo number_format($empStat['avg_hours'], 2); ?></td>
                                        <td><?php echo $empStat['late_count']; ?></td>
                                        <td><?php echo $empStat['half_day_count']; ?></td>
                                        <td>
                                            <span class="badge badge-<?php echo $percentClass; ?>">
                                                <?php echo number_format($attendancePercent, 1); ?>%
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/main.js"></script>
</body>
</html>
