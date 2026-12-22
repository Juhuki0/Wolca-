<?php
// Parents: see their own children's class, attendance, published results and fees.
// Every query is limited to students linked to this parent in parent_student.
require __DIR__ . '/includes/bootstrap.php';

$user = require_role('parent');
$year = current_year();
$children = db_all(
    'SELECT s.id, s.admission_no, s.first_name, s.middle_name, s.last_name, s.gender, s.date_of_birth, s.status, ps.relationship
     FROM parent_student ps JOIN students s ON s.id = ps.student_id
     WHERE ps.parent_id = ? ORDER BY s.date_of_birth',
    [$user['id']]
);
$byId = array_column($children, null, 'id');
$child = $byId[(int) get_param('student')] ?? ($children[0] ?? null);

$tabs = ['overview' => 'Overview', 'attendance' => 'Attendance', 'results' => 'Results', 'fees' => 'Fees'];
$tab = isset($tabs[get_param('tab')]) ? get_param('tab') : 'overview';

page_start('Parent', $user);

if (!$child): ?>
    <section class="panel">
        <p>No students are linked to your account yet. Please contact the school's admissions office.</p>
    </section>
<?php page_end(); exit; endif;

$sid = (int) $child['id'];
$class = $year ? db_one(
    'SELECT c.name AS class_name, c.stream, u.first_name, u.last_name, u.email, u.phone
     FROM enrollments en JOIN classes c ON c.id = en.class_id LEFT JOIN users u ON u.id = c.class_teacher_id
     WHERE en.student_id = ? AND en.academic_year_id = ?',
    [$sid, $year['id']]
) : null;
$term = current_term();
$link = fn(string $t) => '?student=' . $sid . '&amp;tab=' . $t;
?>

<?php if (count($children) > 1): ?>
    <nav class="child-switch" aria-label="Your children">
        <?php foreach ($children as $c): ?>
            <a href="?student=<?= (int) $c['id'] ?>&amp;tab=<?= e($tab) ?>"<?= (int) $c['id'] === $sid ? ' aria-current="page"' : '' ?>><?= e($c['first_name']) ?></a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<h2><?= e(student_name($child)) ?> <small class="muted"><?= e($child['admission_no']) ?></small></h2>
<nav class="tabs" aria-label="Sections">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= $link($key) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'overview'):
    $att = $term ? db_one(
        "SELECT COUNT(*) AS days, SUM(status = 'present') AS present, SUM(status = 'late') AS late,
                SUM(status = 'absent') AS absent, SUM(status = 'excused') AS excused
         FROM attendance WHERE student_id = ? AND attendance_date BETWEEN ? AND ?",
        [$sid, $term['start_date'], $term['end_date']]
    ) : null;
    $balance = student_balance($sid);
    $latestExam = db_one(
        'SELECT e.id, e.name, t.name AS term_name, AVG(r.marks) AS average
         FROM results r JOIN exams e ON e.id = r.exam_id JOIN terms t ON t.id = e.term_id
         WHERE r.student_id = ? AND e.is_published = 1
         GROUP BY e.id ORDER BY t.start_date DESC, e.id DESC LIMIT 1',
        [$sid]
    );
    ?>
    <div class="stats">
        <div class="stat"><span>Class<?= $year ? ' (' . e($year['name']) . ')' : '' ?></span><strong><?= e(class_label($class) ?: '—') ?></strong></div>
        <div class="stat"><span>Attendance this term</span><strong><?= $att && $att['days'] ? e(round(($att['present'] + $att['late']) / $att['days'] * 100)) . '%' : '—' ?></strong></div>
        <div class="stat"><span>Latest average</span><strong><?= $latestExam ? e(number_format((float) $latestExam['average'], 1)) . '%' : '—' ?></strong></div>
        <div class="stat"><span>Fee balance</span><strong class="<?= $balance > 0 ? 'owing' : '' ?>"><?= e(money($balance)) ?></strong></div>
    </div>
    <div class="cols">
        <section class="panel">
            <h3>Student details</h3>
            <dl class="details">
                <dt>Admission number</dt><dd><?= e($child['admission_no']) ?></dd>
                <dt>Date of birth</dt><dd><?= e(nice_date($child['date_of_birth'])) ?></dd>
                <dt>Gender</dt><dd><?= e(ucfirst($child['gender'])) ?></dd>
                <dt>Status</dt><dd><?= status_badge($child['status']) ?></dd>
                <dt>Your relationship</dt><dd><?= e(ucfirst($child['relationship'])) ?></dd>
            </dl>
        </section>
        <section class="panel">
            <h3>Class teacher</h3>
            <?php if ($class && $class['first_name']): ?>
                <dl class="details">
                    <dt>Name</dt><dd><?= e($class['first_name'] . ' ' . $class['last_name']) ?></dd>
                    <dt>Email</dt><dd><a href="mailto:<?= e($class['email']) ?>"><?= e($class['email']) ?></a></dd>
                    <?php if ($class['phone']): ?><dt>Phone</dt><dd><?= e($class['phone']) ?></dd><?php endif; ?>
                </dl>
            <?php else: ?>
                <p class="muted">No class teacher has been assigned yet.</p>
            <?php endif; ?>
        </section>
    </div>

