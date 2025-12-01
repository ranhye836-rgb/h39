<?php
// Include configuration and database connection
require_once '../config/config.php';

// Helper function to upload doctor profile images.
// Validates file size/type, ensures image is safe, then moves it to uploads/doctors.
// Returns relative path on success, or null on failure.
if (!function_exists('upload_doctor_photo')) {
    function upload_doctor_photo(?array $file, string $dest = __DIR__ . '/../uploads/doctors'): ?string {
        if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }

        $size = (int)($file['size'] ?? 0);
        // Allow images up to 5MB to accommodate high‑quality downloads
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            return null;
        }

        // Allowed MIME types -> file extensions
        $allowed = [
            'image/jpeg'        => 'jpg',
            'image/jpg'         => 'jpg',
            'image/pjpeg'       => 'jpg',
            'image/pjpg'        => 'jpg',
            'image/jfif'        => 'jpg',
            'image/png'         => 'png',
            'image/x-png'       => 'png',
            'image/gif'         => 'gif',
            'image/webp'        => 'webp',
        ];
        // Fallback map from common extensions to canonical extension
        $extensionFallbackMap = [
            'jpeg' => 'jpg',
            'jpg'  => 'jpg',
            'jpe'  => 'jpg',
            'jfif' => 'jpg',
            'pjpeg'=> 'jpg',
            'pjp'  => 'jpg',
            'pjpg' => 'jpg',
            'png'  => 'png',
            'gif'  => 'gif',
            'webp' => 'webp',
        ];
        // Detect MIME type using finfo or mime_content_type
        $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
        $mime  = $finfo ? $finfo->file($file['tmp_name']) : (@mime_content_type($file['tmp_name']) ?: '');
        // Use exif_imagetype() if available for more reliable detection
        if (function_exists('exif_imagetype')) {
            $exifType = @exif_imagetype($file['tmp_name']);
            if ($exifType !== false) {
                $mime = image_type_to_mime_type($exifType);
            }
        }
        // Determine extension based on MIME or original file extension
        $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        $ext = $allowed[$mime] ?? ($extensionFallbackMap[$extension] ?? null);
        if ($ext === null) {
            return null;
        }
        // Ensure the file is actually an image
        if (!@getimagesize($file['tmp_name'])) {
            return null;
        }

        // Ensure destination directory exists
        if (!is_dir($dest)) {
            @mkdir($dest, 0755, true);
        }
        // Build random filename to avoid collisions
        $filename = bin2hex(random_bytes(8)) . '_' . time() . '.' . $ext;
        $destPath = rtrim($dest, '/\\') . DIRECTORY_SEPARATOR . $filename;
        // Move uploaded file to destination
        if (!is_uploaded_file($file['tmp_name']) || !move_uploaded_file($file['tmp_name'], $destPath)) {
            return null;
        }

        // Return relative path used by the application
        return 'uploads/doctors/' . $filename;
    }
}

