<?php
// Admissions office (students, classes, parents) and fees office (charges, payments).
// Each section appears only to people with that role; someone with both sees both.
require __DIR__ . '/includes/bootstrap.php';

$user = require_role('admissions', 'fees');
$canAdmit = has_role($user, 'admissions');
$canFees = has_role($user, 'fees');

$tabs = [];
if ($canAdmit) {
    $tabs += ['students' => 'Students', 'admit' => 'Admit a student', 'parents' => 'Parents'];
}
if ($canFees) {
    $tabs += ['fees' => 'Fee balances', 'payments' => 'Payments', 'charges' => 'Charges'];
}
$tab = isset($tabs[get_param('tab')]) ? get_param('tab') : array_key_first($tabs);
$year = current_year();
$classes = all_classes();
$terms = all_terms();
$termLabel = fn($t) => $t['year_name'] . ' – ' . $t['name'];
$personName = fn($u) => $u['first_name'] . ' ' . $u['last_name'];

const PAY_METHODS = ['mpesa' => 'M-Pesa', 'bank' => 'Bank', 'cash' => 'Cash', 'cheque' => 'Cheque'];
const RELATIONSHIPS = ['mother', 'father', 'guardian', 'other'];

function find_student_by_adm(string $admNo): ?array
{
    return $admNo === '' ? null : db_one('SELECT * FROM students WHERE admission_no = ?', [$admNo]);
}

