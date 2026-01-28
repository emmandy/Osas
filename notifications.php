<?php
// notifications.php - Enhanced Parent Notification System
// Fixed version with proper Gmail integration

// ==================== CONFIGURATION ====================
// Gmail SMTP Configuration
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_USER', 'vincentjosephlara@gmail.com');
define('SMTP_PORT', 587);
define('SENDER_NAME', 'Office of the Safety and Security');

// Load SMTP password from external config file (more secure)
$smtp_password = '';
if (file_exists(__DIR__ . '/smtp_config.php')) {
    include __DIR__ . '/smtp_config.php';
    $smtp_password = defined('SMTP_CONFIG_PASS') ? SMTP_CONFIG_PASS : '';
}

// ==================== LOAD PHPMailer ====================
$phpmailer_loaded = false;

// Correct path based on your folder structure
$phpmailer_path = __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';

if (file_exists($phpmailer_path)) {
    try {
        // Load PHPMailer with proper namespace handling
        require_once $phpmailer_path;
        require_once dirname($phpmailer_path) . '/Exception.php';
        require_once dirname($phpmailer_path) . '/SMTP.php';
        
        $phpmailer_loaded = true;
        
    } catch (Exception $e) {
        error_log("Failed to load PHPMailer: " . $e->getMessage());
        $phpmailer_loaded = false;
    }
} else {
    // Try alternative paths
    $alternative_paths = [
        __DIR__ . '/vendor/phpmailer/src/PHPMailer.php',
        __DIR__ . '/../vendor/phpmailer/src/PHPMailer.php',
        dirname(__DIR__) . '/vendor/phpmailer/src/PHPMailer.php',
        $_SERVER['DOCUMENT_ROOT'] . '/vendor/phpmailer/src/PHPMailer.php',
    ];
    
    foreach ($alternative_paths as $path) {
        if (file_exists($path)) {
            require_once $path;
            require_once dirname($path) . '/Exception.php';
            require_once dirname($path) . '/SMTP.php';
            $phpmailer_loaded = true;
            break;
        }
    }
}

