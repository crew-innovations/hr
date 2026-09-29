<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use App\Support\FaceMatcher;

/**
 * Employee onboarding:
 *  1. HR creates the account with only name, email, a temporary password and a role
 *     (createAccount); the login details are emailed.
 *  2. On first sign-in the employee must choose a new password. Everything else in the
 *     app stays locked until onboarding is complete.
 *  3. The employee completes the profile in order: profile picture, live selfie (face
 *     reference for attendance), documents, personal details, then submits.
 *  4. HR approves (the selfie becomes the face reference) or requests changes.
 *  5. HR fills in employment details (joining date, department, salary, ...); the
 *     employee's app then unlocks fully.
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

    /** A readable temporary password that satisfies the password rule (letters + digits, 12 chars). */
    public static function temporaryPassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $letters[random_int(0, strlen($letters) - 1)];
        }
        for ($i = 0; $i < 4; $i++) {
            $out .= $digits[random_int(0, strlen($digits) - 1)];
        }
        return substr($out, 0, 4) . '-' . substr($out, 4);
    }

    /**
     * Step 1 of onboarding: HR creates the employee with only a name, email, temporary
     * password and role. Joining date, salary and other employment details are added by
     * HR after the profile is approved.
     *
     * @return array{employee_id:int,user_id:int,email:string,password:string}
     */
    public function createAccount(array $input, ?int $actorId): array
    {
        $data = Validator::validate($input, [
            'full_name' => 'required|max:150', 'email' => 'required|email|max:190',
            'password' => 'nullable|password', 'role_id' => 'nullable|int',
        ], ['full_name' => 'Full name', 'password' => 'Temporary password']);
        $db = App::db();
        if ($db->fetchValue('SELECT id FROM users WHERE email = :e AND deleted_at IS NULL', ['e' => $data['email']])) {
            throw ValidationException::withMessage('email', 'A login with this email already exists.');
        }
        if ($db->fetchValue('SELECT id FROM employees WHERE email = :e AND deleted_at IS NULL', ['e' => $data['email']])) {
            throw ValidationException::withMessage('email', 'An employee with this email already exists.');
        }
        $roleId = $data['role_id'] ?: (int) $db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        if (!$db->fetchValue('SELECT id FROM roles WHERE id = :id', ['id' => $roleId])) {
            throw ValidationException::withMessage('role_id', 'Choose a role.');
        }
        $password = $data['password'] ?: self::temporaryPassword();
        return $db->transaction(function (Database $db) use ($data, $roleId, $password, $actorId): array {
            $employeeService = App::get(EmployeeService::class);
            $employeeId = $db->insert('employees', [
                'employee_code' => $employeeService->nextCode(),
                'full_name' => $data['full_name'],
                'email' => $data['email'],
                'joining_date' => null,
                'employment_type' => 'full_time',
                'status' => 'active',
                'payment_method' => 'bank_transfer',
                'attendance_provider' => App::settings()->bool('web_attendance_enabled') ? 'web' : 'manual',
                'profile_status' => 'pending',
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);
            $userId = $db->insert('users', [
                'role_id' => $roleId, 'employee_id' => $employeeId, 'name' => $data['full_name'], 'email' => $data['email'],
                'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1,
            ]);
            App::audit()->log('employee.account_created', 'employee', $employeeId, 'Account created for ' . $data['full_name'] . ' (' . $data['email'] . ')', null, ['email' => $data['email'], 'role_id' => $roleId], $actorId);
            $this->sendCredentials($userId, $password, $actorId);
            return ['employee_id' => $employeeId, 'user_id' => $userId, 'email' => $data['email'], 'password' => $password];
        });
    }

    /** Emails the login details (email + temporary password) and asks the employee to complete their profile. */
    public function sendCredentials(int $userId, string $password, ?int $actorId): void
    {
        $user = App::db()->fetch('SELECT * FROM users WHERE id = :id AND deleted_at IS NULL', ['id' => $userId]) ?? throw new BusinessRuleException('User not found.');
        $company = (string) App::settings()->get('company_name');
        $login = rtrim((string) Config::get('app.url'), '/') . '/login';
        $portal = $user['employee_id'] !== null;
        App::get(NotifyService::class)->queueEmail($user['email'], $user['name'], "Your $company HR account",
            "Dear {$user['name']},

An HR account has been created for you at $company.

"
            . "Sign in here: $login
Email: {$user['email']}
Temporary password: $password

"
            . "You will be asked to choose your own password when you first sign in.

"
            . ($portal ? "Then complete your profile in this order:
  1. Upload your profile picture
  2. Take a live selfie with your phone camera
  3. Upload your documents (CNIC, transcript / degree)
  4. Fill in your personal details and submit to HR

"
                . "The rest of the app unlocks once HR approves your profile.

" : '')
            . "Please do not share these details with anyone.

Regards,
HR Department
$company");
        if ($portal) {
            App::get(NotifyService::class)->toUser($userId, 'Kindly complete your profile', 'Upload your picture, take a live selfie, add your documents and details, then submit to HR.', '/portal/profile');
        }
        App::audit()->log('user.credentials_sent', 'user', $userId, 'Login details emailed to ' . $user['email'], null, null, $actorId);
    }

    /**
     * Creates a login for an existing employee (or resets the password of their existing login)
     * with a new temporary password and emails it.
     *
     * @return array{email:string,password:string,created:bool}
     */
    public function invite(int $employeeId, ?int $actorId): array
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null) {
            throw new BusinessRuleException('Employee not found.');
        }
        if (empty($employee['email'])) {
            throw new BusinessRuleException('Add an email address to the employee first — the login details are sent there and it becomes their sign-in.');
        }
        $password = self::temporaryPassword();
        $user = $db->fetch('SELECT * FROM users WHERE employee_id = :e AND deleted_at IS NULL', ['e' => $employeeId]);
        $created = false;
        if ($user === null) {
            if ($db->fetch('SELECT id FROM users WHERE email = :e AND deleted_at IS NULL', ['e' => $employee['email']]) !== null) {
                throw new BusinessRuleException('A login with ' . $employee['email'] . ' already exists (for example an admin account). Use a different email for the employee, or link that user under Users & Roles.');
            }
            $userId = $db->insert('users', [
                'role_id' => $db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'"), 'employee_id' => $employeeId,
                'name' => $employee['full_name'], 'email' => $employee['email'],
                'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1,
            ]);
            $created = true;
        } else {
            $userId = (int) $user['id'];
            $db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1], ['id' => $userId]);
            $db->delete('remember_tokens', ['user_id' => $userId]);
        }
        if ($employee['profile_status'] === 'approved' && empty($employee['face_descriptor']) && $created) {
            $db->update('employees', ['profile_status' => 'pending'], ['id' => $employeeId]);
        }
        $this->sendCredentials($userId, $password, $actorId);
        App::audit()->log('employee.invited', 'employee', $employeeId, 'Login details sent to ' . $employee['email'], null, null, $actorId);
        return ['email' => $employee['email'], 'password' => $password, 'created' => $created];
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
        $compressor = App::get(FileCompressor::class);
        if ($mime !== 'application/pdf') {
            $mime = $compressor->image($file['tmp_name'], $mime, FileCompressor::DOCUMENT_MAX_PX, FileCompressor::DOCUMENT_QUALITY);
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::DOC_MIMES[$mime];
        $moved = PHP_SAPI === 'cli' ? rename($file['tmp_name'], "$dir/$name") : move_uploaded_file($file['tmp_name'], "$dir/$name");
        if (!$moved) {
            throw new \RuntimeException('Unable to store the document.');
        }
        @chmod("$dir/$name", 0640);
        $gzip = $mime === 'application/pdf' && $compressor->gzipInPlace("$dir/$name") ? FileCompressor::GZIP_YES : FileCompressor::GZIP_CHECKED;
        clearstatcache(true, "$dir/$name");
        $id = App::db()->insert('employee_documents', [
            'employee_id' => $employeeId,
            'doc_type' => $type,
            'title' => $title ? mb_substr($title, 0, 150) : null,
            'file_path' => $employeeId . '/' . $name,
            'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
            'mime_type' => $mime,
            'file_size' => (int) filesize("$dir/$name"),
            'stored_gzip' => $gzip,
            'uploaded_by' => $userId,
        ]);
        App::audit()->log('employee.document_uploaded', 'employee', $employeeId, self::DOC_TYPES[$type] . ' uploaded: ' . $file['name'], null, null, $userId);
        return $id;
    }

    // ------------------------------------------------------------------ HR asks for documents
    /**
     * HR asks the employee for a document: a new one, or a fresh copy of an existing one
     * ($replaceDocumentId, e.g. a blurred CNIC). The employee is told in the app, by push and email.
     */
    public function requestDocument(int $employeeId, string $type, ?string $note, ?int $replaceDocumentId, ?int $userId): int
    {
        if (!isset(self::DOC_TYPES[$type])) {
            throw ValidationException::withMessage('doc_type', 'Choose a document type.');
        }
        $employee = App::db()->fetch('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId])
            ?? throw new BusinessRuleException('Employee not found.');
        if ($replaceDocumentId !== null && !App::db()->fetchValue('SELECT 1 FROM employee_documents WHERE id = :d AND employee_id = :e AND deleted_at IS NULL', ['d' => $replaceDocumentId, 'e' => $employeeId])) {
            throw new BusinessRuleException('Document not found.');
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        if (App::db()->fetchValue("SELECT 1 FROM document_requests WHERE employee_id = :e AND doc_type = :t AND status = 'open'", ['e' => $employeeId, 't' => $type])) {
            throw new BusinessRuleException('There is already an open request for ' . self::DOC_TYPES[$type] . '.');
        }
        $id = App::db()->insert('document_requests', [
            'employee_id' => $employeeId, 'doc_type' => $type, 'note' => $note,
            'replace_document_id' => $replaceDocumentId, 'requested_by' => $userId,
        ]);
        $what = self::DOC_TYPES[$type];
        App::audit()->log('employee.document_requested', 'employee', $employeeId, ($replaceDocumentId ? 'Re-upload of ' : '') . $what . ' requested from ' . $employee['full_name'], null, ['note' => $note], $userId);
        App::get(NotifyService::class)->toEmployee($employeeId, 'HR asks you to ' . ($replaceDocumentId ? 'upload your ' . $what . ' again' : 'upload: ' . $what),
            ($note ? $note . "\n\n" : '') . 'Open the app → Profile → Documents and upload it.', '/portal/profile#doc-requests', true);
        return $id;
    }

    /** @return list<array<string,mixed>> open requests (employee app, HR page) */
    public function openDocumentRequests(int $employeeId): array
    {
        return App::db()->fetchAll(
            "SELECT r.*, u.name AS requested_by_name FROM document_requests r LEFT JOIN users u ON u.id = r.requested_by
             WHERE r.employee_id = :e AND r.status = 'open' ORDER BY r.id",
            ['e' => $employeeId]
        );
    }

    public function cancelDocumentRequest(int $requestId, int $employeeId, ?int $userId): void
    {
        $r = App::db()->fetch("SELECT * FROM document_requests WHERE id = :id AND employee_id = :e AND status = 'open'", ['id' => $requestId, 'e' => $employeeId])
            ?? throw new BusinessRuleException('Request not found.');
        App::db()->update('document_requests', ['status' => 'cancelled'], ['id' => $r['id']]);
        App::audit()->log('employee.document_request_cancelled', 'employee', $employeeId, 'Request for ' . (self::DOC_TYPES[$r['doc_type']] ?? $r['doc_type']) . ' cancelled', null, null, $userId);
    }

    /** An upload answers the open request for that document type; a replaced document is removed. */
    private function fulfilRequests(int $employeeId, string $type, int $documentId, ?int $userId): void
    {
        $requests = App::db()->fetchAll("SELECT * FROM document_requests WHERE employee_id = :e AND doc_type = :t AND status = 'open'", ['e' => $employeeId, 't' => $type]);
        if (!$requests) {
            return;
        }
        $name = (string) App::db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
        foreach ($requests as $r) {
            App::db()->update('document_requests', ['status' => 'done', 'fulfilled_document_id' => $documentId, 'fulfilled_at' => date('Y-m-d H:i:s')], ['id' => $r['id']]);
            if ($r['replace_document_id']) {
                App::db()->query('UPDATE employee_documents SET deleted_at = NOW() WHERE id = :d AND employee_id = :e AND deleted_at IS NULL', ['d' => $r['replace_document_id'], 'e' => $employeeId]);
            }
        }
        App::get(NotifyService::class)->toPermission('employees.review', $name . ' uploaded the requested ' . (self::DOC_TYPES[$type] ?? $type), null, '/employees/' . $employeeId . '?tab=onboarding');
    }

    /**
     * Saves what the document form sent: for a CNIC the two photos (front/back, each from the
     * camera or the gallery) or one scan; otherwise one file.
     *
     * @param callable(string):?array $file returns the uploaded file of a form field (or null)
     */
    public function addDocumentFromForm(int $employeeId, string $type, ?string $title, callable $file, ?int $userId): int
    {
        $id = $this->saveFromForm($employeeId, $type, $title, $file, $userId);
        $this->fulfilRequests($employeeId, $type, $id, $userId);
        return $id;
    }

    private function saveFromForm(int $employeeId, string $type, ?string $title, callable $file, ?int $userId): int
    {
        if ($type === 'cnic') {
            $front = $file('cnic_front') ?? $file('cnic_front_file');
            $back = $file('cnic_back') ?? $file('cnic_back_file');
            if ($front !== null || $back !== null) {
                return $this->addCnic($employeeId, $front, $back, $userId);
            }
            $scan = $file('cnic_scan') ?? $file('document');
            if ($scan === null) {
                throw ValidationException::withMessage('cnic', 'Add a photo of the front and the back of the CNIC.');
            }
            return $this->addDocument($employeeId, $scan, 'cnic', $title ?: 'CNIC', $userId);
        }
        $document = $file('document');
        if ($document === null) {
            throw ValidationException::withMessage('document', 'Choose a file to upload.');
        }
        return $this->addDocument($employeeId, $document, $type, $title, $userId);
    }

    /**
     * CNIC front and back (two photos, taken with the camera or chosen from the phone) are joined
     * into ONE image, front on top and back below, and stored as a single CNIC document.
     *
     * @param array<string,mixed> $front
     * @param array<string,mixed> $back
     */
    public function addCnic(int $employeeId, ?array $front, ?array $back, ?int $userId): int
    {
        if ($front === null || $back === null) {
            throw ValidationException::withMessage('cnic', 'Add a photo of both sides of the CNIC (front and back).');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            throw ValidationException::withMessage('cnic', 'This server cannot join photos. Upload one PDF or photo that shows both sides instead.');
        }
        $compressor = App::get(FileCompressor::class);
        $images = [];
        foreach (['front' => $front, 'back' => $back] as $side => $file) {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) $file['size'] > 10 * 1024 * 1024) {
                throw ValidationException::withMessage('cnic', 'The ' . $side . ' photo could not be uploaded (max 10 MB). Please try again.');
            }
            if (PHP_SAPI !== 'cli' && !is_uploaded_file($file['tmp_name'])) {
                throw ValidationException::withMessage('cnic', 'Invalid upload.');
            }
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw ValidationException::withMessage('cnic', 'The ' . $side . ' of the CNIC must be a photo (JPG, PNG or WEBP).');
            }
            $compressor->image($file['tmp_name'], $mime, FileCompressor::DOCUMENT_MAX_PX, FileCompressor::DOCUMENT_QUALITY); // turns it upright, makes it smaller
            $img = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
            if ($img === false) {
                throw ValidationException::withMessage('cnic', 'The ' . $side . ' photo could not be read. Please take it again.');
            }
            $images[$side] = $img;
        }

        // same width for both sides, a labelled strip above each
        $width = min(1400, max(imagesx($images['front']), imagesx($images['back'])));
        $label = 30;
        $gap = 16;
        $parts = [];
        $height = 0;
        foreach ($images as $side => $img) {
            $h = (int) round(imagesy($img) * $width / imagesx($img));
            $parts[$side] = [$img, $h];
            $height += $label + $h;
        }
        $height += $gap;
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        $ink = imagecolorallocate($canvas, 21, 42, 77);
        $y = 0;
        foreach ($parts as $side => [$img, $h]) {
            imagestring($canvas, 5, 8, $y + 8, 'CNIC - ' . strtoupper($side), $ink);
            imagecopyresampled($canvas, $img, 0, $y + $label, 0, 0, $width, $h, imagesx($img), imagesy($img));
            $y += $label + $h + $gap;
        }
        $dir = storage_path('uploads/documents/' . $employeeId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Document directory is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.jpg';
        if (!imagejpeg($canvas, "$dir/$name", 78)) {
            throw new \RuntimeException('Unable to store the document.');
        }
        foreach ([$front, $back] as $file) {
            @unlink($file['tmp_name']);
        }
        @chmod("$dir/$name", 0640);
        clearstatcache(true, "$dir/$name");
        $id = App::db()->insert('employee_documents', [
            'employee_id' => $employeeId,
            'doc_type' => 'cnic',
            'title' => 'CNIC front and back',
            'file_path' => $employeeId . '/' . $name,
            'original_name' => 'CNIC front and back.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => (int) filesize("$dir/$name"),
            'stored_gzip' => FileCompressor::GZIP_CHECKED,
            'uploaded_by' => $userId,
        ]);
        App::audit()->log('employee.document_uploaded', 'employee', $employeeId, 'CNIC (front and back) uploaded', null, null, $userId);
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
     * Where the employee is in onboarding:
     *  profile - completing the profile (everything else in the app is locked)
     *  review  - submitted, waiting for HR approval (locked)
     *  setup   - approved, HR is adding joining date / salary (locked)
     *  active  - fully set up
     */
    public static function stage(array $employee): string
    {
        return match (true) {
            in_array($employee['profile_status'], ['pending', 'changes_requested'], true) => 'profile',
            $employee['profile_status'] === 'submitted' => 'review',
            empty($employee['joining_date']) => 'setup',
            default => 'active',
        };
    }

    /** @return array{photo:bool,selfie:bool,documents:bool,cnic:bool,education:bool} completed profile steps */
    public function progress(array $employee): array
    {
        $types = App::db()->fetchColumn('SELECT DISTINCT doc_type FROM employee_documents WHERE employee_id = :e AND deleted_at IS NULL', ['e' => $employee['id']]);
        $cnic = in_array('cnic', $types, true);
        $education = (bool) array_intersect(['transcript', 'degree'], $types);
        return [
            'photo' => !empty($employee['photo_path']),
            'selfie' => !empty($employee['pending_face_descriptor']) || !empty($employee['face_descriptor']),
            'documents' => $cnic && $education,
            'cnic' => $cnic,
            'education' => $education,
        ];
    }

    private function editableEmployee(int $employeeId): array
    {
        $employee = App::db()->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null || !$this->canEditProfile($employee)) {
            throw new BusinessRuleException('Your profile is already submitted or approved. Contact HR to change it.');
        }
        return $employee;
    }

    /** Step 1: profile picture (compressed to max 800 px). */
    public function savePhoto(int $employeeId, ?array $photo, ?int $userId): void
    {
        $employee = $this->editableEmployee($employeeId);
        if ($photo === null) {
            throw ValidationException::withMessage('photo', 'Choose a picture to upload.');
        }
        $uploads = App::get(UploadService::class);
        $name = $uploads->storeImage($photo, 'photos', 'photo', 15360, 800);
        App::db()->update('employees', ['photo_path' => $name, 'updated_by' => $userId], ['id' => $employeeId]);
        $uploads->delete('photos', $employee['photo_path']);
        App::audit()->log('employee.photo_uploaded', 'employee', $employeeId, 'Profile picture uploaded', null, null, $userId);
    }

    /** Step 2: live selfie (the face reference for attendance, active after HR approval). */
    public function saveSelfie(int $employeeId, ?string $selfieDataUrl, mixed $descriptor, ?int $userId): void
    {
        $employee = $this->editableEmployee($employeeId);
        if (empty($employee['photo_path'])) {
            throw ValidationException::withMessage('selfie', 'Upload your profile picture first (step 1).');
        }
        if (!$selfieDataUrl) {
            throw ValidationException::withMessage('selfie', 'Please take a live selfie with the camera.');
        }
        try {
            $vector = FaceMatcher::parse($descriptor);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessage('selfie', 'No clear face was detected in the selfie. Please retake it in good light, looking at the camera.');
        }
        $path = App::get(SelfieStorage::class)->storeDataUrl($selfieDataUrl, $employeeId);
        App::db()->update('employees', ['pending_face_selfie_path' => $path, 'pending_face_descriptor' => FaceMatcher::encode($vector), 'updated_by' => $userId], ['id' => $employeeId]);
        App::audit()->log('employee.selfie_taken', 'employee', $employeeId, 'Live selfie taken for the profile', null, null, $userId);
    }

    /** Step 3 guard: documents come after the picture and the selfie. */
    public function assertCanUploadDocuments(array $employee): void
    {
        if (!$this->canEditProfile($employee)) {
            return; // approved profiles: extra documents are allowed at any time
        }
        $progress = $this->progress($employee);
        if (!$progress['photo'] || !$progress['selfie']) {
            throw ValidationException::withMessage('document', 'Please finish the earlier steps first: ' . (!$progress['photo'] ? 'upload your profile picture.' : 'take your live selfie.'));
        }
    }

    /** Step 4: personal details + submit for HR review (requires steps 1-3). */
    public function submitProfile(int $employeeId, array $input, int $userId): void
    {
        $employee = $this->editableEmployee($employeeId);
        $data = Validator::validate($input, self::EMPLOYEE_FIELDS, [
            'date_of_birth' => 'Date of birth', 'cnic' => 'CNIC', 'education' => 'Highest education',
            'emergency_contact_name' => 'Emergency contact name', 'emergency_contact_phone' => 'Emergency contact phone', 'emergency_contact_relation' => 'Relation',
        ]);
        $progress = $this->progress($employee);
        $errors = [];
        if (!$progress['photo']) {
            $errors['photo'] = 'Please upload a profile picture (step 1).';
        }
        if (!$progress['selfie']) {
            $errors['selfie'] = 'Please take a live selfie (step 2).';
        }
        if (!$progress['cnic']) {
            $errors['documents'] = 'Please upload a copy of your CNIC (step 3).';
        } elseif (!$progress['education']) {
            $errors['documents'] = 'Please upload at least one transcript or degree (step 3).';
        }
        if ($errors) {
            throw new ValidationException($errors, reset($errors));
        }
        App::db()->update('employees', $data + ['profile_status' => 'submitted', 'profile_submitted_at' => date('Y-m-d H:i:s'), 'updated_by' => $userId], ['id' => $employeeId]);
        App::audit()->log('employee.profile_submitted', 'employee', $employeeId, $employee['full_name'] . ' submitted their profile', null, $data, $userId);
        App::get(NotifyService::class)->toPermission('employees.review', $employee['full_name'] . ' submitted their profile', 'Review the picture, selfie and documents, then approve.', '/employees/' . $employeeId . '?tab=onboarding', true);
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
        App::get(NotifyService::class)->toEmployee($employeeId, 'Your profile has been approved',
            empty($employee['joining_date']) ? 'HR is now adding your employment details. The rest of the app unlocks as soon as that is done.' : 'You can now sign in for attendance from the portal.',
            empty($employee['joining_date']) ? '/portal/profile' : '/portal/attendance');
        if (empty($employee['joining_date'])) {
            App::get(NotifyService::class)->toPermission('employees.edit', 'Add employment details for ' . $employee['full_name'], 'Profile approved — add joining date, department, designation and salary to activate the employee.', '/employees/' . $employeeId . '/edit');
        }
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
