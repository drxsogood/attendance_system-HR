<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

// Ensure this is an employee
if (!isEmployee()) {
    header('Location: index.php');
    exit();
}

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();
$employeeId = $user['emp_id'];

// Get filter parameter (day, week, month)
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'month';
$customStart = isset($_GET['start_date']) ? $_GET['start_date'] : '';
$customEnd = isset($_GET['end_date']) ? $_GET['end_date'] : '';

// Calculate date range based on filter
switch($filter) {
    case 'day':
        $startDate = date('Y-m-d');
        $endDate = date('Y-m-d');
        $periodLabel = 'Today';
        break;
    case 'week':
        $startDate = date('Y-m-d', strtotime('monday this week'));
        $endDate = date('Y-m-d', strtotime('sunday this week'));
        $periodLabel = 'This Week';
        break;
    case 'month':
        $startDate = date('Y-m-01');
        $endDate = date('Y-m-t');
        $periodLabel = date('F Y');
        break;
    case 'custom':
        if ($customStart && $customEnd) {
            $startDate = $customStart;
            $endDate = $customEnd;
            $periodLabel = date('M d', strtotime($startDate)) . ' - ' . date('M d, Y', strtotime($endDate));
        } else {
            $startDate = date('Y-m-01');
            $endDate = date('Y-m-t');
            $periodLabel = date('F Y');
            $filter = 'month';
        }
        break;
    default:
        $startDate = date('Y-m-01');
        $endDate = date('Y-m-t');
        $periodLabel = date('F Y');
        $filter = 'month';
}

