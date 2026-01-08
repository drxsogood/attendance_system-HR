<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();
requireAdmin();

$db = new Database();
$conn = $db->connect();

$user = getCurrentUser();

// Get filter and search parameters
$filter = $_GET['filter'] ?? 'pending';
$search = $_GET['search'] ?? '';
$department_filter = $_GET['department'] ?? '';
$document_type_filter = $_GET['document_type'] ?? '';
$status_filter = $_GET['status'] ?? '';

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$records_per_page = 12;
$offset = ($page - 1) * $records_per_page;

// Build query with filters
$query = "SELECT r.*, e.name as employee_name, e.employee_id, e.department_id, e.email as employee_email,
          d.department_name, ar.full_name as reviewer_name
          FROM requests r
          LEFT JOIN employees e ON r.employee_id = e.id
          LEFT JOIN departments d ON e.department_id = d.id
          LEFT JOIN admin_users ar ON r.reviewed_by = ar.id
          WHERE 1=1";

$params = [];

// Apply status filter from tabs
if ($filter == 'pending') {
    $query .= " AND r.status = 'pending'";
} elseif ($filter == 'approved') {
    $query .= " AND r.status = 'approved'";
} elseif ($filter == 'rejected') {
    $query .= " AND r.status = 'rejected'";
} elseif ($filter == 'needs_signature') {
    $columnCheck = $conn->query("SHOW COLUMNS FROM requests LIKE 'document_status'");
    if ($columnCheck->rowCount() > 0) {
        $query .= " AND r.status = 'approved' AND (r.document_status IS NULL OR r.document_status = 'pending_signature')";
    } else {
        $query .= " AND r.status = 'approved'";
    }
} elseif ($filter == 'signed') {
    $columnCheck = $conn->query("SHOW COLUMNS FROM requests LIKE 'document_status'");
    if ($columnCheck->rowCount() > 0) {
        $query .= " AND r.document_status = 'signed'";
    } else {
        $query .= " AND 1=0";
    }
}