// ---------------------------------------------------------------------------
// Form submissions
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $back = $_SERVER['REQUEST_URI'];

    handle_post(function () use ($action, $user, $canAdmit, $canFees, $year) {
        $admissionsActions = ['admit_student', 'update_student', 'enroll', 'link_parent', 'unlink_parent', 'reset_parent_password'];
        $feesActions = ['add_charge', 'delete_charge', 'record_payment'];
        if ((in_array($action, $admissionsActions, true) && !$canAdmit) || (in_array($action, $feesActions, true) && !$canFees)) {
            flash('Your account cannot do that.', 'error');
            return;
        }

        switch ($action) {
            case 'admit_student':
                $fields = ['admission_no', 'first_name', 'last_name', 'gender', 'date_of_birth', 'admission_date'];
                foreach ($fields as $f) {
                    if (post($f) === '') {
                        flash('Fill in all the required fields.', 'error');
                        return;
                    }
                }
                if (!in_array(post('gender'), ['male', 'female'], true) || !valid_date(post('date_of_birth')) || !valid_date(post('admission_date'))) {
                    flash('Check the gender and dates.', 'error');
                    return;
                }
                if (find_student_by_adm(post('admission_no'))) {
                    flash('Admission number ' . post('admission_no') . ' is already in use.', 'error');
                    return;
                }
                db_exec(
                    'INSERT INTO students (admission_no, first_name, middle_name, last_name, gender, date_of_birth, admission_date, medical_notes, admitted_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [post('admission_no'), post('first_name'), post('middle_name') ?: null, post('last_name'), post('gender'),
                     post('date_of_birth'), post('admission_date'), post('medical_notes') ?: null, $user['id']]
                );
                $id = (int) db()->insert_id;
                if (post_int('class_id') && $year) {
                    db_exec('INSERT INTO enrollments (student_id, academic_year_id, class_id) VALUES (?, ?, ?)', [$id, $year['id'], post_int('class_id')]);
                }
                flash('Student admitted. Now link a parent or guardian so they can use the portal.');
                return 'admission.php?tab=students&id=' . $id;

            case 'update_student':
                $statuses = ['active', 'suspended', 'transferred', 'graduated', 'withdrawn'];
                if (post('first_name') === '' || post('last_name') === '' || !in_array(post('gender'), ['male', 'female'], true)
                    || !valid_date(post('date_of_birth')) || !in_array(post('status'), $statuses, true)) {
                    flash('Check the details and try again.', 'error');
                    return;
                }
                db_exec(
                    'UPDATE students SET first_name = ?, middle_name = ?, last_name = ?, gender = ?, date_of_birth = ?, status = ?, medical_notes = ? WHERE id = ?',
                    [post('first_name'), post('middle_name') ?: null, post('last_name'), post('gender'), post('date_of_birth'),
                     post('status'), post('medical_notes') ?: null, post_int('student_id')]
                );
                flash('Student details saved.');
                return;

            case 'enroll':
                db_exec(
                    'INSERT INTO enrollments (student_id, academic_year_id, class_id) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE class_id = VALUES(class_id)',
                    [post_int('student_id'), post_int('academic_year_id'), post_int('class_id')]
                );
                flash('Class saved.');
                return;

            case 'link_parent':
                $studentId = post_int('student_id');
                $email = strtolower(post('email'));
                if (!in_array(post('relationship'), RELATIONSHIPS, true) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    flash('Enter a valid email and relationship.', 'error');
                    return;
                }
                $parentId = db_value('SELECT id FROM users WHERE email = ?', [$email]);
                if ($parentId) {
                    add_role((int) $parentId, 'parent');
                } else {
                    $password = (string) ($_POST['password'] ?? '');
                    if ($error = check_new_user(post('first_name'), post('last_name'), $email, $password)) {
                        flash('No account uses that email yet, so a new one is needed: ' . $error, 'error');
                        return;
                    }
                    $parentId = create_user(post('first_name'), post('last_name'), $email, post('phone'), $password, ['parent']);
                    flash('Parent account created. Give them their email and password to log in.');
                }
                $primary = isset($_POST['is_primary_contact']) ? 1 : 0;
                if ($primary) {
                    db_exec('UPDATE parent_student SET is_primary_contact = 0 WHERE student_id = ?', [$studentId]);
                }
                db_exec(
                    'INSERT INTO parent_student (parent_id, student_id, relationship, is_primary_contact) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE relationship = VALUES(relationship), is_primary_contact = VALUES(is_primary_contact)',
                    [$parentId, $studentId, post('relationship'), $primary]
                );
                flash('Parent linked to the student.');
                return;

            case 'unlink_parent':
                db_exec('DELETE FROM parent_student WHERE parent_id = ? AND student_id = ?', [post_int('parent_id'), post_int('student_id')]);
                flash('Parent unlinked. They can no longer see this student.');
                return;

            case 'reset_parent_password':
                $id = post_int('parent_id');
                // The admissions office may only reset accounts that are parent-only, never staff accounts.
                $otherRoles = db_value(
                    "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug <> 'parent'",
                    [$id]
                );
                $password = (string) ($_POST['password'] ?? '');
                if ((int) $otherRoles > 0) {
                    flash('This person also has a staff role. Ask the principal to reset their password.', 'error');
                } elseif (strlen($password) < 8) {
                    flash('Passwords must be at least 8 characters.', 'error');
                } else {
                    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
                    flash('Password reset. Give the parent their new password.');
                }
                return;

            case 'add_charge':
                $term = db_one('SELECT * FROM terms WHERE id = ?', [post_int('term_id')]);
                $amount = (float) post('amount');
                if (!$term || post('description') === '' || $amount <= 0) {
                    flash('Choose a term and enter a description and an amount above zero.', 'error');
                    return;
                }
                if (post('target') === 'class') {
                    $added = db_exec(
                        "INSERT IGNORE INTO fee_charges (student_id, term_id, description, amount, created_by)
                         SELECT en.student_id, ?, ?, ?, ? FROM enrollments en JOIN students s ON s.id = en.student_id
                         WHERE en.class_id = ? AND en.academic_year_id = ? AND s.status = 'active'",
                        [$term['id'], post('description'), $amount, $user['id'], post_int('class_id'), $term['academic_year_id']]
                    );
                    flash($added . ' student(s) charged. Students who already had this charge for the term were skipped.');
                } else {
                    $student = find_student_by_adm(post('admission_no'));
                    if (!$student) {
                        flash('No student has that admission number.', 'error');
                        return;
                    }
                    db_exec('INSERT INTO fee_charges (student_id, term_id, description, amount, created_by) VALUES (?, ?, ?, ?, ?)',
                        [$student['id'], $term['id'], post('description'), $amount, $user['id']]);
                    flash('Charge added for ' . student_name($student) . '.');
                }
                return;

            case 'delete_charge':
                db_exec('DELETE FROM fee_charges WHERE id = ?', [post_int('charge_id')]);
                flash('Charge removed.');
                return;

            case 'record_payment':
                $student = find_student_by_adm(post('admission_no'));
                $amount = (float) post('amount');
                $method = post('method');
                if (!$student) {
                    flash('No student has that admission number.', 'error');
                    return;
                }
                if ($amount <= 0 || !isset(PAY_METHODS[$method]) || !valid_date(post('paid_on')) || post('paid_on') > date('Y-m-d')) {
                    flash('Enter an amount above zero, a payment method and a date that is not in the future.', 'error');
                    return;
                }
                if ($method !== 'cash' && post('reference') === '') {
                    flash('Enter the M-Pesa code, bank slip or cheque number.', 'error');
                    return;
                }
                if (post('reference') !== '' && db_value('SELECT id FROM fee_payments WHERE method = ? AND reference = ?', [$method, post('reference')])) {
                    flash('Note: reference ' . post('reference') . ' was used before. That is fine if one payment covers siblings.', 'warn');
                }
                db_exec(
                    'INSERT INTO fee_payments (student_id, amount, method, reference, paid_on, received_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$student['id'], $amount, $method, post('reference') ?: null, post('paid_on'), $user['id']]
                );
                flash(money($amount) . ' recorded for ' . student_name($student) . '. New balance: ' . money(student_balance((int) $student['id'])) . '.');
                return;
        }
    }, $back);
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------

