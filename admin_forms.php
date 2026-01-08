<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();
requireAdmin();

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();

// Handle form upload
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['upload_template'])) {
    $template_name = sanitize($_POST['template_name']);
    $description = sanitize($_POST['description']);
    $errors = [];
    
    if (isset($_FILES['template_file']) && $_FILES['template_file']['error'] == 0) {
        $allowed_types = [
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/pdf'
        ];
        
        $file_type = $_FILES['template_file']['type'];
        $file_size = $_FILES['template_file']['size'];
        $file_name = $_FILES['template_file']['name'];
        
        if (!in_array($file_type, $allowed_types)) {
            $errors[] = "Invalid file type. Only Word, Excel, and PDF files are allowed.";
        } elseif ($file_size > 20 * 1024 * 1024) {
            $errors[] = "File size too large. Maximum 20MB allowed.";
        } else {
            $upload_dir = 'uploads/templates/';
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            // Determine template type
            $extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            if (in_array($extension, ['doc', 'docx'])) {
                $template_type = 'word';
            } elseif (in_array($extension, ['xls', 'xlsx'])) {
                $template_type = 'excel';
            } elseif ($extension == 'pdf') {
                $template_type = 'pdf';
            } else {
                $template_type = 'other';
            }
            
            $new_filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file_name);
            $upload_path = $upload_dir . $new_filename;
            
            if (move_uploaded_file($_FILES['template_file']['tmp_name'], $upload_path)) {
                try {
                    $stmt = $conn->prepare("INSERT INTO document_templates 
                        (template_name, template_type, description, file_name, file_path, file_size, uploaded_by) 
                        VALUES (:name, :type, :desc, :filename, :filepath, :filesize, :uploaded_by)");
                    
                    $stmt->execute([
                        ':name' => $template_name,
                        ':type' => $template_type,
                        ':desc' => $description,
                        ':filename' => $new_filename,
                        ':filepath' => $upload_path,
                        ':filesize' => $file_size,
                        ':uploaded_by' => $user['id']
                    ]);
                    
                    setFlashMessage('success', 'Template uploaded successfully!');
                    header('Location: admin_forms.php');
                    exit();
                } catch (PDOException $e) {
                    $errors[] = "Database error: " . $e->getMessage();
                }
            } else {
                $errors[] = "Failed to upload file.";
            }
        }
    } else {
        $errors[] = "Please select a file to upload.";
    }
}

// Handle delete
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $template_id = (int)$_GET['delete'];
    
    $stmt = $conn->prepare("SELECT file_path FROM document_templates WHERE id = :id");
    $stmt->execute([':id' => $template_id]);
    $template = $stmt->fetch();
    
    if ($template) {
        if (file_exists($template['file_path'])) {
            unlink($template['file_path']);
        }
        
        $deleteStmt = $conn->prepare("DELETE FROM document_templates WHERE id = :id");
        $deleteStmt->execute([':id' => $template_id]);
        
        setFlashMessage('success', 'Template deleted successfully!');
        header('Location: admin_forms.php');
        exit();
    }
}

