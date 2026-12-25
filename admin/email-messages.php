<?php
/**
 * Admin - Email broadcasts to students
 */

require_once __DIR__ . '/../config.php';
require_once BASE_PATH . '/includes/auth-middleware.php';

Auth::requireAdmin();

$pageTitle = 'Email Messages';
$isAdmin = true;
$db = Database::getInstance();
$adminBatchId = Authorization::getAdminBatchId();
$error = null;
$notice = Session::getFlash('email_broadcast');

$batchSql = "SELECT id, name, label FROM batches WHERE is_active = 1";
$batchParams = [];
if ($adminBatchId !== null) {
    $batchSql .= " AND id = ?";
    $batchParams[] = $adminBatchId;
}
$batchSql .= " ORDER BY name";
$stmt = $db->prepare($batchSql);
$stmt->execute($batchParams);
$batches = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_email') {
    if (!Security::verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } elseif (!function_exists('mail')) {
        $error = 'Email sending is unavailable because PHP mail() is not enabled on this server.';
    } elseif (!filter_var(MAIL_FROM_ADDRESS, FILTER_VALIDATE_EMAIL)) {
        $error = 'Email sending is not configured. Set the CLASSMATE_MAIL_FROM server environment variable to a valid sender address.';
    } else {
        $subject = trim($_POST['subject'] ?? '');
        $body = trim($_POST['body'] ?? '');
        $rawBatchId = (string)($_POST['batch_id'] ?? '');
        $targetBatchId = null;

        if ($adminBatchId !== null) {
            $targetBatchId = $adminBatchId;
        } else {
            $targetBatchId = filter_var($rawBatchId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($targetBatchId === false) {
                $error = 'Please select one batch for this email.';
            } else {
                $batchCheck = $db->prepare("SELECT id FROM batches WHERE id = ? AND is_active = 1");
                $batchCheck->execute([$targetBatchId]);
                if (!$batchCheck->fetchColumn()) {
                    $error = 'Please select an active batch.';
                }
            }
        }

        $subjectLength = function_exists('mb_strlen') ? mb_strlen($subject, 'UTF-8') : strlen($subject);
        if (!$error && ($subject === '' || $subjectLength > 200 || preg_match('/[\r\n]/', $subject))) {
            $error = 'Enter a subject of up to 200 characters on a single line.';
        } elseif (!$error && ($body === '' || strlen($body) > 50000)) {
            $error = 'Enter a message of up to 50,000 characters.';
        }

        if (!$error && $targetBatchId === null) {
            $error = 'An email must be sent to a specific batch.';
        }

        if (!$error) {
            $recipientSql = "
                SELECT id, email
                FROM students
                WHERE status = 'active'
                  AND email IS NOT NULL
                  AND TRIM(email) <> ''
                  AND batch_id = ?
            ";
            $stmt = $db->prepare($recipientSql);
            $stmt->execute([$targetBatchId]);
            $recipients = [];
            foreach ($stmt->fetchAll() as $recipient) {
                if (filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
                    $recipients[] = $recipient['email'];
                }
            }

            if (!$recipients) {
                $error = 'There are no active students with valid email addresses in the selected audience.';
            } else {
                $senderName = str_replace(["\r", "\n"], '', MAIL_FROM_NAME);
                $encodedSenderName = function_exists('mb_encode_mimeheader')
                    ? mb_encode_mimeheader($senderName, 'UTF-8', 'B', "\r\n")
                    : '=?UTF-8?B?' . base64_encode($senderName) . '?=';
                $encodedSubject = function_exists('mb_encode_mimeheader')
                    ? mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n")
                    : '=?UTF-8?B?' . base64_encode($subject) . '?=';
                $headers = [
                    'From: ' . $encodedSenderName . ' <' . MAIL_FROM_ADDRESS . '>',
                    'MIME-Version: 1.0',
                    'Content-Type: text/plain; charset=UTF-8',
                    'Content-Transfer-Encoding: 8bit'
                ];
                $message = $body . "\n\n--\n" . APP_NAME;
                $sentCount = 0;

                foreach ($recipients as $recipientEmail) {
                    if (mail($recipientEmail, $encodedSubject, $message, implode("\r\n", $headers))) {
                        $sentCount++;
                    }
                }

                $failedCount = count($recipients) - $sentCount;
                $status = $failedCount === 0 ? 'sent' : ($sentCount > 0 ? 'partial' : 'failed');
                $stmt = $db->prepare("
                    INSERT INTO email_broadcasts
                        (sender_id, batch_id, subject, body, recipient_count, sent_count, failed_count, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    Session::get('user_id'),
                    $targetBatchId,
                    $subject,
                    $body,
                    count($recipients),
                    $sentCount,
                    $failedCount,
                    $status
                ]);

                if ($status === 'sent') {
                    Session::setFlash('email_broadcast', "Email sent to {$sentCount} student(s).", 'success');
                } elseif ($status === 'partial') {
                    Session::setFlash('email_broadcast', "Email sent to {$sentCount} student(s); {$failedCount} delivery attempt(s) failed.", 'warning');
                } else {
                    Session::setFlash('email_broadcast', "Email delivery failed for all {$failedCount} student(s). Check the server's mail configuration.", 'error');
                }
                redirect(url('admin/email-messages.php'));
            }
        }
    }
}

