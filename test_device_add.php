<?php
/**
 * Test Device Addition - Debug Script
 * This script helps diagnose issues with device addition
 */

session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

if (!$conn) {
    die("Database connection failed!");
}

echo "<h2>Device Addition Debug Test</h2>";

// Test 1: Check if device_config table exists
echo "<h3>Test 1: Check device_config table</h3>";
try {
    $stmt = $conn->query("SHOW TABLES LIKE 'device_config'");
    $result = $stmt->fetch();
    if ($result) {
        echo "✓ device_config table exists<br>";
        
        // Show table structure
        $stmt = $conn->query("DESCRIBE device_config");
        $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo "<strong>Table structure:</strong><br>";
        echo "<ul>";
        foreach ($columns as $col) {
            echo "<li>{$col['Field']} ({$col['Type']}) - Null: {$col['Null']}, Default: {$col['Default']}</li>";
        }
        echo "</ul>";
    } else {
        echo "✗ device_config table does NOT exist<br>";
    }
} catch (PDOException $e) {
    echo "✗ Error checking table: " . $e->getMessage() . "<br>";
}

// Test 2: Check current devices
echo "<h3>Test 2: Current devices in database</h3>";
try {
    $stmt = $conn->query("SELECT * FROM device_config ORDER BY id DESC");
    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($devices) > 0) {
        echo "Found " . count($devices) . " device(s):<br>";
        echo "<table border='1' cellpadding='5'>";
        echo "<tr><th>ID</th><th>Name</th><th>IP</th><th>Port</th><th>Active</th><th>Created</th></tr>";
        foreach ($devices as $device) {
            echo "<tr>";
            echo "<td>{$device['id']}</td>";
            echo "<td>{$device['device_name']}</td>";
            echo "<td>{$device['device_ip']}</td>";
            echo "<td>{$device['device_port']}</td>";
            echo "<td>" . ($device['is_active'] ? 'Yes' : 'No') . "</td>";
            echo "<td>{$device['created_at']}</td>";
            echo "</tr>";
        }
        echo "</table>";
    } else {
        echo "No devices found in database.<br>";
    }
} catch (PDOException $e) {
    echo "✗ Error fetching devices: " . $e->getMessage() . "<br>";
}

// Test 3: Test adding a device
echo "<h3>Test 3: Test device insertion</h3>";
if (isset($_POST['test_add'])) {
    try {
        $testName = "TEST-DEVICE-" . time();
        $stmt = $conn->prepare("INSERT INTO device_config 
            (device_name, device_location, device_ip, device_port, connection_mode, 
             connection_timeout, auto_sync_enabled, polling_interval, is_active) 
            VALUES (:name, :location, :ip, :port, :mode, :timeout, :auto_sync, :interval, :active)");
        
        $result = $stmt->execute([
            ':name' => $testName,
            ':location' => 'Test Location',
            ':ip' => '192.168.1.100',
            ':port' => 4370,
            ':mode' => 'lan',
            ':timeout' => 5,
            ':auto_sync' => 0,
            ':interval' => 300,
            ':active' => 0
        ]);
        
        if ($result) {
            $lastId = $conn->lastInsertId();
            echo "✓ Test device added successfully! ID: $lastId<br>";
            echo "Device name: $testName<br>";
            echo "<a href='test_device_add.php'>Refresh to see in list</a> | ";
            echo "<a href='device_settings.php'>Go to Device Settings</a><br>";
        } else {
            echo "✗ Insert returned false<br>";
        }
    } catch (PDOException $e) {
        echo "✗ Error inserting test device: " . $e->getMessage() . "<br>";
        echo "SQL State: " . $e->getCode() . "<br>";
    }
} else {
    echo "<form method='POST'>";
    echo "<button type='submit' name='test_add'>Add Test Device</button>";
    echo "</form>";
}

// Test 4: Check session and flash messages
echo "<h3>Test 4: Session & Flash Messages</h3>";
echo "Session ID: " . session_id() . "<br>";
echo "User ID: " . ($_SESSION['user_id'] ?? 'Not set') . "<br>";
echo "Username: " . ($_SESSION['username'] ?? 'Not set') . "<br>";

if (isset($_SESSION['flash_message'])) {
    echo "<strong>Pending flash message:</strong><br>";
    echo "Type: " . ($_SESSION['flash_type'] ?? 'unknown') . "<br>";
    echo "Message: " . $_SESSION['flash_message'] . "<br>";
}

?>
<br><br>
<a href="device_settings.php">← Back to Device Settings</a>
