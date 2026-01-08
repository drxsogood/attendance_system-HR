<?php
/**
 * Enhanced ZKTeco Device Integration Class
 * Supports both LAN (local network) and WAN (internet) connectivity
 * Includes connection testing, deduplication, and comprehensive error handling
 */

class ZKTeco {
    private $ip;
    private $port;
    private $socket;
    private $session_id;
    private $timeout;
    private $connection_mode; // 'lan' or 'wan'
    private $last_error;
    private $connection_start_time;
    
    // Command constants
    const CMD_CONNECT = 1000;
    const CMD_EXIT = 1001;
    const CMD_ENABLEDEVICE = 1002;
    const CMD_DISABLEDEVICE = 1003;
    const CMD_GET_TIME = 201;
    const CMD_USERLIST = 8;
    const CMD_ATTLOG = 1;
    const CMD_CLEAR_DATA = 14;
    const CMD_CLEAR_ATTLOG = 15;
    const CMD_DELETE_USER = 18;
    const CMD_SET_USER = 8;
    const CMD_USER_WRQ = 9;
    const CMD_VERSION = 1100;
    const CMD_DEVICE_NAME = 1102;
    
    // Connection modes
    const MODE_LAN = 'lan';
    const MODE_WAN = 'wan';
    
    public function __construct($ip, $port = 4370, $connection_mode = 'lan', $timeout = 5) {
        $this->ip = $ip;
        $this->port = $port;
        $this->connection_mode = $connection_mode;
        $this->timeout = $timeout;
        $this->last_error = null;
    }
    
    /**
     * Check if sockets extension is available
     */
    public static function isSocketsAvailable() {
        return function_exists('socket_create');
    }
    
    /**
     * Get last error message
     */
    public function getLastError() {
        return $this->last_error;
    }
    
    /**
     * Get connection response time in milliseconds
     */
    public function getResponseTime() {
        if ($this->connection_start_time) {
            return round((microtime(true) - $this->connection_start_time) * 1000);
        }
        return null;
    }
    
    /**
     * Test connection to device
     * Returns array with status and details
     */
    public function testConnection() {
        $this->connection_start_time = microtime(true);
        
        $result = [
            'success' => false,
            'message' => '',
            'response_time' => null,
            'device_info' => null,
            'connection_mode' => $this->connection_mode
        ];
        
        try {
            if (!self::isSocketsAvailable()) {
                throw new Exception("PHP Sockets extension is not enabled. Please enable it in php.ini");
            }
            
            // Test basic connectivity
            if ($this->connection_mode === self::MODE_WAN) {
                // For WAN, check if IP is reachable
                if (!$this->isIpReachable($this->ip, $this->port)) {
                    throw new Exception("Device is not reachable via WAN. Check IP address, port, and firewall settings.");
                }
            }
            
            // Try to connect
            if ($this->connect()) {
                $result['success'] = true;
                $result['message'] = "Connection successful via " . strtoupper($this->connection_mode);
                $result['response_time'] = $this->getResponseTime();
                
                // Try to get device info
                try {
                    $result['device_info'] = $this->getDeviceInfo();
                } catch (Exception $e) {
                    // Device info not critical
                }
                
                $this->disconnect();
            } else {
                throw new Exception("Failed to establish connection with device");
            }
            
        } catch (Exception $e) {
            $result['success'] = false;
            $result['message'] = $e->getMessage();
            $this->last_error = $e->getMessage();
        }
        
        return $result;
    }
    
    /**
     * Check if IP is reachable (for WAN connections)
     */
    private function isIpReachable($ip, $port, $timeout = 3) {
        $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return false;
        }
        
        socket_set_nonblock($socket);
        @socket_connect($socket, $ip, $port);
        socket_set_block($socket);
        
        $read = [$socket];
        $write = [$socket];
        $except = [$socket];
        
        $result = socket_select($read, $write, $except, $timeout);
        socket_close($socket);
        
