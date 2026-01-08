<?php
/**
 * AJAX Endpoint: Sync Device (v1.3)
 * Enhanced sync with LAN/WAN support, deduplication, and incremental sync
 */

session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/zkteco_enhanced.php';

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
$syncType = $_POST['sync_type'] ?? 'manual'; // manual, auto_poll, scheduled

$db = new Database();
$conn = $db->connect();

try {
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
    
    // Connect to device
    $connectionStart = microtime(true);
    if (!$zk->connect()) {
        // Log failed sync
        $logStmt = $conn->prepare("INSERT INTO sync_logs 
            (device_id, sync_time, records_synced, status, sync_type, error_message) 
            VALUES (:device_id, NOW(), 0, 'failed', :sync_type, :error_message)");
        
        $logStmt->execute([
            ':device_id' => $deviceId,
            ':sync_type' => $syncType,
            ':error_message' => 'Connection failed: ' . $zk->getLastError()
        ]);
        
        // Log connection attempt
        $connLogStmt = $conn->prepare("INSERT INTO device_connection_log 
            (device_id, connection_type, connection_mode, connection_status, error_message)
            VALUES (:device_id, 'sync', :mode, 'failed', :error_message)");
        
        $connLogStmt->execute([
            ':device_id' => $deviceId,
            ':mode' => $connection_mode,
            ':error_message' => $zk->getLastError()
        ]);
        
        echo json_encode([
            'success' => false,
            'message' => 'Failed to connect to device: ' . $device['device_name'] . '. Error: ' . $zk->getLastError()
        ]);
        exit();
    }
    
    $connectionTime = round((microtime(true) - $connectionStart) * 1000);
    
    // Get last sync timestamp for incremental sync
    $lastSyncTime = $device['last_sync'] ?? null;
    
    // Get attendance logs from device (with incremental support)
    $attendanceLogs = $zk->getAttendance($lastSyncTime);
    $zk->disconnect();
    
    // Log successful connection
    $connLogStmt = $conn->prepare("INSERT INTO device_connection_log 
        (device_id, connection_type, connection_mode, connection_status, response_time)
        VALUES (:device_id, 'sync', :mode, 'success', :response_time)");
    
    $connLogStmt->execute([
        ':device_id' => $deviceId,
        ':mode' => $connection_mode,
        ':response_time' => $connectionTime
    ]);
    
    if (empty($attendanceLogs)) {
        // Log successful sync with 0 records
        $logStmt = $conn->prepare("INSERT INTO sync_logs 
            (device_id, sync_time, records_synced, status, sync_type, total_records_processed, new_records, duplicate_records) 
            VALUES (:device_id, NOW(), 0, 'success', :sync_type, 0, 0, 0)");
        
        $logStmt->execute([
            ':device_id' => $deviceId,
            ':sync_type' => $syncType
        ]);
        
        // Update device last sync and poll time
        $updateDeviceStmt = $conn->prepare("UPDATE device_config 
            SET last_sync = NOW(), last_poll_time = NOW(), connection_status = 'connected' 
            WHERE id = :id");
        $updateDeviceStmt->execute([':id' => $deviceId]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Sync completed successfully. No new attendance records found on device.',
            'records_synced' => 0,
            'new_records' => 0,
            'duplicates' => 0,
            'last_sync' => date('M d, Y h:i A')
        ]);
        exit();
    }
    
    $totalProcessed = count($attendanceLogs);
    $newRecords = 0;
    $duplicates = 0;
    $errors = [];
    
    // Begin transaction for data integrity
    $conn->beginTransaction();
    
    foreach ($attendanceLogs as $log) {
        try {
            // Find employee by biometric ID (UID from device)
            $empStmt = $conn->prepare("SELECT id, employee_id, name FROM employees WHERE biometric_id = :biometric_id");
            $empStmt->execute([':biometric_id' => $log['uid']]);
            $employee = $empStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$employee) {
                $errors[] = "No employee found for biometric ID: " . $log['uid'];
                continue;
            }
            
            $attendanceDate = date('Y-m-d', strtotime($log['timestamp']));
            $timestamp = $log['timestamp'];
            
            // Generate unique hash for deduplication
            $recordHash = ZKTecoEnhanced::generateRecordHash($log['uid'], $timestamp, $log['state']);
            
            // Check if exact record already exists (deduplication)
            $hashCheckStmt = $conn->prepare("SELECT id FROM attendance_logs 
                WHERE employee_id = :employee_id 
                AND attendance_date = :attendance_date 
                AND (check_in = :timestamp OR check_out = :timestamp)");
            
            $hashCheckStmt->execute([
                ':employee_id' => $employee['employee_id'],
                ':attendance_date' => $attendanceDate,
                ':timestamp' => $timestamp
            ]);
            
            if ($hashCheckStmt->fetch()) {
                $duplicates++;
                continue; // Skip duplicate
            }
            
            // Check if record exists for this date
            $checkStmt = $conn->prepare("SELECT * FROM attendance_logs 
                WHERE employee_id = :employee_id 
                AND attendance_date = :attendance_date 
                LIMIT 1");
            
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
                        SET check_in = :timestamp, 
                            sync_source = :sync_source,
                            raw_data = :raw_data
                        WHERE id = :id");
                    
                    $updateStmt->execute([
                        ':timestamp' => $timestamp,
                        ':sync_source' => $syncType,
                        ':raw_data' => $log['raw_record'] ?? null,
                        ':id' => $existingRecord['id']
                    ]);
                    
                    $newRecords++;
                    
                } else if (empty($existingRecord['check_out']) && strtotime($timestamp) > strtotime($existingRecord['check_in'])) {
                    // Second entry - set as check-out and calculate hours
                    $workHours = calculateWorkHours($existingRecord['check_in'], $timestamp);
                    $status = getAttendanceStatus($existingRecord['check_in'], $workHours);
                    
                    $updateStmt = $conn->prepare("UPDATE attendance_logs 
                        SET check_out = :check_out, 
                            work_hours = :work_hours,
                            status = :status,
                            sync_source = :sync_source
                        WHERE id = :id");
                    
                    $updateStmt->execute([
                        ':check_out' => $timestamp,
                        ':work_hours' => $workHours,
                        ':status' => $status,
                        ':sync_source' => $syncType,
                        ':id' => $existingRecord['id']
                    ]);
                    
                    $newRecords++;
                } else {
                    $duplicates++;
                }
                
            } else {
                // Create new record with check-in
                $status = getAttendanceStatus($timestamp, 0);
                
                $insertStmt = $conn->prepare("INSERT INTO attendance_logs 
                    (employee_id, biometric_id, check_in, attendance_date, status, device_id, sync_source, raw_data) 
                    VALUES (:employee_id, :biometric_id, :check_in, :attendance_date, :status, :device_id, :sync_source, :raw_data)");
                
                $insertStmt->execute([
                    ':employee_id' => $employee['employee_id'],
                    ':biometric_id' => $log['uid'],
                    ':check_in' => $timestamp,
                    ':attendance_date' => $attendanceDate,
                    ':status' => $status,
                    ':device_id' => $deviceId,
                    ':sync_source' => $syncType,
                    ':raw_data' => $log['raw_record'] ?? null
                ]);
                
                $newRecords++;
            }
            
        } catch (PDOException $e) {
            $errors[] = "Error processing log for UID " . $log['uid'] . ": " . $e->getMessage();
        }
    }
    
    // Commit transaction
    $conn->commit();
    
    // Update device last sync, poll time, and connection status
    $updateDeviceStmt = $conn->prepare("UPDATE device_config 
        SET last_sync = NOW(), last_poll_time = NOW(), connection_status = 'connected' 
        WHERE id = :id");
    $updateDeviceStmt->execute([':id' => $deviceId]);
    
    // Log sync operation
    $logStmt = $conn->prepare("INSERT INTO sync_logs 
        (device_id, sync_time, records_synced, status, sync_type, error_message, 
         total_records_processed, new_records, duplicate_records) 
        VALUES (:device_id, NOW(), :records_synced, :status, :sync_type, :error_message, 
                :total_processed, :new_records, :duplicates)");
    
    $logStmt->execute([
        ':device_id' => $deviceId,
        ':records_synced' => $newRecords,
        ':status' => empty($errors) ? 'success' : 'partial',
        ':sync_type' => $syncType,
        ':error_message' => empty($errors) ? null : implode('; ', array_slice($errors, 0, 5)),
        ':total_processed' => $totalProcessed,
        ':new_records' => $newRecords,
        ':duplicates' => $duplicates
    ]);
    
    $message = "Sync completed successfully for " . $device['device_name'] . ".";
    $message .= " Processed: $totalProcessed | New: $newRecords | Duplicates: $duplicates";
    
    if (!empty($errors)) {
        $message .= " | Errors: " . count($errors);
    }
    
    echo json_encode([
        'success' => true,
        'message' => $message,
        'records_synced' => $newRecords,
        'new_records' => $newRecords,
        'duplicates' => $duplicates,
        'total_processed' => $totalProcessed,
        'errors_count' => count($errors),
        'errors' => array_slice($errors, 0, 3), // Return first 3 errors
        'last_sync' => date('M d, Y h:i A'),
        'connection_time_ms' => $connectionTime
    ]);
    
} catch (Exception $e) {
    // Rollback transaction on error
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    
    // Log failed sync
    try {
        $logStmt = $conn->prepare("INSERT INTO sync_logs 
            (device_id, sync_time, records_synced, status, sync_type, error_message) 
            VALUES (:device_id, NOW(), 0, 'failed', :sync_type, :error_message)");
        
        $logStmt->execute([
            ':device_id' => $deviceId,
            ':sync_type' => $syncType,
            ':error_message' => $e->getMessage()
        ]);
    } catch (Exception $logError) {
        // Ignore logging error
    }
    
    echo json_encode([
        'success' => false,
        'message' => 'Sync error: ' . $e->getMessage()
    ]);
}
?>
