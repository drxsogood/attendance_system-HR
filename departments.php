<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireAdmin();
requireSuperAdmin(); // Only super admin can manage departments

$db = new Database();
$conn = $db->connect();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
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
        
        // Redirect with cache-busting parameter
        header('Location: departments.php?refresh=' . time());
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
        
        // Redirect with cache-busting parameter
        header('Location: departments.php?refresh=' . time());
        exit();
    }
}

// Clear stat cache to ensure fresh data
clearstatcache();

// Get all departments with employee count
try {
    $query = "SELECT d.*, 
              COUNT(DISTINCT e.id) as employee_count,
              COUNT(DISTINCT a.id) as admin_count
              FROM departments d
              LEFT JOIN employees e ON d.id = e.department_id AND e.status = 'active'
              LEFT JOIN admin_users a ON d.id = a.department_id AND a.status = 1
              GROUP BY d.id
              ORDER BY d.department_name";
    $stmt = $conn->query($query);
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $departments = [];
    setFlashMessage('danger', 'Error loading departments: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Department Management</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include 'includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-10 ml-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="fas fa-building"></i> Department Management</h1>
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

                <!-- Department Cards -->
                <div class="row" id="departmentsList">
                    <?php if (!empty($departments)): ?>
                        <?php foreach ($departments as $dept): ?>
                        <div class="col-md-4 mb-4 department-card" data-department-id="<?php echo $dept['id']; ?>">
                            <div class="card h-100 shadow-sm">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0">
                                        <i class="fas fa-building"></i> <?php echo htmlspecialchars($dept['department_name']); ?>
                                    </h5>
                                </div>
                                <div class="card-body">
                                    <p class="mb-2">
                                        <strong>Code:</strong> 
                                        <span class="badge badge-secondary"><?php echo htmlspecialchars($dept['department_code']); ?></span>
                                    </p>
                                    <p class="mb-2">
                                        <strong>Type:</strong> 
                                        <span class="badge badge-info"><?php echo htmlspecialchars($dept['department_type']); ?></span>
                                    </p>
                                    <p class="mb-2">
                                        <strong>Status:</strong> 
                                        <?php if ($dept['status'] === 'active'): ?>
                                            <span class="badge badge-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge badge-danger">Inactive</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="mb-3">
                                        <small class="text-muted"><?php echo htmlspecialchars($dept['description']); ?></small>
                                    </p>
                                    
                                    <div class="row text-center">
                                        <div class="col-6">
                                            <div class="border rounded p-2">
                                                <h4 class="mb-0 text-primary"><?php echo $dept['admin_count']; ?></h4>
                                                <small class="text-muted">Admin(s)</small>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <div class="border rounded p-2">
                                                <h4 class="mb-0 text-success"><?php echo $dept['employee_count']; ?></h4>
                                                <small class="text-muted">Employee(s)</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-footer bg-light">
                                    <div class="btn-group btn-group-sm" role="group">
                                        <button class="btn btn-warning" onclick="editDepartment(<?php echo htmlspecialchars(json_encode($dept)); ?>)">
                                            <i class="fas fa-edit"></i> Edit
                                        </button>
                                        <a href="employees.php?department=<?php echo $dept['id']; ?>" class="btn btn-info">
                                            <i class="fas fa-users"></i> Employees
                                        </a>
                                        <?php if ($dept['employee_count'] == 0 && $dept['admin_count'] == 0): ?>
                                        <button class="btn btn-danger" onclick="deleteDepartment(<?php echo $dept['id']; ?>, '<?php echo htmlspecialchars($dept['department_name']); ?>')">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                        <?php else: ?>
                                        <button class="btn btn-danger" disabled title="Cannot delete - has employees or admins assigned">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                    <div class="col-12">
                        <div class="alert alert-info text-center">
                            <i class="fas fa-info-circle fa-3x mb-3"></i>
                            <h5>No Departments Found</h5>
                            <p>Click "Add Department" to create your first department</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <!-- Add Department Modal -->
    <div class="modal fade" id="addDepartmentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Add New Department</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="POST" id="addDepartmentForm">
                    <input type="hidden" name="action" value="add_department">
                    <div class="modal-body">
                        <div class="form-group">
                            <label>Department Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_name" required
                                   placeholder="e.g., Information Technology">
                        </div>
                        
                        <div class="form-group">
                            <label>Department Code <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_code" 
                                   placeholder="e.g., IT, HR, FIN" required maxlength="20">
                            <small class="text-muted">Unique code for the department (will be converted to uppercase)</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Department Type <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="department_type" required
                                   placeholder="e.g., Technical, Administrative, Operations">
                            <small class="text-muted">Enter the type/category of this department</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Description</label>
                            <textarea class="form-control" name="description" rows="3"
                                      placeholder="Brief description of the department"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Add Department</button>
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
                <form method="POST" id="editDepartmentForm">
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
        
        function deleteDepartment(id, name) {
            if (confirm('Are you sure you want to delete the department "' + name + '"?\n\nThis action cannot be undone.')) {
                // Show loading indicator
                const card = $(`.department-card[data-department-id="${id}"]`);
                card.find('.card-body').html('<div class="text-center"><i class="fas fa-spinner fa-spin fa-3x"></i><p class="mt-3">Deleting...</p></div>');
                
                // Use AJAX to delete department
                $.ajax({
                    url: 'actions/delete_department.php?id=' + id,
                    method: 'GET',
                    cache: false,
                    success: function(response) {
                        console.log('Delete successful');
                        // Remove the card with animation
                        card.fadeOut(400, function() {
                            $(this).remove();
                            
                            // Check if no more departments
                            if ($('.department-card').length === 0) {
                                $('#departmentsList').html(
                                    '<div class="col-12">' +
                                    '<div class="alert alert-info text-center">' +
                                    '<i class="fas fa-info-circle fa-3x mb-3"></i>' +
                                    '<h5>No Departments Found</h5>' +
                                    '<p>Click "Add Department" to create your first department</p>' +
                                    '</div>' +
                                    '</div>'
                                );
                            }
                        });
                    },
                    error: function(xhr, status, error) {
                        console.error('Delete error:', error);
                        alert('Error deleting department. Please try again.');
                        // Reload to show correct state
                        window.location.href = 'departments.php?refresh=' + new Date().getTime();
                    }
                });
            }
        }
        
        // Prevent caching issues
        $(document).ready(function() {
            // Disable browser cache for this page
            window.history.replaceState(null, null, window.location.pathname);
            
            // Force reload on back button
            if (window.performance && window.performance.navigation.type === window.performance.navigation.TYPE_BACK_FORWARD) {
                window.location.reload(true);
            }
            
            // Prevent form resubmission on page reload
            if (window.history.replaceState) {
                window.history.replaceState(null, null, window.location.href);
            }
        });
    </script>
</body>
</html>