        return $result !== false && $result > 0;
    }
    
    /**
     * Connect to ZKTeco device
     */
    public function connect() {
        if (!self::isSocketsAvailable()) {
            throw new Exception("PHP Sockets extension is not enabled");
        }
        
        $this->socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        
        if ($this->socket === false) {
            $error = socket_strerror(socket_last_error());
            $this->last_error = "Failed to create socket: " . $error;
            throw new Exception($this->last_error);
        }
        
        // Set timeout options
        socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, 
            array('sec' => $this->timeout, 'usec' => 0));
        socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, 
            array('sec' => $this->timeout, 'usec' => 0));
        
        // For WAN connections, may need to adjust buffer sizes
        if ($this->connection_mode === self::MODE_WAN) {
            socket_set_option($this->socket, SOL_SOCKET, SO_RCVBUF, 65535);
            socket_set_option($this->socket, SOL_SOCKET, SO_SNDBUF, 65535);
        }
        
        // Send connect command
        $command = $this->createCommand(self::CMD_CONNECT);
        $reply = $this->sendCommand($command);
        
        if ($reply) {
            $this->session_id = unpack('v', substr($reply, 4, 2))[1];
            return true;
        }
        
        $this->last_error = "No response from device";
        return false;
    }
    
    /**
     * Disconnect from device
     */
    public function disconnect() {
        if ($this->socket) {
            try {
                $command = $this->createCommand(self::CMD_EXIT);
                $this->sendCommand($command);
            } catch (Exception $e) {
                // Ignore disconnect errors
            }
            socket_close($this->socket);
            $this->socket = null;
        }
    }
    
    /**
     * Disable device (for data operations)
     */
    public function disableDevice() {
        $command = $this->createCommand(self::CMD_DISABLEDEVICE);
        return $this->sendCommand($command) !== false;
    }
    
    /**
     * Enable device
     */
    public function enableDevice() {
        $command = $this->createCommand(self::CMD_ENABLEDEVICE);
        return $this->sendCommand($command) !== false;
    }
    
    /**
     * Get device information
     */
    public function getDeviceInfo() {
        try {
            $info = [];
            
            // Try to get device version
            $versionCmd = $this->createCommand(self::CMD_VERSION);
            $versionReply = $this->sendCommand($versionCmd);
            if ($versionReply && strlen($versionReply) > 8) {
                $info['version'] = trim(substr($versionReply, 8));
            }
            
            return $info;
        } catch (Exception $e) {
            return null;
        }
    }
    
    /**
     * Get attendance logs from device with optional filtering
     * @param string $since_timestamp - Optional: Get logs after this timestamp (Y-m-d H:i:s)
     */
    public function getAttendance($since_timestamp = null) {
        $this->disableDevice();
        
        $command = $this->createCommand(self::CMD_ATTLOG);
        $reply = $this->sendCommand($command);
        
        $this->enableDevice();
        
        if (!$reply) {
            return [];
        }
        
        $logs = $this->parseAttendanceData($reply);
        
        // Filter by timestamp if provided
        if ($since_timestamp && !empty($logs)) {
            $since_time = strtotime($since_timestamp);
            $logs = array_filter($logs, function($log) use ($since_time) {
                return strtotime($log['timestamp']) > $since_time;
            });
        }
        
        return array_values($logs); // Re-index array
    }
    
    /**
     * Get user list from device
     */
    public function getUsers() {
        $this->disableDevice();
        
        $command = $this->createCommand(self::CMD_USERLIST);
        $reply = $this->sendCommand($command);
        
        $this->enableDevice();
        
        if (!$reply) {
            return [];
        }
        
        return $this->parseUserData($reply);
    }
    
    /**
     * Set user on device (for biometric enrollment)
     */
    public function setUser($uid, $name, $password = '', $privilege = 0, $enabled = 1) {
        $this->disableDevice();
        
        // Prepare user data
        $userData = pack('v', $uid);
        $userData .= pack('C', $privilege);
        $userData .= $password . str_repeat("\x00", 8 - strlen($password));
        $userData .= $name . str_repeat("\x00", 28 - strlen($name));
        $userData .= pack('C', 0); // card number
        $userData .= pack('C', $enabled);
        
        $command = $this->createCommand(self::CMD_SET_USER, $userData);
        $reply = $this->sendCommand($command);
        
        $this->enableDevice();
        
        return $reply !== false;
    }
    
    /**
     * Delete user from device
     */
    public function deleteUser($uid) {
        $this->disableDevice();
        
        $userData = pack('v', $uid);
        $command = $this->createCommand(self::CMD_DELETE_USER, $userData);
        $reply = $this->sendCommand($command);
        
        $this->enableDevice();
        
        return $reply !== false;
    }
    
    /**
     * Create command packet
     */
    private function createCommand($command, $data = '') {
        $packet = pack('v', $command);
        $packet .= pack('v', 0); // checksum placeholder
        $packet .= pack('v', $this->session_id ?? 0);
        $packet .= pack('v', 0); // reply number
        $packet .= $data;
        
        // Calculate checksum
        $checksum = 0;
        for ($i = 0; $i < strlen($packet); $i++) {
            $checksum += ord($packet[$i]);
        }
        $checksum = $checksum % 65536;
        
        // Replace checksum
        $packet = substr_replace($packet, pack('v', $checksum), 2, 2);
        
        return $packet;
    }
    
    /**
     * Send command to device with retry logic
     */
    private function sendCommand($command, $retries = 2) {
        $attempt = 0;
        
        while ($attempt < $retries) {
            $sent = @socket_sendto($this->socket, $command, strlen($command), 0, 
                                   $this->ip, $this->port);
            
            if ($sent === false) {
                $attempt++;
                if ($attempt < $retries) {
                    usleep(100000); // Wait 100ms before retry
                    continue;
                }
                $this->last_error = "Failed to send command: " . socket_strerror(socket_last_error($this->socket));
                return false;
            }
            
            $reply = '';
            $from = '';
            $port = 0;
            
            $received = @socket_recvfrom($this->socket, $reply, 8192, 0, $from, $port);
            
            if ($received === false) {
                $attempt++;
                if ($attempt < $retries) {
                    usleep(100000); // Wait 100ms before retry
                    continue;
                }
                $this->last_error = "No response from device (timeout)";
                return false;
            }
            
            return $reply;
        }
        
        return false;
    }
    
    /**
     * Parse attendance data from device response with enhanced structure
     */
    private function parseAttendanceData($data) {
        $attendance = [];
        
        // Skip header (first 8 bytes)
        $offset = 8;
        $recordSize = 40; // Size of each attendance record
        
        while ($offset + $recordSize <= strlen($data)) {
            $record = substr($data, $offset, $recordSize);
            
            // Parse record
            $uid = unpack('v', substr($record, 0, 2))[1];
            $timestamp = unpack('V', substr($record, 4, 4))[1];
            $state = ord(substr($record, 8, 1));
            $verifyType = ord(substr($record, 24, 1)) ?? 0;
            
            $attendance[] = [
                'uid' => $uid,
                'timestamp' => date('Y-m-d H:i:s', $timestamp),
                'state' => $state,
                'type' => $this->getAttendanceType($state),
                'verify_type' => $this->getVerifyType($verifyType),
                'raw_record' => base64_encode($record) // Store raw data for debugging
            ];
            
            $offset += $recordSize;
        }
        
        return $attendance;
    }
    
    /**
     * Parse user data from device response
     */
    private function parseUserData($data) {
        $users = [];
        
        // Skip header
        $offset = 8;
        $recordSize = 72; // Size of each user record
        
        while ($offset + $recordSize <= strlen($data)) {
            $record = substr($data, $offset, $recordSize);
            
            $uid = unpack('v', substr($record, 0, 2))[1];
            $privilege = ord(substr($record, 2, 1));
            $name = rtrim(substr($record, 11, 28), "\x00");
            
            $users[] = [
                'uid' => $uid,
                'name' => $name,
                'privilege' => $privilege
            ];
            
            $offset += $recordSize;
        }
        
        return $users;
    }
    
    /**
     * Get attendance type description
     */
    private function getAttendanceType($state) {
        $types = [
            0 => 'Check In',
            1 => 'Check Out',
            2 => 'Break Out',
            3 => 'Break In',
            4 => 'Overtime In',
            5 => 'Overtime Out'
        ];
        
        return $types[$state] ?? 'Unknown';
    }
    
    /**
     * Get verification type description
     */
    private function getVerifyType($type) {
        $types = [
            0 => 'Password',
            1 => 'Fingerprint',
            2 => 'Card',
            3 => 'Face',
            15 => 'Other'
        ];
        
        return $types[$type] ?? 'Unknown';
    }
    
    /**
     * Generate unique hash for attendance record (for deduplication)
     */
    public static function generateRecordHash($uid, $timestamp, $state) {
        return md5($uid . '|' . $timestamp . '|' . $state);
    }
}

/**
 * Backwards/compat alias used by v1.3 endpoints.
 * Some files instantiate ZKTecoEnhanced (while this library defines ZKTeco).
 */
if (!class_exists('ZKTecoEnhanced')) {
    class ZKTecoEnhanced extends ZKTeco {}
}
?>
