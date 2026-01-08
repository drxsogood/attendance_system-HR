<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireAdmin();
requireSuperAdmin();

$db = new Database();
$conn = $db->connect();

$departmentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($departmentId == 0) {
    setFlashMessage('danger', 'Invalid department ID');
    header('Location: ../departments.php');
    exit();
}

try {
    // Check if department has employees
    $checkEmployees = $conn->prepare("SELECT COUNT(*) as count FROM employees WHERE department_id = :id");
    $checkEmployees->execute([':id' => $departmentId]);
    $empCount = $checkEmployees->fetch(PDO::FETCH_ASSOC);
    
    if ($empCount['count'] > 0) {
        setFlashMessage('danger', 'Cannot delete department. It has ' . $empCount['count'] . ' employee(s) assigned. Please reassign or remove employees first.');
        header('Location: ../departments.php');
        exit();
    }
    
    // Check if department has admins
    $checkAdmins = $conn->prepare("SELECT COUNT(*) as count FROM admin_users WHERE department_id = :id");
    $checkAdmins->execute([':id' => $departmentId]);
    $adminCount = $checkAdmins->fetch(PDO::FETCH_ASSOC);
    
    if ($adminCount['count'] > 0) {
        setFlashMessage('danger', 'Cannot delete department. It has ' . $adminCount['count'] . ' admin user(s) assigned. Please reassign or remove admins first.');
        header('Location: ../departments.php');
        exit();
    }
    
    // Get department name for message
    $stmt = $conn->prepare("SELECT department_name FROM departments WHERE id = :id");
    $stmt->execute([':id' => $departmentId]);
    $dept = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$dept) {
        setFlashMessage('danger', 'Department not found');
        header('Location: ../departments.php');
        exit();
    }
    
    // Delete department
    $deleteDept = $conn->prepare("DELETE FROM departments WHERE id = :id");
    $deleteDept->execute([':id' => $departmentId]);
    
    // Clear any opcode cache
    if (function_exists('opcache_reset')) {
        opcache_reset();
    }
    
    setFlashMessage('success', 'Department "' . htmlspecialchars($dept['department_name']) . '" deleted successfully');
    
    // Redirect with cache-busting parameter
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Location: ../departments.php?refresh=' . time());
    exit();
    
} catch (PDOException $e) {
    setFlashMessage('danger', 'Error deleting department: ' . $e->getMessage());
    header('Location: ../departments.php');
    exit();
}
?>
