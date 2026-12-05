<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/family_access.php';
require_once '../includes/early_years.php';require_once '../includes/early_years_release.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit; }
$db = getDBConnection();
$familyAccessReady = $db && familyAccessEnsureSchema($db);
$mergedFamilyCodes = $familyAccessReady ? familyAccessMergeDuplicateLabels($db) : 0;
$userId = (int)getUserId();
$sessions = termResultsSessionRows($db);
$message = $mergedFamilyCodes ? $mergedFamilyCodes . ' duplicate family code' . ($mergedFamilyCodes === 1 ? ' was' : 's were') . ' merged; all student links were preserved.' : '';
$createdBulkPhotoPaths = [];

function eyUpload(string $field, string $prefix): ?string {
    $file = $_FILES[$field] ?? null;
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5 * 1024 * 1024) throw new RuntimeException('Image must upload successfully and be no larger than 5 MB.');
    $info = @getimagesize($file['tmp_name']);
    $ext = $info && isset($info[2]) ? image_type_to_extension((int)$info[2], false) : false;
    $allowedExtensions = ['jpg','jpeg','png','gif','webp','bmp','avif','tif','tiff','ico'];
    if (!$info || strpos((string)($info['mime'] ?? ''), 'image/') !== 0 || !$ext || !in_array(strtolower($ext), $allowedExtensions, true)) throw new RuntimeException('Upload a supported image such as JPG, PNG, GIF, WebP, BMP, AVIF, or TIFF.');
    $ext = strtolower($ext);
    $dir = dirname(__DIR__) . '/uploads/early_years';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Could not create the upload folder.');
    $name = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Could not save the uploaded image.');
    return 'uploads/early_years/' . $name;
}
function eyUploadRow(string $field, int $index, string $prefix): ?string {
    if (!isset($_FILES[$field]['error'][$index]) || $_FILES[$field]['error'][$index] === UPLOAD_ERR_NO_FILE) return null;
    $file = [
        'name' => $_FILES[$field]['name'][$index] ?? '',
        'type' => $_FILES[$field]['type'][$index] ?? '',
        'tmp_name' => $_FILES[$field]['tmp_name'][$index] ?? '',
        'error' => $_FILES[$field]['error'][$index],
        'size' => $_FILES[$field]['size'][$index] ?? 0,
    ];
    $single = $_FILES[$field] ?? null;
    $_FILES[$field] = $file;
    try { return eyUpload($field, $prefix); }
    finally { if ($single === null) unset($_FILES[$field]); else $_FILES[$field] = $single; }
}
function eyAssignTeachers(mysqli $db, int $classId, array $teacherIds): void {
    $teacherIds = array_values(array_unique(array_filter(array_map('intval', $teacherIds))));
    $delete = $db->prepare('DELETE FROM early_years_class_teachers WHERE class_id=?');
    $delete->bind_param('i', $classId); $delete->execute(); $delete->close();
    $stmt = $db->prepare('INSERT INTO early_years_class_teachers(class_id,teacher_id) SELECT ?,id FROM users WHERE id=? AND role IN (\'teacher\',\'admin_teacher\',\'admin\')');
    foreach ($teacherIds as $teacherId) { $stmt->bind_param('ii', $classId, $teacherId); $stmt->execute(); }
    $stmt->close();
}

