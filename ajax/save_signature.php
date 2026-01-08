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
    $signature_data = $_POST['signature_data'];
    
    // Validate
    if (empty($request_id) || empty($signature_data)) {
        echo json_encode(['success' => false, 'message' => 'Invalid data']);
        exit;
    }
    
    try {
        // Save signature image
        $signature_image = str_replace('data:image/png;base64,', '', $signature_data);
        $signature_image = str_replace(' ', '+', $signature_image);
        $signature_decoded = base64_decode($signature_image);
        
        $upload_dir = '../uploads/signatures/';
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        $filename = 'signature_' . $request_id . '_' . time() . '.png';
        $filepath = $upload_dir . $filename;
        file_put_contents($filepath, $signature_decoded);
        
        // Update request with signature
        $stmt = $conn->prepare("UPDATE requests 
            SET admin_signature = :signature, 
                admin_signed_date = NOW(), 
                document_status = 'signed',
                reviewed_by = :admin_id
            WHERE id = :request_id");
        
        $stmt->execute([
            ':signature' => $filename,
            ':admin_id' => $user['id'],
            ':request_id' => $request_id
        ]);
        
        // Get employee info to send notification
        $reqStmt = $conn->prepare("SELECT employee_id, title FROM requests WHERE id = :id");
        $reqStmt->execute([':id' => $request_id]);
        $request = $reqStmt->fetch();
        
        // Send notification to employee
        $notifStmt = $conn->prepare("INSERT INTO notifications 
            (user_id, user_type, title, message, notification_type, related_request_id) 
            VALUES (:user_id, 'employee', :title, :message, 'general', :request_id)");
        
        $notifStmt->execute([
            ':user_id' => $request['employee_id'],
            ':title' => 'Document Signed',
            ':message' => 'Your document "' . $request['title'] . '" has been signed by admin.',
            ':request_id' => $request_id
        ]);
        
        echo json_encode(['success' => true, 'message' => 'Signature saved successfully']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
}
?>
