<?php
// Receives the Portal.html login form and sends the user to their role's page.
require __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $user = current_user();
    redirect($user ? home_url($user) : '../Portal.html');
}

$email = strtolower(post('email'));
$password = (string) ($_POST['password'] ?? '');

$row = $email === '' ? null : db_one('SELECT id, password_hash, is_active FROM users WHERE email = ?', [$email]);

// Same message whether the email or the password is wrong, so the form does not
// reveal which emails have accounts.
if (!$row || !password_verify($password, $row['password_hash'])) {
    usleep(random_int(300000, 600000)); // slows down password guessing
    redirect('../Portal.html?error=invalid');
}
if (!(int) $row['is_active']) {
    redirect('../Portal.html?error=inactive');
}

if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['id']]);
}
db_exec('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$row['id']]);

session_regenerate_id(true); // new session id at login prevents session fixation
$_SESSION = ['user_id' => (int) $row['id']];

$user = load_user((int) $row['id']);
if (!user_pages($user)) {
    $_SESSION = [];
    redirect('../Portal.html?error=norole');
}
redirect(home_url($user));
