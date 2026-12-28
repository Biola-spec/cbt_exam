<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/user_identity.php';

requireLogin();
if (getUserRole() !== 'admin') {
    header('Location: ../login.php');
    exit();
}

$mysqli = getDBConnection();
if (!$mysqli) {
    die('<div class="alert alert-danger">Database connection failed.</div>');
}

$republishColumns = $mysqli->query("SHOW COLUMNS FROM exam_republish_log LIKE 'revoked_at'");
if ($republishColumns && !$republishColumns->num_rows) {
    $mysqli->query('ALTER TABLE exam_republish_log ADD COLUMN revoked_at DATETIME NULL DEFAULT NULL');
}
if ($republishColumns) $republishColumns->close();
$activeColumns = $mysqli->query("SHOW COLUMNS FROM users LIKE 'is_active'");
if ($activeColumns && !$activeColumns->num_rows) {
    $mysqli->query('ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role');
}
if ($activeColumns) $activeColumns->close();

// Utility: check if users.class_id exists
function usersHasClassId(mysqli $mysqli): bool {
    $exists = false;
    if ($res = $mysqli->query("SHOW COLUMNS FROM users LIKE 'class_id'")) {
        $exists = $res->num_rows > 0;
        $res->close();
    }
    return $exists;
}

// CSRF helpers
function ensureCsrfToken() {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}
function verifyCsrfToken($token): bool {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)$token);
}



ensureCsrfToken();

$message = $_SESSION['student_management_message'] ?? '';
unset($_SESSION['student_management_message']);
$bulk_password_results = $_SESSION['bulk_generated_passwords'] ?? [];
unset($_SESSION['bulk_generated_passwords']);
$has_class_id = usersHasClassId($mysqli);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_students_active') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['student_management_message'] = 'Invalid session token. Please refresh and try again.';
    } else {
        $submittedIds = $_POST['student_ids'] ?? [];
        $studentIds = is_array($submittedIds)
            ? array_values(array_unique(array_filter(array_map('intval', $submittedIds), static fn($id) => $id > 0)))
            : [];
        $isActive = (int)($_POST['target_status'] ?? -1);
        if (!$studentIds || !in_array($isActive, [0, 1], true)) {
            $_SESSION['student_management_message'] = 'Select one or more students and choose Activate or Deactivate.';
        } else {
            $classFilter = (int)($_POST['class_filter'] ?? 0);
            $sql = "UPDATE users SET is_active=? WHERE id=? AND role='student'" . ($classFilter > 0 ? ' AND class_id=?' : '');
            $stmt = $mysqli->prepare($sql);
            $changed = 0;
            try {
                $mysqli->begin_transaction();
                foreach ($studentIds as $studentId) {
                    if ($classFilter > 0) $stmt->bind_param('iii', $isActive, $studentId, $classFilter);
                    else $stmt->bind_param('ii', $isActive, $studentId);
                    $stmt->execute();
                    $changed += $stmt->affected_rows;
                }
                $mysqli->commit();
                $_SESSION['student_management_message'] = $changed
                    ? $changed . ' student account(s) ' . ($isActive ? 'activated.' : 'deactivated.')
                    : 'The selected student accounts already have that status or are not in the selected class.';
            } catch (Throwable $e) {
                $mysqli->rollback();
                $_SESSION['student_management_message'] = 'Could not update the selected student accounts.';
            }
            $stmt->close();
        }
    }
    $classFilter = (int)($_POST['class_filter'] ?? 0);
    $redirectUrl = 'dashboard.php?tab=students&student_tab=directory&class_filter=' . $classFilter;
    echo '<script>window.location.replace(' . json_encode($redirectUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ');</script>';
    exit();
}

// Save all editable details for the currently selected class in one transaction.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_update_students') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } elseif (!$has_class_id || (int)($_POST['class_filter'] ?? 0) <= 0) {
        $message = 'Select a class before editing its students.';
    } else {
        $bulk_class_id = (int)$_POST['class_filter'];
        $names = $_POST['student_name'] ?? [];
        $emails = $_POST['student_email'] ?? [];
        $admissions = $_POST['student_admission'] ?? [];
        $photo_files = $_FILES['student_photo'] ?? null;
        $bulk_photo_files = $_FILES['student_photos'] ?? null;
        $updates = [];
        $upload_paths = [];
        $error = '';

        if (!is_array($names) || !$names) {
            $error = 'No students were submitted for editing.';
        } else {
            foreach ($names as $student_id => $raw_name) {
                $student_id = (int)$student_id;
                $name = trim((string)$raw_name);
                $email = strtolower(trim((string)($emails[$student_id] ?? '')));
                $admission = trim((string)($admissions[$student_id] ?? ''));
                if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail\.com|famaiis\.sch\.ng)$/i', $email)) {
                    $error = 'Every student needs a name and a valid Gmail or Famaiis school email address.';
                    break;
                }
                $updates[$student_id] = ['name' => $name, 'email' => $email, 'admission' => $admission === '' ? null : $admission];
            }
        }

        // Confirm every submitted record belongs to the selected class, and email addresses stay unique.
        if ($error === '') {
            $verify = $mysqli->prepare("SELECT id FROM users WHERE role = 'student' AND class_id = ? ORDER BY id");
            if (!$verify) {
                $error = 'Could not verify the selected class roster.';
            } else {
                $verify->bind_param('i', $bulk_class_id);
                $verify->execute();
                $result = $verify->get_result();
                $verified_ids = [];
                while ($record = $result->fetch_assoc()) $verified_ids[] = (int)$record['id'];
                $verify->close();
                sort($verified_ids);
                $sorted_ids = array_map('intval', array_keys($updates));
                sort($sorted_ids);
                if ($verified_ids !== $sorted_ids) $error = 'The class roster changed. Refresh the page and try again.';
            }
        }
        if ($error === '') {
            $seen_emails = [];
            foreach ($updates as $student_id => $row) {
                $email_key = strtolower($row['email']);
                if (isset($seen_emails[$email_key])) { $error = 'Two students cannot use the same email address.'; break; }
                $seen_emails[$email_key] = true;
                $duplicate = findDuplicateAccountIdentity($mysqli, $row['email'], $row['name'], $student_id, true);
                if ($duplicate) { $error = duplicateAccountMessage($duplicate); break; }
            }
        }
        $photo_uploads = [];
        if ($error === '' && is_array($photo_files) && isset($photo_files['error']) && is_array($photo_files['error'])) {
            foreach ($photo_files['error'] as $student_id => $upload_error) {
                if ($upload_error !== UPLOAD_ERR_NO_FILE) $photo_uploads[(int)$student_id] = [
                    'error' => $upload_error, 'tmp_name' => $photo_files['tmp_name'][$student_id] ?? ''
                ];
            }
        }
        if ($error === '' && is_array($bulk_photo_files) && isset($bulk_photo_files['error']) && is_array($bulk_photo_files['error'])) {
            foreach ($bulk_photo_files['error'] as $file_index => $upload_error) {
                if ($upload_error === UPLOAD_ERR_NO_FILE) continue;
                $original_name = basename((string)($bulk_photo_files['name'][$file_index] ?? ''));
                $student_id = (int)pathinfo($original_name, PATHINFO_FILENAME);
                if (!$student_id || !isset($updates[$student_id])) { $error = 'Bulk photo filenames must start with a student ID from this class (for example, 42.jpg).'; break; }
                if (isset($photo_uploads[$student_id])) { $error = 'A student has more than one replacement photo selected.'; break; }
                $photo_uploads[$student_id] = [
                    'error' => $upload_error, 'tmp_name' => $bulk_photo_files['tmp_name'][$file_index] ?? ''
                ];
            }
        }
        if ($error === '') {
            foreach ($photo_uploads as $student_id => $upload) {
                if ($upload['error'] !== UPLOAD_ERR_OK) { $error = 'A photo could not be uploaded. Check the file size and try again.'; break; }
                $image_info = $upload['tmp_name'] !== '' ? @getimagesize($upload['tmp_name']) : false;
                $mime = $image_info['mime'] ?? '';
                $extension = $image_info && isset($image_info[2]) ? image_type_to_extension((int)$image_info[2], false) : false;
                $allowed_photo_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'tif', 'tiff', 'ico'];
                if (!$image_info || strpos($mime, 'image/') !== 0 || !$extension || !in_array(strtolower($extension), $allowed_photo_extensions, true)) { $error = 'Please choose a supported image file, such as JPG, PNG, GIF, WebP, BMP, AVIF or TIFF.'; break; }
                $upload_dir = '../uploads/passports/';
                if (!is_dir($upload_dir) && !mkdir($upload_dir, 0775, true)) { $error = 'Could not prepare the photo upload folder.'; break; }
                $file_name = bin2hex(random_bytes(16)) . '.' . strtolower($extension);
                $target_file = $upload_dir . $file_name;
                if (!move_uploaded_file($upload['tmp_name'], $target_file)) { $error = 'Could not save an uploaded photo.'; break; }
                $updates[$student_id]['passport'] = 'uploads/passports/' . $file_name;
                $upload_paths[] = $target_file;
            }
        }
        if ($error === '') {
            $mysqli->begin_transaction();
            try {
                $update_with_photo = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ?, passport = ? WHERE id = ? AND class_id = ? AND role = 'student'");
                $update_without_photo = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ? WHERE id = ? AND class_id = ? AND role = 'student'");
                if (!$update_with_photo || !$update_without_photo) throw new Exception('Could not prepare the class update.');
                foreach ($updates as $student_id => $row) {
                    if (isset($row['passport'])) {
                        $update_with_photo->bind_param('ssssii', $row['name'], $row['email'], $row['admission'], $row['passport'], $student_id, $bulk_class_id);
                        if (!$update_with_photo->execute()) throw new Exception('Could not update all student details.');
                    } else {
                        $update_without_photo->bind_param('ssiii', $row['name'], $row['email'], $row['admission'], $student_id, $bulk_class_id);
                        if (!$update_without_photo->execute()) throw new Exception('Could not update all student details.');
                    }
                }
                $update_with_photo->close();
                $update_without_photo->close();
                $mysqli->commit();
                $message = count($updates) . ' student records saved successfully.';
            } catch (Exception $exception) {
                $mysqli->rollback();
                foreach ($upload_paths as $path) if (is_file($path)) unlink($path);
                $message = 'Class update failed: ' . $exception->getMessage();
            }
        } else {
            foreach ($upload_paths as $path) if (is_file($path)) unlink($path);
            $message = $error;
        }
    }
}

// Delete selected or all student passports for the currently selected class.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_delete_passports') {
    $bulk_class_id = (int)($_POST['class_filter'] ?? 0);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['student_management_message'] = 'Invalid session token. Please refresh and try again.';
    } elseif (!$has_class_id || $bulk_class_id <= 0) {
        $_SESSION['student_management_message'] = 'Select a class before deleting student photos.';
    } else {
        $delete_mode = ($_POST['delete_mode'] ?? 'selected') === 'all' ? 'all' : 'selected';
        $submitted_ids = $_POST['student_ids'] ?? [];
        $target_ids = is_array($submitted_ids)
            ? array_values(array_unique(array_filter(array_map('intval', $submitted_ids), static fn($id) => $id > 0)))
            : [];

        if ($delete_mode === 'selected' && !$target_ids) {
            $_SESSION['student_management_message'] = 'Select at least one student photo to delete.';
        } else {
            $old_passports = [];
            $student_ids_to_clear = [];
            if ($delete_mode === 'all') {
                $fetch_stmt = $mysqli->prepare("SELECT id, passport FROM users WHERE role = 'student' AND class_id = ? AND passport IS NOT NULL AND passport <> ''");
                if ($fetch_stmt) {
                    $fetch_stmt->bind_param('i', $bulk_class_id);
                    $fetch_stmt->execute();
                    $fetch_res = $fetch_stmt->get_result();
                    while ($row = $fetch_res->fetch_assoc()) {
                        $student_ids_to_clear[] = (int)$row['id'];
                        $old_passports[] = (string)$row['passport'];
                    }
                    $fetch_stmt->close();
                }
            } else {
                $placeholders = implode(',', array_fill(0, count($target_ids), '?'));
                $types = 'i' . str_repeat('i', count($target_ids));
                $fetch_stmt = $mysqli->prepare("SELECT id, passport FROM users WHERE role = 'student' AND class_id = ? AND id IN ($placeholders) AND passport IS NOT NULL AND passport <> ''");
                if ($fetch_stmt) {
                    $params = array_merge([$bulk_class_id], $target_ids);
                    $fetch_stmt->bind_param($types, ...$params);
                    $fetch_stmt->execute();
                    $fetch_res = $fetch_stmt->get_result();
                    while ($row = $fetch_res->fetch_assoc()) {
                        $student_ids_to_clear[] = (int)$row['id'];
                        $old_passports[] = (string)$row['passport'];
                    }
                    $fetch_stmt->close();
                }
            }

            if (!$student_ids_to_clear) {
                $_SESSION['student_management_message'] = 'No student photos were found to delete.';
            } else {
                $mysqli->begin_transaction();
                try {
                    $clear_stmt = $mysqli->prepare("UPDATE users SET passport = NULL WHERE id = ? AND class_id = ? AND role = 'student'");
                    if (!$clear_stmt) throw new Exception('Could not prepare passport removal.');
                    $deleted_count = 0;
                    foreach ($student_ids_to_clear as $student_id) {
                        $clear_stmt->bind_param('ii', $student_id, $bulk_class_id);
                        if (!$clear_stmt->execute()) throw new Exception('Could not remove one or more student photos.');
                        $deleted_count += $clear_stmt->affected_rows;
                    }
                    $clear_stmt->close();
                    $mysqli->commit();

                    // Safely remove unreferenced passport files inside uploads/passports/
                    $passports_dir = realpath(__DIR__ . '/../uploads/passports');
                    if ($passports_dir !== false) {
                        $check_ref = $mysqli->prepare('SELECT 1 FROM users WHERE passport = ? LIMIT 1');
                        foreach (array_unique($old_passports) as $rel_path) {
                            $normalized = ltrim(str_replace('\\', '/', trim($rel_path)), '/');
                            if (strpos($normalized, 'uploads/passports/') !== 0) continue;
                            $still_used = false;
                            if ($check_ref) {
                                $check_ref->bind_param('s', $rel_path);
                                $check_ref->execute();
                                $still_used = (bool)$check_ref->get_result()->fetch_row();
                            }
                            if (!$still_used) {
                                $full_path = realpath(__DIR__ . '/../' . $normalized);
                                if ($full_path !== false && strpos($full_path, $passports_dir . DIRECTORY_SEPARATOR) === 0 && is_file($full_path)) {
                                    @unlink($full_path);
                                }
                            }
                        }
                        if ($check_ref) $check_ref->close();
                    }

                    $_SESSION['student_management_message'] = $deleted_count . ' student photo' . ($deleted_count === 1 ? '' : 's') . ' deleted. Students now use the default passport avatar.';
                } catch (Throwable $exception) {
                    $mysqli->rollback();
                    $_SESSION['student_management_message'] = 'Could not delete student photos: ' . $exception->getMessage();
                }
            }
        }
    }
    $redirectUrl = 'dashboard.php?tab=students&student_tab=directory&class_filter=' . $bulk_class_id;
    echo '<script>window.location.replace(' . json_encode($redirectUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ');</script>';
    exit();
}

