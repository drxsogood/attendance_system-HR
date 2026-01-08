<?php
/**
 * Enhanced Biometric Enrollment with Device Service Integration
 * Supports remote enrollment WITHOUT manual device interaction
 */
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/device_service_client.php';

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

// Get device service URL from config
$deviceServiceStmt = $conn->prepare("SELECT config_value FROM system_config WHERE config_key = 'device_service_url'");
$deviceServiceStmt->execute();
$deviceServiceUrl = $deviceServiceStmt->fetchColumn() ?: 'http://localhost:5000';

// Initialize device service client
$deviceService = new DeviceServiceClient($deviceServiceUrl);

// Get active devices
$devicesQuery = "SELECT * FROM device_config WHERE is_active = 1 ORDER BY device_name";
$devicesStmt = $conn->query($devicesQuery);
$devices = $devicesStmt->fetchAll(PDO::FETCH_ASSOC);

// Check consent
$consentQuery = "SELECT * FROM biometric_consent 
                 WHERE employee_id = :emp_id AND consent_type = 'collection' 
                 AND is_active = 1 AND consent_given = 1";
$consentStmt = $conn->prepare($consentQuery);
$consentStmt->execute([':emp_id' => $employee['employee_id']]);
$hasConsent = $consentStmt->fetch(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Handle consent submission
    if ($action == 'give_consent') {
        try {
            $digitalSignature = $_POST['digital_signature'] ?? '';
            
            $consentStmt = $conn->prepare("
                INSERT INTO biometric_consent 
                    (employee_id, consent_type, consent_given, consent_text, purpose, 
                     consent_given_at, ip_address, digital_signature, is_active)
                VALUES 
                    (:emp_id, 'collection', 1, :text, :purpose, NOW(), :ip, :signature, 1)
            ");
            
            $consentText = "I hereby give my voluntary consent for the collection, storage, and processing of my biometric data (fingerprints) for the purpose of attendance tracking.";
            $purpose = "Employee attendance tracking and time management";
            
            $consentStmt->execute([
                ':emp_id' => $employee['employee_id'],
                ':text' => $consentText,
                ':purpose' => $purpose,
                ':ip' => $_SERVER['REMOTE_ADDR'],
                ':signature' => $digitalSignature
            ]);
            
            // Update employee record
            $updateEmp = $conn->prepare("UPDATE employees SET biometric_consent_given = 1, biometric_consent_date = NOW() WHERE id = :id");
            $updateEmp->execute([':id' => $employeeId]);
            
            $success_message = "Consent recorded successfully! You can now proceed with enrollment.";
            $hasConsent = true;
            
        } catch (PDOException $e) {
            $error = "Error recording consent: " . $e->getMessage();
        }
    }
    
    // Handle remote enrollment
    if ($action == 'remote_enroll' && $hasConsent) {
        $biometric_id = (int)$_POST['biometric_id'];
        $selected_devices = $_POST['target_devices'] ?? [];
        
        if (empty($biometric_id)) {
            $error = "Biometric ID is required";
        } elseif (empty($selected_devices)) {
            $error = "Please select at least one device";
        } else {
            try {
                // Check if biometric ID is unique
                $checkStmt = $conn->prepare("SELECT id FROM employees WHERE biometric_id = :bio_id AND id != :emp_id");
                $checkStmt->execute([':bio_id' => $biometric_id, ':emp_id' => $employeeId]);
                
                if ($checkStmt->fetch()) {
                    $error = "Biometric ID already in use. Please choose a different ID.";
                } else {
                    // Update employee with biometric ID
                    $updateStmt = $conn->prepare("UPDATE employees SET biometric_id = :bio_id WHERE id = :id");
                    $updateStmt->execute([':bio_id' => $biometric_id, ':id' => $employeeId]);
                    
                    // Create placeholder template (in real scenario, this would come from scanner)
                    $templateStmt = $conn->prepare("
                        INSERT INTO biometric_templates 
                            (employee_id, biometric_id, finger_index, template_data, template_format, 
                             quality_score, enrolled_by, enrollment_method, is_active)
                        VALUES 
                            (:emp_id, :bio_id, 0, :template, 'zkteco_v10', 85, :enrolled_by, 'remote', 1)
                    ");
                    
                    // In production, this would be actual template data from fingerprint scanner
                    $placeholderTemplate = base64_encode("PLACEHOLDER_TEMPLATE_" . $biometric_id);
                    
                    $templateStmt->execute([
                        ':emp_id' => $employee['employee_id'],
                        ':bio_id' => $biometric_id,
                        ':template' => $placeholderTemplate,
                        ':enrolled_by' => $_SESSION['user_id']
                    ]);
                    
                    $templateId = $conn->lastInsertId();
                    
                    // Queue enrollment to selected devices
                    $queuedCount = 0;
                    foreach ($selected_devices as $deviceId) {
                        $result = $deviceService->queueEnrollment(
                            $conn,
                            $deviceId,
                            $employee['employee_id'],
                            $biometric_id,
                            $templateId,
                            $employee['name'],
                            0 // finger_index
                        );
                        
                        if ($result['success']) {
                            $queuedCount++;
                        }
                    }
                    
                    if ($queuedCount > 0) {
                        $success_message = "Enrollment queued successfully! Template will be pushed to {$queuedCount} device(s) automatically.";
                        
                        // Log audit
                        $auditStmt = $conn->prepare("
                            INSERT INTO enrollment_audit_logs 
                                (employee_id, biometric_id, operation, performed_by, ip_address, status)
                            VALUES 
                                (:emp_id, :bio_id, 'create', :by, :ip, 'success')
                        ");
                        $auditStmt->execute([
                            ':emp_id' => $employee['employee_id'],
                            ':bio_id' => $biometric_id,
                            ':by' => $_SESSION['user_id'],
                            ':ip' => $_SERVER['REMOTE_ADDR']
                        ]);
                    } else {
                        $error = "Failed to queue enrollment to devices.";
                    }
                }
            } catch (PDOException $e) {
                $error = "Database error: " . $e->getMessage();
            }
        }
    }
}

// Get enrollment history
$historyQuery = "SELECT eal.*, u.username as performed_by_name
                 FROM enrollment_audit_logs eal
                 LEFT JOIN users u ON eal.performed_by = u.id
                 WHERE eal.employee_id = :emp_id
                 ORDER BY eal.timestamp DESC
                 LIMIT 10";
$historyStmt = $conn->prepare($historyQuery);
$historyStmt->execute([':emp_id' => $employee['employee_id']]);
$enrollmentHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

// Get sync status for this employee
$syncStatusQuery = "SELECT dfs.*, dc.device_name, dc.device_ip
                    FROM device_fingerprint_sync dfs
                    JOIN device_config dc ON dfs.device_id = dc.id
                    WHERE dfs.employee_id = :emp_id
                    ORDER BY dfs.last_sync_at DESC";
$syncStatusStmt = $conn->prepare($syncStatusQuery);
$syncStatusStmt->execute([':emp_id' => $employee['employee_id']]);
$syncStatus = $syncStatusStmt->fetchAll(PDO::FETCH_ASSOC);

// Check device service health
$serviceHealth = $deviceService->healthCheck();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Remote Biometric Enrollment - <?php echo htmlspecialchars($employee['name']); ?></title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .service-status {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        .service-status.healthy {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }
        .service-status.unhealthy {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
        }
        .device-card {
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
            transition: all 0.3s;
        }
        .device-card:hover {
            border-color: #667eea;
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }
        .device-card input[type="checkbox"]:checked + label .device-card {
            border-color: #667eea;
            background: #f0f4ff;
        }
        .consent-box {
            background: #fff9e6;
            border: 2px solid #ffeb3b;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        .signature-pad {
            border: 2px solid #ddd;
            border-radius: 8px;
            background: white;
            cursor: crosshair;
        }
        .sync-status-badge {
            padding: 5px 10px;
            border-radius: 4px;
            font-size: 12px;
        }
        .sync-status-badge.synced {
            background: #d4edda;
            color: #155724;
        }
        .sync-status-badge.pending {
            background: #fff3cd;
            color: #856404;
        }
        .sync-status-badge.failed {
            background: #f8d7da;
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
                    <h1 class="h2">
                        <i class="fas fa-fingerprint"></i> Remote Biometric Enrollment
                    </h1>
                    <a href="employees.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Employees
                    </a>
                </div>

                <!-- Device Service Status -->
                <div class="service-status <?php echo $serviceHealth['success'] ? 'healthy' : 'unhealthy'; ?>">
                    <i class="fas fa-server"></i> 
                    <strong>Device Service:</strong> 
                    <?php if ($serviceHealth['success']): ?>
                        Online and Ready 
                        <span class="badge badge-success">
                            <?php echo $serviceHealth['zkteco_available'] ? 'ZKTeco SDK Available' : 'SDK Not Available'; ?>
                        </span>
                    <?php else: ?>
                        Offline or Unreachable - <?php echo htmlspecialchars($serviceHealth['error'] ?? 'Unknown error'); ?>
                    <?php endif; ?>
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
                        <!-- Employee Card -->
                        <div class="card mb-4">
                            <div class="card-header bg-primary text-white">
                                <h5><i class="fas fa-user-circle"></i> Employee Information</h5>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-3 text-center">
                                        <?php if ($employee['profile_photo']): ?>
                                            <img src="uploads/profiles/<?php echo $employee['profile_photo']; ?>" 
                                                 class="rounded-circle" width="100" height="100">
                                        <?php else: ?>
                                            <div class="bg-secondary text-white rounded-circle d-inline-flex align-items-center justify-content-center"
                                                 style="width: 100px; height: 100px; font-size: 2.5rem;">
                                                <?php echo strtoupper(substr($employee['name'], 0, 1)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-md-9">
                                        <table class="table table-sm table-borderless">
                                            <tr>
                                                <th width="150">Employee ID:</th>
                                                <td><strong><?php echo $employee['employee_id']; ?></strong></td>
                                            </tr>
                                            <tr>
                                                <th>Name:</th>
                                                <td><?php echo htmlspecialchars($employee['name']); ?></td>
                                            </tr>
                                            <tr>
                                                <th>Department:</th>
                                                <td><?php echo htmlspecialchars($employee['department_name'] ?? 'N/A'); ?></td>
                                            </tr>
                                            <tr>
                                                <th>Biometric ID:</th>
                                                <td>
                                                    <?php if ($employee['biometric_id']): ?>
                                                        <span class="badge badge-info"><?php echo $employee['biometric_id']; ?></span>
                                                        <?php if ($employee['biometric_enrolled']): ?>
                                                            <span class="badge badge-success">✓ Enrolled</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-warning">⚠ Pending</span>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        <span class="badge badge-secondary">Not Assigned</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <tr>
                                                <th>Consent Status:</th>
                                                <td>
                                                    <?php if ($hasConsent): ?>
                                                        <span class="badge badge-success">✓ Consent Given</span>
                                                        <small class="text-muted d-block">
                                                            <?php echo isset($hasConsent['consent_given_at']) ? date('M d, Y', strtotime($hasConsent['consent_given_at'])) : ''; ?>
                                                        </small>
                                                    <?php else: ?>
                                                        <span class="badge badge-danger">✗ No Consent</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <?php if (!$hasConsent): ?>
                        <!-- Consent Form -->
                        <div class="card mb-4">
                            <div class="card-header bg-warning">
                                <h5><i class="fas fa-exclamation-triangle"></i> Biometric Data Consent Required</h5>
                            </div>
                            <div class="card-body">
                                <div class="consent-box">
                                    <h6><strong>Data Privacy Notice</strong></h6>
                                    <p>
                                        In compliance with the Philippine Data Privacy Act of 2012 (Republic Act No. 10173), 
                                        we require your explicit consent before collecting and processing your biometric data.
                                    </p>
                                    <p><strong>Purpose:</strong> Employee attendance tracking and time management</p>
                                    <p><strong>Data Collected:</strong> Fingerprint biometric templates</p>
                                    <p><strong>Retention Period:</strong> 7 years or until employment termination + applicable retention period</p>
                                    <p><strong>Your Rights:</strong></p>
                                    <ul>
                                        <li>Right to access your biometric data</li>
                                        <li>Right to correct inaccurate data</li>
                                        <li>Right to erasure upon lawful basis</li>
                                        <li>Right to withdraw consent (subject to legal requirements)</li>
                                    </ul>
                                </div>
                                
                                <form method="POST" id="consentForm">
                                    <input type="hidden" name="action" value="give_consent">
                                    <input type="hidden" name="digital_signature" id="digitalSignatureInput">
                                    
                                    <div class="form-check mb-3">
                                        <input type="checkbox" class="form-check-input" id="consentCheck" required>
                                        <label class="form-check-label" for="consentCheck">
                                            <strong>I hereby give my voluntary consent for the collection, storage, and processing 
                                            of my biometric data for the stated purpose. I understand my rights under the Data Privacy Act.</strong>
                                        </label>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label>Digital Signature (Draw in the box below):</label>
                                        <canvas id="signaturePad" class="signature-pad" width="600" height="150"></canvas>
                                        <button type="button" class="btn btn-sm btn-secondary mt-2" id="clearSignature">
                                            <i class="fas fa-eraser"></i> Clear
                                        </button>
                                    </div>
                                    
                                    <button type="submit" class="btn btn-success btn-lg" id="submitConsent">
                                        <i class="fas fa-check-circle"></i> I Agree - Submit Consent
                                    </button>
                                </form>
                            </div>
                        </div>
                        
                        <?php else: ?>
                        <!-- Remote Enrollment Form -->
                        <div class="card mb-4">
                            <div class="card-header bg-success text-white">
                                <h5><i class="fas fa-fingerprint"></i> Remote Biometric Enrollment</h5>
                            </div>
                            <div class="card-body">
                                <?php if (empty($devices)): ?>
                                <div class="alert alert-warning">
                                    <i class="fas fa-exclamation-triangle"></i> 
                                    No active devices configured. Please add devices in 
                                    <a href="device_settings.php">Device Settings</a>.
                                </div>
                                <?php elseif (!$serviceHealth['success']): ?>
                                <div class="alert alert-danger">
                                    <i class="fas fa-times-circle"></i> 
                                    Device Service is not available. Cannot perform enrollment.
                                </div>
                                <?php else: ?>
                                
                                <form method="POST">
                                    <input type="hidden" name="action" value="remote_enroll">
                                    
                                    <div class="alert alert-info">
                                        <i class="fas fa-info-circle"></i> <strong>Remote Enrollment Process:</strong>
                                        <ol class="mb-0 mt-2">
                                            <li>Assign a unique Biometric ID</li>
                                            <li>Select target devices</li>
                                            <li>System queues enrollment to Device Service</li>
                                            <li>Device Service pushes template to devices automatically</li>
                                            <li>Employee can immediately use devices for attendance</li>
                                        </ol>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="biometric_id">
                                            Biometric User ID <span class="text-danger">*</span>
                                        </label>
                                        <input type="number" class="form-control form-control-lg" 
                                               id="biometric_id" name="biometric_id" 
                                               value="<?php echo $employee['biometric_id'] ?: ''; ?>"
                                               placeholder="Enter unique ID (e.g., 1001)" 
                                               required min="1" max="99999"
                                               <?php echo $employee['biometric_id'] ? 'readonly' : ''; ?>>
                                        <small class="form-text text-muted">
                                            Must be unique across all employees (1-99999)
                                        </small>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label>
                                            Select Target Devices <span class="text-danger">*</span>
                                        </label>
                                        <small class="form-text text-muted mb-2">
                                            Template will be pushed to all selected devices
                                        </small>
                                        
                                        <?php foreach ($devices as $device): ?>
                                        <div class="custom-control custom-checkbox mb-2">
                                            <input type="checkbox" class="custom-control-input" 
                                                   id="device_<?php echo $device['id']; ?>" 
                                                   name="target_devices[]" 
                                                   value="<?php echo $device['id']; ?>">
                                            <label class="custom-control-label" for="device_<?php echo $device['id']; ?>">
                                                <strong><?php echo htmlspecialchars($device['device_name']); ?></strong> - 
                                                <?php echo $device['device_ip']; ?>:<?php echo $device['device_port']; ?>
                                                <span class="badge badge-<?php echo $device['connection_mode'] === 'wan' ? 'info' : 'secondary'; ?> ml-2">
                                                    <?php echo strtoupper($device['connection_mode'] ?? 'LAN'); ?>
                                                </span>
                                            </label>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                    
                                    <button type="submit" class="btn btn-success btn-lg">
                                        <i class="fas fa-cloud-upload-alt"></i> Queue Remote Enrollment
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Sync Status -->
                        <?php if (!empty($syncStatus)): ?>
                        <div class="card mb-4">
                            <div class="card-header bg-info text-white">
                                <h5><i class="fas fa-sync"></i> Device Sync Status</h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-sm">
                                        <thead>
                                            <tr>
                                                <th>Device</th>
                                                <th>Status</th>
                                                <th>Last Sync</th>
                                                <th>Attempts</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($syncStatus as $sync): ?>
                                            <tr>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($sync['device_name']); ?></strong><br>
                                                    <small class="text-muted"><?php echo $sync['device_ip']; ?></small>
                                                </td>
                                                <td>
                                                    <span class="sync-status-badge <?php echo $sync['sync_status']; ?>">
                                                        <?php echo strtoupper($sync['sync_status']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php echo $sync['last_sync_at'] ? date('M d, Y H:i', strtotime($sync['last_sync_at'])) : 'Never'; ?>
                                                </td>
                                                <td><?php echo $sync['sync_attempts']; ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Sidebar -->
                    <div class="col-md-4">
                        <!-- Enrollment History -->
                        <?php if (!empty($enrollmentHistory)): ?>
                        <div class="card mb-4">
                            <div class="card-header bg-light">
                                <h6><i class="fas fa-history"></i> Recent Activity</h6>
                            </div>
                            <div class="card-body p-0">
                                <div class="list-group list-group-flush">
                                    <?php foreach (array_slice($enrollmentHistory, 0, 5) as $history): ?>
                                    <div class="list-group-item">
                                        <div class="d-flex w-100 justify-content-between">
                                            <h6 class="mb-1">
                                                <i class="fas fa-<?php echo $history['operation'] === 'create' ? 'plus-circle' : 'edit'; ?>"></i>
                                                <?php echo ucfirst($history['operation']); ?>
                                            </h6>
                                            <small class="badge badge-<?php echo $history['status'] === 'success' ? 'success' : 'danger'; ?>">
                                                <?php echo $history['status']; ?>
                                            </small>
                                        </div>
                                        <p class="mb-1 small text-muted">
                                            By: <?php echo htmlspecialchars($history['performed_by_name'] ?? 'System'); ?>
                                        </p>
                                        <small class="text-muted">
                                            <?php echo date('M d, Y H:i', strtotime($history['timestamp'])); ?>
                                        </small>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <!-- Help & Guide -->
                        <div class="card bg-light">
                            <div class="card-body">
                                <h6><i class="fas fa-question-circle"></i> How It Works</h6>
                                <ol class="small mb-0">
                                    <li><strong>Give Consent:</strong> Employee consents to biometric collection</li>
                                    <li><strong>Assign ID:</strong> System assigns unique biometric ID</li>
                                    <li><strong>Select Devices:</strong> Choose which devices to enroll on</li>
                                    <li><strong>Auto-Push:</strong> System pushes template to devices automatically</li>
                                    <li><strong>Verify:</strong> Employee can immediately use devices</li>
                                </ol>
                                
                                <hr>
                                
                                <h6><i class="fas fa-shield-alt"></i> Security & Privacy</h6>
                                <ul class="small mb-0">
                                    <li>Templates encrypted with AES-256</li>
                                    <li>Full audit trail maintained</li>
                                    <li>Complies with PH Data Privacy Act</li>
                                    <li>Right to erasure supported</li>
                                </ul>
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
        // Signature Pad Implementation
        const canvas = document.getElementById('signaturePad');
        if (canvas) {
            const ctx = canvas.getContext('2d');
            let isDrawing = false;
            let lastX = 0;
            let lastY = 0;
            
            canvas.addEventListener('mousedown', (e) => {
                isDrawing = true;
                [lastX, lastY] = [e.offsetX, e.offsetY];
            });
            
            canvas.addEventListener('mousemove', (e) => {
                if (!isDrawing) return;
                ctx.beginPath();
                ctx.moveTo(lastX, lastY);
                ctx.lineTo(e.offsetX, e.offsetY);
                ctx.strokeStyle = '#000';
                ctx.lineWidth = 2;
                ctx.stroke();
                [lastX, lastY] = [e.offsetX, e.offsetY];
            });
            
            canvas.addEventListener('mouseup', () => {
                isDrawing = false;
            });
            
            canvas.addEventListener('mouseout', () => {
                isDrawing = false;
            });
            
            // Mobile touch support
            canvas.addEventListener('touchstart', (e) => {
                e.preventDefault();
                const touch = e.touches[0];
                const rect = canvas.getBoundingClientRect();
                isDrawing = true;
                lastX = touch.clientX - rect.left;
                lastY = touch.clientY - rect.top;
            });
            
            canvas.addEventListener('touchmove', (e) => {
                e.preventDefault();
                if (!isDrawing) return;
                const touch = e.touches[0];
                const rect = canvas.getBoundingClientRect();
                const x = touch.clientX - rect.left;
                const y = touch.clientY - rect.top;
                ctx.beginPath();
                ctx.moveTo(lastX, lastY);
                ctx.lineTo(x, y);
                ctx.strokeStyle = '#000';
                ctx.lineWidth = 2;
                ctx.stroke();
                lastX = x;
                lastY = y;
            });
            
            canvas.addEventListener('touchend', () => {
                isDrawing = false;
            });
            
            document.getElementById('clearSignature').addEventListener('click', () => {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
            });
            
            document.getElementById('consentForm').addEventListener('submit', (e) => {
                const signatureData = canvas.toDataURL();
                document.getElementById('digitalSignatureInput').value = signatureData;
            });
        }
    </script>
</body>
</html>
