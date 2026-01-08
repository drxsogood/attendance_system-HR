<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

// Date filter
$startDate = isset($_GET['start_date']) ? sanitize($_GET['start_date']) : date('Y-m-01');
$endDate = isset($_GET['end_date']) ? sanitize($_GET['end_date']) : date('Y-m-d');

// Employee filter
$employeeFilter = isset($_GET['employee']) ? sanitize($_GET['employee']) : '';

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$perPage = 20;
$offset = ($page - 1) * $perPage;

// Build query
$whereConditions = ["attendance_date BETWEEN :start_date AND :end_date"];
$params = [
    ':start_date' => $startDate,
    ':end_date' => $endDate
];

if (!empty($employeeFilter)) {
    $whereConditions[] = "a.employee_id = :employee_id";
    $params[':employee_id'] = $employeeFilter;
}

$whereClause = implode(' AND ', $whereConditions);

// Get total count
$countQuery = "SELECT COUNT(*) as total FROM attendance_logs a WHERE " . $whereClause;
$countStmt = $conn->prepare($countQuery);
$countStmt->execute($params);
$totalRecords = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
$totalPages = ceil($totalRecords / $perPage);

// Get attendance records
$query = "SELECT a.*, e.name, e.email, e.department_id, e.profile_photo, d.department_name as department
          FROM attendance_logs a 
          JOIN employees e ON a.employee_id = e.employee_id 
          LEFT JOIN departments d ON e.department_id = d.id
          WHERE " . $whereClause . " 
          ORDER BY a.attendance_date DESC, a.check_in DESC 
          LIMIT :offset, :perpage";

$stmt = $conn->prepare($query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->bindValue(':perpage', $perPage, PDO::PARAM_INT);
$stmt->execute();
$attendanceRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all employees for filter dropdown
$employeesQuery = "SELECT employee_id, name FROM employees WHERE status = 'active' ORDER BY name";
$employeesStmt = $conn->query($employeesQuery);
$employees = $employeesStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance Records</title>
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
                    <h1 class="h2"><i class="fas fa-calendar-check"></i> Attendance Records</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button type="button" class="btn btn-primary mr-2" onclick="syncDevice()">
                            <i class="fas fa-sync-alt"></i> Sync Device
                        </button>
                        <button type="button" class="btn btn-success" onclick="exportAttendance()">
                            <i class="fas fa-file-excel"></i> Export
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

                <!-- Filters -->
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
                            
                            <div class="form-group mr-3">
                                <label for="employee" class="mr-2">Employee:</label>
                                <select class="form-control" id="employee" name="employee">
                                    <option value="">All Employees</option>
                                    <?php foreach ($employees as $emp): ?>
                                    <option value="<?php echo $emp['employee_id']; ?>" 
                                            <?php echo ($employeeFilter == $emp['employee_id']) ? 'selected' : ''; ?>>
                                        <?php echo $emp['name']; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <button type="submit" class="btn btn-primary mr-2">
                                <i class="fas fa-filter"></i> Filter
                            </button>
                            <a href="attendance.php" class="btn btn-secondary">
                                <i class="fas fa-times"></i> Clear
                            </a>
                        </form>
                    </div>
                </div>

                <!-- Attendance Table -->
                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Employee</th>
                                        <th>Department</th>
                                        <th>Check In</th>
                                        <th>Check Out</th>
                                        <th>Work Hours</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($attendanceRecords) > 0): ?>
                                        <?php foreach ($attendanceRecords as $record): ?>
                                        <tr>
                                            <td><?php echo formatDate($record['attendance_date'], 'M d, Y'); ?></td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <?php if ($record['profile_photo']): ?>
                                                        <img src="uploads/profiles/<?php echo $record['profile_photo']; ?>" 
                                                             class="rounded-circle mr-2" 
                                                             width="32" height="32" 
                                                             alt="<?php echo $record['name']; ?>">
                                                    <?php else: ?>
                                                        <div class="avatar-placeholder-sm mr-2">
                                                            <?php echo strtoupper(substr($record['name'], 0, 1)); ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <div>
                                                        <strong><?php echo $record['name']; ?></strong><br>
                                                        <small class="text-muted"><?php echo $record['employee_id']; ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><?php echo $record['department'] ?? 'N/A'; ?></td>
                                            <td>
                                                <?php if ($record['check_in']): ?>
                                                    <span class="badge badge-success">
                                                        <i class="fas fa-sign-in-alt"></i>
                                                        <?php echo formatDate($record['check_in'], 'h:i A'); ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($record['check_out']): ?>
                                                    <span class="badge badge-info">
                                                        <i class="fas fa-sign-out-alt"></i>
                                                        <?php echo formatDate($record['check_out'], 'h:i A'); ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><strong><?php echo number_format($record['work_hours'], 2); ?></strong> hrs</td>
                                            <td><?php echo getStatusBadge($record['status']); ?></td>
                                            <td>
                                                <button class="btn btn-sm btn-primary" 
                                                        onclick="viewDetails(<?php echo $record['id']; ?>)">
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="8" class="text-center">
                                                <p class="text-muted my-4">
                                                    <i class="fas fa-calendar-times fa-3x mb-3"></i><br>
                                                    No attendance records found for the selected period
                                                </p>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <?php if ($totalPages > 1): ?>
                        <div class="mt-3">
                            <?php 
                            $paginationUrl = 'attendance.php?start_date=' . $startDate . '&end_date=' . $endDate;
                            if (!empty($employeeFilter)) {
                                $paginationUrl .= '&employee=' . $employeeFilter;
                            }
                            echo getPagination($page, $totalPages, $paginationUrl); 
                            ?>
                        </div>
                        <?php endif; ?>
                        
                        <div class="text-muted mt-2">
                            Showing <?php echo min($offset + 1, $totalRecords); ?> to 
                            <?php echo min($offset + $perPage, $totalRecords); ?> of 
                            <?php echo $totalRecords; ?> records
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    function syncDevice() {
        if (confirm('Sync attendance data from ZKTeco device?')) {
            window.location.href = 'actions/sync_device.php';
        }
    }
    
    function exportAttendance() {
        const startDate = document.getElementById('start_date').value;
        const endDate = document.getElementById('end_date').value;
        const employee = document.getElementById('employee').value;
        
        window.location.href = 'actions/export_attendance.php?start_date=' + startDate + 
                              '&end_date=' + endDate + '&employee=' + employee;
    }
    
    function viewDetails(id) {
        // Implement view details modal or page
        alert('View attendance details for record #' + id);
    }
    </script>
</body>
</html>
