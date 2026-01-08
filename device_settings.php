<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/zkteco_enhanced.php';

requireLogin();

// Prevent page caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

$db = new Database();
$conn = $db->connect();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action == 'add_device') {
        try {
            $device_name = sanitize($_POST['device_name']);
            $device_location = sanitize($_POST['device_location'] ?? '');
            $device_ip = sanitize($_POST['device_ip']);
            $device_port = (int)$_POST['device_port'];
            $connection_mode = sanitize($_POST['connection_mode']);
            $connection_timeout = (int)($_POST['connection_timeout'] ?? 5);
            $auto_sync_enabled = isset($_POST['auto_sync_enabled']) ? 1 : 0;
            $polling_interval = (int)($_POST['polling_interval'] ?? 300);
            $is_active = isset($_POST['is_active']) ? 1 : 0;
            
            // Validate connection mode
            if (!in_array($connection_mode, ['lan', 'wan'])) {
                throw new Exception("Invalid connection mode");
            }
            
            // If setting as active, deactivate other devices first
            if ($is_active) {
                $deactivateStmt = $conn->prepare("UPDATE device_config SET is_active = 0");
                $deactivateStmt->execute();
            }
            
            $stmt = $conn->prepare("INSERT INTO device_config 
                (device_name, device_location, device_ip, device_port, connection_mode, 
                 connection_timeout, auto_sync_enabled, polling_interval, is_active) 
                VALUES (:name, :location, :ip, :port, :mode, :timeout, :auto_sync, :interval, :active)");
            
            $stmt->execute([
                ':name' => $device_name,
                ':location' => $device_location,
                ':ip' => $device_ip,
                ':port' => $device_port,
                ':mode' => $connection_mode,
                ':timeout' => $connection_timeout,
                ':auto_sync' => $auto_sync_enabled,
                ':interval' => $polling_interval,
                ':active' => $is_active
            ]);
            
            $newDeviceId = $conn->lastInsertId();
            setFlashMessage('success', 'Device added successfully! Device ID: ' . $newDeviceId);
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error adding device: ' . $e->getMessage());
        } catch (Exception $e) {
            setFlashMessage('danger', $e->getMessage());
        }
        
        // Redirect with timestamp to prevent caching
        header('Location: device_settings.php?refresh=' . time());
        exit();
    }
    
    if ($action == 'update_device') {
        try {
            $device_id = (int)$_POST['device_id'];
            $device_name = sanitize($_POST['device_name']);
            $device_location = sanitize($_POST['device_location'] ?? '');
            $device_ip = sanitize($_POST['device_ip']);
            $device_port = (int)$_POST['device_port'];
            $connection_mode = sanitize($_POST['connection_mode']);
            $connection_timeout = (int)($_POST['connection_timeout'] ?? 5);
            $auto_sync_enabled = isset($_POST['auto_sync_enabled']) ? 1 : 0;
            $polling_interval = (int)($_POST['polling_interval'] ?? 300);
            $is_active = isset($_POST['is_active']) ? 1 : 0;
            
            // Validate connection mode
            if (!in_array($connection_mode, ['lan', 'wan'])) {
                throw new Exception("Invalid connection mode");
            }
            
            // If setting as active, deactivate other devices first
            if ($is_active) {
                $deactivateStmt = $conn->prepare("UPDATE device_config SET is_active = 0 WHERE id != :id");
                $deactivateStmt->execute([':id' => $device_id]);
            }
            
            $stmt = $conn->prepare("UPDATE device_config SET 
                device_name = :name,
                device_location = :location,
                device_ip = :ip,
                device_port = :port,
                connection_mode = :mode,
                connection_timeout = :timeout,
                auto_sync_enabled = :auto_sync,
                polling_interval = :interval,
                is_active = :active
                WHERE id = :id");
            
            $stmt->execute([
                ':name' => $device_name,
                ':location' => $device_location,
                ':ip' => $device_ip,
                ':port' => $device_port,
                ':mode' => $connection_mode,
                ':timeout' => $connection_timeout,
                ':auto_sync' => $auto_sync_enabled,
                ':interval' => $polling_interval,
                ':active' => $is_active,
                ':id' => $device_id
            ]);
            
            setFlashMessage('success', 'Device updated successfully! Device ID: ' . $device_id);
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error updating device: ' . $e->getMessage());
        } catch (Exception $e) {
            setFlashMessage('danger', $e->getMessage());
        }
        
        // Redirect with timestamp to prevent caching
        header('Location: device_settings.php?refresh=' . time());
        exit();
    }
}

// Get all devices with health summary
$devicesQuery = "SELECT * FROM v_device_health_summary ORDER BY id DESC";
try {
    $devicesStmt = $conn->query($devicesQuery);
    $devices = $devicesStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Fallback to basic query if view doesn't exist
    $devicesQuery = "SELECT * FROM device_config ORDER BY id DESC";
    try {
        $devicesStmt = $conn->query($devicesQuery);
        $devices = $devicesStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e2) {
        // Last resort: ensure we have at least empty array
        $devices = [];
        error_log('Error fetching devices: ' . $e2->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ZKTeco Device Management v1.3</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        /* Connection Status Indicators */
        .connection-status {
            display: inline-flex;
            align-items: center;
            padding: 4px 12px;
            border-radius: 16px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .connection-status.connected {
            background: linear-gradient(135deg, #d4edda 0%, #c3e6cb 100%);
            color: #155724;
            box-shadow: 0 2px 4px rgba(21, 87, 36, 0.2);
        }
        
        .connection-status.disconnected {
            background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%);
            color: #721c24;
            box-shadow: 0 2px 4px rgba(114, 28, 36, 0.2);
        }
        
        .connection-status.testing {
            background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%);
            color: #856404;
            box-shadow: 0 2px 4px rgba(133, 100, 4, 0.2);
        }
        
        .connection-status-icon {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            margin-right: 6px;
            display: inline-block;
        }
        
        .connection-status.connected .connection-status-icon {
            background: #28a745;
            box-shadow: 0 0 6px #28a745;
            animation: pulse-green 2s infinite;
        }
        
        .connection-status.disconnected .connection-status-icon {
            background: #dc3545;
        }
        
        .connection-status.testing .connection-status-icon {
            background: #ffc107;
            animation: blink 1s infinite;
        }
        
        @keyframes blink {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.3; }
        }
        
        @keyframes pulse-green {
            0%, 100% { box-shadow: 0 0 6px #28a745; }
            50% { box-shadow: 0 0 12px #28a745; }
        }
        
        /* Connection Mode Badge */
        .mode-badge {
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .mode-badge.lan {
            background: #e3f2fd;
            color: #1565c0;
            border: 1px solid #90caf9;
        }
        
        .mode-badge.wan {
            background: #f3e5f5;
            color: #6a1b9a;
            border: 1px solid #ce93d8;
        }
        
        /* Auto-sync indicator */
        .auto-sync-badge {
            padding: 3px 8px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: 600;
        }
        
        .auto-sync-badge.enabled {
            background: #d4edda;
            color: #155724;
        }
        
        .auto-sync-badge.disabled {
            background: #f8f9fa;
            color: #6c757d;
        }
        
        /* Action buttons */
        .device-actions {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }
        
        .btn-action {
            min-width: 85px;
            font-size: 13px;
        }
        
        /* Loading overlay */
        .loading-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.7);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        
        .loading-overlay.active {
            display: flex;
        }
        
        .loading-content {
            background: white;
            padding: 40px;
            border-radius: 12px;
            text-align: center;
            box-shadow: 0 10px 40px rgba(0,0,0,0.3);
        }
        
        .spinner-border {
            width: 3.5rem;
            height: 3.5rem;
        }
        
        /* Stats cards */
        .stats-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }
        
        .stats-card h6 {
            opacity: 0.9;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        
        .stats-card .value {
            font-size: 32px;
            font-weight: 700;
        }
        
        .device-info-box {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 15px;
        }
        
        .device-info-box .info-label {
            font-size: 11px;
            color: #6c757d;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 5px;
        }
        
        .device-info-box .info-value {
            font-size: 14px;
            font-weight: 600;
            color: #343a40;
        }
    </style>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    
    <!-- Loading Overlay -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="loading-content">
            <div class="spinner-border text-primary mb-3" role="status">
                <span class="sr-only">Loading...</span>
            </div>
            <h5 id="loadingMessage">Processing...</h5>
            <p class="text-muted mb-0" id="loadingSubtext">Please wait...</p>
        </div>
    </div>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-10 ml-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2">
                        <i class="fas fa-server"></i> ZKTeco Device Management
                        <span class="badge badge-info ml-2">v1.3</span>
                    </h1>
                    <button class="btn btn-primary" data-toggle="modal" data-target="#addDeviceModal">
                        <i class="fas fa-plus"></i> Add New Device
                    </button>
                </div>

                <?php
                $flash = getFlashMessage();
                if ($flash):
                ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show" role="alert">
                    <i class="fas fa-<?php echo $flash['type'] == 'success' ? 'check-circle' : 'exclamation-triangle'; ?>"></i>
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- Alert container for dynamic messages -->
                <div id="alertContainer"></div>

                <!-- Device List -->
                <div class="card shadow-sm">
                    <div class="card-header bg-gradient-primary text-white">
                        <h5 class="mb-0"><i class="fas fa-list"></i> Configured Devices</h5>
                    </div>
                    <div class="card-body">
                        <?php if (empty($devices)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-server fa-4x text-muted mb-3"></i>
                            <h5 class="text-muted">No devices configured</h5>
                            <p class="text-muted">Click "Add New Device" to get started</p>
                        </div>
                        <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Device Details</th>
                                        <th>Connection</th>
                                        <th>Mode</th>
                                        <th>Status</th>
                                        <th>Auto-Sync</th>
                                        <th>Last Sync</th>
                                        <th>Stats</th>
                                        <th width="250">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($devices as $device): ?>
                                    <tr data-device-id="<?php echo $device['id']; ?>">
                                        <td>
                                            <strong><?php echo htmlspecialchars($device['device_name']); ?></strong>
                                            <?php if (!empty($device['device_location'])): ?>
                                            <br><small class="text-muted">
                                                <i class="fas fa-map-marker-alt"></i> 
                                                <?php echo htmlspecialchars($device['device_location']); ?>
                                            </small>
                                            <?php endif; ?>
                                            <br><small class="text-muted">
                                                <?php echo $device['device_ip']; ?>:<?php echo $device['device_port']; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <span class="connection-status disconnected" 
                                                  id="connection-status-<?php echo $device['id']; ?>">
                                                <span class="connection-status-icon"></span>
                                                Unknown
                                            </span>
                                        </td>
                                        <td>
                                            <span class="mode-badge <?php echo $device['connection_mode'] ?? 'lan'; ?>">
                                                <i class="fas fa-<?php echo ($device['connection_mode'] ?? 'lan') == 'lan' ? 'network-wired' : 'globe'; ?>"></i>
                                                <?php echo strtoupper($device['connection_mode'] ?? 'LAN'); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($device['is_active']): ?>
                                                <span class="badge badge-success">
                                                    <i class="fas fa-check-circle"></i> Active
                                                </span>
                                            <?php else: ?>
                                                <span class="badge badge-secondary">
                                                    <i class="fas fa-pause-circle"></i> Inactive
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (isset($device['auto_sync_enabled']) && $device['auto_sync_enabled']): ?>
                                                <span class="auto-sync-badge enabled">
                                                    <i class="fas fa-sync-alt fa-spin"></i> ON
                                                </span>
                                                <br><small class="text-muted">
                                                    <?php echo ($device['polling_interval'] ?? 300) / 60; ?> min
                                                </small>
                                            <?php else: ?>
                                                <span class="auto-sync-badge disabled">
                                                    <i class="fas fa-ban"></i> OFF
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <small id="last-sync-<?php echo $device['id']; ?>">
                                                <?php 
                                                echo $device['last_sync'] ? 
                                                    date('M d, h:i A', strtotime($device['last_sync'])) : 
                                                    'Never'; 
                                                ?>
                                            </small>
                                        </td>
                                        <td>
                                            <small>
                                                <?php if (isset($device['total_attendance_records'])): ?>
                                                <i class="fas fa-fingerprint text-primary"></i> 
                                                <?php echo $device['total_attendance_records']; ?> logs<br>
                                                <i class="fas fa-users text-success"></i> 
                                                <?php echo $device['total_employees'] ?? 0; ?> employees
                                                <?php else: ?>
                                                <span class="text-muted">No data</span>
                                                <?php endif; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <div class="device-actions">
                                                <button type="button" 
                                                        class="btn btn-sm btn-info btn-action" 
                                                        onclick="testConnection(<?php echo $device['id']; ?>)"
                                                        title="Test Connection">
                                                    <i class="fas fa-plug"></i> Test
                                                </button>
                                                <button type="button" 
                                                        class="btn btn-sm btn-primary btn-action" 
                                                        onclick="syncDevice(<?php echo $device['id']; ?>)"
                                                        title="Sync Now">
                                                    <i class="fas fa-sync-alt"></i> Sync
                                                </button>
                                                <button type="button" 
                                                        class="btn btn-sm btn-warning btn-action" 
                                                        onclick="editDevice(<?php echo $device['id']; ?>)"
                                                        title="Edit Device">
                                                    <i class="fas fa-edit"></i> Edit
                                                </button>
                                                <a href="actions/delete_device.php?id=<?php echo $device['id']; ?>" 
                                                   class="btn btn-sm btn-danger btn-action" 
                                                   title="Delete Device"
                                                   onclick="return confirm('Are you sure you want to delete this device? All attendance logs associated with this device will remain in the system.');">
                                                    <i class="fas fa-trash"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Setup Instructions -->
                <div class="card mt-4 shadow-sm">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0"><i class="fas fa-info-circle"></i> ZKTeco Device Setup Guide</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <h6 class="font-weight-bold">
                                    <i class="fas fa-network-wired text-primary"></i> LAN Connection (Local Network)
                                </h6>
                                <ol>
                                    <li>Connect device to your local network via Ethernet cable</li>
                                    <li>Find device IP from device menu (usually 192.168.x.x)</li>
                                    <li>Ensure server and device are on same network</li>
                                    <li>Default port: 4370</li>
                                    <li>Add device with connection mode: LAN</li>
                                </ol>
                            </div>
                            <div class="col-md-6">
                                <h6 class="font-weight-bold">
                                    <i class="fas fa-globe text-purple"></i> WAN Connection (Internet/Remote)
                                </h6>
                                <ol>
                                    <li>Configure port forwarding on device's router</li>
                                    <li>Forward external port to device IP:4370</li>
                                    <li>Use router's public IP or dynamic DNS</li>
                                    <li>Ensure firewall allows TCP/UDP on configured port</li>
                                    <li>Add device with connection mode: WAN</li>
                                </ol>
                            </div>
                        </div>
                        
                        <div class="alert alert-warning mt-3 mb-0">
                            <i class="fas fa-exclamation-triangle"></i> <strong>Important Notes:</strong>
                            <ul class="mb-0 mt-2">
                                <li>PHP Sockets extension must be enabled in php.ini</li>
                                <li>For WAN connections, ensure proper security (VPN recommended)</li>
                                <li>Test connection before enabling auto-sync</li>
                                <li>Auto-sync polls device at configured intervals</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Add Device Modal -->
    <div class="modal fade" id="addDeviceModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-plus-circle"></i> Add New ZKTeco Device
                    </h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="POST" id="addDeviceForm">
                    <input type="hidden" name="action" value="add_device">
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="device_name">
                                        Device Name <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="device_name" name="device_name" 
                                           placeholder="e.g., Main Entrance K30" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="device_location">Device Location</label>
                                    <input type="text" class="form-control" id="device_location" name="device_location" 
                                           placeholder="e.g., Building A - 1st Floor">
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="device_ip">
                                        IP Address <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="device_ip" name="device_ip" 
                                           placeholder="e.g., 192.168.1.201" required
                                           pattern="^(\d{1,3}\.){3}\d{1,3}$">
                                    <small class="form-text text-muted">
                                        LAN: 192.168.x.x or 10.x.x.x | WAN: Public IP or domain
                                    </small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="device_port">
                                        Port <span class="text-danger">*</span>
                                    </label>
                                    <input type="number" class="form-control" id="device_port" name="device_port" 
                                           value="4370" required min="1" max="65535">
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="connection_mode">
                                        Connection Mode <span class="text-danger">*</span>
                                    </label>
                                    <select class="form-control" id="connection_mode" name="connection_mode" required>
                                        <option value="lan" selected>
                                            <i class="fas fa-network-wired"></i> LAN (Local Network)
                                        </option>
                                        <option value="wan">
                                            <i class="fas fa-globe"></i> WAN (Internet/Remote)
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="connection_timeout">Connection Timeout (seconds)</label>
                                    <input type="number" class="form-control" id="connection_timeout" 
                                           name="connection_timeout" value="5" min="3" max="30">
                                </div>
                            </div>
                        </div>
                        
                        <hr>
                        
                        <h6 class="font-weight-bold mb-3">
                            <i class="fas fa-robot"></i> Auto-Sync Configuration
                        </h6>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-check mb-3">
                                    <input type="checkbox" class="form-check-input" id="auto_sync_enabled" 
                                           name="auto_sync_enabled" onchange="toggleAutoSyncOptions()">
                                    <label class="form-check-label" for="auto_sync_enabled">
                                        <strong>Enable Auto-Sync (Background Polling)</strong>
                                    </label>
                                    <small class="form-text text-muted">
                                        Automatically fetch attendance logs at regular intervals
                                    </small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group" id="polling_interval_group" style="display:none;">
                                    <label for="polling_interval">Polling Interval</label>
                                    <select class="form-control" id="polling_interval" name="polling_interval">
                                        <option value="60">1 minute</option>
                                        <option value="300" selected>5 minutes</option>
                                        <option value="600">10 minutes</option>
                                        <option value="900">15 minutes</option>
                                        <option value="1800">30 minutes</option>
                                        <option value="3600">1 hour</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        
                        <hr>
                        
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="is_active" name="is_active" checked>
                            <label class="form-check-label" for="is_active">
                                <strong>Set as Active Device</strong>
                            </label>
                            <small class="form-text text-muted">
                                Only one device can be active at a time. Active device is used for primary operations.
                            </small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-plus-circle"></i> Add Device
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Device Modal (populated via JavaScript) -->
    <div class="modal fade" id="editDeviceModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-warning text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-edit"></i> Edit Device
                    </h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="POST" id="editDeviceForm">
                    <input type="hidden" name="action" value="update_device">
                    <input type="hidden" name="device_id" id="edit_device_id">
                    <div class="modal-body" id="editDeviceBody">
                        <!-- Content loaded dynamically -->
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-warning">
                            <i class="fas fa-save"></i> Update Device
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Toggle auto-sync options
        function toggleAutoSyncOptions() {
            const enabled = $('#auto_sync_enabled').is(':checked');
            $('#polling_interval_group').toggle(enabled);
        }
        
        // Show alert message
        function showAlert(type, message, subtext = '') {
            const alertHtml = `
                <div class="alert alert-${type} alert-dismissible fade show" role="alert">
                    <i class="fas fa-${type == 'success' ? 'check-circle' : 'exclamation-triangle'}"></i>
                    <strong>${message}</strong>
                    ${subtext ? '<br><small>' + subtext + '</small>' : ''}
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
            `;
            $('#alertContainer').html(alertHtml);
            
            // Auto dismiss after 7 seconds
            setTimeout(function() {
                $('#alertContainer .alert').alert('close');
            }, 7000);
            
            // Scroll to alert
            $('html, body').animate({
                scrollTop: $('#alertContainer').offset().top - 100
            }, 500);
        }
        
        // Update connection status UI
        function updateConnectionStatus(deviceId, status, message, responseTime = null) {
            const statusElement = $(`#connection-status-${deviceId}`);
            statusElement.removeClass('connected disconnected testing');
            
            let statusHtml = '<span class="connection-status-icon"></span>';
            
            if (status === 'testing') {
                statusElement.addClass('testing');
                statusHtml += 'Testing...';
            } else if (status === 'connected') {
                statusElement.addClass('connected');
                statusHtml += 'Connected';
                if (responseTime) {
                    statusHtml += ` (${responseTime}ms)`;
                }
            } else {
                statusElement.addClass('disconnected');
                statusHtml += 'Disconnected';
            }
            
            statusElement.html(statusHtml);
        }
        
        // Show loading overlay
        function showLoading(message, subtext = 'Please wait...') {
            $('#loadingMessage').text(message);
            $('#loadingSubtext').text(subtext);
            $('#loadingOverlay').addClass('active');
        }
        
        // Hide loading overlay
        function hideLoading() {
            $('#loadingOverlay').removeClass('active');
        }
        
        // Test device connection
        function testConnection(deviceId) {
            updateConnectionStatus(deviceId, 'testing');
            showLoading('Testing device connection...', 'Attempting to reach device');
            
            $.ajax({
                url: 'ajax/test_device_connection_v1.3.php',
                method: 'POST',
                data: { device_id: deviceId },
                timeout: 15000,
                success: function(response) {
                    hideLoading();
                    try {
                        const result = JSON.parse(response);
                        if (result.success) {
                            updateConnectionStatus(deviceId, 'connected', result.message, result.response_time);
                            showAlert('success', result.message, 
                                     result.device_info ? 'Device info retrieved successfully' : '');
                        } else {
                            updateConnectionStatus(deviceId, 'disconnected');
                            showAlert('danger', 'Connection Failed', result.message);
                        }
                    } catch (e) {
                        updateConnectionStatus(deviceId, 'disconnected');
                        showAlert('danger', 'Error parsing response', e.message);
                    }
                },
                error: function(xhr, status, error) {
                    hideLoading();
                    updateConnectionStatus(deviceId, 'disconnected');
                    if (status === 'timeout') {
                        showAlert('warning', 'Connection test timed out', 
                                 'Device may be offline or network is slow');
                    } else {
                        showAlert('danger', 'Connection test failed', error);
                    }
                }
            });
        }
        
        // Sync device
        function syncDevice(deviceId) {
            if (!confirm('Sync attendance data from this device? This may take a few moments depending on the number of records.')) {
                return;
            }
            
            showLoading('Syncing attendance data...', 'Fetching logs from device');
            
            $.ajax({
                url: 'ajax/sync_device_v1.3.php',
                method: 'POST',
                data: { device_id: deviceId },
                timeout: 120000, // 2 minute timeout for sync
                success: function(response) {
                    hideLoading();
                    try {
                        const result = JSON.parse(response);
                        if (result.success) {
                            showAlert('success', result.message, 
                                     `Records synced: ${result.records_synced || 0}`);
                            // Update last sync time
                            $(`#last-sync-${deviceId}`).text(result.last_sync || 'Just now');
                            // Test connection to update status
                            setTimeout(() => testConnection(deviceId), 1000);
                        } else {
                            showAlert('danger', 'Sync Failed', result.message);
                        }
                    } catch (e) {
                        showAlert('danger', 'Error parsing sync response', e.message);
                    }
                },
                error: function(xhr, status, error) {
                    hideLoading();
                    if (status === 'timeout') {
                        showAlert('warning', 'Sync operation timed out', 
                                 'The operation may still be processing. Please check device status.');
                    } else {
                        showAlert('danger', 'Sync failed', error);
                    }
                }
            });
        }
        
        // Edit device
        function editDevice(deviceId) {
            showLoading('Loading device details...');
            
            $.ajax({
                url: 'ajax/get_device_details.php',
                method: 'POST',
                data: { device_id: deviceId },
                success: function(response) {
                    hideLoading();
                    try {
                        const device = JSON.parse(response);
                        if (device.success) {
                            populateEditForm(device.data);
                            $('#editDeviceModal').modal('show');
                        } else {
                            showAlert('danger', 'Failed to load device details', device.message);
                        }
                    } catch (e) {
                        showAlert('danger', 'Error loading device details', e.message);
                    }
                },
                error: function() {
                    hideLoading();
                    showAlert('danger', 'Failed to load device details');
                }
            });
        }
        
        // Populate edit form
        function populateEditForm(device) {
            $('#edit_device_id').val(device.id);
            
            const formHtml = `
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Device Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="device_name" 
                                   value="${device.device_name}" required>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Device Location</label>
                            <input type="text" class="form-control" name="device_location" 
                                   value="${device.device_location || ''}">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>IP Address <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="device_ip" 
                                   value="${device.device_ip}" required>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Port <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="device_port" 
                                   value="${device.device_port}" required>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Connection Mode <span class="text-danger">*</span></label>
                            <select class="form-control" name="connection_mode" required>
                                <option value="lan" ${device.connection_mode == 'lan' ? 'selected' : ''}>LAN (Local Network)</option>
                                <option value="wan" ${device.connection_mode == 'wan' ? 'selected' : ''}>WAN (Internet/Remote)</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Connection Timeout (seconds)</label>
                            <input type="number" class="form-control" name="connection_timeout" 
                                   value="${device.connection_timeout || 5}" min="3" max="30">
                        </div>
                    </div>
                </div>
                <hr>
                <h6><i class="fas fa-robot"></i> Auto-Sync Configuration</h6>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="edit_auto_sync_enabled" 
                                   name="auto_sync_enabled" ${device.auto_sync_enabled ? 'checked' : ''}
                                   onchange="$('#edit_polling_interval_group').toggle(this.checked)">
                            <label class="form-check-label">
                                <strong>Enable Auto-Sync</strong>
                            </label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group" id="edit_polling_interval_group" 
                             style="display:${device.auto_sync_enabled ? 'block' : 'none'};">
                            <label>Polling Interval</label>
                            <select class="form-control" name="polling_interval">
                                <option value="60" ${device.polling_interval == 60 ? 'selected' : ''}>1 minute</option>
                                <option value="300" ${device.polling_interval == 300 ? 'selected' : ''}>5 minutes</option>
                                <option value="600" ${device.polling_interval == 600 ? 'selected' : ''}>10 minutes</option>
                                <option value="900" ${device.polling_interval == 900 ? 'selected' : ''}>15 minutes</option>
                                <option value="1800" ${device.polling_interval == 1800 ? 'selected' : ''}>30 minutes</option>
                                <option value="3600" ${device.polling_interval == 3600 ? 'selected' : ''}>1 hour</option>
                            </select>
                        </div>
                    </div>
                </div>
                <hr>
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" name="is_active" 
                           ${device.is_active ? 'checked' : ''}>
                    <label class="form-check-label">
                        <strong>Set as Active Device</strong>
                    </label>
                </div>
            `;
            
            $('#editDeviceBody').html(formHtml);
        }
        
        // Auto-test connections on page load
        $(document).ready(function() {
            <?php foreach ($devices as $device): ?>
            setTimeout(function() {
                testConnection(<?php echo $device['id']; ?>);
            }, <?php echo $device['id'] * 800; ?>);
            <?php endforeach; ?>
            
            // Handle add device form submission
            $('#addDeviceForm').on('submit', function() {
                $('#addDeviceModal').modal('hide');
                showLoading('Adding device...', 'Please wait while the device is being configured');
            });
            
            // Handle edit device form submission
            $('#editDeviceForm').on('submit', function() {
                $('#editDeviceModal').modal('hide');
                showLoading('Updating device...', 'Please wait while the device is being updated');
            });
            
            // Clear any URL parameters after page load (for clean URLs)
            if (window.location.search.indexOf('refresh=') > -1) {
                window.history.replaceState({}, document.title, window.location.pathname);
            }
        });
    </script>
</body>
</html>