function eyEnsureUniquePupilNames(mysqli $db, int $classId, array $names, array $excludeIds = []): void {
    $excluded = array_fill_keys(array_map('intval', $excludeIds), true);
    $existing = [];
    $stmt = $db->prepare('SELECT id, full_name FROM early_years_students WHERE class_id=?');
    $stmt->bind_param('i', $classId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        if (!isset($excluded[(int)$row['id']])) {
            $normalized = strtolower((string)preg_replace('/\s+/u', ' ', trim($row['full_name'])));
            $existing[$normalized] = true;
        }
    }
    $stmt->close();

    $submitted = [];
    foreach ($names as $name) {
        $normalized = strtolower((string)preg_replace('/\s+/u', ' ', trim((string)$name)));
        if (isset($existing[$normalized]) || isset($submitted[$normalized])) {
            throw new RuntimeException('A pupil with the name “' . trim((string)$name) . '” already exists in this class. Add a distinguishing name or correct the existing record.');
        }
        $submitted[$normalized] = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!termResultsVerifyCsrf($_POST['csrf_token'] ?? '')) $message = 'Session expired. Refresh and try again.';
    else try {
        $action = $_POST['action'] ?? '';
        if ($action === 'class' || $action === 'edit_class') {
            $name = trim($_POST['name'] ?? ''); $teacherIds = $_POST['teacher_ids'] ?? [];
            if ($name === '') throw new RuntimeException('Enter a class name.');
            $signature = eyUpload('teacher_signature', 'signature');
            if ($action === 'class') {
                $stmt = $db->prepare('INSERT INTO early_years_classes(name,teacher_id,teacher_signature_path) VALUES(?,NULL,?)');
                $stmt->bind_param('ss', $name, $signature); $stmt->execute(); $classId = (int)$db->insert_id; $stmt->close();
            } else {
                $classId = (int)($_POST['class_id'] ?? 0); if (!$classId) throw new RuntimeException('Choose a valid class.');
                if ($signature) { $stmt=$db->prepare('UPDATE early_years_classes SET name=?,teacher_signature_path=? WHERE id=?'); $stmt->bind_param('ssi',$name,$signature,$classId); }
                else { $stmt=$db->prepare('UPDATE early_years_classes SET name=? WHERE id=?'); $stmt->bind_param('si',$name,$classId); }
                $stmt->execute(); $stmt->close();
            }
            eyAssignTeachers($db, $classId, is_array($teacherIds) ? $teacherIds : []);
            $message = $action === 'class' ? 'Early Years class saved.' : 'Early Years class and teacher assignments updated.';
        } elseif ($action === 'family_code') {
            $label = trim($_POST['family_label'] ?? '');
            $result = familyAccessCreateOrReuseCode($db, $label, $userId);
            $message = $result['created'] ? 'Family code created: ' . $result['code'] : 'This family already had a code. The existing code was reused: ' . $result['code'];
        } elseif ($action === 'edit_family_code') {
            $id = (int)($_POST['family_id'] ?? 0); $label = trim($_POST['family_label'] ?? '');
            if ($label === '') throw new RuntimeException('Enter a family name.');
            if (familyAccessFindCodeByLabel($db, $label, $id)) throw new RuntimeException('Another family code already uses this family name. Merge or rename that family first.');
            $code = strtoupper(trim($_POST['access_code'] ?? ''));
            if (!$id || !preg_match('/^(?:FAMAIIS(?:-EY)?-[0-9]+|[A-Z0-9]+(?:-[A-Z0-9]+)*-FAMAIIS-FAMILY-[0-9]+)$/', $code)) throw new RuntimeException('Use a valid family code format.');
            $stmt = $db->prepare('UPDATE early_years_family_codes SET access_code=?,family_label=? WHERE id=?');
            $stmt->bind_param('ssi',$code,$label,$id); $stmt->execute(); $stmt->close(); $message = 'Family code updated.';
        } elseif ($action === 'delete_family_code') {
            $id = (int)($_POST['family_id'] ?? 0);
            if (!$id) throw new RuntimeException('Choose a valid family code.');
            $stmt = $db->prepare('DELETE FROM early_years_family_codes WHERE id=?');
            $stmt->bind_param('i',$id); $stmt->execute(); $stmt->close(); $message = 'Family code deleted. Pupils and reports remain in the school records.';
        } elseif ($action === 'report_visibility') {
            $classId=(int)($_POST['visibility_class_id']??0);
            $check=$db->prepare('SELECT id FROM early_years_classes WHERE id=?');$check->bind_param('i',$classId);$check->execute();$valid=(bool)$check->get_result()->fetch_row();$check->close();
            if(!$valid) throw new RuntimeException('Choose a valid Early Years class.');
            earlyYearsSaveVisibilitySettings($db,$classId,$userId,is_array($_POST['visibility']??null)?$_POST['visibility']:[]);
            $message='Report visibility settings saved for this class.';
        } elseif ($action === 'term_setting') {
            $sessionId=(int)($_POST['session_id']??0); $term=(int)($_POST['term']??0); $next=trim($_POST['next_term_begins']??'') ?: null;
            if (!$sessionId || $term<1 || $term>3 || ($next && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$next))) throw new RuntimeException('Choose a valid session, term, and next-term date.');
            $stmt=$db->prepare('INSERT INTO early_years_term_settings(session_id,term,next_term_begins,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE next_term_begins=VALUES(next_term_begins),updated_by=VALUES(updated_by)');
            $stmt->bind_param('iisi',$sessionId,$term,$next,$userId); $stmt->execute(); $stmt->close(); $message='Next term date saved.';
        } elseif ($action === 'school_settings') {
            $headId=(int)($_POST['head_user_id']??0); $stmt=$db->prepare('SELECT full_name FROM users WHERE id=?'); $stmt->bind_param('i',$headId); $stmt->execute(); $headName=(string)($stmt->get_result()->fetch_assoc()['full_name']??''); $stmt->close();
            if (!$headId || !$headName) throw new RuntimeException('Select an existing CBT user as Head of School.');
            $signature=eyUpload('head_signature','signature');
            $stmt=$db->prepare('INSERT INTO early_years_school_settings(id,head_user_id,head_name,head_signature_path,updated_by) VALUES(1,?,?,?,?) ON DUPLICATE KEY UPDATE head_user_id=VALUES(head_user_id),head_name=VALUES(head_name),head_signature_path=COALESCE(VALUES(head_signature_path),head_signature_path),updated_by=VALUES(updated_by)');
            $stmt->bind_param('issi',$headId,$headName,$signature,$userId); $stmt->execute(); $stmt->close(); $message='Head of School details saved.';
        } elseif ($action === 'bulk_students') {
            $classId=(int)($_POST['class_id']??0); $familyId=(int)($_POST['family_id']??0);
            $names=$_POST['full_name']??[]; $admissions=$_POST['admission_number']??[]; $dates=$_POST['date_of_birth']??[]; $genders=$_POST['gender']??[];
            if (!$classId || !is_array($names)) throw new RuntimeException('Choose a class and enter at least one pupil name.');
            $rows=[];
            foreach ($names as $i=>$rawName) {
                $name=trim((string)$rawName); $admission=trim((string)($admissions[$i]??'')); $dob=trim((string)($dates[$i]??'')) ?: null; $gender=trim((string)($genders[$i]??''));
                $gender=$gender==='M'?'Male':($gender==='F'?'Female':$gender);
                if ($name==='') { if ($admission!=='' || $dob || $gender!=='') throw new RuntimeException('Enter a name for every pupil row that has other details.'); continue; }
                $rows[]=[$i,$name,$admission,$dob,$gender];
            }
            if (!$rows) throw new RuntimeException('Enter at least one pupil name.');
            eyEnsureUniquePupilNames($db, $classId, array_column($rows, 1));
            $db->begin_transaction();
            try {
                $insert=$db->prepare('INSERT INTO early_years_students(class_id,full_name,admission_number,date_of_birth,gender,passport_path) VALUES(?,?,?,?,?,?)');
                $linkEy=$familyId?$db->prepare('INSERT IGNORE INTO early_years_family_students(family_id,student_id) VALUES(?,?)'):null;
                $linkFamily=$familyId?$db->prepare("INSERT IGNORE INTO family_student_links(family_id,student_type,student_id) VALUES(?,'early_years',?)"):null;
                foreach($rows as [$rowIndex,$name,$admission,$dob,$gender]) {
                    $photo=eyUploadRow('pupil_photo',$rowIndex,'pupil');
                    $insert->bind_param('isssss',$classId,$name,$admission,$dob,$gender,$photo); $insert->execute(); $studentId=(int)$db->insert_id;
                    if($familyId){$linkEy->bind_param('ii',$familyId,$studentId);$linkEy->execute();$linkFamily->bind_param('ii',$familyId,$studentId);$linkFamily->execute();}
                }
                $insert->close(); if($linkEy)$linkEy->close(); if($linkFamily)$linkFamily->close();
                $db->commit(); $message=count($rows).' pupils registered successfully.';
            } catch(Throwable $e) { $db->rollback(); throw $e; }
        } elseif ($action === 'bulk_photo_upload') {
            $classId=(int)($_POST['class_id']??0); $files=$_FILES['bulk_pupil_photos']??null;
            if(!$classId||!is_array($files)||!isset($files['error'])||!is_array($files['error'])) throw new RuntimeException('Choose a class and select at least one pupil photo.');
            $valid=[]; $check=$db->prepare('SELECT id FROM early_years_students WHERE class_id=?'); $check->bind_param('i',$classId); $check->execute(); $checkResult=$check->get_result(); while($row=$checkResult->fetch_assoc())$valid[(int)$row['id']]=true; $check->close();
            $photoByStudent=[];
            foreach($files['error'] as $fileIndex=>$uploadError) {
                if($uploadError===UPLOAD_ERR_NO_FILE) continue;
                $filename=basename((string)($files['name'][$fileIndex]??'')); $studentId=(int)pathinfo($filename,PATHINFO_FILENAME);
                if(!$studentId||empty($valid[$studentId])) throw new RuntimeException('Each photo filename must be a pupil ID from this class (for example, 42 or 42.png).');
                if(isset($photoByStudent[$studentId])) throw new RuntimeException('Only one replacement photo can be selected for each pupil.');
                $photoByStudent[$studentId]=eyUploadRow('bulk_pupil_photos',(int)$fileIndex,'pupil');
                $createdBulkPhotoPaths[]=dirname(__DIR__).'/'.$photoByStudent[$studentId];
            }
            if(!$photoByStudent) throw new RuntimeException('Select at least one pupil photo.');
            $db->begin_transaction();
            try {
                $updatePhoto=$db->prepare('UPDATE early_years_students SET passport_path=? WHERE id=? AND class_id=?');
                foreach($photoByStudent as $studentId=>$photo) { $updatePhoto->bind_param('sii',$photo,$studentId,$classId); $updatePhoto->execute(); }
                $updatePhoto->close(); $db->commit(); $message=count($photoByStudent).' pupil photos uploaded successfully.'; $createdBulkPhotoPaths=[];
            } catch(Throwable $e) { $db->rollback(); throw $e; }
        } elseif ($action === 'bulk_edit_students') {
            $classId=(int)($_POST['class_id']??0); $ids=$_POST['student_ids']??[]; $names=$_POST['full_names']??[]; $admissions=$_POST['admission_numbers']??[]; $dates=$_POST['date_of_births']??[]; $genders=$_POST['genders']??[]; $familyIds=$_POST['family_ids']??[];
            if(!$classId || !is_array($ids) || !$ids) throw new RuntimeException('Choose a class with pupils to edit.');
            $valid=[]; $check=$db->prepare('SELECT id FROM early_years_students WHERE class_id=?'); $check->bind_param('i',$classId); $check->execute(); $checkResult=$check->get_result(); while($row=$checkResult->fetch_assoc())$valid[(int)$row['id']]=true; $check->close();
            if (count($names) !== count($ids)) throw new RuntimeException('Refresh the page and try saving the class again.');
            eyEnsureUniquePupilNames($db, $classId, array_map('trim', $names), array_map('intval', $ids));
            $db->begin_transaction();
            try {
                $update=$db->prepare('UPDATE early_years_students SET full_name=?,admission_number=?,date_of_birth=?,gender=? WHERE id=? AND class_id=?');
                $deleteEy=$db->prepare('DELETE FROM early_years_family_students WHERE student_id=?');
                $deleteLinks=$db->prepare("DELETE FROM family_student_links WHERE student_type='early_years' AND student_id=?");
                $insertEy=$db->prepare('INSERT IGNORE INTO early_years_family_students(family_id,student_id) VALUES(?,?)');
                $insertLinks=$db->prepare("INSERT IGNORE INTO family_student_links(family_id,student_type,student_id) VALUES(?,'early_years',?)");
                foreach($ids as $i=>$rawId) {
                    $studentId=(int)$rawId; if(!$studentId || empty($valid[$studentId])) throw new RuntimeException('One or more pupils are no longer in the selected class. Refresh and try again.');
                    $name=trim((string)($names[$i]??'')); if($name==='') throw new RuntimeException('Pupil names cannot be blank.');
                    $admission=trim((string)($admissions[$i]??'')); $dob=trim((string)($dates[$i]??''))?:null; $gender=trim((string)($genders[$i]??'')); $familyId=(int)($familyIds[$i]??0);
                    if($gender==='M')$gender='Male';elseif($gender==='F')$gender='Female';
                    $update->bind_param('ssssii',$name,$admission,$dob,$gender,$studentId,$classId); $update->execute();
                    $deleteEy->bind_param('i',$studentId);$deleteEy->execute();$deleteLinks->bind_param('i',$studentId);$deleteLinks->execute();
                    if($familyId){$insertEy->bind_param('ii',$familyId,$studentId);$insertEy->execute();$insertLinks->bind_param('ii',$familyId,$studentId);$insertLinks->execute();}
                }
                $update->close();$deleteEy->close();$deleteLinks->close();$insertEy->close();$insertLinks->close();$db->commit();$message=count($ids).' pupils updated.';
            } catch(Throwable $e) { $db->rollback(); throw $e; }
        } elseif ($action === 'student' || $action === 'edit_student') {
            $classId=(int)($_POST['class_id']??0); $name=trim($_POST['full_name']??''); $admission=trim($_POST['admission_number']??''); $dob=trim($_POST['date_of_birth']??'') ?: null; $gender=trim($_POST['gender']??''); $familyId=(int)($_POST['family_id']??0);
            if (!$classId || !$name) throw new RuntimeException('Choose a class and enter the pupil name.');
            $studentId = $action === 'edit_student' ? (int)($_POST['student_id'] ?? 0) : 0;
            if ($action === 'edit_student' && !$studentId) throw new RuntimeException('Choose a valid pupil.');
            eyEnsureUniquePupilNames($db, $classId, [$name], $studentId ? [$studentId] : []);
            $photo=eyUpload('pupil_photo','pupil');
            if ($action === 'student') {
                $stmt=$db->prepare('INSERT INTO early_years_students(class_id,full_name,admission_number,date_of_birth,gender,passport_path) VALUES(?,?,?,?,?,?)');
                $stmt->bind_param('isssss',$classId,$name,$admission,$dob,$gender,$photo); $stmt->execute(); $studentId=(int)$db->insert_id; $stmt->close();
            } else {
                if ($photo) { $stmt=$db->prepare('UPDATE early_years_students SET class_id=?,full_name=?,admission_number=?,date_of_birth=?,gender=?,passport_path=? WHERE id=?'); $stmt->bind_param('isssssi',$classId,$name,$admission,$dob,$gender,$photo,$studentId); }
                else { $stmt=$db->prepare('UPDATE early_years_students SET class_id=?,full_name=?,admission_number=?,date_of_birth=?,gender=? WHERE id=?'); $stmt->bind_param('issssi',$classId,$name,$admission,$dob,$gender,$studentId); }
                $stmt->execute(); $stmt->close();
                $stmt=$db->prepare('DELETE FROM early_years_family_students WHERE student_id=?'); $stmt->bind_param('i',$studentId); $stmt->execute(); $stmt->close();
                $stmt=$db->prepare("DELETE FROM family_student_links WHERE student_type='early_years' AND student_id=?"); $stmt->bind_param('i',$studentId); $stmt->execute(); $stmt->close();
            }
            if ($familyId) { $stmt=$db->prepare('INSERT IGNORE INTO early_years_family_students(family_id,student_id) VALUES(?,?)'); $stmt->bind_param('ii',$familyId,$studentId); $stmt->execute(); $stmt->close(); $stmt=$db->prepare("INSERT IGNORE INTO family_student_links(family_id,student_type,student_id) VALUES(?,'early_years',?)"); $stmt->bind_param('ii',$familyId,$studentId); $stmt->execute(); $stmt->close(); }
            $message=$action==='student'?'Pupil registered.':'Pupil details updated.';
        } elseif ($action === 'delete_student') {
            $studentId=(int)($_POST['student_id']??0); $stmt=$db->prepare('DELETE FROM early_years_students WHERE id=?'); $stmt->bind_param('i',$studentId); $stmt->execute(); $stmt->close(); $message='Pupil and Early Years reports deleted.';
        }
    } catch (Throwable $e) { foreach($createdBulkPhotoPaths as $photoPath) if(is_file($photoPath)) unlink($photoPath); $createdBulkPhotoPaths=[]; $message=$e instanceof mysqli_sql_exception ? 'Could not save. Check for duplicate class names or family assignments.' : $e->getMessage(); }
}