page_start('Admissions & Fees', $user, $tabs, $tab, 'admission.php');

/** Admission-number box with suggestions from all students. */
function adm_datalist(): string
{
    $html = '<datalist id="adm-list">';
    foreach (db_all('SELECT admission_no, first_name, last_name FROM students ORDER BY admission_no') as $s) {
        $html .= '<option value="' . e($s['admission_no']) . '">' . e($s['first_name'] . ' ' . $s['last_name']) . '</option>';
    }
    return $html . '</datalist>';
}

if ($tab === 'students' && get_param('id') !== ''):
    $student = db_one('SELECT * FROM students WHERE id = ?', [(int) get_param('id')]);
    if (!$student): ?>
        <section class="panel"><p>Student not found. <a href="?tab=students">Back to students</a></p></section>
    <?php else:
        $sid = (int) $student['id'];
        $enrollments = db_all(
            'SELECT y.name AS year_name, c.name AS class_name, c.stream FROM enrollments en
             JOIN academic_years y ON y.id = en.academic_year_id JOIN classes c ON c.id = en.class_id
             WHERE en.student_id = ? ORDER BY y.start_date DESC',
            [$sid]
        );
        $years = db_all('SELECT * FROM academic_years ORDER BY start_date DESC');
        $parents = db_all(
            'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, ps.relationship, ps.is_primary_contact
             FROM parent_student ps JOIN users u ON u.id = ps.parent_id WHERE ps.student_id = ? ORDER BY ps.is_primary_contact DESC',
            [$sid]
        );
        ?>
        <p><a href="?tab=students">&larr; All students</a></p>
        <h2><?= e(student_name($student)) ?> <small class="muted"><?= e($student['admission_no']) ?></small> <?= status_badge($student['status']) ?></h2>

        <div class="cols">
            <section class="panel">
                <h3>Details</h3>
                <form method="post" class="form-grid">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_student">
                    <input type="hidden" name="student_id" value="<?= $sid ?>">
                    <label>First name <input name="first_name" value="<?= e($student['first_name']) ?>" required></label>
                    <label>Middle name <input name="middle_name" value="<?= e($student['middle_name']) ?>"></label>
                    <label>Last name <input name="last_name" value="<?= e($student['last_name']) ?>" required></label>
                    <label>Gender
                        <select name="gender">
                            <?php foreach (['male', 'female'] as $g): ?><option value="<?= $g ?>"<?= $student['gender'] === $g ? ' selected' : '' ?>><?= ucfirst($g) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>Date of birth <input type="date" name="date_of_birth" value="<?= e($student['date_of_birth']) ?>" required></label>
                    <label>Status
                        <select name="status">
                            <?php foreach (['active', 'suspended', 'transferred', 'graduated', 'withdrawn'] as $st): ?><option value="<?= $st ?>"<?= $student['status'] === $st ? ' selected' : '' ?>><?= ucfirst($st) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="span-2">Medical notes (staff only) <textarea name="medical_notes" rows="3"><?= e($student['medical_notes']) ?></textarea></label>
                    <p class="muted span-2">Admitted <?= e(nice_date($student['admission_date'])) ?></p>
                    <button class="btn span-2" type="submit">Save details</button>
                </form>
            </section>

            <section class="panel">
                <h3>Class</h3>
                <ul class="plain">
                    <?php foreach ($enrollments as $en): ?>
                        <li><strong><?= e($en['year_name']) ?></strong> <?= e(class_label($en)) ?></li>
                    <?php endforeach; ?>
                    <?php if (!$enrollments): ?><li class="muted">Not in a class yet.</li><?php endif; ?>
                </ul>
                <?php if ($years && $classes): ?>
                <form method="post" class="form-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="enroll">
                    <input type="hidden" name="student_id" value="<?= $sid ?>">
                    <label>Year <select name="academic_year_id"><?= select_options($years, $year['id'] ?? '', 'id', fn($y) => $y['name']) ?></select></label>
                    <label>Class <select name="class_id"><?= select_options($classes, '', 'id', 'class_label') ?></select></label>
                    <button class="btn" type="submit">Set class</button>
                </form>
                <?php else: ?>
                    <p class="muted">The principal needs to add academic years and classes first.</p>
                <?php endif; ?>

                <?php if ($canFees): ?>
                    <p><a href="?tab=fees&amp;student=<?= $sid ?>">Fee statement &rarr;</a></p>
                <?php endif; ?>
            </section>
        </div>

        <section class="panel">
            <h3>Parents and guardians</h3>
            <table>
                <thead><tr><th>Name</th><th>Relationship</th><th>Email</th><th>Phone</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($parents as $p): ?>
                    <tr>
                        <td><?= e($personName($p)) ?><?= $p['is_primary_contact'] ? ' <span class="badge badge-active">Primary</span>' : '' ?></td>
                        <td><?= e(ucfirst($p['relationship'])) ?></td>
                        <td><?= e($p['email']) ?></td>
                        <td><?= e($p['phone']) ?></td>
                        <td>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="unlink_parent">
                                <input type="hidden" name="parent_id" value="<?= (int) $p['id'] ?>">
                                <input type="hidden" name="student_id" value="<?= $sid ?>">
                                <button class="link-btn danger" type="submit">Unlink</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$parents): ?><tr><td colspan="5" class="muted">No parent linked yet.</td></tr><?php endif; ?>
                </tbody>
            </table>

            <h3>Link a parent</h3>
            <p class="muted">If the email already has an account it is linked straight away. Otherwise fill in the rest to create a parent account.</p>
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="link_parent">
                <input type="hidden" name="student_id" value="<?= $sid ?>">
                <label>Email <input type="email" name="email" required></label>
                <label>Relationship
                    <select name="relationship"><?php foreach (RELATIONSHIPS as $r): ?><option value="<?= $r ?>"><?= ucfirst($r) ?></option><?php endforeach; ?></select>
                </label>
                <label>First name <input name="first_name"></label>
                <label>Last name <input name="last_name"></label>
                <label>Phone <input name="phone"></label>
                <label>Starting password <input type="password" name="password" minlength="8" autocomplete="new-password"></label>
                <label class="check span-2"><input type="checkbox" name="is_primary_contact"> Primary contact</label>
                <button class="btn span-2" type="submit">Link parent</button>
            </form>
        </section>
    <?php endif;

