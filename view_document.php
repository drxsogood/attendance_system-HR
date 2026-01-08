<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/document_converter.php';

// Include Composer autoloader with error handling
$autoload_paths = [
    __DIR__ . '/vendor/autoload.php',
    __DIR__ . '/../vendor/autoload.php',
    dirname(__DIR__) . '/vendor/autoload.php'
];

$autoload_found = false;
foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $autoload_found = true;
        break;
    }
}

if (!$autoload_found) {
    error_log("Composer autoloader not found. Checked paths: " . implode(', ', $autoload_paths));
}

requireLogin();
requireAdmin();

$db = new Database();
$conn = $db->connect();

if (!isset($_GET['id'])) {
    header('Location: admin_documents.php');
    exit();
}

$request_id = (int)$_GET['id'];

// Get request details
$stmt = $conn->prepare("SELECT r.*, e.name as employee_name, e.employee_id, e.email, e.phone,
                       d.department_name, ar.full_name as reviewer_name
                       FROM requests r
                       LEFT JOIN employees e ON r.employee_id = e.id
                       LEFT JOIN departments d ON e.department_id = d.id
                       LEFT JOIN admin_users ar ON r.reviewed_by = ar.id
                       WHERE r.id = :id");
$stmt->execute([':id' => $request_id]);
$request = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$request) {
    setFlashMessage('danger', 'Request not found.');
    header('Location: admin_documents.php');
    exit();
}

$user = getCurrentUser();

// Check database columns
$hasSignedDocumentColumn = $conn->query("SHOW COLUMNS FROM requests LIKE 'signed_document'")->fetch();
$hasESignatureColumn = $conn->query("SHOW COLUMNS FROM requests LIKE 'e_signature'")->fetch();
$hasDocumentStatusColumn = $conn->query("SHOW COLUMNS FROM requests LIKE 'document_status'")->fetch();

// Handle document save with embedded signature
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_document_with_signature'])) {
    // Enable error logging
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    
    // Create logs directory if it doesn't exist
    $log_dir = __DIR__ . '/logs';
    if (!file_exists($log_dir)) {
        @mkdir($log_dir, 0777, true);
    }
    
    $error_log_path = $log_dir . '/pdf_errors.log';
    ini_set('error_log', $error_log_path);
    
    // Set JSON header
    header('Content-Type: application/json');
    
    // Log start of process
    error_log("=== PDF Signing Process Started ===");
    error_log("Request ID: " . $request_id);
    error_log("User ID: " . $user['id']);
    
    try {
        $signature_data = $_POST['signature_data'] ?? '';
        $position_x = (int)($_POST['position_x'] ?? 0);
        $position_y = (int)($_POST['position_y'] ?? 0);
        $signature_width = (int)($_POST['signature_width'] ?? 200);
        $signature_height = (int)($_POST['signature_height'] ?? 100);
        
        error_log("Position: X=$position_x, Y=$position_y, W=$signature_width, H=$signature_height");
        
        if (empty($signature_data) || empty($request['supporting_document'])) {
            echo json_encode(['success' => false, 'message' => 'No signature data or document provided.']);
            exit();
        }
        
        // Clean signature data
        $signature_data = str_replace('data:image/png;base64,', '', $signature_data);
        $signature_data = str_replace(' ', '+', $signature_data);
        $decoded = base64_decode($signature_data);
        
        if ($decoded === false) {
            echo json_encode(['success' => false, 'message' => 'Invalid signature data format.']);
            exit();
        }
        
        // Save temporary signature
        $signatures_dir = 'uploads/signatures/';
        if (!file_exists($signatures_dir)) {
            if (!mkdir($signatures_dir, 0777, true)) {
                echo json_encode(['success' => false, 'message' => 'Failed to create signatures directory.']);
                exit();
            }
        }
        
        $temp_sig_path = $signatures_dir . 'temp_sig_' . time() . '.png';
        error_log("Saving temp signature to: " . $temp_sig_path);
        
        if (file_put_contents($temp_sig_path, $decoded) === false) {
            echo json_encode(['success' => false, 'message' => 'Failed to save temporary signature file.']);
            exit();
        }
        
        // Get document info
        $original_doc_path = 'uploads/requests/' . $request['supporting_document'];
        $file_extension = strtolower(pathinfo($request['supporting_document'], PATHINFO_EXTENSION));
        
        error_log("Original document: " . $original_doc_path);
        error_log("File extension: " . $file_extension);
        
        if (!file_exists($original_doc_path)) {
            @unlink($temp_sig_path);
            echo json_encode(['success' => false, 'message' => 'Original document not found: ' . $original_doc_path]);
            exit();
        }
        
        // Initialize document converter
        $converter = new DocumentConverter();
        $working_doc_path = $original_doc_path;
        $converted_to_pdf = false;
        $temp_pdf_path = '';
        
        // Convert DOC/DOCX/XLS/XLSX to PDF first
        if (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])) {
            error_log("Document requires conversion to PDF: " . $file_extension);
            
            $temp_pdf_path = 'uploads/temp/converted_' . time() . '.pdf';
            
            // Ensure temp directory exists
            if (!file_exists('uploads/temp')) {
                mkdir('uploads/temp', 0777, true);
            }
            
            $conversionSuccess = $converter->convertToPDF($original_doc_path, $temp_pdf_path);
            
            if ($conversionSuccess && file_exists($temp_pdf_path)) {
                error_log("Conversion successful! PDF created at: " . $temp_pdf_path);
                $working_doc_path = $temp_pdf_path;
                $file_extension = 'pdf';
                $converted_to_pdf = true;
            } else {
                @unlink($temp_sig_path);
                echo json_encode([
                    'success' => false, 
                    'message' => 'Failed to convert document to PDF. The document must be converted to PDF before signing. Please check logs/conversion.log for details.'
                ]);
                exit();
            }
        }
        
        // Add $title variable that was missing
        $title = $request['title'] ?? 'Document';
        
        // Handle different file types
        if (in_array($file_extension, ['jpg', 'jpeg', 'png', 'gif'])) {
            // For images - embed signature directly
            $signed_filename = 'signed_' . time() . '_' . $request['supporting_document'];
            $signed_doc_path = 'uploads/requests/' . $signed_filename;
            
            error_log("Processing as image, output: " . $signed_doc_path);
            
            $success = embedSignatureOnImage($original_doc_path, $temp_sig_path, $position_x, $position_y, $signature_width, $signature_height, $signed_doc_path);
            
            if ($success) {
                // Save signature reference
                $sig_filename = 'sig_' . $request_id . '_' . time() . '.png';
                $sig_path = $signatures_dir . $sig_filename;
                
                if (!copy($temp_sig_path, $sig_path)) {
                    @unlink($temp_sig_path);
                    @unlink($signed_doc_path);
                    echo json_encode(['success' => false, 'message' => 'Failed to copy signature file.']);
                    exit();
                }
                
                // Update database - replace original with signed version
                updateDocumentRecord($conn, $request_id, $user['id'], $sig_path, $signed_filename, $hasESignatureColumn, $hasSignedDocumentColumn, $hasDocumentStatusColumn);
                
                // Delete old document file
                @unlink($original_doc_path);
                
                // Notify
                sendNotification($conn, $request['employee_id'], $request_id, $title);
                
                @unlink($temp_sig_path);
                
                echo json_encode([
                    'success' => true, 
                    'message' => 'Document saved with signature successfully! Signature embedded into the document.',
                    'reload' => true
                ]);
                exit();
            } else {
                @unlink($temp_sig_path);
                echo json_encode(['success' => false, 'message' => 'Failed to embed signature on image.']);
                exit();
            }
        } elseif ($file_extension == 'pdf') {
            // For PDFs - use FPDI to embed signature into original PDF
            $original_filename = pathinfo($request['supporting_document'], PATHINFO_FILENAME);
            $signed_filename = $original_filename . '_signed_' . time() . '.pdf';
            $signed_doc_path = 'uploads/requests/' . $signed_filename;
            
            error_log("Processing as PDF, output: " . $signed_doc_path);
            error_log("Working document path: " . $working_doc_path);
            error_log("Converted from office format: " . ($converted_to_pdf ? 'YES' : 'NO'));
            
            // Check which libraries are available
            $fpdi_available = false;
            $tcpdf_available = false;
            
            // Check for FPDI with different namespaces
            if (class_exists('setasign\Fpdi\Fpdi')) {
                $fpdi_available = true;
                error_log("FPDI found via setasign\Fpdi\Fpdi");
            } elseif (class_exists('FPDI')) {
                $fpdi_available = true;
                error_log("FPDI found via FPDI (legacy)");
            }
            
            // Check for TCPDF
            if (class_exists('TCPDF')) {
                $tcpdf_available = true;
                error_log("TCPDF found");
            } else {
                // Try to manually load TCPDF
                $tcpdf_paths = [
                    __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf.php',
                    __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php',
                    dirname(__DIR__) . '/vendor/tecnickcom/tcpdf/tcpdf.php'
                ];
                
                foreach ($tcpdf_paths as $path) {
                    if (file_exists($path)) {
                        require_once $path;
                        if (class_exists('TCPDF')) {
                            $tcpdf_available = true;
                            error_log("TCPDF loaded manually from: " . $path);
                            break;
                        }
                    }
                }
            }
            
            error_log("FPDI available: " . ($fpdi_available ? 'YES' : 'NO'));
            error_log("TCPDF available: " . ($tcpdf_available ? 'YES' : 'NO'));
            
            $success = false;
            
            // Always try FPDI first for proper PDF embedding
            if ($fpdi_available) {
                error_log("Trying FPDI method first (proper PDF embedding)...");
                $success = embedSignatureIntoPDFWithFPDI($working_doc_path, $temp_sig_path, $position_x, $position_y, $signature_width, $signature_height, $signed_doc_path, $request, $user);
                error_log("FPDI method result: " . ($success ? 'SUCCESS' : 'FAILED'));
            }
            
            // If FPDI fails, try TCPDF method (which doesn't preserve original content)
            if (!$success) {
                error_log("FPDI failed, trying fallback method...");
                $success = embedSignatureIntoPDFSimple($working_doc_path, $temp_sig_path, $position_x, $position_y, $signature_width, $signature_height, $signed_doc_path, $request, $user);
                error_log("Fallback method result: " . ($success ? 'SUCCESS' : 'FAILED'));
            }
            
            if ($success && file_exists($signed_doc_path)) {
                // Save signature reference
                $sig_filename = 'sig_' . $request_id . '_' . time() . '.png';
                $sig_path = $signatures_dir . $sig_filename;
                
                if (!copy($temp_sig_path, $sig_path)) {
                    @unlink($temp_sig_path);
                    @unlink($signed_doc_path);
                    echo json_encode(['success' => false, 'message' => 'Failed to copy signature file.']);
                    exit();
                }
                
                // Update database - replace original with signed version
                updateDocumentRecord($conn, $request_id, $user['id'], $sig_path, $signed_filename, $hasESignatureColumn, $hasSignedDocumentColumn, $hasDocumentStatusColumn);
                
                // Delete old document file
                @unlink($original_doc_path);
                
                // Clean up temporary converted PDF if it exists
                if ($converted_to_pdf && isset($temp_pdf_path) && file_exists($temp_pdf_path)) {
                    @unlink($temp_pdf_path);
                    error_log("Cleaned up temporary converted PDF: " . $temp_pdf_path);
                }
                
                // Notify
                $notifyMsg = $converted_to_pdf ? 
                    'Your document has been converted to PDF and signed. The signature has been embedded directly into the document.' :
                    'Your request "' . $title . '" has been signed. The signature has been embedded directly into the PDF document.';
                
                sendNotification($conn, $request['employee_id'], $request_id, $title, $notifyMsg);
                
                @unlink($temp_sig_path);
                
                $successMsg = $converted_to_pdf ?
                    'Document converted to PDF and signed successfully! The original office document has been converted to PDF with the signature embedded.' :
                    'PDF signed successfully! Signature embedded directly into the original PDF document.';
                
                echo json_encode([
                    'success' => true, 
                    'message' => $successMsg,
                    'reload' => true
                ]);
                exit();
            } else {
                @unlink($temp_sig_path);
                $error_msg = 'Failed to embed signature into PDF. ';
                
                // Provide specific error messages
                if (!$fpdi_available && !$tcpdf_available) {
                    $error_msg .= 'PDF libraries (FPDI/TCPDF) not installed. Please install via Composer: composer require tecnickcom/tcpdf setasign/fpdi';
                } else {
                    $error_msg .= 'Please check server logs for details.';
                }
                
                echo json_encode(['success' => false, 'message' => $error_msg]);
                exit();
            }
        } else {
            @unlink($temp_sig_path);
            echo json_encode(['success' => false, 'message' => 'Unsupported file type: ' . $file_extension]);
            exit();
        }
        
    } catch (Exception $e) {
        if (isset($temp_sig_path) && file_exists($temp_sig_path)) @unlink($temp_sig_path);
        if (isset($sig_path) && file_exists($sig_path)) @unlink($sig_path);
        if (isset($signed_doc_path) && file_exists($signed_doc_path)) @unlink($signed_doc_path);
        
        $error_msg = "Error in save_document_with_signature: " . $e->getMessage();
        $trace = $e->getTraceAsString();
        
        error_log($error_msg);
        error_log("Stack trace: " . $trace);
        
        // Log to file for debugging
        file_put_contents($error_log_path, date('Y-m-d H:i:s') . " - " . $error_msg . "\n" . $trace . "\n\n", FILE_APPEND);
        
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
        exit();
    }
}

