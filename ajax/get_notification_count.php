<?php
// Prevent any output before JSON
ob_start();

session_start();

// Set JSON header immediately
header('Content-Type: application/json');

// Include files and catch any errors
try {
    require_once '../config/database.php';
    require_once '../includes/functions.php';
} catch (Exception $e) {
    // Clear any output buffer
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Configuration error', 'count' => 0]);
    exit();
}

// Clear any unwanted output from includes
ob_end_clean();

// CRITICAL FIX: Check if user is logged in (admin or employee)
if (!isset($_SESSION['role']) || !isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized', 'count' => 0]);
    exit();
}

$userRole = $_SESSION['role'];
$userId = $_SESSION['user_id'];

try {
    $db = new Database();
    $conn = $db->connect();
    
    $count = 0;
    
    if ($userRole === 'admin') {
        // Admin: Get pending document requests count
        $stmt = $conn->prepare("SELECT COUNT(*) as count FROM requests WHERE status = 'pending'");
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $count = (int)$result['count'];
        
    } elseif ($userRole === 'employee') {
        // Employee: Get unread notifications count
        $stmt = $conn->prepare("
            SELECT COUNT(*) as count 
            FROM notifications 
            WHERE user_id = :user_id 
            AND user_type = 'employee' 
            AND is_read = 0
        ");
        $stmt->execute([':user_id' => $userId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $count = (int)$result['count'];
    }
    
    echo json_encode([
        'success' => true,
        'count' => $count,
        'role' => $userRole
    ]);
    
} catch (PDOException $e) {
    error_log("Error fetching notification count: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Database error',
        'count' => 0
    ]);
} catch (Exception $e) {
    error_log("Unexpected error in get_notification_count.php: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Server error',
        'count' => 0
    ]);
}
?>
