<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireLogin();

if (isset($_GET['id'])) {
    $device_id = (int)$_GET['id'];
    
    try {
        $db = new Database();
        $conn = $db->connect();
        
        // Delete device
        $stmt = $conn->prepare("DELETE FROM device_config WHERE id = :id");
        $stmt->execute([':id' => $device_id]);
        
        setFlashMessage('success', 'Device deleted successfully');
    } catch (PDOException $e) {
        setFlashMessage('danger', 'Error deleting device: ' . $e->getMessage());
    }
}

header('Location: ../device_settings.php');
exit();
?>
