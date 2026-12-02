<?php
require_once __DIR__ . '/../config/session.php';
requireLogin();
if (getUserRole() !== 'admin') { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/../includes/notifications.php';
$db = getDBConnection();
if (!$db) { http_response_code(503); exit('The database is temporarily unavailable.'); }
if (empty($_SESSION['admin_notice_csrf'])) $_SESSION['admin_notice_csrf'] = bin2hex(random_bytes(32));
$message = '';
$error = '';
$allowedTargets = [
    'student/dashboard.php' => 'Student dashboard',
    'student/available_exams.php' => 'Available exams',
    'student/results_list.php' => 'Examination results',
    'student/term_results.php' => 'Term results',
    'student/resit_notices.php' => 'Resit information',
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['admin_notice_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Session expired. Refresh the page and try again.';
    } elseif (!pwaNotificationsReady($db)) {
        $error = 'Apply database/pwa_notifications.sql before sending notices.';
    } else {
        $title = trim((string)($_POST['title'] ?? ''));
        $body = trim((string)($_POST['body'] ?? ''));
        $audience = (string)($_POST['recipient_type'] ?? 'all');
        $recipientId = (int)($_POST['recipient_id'] ?? 0);
        $target = (string)($_POST['action_url'] ?? 'student/dashboard.php');
        if ($title === '' || $body === '' || mb_strlen($title) > 180 || !isset($allowedTargets[$target])) {
            $error = 'Enter a title and message, and choose a valid destination.';
        } elseif (!in_array($audience, ['all','class','student'], true) || ($audience !== 'all' && $recipientId < 1)) {
            $error = 'Choose a class or student for this notice.';
        } else {
            $stmt = $db->prepare('INSERT INTO admin_announcements (title,body,action_url,recipient_type,recipient_id,created_by) VALUES (?,?,?,?,?,?)');
            $creatorId = (int)getUserId();
            $recipient = $audience === 'all' ? null : $recipientId;
            $stmt->bind_param('ssssii', $title, $body, $target, $audience, $recipient, $creatorId);
            if ($stmt->execute()) $message = 'Notice sent. Students will receive it in the portal and through enabled browser alerts.';
            else $error = 'Could not save this notice. Please try again.';
            $stmt->close();
        }
    }
}
$classes = [];
$classResult = $db->query('SELECT id,name FROM classes ORDER BY name');
if ($classResult) { $classes = $classResult->fetch_all(MYSQLI_ASSOC); $classResult->close(); }
$students = [];
$studentResult = $db->query("SELECT id,full_name,email FROM users WHERE role='student' ORDER BY full_name LIMIT 500");
if ($studentResult) { $students = $studentResult->fetch_all(MYSQLI_ASSOC); $studentResult->close(); }
$recent = [];
if (pwaNotificationsReady($db)) {
    $result = $db->query('SELECT a.*,u.full_name AS sender_name FROM admin_announcements a LEFT JOIN users u ON u.id=a.created_by ORDER BY a.id DESC LIMIT 25');
    if ($result) { $recent = $result->fetch_all(MYSQLI_ASSOC); $result->close(); }
}
include __DIR__ . '/../includes/header.php';
?>
<main class="container py-4">
  <div class="row justify-content-center"><div class="col-lg-9">
    <h1 class="h3 mb-3">Student notifications</h1>
    <?php if ($message): ?><div class="alert alert-success"><?=htmlspecialchars($message)?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif; ?>
    <section class="card shadow-sm mb-4"><div class="card-body">
      <h2 class="h5">Send an announcement</h2>
      <p class="text-muted">The notice appears in the student portal. Students who enabled browser alerts can also receive it when the site is closed.</p>
      <form method="post" class="row g-3">
        <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($_SESSION['admin_notice_csrf'])?>">
        <div class="col-12"><label class="form-label" for="notice-title">Title</label><input id="notice-title" name="title" class="form-control" maxlength="180" required></div>
        <div class="col-12"><label class="form-label" for="notice-body">Message</label><textarea id="notice-body" name="body" class="form-control" rows="4" maxlength="2000" required></textarea></div>
        <div class="col-md-6"><label class="form-label" for="notice-audience">Send to</label><select class="form-select" name="recipient_type" id="notice-audience"><option value="all">All students</option><option value="class">One class</option><option value="student">One student</option></select></div>
        <div class="col-md-6" id="notice-recipient-wrap" hidden><label class="form-label" for="notice-recipient">Class or student</label><select class="form-select" name="recipient_id" id="notice-recipient"><option value="">Choose…</option></select></div>
        <div class="col-md-6"><label class="form-label" for="notice-target">When opened, go to</label><select class="form-select" name="action_url" id="notice-target"><?php foreach ($allowedTargets as $url=>$label): ?><option value="<?=htmlspecialchars($url)?>"><?=htmlspecialchars($label)?></option><?php endforeach; ?></select></div>
        <div class="col-12"><button class="btn btn-primary">Send notification</button></div>
      </form>
    </div></section>
    <section class="card shadow-sm"><div class="card-body"><h2 class="h5">Recent announcements</h2>
      <?php if (!$recent): ?><p class="text-muted mb-0">No announcements have been sent yet.</p><?php else: ?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Title</th><th>Audience</th><th>Sent</th></tr></thead><tbody>
      <?php foreach ($recent as $item): ?><tr><td><strong><?=htmlspecialchars($item['title'])?></strong><div class="small text-muted"><?=htmlspecialchars(mb_strimwidth($item['body'],0,120,'…'))?></div></td><td><?=htmlspecialchars($item['recipient_type']==='all'?'All students':($item['recipient_type']==='class'?'Class #':'Student #').$item['recipient_id'])?></td><td><?=htmlspecialchars($item['created_at'])?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </div></section>
  </div></div>
</main>
<script>
(() => {
 const audience=document.getElementById('notice-audience'),wrap=document.getElementById('notice-recipient-wrap'),select=document.getElementById('notice-recipient');
 const values={class:<?=json_encode(array_map(fn($r)=>['id'=>(int)$r['id'],'label'=>$r['name']],$classes),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>,student:<?=json_encode(array_map(fn($r)=>['id'=>(int)$r['id'],'label'=>$r['full_name'].' · '.$r['email']],$students),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>};
 function update(){const kind=audience.value;wrap.hidden=kind==='all';select.required=kind!=='all';select.replaceChildren(new Option('Choose…',''));(values[kind]||[]).forEach(item=>select.add(new Option(item.label,item.id)));}
 audience.addEventListener('change',update);update();
})();
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
