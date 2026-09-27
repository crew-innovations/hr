<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use App\Support\FaceMatcher;

/**
 * Employee onboarding:
 *  1. HR creates the employee (joining date, salary, department...).
 *  2. invite() creates a portal login, emails a set-password link and asks the
 *     employee to complete their profile.
 *  3. The employee fills personal details, uploads documents, a profile photo
 *     and takes a live selfie (face reference for attendance), then submits.
 *  4. HR approves (the selfie becomes the face reference) or requests changes.
 */
class OnboardingService
{
    public const DOC_TYPES = [
        'cnic' => 'CNIC / National ID',
        'transcript' => 'Educational transcript',
        'degree' => 'Degree / certificate',
        'experience' => 'Experience letter',
        'cv' => 'CV / Resume',
        'other' => 'Other document',
    ];

    /** Fields the employee may fill in; salary, joining date, role etc. stay with HR. */
    public const EMPLOYEE_FIELDS = [
        'father_name' => 'nullable|max:150',
        'date_of_birth' => 'required|date',
        'cnic' => 'required|max:30',
        'gender' => 'required|in:male,female,other',
        'phone' => 'required|phone',
        'address' => 'required|max:500',
        'education' => 'required|max:255',
        'emergency_contact_name' => 'required|max:150',
        'emergency_contact_phone' => 'required|phone',
        'emergency_contact_relation' => 'required|max:60',
        'bank_name' => 'nullable|max:150',
        'account_title' => 'nullable|max:150',
        'account_number' => 'nullable|max:60',
        'iban' => 'nullable|max:40',
    ];