// Load classes for dropdown
$classes = [];
try {
    $stmt = $mysqli->prepare("SELECT id, name FROM classes ORDER BY name");
    if ($stmt) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $classes[] = $row;
        }
        $stmt->close();
    }
} catch (Exception $e) {
    // Handle exception silently
}

$student_count_by_class = [];
$all_student_count = 0;
if ($has_class_id) {
    $count_result = $mysqli->query("SELECT class_id, COUNT(*) AS student_count FROM users WHERE role = 'student' GROUP BY class_id");
    if ($count_result) {
        while ($count_row = $count_result->fetch_assoc()) {
            $student_count = (int)$count_row['student_count'];
            $all_student_count += $student_count;
            if ($count_row['class_id'] !== null) {
                $student_count_by_class[(int)$count_row['class_id']] = $student_count;
            }
        }
        $count_result->close();
    }
}

// Handle add student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_student') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $full_name = trim($_POST['full_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $admission_number = trim($_POST['admission_number'] ?? '');
        if ($admission_number === '') $admission_number = null;
        $class_id = intval($_POST['class_id'] ?? 0);
        $password = (string)($_POST['student_password'] ?? '');

        // Basic validations
        if ($full_name === '' || $email === '' || $class_id <= 0 || $password === '') {
            $message = 'Please fill in full name, email, password and select a class.';
        } elseif (strlen($password) < 8) {
            $message = 'Student password must be at least 8 characters.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail\.com|famaiis\.sch\.ng)$/i', $email)) {
            $message = 'Enter a valid email ending with @gmail.com or @famaiis.sch.ng.';
        } elseif (!$has_class_id) {
            $message = 'Database missing users.class_id. See migration instructions below.';
        } else {
            $duplicate = findDuplicateAccountIdentity($mysqli, $email, $full_name, 0, true);
            if ($duplicate) {
                $message = duplicateAccountMessage($duplicate);
            } else {
                    // Store only a password hash; the admin shares the chosen password with the student.
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    
                    // Handle passport upload
                    $passport_path = null;
                    if (isset($_FILES['passport']) && $_FILES['passport']['error'] == UPLOAD_ERR_OK) {
                        $upload_dir = '../uploads/passports/';
                        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
                        $file_ext = strtolower(pathinfo($_FILES['passport']['name'], PATHINFO_EXTENSION));
                        $file_name = uniqid() . '.' . $file_ext;
                        $target_file = $upload_dir . $file_name;
                        if (in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif']) && move_uploaded_file($_FILES['passport']['tmp_name'], $target_file)) {
                            // Adjust path for database (so it works relatively anywhere)
                            $passport_path = 'uploads/passports/' . $file_name;
                        }
                    }

                    // Insert student
                    $ins = $mysqli->prepare("INSERT INTO users (email, password, full_name, admission_number, role, class_id, passport) VALUES (?, ?, ?, ?, 'student', ?, ?)");
                    if ($ins) {
                        $ins->bind_param('ssssis', $email, $hash, $full_name, $admission_number, $class_id, $passport_path);
                        if ($ins->execute()) {
                            $message = 'Student added successfully. Share the password you set with the student.';
                        } else {
                            $message = 'Error adding student: ' . $mysqli->error;
                        }
                        $ins->close();
                    } else {
                        $message = 'Error preparing insert: ' . $mysqli->error;
                    }
            }
        }
    }
}

// Handle update student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_student') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $sid = intval($_POST['student_id'] ?? 0);
        $full_name = trim($_POST['edit_full_name'] ?? '');
        $email = strtolower(trim($_POST['edit_email'] ?? ''));
        $admission_number = trim($_POST['edit_admission_number'] ?? '');
        if ($admission_number === '') $admission_number = null;
        $class_id = intval($_POST['edit_class_id'] ?? 0);
        $new_password = trim((string)($_POST['new_password'] ?? ''));

        if ($sid <= 0) {
            $message = 'Invalid student selected.';
        } elseif ($full_name === '' || $email === '' || ($has_class_id && $class_id <= 0)) {
            $message = 'Please provide a valid name, email and class.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail\.com|famaiis\.sch\.ng)$/i', $email)) {
            $message = 'Enter a valid email ending with @gmail.com or @famaiis.sch.ng.';
        } elseif ($new_password !== '' && strlen($new_password) < 8) {
            $message = 'Student password must be at least 8 characters.';
        } else {
            $duplicate = findDuplicateAccountIdentity($mysqli, $email, $full_name, $sid, true);
            if ($duplicate) {
                $message = duplicateAccountMessage($duplicate);
            } else {
                    // Handle passport upload for edit
                    $passport_path = null;
                    if (isset($_FILES['edit_passport']) && $_FILES['edit_passport']['error'] == UPLOAD_ERR_OK) {
                        $upload_dir = '../uploads/passports/';
                        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
                        $file_ext = strtolower(pathinfo($_FILES['edit_passport']['name'], PATHINFO_EXTENSION));
                        $file_name = uniqid() . '.' . $file_ext;
                        $target_file = $upload_dir . $file_name;
                        if (in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif']) && move_uploaded_file($_FILES['edit_passport']['tmp_name'], $target_file)) {
                            $passport_path = 'uploads/passports/' . $file_name;
                        }
                    }

                    $mysqli->begin_transaction();
                    try {
                        if ($has_class_id) {
                            if ($passport_path) {
                                $upd = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ?, class_id = ?, passport = ? WHERE id = ? AND role = 'student'");
                                $upd->bind_param('sssisi', $full_name, $email, $admission_number, $class_id, $passport_path, $sid);
                            } else {
                                $upd = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ?, class_id = ? WHERE id = ? AND role = 'student'");
                                $upd->bind_param('sssii', $full_name, $email, $admission_number, $class_id, $sid);
                            }
                        } else {
                            if ($passport_path) {
                                $upd = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ?, passport = ? WHERE id = ? AND role = 'student'");
                                $upd->bind_param('ssssi', $full_name, $email, $admission_number, $passport_path, $sid);
                            } else {
                                $upd = $mysqli->prepare("UPDATE users SET full_name = ?, email = ?, admission_number = ? WHERE id = ? AND role = 'student'");
                                $upd->bind_param('sssi', $full_name, $email, $admission_number, $sid);
                            }
                        }
                        if (!$upd || !$upd->execute()) {
                            throw new Exception('Failed to update student.');
                        }
                        if ($new_password !== '') {
                            $hash = password_hash($new_password, PASSWORD_DEFAULT);
                            $rp = $mysqli->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'student'");
                            if (!$rp) throw new Exception('Failed to prepare password update.');
                            $rp->bind_param('si', $hash, $sid);
                            if (!$rp->execute()) throw new Exception('Failed to update password.');
                            $rp->close();
                        }
                        $upd->close();
                        $mysqli->commit();
                        $message = $new_password !== '' ? 'Student updated successfully. Share the new password with the student.' : 'Student updated successfully.';
                    } catch (Exception $ex) {
                        $mysqli->rollback();
                        $message = 'Error updating student: ' . $ex->getMessage();
                    }
            }
        }
    }
}

// Handle delete student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_student') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $sid = intval($_POST['student_id'] ?? 0);
        if ($sid <= 0) {
            $message = 'Invalid student selected.';
        } else {
            // Hard delete; if you prefer soft delete, replace with status column update
            $del = $mysqli->prepare("DELETE FROM users WHERE id = ? AND role = 'student'");
            if ($del) {
                $del->bind_param('i', $sid);
                if ($del->execute()) {
                    if ($del->affected_rows > 0) {
                        $message = 'Student deleted successfully.';
                    } else {
                        $message = 'Student not found or could not be deleted.';
                    }
                } else {
                    $message = 'Error deleting student: ' . $mysqli->error;
                }
                $del->close();
            } else {
                $message = 'Error preparing delete: ' . $mysqli->error;
            }
        }
    }
}

// Recall one active override only while its retake paper has not been started.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'recall_single_override') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $overrideId = (int)($_POST['override_id'] ?? 0);
        if ($overrideId <= 0) {
            $message = 'Invalid override selected.';
        } else {
            try {
                $mysqli->begin_transaction();
                $overrideStmt = $mysqli->prepare('SELECT id, student_id, exam_subject_id, republished_at FROM exam_republish_log WHERE id=? AND revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM exam_attempts used WHERE used.student_id=exam_republish_log.student_id AND used.exam_subject_id=exam_republish_log.exam_subject_id AND used.submitted_at >= exam_republish_log.republished_at) FOR UPDATE');
                $overrideStmt->bind_param('i', $overrideId);
                $overrideStmt->execute();
                $override = $overrideStmt->get_result()->fetch_assoc();
                $overrideStmt->close();
                if (!$override) throw new RuntimeException('This override is no longer active. Refresh the page to see current overrides.');

                $attemptStmt = $mysqli->prepare("SELECT id FROM exam_attempts WHERE student_id=? AND exam_subject_id=? AND (submitted_at IS NULL OR started_at >= ?) LIMIT 1");
                $overrideStudentId = (int)$override['student_id'];
                $overrideSubjectId = (int)$override['exam_subject_id'];
                $overrideGrantedAt = $override['republished_at'];
                $attemptStmt->bind_param('iis', $overrideStudentId, $overrideSubjectId, $overrideGrantedAt);
                $attemptStmt->execute();
                $attemptStarted = (bool)$attemptStmt->get_result()->fetch_assoc();
                $attemptStmt->close();
                if ($attemptStarted) throw new RuntimeException('This override cannot be recalled because the student has already started the paper.');

                $revokeStmt = $mysqli->prepare('UPDATE exam_republish_log SET revoked_at=NOW() WHERE id=? AND revoked_at IS NULL');
                $revokeStmt->bind_param('i', $overrideId);
                $revokeStmt->execute();
                $recalled = $revokeStmt->affected_rows > 0;
                $revokeStmt->close();
                if (!$recalled) throw new RuntimeException('This override was already recalled. Refresh the page to see current overrides.');
                $mysqli->commit();
                $message = 'Override recalled before the student started the paper.';
            } catch (Exception $e) {
                $mysqli->rollback();
                $message = $e->getMessage();
            }
        }
    }
}

// Revoke a group retake permission before the student uses it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'recall_group_override') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $overrideId = (int)($_POST['override_id'] ?? 0);
        $stmt = $mysqli->prepare('UPDATE exam_group_retake_overrides SET revoked_at=NOW() WHERE id=? AND revoked_at IS NULL AND consumed_at IS NULL');
        if ($stmt) {
            $stmt->bind_param('i', $overrideId);
            $stmt->execute();
            $message = $stmt->affected_rows ? 'Group exam override recalled.' : 'This override has already been used or recalled.';
            $stmt->close();
        } else {
            $message = 'Could not recall the group override.';
        }
    }
}