// Apply search filter
if (!empty($search)) {
    $query .= " AND (r.title LIKE :search OR e.name LIKE :search OR e.employee_id LIKE :search OR r.reference_number LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

// Apply department filter
if (!empty($department_filter)) {
    $query .= " AND e.department_id = :department_id";
    $params[':department_id'] = $department_filter;
}

// Apply document type filter
if (!empty($document_type_filter)) {
    $query .= " AND r.request_type = :document_type";
    $params[':document_type'] = $document_type_filter;
}

// Apply additional status filter from dropdown
if (!empty($status_filter)) {
    $query .= " AND r.status = :status";
    $params[':status'] = $status_filter;
}

// Get total count for pagination
$countQuery = "SELECT COUNT(*) as total FROM (" . $query . ") as filtered_results";
$countStmt = $conn->prepare($countQuery);
//$countStmt->execute($params); //TO BE FIXED AND EDIT
//$totalRecords = $countStmt->fetch(PDO::FETCH_ASSOC)['total']; //TO BE FIXED AND EDIT
//$totalPages = ceil($totalRecords / $records_per_page); //TO BE FIXED AND EDIT

// Add ordering and pagination
$query .= " ORDER BY r.submitted_date DESC LIMIT :limit OFFSET :offset";

$stmt = $conn->prepare($query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $records_per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get counts - check if document_status column exists first
$columnCheck = $conn->query("SHOW COLUMNS FROM requests LIKE 'document_status'");
$hasDocumentStatus = $columnCheck->rowCount() > 0;

$pendingCount = $conn->query("SELECT COUNT(*) FROM requests WHERE status = 'pending'")->fetchColumn();
$approvedCount = $conn->query("SELECT COUNT(*) FROM requests WHERE status = 'approved'")->fetchColumn();
$rejectedCount = $conn->query("SELECT COUNT(*) FROM requests WHERE status = 'rejected'")->fetchColumn();

if ($hasDocumentStatus) {
    $needsSignatureCount = $conn->query("SELECT COUNT(*) FROM requests WHERE status = 'approved' AND (document_status IS NULL OR document_status = 'pending_signature')")->fetchColumn();
    $signedCount = $conn->query("SELECT COUNT(*) FROM requests WHERE document_status = 'signed'")->fetchColumn();
} else {
    $needsSignatureCount = 0;
    $signedCount = 0;
}

// Get departments for filter dropdown
$departmentsQuery = "SELECT id, department_name FROM departments ORDER BY department_name";
$departmentsStmt = $conn->query($departmentsQuery);
$departments = $departmentsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get document types for filter dropdown
$documentTypesQuery = "SELECT DISTINCT request_type FROM requests ORDER BY request_type";
$documentTypesStmt = $conn->query($documentTypesQuery);
$documentTypes = $documentTypesStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Document Management - Enhanced</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .doc-card {
            border-left: 4px solid #667eea;
            transition: all 0.3s;
        }
        .doc-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        .filter-tabs .nav-link {
            border-radius: 8px 8px 0 0;
        }
        .filter-tabs .nav-link.active {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        /* Search and Filter Section */
        .search-filter-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        /* Signature Timeline / Progress Bar */
        .signature-timeline {
            margin-top: 15px;
            padding-top: 15px;
            border-top: 1px solid #e9ecef;
        }
        
        .progress-steps {
            display: flex;
            justify-content: space-between;
            position: relative;
            margin: 20px 0;
        }
        
        .progress-steps::before {
            content: '';
            position: absolute;
            top: 20px;
            left: 0;
            right: 0;
            height: 3px;
            background: #e9ecef;
            z-index: 0;
        }
        
        .progress-step {
            flex: 1;
            text-align: center;
            position: relative;
            z-index: 1;
        }
        
        .progress-step-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: #e9ecef;
            color: #6c757d;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            margin-bottom: 8px;
            border: 3px solid #fff;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        .progress-step.completed .progress-step-icon {
            background: #28a745;
            color: white;
        }
        
        .progress-step.active .progress-step-icon {
            background: #ffc107;
            color: white;
            animation: pulse 2s infinite;
        }
        
        .progress-step.pending .progress-step-icon {
            background: #e9ecef;
            color: #adb5bd;
        }
        
        @keyframes pulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.1); }
        }
        
        .progress-step-label {
            font-size: 12px;
            color: #6c757d;
            font-weight: 500;
        }
        
        .progress-step.completed .progress-step-label {
            color: #28a745;
            font-weight: 600;
        }
        
        .progress-step.active .progress-step-label {
            color: #ffc107;
            font-weight: 600;
        }
        
        /* Pagination */
        .pagination {
            margin-top: 20px;
        }
        
        #signature-pad {
            border: 2px solid #ddd;
            border-radius: 5px;
            cursor: crosshair;
        }
        .signature-controls {
            margin-top: 10px;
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
                    <h1 class="h2"><i class="fas fa-folder-open"></i> Document Management</h1>
                </div>

                <?php if (!$hasDocumentStatus): ?>
                <div class="alert alert-warning alert-dismissible fade show">
                    <i class="fas fa-exclamation-triangle"></i> 
                    <strong>Database Update Required!</strong> 
                    The document_status column is missing. Please run the database_updates_v2.sql file to add signature tracking features.
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- Statistics Cards -->
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="card bg-warning text-white">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Pending Review</h6>
                                        <h2><?php echo $pendingCount; ?></h2>
                                    </div>
                                    <i class="fas fa-clock fa-3x opacity-50"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-success text-white">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Approved</h6>
                                        <h2><?php echo $approvedCount; ?></h2>
                                    </div>
                                    <i class="fas fa-check-circle fa-3x opacity-50"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-info text-white">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Needs Signature</h6>
                                        <h2><?php echo $needsSignatureCount; ?></h2>
                                    </div>
                                    <i class="fas fa-pen fa-3x opacity-50"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-primary text-white">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Signed</h6>
                                        <h2><?php echo $signedCount; ?></h2>
                                    </div>
                                    <i class="fas fa-file-signature fa-3x opacity-50"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Search and Filter Section -->
                <div class="search-filter-section">
                    <form method="GET" id="searchFilterForm">
                        <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
                        <div class="row">
                            <div class="col-md-3">
                                <div class="form-group mb-md-0">
                                    <label><i class="fas fa-search"></i> Search</label>
                                    <input type="text" class="form-control" name="search" 
                                           placeholder="Document name, reference, employee..." 
                                           value="<?php echo htmlspecialchars($search); ?>">
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="form-group mb-md-0">
                                    <label><i class="fas fa-building"></i> Department</label>
                                    <select class="form-control" name="department">
                                        <option value="">All Departments</option>
                                        <?php foreach ($departments as $dept): ?>
                                        <option value="<?php echo $dept['id']; ?>" 
                                                <?php echo $department_filter == $dept['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($dept['department_name']); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="form-group mb-md-0">
                                    <label><i class="fas fa-file-alt"></i> Document Type</label>
                                    <select class="form-control" name="document_type">
                                        <option value="">All Types</option>
                                        <?php foreach ($documentTypes as $type): ?>
                                        <option value="<?php echo $type['request_type']; ?>" 
                                                <?php echo $document_type_filter == $type['request_type'] ? 'selected' : ''; ?>>
                                            <?php echo ucwords(str_replace('_', ' ', $type['request_type'])); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="form-group mb-md-0">
                                    <label><i class="fas fa-toggle-on"></i> Status</label>
                                    <select class="form-control" name="status">
                                        <option value="">All Status</option>
                                        <option value="pending" <?php echo $status_filter == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                        <option value="approved" <?php echo $status_filter == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                        <option value="rejected" <?php echo $status_filter == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-1">
                                <label class="d-block">&nbsp;</label>
                                <button type="submit" class="btn btn-primary btn-block">
                                    <i class="fas fa-filter"></i>
                                </button>
                            </div>
                        </div>
                        <?php if (!empty($search) || !empty($department_filter) || !empty($document_type_filter) || !empty($status_filter)): ?>
                        <div class="row mt-2">
                            <div class="col-md-12 text-right">
                                <a href="?filter=<?php echo $filter; ?>" class="btn btn-sm btn-secondary">
                                    <i class="fas fa-times"></i> Clear Filters
                                </a>
                            </div>
                        </div>
                        <?php endif; ?>
                    </form>
                </div>

                <!-- Filter Tabs -->
                <ul class="nav nav-tabs filter-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'pending' ? 'active' : ''; ?>" 
                           href="?filter=pending">
                            Pending (<?php echo $pendingCount; ?>)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'approved' ? 'active' : ''; ?>" 
                           href="?filter=approved">
                            Approved (<?php echo $approvedCount; ?>)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'needs_signature' ? 'active' : ''; ?>" 
                           href="?filter=needs_signature">
                            Needs Signature (<?php echo $needsSignatureCount; ?>)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'signed' ? 'active' : ''; ?>" 
                           href="?filter=signed">
                            Signed (<?php echo $signedCount; ?>)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'rejected' ? 'active' : ''; ?>" 
                           href="?filter=rejected">
                            Rejected (<?php echo $rejectedCount; ?>)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $filter == 'all' ? 'active' : ''; ?>" 
                           href="?filter=all">
                            All
                        </a>
                    </li>
                </ul>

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

                <!-- Documents List -->
                <div class="row">
                    <?php if (count($requests) > 0): ?>
                        <?php foreach ($requests as $request): ?>
                        <div class="col-md-6 col-lg-4 mb-4">
                            <div class="card doc-card h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-start mb-3">
                                        <h5 class="card-title mb-0"><?php echo htmlspecialchars($request['title']); ?></h5>
                                        <?php
                                        $status_class = '';
                                        switch ($request['status']) {
                                            case 'pending':
                                                $status_class = 'badge-warning';
                                                break;
                                            case 'approved':
                                                $status_class = 'badge-success';
                                                break;
                                            case 'rejected':
                                                $status_class = 'badge-danger';
                                                break;
                                        }
                                        ?>
                                        <span class="badge <?php echo $status_class; ?>">
                                            <?php echo ucfirst($request['status']); ?>
                                        </span>
                                    </div>
                                    
                                    <?php if ($hasDocumentStatus && isset($request['document_status']) && $request['document_status']): ?>
                                    <span class="badge badge-info mb-2">
                                        <i class="fas fa-signature"></i> <?php echo ucwords(str_replace('_', ' ', $request['document_status'])); ?>
                                    </span>
                                    <?php endif; ?>
                                    
                                    <?php if (isset($request['reference_number']) && !empty($request['reference_number'])): ?>
                                    <p class="mb-2 small text-muted">
                                        <strong>Ref:</strong> <?php echo htmlspecialchars($request['reference_number']); ?>
                                    </p>
                                    <?php endif; ?>
                                    
                                    <p class="mb-2">
                                        <strong>Employee:</strong> <?php echo htmlspecialchars($request['employee_name']); ?>
                                        <br>
                                        <small class="text-muted"><?php echo htmlspecialchars($request['employee_id']); ?></small>
                                    </p>
                                    
                                    <p class="mb-2">
                                        <strong>Type:</strong> <?php echo ucwords(str_replace('_', ' ', $request['request_type'])); ?>
                                    </p>
                                    
                                    <p class="mb-2">
                                        <strong>Department:</strong> <?php echo htmlspecialchars($request['department_name'] ?? 'N/A'); ?>
                                    </p>
                                    
                                    <?php if ($request['start_date']): ?>
                                    <p class="small mb-2">
                                        <i class="fas fa-calendar"></i> 
                                        <?php echo date('M d, Y', strtotime($request['start_date'])); ?>
                                        <?php if ($request['end_date']): ?>
                                        - <?php echo date('M d, Y', strtotime($request['end_date'])); ?>
                                        <?php endif; ?>
                                    </p>
                                    <?php endif; ?>
                                    
                                    <p class="small text-muted mb-3">
                                        <i class="fas fa-clock"></i> Submitted: <?php echo date('M d, Y h:i A', strtotime($request['submitted_date'])); ?>
                                    </p>
                                    
                                    <!-- Signature Timeline / Progress Bar -->
                                    <?php if ($hasDocumentStatus): ?>
                                    <div class="signature-timeline">
                                        <div class="progress-steps">
                                            <?php
                                            // Determine current step based on status and document_status
                                            $currentStep = 0;
                                            if ($request['status'] == 'pending') {
                                                $currentStep = 1;
                                            } elseif ($request['status'] == 'rejected') {
                                                $currentStep = 0;
                                            } elseif ($request['status'] == 'approved') {
                                                if (empty($request['document_status']) || $request['document_status'] == 'pending_signature') {
                                                    $currentStep = 2;
                                                } elseif ($request['document_status'] == 'signed') {
                                                    $currentStep = 3;
                                                }
                                            }
                                            ?>
                                            
                                            <!-- Step 1: Submitted -->
                                            <div class="progress-step <?php echo $currentStep >= 1 ? 'completed' : 'pending'; ?>">
                                                <div class="progress-step-icon">
                                                    <i class="fas fa-file-upload"></i>
                                                </div>
                                                <div class="progress-step-label">Submitted</div>
                                            </div>
                                            
                                            <!-- Step 2: Under Review -->
                                            <div class="progress-step <?php echo $currentStep > 1 ? 'completed' : ($currentStep == 1 ? 'active' : 'pending'); ?>">
                                                <div class="progress-step-icon">
                                                    <i class="fas fa-search"></i>
                                                </div>
                                                <div class="progress-step-label">Review</div>
                                            </div>
                                            
                                            <!-- Step 3: Awaiting Signature -->
                                            <div class="progress-step <?php echo $currentStep > 2 ? 'completed' : ($currentStep == 2 ? 'active' : 'pending'); ?>">
                                                <div class="progress-step-icon">
                                                    <i class="fas fa-pen"></i>
                                                </div>
                                                <div class="progress-step-label">Signature</div>
                                            </div>
                                            
                                            <!-- Step 4: Completed -->
                                            <div class="progress-step <?php echo $currentStep >= 3 ? 'completed' : 'pending'; ?>">
                                                <div class="progress-step-icon">
                                                    <i class="fas fa-check-circle"></i>
                                                </div>
                                                <div class="progress-step-label">Complete</div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <div class="btn-group-vertical btn-block mt-3">
                                        <a href="view_document.php?id=<?php echo $request['id']; ?>" class="btn btn-sm btn-info mb-1">
                                            <i class="fas fa-edit"></i> Edit Document
                                        </a>
                                        <?php if ($request['status'] == 'pending'): ?>
                                        <button class="btn btn-sm btn-success mb-1" onclick="reviewRequest(<?php echo $request['id']; ?>, 'approve')">
                                            <i class="fas fa-check"></i> Approve
                                        </button>
                                        <button class="btn btn-sm btn-danger mb-1" onclick="reviewRequest(<?php echo $request['id']; ?>, 'reject')">
                                            <i class="fas fa-times"></i> Reject
                                        </button>
                                        <?php endif; ?>
                                        <?php if ($hasDocumentStatus): ?>
                                        <a href="view_document.php?id=<?php echo $request['id']; ?>" class="btn btn-sm btn-warning mb-1">
                                            <i class="fas fa-signature"></i> Add Signature
                                        </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-12">
                            <div class="alert alert-info">
                                <i class="fas fa-info-circle"></i> No documents found for this filter.
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Pagination -->
                <?php if ($totalPages > 1): ?>
                <nav aria-label="Page navigation">
                    <ul class="pagination justify-content-center">
                        <?php if ($page > 1): ?>
                        <li class="page-item">
                            <a class="page-link" href="?filter=<?php echo $filter; ?>&page=<?php echo $page-1; ?>&search=<?php echo urlencode($search); ?>&department=<?php echo $department_filter; ?>&document_type=<?php echo $document_type_filter; ?>&status=<?php echo $status_filter; ?>">
                                <i class="fas fa-chevron-left"></i> Previous
                            </a>
                        </li>
                        <?php endif; ?>
                        
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                            <a class="page-link" href="?filter=<?php echo $filter; ?>&page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>&department=<?php echo $department_filter; ?>&document_type=<?php echo $document_type_filter; ?>&status=<?php echo $status_filter; ?>">
                                <?php echo $i; ?>
                            </a>
                        </li>
                        <?php endfor; ?>
                        
                        <?php if ($page < $totalPages): ?>
                        <li class="page-item">
                            <a class="page-link" href="?filter=<?php echo $filter; ?>&page=<?php echo $page+1; ?>&search=<?php echo urlencode($search); ?>&department=<?php echo $department_filter; ?>&document_type=<?php echo $document_type_filter; ?>&status=<?php echo $status_filter; ?>">
                                Next <i class="fas fa-chevron-right"></i>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </nav>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <!-- Review Modal -->
    <div class="modal fade" id="reviewModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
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
                    <button type="button" class="btn btn-primary" onclick="submitReview()">Submit Review</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function reviewRequest(requestId, action) {
            $('#reviewRequestId').val(requestId);
            $('#reviewAction').val(action);
            
            if (action === 'approve') {
                $('#reviewModalHeader').removeClass('bg-danger').addClass('bg-success text-white');
                $('#reviewModalTitle').html('<i class="fas fa-check"></i> Approve Request');
            } else {
                $('#reviewModalHeader').removeClass('bg-success').addClass('bg-danger text-white');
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
                    const result = JSON.parse(response);
                    if (result.success) {
                        alert(result.message);
                        location.reload();
                    } else {
                        alert('Error: ' + result.message);
                    }
                },
                error: function() {
                    alert('Error submitting review');
                }
            });
        }
    </script>
</body>
</html>