// Access control: ensure current session is an admin. Otherwise redirect to admin login.
if (!isset($_SESSION['admin_id']) || $_SESSION['user_type'] !== 'admin') {
    header('Location: admin_login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
    exit();
}

// Current admin ID and messages used across actions
$admin_id = $_SESSION['admin_id'];
$success_message = '';
$error_message   = '';

// Determine current action and selected user ID (edit/delete)
$action  = $_GET['action'] ?? 'list';
$user_id = isset($_GET['id']) ? (int) $_GET['id'] : null;

// Simple helper to HTML‑escape values
function h($v)
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function resolveQualificationId(PDO $pdo, string $qualification): ?int
{
    $name = trim($qualification);
    if ($name === '') {
        return null;
    }

    $lookup = $pdo->prepare('SELECT id FROM qualifications WHERE name = ? LIMIT 1');
    $lookup->execute([$name]);
    $row = $lookup->fetch();
    if ($row) {
        return (int) $row['id'];
    }

    try {
        $insert = $pdo->prepare('INSERT INTO qualifications (name) VALUES (?)');
        $insert->execute([$name]);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
       
        $lookup->execute([$name]);
        $row = $lookup->fetch();
        if ($row) {
            return (int) $row['id'];
        }
        throw $e;
    }
}
function parseQualificationList(string $raw): array
{
    $parts = array_map('trim', explode(',', $raw));
    $parts = array_filter($parts, static fn($part) => $part !== '');
    return array_values(array_unique($parts));
}
function resolveQualificationIds(PDO $pdo, array $names): array
{
    $ids = [];
    foreach ($names as $name) {
        $resolved = resolveQualificationId($pdo, $name);
        if ($resolved !== null) {
            $ids[$resolved] = $resolved;
        }
    }
    return array_values($ids);
}
function syncDoctorQualifications(PDO $pdo, int $doctorId, array $qualificationIds): void
{
    $existingStmt = $pdo->prepare('SELECT qualification_id FROM doctor_qualifications WHERE doctor_id = ?');
    $existingStmt->execute([$doctorId]);
    $existing = $existingStmt->fetchAll(PDO::FETCH_COLUMN, 0);
    $existingMap = array_flip(array_map('intval', $existing));

    $targetMap = array_flip(array_map('intval', $qualificationIds));

    $toInsert = array_diff_key($targetMap, $existingMap);
    $toDelete = array_diff_key($existingMap, $targetMap);

    if (!empty($toInsert)) {
        $insert = $pdo->prepare('INSERT IGNORE INTO doctor_qualifications (doctor_id, qualification_id) VALUES (?, ?)');
        foreach (array_keys($toInsert) as $qualificationId) {
            $insert->execute([$doctorId, $qualificationId]);
        }
    }

    if (!empty($toDelete)) {
        $delete = $pdo->prepare('DELETE FROM doctor_qualifications WHERE doctor_id = ? AND qualification_id = ?');
        foreach (array_keys($toDelete) as $qualificationId) {
            $delete->execute([$doctorId, $qualificationId]);
        }
    }
}
// Load dropdown data: departments and specializations for forms
try {
    $deptStmt = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC');
    $departments = $deptStmt->fetchAll();
} catch (PDOException $e) {
    $departments = [];
}
try {
    $specStmt = $pdo->query('SELECT id, name FROM specializations ORDER BY name ASC');
    $specializations = $specStmt->fetchAll();
} catch (PDOException $e) {
    $specializations = [];
}
try {
    $qualStmt = $pdo->query('SELECT id, name FROM qualifications ORDER BY name ASC');
    $qualifications = $qualStmt->fetchAll();
} catch (PDOException $e) {
    $qualifications = [];
}

// Default form values used when creating or editing a user
$formData = [
    'name'               => '',
    'email'              => '',
    'role'               => '',
    'address'            => '',
    'phone'              => '',
    'contact'            => '',
    'experience_years'   => '',
    'qualification'      => '',
    'specialization_id'  => '',
    'department_id'      => '',
    'profile_image'      => '',
    'existing_profile_image' => '',
];

// Flags to control edit mode
$isEditing      = false;
$editingUserMeta = null;

/*
 * Handle Create User form submission */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    // Read basic user fields from POST
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $role     = $_POST['role'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Optional fields
    $address   = trim($_POST['address'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $specialization_id = isset($_POST['specialization_id']) && $_POST['specialization_id'] !== '' ? (int) $_POST['specialization_id'] : null;
    $contact         = trim($_POST['contact'] ?? '');
    $experience_years= isset($_POST['experience_years']) && $_POST['experience_years'] !== '' ? (int) $_POST['experience_years'] : null;
    $qualification   = trim($_POST['qualification'] ?? '');
    $department_id   = isset($_POST['department_id']) && $_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null;

    // Refill $formData for redisplaying the form
    $formData = [
        'name'             => $name,
        'email'            => $email,
        'role'             => $role,
        'address'          => $address,
        'phone'            => $phone,
        'contact'          => $contact,
        'experience_years' => $experience_years !== null ? (string) $experience_years : '',
        'qualification'    => $qualification,
        'specialization_id'=> $specialization_id !== null ? (string) $specialization_id : '',
        'department_id'    => $department_id !== null ? (string) $department_id : '',
        'profile_image'    => '',
        'existing_profile_image' => '',
    ];

    // General validation
    if ($name === '' || $email === '' || $role === '' || $password === '') {
        $error_message = 'All required fields must be filled.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error_message = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm_password) {
        $error_message = 'Passwords do not match.';
    } else {
        // Role‑specific validation
        if ($role === 'doctor') {
            if ($specialization_id === null || $contact === '' || $qualification === '') {
                $error_message = 'For doctors, Specialization, Contact, and Qualification are required.';
            } elseif ($experience_years !== null && ($experience_years < 0 || $experience_years > 60)) {
                $error_message = 'Years of Experience must be between 0 and 60.';
            }
        } elseif ($role !== 'patient') {
            if ($phone !== '' && strlen($phone) > 20) {
                $error_message = 'Phone is too long.';
            }
        }
    }

    // Only proceed if no validation errors
    if ($error_message === '') {
        try {
            $pdo->beginTransaction();

            // Ensure the email is unique across all user tables
            $tables = ['patients', 'doctors', 'receptionists', 'admins'];
            $email_exists = false;

            foreach ($tables as $table) {
                $stmt = $pdo->prepare("SELECT id FROM $table WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    $email_exists = true;
                    break;
                }
            }

            if ($email_exists) {
                $error_message = 'Email address is already registered.';
                $pdo->rollBack();
            } else {
                // Hash password and insert into role‑specific table
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                switch ($role) {
                    case 'patient':
                        $stmt = $pdo->prepare('
                           INSERT INTO patients (name, email, phone, password, address)
                            VALUES (?, ?, ?, ?, ?)
                        ');
                        $stmt->execute([$name, $email, $phone, $hashed_password, $address]);
                        $new_user_id = $pdo->lastInsertId();
                        break;

                    case 'doctor':
                        $qualificationNames = parseQualificationList($qualification);
                        $qualificationIds = resolveQualificationIds($pdo, $qualificationNames);
                        if (empty($qualificationIds)) {
                            throw new Exception('Qualification is required for doctors.');
                        }
                        $stmt = $pdo->prepare('
                            INSERT INTO doctors (name, email, password, specialization_id, contact, experience_years, department_id)
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ');
                        $stmt->execute([
                            $name,
                            $email,
                            $hashed_password,
                            $specialization_id,
                            $contact,
                            $experience_years,
                            $department_id,
                        ]);
                        $new_user_id = $pdo->lastInsertId();
                        syncDoctorQualifications($pdo, (int)$new_user_id, $qualificationIds);
                        // Handle profile image upload for doctors
                        if (isset($_FILES['profile_image'])) {
                            $profileImagePath = upload_doctor_photo($_FILES['profile_image']);
                            if ($profileImagePath) {
                                $up = $pdo->prepare('UPDATE doctors SET profile_image = ? WHERE id = ?');
                                $up->execute([$profileImagePath, (int) $new_user_id]);
                            }
                        }

                        break;

                    case 'receptionist':
                        $stmt = $pdo->prepare('INSERT INTO receptionists (name, email, phone, password) VALUES (?, ?, ?, ?)');
                        $stmt->execute([$name, $email, $phone, $hashed_password]);
                        $new_user_id = $pdo->lastInsertId();
                        break;

                    case 'admin':
                        $stmt = $pdo->prepare("INSERT INTO admins (name, email, phone, password, role) VALUES (?, ?, ?, ?, 'admin')");
                        $stmt->execute([$name, $email, $phone, $hashed_password]);
                        $new_user_id = $pdo->lastInsertId();
                        break;

                    default:
                        throw new Exception('Invalid role specified.');
                }

                // Insert into unified `users` table to track role and status
                $stmt = $pdo->prepare("INSERT INTO users (role, status, user_id) VALUES (?, 'active', ?)");
                $stmt->execute([$role, $new_user_id]);

                // Commit and reset form after successful creation
                $pdo->commit();
                $success_message = ucfirst($role) . ' account created successfully!';
                $action = 'list';
                $formData = [
                    'name'               => '',
                    'email'              => '',
                    'role'               => '',
                    'address'            => '',
                    'phone'              => '',
                    'contact'            => '',
                    'experience_years'   => '',
                    'qualification'      => '',
                    'specialization_id'  => '',
                    'department_id'      => '',
                    'profile_image'      => '',
                    'existing_profile_image' => '',
                ];
            }
        } catch (Exception $e) {
            // Roll back transaction on error
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = 'Error creating user: ' . $e->getMessage();
        }
    }
}

/** Handle Update User form submission.*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    // Determine which user record is being edited
    $user_id = (int) ($_POST['user_record_id'] ?? 0);
    $action   = 'edit';
    $isEditing= true;

    // Read submitted fields
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $address  = trim($_POST['address'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $specialization_id = isset($_POST['specialization_id']) && $_POST['specialization_id'] !== '' ? (int) $_POST['specialization_id'] : null;
    $contact         = trim($_POST['contact'] ?? '');
    $experience_years= isset($_POST['experience_years']) && $_POST['experience_years'] !== '' ? (int) $_POST['experience_years'] : null;
    $qualification   = trim($_POST['qualification'] ?? '');
    $department_id   = isset($_POST['department_id']) && $_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null;

    // Refill $formData to preserve entered data
    $formData = [
        'name'             => $name,
        'email'            => $email,
        'role'             => $_POST['role'] ?? '',
        'address'          => $address,
        'phone'            => $phone,
        'contact'          => $contact,
        'experience_years' => $experience_years !== null ? (string) $experience_years : '',
        'qualification'    => $qualification,
        'specialization_id'=> $specialization_id !== null ? (string) $specialization_id : '',
        'department_id'    => $department_id !== null ? (string) $department_id : '',
        'profile_image'    => '',
        'existing_profile_image' => '',
    ];

    // Load the user meta row to find role and linked ID
    try {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        $editingUserMeta = $stmt->fetch();
    } catch (PDOException $e) {
        $editingUserMeta = false;
    }

    // Fail early if no matching meta record
    if (!$editingUserMeta) {
        $error_message = 'Unable to locate the user record for updating.';
        $action = 'list';
        $isEditing = false;
    } else {
        $role = $editingUserMeta['role'];
        $formData['role'] = $role;
        $linkedId = (int) $editingUserMeta['user_id'];

        // Map roles to their respective tables
        $roleTableMap = [
            'patient'      => 'patients',
            'doctor'       => 'doctors',
            'receptionist' => 'receptionists',
            'admin'        => 'admins',
        ];
        $roleTable = $roleTableMap[$role] ?? null;

        // Load existing role‑specific record
        $existingRecord = null;
        if ($roleTable) {
            try {
                if ($role === 'doctor') {
                    $stmt = $pdo->prepare('SELECT d.*, GROUP_CONCAT(DISTINCT q.name ORDER BY q.name SEPARATOR ", ") AS qualification_name, GROUP_CONCAT(DISTINCT q.id ORDER BY q.id) AS qualification_ids FROM doctors d LEFT JOIN doctor_qualifications dq ON d.id = dq.doctor_id LEFT JOIN qualifications q ON dq.qualification_id = q.id WHERE d.id = ? GROUP BY d.id');
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM $roleTable WHERE id = ?");
                }
                $stmt->execute([$linkedId]);
                $existingRecord = $stmt->fetch();
                if ($existingRecord && isset($existingRecord['qualification_ids'])) {
                    $existingRecord['qualification_ids'] = $existingRecord['qualification_ids'] !== null
                        ? array_map('intval', explode(',', $existingRecord['qualification_ids']))
                        : [];
                }
            } catch (PDOException $e) {
                $existingRecord = null;
            }
        }

        if (!$existingRecord) {
            $error_message = 'Unable to load the existing user details.';
        } else {
            // Preload existing profile image for doctor editing
            if ($role === 'doctor') {
                $formData['existing_profile_image'] = $existingRecord['profile_image'] ?? '';
            }

            // Perform validation (name/email required, valid email, optional password length)
            if ($name === '' || $email === '') {
                $error_message = 'Name and email are required.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error_message = 'Please enter a valid email address.';
            } elseif ($password !== '' && strlen($password) < 6) {
                $error_message = 'Password must be at least 6 characters long.';
            } elseif ($password !== '' && $password !== $confirm_password) {
                $error_message = 'Passwords do not match.';
            } else {
                // Additional validation for doctors (same as create)
                if ($role === 'doctor') {
                    if ($specialization_id === null || $contact === '' || $qualification === '') {
                        $error_message = 'Specialization, Contact, and Qualification are required for doctors.';
                    } elseif ($experience_years !== null && ($experience_years < 0 || $experience_years > 60)) {
                        $error_message = 'Years of Experience must be between 0 and 60.';
                    }
                } elseif ($role !== 'patient') {
                    if ($phone !== '' && strlen($phone) > 20) {
                        $error_message = 'Phone is too long.';
                    }
                }
            }

            // Check for email conflicts in other tables (excluding current record)
            if ($error_message === '') {
                $tables = ['patients', 'doctors', 'receptionists', 'admins'];
                $email_exists = false;

                foreach ($tables as $table) {
                    try {
                        $stmt = $pdo->prepare("SELECT id FROM $table WHERE email = ? LIMIT 1");
                        $stmt->execute([$email]);
                        $row = $stmt->fetch();
                        if ($row) {
                            // If row is not from the same table & ID, email is taken
                            if (!($table === $roleTable && (int) $row['id'] === $linkedId)) {
                                $email_exists = true;
                                break;
                            }
                        }
                    } catch (PDOException $e) {
                        // ignore
                    }
                }

                if ($email_exists) {
                    $error_message = 'Email address is already registered to another account.';
                }
            }

            // Perform update if no errors
            if ($error_message === '') {
                try {
                    $pdo->beginTransaction();
                    $changed_fields = [];
                    $qualificationIds = [];
                    if ($role === 'doctor') {
                        $qualificationNames = parseQualificationList($qualification);
                        $qualificationIds = resolveQualificationIds($pdo, $qualificationNames);
                        if (empty($qualificationIds)) {
                            throw new Exception('Qualification is required for doctors.');
                        }
                    }

                    switch ($role) {
                        case 'doctor':
                            // Determine current and new profile image
                            $profileImagePath = $existingRecord['profile_image'] ?? '';
                            if (isset($_FILES['profile_image']) && ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                                $newImage = upload_doctor_photo($_FILES['profile_image']);
                                if ($newImage) {
                                    // Remove old image from disk
                                    if ($profileImagePath && file_exists(__DIR__ . '/../' . $profileImagePath)) {
                                        @unlink(__DIR__ . '/../' . $profileImagePath);
                                    }
                                    $profileImagePath = $newImage;
                                }
                            }

                            // Update doctor details
                            $stmt = $pdo->prepare('
                                UPDATE doctors
                                SET name = ?, email = ?, specialization_id = ?, contact = ?, experience_years = ?, department_id = ?, profile_image = ?
                                WHERE id = ?
                            ');
                            $stmt->execute([
                                $name,
                                $email,
                                $specialization_id,
                                $contact,
                                $experience_years,
                                $department_id,
                                $profileImagePath,
                                $linkedId,
                            ]);
                            // Track changed fields by comparing old vs new
                            if (($existingRecord['name'] ?? '') !== $name)             { $changed_fields[] = 'name'; }
                            if (($existingRecord['email'] ?? '') !== $email)           { $changed_fields[] = 'email'; }
                            if ((int)($existingRecord['specialization_id'] ?? 0) !== (int)$specialization_id) { $changed_fields[] = 'specialization_id'; }
                            if (($existingRecord['contact'] ?? '') !== $contact)      { $changed_fields[] = 'contact'; }
                            if ((int)($existingRecord['experience_years'] ?? 0) !== (int)($experience_years ?? 0)) { $changed_fields[] = 'experience_years'; }
                             $existingQualificationIds = $existingRecord['qualification_ids'] ?? [];
                            if (array_values(array_map('intval', $existingQualificationIds)) !== array_values(array_map('intval', $qualificationIds))) {
                                $changed_fields[] = 'qualification';
                            }
                            if ((int)($existingRecord['department_id'] ?? 0) !== (int)($department_id ?? 0)) { $changed_fields[] = 'department_id'; }
                            if (($existingRecord['profile_image'] ?? '') !== $profileImagePath) { $changed_fields[] = 'profile_image'; }

                            // Optional password change
                            if ($password !== '') {
                                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = $pdo->prepare('UPDATE doctors SET password = ? WHERE id = ?');
                                $stmt->execute([$hashed_password, $linkedId]);
                                $changed_fields[] = 'password';
                            }
                             syncDoctorQualifications($pdo, $linkedId, $qualificationIds);
                            break;
                          

                        case 'receptionist':
                            // Update receptionist
                            $stmt = $pdo->prepare('UPDATE receptionists SET name = ?, email = ?, phone = ? WHERE id = ?');
                            $stmt->execute([$name, $email, $phone, $linkedId]);
                            if (($existingRecord['name'] ?? '') !== $name)  { $changed_fields[] = 'name'; }
                            if (($existingRecord['email'] ?? '') !== $email){ $changed_fields[] = 'email'; }
                            if (($existingRecord['phone'] ?? '') !== $phone){ $changed_fields[] = 'phone'; }
                            if ($password !== '') {
                                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = $pdo->prepare('UPDATE receptionists SET password = ? WHERE id = ?');
                                $stmt->execute([$hashed_password, $linkedId]);
                                $changed_fields[] = 'password';
                            }
                            break;

                        case 'patient':
                            // Update patient
                            $stmt = $pdo->prepare('UPDATE patients SET name = ?, email = ?, phone = ?, address = ? WHERE id = ?');
                            $stmt->execute([$name, $email, $phone, $address, $linkedId]);
                            if (($existingRecord['name'] ?? '') !== $name)  { $changed_fields[] = 'name'; }
                            if (($existingRecord['email'] ?? '') !== $email){ $changed_fields[] = 'email'; }
                            if (($existingRecord['phone'] ?? '') !== $phone){ $changed_fields[] = 'phone'; }
                            if (($existingRecord['address'] ?? '') !== $address){ $changed_fields[] = 'address'; }
                            if ($password !== '') {
                                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = $pdo->prepare('UPDATE patients SET password = ? WHERE id = ?');
                                $stmt->execute([$hashed_password, $linkedId]);
                                $changed_fields[] = 'password';
                            }
                            break;

                        case 'admin':
                            // Update admin details
                            $stmt = $pdo->prepare('UPDATE admins SET name = ?, email = ?, phone = ? WHERE id = ?');
                            $stmt->execute([$name, $email, $phone, $linkedId]);
                            if (($existingRecord['name'] ?? '') !== $name)   { $changed_fields[] = 'name'; }
                            if (($existingRecord['email'] ?? '') !== $email) { $changed_fields[] = 'email'; }
                            if (($existingRecord['phone'] ?? '') !== $phone) { $changed_fields[] = 'phone'; }
                            if ($password !== '') {
                                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = $pdo->prepare('UPDATE admins SET password = ? WHERE id = ?');
                                $stmt->execute([$hashed_password, $linkedId]);
                                $changed_fields[] = 'password';
                            }
                            break;

                        default:
                            throw new Exception('Unsupported role for editing.');
                    }

                    // Finalize transaction
                    $pdo->commit();

                    // Log modifications if any fields changed (logUserModification not shown in this file)
                    if (!empty($changed_fields)) {
                        logUserModification(
                            $pdo,
                            ucfirst($role),
                            (int)$linkedId,
                            $changed_fields,
                            ['name' => $name, 'email' => $email]
                        );
                    }

                    $success_message = ucfirst($role) . ' details updated successfully!';
                    $action = 'list';
                    $isEditing = false;
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error_message = 'Error updating user: ' . $e->getMessage();
                }
            }
        }
    }
}
/*
 * Handle Edit Action (loading existing record for display)*/
if ($action === 'edit' && $user_id && !$isEditing) {
    try {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        $editingUserMeta = $stmt->fetch();
    } catch (PDOException $e) {
        $editingUserMeta = false;
    }

    if (!$editingUserMeta) {
        $error_message = 'User not found.';
        $action = 'list';
    } else {
        $role     = $editingUserMeta['role'];
        $linkedId = (int) $editingUserMeta['user_id'];
        $isEditing = true;

        // Based on the role, load the detailed record from the appropriate table
        switch ($role) {
            case 'doctor':
                $stmt = $pdo->prepare('SELECT d.*, GROUP_CONCAT(DISTINCT q.name ORDER BY q.name SEPARATOR ", ") AS qualification_name, GROUP_CONCAT(DISTINCT q.id ORDER BY q.id) AS qualification_ids FROM doctors d LEFT JOIN doctor_qualifications dq ON d.id = dq.doctor_id LEFT JOIN qualifications q ON dq.qualification_id = q.id WHERE d.id = ? GROUP BY d.id');
                $stmt->execute([$linkedId]);
                $record = $stmt->fetch();
                if ($record && isset($record['qualification_ids'])) {
                    $record['qualification_ids'] = $record['qualification_ids'] !== null
                        ? array_map('intval', explode(',', $record['qualification_ids']))
                        : [];
                }
                if ($record) {
                    $formData = [
                        'name'             => $record['name'] ?? '',
                        'email'            => $record['email'] ?? '',
                        'role'             => 'doctor',
                        'address'          => '',
                        'phone'            => '',
                        'contact'          => $record['contact'] ?? '',
                        'experience_years' => isset($record['experience_years']) && $record['experience_years'] !== null ? (string) $record['experience_years'] : '',
                        'qualification'    => $record['qualification_name'] ?? '',
                        'specialization_id'=> isset($record['specialization_id']) ? (string) $record['specialization_id'] : '',
                        'department_id'    => isset($record['department_id']) ? (string) $record['department_id'] : '',
                        'profile_image'    => '',
                        'existing_profile_image' => $record['profile_image'] ?? '',
                    ];
                } else {
                    $error_message = 'Doctor record not found.';
                    $action = 'list';
                    $isEditing = false;
                }
                break;
            case 'receptionist':
                $stmt = $pdo->prepare('SELECT * FROM receptionists WHERE id = ?');
                $stmt->execute([$linkedId]);
                $record = $stmt->fetch();
                if ($record) {
                    $formData = [
                        'name'             => $record['name'] ?? '',
                        'email'            => $record['email'] ?? '',
                        'role'             => 'receptionist',
                        'address'          => '',
                        'phone'            => $record['phone'] ?? '',
                        'contact'          => '',
                        'experience_years' => '',
                        'qualification'    => '',
                        'specialization_id'=> '',
                        'department_id'    => '',
                        'profile_image'    => '',
                        'existing_profile_image' => '',
                    ];
                } else {
                    $error_message = 'Receptionist record not found.';
                    $action = 'list';
                    $isEditing = false;
                }
                break;

            case 'patient':
                $stmt = $pdo->prepare('SELECT * FROM patients WHERE id = ?');
                $stmt->execute([$linkedId]);
                $record = $stmt->fetch();
                if ($record) {
                    $formData = [
                        'name'             => $record['name'] ?? '',
                        'email'            => $record['email'] ?? '',
                        'role'             => 'patient',
                        'address'          => $record['address'] ?? '',
                        'phone'            => $record['phone'] ?? '',
                        'contact'          => '',
                        'experience_years' => '',
                        'qualification'    => '',
                        'specialization_id'=> '',
                        'department_id'    => '',
                        'profile_image'    => '',
                        'existing_profile_image' => '',
                    ];
                } else {
                    $error_message = 'Patient record not found.';
                    $action = 'list';
                    $isEditing = false;
                }
                break;

            case 'admin':
                $stmt = $pdo->prepare('SELECT * FROM admins WHERE id = ?');
                $stmt->execute([$linkedId]);
                $record = $stmt->fetch();
                if ($record) {
                    $formData = [
                        'name'             => $record['name'] ?? '',
                        'email'            => $record['email'] ?? '',
                        'role'             => 'admin',
                        'address'          => '',
                        'phone'            => $record['phone'] ?? '',
                        'contact'          => '',
                        'experience_years' => '',
                        'qualification'    => '',
                        'specialization_id'=> '',
                        'department_id'    => '',
                        'profile_image'    => '',
                        'existing_profile_image' => '',
                    ];
                } else {
                    $error_message = 'Admin record not found.';
                    $action = 'list';
                    $isEditing = false;
                }
                break;

            default:
                $error_message = 'Unsupported role.';
                $action = 'list';
                $isEditing = false;
                break;
        }
    }
}

/** Handle Delete Action.*/
if ($action === 'delete' && $user_id) {
    try {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        $user = false;
    }

    if (!$user) {
        $error_message = 'User not found.';
    } else {
        $role     = $user['role'];
        $linkedId = (int) $user['user_id'];

        // Prevent self‑deletion of admin account
        if ($role === 'admin' && (int) $linkedId === (int) $admin_id) {
            $error_message = 'You cannot delete your own administrator account.';
        } elseif ($user['status'] === 'inactive') {
            $success_message = 'User is already inactive.';
        } else {
            try {
                $pdo->beginTransaction();
                // Soft delete: mark user record as inactive
                $statusStmt = $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?");
                $statusStmt->execute([$user_id]);
                // Remove role‑specific record
                switch ($role) {
                    case 'doctor':
                        // Remove doctor profile image from disk if exists
                        $stmt = $pdo->prepare('SELECT profile_image FROM doctors WHERE id = ?');
                        $stmt->execute([$linkedId]);
                        $doctor = $stmt->fetch();
                        if ($doctor && !empty($doctor['profile_image'])) {
                            $path = __DIR__ . '/../' . $doctor['profile_image'];
                            if (file_exists($path)) {
                                @unlink($path);
                            }
                        }
                        // Delete doctor record
                        $stmt = $pdo->prepare('DELETE FROM doctors WHERE id = ?');
                        $stmt->execute([$linkedId]);
                        break;

                    case 'receptionist':
                        $stmt = $pdo->prepare('DELETE FROM receptionists WHERE id = ?');
                        $stmt->execute([$linkedId]);
                        break;

                    case 'patient':
                        $stmt = $pdo->prepare('DELETE FROM patients WHERE id = ?');
                        $stmt->execute([$linkedId]);
                        break;

                    case 'admin':
                        $stmt = $pdo->prepare('DELETE FROM admins WHERE id = ?');
                        $stmt->execute([$linkedId]);
                        break;

                    default:
                        throw new Exception('Unsupported role for deletion.');
                }
                $pdo->commit();
                $success_message = 'User deleted successfully.';

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_message = 'Error deleting user: ' . $e->getMessage();
            }
        }
    }
    // Always return to list after deletion attempt
    $action = 'list';
}

/** Build the user list for display.*/
try {
    $stmt = $pdo->prepare('
        SELECT u.id, u.role, u.status, u.created_at,
               CASE 
                   WHEN u.role = "patient"      THEN p.name
                   WHEN u.role = "doctor"       THEN d.name
                   WHEN u.role = "receptionist" THEN r.name
                   WHEN u.role = "admin"        THEN a.name
               END as name,
               CASE 
                   WHEN u.role = "patient"      THEN p.email
                   WHEN u.role = "doctor"       THEN d.email
                   WHEN u.role = "receptionist" THEN r.email
                   WHEN u.role = "admin"        THEN a.email
               END as email,
               CASE 
                   WHEN u.role = "patient"      THEN p.phone
                   WHEN u.role = "doctor"       THEN COALESCE(d.contact, d.phone)
                   WHEN u.role = "receptionist" THEN r.phone
                   WHEN u.role = "admin"        THEN a.phone
               END as phone,
               CASE 
                   WHEN u.role = "doctor"       THEN spec.name
                   ELSE NULL
               END as specialization,
               CASE
                   WHEN u.role = "doctor"       THEN depd.name
                   ELSE NULL
               END as department_name
        FROM users u
        LEFT JOIN patients p      ON u.role = "patient"      AND u.user_id = p.id
        LEFT JOIN doctors d       ON u.role = "doctor"       AND u.user_id = d.id
        LEFT JOIN receptionists r ON u.role = "receptionist" AND u.user_id = r.id
        LEFT JOIN admins a        ON u.role = "admin"        AND u.user_id = a.id
        LEFT JOIN departments depd    ON d.department_id = depd.id
        LEFT JOIN specializations spec ON d.specialization_id = spec.id
        ORDER BY u.created_at DESC
    ');
    $stmt->execute();
    $users = $stmt->fetchAll();
    // Default empty status to active
    foreach ($users as &$user) {
        if (empty($user['status'])) {
            $user['status'] = 'active';
        }
    }
    unset($user);
} catch (PDOException $e) {
    $users = [];
    $error_message = 'Error loading users data.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #2563EB;
            --secondary-color: #334155;
            --accent-color: #7C3AED;
            --background-color: #F9FAFB;
            --text-color: #111827;
        }
        body { background-color: var(--background-color); color: var(--text-color); font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .sidebar { background-color: var(--secondary-color); min-height: 100vh; width: 250px; position: fixed; top: 0; left: 0; z-index: 1000; transition: all .3s; }
        .sidebar .nav-link { color: #fff; padding: 12px 20px; border-radius: 0; transition: all .3s; }
        .sidebar .nav-link:hover, .sidebar .nav-link.active { background-color: var(--primary-color); color: #fff; }
        .sidebar .nav-link i { width: 20px; margin-right: 10px; }
        .logo { padding: 20px; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 20px; }
        .logo h4 { color: #fff; margin: 0; }
        .main-content { margin-left: 250px; padding: 0; }
        .top-navbar { background-color: var(--primary-color); color: #fff; padding: 15px 30px; box-shadow: 0 2px 4px rgba(0,0,0,.1); }
        .content-area { padding: 30px; }
        .content-card { background: #fff; border-radius: 15px; padding: 30px; box-shadow: 0 4px 6px rgba(0,0,0,.05); border: none; }
        .btn-primary { background-color: var(--primary-color); border-color: var(--primary-color); }
        .btn-primary:hover { background-color: #1D4ED8; border-color: #1D4ED8; }
        .btn-accent { background-color: var(--accent-color); border-color: var(--accent-color); color: #fff; }
        .btn-accent:hover { background-color: #6D28D9; border-color: #6D28D9; color: #fff; }
        .form-control:focus { border-color: var(--primary-color); box-shadow: 0 0 0 .2rem rgba(37, 99, 235, .25); }
        .table th { background-color: var(--background-color); border-top: none; font-weight: 600; }
        .role-badge { display: inline-block; padding: .35rem .6rem; font-size: .75rem; border-radius: 999px; color: #fff; font-weight: 600; }
        .role-badge.role-admin { background: #EF4444; }
        .role-badge.role-doctor { background: #2563EB; }
        .role-badge.role-receptionist { background: #7C3AED; }
        .role-badge.role-patient { background: #10B981; }
        .status-active, .status-inactive {display: inline-block;padding: .35rem .6rem;border-radius: 999px;color: #fff;font-weight: 600;}
        .status-active { background: #10B981; }
        .status-inactive { background: #EF4444; }
        .form-hint { font-size: .85rem; color: #6b7280; }
        #profilePreview { max-height: 200px; object-fit: cover; }
    </style>
</head>
<body>
    <div class="sidebar">
        <div class="logo">
            <h4><i class="fas fa-hospital-alt me-2"></i><?php echo APP_NAME; ?></h4>
        </div>
        <nav class="nav flex-column">
            <a class="nav-link" href="dashboard.php"><i class="fas fa-tachometer-alt"></i>Dashboard</a>
            <a class="nav-link" href="profile.php"><i class="fas fa-user"></i>Profile</a>
            <a class="nav-link active" href="users.php"><i class="fas fa-users"></i>User Accounts</a>
            <a class="nav-link" href="reports.php"><i class="fas fa-chart-bar"></i>Reports</a>
            <a class="nav-link" href="departments.php"><i class="fas fa-building"></i>Departments</a>
            <a class="nav-link" href="specializations.php"><i class="fas fa-stethoscope"></i>Specializations</a>
            <a class="nav-link" href="content.php"><i class="fas fa-edit"></i>Content Management</a>
            <a class="nav-link" href="../admin_logout.php">
                <i class="fas fa-sign-out-alt"></i>Logout
            </a>
        </nav>
    </div>

    <div class="main-content">
        <div class="top-navbar d-flex justify-content-between align-items-center">
            <div>
                <h3 class="mb-0"><i class="fas fa-users me-2"></i><?php echo $action === 'create' ? 'Create New User' : 'User Management'; ?></h3>
            </div>
            <div>
                <?php if ($action === 'list'): ?>
                    <a href="?action=create" class="btn btn-light"><i class="fas fa-user-plus me-2"></i>Create New User</a>
                <?php else: ?>
                    <a href="users.php" class="btn btn-light"><i class="fas fa-arrow-left me-2"></i>Back to List</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="content-area">
            <?php if ($success_message): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle me-2"></i><?php echo h($success_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if ($error_message): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-circle me-2"></i><?php echo h($error_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if ($action === 'create' || $action === 'edit'): ?>
                <div class="content-card">
                    <h5 class="mb-4"><i class="fas fa-user-plus me-2"></i>Create New User Account</h5>
                    <form method="POST" action="" enctype="multipart/form-data">
                        <?php if ($isEditing && $editingUserMeta): ?>
                            <input type="hidden" name="user_record_id" value="<?php echo (int) $editingUserMeta['id']; ?>">
                            <input type="hidden" name="role" value="<?php echo h($formData['role']); ?>">
                        <?php endif; ?>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="name" class="form-label">Full Name *</label>
                                <input type="text" class="form-control" id="name" name="name" value="<?php echo h($formData['name']); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="email" class="form-label">Email Address *</label>
                                <input type="email" class="form-control" id="email" name="email" value="<?php echo h($formData['email']); ?>" required>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                 <select class="form-control" id="role" name="role" <?php echo $isEditing ? 'disabled' : 'required'; ?>>
                                    <option value="" <?php echo $formData['role'] === '' ? 'selected' : ''; ?>>Select Role</option>
                                    <option value="doctor" <?php echo $formData['role'] === 'doctor' ? 'selected' : ''; ?>>Doctor</option>
                                    <option value="receptionist" <?php echo $formData['role'] === 'receptionist' ? 'selected' : ''; ?>>Receptionist</option>
                                    <option value="admin" <?php echo $formData['role'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
                                </select>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="password" class="form-label">Password *</label>
                               <input type="password" class="form-control" id="password" name="password" minlength="6" <?php echo $isEditing ? '' : 'required'; ?>>
                                <div class="form-hint mt-1"><?php echo $isEditing ? 'Leave blank to keep the current password.' : 'Min 6 characters'; ?></div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="confirm_password" class="form-label">Confirm Password *</label>
                                <input type="password" class="form-control" id="confirm_password" name="confirm_password" minlength="6" <?php echo $isEditing ? '' : 'required'; ?>>
                            </div>
                        </div>

                        <div class="mb-3 doctor-or-patient" style="display:none;">
                            <label for="department_id" class="form-label">Department</label>
                            <select class="form-control" id="department_id" name="department_id">
                                <option value="">-- Select Department --</option>
                                <?php foreach ($departments as $dep): ?>
                                <option value="<?php echo (int) $dep['id']; ?>" <?php echo (string) $dep['id'] === (string) $formData['department_id'] ? 'selected' : ''; ?>><?php echo h($dep['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3 patient-only" style="display:none;">
                            <label for="address" class="form-label">Address</label>
                            <<textarea class="form-control" id="address" name="address" rows="3"><?php echo h($formData['address']); ?></textarea>
                        </div>

                        <div class="mb-3 non-doctor-phone" style="display:none;">
                            <label for="phone" class="form-label">Phone Number</label>
                             <input type="tel" class="form-control" id="phone" name="phone" value="<?php echo h($formData['phone']); ?>">
                        </div>

                        <div class="row doctor-only" style="display:none;">
                            <div class="col-md-6 mb-3">
                                <label for="specialization_id" class="form-label">Specialization *</label>
                                <select class="form-control" id="specialization_id" name="specialization_id">
                                    <option value="">Select Specialization</option>
                                    <?php foreach ($specializations as $spec): ?>
                                        <option value="<?php echo (int) $spec['id']; ?>" <?php echo (string) $spec['id'] === (string) $formData['specialization_id'] ? 'selected' : ''; ?>><?php echo h($spec['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="doctor_contact" class="form-label">Contact (Phone) *</label>
                                <input type="tel" class="form-control" id="doctor_contact" name="contact" value="<?php echo h($formData['contact']); ?>">
                            </div>
                        </div>

                        <div class="row doctor-only" style="display:none;">
                            <div class="col-md-6 mb-3">
                                <label for="experience_years" class="form-label">Years of Experience</label>
                                <input type="number" class="form-control" id="experience_years" 
                                name="experience_years" min="0" max="60" placeholder="e.g., 5" value="<?php echo h($formData['experience_years']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="qualification" class="form-label">Qualification *</label>
                                <input type="text" class="form-control" id="qualification" name="qualification" list="qualification-list"
                                placeholder="e.g., MD, MBBS, Specialist Certification" value="<?php echo h($formData['qualification']); ?>">
                                <datalist id="qualification-list">
                                    <?php foreach ($qualifications as $qualificationOption): ?>
                                        <option value="<?php echo h($qualificationOption['name']); ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                        </div>

                        <div class="row doctor-only" style="display:none;">
                            <div class="col-md-12 mb-3">
                                <label for="profile_image" class="form-label">Profile Picture</label>
                                <input type="file" class="form-control" id="profile_image" name="profile_image" accept="image/*">
                                <div class="form-hint mt-1">JPG/PNG/GIF/WEBP up to 2MB.</div>
                                <img id="profilePreview" src="<?php echo $formData['existing_profile_image'] ? '../' . h($formData['existing_profile_image']) : ''; ?>" alt="Doctor profile preview" 
                                class="img-thumbnail mt-2" style="<?php echo $formData['existing_profile_image'] ? 'display:inline-block;' : 'display:none;'; ?>">
                            </div>
                        </div>

                        <div class="text-center">
                            <button type="submit" name="<?php echo $isEditing ? 'update_user' : 'create_user'; ?>" class="btn btn-primary btn-lg px-5">
                                <i class="fas fa-<?php echo $isEditing ? 'save' : 'user-plus'; ?> me-2"></i><?php echo $isEditing ? 'Update User' : 'Create User'; ?>
                            </button>
                            <a href="users.php" class="btn btn-outline-secondary btn-lg px-5 ms-3">
                                <i class="fas fa-times me-2"></i>Cancel
                            </a>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div class="content-card">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="mb-0"><i class="fas fa-list me-2"></i>All Users (<?php echo count($users); ?>)</h5>
                        <div>
                            <input type="text" class="form-control" id="searchUsers" placeholder="Search users..." style="width:250px;">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Role</th>
                                    <th>Specialization</th>
                                    <th>Department</th>
                                    <th>Status</th>
                                    <th>Created</th>
                                    <th>Edit</th>
                                    <th>Delete</th>
                                </tr>
                            </thead>
                            <tbody id="usersTableBody">
                                <?php if (empty($users)): ?>
                                    <tr>
                                        <td colspan="10" class="text-center py-4">
                                            <i class="fas fa-users fa-3x text-muted mb-3"></i>
                                            <p class="text-muted">No users found.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($users as $user): ?>
                                        <?php
                                            $status = $user['status'] ?? 'active';
                                            $statusClass = 'status-' . $status;
                                            $displayName = $user['name'] ?? 'Deleted user';
                                            $displayEmail = $user['email'] ?? 'Removed';
                                            $displayPhone = $user['phone'] ?? '-';
                                        ?>
                                        <tr>
                                           <td><strong><?php echo h($displayName); ?></strong></td>
                                            <td><?php echo h($displayEmail); ?></td>
                                            <td><?php echo h($displayPhone); ?></td>
                                            <td>
                                                <?php $roleClass = 'role-' . ($user['role'] ?? ''); ?>
                                                <span class="role-badge <?php echo h($roleClass); ?>">
                                                    <?php echo ucfirst(h($user['role'])); ?>
                                                </span>
                                            </td>
                                            <td><?php echo !empty($user['specialization']) ? h($user['specialization']) : '-'; ?></td>
                                            <td><?php echo !empty($user['department_name']) ? h($user['department_name']) : '-'; ?></td>
                                            <td>
                                                <span class="<?php echo h($statusClass); ?>">
                                                    <?php echo ucfirst(h($status)); ?>
                                                </span>
                                            </td>
                                            <td><?php echo date('M j, Y', strtotime($user['created_at'])); ?></td>
                                            <td>
                                                <a href="?action=edit&id=<?php echo (int) $user['id']; ?>" class="btn btn-outline-primary btn-sm" title="Edit User">
                                                    <i class="fas fa-edit"></i>
                                                </a>
                                            </td>
                                            <td>
                                                <a href="?action=delete&id=<?php echo (int) $user['id']; ?>" class="btn btn-outline-danger btn-sm" onclick="return confirm('Are you sure you want to delete this user? This action cannot be undone.');" title="Delete User">
                                                    <i class="fas fa-trash"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function () {
            const roleSel = document.getElementById('role');
            if (!roleSel) return;

            const patientOnlyEls = document.querySelectorAll('.patient-only');
            const doctorOnlyEls = document.querySelectorAll('.doctor-only');
            const nonDoctorPhoneEl = document.querySelector('.non-doctor-phone');
            const doctorOrPatientEl = document.querySelector('.doctor-or-patient');

            const addressInput = document.getElementById('address');
            const specInput = document.getElementById('specialization_id');
            const doctorContactInput = document.getElementById('doctor_contact');
            const experienceYearsInput = document.getElementById('experience_years');
            const qualificationInput = document.getElementById('qualification');
            const departmentInput = document.getElementById('department_id');

            function setDisplay(elements, show) {
                elements.forEach(el => el.style.display = show ? 'block' : 'none');
            }

            function handleRoleChange() {
                const role = roleSel.value;

                const isDoctor = role === 'doctor';
                const isPatient = role === 'patient';

                setDisplay(doctorOnlyEls, isDoctor);
                setDisplay(patientOnlyEls, isPatient);

                if (nonDoctorPhoneEl) {
                    nonDoctorPhoneEl.style.display = (!isDoctor ? 'block' : 'none');
                }

                 if (doctorOrPatientEl) doctorOrPatientEl.style.display = isDoctor ? 'block' : 'none';

                if (addressInput) addressInput.required = isPatient;
                if (specInput) specInput.required = isDoctor;
                if (doctorContactInput) doctorContactInput.required = isDoctor;
                if (qualificationInput) qualificationInput.required = isDoctor;
                 if (departmentInput) {
                    departmentInput.required = isDoctor;
                    if (!isDoctor) {
                        departmentInput.value = '';
                    }
                }
                if (experienceYearsInput) experienceYearsInput.required = false;
            }

            roleSel.addEventListener('change', handleRoleChange);
            handleRoleChange();
        })();

        (function () {
            const searchInput = document.getElementById('searchUsers');
            if (!searchInput) return;
            const tableBody = document.getElementById('usersTableBody');
            searchInput.addEventListener('input', function () {
                const term = this.value.toLowerCase();
                Array.from(tableBody.getElementsByTagName('tr')).forEach(row => {
                    const text = row.textContent.toLowerCase();
                    row.style.display = text.includes(term) ? '' : 'none';
                });
            });
        })();
        document.addEventListener('DOMContentLoaded', function () {
            const input = document.getElementById('profile_image');
            const img = document.getElementById('profilePreview');
            if (!input || !img) return;
            input.addEventListener('change', function (e) {
                const file = e.target.files && e.target.files[0];
                if (!file) {
                    img.style.display = 'none';
                    img.src = '';
                    return;
                }
                const reader = new FileReader();
                reader.onload = function (ev) {
                    img.src = ev.target.result;
                    img.style.display = 'inline-block';
                };
                reader.readAsDataURL(file);
            });
        });
    </script>
</body>
</html>