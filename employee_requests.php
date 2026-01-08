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

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_request'])) {
    $request_type = $_POST['request_type'];
    $title = sanitize($_POST['title']);
    $description = sanitize($_POST['description']);
    $start_date = $_POST['start_date'] ?? null;
    $end_date = $_POST['end_date'] ?? null;
    $destination = sanitize($_POST['destination'] ?? '');
    $purpose = sanitize($_POST['purpose'] ?? '');
    
    $errors = [];
    
    // Generate request number
    $request_number = 'REQ-' . date('Ymd') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
    
    // Handle file upload
    $uploaded_file = null;
    if (isset($_FILES['supporting_document']) && $_FILES['supporting_document']['error'] == 0) {
        $allowed_types = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        $file_type = $_FILES['supporting_document']['type'];
        $file_size = $_FILES['supporting_document']['size'];
        
        if (!in_array($file_type, $allowed_types)) {
            $errors[] = "Invalid file type. Only PDF, Word, and Excel files are allowed.";
        } elseif ($file_size > 10 * 1024 * 1024) { // 10MB limit
            $errors[] = "File size too large. Maximum 10MB allowed.";
        } else {
            $upload_dir = 'uploads/requests/';
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $file_extension = pathinfo($_FILES['supporting_document']['name'], PATHINFO_EXTENSION);
            $new_filename = $request_number . '_' . time() . '.' . $file_extension;
            $upload_path = $upload_dir . $new_filename;
            
            if (move_uploaded_file($_FILES['supporting_document']['tmp_name'], $upload_path)) {
                $uploaded_file = $new_filename;
            } else {
                $errors[] = "Failed to upload file.";
            }
        }
    }
    
    if (empty($errors)) {
        try {
            // Insert request
            $stmt = $conn->prepare("INSERT INTO requests 
                (request_number, employee_id, request_type, title, description, start_date, end_date, destination, purpose, supporting_document, status) 
                VALUES (:request_number, :employee_id, :request_type, :title, :description, :start_date, :end_date, :destination, :purpose, :supporting_document, 'pending')");
            
            $stmt->execute([
                ':request_number' => $request_number,
                ':employee_id' => $employeeId,
                ':request_type' => $request_type,
                ':title' => $title,
                ':description' => $description,
                ':start_date' => $start_date,
                ':end_date' => $end_date,
                ':destination' => $destination,
                ':purpose' => $purpose,
                ':supporting_document' => $uploaded_file
            ]);
            
            // Get the inserted request ID immediately
            $insertedRequestId = $conn->lastInsertId();
            
            // Get employee department to notify department head
            $empStmt = $conn->prepare("SELECT department_id, name FROM employees WHERE id = :emp_id");
            $empStmt->execute([':emp_id' => $employeeId]);
            $empData = $empStmt->fetch();
            
            // Notify all admins and department heads
            $adminStmt = $conn->query("SELECT id FROM admin_users WHERE role IN ('admin', 'super_admin')");
            $admins = $adminStmt->fetchAll(PDO::FETCH_COLUMN);
            
            foreach ($admins as $admin_id) {
                $notifStmt = $conn->prepare("INSERT INTO notifications 
                    (user_id, user_type, title, message, notification_type, related_request_id) 
                    VALUES (:user_id, 'admin', :title, :message, 'request_submitted', :request_id)");
                
                $notifStmt->execute([
                    ':user_id' => $admin_id,
                    ':title' => 'New ' . ucwords(str_replace('_', ' ', $request_type)),
                    ':message' => $empData['name'] . ' has submitted a ' . str_replace('_', ' ', $request_type) . ': ' . $title,
                    ':request_id' => $insertedRequestId
                ]);
            }
            
            setFlashMessage('success', 'Request submitted successfully! Request Number: ' . $request_number);
            header('Location: employee_requests.php');
            exit();
        } catch (PDOException $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}

// Get employee's requests
$stmt = $conn->prepare("SELECT * FROM requests WHERE employee_id = :emp_id ORDER BY submitted_date DESC");
$stmt->execute([':emp_id' => $employeeId]);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get employee details
$empStmt = $conn->prepare("SELECT * FROM employees WHERE id = :emp_id");
$empStmt->execute([':emp_id' => $employeeId]);
$employee = $empStmt->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Requests</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f4f6f9;
        }
        .request-card {
            border-left: 4px solid #667eea;
            transition: all 0.3s;
        }
        .request-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        .status-badge {
            font-size: 0.9rem;
            padding: 5px 15px;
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
                                <li class="nav-item active">
                    <a class="nav-link" href="employee_requests.php">
                        <i class="fas fa-file-alt"></i> My Requests
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-toggle="dropdown">
                        <i class="fas fa-user"></i> <?php echo htmlspecialchars($employee['name']); ?>
                    </a>
                    <div class="dropdown-menu dropdown-menu-right">
                        <a class="dropdown-item" href="logout.php">
                            <i class="fas fa-sign-out-alt"></i> Logout
                        </a>
                    </div>
                </li>
            </ul>
        </div>
    </nav>

    <div class="container-fluid mt-4">
        <div class="row">
            <div class="col-lg-12">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h2><i class="fas fa-file-alt"></i> My Requests</h2>
                    <button class="btn btn-primary" data-toggle="modal" data-target="#newRequestModal">
                        <i class="fas fa-plus"></i> New Request
                    </button>
                </div>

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

                <!-- Requests List -->
                <div class="row">
                    <?php if (count($requests) > 0): ?>
                        <?php foreach ($requests as $request): ?>
                        <div class="col-md-6 col-lg-4 mb-4">
                            <div class="card request-card h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-start mb-3">
                                        <h5 class="card-title mb-0"><?php echo htmlspecialchars($request['title']); ?></h5>
                                        <?php
                                        $status_class = '';
                                        switch ($request['status']) {
                                            case 'pending':
                                                $status_class = 'badge-warning';
                                                break;
                                            case 'approved':
                                                $status_class = 'badge-success';
                                                break;
                                            case 'rejected':
                                                $status_class = 'badge-danger';
                                                break;
                                        }
                                        ?>
                                        <span class="badge <?php echo $status_class; ?> status-badge">
                                            <?php echo ucfirst($request['status']); ?>
                                        </span>
                                    </div>
                                    
                                    <p class="text-muted small mb-2">
                                        <i class="fas fa-tag"></i> <?php echo ucwords(str_replace('_', ' ', $request['request_type'])); ?>
                                    </p>
                                    
                                    <p class="card-text"><?php echo htmlspecialchars(substr($request['description'], 0, 100)) . (strlen($request['description']) > 100 ? '...' : ''); ?></p>
                                    
                                    <?php if ($request['start_date']): ?>
                                    <p class="small mb-1">
                                        <i class="fas fa-calendar"></i> 
                                        <?php echo date('M d, Y', strtotime($request['start_date'])); ?>
                                        <?php if ($request['end_date']): ?>
                                        - <?php echo date('M d, Y', strtotime($request['end_date'])); ?>
                                        <?php endif; ?>
                                    </p>
                                    <?php endif; ?>
                                    
                                    <p class="small text-muted mb-3">
                                        <i class="fas fa-clock"></i> Submitted: <?php echo date('M d, Y h:i A', strtotime($request['submitted_date'])); ?>
                                    </p>
                                    
                                    <button class="btn btn-sm btn-info btn-block" onclick="viewRequest(<?php echo $request['id']; ?>)">
                                        <i class="fas fa-eye"></i> View Details
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-12">
                            <div class="alert alert-info">
                                <i class="fas fa-info-circle"></i> You haven't submitted any requests yet. Click "New Request" to get started.
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- New Request Modal -->
    <div class="modal fade" id="newRequestModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title">Submit New Request</h5>
                        <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label>Request Type <span class="text-danger">*</span></label>
                            <select class="form-control" name="request_type" id="request_type" required>
                                <option value="">Select Type</option>
                                <option value="travel_order">Travel Order</option>
                                <option value="leave_request">Leave Request</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Title <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="title" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" name="description" rows="4" required></textarea>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label>Start Date</label>
                                    <input type="date" class="form-control" name="start_date">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label>End Date</label>
                                    <input type="date" class="form-control" name="end_date">
                                </div>
                            </div>
                        </div>
                        
                        <div id="travel_fields" style="display: none;">
                            <div class="form-group">
                                <label>Destination</label>
                                <input type="text" class="form-control" name="destination">
                            </div>
                            
                            <div class="form-group">
                                <label>Purpose of Travel</label>
                                <textarea class="form-control" name="purpose" rows="3"></textarea>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label>Supporting Document (PDF, Word, Excel - Max 10MB)</label>
                            <input type="file" class="form-control-file" name="supporting_document" 
                                   accept=".pdf,.doc,.docx,.xls,.xlsx">
                            <small class="text-muted">Optional: Upload any supporting documents</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" name="submit_request" class="btn btn-primary">
                            <i class="fas fa-paper-plane"></i> Submit Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Request Modal -->
    <div class="modal fade" id="viewRequestModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title">Request Details</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body" id="requestDetailsContent">
                    <!-- Content loaded via AJAX -->
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Show/hide travel fields based on request type
        $('#request_type').on('change', function() {
            if ($(this).val() === 'travel_order') {
                $('#travel_fields').slideDown();
            } else {
                $('#travel_fields').slideUp();
            }
        });

        // View request details
        function viewRequest(requestId) {
            $.ajax({
                url: 'ajax/get_request_details.php',
                method: 'POST',
                data: { request_id: requestId },
                success: function(response) {
                    $('#requestDetailsContent').html(response);
                    $('#viewRequestModal').modal('show');
                },
                error: function() {
                    alert('Error loading request details');
                }
            });
        }
    </script>
</body>
</html>