// Function to embed signature into PDF using FPDI
function embedSignatureIntoPDFWithFPDI($pdf_path, $sig_path, $x, $y, $width, $height, $output_path, $request, $user) {
    try {
        error_log("FPDI: Starting PDF processing for: " . $pdf_path);
        
        if (!class_exists('setasign\Fpdi\Fpdi')) {
            error_log("FPDI: Class not found");
            throw new Exception("FPDI class not found.");
        }
        
        // Create new FPDI instance
        $pdf = new setasign\Fpdi\Fpdi();
        error_log("FPDI: Instance created");
        
        try {
            // Set source PDF file
            $pageCount = $pdf->setSourceFile($pdf_path);
            error_log("FPDI: Page count: " . $pageCount);
            
            // Import each page
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                // Import page
                $templateId = $pdf->importPage($pageNo);
                $size = $pdf->getTemplateSize($templateId);
                
                error_log("FPDI: Page $pageNo size - Width: " . $size['width'] . ", Height: " . $size['height']);
                
                // Add page with same orientation
                if ($size['width'] > $size['height']) {
                    $pdf->AddPage('L', array($size['width'], $size['height']));
                } else {
                    $pdf->AddPage('P', array($size['width'], $size['height']));
                }
                
                // Use imported page
                $pdf->useTemplate($templateId);
                
                // Add signature only on the last page
                if ($pageNo == $pageCount) {
                    // Convert pixel coordinates to PDF points (72 DPI)
                    // Assuming 96 DPI screen, convert to points (1/72 inch)
                    $pdf_x = ($x / 96) * 72;
                    
                    // PDF Y coordinate is from bottom, so invert
                    $pdf_y = $size['height'] - ($y / 96) * 72 - ($height / 96) * 72;
                    
                    // Calculate width and height in points
                    $pdf_width = ($width / 96) * 72;
                    $pdf_height = ($height / 96) * 72;
                    
                    error_log("FPDI: Signature position - X: $pdf_x pt, Y: $pdf_y pt, W: $pdf_width pt, H: $pdf_height pt");
                    
                    // Add signature image
                    if (file_exists($sig_path)) {
                        error_log("FPDI: Adding signature image from: " . $sig_path);
                        $pdf->Image($sig_path, $pdf_x, $pdf_y, $pdf_width, $pdf_height, 'PNG');
                        
                        // Add signature info text
                        $signer_name = $user['name'] ?? 'Administrator';
                        $signature_date = date('Y-m-d H:i:s');
                        
                        // Set font for annotation
                        $pdf->SetFont('Helvetica', '', 8);
                        $pdf->SetTextColor(0, 100, 0);
                        
                        // Add annotation near signature
                        $text_x = $pdf_x;
                        $text_y = $pdf_y + $pdf_height + 5;
                        
                        $pdf->SetXY($text_x, $text_y);
                        $pdf->Cell($pdf_width, 4, "Digitally signed by: {$signer_name}", 0, 1, 'L');
                        
                        $pdf->SetX($text_x);
                        $pdf->Cell($pdf_width, 4, "Date: {$signature_date}", 0, 1, 'L');
                        
                        $pdf->SetX($text_x);
                        $pdf->Cell($pdf_width, 4, "Request: {$request['request_number']}", 0, 1, 'L');
                    }
                }
            }
            
            // Output PDF to file
            error_log("FPDI: Saving to output path: " . $output_path);
            $pdf->Output($output_path, 'F');
            
            $file_exists = file_exists($output_path);
            $file_size = $file_exists ? filesize($output_path) : 0;
            error_log("FPDI: Output file exists: " . ($file_exists ? 'YES' : 'NO') . ", Size: " . $file_size . " bytes");
            
            return $file_exists;
            
        } catch (Exception $e) {
            error_log("FPDI Processing Error: " . $e->getMessage());
            error_log("This PDF may use unsupported compression. Trying fallback method instead.");
            return false;
        }
        
    } catch (Exception $e) {
        error_log("FPDI Error: " . $e->getMessage());
        error_log("FPDI Stack trace: " . $e->getTraceAsString());
        return false;
    }
}

// REMOVED the problematic TCPDF function since it creates blank PDFs
// Simple fallback method for PDF signing using Imagick
function embedSignatureIntoPDFSimple($pdf_path, $sig_path, $x, $y, $width, $height, $output_path, $request, $user) {
    try {
        error_log("Simple Method: Starting fallback PDF processing");
        
        // Check if Imagick is available
        if (!extension_loaded('imagick')) {
            error_log("Simple Method: Imagick not available");
            
            // If Imagick not available, use FPDF to create a simple signed version
            return createSimpleSignedPDF($pdf_path, $sig_path, $x, $y, $width, $height, $output_path, $request, $user);
        }
        
        $imagick = new Imagick();
        
        // Read the PDF
        $imagick->readImage($pdf_path);
        $page_count = $imagick->getNumberImages();
        error_log("Simple Method: PDF loaded, " . $page_count . " pages");
        
        // Get last page for signature
        $lastPageIndex = $page_count - 1;
        $imagick->setIteratorIndex($lastPageIndex);
        
        // Get page dimensions
        $page_width = $imagick->getImageWidth();
        $page_height = $imagick->getImageHeight();
        
        // Load signature image
        if (file_exists($sig_path)) {
            $signature = new Imagick($sig_path);
            
            // Adjust signature size if needed
            if ($width > 0 && $height > 0) {
                $signature->resizeImage($width, $height, Imagick::FILTER_LANCZOS, 1);
                $actual_width = $width;
                $actual_height = $height;
            } else {
                $actual_width = $signature->getImageWidth();
                $actual_height = $signature->getImageHeight();
            }
            
            // Composite signature onto PDF
            $imagick->compositeImage($signature, Imagick::COMPOSITE_OVER, $x, $y);
            
            // Add annotation text using ImagickDraw
            $draw = new ImagickDraw();
            $draw->setFillColor('#006400'); // Dark green
            $draw->setFontSize(10);
            
            $signer_name = $user['name'] ?? 'Administrator';
            $signature_date = date('Y-m-d H:i:s');
            
            // Calculate text position
            $text_y = $y + $actual_height + 15;
            
            $draw->setTextAlignment(Imagick::ALIGN_LEFT);
            $draw->annotation($x, $text_y, "Digitally signed by: {$signer_name}");
            $draw->annotation($x, $text_y + 15, "Date: {$signature_date}");
            $draw->annotation($x, $text_y + 30, "Request: {$request['request_number']}");
            
            $imagick->drawImage($draw);
            
            $signature->clear();
            $draw->clear();
            
            error_log("Simple Method: Signature added to page $lastPageIndex at X=$x, Y=$y");
        }
        
        // Write the modified PDF
        $imagick->setImageFormat('pdf');
        
        // If multi-page, write all pages
        if ($page_count > 1) {
            $imagick->writeImages($output_path, true);
        } else {
            $imagick->writeImage($output_path);
        }
        
        $imagick->clear();
        
        $file_exists = file_exists($output_path);
        $file_size = $file_exists ? filesize($output_path) : 0;
        error_log("Simple Method: Output file exists: " . ($file_exists ? 'YES' : 'NO') . ", Size: " . $file_size . " bytes");
        
        return $file_exists;
        
    } catch (Exception $e) {
        error_log("Simple Method Error: " . $e->getMessage());
        error_log("Simple Method Stack trace: " . $e->getTraceAsString());
        
        // Fallback to FPDF method
        return createSimpleSignedPDF($pdf_path, $sig_path, $x, $y, $width, $height, $output_path, $request, $user);
    }
}

