<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireAdmin();

$db = new Database();
$conn = $db->connect();

$employeeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($employeeId == 0) {
    setFlashMessage('danger', 'Invalid employee ID');
    header('Location: ../employees.php');
    exit();
}

try {
    // Get employee details first
    $stmt = $conn->prepare("SELECT name, employee_id, profile_photo FROM employees WHERE id = :id");
    $stmt->execute([':id' => $employeeId]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$employee) {
        setFlashMessage('danger', 'Employee not found');
        header('Location: ../employees.php');
        exit();
    }
    
    // Start transaction
    $conn->beginTransaction();
    
    // Delete attendance logs
    $deleteAttendance = $conn->prepare("DELETE FROM attendance_logs WHERE employee_id = :emp_id");
    $deleteAttendance->execute([':emp_id' => $employee['employee_id']]);
    
    // Delete employee
    $deleteEmployee = $conn->prepare("DELETE FROM employees WHERE id = :id");
    $deleteEmployee->execute([':id' => $employeeId]);
    
    // Delete profile photo if exists
    if ($employee['profile_photo']) {
        $photoPath = '../uploads/profiles/' . $employee['profile_photo'];
        if (file_exists($photoPath)) {
            unlink($photoPath);
        }
    }
    
    // Commit transaction
    $conn->commit();
    
    setFlashMessage('success', 'Employee "' . htmlspecialchars($employee['name']) . '" deleted successfully along with all attendance records');
    
} catch (PDOException $e) {
    // Rollback on error
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    setFlashMessage('danger', 'Error deleting employee: ' . $e->getMessage());
}

header('Location: ../employees.php');
exit();
?>