$historySql = "
    SELECT e.*, a.full_name AS sender_name, b.label AS batch_label, b.name AS batch_name
    FROM email_broadcasts e
    LEFT JOIN admins a ON a.id = e.sender_id
    LEFT JOIN batches b ON b.id = e.batch_id
    WHERE 1=1
";
$historyParams = [];
if ($adminBatchId !== null) {
    $historySql .= " AND e.batch_id = ?";
    $historyParams[] = $adminBatchId;
}
$historySql .= " ORDER BY e.created_at DESC LIMIT 50";
$stmt = $db->prepare($historySql);
$stmt->execute($historyParams);
$broadcasts = $stmt->fetchAll();

include_once BASE_PATH . '/includes/header.php';
include_once BASE_PATH . '/includes/sidebar-admin.php';
?>

<div class="main-content">
    <div class="page-header">
        <div class="page-header-content">
            <div>
                <h1>Email Messages</h1>
                <p class="text-muted">Send an email to active students in one batch at a time.</p>
            </div>
        </div>
    </div>

    <?php if ($notice): ?>
        <div class="alert alert-<?php echo htmlspecialchars($notice['type']); ?>">
            <?php echo htmlspecialchars($notice['message']); ?>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if (!filter_var(MAIL_FROM_ADDRESS, FILTER_VALIDATE_EMAIL)): ?>
        <div class="alert alert-warning">
            Configure the server environment variable <code>CLASSMATE_MAIL_FROM</code> with a valid sender email address and make sure PHP mail delivery is configured on the server before sending.
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header"><h2>Compose email</h2></div>
        <div class="card-body">
            <form method="POST" action="">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="send_email">

                <?php if ($adminBatchId === null): ?>
                    <div class="form-group">
                        <label for="batch_id">Batch</label>
                        <select id="batch_id" name="batch_id" class="form-control" required>
                            <option value="">Select a batch</option>
                            <?php foreach ($batches as $batch): ?>
                                <option value="<?php echo (int)$batch['id']; ?>"
                                    <?php echo (string)($_POST['batch_id'] ?? '') === (string)$batch['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($batch['label'] ?: 'Batch ' . $batch['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <p class="form-help">This message will go only to active students in your assigned batch.</p>
                <?php endif; ?>

                <div class="form-group">
                    <label for="subject">Subject</label>
                    <input type="text" id="subject" name="subject" class="form-control"
                           maxlength="200" value="<?php echo htmlspecialchars($_POST['subject'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label for="body">Message</label>
                    <textarea id="body" name="body" class="form-control" rows="8"
                              maxlength="50000" required><?php echo htmlspecialchars($_POST['body'] ?? ''); ?></textarea>
                    <span class="form-help">Messages are delivered individually so student email addresses are not shared with other recipients.</span>
                </div>

                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-paper-plane"></i> Send email
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2>Recent emails</h2></div>
        <div class="card-body">
            <?php if (!$broadcasts): ?>
                <p class="text-muted">No emails have been sent yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Subject</th>
                                <th>Audience</th>
                                <th>Sent / Recipients</th>
                                <th>Status</th>
                                <th>Sender</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($broadcasts as $broadcast): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($broadcast['subject']); ?></td>
                                    <td><?php echo htmlspecialchars($broadcast['batch_id'] === null ? 'Legacy all-batch email' : ($broadcast['batch_label'] ?: 'Batch ' . $broadcast['batch_name'])); ?></td>
                                    <td><?php echo (int)$broadcast['sent_count']; ?> / <?php echo (int)$broadcast['recipient_count']; ?></td>
                                    <td><?php echo htmlspecialchars(ucfirst($broadcast['status'])); ?></td>
                                    <td><?php echo htmlspecialchars($broadcast['sender_name'] ?: 'Admin'); ?></td>
                                    <td><?php echo htmlspecialchars($broadcast['created_at']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include_once BASE_PATH . '/includes/footer.php'; ?>
