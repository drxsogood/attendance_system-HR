<?php
// Get current user type
$currentUser = getCurrentUser();
$isAdminUser = $currentUser['type'] === 'admin';
$isSuperAdmin = $isAdminUser && ($currentUser['role'] === 'super_admin' || $currentUser['user_type'] === 'super_admin');

// Get user permissions
$userPermissions = [];
if ($isAdminUser && isset($_SESSION['admin_permissions']) && !empty($_SESSION['admin_permissions'])) {
    $userPermissions = json_decode($_SESSION['admin_permissions'], true);
    if (!is_array($userPermissions)) {
        $userPermissions = [];
    }
}

// Function to check if user has permission
function hasPermission($permission) {
    global $userPermissions, $isSuperAdmin;
    // Super admin has all permissions
    if ($isSuperAdmin) return true;
    // If no permissions set (empty array), user has full access
    if (empty($userPermissions)) return true;
    // Check if user has specific permission
    return in_array($permission, $userPermissions);
}
?>
<nav id="sidebarMenu" class="col-md-2 col-lg-2 d-md-block bg-light sidebar collapse">
    <div class="sidebar-sticky pt-3">
        <?php if ($isAdminUser): ?>
        <!-- Admin Sidebar -->
        <ul class="nav flex-column">
            <?php if (hasPermission('dashboard')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'index.php') ? 'active' : ''; ?>" href="index.php">
                    <i class="fas fa-tachometer-alt"></i> Dashboard
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (hasPermission('manage_departments')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'manage_departments.php') ? 'active' : ''; ?>" href="manage_departments.php">
                    <i class="fas fa-building"></i> Manage Departments
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (hasPermission('view_employees')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employees.php') ? 'active' : ''; ?>" href="employees.php">
                    <i class="fas fa-users"></i> Employees
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (hasPermission('add_employee')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'add_employee.php') ? 'active' : ''; ?>" href="add_employee.php">
                    <i class="fas fa-user-plus"></i> Add Employee
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (hasPermission('attendance')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'attendance.php') ? 'active' : ''; ?>" href="attendance.php">
                    <i class="fas fa-calendar-check"></i> Attendance
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (hasPermission('reports')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'reports.php') ? 'active' : ''; ?>" href="reports.php">
                    <i class="fas fa-chart-bar"></i> Reports
                </a>
            </li>
            <?php endif; ?>
            
            <!-- File Management Section -->
            <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
                <span>File Management</span>
            </h6>
            <ul class="nav flex-column mb-2">
                <li class="nav-item">
                    <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'admin_documents.php') ? 'active' : ''; ?>" href="admin_documents.php">
                        <i class="fas fa-folder-open"></i> Documents
                    </a>
                </li>
                
                <li class="nav-item">
                    <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'admin_forms.php') ? 'active' : ''; ?>" href="admin_forms.php">
                        <i class="fas fa-file-invoice"></i> Forms
                    </a>
                </li>
            </ul>
        </ul>

        <?php if (hasPermission('device_settings')): ?>
        <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
            <span>Device Management</span>
        </h6>
        <ul class="nav flex-column mb-2">
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'device_settings.php') ? 'active' : ''; ?>" href="device_settings.php">
                    <i class="fas fa-server"></i> Device Settings
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="actions/sync_device.php">
                    <i class="fas fa-sync-alt"></i> Sync Device
                </a>
            </li>
        </ul>
        <?php endif; ?>

        <?php if ($isSuperAdmin || hasPermission('roles')): ?>
        <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
            <span>Administration</span>
        </h6>
        <ul class="nav flex-column mb-2">
            <?php if (hasPermission('roles')): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'roles.php') ? 'active' : ''; ?>" href="roles.php">
                    <i class="fas fa-user-tag"></i> Roles & Permissions
                </a>
            </li>
            <?php endif; ?>
            
            <?php if ($isSuperAdmin): ?>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'admin_users.php') ? 'active' : ''; ?>" href="admin_users.php">
                    <i class="fas fa-user-shield"></i> Admin Users
                </a>
            </li>
            <?php endif; ?>
        </ul>
        <?php endif; ?>

        <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
            <span>System</span>
        </h6>
        <ul class="nav flex-column mb-2">
            <li class="nav-item">
                <a class="nav-link" href="logout.php">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </li>
        </ul>
        
        <?php else: ?>
        <!-- Employee Sidebar -->
        <ul class="nav flex-column">
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employee_dashboard.php') ? 'active' : ''; ?>" href="employee_dashboard.php">
                    <i class="fas fa-home"></i> My Dashboard
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employee_attendance.php') ? 'active' : ''; ?>" href="employee_attendance.php">
                    <i class="fas fa-calendar-alt"></i> My Attendance
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employee_requests.php') ? 'active' : ''; ?>" href="employee_requests.php">
                    <i class="fas fa-file-alt"></i> My Requests
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employee_notifications.php') ? 'active' : ''; ?>" href="employee_notifications.php">
                    <i class="fas fa-bell"></i> Notifications
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'employee_profile.php') ? 'active' : ''; ?>" href="employee_profile.php">
                    <i class="fas fa-user"></i> My Profile
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="logout.php">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </li>
        </ul>
        <?php endif; ?>
    </div>
</nav>