elseif ($tab === 'students'):
    $search = get_param('q');
    $classFilter = (int) get_param('class') ?: null;
    $students = student_list($year['id'] ?? null, $search, $classFilter);
    ?>
    <section class="panel">
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="students">
            <label>Search <input type="search" name="q" value="<?= e($search) ?>" placeholder="Name or admission number"></label>
            <label>Class <select name="class"><?= select_options($classes, $classFilter, 'id', 'class_label', 'All classes') ?></select></label>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Adm. no</th><th>Name</th><th>Gender</th><th>Class<?= $year ? ' (' . e($year['name']) . ')' : '' ?></th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($students as $s): ?>
                <tr>
                    <td><?= e($s['admission_no']) ?></td>
                    <td><?= e(student_name($s)) ?></td>
                    <td><?= e(ucfirst($s['gender'])) ?></td>
                    <td><?= e(class_label($s) ?: '—') ?></td>
                    <td><?= status_badge($s['status']) ?></td>
                    <td><a href="?tab=students&amp;id=<?= (int) $s['id'] ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$students): ?><tr><td colspan="6" class="muted">No students found.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </section>

<?php elseif ($tab === 'admit'):
    $lastNo = db_value("SELECT admission_no FROM students WHERE admission_no REGEXP '^[0-9]+$' ORDER BY CAST(admission_no AS UNSIGNED) DESC LIMIT 1");
    ?>
    <section class="panel">
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="admit_student">
            <label>Admission number <input name="admission_no" value="<?= $lastNo !== null ? e((string) ((int) $lastNo + 1)) : '' ?>" required></label>
            <label>Admission date <input type="date" name="admission_date" value="<?= e(date('Y-m-d')) ?>" required></label>
            <label>First name <input name="first_name" required></label>
            <label>Middle name <input name="middle_name"></label>
            <label>Last name <input name="last_name" required></label>
            <label>Gender
                <select name="gender" required><option value="">Choose</option><option value="male">Male</option><option value="female">Female</option></select>
            </label>
            <label>Date of birth <input type="date" name="date_of_birth" required></label>
            <label>Class<?= $year ? ' for ' . e($year['name']) : '' ?>
                <select name="class_id"<?= $year ? '' : ' disabled' ?>><?= select_options($classes, '', 'id', 'class_label', 'Choose later') ?></select>
            </label>
            <label class="span-2">Medical notes (allergies, conditions; staff only) <textarea name="medical_notes" rows="3"></textarea></label>
            <button class="btn span-2" type="submit">Admit student</button>
        </form>
    </section>

