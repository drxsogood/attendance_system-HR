<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireAdmin();

$db = new Database();
$conn = $db->connect();

$flash = getFlashMessage();

// Handle role deletion
if (isset($_GET['delete']) && $_GET['delete'] > 0) {
    $roleId = intval($_GET['delete']);
    
    // Check if role is in use
    $checkStmt = $conn->prepare("SELECT COUNT(*) as count FROM employees WHERE role_id = :role_id");
    $checkStmt->execute([':role_id' => $roleId]);
    $result = $checkStmt->fetch(PDO::FETCH_ASSOC);
    
    if ($result['count'] > 0) {
        setFlashMessage('danger', 'Cannot delete role. It is assigned to ' . $result['count'] . ' employee(s).');
    } else {
        try {
            $deleteStmt = $conn->prepare("DELETE FROM roles WHERE id = :id");
            $deleteStmt->execute([':id' => $roleId]);
            setFlashMessage('success', 'Role deleted successfully!');
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error deleting role: ' . $e->getMessage());
        }
    }
    
    header('Location: roles.php');
    exit();
}

// Handle role status toggle
if (isset($_GET['toggle']) && $_GET['toggle'] > 0) {
    $roleId = intval($_GET['toggle']);
    
    try {
        $stmt = $conn->prepare("UPDATE roles SET status = IF(status = 'active', 'inactive', 'active') WHERE id = :id");
        $stmt->execute([':id' => $roleId]);
        setFlashMessage('success', 'Role status updated successfully!');
    } catch (PDOException $e) {
        setFlashMessage('danger', 'Error updating role: ' . $e->getMessage());
    }
    
    header('Location: roles.php');
    exit();
}

// Fetch all roles
$rolesStmt = $conn->query("SELECT r.*, 
    (SELECT COUNT(*) FROM employees WHERE role_id = r.id) as employee_count 
    FROM roles r 
    ORDER BY r.role_name");
$roles = $rolesStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Roles Management</title>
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
                    <h1 class="h2"><i class="fas fa-user-tag"></i> Roles Management</h1>
                    <a href="add_role.php" class="btn btn-primary">
                        <i class="fas fa-plus"></i> Add New Role
                    </a>
                </div>

                <?php if ($flash): ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show" role="alert">
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Role Name</th>
                                        <th>Role Code</th>
                                        <th>Description</th>
                                        <th>Employees</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($roles)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center">
                                            <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                            <p>No roles found. <a href="add_role.php">Add a new role</a></p>
                                        </td>
                                    </tr>
                                    <?php else: ?>
                                        <?php foreach ($roles as $role): ?>
                                        <tr>
                                            <td><?php echo $role['id']; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($role['role_name']); ?></strong>
                                            </td>
                                            <td>
                                                <span class="badge badge-secondary"><?php echo htmlspecialchars($role['role_code']); ?></span>
                                            </td>
                                            <td><?php echo htmlspecialchars($role['description'] ?? 'N/A'); ?></td>
                                            <td>
                                                <span class="badge badge-info"><?php echo $role['employee_count']; ?> employees</span>
                                            </td>
                                            <td>
                                                <?php if ($role['status'] == 'active'): ?>
                                                    <span class="badge badge-success">Active</span>
                                                <?php else: ?>
                                                    <span class="badge badge-secondary">Inactive</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <a href="edit_role.php?id=<?php echo $role['id']; ?>" 
                                                       class="btn btn-info" title="Edit">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="?toggle=<?php echo $role['id']; ?>" 
                                                       class="btn btn-warning" 
                                                       title="<?php echo $role['status'] == 'active' ? 'Deactivate' : 'Activate'; ?>"
                                                       onclick="return confirm('Are you sure you want to <?php echo $role['status'] == 'active' ? 'deactivate' : 'activate'; ?> this role?')">
                                                        <i class="fas fa-<?php echo $role['status'] == 'active' ? 'ban' : 'check'; ?>"></i>
                                                    </a>
                                                    <?php if ($role['employee_count'] == 0): ?>
                                                    <a href="?delete=<?php echo $role['id']; ?>" 
                                                       class="btn btn-danger" 
                                                       title="Delete"
                                                       onclick="return confirm('Are you sure you want to delete this role?')">
                                                        <i class="fas fa-trash"></i>
                                                    </a>
                                                    <?php else: ?>
                                                    <button class="btn btn-danger" disabled title="Cannot delete - role is in use">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="row mt-4">
                    <div class="col-md-12">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h5><i class="fas fa-info-circle"></i> About Roles</h5>
                                <p>Roles define the position or function of employees within your organization. You can assign different roles to employees based on their responsibilities.</p>
                                <ul>
                                    <li>Create roles that match your organization structure</li>
                                    <li>Assign roles to employees when adding or editing them</li>
                                    <li>Use roles for reporting and organization purposes</li>
                                    <li>Roles cannot be deleted if they are assigned to employees</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