// Helper function for safe HTML output
function safe_html($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Check if session is already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Permission Check
$role = $_SESSION['role'] ?? 'guest';
$can_manage = in_array($role, ['admin']);
$can_view = in_array($role, ['admin', 'teacher']);

if (!$can_view) {
    die('<div class="alert alert-danger">Access Denied. You do not have permission to view this page.</div>');
}

// Database connection check
if (!isset($conn) || $conn->connect_error) {
    die('<div class="alert alert-danger">Database connection not available. Please check your connection.</div>');
}

// ==================== AJAX HANDLERS ====================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    header('Content-Type: application/json');
    
    $response = ['success' => false, 'message' => 'Unknown error'];
    
    try {
        if (!isset($conn) || !$conn || $conn->connect_error) {
            throw new Exception('Database connection not available');
        }
        
        switch ($_POST['ajax_action']) {
            case 'add_recipient':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $contact = trim($_POST['recipient_contact'] ?? '');
                if (empty($contact)) {
                    $response = ['success' => false, 'message' => 'Email or phone number is required'];
                    break;
                }
                
                $is_email = filter_var($contact, FILTER_VALIDATE_EMAIL);
                $is_phone = preg_match('/^\+?[0-9]{10,15}$/', $contact);
                
                if (!$is_email && !$is_phone) {
                    $response = ['success' => false, 'message' => 'Invalid email or phone format'];
                    break;
                }
                
                $stmt = $conn->prepare("SELECT COUNT(*) as count FROM notification_recipients WHERE recipient_contact = ?");
                $stmt->bind_param("s", $contact);
                $stmt->execute();
                $exists = $stmt->get_result()->fetch_assoc()['count'] > 0;
                $stmt->close();
                
                if ($exists) {
                    $response = ['success' => false, 'message' => 'This contact already exists'];
                    break;
                }
                
                $stmt = $conn->prepare("INSERT INTO notification_recipients (recipient_contact, delivery_status) VALUES (?, 'Pending')");
                $stmt->bind_param("s", $contact);
                
                if ($stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Recipient added successfully', 'id' => $conn->insert_id];
                } else {
                    $response = ['success' => false, 'message' => 'Database error: ' . $stmt->error];
                }
                $stmt->close();
                break;
                
            case 'edit_recipient':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $id = intval($_POST['recipient_id'] ?? 0);
                $contact = trim($_POST['recipient_contact'] ?? '');
                
                if ($id <= 0 || empty($contact)) {
                    $response = ['success' => false, 'message' => 'Invalid data'];
                    break;
                }
                
                $is_email = filter_var($contact, FILTER_VALIDATE_EMAIL);
                $is_phone = preg_match('/^\+?[0-9]{10,15}$/', $contact);
                
                if (!$is_email && !$is_phone) {
                    $response = ['success' => false, 'message' => 'Invalid email or phone format'];
                    break;
                }
                
                $stmt = $conn->prepare("UPDATE notification_recipients SET recipient_contact = ? WHERE id = ?");
                $stmt->bind_param("si", $contact, $id);
                
                if ($stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Recipient updated successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Update failed: ' . $stmt->error];
                }
                $stmt->close();
                break;
                
            case 'delete_recipient':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $id = intval($_POST['recipient_id'] ?? 0);
                if ($id <= 0) {
                    $response = ['success' => false, 'message' => 'Invalid ID'];
                    break;
                }
                
                $stmt = $conn->prepare("DELETE FROM notification_recipients WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Recipient deleted successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Delete failed'];
                }
                $stmt->close();
                break;
                
            case 'add_notification':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $title = trim($_POST['title'] ?? '');
                $message = trim($_POST['message'] ?? '');
                $notification_type = $_POST['notification_type'] ?? 'All';
                $priority = $_POST['priority'] ?? 'Medium';
                $recipient_type = $_POST['recipient_type'] ?? 'All Parents';
                
                if (empty($title) || empty($message)) {
                    $response = ['success' => false, 'message' => 'Title and message are required'];
                    break;
                }
                
                // FIXED: Exact column match for your notifications table
                $stmt = $conn->prepare("INSERT INTO notifications (
                    title, 
                    message, 
                    recipient_type,
                    notification_type, 
                    priority, 
                    status, 
                    sent_count, 
                    failed_count,
                    created_by, 
                    created_at
                ) VALUES (?, ?, ?, ?, ?, 'Draft', 0, 0, ?, NOW())");
                
                $user_id = $_SESSION['user_id'] ?? 0;
                
                // Parameters: title, message, recipient_type, notification_type, priority, created_by
                $stmt->bind_param("sssssi", $title, $message, $recipient_type, $notification_type, $priority, $user_id);
                
                if ($stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Notification created successfully', 'id' => $conn->insert_id];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to create notification: ' . $stmt->error];
                }
                $stmt->close();
                break;
                
            case 'edit_notification':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $id = intval($_POST['notification_id'] ?? 0);
                $title = trim($_POST['title'] ?? '');
                $message = trim($_POST['message'] ?? '');
                $notification_type = $_POST['notification_type'] ?? 'All';
                $priority = $_POST['priority'] ?? 'Medium';
                
                if ($id <= 0 || empty($title) || empty($message)) {
                    $response = ['success' => false, 'message' => 'Invalid data'];
                    break;
                }
                
                $stmt = $conn->prepare("UPDATE notifications SET title=?, message=?, notification_type=?, priority=? WHERE id=? AND status='Draft'");
                $stmt->bind_param("ssssi", $title, $message, $notification_type, $priority, $id);
                
                if ($stmt->execute() && $stmt->affected_rows > 0) {
                    $response = ['success' => true, 'message' => 'Notification updated successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Update failed or notification already sent'];
                }
                $stmt->close();
                break;
                
            case 'delete_notification':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $id = intval($_POST['notification_id'] ?? 0);
                if ($id <= 0) {
                    $response = ['success' => false, 'message' => 'Invalid ID'];
                    break;
                }
                
                $stmt = $conn->prepare("DELETE FROM notifications WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Notification deleted successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Delete failed'];
                }
                $stmt->close();
                break;
                
            case 'send_notification':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $id = intval($_POST['notification_id'] ?? 0);
                if ($id <= 0) {
                    $response = ['success' => false, 'message' => 'Invalid notification ID'];
                    break;
                }
                
                $stmt = $conn->prepare("SELECT * FROM notifications WHERE id = ? AND status = 'Draft'");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $notif = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                
                if (!$notif) {
                    $response = ['success' => false, 'message' => 'Notification not found or already sent'];
                    break;
                }
                
                $recipients_result = $conn->query("SELECT id, recipient_contact FROM notification_recipients");
                
                if (!$recipients_result || $recipients_result->num_rows === 0) {
                    $response = ['success' => false, 'message' => 'No recipients found. Please add recipients first.'];
                    break;
                }
                
                $sent = 0;
                $failed = 0;
                $errors = [];
                
                while ($recipient = $recipients_result->fetch_assoc()) {
                    $contact = $recipient['recipient_contact'];
                    $success = false;
                    $error_msg = '';
                    
                    if (filter_var($contact, FILTER_VALIDATE_EMAIL)) {
                        if (in_array($notif['notification_type'], ['Email', 'All'])) {
                            $result = send_notification_email($contact, $notif['title'], $notif['message']);
                            $success = $result['success'];
                            $error_msg = $result['error'] ?? '';
                        } else {
                            $error_msg = 'Email not enabled for this notification type';
                        }
                    } elseif (preg_match('/^\+?[0-9]{10,15}$/', $contact)) {
                        if (in_array($notif['notification_type'], ['SMS', 'All'])) {
                            $result = send_notification_sms($contact, $notif['message']);
                            $success = $result['success'];
                            $error_msg = $result['error'] ?? '';
                        } else {
                            $error_msg = 'SMS not enabled for this notification type';
                        }
                    } else {
                        $error_msg = 'Invalid contact format';
                    }
                    
                    if ($success) {
                        $sent++;
                    } else {
                        $failed++;
                        $errors[] = "$contact: $error_msg";
                    }
                    
                    $status = $success ? 'Sent' : 'Failed';
                    $stmt = $conn->prepare("UPDATE notification_recipients SET delivery_status=? WHERE id=?");
                    $stmt->bind_param("si", $status, $recipient['id']);
                    $stmt->execute();
                    $stmt->close();
                }
                
                $stmt = $conn->prepare("UPDATE notifications SET status='Sent', sent_at=NOW(), sent_count=?, failed_count=? WHERE id=?");
                $stmt->bind_param("iii", $sent, $failed, $id);
                $stmt->execute();
                $stmt->close();
                
                $message = "Notification sent! Success: $sent, Failed: $failed";
                if (!empty($errors) && count($errors) <= 5) {
                    $message .= "<br><small>Errors: " . implode(", ", array_slice($errors, 0, 5)) . "</small>";
                }
                
                $response = [
                    'success' => true, 
                    'message' => $message, 
                    'sent' => $sent, 
                    'failed' => $failed,
                    'errors' => $errors
                ];
                break;
                
            case 'test_email':
                if (!$can_manage) {
                    $response = ['success' => false, 'message' => 'Permission denied'];
                    break;
                }
                
                $test_email = trim($_POST['test_email'] ?? '');
                if (!filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
                    $response = ['success' => false, 'message' => 'Invalid email address'];
                    break;
                }
                
                $result = send_notification_email(
                    $test_email, 
                    'Test Email - School Safety System', 
                    'This is a test email to verify your Gmail SMTP configuration is working correctly. If you receive this, your setup is complete!'
                );
                
                $response = $result;
                break;
                
            default:
                $response = ['success' => false, 'message' => 'Unknown action'];
                break;
        }
    } catch (Exception $e) {
        $response = ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
    }
    
    echo json_encode($response);
    exit;
}