<?php elseif ($tab === 'parents'):
    $parents = db_all(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.last_login_at,
                GROUP_CONCAT(CONCAT(s.first_name, ' ', s.last_name) ORDER BY s.first_name SEPARATOR ', ') AS children,
                (SELECT COUNT(*) FROM user_roles ur2 JOIN roles r2 ON r2.id = ur2.role_id WHERE ur2.user_id = u.id AND r2.slug <> 'parent') AS staff_roles
         FROM users u
         JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id AND r.slug = 'parent'
         LEFT JOIN parent_student ps ON ps.parent_id = u.id LEFT JOIN students s ON s.id = ps.student_id
         WHERE u.is_active = 1
         GROUP BY u.id ORDER BY u.first_name, u.last_name"
    );
    ?>
    <section class="panel">
        <p class="muted">To add a parent, open the student and use <em>Link a parent</em>.</p>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Children</th><th>Last login</th><th>Reset password</th></tr></thead>
            <tbody>
            <?php foreach ($parents as $p): ?>
                <tr>
                    <td><?= e($personName($p)) ?></td>
                    <td><?= e($p['email']) ?></td>
                    <td><?= e($p['phone']) ?></td>
                    <td><?= e($p['children'] ?? '—') ?></td>
                    <td><?= e($p['last_login_at'] ? nice_date($p['last_login_at']) : 'Never') ?></td>
                    <td>
                        <?php if ((int) $p['staff_roles'] === 0): ?>
                        <form method="post" class="form-row">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reset_parent_password">
                            <input type="hidden" name="parent_id" value="<?= (int) $p['id'] ?>">
                            <input type="password" name="password" minlength="8" placeholder="New password" aria-label="New password for <?= e($personName($p)) ?>" autocomplete="new-password" required>
                            <button class="btn small" type="submit">Reset</button>
                        </form>
                        <?php else: ?><span class="muted">Staff account</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$parents): ?><tr><td colspan="6" class="muted">No parent accounts yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </section>

