<?php
require __DIR__ . '/config.php';

if (current_user()) {
    header('Location: index.php');
    exit;
}

$pageTitle = 'Create account';
$errors = [];
$old = ['full_name' => '', 'email' => '', 'phone' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $old['full_name'] = trim((string)($_POST['full_name'] ?? ''));
        $old['email']     = strtolower(trim((string)($_POST['email'] ?? '')));
        $old['phone']     = trim((string)($_POST['phone'] ?? ''));
        $password         = (string)($_POST['password'] ?? '');
        $confirm          = (string)($_POST['confirm_password'] ?? '');

        // Limits match the columns in user_account.
        if ($old['full_name'] === '' || text_length($old['full_name']) > 150) {
            $errors[] = 'Enter your full name (up to 150 characters).';
        }
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || strlen($old['email']) > 150) {
            $errors[] = 'Enter a valid email address.';
        }
        if ($old['phone'] !== '' && !preg_match('/^[0-9+()\s-]{6,30}$/', $old['phone'])) {
            $errors[] = 'Phone number can contain digits, spaces, +, - and brackets (6 to 30 characters).';
        }
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters.';
        } elseif (strlen($password) > 72) {
            $errors[] = 'Password must be 72 characters or fewer.';
        }
        if ($password !== $confirm) {
            $errors[] = 'The two passwords do not match.';
        }

        if (!$errors) {
            try {
                // hotel_id stays NULL for customers; created_at uses its default.
                $stmt = db()->prepare(
                    "INSERT INTO user_account (full_name, email, password_hash, role, phone)
                     VALUES (?, ?, ?, 'CUSTOMER', ?)"
                );
                $stmt->execute([
                    $old['full_name'],
                    $old['email'],
                    password_hash($password, PASSWORD_DEFAULT),
                    $old['phone'] !== '' ? $old['phone'] : null,
                ]);
                set_flash('success', 'Your account is ready. Log in to continue.');
                header('Location: login.php');
                exit;
            } catch (PDOException $ex) {
                // SQLSTATE 23000 = duplicate value in the UNIQUE email column.
                if ($ex->getCode() === '23000') {
                    $errors[] = 'An account with this email already exists. Try logging in instead.';
                } else {
                    $errors[] = 'We could not create your account right now. Please try again later.';
                }
            }
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<section class="auth">
    <h1>Create an account</h1>
    <p class="muted">Save your details and see your bookings in one place.</p>

    <?php if ($errors): ?>
        <div class="message error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="register.php" novalidate>
        <?= csrf_field() ?>

        <label for="full_name">Full name</label>
        <input type="text" id="full_name" name="full_name" maxlength="150" required
               autocomplete="name" value="<?= e($old['full_name']) ?>">

        <label for="email">Email</label>
        <input type="email" id="email" name="email" maxlength="150" required
               autocomplete="email" value="<?= e($old['email']) ?>">

        <label for="phone">Phone <span class="optional">(optional)</span></label>
        <input type="tel" id="phone" name="phone" maxlength="30"
               autocomplete="tel" value="<?= e($old['phone']) ?>">

        <label for="password">Password</label>
        <input type="password" id="password" name="password" minlength="8" required
               autocomplete="new-password" aria-describedby="password-help">
        <p id="password-help" class="help">At least 8 characters.</p>

        <label for="confirm_password">Confirm password</label>
        <input type="password" id="confirm_password" name="confirm_password" minlength="8" required
               autocomplete="new-password">

        <button type="submit" class="button">Create account</button>
    </form>

    <p class="switch">Already have an account? <a href="login.php">Log in</a></p>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