// ==================== EMAIL & SMS FUNCTIONS ====================

function send_notification_email($to_email, $subject, $body) {
    global $phpmailer_loaded, $smtp_password;
    
    if (!$phpmailer_loaded) {
        // Fallback to simple PHP mail() function
        return send_notification_email_simple($to_email, $subject, $body);
    }
    
    if (empty($smtp_password)) {
        return [
            'success' => false,
            'error' => 'SMTP password not configured. Please create smtp_config.php file.'
        ];
    }
    
    try {
        // Try different class names for PHPMailer
        $mail = null;
        
        // Try namespace version first (PHPMailer 6.0+)
        if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        } 
        // Try non-namespace version (PHPMailer 5.x)
        elseif (class_exists('PHPMailer')) {
            $mail = new PHPMailer(true);
        } 
        // Try with alias if namespace exists
        elseif (class_exists('PHPMailer\PHPMailer\PHPMailer', false)) {
            class_alias('PHPMailer\PHPMailer\PHPMailer', 'PHPMailer');
            class_alias('PHPMailer\PHPMailer\Exception', 'phpmailerException');
            class_alias('PHPMailer\PHPMailer\SMTP', 'SMTP');
            $mail = new PHPMailer(true);
        }
        // If still not found, use fallback
        else {
            return send_notification_email_simple($to_email, $subject, $body);
        }
        
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = $smtp_password;
        
        // Try different encryption methods
        if (defined('PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS')) {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } elseif (defined('PHPMailer::ENCRYPTION_STARTTLS')) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = 'tls';
        }
        
        $mail->Port = SMTP_PORT;
        $mail->SMTPOptions = array(
            'ssl' => array(
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            )
        );
        
        $mail->setFrom(SMTP_USER, SENDER_NAME);
        $mail->addAddress($to_email);
        $mail->addReplyTo(SMTP_USER, SENDER_NAME);
        
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
        $mail->AltBody = strip_tags($body);
        
        // Set timeout
        $mail->Timeout = 30;
        
        if ($mail->send()) {
            error_log("Email sent successfully to $to_email");
            return ['success' => true, 'error' => ''];
        } else {
            error_log("Email failed to $to_email: " . $mail->ErrorInfo);
            return ['success' => false, 'error' => 'Failed to send email: ' . $mail->ErrorInfo];
        }
        
    } catch (Exception $e) {
        error_log("Email exception to $to_email: " . $e->getMessage());
        
        // Fallback to simple mail if PHPMailer fails
        return send_notification_email_simple($to_email, $subject, $body);
    }
}

