<?php
/**
 * AJAX Endpoint: Sync Device
 * Syncs attendance data from biometric device without page reload
 * This prevents the "blank page until refresh" issue
 */

session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/zkteco.php';

// Set JSON header
header('Content-Type: application/json');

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

$db = new Database();
$conn = $db->connect();

try {
    // Check if sockets extension is available
    if (!ZKTeco::isSocketsAvailable()) {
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
    
    // Connect to ZKTeco device
    $zk = new ZKTeco($device['device_ip'], $device['device_port']);
    
    if (!$zk->connect()) {
        // Log failed sync
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status, error_message) 
                                  VALUES (NOW(), 0, 'failed', :error_message)");
        $logStmt->execute([':error_message' => 'Connection failed to ' . $device['device_name']]);
        
        echo json_encode([
            'success' => false,
            'message' => 'Failed to connect to device: ' . $device['device_name'] . '. Please check device IP, port, and network connection.'
        ]);
        exit();
    }
    
    // Get attendance logs from device
    $attendanceLogs = $zk->getAttendance();
    $zk->disconnect();
    
    if (empty($attendanceLogs)) {
        // Log successful sync with 0 records
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status) 
                                  VALUES (NOW(), 0, 'success')");
        $logStmt->execute();
        
        // Update device last sync time
        $updateDeviceStmt = $conn->prepare("UPDATE device_config SET last_sync = NOW() WHERE id = :id");
        $updateDeviceStmt->execute([':id' => $device['id']]);
        
        echo json_encode([
            'success' => true,
            'message' => 'No new attendance records found on device.',
            'records_synced' => 0,
            'last_sync' => date('M d, Y h:i A')
        ]);
        exit();
    }
    
    $syncedCount = 0;
    $errors = [];
    
    foreach ($attendanceLogs as $log) {
        try {
            // Find employee by biometric ID
            $empStmt = $conn->prepare("SELECT employee_id FROM employees WHERE biometric_id = :biometric_id");
            $empStmt->execute([':biometric_id' => $log['uid']]);
            $employee = $empStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$employee) {
                $errors[] = "No employee found for biometric ID: " . $log['uid'];
                continue;
            }
            
            $attendanceDate = date('Y-m-d', strtotime($log['timestamp']));
            $timestamp = $log['timestamp'];
            
            // Check if record already exists for this date
            $checkStmt = $conn->prepare("SELECT * FROM attendance_logs 
                                        WHERE employee_id = :employee_id 
                                        AND attendance_date = :attendance_date");
            $checkStmt->execute([
                ':employee_id' => $employee['employee_id'],
                ':attendance_date' => $attendanceDate
            ]);
            $existingRecord = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            if ($existingRecord) {
                // Update existing record
                if (empty($existingRecord['check_in'])) {
                    // First entry - set as check-in
                    $updateStmt = $conn->prepare("UPDATE attendance_logs 
                                                  SET check_in = :timestamp 
                                                  WHERE id = :id");
                    $updateStmt->execute([
                        ':timestamp' => $timestamp,
                        ':id' => $existingRecord['id']
                    ]);
                } else if (empty($existingRecord['check_out']) && strtotime($timestamp) > strtotime($existingRecord['check_in'])) {
                    // Second entry - set as check-out and calculate hours
                    $workHours = calculateWorkHours($existingRecord['check_in'], $timestamp);
                    $status = getAttendanceStatus($existingRecord['check_in'], $workHours);
                    
                    $updateStmt = $conn->prepare("UPDATE attendance_logs 
                                                  SET check_out = :check_out, 
                                                      work_hours = :work_hours,
                                                      status = :status 
                                                  WHERE id = :id");
                    $updateStmt->execute([
                        ':check_out' => $timestamp,
                        ':work_hours' => $workHours,
                        ':status' => $status,
                        ':id' => $existingRecord['id']
                    ]);
                }
            } else {
                // Create new record with check-in
                $status = getAttendanceStatus($timestamp, 0);
                
                $insertStmt = $conn->prepare("INSERT INTO attendance_logs 
                                             (employee_id, biometric_id, check_in, attendance_date, status, device_id) 
                                             VALUES (:employee_id, :biometric_id, :check_in, :attendance_date, :status, :device_id)");
                $insertStmt->execute([
                    ':employee_id' => $employee['employee_id'],
                    ':biometric_id' => $log['uid'],
                    ':check_in' => $timestamp,
                    ':attendance_date' => $attendanceDate,
                    ':status' => $status,
                    ':device_id' => $device['id']
                ]);
            }
            
            $syncedCount++;
            
        } catch (PDOException $e) {
            $errors[] = "Error processing log: " . $e->getMessage();
        }
    }
    
    // Update device last sync time
    $updateDeviceStmt = $conn->prepare("UPDATE device_config SET last_sync = NOW() WHERE id = :id");
    $updateDeviceStmt->execute([':id' => $device['id']]);
    
    // Log sync operation
    $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status, error_message) 
                              VALUES (NOW(), :records_synced, :status, :error_message)");
    $logStmt->execute([
        ':records_synced' => $syncedCount,
        ':status' => empty($errors) ? 'success' : 'partial',
        ':error_message' => empty($errors) ? null : implode('; ', $errors)
    ]);
    
    $message = "Successfully synced $syncedCount attendance record(s) from " . $device['device_name'] . ".";
    if (!empty($errors)) {
        $message .= " Some records had errors: " . implode('; ', array_slice($errors, 0, 3));
    }
    
    echo json_encode([
        'success' => true,
        'message' => $message,
        'records_synced' => $syncedCount,
        'errors_count' => count($errors),
        'last_sync' => date('M d, Y h:i A')
    ]);
    
} catch (Exception $e) {
    // Log failed sync
    try {
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status, error_message) 
                                  VALUES (NOW(), 0, 'failed', :error_message)");
        $logStmt->execute([':error_message' => $e->getMessage()]);
    } catch (Exception $logError) {
        // Ignore logging error
    }
    
    echo json_encode([
        'success' => false,
        'message' => 'Sync error: ' . $e->getMessage()
    ]);
}
?>
