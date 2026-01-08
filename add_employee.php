<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

// Get all departments for dropdown
$deptQuery = "SELECT id, department_name, department_code FROM departments WHERE status = 'active' ORDER BY department_name";
$departments = $conn->query($deptQuery)->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $first_name = sanitize($_POST['first_name']);
    $last_name = sanitize($_POST['last_name']);
    $name = $first_name . ' ' . $last_name; // Full name for compatibility
    $email = sanitize($_POST['email']);
    $phone = sanitize($_POST['phone']);
    $department_id = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $position = sanitize($_POST['position']);
    $address = sanitize($_POST['address']);
    $user_role = sanitize($_POST['user_role']); // admin or employee
    $username = sanitize($_POST['username']);
    $password = $_POST['password'];
    $employee_id = generateEmployeeId($conn);
    
    // Handle admin permissions
    $admin_permissions = null;
    if ($user_role === 'admin' && isset($_POST['admin_permissions']) && !empty($_POST['admin_permissions'])) {
        $admin_permissions = json_encode($_POST['admin_permissions']);
    }
    
    $errors = [];
    
    // Validation
    if (empty($first_name)) $errors[] = "First name is required";
    if (empty($last_name)) $errors[] = "Last name is required";
    if (empty($email)) $errors[] = "Email is required";
    if (empty($phone)) $errors[] = "Phone is required";
    if (empty($address)) $errors[] = "Address is required";
    if (empty($username)) $errors[] = "Username is required";
    if (empty($password)) $errors[] = "Password is required";
    if (strlen($password) < 6) $errors[] = "Password must be at least 6 characters";
    if (empty($user_role)) $errors[] = "Position/Role is required";
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Invalid email format";
    
    // Check if email exists in employees
    $checkEmail = $conn->prepare("SELECT id FROM employees WHERE email = :email");
    $checkEmail->execute([':email' => $email]);
    if ($checkEmail->rowCount() > 0) {
        $errors[] = "Email already exists in employees";
    }
    
    // Check if email exists in admin_users (if admin role)
    if ($user_role === 'admin') {
        $checkAdminEmail = $conn->prepare("SELECT id FROM admin_users WHERE email = :email");
        $checkAdminEmail->execute([':email' => $email]);
        if ($checkAdminEmail->rowCount() > 0) {
            $errors[] = "Email already exists in admin users";
        }
    }
    
    // Check if username exists in employees
    $checkUsername = $conn->prepare("SELECT id FROM employees WHERE username = :username");
    $checkUsername->execute([':username' => $username]);
    if ($checkUsername->rowCount() > 0) {
        $errors[] = "Username already exists in employees";
    }
    
    // Check if username exists in admin_users (if admin role)
    if ($user_role === 'admin') {
        $checkAdminUsername = $conn->prepare("SELECT id FROM admin_users WHERE username = :username");
        $checkAdminUsername->execute([':username' => $username]);
        if ($checkAdminUsername->rowCount() > 0) {
            $errors[] = "Username already exists in admin users";
        }
    }
    
    if (empty($errors)) {
        try {
            // Handle photo upload
            $profilePhoto = null;
            if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] == 0) {
                $upload = uploadProfilePhoto($_FILES['profile_photo'], $employee_id);
                if ($upload['success']) {
                    $profilePhoto = $upload['filename'];
                } else {
                    $errors[] = $upload['message'];
                }
            }
            
            if (empty($errors)) {
                // Hash password
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                
                // If admin role, create admin_users record first
                if ($user_role === 'admin') {
                    $adminStmt = $conn->prepare("INSERT INTO admin_users 
                        (username, password, full_name, email, role, department_id, permissions) 
                        VALUES (:username, :password, :full_name, :email, 'admin', :department_id, :permissions)");
                    $adminStmt->execute([
                        ':username' => $username,
                        ':password' => $hashedPassword,
                        ':full_name' => $name,
                        ':email' => $email,
                        ':department_id' => $department_id,
                        ':permissions' => $admin_permissions
                    ]);
                }
                
                // Create employee record
                $stmt = $conn->prepare("INSERT INTO employees 
                    (employee_id, name, first_name, last_name, email, username, password, can_login, user_role, phone, department_id, position, address, profile_photo) 
                    VALUES (:employee_id, :name, :first_name, :last_name, :email, :username, :password, 1, :user_role, :phone, :department_id, :position, :address, :profile_photo)");
                
                $stmt->execute([
                    ':employee_id' => $employee_id,
                    ':name' => $name,
                    ':first_name' => $first_name,
                    ':last_name' => $last_name,
                    ':email' => $email,
                    ':username' => $username,
                    ':password' => $hashedPassword,
                    ':user_role' => $user_role,
                    ':phone' => $phone,
                    ':department_id' => $department_id,
                    ':position' => $position,
                    ':address' => $address,
                    ':profile_photo' => $profilePhoto
                ]);
                
                if ($user_role === 'admin') {
                    setFlashMessage('success', 'Admin user added successfully! Username: ' . $username . ' - User can now login with ' . ($admin_permissions ? 'limited' : 'full') . ' access.');
                } else {
                    setFlashMessage('success', 'Employee added successfully! Username: ' . $username . ' - Employee can now login to the system.');
                }
                
                header('Location: enroll_biometric.php?id=' . $conn->lastInsertId());
                exit();
            }
        } catch (PDOException $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Employee</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .password-strength {
            height: 5px;
            border-radius: 3px;
            transition: all 0.3s;
        }
        .strength-weak { background: #dc3545; width: 33%; }
        .strength-medium { background: #ffc107; width: 66%; }
        .strength-strong { background: #28a745; width: 100%; }
        #adminPermissionsSection {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            border: 2px dashed #667eea;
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
                    <h1 class="h2"><i class="fas fa-user-plus"></i> Add New Employee</h1>
                    <a href="employees.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Employees
                    </a>
                </div>

                <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <h5>Please fix the following errors:</h5>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                        <li><?php echo $error; ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-md-8">
                        <div class="card">
                            <div class="card-header bg-primary text-white">
                                <h5><i class="fas fa-id-card"></i> Employee Information</h5>
                            </div>
                            <div class="card-body">
                                <form method="POST" enctype="multipart/form-data" id="employeeForm">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="first_name">First Name <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="first_name" name="first_name" 
                                                       value="<?php echo $_POST['first_name'] ?? ''; ?>" required>
                                            </div>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="last_name">Last Name <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="last_name" name="last_name" 
                                                       value="<?php echo $_POST['last_name'] ?? ''; ?>" required>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="email">Email Address <span class="text-danger">*</span></label>
                                                <input type="email" class="form-control" id="email" name="email" 
                                                       value="<?php echo $_POST['email'] ?? ''; ?>" required>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="phone">Phone Number <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="phone" name="phone" 
                                                       value="<?php echo $_POST['phone'] ?? ''; ?>" required>
                                            </div>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="department_id">Department <span class="text-danger">*</span></label>
                                                <select class="form-control" id="department_id" name="department_id" required>
                                                    <option value="">Select Department</option>
                                                    <?php foreach ($departments as $dept): ?>
                                                    <option value="<?php echo $dept['id']; ?>" 
                                                        <?php echo (isset($_POST['department_id']) && $_POST['department_id'] == $dept['id']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($dept['department_name']); ?> (<?php echo $dept['department_code']; ?>)
                                                    </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <small class="text-muted">Assign employee to a department</small>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="position">Job Position</label>
                                                <input type="text" class="form-control" id="position" name="position" 
                                                       value="<?php echo $_POST['position'] ?? ''; ?>"
                                                       placeholder="e.g., Software Developer, HR Manager">
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-12">
                                            <div class="form-group">
                                                <label for="address">Address <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="address" name="address" 
                                                       value="<?php echo $_POST['address'] ?? ''; ?>" 
                                                       placeholder="Complete residential address" required>
                                                <small class="text-muted">Enter complete residential address</small>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="user_role">System Role <span class="text-danger">*</span></label>
                                                <select class="form-control" id="user_role" name="user_role" required>
                                                    <option value="">Select Role</option>
                                                    <option value="employee" <?php echo (isset($_POST['user_role']) && $_POST['user_role'] == 'employee') ? 'selected' : ''; ?>>
                                                        Employee
                                                    </option>
                                                    <option value="admin" <?php echo (isset($_POST['user_role']) && $_POST['user_role'] == 'admin') ? 'selected' : ''; ?>>
                                                        Admin
                                                    </option>
                                                </select>
                                                <small class="text-muted">Select Admin for HR/Department Admin access</small>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <!-- Admin Permissions Section -->
                                    <div id="adminPermissionsSection" style="display: none;">
                                        <h6 class="text-primary mb-3"><i class="fas fa-shield-alt"></i> Admin Access Permissions</h6>
                                        <p class="text-muted small mb-3">
                                            <strong>Instructions:</strong> Check the modules this admin can access. 
                                            <strong class="text-danger">If NO boxes are checked, admin will have FULL access to everything.</strong>
                                            Only check boxes if you want to LIMIT access to specific modules.
                                        </p>
                                        
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_dashboard" name="admin_permissions[]" value="dashboard">
                                                    <label class="form-check-label" for="perm_dashboard">
                                                        <i class="fas fa-tachometer-alt text-primary"></i> Dashboard
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_departments" name="admin_permissions[]" value="manage_departments">
                                                    <label class="form-check-label" for="perm_departments">
                                                        <i class="fas fa-building text-info"></i> Manage Departments
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_employees" name="admin_permissions[]" value="add_employee">
                                                    <label class="form-check-label" for="perm_employees">
                                                        <i class="fas fa-user-plus text-success"></i> Add Employee
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_view_employees" name="admin_permissions[]" value="view_employees">
                                                    <label class="form-check-label" for="perm_view_employees">
                                                        <i class="fas fa-users text-primary"></i> View Employees
                                                    </label>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_attendance" name="admin_permissions[]" value="attendance">
                                                    <label class="form-check-label" for="perm_attendance">
                                                        <i class="fas fa-calendar-check text-warning"></i> Attendance
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_reports" name="admin_permissions[]" value="reports">
                                                    <label class="form-check-label" for="perm_reports">
                                                        <i class="fas fa-chart-bar text-danger"></i> Reports
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_devices" name="admin_permissions[]" value="device_settings">
                                                    <label class="form-check-label" for="perm_devices">
                                                        <i class="fas fa-server text-secondary"></i> Device Settings
                                                    </label>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input type="checkbox" class="form-check-input admin-perm-checkbox" id="perm_roles" name="admin_permissions[]" value="roles">
                                                    <label class="form-check-label" for="perm_roles">
                                                        <i class="fas fa-user-tag text-info"></i> Roles Management
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div class="alert alert-warning mt-3 mb-0">
                                            <i class="fas fa-exclamation-triangle"></i> <strong>Important:</strong> 
                                            Leave all checkboxes unchecked for full admin access. Check specific boxes only to restrict access to those modules.
                                        </div>
                                    </div>
                                    
                                    <hr>
                                    <h6 class="text-primary"><i class="fas fa-lock"></i> Login Credentials</h6>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="username">Username <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="username" name="username" 
                                                       value="<?php echo $_POST['username'] ?? ''; ?>" required>
                                                <small class="text-muted">Unique username for login</small>
                                            </div>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="password">Password <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="password" class="form-control" id="password" name="password" 
                                                           required minlength="6">
                                                    <div class="input-group-append">
                                                        <button class="btn btn-outline-secondary" type="button" id="togglePassword">
                                                            <i class="fas fa-eye"></i>
                                                        </button>
                                                    </div>
                                                </div>
                                                <div class="password-strength mt-2" id="passwordStrength"></div>
                                                <small class="text-muted">Minimum 6 characters</small>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label for="profile_photo">Profile Photo</label>
                                                <input type="file" class="form-control-file" id="profile_photo" 
                                                       name="profile_photo" accept="image/*">
                                                <small class="form-text text-muted">Max 2MB. Formats: JPG, PNG, GIF</small>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="form-group mt-4">
                                        <button type="submit" class="btn btn-primary btn-lg">
                                            <i class="fas fa-save"></i> Save & Enroll Biometric
                                        </button>
                                        <a href="employees.php" class="btn btn-secondary btn-lg">
                                            <i class="fas fa-times"></i> Cancel
                                        </a>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h5><i class="fas fa-info-circle"></i> Instructions</h5>
                                <ol class="pl-3">
                                    <li>Fill in all required employee information</li>
                                    <li>Select department from dropdown</li>
                                    <li>Choose system role:
                                        <ul>
                                            <li><strong>Employee</strong> - Regular user with limited access</li>
                                            <li><strong>Admin</strong> - HR/Department admin with configurable access</li>
                                        </ul>
                                    </li>
                                    <li>If Admin role selected:
                                        <ul>
                                            <li>Permission checkboxes will appear</li>
                                            <li>Check specific modules to limit access</li>
                                            <li>Leave all unchecked for full access</li>
                                        </ul>
                                    </li>
                                    <li>Create username and password</li>
                                    <li>Upload profile photo (optional)</li>
                                    <li>Click "Save & Enroll Biometric"</li>
                                    <li>Enroll fingerprint on ZKTeco device</li>
                                </ol>
                                
                                <div class="alert alert-info mt-3">
                                    <strong>Note:</strong> Employee ID will be auto-generated upon saving.
                                </div>
                                
                                <div class="alert alert-success mt-3">
                                    <strong>Admin Access:</strong> When creating an admin, you can control which dashboard sections they see by checking specific permissions.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            // Show/hide admin permissions section based on role selection
            $('#user_role').on('change', function() {
                if ($(this).val() === 'admin') {
                    $('#adminPermissionsSection').slideDown();
                } else {
                    $('#adminPermissionsSection').slideUp();
                    // Uncheck all permissions when switching away from admin
                    $('.admin-perm-checkbox').prop('checked', false);
                }
            });
            
            // Trigger on page load if admin is already selected
            if ($('#user_role').val() === 'admin') {
                $('#adminPermissionsSection').show();
            }
        });
        
        // Toggle password visibility
        $('#togglePassword').click(function() {
            const passwordField = $('#password');
            const icon = $(this).find('i');
            
            if (passwordField.attr('type') === 'password') {
                passwordField.attr('type', 'text');
                icon.removeClass('fa-eye').addClass('fa-eye-slash');
            } else {
                passwordField.attr('type', 'password');
                icon.removeClass('fa-eye-slash').addClass('fa-eye');
            }
        });
        
        // Password strength indicator
        $('#password').on('input', function() {
            const password = $(this).val();
            const strengthBar = $('#passwordStrength');
            
            if (password.length === 0) {
                strengthBar.removeClass().addClass('password-strength');
                return;
            }
            
            let strength = 0;
            if (password.length >= 6) strength++;
            if (password.length >= 10) strength++;
            if (/[a-z]/.test(password) && /[A-Z]/.test(password)) strength++;
            if (/\d/.test(password)) strength++;
            if (/[@$!%*?&#]/.test(password)) strength++;
            
            strengthBar.removeClass();
            strengthBar.addClass('password-strength');
            
            if (strength <= 2) {
                strengthBar.addClass('strength-weak');
            } else if (strength <= 4) {
                strengthBar.addClass('strength-medium');
            } else {
                strengthBar.addClass('strength-strong');
            }
        });
        
        // Auto-generate username from name
        $('#name').on('blur', function() {
            const name = $(this).val().toLowerCase().trim();
            const usernameField = $('#username');
            
            if (name && !usernameField.val()) {
                const username = name.replace(/\s+/g, '.');
                usernameField.val(username);
            }
        });
    </script>
</body>
</html>
