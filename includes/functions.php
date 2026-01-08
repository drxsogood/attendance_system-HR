<?php
/**
 * Enhanced Helper Functions
 * Includes authentication, authorization, and utility functions
 */

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Check if user is logged in (Admin or Employee)
 * Returns boolean without redirecting
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) || isset($_SESSION['employee_id']);
}

/**
 * Check if user is logged in (Admin or Employee)
 * Redirects to login page if not logged in
 */
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit();
    }
}

/**
 * Check if user is admin only
 */
function requireAdmin() {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        header('Location: login.php');
        exit();
    }
    
    if (!in_array($_SESSION['role'], ['super_admin', 'admin', 'manager'])) {
        header('Location: index.php');
        exit();
    }
}

/**
 * Check if user is super admin
 */
function requireSuperAdmin() {
    // Allow super_admin role to pass
    if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'super_admin') {
        return true;
    }
    
    // Also allow admin role to manage departments
    if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
        return true;
    }
    
    // Otherwise redirect
    header('Location: index.php');
    exit();
}

/**
 * Check if current user is employee
 */
function isEmployee() {
    return isset($_SESSION['employee_id']) && !isset($_SESSION['user_id']);
}

/**
 * Check if current user is admin
 */
function isAdmin() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role']);
}

/**
 * Get current user info
 */
function getCurrentUser() {
    if (isEmployee()) {
        return [
            'type' => 'employee',
            'id' => $_SESSION['employee_id'],
            'name' => $_SESSION['employee_name'] ?? 'Employee',
            'emp_id' => $_SESSION['emp_id'] ?? '',
            'employee_id' => $_SESSION['emp_id'] ?? '',
            'department_id' => $_SESSION['department_id'] ?? null
        ];
    } elseif (isAdmin()) {
        return [
            'type' => 'admin',
            'id' => $_SESSION['user_id'],
            'name' => $_SESSION['username'],
            'role' => $_SESSION['role'],
            'department_id' => $_SESSION['admin_department_id'] ?? null,
            'user_type' => $_SESSION['user_type'] ?? 'super_admin'
        ];
    }
    return null;
}

/**
 * Check if admin can view employee (department-based access)
 */
function canViewEmployee($conn, $employeeId) {
    $user = getCurrentUser();
    
    // Super admin can view all
    if ($user['type'] === 'admin' && $user['role'] === 'super_admin') {
        return true;
    }
    
    // Department head can only view their department
    if ($user['type'] === 'admin' && isset($user['department_id'])) {
        $stmt = $conn->prepare("SELECT department_id FROM employees WHERE id = :id");
        $stmt->execute([':id' => $employeeId]);
        $emp = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return $emp && $emp['department_id'] == $user['department_id'];
    }
    
    // Employees can only view themselves
    if ($user['type'] === 'employee') {
        return $employeeId == $user['id'];
    }
    
    return false;
}

/**
 * Get department filter SQL for admin
 */
function getDepartmentFilter($tableAlias = '') {
    $user = getCurrentUser();
    $prefix = $tableAlias ? $tableAlias . '.' : '';
    
    // Super admin sees all
    if ($user['type'] === 'admin' && $user['role'] === 'super_admin') {
        return '';
    }
    
    // Department head sees only their department
    if ($user['type'] === 'admin' && isset($user['department_id'])) {
        return " AND {$prefix}department_id = " . intval($user['department_id']);
    }
    
    // Employee sees only themselves
    if ($user['type'] === 'employee') {
        return " AND {$prefix}id = " . intval($user['id']);
    }
    
    return " AND 1=0"; // No access
}

/**
 * Sanitize input
 */
function sanitize($data) {
    return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
}

/**
 * Format date for display
 */
function formatDate($date, $format = 'M d, Y h:i A') {
    if (empty($date)) return 'N/A';
    return date($format, strtotime($date));
}

/**
 * Format date only
 */
