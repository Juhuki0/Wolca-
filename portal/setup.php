<?php
// One-time setup: creates the first principal account. It works only while
// there are no users at all, and only from the server itself (localhost).
require __DIR__ . '/includes/bootstrap.php';

$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$open = $local && (int) db_value('SELECT COUNT(*) FROM users') === 0;

if ($open && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handle_post(function () {
        if ((int) db_value('SELECT COUNT(*) FROM users') > 0) {
            return;
        }
        $first = post('first_name');
        $last = post('last_name');
        $email = post('email');
        $password = (string) ($_POST['password'] ?? '');
        if ($error = check_new_user($first, $last, $email, $password)) {
            flash($error, 'error');
            return;
        }
        create_user($first, $last, $email, post('phone'), $password, ['principal']);
        return '../Portal.html?setup=done';
    }, 'setup.php');
}

page_start('Portal setup', null);
?>
<section class="panel narrow">
    <?php if (!$local): ?>
        <p>Setup can only be run from the school server itself.</p>
    <?php elseif (!$open): ?>
        <p>Setup is already complete. <a href="../Portal.html">Go to the login page</a>.</p>
    <?php else: ?>
        <p>Create the principal's account. The principal can then add every other staff member from the portal.</p>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <label>First name <input name="first_name" required></label>
            <label>Last name <input name="last_name" required></label>
            <label>Email <input type="email" name="email" required></label>
            <label>Phone <input name="phone"></label>
            <label class="span-2">Password (at least 8 characters) <input type="password" name="password" minlength="8" required></label>
            <button class="btn span-2" type="submit">Create principal account</button>
        </form>
    <?php endif; ?>
</section>
<?php page_end();
