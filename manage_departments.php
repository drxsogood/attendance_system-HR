<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireAdmin();

$db = new Database();
$conn = $db->connect();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Handle AJAX add department
    if ($action == 'ajax_add_department') {
        $name = sanitize($_POST['department_name']);
        $type = sanitize($_POST['department_type']);
        $code = strtoupper(sanitize($_POST['department_code']));
        $description = sanitize($_POST['description']);
        
        $response = ['success' => false, 'message' => '', 'data' => null];
        
        try {
            // Check if department code already exists
            $checkStmt = $conn->prepare("SELECT id FROM departments WHERE department_code = :code");
            $checkStmt->execute([':code' => $code]);
            
            if ($checkStmt->fetch()) {
                $response['message'] = 'Department code already exists. Please use a different code.';
            } else {
                $stmt = $conn->prepare("INSERT INTO departments (department_name, department_type, department_code, description) 
                                       VALUES (:name, :type, :code, :desc)");
                $stmt->execute([
                    ':name' => $name,
                    ':type' => $type,
                    ':code' => $code,
                    ':desc' => $description
                ]);
                
                $deptId = $conn->lastInsertId();
                
                // Get the newly inserted department with employee count
                $newDeptStmt = $conn->prepare("SELECT d.*, 0 as employee_count FROM departments d WHERE id = :id");
                $newDeptStmt->execute([':id' => $deptId]);
                $newDept = $newDeptStmt->fetch(PDO::FETCH_ASSOC);
                
                $response['success'] = true;
                $response['message'] = 'Department added successfully';
                $response['data'] = $newDept;
            }
        } catch (PDOException $e) {
            $response['message'] = 'Error: ' . $e->getMessage();
        }
        
        header('Content-Type: application/json');
        echo json_encode($response);
        exit();
    }
    
    // Handle regular form submission for add (fallback)
    if ($action == 'add_department') {
        $name = sanitize($_POST['department_name']);
        $type = sanitize($_POST['department_type']);
        $code = strtoupper(sanitize($_POST['department_code']));
        $description = sanitize($_POST['description']);
        
        try {
            $stmt = $conn->prepare("INSERT INTO departments (department_name, department_type, department_code, description) 
                                   VALUES (:name, :type, :code, :desc)");
            $stmt->execute([
                ':name' => $name,
                ':type' => $type,
                ':code' => $code,
                ':desc' => $description
            ]);
            
            setFlashMessage('success', 'Department added successfully');
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error: ' . $e->getMessage());
        }
        
        // Force reload with cache busting
        header('Location: manage_departments.php?_=' . time());
        exit();
    }
    
    if ($action == 'edit_department') {
        $id = (int)$_POST['department_id'];
        $name = sanitize($_POST['department_name']);
        $type = sanitize($_POST['department_type']);
        $description = sanitize($_POST['description']);
        $status = $_POST['status'];
        
        try {
            $stmt = $conn->prepare("UPDATE departments SET 
                                   department_name = :name,
                                   department_type = :type,
                                   description = :desc,
                                   status = :status
                                   WHERE id = :id");
            $stmt->execute([
                ':name' => $name,
                ':type' => $type,
                ':desc' => $description,
                ':status' => $status,
                ':id' => $id
            ]);
            
            setFlashMessage('success', 'Department updated successfully');
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error: ' . $e->getMessage());
        }
        
        header('Location: manage_departments.php?_=' . time());
        exit();
    }
    
    // Handle AJAX delete request
    if ($action == 'delete_department') {
        $id = (int)$_POST['department_id'];
        $response = ['success' => false, 'message' => ''];
        
        try {
            // Check if department has any employees
            $checkStmt = $conn->prepare("SELECT COUNT(*) as employee_count FROM employees WHERE department_id = :id AND status = 'active'");
            $checkStmt->execute([':id' => $id]);
            $result = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result['employee_count'] == 0) {
                $deleteStmt = $conn->prepare("DELETE FROM departments WHERE id = :id");
                $deleteStmt->execute([':id' => $id]);
                
                $response['success'] = true;
                $response['message'] = 'Department deleted successfully';
            } else {
                $response['message'] = 'Cannot delete department. It still has ' . $result['employee_count'] . ' active employee(s).';
            }
        } catch (PDOException $e) {
            $response['message'] = 'Error: ' . $e->getMessage();
        }
        
        header('Content-Type: application/json');
        echo json_encode($response);
        exit();
    }
}

// Get filter parameters
$filterDept = isset($_GET['department']) ? (int)$_GET['department'] : 0;
$filterRole = isset($_GET['role']) ? sanitize($_GET['role']) : '';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build employee query with filters
$employeeWhere = "e.status = 'active'";
$params = [];

if ($filterDept > 0) {
    $employeeWhere .= " AND e.department_id = :dept_id";
    $params[':dept_id'] = $filterDept;
}

if ($filterRole) {
    $employeeWhere .= " AND e.user_role = :role";
    $params[':role'] = $filterRole;
}

if ($searchQuery) {
    $employeeWhere .= " AND (e.name LIKE :search OR e.email LIKE :search OR e.employee_id LIKE :search OR e.position LIKE :search)";
    $params[':search'] = '%' . $searchQuery . '%';
}

// Get all departments with employee count
$query = "SELECT d.*, 
          COUNT(DISTINCT e.id) as employee_count
          FROM departments d
          LEFT JOIN employees e ON d.id = e.department_id AND e.status = 'active'
          GROUP BY d.id
          ORDER BY d.department_name";
$departments = $conn->query($query)->fetchAll(PDO::FETCH_ASSOC);

// Get employees with department info
$employeeQuery = "SELECT e.*, d.department_name, d.department_code,
                  (SELECT COUNT(*) FROM attendance_logs WHERE employee_id = e.employee_id 
                   AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) as attendance_count
                  FROM employees e
                  LEFT JOIN departments d ON e.department_id = d.id
                  WHERE $employeeWhere
                  ORDER BY d.department_name, e.name";

$employeeStmt = $conn->prepare($employeeQuery);
$employeeStmt->execute($params);
$employees = $employeeStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Departments</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .filter-card {
            background: #f8f9fa;
            border-left: 4px solid #007bff;
        }
        .dept-badge {
            font-size: 0.75rem;
            padding: 0.25rem 0.5rem;
        }
        .employee-card {
            transition: all 0.3s;
        }
        .employee-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .role-badge-admin {
            background: #dc3545;
            color: white;
        }
        .role-badge-employee {
            background: #28a745;
            color: white;
        }
        .fade-out {
            opacity: 0;
            transition: opacity 0.3s ease-out;
        }
        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .alert-floating {
            position: fixed;
            top: 80px;
            right: 20px;
            z-index: 1000;
            min-width: 300px;
            animation: slideIn 0.3s ease-out;
        }
        @keyframes slideIn {
            from {
                transform: translateX(100%);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
        #addDepartmentModal .modal-body input,
        #addDepartmentModal .modal-body textarea {
            background-color: #fff !important;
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
                    <h1 class="h2"><i class="fas fa-building"></i> Manage Departments</h1>
                    <button class="btn btn-primary" data-toggle="modal" data-target="#addDepartmentModal">
                        <i class="fas fa-plus"></i> Add Department
                    </button>
                </div>

                <?php
                $flash = getFlashMessage();
                if ($flash):
                ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show">
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- AJAX Response Container -->
                <div id="ajaxResponse" style="display: none;"></div>

                <!-- Department Overview Cards -->
                <div id="departmentsContainer" class="row mb-4">
                    <?php if (empty($departments)): ?>
                    <div class="col-12">
                        <div class="alert alert-info text-center">
                            <i class="fas fa-info-circle"></i> No departments found. Click "Add Department" to create one.
                        </div>
                    </div>
                    <?php else: ?>
                    <?php foreach ($departments as $dept): ?>
                    <div class="col-md-3 mb-3 department-card" data-id="<?php echo $dept['id']; ?>">
                        <div class="card h-100 shadow-sm fade-in">
                            <div class="card-body">
                                <h6 class="card-title">
                                    <i class="fas fa-building text-primary"></i> 
                                    <?php echo htmlspecialchars($dept['department_name']); ?>
                                </h6>
                                <p class="mb-2">
                                    <span class="badge badge-secondary dept-badge"><?php echo $dept['department_code']; ?></span>
                                    <span class="badge badge-info dept-badge"><?php echo $dept['department_type']; ?></span>
                                </p>
                                <h4 class="text-center text-success mb-2"><?php echo $dept['employee_count']; ?></h4>
                                <p class="text-center text-muted small mb-2">Employees</p>
                                <div class="btn-group btn-group-sm w-100">
                                    <button class="btn btn-outline-warning" onclick="editDepartment(<?php echo htmlspecialchars(json_encode($dept)); ?>)">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <a href="?department=<?php echo $dept['id']; ?>" class="btn btn-outline-primary">
                                        <i class="fas fa-users"></i> View
                                    </a>
                                    <?php if ($dept['employee_count'] == 0): ?>
                                    <button class="btn btn-outline-danger delete-dept-btn" 
                                            data-id="<?php echo $dept['id']; ?>" 
                                            data-name="<?php echo htmlspecialchars($dept['department_name'], ENT_QUOTES); ?>">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                    <?php else: ?>
                                    <button class="btn btn-outline-danger" disabled title="Cannot delete - has <?php echo $dept['employee_count']; ?> employee(s)">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Filters and Search -->
                <div class="card filter-card mb-4">
                    <div class="card-body">
                        <form method="GET" class="form-inline">
                            <div class="form-group mr-3">
                                <label class="mr-2"><i class="fas fa-filter"></i> Filter:</label>
                                <select name="department" class="form-control" onchange="this.form.submit()">
                                    <option value="0">All Departments</option>
                                    <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo $dept['id']; ?>" <?php echo $filterDept == $dept['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($dept['department_name']); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group mr-3">
                                <select name="role" class="form-control" onchange="this.form.submit()">
                                    <option value="">All Roles</option>
                                    <option value="admin" <?php echo $filterRole == 'admin' ? 'selected' : ''; ?>>Admin</option>
                                    <option value="employee" <?php echo $filterRole == 'employee' ? 'selected' : ''; ?>>Employee</option>
                                </select>
                            </div>
                            
                            <div class="form-group mr-2 flex-grow-1">
                                <div class="input-group w-100">
                                    <input type="text" name="search" class="form-control" placeholder="Search by name, email, ID, position..." 
                                           value="<?php echo htmlspecialchars($searchQuery); ?>">
                                    <div class="input-group-append">
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-search"></i> Search
                                        </button>
                                    </div>
                                </div>
                            </div>
                            
                            <?php if ($filterDept || $filterRole || $searchQuery): ?>
                            <a href="manage_departments.php" class="btn btn-secondary">
                                <i class="fas fa-undo"></i> Reset
                            </a>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

                <!-- Employee List -->
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-users"></i> Employees 
                            <span class="badge badge-light"><?php echo count($employees); ?></span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if (empty($employees)): ?>
                        <div class="alert alert-info text-center">
                            <i class="fas fa-info-circle"></i> No employees found matching your filters.
                        </div>
                        <?php else: ?>
                        <div class="row">
                            <?php foreach ($employees as $emp): ?>
                            <div class="col-md-4 mb-3">
                                <div class="card employee-card h-100">
                                    <div class="card-body">
                                        <div class="d-flex align-items-center mb-3">
                                            <?php if ($emp['profile_photo']): ?>
                                            <img src="uploads/profiles/<?php echo $emp['profile_photo']; ?>" 
                                                 class="rounded-circle mr-3" width="60" height="60" alt="Profile">
                                            <?php else: ?>
                                            <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center mr-3" 
                                                 style="width: 60px; height: 60px; font-size: 24px;">
                                                <?php echo strtoupper(substr($emp['name'], 0, 1)); ?>
                                            </div>
                                            <?php endif; ?>
                                            <div class="flex-grow-1">
                                                <h6 class="mb-1"><?php echo htmlspecialchars($emp['name']); ?></h6>
                                                <small class="text-muted"><?php echo $emp['employee_id']; ?></small>
                                            </div>
                                        </div>
                                        
                                        <p class="mb-2">
                                            <strong><i class="fas fa-building text-muted"></i> Department:</strong><br>
                                            <span class="badge badge-primary"><?php echo $emp['department_name'] ?? 'N/A'; ?></span>
                                        </p>
                                        
                                        <p class="mb-2">
                                            <strong><i class="fas fa-briefcase text-muted"></i> Position:</strong><br>
                                            <?php echo htmlspecialchars($emp['position'] ?? 'N/A'); ?>
                                        </p>
                                        
                                        <p class="mb-2">
                                            <strong><i class="fas fa-shield-alt text-muted"></i> Role:</strong>
                                            <span class="badge <?php echo $emp['user_role'] == 'admin' ? 'role-badge-admin' : 'role-badge-employee'; ?>">
                                                <?php echo strtoupper($emp['user_role']); ?>
                                            </span>
                                        </p>
                                        
                                        <p class="mb-2">
                                            <strong><i class="fas fa-envelope text-muted"></i> Email:</strong><br>
                                            <small><?php echo htmlspecialchars($emp['email']); ?></small>
                                        </p>
                                        
                                        <p class="mb-2">
                                            <strong><i class="fas fa-phone text-muted"></i> Phone:</strong><br>
                                            <?php echo htmlspecialchars($emp['phone']); ?>
                                        </p>
                                        
                                        <p class="mb-3">
                                            <strong><i class="fas fa-calendar-check text-muted"></i> Attendance (30 days):</strong>
                                            <span class="badge badge-success"><?php echo $emp['attendance_count']; ?> days</span>
                                        </p>
                                        
                                        <div class="btn-group btn-group-sm w-100">
                                            <a href="view_employee.php?id=<?php echo $emp['id']; ?>" class="btn btn-info">
                                                <i class="fas fa-eye"></i> View
                                            </a>
                                            <a href="edit_employee.php?id=<?php echo $emp['id']; ?>" class="btn btn-warning">
                                                <i class="fas fa-edit"></i> Edit
                                            </a>
                                            <button class="btn btn-danger" onclick="deleteEmployee(<?php echo $emp['id']; ?>, '<?php echo htmlspecialchars($emp['name'], ENT_QUOTES); ?>')">
                                                <i class="fas fa-trash"></i> Delete
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Add Department Modal (AJAX Version) -->
    <div class="modal fade" id="addDepartmentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Add New Department</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form id="addDepartmentForm" method="POST">
                    <input type="hidden" name="action" value="ajax_add_department">
                    <div class="modal-body">
                        <div id="addDeptErrors" class="alert alert-danger" style="display: none;"></div>
                        <div class="form-group">
                            <label>Department Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_name" id="dept_name" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Department Code <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_code" id="dept_code"
                                   placeholder="e.g., IT, HR, FIN" required maxlength="20">
                            <small class="text-muted">Unique code for the department</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Department Type <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_type" id="dept_type" required
                                   placeholder="e.g., Technical, Administrative, Operations">
                            <small class="text-muted">Enter the type/category of this department</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Description</label>
                            <textarea class="form-control" name="description" id="dept_desc" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="addDeptSubmitBtn">
                            <span id="addDeptBtnText">Add Department</span>
                            <span id="addDeptSpinner" class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="display: none;"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Department Modal -->
    <div class="modal fade" id="editDepartmentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-warning text-white">
                    <h5 class="modal-title">Edit Department</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="POST">
                    <input type="hidden" name="action" value="edit_department">
                    <input type="hidden" name="department_id" id="edit_dept_id">
                    <div class="modal-body">
                        <div class="form-group">
                            <label>Department Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_name" id="edit_dept_name" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Department Code</label>
                            <input type="text" class="form-control" id="edit_dept_code" readonly>
                            <small class="text-muted">Code cannot be changed</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Department Type <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_type" id="edit_dept_type" required
                                   placeholder="e.g., Technical, Administrative, Operations">
                            <small class="text-muted">Enter the type/category of this department</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Status</label>
                            <select class="form-control" name="status" id="edit_dept_status">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Description</label>
                            <textarea class="form-control" name="description" id="edit_dept_desc" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning">Update Department</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function editDepartment(dept) {
            $('#edit_dept_id').val(dept.id);
            $('#edit_dept_name').val(dept.department_name);
            $('#edit_dept_code').val(dept.department_code);
            $('#edit_dept_type').val(dept.department_type);
            $('#edit_dept_status').val(dept.status);
            $('#edit_dept_desc').val(dept.description);
            $('#editDepartmentModal').modal('show');
        }
        
        // Handle AJAX form submission for adding department
        $(document).ready(function() {
            // Add department form submission
            $('#addDepartmentForm').on('submit', function(e) {
                e.preventDefault();
                
                // Show loading state
                $('#addDeptSubmitBtn').prop('disabled', true);
                $('#addDeptBtnText').text('Adding...');
                $('#addDeptSpinner').show();
                $('#addDeptErrors').hide().empty();
                
                var formData = $(this).serialize();
                
                $.ajax({
                    url: 'manage_departments.php',
                    type: 'POST',
                    data: formData,
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            // Hide modal
                            $('#addDepartmentModal').modal('hide');
                            
                            // Reset form
                            $('#addDepartmentForm')[0].reset();
                            
                            // Add new department card
                            addDepartmentCard(response.data);
                            
                            // Update filter dropdown
                            addDepartmentToFilter(response.data);
                            
                            // Show success message
                            showAlert('success', response.message);
                        } else {
                            // Show error
                            $('#addDeptErrors').html('<i class="fas fa-exclamation-triangle"></i> ' + response.message).show();
                        }
                    },
                    error: function() {
                        $('#addDeptErrors').html('<i class="fas fa-exclamation-triangle"></i> An error occurred. Please try again.').show();
                    },
                    complete: function() {
                        // Reset button state
                        $('#addDeptSubmitBtn').prop('disabled', false);
                        $('#addDeptBtnText').text('Add Department');
                        $('#addDeptSpinner').hide();
                    }
                });
            });
            
            // Reset form when modal is closed
            $('#addDepartmentModal').on('hidden.bs.modal', function() {
                $('#addDepartmentForm')[0].reset();
                $('#addDeptErrors').hide().empty();
            });
            
            // Attach click event to delete buttons
            $(document).on('click', '.delete-dept-btn', function() {
                var deptId = $(this).data('id');
                var deptName = $(this).data('name');
                
                if (confirm('Are you sure you want to delete the department "' + deptName + '"?\n\nThis action cannot be undone.')) {
                    deleteDepartmentAjax(deptId, deptName);
                }
            });
        });
        
        function addDepartmentCard(dept) {
            // Create HTML for new department card
            var cardHtml = 
                '<div class="col-md-3 mb-3 department-card fade-in" data-id="' + dept.id + '">' +
                '<div class="card h-100 shadow-sm">' +
                '<div class="card-body">' +
                '<h6 class="card-title">' +
                '<i class="fas fa-building text-primary"></i> ' + 
                escapeHtml(dept.department_name) +
                '</h6>' +
                '<p class="mb-2">' +
                '<span class="badge badge-secondary dept-badge">' + dept.department_code + '</span>' +
                '<span class="badge badge-info dept-badge">' + dept.department_type + '</span>' +
                '</p>' +
                '<h4 class="text-center text-success mb-2">' + (dept.employee_count || 0) + '</h4>' +
                '<p class="text-center text-muted small mb-2">Employees</p>' +
                '<div class="btn-group btn-group-sm w-100">' +
                '<button class="btn btn-outline-warning" onclick="editDepartment(' + escapeHtml(JSON.stringify(dept)) + ')">' +
                '<i class="fas fa-edit"></i>' +
                '</button>' +
                '<a href="?department=' + dept.id + '" class="btn btn-outline-primary">' +
                '<i class="fas fa-users"></i> View' +
                '</a>' +
                '<button class="btn btn-outline-danger delete-dept-btn" ' +
                'data-id="' + dept.id + '" ' +
                'data-name="' + escapeHtml(dept.department_name) + '">' +
                '<i class="fas fa-trash"></i>' +
                '</button>' +
                '</div>' +
                '</div>' +
                '</div>' +
                '</div>';
            
            // If no departments exist, replace the entire container
            if ($('.department-card').length === 0) {
                $('#departmentsContainer').html(cardHtml);
            } else {
                // Add new card at the beginning
                $('#departmentsContainer').prepend(cardHtml);
                
                // Re-sort departments alphabetically
                sortDepartmentCards();
            }
        }
        
        function sortDepartmentCards() {
            var container = $('#departmentsContainer');
            var cards = container.find('.department-card').get();
            
            cards.sort(function(a, b) {
                var aName = $(a).find('.card-title').text().trim().toLowerCase();
                var bName = $(b).find('.card-title').text().trim().toLowerCase();
                return aName.localeCompare(bName);
            });
            
            $.each(cards, function(index, card) {
                container.append(card);
            });
        }
        
        function addDepartmentToFilter(dept) {
            var optionHtml = '<option value="' + dept.id + '">' + escapeHtml(dept.department_name) + '</option>';
            $('select[name="department"]').append(optionHtml);
        }
        
        function deleteDepartmentAjax(id, name) {
            // Show loading state
            var button = $('.delete-dept-btn[data-id="' + id + '"]');
            var originalHtml = button.html();
            button.html('<i class="fas fa-spinner fa-spin"></i>');
            button.prop('disabled', true);
            
            // Find the department card
            var card = $('.department-card[data-id="' + id + '"]');
            
            $.ajax({
                url: 'manage_departments.php',
                type: 'POST',
                data: {
                    action: 'delete_department',
                    department_id: id
                },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        // Fade out and remove the department card
                        card.addClass('fade-out');
                        setTimeout(function() {
                            card.remove();
                            
                            // Show success message
                            showAlert('success', response.message);
                            
                            // Update department dropdown filter
                            updateDepartmentFilter(id);
                            
                            // Check if no departments left
                            if ($('.department-card').length === 0) {
                                $('#departmentsContainer').html(
                                    '<div class="col-12">' +
                                    '<div class="alert alert-info text-center">' +
                                    '<i class="fas fa-info-circle"></i> No departments found. Click "Add Department" to create one.' +
                                    '</div>' +
                                    '</div>'
                                );
                            }
                        }, 300);
                    } else {
                        // Show error message
                        showAlert('danger', response.message);
                        button.html(originalHtml);
                        button.prop('disabled', false);
                    }
                },
                error: function() {
                    showAlert('danger', 'An error occurred while deleting the department. Please try again.');
                    button.html(originalHtml);
                    button.prop('disabled', false);
                }
            });
        }
        
        function updateDepartmentFilter(deletedId) {
            // Remove the deleted department from the filter dropdown
            $('select[name="department"] option[value="' + deletedId + '"]').remove();
            
            // If the deleted department was selected, reset to "All Departments"
            if ($('select[name="department"]').val() == deletedId) {
                $('select[name="department"]').val(0);
            }
        }
        
        function showAlert(type, message) {
            // Remove any existing floating alerts
            $('.alert-floating').remove();
            
            // Create new alert
            var alertHtml = '<div class="alert alert-' + type + ' alert-dismissible fade show alert-floating">' +
                           message +
                           '<button type="button" class="close" data-dismiss="alert">&times;</button>' +
                           '</div>';
            
            // Add to page
            $('body').append(alertHtml);
            
            // Auto-remove after 5 seconds
            setTimeout(function() {
                $('.alert-floating').fadeOut(300, function() {
                    $(this).remove();
                });
            }, 5000);
        }
        
        function escapeHtml(text) {
            var map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return text.replace(/[&<>"']/g, function(m) { return map[m]; });
        }
        
        function deleteEmployee(id, name) {
            if (confirm('Are you sure you want to delete employee "' + name + '"?\n\nThis will also delete all their attendance records. This action cannot be undone.')) {
                window.location.href = 'actions/delete_employee.php?id=' + id;
            }
        }
    </script>
</body>
</html>