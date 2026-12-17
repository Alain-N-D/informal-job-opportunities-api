<?php
declare(strict_types=1);

namespace InformalJobs;

use PDO;
use PDOException;

final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }
}

final class Api
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function handle(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        if ($scriptDirectory !== '/' && $scriptDirectory !== '.' && str_starts_with($path, $scriptDirectory . '/')) {
            $path = substr($path, strlen($scriptDirectory));
        }
        $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        if ($segments === ['api', 'health'] && $method === 'GET') {
            $this->db->query('SELECT 1');
            self::send(['data' => ['status' => 'ok']]);
            return;
        }

        if (count($segments) < 2 || $segments[0] !== 'api') {
            throw new HttpError(404, 'not_found', 'The requested endpoint was not found.');
        }

        $resource = $segments[1];
        if ($resource === 'auth') {
            $this->handleAuth($method, $segments);
            return;
        }
        if ($resource === 'jobs') {
            $this->handleJobs($method, $segments);
            return;
        }
        if ($resource === 'applications') {
            $this->handleApplications($method, $segments);
            return;
        }

        throw new HttpError(404, 'not_found', 'The requested endpoint was not found.');
    }

    public static function sendError(HttpError $error): never
    {
        $body = [
            'error' => [
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
            ],
        ];
        if ($error->details !== []) {
            $body['error']['details'] = $error->details;
        }
        self::send($body, $error->status);
    }

    private function handleAuth(string $method, array $segments): void
    {
        $action = $segments[2] ?? '';
        if (count($segments) !== 3) {
            throw new HttpError(404, 'not_found', 'The requested endpoint was not found.');
        }

        if ($action === 'register' && $method === 'POST') {
            $input = $this->jsonBody();
            $errors = [];
            $name = $this->requiredString($input, 'name', 2, 100, $errors);
            $email = $this->requiredString($input, 'email', 3, 254, $errors);
            $password = $this->requiredString($input, 'password', 12, 72, $errors);
            $role = $this->optionalString($input, 'role', 'job_seeker', $errors);

            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Must be a valid email address.';
            }
            if ($role !== null && !in_array($role, ['job_seeker', 'employer'], true)) {
                $errors['role'] = 'Must be job_seeker or employer.';
            }
            if ($password !== null && strlen($password) > 72) {
                $errors['password'] = 'Must not exceed 72 bytes.';
            }
            $this->throwValidation($errors);

            $statement = $this->db->prepare(
                'INSERT INTO users (name, email, password_hash, role) VALUES (:name, :email, :password_hash, :role)'
            );
            try {
                $statement->execute([
                    'name' => $name,
                    'email' => strtolower((string) $email),
                    'password_hash' => password_hash((string) $password, PASSWORD_DEFAULT),
                    'role' => $role,
                ]);
            } catch (PDOException $error) {
                if ($error->getCode() === '23000') {
                    throw new HttpError(409, 'email_exists', 'An account with this email already exists.');
                }
                throw $error;
            }

            $userId = (int) $this->db->lastInsertId();
            self::send(['data' => ['user' => $this->userById($userId)]], 201);
            return;
        }

        if ($action === 'login' && $method === 'POST') {
            $input = $this->jsonBody();
            $errors = [];
            $email = $this->requiredString($input, 'email', 3, 254, $errors);
            $password = $this->requiredString($input, 'password', 1, 72, $errors);
            $this->throwValidation($errors);

            $statement = $this->db->prepare('SELECT * FROM users WHERE email = :email');
            $statement->execute(['email' => strtolower((string) $email)]);
            $user = $statement->fetch();
            if (!$user || !password_verify((string) $password, $user['password_hash'])) {
                throw new HttpError(401, 'invalid_credentials', 'Email or password is incorrect.');
            }

            $token = bin2hex(random_bytes(32));
            $ttlHours = max(1, min(720, (int) (getenv('TOKEN_TTL_HOURS') ?: 24)));
            $expiresAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('+' . $ttlHours . ' hours')
                ->format('Y-m-d H:i:s');
            $statement = $this->db->prepare(
                'INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (:user_id, :token_hash, :expires_at)'
            );
            $statement->bindValue(':user_id', (int) $user['id'], PDO::PARAM_INT);
            $statement->bindValue(':token_hash', hash('sha256', $token));
            $statement->bindValue(':expires_at', $expiresAt);
            $statement->execute();

            self::send([
                'data' => [
                    'token' => $token,
                    'token_type' => 'Bearer',
                    'expires_in' => $ttlHours * 3600,
                    'user' => $this->publicUser($user),
                ],
            ]);
            return;
        }

        if ($action === 'logout' && $method === 'POST') {
            $user = $this->authenticatedUser();
            $token = $this->bearerToken();
            $statement = $this->db->prepare('DELETE FROM api_tokens WHERE user_id = :user_id AND token_hash = :token_hash');
            $statement->execute(['user_id' => $user['id'], 'token_hash' => hash('sha256', $token)]);
            self::send(['data' => ['message' => 'Logged out successfully.']]);
            return;
        }

        $this->methodNotAllowed(['POST']);
    }

    private function handleJobs(string $method, array $segments): void
    {
        if (count($segments) === 2) {
            if ($method === 'GET') {
                $this->listJobs();
                return;
            }
            if ($method === 'POST') {
                $user = $this->authenticatedUser();
                $this->requireRole($user, ['employer', 'admin']);
                $input = $this->jobInput($this->jsonBody(), true);
                $statement = $this->db->prepare(
                    'INSERT INTO jobs (posted_by, title, description, location, employment_type, pay, status)
                     VALUES (:posted_by, :title, :description, :location, :employment_type, :pay, :status)'
                );
                $statement->execute([
                    'posted_by' => $user['id'],
                    'title' => $input['title'],
                    'description' => $input['description'],
                    'location' => $input['location'],
                    'employment_type' => $input['employment_type'],
                    'pay' => $input['pay'],
                    'status' => $input['status'],
                ]);
                self::send(['data' => ['job' => $this->jobById((int) $this->db->lastInsertId())]], 201);
                return;
            }
            $this->methodNotAllowed(['GET', 'POST']);
        }

        $jobId = $this->positiveId($segments[2] ?? '');
        if (count($segments) === 4 && $segments[3] === 'applications' && $method === 'POST') {
            $user = $this->authenticatedUser();
            $this->requireRole($user, ['job_seeker']);
            $this->createApplication($jobId, (int) $user['id'], $this->jsonBody());
            return;
        }
        if (count($segments) !== 3) {
            throw new HttpError(404, 'not_found', 'The requested endpoint was not found.');
        }

        if ($method === 'GET') {
            self::send(['data' => ['job' => $this->jobById($jobId)]]);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            $user = $this->authenticatedUser();
            $this->requireRole($user, ['employer', 'admin']);
            $job = $this->jobById($jobId);
            $this->requireOwnerOrAdmin($user, (int) $job['posted_by']);
            $input = $this->jobInput($this->jsonBody(), false);
            if ($input === []) {
                throw new HttpError(422, 'validation_error', 'Provide at least one job field to update.');
            }
            $sets = [];
            foreach ($input as $field => $value) {
                $sets[] = "`{$field}` = :{$field}";
            }
            $input['job_id'] = $jobId;
            $statement = $this->db->prepare('UPDATE jobs SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :job_id');
            $statement->execute($input);
            self::send(['data' => ['job' => $this->jobById($jobId)]]);
            return;
        }
        if ($method === 'DELETE') {
            $user = $this->authenticatedUser();
            $this->requireRole($user, ['employer', 'admin']);
            $job = $this->jobById($jobId);
            $this->requireOwnerOrAdmin($user, (int) $job['posted_by']);
            $statement = $this->db->prepare('DELETE FROM jobs WHERE id = :id');
            $statement->execute(['id' => $jobId]);
            self::send(['data' => ['message' => 'Job deleted successfully.']]);
            return;
        }
        $this->methodNotAllowed(['GET', 'PATCH', 'PUT', 'DELETE']);
    }

    private function handleApplications(string $method, array $segments): void
    {
        if (count($segments) === 2 && $method === 'GET') {
            $user = $this->authenticatedUser();
            $parameters = ['user_id' => (int) $user['id']];
            if ($user['role'] === 'job_seeker') {
                $condition = 'a.applicant_id = :user_id';
            } elseif ($user['role'] === 'employer') {
                $condition = 'j.posted_by = :user_id';
            } else {
                $condition = '1 = 1';
                $parameters = [];
            }
            $statement = $this->db->prepare(
                "SELECT a.id, a.job_id, a.applicant_id, a.cover_letter, a.status, a.created_at, a.updated_at,
                        j.title AS job_title, u.name AS applicant_name
                 FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users u ON u.id = a.applicant_id
                 WHERE {$condition} ORDER BY a.created_at DESC LIMIT 100"
            );
            $statement->execute($parameters);
            self::send(['data' => ['applications' => $statement->fetchAll()]]);
            return;
        }
        if (count($segments) !== 3) {
            throw new HttpError(404, 'not_found', 'The requested endpoint was not found.');
        }

        $applicationId = $this->positiveId($segments[2]);
        $user = $this->authenticatedUser();
        $application = $this->applicationById($applicationId);
        if ($method === 'GET') {
            $this->authorizeApplicationRead($user, $application);
            self::send(['data' => ['application' => $application]]);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            $this->requireRole($user, ['employer', 'admin']);
            if ($user['role'] !== 'admin') {
                $job = $this->jobById((int) $application['job_id']);
                $this->requireOwnerOrAdmin($user, (int) $job['posted_by']);
            }
            $input = $this->jsonBody();
            $status = $input['status'] ?? null;
            foreach ($input as $field => $_value) {
                if ($field !== 'status') {
                    throw new HttpError(422, 'validation_error', 'Only the status field can be updated.');
                }
            }
            if (!is_string($status) || !in_array($status, ['submitted', 'reviewed', 'accepted', 'rejected'], true)) {
                throw new HttpError(422, 'validation_error', 'Status must be submitted, reviewed, accepted, or rejected.', ['status' => 'Invalid status.']);
            }
            $statement = $this->db->prepare('UPDATE applications SET status = :status, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $statement->execute(['status' => $status, 'id' => $applicationId]);
            self::send(['data' => ['application' => $this->applicationById($applicationId)]]);
            return;
        }
        if ($method === 'DELETE') {
            if ($user['role'] === 'job_seeker') {
                if ((int) $application['applicant_id'] !== (int) $user['id']) {
                    throw new HttpError(403, 'forbidden', 'You may only withdraw your own applications.');
                }
            } else {
                $this->requireRole($user, ['admin']);
            }
            $statement = $this->db->prepare('DELETE FROM applications WHERE id = :id');
            $statement->execute(['id' => $applicationId]);
            self::send(['data' => ['message' => 'Application deleted successfully.']]);
            return;
        }
        $this->methodNotAllowed(['GET', 'PATCH', 'PUT', 'DELETE']);
    }

    private function listJobs(): void
    {
        $query = $_GET['q'] ?? '';
        $location = $_GET['location'] ?? '';
        $status = $_GET['status'] ?? 'open';
        if (!is_string($query) || !is_string($location) || !is_string($status)) {
            throw new HttpError(422, 'validation_error', 'Search filters must be single string values.');
        }
        $query = trim($query);
        $location = trim($location);
        if (mb_strlen($query) > 100 || mb_strlen($location) > 150) {
            throw new HttpError(422, 'validation_error', 'Search text or location is too long.');
        }
        $limit = filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT);
        $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 100 || $offset === false || $offset < 0) {
            throw new HttpError(422, 'validation_error', 'Limit must be 1-100 and offset must be zero or greater.');
        }
        $conditions = [];
        $parameters = [];
        if ($status !== 'all') {
            if (!in_array($status, ['open', 'closed'], true)) {
                throw new HttpError(422, 'validation_error', 'Status must be open, closed, or all.');
            }
            $conditions[] = 'j.status = :status';
            $parameters['status'] = $status;
        } else {
            $user = $this->authenticatedUser();
            $this->requireRole($user, ['employer', 'admin']);
        }
        if ($query !== '') {
            $conditions[] = '(j.title LIKE :query_title OR j.description LIKE :query_description)';
            $parameters['query_title'] = '%' . $query . '%';
            $parameters['query_description'] = '%' . $query . '%';
        }
        if ($location !== '') {
            $conditions[] = 'j.location LIKE :location';
            $parameters['location'] = '%' . $location . '%';
        }

        $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $statement = $this->db->prepare(
            "SELECT j.id, j.posted_by, j.title, j.description, j.location, j.employment_type, j.pay, j.status, j.created_at, j.updated_at, u.name AS employer_name
             FROM jobs j JOIN users u ON u.id = j.posted_by
             {$where} ORDER BY j.created_at DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        self::send(['data' => ['jobs' => $statement->fetchAll(), 'pagination' => ['limit' => $limit, 'offset' => $offset]]]);
    }

    private function createApplication(int $jobId, int $applicantId, array $input): void
    {
        $job = $this->jobById($jobId);
        if ($job['status'] !== 'open') {
            throw new HttpError(409, 'job_closed', 'Applications are only accepted for open jobs.');
        }
        $errors = [];
        $coverLetter = $this->optionalString($input, 'cover_letter', '', $errors, 0, 5000);
        foreach ($input as $field => $_value) {
            if ($field !== 'cover_letter') {
                $errors[$field] = 'Unknown or unsupported field.';
            }
        }
        $this->throwValidation($errors);

        try {
            $statement = $this->db->prepare(
                'INSERT INTO applications (job_id, applicant_id, cover_letter) VALUES (:job_id, :applicant_id, :cover_letter)'
            );
            $statement->execute(['job_id' => $jobId, 'applicant_id' => $applicantId, 'cover_letter' => $coverLetter]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                throw new HttpError(409, 'already_applied', 'You have already applied for this job.');
            }
            throw $error;
        }

        self::send(['data' => ['application' => $this->applicationById((int) $this->db->lastInsertId())]], 201);
    }

    private function jobInput(array $input, bool $creating): array
    {
        $fields = ['title', 'description', 'location', 'employment_type', 'pay', 'status'];
        $errors = [];
        $values = [];
        foreach (['title' => [3, 150], 'description' => [10, 10000], 'location' => [2, 150], 'employment_type' => [2, 50]] as $field => [$min, $max]) {
            if ($creating || array_key_exists($field, $input)) {
                $values[$field] = $this->requiredString($input, $field, $min, $max, $errors);
            }
        }
        if ($creating || array_key_exists('pay', $input)) {
            $pay = $input['pay'] ?? null;
            $isNumericPay = (is_int($pay) || is_float($pay) || is_string($pay)) && is_numeric($pay);
            if ($pay !== null && (!$isNumericPay || (float) $pay < 0 || (float) $pay > 999999999.99)) {
                $errors['pay'] = 'Must be a non-negative amount or null.';
            }
            $values['pay'] = $pay === null || !$isNumericPay ? null : number_format((float) $pay, 2, '.', '');
        }
        if ($creating || array_key_exists('status', $input)) {
            $status = $input['status'] ?? ($creating ? 'open' : null);
            if (!is_string($status) || !in_array($status, ['open', 'closed'], true)) {
                $errors['status'] = 'Must be open or closed.';
            }
            $values['status'] = $status;
        }
        foreach ($input as $field => $_value) {
            if (!in_array($field, $fields, true)) {
                $errors[$field] = 'Unknown or unsupported field.';
            }
        }
        $this->throwValidation($errors);
        return $values;
    }

    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            throw new HttpError(400, 'invalid_json', 'A JSON request body is required.');
        }
        try {
            $body = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_json', 'Request body must contain valid JSON.');
        }
        if (!$body instanceof \stdClass) {
            throw new HttpError(400, 'invalid_json', 'Request body must be a JSON object.');
        }
        return get_object_vars($body);
    }

    private function requiredString(array $input, string $field, int $min, int $max, array &$errors): ?string
    {
        $value = $input[$field] ?? null;
        if (!is_string($value)) {
            $errors[$field] = 'Must be a string.';
            return null;
        }
        $value = trim($value);
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            $errors[$field] = "Must contain between {$min} and {$max} characters.";
            return null;
        }
        return $value;
    }

    private function optionalString(array $input, string $field, string $default, array &$errors, int $min = 1, int $max = 255): ?string
    {
        if (!array_key_exists($field, $input)) {
            return $default;
        }
        if (!is_string($input[$field])) {
            $errors[$field] = 'Must be a string.';
            return null;
        }
        $value = trim($input[$field]);
        $length = mb_strlen($value);
        if (($value !== '' && $length < $min) || $length > $max) {
            $errors[$field] = "Must contain at most {$max} characters.";
            return null;
        }
        return $value;
    }

    private function throwValidation(array $errors): void
    {
        if ($errors !== []) {
            throw new HttpError(422, 'validation_error', 'Request validation failed.', $errors);
        }
    }

    private function authenticatedUser(): array
    {
        $token = $this->bearerToken();
        $statement = $this->db->prepare(
            'SELECT u.id, u.name, u.email, u.role
             FROM api_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.expires_at > UTC_TIMESTAMP()'
        );
        $statement->execute(['token_hash' => hash('sha256', $token)]);
        $user = $statement->fetch();
        if (!$user) {
            throw new HttpError(401, 'unauthorized', 'A valid, unexpired bearer token is required.');
        }
        return $user;
    }

    private function bearerToken(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $matches)) {
            throw new HttpError(401, 'unauthorized', 'A valid bearer token is required.');
        }
        return $matches[1];
    }

    private function requireRole(array $user, array $roles): void
    {
        if (!in_array($user['role'], $roles, true)) {
            throw new HttpError(403, 'forbidden', 'Your account does not have permission to perform this action.');
        }
    }

    private function requireOwnerOrAdmin(array $user, int $ownerId): void
    {
        if ($user['role'] !== 'admin' && (int) $user['id'] !== $ownerId) {
            throw new HttpError(403, 'forbidden', 'You may only manage your own jobs.');
        }
    }

    private function authorizeApplicationRead(array $user, array $application): void
    {
        if ($user['role'] === 'admin') {
            return;
        }
        if ($user['role'] === 'job_seeker' && (int) $application['applicant_id'] === (int) $user['id']) {
            return;
        }
        if ($user['role'] === 'employer') {
            $job = $this->jobById((int) $application['job_id']);
            if ((int) $job['posted_by'] === (int) $user['id']) {
                return;
            }
        }
        throw new HttpError(403, 'forbidden', 'You may only view applications you are authorized to access.');
    }

    private function positiveId(string $value): int
    {
        if (!ctype_digit($value) || (int) $value < 1) {
            throw new HttpError(404, 'not_found', 'The requested resource was not found.');
        }
        return (int) $value;
    }

    private function jobById(int $id): array
    {
        $statement = $this->db->prepare(
            'SELECT j.id, j.posted_by, j.title, j.description, j.location, j.employment_type, j.pay, j.status,
                    j.created_at, j.updated_at, u.name AS employer_name
             FROM jobs j JOIN users u ON u.id = j.posted_by WHERE j.id = :id'
        );
        $statement->execute(['id' => $id]);
        $job = $statement->fetch();
        if (!$job) {
            throw new HttpError(404, 'not_found', 'Job not found.');
        }
        return $job;
    }

    private function applicationById(int $id): array
    {
        $statement = $this->db->prepare(
            'SELECT a.id, a.job_id, a.applicant_id, a.cover_letter, a.status, a.created_at, a.updated_at,
                    j.title AS job_title, j.posted_by, u.name AS applicant_name
             FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users u ON u.id = a.applicant_id
             WHERE a.id = :id'
        );
        $statement->execute(['id' => $id]);
        $application = $statement->fetch();
        if (!$application) {
            throw new HttpError(404, 'not_found', 'Application not found.');
        }
        return $application;
    }

    private function userById(int $id): array
    {
        $statement = $this->db->prepare('SELECT id, name, email, role, created_at FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->fetch();
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
        ];
    }

    private function methodNotAllowed(array $allowed): never
    {
        header('Allow: ' . implode(', ', $allowed));
        throw new HttpError(405, 'method_not_allowed', 'The HTTP method is not allowed for this endpoint.');
    }

    private static function send(array $body, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
}
