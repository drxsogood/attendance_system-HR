<?php
/**
 * Cron Job: Auto-Sync Devices
 * Background polling script for automatic attendance synchronization
 * 
 * Setup:
 * Add to crontab to run every minute:
 * * * * * * /usr/bin/php /path/to/attendance_system/cron/auto_sync_devices.php >> /path/to/logs/auto_sync.log 2>&1
 * 
 * Or run via web server (using wget or curl):
 * * * * * * /usr/bin/wget -O - -q -t 1 http://yoursite.com/cron/auto_sync_devices.php
 */

// Prevent direct browser access (optional - comment out if running via web)
if (php_sapi_name() !== 'cli' && !isset($_GET['cron_key'])) {
    die('Access denied. This script should be run via cron or with valid cron_key.');
}

// Set execution time limit
set_time_limit(300); // 5 minutes

// Include required files
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/zkteco_enhanced.php';

// Log function
function cronLog($message) {
    $timestamp = date('Y-m-d H:i:s');
    echo "[$timestamp] $message\n";
}

cronLog("=== Auto-Sync Devices Cron Job Started ===");

$db = new Database();
$conn = $db->connect();

try {
    // Get all active devices with auto-sync enabled
    $query = "SELECT * FROM device_config 
              WHERE is_active = 1 
              AND auto_sync_enabled = 1 
              ORDER BY id";
    
    $stmt = $conn->query($query);
    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($devices)) {
        cronLog("No devices configured for auto-sync.");
        exit(0);
    }
    
    cronLog("Found " . count($devices) . " device(s) with auto-sync enabled.");
    
    foreach ($devices as $device) {
        try {
            $deviceId = $device['id'];
            $deviceName = $device['device_name'];
            $pollingInterval = $device['polling_interval'] ?? 300;
            $lastPollTime = $device['last_poll_time'];
            
            // Check if it's time to poll this device
            if ($lastPollTime) {
                $timeSinceLastPoll = time() - strtotime($lastPollTime);
                if ($timeSinceLastPoll < $pollingInterval) {
                    cronLog("Device '$deviceName' (ID: $deviceId): Skipping - polled " . 
                           round($timeSinceLastPoll) . "s ago (interval: {$pollingInterval}s)");
                    continue;
                }
            }
            
            cronLog("Device '$deviceName' (ID: $deviceId): Starting sync...");
            
            // Initialize ZKTeco connection
            $connection_mode = $device['connection_mode'] ?? 'lan';
            $connection_timeout = $device['connection_timeout'] ?? 5;
            
            $zk = new ZKTecoEnhanced(
                $device['device_ip'], 
                $device['device_port'], 
                $connection_mode,
                $connection_timeout
            );
            
            // Connect to device
            if (!$zk->connect()) {
                cronLog("Device '$deviceName' (ID: $deviceId): Connection failed - " . $zk->getLastError());
                
                // Log failed connection
                $logStmt = $conn->prepare("INSERT INTO device_connection_log 
                    (device_id, connection_type, connection_mode, connection_status, error_message)
                    VALUES (:device_id, 'poll', :mode, 'failed', :error_message)");
                
                $logStmt->execute([
                    ':device_id' => $deviceId,
                    ':mode' => $connection_mode,
                    ':error_message' => $zk->getLastError()
                ]);
                
                // Update last poll time even on failure
                $updateStmt = $conn->prepare("UPDATE device_config 
                    SET last_poll_time = NOW(), connection_status = 'disconnected' 
                    WHERE id = :id");
                $updateStmt->execute([':id' => $deviceId]);
                
                continue;
            }
            
            // Get last sync time for incremental sync
            $lastSyncTime = $device['last_sync'] ?? null;
            
            // Get attendance logs
            $attendanceLogs = $zk->getAttendance($lastSyncTime);
            $zk->disconnect();
            
            cronLog("Device '$deviceName' (ID: $deviceId): Retrieved " . count($attendanceLogs) . " log(s)");
            
            // Log successful connection
            $connLogStmt = $conn->prepare("INSERT INTO device_connection_log 
                (device_id, connection_type, connection_mode, connection_status)
                VALUES (:device_id, 'poll', :mode, 'success')");
            
            $connLogStmt->execute([
                ':device_id' => $deviceId,
                ':mode' => $connection_mode
            ]);
            
            if (empty($attendanceLogs)) {
                // Update device status
                $updateStmt = $conn->prepare("UPDATE device_config 
                    SET last_poll_time = NOW(), connection_status = 'connected' 
                    WHERE id = :id");
                $updateStmt->execute([':id' => $deviceId]);
                
                cronLog("Device '$deviceName' (ID: $deviceId): No new records");
                continue;
            }
            
            // Process logs
            $newRecords = 0;
            $duplicates = 0;
            $errors = [];
            
            $conn->beginTransaction();
            
            foreach ($attendanceLogs as $log) {
                try {
                    // Find employee
                    $empStmt = $conn->prepare("SELECT id, employee_id FROM employees WHERE biometric_id = :biometric_id");
                    $empStmt->execute([':biometric_id' => $log['uid']]);
                    $employee = $empStmt->fetch(PDO::FETCH_ASSOC);
                    
                    if (!$employee) {
                        $errors[] = "No employee for UID: " . $log['uid'];
                        continue;
                    }
                    
                    $attendanceDate = date('Y-m-d', strtotime($log['timestamp']));
                    $timestamp = $log['timestamp'];
                    
                    // Check for duplicates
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
                        continue;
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
                    
                    if ($existingRecord && empty($existingRecord['check_in'])) {
                        // Update check-in
                        $updateStmt = $conn->prepare("UPDATE attendance_logs 
                            SET check_in = :timestamp, sync_source = 'auto_poll' 
                            WHERE id = :id");
                        $updateStmt->execute([
                            ':timestamp' => $timestamp,
                            ':id' => $existingRecord['id']
                        ]);
                        $newRecords++;
                        
                    } else if ($existingRecord && empty($existingRecord['check_out']) && 
                              strtotime($timestamp) > strtotime($existingRecord['check_in'])) {
                        // Update check-out
                        $checkIn = $existingRecord['check_in'];
                        $workHours = (strtotime($timestamp) - strtotime($checkIn)) / 3600;
                        
                        $updateStmt = $conn->prepare("UPDATE attendance_logs 
                            SET check_out = :check_out, work_hours = :work_hours, sync_source = 'auto_poll' 
                            WHERE id = :id");
                        $updateStmt->execute([
                            ':check_out' => $timestamp,
                            ':work_hours' => $workHours,
                            ':id' => $existingRecord['id']
                        ]);
                        $newRecords++;
                        
                    } else if (!$existingRecord) {
                        // Create new record
                        $insertStmt = $conn->prepare("INSERT INTO attendance_logs 
                            (employee_id, biometric_id, check_in, attendance_date, device_id, sync_source) 
                            VALUES (:employee_id, :biometric_id, :check_in, :attendance_date, :device_id, 'auto_poll')");
                        $insertStmt->execute([
                            ':employee_id' => $employee['employee_id'],
                            ':biometric_id' => $log['uid'],
                            ':check_in' => $timestamp,
                            ':attendance_date' => $attendanceDate,
                            ':device_id' => $deviceId
                        ]);
                        $newRecords++;
                    } else {
                        $duplicates++;
                    }
                    
                } catch (PDOException $e) {
                    $errors[] = "Error: " . $e->getMessage();
                }
            }
            
            $conn->commit();
            
            // Update device
            $updateStmt = $conn->prepare("UPDATE device_config 
                SET last_sync = NOW(), last_poll_time = NOW(), connection_status = 'connected' 
                WHERE id = :id");
            $updateStmt->execute([':id' => $deviceId]);
            
            // Log sync
            $logStmt = $conn->prepare("INSERT INTO sync_logs 
                (device_id, sync_time, records_synced, status, sync_type, 
                 total_records_processed, new_records, duplicate_records) 
                VALUES (:device_id, NOW(), :records_synced, :status, 'auto_poll', 
                        :total_processed, :new_records, :duplicates)");
            
            $logStmt->execute([
                ':device_id' => $deviceId,
                ':records_synced' => $newRecords,
                ':status' => empty($errors) ? 'success' : 'partial',
                ':total_processed' => count($attendanceLogs),
                ':new_records' => $newRecords,
                ':duplicates' => $duplicates
            ]);
            
            cronLog("Device '$deviceName' (ID: $deviceId): Synced $newRecords new record(s), $duplicates duplicate(s)");
            
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            cronLog("Device '$deviceName' (ID: $deviceId): Error - " . $e->getMessage());
        }
    }
    
    cronLog("=== Auto-Sync Devices Cron Job Completed ===");
    
} catch (Exception $e) {
    cronLog("Fatal error: " . $e->getMessage());
    exit(1);
}

exit(0);
?>