$schoolSettings=$db->query('SELECT head_user_id,head_name,head_signature_path FROM early_years_school_settings WHERE id=1')->fetch_assoc() ?: ['head_user_id'=>0,'head_name'=>'','head_signature_path'=>''];
$headUsers=$db->query('SELECT id,full_name,role FROM users ORDER BY full_name')->fetch_all(MYSQLI_ASSOC);
$teachers=$db->query("SELECT id,full_name,role FROM users WHERE role IN ('teacher','admin_teacher','admin') ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$classes=$db->query('SELECT c.id,c.name,c.teacher_signature_path,(SELECT COUNT(*) FROM early_years_students s WHERE s.class_id=c.id) student_count FROM early_years_classes c ORDER BY c.name')->fetch_all(MYSQLI_ASSOC);
$classTeachers=[]; $rs=$db->query('SELECT class_id,teacher_id FROM early_years_class_teachers'); while($r=$rs->fetch_assoc()) $classTeachers[(int)$r['class_id']][]=(int)$r['teacher_id'];
$familyCodes=$db->query('SELECT fc.id,fc.access_code,fc.family_label,(SELECT COUNT(*) FROM early_years_family_students fs WHERE fs.family_id=fc.id) pupil_count FROM early_years_family_codes fc ORDER BY fc.id DESC')->fetch_all(MYSQLI_ASSOC);
$students=$db->query('SELECT s.*,c.name class_name,(SELECT fs.family_id FROM early_years_family_students fs WHERE fs.student_id=s.id LIMIT 1) family_id FROM early_years_students s JOIN early_years_classes c ON c.id=s.class_id ORDER BY c.name,s.full_name')->fetch_all(MYSQLI_ASSOC);
$pupilListClassId=(int)($_GET['pupil_list_class_id']??0); $listedStudents=$pupilListClassId?array_values(array_filter($students,static fn($pupil)=>(int)$pupil['class_id']===$pupilListClassId)):$students;
$bulkEditClassId=(int)($_POST['class_id']??$_GET['bulk_edit_class_id']??0); $classStudents=array_values(array_filter($students,static fn($student)=>(int)$student['class_id']===$bulkEditClassId));
$selectedSession=(int)($_REQUEST['session_id']??0); if(!$selectedSession) foreach($sessions as $x) if((int)$x['is_current']) {$selectedSession=(int)$x['id'];break;} if(!$selectedSession&&$sessions)$selectedSession=(int)$sessions[0]['id'];
$selectedTerm=max(1,min(3,(int)($_REQUEST['term']??1))); $action = (string)($_POST['action'] ?? ''); $requestedTab=(string)($_GET['tab']??''); $activeTab = match ($action) { 'family_code','edit_family_code','delete_family_code' => 'family', 'class','edit_class' => 'class_create', 'student','bulk_students' => 'pupil_add', 'edit_student','delete_student' => 'pupil_list', 'bulk_edit_students','bulk_photo_upload' => 'bulk_edit', 'report_visibility' => 'visibility', 'term_setting','school_settings' => 'settings', default => in_array($requestedTab,['family','class_create','pupil_add','class_list','bulk_edit','pupil_list','settings','visibility'],true)?$requestedTab:'family' }; $nextTerm=''; if($selectedSession){$stmt=$db->prepare('SELECT next_term_begins FROM early_years_term_settings WHERE session_id=? AND term=?');$stmt->bind_param('ii',$selectedSession,$selectedTerm);$stmt->execute();$nextTerm=$stmt->get_result()->fetch_assoc()['next_term_begins']??'';$stmt->close();}
$visibilityClassId=(int)($_POST['visibility_class_id']??$_GET['visibility_class_id']??0);if(!$visibilityClassId&&$classes)$visibilityClassId=(int)$classes[0]['id'];$visibilitySettings=$visibilityClassId?earlyYearsVisibilitySettings($db,$visibilityClassId):[];$visibilityCatalog=earlyYearsReportVisibilityCatalog();
include '../includes/header.php';
?>
<style>.ey-edit-form{min-width:300px;max-width:420px;padding:1rem;background:#f6f9fc;border:1px solid #d9e3ee;border-radius:12px}.ey-teacher-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.4rem}.ey-code{font-family:monospace;font-size:1.1rem;font-weight:700;letter-spacing:.08em}.ey-header-actions{display:flex;align-items:center;gap:.55rem}.ey-action{display:inline-flex;align-items:center;gap:.5rem;padding:.55rem .85rem;border:1px solid #d8e2ef;border-radius:10px;background:#fff;color:#244a73;text-decoration:none;font-size:.9rem;font-weight:600;box-shadow:0 2px 8px rgba(24,55,86,.06);transition:all .15s ease}.ey-action:hover{transform:translateY(-1px);box-shadow:0 5px 14px rgba(24,55,86,.12);color:#123f76}.ey-action-reports{background:#1558a6;border-color:#1558a6;color:#fff}.ey-action-reports:hover{background:#104984;color:#fff}.ey-pupil-filter{border:1px solid #e5ebf4;border-radius:14px;background:linear-gradient(120deg,#fff,#f8fbff)}.ey-pupil-table-wrap{overflow:hidden;border:1px solid #e5ebf4;border-radius:15px;background:#fff;box-shadow:0 7px 20px rgba(30,55,90,.05)}.ey-pupil-table thead th{padding:.85rem .75rem;background:#f4f7fc;color:#52647d;font-size:.76rem;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap}.ey-pupil-table tbody td{padding:.75rem}.ey-pupil-table tbody tr:last-child td{border-bottom:0}.ey-pupil-table{min-width:760px}.ey-bulk-student-table{table-layout:fixed;min-width:760px}.ey-bulk-student-table th,.ey-bulk-student-table td{vertical-align:top}.ey-bulk-student-table input[name="gender[]"]{min-width:0;padding-left:.4rem;padding-right:.4rem}@media(max-width:576px){.ey-header-actions{width:100%}.ey-action{flex:1;justify-content:center}}</style>
<main class="container py-4">
<header class="ey-page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3"><div><div class="small text-uppercase text-primary fw-bold">Early Years · shared school, sessions and terms</div><h1 class="h3">Early Years administration</h1><p class="text-muted">Manage pupils, family access codes, class teachers and report settings.</p></div><div class="ey-header-actions"><a class="ey-action ey-action-print" href="early_years_pupil_list.php" title="Print Early Years pupil list"><i class="fas fa-print" aria-hidden="true"></i><span>Print pupils</span></a><a class="ey-action ey-action-reports" href="../teacher/early_years.php" title="Open Early Years report entry"><i class="fas fa-clipboard-check" aria-hidden="true"></i><span>Enter reports</span></a><a class="ey-action ey-action-reports" href="early_years_reviews.php" title="Review and release Early Years reports"><i class="fas fa-file-circle-check" aria-hidden="true"></i><span>Review reports</span></a></div></header>
<?php if($message):?><div class="alert alert-info"><?=htmlspecialchars($message)?></div><?php endif;?>
<style>
.ey-admin-tabs{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.45rem;padding:.5rem;margin:1rem 0;border:1px solid #e1e9f4;border-radius:15px;background:linear-gradient(130deg,#f8fbff,#edf4ff);box-shadow:0 6px 18px rgba(30,60,100,.06)}
.ey-admin-tabs .nav-item{min-width:0}
.ey-admin-tabs .nav-link{display:flex;min-height:46px;align-items:center;justify-content:flex-start;gap:.5rem;padding:.55rem .7rem;border:0;border-radius:10px;color:#53647d;font-size:.84rem;font-weight:700;line-height:1.2;text-align:left;transition:all .18s ease}
.ey-admin-tabs .nav-link i{color:#3470ca}.ey-admin-tabs .nav-link:hover{background:#fff;color:#174c9b;transform:translateY(-1px)}
.ey-admin-tabs .nav-link.active{color:#fff;background:linear-gradient(120deg,#2463c5,#4b86e8);box-shadow:0 7px 18px rgba(36,99,197,.22)}.ey-admin-tabs .nav-link.active i{color:#fff}
.ey-admin-panel{padding-top:.25rem;animation:eyPanelIn .2s ease-out}@keyframes eyPanelIn{from{opacity:.55;transform:translateY(4px)}to{opacity:1;transform:translateY(0)}}
@media(max-width:991px){.ey-admin-tabs{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:575px){.ey-admin-tabs{grid-template-columns:repeat(2,minmax(0,1fr));gap:.35rem;padding:.4rem}.ey-admin-tabs .nav-link{min-height:42px;font-size:.78rem;padding:.5rem}.ey-admin-tabs .nav-link i{width:1rem;text-align:center}}
@media(prefers-reduced-motion:reduce){.ey-admin-tabs .nav-link,.ey-admin-panel{animation:none;transition:none}}
</style>
<ul class="nav nav-pills nav-fill ey-admin-tabs" role="tablist" aria-label="Early Years administration">
<li class="nav-item"><button class="nav-link <?=$activeTab==='family'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-family" type="button" role="tab"><i class="fas fa-key"></i> Family access codes</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='class_create'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-class-create" type="button" role="tab"><i class="fas fa-chalkboard"></i> Create Early Years class</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='pupil_add'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-pupil-add" type="button" role="tab"><i class="fas fa-child"></i> Add Early Years pupil</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='class_list'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-class-list" type="button" role="tab"><i class="fas fa-users-gear"></i> Classes and assigned teachers</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='bulk_edit'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-bulk-edit" type="button" role="tab"><i class="fas fa-user-pen"></i> Edit pupils by class</button></li><li class="nav-item"><button class="nav-link <?=$activeTab==='pupil_list'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-pupil-list" type="button" role="tab"><i class="fas fa-address-book"></i> Early Years pupils</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='settings'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-settings" type="button" role="tab"><i class="fas fa-sliders"></i> Report settings</button></li>
<li class="nav-item"><button class="nav-link <?=$activeTab==='visibility'?'active':''?>" data-bs-toggle="tab" data-bs-target="#ey-tab-visibility" type="button" role="tab"><i class="fas fa-eye-slash"></i> Report visibility</button></li>
</ul>
<div class="tab-content">
<div class="tab-pane fade ey-admin-panel <?=$activeTab==='family'?'show active':''?>" id="ey-tab-family" role="tabpanel"><section class="card card-body mb-4" id="ey-family-codes"><div class="d-flex justify-content-between align-items-center gap-2"><h2 class="h5 mb-0">Family access codes</h2><button type="button" class="ey-action no-print" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i><span>Print family codes</span></button></div><p class="text-muted mt-2 no-print">A family code can be linked to pupils across all school sections. <a href="family_access.php">Manage links for all students</a>.</p><form method="post" class="row g-2 align-items-end mb-3 no-print"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="family_code"><div class="col-md-6"><label class="form-label">Family label (required)</label><input name="family_label" class="form-control" placeholder="e.g. Adewale family" required></div><div class="col-md-3"><button class="btn btn-primary">Generate family code</button></div></form><div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr><th>Family name</th><th>Access code</th><th>Linked pupils</th><th class="no-print"></th></tr></thead><tbody><?php foreach($familyCodes as $fc):?><tr><td><?=htmlspecialchars($fc['family_label']?:'Family')?></td><td class="ey-code"><?=htmlspecialchars($fc['access_code'])?></td><td><?=$fc['pupil_count']?></td><td class="no-print"><details><summary class="btn btn-sm btn-outline-primary">Edit code</summary><form method="post" class="ey-edit-form mt-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="edit_family_code"><input type="hidden" name="family_id" value="<?=$fc['id']?>"><label class="form-label">Family name</label><input class="form-control mb-2" name="family_label" value="<?=htmlspecialchars($fc['family_label']??'')?>" required><label class="form-label">Access code</label><input class="form-control mb-2 text-uppercase" name="access_code" value="<?=htmlspecialchars($fc['access_code'])?>" pattern="(?:FAMAIIS(?:-EY)?-[0-9]+|[A-Z0-9]+(?:-[A-Z0-9]+)*-FAMAIIS-FAMILY-[0-9]+)" required><button class="btn btn-sm btn-primary">Save family name and code</button></form></details><form method="post" class="mt-1" data-confirm="Delete this family code? Linked pupils will lose family access, but pupil records and reports will remain."><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="delete_family_code"><input type="hidden" name="family_id" value="<?=$fc['id']?>"><button class="btn btn-sm btn-outline-danger">Delete code</button></form></td></tr><?php endforeach;?></tbody></table></div></section>
</section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='class_create'?'show active':''?>" id="ey-tab-class-create" role="tabpanel"><section class="card card-body mb-4"><h2 class="h5">Create Early Years class</h2><form method="post" enctype="multipart/form-data" class="row g-3"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="class"><div class="col-md-5"><label class="form-label">Class name</label><input class="form-control" name="name" placeholder="Nursery 1" required></div><div class="col-md-7"><label class="form-label">Assign teachers (select all that apply)</label><div class="ey-teacher-options"><?php foreach($teachers as $t):?><label class="form-check border rounded p-2 ps-5"><input class="form-check-input" type="checkbox" name="teacher_ids[]" value="<?=$t['id']?>"><span class="form-check-label"><?=htmlspecialchars($t['full_name'])?> <small class="text-muted">(<?=htmlspecialchars($t['role'])?>)</small></span></label><?php endforeach;?></div></div><div class="col-md-6"><label class="form-label">Class teacher signature image (optional)</label><input class="form-control" type="file" name="teacher_signature" accept="image/jpeg,image/png,image/webp"></div><div class="col-md-3 align-self-end"><button class="btn btn-outline-primary">Save class</button></div></form></section>
</section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='visibility'?'show active':''?>" id="ey-tab-visibility" role="tabpanel"><section class="card card-body mb-4"><h2 class="h5">Control report visibility by class</h2><p class="text-muted">Turn headings, learning content, and scores on or off independently. Hidden items are removed from teacher entry and pupil reports. Saved values are kept when hidden.</p><form method="post"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="report_visibility"><div class="row g-2 align-items-end mb-3"><div class="col-md-5"><label class="form-label">Class</label><select class="form-select" name="visibility_class_id" onchange="window.location='early_years.php?tab=visibility&visibility_class_id='+this.value" required><?php foreach($classes as $c):?><option value="<?=$c['id']?>" <?=$visibilityClassId===(int)$c['id']?'selected':''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select></div><div class="col-md-7 small text-muted">Settings apply to every pupil in the selected class.</div></div><?php foreach($visibilityCatalog as $reportType=>$sections):?><h3 class="h6 mt-4"><?=$reportType==='end_term'?'End of term report':'Half-term report'?></h3><?php foreach($sections as $section=>$definition):?><div class="border rounded p-3 mb-2"><div class="fw-semibold mb-2"><?=htmlspecialchars($section)?></div><div class="d-flex flex-wrap gap-3"><?php foreach(['heading'=>'Show heading','content'=>$reportType==='half_term'?'Show rating content':'Show learning content'] as $kind=>$label):?><label class="form-check"><input class="form-check-input" type="checkbox" name="visibility[<?=htmlspecialchars($reportType)?>][<?=earlyYearsVisibilitySectionKey($reportType,$section)?>][<?=$kind?>]" value="1" <?=earlyYearsVisibilityAllows($visibilitySettings,$reportType,$section,$kind)?'checked':''?>> <span class="form-check-label"><?=$label?></span></label><?php endforeach;?><?php if($definition['scores']):?><label class="form-check"><input class="form-check-input" type="checkbox" name="visibility[<?=htmlspecialchars($reportType)?>][<?=earlyYearsVisibilitySectionKey($reportType,$section)?>][scores]" value="1" <?=earlyYearsVisibilityAllows($visibilitySettings,$reportType,$section,'scores')?'checked':''?>> <span class="form-check-label">Show scores</span></label><?php endif;?></div></div><?php endforeach;endforeach;?><button class="btn btn-primary mt-2">Save visibility settings</button></form></section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='settings'?'show active':''?>" id="ey-tab-settings" role="tabpanel"><section class="card card-body mb-4"><h2 class="h5">Next term begins</h2><form method="post" class="row g-3 align-items-end"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="term_setting"><div class="col-md-4"><label class="form-label">Academic session</label><select class="form-select" name="session_id" required><?php foreach($sessions as $x):?><option value="<?=$x['id']?>" <?=$selectedSession===(int)$x['id']?'selected':''?>><?=htmlspecialchars($x['name'])?></option><?php endforeach;?></select></div><div class="col-md-3"><label class="form-label">Term</label><select class="form-select" name="term"><?php for($t=1;$t<=3;$t++):?><option value="<?=$t?>" <?=$selectedTerm===$t?'selected':''?>><?=htmlspecialchars(termLabel($t))?></option><?php endfor;?></select></div><div class="col-md-3"><label class="form-label">Next term begins</label><input class="form-control" type="date" name="next_term_begins" value="<?=htmlspecialchars($nextTerm)?>"></div><div class="col-md-2"><button class="btn btn-primary w-100">Save date</button></div></form></section>
<section class="card card-body mb-4"><h2 class="h5">Head of School</h2><form method="post" enctype="multipart/form-data" class="row g-3 align-items-end"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="school_settings"><div class="col-md-5"><label class="form-label">Select existing CBT user</label><select class="form-select" name="head_user_id" required><option value="">Choose a user</option><?php foreach($headUsers as $u):?><option value="<?=$u['id']?>" <?=$schoolSettings['head_user_id']==$u['id']?'selected':''?>><?=htmlspecialchars($u['full_name'])?> (<?=htmlspecialchars($u['role'])?>)</option><?php endforeach;?></select></div><div class="col-md-5"><label class="form-label">Signature image</label><input class="form-control" type="file" name="head_signature" accept="image/jpeg,image/png,image/webp"></div><div class="col-md-2"><button class="btn btn-primary w-100">Save</button></div></form></section>
</section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='pupil_add'?'show active':''?>" id="ey-tab-pupil-add" role="tabpanel"><section class="card card-body mb-4"><h2 class="h5">Add Early Years pupil</h2><form method="post" enctype="multipart/form-data" class="row g-3"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="student"><div class="col-md-6"><label class="form-label">Full name</label><input class="form-control" name="full_name" required></div><div class="col-md-6"><label class="form-label">Class</label><select class="form-select" name="class_id" required><?php foreach($classes as $c):?><option value="<?=$c['id']?>"><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select></div><div class="col-md-4"><label class="form-label">Admission number</label><input class="form-control" name="admission_number"></div><div class="col-md-4"><label class="form-label">Date of birth</label><input class="form-control" type="date" name="date_of_birth"></div><div class="col-md-4"><label class="form-label">Gender</label><input class="form-control" name="gender"></div><div class="col-md-6"><label class="form-label">Family code (optional)</label><select class="form-select" name="family_id"><option value="0">No family code selected</option><?php foreach($familyCodes as $fc):?><option value="<?=$fc['id']?>"><?=htmlspecialchars(($fc['family_label']?:'Family').' · '.$fc['access_code'])?></option><?php endforeach;?></select></div><div class="col-md-6"><label class="form-label">Pupil photo</label><input class="form-control" type="file" name="pupil_photo" accept="image/jpeg,image/png,image/webp"></div><div class="col-12 text-end"><button class="btn btn-primary">Add pupil</button></div></form></section>
<section class="card card-body mb-4"><h2 class="h5">Register multiple pupils</h2><p class="text-muted">Add several pupils to the same class and, optionally, link them to one family code.</p><form method="post" class="ey-bulk-student-form"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="bulk_students"><div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label">Class</label><select class="form-select" name="class_id" required><?php foreach($classes as $c):?><option value="<?=$c['id']?>"><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select></div><div class="col-md-6"><label class="form-label">Family code (optional, shared by these pupils)</label><select class="form-select" name="family_id"><option value="0">No family code</option><?php foreach($familyCodes as $fc):?><option value="<?=$fc['id']?>"><?=htmlspecialchars(($fc['family_label']?:'Family').' · '.$fc['access_code'])?></option><?php endforeach;?></select></div></div><div class="table-responsive"><table class="table table-bordered align-middle ey-bulk-student-table"><colgroup><col style="width:32%"><col style="width:18%"><col style="width:16%"><col style="width:8%"><col style="width:16%"><col style="width:10%"></colgroup><thead><tr><th>Pupil name</th><th>Admission number</th><th>Date of birth</th><th>Gender</th><th>Photo (optional)</th><th></th></tr></thead><tbody id="ey-bulk-student-rows"><tr><td><input class="form-control" name="full_name[]" required></td><td><input class="form-control" name="admission_number[]"></td><td><input class="form-control" type="date" name="date_of_birth[]"></td><td><input type="hidden" name="gender[]" value=""><div class="btn-group btn-group-sm" role="group" aria-label="Gender"><input type="radio" class="btn-check ey-gender-choice" name="gender-choice-0" id="ey-gender-0-m" value="M" autocomplete="off"><label class="btn btn-outline-primary" for="ey-gender-0-m" title="Male">M</label><input type="radio" class="btn-check ey-gender-choice" name="gender-choice-0" id="ey-gender-0-f" value="F" autocomplete="off"><label class="btn btn-outline-primary" for="ey-gender-0-f" title="Female">F</label></div></td><td><input class="form-control form-control-sm" type="file" name="pupil_photo[]" accept="image/jpeg,image/png,image/webp"><img class="ey-photo-preview mt-2" alt="Selected pupil photo preview" hidden style="max-width:100%;max-height:70px;object-fit:cover;border-radius:6px"></td><td><button type="button" class="btn btn-outline-danger btn-sm ey-remove-student-row" aria-label="Remove pupil row">Remove</button></td></tr></tbody></table></div><div class="d-flex justify-content-between flex-wrap gap-2"><button type="button" class="btn btn-outline-primary" id="ey-add-student-row"><i class="fas fa-plus me-1"></i>Add another pupil</button><button class="btn btn-primary">Register pupils</button></div></form></section></section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='class_list'?'show active':''?>" id="ey-tab-class-list" role="tabpanel"><section class="mb-4"><h2 class="h5">Classes and assigned teachers</h2><div class="table-responsive"><table class="table table-bordered align-middle"><thead><tr><th>Class</th><th>Teachers</th><th>Pupils</th><th>Actions</th></tr></thead><tbody><?php foreach($classes as $c):?><tr><td><?=htmlspecialchars($c['name'])?></td><td><?php $assigned=array_values(array_filter($teachers,fn($t)=>in_array((int)$t['id'],$classTeachers[(int)$c['id']]??[],true)));echo $assigned?htmlspecialchars(implode(', ',array_column($assigned,'full_name'))):'Not assigned';?></td><td><?=$c['student_count']?></td><td><details><summary class="btn btn-sm btn-outline-primary">Edit class</summary><form method="post" enctype="multipart/form-data" class="ey-edit-form mt-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="edit_class"><input type="hidden" name="class_id" value="<?=$c['id']?>"><label class="form-label">Class name</label><input class="form-control mb-2" name="name" value="<?=htmlspecialchars($c['name'])?>" required><label class="form-label">Assigned teachers</label><div class="ey-teacher-options"><?php foreach($teachers as $t):?><label class="form-check border rounded p-2 ps-5"><input class="form-check-input" type="checkbox" name="teacher_ids[]" value="<?=$t['id']?>" <?=in_array((int)$t['id'],$classTeachers[(int)$c['id']]??[],true)?'checked':''?>><span class="form-check-label"><?=htmlspecialchars($t['full_name'])?></span></label><?php endforeach;?></div><label class="form-label mt-2">Replace signature (optional)</label><input class="form-control mb-2" type="file" name="teacher_signature" accept="image/jpeg,image/png,image/webp"><button class="btn btn-sm btn-primary mt-2">Save class</button></form></details></td></tr><?php endforeach;?></tbody></table></div></section>
</section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='bulk_edit'?'show active':''?>" id="ey-tab-bulk-edit" role="tabpanel"><section><h2 class="h5">Edit pupils by class</h2><form method="get" class="row g-2 align-items-end mb-3"><input type="hidden" name="tab" value="bulk_edit"><div class="col-md-5"><label class="form-label">Choose a class to edit multiple pupils</label><select class="form-select" name="bulk_edit_class_id"><option value="0">Select class</option><?php foreach($classes as $c):?><option value="<?=$c['id']?>" <?=$bulkEditClassId===(int)$c['id']?'selected':''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select></div><div class="col-md-2"><button class="btn btn-outline-primary">Load class</button></div></form><?php if($bulkEditClassId):?><?php if($classStudents):?>
<form method="post" enctype="multipart/form-data" class="card card-body border-primary-subtle mb-3"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="bulk_photo_upload"><input type="hidden" name="class_id" value="<?=$bulkEditClassId?>"><input type="hidden" name="tab" value="bulk_edit"><strong>Upload multiple pupil photos</strong><p class="form-text mt-1 mb-2">Use the pupil ID displayed beside each name as the image filename, with or without an extension (for example, <code>42</code>, <code>42.jpg</code> or <code>42.webp</code>). The image format is detected automatically.</p><div class="d-flex flex-wrap align-items-center gap-2 mb-3"><?php foreach($classStudents as $pupil):?><span class="badge text-bg-light border text-dark">ID <?= (int)$pupil["id"] ?></span><?php endforeach;?></div><div class="d-flex flex-wrap align-items-center gap-2"><input class="form-control form-control-sm" style="max-width:360px" type="file" name="bulk_pupil_photos[]" accept="image/*" multiple required aria-label="Choose multiple pupil photos"><button class="btn btn-success btn-sm"><i class="fas fa-cloud-arrow-up me-1"></i>Upload all</button></div><small class="form-text">Supported formats: JPG, PNG, GIF, WebP, BMP, AVIF and TIFF. Photos are assigned by pupil ID.</small></form><form method="post" class="card card-body mb-4"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="bulk_edit_students"><input type="hidden" name="class_id" value="<?=$bulkEditClassId?>"><h3 class="h6">Edit pupils in <?=htmlspecialchars($classStudents[0]['class_name'])?></h3><div class="table-responsive"><table class="table table-sm table-bordered align-middle"><thead><tr><th>Name</th><th>Admission number</th><th>Date of birth</th><th>Gender</th><th>Family code</th></tr></thead><tbody><?php foreach($classStudents as $pupil):?><tr><td><input type="hidden" name="student_ids[]" value="<?=$pupil['id']?>"><div class="small text-muted mb-1">ID <?=$pupil['id']?></div><input class="form-control" name="full_names[]" value="<?=htmlspecialchars($pupil['full_name'])?>" required></td><td><input class="form-control" name="admission_numbers[]" value="<?=htmlspecialchars($pupil['admission_number']??'')?>"></td><td><input class="form-control" type="date" name="date_of_births[]" value="<?=htmlspecialchars($pupil['date_of_birth']??'')?>"></td><td><select class="form-select" name="genders[]"><option value="">—</option><option value="Male" <?=$pupil['gender']==='Male'||$pupil['gender']==='M'?'selected':''?>>M · Male</option><option value="Female" <?=$pupil['gender']==='Female'||$pupil['gender']==='F'?'selected':''?>>F · Female</option></select></td><td><select class="form-select" name="family_ids[]"><option value="0">No family code</option><?php foreach($familyCodes as $fc):?><option value="<?=$fc['id']?>" <?=$pupil['family_id']==$fc['id']?'selected':''?>><?=htmlspecialchars(($fc['family_label']?:'Family').' · '.$fc['access_code'])?></option><?php endforeach;?></select></td></tr><?php endforeach;?></tbody></table></div><div class="text-end"><button class="btn btn-primary">Save all pupil changes</button></div></form><?php else:?><div class="alert alert-info">No pupils are registered in this class.</div><?php endif;?><?php endif;?></section></div><div class="tab-pane fade ey-admin-panel <?=$activeTab==='pupil_list'?'show active':''?>" id="ey-tab-pupil-list" role="tabpanel"><section class="ey-pupil-list"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><div class="small text-uppercase text-primary fw-bold">Student records</div><h2 class="h5 mb-0">Early Years pupils</h2></div><span class="badge rounded-pill bg-primary-subtle text-primary px-3 py-2"><?=count($listedStudents)?> pupils</span></div><form method="get" class="ey-pupil-filter card card-body mb-3"><input type="hidden" name="tab" value="pupil_list"><div class="row g-2 align-items-end"><div class="col-md-5"><label class="form-label mb-1" for="pupil-list-class">Filter by class</label><select class="form-select" id="pupil-list-class" name="pupil_list_class_id"><option value="0">All classes</option><?php foreach($classes as $c):?><option value="<?=$c['id']?>" <?=$pupilListClassId===(int)$c['id']?'selected':''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select></div><div class="col-auto"><button class="btn btn-primary"><i class="fas fa-filter me-1"></i>Show pupils</button></div><?php if($pupilListClassId):?><div class="col-auto"><a class="btn btn-outline-secondary" href="early_years.php?tab=pupil_list">Clear filter</a></div><?php endif;?></div></form><div class="table-responsive ey-pupil-table-wrap"><table class="table table-hover align-middle mb-0 ey-pupil-table"><thead><tr><th>Photo</th><th>Pupil</th><th>Admission no.</th><th>Class</th><th>DOB</th><th></th></tr></thead><tbody><?php foreach($listedStudents as $s):?><tr><td><?php if($s['passport_path']):?><img src="../<?=htmlspecialchars($s['passport_path'])?>" alt="" style="width:52px;height:60px;object-fit:cover"><?php endif;?></td><td><?=htmlspecialchars($s['full_name'])?></td><td><?=htmlspecialchars($s['admission_number']??'')?></td><td><?=htmlspecialchars($s['class_name'])?></td><td><?=htmlspecialchars($s['date_of_birth']??'')?></td><td><details><summary class="btn btn-sm btn-outline-primary">Edit</summary><form method="post" enctype="multipart/form-data" class="ey-edit-form mt-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="edit_student"><input type="hidden" name="student_id" value="<?=$s['id']?>"><label class="form-label">Name</label><input class="form-control mb-2" name="full_name" value="<?=htmlspecialchars($s['full_name'])?>" required><label class="form-label">Class</label><select class="form-select mb-2" name="class_id"><?php foreach($classes as $c):?><option value="<?=$c['id']?>" <?=$s['class_id']==$c['id']?'selected':''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach;?></select><label class="form-label">Admission number</label><input class="form-control mb-2" name="admission_number" value="<?=htmlspecialchars($s['admission_number']??'')?>"><label class="form-label">Date of birth</label><input class="form-control mb-2" type="date" name="date_of_birth" value="<?=htmlspecialchars($s['date_of_birth']??'')?>"><label class="form-label">Gender</label><input class="form-control mb-2" name="gender" value="<?=htmlspecialchars($s['gender']??'')?>"><label class="form-label">Family access code</label><select class="form-select mb-2" name="family_id"><option value="0">No family code</option><?php foreach($familyCodes as $fc):?><option value="<?=$fc['id']?>" <?=$s['family_id']==$fc['id']?'selected':''?>><?=htmlspecialchars(($fc['family_label']?:'Family').' · '.$fc['access_code'])?></option><?php endforeach;?></select><label class="form-label">Replace pupil photo (optional)</label><input class="form-control mb-2" type="file" name="pupil_photo" accept="image/jpeg,image/png,image/webp"><button class="btn btn-sm btn-primary">Save changes</button></form></details><form method="post" class="mt-1" data-confirm="Delete this pupil and their reports?"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(termResultsCsrfToken())?>"><input type="hidden" name="action" value="delete_student"><input type="hidden" name="student_id" value="<?=$s['id']?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td></tr><?php endforeach;?></tbody></table></div></section>
</section></div></div></main><style>@media print{@page{size:A4 portrait;margin:14mm}body *{visibility:hidden!important}#ey-family-codes,#ey-family-codes *{visibility:visible!important}#ey-family-codes{position:absolute;inset:0;width:100%;border:0!important;box-shadow:none!important}#ey-family-codes .no-print{display:none!important}#ey-family-codes table{width:100%;font-size:12pt}#ey-family-codes td,#ey-family-codes th{padding:8px;border:1px solid #444!important}.ey-code{font-size:14pt!important}}</style><script>
const bulkStudentRows=document.getElementById('ey-bulk-student-rows');
const bulkEditForm=document.querySelector('form input[name="action"][value="bulk_edit_students"]')?.form;
if(bulkEditForm){const heading=bulkEditForm.querySelector('h3');if(heading){const saveRow=document.createElement('div');saveRow.className='text-center mb-3';const saveButton=document.createElement('button');saveButton.type='submit';saveButton.className='btn btn-primary px-4';saveButton.innerHTML='<i class="fas fa-save me-1"></i>Save all pupil changes';saveRow.appendChild(saveButton);heading.insertAdjacentElement('afterend',saveRow);}}
let bulkStudentRowIndex=bulkStudentRows?.rows.length||0;
document.getElementById('ey-add-student-row')?.addEventListener('click',()=>{
 const row=bulkStudentRows.querySelector('tr').cloneNode(true);
 const rowIndex=bulkStudentRowIndex++;
 row.querySelectorAll('input').forEach(input=>{input.removeAttribute('required');if(input.type==='radio')input.checked=false;else input.value='';});
 row.querySelector('input[name="gender[]"]').value='';
 row.querySelectorAll('.ey-gender-choice').forEach(input=>{input.name=`gender-choice-${rowIndex}`;input.id=`ey-gender-${rowIndex}-${input.value.toLowerCase()}`;input.nextElementSibling.htmlFor=input.id;});
 const preview=row.querySelector('.ey-photo-preview');if(preview){preview.src='';preview.hidden=true;}
 bulkStudentRows.appendChild(row);
});
bulkStudentRows?.addEventListener('change',event=>{
 const choice=event.target.closest('.ey-gender-choice');if(choice){choice.closest('td').querySelector('input[name="gender[]"]').value=choice.value;return;}
 const input=event.target.closest('input[type=file][name="pupil_photo[]"]');if(!input)return;
 const preview=input.parentElement.querySelector('.ey-photo-preview');if(!preview)return;
 if(preview.dataset.objectUrl)URL.revokeObjectURL(preview.dataset.objectUrl);
 const file=input.files&&input.files[0];if(!file){preview.hidden=true;preview.removeAttribute('src');delete preview.dataset.objectUrl;return;}
 const objectUrl=URL.createObjectURL(file);preview.dataset.objectUrl=objectUrl;preview.src=objectUrl;preview.hidden=false;
});
bulkStudentRows?.addEventListener('click',event=>{
 const button=event.target.closest('.ey-remove-student-row');if(!button)return;
 if(bulkStudentRows.rows.length>1)button.closest('tr').remove();
 else button.closest('tr').querySelectorAll('input').forEach(input=>input.value='');
});
document.querySelectorAll('.ey-admin-tabs [data-bs-toggle="tab"]').forEach(button=>button.addEventListener('shown.bs.tab',event=>{
 const tab=(event.target.getAttribute('data-bs-target')||'').replace('#ey-tab-','');if(!tab)return;
 const url=new URL(window.location.href);url.searchParams.set('tab',tab);history.replaceState(null,'',url.toString());
}));
</script><?php include '../includes/footer.php';?>
