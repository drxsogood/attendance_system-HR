<?php
/**
 * AJAX Endpoint: Test Device Connection (v1.3)
 * Tests connectivity to ZKTeco device with enhanced LAN/WAN support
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
    require_once '../includes/zkteco_enhanced.php';
} catch (Exception $e) {
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Configuration error: Required files missing']);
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
    
    // Check if sockets extension is available
    if (!ZKTecoEnhanced::isSocketsAvailable()) {
        echo json_encode([
            'success' => false,
            'message' => 'PHP Sockets extension is not enabled. Please enable it in php.ini and restart your web server.'
        ]);
        exit();
    }
    
    // Get device configuration
    $deviceQuery = "SELECT * FROM device_config WHERE id = :device_id LIMIT 1";
    $deviceStmt = $conn->prepare($deviceQuery);
    $deviceStmt->execute([':device_id' => $deviceId]);
    $device = $deviceStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$device) {
        echo json_encode([
            'success' => false,
            'message' => 'Device not found in configuration'
        ]);
        exit();
    }
    
    // Initialize ZKTeco with enhanced class
    $connection_mode = $device['connection_mode'] ?? 'lan';
    $connection_timeout = $device['connection_timeout'] ?? 5;
    
    $zk = new ZKTecoEnhanced(
        $device['device_ip'], 
        $device['device_port'], 
        $connection_mode,
        $connection_timeout
    );
    
    // Test connection
    $testResult = $zk->testConnection();
    
    // Log connection attempt
    try {
        $logStmt = $conn->prepare("INSERT INTO device_connection_log 
            (device_id, connection_type, connection_mode, connection_status, response_time, error_message)
            VALUES (:device_id, 'test', :mode, :status, :response_time, :error_message)");
        
        $logStmt->execute([
            ':device_id' => $deviceId,
            ':mode' => $connection_mode,
            ':status' => $testResult['success'] ? 'success' : 'failed',
            ':response_time' => $testResult['response_time'],
            ':error_message' => $testResult['success'] ? null : $testResult['message']
        ]);
        
        // Update device connection status and last test time
        $updateStmt = $conn->prepare("UPDATE device_config 
            SET connection_status = :status, last_connection_test = NOW() 
            WHERE id = :id");
        
        $updateStmt->execute([
            ':status' => $testResult['success'] ? 'connected' : 'disconnected',
            ':id' => $deviceId
        ]);
    } catch (PDOException $e) {
        // Log error but don't fail the test
        error_log("Failed to log connection test: " . $e->getMessage());
    }
    
    // Return result
    echo json_encode([
        'success' => $testResult['success'],
        'message' => $testResult['message'],
        'response_time' => $testResult['response_time'],
        'device_info' => $testResult['device_info'] ?? null,
        'connection_mode' => $connection_mode
    ]);
    
} catch (Exception $e) {
    error_log("Connection test error: " . $e->getMessage());
    
    // Log failed test
    try {
        if (isset($conn) && $conn) {
            $logStmt = $conn->prepare("INSERT INTO device_connection_log 
                (device_id, connection_type, connection_mode, connection_status, error_message)
                VALUES (:device_id, 'test', 'lan', 'failed', :error_message)");
            
            $logStmt->execute([
                ':device_id' => $deviceId,
                ':error_message' => $e->getMessage()
            ]);
        }
    } catch (Exception $logError) {
        // Ignore logging error
        error_log("Failed to log connection error: " . $logError->getMessage());
    }
    
    echo json_encode([
        'success' => false,
        'message' => 'Connection test error: ' . $e->getMessage()
    ]);
}
?>
