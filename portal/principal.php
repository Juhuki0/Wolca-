<?php
// Principal and deputy: school overview, staff/parent accounts, academic setup.
require __DIR__ . '/includes/bootstrap.php';

$user = require_role('principal', 'deputy');
$tabs = ['overview' => 'Overview', 'users' => 'Users', 'academics' => 'Academics', 'students' => 'Students'];
$tab = isset($tabs[get_param('tab')]) ? get_param('tab') : 'overview';
$year = current_year();
$roles = db_all('SELECT id, slug, name FROM roles ORDER BY id');
$roleSlugs = array_column($roles, 'slug');

// ---------------------------------------------------------------------------
// Form submissions
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $back = 'principal.php?tab=' . urlencode(post('tab') ?: $tab);

    handle_post(function () use ($action, $user, $roleSlugs) {
        $pickedRoles = array_values(array_intersect($roleSlugs, (array) ($_POST['roles'] ?? [])));

        switch ($action) {
            case 'create_user':
                $password = (string) ($_POST['password'] ?? '');
                if ($error = check_new_user(post('first_name'), post('last_name'), post('email'), $password)) {
                    flash($error, 'error');
                    return;
                }
                if (!$pickedRoles) {
                    flash('Choose at least one role.', 'error');
                    return;
                }
                create_user(post('first_name'), post('last_name'), post('email'), post('phone'), $password, $pickedRoles);
                flash('Account created for ' . post('first_name') . '. Give them their email and password to log in.');
                return;

            case 'update_user':
                $id = post_int('user_id');
                if ($id === $user['id']) {
                    flash('You cannot change your own roles or status here. Ask another principal or deputy.', 'error');
                    return;
                }
                if (!$pickedRoles) {
                    flash('Choose at least one role.', 'error');
                    return;
                }
                db_exec('UPDATE users SET first_name = ?, last_name = ?, phone = ?, is_active = ? WHERE id = ?', [
                    post('first_name'), post('last_name'), post('phone') ?: null, isset($_POST['is_active']) ? 1 : 0, $id,
                ]);
                db_exec('DELETE FROM user_roles WHERE user_id = ?', [$id]);
                foreach ($pickedRoles as $slug) {
                    add_role($id, $slug);
                }
                $password = (string) ($_POST['password'] ?? '');
                if ($password !== '') {
                    if (strlen($password) < 8) {
                        flash('Passwords must be at least 8 characters. The password was not changed.', 'error');
                    } else {
                        db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
                    }
                }
                flash('Account updated.');
                return 'principal.php?tab=users';

            case 'add_year':
                if (!valid_date(post('start_date')) || !valid_date(post('end_date')) || post('name') === '') {
                    flash('Enter a name and both dates.', 'error');
                    return;
                }
                db_exec('INSERT INTO academic_years (name, start_date, end_date) VALUES (?, ?, ?)',
                    [post('name'), post('start_date'), post('end_date')]);
                flash('Academic year added.');
                return;

            case 'add_term':
                if (!valid_date(post('start_date')) || !valid_date(post('end_date')) || post('name') === '') {
                    flash('Enter a name and both dates.', 'error');
                    return;
                }
                $yr = db_one('SELECT * FROM academic_years WHERE id = ?', [post_int('academic_year_id')]);
                if (!$yr || post('start_date') < $yr['start_date'] || post('end_date') > $yr['end_date']) {
                    flash('The term must fall inside its academic year.', 'error');
                    return;
                }
                db_exec('INSERT INTO terms (academic_year_id, name, start_date, end_date) VALUES (?, ?, ?, ?)',
                    [$yr['id'], post('name'), post('start_date'), post('end_date')]);
                flash('Term added.');
                return;

            case 'add_class':
                if (post('name') === '') {
                    flash('Enter a class name.', 'error');
                    return;
                }
                db_exec('INSERT INTO classes (name, stream, class_teacher_id) VALUES (?, ?, ?)',
                    [post('name'), post('stream'), post_int('class_teacher_id') ?: null]);
                flash('Class added.');
                return;

            case 'set_class_teacher':
                db_exec('UPDATE classes SET class_teacher_id = ? WHERE id = ?',
                    [post_int('class_teacher_id') ?: null, post_int('class_id')]);
                flash('Class teacher updated.');
                return;

            case 'add_subject':
                if (post('code') === '' || post('name') === '') {
                    flash('Enter a subject code and name.', 'error');
                    return;
                }
                db_exec('INSERT INTO subjects (code, name) VALUES (?, ?)', [strtoupper(post('code')), post('name')]);
                flash('Subject added.');
                return;

            case 'add_assignment':
                db_exec(
                    'INSERT INTO teaching_assignments (academic_year_id, class_id, subject_id, teacher_id) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE teacher_id = VALUES(teacher_id)',
                    [post_int('academic_year_id'), post_int('class_id'), post_int('subject_id'), post_int('teacher_id')]
                );
                flash('Teaching assignment saved.');
                return;

            case 'delete_assignment':
                db_exec('DELETE FROM teaching_assignments WHERE id = ?', [post_int('id')]);
                flash('Teaching assignment removed.');
                return;

            case 'add_exam':
                if (post('name') === '') {
                    flash('Enter an exam name.', 'error');
                    return;
                }
                db_exec('INSERT INTO exams (term_id, name) VALUES (?, ?)', [post_int('term_id'), post('name')]);
                flash('Exam added. Teachers can now enter marks for it.');
                return;

            case 'set_published':
                db_exec('UPDATE exams SET is_published = ? WHERE id = ?', [post_int('published') ? 1 : 0, post_int('exam_id')]);
                flash(post_int('published') ? 'Results published. Parents can now see them.' : 'Results hidden from parents.');
                return;
        }
    }, $back);
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------