// Handle granting or recalling exam overrides
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['retake_exam', 'recall_exam'], true)) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = 'Invalid session token. Please refresh and try again.';
    } else {
        $student_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['student_ids'] ?? [])))));
        $class_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['class_ids'] ?? [])))));
        $exam_subject_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['exam_subject_ids'] ?? [])))));
        $group_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['group_ids'] ?? [])))));
        $selected_exam_id = (int)($_POST['exam_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $action = $_POST['action'];
        
        if (!$student_ids || !$class_ids || (!$exam_subject_ids && !$group_ids)) {
            $message = 'Select at least one class, student, and examination subject or group.';
        } elseif ($action === 'retake_exam' && $reason === '') {
            $message = 'Please provide a reason for allowing retake.';
        } else {
            $overrideTransactionStarted = false;
            try {
                $classPlaceholders = implode(',', array_fill(0, count($class_ids), '?'));
                $classTypes = str_repeat('i', count($class_ids));
                $classQuery = $mysqli->prepare("SELECT id,name FROM classes WHERE id IN ($classPlaceholders)");
                $classQuery->bind_param($classTypes, ...$class_ids);
                $classQuery->execute();
                $classesById = [];
                $classResult = $classQuery->get_result();
                while ($row = $classResult->fetch_assoc()) $classesById[(int)$row['id']] = $row['name'];
                $classQuery->close();
                if (count($classesById) !== count($class_ids)) throw new RuntimeException('One or more selected classes are invalid.');

                $studentPlaceholders = implode(',', array_fill(0, count($student_ids), '?'));
                $studentTypes = str_repeat('i', count($student_ids));
                $studentQuery = $mysqli->prepare("SELECT id,class_id FROM users WHERE role='student' AND id IN ($studentPlaceholders)");
                $studentQuery->bind_param($studentTypes, ...$student_ids);
                $studentQuery->execute();
                $studentsById = [];
                $studentResult = $studentQuery->get_result();
                while ($row = $studentResult->fetch_assoc()) $studentsById[(int)$row['id']] = (int)$row['class_id'];
                $studentQuery->close();
                if (count($studentsById) !== count($student_ids)) throw new RuntimeException('One or more selected students are invalid.');
                foreach ($studentsById as $studentClassId) if (!isset($classesById[$studentClassId])) throw new RuntimeException('Every selected student must belong to one of the selected classes.');

                $subjectsByClass = [];
                if ($exam_subject_ids) {
                    $subjectPlaceholders = implode(',', array_fill(0, count($exam_subject_ids), '?'));
                    $subjectTypes = str_repeat('i', count($exam_subject_ids));
                    $subjectQuery = $mysqli->prepare("SELECT es.id,es.class_id,e.title AS exam_title,s.name AS subject_name FROM exam_subjects es JOIN exams e ON e.id=es.exam_id JOIN subjects s ON s.id=es.subject_id WHERE es.id IN ($subjectPlaceholders) AND es.class_id IN ($classPlaceholders) AND e.is_published=1 AND es.is_published=1");
                    $subjectParams = array_merge($exam_subject_ids, $class_ids);
                    $subjectQuery->bind_param($subjectTypes . $classTypes, ...$subjectParams);
                    $subjectQuery->execute();
                    $subjectResult = $subjectQuery->get_result();
                    while ($row = $subjectResult->fetch_assoc()) $subjectsByClass[(int)$row['class_id']][(int)$row['id']] = $row;
                    $subjectQuery->close();
                    $validSubjectCount = array_sum(array_map('count', $subjectsByClass));
                    if ($validSubjectCount !== count($exam_subject_ids)) throw new RuntimeException('One or more selected subjects are unavailable for the selected classes.');
                }
                $groupsByClass = [];
                if ($group_ids) {
                    if ($selected_exam_id <= 0) throw new RuntimeException('Choose an examination for the selected group retake.');
                    $groupPlaceholders = implode(',', array_fill(0, count($group_ids), '?'));
                    $groupQuery = $mysqli->prepare("SELECT eg.id,eg.class_id,eg.title,e.title AS exam_title,COUNT(DISTINCT es.id) AS subject_count FROM exam_groups eg JOIN exam_group_items egi ON egi.group_id=eg.id JOIN exam_subjects es ON es.id=egi.exam_subject_id JOIN exams e ON e.id=es.exam_id WHERE eg.id IN ($groupPlaceholders) AND eg.class_id IN ($classPlaceholders) AND es.exam_id=? AND e.is_published=1 GROUP BY eg.id,eg.class_id,eg.title,e.title HAVING subject_count>=2");
                    $groupParams = array_merge($group_ids, $class_ids, [$selected_exam_id]);
                    $groupQuery->bind_param(str_repeat('i', count($groupParams)), ...$groupParams);
                    $groupQuery->execute();
                    $groupResult = $groupQuery->get_result();
                    while ($row = $groupResult->fetch_assoc()) $groupsByClass[(int)$row['class_id']][(int)$row['id']] = $row;
                    $groupQuery->close();
                    $validGroupCount = array_sum(array_map('count', $groupsByClass));
                    if ($validGroupCount !== count($group_ids)) throw new RuntimeException('One or more selected exam groups are unavailable for the selected classes and examination.');
                }
                foreach ($studentsById as $studentClassId) {
                    if (empty($subjectsByClass[$studentClassId]) && empty($groupsByClass[$studentClassId])) {
                        throw new RuntimeException('Select at least one matching subject or group for each selected student’s class.');
                    }
                }

                $mysqli->begin_transaction();
                $overrideTransactionStarted = true;
                if ($action === 'retake_exam') {
                    $adminId = (int)getUserId();
                    $activeOverrideStmt = $mysqli->prepare('SELECT id FROM exam_republish_log erl WHERE student_id=? AND exam_subject_id=? AND revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM exam_attempts used WHERE used.student_id=erl.student_id AND used.exam_subject_id=erl.exam_subject_id AND used.submitted_at >= erl.republished_at) LIMIT 1 FOR UPDATE');
                    foreach ($student_ids as $studentId) {
                        $studentClassId = $studentsById[$studentId];
                        foreach ($subjectsByClass[$studentClassId] ?? [] as $examSubjectId => $subject) {
                            $activeOverrideStmt->bind_param('ii', $studentId, $examSubjectId);
                            $activeOverrideStmt->execute();
                            if ($activeOverrideStmt->get_result()->fetch_assoc()) {
                                throw new RuntimeException($subject['subject_name'] . ' in ' . $subject['exam_title'] . ' already has an active override for one of the selected students. Recall it before granting another.');
                            }
                        }
                    }
                    $activeOverrideStmt->close();
                    $stmt = $mysqli->prepare('INSERT INTO exam_republish_log (student_id, exam_id, exam_subject_id, republished_by, reason, revoked_at) SELECT ?, es.exam_id, es.id, ?, ?, NULL FROM exam_subjects es WHERE es.id=? AND es.class_id=?');
                    foreach ($student_ids as $studentId) {
                        $studentClassId = $studentsById[$studentId];
                        foreach ($subjectsByClass[$studentClassId] ?? [] as $examSubjectId => $subject) {
                            $stmt->bind_param('iisii', $studentId, $adminId, $reason, $examSubjectId, $studentClassId);
                            $stmt->execute();
                        }
                    }
                    $stmt->close();
                    $groupOverrideCount = 0;
                    if ($group_ids) {
                        $activeGroupOverride = $mysqli->prepare('SELECT id FROM exam_group_retake_overrides WHERE student_id=? AND group_id=? AND revoked_at IS NULL AND consumed_at IS NULL LIMIT 1 FOR UPDATE');
                        $latestGroupAttempt = $mysqli->prepare('SELECT status FROM exam_group_attempts WHERE student_id=? AND group_id=? ORDER BY id DESC LIMIT 1');
                        $insertGroupOverride = $mysqli->prepare('INSERT INTO exam_group_retake_overrides (group_id,student_id,granted_by,reason) VALUES (?,?,?,?)');
                        foreach ($student_ids as $studentId) {
                            $studentClassId = $studentsById[$studentId];
                            foreach ($groupsByClass[$studentClassId] ?? [] as $groupId => $group) {
                                $activeGroupOverride->bind_param('ii', $studentId, $groupId);
                                $activeGroupOverride->execute();
                                if ($activeGroupOverride->get_result()->fetch_row()) {
                                    throw new RuntimeException($group['title'] . ' already has an unused override for a selected student. Recall it before granting another.');
                                }
                                $latestGroupAttempt->bind_param('ii', $studentId, $groupId);
                                $latestGroupAttempt->execute();
                                $attempt = $latestGroupAttempt->get_result()->fetch_assoc();
                                if (!$attempt || !in_array($attempt['status'], ['submitted', 'auto_submitted'], true)) {
                                    throw new RuntimeException($group['title'] . ' can be overridden after the student has submitted that exam.');
                                }
                                $insertGroupOverride->bind_param('iiis', $groupId, $studentId, $adminId, $reason);
                                $insertGroupOverride->execute();
                                $groupOverrideCount++;
                            }
                        }
                        $activeGroupOverride->close();
                        $latestGroupAttempt->close();
                        $insertGroupOverride->close();
                    }
                    $message = count($student_ids) . ' student' . (count($student_ids) === 1 ? ' is' : 's are') . ' authorized for the selected examination subjects and ' . $groupOverrideCount . ' group retake' . ($groupOverrideCount === 1 ? '' : 's') . '.';
                } else {
                    $activeOverrideStmt = $mysqli->prepare('SELECT id,republished_at FROM exam_republish_log erl WHERE student_id=? AND exam_subject_id=? AND revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM exam_attempts used WHERE used.student_id=erl.student_id AND used.exam_subject_id=erl.exam_subject_id AND used.submitted_at >= erl.republished_at) FOR UPDATE');
                    $startedAttemptStmt = $mysqli->prepare('SELECT id FROM exam_attempts WHERE student_id=? AND exam_subject_id=? AND (submitted_at IS NULL OR started_at >= ?) LIMIT 1');
                    $revokeOverrideStmt = $mysqli->prepare('UPDATE exam_republish_log SET revoked_at=NOW() WHERE id=? AND revoked_at IS NULL');
                    foreach ($student_ids as $studentId) {
                        $studentClassId = $studentsById[$studentId];
                        foreach ($subjectsByClass[$studentClassId] ?? [] as $examSubjectId => $subject) {
                            $activeOverrideStmt->bind_param('ii', $studentId, $examSubjectId);
                            $activeOverrideStmt->execute();
                            $activeOverrides = $activeOverrideStmt->get_result();
                            while ($activeOverride = $activeOverrides->fetch_assoc()) {
                                $grantedAt = $activeOverride['republished_at'];
                                $startedAttemptStmt->bind_param('iis', $studentId, $examSubjectId, $grantedAt);
                                $startedAttemptStmt->execute();
                                if ($startedAttemptStmt->get_result()->fetch_assoc()) {
                                    throw new RuntimeException($subject['subject_name'] . ' in ' . $subject['exam_title'] . ' has already been started by a selected student and cannot be recalled.');
                                }
                                $overrideRowId = (int)$activeOverride['id'];
                                $revokeOverrideStmt->bind_param('i', $overrideRowId);
                                $revokeOverrideStmt->execute();
                            }
                        }
                    }
                    $activeOverrideStmt->close();
                    $startedAttemptStmt->close();
                    $revokeOverrideStmt->close();
                    $groupOverrideCount = 0;
                    if ($group_ids) {
                        $revokeGroupOverride = $mysqli->prepare('UPDATE exam_group_retake_overrides SET revoked_at=NOW() WHERE student_id=? AND group_id=? AND revoked_at IS NULL AND consumed_at IS NULL');
                        foreach ($student_ids as $studentId) {
                            $studentClassId = $studentsById[$studentId];
                            foreach ($groupsByClass[$studentClassId] ?? [] as $groupId => $group) {
                                $revokeGroupOverride->bind_param('ii', $studentId, $groupId);
                                $revokeGroupOverride->execute();
                                $groupOverrideCount += $revokeGroupOverride->affected_rows;
                            }
                        }
                        $revokeGroupOverride->close();
                    }
                    $message = 'Overrides recalled for the selected students, subjects, and ' . $groupOverrideCount . ' group retake' . ($groupOverrideCount === 1 ? '' : 's') . '.';
                }
                $mysqli->commit();
                $overrideTransactionStarted = false;
            } catch (Exception $e) {
                if ($overrideTransactionStarted) $mysqli->rollback();
                $message = 'Error processing retake request: ' . $e->getMessage();
            }
        }
    }
}

