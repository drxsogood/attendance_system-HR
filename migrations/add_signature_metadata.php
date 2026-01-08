<?php
/**
 * Migration: Add signature_metadata column to requests table
 * This stores position and size information for embedded signatures
 */

require_once '../config/database.php';

$db = new Database();
$conn = $db->connect();

try {
    // Check if column already exists
    $checkColumn = $conn->query("SHOW COLUMNS FROM requests LIKE 'signature_metadata'");
    
    if ($checkColumn->rowCount() == 0) {
        // Add the column
        $conn->exec("ALTER TABLE requests ADD COLUMN signature_metadata TEXT NULL AFTER e_signature");
        echo "SUCCESS: Added signature_metadata column to requests table\n";
    } else {
        echo "INFO: signature_metadata column already exists\n";
    }
    
    echo "Migration completed successfully!\n";
    
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
?>