$teachers = db_all(
    "SELECT DISTINCT u.id, u.first_name, u.last_name FROM users u
     JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
     WHERE r.slug = 'teacher' AND u.is_active = 1 ORDER BY u.first_name, u.last_name"
);
$personName = fn($u) => $u['first_name'] . ' ' . $u['last_name'];

page_start('Principal', $user, $tabs, $tab, 'principal.php');

if ($tab === 'overview'):
    $stats = db_one(
        "SELECT
            (SELECT COUNT(*) FROM students WHERE status = 'active') AS students,
            (SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
               JOIN users u ON u.id = ur.user_id WHERE r.slug <> 'parent' AND u.is_active = 1) AS staff,
            (SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
               JOIN users u ON u.id = ur.user_id WHERE r.slug = 'parent' AND u.is_active = 1) AS parents,
            (SELECT COALESCE(SUM(amount), 0) FROM fee_charges) AS charged,
            (SELECT COALESCE(SUM(amount), 0) FROM fee_payments) AS paid"
    );
    $today = db_all('SELECT status, COUNT(*) n FROM attendance WHERE attendance_date = CURDATE() GROUP BY status');
    $todayCounts = array_column($today, 'n', 'status');
    $unmarked = $year ? db_all(
        'SELECT c.name AS class_name, c.stream, u.first_name, u.last_name, COUNT(en.id) AS pupils
         FROM classes c
         JOIN enrollments en ON en.class_id = c.id AND en.academic_year_id = ?
         LEFT JOIN users u ON u.id = c.class_teacher_id
         WHERE NOT EXISTS (SELECT 1 FROM attendance a WHERE a.class_id = c.id AND a.attendance_date = CURDATE())
         GROUP BY c.id ORDER BY c.name, c.stream',
        [$year['id']]
    ) : [];
    $recent = db_all('SELECT admission_no, first_name, middle_name, last_name, admission_date FROM students ORDER BY created_at DESC LIMIT 6');
    ?>
    <div class="stats">
        <div class="stat"><span>Active students</span><strong><?= (int) $stats['students'] ?></strong></div>
        <div class="stat"><span>Staff accounts</span><strong><?= (int) $stats['staff'] ?></strong></div>
        <div class="stat"><span>Parent accounts</span><strong><?= (int) $stats['parents'] ?></strong></div>
        <div class="stat"><span>Fees collected</span><strong><?= e(money($stats['paid'])) ?></strong></div>
        <div class="stat"><span>Fees outstanding</span><strong><?= e(money($stats['charged'] - $stats['paid'])) ?></strong></div>
    </div>

    <div class="cols">
        <section class="panel">
            <h2>Attendance today</h2>
            <?php if (!$today): ?>
                <p class="muted">No registers have been marked today.</p>
            <?php else: ?>
                <ul class="plain">
                    <?php foreach (['present', 'late', 'absent', 'excused'] as $s): ?>
                        <li><?= status_badge($s) ?> <?= (int) ($todayCounts[$s] ?? 0) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($unmarked): ?>
                <h3>Registers not yet marked</h3>
                <table>
                    <thead><tr><th>Class</th><th>Class teacher</th><th>Pupils</th></tr></thead>
                    <tbody>
                    <?php foreach ($unmarked as $c): ?>
                        <tr><td><?= e(class_label($c)) ?></td><td><?= e($c['first_name'] ? $personName($c) : '—') ?></td><td><?= (int) $c['pupils'] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>Recent admissions</h2>
            <?php if (!$recent): ?>
                <p class="muted">No students yet.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Adm. no</th><th>Name</th><th>Admitted</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $s): ?>
                        <tr><td><?= e($s['admission_no']) ?></td><td><?= e(student_name($s)) ?></td><td><?= e(nice_date($s['admission_date'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    </div>

    <?php if (!$year): ?>
        <p class="flash flash-error">No academic year has been set up yet. Add one under <a href="?tab=academics">Academics</a>.</p>
    <?php endif; ?>

<?php elseif ($tab === 'users'):
    $editing = get_param('edit') !== '' ? db_one('SELECT * FROM users WHERE id = ?', [(int) get_param('edit')]) : null;
    $users = db_all(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.is_active, u.last_login_at,
                GROUP_CONCAT(r.name ORDER BY r.id SEPARATOR ', ') AS role_names
         FROM users u
         LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id
         GROUP BY u.id ORDER BY u.is_active DESC, u.first_name, u.last_name"
    );
    ?>
    <?php if ($editing):
        $editingRoles = array_column(db_all('SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$editing['id']]), 'slug');
        ?>
        <section class="panel">
            <h2>Edit <?= e($personName($editing)) ?> <small class="muted"><?= e($editing['email']) ?></small></h2>
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" name="user_id" value="<?= (int) $editing['id'] ?>">
                <label>First name <input name="first_name" value="<?= e($editing['first_name']) ?>" required></label>
                <label>Last name <input name="last_name" value="<?= e($editing['last_name']) ?>" required></label>
                <label>Phone <input name="phone" value="<?= e($editing['phone']) ?>"></label>
                <label>New password <input type="password" name="password" minlength="8" placeholder="Leave blank to keep" autocomplete="new-password"></label>
                <fieldset class="span-2">
                    <legend>Roles</legend>
                    <?php foreach ($roles as $r): ?>
                        <label class="check"><input type="checkbox" name="roles[]" value="<?= e($r['slug']) ?>"<?= in_array($r['slug'], $editingRoles, true) ? ' checked' : '' ?>> <?= e($r['name']) ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <label class="check span-2"><input type="checkbox" name="is_active"<?= $editing['is_active'] ? ' checked' : '' ?>> Account active (untick to stop this person logging in)</label>
                <div class="span-2 actions">
                    <button class="btn" type="submit">Save changes</button>
                    <a href="?tab=users">Cancel</a>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <section class="panel">
        <h2>Add an account</h2>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_user">
            <label>First name <input name="first_name" required></label>
            <label>Last name <input name="last_name" required></label>
            <label>Email <input type="email" name="email" required></label>
            <label>Phone <input name="phone"></label>
            <label class="span-2">Starting password (at least 8 characters) <input type="password" name="password" minlength="8" required autocomplete="new-password"></label>
            <fieldset class="span-2">
                <legend>Roles</legend>
                <?php foreach ($roles as $r): ?>
                    <label class="check"><input type="checkbox" name="roles[]" value="<?= e($r['slug']) ?>"> <?= e($r['name']) ?></label>
                <?php endforeach; ?>
            </fieldset>
            <button class="btn span-2" type="submit">Create account</button>
        </form>
    </section>

    <section class="panel">
        <h2>All accounts</h2>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Name</th><th>Email</th><th>Roles</th><th>Status</th><th>Last login</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?= e($personName($u)) ?></td>
                    <td><?= e($u['email']) ?></td>
                    <td><?= e($u['role_names'] ?? '—') ?></td>
                    <td><?= status_badge($u['is_active'] ? 'active' : 'inactive') ?></td>
                    <td><?= e($u['last_login_at'] ? nice_date($u['last_login_at']) : 'Never') ?></td>
                    <td><?php if ((int) $u['id'] !== $user['id']): ?><a href="?tab=users&amp;edit=<?= (int) $u['id'] ?>">Edit</a><?php else: ?><span class="muted">You</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>

<?php elseif ($tab === 'academics'):
    $years = db_all('SELECT * FROM academic_years ORDER BY start_date DESC');
    $terms = all_terms();
    $classes = db_all(
        'SELECT c.id, c.name AS class_name, c.stream, c.class_teacher_id, u.first_name, u.last_name
         FROM classes c LEFT JOIN users u ON u.id = c.class_teacher_id ORDER BY c.name, c.stream'
    );
    $subjects = db_all('SELECT * FROM subjects ORDER BY name');
    $assignYear = (int) (get_param('year') ?: ($year['id'] ?? 0));
    $assignments = db_all(
        'SELECT ta.id, c.name AS class_name, c.stream, s.name AS subject, u.first_name, u.last_name
         FROM teaching_assignments ta
         JOIN classes c ON c.id = ta.class_id JOIN subjects s ON s.id = ta.subject_id JOIN users u ON u.id = ta.teacher_id
         WHERE ta.academic_year_id = ? ORDER BY c.name, c.stream, s.name',
        [$assignYear]
    );
    $exams = db_all(
        'SELECT e.id, e.name, e.is_published, t.name AS term_name, y.name AS year_name,
                (SELECT COUNT(*) FROM results r WHERE r.exam_id = e.id) AS marks
         FROM exams e JOIN terms t ON t.id = e.term_id JOIN academic_years y ON y.id = t.academic_year_id
         ORDER BY t.start_date DESC, e.id DESC'
    );
    $termLabel = fn($t) => $t['year_name'] . ' – ' . $t['name'];
    ?>
    <p class="muted">Set these up in order: academic year, terms, classes and subjects, then assign teachers and create exams.</p>

    <div class="cols">
        <section class="panel">
            <h2>Academic years</h2>
            <ul class="plain">
                <?php foreach ($years as $y): ?>
                    <li><strong><?= e($y['name']) ?></strong> <span class="muted"><?= e(nice_date($y['start_date'])) ?> – <?= e(nice_date($y['end_date'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <form method="post" class="form-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_year">
                <label>Name <input name="name" placeholder="2027" required></label>
                <label>Starts <input type="date" name="start_date" required></label>
                <label>Ends <input type="date" name="end_date" required></label>
                <button class="btn" type="submit">Add year</button>
            </form>
        </section>

        <section class="panel">
            <h2>Terms</h2>
            <ul class="plain">
                <?php foreach ($terms as $t): ?>
                    <li><strong><?= e($termLabel($t)) ?></strong> <span class="muted"><?= e(nice_date($t['start_date'])) ?> – <?= e(nice_date($t['end_date'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($years): ?>
            <form method="post" class="form-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_term">
                <label>Year <select name="academic_year_id"><?= select_options($years, $year['id'] ?? '', 'id', fn($y) => $y['name']) ?></select></label>
                <label>Name <input name="name" placeholder="Term 1" required></label>
                <label>Starts <input type="date" name="start_date" required></label>
                <label>Ends <input type="date" name="end_date" required></label>
                <button class="btn" type="submit">Add term</button>
            </form>
            <?php endif; ?>
        </section>
    </div>

    <div class="cols">
        <section class="panel">
            <h2>Classes</h2>
            <table>
                <thead><tr><th>Class</th><th>Class teacher</th></tr></thead>
                <tbody>
                <?php foreach ($classes as $c): ?>
                    <tr>
                        <td><?= e(class_label($c)) ?></td>
                        <td>
                            <form method="post" class="form-row">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_class_teacher">
                                <input type="hidden" name="class_id" value="<?= (int) $c['id'] ?>">
                                <select name="class_teacher_id" aria-label="Class teacher for <?= e(class_label($c)) ?>"><?= select_options($teachers, $c['class_teacher_id'], 'id', $personName, 'None') ?></select>
                                <button class="btn small" type="submit">Save</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <form method="post" class="form-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_class">
                <label>Class <input name="name" placeholder="Grade 7" required></label>
                <label>Stream <input name="stream" placeholder="Optional"></label>
                <label>Class teacher <select name="class_teacher_id"><?= select_options($teachers, '', 'id', $personName, 'None') ?></select></label>
                <button class="btn" type="submit">Add class</button>
            </form>
        </section>

        <section class="panel">
            <h2>Subjects</h2>
            <ul class="plain">
                <?php foreach ($subjects as $s): ?>
                    <li><strong><?= e($s['code']) ?></strong> <?= e($s['name']) ?></li>
                <?php endforeach; ?>
            </ul>
            <form method="post" class="form-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_subject">
                <label>Code <input name="code" placeholder="MATH" maxlength="10" required></label>
                <label>Name <input name="name" placeholder="Mathematics" required></label>
                <button class="btn" type="submit">Add subject</button>
            </form>
        </section>
    </div>

    <section class="panel">
        <h2>Who teaches what</h2>
        <?php if ($years): ?>
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="academics">
            <label>Year <select name="year" onchange="this.form.submit()"><?= select_options($years, $assignYear, 'id', fn($y) => $y['name']) ?></select></label>
        </form>
        <?php endif; ?>
        <table>
            <thead><tr><th>Class</th><th>Subject</th><th>Teacher</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($assignments as $a): ?>
                <tr>
                    <td><?= e(class_label($a)) ?></td><td><?= e($a['subject']) ?></td><td><?= e($personName($a)) ?></td>
                    <td>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_assignment">
                            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                            <button class="link-btn danger" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$assignments): ?><tr><td colspan="4" class="muted">No assignments for this year.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php if ($years && $classes && $subjects && $teachers): ?>
        <form method="post" class="form-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_assignment">
            <input type="hidden" name="academic_year_id" value="<?= (int) $assignYear ?>">
            <label>Class <select name="class_id"><?= select_options($classes, '', 'id', 'class_label') ?></select></label>
            <label>Subject <select name="subject_id"><?= select_options($subjects, '', 'id', fn($s) => $s['name']) ?></select></label>
            <label>Teacher <select name="teacher_id"><?= select_options($teachers, '', 'id', $personName) ?></select></label>
            <button class="btn" type="submit">Assign</button>
        </form>
        <?php else: ?>
            <p class="muted">Add a year, a class, a subject and at least one teacher account to assign teachers.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Exams and results</h2>
        <p class="muted">Teachers enter marks while an exam is unpublished. Publishing shows the results to parents and locks them.</p>
        <table>
            <thead><tr><th>Exam</th><th>Term</th><th>Marks entered</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($exams as $x): ?>
                <tr>
                    <td><?= e($x['name']) ?></td>
                    <td><?= e($x['year_name'] . ' – ' . $x['term_name']) ?></td>
                    <td><?= (int) $x['marks'] ?></td>
                    <td><?= status_badge($x['is_published'] ? 'published' : 'draft') ?></td>
                    <td>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="set_published">
                            <input type="hidden" name="exam_id" value="<?= (int) $x['id'] ?>">
                            <input type="hidden" name="published" value="<?= $x['is_published'] ? 0 : 1 ?>">
                            <button class="btn small<?= $x['is_published'] ? ' secondary' : '' ?>" type="submit"><?= $x['is_published'] ? 'Unpublish' : 'Publish' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$exams): ?><tr><td colspan="5" class="muted">No exams yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php if ($terms): ?>
        <form method="post" class="form-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_exam">
            <label>Term <select name="term_id"><?= select_options($terms, current_term()['id'] ?? '', 'id', $termLabel) ?></select></label>
            <label>Exam name <input name="name" placeholder="End of term" required></label>
            <button class="btn" type="submit">Add exam</button>
        </form>
        <?php endif; ?>
    </section>

<?php elseif ($tab === 'students'):
    $search = get_param('q');
    $students = student_list($year['id'] ?? null, $search);
    ?>
    <section class="panel">
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="students">
            <label>Search <input type="search" name="q" value="<?= e($search) ?>" placeholder="Name or admission number"></label>
            <button class="btn" type="submit">Search</button>
        </form>
        <div class="table-scroll">
        <table>
            <thead><tr><th>Adm. no</th><th>Name</th><th>Class<?= $year ? ' (' . e($year['name']) . ')' : '' ?></th><th>Status</th><th class="num">Fee balance</th></tr></thead>
            <tbody>
            <?php foreach ($students as $s): ?>
                <tr>
                    <td><?= e($s['admission_no']) ?></td>
                    <td><?= e(student_name($s)) ?></td>
                    <td><?= e(class_label($s) ?: '—') ?></td>
                    <td><?= status_badge($s['status']) ?></td>
                    <td class="num"><?= e(money($s['balance'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$students): ?><tr><td colspan="5" class="muted">No students found.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </section>
<?php endif;

page_end();