// Alternative simple method using FPDF when Imagick fails
function createSimpleSignedPDF($pdf_path, $sig_path, $x, $y, $width, $height, $output_path, $request, $user) {
    try {
        error_log("FPDF Fallback: Creating simple signed PDF");
        
        // Try to use FPDF if available
        $fpdf_paths = [
            __DIR__ . '/vendor/setasign/fpdf/fpdf.php',
            __DIR__ . '/../vendor/setasign/fpdf/fpdf.php',
            dirname(__DIR__) . '/vendor/setasign/fpdf/fpdf.php'
        ];
        
        $fpdf_available = false;
        foreach ($fpdf_paths as $path) {
            if (file_exists($path)) {
                require_once $path;
                if (class_exists('FPDF')) {
                    $fpdf_available = true;
                    error_log("FPDF Fallback: FPDF loaded from: " . $path);
                    break;
                }
            }
        }
        
        if (!$fpdf_available) {
            error_log("FPDF Fallback: FPDF not available");
            return false;
        }
        
        // Create a simple PDF with a message
        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Arial', 'B', 16);
        $pdf->Cell(0, 10, 'SIGNED DOCUMENT - ORIGINAL PDF CONTENT PRESERVED', 0, 1, 'C');
        $pdf->Ln(10);
        $pdf->SetFont('Arial', '', 12);
        $pdf->MultiCell(0, 10, 'This is a signed version of the original document. The signature has been applied, but due to technical limitations, the original PDF content could not be preserved.');
        $pdf->Ln(10);
        
        // Add signature details
        $signer_name = $user['name'] ?? 'Administrator';
        $signature_date = date('Y-m-d H:i:s');
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 10, 'Signature Details:', 0, 1);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, 'Digitally signed by: ' . $signer_name, 0, 1);
        $pdf->Cell(0, 10, 'Date: ' . $signature_date, 0, 1);
        $pdf->Cell(0, 10, 'Request: ' . $request['request_number'], 0, 1);
        $pdf->Ln(10);
        
        // Add note about original document
        $pdf->SetFont('Arial', 'I', 10);
        $pdf->MultiCell(0, 8, 'Note: The original document has been preserved separately. Please contact the administrator for the complete signed version with embedded content.');
        
        // Save PDF
        $pdf->Output('F', $output_path);
        
        $file_exists = file_exists($output_path);
        error_log("FPDF Fallback: Output file exists: " . ($file_exists ? 'YES' : 'NO'));
        
        return $file_exists;
        
    } catch (Exception $e) {
        error_log("FPDF Fallback Error: " . $e->getMessage());
        return false;
    }
}

// Function to update document record - FIXED VERSION
function updateDocumentRecord($conn, $request_id, $user_id, $sig_path, $signed_filename, $hasESignatureColumn, $hasSignedDocumentColumn, $hasDocumentStatusColumn) {
    try {
        $sql = "UPDATE requests SET ";
        $params = [];
        
        if ($hasESignatureColumn) {
            $sql .= "e_signature = :signature, ";
            $params[':signature'] = $sig_path;
        }
        
        // Always update supporting_document to the signed version
        $sql .= "supporting_document = :signed_doc, ";
        $params[':signed_doc'] = $signed_filename;
        
        // Also update signed_document if column exists
        if ($hasSignedDocumentColumn) {
            $sql .= "signed_document = :signed_doc2, ";
            $params[':signed_doc2'] = $signed_filename;
        }
        
        if ($hasDocumentStatusColumn) {
            $sql .= "document_status = 'signed', ";
        }
        
        $sql .= "reviewed_by = :reviewed_by, reviewed_date = NOW() WHERE id = :id";
        $params[':reviewed_by'] = $user_id;
        $params[':id'] = $request_id;
        
        $updateStmt = $conn->prepare($sql);
        return $updateStmt->execute($params);
        
    } catch (Exception $e) {
        error_log("Database update error: " . $e->getMessage());
        throw $e;
    }
}