// Get all templates
$stmt = $conn->query("SELECT dt.*, au.full_name as uploader_name 
                      FROM document_templates dt 
                      LEFT JOIN admin_users au ON dt.uploaded_by = au.id 
                      WHERE dt.is_active = 1 
                      ORDER BY dt.created_at DESC");
$templates = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forms & Templates</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .template-card {
            border-left: 4px solid #667eea;
            transition: all 0.3s;
        }
        .template-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        .file-icon {
            font-size: 3rem;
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
                    <h1 class="h2"><i class="fas fa-file-invoice"></i> Forms & Templates</h1>
                    <button class="btn btn-primary" data-toggle="modal" data-target="#uploadModal">
                        <i class="fas fa-upload"></i> Upload Template
                    </button>
                </div>

                <?php if (isset($errors) && !empty($errors)): ?>
                <div class="alert alert-danger">
                    <h5>Errors:</h5>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                        <li><?php echo $error; ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if (isset($_SESSION['flash_message'])): ?>
                <div class="alert alert-<?php echo $_SESSION['flash_type']; ?> alert-dismissible fade show">
                    <?php 
                    echo $_SESSION['flash_message']; 
                    unset($_SESSION['flash_message']);
                    unset($_SESSION['flash_type']);
                    ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <div class="alert alert-info">
                    <i class="fas fa-info-circle"></i> <strong>Note:</strong> Upload form templates that can be downloaded and edited by authorized users. Supported formats: Word (.doc, .docx), Excel (.xls, .xlsx), PDF (.pdf)
                </div>

                <!-- Templates Grid -->
                <div class="row">
                    <?php if (count($templates) > 0): ?>
                        <?php foreach ($templates as $template): ?>
                        <div class="col-md-6 col-lg-4 mb-4">
                            <div class="card template-card h-100">
                                <div class="card-body">
                                    <div class="text-center mb-3">
                                        <?php
                                        $icon_class = '';
                                        $icon_color = '';
                                        switch ($template['template_type']) {
                                            case 'word':
                                                $icon_class = 'fa-file-word';
                                                $icon_color = 'text-primary';
                                                break;
                                            case 'excel':
                                                $icon_class = 'fa-file-excel';
                                                $icon_color = 'text-success';
                                                break;
                                            case 'pdf':
                                                $icon_class = 'fa-file-pdf';
                                                $icon_color = 'text-danger';
                                                break;
                                            default:
                                                $icon_class = 'fa-file';
                                                $icon_color = 'text-secondary';
                                        }
                                        ?>
                                        <i class="fas <?php echo $icon_class; ?> file-icon <?php echo $icon_color; ?>"></i>
                                    </div>
                                    
                                    <h5 class="card-title"><?php echo htmlspecialchars($template['template_name']); ?></h5>
                                    
                                    <p class="card-text text-muted small">
                                        <?php echo htmlspecialchars($template['description'] ?? 'No description'); ?>
                                    </p>
                                    
                                    <div class="mb-2">
                                        <span class="badge badge-info">
                                            <?php echo ucfirst($template['template_type']); ?>
                                        </span>
                                        <span class="badge badge-secondary">
                                            <?php echo number_format($template['file_size'] / 1024, 2); ?> KB
                                        </span>
                                    </div>
                                    
                                    <p class="small text-muted mb-3">
                                        <i class="fas fa-user"></i> <?php echo htmlspecialchars($template['uploader_name'] ?? 'Unknown'); ?><br>
                                        <i class="fas fa-clock"></i> <?php echo date('M d, Y', strtotime($template['created_at'])); ?>
                                    </p>
                                    
                                    <div class="btn-group btn-group-sm d-flex" role="group">
                                        <button onclick="viewTemplate('<?php echo $template['file_path']; ?>', '<?php echo $template['template_type']; ?>')" class="btn btn-info flex-fill">
                                            <i class="fas fa-eye"></i> View
                                        </button>
                                        <a href="<?php echo $template['file_path']; ?>" class="btn btn-primary flex-fill" download>
                                            <i class="fas fa-download"></i> Download
                                        </a>
                                        <a href="?delete=<?php echo $template['id']; ?>" class="btn btn-danger flex-fill" 
                                           onclick="return confirm('Are you sure you want to delete this template?')">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-12">
                            <div class="text-center py-5">
                                <i class="fas fa-folder-open fa-4x text-muted mb-3"></i>
                                <h4>No Templates Available</h4>
                                <p class="text-muted">Upload your first template to get started.</p>
                                <button class="btn btn-primary" data-toggle="modal" data-target="#uploadModal">
                                    <i class="fas fa-upload"></i> Upload Template
                                </button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <!-- Upload Modal -->
    <div class="modal fade" id="uploadModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title">Upload Template</h5>
                        <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label>Template Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="template_name" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Description</label>
                            <textarea class="form-control" name="description" rows="3"></textarea>
                        </div>
                        
                        <div class="form-group">
                            <label>Template File <span class="text-danger">*</span></label>
                            <input type="file" class="form-control-file" name="template_file" 
                                   accept=".doc,.docx,.xls,.xlsx,.pdf" required>
                            <small class="text-muted">Supported: Word, Excel, PDF (Max 20MB)</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" name="upload_template" class="btn btn-primary">
                            <i class="fas fa-upload"></i> Upload
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Template Viewer Modal -->
    <div class="modal fade" id="templateViewerModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-xl" role="document">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="fas fa-file"></i> Template Viewer</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body" style="min-height: 600px;">
                    <iframe id="templateFrame" style="width: 100%; height: 700px; border: 1px solid #ddd;" src=""></iframe>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function viewTemplate(filePath, fileType) {
            let viewUrl = '';
            const extension = filePath.split('.').pop().toLowerCase();
            
            if (extension === 'pdf') {
                viewUrl = filePath + '#toolbar=0&navpanes=0&scrollbar=1';
            } else if (['doc', 'docx', 'xls', 'xlsx'].includes(extension)) {
                // Use Office Web Apps viewer
                const fullUrl = window.location.protocol + '//' + window.location.host + '/' + filePath;
                viewUrl = 'https://view.officeapps.live.com/op/embed.aspx?src=' + encodeURIComponent(fullUrl);
            } else {
                alert('This file type cannot be previewed. Please download it instead.');
                return;
            }
            
            $('#templateFrame').attr('src', viewUrl);
            $('#templateViewerModal').modal('show');
        }
    </script>
</body>
</html>
