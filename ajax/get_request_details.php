<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

requireLogin();

$db = new Database();
$conn = $db->connect();

if (isset($_POST['request_id'])) {
    $request_id = (int)$_POST['request_id'];
    $user_type = $_POST['user_type'] ?? 'employee';
    
    $stmt = $conn->prepare("SELECT r.*, e.name as employee_name, e.employee_id, e.email, e.phone,
                           d.department_name, ar.full_name as reviewer_name
                           FROM requests r
                           LEFT JOIN employees e ON r.employee_id = e.id
                           LEFT JOIN departments d ON e.department_id = d.id
                           LEFT JOIN admin_users ar ON r.reviewed_by = ar.id
                           WHERE r.id = :id");
    $stmt->execute([':id' => $request_id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($request) {
        ?>
        <div class="request-details">
            <div class="row mb-3">
                <div class="col-md-6">
                    <h6 class="text-primary">Request Information</h6>
                    <table class="table table-sm table-borderless">
                        <tr>
                            <td class="font-weight-bold">Request Number:</td>
                            <td><?php echo $request['request_number']; ?></td>
                        </tr>
                        <tr>
                            <td class="font-weight-bold">Type:</td>
                            <td>
                                <span class="badge badge-info">
                                    <?php echo ucwords(str_replace('_', ' ', $request['request_type'])); ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td class="font-weight-bold">Status:</td>
                            <td>
                                <?php
                                $badge_class = '';
                                switch ($request['status']) {
                                    case 'pending': $badge_class = 'badge-warning'; break;
                                    case 'approved': $badge_class = 'badge-success'; break;
                                    case 'rejected': $badge_class = 'badge-danger'; break;
                                }
                                ?>
                                <span class="badge <?php echo $badge_class; ?>">
                                    <?php echo ucfirst($request['status']); ?>
                                </span>
                            </td>
                        </tr>
                    </table>
                </div>
                
                <div class="col-md-6">
                    <h6 class="text-primary">Employee Information</h6>
                    <table class="table table-sm table-borderless">
                        <tr>
                            <td class="font-weight-bold">Name:</td>
                            <td><?php echo htmlspecialchars($request['employee_name']); ?></td>
                        </tr>
                        <tr>
                            <td class="font-weight-bold">Employee ID:</td>
                            <td><?php echo $request['employee_id']; ?></td>
                        </tr>
                        <tr>
                            <td class="font-weight-bold">Department:</td>
                            <td><?php echo htmlspecialchars($request['department_name'] ?? 'N/A'); ?></td>
                        </tr>
                        <tr>
                            <td class="font-weight-bold">Email:</td>
                            <td><?php echo htmlspecialchars($request['email']); ?></td>
                        </tr>
                    </table>
                </div>
            </div>
            
            <hr>
            
            <h6 class="text-primary">Request Details</h6>
            <div class="mb-3">
                <p><strong>Title:</strong> <?php echo htmlspecialchars($request['title']); ?></p>
                <p><strong>Description:</strong><br><?php echo nl2br(htmlspecialchars($request['description'])); ?></p>
                
                <?php if ($request['start_date']): ?>
                <p><strong>Date Range:</strong> 
                    <?php echo date('F d, Y', strtotime($request['start_date'])); ?>
                    <?php if ($request['end_date']): ?>
                    to <?php echo date('F d, Y', strtotime($request['end_date'])); ?>
                    <?php endif; ?>
                </p>
                <?php endif; ?>
                
                <?php if ($request['destination']): ?>
                <p><strong>Destination:</strong> <?php echo htmlspecialchars($request['destination']); ?></p>
                <?php endif; ?>
                
                <?php if ($request['purpose']): ?>
                <p><strong>Purpose:</strong><br><?php echo nl2br(htmlspecialchars($request['purpose'])); ?></p>
                <?php endif; ?>
                
                <p><strong>Submitted:</strong> <?php echo date('F d, Y h:i A', strtotime($request['submitted_date'])); ?></p>
            </div>
            
            <?php if ($request['supporting_document']): ?>
            <div class="mb-3">
                <h6 class="text-primary">Supporting Document</h6>
                <?php 
                $file_path = 'uploads/requests/' . $request['supporting_document'];
                $file_extension = strtolower(pathinfo($request['supporting_document'], PATHINFO_EXTENSION));
                ?>
                
                <?php if (in_array($file_extension, ['pdf'])): ?>
                    <iframe src="<?php echo $file_path; ?>#toolbar=0&navpanes=0&scrollbar=1" style="width: 100%; height: 500px; border: 1px solid #ddd; margin-bottom: 10px;"></iframe>
                <?php elseif (in_array($file_extension, ['doc', 'docx', 'xls', 'xlsx'])): ?>
                    <?php 
                    $full_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['REQUEST_URI']) . '/../' . $file_path;
                    ?>
                    <iframe src="https://view.officeapps.live.com/op/embed.aspx?src=<?php echo urlencode($full_url); ?>" style="width: 100%; height: 500px; border: 1px solid #ddd; margin-bottom: 10px;"></iframe>
                <?php elseif (in_array($file_extension, ['jpg', 'jpeg', 'png', 'gif'])): ?>
                    <img src="<?php echo $file_path; ?>" alt="Document" style="max-width: 100%; height: auto; border: 1px solid #ddd; margin-bottom: 10px;">
                <?php endif; ?>
                
                <a href="<?php echo $file_path; ?>" class="btn btn-primary btn-sm" download>
                    <i class="fas fa-download"></i> Download Document
                </a>
            </div>
            <?php endif; ?>
            
            <?php if ($request['status'] != 'pending'): ?>
            <hr>
            <h6 class="text-primary">Review Information</h6>
            <div class="mb-3">
                <p><strong>Reviewed By:</strong> <?php echo htmlspecialchars($request['reviewer_name'] ?? 'N/A'); ?></p>
                <p><strong>Reviewed On:</strong> <?php echo $request['reviewed_date'] ? date('F d, Y h:i A', strtotime($request['reviewed_date'])) : 'N/A'; ?></p>
                <?php if ($request['reviewer_comments']): ?>
                <p><strong>Comments:</strong><br><?php echo nl2br(htmlspecialchars($request['reviewer_comments'])); ?></p>
                <?php endif; ?>
                
                <?php if ($request['document_status'] == 'signed'): ?>
                <p><strong>Document Status:</strong> <span class="badge badge-success"><i class="fas fa-check-circle"></i> Signed</span></p>
                <small class="text-muted"><i class="fas fa-info-circle"></i> The signature has been embedded into the document above.</small>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php
    } else {
        echo '<p class="text-danger">Request not found.</p>';
    }
} else {
    echo '<p class="text-danger">Invalid request.</p>';
}
?>
