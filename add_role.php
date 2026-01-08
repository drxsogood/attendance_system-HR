<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireAdmin();

$db = new Database();
$conn = $db->connect();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $role_name = sanitize($_POST['role_name']);
    $role_code = sanitize(strtoupper($_POST['role_code']));
    $description = sanitize($_POST['description']);
    
    // Validation
    if (empty($role_name)) $errors[] = "Role name is required";
    if (empty($role_code)) $errors[] = "Role code is required";
    
    // Check if role code exists
    $checkCode = $conn->prepare("SELECT id FROM roles WHERE role_code = :code");
    $checkCode->execute([':code' => $role_code]);
    if ($checkCode->rowCount() > 0) {
        $errors[] = "Role code already exists";
    }
    
    // Check if role name exists
    $checkName = $conn->prepare("SELECT id FROM roles WHERE role_name = :name");
    $checkName->execute([':name' => $role_name]);
    if ($checkName->rowCount() > 0) {
        $errors[] = "Role name already exists";
    }
    
    if (empty($errors)) {
        try {
            $stmt = $conn->prepare("INSERT INTO roles (role_name, role_code, description, status) 
                                   VALUES (:role_name, :role_code, :description, 'active')");
            
            $stmt->execute([
                ':role_name' => $role_name,
                ':role_code' => $role_code,
                ':description' => $description
            ]);
            
            setFlashMessage('success', 'Role added successfully!');
            header('Location: roles.php');
            exit();
        } catch (PDOException $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Role</title>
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
                    <h1 class="h2"><i class="fas fa-user-tag"></i> Add New Role</h1>
                    <a href="roles.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Roles
                    </a>
                </div>

                <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <h5>Please fix the following errors:</h5>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                        <li><?php echo $error; ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-md-8">
                        <div class="card">
                            <div class="card-header">
                                <h5><i class="fas fa-user-tag"></i> Role Information</h5>
                            </div>
                            <div class="card-body">
                                <form method="POST">
                                    <div class="form-group">
                                        <label for="role_name">Role Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="role_name" name="role_name" 
                                               value="<?php echo $_POST['role_name'] ?? ''; ?>" 
                                               placeholder="e.g., Software Engineer" required>
                                        <small class="form-text text-muted">The display name of the role</small>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="role_code">Role Code <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="role_code" name="role_code" 
                                               value="<?php echo $_POST['role_code'] ?? ''; ?>" 
                                               placeholder="e.g., SWE" required>
                                        <small class="form-text text-muted">A unique code for the role (will be converted to uppercase)</small>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="description">Description</label>
                                        <textarea class="form-control" id="description" name="description" rows="4" 
                                                  placeholder="Describe the role responsibilities..."><?php echo $_POST['description'] ?? ''; ?></textarea>
                                        <small class="form-text text-muted">Optional description of the role</small>
                                    </div>
                                    
                                    <div class="form-group">
                                        <button type="submit" class="btn btn-primary btn-lg">
                                            <i class="fas fa-save"></i> Save Role
                                        </button>
                                        <a href="roles.php" class="btn btn-secondary btn-lg">
                                            <i class="fas fa-times"></i> Cancel
                                        </a>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h5><i class="fas fa-info-circle"></i> Instructions</h5>
                                <ol class="pl-3">
                                    <li>Enter a descriptive role name</li>
                                    <li>Create a unique role code (short identifier)</li>
                                    <li>Add a description of the role (optional)</li>
                                    <li>Click "Save Role" to create</li>
                                </ol>
                                
                                <div class="alert alert-info mt-3">
                                    <strong>Examples:</strong><br>
                                    <ul class="mb-0 pl-3">
                                        <li>Manager - MGR</li>
                                        <li>Team Lead - LEAD</li>
                                        <li>Senior Developer - SRDEV</li>
                                        <li>Junior Developer - JRDEV</li>
                                    </ul>
                                </div>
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