<?php elseif ($tab === 'attendance'):
    $records = db_all(
        'SELECT attendance_date, status, remarks FROM attendance WHERE student_id = ? ORDER BY attendance_date DESC LIMIT 60',
        [$sid]
    );
    $counts = array_count_values(array_column($records, 'status'));
    ?>
    <section class="panel">
        <p class="muted">The last <?= count($records) ?> school days marked.</p>
        <ul class="plain inline">
            <?php foreach (['present', 'late', 'absent', 'excused'] as $s): ?>
                <li><?= status_badge($s) ?> <?= (int) ($counts[$s] ?? 0) ?></li>
            <?php endforeach; ?>
        </ul>
        <table>
            <thead><tr><th>Date</th><th>Status</th><th>Remarks</th></tr></thead>
            <tbody>
            <?php foreach ($records as $r): ?>
                <tr><td><?= e(date('D j M Y', strtotime($r['attendance_date']))) ?></td><td><?= status_badge($r['status']) ?></td><td><?= e($r['remarks'] ?? '') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$records): ?><tr><td colspan="3" class="muted">No attendance recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

<?php elseif ($tab === 'results'):
    $rows = db_all(
        'SELECT e.id AS exam_id, e.name AS exam, t.name AS term_name, y.name AS year_name, s.name AS subject, r.marks, r.remarks
         FROM results r
         JOIN exams e ON e.id = r.exam_id JOIN terms t ON t.id = e.term_id JOIN academic_years y ON y.id = t.academic_year_id
         JOIN subjects s ON s.id = r.subject_id
         WHERE r.student_id = ? AND e.is_published = 1
         ORDER BY t.start_date DESC, e.id DESC, s.name',
        [$sid]
    );
    $exams = [];
    foreach ($rows as $r) {
        $exams[$r['exam_id']]['title'] = $r['year_name'] . ' ' . $r['term_name'] . ' – ' . $r['exam'];
        $exams[$r['exam_id']]['rows'][] = $r;
    }
    ?>
    <?php if (!$exams): ?>
        <section class="panel"><p class="muted">No results have been published yet.</p></section>
    <?php endif; ?>
    <?php foreach ($exams as $x): $avg = array_sum(array_column($x['rows'], 'marks')) / count($x['rows']); ?>
        <section class="panel">
            <h3><?= e($x['title']) ?></h3>
            <table>
                <thead><tr><th>Subject</th><th class="num">Marks</th><th>Teacher's remarks</th></tr></thead>
                <tbody>
                <?php foreach ($x['rows'] as $r): ?>
                    <tr><td><?= e($r['subject']) ?></td><td class="num"><?= e((string) (float) $r['marks']) ?>%</td><td><?= e($r['remarks'] ?? '') ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th>Average</th><th class="num"><?= e(number_format($avg, 1)) ?>%</th><th></th></tr></tfoot>
            </table>
        </section>
    <?php endforeach; ?>

<?php elseif ($tab === 'fees'):
    $charges = db_all(
        'SELECT fc.description, fc.amount, t.name AS term_name, y.name AS year_name
         FROM fee_charges fc JOIN terms t ON t.id = fc.term_id JOIN academic_years y ON y.id = t.academic_year_id
         WHERE fc.student_id = ? ORDER BY t.start_date DESC, fc.id',
        [$sid]
    );
    $payments = db_all('SELECT amount, method, reference, paid_on FROM fee_payments WHERE student_id = ? ORDER BY paid_on DESC, id DESC', [$sid]);
    $charged = array_sum(array_column($charges, 'amount'));
    $paid = array_sum(array_column($payments, 'amount'));
    $methods = ['mpesa' => 'M-Pesa', 'bank' => 'Bank', 'cash' => 'Cash', 'cheque' => 'Cheque'];
    ?>
    <div class="stats">
        <div class="stat"><span>Total charged</span><strong><?= e(money($charged)) ?></strong></div>
        <div class="stat"><span>Total paid</span><strong><?= e(money($paid)) ?></strong></div>
        <div class="stat"><span>Balance</span><strong class="<?= $charged - $paid > 0 ? 'owing' : '' ?>"><?= e(money($charged - $paid)) ?></strong></div>
    </div>
    <div class="cols">
        <section class="panel">
            <h3>Charges</h3>
            <table>
                <thead><tr><th>Term</th><th>Item</th><th class="num">Amount</th></tr></thead>
                <tbody>
                <?php foreach ($charges as $c): ?>
                    <tr><td><?= e($c['year_name'] . ' – ' . $c['term_name']) ?></td><td><?= e($c['description']) ?></td><td class="num"><?= e(money($c['amount'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$charges): ?><tr><td colspan="3" class="muted">No charges.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </section>
        <section class="panel">
            <h3>Payments</h3>
            <table>
                <thead><tr><th>Date</th><th>Method</th><th>Reference</th><th class="num">Amount</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $p): ?>
                    <tr><td><?= e(nice_date($p['paid_on'])) ?></td><td><?= e($methods[$p['method']]) ?></td><td><?= e($p['reference'] ?? '—') ?></td><td class="num"><?= e(money($p['amount'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$payments): ?><tr><td colspan="4" class="muted">No payments recorded.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </section>
    </div>
<?php endif;

page_end();