// Fetch existing students list
$students = [];
$class_filter = isset($_GET['class_filter']) ? intval($_GET['class_filter']) : (int)($_POST['class_filter'] ?? 0);
$requested_student_tab = $_GET['student_tab'] ?? $_POST['student_tab'] ?? '';
$active_student_tab = in_array($requested_student_tab, ['register', 'directory', 'override'], true) ? $requested_student_tab : 'directory';
try {
    if ($has_class_id) {
        $sql = "SELECT u.id, u.full_name, u.admission_number, u.email, u.passport, u.is_active, c.name AS class_name, u.class_id FROM users u LEFT JOIN classes c ON u.class_id = c.id WHERE u.role = 'student'";
        if ($class_filter > 0) {
            $sql .= " AND u.class_id = ?";
        }
        $sql .= " ORDER BY u.full_name";
    } else {
        $sql = "SELECT id, full_name, admission_number, email, passport, is_active FROM users WHERE role = 'student' ORDER BY full_name";
    }
    $stmt = $mysqli->prepare($sql);
    if ($stmt) {
        if ($has_class_id && $class_filter > 0) {
            $stmt->bind_param('i', $class_filter);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $students[] = $row;
        }
        $stmt->close();
    }
} catch (Exception $e) {}
?>

<div class="card mb-4">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Student Enrollment</h5>
        <span class="badge bg-primary"><?php echo count($students); ?> Registered Students</span>
    </div>
    <div class="card-body">
        <?php if (!$has_class_id): ?>
        <div class="alert alert-warning mb-4">
            <h6 class="alert-heading">Database Sync Required</h6>
            <p class="mb-2">The users table requires a class_id column. Run the following SQL:</p>
            <code class="bg-dark text-light p-2 rounded d-block small">ALTER TABLE users ADD COLUMN class_id INT NULL AFTER role;</code>
        </div>
        <?php endif; ?>

        <?php if ($message): ?>
        <div class="alert alert-info alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php endif; ?>

        <?php if (!empty($bulk_password_results)): ?>
        <div class="card admin-print-area mb-4" id="bulk-password-print-area">
            <div class="card-header d-flex justify-content-between align-items-center bg-white">
                <div>
                    <h5 class="mb-1">Generated Student Passwords</h5>
                    <p class="text-muted mb-0 no-print">Copy or print this list and share each password with its student. It is shown once.</p>
                </div>
                <button type="button" class="btn btn-primary no-print" onclick="window.print()"><i class="fas fa-print me-1"></i>Print Password List</button>
            </div>
            <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm table-bordered bg-white mb-0">
                    <thead><tr><th>#</th><th>Student</th><th>Email</th><th>Generated Password</th></tr></thead>
                    <tbody>
                    <?php foreach ($bulk_password_results as $credential_index => $credential): ?>
                        <tr>
                            <td><?php echo $credential_index + 1; ?></td>
                            <td><?php echo htmlspecialchars($credential['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($credential['email']); ?></td>
                            <td><strong class="generated-password-value"><?php echo htmlspecialchars($credential['password']); ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mt-3 mb-0 no-print">Refreshing or leaving this page clears the password list.</p>
            </div>
        </div>
        <?php endif; ?>

        <!-- Bulk password generation -->
        <div class="card mb-4 border-warning">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0 text-warning-emphasis fw-bold"><i class="fas fa-key me-2"></i>Generate Passwords for a Class or All Students</h5>
            </div>
            <div class="card-body">
                        <form method="POST" action="generate_student_passwords.php" id="bulkPasswordGenerationForm" class="row g-3 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="student_tab" value="override">
                    <div class="col-md-6">
                        <label class="form-label fw-bold" for="target_class_id">Students to update</label>
                        <select class="form-select" id="target_class_id" name="target_class_id" <?php echo !$has_class_id ? 'disabled' : ''; ?> required>
                            <option value="0" data-scope="All students" data-count="<?php echo $all_student_count; ?>">All students (<?php echo $all_student_count; ?>)</option>
                            <?php foreach ($classes as $c): ?>
                                <?php $class_student_count = $student_count_by_class[(int)$c['id']] ?? 0; ?>
                                <option value="<?php echo (int)$c['id']; ?>" data-scope="<?php echo htmlspecialchars($c['name'], ENT_QUOTES); ?>" data-count="<?php echo $class_student_count; ?>"><?php echo htmlspecialchars($c['name']); ?> (<?php echo $class_student_count; ?> students)</option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Each student receives a different password. Existing passwords for the selected students will be replaced.</div>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-warning" <?php echo !$has_class_id ? 'disabled' : ''; ?>>
                            <i class="fas fa-wand-magic-sparkles me-1"></i>Generate Passwords
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="modal fade" id="bulkPasswordConfirmModal" tabindex="-1" aria-labelledby="bulkPasswordConfirmTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg overflow-hidden">
                    <div class="text-center px-4 pt-4 pb-3" style="background: #fff;">
                        <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width: 76px; height: 76px; background: #fff0c2; color: #9a6700;">
                            <i class="fas fa-key fa-2x"></i>
                        </div>
                        <h4 class="modal-title fw-bold mb-1" id="bulkPasswordConfirmTitle">Replace student passwords?</h4>
                        <p class="text-muted mb-0">Please review the password update before continuing.</p>
                    </div>
                    <div class="modal-body px-4 pt-3 pb-4">
                        <div class="rounded-3 border bg-light p-3 mb-3">
                            <div class="small text-muted mb-1">Selected group</div>
                            <div class="fw-bold fs-5" id="bulkPasswordConfirmScope">All students</div>
                            <div class="text-muted" id="bulkPasswordConfirmCount">0 student passwords will change</div>
                        </div>
                        <div class="d-flex gap-2 align-items-start text-danger small">
                            <i class="fas fa-triangle-exclamation mt-1"></i>
                            <span>Existing passwords for this group will stop working. Each student will receive a unique generated password, shown to you once after generation.</span>
                        </div>
                    </div>
                    <div class="modal-footer border-0 px-4 pb-4 pt-0">
                        <button type="button" class="btn btn-light border px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-warning px-4 fw-semibold" id="confirmBulkPasswordButton" onclick="submitBulkPasswordGeneration()">
                            <i class="fas fa-wand-magic-sparkles me-1"></i>Generate Passwords
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <style>
        .student-management-tabs{margin:1.5rem 0 1.25rem;padding:.55rem;border:1px solid #e4eaf3;border-radius:18px;background:linear-gradient(135deg,#f8fbff,#eef4ff);box-shadow:0 12px 32px rgba(34,65,112,.08)}
        .student-management-tabs .nav-link{display:flex;align-items:center;gap:.7rem;padding:.85rem 1rem;border:0;border-radius:13px;color:#52627a;font-weight:700;transition:all .2s ease}
        .student-management-tabs .nav-link i{display:grid;place-items:center;width:36px;height:36px;border-radius:11px;background:#fff;color:#4474c5;box-shadow:0 3px 10px rgba(34,65,112,.08)}
        .student-management-tabs .nav-link:hover{color:#174c9b;background:rgba(255,255,255,.75);transform:translateY(-1px)}
        .student-management-tabs .nav-link.active{color:#fff;background:linear-gradient(120deg,#2463c5,#4b86e8);box-shadow:0 7px 18px rgba(36,99,197,.25)}
        .student-management-tabs .nav-link.active i{color:#2463c5}
        .student-tab-panel{padding-top:.35rem;animation:studentPanelIn .22s ease-out}
        .retake-student-list,.retake-class-list,.retake-subject-list{max-height:240px;overflow-y:auto;background:#fbfcfe;border-color:#d8e0ea!important}
        .retake-class-list,.retake-student-choices,.retake-subject-choices{display:grid;grid-template-columns:minmax(0,1fr);gap:.4rem}
        .retake-student-choice{display:flex;align-items:flex-start;gap:.35rem;min-width:0;width:100%;margin:0;padding:.45rem .5rem;border:1px solid #e2e8f0;border-radius:7px;background:#fff}
        .retake-student-choice:hover{border-color:#b8c9df;background:#f2f7fd}
        .retake-student-choice .form-check-input{flex:0 0 auto;margin:.12rem 0 0}
        .retake-student-choice>span{flex:1;min-width:0}
        .retake-student-choice .form-check-label{display:block;min-width:0;white-space:normal;overflow-wrap:anywhere;word-break:normal;font-size:.875rem;line-height:1.35}
        .retake-student-choice .retake-student-class{display:block;margin-top:.1rem;color:#66758a;font-size:.78rem;line-height:1.3}
        .retake-student-list>.d-flex{position:sticky;top:-.5rem;z-index:1;background:#fbfcfe;padding-top:.25rem}
        .student-tab-heading{display:flex;align-items:center;gap:.9rem;margin:.5rem 0 1.1rem;padding:1rem 1.15rem;border:1px solid #e5ebf4;border-radius:15px;background:#fff;box-shadow:0 5px 18px rgba(33,52,80,.045)}
        .student-tab-heading-icon{display:grid;place-items:center;width:46px;height:46px;flex:0 0 46px;border-radius:14px;background:#edf4ff;color:#2865c2;font-size:1.1rem}
        .student-tab-heading h2{margin:0;color:#21334d;font-size:1.15rem;font-weight:750}
        .student-tab-heading p{margin:.2rem 0 0;color:#718096;font-size:.9rem}
        @keyframes studentPanelIn{from{opacity:.5;transform:translateY(5px)}to{opacity:1;transform:translateY(0)}}
        @media(max-width:767px){.student-management-tabs .nav-link{justify-content:center;padding:.65rem .4rem;font-size:.78rem;gap:.35rem;flex-direction:column}.student-management-tabs .nav-link i{width:32px;height:32px}}
        @media(prefers-reduced-motion:reduce){.student-tab-panel{animation:none}.student-management-tabs .nav-link{transition:none}}
        </style>
        <ul class="nav nav-pills nav-fill student-management-tabs" id="studentManagementTabs" role="tablist">
            <li class="nav-item" role="presentation"><button class="nav-link <?php echo $active_student_tab === 'register' ? 'active' : ''; ?>" id="register-student-tab" data-bs-toggle="tab" data-bs-target="#register-student-panel" type="button" role="tab" aria-controls="register-student-panel" aria-selected="<?php echo $active_student_tab === 'register' ? 'true' : 'false'; ?>"><i class="fas fa-user-plus"></i><span>Register a student</span></button></li>
            <li class="nav-item" role="presentation"><button class="nav-link <?php echo $active_student_tab === 'directory' ? 'active' : ''; ?>" id="student-directory-tab" data-bs-toggle="tab" data-bs-target="#student-directory-panel" type="button" role="tab" aria-controls="student-directory-panel" aria-selected="<?php echo $active_student_tab === 'directory' ? 'true' : 'false'; ?>"><i class="fas fa-address-book"></i><span>Student Directory</span></button></li>
            <li class="nav-item" role="presentation"><button class="nav-link <?php echo $active_student_tab === 'override' ? 'active' : ''; ?>" id="examination-override-tab" data-bs-toggle="tab" data-bs-target="#examination-override-panel" type="button" role="tab" aria-controls="examination-override-panel" aria-selected="<?php echo $active_student_tab === 'override' ? 'true' : 'false'; ?>"><i class="fas fa-rotate"></i><span>Examination Override</span></button></li>
        </ul>
        <div class="tab-content" id="studentManagementTabContent">
        <div class="tab-pane fade <?php echo $active_student_tab === 'register' ? 'show active' : ''; ?> student-tab-panel" id="register-student-panel" role="tabpanel" aria-labelledby="register-student-tab" tabindex="0">
            <div class="student-tab-heading"><span class="student-tab-heading-icon"><i class="fas fa-user-plus"></i></span><div><h2>Register a student</h2><p>Add the student’s account, class and profile photo.</p></div></div>

        <!-- Add Student Form -->
        <div class="card mb-4">
            <div class="card-header bg-white border-bottom px-4 py-3">
                <h5 class="mb-0 text-primary fw-bold"><i class="fas fa-user-plus me-2"></i>Register a student</h5>
                <small class="text-muted">Add the student’s account, class and profile photo.</small>
            </div>
            <div class="card-body p-4">
                <form method="POST" enctype="multipart/form-data" class="registration-form">
                    <input type="hidden" name="action" value="add_student">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="registration-section-title"><span>Student details</span><small>Fields marked with * are required.</small></div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="student_full_name">Full name *</label><input type="text" class="form-control" id="student_full_name" name="full_name" required autocomplete="name" placeholder="e.g. Ada Okafor"></div>
                        <div class="col-md-6"><label class="form-label" for="student_admission_number">Admission number</label><input type="text" class="form-control" id="student_admission_number" name="admission_number" maxlength="100" placeholder="Optional school ID"></div>
                        <div class="col-md-6"><label class="form-label" for="student_email">Email address *</label><div class="input-group"><input type="email" class="form-control" id="student_email" name="email" required autocomplete="email" placeholder="student@famaiis.sch.ng"><button type="button" class="btn btn-sm btn-outline-primary px-2" title="Generate a Famaiis school email" aria-label="Generate a Famaiis school email" onclick="setRegistrationStudentEmailDomain('famaiis.sch.ng')">School</button><button type="button" class="btn btn-sm btn-primary px-2" title="Generate a Gmail address" aria-label="Generate a Gmail address" onclick="setRegistrationStudentEmailDomain('gmail.com')">Gmail</button></div><div class="form-text">Enter the pupil name first, then click School or Gmail to create an address from the first and last names. You can edit the address afterward.</div></div>
                        <div class="col-md-6"><label class="form-label" for="student_password">Password *</label><input type="password" class="form-control" id="student_password" name="student_password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters"><div class="form-text">Share this password with the student for dashboard access.</div></div>
                        <div class="col-md-6"><label class="form-label" for="student_class">Class *</label><select class="form-select" id="student_class" name="class_id" <?php echo !$has_class_id || empty($classes) ? 'disabled' : ''; ?> required><option value="">Select a class</option><?php foreach ($classes as $c): ?><option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6"><label class="form-label" for="add_student_passport">Profile photo <span class="text-muted fw-normal">(optional)</span></label><div class="student-photo-upload"><div class="student-photo-preview" id="add_passport_placeholder"><img src="../assets/images/default-passport.png" alt="Default student photo" style="width:100%;height:100%;object-fit:contain;padding:6px;background:#fff;border-radius:50%"></div><img class="student-photo-preview d-none" id="add_passport_preview" src="" alt="Passport preview"><div class="flex-grow-1"><input type="file" class="form-control" id="add_student_passport" name="passport" accept="image/*"><div class="form-text">Optional. Leave blank to use the default student photo.</div></div></div></div>
                        <div class="col-12 d-flex justify-content-end mt-4"><button type="submit" class="btn btn-primary px-4" <?php echo !$has_class_id ? 'disabled' : ''; ?>><i class="fas fa-user-plus me-2"></i>Register student</button></div>
                    </div>
                </form>
            </div>
        </div>

        <style>
        .registration-form .form-label { font-weight: 600; color: #243247; margin-bottom: .45rem; }
        .registration-form .form-control, .registration-form .form-select { min-height: 46px; border-color: #d8e0e9; border-radius: 10px; }
        .registration-form .form-control:focus, .registration-form .form-select:focus { border-color: #4f7df3; box-shadow: 0 0 0 .2rem rgba(79,125,243,.14); }
        .registration-section-title { display: flex; flex-direction: column; margin-bottom: 1.1rem; }
        .registration-section-title span { font-weight: 700; color: #243247; }
        .registration-section-title small { color: #748196; margin-top: .15rem; }
        .student-photo-upload { display: flex; align-items: center; gap: 1rem; padding: .65rem; min-height: 78px; border: 1px dashed #cbd5e1; border-radius: 12px; background: #f8fafc; }
        .student-photo-preview { width: 58px; height: 58px; flex: 0 0 58px; display: grid; place-items: center; object-fit: cover; border-radius: 50%; background: #e8eef8; color: #58709b; font-size: 1.2rem; }
        @media print {
            @page { size: A4 portrait; margin: 6mm; }
            body:has(#bulk-password-print-area) #student-directory-print { display: none !important; visibility: hidden !important; }
            #student-directory-print { width: 100% !important; margin: 0 !important; border: 0 !important; }
            #student-directory-print .card-header { min-height: 7mm; padding: 1mm 0 !important; }
            #student-directory-print .card-body { padding: 0 !important; }
            #student-directory-print table { table-layout: fixed !important; width: 100% !important; font-size: 7pt !important; }
            #student-directory-print td.student-email { font-size: 16px !important; line-height: 1.2 !important; }
            #student-directory-print col.no-print { display: none !important; }
            #student-directory-print th, #student-directory-print td { padding: 1px 2px !important; line-height: 1.1 !important; vertical-align: middle !important; overflow-wrap: anywhere !important; }
            #student-directory-print tbody tr { height: 17mm !important; break-inside: avoid !important; page-break-inside: avoid !important; }
            #student-directory-print img.student-export-photo { width: 12mm !important; height: 15mm !important; max-width: 12mm !important; max-height: 15mm !important; object-fit: contain !important; }
            #student-directory-print .table-responsive { overflow: visible !important; }
            #bulk-password-print-area { width: 100% !important; margin: 0 !important; border: 0 !important; box-shadow: none !important; }
            #bulk-password-print-area .card-header { padding: 0 0 4mm !important; border-bottom: 1px solid #777 !important; }
            #bulk-password-print-area .card-body { padding: 3mm 0 !important; }
            #bulk-password-print-area table { width: 100% !important; font-size: 11pt !important; border-collapse: collapse !important; }
            #bulk-password-print-area th, #bulk-password-print-area td { padding: 2.5mm !important; color: #111 !important; background: #fff !important; vertical-align: middle !important; }
            #bulk-password-print-area .generated-password-value { font-family: monospace; font-size: 12pt; letter-spacing: .3px; }
            #bulk-password-print-area tbody tr { break-inside: avoid !important; page-break-inside: avoid !important; }
        }
        </style>
        </div>
        <div class="tab-pane fade <?php echo $active_student_tab === 'directory' ? 'show active' : ''; ?> student-tab-panel" id="student-directory-panel" role="tabpanel" aria-labelledby="student-directory-tab" tabindex="0">
            <div class="student-tab-heading"><span class="student-tab-heading-icon"><i class="fas fa-address-book"></i></span><div><h2>Student Directory</h2><p>Find, update, print, and manage student accounts.</p></div></div>
        <!-- Student Directory -->
        <div class="card admin-print-area" id="student-directory-print">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="mb-0">Student Directory</h6>
                <button type="button" class="btn btn-outline-primary btn-sm no-print" onclick="window.print()"><i class="fas fa-print me-1"></i> Print / Save PDF</button>
                <?php if ($has_class_id && !empty($classes)): ?>
                <form method="GET" class="d-flex align-items-center mb-0 no-print">
                    <input type="hidden" name="tab" value="students">
                    <input type="hidden" name="student_tab" value="directory">
                    <select name="class_filter" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="0">All Classes</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo ($class_filter == $c['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php endif; ?>
            </div>
            <div class="card-body compact-directory-body">
                <?php if (count($students) === 0): ?>
                    <div class="alert alert-info">No students found for the selected criteria.</div>
                <?php else: ?>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
                        <form method="POST" id="studentStatusBulkForm" class="d-flex flex-wrap align-items-center gap-2">
                            <input type="hidden" name="action" value="set_students_active">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="class_filter" value="<?php echo (int)$class_filter; ?>">
                            <button type="submit" name="target_status" value="0" class="btn btn-outline-danger btn-sm" data-confirm="Deactivate all selected students?"><i class="fas fa-user-slash me-1"></i>Deactivate selected</button>
                            <button type="submit" name="target_status" value="1" class="btn btn-success btn-sm" data-confirm="Activate all selected students?"><i class="fas fa-user-check me-1"></i>Activate selected</button>
                        </form>
                        <span class="small text-muted" id="studentSelectionCount">0 students selected</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered table-striped align-middle compact-student-directory">
                            <colgroup>
                                <col class="no-print" style="width:38px"><col style="width:4%"><col style="width:6%"><col style="width:18%">
                                <col style="width:12%"><col style="width:22%"><col style="width:12%">
                                <col class="no-print" style="width:125px"><col class="no-print" style="width:175px">
                            </colgroup>
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center no-print"><input type="checkbox" id="selectAllStudents" aria-label="Select all students"></th>
                                    <th width="50">#</th>
                                    <th width="70">Photo</th>
                                    <th>Full Name</th>
                                    <th>Admission No.</th>
                                    <th>Email</th>
                                    <th>Class</th>
                                    <th class="no-print">Account Status</th>
                                    <th width="150" class="text-center no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $index => $s): ?>
                                    <tr>
                                        <td class="text-center no-print"><input type="checkbox" class="student-status-checkbox" name="student_ids[]" value="<?php echo (int)$s['id']; ?>" form="studentStatusBulkForm" aria-label="Select <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>"></td>
                                        <td><?php echo $index + 1; ?></td>
                                        <td class="text-center">
                                            <?php if (!empty($s['passport'])): ?>
                                                <img src="../<?php echo htmlspecialchars($s['passport']); ?>" width="38" height="46" class="student-export-photo" loading="lazy" alt="Student photograph">
                                            <?php else: ?>
                                                <img src="../assets/images/default-passport.png" width="38" height="46" class="student-export-photo" style="object-fit:contain;background:#fff;padding:3px" loading="lazy" alt="Default student photograph">
                                            <?php endif; ?>
                                        </td>
                                        <td><strong><?php echo htmlspecialchars($s['full_name']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($s['admission_number'] ?? ''); ?></td>
                                        <td class="student-email"><?php echo htmlspecialchars($s['email']); ?></td>
                                        <td><?php echo htmlspecialchars($s['class_name'] ?? 'Unassigned'); ?></td>
                                        <td class="text-center no-print">
                                            <span class="badge bg-<?php echo !empty($s['is_active']) ? 'success' : 'secondary'; ?> mb-1"><?php echo !empty($s['is_active']) ? 'Active' : 'Deactivated'; ?></span>
                                        </td>
                                        <td class="text-center no-print">
                                            <button type="button" class="btn btn-sm btn-info text-white" 
                                                data-bs-toggle="modal" data-bs-target="#editStudentModal" 
                                                data-id="<?php echo (int)$s['id']; ?>"
                                                data-name="<?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>"
                                                data-admission-number="<?php echo htmlspecialchars($s['admission_number'] ?? '', ENT_QUOTES); ?>"
                                                data-email="<?php echo htmlspecialchars($s['email'], ENT_QUOTES); ?>"
                                                data-passport="<?php echo htmlspecialchars($s['passport'] ?? '', ENT_QUOTES); ?>"
                                                <?php if ($has_class_id): ?>
                                                data-class-id="<?php echo isset($s['class_id']) ? (int)$s['class_id'] : 0; ?>"
                                                <?php endif; ?>>
                                                <i class="fas fa-edit"></i><span class="directory-action-label"> Edit</span>
                                            </button>
                                            <form method="POST" class="d-inline" data-confirm="Delete student?">
                                                <input type="hidden" name="action" value="delete_student">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                <input type="hidden" name="student_id" value="<?php echo (int)$s['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-danger">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <script>
                    (function () {
                        const checkboxes = Array.from(document.querySelectorAll('.student-status-checkbox'));
                        const selectAll = document.getElementById('selectAllStudents');
                        const count = document.getElementById('studentSelectionCount');
                        function updateSelection() {
                            const selected = checkboxes.filter(function (checkbox) { return checkbox.checked; }).length;
                            count.textContent = selected + ' student' + (selected === 1 ? '' : 's') + ' selected';
                            selectAll.checked = checkboxes.length > 0 && selected === checkboxes.length;
                            selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
                        }
                        selectAll.addEventListener('change', function () {
                            checkboxes.forEach(function (checkbox) { checkbox.checked = selectAll.checked; });
                            updateSelection();
                        });
                        checkboxes.forEach(function (checkbox) { checkbox.addEventListener('change', updateSelection); });
                        document.getElementById('studentStatusBulkForm').addEventListener('submit', function (event) {
                            if (!checkboxes.some(function (checkbox) { return checkbox.checked; })) {
                                event.preventDefault();
                                alert('Select at least one student first.');
                            }
                        });
                    })();
                    </script>
                <?php endif; ?>
                <style>
                    .compact-directory-body { padding:.75rem; }
                    .compact-student-directory { margin-bottom:0; font-size:.82rem; }
                    .compact-student-directory th,.compact-student-directory td { padding:.35rem .45rem; vertical-align:middle; }
                    .compact-student-directory th { white-space:nowrap; font-size:.78rem; }
                    .compact-student-directory .student-export-photo { width:50px!important; height:62px!important; object-fit:cover; object-position:center; border-radius:6px; }
                    .compact-student-directory .btn { padding:.2rem .4rem; font-size:.75rem; }
                    .compact-student-directory td:nth-child(5) { overflow-wrap:anywhere; }
                    @media(max-width:767px) { .compact-directory-body { padding:.5rem; } .compact-student-directory { min-width:760px; } }
                </style>
                <?php if ($has_class_id && $class_filter > 0 && count($students) > 0): ?>
                <details class="card mt-4 no-print bulk-student-editor" id="bulkStudentEditor">
                    <summary class="card-header fw-semibold text-primary"><span><i class="fas fa-users-gear me-2"></i>Edit all students in this class</span><i class="fas fa-chevron-down bulk-editor-chevron"></i></summary>
                    <div class="card-body p-3 p-lg-4">
                        <div class="bulk-editor-intro mb-4"><span class="bulk-editor-intro-icon"><i class="fas fa-pen-to-square"></i></span><div><h6 class="mb-1">Class roster editor</h6><p class="text-muted mb-0">Make changes to any student below, then save the class once. Leave a photo empty to keep the current one.</p></div></div>
                        <div class="bulk-email-tools d-flex flex-wrap align-items-center gap-2 mb-3">
                            <span class="small fw-semibold text-secondary me-1">Set email addresses from student names:</span>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="setBulkStudentEmailDomain('famaiis.sch.ng')">@famaiis.sch.ng</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="setBulkStudentEmailDomain('gmail.com')">@gmail.com</button>
                            <span class="form-text m-0">Uses the first and last names in lowercase, separated by a dot. You can edit any address individually.</span>
                        </div>
                        <?php $students_with_passport = 0; foreach ($students as $_st) { if (!empty($_st['passport'])) $students_with_passport++; } ?>
                        <form method="POST" id="bulkDeletePassportsForm" class="d-none">
                            <input type="hidden" name="action" value="bulk_delete_passports">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="class_filter" value="<?php echo (int)$class_filter; ?>">
                            <input type="hidden" name="student_tab" value="directory">
                        </form>
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="bulk_update_students">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="class_filter" value="<?php echo (int)$class_filter; ?>">
                            <input type="hidden" name="student_tab" value="directory">
                            <div class="bulk-email-tools d-flex flex-wrap align-items-center gap-2 mb-3">
                                <div class="w-100"><strong class="small text-secondary">Upload several student photos at once</strong><div class="form-text mt-1">Use the ID shown beside each student’s photo. Rename each image to that ID, with or without its extension (for example, <code>42</code>, <code>42.png</code> or <code>42.webp</code> for ID 42). Select the renamed images below, then click <strong>Upload all</strong>. JPG, PNG, GIF, WebP, BMP, AVIF and TIFF images are supported; the photos will be matched to students and saved together.</div></div>
                                <label class="visually-hidden" for="bulk_student_photos">Choose student photos</label>
                                <input class="form-control form-control-sm" style="max-width:360px" type="file" id="bulk_student_photos" name="student_photos[]" accept="image/*" multiple>
                                <button type="submit" class="btn btn-success btn-sm"><i class="fas fa-cloud-arrow-up me-1"></i>Upload all</button>
                            </div>
                            <?php if ($students_with_passport > 0): ?>
                            <div class="bulk-email-tools border-danger-subtle bg-danger-subtle bg-opacity-10 d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                <div>
                                    <strong class="small text-danger"><i class="fas fa-trash-can me-1"></i>Delete student photos at once</strong>
                                    <div class="form-text mt-1">Tick individual photo checkboxes below to remove specific passports, or delete every photo in this class. Students without a photo automatically show the default avatar (including on report cards).</div>
                                </div>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <label class="form-check-label d-inline-flex align-items-center gap-1 small fw-semibold me-1">
                                        <input type="checkbox" class="form-check-input m-0" id="bulkSelectAllPhotos">
                                        <span>Select all photos (<?php echo $students_with_passport; ?>)</span>
                                    </label>
                                    <span class="badge text-bg-light border text-secondary" id="bulkSelectedPhotosCount">0 selected</span>
                                    <button type="submit" form="bulkDeletePassportsForm" name="delete_mode" value="selected" id="bulkDeleteSelectedPhotosBtn" class="btn btn-outline-danger btn-sm"><i class="fas fa-trash me-1"></i>Delete selected</button>
                                    <button type="submit" form="bulkDeletePassportsForm" name="delete_mode" value="all" id="bulkDeleteAllPhotosBtn" class="btn btn-danger btn-sm"><i class="fas fa-trash-can me-1"></i>Delete all photos</button>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="table-responsive bulk-student-table-wrap">
                                <table class="table align-middle bulk-student-table">
                                    <thead><tr><th>Photo</th><th>Full name</th><th>Email address</th><th>Admission number</th><th>Replace photo</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($students as $s): ?>
                                        <tr>
                                            <td class="text-center"><div class="bulk-student-photo-cell"><?php if (!empty($s['passport'])): ?><img src="../<?php echo htmlspecialchars($s['passport']); ?>" class="bulk-student-avatar" alt="Current student photo"><?php else: ?><img src="../assets/images/default-passport.png" class="bulk-student-avatar" style="object-fit:contain;background:#fff;padding:4px" alt="Default student photo"><?php endif; ?><span class="badge text-bg-light border bulk-student-id">ID <?php echo (int)$s['id']; ?></span><?php if (!empty($s['passport'])): ?><label class="form-check-label d-inline-flex align-items-center gap-1 text-danger mt-1" style="font-size:.7rem;cursor:pointer"><input type="checkbox" class="form-check-input m-0 bulk-delete-photo-checkbox" name="student_ids[]" value="<?php echo (int)$s['id']; ?>" form="bulkDeletePassportsForm" aria-label="Mark photo of <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?> for deletion"><span>Delete</span></label><?php endif; ?></div></td>
                                            <td class="bulk-primary-col"><input id="bulk_name_<?php echo (int)$s['id']; ?>" aria-label="Full name for <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>" class="form-control bulk-student-primary-input" name="student_name[<?php echo (int)$s['id']; ?>]" value="<?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>" autocomplete="name" required></td>
                                            <td class="bulk-primary-col"><input id="bulk_email_<?php echo (int)$s['id']; ?>" aria-label="Email address for <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>" class="form-control bulk-student-primary-input" type="email" name="student_email[<?php echo (int)$s['id']; ?>]" value="<?php echo htmlspecialchars($s['email'], ENT_QUOTES); ?>" autocomplete="email" required></td>
                                            <td><input id="bulk_admission_<?php echo (int)$s['id']; ?>" aria-label="Admission number for <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>" class="form-control bulk-student-secondary-input" name="student_admission[<?php echo (int)$s['id']; ?>]" value="<?php echo htmlspecialchars($s['admission_number'] ?? '', ENT_QUOTES); ?>" maxlength="100"></td>
                                            <td><input id="bulk_photo_<?php echo (int)$s['id']; ?>" aria-label="Replacement photo for <?php echo htmlspecialchars($s['full_name'], ENT_QUOTES); ?>" class="form-control form-control-sm bulk-student-secondary-input" type="file" name="student_photo[<?php echo (int)$s['id']; ?>]" accept="image/*"></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="bulk-editor-actions"><span class="text-muted small"><i class="fas fa-circle-info me-1"></i><?php echo count($students); ?> students in this class</span><button type="submit" class="btn btn-primary btn-lg px-4"><i class="fas fa-save me-2"></i>Save all students</button></div>
                        </form>
                    </div>
                </details>
                <script>
                (function () {
                    const form = document.getElementById('bulkDeletePassportsForm');
                    const selectAll = document.getElementById('bulkSelectAllPhotos');
                    const count = document.getElementById('bulkSelectedPhotosCount');
                    if (!form || !selectAll || !count) return;
                    const checkboxes = Array.from(document.querySelectorAll('.bulk-delete-photo-checkbox'));
                    function updatePhotoSelection() {
                        const selected = checkboxes.filter(cb => cb.checked).length;
                        count.textContent = selected + ' selected';
                        selectAll.checked = checkboxes.length > 0 && selected === checkboxes.length;
                        selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
                    }
                    selectAll.addEventListener('change', function () {
                        checkboxes.forEach(cb => { cb.checked = selectAll.checked; });
                        updatePhotoSelection();
                    });
                    checkboxes.forEach(cb => cb.addEventListener('change', updatePhotoSelection));
                    form.addEventListener('submit', function (event) {
                        if (form.dataset.bulkDeleteConfirmed === 'true') {
                            delete form.dataset.bulkDeleteConfirmed;
                            return;
                        }
                        const submitter = event.submitter;
                        const mode = submitter ? submitter.value : 'selected';
                        if (mode !== 'all') {
                            const selected = checkboxes.filter(cb => cb.checked).length;
                            if (selected === 0) {
                                event.preventDefault();
                                if (window.AppNotifications?.show) {
                                    window.AppNotifications.show('Select at least one student photo to delete, or click "Delete all photos".', { type: 'warning', title: 'Please check' });
                                } else {
                                    alert('Select at least one student photo to delete, or click "Delete all photos".');
                                }
                                return;
                            }
                        }
                        event.preventDefault();
                        const selected = checkboxes.filter(cb => cb.checked).length;
                        const message = mode === 'all'
                            ? 'Delete ALL ' + checkboxes.length + ' student passport photo' + (checkboxes.length === 1 ? '' : 's') + ' in this class? Students will revert to the default avatar.'
                            : 'Delete ' + selected + ' selected student passport photo' + (selected === 1 ? '' : 's') + '? Students will revert to the default avatar.';
                        if (window.AppNotifications?.confirm) {
                            window.AppNotifications.confirm(message, {
                                type: 'danger',
                                title: 'Confirm this change',
                                confirmText: 'Yes, delete'
                            }).then(function (accepted) {
                                if (!accepted) return;
                                form.dataset.bulkDeleteConfirmed = 'true';
                                if (submitter && submitter.form === form) form.requestSubmit(submitter);
                                else form.requestSubmit();
                            });
                        } else if (confirm(message)) {
                            form.dataset.bulkDeleteConfirmed = 'true';
                            if (submitter && submitter.form === form) form.requestSubmit(submitter);
                            else form.requestSubmit();
                        }
                    });
                })();
                </script>
                <style>
                    .bulk-student-editor { overflow: hidden; border: 1px solid #dce5f1; border-radius: 16px; box-shadow: 0 8px 28px rgba(31,54,88,.07); }
                    .bulk-student-editor > summary { display:flex; align-items:center; justify-content:space-between; padding:1.1rem 1.35rem; background:linear-gradient(110deg,#f2f7ff,#fff); color:#2455a6!important; list-style:none; }
                    .bulk-student-editor > summary::-webkit-details-marker { display:none; }
                    .bulk-editor-chevron { transition:transform .2s ease; }
                    .bulk-student-editor[open] .bulk-editor-chevron { transform:rotate(180deg); }
                    .bulk-editor-intro { display:flex; align-items:center; gap:1rem; }
                    .bulk-editor-intro-icon { width:46px; height:46px; display:grid; place-items:center; flex:0 0 46px; border-radius:14px; background:#e8f0ff; color:#3169c9; font-size:1.1rem; }
                    .bulk-editor-intro h6 { font-size:1.05rem; font-weight:700; color:#23344d; }
                    .bulk-student-table-wrap { border:1px solid #e0e7f0; border-radius:12px; }
                    .bulk-student-table { min-width:1050px; margin-bottom:0; }
                    .bulk-student-table thead th { padding:.85rem .75rem; border-bottom:1px solid #dce5f1; background:#f5f8fc; color:#53657e; font-size:.8rem; font-weight:700; white-space:nowrap; }
                    .bulk-student-table tbody tr:nth-child(even) { background:#fafcff; }
                    .bulk-student-table td { padding:.7rem; border-color:#e8edf4; }
                    .bulk-student-table .bulk-primary-col { min-width:245px; }
                    .bulk-student-photo-cell { display:grid; justify-items:center; gap:.25rem; color:#8492a6; font-size:.72rem; }
                    .bulk-student-avatar { width:46px; height:52px; display:block; border-radius:10px; object-fit:cover; background:#edf2f9; }
                    .bulk-student-avatar-empty { display:grid; place-items:center; color:#8091a8; font-size:1.2rem; }
                    .bulk-student-id { color:#31445f!important; font-size:.75rem; user-select:all; }
                    .bulk-student-primary-input { height:40px; min-height:40px; padding:.4rem .65rem; border:1px solid #cbd5e1; border-radius:8px; font-size:.84rem; font-weight:500; color:#18283e; }
                    .bulk-student-primary-input:focus,.bulk-student-secondary-input:focus { border-color:#5487df; box-shadow:0 0 0 .22rem rgba(49,105,201,.13); }
                    .bulk-student-secondary-input { height:38px; min-height:38px; padding:.35rem .55rem; border-color:#d5deea; border-radius:8px; font-size:.8rem!important; }
                    .bulk-student-table .form-control { font-size:.84rem; }
                    .bulk-editor-actions { position:sticky; bottom:0; display:flex; align-items:center; justify-content:space-between; gap:1rem; margin:1.25rem -1.5rem -1.5rem; padding:1rem 1.5rem; border-top:1px solid #e2e8f0; background:rgba(255,255,255,.96); backdrop-filter:blur(8px); }
                    @media(max-width:576px) { .bulk-editor-actions { margin:1rem -1rem -1rem; padding:.85rem 1rem; } .bulk-editor-actions .btn { font-size:.95rem; } }
                </style>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

</div>
<!-- Edit Student Modal -->
<div class="modal fade" id="editStudentModal" tabindex="-1" aria-labelledby="editStudentModalLabel" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="editStudentModalLabel">Edit Student</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="update_student">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="student_id" id="edit_student_id">
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label" for="edit_full_name">Full Name</label>
            <input type="text" class="form-control" name="edit_full_name" id="edit_full_name" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="edit_email">Email</label>
            <input type="email" class="form-control" name="edit_email" id="edit_email" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="edit_admission_number">Admission Number</label>
            <input type="text" class="form-control" name="edit_admission_number" id="edit_admission_number" maxlength="100">
          </div>
          <div class="mb-3">
            <label class="form-label" for="edit_passport">Passport Photograph (Optional)</label>
            <div class="mb-2">
                <img id="current_passport_preview" src="" alt="Current Passport" style="max-width: 100px; max-height: 100px; border-radius: 5px; display: none;">
            </div>
            <input type="file" class="form-control" id="edit_passport" name="edit_passport" accept="image/*">
            <div class="form-text">Leave blank to keep the current passport.</div>
          </div>
          <?php if ($has_class_id): ?>
          <div class="mb-3">
            <label class="form-label" for="edit_class_id">Class</label>
            <select class="form-select" name="edit_class_id" id="edit_class_id" required>
                <option value="">Select Class</option>
                <?php foreach ($classes as $c): ?>
                    <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
                <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <div class="mb-3">
            <label class="form-label" for="edit_new_password">Set / change student password</label>
            <div class="input-group">
              <input type="password" class="form-control" id="edit_new_password" name="new_password" minlength="8" autocomplete="new-password">
              <button type="button" class="btn btn-outline-primary" onclick="generateIndividualStudentPassword()">Generate</button>
            </div>
            <div class="form-text">Leave blank to keep the current password. Generated passwords use the simple format Famaiis123.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary">Save changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
let pendingBulkPasswordForm = null;

function showBulkPasswordConfirmDialog(form) {
    const classChoice = form.elements.target_class_id;
    const selectedOption = classChoice.options[classChoice.selectedIndex];
    const scope = selectedOption.dataset.scope || 'Selected students';
    const count = Number(selectedOption.dataset.count || 0);
    document.getElementById('bulkPasswordConfirmScope').textContent = scope;
    document.getElementById('bulkPasswordConfirmCount').textContent = count + (count === 1 ? ' student password will change' : ' student passwords will change');
    pendingBulkPasswordForm = form;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkPasswordConfirmModal')).show();
    return false;
}

const bulkPasswordForm = document.getElementById('bulkPasswordGenerationForm');
if (bulkPasswordForm) {
    bulkPasswordForm.addEventListener('submit', function (event) {
        event.preventDefault();
        showBulkPasswordConfirmDialog(this);
    });
}

function submitBulkPasswordGeneration() {
    if (!pendingBulkPasswordForm) return;
    const button = document.getElementById('confirmBulkPasswordButton');
    button.disabled = true;
    button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Generating…';
    pendingBulkPasswordForm.submit();
}

function generateIndividualStudentPassword() {
    const bytes = new Uint32Array(1);
    window.crypto.getRandomValues(bytes);
    const password = 'Famaiis' + String(100 + (bytes[0] % 900));
    const field = document.getElementById('edit_new_password');
    field.type = 'text';
    field.value = password;
}

function studentEmailFromFullName(fullName, domain) {
    const nameParts = fullName.trim().toLocaleLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .split(/\s+/).map(function (part) { return part.replace(/[^a-z0-9]/g, ''); })
        .filter(Boolean);
    if (!nameParts.length) return '';
    const localPart = nameParts.length > 1 ? nameParts[0] + '.' + nameParts[nameParts.length - 1] : nameParts[0];
    return localPart + '@' + domain;
}

function setRegistrationStudentEmailDomain(domain) {
    const nameField = document.getElementById('student_full_name');
    const emailField = document.getElementById('student_email');
    if (!nameField || !emailField) return;
    const email = studentEmailFromFullName(nameField.value, domain);
    if (email) emailField.value = email;
}

function setBulkStudentEmailDomain(domain) {
    const editor = document.getElementById('bulkStudentEditor');
    if (!editor) return;
    editor.querySelectorAll('tbody tr').forEach(function (row) {
        const nameField = row.querySelector('input[name^="student_name["]');
        const emailField = row.querySelector('input[name^="student_email["]');
        if (!nameField || !emailField) return;
        const email = studentEmailFromFullName(nameField.value, domain);
        if (email) emailField.value = email;
    });
}

(function(){
  // Add Student Passport Preview
  var addPassport = document.getElementById('add_student_passport');
  if (addPassport) {
    addPassport.addEventListener('change', function(e) {
      var reader = new FileReader();
      reader.onload = function(e) {
        var preview = document.getElementById('add_passport_preview');
        if (preview) {
          preview.src = e.target.result;
          preview.style.objectFit = 'cover';
          preview.style.background = '';
          preview.style.padding = '';
          preview.classList.remove('d-none');
          var placeholder = document.getElementById('add_passport_placeholder');
          if (placeholder) placeholder.classList.add('d-none');
        }
      }
      if (this.files && this.files[0]) {
        reader.readAsDataURL(this.files[0]);
      }
    });
  }

  // Edit Student Passport Preview
  var editPassport = document.getElementById('edit_passport');
  if (editPassport) {
    editPassport.addEventListener('change', function(e) {
      var reader = new FileReader();
      reader.onload = function(e) {
        var preview = document.getElementById('current_passport_preview');
        if (preview) {
          preview.src = e.target.result;
          preview.style.objectFit = 'cover';
          preview.style.background = '';
          preview.style.padding = '';
          preview.style.display = 'block';
        }
      }
      if (this.files && this.files[0]) {
        reader.readAsDataURL(this.files[0]);
      }
    });
  }

  var modal = document.getElementById('editStudentModal');
  if (!modal) return;
  
  // Move modal to the body to prevent stacking context/backdrop issues
  document.body.appendChild(modal);

  modal.addEventListener('show.bs.modal', function (event) {
    var button = event.relatedTarget;
    var sid = button.getAttribute('data-id');
    var name = button.getAttribute('data-name');
    var admissionNumber = button.getAttribute('data-admission-number');
    var email = button.getAttribute('data-email');
    var classId = button.getAttribute('data-class-id');
    var passport = button.getAttribute('data-passport');

    document.getElementById('edit_student_id').value = sid || '';
    document.getElementById('edit_full_name').value = name || '';
    document.getElementById('edit_admission_number').value = admissionNumber || '';
    document.getElementById('edit_email').value = email || '';
    
    var passportPreview = document.getElementById('current_passport_preview');
    if (passport) {
        // Adjust for root vs relative paths if needed, assuming relative to site root or admin folder
        var path = passport.startsWith('../') ? passport : '../' + passport;
        passportPreview.src = path;
        passportPreview.style.objectFit = 'cover';
        passportPreview.style.background = '';
        passportPreview.style.padding = '';
        passportPreview.style.display = 'block';
    } else {
        passportPreview.src = '../assets/images/default-passport.png';
        passportPreview.style.objectFit = 'contain';
        passportPreview.style.background = '#fff';
        passportPreview.style.padding = '6px';
        passportPreview.style.display = 'block';
    }

    var classSelect = document.getElementById('edit_class_id');
    if (classSelect && classId) {
        classSelect.value = classId;
    }
    document.getElementById('edit_new_password').value = '';
    document.getElementById('edit_new_password').type = 'password';
  });
})();

</script>

<?php
// Add this after the existing content, just before the closing PHP tag
// Fetch classes for the retake form
$retake_classes = [];
$current_overrides = [];
try {
    $stmt = $mysqli->prepare("SELECT id, name FROM classes ORDER BY name");
    if ($stmt) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $retake_classes[] = $row;
        }
        $stmt->close();
    }
} catch (Exception $e) {
    // Handle error silently
}
try {
    $overrideQuery = $mysqli->query("SELECT erl.id AS override_id, erl.student_id, erl.exam_subject_id, erl.republished_at, erl.reason,
            u.full_name, u.email, c.name AS class_name, e.title AS exam_title, s.name AS subject_name,
            (SELECT CASE WHEN a.submitted_at IS NULL THEN 'in_progress' ELSE 'completed' END
             FROM exam_attempts a
             WHERE a.student_id=erl.student_id AND a.exam_subject_id=erl.exam_subject_id
               AND (a.submitted_at IS NULL OR a.started_at >= erl.republished_at)
             ORDER BY a.started_at DESC, a.id DESC LIMIT 1) AS attempt_status
        FROM exam_republish_log erl
        JOIN users u ON u.id=erl.student_id
        LEFT JOIN classes c ON c.id=u.class_id
        LEFT JOIN exams e ON e.id=erl.exam_id
        LEFT JOIN exam_subjects es ON es.id=erl.exam_subject_id
        LEFT JOIN subjects s ON s.id=es.subject_id
        WHERE erl.revoked_at IS NULL
          AND NOT EXISTS (SELECT 1 FROM exam_attempts used WHERE used.student_id=erl.student_id AND used.exam_subject_id=erl.exam_subject_id AND used.submitted_at >= erl.republished_at)
        ORDER BY erl.republished_at DESC, u.full_name");
    if ($overrideQuery) {
        while ($row = $overrideQuery->fetch_assoc()) $current_overrides[] = $row;
        $overrideQuery->close();
    }
} catch (Exception $e) {
    $message = 'Could not load active overrides: ' . $e->getMessage();
}
try {
    $groupOverrideQuery = $mysqli->query("SELECT gro.id AS override_id, gro.student_id, gro.group_id, gro.granted_at, gro.reason,
            u.full_name, u.email, c.name AS class_name, e.title AS exam_title, eg.title AS group_title,
            CASE WHEN gro.consumed_at IS NOT NULL THEN 'completed' ELSE 'not_started' END AS attempt_status
        FROM exam_group_retake_overrides gro
        JOIN users u ON u.id=gro.student_id
        JOIN exam_groups eg ON eg.id=gro.group_id
        LEFT JOIN classes c ON c.id=eg.class_id
        LEFT JOIN exams e ON e.id=(SELECT es.exam_id FROM exam_group_items egi JOIN exam_subjects es ON es.id=egi.exam_subject_id WHERE egi.group_id=eg.id ORDER BY egi.tab_order ASC LIMIT 1)
        WHERE gro.revoked_at IS NULL AND gro.consumed_at IS NULL
        ORDER BY gro.granted_at DESC, u.full_name");
    if ($groupOverrideQuery) {
        while ($row = $groupOverrideQuery->fetch_assoc()) {
            $row['is_group_override'] = true;
            $current_overrides[] = $row;
        }
        $groupOverrideQuery->close();
    }
} catch (Exception $e) {
    // The migration may not have been applied yet; regular overrides remain available.
}
?>

<div class="tab-pane fade <?php echo $active_student_tab === 'override' ? 'show active' : ''; ?> student-tab-panel" id="examination-override-panel" role="tabpanel" aria-labelledby="examination-override-tab" tabindex="0">
    <div class="student-tab-heading"><span class="student-tab-heading-icon"><i class="fas fa-rotate"></i></span><div><h2>Examination Override</h2><p>Authorize a student to retake selected exam subjects or a complete group exam.</p></div></div>
<?php if ($message): ?><div class="alert alert-info alert-dismissible fade show" role="alert"><?php echo htmlspecialchars($message); ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endif; ?>
<div class="card mb-4">
    <div class="card-header bg-white d-flex justify-content-between align-items-center"><h5 class="mb-0">Current Student Overrides</h5><span class="badge bg-warning text-dark"><?php echo count($current_overrides); ?> active</span></div>
    <div class="card-body p-0">
        <?php if (!$current_overrides): ?>
            <p class="text-muted p-3 mb-0">There are no active student overrides.</p>
        <?php else: ?>
            <div class="table-responsive"><table class="table table-sm table-striped align-middle mb-0">
                <thead><tr><th>Student</th><th>Class</th><th>Examination</th><th>Subject</th><th>Granted</th><th>Paper status</th><th>Action</th></tr></thead>
                <tbody><?php foreach ($current_overrides as $override): $paperStarted = !empty($override['attempt_status']); $isGroupOverride = !empty($override['is_group_override']); ?>
                    <tr>
                        <td><?php echo htmlspecialchars($override['full_name'] . ' (' . $override['email'] . ')'); ?><div class="small text-muted"><?php echo htmlspecialchars($override['reason'] ?? ''); ?></div></td>
                        <td><?php echo htmlspecialchars($override['class_name'] ?? 'Unassigned'); ?></td>
                        <td><?php echo htmlspecialchars($override['exam_title'] ?? 'Exam removed'); ?></td>
                        <td><?php echo htmlspecialchars($isGroupOverride ? ('Group: ' . ($override['group_title'] ?? 'Group removed')) : ($override['subject_name'] ?? 'Subject removed')); ?></td>
                        <td><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($isGroupOverride ? $override['granted_at'] : $override['republished_at']))); ?></td>
                        <td><?php echo $paperStarted ? ($isGroupOverride ? '<span class="badge bg-secondary">Not started</span>' : ($override['attempt_status'] === 'completed' ? '<span class="badge bg-success">Submitted</span>' : '<span class="badge bg-primary">Started</span>')) : '<span class="badge bg-secondary">Not started</span>'; ?></td>
                        <td><?php if (!$paperStarted): ?>
                            <form method="POST" class="d-inline" data-confirm="Recall this override? The student will no longer be able to start this paper.">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                <input type="hidden" name="student_tab" value="override">
                                <input type="hidden" name="action" value="<?php echo $isGroupOverride ? 'recall_group_override' : 'recall_single_override'; ?>">
                                <input type="hidden" name="override_id" value="<?php echo (int)$override['override_id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Recall</button>
                            </form>
                        <?php else: ?><span class="small text-muted">Paper already started</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </div>
</div>
<!-- Retake Exam Section -->
<div class="row">
    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-warning text-dark">
                <h5 class="mb-0">Examination Override</h5>
            </div>
            <div class="card-body">
                <p class="text-muted small">Authorize students to retake specific examination subjects</p>
                <form method="POST" id="retakeForm">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="student_tab" value="override">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Target Classes</label>
                                <div id="retake_class_list" class="retake-class-list border rounded p-2">
                                    <?php foreach ($retake_classes as $c): ?>
                                        <label class="form-check retake-student-choice"><input class="form-check-input retake-class-checkbox" type="checkbox" name="class_ids[]" value="<?php echo (int)$c['id']; ?>" data-class-name="<?php echo htmlspecialchars($c['name'], ENT_QUOTES); ?>"><span class="form-check-label"><?php echo htmlspecialchars($c['name']); ?></span></label>
                                    <?php endforeach; ?>
                                    <?php if (!$retake_classes): ?><span class="text-muted small">No classes available.</span><?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Students</label>
                                <div id="retake_student_list" class="retake-student-list border rounded p-2" aria-live="polite">
                                    <span class="text-muted small">Choose a class to load students.</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Examination</label>
                                <select class="form-select" id="retake_exam_id" name="exam_id" required disabled>
                                    <option value="">Choose class first...</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Exam Subjects</label>
                                <div id="retake_subject_list" class="retake-subject-list border rounded p-2" aria-live="polite"><span class="text-muted small">Choose class and examination first.</span></div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Group Exams</label>
                                <div id="retake_group_list" class="retake-subject-list border rounded p-2" aria-live="polite"><span class="text-muted small">Choose classes and an examination first.</span></div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Authorization Reason</label>
                        <textarea class="form-control" id="reason" name="reason" rows="2" placeholder="Required when granting an override..."></textarea>
                    </div>
                    <button type="submit" name="action" value="retake_exam" class="btn btn-warning" onclick="document.getElementById('reason').required=true">
                        Grant Retake Permission
                    </button>
                    <button type="submit" name="action" value="recall_exam" class="btn btn-outline-danger ms-2" onclick="document.getElementById('reason').required=false" formnovalidate>
                        Recall Override
                    </button>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Guidelines Sidebar -->
    <div class="col-md-4">
        <div class="card bg-light">
            <div class="card-header bg-secondary text-white">
                <h6 class="mb-0">Security Protocol</h6>
            </div>
            <div class="card-body small">
                <ul class="mb-0">
                    <li class="mb-2">Retake permissions are logged for auditing purposes.</li>
                    <li class="mb-2">Previous scores will be archived, not overwritten.</li>
                    <li>The student must re-login to see the activated exam.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
</div>
</div>

<script>
var studentList = document.getElementById('retake_student_list');
var examSelect = document.getElementById('retake_exam_id');
var subjectList = document.getElementById('retake_subject_list');
var groupList = document.getElementById('retake_group_list');
var loadedSubjects = [];
var selectedClassesForGroups = [];

function renderOverrideStudents(classes, studentsByClass) {
    studentList.innerHTML = '';
    var students = [];
    classes.forEach(function(classBox) {
        (studentsByClass[classBox.value] || []).forEach(function(student) {
            students.push({id: student.id, full_name: student.full_name, class_id: classBox.value, class_name: classBox.dataset.className});
        });
    });
    if (!students.length) {
        studentList.innerHTML = '<span class="text-muted small">No students found in the selected classes.</span>';
        return;
    }
    var tools = document.createElement('div');
    tools.className = 'd-flex justify-content-between align-items-center border-bottom pb-2 mb-2';
    var count = document.createElement('span');
    count.className = 'small text-muted';
    count.textContent = students.length + ' students';
    var selectAllLabel = document.createElement('label');
    selectAllLabel.className = 'form-check mb-0 small';
    var selectAll = document.createElement('input');
    selectAll.type = 'checkbox';
    selectAll.className = 'form-check-input';
    var selectAllText = document.createElement('span');
    selectAllText.className = 'form-check-label';
    selectAllText.textContent = 'Select all';
    selectAllLabel.append(selectAll, selectAllText);
    tools.append(count, selectAllLabel);
    studentList.appendChild(tools);
    var choices = document.createElement('div');
    choices.className = 'retake-student-choices';
    students.forEach(function(student) {
        var label = document.createElement('label');
        label.className = 'form-check retake-student-choice';
        var checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input retake-student-checkbox';
        checkbox.name = 'student_ids[]';
        checkbox.value = student.id;
        checkbox.dataset.classId = student.class_id;
        var name = document.createElement('span');
        name.className = 'form-check-label';
        name.textContent = student.full_name;
        var className = document.createElement('span');
        className.className = 'retake-student-class';
        className.textContent = student.class_name;
        var details = document.createElement('span');
        details.append(name, className);
        label.append(checkbox, details);
        choices.appendChild(label);
    });
    studentList.appendChild(choices);
    selectAll.addEventListener('change', function() {
        choices.querySelectorAll('.retake-student-checkbox').forEach(function(checkbox) { checkbox.checked = selectAll.checked; });
    });
    choices.addEventListener('change', function() {
        var checkboxes = Array.from(choices.querySelectorAll('.retake-student-checkbox'));
        selectAll.checked = checkboxes.every(function(checkbox) { return checkbox.checked; });
        selectAll.indeterminate = checkboxes.some(function(checkbox) { return checkbox.checked; }) && !selectAll.checked;
    });
}

function renderOverrideSubjects() {
    subjectList.innerHTML = '';
    var examId = examSelect.value;
    loadOverrideGroups();
    var subjects = loadedSubjects.filter(function(subject) { return subject.exam_id.toString() === examId; });
    if (!examId || !subjects.length) {
        subjectList.innerHTML = '<span class="text-muted small">Choose an examination to load subjects.</span>';
        return;
    }
    var choices = document.createElement('div');
    choices.className = 'retake-subject-choices';
    subjects.forEach(function(subject) {
        var label = document.createElement('label');
        label.className = 'form-check retake-student-choice';
        var checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input retake-subject-checkbox';
        checkbox.name = 'exam_subject_ids[]';
        checkbox.value = subject.id;
        checkbox.dataset.classId = subject.class_id;
        var name = document.createElement('span');
        name.className = 'form-check-label';
        name.textContent = subject.subject_name;
        var className = document.createElement('span');
        className.className = 'retake-student-class';
        className.textContent = subject.class_name;
        var details = document.createElement('span');
        details.append(name, className);
        label.append(checkbox, details);
        choices.appendChild(label);
    });
    subjectList.appendChild(choices);
}

function renderOverrideGroups(groupsByClass) {
    groupList.innerHTML = '';
    var examId = examSelect.value;
    var groups = [];
    selectedClassesForGroups.forEach(function(classBox) {
        (groupsByClass[classBox.value] || []).forEach(function(group) {
            groups.push(group);
        });
    });
    if (!examId) {
        groupList.innerHTML = '<span class="text-muted small">Choose an examination to load groups.</span>';
        return;
    }
    if (!groups.length) {
        groupList.innerHTML = '<span class="text-muted small">No group exams are available for this examination and class selection.</span>';
        return;
    }
    groups.forEach(function(group) {
        var label = document.createElement('label');
        label.className = 'form-check retake-student-choice';
        var checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input retake-group-checkbox';
        checkbox.name = 'group_ids[]';
        checkbox.value = group.id;
        checkbox.dataset.classId = group.class_id;
        var details = document.createElement('span');
        var name = document.createElement('span');
        name.className = 'form-check-label';
        name.textContent = group.title;
        var className = document.createElement('span');
        className.className = 'retake-student-class';
        className.textContent = group.class_name + ' · ' + group.subject_count + ' subjects';
        details.append(name, className);
        label.append(checkbox, details);
        groupList.appendChild(label);
    });
}

function loadOverrideGroups() {
    var examId = examSelect.value;
    if (!examId || !selectedClassesForGroups.length) {
        renderOverrideGroups({});
        return;
    }
    groupList.innerHTML = '<span class="text-muted small">Loading groups...</span>';
    Promise.all(selectedClassesForGroups.map(function(classBox) {
        var url = 'get_exam_groups.php?class_id=' + encodeURIComponent(classBox.value) + '&exam_id=' + encodeURIComponent(examId);
        return fetch(url).then(function(response) { return response.json(); }).then(function(groups) {
            return {classId: classBox.value, groups: groups};
        });
    })).then(function(results) {
        var groupsByClass = {};
        results.forEach(function(result) { groupsByClass[result.classId] = result.groups; });
        renderOverrideGroups(groupsByClass);
    }).catch(function() {
        groupList.innerHTML = '<span class="text-danger small">Could not load group exams.</span>';
    });
}

function loadOverrideSelections() {
    var selectedClasses = Array.from(document.querySelectorAll('.retake-class-checkbox:checked'));
    studentList.innerHTML = '<span class="text-muted small">Loading students...</span>';
    subjectList.innerHTML = '<span class="text-muted small">Loading subjects...</span>';
    examSelect.innerHTML = '<option value="">Loading examinations...</option>';
    examSelect.disabled = true;
    if (!selectedClasses.length) {
        selectedClassesForGroups = [];
        studentList.innerHTML = '<span class="text-muted small">Choose one or more classes to load students.</span>';
        subjectList.innerHTML = '<span class="text-muted small">Choose classes and an examination first.</span>';
        groupList.innerHTML = '<span class="text-muted small">Choose classes and an examination first.</span>';
        examSelect.innerHTML = '<option value="">Choose classes first...</option>';
        return;
    }
    Promise.all(selectedClasses.map(function(classBox) {
        var classId = encodeURIComponent(classBox.value);
        return Promise.all([
            fetch('get_students_by_class.php?class_id=' + classId).then(function(response) { return response.json(); }),
            fetch('get_exam_subjects.php?class_id=' + classId).then(function(response) { return response.json(); })
        ]).then(function(results) { return {classBox: classBox, students: results[0], subjects: results[1]}; });
    })).then(function(results) {
        selectedClassesForGroups = selectedClasses;
        var studentsByClass = {};
        loadedSubjects = [];
        results.forEach(function(result) {
            studentsByClass[result.classBox.value] = result.students;
            result.subjects.forEach(function(subject) { loadedSubjects.push(subject); });
        });
        renderOverrideStudents(selectedClasses, studentsByClass);
        var exams = new Map();
        loadedSubjects.forEach(function(subject) { exams.set(subject.exam_id.toString(), subject.exam_title); });
        examSelect.innerHTML = '<option value="">Select Examination</option>';
        exams.forEach(function(title, id) {
            var option = document.createElement('option');
            option.value = id;
            option.textContent = title;
            examSelect.appendChild(option);
        });
        examSelect.disabled = exams.size === 0;
        if (!exams.size) examSelect.innerHTML = '<option value="">No published exams for these classes</option>';
        renderOverrideSubjects();
    }).catch(function(error) {
        console.error('Error loading override choices:', error);
        studentList.innerHTML = '<span class="text-danger small">Could not load class choices.</span>';
        subjectList.innerHTML = '<span class="text-danger small">Could not load exam subjects.</span>';
        groupList.innerHTML = '<span class="text-danger small">Could not load group exams.</span>';
        examSelect.innerHTML = '<option value="">Could not load examinations</option>';
    });
}

document.querySelectorAll('.retake-class-checkbox').forEach(function(checkbox) {
    checkbox.addEventListener('change', loadOverrideSelections);
});
examSelect.addEventListener('change', renderOverrideSubjects);

document.getElementById('retakeForm').addEventListener('submit', function(event) {
    if (!this.querySelector('.retake-student-checkbox:checked')) {
        event.preventDefault();
        alert('Select at least one student.');
        return;
    }
    if (!this.querySelector('.retake-subject-checkbox:checked') && !this.querySelector('.retake-group-checkbox:checked')) {
        event.preventDefault();
        alert('Select at least one exam subject or group exam.');
        return;
    }
    if (event.submitter && event.submitter.value === 'retake_exam' && !document.getElementById('reason').value.trim()) {
        event.preventDefault();
        document.getElementById('reason').required = true;
        document.getElementById('reason').reportValidity();
    }
});
</script>
