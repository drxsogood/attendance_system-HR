<?php
/**
 * AJAX Endpoint: Get Device Details
 * Retrieves device configuration for editing
 */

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
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Configuration error']);
    exit();
}

// Clear any unwanted output from includes
ob_end_clean();

// Check authentication
if (!isLoggedIn()) {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized access'
    ]);
    exit();
}

// Validate input
if (!isset($_POST['device_id'])) {
    echo json_encode([
        'success' => false,
        'message' => 'Device ID is required'
    ]);
    exit();
}

$deviceId = (int)$_POST['device_id'];

try {
    $db = new Database();
    $conn = $db->connect();
    
    if (!$conn) {
        throw new Exception('Database connection failed');
    }
    
    // Get device details
    $deviceQuery = "SELECT * FROM device_config WHERE id = :device_id LIMIT 1";
    $deviceStmt = $conn->prepare($deviceQuery);
    $deviceStmt->execute([':device_id' => $deviceId]);
    $device = $deviceStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$device) {
        echo json_encode([
            'success' => false,
            'message' => 'Device not found'
        ]);
        exit();
    }
    
    // Return device details
    echo json_encode([
        'success' => true,
        'data' => $device
    ]);
    
} catch (PDOException $e) {
    error_log("Database error in get_device_details.php: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Database error'
    ]);
} catch (Exception $e) {
    error_log("Error in get_device_details.php: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Server error'
    ]);
}
?>
