<?php
/**
 * Device Service Client
 * PHP client for communicating with Python Device Service
 */

class DeviceServiceClient {
    private $baseUrl;
    private $apiSecret;
    private $timeout;
    
    public function __construct($baseUrl = 'http://localhost:5000', $apiSecret = '', $timeout = 30) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiSecret = $apiSecret;
        $this->timeout = $timeout;
    }
    
    /**
     * Make HTTP request to device service
     */
    private function request($endpoint, $method = 'GET', $data = null) {
        $url = $this->baseUrl . $endpoint;
        
        $ch = curl_init();
        
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        
        // Set headers
        $headers = ['Content-Type: application/json'];
        if (!empty($this->apiSecret)) {
            $headers[] = 'Authorization: Bearer ' . $this->apiSecret;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        // Set method and data
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($data !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        } elseif ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            if ($data !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        
        curl_close($ch);
        
        if ($error) {
            throw new Exception("Device Service request failed: " . $error);
        }
        
        $result = json_decode($response, true);
        
        if ($httpCode >= 400) {
            throw new Exception(
                $result['error'] ?? 'Device Service error: ' . $httpCode
            );
        }
        
        return $result;
    }
    
    /**
     * Check device service health
     */
    public function healthCheck() {
        try {
            $result = $this->request('/health');
            return [
                'success' => true,
                'status' => $result['status'] ?? 'unknown',
                'timestamp' => $result['timestamp'] ?? null,
                'zkteco_available' => $result['zkteco_available'] ?? false
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Test device connection
     */
    public function testDevice($deviceIp, $devicePort = 4370, $connectionMode = 'lan') {
        try {
            $data = [
                'device_ip' => $deviceIp,
                'device_port' => $devicePort,
                'connection_mode' => $connectionMode
            ];
            
            $result = $this->request('/api/device/test', 'POST', $data);
            
            return [
                'success' => $result['success'] ?? false,
                'error' => $result['error'] ?? null,
                'response_time_ms' => $result['response_time_ms'] ?? null,
                'timestamp' => $result['timestamp'] ?? null
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Get users from device
     */
    public function getDeviceUsers($deviceId) {
        try {
            $result = $this->request('/api/device/users?device_id=' . $deviceId);
            
            return [
                'success' => true,
                'users' => $result['users'] ?? [],
                'count' => $result['count'] ?? 0
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'users' => [],
                'count' => 0
            ];
        }
    }
    
    /**
     * Get attendance logs from device
     */
    public function getDeviceAttendance($deviceId) {
        try {
            $result = $this->request('/api/device/attendance?device_id=' . $deviceId);
            
            return [
                'success' => true,
                'attendance' => $result['attendance'] ?? [],
                'count' => $result['count'] ?? 0
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'attendance' => [],
                'count' => 0
            ];
        }
    }
    
    /**
     * Get sync queue status
     */
    public function getSyncStatus() {
        try {
            $result = $this->request('/api/sync/status');
            
            return [
                'success' => true,
                'queue_status' => $result['queue_status'] ?? [],
                'worker_running' => $result['worker_running'] ?? false
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Trigger manual sync
     */
    public function triggerSync() {
        try {
            $result = $this->request('/api/sync/trigger', 'POST');
            
            return [
                'success' => true,
                'message' => $result['message'] ?? 'Sync triggered'
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Queue enrollment operation
     * This adds to database queue, device service will process automatically
     */
    public function queueEnrollment($conn, $deviceId, $employeeId, $biometricId, $templateId, $employeeName, $fingerIndex = 0) {
        try {
            $payload = json_encode([
                'template_id' => $templateId,
                'name' => $employeeName,
                'finger_index' => $fingerIndex
            ]);
            
            $stmt = $conn->prepare("
                INSERT INTO device_sync_queue 
                    (device_id, employee_id, biometric_id, operation_type, command_payload, priority)
                VALUES 
                    (:device_id, :employee_id, :biometric_id, 'add', :payload, 5)
            ");
            
            $result = $stmt->execute([
                ':device_id' => $deviceId,
                ':employee_id' => $employeeId,
                ':biometric_id' => $biometric_id,
                ':payload' => $payload
            ]);
            
            return [
                'success' => $result,
                'queue_id' => $conn->lastInsertId()
            ];
            
        } catch (PDOException $e) {
            return [
                'success' => false,
                'error' => 'Database error: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Queue update operation
     */
    public function queueUpdate($conn, $deviceId, $employeeId, $biometricId, $templateId, $employeeName, $fingerIndex = 0) {
        try {
            $payload = json_encode([
                'template_id' => $templateId,
                'name' => $employeeName,
                'finger_index' => $fingerIndex
            ]);
            
            $stmt = $conn->prepare("
                INSERT INTO device_sync_queue 
                    (device_id, employee_id, biometric_id, operation_type, command_payload, priority)
                VALUES 
                    (:device_id, :employee_id, :biometric_id, 'update', :payload, 5)
            ");
            
            $result = $stmt->execute([
                ':device_id' => $deviceId,
                ':employee_id' => $employeeId,
                ':biometric_id' => $biometric_id,
                ':payload' => $payload
            ]);
            
            return [
                'success' => $result,
                'queue_id' => $conn->lastInsertId()
            ];
            
        } catch (PDOException $e) {
            return [
                'success' => false,
                'error' => 'Database error: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Queue delete operation
     */
    public function queueDelete($conn, $deviceId, $employeeId, $biometricId) {
        try {
            $payload = json_encode([
                'employee_id' => $employeeId
            ]);
            
            $stmt = $conn->prepare("
                INSERT INTO device_sync_queue 
                    (device_id, employee_id, biometric_id, operation_type, command_payload, priority)
                VALUES 
                    (:device_id, :employee_id, :biometric_id, 'delete', :payload, 5)
            ");
            
            $result = $stmt->execute([
                ':device_id' => $deviceId,
                ':employee_id' => $employeeId,
                ':biometric_id' => $biometric_id,
                ':payload' => $payload
            ]);
            
            return [
                'success' => $result,
                'queue_id' => $conn->lastInsertId()
            ];
            
        } catch (PDOException $e) {
            return [
                'success' => false,
                'error' => 'Database error: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Check if device service is available
     */
    public function isAvailable() {
        $health = $this->healthCheck();
        return $health['success'] && $health['status'] === 'healthy';
    }
}
?>
