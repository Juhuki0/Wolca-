<?php
// For people with more than one portal page (e.g. a teacher who is also a parent).
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$pages = user_pages($user);
if (count($pages) === 1) {
    redirect(array_key_first($pages));
}

page_start('Choose a portal page', $user);
?>
<section class="panel">
    <?php if (!$pages): ?>
        <p>Your account has no portal role yet. Please ask the school office to set one up.</p>
    <?php else: ?>
        <p>Your account has more than one role. Where would you like to go?</p>
        <div class="choice-grid">
            <?php foreach ($pages as $file => $label): ?>
                <a class="choice" href="<?= e($file) ?>"><?= e($label) ?> <span aria-hidden="true">&rarr;</span></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php page_end();