// Get employee details
$stmt = $conn->prepare("SELECT e.*, d.department_name, d.department_type
                        FROM employees e
                        LEFT JOIN departments d ON e.department_id = d.id
                        WHERE e.employee_id = :emp_id");
$stmt->execute([':emp_id' => $employeeId]);
$employee = $stmt->fetch(PDO::FETCH_ASSOC);

// Get statistics for the selected period
$statsQuery = "SELECT 
    COUNT(*) as total_days,
    SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_days,
    SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_days,
    SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_days,
    SUM(CASE WHEN status = 'half_day' THEN 1 ELSE 0 END) as half_days,
    SUM(work_hours) as total_hours
FROM attendance_logs 
WHERE employee_id = :emp_id 
    AND attendance_date BETWEEN :start_date AND :end_date";

$statsStmt = $conn->prepare($statsQuery);
$statsStmt->execute([
    ':emp_id' => $employeeId, 
    ':start_date' => $startDate,
    ':end_date' => $endDate
]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Calculate working days in the period
if ($filter == 'day') {
    $workingDays = 1;
} else {
    $workingDays = calculateWorkingDaysBetween($startDate, $endDate);
}
$attendanceRate = $workingDays > 0 ? ($stats['present_days'] / $workingDays) * 100 : 0;

// Get daily attendance data for chart (last 30 days or period)
$chartDataQuery = "SELECT 
    DATE_FORMAT(attendance_date, '%Y-%m-%d') as date,
    DATE_FORMAT(attendance_date, '%b %d') as label,
    status,
    work_hours,
    check_in,
    check_out
FROM attendance_logs 
WHERE employee_id = :emp_id 
    AND attendance_date BETWEEN :start_date AND :end_date
ORDER BY attendance_date ASC";

$chartStmt = $conn->prepare($chartDataQuery);
$chartStmt->execute([
    ':emp_id' => $employeeId,
    ':start_date' => $startDate,
    ':end_date' => $endDate
]);
$chartData = $chartStmt->fetchAll(PDO::FETCH_ASSOC);

// Prepare chart data
$chartLabels = [];
$chartPresent = [];
$chartAbsent = [];
$chartLate = [];
$chartHours = [];

foreach ($chartData as $data) {
    $chartLabels[] = $data['label'];
    $chartPresent[] = ($data['status'] == 'present') ? 1 : 0;
    $chartAbsent[] = ($data['status'] == 'absent') ? 1 : 0;
    $chartLate[] = ($data['status'] == 'late') ? 1 : 0;
    $chartHours[] = (float)$data['work_hours'];
}

// Get recent attendance logs
$recentQuery = "SELECT * FROM attendance_logs 
                WHERE employee_id = :emp_id 
                    AND attendance_date BETWEEN :start_date AND :end_date
                ORDER BY attendance_date DESC 
                LIMIT 15";
$recentStmt = $conn->prepare($recentQuery);
$recentStmt->execute([
    ':emp_id' => $employeeId,
    ':start_date' => $startDate,
    ':end_date' => $endDate
]);
$recentLogs = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Dashboard</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>
    <style>
        body {
            background-color: #f4f6f9;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .navbar {
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .stat-card {
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            transition: transform 0.3s, box-shadow 0.3s;
            border: none;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 8px 25px rgba(0,0,0,0.15);
        }
        
        .stat-icon {
            font-size: 2.5rem;
            opacity: 0.9;
        }
        
        .chart-container {
            position: relative;
            height: 300px;
            margin-top: 20px;
        }
        
        .profile-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 30px;
            border-radius: 15px;
            margin-bottom: 30px;
            box-shadow: 0 5px 20px rgba(102, 126, 234, 0.3);
        }
        
        .profile-photo {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            border: 4px solid white;
            box-shadow: 0 4px 10px rgba(0,0,0,0.2);
        }
        
        .filter-card {
            background: white;
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 30px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        
        .filter-btn {
            border-radius: 8px;
            padding: 8px 20px;
            margin: 5px;
            transition: all 0.3s;
        }
        
        .filter-btn.active {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .card {
            border-radius: 15px;
            border: none;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        
        .card-header {
            border-radius: 15px 15px 0 0 !important;
            padding: 15px 20px;
        }
        
        .table-responsive {
            border-radius: 10px;
        }
        
        @media (max-width: 768px) {
            .stat-card {
                margin-bottom: 15px;
            }
            
            .profile-header {
                text-align: center;
            }
            
            .chart-container {
                height: 250px;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <a class="navbar-brand" href="employee_dashboard.php">
            <i class="fas fa-fingerprint"></i> Attendance System
        </a>
        <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ml-auto">
                <li class="nav-item active">
                    <a class="nav-link" href="employee_dashboard.php">
                        <i class="fas fa-home"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="employee_attendance.php">
                        <i class="fas fa-calendar-alt"></i> My Attendance
                    </a>
                </li>
                   <li class="nav-item">
                    <a class="nav-link" href="employee_notifications.php">
                        <i class="fas fa-bell"></i> Notifications
                    </a>
                </li>
                   <li class="nav-item">
                    <a class="nav-link" href="employee_requests.php">
                        <i class="fas fa-file-alt"></i> My requests
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                        <i class="fas fa-user"></i> <?php echo htmlspecialchars($employee['name']); ?>
                    </a>
                    <div class="dropdown-menu dropdown-menu-right" aria-labelledby="navbarDropdown">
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

    <div class="container-fluid mt-4 px-4">
        <!-- Profile Header -->
        <div class="profile-header">
            <div class="row align-items-center">
                <div class="col-md-2 text-center">
                    <?php if ($employee['profile_photo']): ?>
                        <img src="uploads/profiles/<?php echo $employee['profile_photo']; ?>" 
                             class="profile-photo" alt="Profile">
                    <?php else: ?>
                        <div class="profile-photo d-flex align-items-center justify-content-center" 
                             style="background: white; color: #667eea; font-size: 2.5rem; font-weight: bold;">
                            <?php echo strtoupper(substr($employee['name'], 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="col-md-7">
                    <h2 class="mb-2"><?php echo htmlspecialchars($employee['name']); ?></h2>
                    <p class="mb-1"><i class="fas fa-id-badge"></i> <strong>Employee ID:</strong> <?php echo $employee['employee_id']; ?></p>
                    <p class="mb-1"><i class="fas fa-building"></i> <strong>Department:</strong> <?php echo $employee['department_name'] ?? 'N/A'; ?></p>
                    <p class="mb-0"><i class="fas fa-briefcase"></i> <strong>Position:</strong> <?php echo $employee['position'] ?? 'N/A'; ?></p>
                </div>
                <div class="col-md-3 text-center">
                    <h1 class="display-3 mb-0"><?php echo number_format($attendanceRate, 1); ?>%</h1>
                    <p class="mb-0">Attendance Rate</p>
                    <small><?php echo $periodLabel; ?></small>
                </div>
            </div>
        </div>

        <!-- Period Filter -->
        <div class="filter-card">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h5 class="mb-3 mb-md-0"><i class="fas fa-calendar-check"></i> Filter Period:</h5>
                    <div class="btn-group flex-wrap" role="group">
                        <a href="?filter=day" class="btn btn-outline-primary filter-btn <?php echo $filter == 'day' ? 'active' : ''; ?>">
                            <i class="fas fa-calendar-day"></i> Today
                        </a>
                        <a href="?filter=week" class="btn btn-outline-primary filter-btn <?php echo $filter == 'week' ? 'active' : ''; ?>">
                            <i class="fas fa-calendar-week"></i> This Week
                        </a>
                        <a href="?filter=month" class="btn btn-outline-primary filter-btn <?php echo $filter == 'month' ? 'active' : ''; ?>">
                            <i class="fas fa-calendar-alt"></i> This Month
                        </a>
                        <button type="button" class="btn btn-outline-primary filter-btn" data-toggle="modal" data-target="#customRangeModal">
                            <i class="fas fa-calendar"></i> Custom Range
                        </button>
                    </div>
                </div>
                <div class="col-md-4 text-md-right mt-3 mt-md-0">
                    <h6 class="mb-0">Period: <strong><?php echo $periodLabel; ?></strong></h6>
                    <small class="text-muted"><?php echo date('M d', strtotime($startDate)) . ' - ' . date('M d, Y', strtotime($endDate)); ?></small>
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-3 col-sm-6 mb-3">
                <div class="card stat-card bg-success text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1">Present Days</h6>
                                <h2 class="mb-0"><?php echo $stats['present_days']; ?></h2>
                                <small>of <?php echo $workingDays; ?> working days</small>
                            </div>
                            <i class="fas fa-check-circle stat-icon"></i>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6 mb-3">
                <div class="card stat-card bg-danger text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1">Absent Days</h6>
                                <h2 class="mb-0"><?php echo $stats['absent_days']; ?></h2>
                                <small><?php echo $periodLabel; ?></small>
                            </div>
                            <i class="fas fa-times-circle stat-icon"></i>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6 mb-3">
                <div class="card stat-card bg-warning text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1">Late Arrivals</h6>
                                <h2 class="mb-0"><?php echo $stats['late_days']; ?></h2>
                                <small><?php echo $periodLabel; ?></small>
                            </div>
                            <i class="fas fa-clock stat-icon"></i>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6 mb-3">
                <div class="card stat-card bg-info text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1">Total Hours</h6>
                                <h2 class="mb-0"><?php echo number_format($stats['total_hours'], 1); ?></h2>
                                <small><?php echo $periodLabel; ?></small>
                            </div>
                            <i class="fas fa-hourglass-half stat-icon"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Attendance Trend Chart -->
            <div class="col-lg-8 mb-4">
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0"><i class="fas fa-chart-line"></i> Attendance Trend - <?php echo $periodLabel; ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="attendanceTrendChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Attendance Distribution Pie Chart -->
            <div class="col-lg-4 mb-4">
                <div class="card">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0"><i class="fas fa-chart-pie"></i> Status Distribution</h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="attendancePieChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Attendance Logs -->
        <div class="row mb-4">
            <div class="col-12">
                <div class="card">
                    <div class="card-header bg-dark text-white">
                        <h5 class="mb-0"><i class="fas fa-history"></i> Attendance History - <?php echo $periodLabel; ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Date</th>
                                        <th>Check In</th>
                                        <th>Check Out</th>
                                        <th>Work Hours</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($recentLogs) > 0): ?>
                                        <?php foreach ($recentLogs as $log): ?>
                                        <tr>
                                            <td><strong><?php echo date('D, M d, Y', strtotime($log['attendance_date'])); ?></strong></td>
                                            <td><?php echo $log['check_in'] ? date('h:i A', strtotime($log['check_in'])) : '-'; ?></td>
                                            <td><?php echo $log['check_out'] ? date('h:i A', strtotime($log['check_out'])) : '-'; ?></td>
                                            <td><?php echo number_format($log['work_hours'], 2); ?> hrs</td>
                                            <td><?php echo getStatusBadge($log['status']); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="text-center">No attendance records found for this period</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Custom Date Range Modal -->
    <div class="modal fade" id="customRangeModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Select Custom Date Range</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="GET" action="">
                    <div class="modal-body">
                        <input type="hidden" name="filter" value="custom">
                        <div class="form-group">
                            <label>Start Date</label>
                            <input type="date" class="form-control" name="start_date" 
                                   value="<?php echo $customStart ?: date('Y-m-01'); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>End Date</label>
                            <input type="date" class="form-control" name="end_date" 
                                   value="<?php echo $customEnd ?: date('Y-m-d'); ?>" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Apply Filter</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Attendance Trend Line Chart
        const trendCtx = document.getElementById('attendanceTrendChart').getContext('2d');
        new Chart(trendCtx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode($chartLabels); ?>,
                datasets: [{
                    label: 'Work Hours',
                    data: <?php echo json_encode($chartHours); ?>,
                    borderColor: 'rgb(23, 162, 184)',
                    backgroundColor: 'rgba(23, 162, 184, 0.1)',
                    tension: 0.4,
                    fill: true
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: false
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return value + ' hrs';
                            }
                        }
                    }
                }
            }
        });

        // Attendance Pie Chart
        const pieCtx = document.getElementById('attendancePieChart').getContext('2d');
        new Chart(pieCtx, {
            type: 'doughnut',
            data: {
                labels: ['Present', 'Absent', 'Late', 'Half Day'],
                datasets: [{
                    data: [
                        <?php echo $stats['present_days']; ?>,
                        <?php echo $stats['absent_days']; ?>,
                        <?php echo $stats['late_days']; ?>,
                        <?php echo $stats['half_days']; ?>
                    ],
                    backgroundColor: [
                        'rgb(40, 167, 69)',
                        'rgb(220, 53, 69)',
                        'rgb(255, 193, 7)',
                        'rgb(23, 162, 184)'
                    ],
                    borderWidth: 2,
                    borderColor: '#fff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            padding: 15,
                            font: {
                                size: 12
                            }
                        }
                    }
                }
            }
        });
    </script>
</body>
</html>
