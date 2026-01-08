<?php
/**
 * ZKTeco K30 Device Integration Class
 * Handles communication with ZKTeco biometric devices
 */

class ZKTeco {
    private $ip;
    private $port;
    private $socket;
    private $session_id;
    private $timeout = 5;
    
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
    
    public function __construct($ip, $port = 4370) {
        $this->ip = $ip;
        $this->port = $port;
    }
    
    /**
     * Check if sockets extension is available
     */
    public static function isSocketsAvailable() {
        return function_exists('socket_create');
    }
    
    /**
     * Connect to ZKTeco device
     */
    public function connect() {
        if (!self::isSocketsAvailable()) {
            throw new Exception("PHP Sockets extension is not enabled. Please enable it in php.ini by uncommenting 'extension=sockets'");
        }
        
        $this->socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        
        if ($this->socket === false) {
            throw new Exception("Failed to create socket: " . socket_strerror(socket_last_error()));
        }
        
        socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => $this->timeout, 'usec' => 0));
        socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, array('sec' => $this->timeout, 'usec' => 0));
        
        // Send connect command
        $command = $this->createCommand(self::CMD_CONNECT);
        $reply = $this->sendCommand($command);
        
        if ($reply) {
            $this->session_id = unpack('v', substr($reply, 4, 2))[1];
            return true;
        }
        
        return false;
    }
    
    /**
     * Disconnect from device
     */
    public function disconnect() {
        if ($this->socket) {
            $command = $this->createCommand(self::CMD_EXIT);
            $this->sendCommand($command);
            socket_close($this->socket);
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
     * Get attendance logs from device
     */
    public function getAttendance() {
        $this->disableDevice();
        
        $command = $this->createCommand(self::CMD_ATTLOG);
        $reply = $this->sendCommand($command);
        
        $this->enableDevice();
        
        if (!$reply) {
            return [];
        }
        
        return $this->parseAttendanceData($reply);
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
     * Send command to device
     */
    private function sendCommand($command) {
        $sent = @socket_sendto($this->socket, $command, strlen($command), 0, $this->ip, $this->port);
        
        if ($sent === false) {
            return false;
        }
        
        $reply = '';
        $from = '';
        $port = 0;
        
        $received = @socket_recvfrom($this->socket, $reply, 1024, 0, $from, $port);
        
        if ($received === false) {
            return false;
        }
        
        return $reply;
    }
    
    /**
     * Parse attendance data from device response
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
            
            $attendance[] = [
                'uid' => $uid,
                'timestamp' => date('Y-m-d H:i:s', $timestamp),
                'state' => $state,
                'type' => $this->getAttendanceType($state)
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
     * Test device connection
     */
    public function testConnection() {
        try {
            return $this->connect();
        } catch (Exception $e) {
            return false;
        }
    }
}
?>
