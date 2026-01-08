<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireAdmin();
requireSuperAdmin();

// Prevent caching
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('Content-Type: application/json');

$db = new Database();
$conn = $db->connect();

$departmentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($departmentId == 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid department ID']);
    exit();
}

try {
    // Check if department has employees
    $checkEmployees = $conn->prepare("SELECT COUNT(*) as count FROM employees WHERE department_id = :id");
    $checkEmployees->execute([':id' => $departmentId]);
    $empCount = $checkEmployees->fetch(PDO::FETCH_ASSOC);
    
    if ($empCount['count'] > 0) {
        echo json_encode([
            'success' => false, 
            'message' => 'Cannot delete department. It has ' . $empCount['count'] . ' employee(s) assigned. Please reassign or remove employees first.'
        ]);
        exit();
    }
    
    // Check if department has admins
    $checkAdmins = $conn->prepare("SELECT COUNT(*) as count FROM admin_users WHERE department_id = :id");
    $checkAdmins->execute([':id' => $departmentId]);
    $adminCount = $checkAdmins->fetch(PDO::FETCH_ASSOC);
    
    if ($adminCount['count'] > 0) {
        echo json_encode([
            'success' => false, 
            'message' => 'Cannot delete department. It has ' . $adminCount['count'] . ' admin user(s) assigned. Please reassign or remove admins first.'
        ]);
        exit();
    }
    
    // Get department name for message
    $stmt = $conn->prepare("SELECT department_name FROM departments WHERE id = :id");
    $stmt->execute([':id' => $departmentId]);
    $dept = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$dept) {
        echo json_encode(['success' => false, 'message' => 'Department not found']);
        exit();
    }
    
    // Delete department
    $deleteDept = $conn->prepare("DELETE FROM departments WHERE id = :id");
    $result = $deleteDept->execute([':id' => $departmentId]);
    
    if ($result) {
        // Clear any opcode cache
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
        
        // Clear stat cache
        clearstatcache();
        
        setFlashMessage('success', 'Department "' . htmlspecialchars($dept['department_name']) . '" deleted successfully');
        
        echo json_encode([
            'success' => true, 
            'message' => 'Department deleted successfully',
            'department_id' => $departmentId
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to delete department']);
    }
    
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
?>
