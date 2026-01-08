<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/zkteco_enhanced.php';

requireLogin();
requireAdmin();

$db = new Database();
$conn = $db->connect();

$employeeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Get employee details
$stmt = $conn->prepare("SELECT e.*, d.department_name 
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

// Check department access
if (!canViewEmployee($conn, $employeeId)) {
    setFlashMessage('danger', 'Access denied');
    header('Location: employees.php');
    exit();
}

// Get active device configuration
$deviceQuery = "SELECT * FROM device_config WHERE is_active = 1 LIMIT 1";
$deviceStmt = $conn->query($deviceQuery);
$device = $deviceStmt->fetch(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action == 'auto_enroll') {
        $biometric_id = sanitize($_POST['biometric_id']);
        
        if (empty($biometric_id)) {
            $error = "Biometric ID is required";
        } else {
            try {
                if ($device) {
                    // Connect to ZKTeco device
                    $zk = new ZKTeco($device['device_ip'], $device['device_port']);
                    
                    if ($zk->connect()) {
                        // Create user on device automatically
                        $success = $zk->setUser(
                            $biometric_id, 
                            $employee['name'], 
                            '', // password
                            0,  // privilege (normal user)
                            1   // enabled
                        );
                        
                        $zk->disconnect();
                        
                        if ($success) {
                            // Log enrollment
                            $logStmt = $conn->prepare("INSERT INTO enrollment_logs 
                                (employee_id, biometric_id, device_id, enrollment_status, enrolled_by, enrollment_date, notes)
                                VALUES (:emp_id, :bio_id, :dev_id, 'pending', :enrolled_by, NOW(), 
                                'User created on device automatically')");
                            $logStmt->execute([
                                ':emp_id' => $employee['employee_id'],
                                ':bio_id' => $biometric_id,
                                ':dev_id' => $device['id'],
                                ':enrolled_by' => $_SESSION['user_id']
                            ]);
                            
                            // Update employee record
                            $updateStmt = $conn->prepare("UPDATE employees 
                                SET biometric_id = :biometric_id, biometric_enrolled = 0
                                WHERE id = :id");
                            $updateStmt->execute([
                                ':biometric_id' => $biometric_id,
                                ':id' => $employeeId
                            ]);
                            
                            $success_message = "User created on device successfully! Please ask the employee to scan their fingerprint 3 times on the device now.";
                        } else {
                            $error = "Failed to create user on device. Please check device connection.";
                        }
                    } else {
                        $error = "Cannot connect to device. Please check device settings.";
                    }
                } else {
                    $error = "No active device configured.";
                }
            } catch (Exception $e) {
                $error = "Error: " . $e->getMessage();
            }
        }
    }
    
    if ($action == 'complete_enrollment') {
        $biometric_id = $employee['biometric_id'];
        
        try {
            // Mark as enrolled
            $updateStmt = $conn->prepare("UPDATE employees 
                SET biometric_enrolled = 1 
                WHERE id = :id");
            $updateStmt->execute([':id' => $employeeId]);
            
            // Update enrollment log
            $logUpdateStmt = $conn->prepare("UPDATE enrollment_logs 
                SET enrollment_status = 'completed', enrollment_date = NOW()
                WHERE employee_id = :emp_id AND biometric_id = :bio_id
                ORDER BY created_at DESC LIMIT 1");
            $logUpdateStmt->execute([
                ':emp_id' => $employee['employee_id'],
                ':bio_id' => $biometric_id
            ]);
            
            setFlashMessage('success', 'Biometric enrollment completed successfully!');
            header('Location: employees.php');
            exit();
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
    
    if ($action == 'verify_enrollment') {
        if ($device && $employee['biometric_id']) {
            try {
                $zk = new ZKTeco($device['device_ip'], $device['device_port']);
                
                if ($zk->connect()) {
                    $users = $zk->getUsers();
                    $zk->disconnect();
                    
                    $found = false;
                    foreach ($users as $user) {
                        if ($user['uid'] == $employee['biometric_id']) {
                            $found = true;
                            break;
                        }
                    }
                    
                    if ($found) {
                        $success_message = "✓ User verified on device! Fingerprint enrollment successful.";
                    } else {
                        $error = "User not found on device. Please try enrollment again.";
                    }
                } else {
                    $error = "Cannot connect to device.";
                }
            } catch (Exception $e) {
                $error = "Error: " . $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enhanced Biometric Enrollment</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .enrollment-steps {
            counter-reset: step-counter;
        }
        .step {
            display: flex;
            margin-bottom: 25px;
            position: relative;
        }
        .step:not(:last-child)::after {
            content: '';
            position: absolute;
            left: 20px;
            top: 50px;
            width: 2px;
            height: calc(100% - 30px);
            background: #ddd;
        }
        .step-number {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: #667eea;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            margin-right: 15px;
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }
        .step.completed .step-number {
            background: #28a745;
        }
        .step-content {
            flex: 1;
        }
        .device-status {
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        .device-status.connected {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }
        .device-status.disconnected {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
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
                    <h1 class="h2"><i class="fas fa-fingerprint"></i> Enhanced Biometric Enrollment</h1>
                    <a href="employees.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Employees
                    </a>
                </div>

                <?php if (isset($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <i class="fas fa-exclamation-triangle"></i> <?php echo $error; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <?php if (isset($success_message)): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <i class="fas fa-check-circle"></i> <?php echo $success_message; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-md-8">
                        <!-- Employee Details -->
                        <div class="card mb-4">
                            <div class="card-header bg-primary text-white">
                                <h5><i class="fas fa-user-check"></i> Employee Details</h5>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-3 text-center">
                                        <?php if ($employee['profile_photo']): ?>
                                            <img src="uploads/profiles/<?php echo $employee['profile_photo']; ?>" 
                                                 class="rounded-circle" 
                                                 width="120" height="120" 
                                                 alt="<?php echo $employee['name']; ?>">
                                        <?php else: ?>
                                            <div class="bg-secondary text-white rounded-circle d-inline-flex align-items-center justify-content-center"
                                                 style="width: 120px; height: 120px; font-size: 3rem;">
                                                <?php echo strtoupper(substr($employee['name'], 0, 1)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-md-9">
                                        <table class="table table-borderless mb-0">
                                            <tr>
                                                <th width="180">Employee ID:</th>
                                                <td><strong><?php echo $employee['employee_id']; ?></strong></td>
                                            </tr>
                                            <tr>
                                                <th>Name:</th>
                                                <td><?php echo htmlspecialchars($employee['name']); ?></td>
                                            </tr>
                                            <tr>
                                                <th>Email:</th>
                                                <td><?php echo htmlspecialchars($employee['email']); ?></td>
                                            </tr>
                                            <tr>
                                                <th>Department:</th>
                                                <td><?php echo htmlspecialchars($employee['department_name'] ?? 'N/A'); ?></td>
                                            </tr>
                                            <tr>
                                                <th>Current Bio ID:</th>
                                                <td>
                                                    <?php if ($employee['biometric_id']): ?>
                                                        <span class="badge badge-info"><?php echo $employee['biometric_id']; ?></span>
                                                        <?php if ($employee['biometric_enrolled']): ?>
                                                            <span class="badge badge-success ml-2">✓ Enrolled</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-warning ml-2">⚠ Pending Fingerprint</span>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        <span class="badge badge-secondary">Not Assigned</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Device Status -->
                        <?php if ($device): ?>
                        <div class="device-status connected">
                            <h6 class="mb-1"><i class="fas fa-plug"></i> Device Connected</h6>
                            <p class="mb-0">
                                <strong><?php echo $device['device_name']; ?></strong> - 
                                <?php echo $device['device_ip']; ?>:<?php echo $device['device_port']; ?>
                                (<?php echo isset($device['connection_type']) ? ucfirst($device['connection_type']) : 'TCP/IP'; ?>)
                            </p>
                        </div>
                        <?php else: ?>
                        <div class="device-status disconnected">
                            <h6 class="mb-1"><i class="fas fa-exclamation-triangle"></i> No Active Device</h6>
                            <p class="mb-0">Please configure a device in <a href="device_settings.php">Device Settings</a></p>
                        </div>
                        <?php endif; ?>

                        <!-- Enrollment Form -->
                        <div class="card">
                            <div class="card-header bg-success text-white">
                                <h5 class="mb-0"><i class="fas fa-fingerprint"></i> Automated Biometric Enrollment</h5>
                            </div>
                            <div class="card-body">
                                <?php if (!$employee['biometric_id']): ?>
                                <!-- Step 1: Assign Biometric ID and Create User on Device -->
                                <form method="POST">
                                    <input type="hidden" name="action" value="auto_enroll">
                                    
                                    <div class="alert alert-info">
                                        <i class="fas fa-info-circle"></i> <strong>Automated Process:</strong> 
                                        This will automatically create the user on the ZKTeco device. 
                                        Employee just needs to scan fingerprint afterwards.
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="biometric_id">Biometric User ID <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control form-control-lg" 
                                               id="biometric_id" name="biometric_id" 
                                               placeholder="Enter unique ID (e.g., 1001)" 
                                               required min="1" max="99999">
                                        <small class="form-text text-muted">
                                            This ID must be unique across all employees
                                        </small>
                                    </div>
                                    
                                    <button type="submit" class="btn btn-success btn-lg" <?php echo !$device ? 'disabled' : ''; ?>>
                                        <i class="fas fa-magic"></i> Create User on Device Automatically
                                    </button>
                                </form>
                                
                                <?php elseif (!$employee['biometric_enrolled']): ?>
                                <!-- Step 2: Complete Enrollment After Fingerprint Scan -->
                                <div class="alert alert-warning">
                                    <i class="fas fa-hand-paper"></i> <strong>Action Required:</strong> 
                                    Ask employee <strong><?php echo htmlspecialchars($employee['name']); ?></strong> 
                                    to scan their fingerprint 3 times on the device now.
                                </div>
                                
                                <div class="mb-3">
                                    <p><strong>Assigned Biometric ID:</strong> 
                                        <span class="badge badge-info badge-lg"><?php echo $employee['biometric_id']; ?></span>
                                    </p>
                                </div>
                                
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="verify_enrollment">
                                    <button type="submit" class="btn btn-primary btn-lg mr-2">
                                        <i class="fas fa-check-double"></i> Verify Enrollment on Device
                                    </button>
                                </form>
                                
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="complete_enrollment">
                                    <button type="submit" class="btn btn-success btn-lg">
                                        <i class="fas fa-check-circle"></i> Mark as Complete
                                    </button>
                                </form>
                                
                                <?php else: ?>
                                <!-- Already Enrolled -->
                                <div class="alert alert-success">
                                    <i class="fas fa-check-circle"></i> <strong>Enrollment Complete!</strong> 
                                    This employee is already enrolled with Biometric ID: 
                                    <strong><?php echo $employee['biometric_id']; ?></strong>
                                </div>
                                
                                <a href="employees.php" class="btn btn-primary">
                                    <i class="fas fa-arrow-left"></i> Back to Employee List
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Enrollment Steps Guide -->
                    <div class="col-md-4">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h5><i class="fas fa-list-ol"></i> Automated Enrollment Steps</h5>
                                <div class="enrollment-steps">
                                    <div class="step <?php echo $employee['biometric_id'] ? 'completed' : ''; ?>">
                                        <div class="step-number">1</div>
                                        <div class="step-content">
                                            <strong>Assign Biometric ID</strong>
                                            <p class="mb-0">System creates user on ZKTeco device automatically</p>
                                        </div>
                                    </div>
                                    
                                    <div class="step <?php echo $employee['biometric_enrolled'] ? 'completed' : ''; ?>">
                                        <div class="step-number">2</div>
                                        <div class="step-content">
                                            <strong>Scan Fingerprint</strong>
                                            <p class="mb-0">Employee scans fingerprint 3 times on device</p>
                                        </div>
                                    </div>
                                    
                                    <div class="step">
                                        <div class="step-number">3</div>
                                        <div class="step-content">
                                            <strong>Verify & Complete</strong>
                                            <p class="mb-0">Verify enrollment and mark as complete</p>
                                        </div>
                                    </div>
                                    
                                    <div class="step">
                                        <div class="step-number">4</div>
                                        <div class="step-content">
                                            <strong>Sync & Test</strong>
                                            <p class="mb-0">Employee can now use device for attendance</p>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="alert alert-info mt-3">
                                    <strong><i class="fas fa-lightbulb"></i> Benefits:</strong>
                                    <ul class="mb-0 pl-3">
                                        <li>Automatic user creation</li>
                                        <li>No manual device configuration</li>
                                        <li>Faster enrollment process</li>
                                        <li>Reduced errors</li>
                                    </ul>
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
</body>
</html>
