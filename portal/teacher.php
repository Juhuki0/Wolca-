<?php
// Teachers: mark the daily register and enter exam marks for the classes they teach.
require __DIR__ . '/includes/bootstrap.php';

$user = require_role('teacher');
$tabs = ['attendance' => 'Attendance', 'results' => 'Results', 'classes' => 'My classes'];
$tab = isset($tabs[get_param('tab')]) ? get_param('tab') : 'attendance';
$today = date('Y-m-d');

const MARKS = ['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'excused' => 'Excused'];

/** Year that contains a date, so the register uses that year's class list. */
function year_for_date(string $date): ?array
{
    return db_one('SELECT * FROM academic_years WHERE ? BETWEEN start_date AND end_date LIMIT 1', [$date]);
}

/** Classes a teacher may mark: their own class, plus any class they teach that year. */
function register_classes(int $teacherId, ?int $yearId): array
{
    return db_all(
        'SELECT DISTINCT c.id, c.name AS class_name, c.stream FROM classes c
         LEFT JOIN teaching_assignments ta ON ta.class_id = c.id AND ta.academic_year_id = ? AND ta.teacher_id = ?
         WHERE c.class_teacher_id = ? OR ta.id IS NOT NULL
         ORDER BY c.name, c.stream',
        [$yearId, $teacherId, $teacherId]
    );
}

function class_roster(int $classId, int $yearId): array
{
    return db_all(
        "SELECT s.id, s.admission_no, s.first_name, s.middle_name, s.last_name
         FROM enrollments en JOIN students s ON s.id = en.student_id
         WHERE en.class_id = ? AND en.academic_year_id = ? AND s.status = 'active'
         ORDER BY s.last_name, s.first_name",
        [$classId, $yearId]
    );
}

/** A teaching assignment belonging to this teacher, with its exam year checked. */
function my_assignment(int $assignmentId, int $teacherId): ?array
{
    return db_one(
        'SELECT ta.*, c.name AS class_name, c.stream, s.name AS subject
         FROM teaching_assignments ta JOIN classes c ON c.id = ta.class_id JOIN subjects s ON s.id = ta.subject_id
         WHERE ta.id = ? AND ta.teacher_id = ?',
        [$assignmentId, $teacherId]
    );
}

function load_exam(int $examId): ?array
{
    return db_one(
        'SELECT e.*, t.name AS term_name, t.academic_year_id, y.name AS year_name
         FROM exams e JOIN terms t ON t.id = e.term_id JOIN academic_years y ON y.id = t.academic_year_id WHERE e.id = ?',
        [$examId]
    );
}

// ---------------------------------------------------------------------------
// Form submissions
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    handle_post(function () use ($action, $user, $today) {
        if ($action === 'save_attendance') {
            $date = post('date');
            $classId = post_int('class_id');
            $yr = valid_date($date) ? year_for_date($date) : null;
            if (!$yr || $date > $today) {
                flash('Choose a school day that is not in the future.', 'error');
                return;
            }
            if (!in_array($classId, array_map('intval', array_column(register_classes($user['id'], (int) $yr['id']), 'id')), true)) {
                flash('You cannot mark the register for that class.', 'error');
                return;
            }
            $statuses = (array) ($_POST['status'] ?? []);
            $remarks = (array) ($_POST['remarks'] ?? []);
            $saved = 0;
            foreach (class_roster($classId, (int) $yr['id']) as $s) {
                $status = $statuses[$s['id']] ?? '';
                if (!isset(MARKS[$status])) {
                    continue;
                }
                $remark = trim((string) ($remarks[$s['id']] ?? ''));
                db_exec(
                    'INSERT INTO attendance (student_id, class_id, attendance_date, status, remarks, marked_by) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE class_id = VALUES(class_id), status = VALUES(status), remarks = VALUES(remarks), marked_by = VALUES(marked_by)',
                    [$s['id'], $classId, $date, $status, $remark === '' ? null : mb_substr($remark, 0, 255), $user['id']]
                );
                $saved++;
            }
            flash("Register saved for $saved student(s).");
            return;
        }

        if ($action === 'save_results') {
            $exam = load_exam(post_int('exam_id'));
            $assignment = my_assignment(post_int('assignment_id'), $user['id']);
            if (!$exam || !$assignment || (int) $assignment['academic_year_id'] !== (int) $exam['academic_year_id']) {
                flash('You cannot enter marks for that class and subject.', 'error');
                return;
            }
            if ($exam['is_published']) {
                flash('These results are published and locked. Ask the principal to unpublish them first.', 'error');
                return;
            }
            $marks = (array) ($_POST['marks'] ?? []);
            $remarks = (array) ($_POST['remarks'] ?? []);
            $saved = 0;
            $skipped = 0;
            foreach (class_roster((int) $assignment['class_id'], (int) $assignment['academic_year_id']) as $s) {
                $raw = trim((string) ($marks[$s['id']] ?? ''));
                if ($raw === '') {
                    // A cleared box removes a mark entered earlier.
                    db_exec('DELETE FROM results WHERE exam_id = ? AND student_id = ? AND subject_id = ?',
                        [$exam['id'], $s['id'], $assignment['subject_id']]);
                    continue;
                }
                if (!is_numeric($raw) || $raw < 0 || $raw > 100) {
                    $skipped++;
                    continue;
                }
                $remark = trim((string) ($remarks[$s['id']] ?? ''));
                db_exec(
                    'INSERT INTO results (exam_id, student_id, subject_id, marks, remarks, recorded_by) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE marks = VALUES(marks), remarks = VALUES(remarks), recorded_by = VALUES(recorded_by)',
                    [$exam['id'], $s['id'], $assignment['subject_id'], round((float) $raw, 2),
                     $remark === '' ? null : mb_substr($remark, 0, 255), $user['id']]
                );
                $saved++;
            }
            flash("Marks saved for $saved student(s).");
            if ($skipped) {
                flash("$skipped mark(s) were not saved because they were not numbers between 0 and 100.", 'error');
            }
            return;
        }
    }, $_SERVER['REQUEST_URI']);
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------

page_start('Teacher', $user, $tabs, $tab, 'teacher.php');

if ($tab === 'attendance'):
    $date = valid_date(get_param('date')) ? get_param('date') : $today;
    $yr = year_for_date($date);
    $classes = register_classes($user['id'], $yr['id'] ?? null);
    $classId = (int) get_param('class') ?: (int) ($classes[0]['id'] ?? 0);
    $allowed = in_array($classId, array_map('intval', array_column($classes, 'id')), true);
    ?>
    <section class="panel">
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="attendance">
            <label>Date <input type="date" name="date" value="<?= e($date) ?>" max="<?= e($today) ?>"></label>
            <label>Class <select name="class"><?= select_options($classes, $classId, 'id', 'class_label') ?></select></label>
            <button class="btn" type="submit">Open register</button>
        </form>

        <?php if (!$yr): ?>
            <p class="muted">That date is not inside any academic year.</p>
        <?php elseif ($date > $today): ?>
            <p class="muted">You cannot mark a register for a future date.</p>
        <?php elseif (!$classes): ?>
            <p class="muted">You are not a class teacher and have no classes assigned for <?= e($yr['name']) ?>. The principal sets this up.</p>
        <?php elseif ($allowed):
            $roster = class_roster($classId, (int) $yr['id']);
            $existing = [];
            foreach (db_all('SELECT student_id, status, remarks FROM attendance WHERE attendance_date = ? AND student_id IN (SELECT student_id FROM enrollments WHERE class_id = ? AND academic_year_id = ?)', [$date, $classId, $yr['id']]) as $a) {
                $existing[$a['student_id']] = $a;
            }
            ?>
            <?php if (!$roster): ?>
                <p class="muted">No active students in this class for <?= e($yr['name']) ?>.</p>
            <?php else: ?>
            <p class="muted"><?= $existing ? 'This register was already marked. Changes overwrite it.' : 'Not marked yet. Everyone starts as present.' ?></p>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_attendance">
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <input type="hidden" name="date" value="<?= e($date) ?>">
                <div class="table-scroll">
                <table class="register">
                    <thead><tr><th>Adm. no</th><th>Student</th><?php foreach (MARKS as $label): ?><th><?= e($label) ?></th><?php endforeach; ?><th>Remarks</th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $s):
                        $current = $existing[$s['id']]['status'] ?? 'present'; ?>
                        <tr>
                            <td><?= e($s['admission_no']) ?></td>
                            <td><?= e(student_name($s)) ?></td>
                            <?php foreach (MARKS as $value => $label): ?>
                                <td class="center"><input type="radio" name="status[<?= (int) $s['id'] ?>]" value="<?= $value ?>" aria-label="<?= e($label . ': ' . student_name($s)) ?>"<?= $current === $value ? ' checked' : '' ?>></td>
                            <?php endforeach; ?>
                            <td><input name="remarks[<?= (int) $s['id'] ?>]" value="<?= e($existing[$s['id']]['remarks'] ?? '') ?>" maxlength="255" aria-label="Remarks for <?= e(student_name($s)) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <button class="btn" type="submit">Save register</button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

