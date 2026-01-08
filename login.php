<?php
session_start();
require_once 'config/database.php';

// Clear all sessions for clean login
if (!isset($_POST['username'])) {
    $_SESSION = array();
}

// Redirect if already logged in
if (isset($_SESSION['user_id']) || isset($_SESSION['employee_id'])) {
    if (isset($_SESSION['employee_id'])) {
        header('Location: employee_dashboard.php');
    } else {
        header('Location: index.php');
    }
    exit();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $loginType = $_POST['login_type'] ?? 'admin';
    
    if (empty($username) || empty($password)) {
        $error = "Please enter username and password";
    } else {
        try {
            $db = new Database();
            $conn = $db->connect();
            
            if ($loginType === 'admin') {
                // Admin login
                $stmt = $conn->prepare("SELECT * FROM admin_users WHERE username = :username AND status = 1");
                $stmt->execute([':username' => $username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($user && password_verify($password, $user['password'])) {
                    // Clear all sessions first
                    $_SESSION = array();
                    
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['user_type'] = 'admin';
                    $_SESSION['admin_department_id'] = $user['department_id'];
                    $_SESSION['admin_permissions'] = $user['permissions'] ?? null;
                    
                    header('Location: index.php');
                    exit();
                } else {
                    $error = "Invalid username or password";
                }
            } else {
                // Employee login
                $stmt = $conn->prepare("SELECT * FROM employees WHERE username = :username AND status = 'active' AND can_login = 1");
                $stmt->execute([':username' => $username]);
                $employee = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($employee && password_verify($password, $employee['password'])) {
                    // Clear all sessions first
                    $_SESSION = array();
                    
                    $_SESSION['employee_id'] = $employee['id'];
                    $_SESSION['employee_name'] = $employee['name'];
                    $_SESSION['emp_id'] = $employee['employee_id'];
                    $_SESSION['department_id'] = $employee['department_id'];
                    $_SESSION['employee_email'] = $employee['email'];
                    $_SESSION['user_type'] = 'employee';
                    
                    // Update last login
                    $updateStmt = $conn->prepare("UPDATE employees SET last_login = NOW() WHERE id = :id");
                    $updateStmt->execute([':id' => $employee['id']]);
                    
                    header('Location: employee_dashboard.php');
                    exit();
                } else {
                    $error = "Invalid username or password";
                }
            }
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Attendance System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            padding: 20px;
        }
        
        .login-wrapper {
            width: 100%;
            max-width: 440px;
        }
        
        .login-container {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            overflow: hidden;
        }
        
        .login-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 30px 30px 25px;
            text-align: center;
        }
        
        .logo-container {
            margin-bottom: 15px;
        }
        
        .logo-container img {
            width: 100px;
            height: 100px;
            object-fit: contain;
            background: white;
            border-radius: 50%;
            padding: 8px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
        }
        
        .login-header h2 {
            font-size: 24px;
            font-weight: 600;
            margin-bottom: 5px;
            margin-top: 15px;
        }
        
        .login-header p {
            font-size: 14px;
            opacity: 0.9;
            margin: 0;
        }
        
        .login-body {
            padding: 30px;
        }
        
        .login-tabs {
            display: flex;
            margin-bottom: 30px;
            border-radius: 10px;
            background: #f8f9fa;
            padding: 5px;
        }
        
        .login-tab {
            flex: 1;
            padding: 12px 15px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            border-radius: 8px;
            font-weight: 600;
            font-size: 14px;
            color: #6c757d;
        }
        
        .login-tab i {
            margin-right: 5px;
        }
        
        .login-tab.active {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            font-size: 14px;
            font-weight: 600;
            color: #495057;
            margin-bottom: 8px;
            display: block;
        }
        
        .form-group label i {
            margin-right: 5px;
            color: #667eea;
        }
        
        .form-control {
            height: 48px;
            border-radius: 10px;
            border: 2px solid #e9ecef;
            padding: 12px 15px;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        
        .form-control:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
            outline: none;
        }
        
        .btn-login {
            width: 100%;
            height: 48px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 15px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            color: white;
            transition: all 0.3s ease;
            margin-top: 10px;
        }
        
        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.4);
        }
        
        .btn-login i {
            margin-right: 8px;
        }
        
        .alert {
            border-radius: 10px;
            margin-bottom: 20px;
            padding: 12px 15px;
            font-size: 14px;
        }
        
        .login-tab-content {
            display: none;
        }
        
        .login-tab-content.active {
            display: block;
            animation: fadeIn 0.3s ease;
        }
        
        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .login-hint {
            text-align: center;
            margin-top: 20px;
            padding-top: 20px;
            border-top: 1px solid #e9ecef;
        }
        
        .login-hint small {
            font-size: 12px;
            color: #6c757d;
            line-height: 1.6;
        }
        
        .login-footer {
            text-align: center;
            padding: 15px 30px;
            background: #f8f9fa;
            border-top: 1px solid #e9ecef;
        }
        
        .login-footer small {
            font-size: 12px;
            color: #6c757d;
        }
        
        .login-footer .author {
            margin-top: 5px;
            font-weight: 600;
            color: #667eea;
        }
        
        @media (max-width: 576px) {
            .login-header {
                padding: 25px 20px 20px;
            }
            
            .logo-container img {
                width: 80px;
                height: 80px;
            }
            
            .login-header h2 {
                font-size: 20px;
            }
            
            .login-body {
                padding: 20px;
            }
            
            .login-tab {
                padding: 10px 8px;
                font-size: 13px;
            }
        }
    </style>
</head>
<body>
    <div class="login-wrapper">
        <div class="login-container">
            <div class="login-header">
                <div class="logo-container">
                    <img src="assets/images/municipality_logo.png" alt="Municipality of Alegria Logo">
                </div>
                <h2>Municipality of Alegria</h2>
                <p>Attendance Management System</p>
            </div>
            
            <div class="login-body">
                <?php if (!empty($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-circle"></i> <?php echo $error; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>
                
                <div class="login-tabs">
                    <div class="login-tab active" data-tab="admin">
                        <i class="fas fa-user-shield"></i> Admin
                    </div>
                    <div class="login-tab" data-tab="employee">
                        <i class="fas fa-user"></i> Employee
                    </div>
                </div>
                
                <!-- Admin Login Form -->
                <div class="login-tab-content active" id="admin-login">
                    <form method="POST" action="">
                        <input type="hidden" name="login_type" value="admin">
                        
                        <div class="form-group">
                            <label for="admin_username">
                                <i class="fas fa-user"></i> Username
                            </label>
                            <input type="text" class="form-control" id="admin_username" name="username" 
                                   placeholder="Enter username" required autofocus>
                        </div>
                        
                        <div class="form-group">
                            <label for="admin_password">
                                <i class="fas fa-lock"></i> Password
                            </label>
                            <input type="password" class="form-control" id="admin_password" name="password" 
                                   placeholder="Enter password" required>
                        </div>
                        
                        <button type="submit" class="btn btn-primary btn-login">
                            <i class="fas fa-sign-in-alt"></i> Login as Admin
                        </button>
                        
                        <div class="login-hint">
                            <small>
                                <strong>Default:</strong> admin / admin123
                            </small>
                        </div>
                    </form>
                </div>
                
                <!-- Employee Login Form -->
                <div class="login-tab-content" id="employee-login">
                    <form method="POST" action="">
                        <input type="hidden" name="login_type" value="employee">
                        
                        <div class="form-group">
                            <label for="emp_username">
                                <i class="fas fa-id-badge"></i> Username
                            </label>
                            <input type="text" class="form-control" id="emp_username" name="username" 
                                   placeholder="Enter username" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="emp_password">
                                <i class="fas fa-lock"></i> Password
                            </label>
                            <input type="password" class="form-control" id="emp_password" name="password" 
                                   placeholder="Enter password" required>
                        </div>
                        
                        <button type="submit" class="btn btn-primary btn-login">
                            <i class="fas fa-sign-in-alt"></i> Login as Employee
                        </button>
                        
                        <div class="login-hint">
                            <small>
                                <strong>Sample:</strong> john.doe / emp123
                            </small>
                        </div>
                    </form>
                </div>
            </div>
            
            <div class="login-footer">
                <small>&copy; 2024 Municipality of Alegria</small>
                <div class="author">
                    <small>Made by Edriane Opalia</small>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            $('.login-tab').click(function() {
                const tab = $(this).data('tab');
                
                $('.login-tab').removeClass('active');
                $(this).addClass('active');
                
                $('.login-tab-content').removeClass('active');
                $('#' + tab + '-login').addClass('active');
                
                // Focus on first input
                $('#' + tab + '-login input[type="text"]').focus();
            });
        });
    </script>
</body>
</html>
