<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

if (!isEmployee()) {
    header('Location: index.php');
    exit();
}

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();
$employeeId = $user['id'];

// Mark notification as read
if (isset($_GET['mark_read']) && is_numeric($_GET['mark_read'])) {
    $notif_id = (int)$_GET['mark_read'];
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :user_id AND user_type = 'employee'");
    $stmt->execute([':id' => $notif_id, ':user_id' => $employeeId]);
    header('Location: employee_notifications.php');
    exit();
}

// Mark all as read
if (isset($_GET['mark_all_read'])) {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND user_type = 'employee'");
    $stmt->execute([':user_id' => $employeeId]);
    header('Location: employee_notifications.php');
    exit();
}

// Get all notifications
$stmt = $conn->prepare("SELECT n.*, r.request_number, r.title as request_title 
                        FROM notifications n 
                        LEFT JOIN requests r ON n.related_request_id = r.id 
                        WHERE n.user_id = :user_id AND n.user_type = 'employee' 
                        ORDER BY n.created_at DESC");
$stmt->execute([':user_id' => $employeeId]);
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get unread count
$unreadStmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND user_type = 'employee' AND is_read = 0");
$unreadStmt->execute([':user_id' => $employeeId]);
$unread_count = $unreadStmt->fetchColumn();

$empStmt = $conn->prepare("SELECT * FROM employees WHERE id = :emp_id");
$empStmt->execute([':emp_id' => $employeeId]);
$employee = $empStmt->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f4f6f9;
        }
        .notification-item {
            border-left: 4px solid #667eea;
            transition: all 0.3s;
            background: white;
        }
        .notification-item.unread {
            background-color: #f0f8ff;
            border-left-color: #ff6b6b;
        }
        .notification-item:hover {
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        }
    </style>
</head>
<body>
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
                <li class="nav-item active">
                    <a class="nav-link" href="employee_notifications.php">
                        <i class="fas fa-bell"></i> Notifications
                        <?php if ($unread_count > 0): ?>
                        <span class="badge badge-danger"><?php echo $unread_count; ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                                <li class="nav-item">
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

    <div class="container mt-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="fas fa-bell"></i> Notifications</h2>
            <?php if ($unread_count > 0): ?>
            <a href="?mark_all_read=1" class="btn btn-primary">
                <i class="fas fa-check-double"></i> Mark All as Read
            </a>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-body">
                <?php if (count($notifications) > 0): ?>
                    <?php foreach ($notifications as $notif): ?>
                    <div class="notification-item <?php echo $notif['is_read'] ? '' : 'unread'; ?> p-3 mb-3 rounded">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="flex-grow-1">
                                <h5 class="mb-1">
                                    <?php if (!$notif['is_read']): ?>
                                    <span class="badge badge-danger mr-2">New</span>
                                    <?php endif; ?>
                                    <?php echo htmlspecialchars($notif['title']); ?>
                                </h5>
                                <p class="mb-2"><?php echo htmlspecialchars($notif['message']); ?></p>
                                
                                <?php if ($notif['request_number']): ?>
                                <p class="small text-muted mb-0">
                                    <i class="fas fa-hashtag"></i> Request: <?php echo $notif['request_number']; ?> - <?php echo htmlspecialchars($notif['request_title']); ?>
                                </p>
                                <?php endif; ?>
                                
                                <p class="small text-muted mb-0">
                                    <i class="fas fa-clock"></i> <?php echo date('M d, Y h:i A', strtotime($notif['created_at'])); ?>
                                </p>
                            </div>
                            <div class="ml-3">
                                <?php if (!$notif['is_read']): ?>
                                <a href="?mark_read=<?php echo $notif['id']; ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-check"></i> Mark Read
                                </a>
                                <?php endif; ?>
                                
                                <?php if ($notif['related_request_id']): ?>
                                <a href="employee_requests.php" class="btn btn-sm btn-info mt-2">
                                    <i class="fas fa-eye"></i> View Request
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fas fa-bell-slash fa-4x text-muted mb-3"></i>
                        <h4>No Notifications</h4>
                        <p class="text-muted">You don't have any notifications yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