<?php elseif ($tab === 'results'):
    $exams = db_all(
        'SELECT e.id, e.name, e.is_published, t.name AS term_name, y.name AS year_name
         FROM exams e JOIN terms t ON t.id = e.term_id JOIN academic_years y ON y.id = t.academic_year_id
         ORDER BY t.start_date DESC, e.id DESC'
    );
    $exam = load_exam((int) get_param('exam') ?: (int) ($exams[0]['id'] ?? 0));
    $assignments = $exam ? db_all(
        'SELECT ta.id, c.name AS class_name, c.stream, s.name AS subject
         FROM teaching_assignments ta JOIN classes c ON c.id = ta.class_id JOIN subjects s ON s.id = ta.subject_id
         WHERE ta.teacher_id = ? AND ta.academic_year_id = ? ORDER BY c.name, c.stream, s.name',
        [$user['id'], $exam['academic_year_id']]
    ) : [];
    $assignmentId = (int) get_param('assignment') ?: (int) ($assignments[0]['id'] ?? 0);
    $assignment = $assignmentId ? my_assignment($assignmentId, $user['id']) : null;
    if ($assignment && $exam && (int) $assignment['academic_year_id'] !== (int) $exam['academic_year_id']) {
        $assignment = null;
    }
    $examLabel = fn($x) => $x['year_name'] . ' ' . $x['term_name'] . ' – ' . $x['name'] . ($x['is_published'] ? ' (published)' : '');
    ?>
    <section class="panel">
        <?php if (!$exams): ?>
            <p class="muted">No exams have been created yet. The principal adds them.</p>
        <?php else: ?>
        <form method="get" class="form-inline">
            <input type="hidden" name="tab" value="results">
            <label>Exam <select name="exam" onchange="this.form.submit()"><?= select_options($exams, $exam['id'] ?? '', 'id', $examLabel) ?></select></label>
            <?php if ($assignments): ?>
                <label>Class and subject <select name="assignment"><?= select_options($assignments, $assignmentId, 'id', fn($a) => class_label($a) . ' – ' . $a['subject']) ?></select></label>
            <?php endif; ?>
            <button class="btn" type="submit">Open</button>
        </form>

        <?php if (!$assignments): ?>
            <p class="muted">You have no subjects assigned for <?= e($exam['year_name'] ?? 'this year') ?>.</p>
        <?php elseif ($assignment):
            $roster = class_roster((int) $assignment['class_id'], (int) $assignment['academic_year_id']);
            $existing = [];
            foreach (db_all('SELECT student_id, marks, remarks FROM results WHERE exam_id = ? AND subject_id = ?', [$exam['id'], $assignment['subject_id']]) as $r) {
                $existing[$r['student_id']] = $r;
            }
            $entered = array_intersect_key($existing, array_flip(array_column($roster, 'id')));
            $locked = (bool) $exam['is_published'];
            ?>
            <h2><?= e(class_label($assignment) . ' – ' . $assignment['subject']) ?></h2>
            <p class="muted">
                <?= count($entered) ?> of <?= count($roster) ?> marks entered<?php if ($entered): ?>, class average <?= e(number_format(array_sum(array_column($entered, 'marks')) / count($entered), 1)) ?>%<?php endif; ?>.
                <?= $locked ? 'These results are published, so they are locked.' : 'Marks are percentages (0–100). Clear a box to remove a mark.' ?>
            </p>
            <?php if ($roster): ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_results">
                <input type="hidden" name="exam_id" value="<?= (int) $exam['id'] ?>">
                <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                <div class="table-scroll">
                <table>
                    <thead><tr><th>Adm. no</th><th>Student</th><th>Marks (%)</th><th>Remarks</th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $s): $r = $existing[$s['id']] ?? null; ?>
                        <tr>
                            <td><?= e($s['admission_no']) ?></td>
                            <td><?= e(student_name($s)) ?></td>
                            <td><input class="marks" type="number" name="marks[<?= (int) $s['id'] ?>]" min="0" max="100" step="0.5" value="<?= e($r ? (string) (float) $r['marks'] : '') ?>" aria-label="Marks for <?= e(student_name($s)) ?>"<?= $locked ? ' disabled' : '' ?>></td>
                            <td><input name="remarks[<?= (int) $s['id'] ?>]" value="<?= e($r['remarks'] ?? '') ?>" maxlength="255" aria-label="Remarks for <?= e(student_name($s)) ?>"<?= $locked ? ' disabled' : '' ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if (!$locked): ?><button class="btn" type="submit">Save marks</button><?php endif; ?>
            </form>
            <?php else: ?>
                <p class="muted">No active students in this class.</p>
            <?php endif; ?>
        <?php endif; ?>
        <?php endif; ?>
    </section>

