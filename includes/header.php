<?php
// CRITICAL FIX: Get notification count for both admin and employee
$notificationCount = 0;
$recentRequests = [];
$userRole = $_SESSION['role'] ?? 'guest';
$currentUserId = $_SESSION['user_id'] ?? 0;

if ($userRole === 'admin') {
    // Admin: Show pending document requests
    try {
        // Get pending document requests count
        $notifStmt = $conn->prepare("SELECT COUNT(*) as count FROM requests WHERE status = 'pending'");
        $notifStmt->execute();
        $notificationCount = $notifStmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        // Get recent pending requests for dropdown
        $recentStmt = $conn->prepare("
            SELECT r.id, r.request_number, r.title, r.submitted_date, 
                   e.name as employee_name, e.employee_id
            FROM requests r
            LEFT JOIN employees e ON r.employee_id = e.id
            WHERE r.status = 'pending'
            ORDER BY r.submitted_date DESC
            LIMIT 5
        ");
        $recentStmt->execute();
        $recentRequests = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching admin notifications: " . $e->getMessage());
    }
} elseif ($userRole === 'employee') {
    // Employee: Show their own document status notifications
    try {
        // Get notifications for this employee
        $notifStmt = $conn->prepare("
            SELECT COUNT(*) as count 
            FROM notifications 
            WHERE user_id = :user_id 
            AND user_type = 'employee' 
            AND is_read = 0
        ");
        $notifStmt->execute([':user_id' => $currentUserId]);
        $notificationCount = $notifStmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        // Get recent notifications for dropdown
        $recentStmt = $conn->prepare("
            SELECT n.id, n.title, n.message, n.created_at, n.related_request_id,
                   r.request_number, r.status, r.document_status
            FROM notifications n
            LEFT JOIN requests r ON n.related_request_id = r.id
            WHERE n.user_id = :user_id 
            AND n.user_type = 'employee'
            AND n.is_read = 0
            ORDER BY n.created_at DESC
            LIMIT 5
        ");
        $recentStmt->execute([':user_id' => $currentUserId]);
        $recentRequests = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching employee notifications: " . $e->getMessage());
    }
}
?>
<style>
    .navbar {
        z-index: 1030;
    }
    .navbar .dropdown-menu {
        position: absolute !important;
        will-change: transform;
        top: 100%;
        right: 0;
        left: auto;
        transform: translate3d(0px, 0px, 0px) !important;
        max-height: 400px;
        overflow-y: auto;
    }
    .navbar .dropdown-toggle::after {
        margin-left: 0.5em;
    }
    .notification-icon {
        position: relative;
        margin-right: 20px;
    }
    .notification-badge {
        position: absolute;
        top: -8px;
        right: -10px;
        background: #dc3545;
        color: white;
        border-radius: 50%;
        padding: 2px 6px;
        font-size: 11px;
        font-weight: bold;
        min-width: 20px;
        text-align: center;
        animation: pulse 2s infinite;
        display: inline-block !important;
        z-index: 1050;
        line-height: 16px;
    }
    @keyframes pulse {
        0%, 100% { transform: scale(1); }
        50% { transform: scale(1.1); }
    }
    .notification-item {
        padding: 12px 20px;
        border-bottom: 1px solid #dee2e6;
        transition: background-color 0.2s;
    }
    .notification-item:hover {
        background-color: #f8f9fa;
    }
    .notification-item:last-child {
        border-bottom: none;
    }
    .notification-header {
        font-weight: 600;
        color: #333;
        margin-bottom: 4px;
    }
    .notification-meta {
        font-size: 12px;
        color: #6c757d;
    }
    .notification-empty {
        padding: 30px 20px;
        text-align: center;
        color: #6c757d;
    }
    .notification-footer {
        padding: 10px;
        text-align: center;
        border-top: 1px solid #dee2e6;
        background-color: #f8f9fa;
    }
    .notification-dropdown {
        min-width: 350px;
    }
    .bell-icon {
        font-size: 18px;
        color: #fff;
        cursor: pointer;
        transition: color 0.3s;
        display: inline-block;
    }
    .bell-icon:hover {
        color: #ffc107;
    }
    .notification-icon .nav-link {
        position: relative;
        padding: 0.5rem 0.75rem;
        display: inline-block;
    }
</style>

<nav class="navbar navbar-dark sticky-top bg-dark flex-md-nowrap p-0 shadow">
    <a class="navbar-brand col-md-2 col-lg-2 mr-0 px-3" href="index.php">
        <i class="fas fa-fingerprint"></i> Attendance System
    </a>
    <button class="navbar-toggler position-absolute d-md-none collapsed" type="button" data-toggle="collapse" data-target="#sidebarMenu">
        <span class="navbar-toggler-icon"></span>
    </button>
    <ul class="navbar-nav px-3 ml-auto d-flex flex-row align-items-center">
        <?php if ($userRole === 'admin' || $userRole === 'employee'): ?>
        <!-- CRITICAL FIX: Notification Bell for both Admin and Employee -->
        <li class="nav-item dropdown notification-icon">
            <a class="nav-link dropdown-toggle p-0" href="#" id="notificationDropdown" role="button" 
               data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                <i class="fas fa-bell bell-icon"></i>
                <?php if ($notificationCount > 0): ?>
                <span class="notification-badge" id="notificationBadge"><?php echo $notificationCount; ?></span>
                <?php endif; ?>
            </a>
            <div class="dropdown-menu dropdown-menu-right notification-dropdown" aria-labelledby="notificationDropdown">
                <?php if ($userRole === 'admin'): ?>
                <!-- Admin Notifications -->
                <div class="notification-item" style="background-color: #667eea; color: white; font-weight: 600;">
                    <i class="fas fa-bell"></i> Document Requests
                    <?php if ($notificationCount > 0): ?>
                    <span class="float-right badge badge-light"><?php echo $notificationCount; ?></span>
                    <?php endif; ?>
                </div>
                
                <?php if (count($recentRequests) > 0): ?>
                    <?php foreach ($recentRequests as $request): ?>
                    <a href="view_document.php?id=<?php echo $request['id']; ?>" class="notification-item text-decoration-none">
                        <div class="notification-header">
                            <i class="fas fa-file-alt text-primary"></i>
                            <?php echo htmlspecialchars($request['title']); ?>
                        </div>
                        <div class="notification-meta">
                            <i class="fas fa-user"></i> <?php echo htmlspecialchars($request['employee_name']); ?>
                            (<?php echo htmlspecialchars($request['employee_id']); ?>)
                            <br>
                            <i class="fas fa-clock"></i> <?php echo date('M d, Y g:i A', strtotime($request['submitted_date'])); ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                    
                    <a href="admin_documents.php?filter=pending" class="notification-footer text-decoration-none">
                        <small><i class="fas fa-eye"></i> View All Pending Requests</small>
                    </a>
                <?php else: ?>
                    <div class="notification-empty">
                        <i class="fas fa-check-circle fa-3x text-success mb-2"></i>
                        <p class="mb-0">No pending requests</p>
                    </div>
                <?php endif; ?>
                
                <?php elseif ($userRole === 'employee'): ?>
                <!-- Employee Notifications -->
                <div class="notification-item" style="background-color: #667eea; color: white; font-weight: 600;">
                    <i class="fas fa-bell"></i> My Notifications
                    <?php if ($notificationCount > 0): ?>
                    <span class="float-right badge badge-light"><?php echo $notificationCount; ?></span>
                    <?php endif; ?>
                </div>
                
                <?php if (count($recentRequests) > 0): ?>
                    <?php foreach ($recentRequests as $notification): ?>
                    <a href="<?php echo $notification['related_request_id'] ? 'employee_requests.php?id=' . $notification['related_request_id'] : '#'; ?>" 
                       class="notification-item text-decoration-none">
                        <div class="notification-header">
                            <?php 
                            $icon = 'fa-info-circle';
                            if (!empty($notification['document_status'])) {
                                if ($notification['document_status'] === 'signed') {
                                    $icon = 'fa-file-signature text-success';
                                } elseif ($notification['status'] === 'approved') {
                                    $icon = 'fa-check-circle text-success';
                                } elseif ($notification['status'] === 'rejected') {
                                    $icon = 'fa-times-circle text-danger';
                                }
                            }
                            ?>
                            <i class="fas <?php echo $icon; ?>"></i>
                            <?php echo htmlspecialchars($notification['title']); ?>
                        </div>
                        <div class="notification-meta">
                            <?php echo htmlspecialchars(substr($notification['message'], 0, 80)); ?>
                            <?php if (strlen($notification['message']) > 80) echo '...'; ?>
                            <br>
                            <i class="fas fa-clock"></i> <?php echo date('M d, Y g:i A', strtotime($notification['created_at'])); ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                    
                    <a href="employee_notifications.php" class="notification-footer text-decoration-none">
                        <small><i class="fas fa-eye"></i> View All Notifications</small>
                    </a>
                <?php else: ?>
                    <div class="notification-empty">
                        <i class="fas fa-check-circle fa-3x text-success mb-2"></i>
                        <p class="mb-0">No new notifications</p>
                    </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </li>
        <?php endif; ?>
        
        <!-- User Dropdown -->
        <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" role="button" 
               data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                <i class="fas fa-user-circle"></i> 
                <?php 
                if (isset($_SESSION['full_name'])) {
                    echo htmlspecialchars($_SESSION['full_name']);
                } else if (isset($_SESSION['username'])) {
                    echo htmlspecialchars($_SESSION['username']);
                } else {
                    echo 'Admin';
                }
                ?>
            </a>
            <div class="dropdown-menu dropdown-menu-right" aria-labelledby="navbarDropdown">
                <a class="dropdown-item" href="profile.php">
                    <i class="fas fa-user"></i> Profile
                </a>
                <a class="dropdown-item" href="settings.php">
                    <i class="fas fa-cog"></i> Settings
                </a>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item" href="logout.php">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </div>
        </li>
    </ul>
</nav>

<!-- Real-time notification update script -->
<script>
// CRITICAL FIX: Function to update notification badge for both admin and employee
function updateNotificationBadge() {
    <?php if ($userRole === 'admin' || $userRole === 'employee'): ?>
    fetch('ajax/get_notification_count.php', {
        method: 'GET',
        cache: 'no-cache',
        headers: {
            'Content-Type': 'application/json'
        }
    })
        .then(response => {
            if (!response.ok) {
                console.warn('Notification fetch failed with status:', response.status);
                return null;
            }
            // Check if response is actually JSON
            const contentType = response.headers.get('content-type');
            if (!contentType || !contentType.includes('application/json')) {
                console.warn('Response is not JSON, skipping notification update');
                return null;
            }
            return response.json();
        })
        .then(data => {
            if (!data) {
                console.log('No notification data to process');
                return;
            }
            console.log('Notification count received:', data);
            
            if (data.success) {
                const badge = document.getElementById('notificationBadge');
                const count = parseInt(data.count) || 0;
                
                if (count > 0) {
                    if (badge) {
                        badge.textContent = count;
                        badge.style.display = 'inline-block';
                    } else {
                        // Create badge if it doesn't exist
                        const bellIcon = document.querySelector('.notification-icon .nav-link');
                        if (bellIcon) {
                            const newBadge = document.createElement('span');
                            newBadge.className = 'notification-badge';
                            newBadge.id = 'notificationBadge';
                            newBadge.textContent = count;
                            newBadge.style.display = 'inline-block';
                            bellIcon.appendChild(newBadge);
                            console.log('Notification badge created with count:', count);
                        }
                    }
                } else {
                    if (badge) {
                        badge.style.display = 'none';
                    }
                }
            }
        })
        .catch(error => {
            // Silently fail - don't show error to user
            console.warn('Notification update failed (non-critical):', error.message);
        });
    <?php endif; ?>
}

// Update notification badge on page load
document.addEventListener('DOMContentLoaded', function() {
    updateNotificationBadge();
});

// Auto-refresh notification count every 30 seconds
setInterval(updateNotificationBadge, 30000);
</script>
