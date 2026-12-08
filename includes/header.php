<?php
/* Expects $pageTitle to be set by the page that includes this file. */
$navUser = current_user();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'Hotel booking') ?> | Hotel booking</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="site-header">
    <div class="container bar<?= !empty($wideLayout) ? ' wide' : '' ?>">
        <a class="brand" href="index.php">Hotel booking</a>
        <nav class="nav" aria-label="Main">
            <?php if ($navUser): ?>
                <?php if ($navUser['role'] === 'CUSTOMER'): ?>
                    <a href="my_bookings.php">My bookings</a>
                <?php endif; ?>
                <?php if (in_array($navUser['role'], ['RECEPTIONIST', 'ADMIN'], true)): ?>
                    <a href="staff.php">Front desk</a>
                <?php endif; ?>
                <?php if (in_array($navUser['role'], ['MANAGER', 'ADMIN'], true)): ?>
                    <a href="reports.php">Reports</a>
                <?php endif; ?>
                <?php if ($navUser['role'] === 'ADMIN'): ?>
                    <a href="admin.php">Admin</a>
                <?php endif; ?>
                <span class="nav-user"><?= e($navUser['name']) ?></span>
                <form method="post" action="logout.php" class="nav-form">
                    <?= csrf_field() ?>
                    <button type="submit" class="text-button">Log out</button>
                </form>
            <?php else: ?>
                <a href="login.php">Log in</a>
                <a href="register.php">Create account</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main class="container<?= !empty($wideLayout) ? ' wide' : '' ?>">
<?php foreach (take_flash() as $flash): ?>
    <div class="message <?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= e($flash['message']) ?>
    </div>
<?php endforeach; ?>
