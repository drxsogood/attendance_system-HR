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
$employeeId = $user['id'];

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile'])) {
    $first_name = sanitize($_POST['first_name']);
    $last_name = sanitize($_POST['last_name']);
    $phone = sanitize($_POST['phone']);
    $address = sanitize($_POST['address']);
    
    $errors = [];
    
    if (empty($first_name)) $errors[] = "First name is required";
    if (empty($last_name)) $errors[] = "Last name is required";
    if (empty($phone)) $errors[] = "Phone number is required";
    if (empty($address)) $errors[] = "Address is required";
    
    if (empty($errors)) {
        try {
            $full_name = $first_name . ' ' . $last_name;
            $stmt = $conn->prepare("UPDATE employees 
                SET first_name = :first_name, last_name = :last_name, name = :name, phone = :phone, address = :address 
                WHERE id = :id");
            
            $stmt->execute([
                ':first_name' => $first_name,
                ':last_name' => $last_name,
                ':name' => $full_name,
                ':phone' => $phone,
                ':address' => $address,
                ':id' => $employeeId
            ]);
            
            setFlashMessage('success', 'Profile updated successfully!');
            header('Location: employee_profile.php');
            exit();
        } catch (PDOException $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['change_password'])) {
    $current_password = $_POST['current_password'];
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];
    
    $errors = [];
    
    if (empty($current_password)) $errors[] = "Current password is required";
    if (empty($new_password)) $errors[] = "New password is required";
    if (strlen($new_password) < 6) $errors[] = "New password must be at least 6 characters";
    if ($new_password !== $confirm_password) $errors[] = "New passwords do not match";
    
    if (empty($errors)) {
        // Verify current password
        $stmt = $conn->prepare("SELECT password FROM employees WHERE id = :id");
        $stmt->execute([':id' => $employeeId]);
        $employee = $stmt->fetch();
        
        if (password_verify($current_password, $employee['password'])) {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $updateStmt = $conn->prepare("UPDATE employees SET password = :password WHERE id = :id");
            $updateStmt->execute([':password' => $hashed_password, ':id' => $employeeId]);
            
            setFlashMessage('success', 'Password changed successfully!');
            header('Location: employee_profile.php');
            exit();
        } else {
            $errors[] = "Current password is incorrect";
        }
    }
}

// Get employee details with department info
$stmt = $conn->prepare("SELECT e.*, d.department_name 
    FROM employees e 
    LEFT JOIN departments d ON e.department_id = d.id 
    WHERE e.id = :id");
$stmt->execute([':id' => $employeeId]);
$employee = $stmt->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f4f6f9;
        }
        .profile-card {
            border-radius: 15px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        .profile-photo {
            width: 150px;
            height: 150px;
            border-radius: 50%;
            object-fit: cover;
            border: 5px solid #fff;
            box-shadow: 0 3px 10px rgba(0,0,0,0.2);
        }
    </style>
</head>
<body>
    <!-- Navigation -->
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
                        <i class="fas fa-file-alt"></i> My Requests
                    </a>
                </li>
                <li class="nav-item active">
                    <a class="nav-link" href="employee_profile.php">
                        <i class="fas fa-user"></i> My Profile
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="logout.php">
                        <i class="fas fa-sign-out-alt"></i> Logout
                    </a>
                </li>
            </ul>
        </div>
    </nav>

    <div class="container mt-5">
        <h2 class="mb-4"><i class="fas fa-user-circle"></i> My Profile</h2>

        <?php if (isset($errors) && !empty($errors)): ?>
        <div class="alert alert-danger">
            <h5>Errors:</h5>
            <ul>
                <?php foreach ($errors as $error): ?>
                <li><?php echo $error; ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['flash_message'])): ?>
        <div class="alert alert-<?php echo $_SESSION['flash_type']; ?> alert-dismissible fade show">
            <?php 
            echo $_SESSION['flash_message']; 
            unset($_SESSION['flash_message']);
            unset($_SESSION['flash_type']);
            ?>
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
        <?php endif; ?>

        <div class="row">
            <!-- Profile Info Card -->
            <div class="col-md-4">
                <div class="card profile-card">
                    <div class="card-body text-center">
                        <?php if ($employee['profile_photo']): ?>
                        <img src="uploads/profiles/<?php echo htmlspecialchars($employee['profile_photo']); ?>" 
                             class="profile-photo mb-3" alt="Profile Photo">
                        <?php else: ?>
                        <div class="profile-photo mb-3 bg-secondary d-flex align-items-center justify-content-center text-white">
                            <i class="fas fa-user fa-4x"></i>
                        </div>
                        <?php endif; ?>
                        
                        <h4><?php echo htmlspecialchars($employee['name']); ?></h4>
                        <p class="text-muted"><?php echo htmlspecialchars($employee['position'] ?? 'Employee'); ?></p>
                        <p class="text-muted">
                            <i class="fas fa-building"></i> 
                            <?php echo htmlspecialchars($employee['department_name'] ?? 'No Department'); ?>
                        </p>
                        
                        <hr>
                        
                        <div class="text-left">
                            <p><strong>Employee ID:</strong><br><?php echo htmlspecialchars($employee['employee_id']); ?></p>
                            <p><strong>Email:</strong><br><?php echo htmlspecialchars($employee['email']); ?></p>
                            <p><strong>Phone:</strong><br><?php echo htmlspecialchars($employee['phone']); ?></p>
                            <p><strong>Address:</strong><br><?php echo htmlspecialchars($employee['address'] ?? 'Not provided'); ?></p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Edit Profile Form -->
            <div class="col-md-8">
                <div class="card profile-card mb-4">
                    <div class="card-header bg-primary text-white">
                        <h5><i class="fas fa-edit"></i> Edit Profile Information</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>First Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="first_name" 
                                               value="<?php echo htmlspecialchars($employee['first_name'] ?? explode(' ', $employee['name'])[0]); ?>" required>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Last Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="last_name" 
                                               value="<?php echo htmlspecialchars($employee['last_name'] ?? (explode(' ', $employee['name'])[1] ?? '')); ?>" required>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label>Phone Number <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="phone" 
                                       value="<?php echo htmlspecialchars($employee['phone']); ?>" required>
                            </div>
                            
                            <div class="form-group">
                                <label>Address <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="address" 
                                       value="<?php echo htmlspecialchars($employee['address'] ?? ''); ?>" 
                                       placeholder="Complete residential address" required>
                            </div>
                            
                            <button type="submit" name="update_profile" class="btn btn-primary">
                                <i class="fas fa-save"></i> Update Profile
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Change Password Card -->
                <div class="card profile-card">
                    <div class="card-header bg-warning text-white">
                        <h5><i class="fas fa-lock"></i> Change Password</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <div class="form-group">
                                <label>Current Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" name="current_password" required>
                            </div>
                            
                            <div class="form-group">
                                <label>New Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" name="new_password" required>
                                <small class="text-muted">Minimum 6 characters</small>
                            </div>
                            
                            <div class="form-group">
                                <label>Confirm New Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" name="confirm_password" required>
                            </div>
                            
                            <button type="submit" name="change_password" class="btn btn-warning">
                                <i class="fas fa-key"></i> Change Password
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
