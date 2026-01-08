<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireLogin();
requireAdmin();

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $request_id = (int)$_POST['request_id'];
    $action = $_POST['action']; // approve or reject
    $comments = sanitize($_POST['comments']);
    $signature_data = $_POST['signature'] ?? null;
    
    // Save signature image
    $signature_file = null;
    if ($signature_data) {
        $signature_dir = '../uploads/signatures/';
        if (!file_exists($signature_dir)) {
            mkdir($signature_dir, 0777, true);
        }
        
        $signature_data = str_replace('data:image/png;base64,', '', $signature_data);
        $signature_data = str_replace(' ', '+', $signature_data);
        $signature_binary = base64_decode($signature_data);
        
        $signature_file = 'sig_' . $request_id . '_' . time() . '.png';
        file_put_contents($signature_dir . $signature_file, $signature_binary);
    }
    
    try {
        // Get request details
        $reqStmt = $conn->prepare("SELECT r.*, e.name as employee_name, e.id as emp_id 
                                    FROM requests r 
                                    LEFT JOIN employees e ON r.employee_id = e.id 
                                    WHERE r.id = :id");
        $reqStmt->execute([':id' => $request_id]);
        $request = $reqStmt->fetch();
        
        if (!$request) {
            echo json_encode(['success' => false, 'message' => 'Request not found']);
            exit();
        }
        
        $new_status = ($action == 'approve') ? 'approved' : 'rejected';
        
        // Update request
        $stmt = $conn->prepare("UPDATE requests 
                               SET status = :status, 
                                   reviewed_by = :reviewed_by, 
                                   reviewed_date = NOW(), 
                                   reviewer_comments = :comments, 
                                   e_signature = :signature 
                               WHERE id = :id");
        
        $stmt->execute([
            ':status' => $new_status,
            ':reviewed_by' => $user['id'],
            ':comments' => $comments,
            ':signature' => $signature_file ? ('uploads/signatures/' . $signature_file) : null,
            ':id' => $request_id
        ]);
        
        // Send notification to employee
        $notif_title = ($action == 'approve') ? 'Request Approved' : 'Request Rejected';
        $notif_message = 'Your ' . str_replace('_', ' ', $request['request_type']) . ' "' . $request['title'] . '" has been ' . $new_status . '.';
        
        $notifStmt = $conn->prepare("INSERT INTO notifications 
                                     (user_id, user_type, title, message, notification_type, related_request_id) 
                                     VALUES (:user_id, 'employee', :title, :message, :type, :request_id)");
        
        $notifStmt->execute([
            ':user_id' => $request['emp_id'],
            ':title' => $notif_title,
            ':message' => $notif_message,
            ':type' => 'request_' . $new_status,
            ':request_id' => $request_id
        ]);
        
        echo json_encode([
            'success' => true, 
            'message' => 'Request ' . $new_status . ' successfully!'
        ]);
    } catch (PDOException $e) {
        echo json_encode([
            'success' => false, 
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }
} else {
    echo json_encode([
        'success' => false, 
        'message' => 'Invalid request method'
    ]);
}
?>