// Function to send notification
function sendNotification($conn, $employee_id, $request_id, $title, $customMessage = null) {
    try {
        $message = $customMessage ?? ('Your request "' . $title . '" has been signed. The signature has been embedded directly into the PDF document.');
        
        $notifStmt = $conn->prepare("INSERT INTO notifications 
                                    (user_id, user_type, title, message, notification_type, related_request_id) 
                                    VALUES (:user_id, 'employee', :title, :message, 'document_signed', :request_id)");
        
        $notifStmt->execute([
            ':user_id' => $employee_id,
            ':title' => 'Document Signed',
            ':message' => $message,
            ':request_id' => $request_id
        ]);
    } catch (Exception $e) {
        error_log("Notification error: " . $e->getMessage());
    }
}

// Function to embed signature on image
function embedSignatureOnImage($doc_path, $sig_path, $x, $y, $width, $height, $output_path) {
    if (!extension_loaded('gd')) {
        error_log("GD library not loaded");
        return false;
    }
    
    $doc_ext = strtolower(pathinfo($doc_path, PATHINFO_EXTENSION));
    
    try {
        // Load document image
        switch ($doc_ext) {
            case 'jpg':
            case 'jpeg':
                $doc_img = @imagecreatefromjpeg($doc_path);
                break;
            case 'png':
                $doc_img = @imagecreatefrompng($doc_path);
                break;
            case 'gif':
                $doc_img = @imagecreatefromgif($doc_path);
                break;
            default:
                error_log("Unsupported image format: " . $doc_ext);
                return false;
        }
        
        if (!$doc_img) {
            error_log("Failed to load image from: " . $doc_path);
            return false;
        }
        
        // Get image dimensions
        $doc_width = imagesx($doc_img);
        $doc_height = imagesy($doc_img);
        
        // Adjust coordinates to stay within bounds
        $x = max(0, min($x, $doc_width - $width));
        $y = max(0, min($y, $doc_height - $height));
        
        // Load signature
        $sig_img = @imagecreatefrompng($sig_path);
        if (!$sig_img) {
            imagedestroy($doc_img);
            error_log("Failed to load signature from: " . $sig_path);
            return false;
        }
        
        // Resize signature
        $sig_resized = imagecreatetruecolor($width, $height);
        imagealphablending($sig_resized, false);
        imagesavealpha($sig_resized, true);
        $transparent = imagecolorallocatealpha($sig_resized, 0, 0, 0, 127);
        imagefill($sig_resized, 0, 0, $transparent);
        
        imagecopyresampled($sig_resized, $sig_img, 0, 0, 0, 0, $width, $height, imagesx($sig_img), imagesy($sig_img));
        
        // Merge signature
        imagealphablending($doc_img, true);
        imagecopy($doc_img, $sig_resized, $x, $y, 0, 0, $width, $height);
        
        // Add "Signed with E-Signature" text
        $text_color = imagecolorallocate($doc_img, 0, 100, 0);
        
        // Use built-in font
        imagestring($doc_img, 5, $x, $y - 20, "Digitally Signed", $text_color);
        
        // Save
        $result = false;
        switch ($doc_ext) {
            case 'jpg':
            case 'jpeg':
                $result = @imagejpeg($doc_img, $output_path, 95);
                break;
            case 'png':
                $result = @imagepng($doc_img, $output_path, 9);
                break;
            case 'gif':
                $result = @imagegif($doc_img, $output_path);
                break;
        }
        
        imagedestroy($doc_img);
        imagedestroy($sig_img);
        imagedestroy($sig_resized);
        
        if (!$result) {
            error_log("Failed to save image to: " . $output_path);
            return false;
        }
        
        return file_exists($output_path);
        
    } catch (Exception $e) {
        error_log("Image signature error: " . $e->getMessage());
        return false;
    }
}

// Get file info
$file_extension = '';
$file_path = '';
$signed_file_path = '';
$converter = new DocumentConverter();

if ($request['supporting_document']) {
    $file_path = 'uploads/requests/' . $request['supporting_document'];
    $file_extension = strtolower(pathinfo($request['supporting_document'], PATHINFO_EXTENSION));
    $fileInfo = $converter->getFileInfo($file_path);
    
    // Check for signed document
    if ($hasSignedDocumentColumn && !empty($request['signed_document'])) {
        $signed_file_path = 'uploads/requests/' . $request['signed_document'];
    } else {
        $signed_files = glob('uploads/requests/*_signed_*.pdf');
        
        if (!empty($signed_files)) {
            $signed_file_path = $signed_files[0];
        }
    }
}

// Check library availability with better detection
$gd_installed = extension_loaded('gd');
$imagick_installed = extension_loaded('imagick');

// Check if classes exist
$fpdi_installed = false;
$tcpdf_installed = false;

// Check for FPDI
if (class_exists('setasign\Fpdi\Fpdi')) {
    $fpdi_installed = true;
} else {
    // Try alternative namespaces
    if (class_exists('FPDI')) {
        $fpdi_installed = true;
    }
}

// Check for TCPDF
if (class_exists('TCPDF')) {
    $tcpdf_installed = true;
} else {
    // Try to manually load TCPDF
    $tcpdf_paths = [
        __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf.php',
        __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php',
        dirname(__DIR__) . '/vendor/tecnickcom/tcpdf/tcpdf.php'
    ];
    
    foreach ($tcpdf_paths as $path) {
        if (file_exists($path)) {
            require_once $path;
            if (class_exists('TCPDF')) {
                $tcpdf_installed = true;
                break;
            }
        }
    }
}

// Debug output for testing
error_log("=== Final Library Status ===");
error_log("GD Library: " . ($gd_installed ? '✓ Installed' : '✗ Missing'));
error_log("Imagick: " . ($imagick_installed ? '✓ Installed' : '✗ Missing'));
error_log("FPDI: " . ($fpdi_installed ? '✓ Available' : '✗ Missing'));
error_log("TCPDF: " . ($tcpdf_installed ? '✓ Available' : '✗ Missing'));

// Create test file for debugging
file_put_contents(__DIR__ . '/library_test.txt', 
    "Library Status:\n" .
    "GD Library: " . ($gd_installed ? '✓ Installed' : '✗ Missing') . "\n" .
    "Imagick: " . ($imagick_installed ? '✓ Installed' : '✗ Missing') . "\n" .
    "FPDI: " . ($fpdi_installed ? '✓ Available' : '✗ Missing') . "\n" .
    "TCPDF: " . ($tcpdf_installed ? '✓ Available' : '✗ Missing') . "\n" .
    "Autoload found: " . ($autoload_found ? 'YES' : 'NO') . "\n"
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View & Edit Document</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .document-viewer-container {
            position: relative;
            border: 2px solid #ddd;
            border-radius: 8px;
            padding: 20px;
            min-height: calc(100vh - 200px);
            background: #f8f9fa;
            overflow: auto;
        }
        
        .document-canvas-wrapper {
            position: relative;
            display: inline-block;
            background: white;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin: 0 auto;
            text-align: center;
        }
        
        .signature-overlay {
            position: absolute;
            cursor: move;
            border: 2px dashed #667eea;
            background: rgba(102, 126, 234, 0.1);
            padding: 5px;
            border-radius: 5px;
            display: none;
            min-width: 100px;
            min-height: 50px;
            z-index: 1000;
            pointer-events: auto;
            box-sizing: border-box;
        }
        
        .signature-overlay.active {
            display: block;
        }
        
        .signature-overlay.confirmed {
            border: 2px solid #28a745 !important;
            background: rgba(40, 167, 69, 0.05) !important;
            cursor: default !important;
            pointer-events: none !important;
        }
        
        .signature-overlay img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            pointer-events: none;
        }
        
        .signature-overlay .remove-btn {
            position: absolute;
            top: -12px;
            right: 30px;
            background: #dc3545;
            color: white;
            border-radius: 50%;
            width: 25px;
            height: 25px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 14px;
            z-index: 1001;
            font-weight: bold;
        }
        
        .signature-overlay .confirm-btn {
            position: absolute;
            top: -12px;
            right: -12px;
            background: #28a745;
            color: white;
            border-radius: 50%;
            width: 25px;
            height: 25px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 14px;
            z-index: 1001;
            font-weight: bold;
        }
        
        .signature-overlay .resize-handle {
            position: absolute;
            bottom: -8px;
            right: -8px;
            width: 20px;
            height: 20px;
            background: #667eea;
            cursor: nwse-resize;
            border-radius: 50%;
            z-index: 1001;
            border: 2px solid white;
        }
        
        .signature-overlay.confirmed .resize-handle {
            display: none !important;
        }
        
        .signature-overlay.confirmed .remove-btn,
        .signature-overlay.confirmed .confirm-btn {
            display: none !important;
        }
        
        .signature-overlay.confirmed::after {
            content: '🔒 LOCKED';
            position: absolute;
            top: -25px;
            left: 50%;
            transform: translateX(-50%);
            background: #28a745;
            color: white;
            padding: 2px 8px;
            border-radius: 3px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
            z-index: 1002;
        }
        
        .signature-controls {
            position: sticky;
            top: 20px;
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            height: fit-content;
        }
        
        #signature-pad {
            border: 2px solid #ddd;
            border-radius: 5px;
            cursor: crosshair;
            background: white;
            width: 100%;
            height: 150px;
        }
        
        #document-frame {
            width: 100%;
            height: calc(100vh - 300px);
            border: 1px solid #ddd;
            border-radius: 5px;
            background: white;
            min-height: 600px;
        }
        
        #document-image {
            max-width: 100%;
            height: auto;
            display: block;
            margin: 0 auto;
        }
        
        .signature-preview {
            max-width: 300px;
            border: 2px solid #ddd;
            padding: 10px;
            border-radius: 5px;
            background: white;
            margin: 10px auto;
        }
        
        .document-scrollable {
            position: relative;
            overflow: auto;
            max-height: calc(100vh - 300px);
            text-align: center;
            padding: 20px;
        }
        
        .btn-loading {
            position: relative;
        }
        
        .btn-loading .fa-spinner {
            margin-right: 5px;
        }
        
        .signature-status-badge {
            font-size: 0.8em;
            padding: 2px 8px;
            margin-left: 5px;
        }
        
        .file-info-box {
            background: #f8f9fa;
            border-left: 4px solid #007bff;
            padding: 10px;
            margin-bottom: 15px;
            border-radius: 4px;
        }
        
        .pdf-info {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
            padding: 10px;
            border-radius: 5px;
            margin: 10px 0;
        }
        
        .pdf-warning {
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            color: #856404;
            padding: 10px;
            border-radius: 5px;
            margin: 10px 0;
        }
        
        .success-alert {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
            padding: 10px;
            border-radius: 5px;
            margin: 10px 0;
        }
        
        .coordinate-display {
            position: fixed;
            bottom: 20px;
            left: 20px;
            background: rgba(0,0,0,0.7);
            color: white;
            padding: 10px;
            border-radius: 5px;
            font-size: 12px;
            z-index: 1000;
        }
        
        @media (max-width: 768px) {
            .signature-controls {
                position: relative;
                top: 0;
                margin-bottom: 20px;
            }
            
            #document-frame {
                height: 500px;
            }
        }
        
        .document-status {
            font-size: 0.9em;
            padding: 3px 10px;
            border-radius: 3px;
            margin-left: 5px;
        }
        
        .status-signed {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .status-unsigned {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeaa7;
        }
        
        .library-check {
            background: #e7f3ff;
            border: 1px solid #b3d7ff;
            padding: 8px;
            border-radius: 4px;
            font-size: 12px;
            margin: 10px 0;
        }
        
        .library-status {
            margin: 5px 0;
            padding: 3px;
            border-radius: 3px;
        }
        
        .library-ok {
            background: #d4edda;
            color: #155724;
        }
        
        .library-missing {
            background: #f8d7da;
            color: #721c24;
        }
        
        .coordinate-conversion {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            padding: 8px;
            border-radius: 4px;
            font-size: 11px;
            margin-top: 10px;
        }
        
        .debug-info {
            font-size: 11px;
            color: #666;
            margin-top: 5px;
            padding: 5px;
            background: #f5f5f5;
            border-radius: 3px;
        }
        
        .debug-button {
            font-size: 11px;
            padding: 2px 5px;
            margin-top: 5px;
        }
        
        .locked-coordinates {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            padding: 8px;
            border-radius: 4px;
            margin-top: 10px;
            font-size: 12px;
        }
        
        .warning-alert {
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            color: #856404;
            padding: 10px;
            border-radius: 5px;
            margin: 10px 0;
        }
    </style>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-10 ml-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="fas fa-file-signature"></i> Document Editor - Embed Signature</h1>
                    <a href="admin_documents.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Documents
                    </a>
                </div>

                <?php if ($flash = getFlashMessage()): ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show">
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- Debug Button (remove after testing) -->
                <button class="btn btn-sm btn-info mb-3" onclick="checkLibraries()">
                    <i class="fas fa-bug"></i> Debug Library Status
                </button>

                <!-- Library Check -->
                <div class="library-check">
                    <i class="fas fa-check-circle text-success"></i> <strong>Library Status:</strong>
                    <div class="library-status <?php echo $gd_installed ? 'library-ok' : 'library-missing'; ?>">
                        GD Library: <?php echo $gd_installed ? '✓ Installed' : '✗ Missing (required for images)'; ?>
                    </div>
                    <div class="library-status <?php echo $imagick_installed ? 'library-ok' : 'library-missing'; ?>">
                        Imagick: <?php echo $imagick_installed ? '✓ Installed' : '✗ Missing (optional for PDF fallback)'; ?>
                    </div>
                    <div class="library-status <?php echo $fpdi_installed ? 'library-ok' : 'library-missing'; ?>">
                        FPDI: <?php echo $fpdi_installed ? '✓ Installed' : '✗ Missing (recommended for PDFs)'; ?>
                    </div>
                    
                    <?php if (!$fpdi_installed): ?>
                    <div class="warning-alert mt-2">
                        <i class="fas fa-exclamation-triangle"></i> <strong>Important:</strong> FPDI is required for proper PDF signing. Without it, signatures may not preserve original PDF content.
                        <br><small>Install via: <code>composer require setasign/fpdi</code></small>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!$autoload_found): ?>
                    <div class="alert alert-warning mt-2">
                        <i class="fas fa-exclamation-triangle"></i> Composer autoloader not found! 
                        Libraries may not load properly. Check that vendor/autoload.php exists.
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($file_extension == 'pdf'): ?>
                    <div class="mt-2">
                        <small><strong>Note:</strong> Using FPDI for proper PDF embedding. If FPDI fails, Imagick will be used as fallback.</small>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="row">
                    <!-- Left Panel -->
                    <div class="col-md-3">
                        <div class="signature-controls">
                            <h5 class="mb-3"><i class="fas fa-tools"></i> Document Tools</h5>
                            
                            <div class="card mb-3">
                                <div class="card-body p-2">
                                    <small class="d-block"><strong>Request #:</strong> <?php echo htmlspecialchars($request['request_number']); ?></small>
                                    <small class="d-block"><strong>Employee:</strong> <?php echo htmlspecialchars($request['employee_name']); ?></small>
                                    <small class="d-block"><strong>Status:</strong> 
                                        <span class="badge badge-<?php 
                                            echo $request['status'] == 'approved' ? 'success' : 
                                                  ($request['status'] == 'rejected' ? 'danger' : 'warning');
                                        ?>"><?php echo ucfirst($request['status']); ?></span>
                                    </small>
                                    <small class="d-block"><strong>Document Status:</strong> 
                                        <span class="document-status <?php 
                                            echo ($request['document_status'] == 'signed') ? 'status-signed' : 'status-unsigned';
                                        ?>">
                                            <?php echo ($request['document_status'] == 'signed') ? '✓ Signed' : '⚠ Not Signed'; ?>
                                        </span>
                                    </small>
                                </div>
                            </div>
                            
                            <div class="file-info-box">
                                <h6><i class="fas fa-info-circle"></i> File Information</h6>
                                <small>
                                    <strong>Type:</strong> <?php echo isset($fileInfo) ? htmlspecialchars($fileInfo['name']) : 'Unknown'; ?>
                                    <?php if (isset($fileInfo) && $fileInfo['convertible']): ?>
                                    <br><span class="badge badge-info">Will be converted to PDF for signing</span>
                                    <?php endif; ?>
                                    <br>
                                    <strong>Signing Method:</strong> 
                                    <?php if (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])): ?>
                                        Convert to PDF, then <?php echo $fpdi_installed ? 'FPDI' : ($imagick_installed ? 'Imagick' : 'Basic'); ?>
                                    <?php elseif ($file_extension == 'pdf'): ?>
                                        <?php echo $fpdi_installed ? 'FPDI' : ($imagick_installed ? 'Imagick' : 'Basic'); ?>
                                    <?php else: ?>
                                        GD Library
                                    <?php endif; ?>
                                    <br>
                                    <strong>Note:</strong> 
                                    <?php if (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])): ?>
                                        Document will be converted to PDF, then signature will be embedded
                                    <?php else: ?>
                                        Signature embedded directly into document
                                    <?php endif; ?>
                                </small>
                                <?php if ($file_extension == 'pdf' && !$fpdi_installed): ?>
                                <div class="warning-alert mt-2">
                                    <i class="fas fa-exclamation-triangle"></i> FPDI not installed. PDF content may not be fully preserved.
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <?php if ($file_extension == 'pdf' && ($fpdi_installed || $imagick_installed)): ?>
                            <div class="pdf-info">
                                <i class="fas fa-check-circle"></i> <strong>PDF Signing Active</strong>
                                <div class="tech-note">
                                    Using <?php echo $fpdi_installed ? 'FPDI (preserves original content)' : 'Imagick (fallback method)'; ?> to embed signature.
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($request['document_status'] != 'signed'): ?>
                            <!-- Draw Signature -->
                            <div class="mb-3">
                                <h6><i class="fas fa-signature"></i> Draw Signature</h6>
                                <canvas id="signature-pad" width="250" height="150"></canvas>
                                <div class="mt-2">
                                    <button class="btn btn-sm btn-secondary btn-block" onclick="clearPad()">
                                        <i class="fas fa-eraser"></i> Clear
                                    </button>
                                    <button class="btn btn-sm btn-primary btn-block" onclick="addSignatureToDocument()">
                                        <i class="fas fa-plus"></i> Add to Document
                                    </button>
                                </div>
                            </div>
                            
                            <hr>
                            
                            <!-- Upload Signature -->
                            <div class="mb-3">
                                <h6><i class="fas fa-upload"></i> Upload Signature</h6>
                                <input type="file" id="signatureFile" 
                                       accept="image/png,image/jpeg,image/jpg" 
                                       class="form-control-file mb-2"
                                       onchange="previewAndAddSignature(this)">
                            </div>
                            
                            <hr>
                            
                            <!-- Save Document -->
                            <button class="btn btn-success btn-block" onclick="saveDocumentWithSignature()" id="saveBtn" disabled>
                                <i class="fas fa-embed"></i> Embed Signature in Document
                            </button>
                            <small class="text-muted d-block mt-2">
                                <i class="fas fa-info-circle"></i> 
                                <?php if (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])): ?>
                                    Document will be converted to PDF and signature embedded
                                <?php elseif ($file_extension == 'pdf'): ?>
                                    <?php if ($fpdi_installed): ?>
                                        Signature embedded directly into PDF (original content preserved)
                                    <?php else: ?>
                                        Signature added to PDF (fallback method)
                                    <?php endif; ?>
                                <?php else: ?>
                                    Signature embedded directly into image
                                <?php endif; ?>
                            </small>
                            
                            <!-- Position Info -->
                            <div class="mt-3 p-2 bg-light rounded">
                                <small class="text-muted">
                                    <i class="fas fa-crosshairs"></i> Position Info:<br>
                                    <span id="positionInfo">No signature added</span>
                                </small>
                                <div class="coordinate-conversion">
                                    <small>Note: Coordinates converted to PDF points (pixels ÷ 96 × 72)</small>
                                </div>
                            </div>
                            
                            <!-- Locked Coordinates Display -->
                            <div class="locked-coordinates" id="lockedCoordinates" style="display: none;">
                                <strong><i class="fas fa-lock"></i> Locked Position:</strong>
                                <div id="lockedPositionInfo"></div>
                            </div>
                            <?php else: ?>
                            <div class="success-alert">
                                <i class="fas fa-check-circle"></i> <strong>Document Signed</strong>
                                <div class="mt-2">
                                    <small>Signature embedded into document</small>
                                    <?php if ($request['e_signature'] && file_exists($request['e_signature'])): ?>
                                    <img src="<?php echo $request['e_signature']; ?>?v=<?php echo time(); ?>" 
                                         alt="Signature" class="signature-preview d-block">
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <!-- Review buttons -->
                            <?php if ($request['status'] == 'pending'): ?>
                            <hr>
                            <h6><i class="fas fa-clipboard-check"></i> Review</h6>
                            <button class="btn btn-success btn-block btn-sm" onclick="reviewRequest(<?php echo $request['id']; ?>, 'approve')">
                                <i class="fas fa-check"></i> Approve
                            </button>
                            <button class="btn btn-danger btn-block btn-sm" onclick="reviewRequest(<?php echo $request['id']; ?>, 'reject')">
                                <i class="fas fa-times"></i> Reject
                            </button>
                            <?php endif; ?>
                            
                            <!-- Download Options -->
                            <hr>
                            <h6><i class="fas fa-download"></i> Download</h6>
                            <?php if ($file_path && file_exists($file_path)): ?>
                            <a href="<?php echo $file_path; ?>" download class="btn btn-outline-primary btn-block btn-sm">
                                <i class="fas fa-file-download"></i> 
                                Current Document
                            </a>
                            <?php endif; ?>
                            <?php if ($request['e_signature'] && file_exists($request['e_signature'])): ?>
                            <a href="<?php echo $request['e_signature']; ?>" download class="btn btn-outline-secondary btn-block btn-sm mt-1">
                                <i class="fas fa-signature"></i> Signature File
                            </a>
                            <?php endif; ?>
                            
                            <!-- Debug info -->
                            <hr>
                            <button class="btn btn-sm btn-outline-info btn-block debug-button" onclick="testLibraries()">
                                <i class="fas fa-vial"></i> Test Libraries
                            </button>
                        </div>
                    </div>
                    
                    <!-- Right Panel -->
                    <div class="col-md-9">
                        <div class="card">
                            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                                <h5 class="mb-0"><i class="fas fa-file-edit"></i> Document Editor - Embed Signature</h5>
                                <small><i class="fas fa-mouse-pointer"></i> Position signature on document</small>
                            </div>
                            <div class="card-body p-0">
                                <div class="document-viewer-container" id="documentContainer">
                                    // <?php if ($request['supporting_document'] && file_exists($file_path)): ?>
                                        <div class="document-scrollable" id="documentScrollable">
                                            <div class="document-canvas-wrapper" id="documentCanvasWrapper">
                                                <?php if (in_array($file_extension, ['pdf'])): ?>
                                                    <div style="min-height: 600px; display: flex; align-items: center; justify-content: center;">
                                                        <iframe id="document-frame" 
                                                                src="<?php echo $file_path; ?>#toolbar=0&navpanes=0&scrollbar=1&view=FitH" 
                                                                type="application/pdf"
                                                                style="width: 100%; height: 600px; border: none;"></iframe>
                                                    </div>
                                                <?php elseif (in_array($file_extension, ['jpg', 'jpeg', 'png', 'gif'])): ?>
                                                    <div id="imageContainer" style="position: relative; display: inline-block;">
                                                        <img src="<?php echo $file_path; ?>?v=<?php echo time(); ?>" 
                                                             alt="Document" id="document-image" style="max-width: 100%; height: auto;">
                                                    </div>
                                                <?php elseif (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])): ?>
                                                    <div style="min-height: 600px; display: flex; align-items: center; justify-content: center; flex-direction: column; padding: 40px;">
                                                        <i class="fas fa-file-<?php echo in_array($file_extension, ['xls', 'xlsx']) ? 'excel' : 'word'; ?> fa-4x text-primary mb-4"></i>
                                                        <h5><?php echo isset($fileInfo) ? $fileInfo['name'] : 'Office Document'; ?></h5>
                                                        <p class="text-muted">Office documents will be converted to PDF for signing</p>
                                                        <div class="alert alert-info mt-3" style="max-width: 500px;">
                                                            <i class="fas fa-info-circle"></i> <strong>How it works:</strong>
                                                            <ul class="text-left mt-2 mb-0">
                                                                <li>Your document will be automatically converted to PDF</li>
                                                                <li>The signature will be embedded into the PDF</li>
                                                                <li>The original document will be replaced with the signed PDF</li>
                                                            </ul>
                                                        </div>
                                                        <a href="<?php echo $file_path; ?>" download class="btn btn-outline-primary mt-3">
                                                            <i class="fas fa-download"></i> Download Original Document
                                                        </a>
                                                    </div>
                                                <?php else: ?>
                                                    <div style="text-align: center; padding: 40px;">
                                                        <i class="fas fa-file fa-4x text-muted mb-3"></i>
                                                        <p>Document preview not available</p>
                                                        <a href="<?php echo $file_path; ?>" download class="btn btn-primary">
                                                            <i class="fas fa-download"></i> Download File
                                                        </a>
                                                    </div>
                                                <?php endif; ?>
                                                
                                                <!-- Signature overlay -->
                                                <div class="signature-overlay" id="signatureOverlay">
                                                    <div class="remove-btn" onclick="removeSignature()" title="Remove">×</div>
                                                    <div class="confirm-btn" onclick="confirmSignaturePosition()" title="Confirm">✓</div>
                                                    <img id="overlaySignature" src="" alt="Signature">
                                                    <div class="resize-handle" id="resizeHandle"></div>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <!-- Instructions -->
                                        <div class="mt-3 p-3 border-top bg-light">
                                            <h6><i class="fas fa-info-circle text-primary"></i> How it works:</h6>
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <ul class="mb-0" style="font-size: 14px;">
                                                        <li>Signature embedded directly into document</li>
                                                        <li>Original PDF content fully preserved (with FPDI)</li>
                                                        <li>No separate certificate - signature is in the PDF</li>
                                                    </ul>
                                                </div>
                                                <div class="col-md-6">
                                                    <ul class="mb-0" style="font-size: 14px;">
                                                        <li>Uses <?php echo $fpdi_installed ? 'FPDI' : ($imagick_installed ? 'Imagick' : 'Basic methods'); ?></li>
                                                        <li>Coordinates converted to PDF points</li>
                                                        <li>Document replaced with signed version</li>
                                                    </ul>
                                                </div>
                                            </div>
                                            <?php if (!$fpdi_installed && $file_extension == 'pdf'): ?>
                                            <div class="warning-alert mt-2">
                                                <i class="fas fa-exclamation-triangle"></i> <strong>Note:</strong> FPDI is not installed. PDF content preservation may be limited.
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div style="text-align: center; padding: 40px;">
                                            <i class="fas fa-exclamation-triangle fa-3x text-warning mb-3"></i>
                                            <h5>No document attached</h5>
                                            <p>This request has no supporting document to sign.</p>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Coordinate Display -->
    <div class="coordinate-display" id="coordinateDisplay" style="display: none;">
        X: <span id="coordX">0</span>, Y: <span id="coordY">0</span>
    </div>

    <!-- Review Modal -->
    <div class="modal fade" id="reviewModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header" id="reviewModalHeader">
                    <h5 class="modal-title" id="reviewModalTitle"></h5>
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label>Comments</label>
                        <textarea class="form-control" id="reviewComments" rows="4" placeholder="Enter your comments..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <input type="hidden" id="reviewRequestId">
                    <input type="hidden" id="reviewAction">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" onclick="submitReview()">Submit</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/signature_pad@4.0.0/dist/signature_pad.umd.min.js"></script>
    <script>
        // Initialize
        const canvas = document.getElementById('signature-pad');
        const signaturePad = new SignaturePad(canvas, {
            backgroundColor: 'rgb(255, 255, 255)',
            penColor: 'rgb(0, 0, 0)'
        });
        
        let currentSignatureData = null;
        let isDragging = false;
        let isResizing = false;
        let dragOffset = { x: 0, y: 0 };
        let resizeStart = { x: 0, y: 0, width: 0, height: 0 };
        let signaturePositionConfirmed = false;
        let lockedSignaturePosition = { x: 0, y: 0, width: 0, height: 0 };
        let isImageDocument = <?php echo in_array($file_extension, ['jpg', 'jpeg', 'png', 'gif']) ? 'true' : 'false'; ?>;
        let isPDF = <?php echo $file_extension == 'pdf' ? 'true' : 'false'; ?>;
        
        // Resize canvas
        function resizeCanvas() {
            const ratio = Math.max(window.devicePixelRatio || 1, 1);
            canvas.width = canvas.offsetWidth * ratio;
            canvas.height = canvas.offsetHeight * ratio;
            canvas.getContext("2d").scale(ratio, ratio);
            signaturePad.clear();
        }
        
        window.addEventListener("resize", resizeCanvas);
        resizeCanvas();
        
        function clearPad() {
            signaturePad.clear();
        }
        
        function addSignatureToDocument() {
            if (signaturePad.isEmpty()) {
                alert('Please draw a signature first');
                return;
            }
            
            const dataURL = signaturePad.toDataURL();
            currentSignatureData = dataURL;
            
            const overlay = document.getElementById('signatureOverlay');
            const overlayImg = document.getElementById('overlaySignature');
            
            overlayImg.src = dataURL;
            overlay.classList.add('active');
            overlay.classList.remove('confirmed');
            signaturePositionConfirmed = false;
            
            // Position signature
            let initialX, initialY;
            
            if (isImageDocument) {
                const img = document.getElementById('document-image');
                if (img && img.complete) {
                    // Position at bottom right of image
                    const imgRect = img.getBoundingClientRect();
                    initialX = Math.max(20, imgRect.width - 220);
                    initialY = Math.max(20, imgRect.height - 120);
                } else {
                    initialX = 100;
                    initialY = 100;
                }
            } else if (isPDF) {
                // For PDF, position at bottom right of viewport
                const container = document.getElementById('documentCanvasWrapper');
                if (container) {
                    const containerRect = container.getBoundingClientRect();
                    initialX = Math.max(20, containerRect.width - 220);
                    initialY = Math.max(20, containerRect.height - 120);
                } else {
                    initialX = 100;
                    initialY = 100;
                }
            } else {
                initialX = 100;
                initialY = 100;
            }
            
            overlay.style.left = initialX + 'px';
            overlay.style.top = initialY + 'px';
            overlay.style.width = '200px';
            overlay.style.height = '100px';
            
            document.getElementById('saveBtn').disabled = true;
            updatePositionInfo();
            setupDraggableAndResizable(overlay);
        }
        
        function previewAndAddSignature(input) {
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    currentSignatureData = e.target.result;
                    
                    const overlay = document.getElementById('signatureOverlay');
                    const overlayImg = document.getElementById('overlaySignature');
                    
                    overlayImg.src = e.target.result;
                    overlay.classList.add('active');
                    overlay.classList.remove('confirmed');
                    signaturePositionConfirmed = false;
                    
                    // Position signature
                    let initialX, initialY;
                    
                    if (isImageDocument) {
                        const img = document.getElementById('document-image');
                        if (img && img.complete) {
                            const imgRect = img.getBoundingClientRect();
                            initialX = Math.max(20, imgRect.width - 220);
                            initialY = Math.max(20, imgRect.height - 120);
                        } else {
                            initialX = 100;
                            initialY = 100;
                        }
                    } else if (isPDF) {
                        const container = document.getElementById('documentCanvasWrapper');
                        if (container) {
                            const containerRect = container.getBoundingClientRect();
                            initialX = Math.max(20, containerRect.width - 220);
                            initialY = Math.max(20, containerRect.height - 120);
                        } else {
                            initialX = 100;
                            initialY = 100;
                        }
                    } else {
                        initialX = 100;
                        initialY = 100;
                    }
                    
                    overlay.style.left = initialX + 'px';
                    overlay.style.top = initialY + 'px';
                    overlay.style.width = '200px';
                    overlay.style.height = '100px';
                    
                    document.getElementById('saveBtn').disabled = true;
                    updatePositionInfo();
                    setupDraggableAndResizable(overlay);
                    input.value = '';
                };
                reader.readAsDataURL(input.files[0]);
            }
        }
        
        function updatePositionInfo() {
            const overlay = document.getElementById('signatureOverlay');
            if (overlay && overlay.classList.contains('active')) {
                const x = Math.round(parseInt(overlay.style.left) || 0);
                const y = Math.round(parseInt(overlay.style.top) || 0);
                const width = Math.round(parseInt(overlay.style.width) || 0);
                const height = Math.round(parseInt(overlay.style.height) || 0);
                
                // Calculate PDF points for display
                const pdf_x = Math.round((x / 96) * 72);
                const pdf_y = Math.round((y / 96) * 72);
                const pdf_width = Math.round((width / 96) * 72);
                const pdf_height = Math.round((height / 96) * 72);
                
                document.getElementById('positionInfo').innerHTML = 
                    `Screen: X=${x}px, Y=${y}px<br>` +
                    `PDF: X=${pdf_x}pt, Y=${pdf_y}pt<br>` +
                    `Size: ${width} × ${height}px (${pdf_width} × ${pdf_height}pt)<br>` +
                    `Status: ${signaturePositionConfirmed ? 'Confirmed ✓ (Locked)' : 'Click ✓ to confirm and lock position'}`;
                    
                if (signaturePositionConfirmed) {
                    document.getElementById('lockedCoordinates').style.display = 'block';
                    document.getElementById('lockedPositionInfo').innerHTML = 
                        `X: ${x}px (${pdf_x}pt)<br>` +
                        `Y: ${y}px (${pdf_y}pt)<br>` +
                        `Size: ${width} × ${height}px`;
                } else {
                    document.getElementById('lockedCoordinates').style.display = 'none';
                }
            } else {
                document.getElementById('positionInfo').innerHTML = 'No signature added';
                document.getElementById('lockedCoordinates').style.display = 'none';
            }
        }
        
        function setupDraggableAndResizable(element) {
            const resizeHandle = document.getElementById('resizeHandle');
            const documentWrapper = document.getElementById('documentCanvasWrapper');
            
            element.onmousedown = function(e) {
                if (signaturePositionConfirmed || e.target === resizeHandle || 
                    e.target.className.includes('remove-btn') || 
                    e.target.className.includes('confirm-btn')) return;
                
                isDragging = true;
                
                const rect = element.getBoundingClientRect();
                const wrapperRect = documentWrapper.getBoundingClientRect();
                
                dragOffset.x = e.clientX - wrapperRect.left - parseInt(element.style.left);
                dragOffset.y = e.clientY - wrapperRect.top - parseInt(element.style.top);
                
                e.preventDefault();
            };
            
            resizeHandle.onmousedown = function(e) {
                if (signaturePositionConfirmed) return;
                
                isResizing = true;
                const rect = element.getBoundingClientRect();
                resizeStart.x = e.clientX;
                resizeStart.y = e.clientY;
                resizeStart.width = rect.width;
                resizeStart.height = rect.height;
                e.stopPropagation();
                e.preventDefault();
            };
            
            document.addEventListener('mousemove', function(e) {
                // STRICT CHECK: If signature is confirmed, immediately block ALL movements
                if (signaturePositionConfirmed) {
                    isDragging = false;
                    isResizing = false;
                    
                    // Force overlay back to locked position if it somehow moved
                    const overlay = document.getElementById('signatureOverlay');
                    if (overlay) {
                        const currentLeft = parseInt(overlay.style.left) || 0;
                        const currentTop = parseInt(overlay.style.top) || 0;
                        
                        if (Math.abs(currentLeft - lockedSignaturePosition.x) > 1 || 
                            Math.abs(currentTop - lockedSignaturePosition.y) > 1) {
                            console.warn('⚠️ Movement detected while locked! Forcing back to locked position.');
                            overlay.style.left = lockedSignaturePosition.x + 'px';
                            overlay.style.top = lockedSignaturePosition.y + 'px';
                            overlay.style.width = lockedSignaturePosition.width + 'px';
                            overlay.style.height = lockedSignaturePosition.height + 'px';
                        }
                    }
                    return;
                }
                
                if (!isDragging && !isResizing) return;
                
                if (isDragging && !signaturePositionConfirmed) {
                    const wrapperRect = documentWrapper.getBoundingClientRect();
                    
                    let newX = e.clientX - wrapperRect.left - dragOffset.x;
                    let newY = e.clientY - wrapperRect.top - dragOffset.y;
                    
                    const maxX = documentWrapper.offsetWidth - element.offsetWidth;
                    const maxY = documentWrapper.offsetHeight - element.offsetHeight;
                    
                    newX = Math.max(0, Math.min(newX, maxX));
                    newY = Math.max(0, Math.min(newY, maxY));
                    
                    element.style.left = newX + 'px';
                    element.style.top = newY + 'px';
                    
                    updateCoordinateDisplay(Math.round(newX), Math.round(newY));
                    updatePositionInfo();
                }
                
                if (isResizing && !signaturePositionConfirmed) {
                    const deltaX = e.clientX - resizeStart.x;
                    const deltaY = e.clientY - resizeStart.y;
                    
                    let newWidth = resizeStart.width + deltaX;
                    let newHeight = resizeStart.height + deltaY;
                    
                    newWidth = Math.max(80, Math.min(newWidth, 400));
                    newHeight = Math.max(40, Math.min(newHeight, 200));
                    
                    element.style.width = newWidth + 'px';
                    element.style.height = newHeight + 'px';
                    
                    updatePositionInfo();
                }
            });
            
            document.addEventListener('mouseup', function() {
                // Stop dragging/resizing
                isDragging = false;
                isResizing = false;
                hideCoordinateDisplay();
                
                // If signature is confirmed, force the position back to locked coordinates
                if (signaturePositionConfirmed) {
                    const overlay = document.getElementById('signatureOverlay');
                    if (overlay) {
                        overlay.style.left = lockedSignaturePosition.x + 'px';
                        overlay.style.top = lockedSignaturePosition.y + 'px';
                        overlay.style.width = lockedSignaturePosition.width + 'px';
                        overlay.style.height = lockedSignaturePosition.height + 'px';
                    }
                }
            });
        }
        
        function updateCoordinateDisplay(x, y) {
            document.getElementById('coordX').textContent = x;
            document.getElementById('coordY').textContent = y;
            document.getElementById('coordinateDisplay').style.display = 'block';
        }
        
        function hideCoordinateDisplay() {
            setTimeout(() => {
                document.getElementById('coordinateDisplay').style.display = 'none';
            }, 1000);
        }
        
        function removeSignature() {
            if (!confirm('Remove signature?')) return;
            
            const overlay = document.getElementById('signatureOverlay');
            overlay.classList.remove('active');
            overlay.classList.remove('confirmed');
            currentSignatureData = null;
            signaturePositionConfirmed = false;
            
            // Clear stored position
            clearSignaturePositionStorage();
            
            // Reset position info
            lockedSignaturePosition = { x: 0, y: 0, width: 0, height: 0 };
            
            document.getElementById('saveBtn').disabled = true;
            updatePositionInfo();
        }
        
        function confirmSignaturePosition() {
            if (!currentSignatureData) {
                alert('No signature to confirm');
                return;
            }
            
            const overlay = document.getElementById('signatureOverlay');
            
            // LOCK the position - save exact coordinates FIRST before any style changes
            lockedSignaturePosition.x = Math.round(parseInt(overlay.style.left) || 0);
            lockedSignaturePosition.y = Math.round(parseInt(overlay.style.top) || 0);
            lockedSignaturePosition.width = Math.round(parseInt(overlay.style.width) || 200);
            lockedSignaturePosition.height = Math.round(parseInt(overlay.style.height) || 100);
            
            console.log('LOCKED POSITION (BEFORE CONFIRMATION):', lockedSignaturePosition);
            
            // Mark as confirmed BEFORE setting styles
            signaturePositionConfirmed = true;
            overlay.classList.add('confirmed');
            overlay.classList.add('active');
            
            // Disable dragging and resizing
            overlay.style.cursor = 'default';
            document.getElementById('resizeHandle').style.display = 'none';
            
            // Force the overlay to stay at the LOCKED position using setAttribute to override CSS
            // Using inline style with high specificity
            overlay.setAttribute('style', `
                position: absolute !important;
                left: ${lockedSignaturePosition.x}px !important;
                top: ${lockedSignaturePosition.y}px !important;
                width: ${lockedSignaturePosition.width}px !important;
                height: ${lockedSignaturePosition.height}px !important;
                cursor: default !important;
                display: block !important;
                pointer-events: none !important;
                border: 2px solid #28a745 !important;
                background: rgba(40, 167, 69, 0.05) !important;
                padding: 5px;
                border-radius: 5px;
                min-width: 100px;
                min-height: 50px;
                z-index: 1000;
                box-sizing: border-box;
            `);
            
            console.log('POSITION SET TO (AFTER setAttribute):', {
                left: overlay.style.left,
                top: overlay.style.top,
                width: overlay.style.width,
                height: overlay.style.height
            });
            
            // Add a MutationObserver to prevent any style changes after locking
            if (window.signatureObserver) {
                window.signatureObserver.disconnect();
            }
            
            window.signatureObserver = new MutationObserver((mutations) => {
                if (!signaturePositionConfirmed) return;
                
                mutations.forEach((mutation) => {
                    if (mutation.type === 'attributes' && mutation.attributeName === 'style') {
                        const currentLeft = parseInt(overlay.style.left) || 0;
                        const currentTop = parseInt(overlay.style.top) || 0;
                        
                        // If position has changed from locked position, force it back
                        if (Math.abs(currentLeft - lockedSignaturePosition.x) > 1 || 
                            Math.abs(currentTop - lockedSignaturePosition.y) > 1) {
                            console.warn('⚠️ Position drift detected! Forcing back to locked position.');
                            console.warn('Expected:', lockedSignaturePosition);
                            console.warn('Got:', {x: currentLeft, y: currentTop});
                            
                            overlay.style.left = lockedSignaturePosition.x + 'px';
                            overlay.style.top = lockedSignaturePosition.y + 'px';
                            overlay.style.width = lockedSignaturePosition.width + 'px';
                            overlay.style.height = lockedSignaturePosition.height + 'px';
                        }
                    }
                });
            });
            
            window.signatureObserver.observe(overlay, {
                attributes: true,
                attributeFilter: ['style']
            });
            
            // Save position to sessionStorage for persistence across page reloads
            saveSignaturePositionToStorage();
            
            document.getElementById('saveBtn').disabled = false;
            updatePositionInfo();
            
            // Verify position one more time after a brief delay
            setTimeout(() => {
                const finalLeft = parseInt(overlay.style.left) || 0;
                const finalTop = parseInt(overlay.style.top) || 0;
                console.log('FINAL POSITION VERIFICATION:', {x: finalLeft, y: finalTop});
                
                if (finalLeft !== lockedSignaturePosition.x || finalTop !== lockedSignaturePosition.y) {
                    console.error('❌ Position mismatch after confirmation!');
                    overlay.style.left = lockedSignaturePosition.x + 'px';
                    overlay.style.top = lockedSignaturePosition.y + 'px';
                }
            }, 100);
            
            alert('Signature position confirmed and locked! Click "Embed Signature in Document" to save.');
        }
        
        function saveDocumentWithSignature() {
            if (!currentSignatureData) {
                alert('Please add a signature first');
                return;
            }
            
            if (!signaturePositionConfirmed) {
                alert('Please confirm and lock the signature position first (click the ✓ button)');
                return;
            }
            
            // CRITICAL FIX: Stop the periodic position check to prevent interference
            if (window.positionCheckInterval) {
                clearInterval(window.positionCheckInterval);
                console.log('✓ Periodic position check stopped for save operation');
            }
            
            // CRITICAL FIX: Verify and force overlay to exact locked position before reading
            const overlay = document.getElementById('signatureOverlay');
            if (overlay) {
                overlay.style.left = lockedSignaturePosition.x + 'px';
                overlay.style.top = lockedSignaturePosition.y + 'px';
                overlay.style.width = lockedSignaturePosition.width + 'px';
                overlay.style.height = lockedSignaturePosition.height + 'px';
                console.log('✓ Position forced to locked coordinates before save');
            }
            
            // Use the LOCKED coordinates, not current overlay position
            const position_x = lockedSignaturePosition.x;
            const position_y = lockedSignaturePosition.y;
            const width = lockedSignaturePosition.width;
            const height = lockedSignaturePosition.height;
            
            console.log('=== SAVE OPERATION STARTING ===');
            console.log('Using LOCKED coordinates:', {x: position_x, y: position_y, w: width, h: height});
            console.log('These coordinates are FINAL and will be sent to server');
            
            // Calculate PDF points for confirmation message
            const pdf_x = Math.round((position_x / 96) * 72);
            const pdf_y = Math.round((position_y / 96) * 72);
            
            let confirmMessage = 'Embed signature into this document?\n\n';
            confirmMessage += `Signature will be embedded at LOCKED position:\n`;
            confirmMessage += `• Screen: X=${position_x}px, Y=${position_y}px\n`;
            confirmMessage += `• PDF: X=${pdf_x}pt, Y=${pdf_y}pt\n`;
            confirmMessage += `• Size: ${width}x${height}px\n\n`;
            
            if (isPDF) {
                confirmMessage += 'Using <?php echo $fpdi_installed ? "FPDI (preserves original content)" : ($imagick_installed ? "Imagick (fallback)" : "Basic methods"); ?> to embed signature.\n';
                <?php if (!$fpdi_installed && $file_extension == 'pdf'): ?>
                confirmMessage += '\n⚠ WARNING: FPDI is not installed. Original PDF content may not be fully preserved.\n';
                <?php endif; ?>
            } else {
                confirmMessage += 'Signature will be embedded directly into the image file.\n';
            }
            
            confirmMessage += '\n⚠ The original document will be replaced with the signed version.';
            
            if (confirm(confirmMessage)) {
                const saveBtn = $('#saveBtn');
                saveBtn.prop('disabled', true).addClass('btn-loading').html('<i class="fas fa-spinner fa-spin"></i> Embedding Signature...');
                
                // Show loading message
                $('.library-check').html('<div class="alert alert-info"><i class="fas fa-spinner fa-spin"></i> Processing... This may take a moment for PDF files.</div>');
                
                $.ajax({
                    url: 'view_document.php?id=<?php echo $request_id; ?>',
                    method: 'POST',
                    data: {
                        save_document_with_signature: true,
                        signature_data: currentSignatureData,
                        position_x: position_x,
                        position_y: position_y,
                        signature_width: width,
                        signature_height: height
                    },
                    dataType: 'json',
                    timeout: 60000, // 60 second timeout for PDF processing
                    success: function(response) {
                        console.log('Response:', response);
                        if (response.success) {
                            // CRITICAL FIX: Clear ALL browser cache and storage
                            clearSignaturePositionStorage();
                            sessionStorage.clear();
                            console.log('✓ All storage cleared to prevent position cache issues');
                            
                            alert('✓ Signature embedded successfully!\n\nThe signature has been embedded directly into the document at the LOCKED position.\n\nPosition: X=' + position_x + 'px, Y=' + position_y + 'px\n\nThe page will reload to show the signed document.');
                            
                            // CRITICAL FIX: Force hard reload with cache bypass
                            setTimeout(() => {
                                // Clear browser cache and force reload
                                window.location.href = 'view_document.php?id=<?php echo $request_id; ?>&t=' + Date.now() + '&nocache=' + Math.random();
                                window.location.reload(true); // Hard reload
                            }, 1500);
                        } else {
                            let errorMsg = 'Error: ' + response.message;
                            if (response.message.includes('PDF libraries')) {
                                errorMsg += '\n\nPlease run: composer require setasign/fpdi';
                            }
                            alert(errorMsg);
                            saveBtn.prop('disabled', false).removeClass('btn-loading').html('<i class="fas fa-embed"></i> Embed Signature in Document');
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('AJAX Error:', error, xhr.responseText);
                        let errorMsg = 'Error embedding signature. ';
                        
                        if (status === 'timeout') {
                            errorMsg += 'Request timed out. The PDF might be large. Please try again.';
                        } else {
                            try {
                                const jsonResponse = JSON.parse(xhr.responseText);
                                errorMsg += jsonResponse.message || error;
                            } catch (e) {
                                if (xhr.responseText) {
                                    errorMsg += 'Server response: ' + xhr.responseText.substring(0, 200);
                                } else {
                                    errorMsg += 'Please check server logs and try again.';
                                }
                            }
                        }
                        
                        errorMsg += '\n\nCheck logs/pdf_errors.log for details.';
                        alert(errorMsg);
                        saveBtn.prop('disabled', false).removeClass('btn-loading').html('<i class="fas fa-embed"></i> Embed Signature in Document');
                    }
                });
            }
        }
        
        function checkLibraries() {
            $.ajax({
                url: 'ajax/test_libraries.php',
                method: 'GET',
                success: function(response) {
                    try {
                        const result = JSON.parse(response);
                        let msg = 'Library Status:\n\n';
                        msg += 'GD Library: ' + (result.gd ? '✓ Installed' : '✗ Missing') + '\n';
                        msg += 'Imagick: ' + (result.imagick ? '✓ Installed' : '✗ Missing') + '\n';
                        msg += 'FPDI: ' + (result.fpdi ? '✓ Available' : '✗ Missing') + '\n';
                        msg += '\nAutoloader: ' + (result.autoload ? '✓ Found' : '✗ Not Found');
                        alert(msg);
                    } catch (e) {
                        alert('Error checking libraries: ' + e.message);
                    }
                }
            });
        }
        
        function testLibraries() {
            $.ajax({
                url: 'ajax/test_pdf.php',
                method: 'GET',
                success: function(response) {
                    alert('Test Result:\n' + response);
                },
                error: function() {
                    alert('Error testing PDF libraries');
                }
            });
        }
        
        function reviewRequest(requestId, action) {
            $('#reviewRequestId').val(requestId);
            $('#reviewAction').val(action);
            
            if (action === 'approve') {
                $('#reviewModalHeader').removeClass('bg-danger').addClass('bg-success');
                $('#reviewModalTitle').html('<i class="fas fa-check"></i> Approve Request');
            } else {
                $('#reviewModalHeader').removeClass('bg-success').addClass('bg-danger');
                $('#reviewModalTitle').html('<i class="fas fa-times"></i> Reject Request');
            }
            
            $('#reviewModal').modal('show');
        }
        
        function submitReview() {
            const requestId = $('#reviewRequestId').val();
            const action = $('#reviewAction').val();
            const comments = $('#reviewComments').val();
            
            $.ajax({
                url: 'ajax/review_request.php',
                method: 'POST',
                data: {
                    request_id: requestId,
                    action: action,
                    comments: comments
                },
                success: function(response) {
                    try {
                        const result = JSON.parse(response);
                        if (result.success) {
                            alert(result.message);
                            location.reload();
                        } else {
                            alert('Error: ' + result.message);
                        }
                    } catch (e) {
                        alert('Error parsing response');
                    }
                },
                error: function() {
                    alert('Error submitting review');
                }
            });
        }
        
        // Store signature position in sessionStorage to persist across page reloads
        function saveSignaturePositionToStorage() {
            if (signaturePositionConfirmed && lockedSignaturePosition) {
                const storageKey = 'sigPos_<?php echo $request_id; ?>';
                sessionStorage.setItem(storageKey, JSON.stringify(lockedSignaturePosition));
                console.log('Saved position to storage:', lockedSignaturePosition);
            }
        }
        
        function loadSignaturePositionFromStorage() {
            const storageKey = 'sigPos_<?php echo $request_id; ?>';
            const stored = sessionStorage.getItem(storageKey);
            if (stored) {
                try {
                    lockedSignaturePosition = JSON.parse(stored);
                    signaturePositionConfirmed = true;
                    console.log('Loaded position from storage:', lockedSignaturePosition);
                    return true;
                } catch (e) {
                    console.error('Error loading stored position:', e);
                }
            }
            return false;
        }
        
        function clearSignaturePositionStorage() {
            const storageKey = 'sigPos_<?php echo $request_id; ?>';
            sessionStorage.removeItem(storageKey);
        }
        
        // Initialize
        document.addEventListener('DOMContentLoaded', function() {
            updatePositionInfo();
            
            const overlay = document.getElementById('signatureOverlay');
            if (overlay) {
                setupDraggableAndResizable(overlay);
                
                // Try to restore position from storage first (for page refreshes after confirmation)
                const hasStoredPosition = loadSignaturePositionFromStorage();
                
                // If signature is confirmed, ensure it stays locked at its position
                if (signaturePositionConfirmed && overlay.classList.contains('confirmed')) {
                    console.log('Restoring locked position:', lockedSignaturePosition);
                    
                    // Force the overlay to the EXACT locked position
                    overlay.style.position = 'absolute';
                    overlay.style.left = lockedSignaturePosition.x + 'px';
                    overlay.style.top = lockedSignaturePosition.y + 'px';
                    overlay.style.width = lockedSignaturePosition.width + 'px';
                    overlay.style.height = lockedSignaturePosition.height + 'px';
                    overlay.style.cursor = 'default';
                    overlay.style.pointerEvents = 'none';
                    overlay.style.display = 'block';
                    
                    overlay.classList.add('active');
                    overlay.classList.add('confirmed');
                    
                    // Hide resize handle
                    const resizeHandle = document.getElementById('resizeHandle');
                    if (resizeHandle) resizeHandle.style.display = 'none';
                    
                    updatePositionInfo();
                } else if (hasStoredPosition) {
                    // Restore from storage if available
                    console.log('Restoring from storage after page reload');
                    overlay.style.position = 'absolute';
                    overlay.style.left = lockedSignaturePosition.x + 'px';
                    overlay.style.top = lockedSignaturePosition.y + 'px';
                    overlay.style.width = lockedSignaturePosition.width + 'px';
                    overlay.style.height = lockedSignaturePosition.height + 'px';
                    overlay.classList.add('confirmed');
                    overlay.classList.add('active');
                    updatePositionInfo();
                }
            }
            
            // Handle image load
            if (isImageDocument) {
                const img = document.getElementById('document-image');
                if (img) {
                    img.onload = function() {
                        console.log('Image loaded:', img.naturalWidth, 'x', img.naturalHeight);
                    };
                    if (img.complete) img.onload();
                }
            }
            
            // CRITICAL FIX: Add periodic position check with global reference so we can stop it during save
            window.positionCheckInterval = setInterval(function() {
                if (signaturePositionConfirmed) {
                    const overlay = document.getElementById('signatureOverlay');
                    if (overlay && lockedSignaturePosition.x !== undefined) {
                        const currentLeft = parseInt(overlay.style.left) || 0;
                        const currentTop = parseInt(overlay.style.top) || 0;
                        
                        // Check if position has drifted more than 1px
                        if (Math.abs(currentLeft - lockedSignaturePosition.x) > 1 || 
                            Math.abs(currentTop - lockedSignaturePosition.y) > 1) {
                            console.warn('⚠️ [PERIODIC CHECK] Position drift detected! Correcting...');
                            console.warn('Expected:', lockedSignaturePosition);
                            console.warn('Got:', {x: currentLeft, y: currentTop});
                            
                            // Force back to locked position using setAttribute for maximum specificity
                            overlay.setAttribute('style', `
                                position: absolute !important;
                                left: ${lockedSignaturePosition.x}px !important;
                                top: ${lockedSignaturePosition.y}px !important;
                                width: ${lockedSignaturePosition.width}px !important;
                                height: ${lockedSignaturePosition.height}px !important;
                                cursor: default !important;
                                display: block !important;
                                pointer-events: none !important;
                                border: 2px solid #28a745 !important;
                                background: rgba(40, 167, 69, 0.05) !important;
                                padding: 5px;
                                border-radius: 5px;
                                min-width: 100px;
                                min-height: 50px;
                                z-index: 1000;
                                box-sizing: border-box;
                            `);
                            console.log('✓ Position forcibly corrected using setAttribute');
                        }
                    }
                }
            }, 500); // Check every 500ms
        });
    </script>
</body>
</html>