    private const DOC_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Creates (or re-sends) the portal invitation.
     *
     * @return array{link:string,email:string,created:bool}
     */
    public function invite(int $employeeId, ?int $actorId): array
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null) {
            throw new BusinessRuleException('Employee not found.');
        }
        if (empty($employee['email'])) {
            throw new BusinessRuleException('Add an email address to the employee first — the invitation is sent there and it becomes their sign-in.');
        }
        $user = $db->fetch('SELECT * FROM users WHERE employee_id = :e AND deleted_at IS NULL', ['e' => $employeeId]);
        $created = false;
        if ($user === null) {
            $other = $db->fetch('SELECT id FROM users WHERE email = :e AND deleted_at IS NULL', ['e' => $employee['email']]);
            if ($other !== null) {
                throw new BusinessRuleException('A login with ' . $employee['email'] . ' already exists (for example an admin account). Use a different email for the employee, or link that user under Users & Roles.');
            }
            $roleId = $db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
            $userId = $db->insert('users', [
                'role_id' => $roleId,
                'employee_id' => $employeeId,
                'name' => $employee['full_name'],
                'email' => $employee['email'],
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            ]);
            $created = true;
        } else {
            $userId = (int) $user['id'];
        }
        if ($employee['profile_status'] === 'approved' && empty($employee['face_descriptor']) && $created) {
            $db->update('employees', ['profile_status' => 'pending'], ['id' => $employeeId]);
        }

        $token = bin2hex(random_bytes(32));
        $db->insert('password_resets', ['user_id' => $userId, 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 72 * 3600)]);
        $link = rtrim((string) Config::get('app.url'), '/') . '/reset-password/' . $token;
        $company = (string) App::settings()->get('company_name');
        $notify = App::get(NotifyService::class);
        $notify->queueEmail($employee['email'], $employee['full_name'], "Welcome to $company — set up your HR account",
            "Dear {$employee['full_name']},\n\nAn HR account has been created for you at $company.\n\n"
            . "1. Open this link to choose your password (valid for 72 hours):\n$link\n\n"
            . "2. Sign in and complete your profile: personal details, documents (CNIC, transcripts), profile picture and a live selfie.\n\n"
            . "You will use the portal to sign in for attendance, request leave and download your payslips.\n\nRegards,\nHR Department\n$company");
        $notify->toUser($userId, 'Kindly complete your profile', 'Add your personal details, documents, profile picture and a live selfie so HR can activate attendance sign-in.', '/portal/profile');
        App::audit()->log('employee.invited', 'employee', $employeeId, 'Portal invitation sent to ' . $employee['email'], null, null, $actorId);
        return ['link' => $link, 'email' => $employee['email'], 'created' => $created];
    }

    /** @return list<array<string,mixed>> */
    public function documents(int $employeeId): array
    {
        return App::db()->fetchAll(
            'SELECT d.*, u.name AS uploaded_by_name FROM employee_documents d LEFT JOIN users u ON u.id = d.uploaded_by
             WHERE d.employee_id = :e AND d.deleted_at IS NULL ORDER BY d.id DESC',
            ['e' => $employeeId]
        );
    }

    /** @param array<string,mixed> $file */
    public function addDocument(int $employeeId, array $file, string $type, ?string $title, ?int $userId): int
    {
        if (!isset(self::DOC_TYPES[$type])) {
            throw ValidationException::withMessage('doc_type', 'Choose a document type.');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessage('document', 'The upload failed. Please try again.');
        }
        if ((int) $file['size'] > 10 * 1024 * 1024) {
            throw ValidationException::withMessage('document', 'Documents may not be larger than 10 MB.');
        }
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($file['tmp_name'])) {
            throw ValidationException::withMessage('document', 'Invalid upload.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::DOC_MIMES[$mime]) || !in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            throw ValidationException::withMessage('document', 'Upload a PDF, JPG, PNG or WEBP file.');
        }
        $dir = storage_path('uploads/documents/' . $employeeId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Document directory is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::DOC_MIMES[$mime];
        $moved = PHP_SAPI === 'cli' ? rename($file['tmp_name'], "$dir/$name") : move_uploaded_file($file['tmp_name'], "$dir/$name");
        if (!$moved) {
            throw new \RuntimeException('Unable to store the document.');
        }
        $id = App::db()->insert('employee_documents', [
            'employee_id' => $employeeId,
            'doc_type' => $type,
            'title' => $title ? mb_substr($title, 0, 150) : null,
            'file_path' => $employeeId . '/' . $name,
            'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
            'mime_type' => $mime,
            'file_size' => (int) $file['size'],
            'uploaded_by' => $userId,
        ]);
        App::audit()->log('employee.document_uploaded', 'employee', $employeeId, self::DOC_TYPES[$type] . ' uploaded: ' . $file['name'], null, null, $userId);
        return $id;
    }

    public function deleteDocument(int $documentId, int $employeeId, ?int $userId): void
    {
        $doc = App::db()->fetch('SELECT * FROM employee_documents WHERE id = :id AND employee_id = :e AND deleted_at IS NULL', ['id' => $documentId, 'e' => $employeeId]);
        if ($doc === null) {
            throw new BusinessRuleException('Document not found.');
        }
        App::db()->update('employee_documents', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $documentId]);
        App::audit()->log('employee.document_deleted', 'employee', $employeeId, 'Document removed: ' . $doc['original_name'], null, null, $userId);
    }

    public function documentPath(array $doc): ?string
    {
        if (!preg_match('#^\d+/[a-f0-9]{32}\.(pdf|jpg|png|webp)$#', (string) $doc['file_path'])) {
            return null;
        }
        $path = storage_path('uploads/documents/' . $doc['file_path']);
        return is_file($path) ? $path : null;
    }

    public function canEditProfile(array $employee): bool
    {
        return in_array($employee['profile_status'], ['pending', 'changes_requested'], true);
    }

    /**
     * Employee submits the profile for review.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $photo uploaded file
     */
    public function submitProfile(int $employeeId, array $input, ?array $photo, ?string $selfieDataUrl, mixed $descriptor, int $userId): void
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null || !$this->canEditProfile($employee)) {
            throw new BusinessRuleException('Your profile is already submitted or approved. Contact HR to change it.');
        }
        $data = Validator::validate($input, self::EMPLOYEE_FIELDS, [
            'date_of_birth' => 'Date of birth', 'cnic' => 'CNIC', 'education' => 'Highest education',
            'emergency_contact_name' => 'Emergency contact name', 'emergency_contact_phone' => 'Emergency contact phone', 'emergency_contact_relation' => 'Relation',
        ]);
        $errors = [];
        if ($photo === null && empty($employee['photo_path'])) {
            $errors['photo'] = 'Please upload a profile picture.';
        }
        $hasSelfie = !empty($employee['face_descriptor']) || !empty($employee['pending_face_descriptor']);
        if (!$selfieDataUrl && !$hasSelfie) {
            $errors['selfie'] = 'Please take a live selfie with the camera.';
        }
        $docTypes = $db->fetchColumn('SELECT DISTINCT doc_type FROM employee_documents WHERE employee_id = :e AND deleted_at IS NULL', ['e' => $employeeId]);
        if (!in_array('cnic', $docTypes, true)) {
            $errors['documents'] = 'Please upload a copy of your CNIC.';
        } elseif (!array_intersect(['transcript', 'degree'], $docTypes)) {
            $errors['documents'] = 'Please upload at least one transcript or degree.';
        }
        $faceVector = null;
        if ($selfieDataUrl) {
            try {
                $faceVector = FaceMatcher::parse($descriptor);
            } catch (\InvalidArgumentException) {
                $errors['selfie'] = 'No clear face was detected in the selfie. Please retake it in good light, looking at the camera.';
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $update = $data + ['profile_status' => 'submitted', 'profile_submitted_at' => date('Y-m-d H:i:s'), 'updated_by' => $userId];
        if ($photo !== null) {
            $update['photo_path'] = App::get(UploadService::class)->storeImage($photo, 'photos', 'photo', 10240, 1024);
            App::get(UploadService::class)->delete('photos', $employee['photo_path']);
        }
        if ($selfieDataUrl && $faceVector !== null) {
            $update['pending_face_selfie_path'] = App::get(SelfieStorage::class)->storeDataUrl($selfieDataUrl, $employeeId);
            $update['pending_face_descriptor'] = FaceMatcher::encode($faceVector);
        }
        $db->update('employees', $update, ['id' => $employeeId]);
        App::audit()->log('employee.profile_submitted', 'employee', $employeeId, $employee['full_name'] . ' submitted their profile', null, array_intersect_key($data, self::EMPLOYEE_FIELDS), $userId);
        App::get(NotifyService::class)->toPermission('employees.review', $employee['full_name'] . ' submitted their profile', 'Review the details, documents and selfie, then approve.', '/employees/' . $employeeId . '?tab=onboarding');
    }

    public function approve(int $employeeId, ?int $reviewerId): void
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $employeeId]);
        if ($employee === null || $employee['profile_status'] !== 'submitted') {
            throw new BusinessRuleException('Only submitted profiles can be approved.');
        }
        $update = ['profile_status' => 'approved', 'profile_reviewed_at' => date('Y-m-d H:i:s'), 'profile_reviewed_by' => $reviewerId, 'profile_review_note' => null];
        if ($employee['pending_face_descriptor']) {
            $update += [
                'face_descriptor' => $employee['pending_face_descriptor'],
                'face_selfie_path' => $employee['pending_face_selfie_path'],
                'face_enrolled_at' => date('Y-m-d H:i:s'),
                'pending_face_descriptor' => null,
                'pending_face_selfie_path' => null,
            ];
        }
        if ($employee['attendance_provider'] === 'manual' && App::settings()->bool('web_attendance_enabled')) {
            $update['attendance_provider'] = 'web';
        }
        $db->update('employees', $update, ['id' => $employeeId]);
        App::audit()->log('employee.profile_approved', 'employee', $employeeId, 'Profile of ' . $employee['full_name'] . ' approved', null, null, $reviewerId);
        App::get(NotifyService::class)->toEmployee($employeeId, 'Your profile has been approved', 'You can now sign in for attendance from the portal.', '/portal/attendance');
    }

    public function requestChanges(int $employeeId, string $note, ?int $reviewerId): void
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $employeeId]);
        if ($employee === null) {
            throw new BusinessRuleException('Employee not found.');
        }
        $db->update('employees', ['profile_status' => 'changes_requested', 'profile_review_note' => mb_substr($note, 0, 500), 'profile_reviewed_at' => date('Y-m-d H:i:s'), 'profile_reviewed_by' => $reviewerId], ['id' => $employeeId]);
        App::audit()->log('employee.profile_changes_requested', 'employee', $employeeId, 'Changes requested: ' . $note, null, null, $reviewerId);
        App::get(NotifyService::class)->toEmployee($employeeId, 'Please update your profile', $note, '/portal/profile');
    }
}