function formatDateOnly($date) {
    if (empty($date)) return 'N/A';
    return date('M d, Y', strtotime($date));
}

/**
 * Set flash message
 */
function setFlashMessage($type, $message) {
    $_SESSION['flash_type'] = $type;
    $_SESSION['flash_message'] = $message;
}

/**
 * Get and clear flash message
 */
function getFlashMessage() {
    if (isset($_SESSION['flash_message'])) {
        $flash = [
            'type' => $_SESSION['flash_type'] ?? 'info',
            'message' => $_SESSION['flash_message']
        ];
        unset($_SESSION['flash_message']);
        unset($_SESSION['flash_type']);
        return $flash;
    }
    return null;
}

/**
 * Generate employee ID
 */
function generateEmployeeId($conn) {
    $stmt = $conn->query("SELECT employee_id FROM employees ORDER BY id DESC LIMIT 1");
    $lastEmp = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastEmp) {
        $lastNum = intval(substr($lastEmp['employee_id'], 3));
        $newNum = $lastNum + 1;
    } else {
        $newNum = 1;
    }
    
    return 'EMP' . str_pad($newNum, 4, '0', STR_PAD_LEFT);
}

/**
 * Calculate attendance rate
 */
function calculateAttendanceRate($presentDays, $totalDays) {
    if ($totalDays == 0) return 0;
    return round(($presentDays / $totalDays) * 100, 2);
}

/**
 * Get month name from YYYY-MM format
 */
function getMonthName($monthYear) {
    return date('F Y', strtotime($monthYear . '-01'));
}

/**
 * Get attendance status badge
 */
function getStatusBadge($status) {
    $badges = [
        'active' => '<span class="badge badge-success">Active</span>',
        'inactive' => '<span class="badge badge-secondary">Inactive</span>',
        'present' => '<span class="badge badge-success">Present</span>',
        'absent' => '<span class="badge badge-danger">Absent</span>',
        'late' => '<span class="badge badge-warning">Late</span>',
        'half_day' => '<span class="badge badge-info">Half Day</span>'
    ];
    
    return $badges[$status] ?? '<span class="badge badge-secondary">Unknown</span>';
}

/**
 * Get biometric enrollment badge
 */
function getEnrollmentBadge($enrolled) {
    if ($enrolled == 1 || $enrolled === true) {
        return '<span class="badge badge-success"><i class="fas fa-check-circle"></i> Enrolled</span>';
    } else {
        return '<span class="badge badge-danger"><i class="fas fa-times-circle"></i> Not Enrolled</span>';
    }
}

/**
 * Get department name by ID
 */
function getDepartmentName($conn, $departmentId) {
    if (empty($departmentId)) return 'N/A';
    
    $stmt = $conn->prepare("SELECT department_name FROM departments WHERE id = :id");
    $stmt->execute([':id' => $departmentId]);
    $dept = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $dept ? $dept['department_name'] : 'N/A';
}

/**
 * Get reporting manager name
 */
function getManagerName($conn, $managerId) {
    if (empty($managerId)) return 'N/A';
    
    $stmt = $conn->prepare("SELECT full_name FROM admin_users WHERE id = :id");
    $stmt->execute([':id' => $managerId]);
    $manager = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $manager ? $manager['full_name'] : 'N/A';
}

/**
 * Upload profile photo
 */
