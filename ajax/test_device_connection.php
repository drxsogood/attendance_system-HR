<?php
/**
 * AJAX Endpoint: Test Device Connection
 * Tests connectivity to a biometric device without causing page reload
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
    require_once '../includes/zkteco.php';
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
if (!isset($_POST['device_ip']) || !isset($_POST['device_port'])) {
    echo json_encode([
        'success' => false,
        'message' => 'Missing device parameters'
    ]);
    exit();
}

$deviceId = isset($_POST['device_id']) ? (int)$_POST['device_id'] : 0;
$deviceIp = sanitize($_POST['device_ip']);
$devicePort = (int)$_POST['device_port'];

try {
    // Check if sockets extension is available
    if (!ZKTeco::isSocketsAvailable()) {
        echo json_encode([
            'success' => false,
            'message' => 'PHP Sockets extension is not enabled. Please enable it in php.ini.'
        ]);
        exit();
    }
    
    // Test connection to device
    $zk = new ZKTeco($deviceIp, $devicePort);
    
    if ($zk->testConnection()) {
        $zk->disconnect();
        
        echo json_encode([
            'success' => true,
            'message' => 'Connection successful! Device is online and responding.',
            'device_id' => $deviceId
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Connection failed. Please check device IP address, port, and network connectivity.',
            'device_id' => $deviceId
        ]);
    }
    
} catch (Exception $e) {
    error_log("Device connection test error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Connection error: ' . $e->getMessage(),
        'device_id' => $deviceId
    ]);
}
?>