<?php elseif ($tab === 'fees' && get_param('student') !== ''):
    $student = db_one('SELECT * FROM students WHERE id = ?', [(int) get_param('student')]);
    if (!$student): ?>
        <section class="panel"><p>Student not found. <a href="?tab=fees">Back to balances</a></p></section>
    <?php else:
        $sid = (int) $student['id'];
        $charges = db_all(
            'SELECT fc.id, fc.description, fc.amount, fc.created_at, t.name AS term_name, y.name AS year_name
             FROM fee_charges fc JOIN terms t ON t.id = fc.term_id JOIN academic_years y ON y.id = t.academic_year_id
             WHERE fc.student_id = ? ORDER BY t.start_date DESC, fc.id',
            [$sid]
        );
        $payments = db_all(
            'SELECT p.*, u.first_name, u.last_name FROM fee_payments p JOIN users u ON u.id = p.received_by
             WHERE p.student_id = ? ORDER BY p.paid_on DESC, p.id DESC',
            [$sid]
        );
        $totalCharged = array_sum(array_column($charges, 'amount'));
        $totalPaid = array_sum(array_column($payments, 'amount'));
        ?>
        <p><a href="?tab=fees">&larr; All balances</a></p>
        <h2>Fee statement: <?= e(student_name($student)) ?> <small class="muted"><?= e($student['admission_no']) ?></small></h2>
        <div class="stats">
            <div class="stat"><span>Charged</span><strong><?= e(money($totalCharged)) ?></strong></div>
            <div class="stat"><span>Paid</span><strong><?= e(money($totalPaid)) ?></strong></div>
            <div class="stat"><span>Balance</span><strong class="<?= $totalCharged - $totalPaid > 0 ? 'owing' : '' ?>"><?= e(money($totalCharged - $totalPaid)) ?></strong></div>
        </div>
        <div class="cols">
            <section class="panel">
                <h3>Charges</h3>
                <table>
                    <thead><tr><th>Term</th><th>Item</th><th class="num">Amount</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($charges as $c): ?>
                        <tr>
                            <td><?= e($c['year_name'] . ' – ' . $c['term_name']) ?></td>
                            <td><?= e($c['description']) ?></td>
                            <td class="num"><?= e(money($c['amount'])) ?></td>
                            <td>
                                <form method="post" onsubmit="return confirm('Remove this charge?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_charge">
                                    <input type="hidden" name="charge_id" value="<?= (int) $c['id'] ?>">
                                    <button class="link-btn danger" type="submit">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$charges): ?><tr><td colspan="4" class="muted">No charges.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </section>
            <section class="panel">
                <h3>Payments</h3>
                <table>
                    <thead><tr><th>Date</th><th>Method</th><th>Reference</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($payments as $p): ?>
                        <tr>
                            <td><?= e(nice_date($p['paid_on'])) ?></td>
                            <td><?= e(PAY_METHODS[$p['method']]) ?></td>
                            <td><?= e($p['reference'] ?? '—') ?></td>
                            <td class="num"><?= e(money($p['amount'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$payments): ?><tr><td colspan="4" class="muted">No payments.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                <h3>Record a payment</h3>
                <form method="post" class="form-grid">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="record_payment">
                    <input type="hidden" name="admission_no" value="<?= e($student['admission_no']) ?>">
                    <label>Amount (KES) <input type="number" name="amount" min="1" step="0.01" required></label>
                    <label>Method <select name="method"><?php foreach (PAY_METHODS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
                    <label>Reference <input name="reference" placeholder="M-Pesa code, slip no."></label>
                    <label>Paid on <input type="date" name="paid_on" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></label>
                    <button class="btn span-2" type="submit">Record payment</button>
                </form>
            </section>
        </div>
    <?php endif;

elseif ($tab === 'fees'):
    $search = get_param('q');
    $classFilter = (int) get_param('class') ?: null;
    $owingOnly = get_param('owing') === '1';
    $students = student_list($year['id'] ?? null, $search, $classFilter, 1000);
    if ($owingOnly) {
        $students = array_filter($students, fn($s) => $s['balance'] > 0);
    }
    ?>
    <section class="panel">
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="fees">
            <label>Search <input type="search" name="q" value="<?= e($search) ?>" placeholder="Name or admission number"></label>
            <label>Class <select name="class"><?= select_options($classes, $classFilter, 'id', 'class_label', 'All classes') ?></select></label>
            <label class="check"><input type="checkbox" name="owing" value="1"<?= $owingOnly ? ' checked' : '' ?>> Only students who owe</label>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Adm. no</th><th>Name</th><th>Class</th><th class="num">Charged</th><th class="num">Paid</th><th class="num">Balance</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($students as $s): ?>
                <tr>
                    <td><?= e($s['admission_no']) ?></td>
                    <td><?= e(student_name($s)) ?></td>
                    <td><?= e(class_label($s) ?: '—') ?></td>
                    <td class="num"><?= e(money($s['charged'])) ?></td>
                    <td class="num"><?= e(money($s['paid'])) ?></td>
                    <td class="num<?= $s['balance'] > 0 ? ' owing' : '' ?>"><?= e(money($s['balance'])) ?></td>
                    <td><a href="?tab=fees&amp;student=<?= (int) $s['id'] ?>">Statement</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$students): ?><tr><td colspan="7" class="muted">No students found.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($students): ?>
            <tfoot><tr><th colspan="3">Total</th>
                <th class="num"><?= e(money(array_sum(array_column($students, 'charged')))) ?></th>
                <th class="num"><?= e(money(array_sum(array_column($students, 'paid')))) ?></th>
                <th class="num"><?= e(money(array_sum(array_column($students, 'balance')))) ?></th><th></th></tr></tfoot>
            <?php endif; ?>
        </table>
        </div>
    </section>

<?php elseif ($tab === 'payments'):
    $recent = db_all(
        'SELECT p.*, s.admission_no, s.first_name, s.middle_name, s.last_name, u.first_name AS by_first, u.last_name AS by_last
         FROM fee_payments p JOIN students s ON s.id = p.student_id JOIN users u ON u.id = p.received_by
         ORDER BY p.created_at DESC, p.id DESC LIMIT 50'
    );
    $totals = db_one(
        "SELECT COALESCE(SUM(CASE WHEN paid_on = CURDATE() THEN amount END), 0) AS today,
                COALESCE(SUM(CASE WHEN paid_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount END), 0) AS month
         FROM fee_payments"
    );
    ?>
    <div class="stats">
        <div class="stat"><span>Collected today</span><strong><?= e(money($totals['today'])) ?></strong></div>
        <div class="stat"><span>Collected this month</span><strong><?= e(money($totals['month'])) ?></strong></div>
    </div>
    <section class="panel">
        <h2>Record a payment</h2>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="record_payment">
            <label>Admission number <input name="admission_no" list="adm-list" required></label>
            <label>Amount (KES) <input type="number" name="amount" min="1" step="0.01" required></label>
            <label>Method <select name="method"><?php foreach (PAY_METHODS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
            <label>Reference <input name="reference" placeholder="M-Pesa code, slip no."></label>
            <label>Paid on <input type="date" name="paid_on" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></label>
            <button class="btn" type="submit">Record payment</button>
            <?= adm_datalist() ?>
        </form>
    </section>
    <section class="panel">
        <h2>Latest payments</h2>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Date</th><th>Student</th><th>Method</th><th>Reference</th><th class="num">Amount</th><th>Received by</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $p): ?>
                <tr>
                    <td><?= e(nice_date($p['paid_on'])) ?></td>
                    <td><a href="?tab=fees&amp;student=<?= (int) $p['student_id'] ?>"><?= e($p['admission_no'] . ' ' . student_name($p)) ?></a></td>
                    <td><?= e(PAY_METHODS[$p['method']]) ?></td>
                    <td><?= e($p['reference'] ?? '—') ?></td>
                    <td class="num"><?= e(money($p['amount'])) ?></td>
                    <td><?= e($p['by_first'] . ' ' . $p['by_last']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recent): ?><tr><td colspan="6" class="muted">No payments yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </section>

<?php elseif ($tab === 'charges'):
    $termId = (int) get_param('term') ?: (current_term()['id'] ?? 0);
    $summary = db_all(
        'SELECT description, COUNT(*) AS students, SUM(amount) AS total FROM fee_charges WHERE term_id = ? GROUP BY description ORDER BY description',
        [$termId]
    );
    ?>
    <?php if (!$terms): ?>
        <section class="panel"><p class="muted">The principal needs to add terms before fees can be charged.</p></section>
    <?php else: ?>
    <section class="panel">
        <h2>Add a charge</h2>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_charge">
            <label>Term <select name="term_id"><?= select_options($terms, $termId, 'id', $termLabel) ?></select></label>
            <label>Item <input name="description" placeholder="Tuition, Lunch, Transport" required></label>
            <label>Amount (KES) <input type="number" name="amount" min="1" step="0.01" required></label>
            <fieldset>
                <legend>Charge</legend>
                <label class="check"><input type="radio" name="target" value="class" checked> A whole class</label>
                <label class="check"><input type="radio" name="target" value="student"> One student</label>
            </fieldset>
            <label>Class <select name="class_id"><?= select_options($classes, '', 'id', 'class_label') ?></select></label>
            <label>Or admission number <input name="admission_no" list="adm-list"></label>
            <button class="btn span-2" type="submit">Add charge</button>
            <?= adm_datalist() ?>
        </form>
        <p class="muted">A whole-class charge goes to every active student in that class for the term's year. A student is never charged the same item twice in one term.</p>
    </section>
    <section class="panel">
        <h2>Charges by term</h2>
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="charges">
            <label>Term <select name="term" onchange="this.form.submit()"><?= select_options($terms, $termId, 'id', $termLabel) ?></select></label>
        </form>
        <table>
            <thead><tr><th>Item</th><th class="num">Students</th><th class="num">Total</th></tr></thead>
            <tbody>
            <?php foreach ($summary as $row): ?>
                <tr><td><?= e($row['description']) ?></td><td class="num"><?= (int) $row['students'] ?></td><td class="num"><?= e(money($row['total'])) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$summary): ?><tr><td colspan="3" class="muted">Nothing charged for this term yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>
<?php endif;

page_end();