function uploadProfilePhoto($file, $employeeId) {
    $targetDir = "uploads/profiles/";
    
    if (!file_exists($targetDir)) {
        mkdir($targetDir, 0777, true);
    }
    
    $imageFileType = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
    $newFileName = "emp_" . $employeeId . "_" . time() . "." . $imageFileType;
    $targetFile = $targetDir . $newFileName;
    
    // Check if image file is actual image
    $check = getimagesize($file["tmp_name"]);
    if ($check === false) {
        return ['success' => false, 'message' => 'File is not an image'];
    }
    
    // Check file size (2MB max)
    if ($file["size"] > 2000000) {
        return ['success' => false, 'message' => 'File is too large (max 2MB)'];
    }
    
    // Allow certain file formats
    if (!in_array($imageFileType, ['jpg', 'jpeg', 'png', 'gif'])) {
        return ['success' => false, 'message' => 'Only JPG, JPEG, PNG & GIF files are allowed'];
    }
    
    // Upload file
    if (move_uploaded_file($file["tmp_name"], $targetFile)) {
        return ['success' => true, 'filename' => $newFileName];
    } else {
        return ['success' => false, 'message' => 'Error uploading file'];
    }
}

/**
 * Get monthly attendance summary for employee
 */
function getMonthlyAttendanceSummary($conn, $employeeId, $months = 6) {
    $query = "SELECT 
        DATE_FORMAT(attendance_date, '%Y-%m') as month_year,
        COUNT(*) as total_days,
        SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_days,
        SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_days,
        SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_days,
        SUM(CASE WHEN status = 'half_day' THEN 1 ELSE 0 END) as half_days,
        SUM(work_hours) as total_hours
    FROM attendance_logs 
    WHERE employee_id = :emp_id 
        AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL :months MONTH)
    GROUP BY month_year
    ORDER BY month_year DESC";
    
    $stmt = $conn->prepare($query);
    $stmt->execute([':emp_id' => $employeeId, ':months' => $months]);
    
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Calculate working days in month
 */
function getWorkingDaysInMonth($year, $month) {
    $workingDays = 0;
    $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    
    for ($day = 1; $day <= $daysInMonth; $day++) {
        $dayOfWeek = date('N', strtotime("$year-$month-$day"));
        // Count Monday to Friday as working days
        if ($dayOfWeek < 6) {
            $workingDays++;
        }
    }
    
    return $workingDays;
}

/**
 * Calculate working days between two dates (excluding weekends)
 */
function calculateWorkingDaysBetween($startDate, $endDate) {
    $start = new DateTime($startDate);
    $end = new DateTime($endDate);
    $end->modify('+1 day'); // Include end date
    
    $interval = new DateInterval('P1D');
    $dateRange = new DatePeriod($start, $interval, $end);
    
    $workingDays = 0;
    foreach ($dateRange as $date) {
        $dayOfWeek = $date->format('N'); // 1 (Monday) to 7 (Sunday)
        if ($dayOfWeek < 6) { // Monday to Friday
            $workingDays++;
        }
    }
    
    return $workingDays;
}

/**
 * Get pagination HTML
 */
function getPagination($currentPage, $totalPages, $baseUrl, $params = []) {
    if ($totalPages <= 1) return '';
    
    $html = '<nav><ul class="pagination justify-content-center">';
    
    // Previous button
    if ($currentPage > 1) {
        $queryString = http_build_query(array_merge($params, ['page' => $currentPage - 1]));
        $html .= '<li class="page-item"><a class="page-link" href="' . $baseUrl . '?' . $queryString . '">Previous</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">Previous</span></li>';
    }
    
    // Page numbers
    for ($i = 1; $i <= $totalPages; $i++) {
        if ($i == $currentPage) {
            $html .= '<li class="page-item active"><span class="page-link">' . $i . '</span></li>';
        } else {
            $queryString = http_build_query(array_merge($params, ['page' => $i]));
            $html .= '<li class="page-item"><a class="page-link" href="' . $baseUrl . '?' . $queryString . '">' . $i . '</a></li>';
        }
    }
    
    // Next button
    if ($currentPage < $totalPages) {
        $queryString = http_build_query(array_merge($params, ['page' => $currentPage + 1]));
        $html .= '<li class="page-item"><a class="page-link" href="' . $baseUrl . '?' . $queryString . '">Next</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">Next</span></li>';
    }
    
    $html .= '</ul></nav>';
    
    return $html;
}
?>
