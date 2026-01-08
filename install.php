<?php
/**
 * Installation Script for Attendance System
 * This script will create all necessary database tables and insert default data
 */

// Prevent running if already installed
if (file_exists('config/.installed')) {
    die('
    <!DOCTYPE html>
    <html>
    <head>
        <title>Already Installed</title>
        <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    </head>
    <body class="bg-light">
        <div class="container mt-5">
            <div class="alert alert-warning">
                <h4>System Already Installed</h4>
                <p>The attendance system has already been installed. If you need to reinstall, please delete the file: <code>config/.installed</code></p>
                <a href="login.php" class="btn btn-primary">Go to Login</a>
            </div>
        </div>
    </body>
    </html>
    ');
}

$errors = [];
$success_messages = [];

/**
 * Execute an SQL file statement-by-statement.
 * - Skips comments.
 * - Skips stored procedure blocks (DELIMITER) to avoid multi-statement parsing issues in PDO.
 * - Ignores common "already exists"/duplicate errors so the installer is re-runnable.
 */
function execSqlFile(PDO $conn, string $path, array &$success_messages, array &$errors): void {
    if (!file_exists($path)) {
        $errors[] = "Missing SQL file: $path";
        return;
    }

    $sql = file_get_contents($path);
    if ($sql === false) {
        $errors[] = "Unable to read SQL file: $path";
        return;
    }

    // Normalize newlines and strip BOM
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);

    // Drop/skip stored-procedure blocks (DELIMITER ...)
    $lines = explode("\n", $sql);
    $filtered = [];
    $inDelimiterBlock = false;
    foreach ($lines as $line) {
        $trim = trim($line);
        if (stripos($trim, 'DELIMITER ') === 0) {
            $inDelimiterBlock = (trim($trim) !== 'DELIMITER ;');
            continue;
        }
        if ($inDelimiterBlock) {
            continue;
        }
        $filtered[] = $line;
    }
    $sql = implode("\n", $filtered);

    // Remove /* */ comments
    $sql = preg_replace('!/\*.*?\*/!s', '', $sql);

    // Remove -- and # line comments
    $sql = preg_replace('/^\s*(--|#).*$/m', '', $sql);

    // Split into statements on semicolon.
    // This is safe here because we intentionally removed DELIMITER/procedure blocks.
    $statements = array_filter(array_map('trim', explode(';', $sql)));

    foreach ($statements as $stmt) {
        if ($stmt === '') continue;
        try {
            $conn->exec($stmt);
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            // Ignore common idempotency errors
            $ignore = [
                'Duplicate column name',
                'Duplicate key name',
                'already exists',
                'exists',
                'Cannot add foreign key constraint', // can happen if base tables already present
                'View',
            ];
            $shouldIgnore = false;
            foreach ($ignore as $needle) {
                if (stripos($msg, $needle) !== false) {
                    $shouldIgnore = true;
                    break;
                }
            }
            if (!$shouldIgnore) {
                $errors[] = "SQL error in $path: $msg";
            }
        }
    }

    $success_messages[] = "Applied migrations from: " . basename($path);
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        // Get database credentials from form
        $db_host = $_POST['db_host'] ?? 'localhost';
        $db_name = $_POST['db_name'] ?? 'attendance_system';
        $db_user = $_POST['db_user'] ?? 'root';
        $db_pass = $_POST['db_pass'] ?? '';
        
        // Connect to MySQL server (without database)
        $conn = new PDO("mysql:host=$db_host", $db_user, $db_pass);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Create database
        $conn->exec("CREATE DATABASE IF NOT EXISTS `$db_name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $success_messages[] = "Database '$db_name' created successfully";
        
        // Connect to the database
        $conn = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Create tables
        $sql_statements = [
            // Departments Table (MUST BE FIRST - referenced by employees)
            "CREATE TABLE IF NOT EXISTS departments (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                department_name VARCHAR(100) NOT NULL,
                department_code VARCHAR(20) UNIQUE NOT NULL,
                department_type VARCHAR(100) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                status ENUM('active', 'inactive') DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Roles Table (for employee roles/positions)
            "CREATE TABLE IF NOT EXISTS roles (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                role_name VARCHAR(100) NOT NULL,
                role_code VARCHAR(20) UNIQUE NOT NULL,
                description TEXT DEFAULT NULL,
                status ENUM('active', 'inactive') DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Employees Table (updated with department_id and role_id)
            "CREATE TABLE IF NOT EXISTS employees (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                employee_id VARCHAR(50) UNIQUE NOT NULL,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(100) UNIQUE NOT NULL,
                username VARCHAR(50) UNIQUE DEFAULT NULL,
                password VARCHAR(255) DEFAULT NULL,
                can_login TINYINT(1) DEFAULT 0,
                user_role ENUM('admin', 'employee') DEFAULT 'employee',
                phone VARCHAR(20) NOT NULL,
                biometric_id VARCHAR(50) DEFAULT NULL,
                biometric_enrolled TINYINT(1) DEFAULT 0,
                department_id INT(11) DEFAULT NULL,
                role_id INT(11) DEFAULT NULL,
                position VARCHAR(100) DEFAULT NULL,
                address TEXT DEFAULT NULL,
                profile_photo VARCHAR(255) DEFAULT NULL,
                status ENUM('active', 'inactive') DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_employee_id (employee_id),
                INDEX idx_biometric_id (biometric_id),
                INDEX idx_department (department_id),
                INDEX idx_role (role_id),
                INDEX idx_status (status),
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Attendance Logs Table
            "CREATE TABLE IF NOT EXISTS attendance_logs (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                employee_id VARCHAR(50) NOT NULL,
                biometric_id VARCHAR(50) NOT NULL,
                check_in DATETIME DEFAULT NULL,
                check_out DATETIME DEFAULT NULL,
                attendance_date DATE NOT NULL,
                work_hours DECIMAL(5,2) DEFAULT 0.00,
                status ENUM('present', 'late', 'absent', 'half_day') DEFAULT 'present',
                device_id VARCHAR(50) DEFAULT NULL,
                remarks TEXT DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_employee_date (employee_id, attendance_date),
                INDEX idx_date (attendance_date),
                INDEX idx_biometric (biometric_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Device Configuration Table (ZKTeco K30 via Ethernet/TCP-IP/UDP)
            // Note: ZKTeco devices typically communicate over UDP on port 4370.
            "CREATE TABLE IF NOT EXISTS device_config (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                device_name VARCHAR(100) NOT NULL,
                device_location VARCHAR(200) DEFAULT NULL,
                device_model VARCHAR(100) DEFAULT NULL,
                device_serial_number VARCHAR(100) DEFAULT NULL,
                device_ip VARCHAR(50) NOT NULL,
                device_port INT(11) DEFAULT 4370,
                connection_type ENUM('tcp','udp','wifi') DEFAULT 'udp',
                connection_mode ENUM('lan','wan') DEFAULT 'lan',
                device_password VARCHAR(100) DEFAULT NULL,
                connection_status ENUM('connected','disconnected','unknown') DEFAULT 'unknown',
                last_connection_test DATETIME DEFAULT NULL,
                auto_sync_enabled TINYINT(1) DEFAULT 0,
                polling_interval INT DEFAULT 300,
                connection_timeout INT DEFAULT 5,
                last_poll_time DATETIME DEFAULT NULL,
                supports_remote_enrollment TINYINT(1) DEFAULT 1,
                is_active TINYINT(1) DEFAULT 1,
                last_sync DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_active (is_active),
                INDEX idx_ip_port (device_ip, device_port),
                INDEX idx_conn_status (connection_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Sync Logs Table
            "CREATE TABLE IF NOT EXISTS sync_logs (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                sync_time DATETIME NOT NULL,
                records_synced INT(11) DEFAULT 0,
                status ENUM('success', 'failed', 'partial') DEFAULT 'success',
                error_message TEXT DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Admin Users Table (updated with department_id and permissions column)
            "CREATE TABLE IF NOT EXISTS admin_users (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(50) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                full_name VARCHAR(100) NOT NULL,
                email VARCHAR(100) UNIQUE NOT NULL,
                role ENUM('super_admin', 'admin', 'manager', 'viewer') DEFAULT 'viewer',
                permissions TEXT NULL DEFAULT NULL,
                department_id INT(11) DEFAULT NULL,
                status TINYINT(1) DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_department (department_id),
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Requests table for Travel Orders and Leave Requests
            "CREATE TABLE IF NOT EXISTS requests (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                request_number VARCHAR(50) UNIQUE NOT NULL,
                employee_id INT(11) NOT NULL,
                request_type ENUM('travel_order', 'leave_request', 'other') NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT DEFAULT NULL,
                start_date DATE DEFAULT NULL,
                end_date DATE DEFAULT NULL,
                destination VARCHAR(255) DEFAULT NULL,
                purpose TEXT DEFAULT NULL,
                supporting_document VARCHAR(255) DEFAULT NULL,
                status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
                submitted_date DATETIME DEFAULT CURRENT_TIMESTAMP,
                reviewed_by INT(11) DEFAULT NULL,
                reviewed_date DATETIME DEFAULT NULL,
                reviewer_comments TEXT DEFAULT NULL,
                e_signature VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                INDEX idx_employee_id (employee_id),
                INDEX idx_status (status),
                INDEX idx_request_type (request_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Notifications table
            "CREATE TABLE IF NOT EXISTS notifications (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                user_id INT(11) NOT NULL,
                user_type ENUM('admin', 'employee') NOT NULL,
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                notification_type ENUM('request_submitted', 'request_approved', 'request_rejected', 'general') DEFAULT 'general',
                related_request_id INT(11) DEFAULT NULL,
                is_read TINYINT(1) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_user_type (user_type),
                INDEX idx_is_read (is_read),
                FOREIGN KEY (related_request_id) REFERENCES requests(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // Document templates table (for Forms tab in Admin)
            "CREATE TABLE IF NOT EXISTS document_templates (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                template_name VARCHAR(255) NOT NULL,
                template_type ENUM('word', 'excel', 'pdf', 'other') NOT NULL,
                description TEXT DEFAULT NULL,
                file_name VARCHAR(255) NOT NULL,
                file_path VARCHAR(500) NOT NULL,
                file_size INT(11) DEFAULT NULL,
                uploaded_by INT(11) DEFAULT NULL,
                is_active TINYINT(1) DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_template_type (template_type),
                INDEX idx_is_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            // E-signatures table
            "CREATE TABLE IF NOT EXISTS e_signatures (
                id INT(11) AUTO_INCREMENT PRIMARY KEY,
                user_id INT(11) NOT NULL,
                user_type ENUM('admin', 'employee') NOT NULL,
                signature_data TEXT NOT NULL,
                signature_image VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                UNIQUE KEY unique_user_signature (user_id, user_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
        
        foreach ($sql_statements as $sql) {
            $conn->exec($sql);
        }
        $success_messages[] = "All database tables created successfully";

        // =========================================================
        // Apply bundled migrations (device connectivity + biometrics)
        // =========================================================
        $migrationFiles = [
            __DIR__ . '/database_updates_v1.2.sql',
            __DIR__ . '/database_fix.sql',
            __DIR__ . '/database_fix_connection_type.sql',
            __DIR__ . '/database_updates_v1.3_zktech_enhancement.sql',
            __DIR__ . '/database_updates_v2.sql',
            __DIR__ . '/database_schema_complete.sql'
        ];
        foreach ($migrationFiles as $file) {
            execSqlFile($conn, $file, $success_messages, $errors);
        }
        
        // Insert default departments
        $defaultDepartments = [
            ['name' => 'Information Technology', 'code' => 'IT', 'type' => 'Technical', 'desc' => 'IT and software development department'],
            ['name' => 'Human Resources', 'code' => 'HR', 'type' => 'Administrative', 'desc' => 'Human resources and personnel management'],
            ['name' => 'Finance', 'code' => 'FIN', 'type' => 'Business', 'desc' => 'Finance and accounting department'],
            ['name' => 'Operations', 'code' => 'OPS', 'type' => 'Operations', 'desc' => 'Operations and logistics department']
        ];
        
        $deptStmt = $conn->prepare("INSERT INTO departments (department_name, department_code, department_type, description) 
                                    VALUES (:name, :code, :type, :desc)");
        foreach ($defaultDepartments as $dept) {
            $deptStmt->execute([
                ':name' => $dept['name'],
                ':code' => $dept['code'],
                ':type' => $dept['type'],
                ':desc' => $dept['desc']
            ]);
        }
        $success_messages[] = "Default departments created";
        
        // Insert default roles
        $defaultRoles = [
            ['name' => 'Manager', 'code' => 'MGR', 'desc' => 'Department or team manager'],
            ['name' => 'Supervisor', 'code' => 'SUP', 'desc' => 'Team supervisor'],
            ['name' => 'Senior Staff', 'code' => 'SR', 'desc' => 'Senior level staff'],
            ['name' => 'Staff', 'code' => 'STF', 'desc' => 'Regular staff member'],
            ['name' => 'Junior Staff', 'code' => 'JR', 'desc' => 'Junior level staff']
        ];
        
        $roleStmt = $conn->prepare("INSERT INTO roles (role_name, role_code, description) 
                                    VALUES (:name, :code, :desc)");
        foreach ($defaultRoles as $role) {
            $roleStmt->execute([
                ':name' => $role['name'],
                ':code' => $role['code'],
                ':desc' => $role['desc']
            ]);
        }
        $success_messages[] = "Default roles created";
        
        // Insert default admin user (password: admin123)
        $hashed_password = password_hash('admin123', PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT IGNORE INTO admin_users (username, password, full_name, email, role, permissions) 
                               VALUES (:username, :password, :full_name, :email, :role, :permissions)");
        $stmt->execute([
            ':username' => 'admin',
            ':password' => $hashed_password,
            ':full_name' => 'System Administrator',
            ':email' => 'admin@company.com',
            ':role' => 'super_admin',
            ':permissions' => json_encode(['all_permissions' => true]) // Default full permissions for super admin
        ]);
        
        if ($stmt->rowCount() > 0) {
            $success_messages[] = "Default admin user created (username: admin, password: admin123)";
        } else {
            $success_messages[] = "Admin user already exists";
        }
        
        // Insert sample device configuration (ZKTeco K30 over Ethernet/LAN)
        $stmt = $conn->prepare("INSERT IGNORE INTO device_config (device_name, device_location, device_model, device_ip, device_port, connection_type, connection_mode, connection_timeout, is_active) 
                               VALUES (:device_name, :device_location, :device_model, :device_ip, :device_port, :connection_type, :connection_mode, :connection_timeout, :is_active)");
        $stmt->execute([
            ':device_name' => 'ZKTeco K30 - Main Entrance',
            ':device_location' => 'Main Entrance',
            ':device_model' => 'K30',
            ':device_ip' => '192.168.1.201',
            ':device_port' => 4370,
            ':connection_type' => 'udp',
            ':connection_mode' => 'lan',
            ':connection_timeout' => 5,
            ':is_active' => 1
        ]);
        $success_messages[] = "Sample device configuration added";
        
        // Insert sample notification for testing
        $stmt = $conn->prepare("INSERT IGNORE INTO notifications (user_id, user_type, title, message, notification_type) 
                               VALUES (:user_id, :user_type, :title, :message, :notification_type)");
        $stmt->execute([
            ':user_id' => 1,
            ':user_type' => 'admin',
            ':title' => 'System Update',
            ':message' => 'Document management system has been installed successfully',
            ':notification_type' => 'general'
        ]);
        $success_messages[] = "Sample notification added";
        
        // Update config/database.php with new credentials
        $config_content = "<?php
class Database {
    private \$host = '$db_host';
    private \$db_name = '$db_name';
    private \$username = '$db_user';
    private \$password = '$db_pass';
    private \$conn;

    public function connect() {
        \$this->conn = null;

        try {
            \$this->conn = new PDO(
                'mysql:host=' . \$this->host . ';dbname=' . \$this->db_name,
                \$this->username,
                \$this->password
            );
            \$this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            \$this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            \$this->conn->exec(\"SET NAMES utf8mb4\");
        } catch(PDOException \$e) {
            echo 'Connection Error: ' . \$e->getMessage();
        }

        return \$this->conn;
    }
}
?>";
        
        file_put_contents('config/database.php', $config_content);
        $success_messages[] = "Database configuration file updated";
        
        // Create .installed file to prevent re-installation
        if (!is_dir('config')) {
            mkdir('config', 0755, true);
        }
        file_put_contents('config/.installed', date('Y-m-d H:i:s'));
        
        $success_messages[] = "Installation completed successfully!";
        $installation_complete = true;
        
    } catch (PDOException $e) {
        $errors[] = "Database Error: " . $e->getMessage();
    } catch (Exception $e) {
        $errors[] = "Error: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Install - Attendance System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 40px 0;
        }
        .install-container {
            background: white;
            border-radius: 10px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            padding: 40px;
            max-width: 700px;
            margin: 0 auto;
        }
        .logo {
            text-align: center;
            font-size: 48px;
            color: #667eea;
            margin-bottom: 20px;
        }
        .step-indicator {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 30px;
        }
    </style>
</head>
<body>
    <div class="install-container">
        <div class="logo">
            <i class="fas fa-clock"></i>
        </div>
        
        <h2 class="text-center mb-4">Attendance System Installation</h2>
        
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <h5><i class="fas fa-exclamation-triangle"></i> Installation Errors:</h5>
                <ul class="mb-0">
                    <?php foreach ($errors as $error): ?>
                        <li><?php echo htmlspecialchars($error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        
        <?php if (!empty($success_messages)): ?>
            <div class="alert alert-success">
                <h5><i class="fas fa-check-circle"></i> Installation Progress:</h5>
                <ul class="mb-0">
                    <?php foreach ($success_messages as $message): ?>
                        <li><?php echo htmlspecialchars($message); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        
        <?php if (isset($installation_complete) && $installation_complete): ?>
            <div class="alert alert-success">
                <h4><i class="fas fa-check-circle"></i> Installation Complete!</h4>
                <p>The attendance system has been successfully installed.</p>
                <hr>
                <p><strong>New Features Added:</strong></p>
                <ul>
                    <li>✓ Document Management System</li>
                    <li>✓ Request System (Travel Orders & Leave Requests)</li>
                    <li>✓ Notification System</li>
                    <li>✓ E-Signature Support</li>
                </ul>
                <p><strong>Default Login Credentials:</strong></p>
                <ul>
                    <li><strong>Username:</strong> admin</li>
                    <li><strong>Password:</strong> admin123</li>
                </ul>
                <p class="text-danger"><small><i class="fas fa-exclamation-triangle"></i> Please change the default password after logging in!</small></p>
                <p class="text-success"><small><i class="fas fa-check"></i> All database tables including requests, notifications, and document templates have been created.</small></p>
            </div>
            
            <div class="text-center">
                <a href="login.php" class="btn btn-primary btn-lg">
                    <i class="fas fa-sign-in-alt"></i> Go to Login
                </a>
            </div>
        <?php else: ?>
            <div class="step-indicator">
                <h5><i class="fas fa-info-circle"></i> Before You Begin:</h5>
                <ul class="mb-0">
                    <li>Make sure you have a MySQL database ready</li>
                    <li>Have your database credentials handy</li>
                    <li>Ensure PHP PDO extension is installed</li>
                    <li>Make sure the <code>config</code> directory is writable</li>
                </ul>
                <p class="mb-0 mt-2"><strong>New Features Included:</strong></p>
                <ul class="mb-0">
                    <li>Document Management System</li>
                    <li>Travel Order & Leave Request System</li>
                    <li>Notification System</li>
                    <li>E-Signature Support</li>
                </ul>
            </div>
            
            <form method="POST" action="">
                <div class="form-group">
                    <label for="db_host">Database Host</label>
                    <input type="text" class="form-control" id="db_host" name="db_host" value="localhost" required>
                    <small class="form-text text-muted">Usually 'localhost' or '127.0.0.1'</small>
                </div>
                
                <div class="form-group">
                    <label for="db_name">Database Name</label>
                    <input type="text" class="form-control" id="db_name" name="db_name" value="attendance_system" required>
                    <small class="form-text text-muted">Will be created if doesn't exist</small>
                </div>
                
                <div class="form-group">
                    <label for="db_user">Database Username</label>
                    <input type="text" class="form-control" id="db_user" name="db_user" value="root" required>
                </div>
                
                <div class="form-group">
                    <label for="db_pass">Database Password</label>
                    <input type="password" class="form-control" id="db_pass" name="db_pass">
                    <small class="form-text text-muted">Leave blank if no password</small>
                </div>
                
                <div class="form-group">
                    <div class="custom-control custom-checkbox">
                        <input type="checkbox" class="custom-control-input" id="agree" required>
                        <label class="custom-control-label" for="agree">
                            I understand that this will create/modify database tables
                        </label>
                    </div>
                </div>
                
                <button type="submit" class="btn btn-primary btn-lg btn-block">
                    <i class="fas fa-download"></i> Install Now
                </button>
            </form>
        <?php endif; ?>
    </div>
    
    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>