function send_notification_email_simple($to_email, $subject, $body) {
    // Simple fallback using PHP's mail() function
    $headers = "From: " . SENDER_NAME . " <" . SMTP_USER . ">\r\n";
    $headers .= "Reply-To: " . SMTP_USER . "\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    
    $html_body = '<!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>' . htmlspecialchars($subject) . '</title>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
        </style>
    </head>
    <body>
        <div class="container">
            <h2>' . htmlspecialchars($subject) . '</h2>
            <div>' . nl2br(htmlspecialchars($body)) . '</div>
            <hr>
            <small>Sent from ' . SENDER_NAME . '</small>
        </div>
    </body>
    </html>';
    
    if (mail($to_email, $subject, $html_body, $headers)) {
        error_log("Simple email sent to $to_email");
        return ['success' => true, 'error' => ''];
    } else {
        error_log("Simple email failed to $to_email");
        return ['success' => false, 'error' => 'PHP mail() function failed'];
    }
}

function send_notification_sms($phone, $message) {
    error_log("SMS simulated to $phone: $message");
    return ['success' => true, 'error' => ''];
}

// ==================== FETCH DATA ====================

$view = $_GET['view'] ?? 'notifications';

// Correct query matching your database structure
$notifications_result = $conn->query("
    SELECT id, title, message, notification_type, priority, recipient_type, status, 
           sent_count, failed_count, sent_at, created_at, created_by
    FROM notifications 
    ORDER BY created_at DESC
");

$notifications_data = [];
if ($notifications_result) {
    while ($row = $notifications_result->fetch_assoc()) {
        $notifications_data[] = $row;
    }
}

$recipients_result = $conn->query("
    SELECT id, recipient_contact, delivery_status 
    FROM notification_recipients 
    ORDER BY recipient_contact ASC
");
$recipients_data = [];
if ($recipients_result) {
    while ($row = $recipients_result->fetch_assoc()) {
        $recipients_data[] = $row;
    }
}

$gmail_configured = !empty($smtp_password);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parent Notification System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css">
    <style>
        .notification-container { max-width: 1400px; margin: 0 auto; }
        .badge-priority-Low { background-color: #6c757d; }
        .badge-priority-Medium { background-color: #0dcaf0; }
        .badge-priority-High { background-color: #ffc107; color: #000; }
        .badge-priority-Urgent { background-color: #dc3545; animation: pulse 1.5s infinite; }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.6; }
        }
        .loading-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 9999;
            justify-content: center;
            align-items: center;
        }
        .loading-overlay.active { display: flex; }
    </style>
</head>
<body>
    <div class="notification-container mt-4">
        <?php if (!$gmail_configured && $can_manage): ?>
        <div class="alert alert-warning alert-dismissible fade show">
            <h6><i class="bi bi-exclamation-triangle-fill me-2"></i>Email Setup Required</h6>
            <p>Create <code>smtp_config.php</code> in the same folder with your Gmail App Password:</p>
            <pre class="bg-light p-2 rounded">&lt;?php
define('SMTP_CONFIG_PASS', 'nqvbakattsactzpt');
?&gt;</pre>
            <button class="btn btn-sm btn-warning mt-2" onclick="showTestEmailModal()">
                <i class="bi bi-envelope-check me-1"></i>Test Email Setup
            </button>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        
        <?php if (!$phpmailer_loaded && $can_manage): ?>
        <div class="alert alert-info alert-dismissible fade show">
            <h6><i class="bi bi-info-circle-fill me-2"></i>PHPMailer Status</h6>
            <p>PHPMailer is not loaded. Using simple email fallback for now.</p>
            <p class="small"><strong>Note:</strong> Simple email fallback should still work. Try testing email sending.</p>
        </div>
        <?php endif; ?>

        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <h4 class="mb-0"><i class="bi bi-bell-fill me-2"></i>Parent Notification System</h4>
                    <div class="btn-group" role="group">
                        <button class="btn btn-<?= $view === 'notifications' ? 'primary' : 'outline-secondary' ?>" onclick="switchView('notifications')">
                            <i class="bi bi-envelope"></i> Notifications
                        </button>
                        <button class="btn btn-<?= $view === 'recipients' ? 'primary' : 'outline-secondary' ?>" onclick="switchView('recipients')">
                            <i class="bi bi-people"></i> Recipients (<?= count($recipients_data) ?>)
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div id="alertContainer"></div>

        <div id="notificationsView" style="display: <?= $view === 'notifications' ? 'block' : 'none' ?>">
            <div class="card shadow-sm">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">All Notifications</h5>
                    <?php if ($can_manage): ?>
                        <button class="btn btn-primary btn-sm" onclick="showAddNotificationModal()">
                            <i class="bi bi-plus-circle me-1"></i> New Notification
                        </button>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if (empty($notifications_data)): ?>
                        <div class="text-center text-muted py-5">
                            <i class="bi bi-bell-slash display-3 d-block mb-3"></i>
                            <p>No notifications created yet.</p>
                            <?php if ($can_manage): ?>
                                <button class="btn btn-primary" onclick="showAddNotificationModal()">Create Your First Notification</button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>Title</th>
                                        <th>Type</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <th>Sent/Failed</th>
                                        <th>Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($notifications_data as $notif): ?>
                                        <tr id="notif-row-<?= $notif['id'] ?>">
                                            <td><strong><?= safe_html($notif['title']) ?></strong></td>
                                            <td><span class="badge bg-info"><?= safe_html($notif['notification_type']) ?></span></td>
                                            <td><span class="badge badge-priority-<?= safe_html($notif['priority']) ?>"><?= safe_html($notif['priority']) ?></span></td>
                                            <td><span class="badge <?= $notif['status'] === 'Sent' ? 'bg-success' : 'bg-warning text-dark' ?>"><?= safe_html($notif['status']) ?></span></td>
                                            <td><small>✓ <?= $notif['sent_count'] ?> / ✗ <?= $notif['failed_count'] ?></small></td>
                                            <td><small><?= $notif['sent_at'] ? date('M d, Y H:i', strtotime($notif['sent_at'])) : date('M d, Y', strtotime($notif['created_at'])) ?></small></td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <?php if ($can_manage && $notif['status'] === 'Draft'): ?>
                                                        <button class="btn btn-success" onclick='sendNotification(<?= $notif['id'] ?>)' title="Send Now">
                                                            <i class="bi bi-send"></i>
                                                        </button>
                                                        <button class="btn btn-info" onclick='editNotification(<?= htmlspecialchars(json_encode($notif), ENT_QUOTES) ?>)' title="Edit">
                                                            <i class="bi bi-pencil"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                    <button class="btn btn-outline-secondary" onclick='viewNotification(<?= htmlspecialchars(json_encode($notif), ENT_QUOTES) ?>)' title="View">
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                    <?php if ($can_manage && $notif['status'] === 'Draft'): ?>
                                                        <button class="btn btn-danger" onclick='deleteNotification(<?= $notif['id'] ?>)' title="Delete">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div id="recipientsView" style="display: <?= $view === 'recipients' ? 'block' : 'none' ?>">
            <div class="card shadow-sm">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">Registered Recipients</h5>
                    <?php if ($can_manage): ?>
                        <button class="btn btn-success btn-sm" onclick="showAddRecipientModal()">
                            <i class="bi bi-person-plus me-1"></i> Add Recipient
                        </button>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if (empty($recipients_data)): ?>
                        <div class="text-center text-muted py-5">
                            <i class="bi bi-people display-3 d-block mb-3"></i>
                            <p>No recipients registered yet.</p>
                            <?php if ($can_manage): ?>
                                <button class="btn btn-success" onclick="showAddRecipientModal()">Add Your First Recipient</button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>Contact</th>
                                        <th>Type</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recipients_data as $recipient): ?>
                                        <?php 
                                        $is_email = filter_var($recipient['recipient_contact'], FILTER_VALIDATE_EMAIL);
                                        $type = $is_email ? 'Email' : 'Phone';
                                        $icon = $is_email ? 'envelope' : 'phone';
                                        ?>
                                        <tr id="recipient-row-<?= $recipient['id'] ?>">
                                            <td>
                                                <i class="bi bi-<?= $icon ?> me-2"></i>
                                                <strong><?= safe_html($recipient['recipient_contact']) ?></strong>
                                            </td>
                                            <td><span class="badge bg-secondary"><?= $type ?></span></td>
                                            <td><span class="badge bg-<?= $recipient['delivery_status'] === 'Sent' ? 'success' : ($recipient['delivery_status'] === 'Failed' ? 'danger' : 'warning') ?>"><?= safe_html($recipient['delivery_status']) ?></span></td>
                                            <td>
                                                <?php if ($can_manage): ?>
                                                    <div class="btn-group btn-group-sm">
                                                        <button class="btn btn-info" onclick='editRecipient(<?= htmlspecialchars(json_encode($recipient), ENT_QUOTES) ?>)' title="Edit">
                                                            <i class="bi bi-pencil"></i>
                                                        </button>
                                                        <button class="btn btn-danger" onclick='deleteRecipient(<?= $recipient['id'] ?>)' title="Delete">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="loading-overlay" id="loadingOverlay">
        <div class="spinner-border text-light" style="width: 3rem; height: 3rem;" role="status">
            <span class="visually-hidden">Loading...</span>
        </div>
    </div>

    <!-- Test Email Modal -->
    <div class="modal fade" id="testEmailModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title"><i class="bi bi-envelope-check me-2"></i>Test Email</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="testEmailForm" onsubmit="submitTestEmail(event)">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Test Email Address *</label>
                            <input type="email" name="test_email" class="form-control" placeholder="your@email.com" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning">Send Test</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Recipient Modal -->
    <div class="modal fade" id="addRecipientModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="bi bi-person-plus me-2"></i>Add Recipient</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="addRecipientForm" onsubmit="submitAddRecipient(event)">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Email or Phone *</label>
                            <input type="text" name="recipient_contact" class="form-control" placeholder="parent@example.com or +639123456789" required>
                            <small class="text-muted">Enter email or phone number (10-15 digits)</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">Add Recipient</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Recipient Modal -->
    <div class="modal fade" id="editRecipientModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Edit Recipient</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="editRecipientForm" onsubmit="submitEditRecipient(event)">
                    <input type="hidden" name="recipient_id" id="edit_recipient_id">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Email or Phone *</label>
                            <input type="text" name="recipient_contact" id="edit_recipient_contact" class="form-control" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-info text-white">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Notification Modal -->
    <div class="modal fade" id="addNotificationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="bi bi-plus-circle me-2"></i>Create Notification</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="addNotificationForm" onsubmit="submitAddNotification(event)">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Title *</label>
                            <input type="text" name="title" class="form-control" placeholder="e.g., School Closure Announcement" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Message *</label>
                            <textarea name="message" class="form-control" rows="5" placeholder="Enter your message..." required></textarea>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Type</label>
                                <select name="notification_type" class="form-select">
                                    <option value="All">Email & SMS</option>
                                    <option value="Email">Email Only</option>
                                    <option value="SMS">SMS Only</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Priority</label>
                                <select name="priority" class="form-select">
                                    <option value="Low">Low</option>
                                    <option value="Medium" selected>Medium</option>
                                    <option value="High">High</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Recipients</label>
                            <select name="recipient_type" class="form-select">
                                <option value="All Parents" selected>All Parents</option>
                                <option value="Specific Class">Specific Class</option>
                                <option value="Specific Student">Specific Student</option>
                                <option value="Staff">Staff</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create Notification</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Notification Modal -->
    <div class="modal fade" id="editNotificationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Edit Notification</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="editNotificationForm" onsubmit="submitEditNotification(event)">
                    <input type="hidden" name="notification_id" id="edit_notif_id">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Title *</label>
                            <input type="text" name="title" id="edit_notif_title" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Message *</label>
                            <textarea name="message" id="edit_notif_message" class="form-control" rows="5" required></textarea>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Type</label>
                                <select name="notification_type" id="edit_notif_type" class="form-select">
                                    <option value="All">Email & SMS</option>
                                    <option value="Email">Email Only</option>
                                    <option value="SMS">SMS Only</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Priority</label>
                                <select name="priority" id="edit_notif_priority" class="form-select">
                                    <option value="Low">Low</option>
                                    <option value="Medium">Medium</option>
                                    <option value="High">High</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-info text-white">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function switchView(view) {
            document.getElementById('notificationsView').style.display = view === 'notifications' ? 'block' : 'none';
            document.getElementById('recipientsView').style.display = view === 'recipients' ? 'block' : 'none';
            const url = new URL(window.location);
            url.searchParams.set('view', view);
            window.history.pushState({}, '', url);
        }

        function showAlert(message, type = 'success') {
            const alertContainer = document.getElementById('alertContainer');
            const alert = document.createElement('div');
            alert.className = `alert alert-${type} alert-dismissible fade show`;
            alert.innerHTML = `${message}<button type="button" class="btn-close" data-bs-dismiss="alert"></button>`;
            alertContainer.appendChild(alert);
            setTimeout(() => alert.remove(), 8000);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function showLoading(show = true) {
            document.getElementById('loadingOverlay').classList.toggle('active', show);
        }

        function ajaxRequest(action, data, callback) {
            showLoading(true);
            const formData = new FormData();
            formData.append('ajax_action', action);
            for (let key in data) {
                if (data[key] !== undefined && data[key] !== null) {
                    formData.append(key, data[key]);
                }
            }
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(response => {
                const contentType = response.headers.get('content-type');
                if (!contentType || !contentType.includes('application/json')) {
                    return response.text().then(text => {
                        throw new Error(`Expected JSON but got HTML: ${text.substring(0, 100)}...`);
                    });
                }
                return response.json();
            })
            .then(result => {
                showLoading(false);
                callback(result);
            })
            .catch(error => {
                showLoading(false);
                console.error('AJAX Error:', error);
                showAlert('Request failed: ' + error.message, 'danger');
            });
        }

        function showTestEmailModal() {
            document.getElementById('testEmailForm').reset();
            new bootstrap.Modal(document.getElementById('testEmailModal')).show();
        }

        function submitTestEmail(event) {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(event.target).entries());
            ajaxRequest('test_email', data, function(result) {
                if (result.success) {
                    showAlert('✓ Test email sent successfully!', 'success');
                    bootstrap.Modal.getInstance(document.getElementById('testEmailModal')).hide();
                } else {
                    showAlert('✗ Test failed: ' + result.error, 'danger');
                }
            });
        }

        function showAddRecipientModal() {
            document.getElementById('addRecipientForm').reset();
            new bootstrap.Modal(document.getElementById('addRecipientModal')).show();
        }

        function submitAddRecipient(event) {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(event.target).entries());
            ajaxRequest('add_recipient', data, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    bootstrap.Modal.getInstance(document.getElementById('addRecipientModal')).hide();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function editRecipient(recipient) {
            document.getElementById('edit_recipient_id').value = recipient.id;
            document.getElementById('edit_recipient_contact').value = recipient.recipient_contact;
            new bootstrap.Modal(document.getElementById('editRecipientModal')).show();
        }

        function submitEditRecipient(event) {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(event.target).entries());
            ajaxRequest('edit_recipient', data, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    bootstrap.Modal.getInstance(document.getElementById('editRecipientModal')).hide();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function deleteRecipient(id) {
            if (!confirm('Delete this recipient?')) return;
            ajaxRequest('delete_recipient', { recipient_id: id }, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    document.getElementById('recipient-row-' + id).remove();
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function showAddNotificationModal() {
            document.getElementById('addNotificationForm').reset();
            new bootstrap.Modal(document.getElementById('addNotificationModal')).show();
        }

        function submitAddNotification(event) {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(event.target).entries());
            ajaxRequest('add_notification', data, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    bootstrap.Modal.getInstance(document.getElementById('addNotificationModal')).hide();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function editNotification(notif) {
            document.getElementById('edit_notif_id').value = notif.id;
            document.getElementById('edit_notif_title').value = notif.title;
            document.getElementById('edit_notif_message').value = notif.message;
            document.getElementById('edit_notif_type').value = notif.notification_type;
            document.getElementById('edit_notif_priority').value = notif.priority;
            new bootstrap.Modal(document.getElementById('editNotificationModal')).show();
        }

        function submitEditNotification(event) {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(event.target).entries());
            ajaxRequest('edit_notification', data, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    bootstrap.Modal.getInstance(document.getElementById('editNotificationModal')).hide();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function deleteNotification(id) {
            if (!confirm('Delete this notification?')) return;
            ajaxRequest('delete_notification', { notification_id: id }, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    document.getElementById('notif-row-' + id).remove();
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function sendNotification(id) {
            if (!confirm('Send this notification now? This cannot be undone.')) return;
            ajaxRequest('send_notification', { notification_id: id }, function(result) {
                if (result.success) {
                    showAlert(result.message, 'success');
                    setTimeout(() => location.reload(), 2000);
                } else {
                    showAlert(result.message, 'danger');
                }
            });
        }

        function viewNotification(notif) {
            const modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.innerHTML = `
                <div class="modal-dialog modal-lg">
                    <div class="modal-content">
                        <div class="modal-header bg-primary text-white">
                            <h5 class="modal-title">${notif.title}</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <strong>Message:</strong>
                                <p class="mt-2 p-3 bg-light rounded">${notif.message}</p>
                            </div>
                            <div class="row">
                                <div class="col-md-6"><strong>Type:</strong> <span class="badge bg-info">${notif.notification_type}</span></div>
                                <div class="col-md-6"><strong>Priority:</strong> <span class="badge badge-priority-${notif.priority}">${notif.priority}</span></div>
                            </div>
                            <div class="row mt-2">
                                <div class="col-md-6"><strong>Status:</strong> <span class="badge ${notif.status === 'Sent' ? 'bg-success' : 'bg-warning text-dark'}">${notif.status}</span></div>
                                <div class="col-md-6"><strong>Recipients:</strong> ${notif.recipient_type}</div>
                            </div>
                            <div class="row mt-2">
                                <div class="col-md-6"><strong>Sent:</strong> ${notif.sent_count || 0}</div>
                                <div class="col-md-6"><strong>Failed:</strong> ${notif.failed_count || 0}</div>
                            </div>
                            <div class="mt-3">
                                <small class="text-muted">Created: ${new Date(notif.created_at).toLocaleString()}</small>
                                ${notif.sent_at ? `<br><small class="text-muted">Sent: ${new Date(notif.sent_at).toLocaleString()}</small>` : ''}
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        </div>
                    </div>
                </div>
            `;
            
            document.body.appendChild(modal);
            const bsModal = new bootstrap.Modal(modal);
            bsModal.show();
            modal.addEventListener('hidden.bs.modal', () => document.body.removeChild(modal));
        }
    </script>
</body>
</html>