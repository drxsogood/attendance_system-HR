<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

$employeeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($employeeId == 0) {
    header('Location: employees.php');
    exit();
}

// Get employee details
$stmt = $conn->prepare("SELECT e.*, d.department_name, d.department_code 
                        FROM employees e 
                        LEFT JOIN departments d ON e.department_id = d.id 
                        WHERE e.id = :id");
$stmt->execute([':id' => $employeeId]);
$employee = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$employee) {
    setFlashMessage('danger', 'Employee not found');
    header('Location: employees.php');
    exit();
}

// Get attendance statistics
$statsStmt = $conn->prepare("SELECT 
    COUNT(*) as total_days,
    SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_days,
    SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_days,
    SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_days,
    SUM(work_hours) as total_hours
    FROM attendance_logs 
    WHERE employee_id = :emp_id 
    AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
$statsStmt->execute([':emp_id' => $employee['employee_id']]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Get recent attendance
$recentStmt = $conn->prepare("SELECT * FROM attendance_logs 
                               WHERE employee_id = :emp_id 
                               ORDER BY attendance_date DESC 
                               LIMIT 10");
$recentStmt->execute([':emp_id' => $employee['employee_id']]);
$recentAttendance = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Employee - <?php echo htmlspecialchars($employee['name']); ?></title>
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
                    <h1 class="h2"><i class="fas fa-user"></i> Employee Details</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <a href="edit_employee.php?id=<?php echo $employee['id']; ?>" class="btn btn-warning mr-2">
                            <i class="fas fa-edit"></i> Edit
                        </a>
                        <a href="employees.php" class="btn btn-secondary">
                            <i class="fas fa-arrow-left"></i> Back
                        </a>
                    </div>
                </div>

                <div class="row">
                    <!-- Employee Profile Card -->
                    <div class="col-md-4">
                        <div class="card">
                            <div class="card-body text-center">
                                <?php if ($employee['profile_photo']): ?>
                                    <img src="uploads/profiles/<?php echo $employee['profile_photo']; ?>" 
                                         class="rounded-circle mb-3" 
                                         width="150" height="150" 
                                         alt="<?php echo $employee['name']; ?>">
                                <?php else: ?>
                                    <div class="avatar-placeholder-large mb-3">
                                        <?php echo strtoupper(substr($employee['name'], 0, 2)); ?>
                                    </div>
                                <?php endif; ?>
                                
                                <h4><?php echo htmlspecialchars($employee['name']); ?></h4>
                                <p class="text-muted"><?php echo htmlspecialchars($employee['position'] ?? 'N/A'); ?></p>
                                
                                <div class="mb-3">
                                    <?php echo getStatusBadge($employee['status']); ?>
                                    <?php echo getEnrollmentBadge($employee['biometric_enrolled']); ?>
                                </div>
                                
                                <hr>
                                
                                <div class="text-left">
                                    <p><strong><i class="fas fa-id-badge"></i> Employee ID:</strong><br>
                                    <?php echo $employee['employee_id']; ?></p>
                                    
                                    <p><strong><i class="fas fa-envelope"></i> Email:</strong><br>
                                    <a href="mailto:<?php echo $employee['email']; ?>"><?php echo $employee['email']; ?></a></p>
                                    
                                    <p><strong><i class="fas fa-phone"></i> Phone:</strong><br>
                                    <?php echo $employee['phone']; ?></p>
                                    
                                    <p><strong><i class="fas fa-building"></i> Department:</strong><br>
                                    <?php echo $employee['department_name'] ?? 'N/A'; ?>
                                    <?php if ($employee['department_code']): ?>
                                        <span class="badge badge-secondary"><?php echo $employee['department_code']; ?></span>
                                    <?php endif; ?>
                                    </p>
                                    
                                    <p><strong><i class="fas fa-map-marker-alt"></i> Address:</strong><br>
                                    <?php echo htmlspecialchars($employee['address'] ?? 'Not provided'); ?></p>
                                    
                                    <?php if ($employee['biometric_id']): ?>
                                    <p><strong><i class="fas fa-fingerprint"></i> Biometric ID:</strong><br>
                                    <?php echo $employee['biometric_id']; ?></p>
                                    <?php endif; ?>
                                    
                                    <p><strong><i class="fas fa-calendar-plus"></i> Joined:</strong><br>
                                    <?php echo formatDateOnly($employee['created_at']); ?></p>
                                </div>
                                
                                <?php if ($employee['biometric_enrolled'] == 0): ?>
                                <a href="enroll_biometric.php?id=<?php echo $employee['id']; ?>" class="btn btn-success btn-block mt-3">
                                    <i class="fas fa-fingerprint"></i> Enroll Biometric
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Attendance Statistics -->
                    <div class="col-md-8">
                        <div class="card mb-3">
                            <div class="card-header bg-primary text-white">
                                <h5 class="mb-0"><i class="fas fa-chart-bar"></i> Attendance Statistics (Last 30 Days)</h5>
                            </div>
                            <div class="card-body">
                                <div class="row text-center">
                                    <div class="col-md-3">
                                        <div class="border rounded p-3 mb-2">
                                            <h3 class="text-primary"><?php echo $stats['total_days'] ?? 0; ?></h3>
                                            <small class="text-muted">Total Days</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="border rounded p-3 mb-2">
                                            <h3 class="text-success"><?php echo $stats['present_days'] ?? 0; ?></h3>
                                            <small class="text-muted">Present</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="border rounded p-3 mb-2">
                                            <h3 class="text-danger"><?php echo $stats['absent_days'] ?? 0; ?></h3>
                                            <small class="text-muted">Absent</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="border rounded p-3 mb-2">
                                            <h3 class="text-info"><?php echo number_format($stats['total_hours'] ?? 0, 1); ?></h3>
                                            <small class="text-muted">Total Hours</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Recent Attendance -->
                        <div class="card">
                            <div class="card-header bg-info text-white">
                                <h5 class="mb-0"><i class="fas fa-history"></i> Recent Attendance</h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover">
                                        <thead>
                                            <tr>
                                                <th>Date</th>
                                                <th>Check In</th>
                                                <th>Check Out</th>
                                                <th>Hours</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (count($recentAttendance) > 0): ?>
                                                <?php foreach ($recentAttendance as $att): ?>
                                                <tr>
                                                    <td><?php echo formatDateOnly($att['attendance_date']); ?></td>
                                                    <td><?php echo $att['check_in'] ? date('h:i A', strtotime($att['check_in'])) : '-'; ?></td>
                                                    <td><?php echo $att['check_out'] ? date('h:i A', strtotime($att['check_out'])) : '-'; ?></td>
                                                    <td><?php echo number_format($att['work_hours'], 2); ?>h</td>
                                                    <td><?php echo getStatusBadge($att['status']); ?></td>
                                                </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="5" class="text-center text-muted">No attendance records found</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                                
                                <a href="employee_attendance.php?employee_id=<?php echo $employee['employee_id']; ?>" class="btn btn-primary btn-sm mt-2">
                                    <i class="fas fa-calendar-alt"></i> View Full Attendance History
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <style>
        .avatar-placeholder-large {
            width: 150px;
            height: 150px;
            border-radius: 50%;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 48px;
            font-weight: bold;
        }
    </style>
</body>
</html>
