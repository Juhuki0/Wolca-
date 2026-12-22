<?php
// Loaded first by every portal page: session, database, helpers and access checks.
declare(strict_types=1);

session_name('wolca_portal');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/../../db/config.php';
$conn->set_charset('utf8mb4');
require_once __DIR__ . '/layout.php';

// Which page each role lands on after logging in.
const ROLE_PAGES = [
    'principal'  => 'principal.php',
    'deputy'     => 'principal.php',
    'admissions' => 'admission.php',
    'fees'       => 'admission.php',
    'teacher'    => 'teacher.php',
    'parent'     => 'parent.php',
];

const PAGE_LABELS = [
    'principal.php' => 'Principal',
    'admission.php' => 'Admissions & Fees',
    'teacher.php'   => 'Teacher',
    'parent.php'    => 'Parent',
];

// ---------------------------------------------------------------------------
// Output and input
// ---------------------------------------------------------------------------

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function post(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

function post_int(string $key): int
{
    return (int) post($key);
}

function get_param(string $key): string
{
    $v = $_GET[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

function valid_date(string $s): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

function money($amount): string
{
    return 'KES ' . number_format((float) $amount, 2);
}

function nice_date(?string $s): string
{
    return $s ? date('j M Y', strtotime($s)) : '';
}

function class_label(?array $row, string $name = 'class_name', string $stream = 'stream'): string
{
    if (!$row || ($row[$name] ?? null) === null) {
        return '';
    }
    return trim($row[$name] . ' ' . ($row[$stream] ?? ''));
}

// ---------------------------------------------------------------------------
// Database
// ---------------------------------------------------------------------------

function db(): mysqli
{
    global $conn;
    return $conn;
}

function db_query(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    $values = array_map(
        fn($p) => $p === null ? null : (string) (is_bool($p) ? (int) $p : $p),
        array_values($params)
    );
    $stmt->execute($values);
    return $stmt;
}

function db_all(string $sql, array $params = []): array
{
    return db_query($sql, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
}

function db_one(string $sql, array $params = []): ?array
{
    return db_query($sql, $params)->get_result()->fetch_assoc() ?: null;
}

function db_value(string $sql, array $params = [])
{
    $row = db_query($sql, $params)->get_result()->fetch_row();
    return $row ? $row[0] : null;
}

/** Runs an INSERT/UPDATE/DELETE and returns the number of rows changed. */
function db_exec(string $sql, array $params = []): int
{
    return db_query($sql, $params)->affected_rows;
}

function db_error_message(mysqli_sql_exception $ex): string
{
    switch ($ex->getCode()) {
        case 1062:
            return 'That record already exists.';
        case 1451:
        case 1452:
            return 'That record is linked to other records, so it cannot be changed this way.';
        case 3819:
        case 4025:
            return 'One of the values is out of range. Check dates and amounts.';
    }
    error_log('Wolca portal: ' . $ex->getMessage());
    return 'Something went wrong while saving. Please try again.';
}

/** The academic year containing today, or else the most recent one. */
function current_year(): ?array
{
    return db_one('SELECT * FROM academic_years WHERE CURDATE() BETWEEN start_date AND end_date LIMIT 1')
        ?? db_one('SELECT * FROM academic_years ORDER BY start_date DESC LIMIT 1');
}

/** The term containing today, or else the most recent one that has started. */
function current_term(): ?array
{
    return db_one('SELECT * FROM terms WHERE CURDATE() BETWEEN start_date AND end_date LIMIT 1')
        ?? db_one('SELECT * FROM terms WHERE start_date <= CURDATE() ORDER BY start_date DESC LIMIT 1')
        ?? db_one('SELECT * FROM terms ORDER BY start_date LIMIT 1');
}

function all_classes(): array
{
    return db_all('SELECT id, name AS class_name, stream FROM classes ORDER BY name, stream');
}

function all_terms(): array
{
    return db_all(
        'SELECT t.id, t.name, t.start_date, t.end_date, y.name AS year_name
         FROM terms t JOIN academic_years y ON y.id = t.academic_year_id
         ORDER BY t.start_date DESC'
    );
}

/** Outstanding balance (charges minus payments) for one student. */
function student_balance(int $studentId): float
{
    return (float) db_value(
        'SELECT COALESCE((SELECT SUM(amount) FROM fee_charges WHERE student_id = ?), 0)
              - COALESCE((SELECT SUM(amount) FROM fee_payments WHERE student_id = ?), 0)',
        [$studentId, $studentId]
    );
}

/** Students with their class for the given year and their fee totals. */
function student_list(?int $yearId, string $search = '', ?int $classId = null, int $limit = 300): array
{
    $like = '%' . $search . '%';
    return db_all(
        "SELECT s.id, s.admission_no, s.first_name, s.middle_name, s.last_name, s.gender, s.status,
                c.id AS class_id, c.name AS class_name, c.stream,
                COALESCE(ch.total, 0) AS charged, COALESCE(pa.total, 0) AS paid,
                COALESCE(ch.total, 0) - COALESCE(pa.total, 0) AS balance
         FROM students s
         LEFT JOIN enrollments en ON en.student_id = s.id AND en.academic_year_id = ?
         LEFT JOIN classes c ON c.id = en.class_id
         LEFT JOIN (SELECT student_id, SUM(amount) total FROM fee_charges GROUP BY student_id) ch ON ch.student_id = s.id
         LEFT JOIN (SELECT student_id, SUM(amount) total FROM fee_payments GROUP BY student_id) pa ON pa.student_id = s.id
         WHERE (? = '' OR s.admission_no LIKE ? OR CONCAT_WS(' ', s.first_name, s.middle_name, s.last_name) LIKE ?)
           AND (? IS NULL OR c.id = ?)
         ORDER BY s.last_name, s.first_name
         LIMIT " . (int) $limit,
        [$yearId, $search, $like, $like, $classId, $classId]
    );
}

function student_name(array $s): string
{
    return implode(' ', array_filter([$s['first_name'], $s['middle_name'] ?? '', $s['last_name']], 'strlen'));
}

// ---------------------------------------------------------------------------
// Users, roles and access
// ---------------------------------------------------------------------------

function load_user(int $id): ?array
{
    $user = db_one('SELECT id, first_name, last_name, email FROM users WHERE id = ? AND is_active = 1', [$id]);
    if (!$user) {
        return null;
    }
    $user['id'] = (int) $user['id'];
    $user['roles'] = array_column(
        db_all('SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$id]),
        'slug'
    );
    return $user;
}

/** The logged-in user, re-read on every request so deactivation takes effect at once. */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = isset($_SESSION['user_id']) ? load_user((int) $_SESSION['user_id']) : null;
        if (!$user) {
            unset($_SESSION['user_id']);
        }
    }
    return $user;
}

function has_role(array $user, string ...$roles): bool
{
    return (bool) array_intersect($roles, $user['roles']);
}

/** The portal pages a user may open, in a fixed order: [file => label]. */
function user_pages(array $user): array
{
    $pages = [];
    foreach (PAGE_LABELS as $file => $label) {
        foreach ($user['roles'] as $role) {
            if ((ROLE_PAGES[$role] ?? null) === $file) {
                $pages[$file] = $label;
            }
        }
    }
    return $pages;
}

/** Where a user goes after logging in: their only page, or a chooser. */
function home_url(array $user): string
{
    $pages = user_pages($user);
    return count($pages) === 1 ? array_key_first($pages) : 'home.php';
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('../Portal.html');
    }
    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!has_role($user, ...$roles)) {
        http_response_code(403);
        page_start('No access', $user);
        echo '<section class="panel"><p>Your account does not have access to this page.</p>'
            . '<p><a class="btn" href="' . e(home_url($user)) . '">Go to your portal page</a></p></section>';
        page_end();
        exit;
    }
    return $user;
}

function role_id(string $slug): ?int
{
    $id = db_value('SELECT id FROM roles WHERE slug = ?', [$slug]);
    return $id === null ? null : (int) $id;
}

function add_role(int $userId, string $slug): void
{
    db_exec('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)', [$userId, role_id($slug)]);
}

function create_user(string $first, string $last, string $email, string $phone, string $password, array $roles): int
{
    db_exec(
        'INSERT INTO users (first_name, last_name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)',
        [$first, $last, strtolower($email), $phone === '' ? null : $phone, password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) db()->insert_id;
    foreach ($roles as $slug) {
        add_role($id, $slug);
    }
    return $id;
}

/** Returns an error message, or null when the new-account fields are acceptable. */
function check_new_user(string $first, string $last, string $email, string $password): ?string
{
    if ($first === '' || $last === '') {
        return 'Enter a first and last name.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Enter a valid email address.';
    }
    if (strlen($password) < 8) {
        return 'Passwords must be at least 8 characters.';
    }
    if (db_value('SELECT id FROM users WHERE email = ?', [strtolower($email)])) {
        return 'An account with that email already exists.';
    }
    return null;
}

// ---------------------------------------------------------------------------
// Forms: CSRF protection and one-time messages
// ---------------------------------------------------------------------------

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Your session has expired. Go back, reload the page and try again.');
    }
}

function flash(string $message, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function take_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/**
 * Runs a POST handler, turning database errors into a message, then redirects
 * back (post/redirect/get) so a refresh never re-submits the form. The
 * handler runs in a transaction, so a failure part-way saves nothing. It may
 * return a URL to go to instead of $back.
 */
function handle_post(callable $handler, string $back): never
{
    check_csrf();
    db()->begin_transaction();
    try {
        $next = $handler();
        db()->commit();
    } catch (mysqli_sql_exception $ex) {
        db()->rollback();
        flash(db_error_message($ex), 'error');
        $next = null;
    }
    redirect(is_string($next) ? $next : $back);
}
