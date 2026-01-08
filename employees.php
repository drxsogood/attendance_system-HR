<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$perPage = 15;
$offset = ($page - 1) * $perPage;

// Search functionality
$search = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$searchCondition = '';
if (!empty($search)) {
    $searchCondition = "WHERE (name LIKE :search OR email LIKE :search OR employee_id LIKE :search OR phone LIKE :search)";
}

// Get total count
$countQuery = "SELECT COUNT(*) as total FROM employees " . $searchCondition;
$countStmt = $conn->prepare($countQuery);
if (!empty($search)) {
    $countStmt->bindValue(':search', "%$search%");
}
$countStmt->execute();
$totalRecords = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
$totalPages = ceil($totalRecords / $perPage);

// Get employees
$query = "SELECT * FROM employees " . $searchCondition . " ORDER BY created_at DESC LIMIT :offset, :perpage";
$stmt = $conn->prepare($query);
if (!empty($search)) {
    $stmt->bindValue(':search', "%$search%");
}
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->bindValue(':perpage', $perPage, PDO::PARAM_INT);
$stmt->execute();
$employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Management</title>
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
                    <h1 class="h2"><i class="fas fa-users"></i> Employee Management</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <a href="add_employee.php" class="btn btn-primary">
                            <i class="fas fa-user-plus"></i> Add Employee
                        </a>
                    </div>
                </div>

                <?php
                $flash = getFlashMessage();
                if ($flash):
                ?>
                <div class="alert alert-<?php echo $flash['type']; ?> alert-dismissible fade show" role="alert">
                    <?php echo $flash['message']; ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php endif; ?>

                <!-- Search Bar -->
                <div class="row mb-3">
                    <div class="col-md-6">
                        <form method="GET" action="">
                            <div class="input-group">
                                <input type="text" name="search" class="form-control" 
                                       placeholder="Search by name, email, ID, or phone..." 
                                       value="<?php echo htmlspecialchars($search); ?>">
                                <div class="input-group-append">
                                    <button class="btn btn-primary" type="submit">
                                        <i class="fas fa-search"></i> Search
                                    </button>
                                    <?php if (!empty($search)): ?>
                                    <a href="employees.php" class="btn btn-secondary">
                                        <i class="fas fa-times"></i> Clear
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>
                    <div class="col-md-6 text-right">
                        <span class="text-muted">Total: <?php echo $totalRecords; ?> employees</span>
                    </div>
                </div>

                <!-- Employees Table -->
                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Photo</th>
                                        <th>Employee ID</th>
                                        <th>Name</th>
                                        <th>Email</th>
                                        <th>Phone</th>
                                        <th>Department</th>
                                        <th>Biometric</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($employees) > 0): ?>
                                        <?php foreach ($employees as $emp): ?>
                                        <tr>
                                            <td>
                                                <?php if ($emp['profile_photo']): ?>
                                                    <img src="uploads/profiles/<?php echo $emp['profile_photo']; ?>" 
                                                         class="rounded-circle" 
                                                         width="40" height="40" 
                                                         alt="<?php echo $emp['name']; ?>">
                                                <?php else: ?>
                                                    <div class="avatar-placeholder">
                                                        <?php echo strtoupper(substr($emp['name'], 0, 1)); ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td><strong><?php echo $emp['employee_id']; ?></strong></td>
                                            <td><?php echo $emp['name']; ?></td>
                                            <td><?php echo $emp['email']; ?></td>
                                            <td><?php echo $emp['phone']; ?></td>
                                            <td><?php echo $emp['department'] ?? 'N/A'; ?></td>
                                            <td><?php echo getEnrollmentBadge($emp['biometric_enrolled']); ?></td>
                                            <td><?php echo getStatusBadge($emp['status']); ?></td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <a href="view_employee.php?id=<?php echo $emp['id']; ?>" 
                                                       class="btn btn-info" title="View">
                                                        <i class="fas fa-eye"></i>
                                                    </a>
                                                    <a href="edit_employee.php?id=<?php echo $emp['id']; ?>" 
                                                       class="btn btn-warning" title="Edit">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <?php if ($emp['biometric_enrolled'] == 0): ?>
                                                    <a href="enroll_biometric.php?id=<?php echo $emp['id']; ?>" 
                                                       class="btn btn-success" title="Enroll Biometric">
                                                        <i class="fas fa-fingerprint"></i>
                                                    </a>
                                                    <?php endif; ?>
                                                    <button onclick="deleteEmployee(<?php echo $emp['id']; ?>)" 
                                                            class="btn btn-danger" title="Delete">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="9" class="text-center">
                                                <p class="text-muted my-4">
                                                    <i class="fas fa-users fa-3x mb-3"></i><br>
                                                    No employees found. <a href="add_employee.php">Add your first employee</a>
                                                </p>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <?php if ($totalPages > 1): ?>
                        <div class="mt-3">
                            <?php echo getPagination($page, $totalPages, 'employees.php'); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.5.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    function deleteEmployee(id) {
        if (confirm('Are you sure you want to delete this employee? This action cannot be undone.')) {
            window.location.href = 'actions/delete_employee.php?id=' + id;
        }
    }
    </script>
</body>
</html>
