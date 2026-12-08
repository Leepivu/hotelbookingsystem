<?php
require __DIR__ . '/config.php';

if (current_user()) {
    header('Location: index.php');
    exit;
}

$pageTitle = 'Log in';
$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $email    = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');

        if ($email === '' || $password === '') {
            $errors[] = 'Enter your email and password.';
        } else {
            try {
                $stmt = db()->prepare(
                    'SELECT user_id, full_name, password_hash, role, hotel_id
                     FROM user_account
                     WHERE email = ?'
                );
                $stmt->execute([$email]);
                $user = $stmt->fetch();

                if ($user && password_verify($password, $user['password_hash'])) {
                    // New session id after login prevents session fixation.
                    $next = safe_next($_SESSION['next'] ?? null);
                    session_regenerate_id(true);
                    unset($_SESSION['next']);
                    $_SESSION['user_id']   = (int)$user['user_id'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['role']      = $user['role'];
                    $_SESSION['hotel_id']  = $user['hotel_id'] === null ? null : (int)$user['hotel_id'];
                    header('Location: ' . $next);
                    exit;
                }
                // Same message for "no such email" and "wrong password".
                $errors[] = 'Email or password is incorrect.';
            } catch (PDOException $ex) {
                $errors[] = 'We could not log you in right now. Please try again later.';
            }
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<section class="auth">
    <h1>Log in</h1>

    <?php if ($errors): ?>
        <div class="message error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="login.php" novalidate>
        <?= csrf_field() ?>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" maxlength="150" required
               autocomplete="email" value="<?= e($email) ?>">

        <label for="password">Password</label>
        <input type="password" id="password" name="password" required
               autocomplete="current-password">

        <button type="submit" class="button">Log in</button>
    </form>

    <p class="switch">New here? <a href="register.php">Create an account</a></p>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
