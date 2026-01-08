<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/zkteco_enhanced.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

try {
    // Check if sockets extension is available
    if (!ZKTeco::isSocketsAvailable()) {
        setFlashMessage('danger', 'PHP Sockets extension is not enabled. Please enable it in php.ini by uncommenting extension=sockets and restart your web server (Apache/Nginx).');
        header('Location: ../device_settings.php');
        exit();
    }
    
    // Get active device configuration
    $deviceQuery = "SELECT * FROM device_config WHERE is_active = 1 LIMIT 1";
    $deviceStmt = $conn->query($deviceQuery);
    $device = $deviceStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$device) {
        setFlashMessage('danger', 'No active device configured. Please configure device in settings.');
        header('Location: ../device_settings.php');
        exit();
    }
    
    // Connect to ZKTeco device
    $zk = new ZKTeco($device['device_ip'], $device['device_port']);
    
    if (!$zk->connect()) {
        setFlashMessage('danger', 'Failed to connect to device: ' . $device['device_name'] . '. Please check device IP, port, and network connection.');
        
        // Log failed sync
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status, error_message) 
                                  VALUES (NOW(), 0, 'failed', :error_message)");
        $logStmt->execute([':error_message' => 'Connection failed']);
        
        header('Location: ../device_settings.php');
        exit();
    }
    
    // Get attendance logs from device
    $attendanceLogs = $zk->getAttendance();
    $zk->disconnect();
    
    if (empty($attendanceLogs)) {
        setFlashMessage('warning', 'No new attendance records found on device.');
        
        // Log successful sync with 0 records
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status) 
                                  VALUES (NOW(), 0, 'success')");
        $logStmt->execute();
        
        header('Location: ../index.php');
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
    
    if ($syncedCount > 0) {
        $message = "Successfully synced $syncedCount attendance record(s).";
        if (!empty($errors)) {
            $message .= " Some records had errors.";
        }
        setFlashMessage('success', $message);
    } else {
        setFlashMessage('warning', 'No records were synced. ' . implode('; ', $errors));
    }
    
} catch (Exception $e) {
    // Log failed sync
    try {
        $logStmt = $conn->prepare("INSERT INTO sync_logs (sync_time, records_synced, status, error_message) 
                                  VALUES (NOW(), 0, 'failed', :error_message)");
        $logStmt->execute([':error_message' => $e->getMessage()]);
    } catch (Exception $logError) {
        // Ignore logging error
    }
    
    setFlashMessage('danger', 'Sync error: ' . $e->getMessage());
}

header('Location: ../index.php');
exit();
?>
