<?php
// Shared page frame for the portal: top bar, page switcher, tabs and messages.

/**
 * @param array  $tabs   [key => label] shown as tabs under the heading.
 * @param string $active The key of the current tab.
 * @param string $base   Page file the tab links point at.
 */
function page_start(string $title, ?array $user, array $tabs = [], string $active = '', string $base = ''): void
{
    $self = basename($_SERVER['SCRIPT_NAME']);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | Wolca Portal</title>
    <link rel="stylesheet" href="portal.css">
</head>
<body>
    <header class="topbar">
        <a class="brand" href="<?= $user ? e(home_url($user)) : '../Index.html' ?>">Wolca <span>Portal</span></a>
        <?php if ($user): ?>
            <?php $pages = user_pages($user); ?>
            <?php if (count($pages) > 1): ?>
                <nav class="page-switch" aria-label="Your portal pages">
                    <?php foreach ($pages as $file => $label): ?>
                        <a href="<?= e($file) ?>"<?= $file === $self ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <div class="who">
                <span><?= e($user['first_name'] . ' ' . $user['last_name']) ?></span>
                <form method="post" action="logout.php">
                    <?= csrf_field() ?>
                    <button type="submit" class="link-btn">Log out</button>
                </form>
            </div>
        <?php endif; ?>
    </header>

    <main class="wrap">
        <h1><?= e($title) ?></h1>
        <?php if ($tabs): ?>
            <nav class="tabs" aria-label="Sections">
                <?php foreach ($tabs as $key => $label): ?>
                    <a href="<?= e($base) ?>?tab=<?= e($key) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php foreach (take_flashes() as [$type, $message]): ?>
            <p class="flash flash-<?= e($type) ?>" role="status"><?= e($message) ?></p>
        <?php endforeach; ?>
    <?php
}

function page_end(): void
{
    ?>
    </main>
</body>
</html>
    <?php
}

// Small form helpers ---------------------------------------------------------

function select_options(array $items, $selected, string $valueKey, callable $label, string $placeholder = ''): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($items as $item) {
        $value = (string) $item[$valueKey];
        $html .= '<option value="' . e($value) . '"' . ($value === (string) $selected ? ' selected' : '') . '>'
            . e($label($item)) . '</option>';
    }
    return $html;
}

function status_badge(string $status): string
{
    return '<span class="badge badge-' . e($status) . '">' . e(ucfirst($status)) . '</span>';
}