<?php elseif ($tab === 'classes'):
    $year = current_year();
    $own = db_all(
        'SELECT c.id, c.name AS class_name, c.stream,
                (SELECT COUNT(*) FROM enrollments en JOIN students s ON s.id = en.student_id
                 WHERE en.class_id = c.id AND en.academic_year_id = ? AND s.status = \'active\') AS pupils
         FROM classes c WHERE c.class_teacher_id = ? ORDER BY c.name, c.stream',
        [$year['id'] ?? null, $user['id']]
    );
    $teaching = $year ? db_all(
        'SELECT c.name AS class_name, c.stream, s.name AS subject FROM teaching_assignments ta
         JOIN classes c ON c.id = ta.class_id JOIN subjects s ON s.id = ta.subject_id
         WHERE ta.teacher_id = ? AND ta.academic_year_id = ? ORDER BY c.name, c.stream, s.name',
        [$user['id'], $year['id']]
    ) : [];
    ?>
    <div class="cols">
        <section class="panel">
            <h2>Class teacher of</h2>
            <?php if (!$own): ?><p class="muted">You are not a class teacher.</p><?php endif; ?>
            <ul class="plain">
                <?php foreach ($own as $c): ?>
                    <li><strong><?= e(class_label($c)) ?></strong> <span class="muted"><?= (int) $c['pupils'] ?> pupils</span>
                        · <a href="?tab=attendance&amp;class=<?= (int) $c['id'] ?>">Today's register</a></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <section class="panel">
            <h2>Subjects you teach<?= $year ? ' in ' . e($year['name']) : '' ?></h2>
            <?php if (!$teaching): ?><p class="muted">No subjects assigned.</p><?php endif; ?>
            <ul class="plain">
                <?php foreach ($teaching as $t): ?>
                    <li><strong><?= e($t['subject']) ?></strong> <?= e(class_label($t)) ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>
<?php endif;

page_end();
