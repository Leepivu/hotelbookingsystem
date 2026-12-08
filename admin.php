<?php
require __DIR__ . '/config.php';

$user      = require_role('ADMIN');
$pageTitle  = 'Admin';
$wideLayout = true;   // wider page for tables
$pdo       = db();

const TABS = [
    'users'  => 'Users',
    'rooms'  => 'Rooms',
    'types'  => 'Room types',
    'hotels' => 'Hotels',
];
const ROOM_STATUSES = ['AVAILABLE', 'MAINTENANCE', 'INACTIVE'];

$tab = (string)($_REQUEST['tab'] ?? 'users');
if ($tab !== 'photos' && !array_key_exists($tab, TABS)) {   // "photos" is opened from the Rooms tab
    $tab = 'users';
}

/** Read a trimmed text field. */
function field(string $name): string
{
    return trim((string)($_POST[$name] ?? ''));
}

/** A price that fits DECIMAL(12,2), or null. */
function parse_price(string $value): ?string
{
    if (!is_numeric($value) || (float)$value < 0 || (float)$value > 9999999999) {
        return null;
    }
    return number_format((float)$value, 2, '.', '');
}

/** hotel_id from a form: 0 or empty means "no hotel" (NULL). */
function hotel_or_null(PDO $pdo, string $value): array
{
    $id = (int)$value;
    if ($id === 0) {
        return [true, null];
    }
    $stmt = $pdo->prepare('SELECT 1 FROM hotel WHERE hotel_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetchColumn() === false ? [false, null] : [true, $id];
}

/** Check name, email and phone. Returns a list of problems (empty = fine). */
function check_person(string $name, string $email, string $phone): array
{
    $problems = [];
    if ($name === '' || text_length($name) > 150) {
        $problems[] = 'Enter a full name (up to 150 characters).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $problems[] = 'Enter a valid email address.';
    }
    if ($phone !== '' && !preg_match('/^[0-9+()\s-]{6,30}$/', $phone)) {
        $problems[] = 'Enter a valid phone number or leave it empty.';
    }
    return $problems;
}

/** Check a role and hotel choice. Returns [problems, role, hotelId]. */
function check_role_and_hotel(PDO $pdo, string $role, string $hotelField): array
{
    $problems = [];
    [$hotelOk, $hotelId] = hotel_or_null($pdo, $hotelField);
    if (!in_array($role, ROLES, true)) {
        $problems[] = 'Choose a role.';
    }
    if (!$hotelOk) {
        $problems[] = 'Choose a valid hotel.';
    }
    if ($role === 'RECEPTIONIST' && $hotelId === null) {
        $problems[] = 'A receptionist must be assigned to a hotel.';
    }
    if ($role === 'CUSTOMER') {
        $hotelId = null;   // customers do not belong to a hotel
    }
    return [$problems, $role, $hotelId];
}

// ---------------------------------------------------------------- Actions (POST)
$redirectQuery = '';   // extra address part for actions that return to a room's photo page
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = field('action');

    // If the upload is bigger than post_max_size, PHP drops the whole form.
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        set_flash('error', 'That upload was too large for this server, so nothing was saved. '
            . 'Choose fewer or smaller pictures (or raise post_max_size and upload_max_filesize in php.ini).');
        header('Location: admin.php?tab=' . $tab . ($tab === 'photos' ? '&room_id=' . (int)($_GET['room_id'] ?? 0) : ''));
        exit;
    }

    if (!csrf_valid()) {
        set_flash('error', 'Your session expired. Please try again.');
    } else {
        try {
            switch ($action) {
                case 'create_user':
                    $name     = field('full_name');
                    $email    = strtolower(field('email'));
                    $phone    = field('phone');
                    $password = (string)($_POST['password'] ?? '');
                    $problems = check_person($name, $email, $phone);
                    [$roleProblems, $role, $hotelId] = check_role_and_hotel($pdo, field('role'), field('hotel_id'));
                    $problems = array_merge($problems, $roleProblems);
                    if (strlen($password) < 8 || strlen($password) > 72) {
                        $problems[] = 'The password must be 8 to 72 characters.';
                    }
                    if ($problems) {
                        set_flash('error', implode(' ', $problems));
                        break;
                    }
                    $pdo->prepare(
                        'INSERT INTO user_account (hotel_id, full_name, email, password_hash, role, phone)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([$hotelId, $name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $phone !== '' ? $phone : null]);
                    set_flash('success', "Account created for $email. Give them the password you set.");
                    break;

                case 'update_user':
                    $targetId = (int)($_POST['user_id'] ?? 0);
                    $stmt = $pdo->prepare('SELECT role, hotel_id FROM user_account WHERE user_id = ?');
                    $stmt->execute([$targetId]);
                    $current = $stmt->fetch();
                    if (!$current) {
                        set_flash('error', 'That account was not found.');
                        break;
                    }
                    $name  = field('full_name');
                    $email = strtolower(field('email'));
                    $phone = field('phone');
                    $problems = check_person($name, $email, $phone);

                    if ($targetId === $user['id']) {
                        // Admins can edit their own details but not their own role or hotel.
                        $role    = $current['role'];
                        $hotelId = $current['hotel_id'] === null ? null : (int)$current['hotel_id'];
                    } else {
                        [$roleProblems, $role, $hotelId] = check_role_and_hotel($pdo, field('role'), field('hotel_id'));
                        $problems = array_merge($problems, $roleProblems);
                    }
                    if ($problems) {
                        set_flash('error', implode(' ', $problems));
                        break;
                    }
                    $pdo->prepare(
                        'UPDATE user_account SET full_name = ?, email = ?, phone = ?, role = ?, hotel_id = ? WHERE user_id = ?'
                    )->execute([$name, $email, $phone !== '' ? $phone : null, $role, $hotelId, $targetId]);
                    if ($targetId === $user['id']) {
                        $_SESSION['full_name'] = $name;
                    }
                    set_flash('success', 'Account updated.');
                    break;

                case 'add_hotel':
                case 'update_hotel':
                    $name    = field('name');
                    $address = field('address');
                    if ($name === '' || text_length($name) > 150 || $address === '' || text_length($address) > 255) {
                        set_flash('error', 'Enter a hotel name (up to 150 characters) and an address (up to 255).');
                        break;
                    }
                    if ($action === 'add_hotel') {
                        $pdo->prepare('INSERT INTO hotel (name, address) VALUES (?, ?)')->execute([$name, $address]);
                        set_flash('success', 'Hotel added.');
                    } else {
                        $pdo->prepare('UPDATE hotel SET name = ?, address = ? WHERE hotel_id = ?')
                            ->execute([$name, $address, (int)($_POST['hotel_id'] ?? 0)]);
                        set_flash('success', 'Hotel updated.');
                    }
                    break;

                case 'add_type':
                case 'update_type':
                    $name  = field('name');
                    $desc  = field('description');
                    $price = parse_price(field('base_price'));
                    if ($name === '' || text_length($name) > 100 || $price === null || text_length($desc) > 1000) {
                        set_flash('error', 'Enter a name (up to 100 characters) and a price of 0 or more.');
                        break;
                    }
                    if ($action === 'add_type') {
                        $pdo->prepare('INSERT INTO room_type (name, description, base_price) VALUES (?, ?, ?)')
                            ->execute([$name, $desc !== '' ? $desc : null, $price]);
                        set_flash('success', 'Room type added.');
                    } else {
                        $pdo->prepare('UPDATE room_type SET name = ?, description = ?, base_price = ? WHERE room_type_id = ?')
                            ->execute([$name, $desc !== '' ? $desc : null, $price, (int)($_POST['room_type_id'] ?? 0)]);
                        set_flash('success', 'Room type updated. The new price applies to future bookings only.');
                    }
                    break;

                case 'add_room':
                case 'update_room':
                    $status = field('status');
                    $desc   = field('description');
                    $typeId = (int)($_POST['room_type_id'] ?? 0);
                    $problems = [];
                    if (!in_array($status, ROOM_STATUSES, true)) {
                        $problems[] = 'Choose a status.';
                    }
                    if (text_length($desc) > 1000) {
                        $problems[] = 'The description can be up to 1000 characters.';
                    }
                    $chk = $pdo->prepare('SELECT 1 FROM room_type WHERE room_type_id = ?');
                    $chk->execute([$typeId]);
                    if ($chk->fetchColumn() === false) {
                        $problems[] = 'Choose a room type.';
                    }
                    if ($action === 'add_room') {
                        $hotelId = (int)($_POST['hotel_id'] ?? 0);
                        $number  = field('room_number');
                        $chk = $pdo->prepare('SELECT 1 FROM hotel WHERE hotel_id = ?');
                        $chk->execute([$hotelId]);
                        if ($chk->fetchColumn() === false) {
                            $problems[] = 'Choose a hotel.';
                        }
                        if ($number === '' || strlen($number) > 20) {
                            $problems[] = 'Enter a room number (up to 20 characters).';
                        }
                        if ($problems) {
                            set_flash('error', implode(' ', $problems));
                            break;
                        }
                        $pdo->prepare(
                            'INSERT INTO room (hotel_id, room_type_id, room_number, status, description) VALUES (?, ?, ?, ?, ?)'
                        )->execute([$hotelId, $typeId, $number, $status, $desc !== '' ? $desc : null]);
                        set_flash('success', "Room $number added.");
                    } else {
                        if ($problems) {
                            set_flash('error', implode(' ', $problems));
                            break;
                        }
                        $pdo->prepare('UPDATE room SET room_type_id = ?, status = ?, description = ? WHERE room_id = ?')
                            ->execute([$typeId, $status, $desc !== '' ? $desc : null, (int)($_POST['room_id'] ?? 0)]);
                        set_flash('success', 'Room updated. Existing bookings are not affected.');
                    }
                    break;

                case 'upload_images':
                case 'update_image':
                case 'make_cover':
                case 'delete_image':
                    $photoRoomId  = (int)($_POST['room_id'] ?? 0);
                    $redirectQuery = '&room_id=' . $photoRoomId;
                    if (!has_room_images($pdo)) {
                        set_flash('error', 'Pictures are not set up yet. Run database/upgrade_room_images.sql first.');
                        break;
                    }
                    $chk = $pdo->prepare('SELECT 1 FROM room WHERE room_id = ?');
                    $chk->execute([$photoRoomId]);
                    if ($chk->fetchColumn() === false) {
                        set_flash('error', 'That room was not found.');
                        break;
                    }

                    if ($action === 'upload_images') {
                        $alt   = field('alt_text');
                        $files = $_FILES['images'] ?? null;
                        $list  = [];
                        if ($files && is_array($files['name'])) {
                            foreach ($files['name'] as $i => $fileName) {
                                $list[] = ['name' => $fileName, 'tmp_name' => $files['tmp_name'][$i],
                                           'error' => $files['error'][$i], 'size' => $files['size'][$i]];
                            }
                        }
                        $list = array_values(array_filter($list, fn($f) => (int)$f['error'] !== UPLOAD_ERR_NO_FILE));
                        if (!$list) {
                            set_flash('error', 'Choose at least one picture.');
                            break;
                        }
                        if (text_length($alt) > 255) {
                            set_flash('error', 'The description can be up to 255 characters.');
                            break;
                        }
                        $stmt = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM room_image WHERE room_id = ?');
                        $stmt->execute([$photoRoomId]);
                        [$existing, $lastOrder] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
                        if ($existing + count($list) > MAX_ROOM_IMAGES) {
                            set_flash('error', 'A room can have up to ' . MAX_ROOM_IMAGES . ' pictures and this one has '
                                . $existing . '. Delete some first or upload fewer.');
                            break;
                        }

                        $insert = $pdo->prepare(
                            'INSERT INTO room_image (room_id, file_path, thumb_path, alt_text, sort_order) VALUES (?, ?, ?, ?, ?)'
                        );
                        $saved = 0;
                        $problems = [];
                        foreach ($list as $file) {
                            [$paths, $error] = save_room_image($file, $photoRoomId);
                            if ($error !== null) {
                                $problems[] = $error;
                                continue;
                            }
                            try {
                                $insert->execute([$photoRoomId, $paths['file'], $paths['thumb'], $alt !== '' ? $alt : null, ++$lastOrder]);
                                $saved++;
                            } catch (PDOException $ex) {
                                delete_image_files($paths['file'], $paths['thumb']);
                                $problems[] = $file['name'] . ' could not be saved to the database.';
                            }
                        }
                        if ($saved > 0) {
                            set_flash('success', plural($saved, 'picture', 'pictures') . ' added.');
                        }
                        if ($problems) {
                            set_flash('error', implode(' ', $problems));
                        }
                        break;
                    }

                    // The other three actions work on one existing picture of this room.
                    $imageId = (int)($_POST['image_id'] ?? 0);
                    $stmt = $pdo->prepare('SELECT file_path, thumb_path FROM room_image WHERE image_id = ? AND room_id = ?');
                    $stmt->execute([$imageId, $photoRoomId]);
                    $image = $stmt->fetch();
                    if (!$image) {
                        set_flash('error', 'That picture was not found.');
                        break;
                    }

                    if ($action === 'update_image') {
                        $alt   = field('alt_text');
                        $order = (string)($_POST['sort_order'] ?? '');
                        if (text_length($alt) > 255 || !preg_match('/^-?\d{1,6}$/', $order)) {
                            set_flash('error', 'Enter a description up to 255 characters and a whole number for the order.');
                            break;
                        }
                        $pdo->prepare('UPDATE room_image SET alt_text = ?, sort_order = ? WHERE image_id = ?')
                            ->execute([$alt !== '' ? $alt : null, (int)$order, $imageId]);
                        set_flash('success', 'Picture updated.');
                    } elseif ($action === 'make_cover') {
                        $stmt = $pdo->prepare('SELECT COALESCE(MIN(sort_order), 0) FROM room_image WHERE room_id = ?');
                        $stmt->execute([$photoRoomId]);
                        $pdo->prepare('UPDATE room_image SET sort_order = ? WHERE image_id = ?')
                            ->execute([(int)$stmt->fetchColumn() - 1, $imageId]);
                        set_flash('success', 'This picture is now the cover.');
                    } else {
                        $pdo->prepare('DELETE FROM room_image WHERE image_id = ? AND room_id = ?')->execute([$imageId, $photoRoomId]);
                        delete_image_files($image['file_path'], $image['thumb_path']);
                        set_flash('success', 'Picture deleted.');
                    }
                    break;

                default:
                    set_flash('error', 'Unknown action.');
            }
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                set_flash('error', 'That value already exists (email address or room number in this hotel).');
            } else {
                set_flash('error', 'Something went wrong. Please try again.');
            }
        }
    }
    header('Location: admin.php?tab=' . $tab . $redirectQuery);
    exit;
}

// ---------------------------------------------------------------- Load data for the tab
$hotels = $types = $rows = $images = [];
$photoRoom = null;
$photoEnabled = false;
$loadError = null;
$roleFilter = (string)($_GET['role'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));

try {
    $hotels = $pdo->query('SELECT hotel_id, name, address FROM hotel ORDER BY name')->fetchAll();
    $types  = $pdo->query('SELECT room_type_id, name, description, base_price FROM room_type ORDER BY base_price, name')->fetchAll();

    if ($tab === 'users') {
        $where = [];
        $params = [];
        if (in_array($roleFilter, ROLES, true)) {
            $where[] = 'u.role = ?';
            $params[] = $roleFilter;
        }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(u.full_name LIKE ? OR u.email LIKE ?)';
            array_push($params, $like, $like);
        }
        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone, u.role, u.hotel_id, u.created_at, h.name AS hotel_name
             FROM user_account u
             LEFT JOIN hotel h ON h.hotel_id = u.hotel_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY u.created_at DESC, u.user_id DESC LIMIT 200'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } elseif ($tab === 'rooms') {
        $rows = $pdo->query(
            'SELECT r.room_id, r.room_number, r.status, r.description, r.room_type_id,
                    h.name AS hotel_name, rt.name AS type_name,
                    ' . (has_room_images($pdo) ? '(SELECT COUNT(*) FROM room_image ri WHERE ri.room_id = r.room_id)' : '0') . ' AS photo_count
             FROM room r
             JOIN hotel h      ON h.hotel_id = r.hotel_id
             JOIN room_type rt ON rt.room_type_id = r.room_type_id
             ORDER BY h.name, r.room_number'
        )->fetchAll();
    } elseif ($tab === 'photos') {
        $photoEnabled = has_room_images($pdo);
        $stmt = $pdo->prepare(
            'SELECT r.room_id, r.room_number, h.name AS hotel_name, rt.name AS type_name
             FROM room r
             JOIN hotel h      ON h.hotel_id = r.hotel_id
             JOIN room_type rt ON rt.room_type_id = r.room_type_id
             WHERE r.room_id = ?'
        );
        $stmt->execute([(int)($_GET['room_id'] ?? 0)]);
        $photoRoom = $stmt->fetch() ?: null;
        if ($photoRoom && $photoEnabled) {
            $stmt = $pdo->prepare(
                'SELECT image_id, file_path, thumb_path, alt_text, sort_order
                 FROM room_image WHERE room_id = ? ORDER BY sort_order, image_id'
            );
            $stmt->execute([$photoRoom['room_id']]);
            $images = $stmt->fetchAll();
        }
    }
} catch (PDOException $ex) {
    $loadError = 'We cannot load this page right now. Please try again later.';
}

/** <option> list for a select. */
function options(array $items, string $valueKey, string $labelKey, ?string $selected, string $first = ''): string
{
    $html = $first !== '' ? '<option value="0">' . e($first) . '</option>' : '';
    foreach ($items as $item) {
        $value = (string)$item[$valueKey];
        $html .= '<option value="' . e($value) . '"' . ($value === (string)$selected ? ' selected' : '') . '>'
              . e((string)$item[$labelKey]) . '</option>';
    }
    return $html;
}

function simple_options(array $values, ?string $selected, bool $labels = false): string
{
    $html = '';
    foreach ($values as $key => $value) {
        $v = $labels ? (string)$key : (string)$value;
        $html .= '<option value="' . e($v) . '"' . ($v === (string)$selected ? ' selected' : '') . '>'
              . e($labels ? (string)$value : status_label((string)$value)) . '</option>';
    }
    return $html;
}

include __DIR__ . '/includes/header.php';
?>
<section class="intro">
    <h1>Admin</h1>
    <p class="muted">Manage accounts, hotels, room types and rooms.</p>
</section>

<nav class="tabs" aria-label="Admin sections">
    <?php foreach (TABS as $key => $label): ?>
        <a href="admin.php?tab=<?= e($key) ?>" <?= ($key === $tab || ($tab === 'photos' && $key === 'rooms')) ? 'aria-current="page" class="active"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($loadError): ?>
    <div class="message error" role="alert"><?= e($loadError) ?></div>
<?php elseif ($tab === 'users'): ?>

    <details class="panel" open>
        <summary>Create an account</summary>
        <form method="post" action="admin.php?tab=users" class="grid-form" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_user">
            <div class="field"><label for="n_name">Full name</label>
                <input type="text" id="n_name" name="full_name" maxlength="150" required></div>
            <div class="field"><label for="n_email">Email</label>
                <input type="email" id="n_email" name="email" maxlength="150" required></div>
            <div class="field"><label for="n_phone">Phone <span class="optional">(optional)</span></label>
                <input type="tel" id="n_phone" name="phone" maxlength="30"></div>
            <div class="field"><label for="n_pass">Password</label>
                <input type="password" id="n_pass" name="password" minlength="8" required autocomplete="new-password"></div>
            <div class="field"><label for="n_role">Role</label>
                <select id="n_role" name="role"><?= simple_options(ROLES, 'RECEPTIONIST') ?></select></div>
            <div class="field"><label for="n_hotel">Hotel</label>
                <select id="n_hotel" name="hotel_id"><?= options($hotels, 'hotel_id', 'name', null, 'No hotel (all hotels)') ?></select></div>
            <p class="help wide">A receptionist must be assigned to a hotel and only sees that hotel. Customers never have a hotel.</p>
            <button type="submit" class="button">Create account</button>
        </form>
    </details>

    <form method="get" action="admin.php" class="filter">
        <input type="hidden" name="tab" value="users">
        <div class="field"><label for="q">Find an account</label>
            <input type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="Name or email"></div>
        <div class="field"><label for="role">Role</label>
            <select id="role" name="role"><option value="">All roles</option><?= simple_options(ROLES, $roleFilter) ?></select></div>
        <button type="submit" class="button">Search</button>
    </form>

    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th scope="col">Name</th><th scope="col">Email</th><th scope="col">Phone</th><th scope="col">Role</th>
                <th scope="col">Hotel</th><th scope="col">Created</th><th scope="col"><span class="sr-only">Save</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $u): ?>
                <?php $self = (int)$u['user_id'] === $user['id']; $fid = 'user-' . (int)$u['user_id']; ?>
                <tr>
                    <td>
                        <label class="sr-only" for="name-<?= (int)$u['user_id'] ?>">Name</label>
                        <input type="text" id="name-<?= (int)$u['user_id'] ?>" name="full_name" maxlength="150" required
                               form="<?= e($fid) ?>" class="wide-input" value="<?= e($u['full_name']) ?>">
                        <?= $self ? '<span class="muted">(you)</span>' : '' ?>
                    </td>
                    <td>
                        <label class="sr-only" for="email-<?= (int)$u['user_id'] ?>">Email of <?= e($u['full_name']) ?></label>
                        <input type="email" id="email-<?= (int)$u['user_id'] ?>" name="email" maxlength="150" required
                               form="<?= e($fid) ?>" class="wide-input" value="<?= e($u['email']) ?>">
                    </td>
                    <td>
                        <label class="sr-only" for="phone-<?= (int)$u['user_id'] ?>">Phone of <?= e($u['full_name']) ?></label>
                        <input type="tel" id="phone-<?= (int)$u['user_id'] ?>" name="phone" maxlength="30"
                               form="<?= e($fid) ?>" value="<?= e($u['phone']) ?>">
                    </td>
                    <td>
                        <label class="sr-only" for="role-<?= (int)$u['user_id'] ?>">Role of <?= e($u['full_name']) ?></label>
                        <select id="role-<?= (int)$u['user_id'] ?>" name="role" form="<?= e($fid) ?>" <?= $self ? 'disabled' : '' ?>>
                            <?= simple_options(ROLES, $u['role']) ?>
                        </select>
                    </td>
                    <td>
                        <label class="sr-only" for="hotel-<?= (int)$u['user_id'] ?>">Hotel of <?= e($u['full_name']) ?></label>
                        <select id="hotel-<?= (int)$u['user_id'] ?>" name="hotel_id" form="<?= e($fid) ?>" <?= $self ? 'disabled' : '' ?>>
                            <?= options($hotels, 'hotel_id', 'name', $u['hotel_id'] === null ? null : (string)$u['hotel_id'], 'No hotel') ?>
                        </select>
                    </td>
                    <td><?= e(fmt_date($u['created_at'])) ?></td>
                    <td>
                        <form method="post" action="admin.php?tab=users" id="<?= e($fid) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_user">
                            <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                            <button type="submit" class="button small">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="muted">Edit any row and press Save. You can change your own name, email and phone, but not your own role or hotel.
        Customers sign in with the email address saved here.</p>
    <?php if (count($rows) === 200): ?><p class="muted">Showing the newest 200 accounts. Use the search to find others.</p><?php endif; ?>

<?php elseif ($tab === 'rooms'): ?>

    <details class="panel" open>
        <summary>Add a room</summary>
        <?php if (!$hotels || !$types): ?>
            <p>Add at least one hotel and one room type first.</p>
        <?php else: ?>
        <form method="post" action="admin.php?tab=rooms" class="grid-form" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_room">
            <div class="field"><label for="r_hotel">Hotel</label>
                <select id="r_hotel" name="hotel_id"><?= options($hotels, 'hotel_id', 'name', null) ?></select></div>
            <div class="field"><label for="r_type">Room type</label>
                <select id="r_type" name="room_type_id"><?= options($types, 'room_type_id', 'name', null) ?></select></div>
            <div class="field"><label for="r_number">Room number</label>
                <input type="text" id="r_number" name="room_number" maxlength="20" required></div>
            <div class="field"><label for="r_status">Status</label>
                <select id="r_status" name="status"><?= simple_options(ROOM_STATUSES, 'AVAILABLE') ?></select></div>
            <div class="field wide"><label for="r_desc">Note <span class="optional">(optional)</span></label>
                <input type="text" id="r_desc" name="description" maxlength="1000"></div>
            <button type="submit" class="button">Add room</button>
        </form>
        <?php endif; ?>
    </details>

    <p class="muted">Rooms under maintenance or inactive never appear in guest searches. Rooms are not deleted, so booking history stays intact.</p>
    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th scope="col">Hotel</th><th scope="col">Room</th><th scope="col">Type</th>
                <th scope="col">Status</th><th scope="col">Note</th><th scope="col">Photos</th><th scope="col"><span class="sr-only">Save</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <?php $fid = 'room-' . (int)$r['room_id']; ?>
                <tr>
                    <td><?= e($r['hotel_name']) ?></td>
                    <td><?= e($r['room_number']) ?></td>
                    <td>
                        <label class="sr-only" for="type-<?= (int)$r['room_id'] ?>">Type of room <?= e($r['room_number']) ?></label>
                        <select id="type-<?= (int)$r['room_id'] ?>" name="room_type_id" form="<?= e($fid) ?>">
                            <?= options($types, 'room_type_id', 'name', (string)$r['room_type_id']) ?>
                        </select>
                    </td>
                    <td>
                        <label class="sr-only" for="status-<?= (int)$r['room_id'] ?>">Status of room <?= e($r['room_number']) ?></label>
                        <select id="status-<?= (int)$r['room_id'] ?>" name="status" form="<?= e($fid) ?>">
                            <?= simple_options(ROOM_STATUSES, $r['status']) ?>
                        </select>
                    </td>
                    <td>
                        <label class="sr-only" for="desc-<?= (int)$r['room_id'] ?>">Note for room <?= e($r['room_number']) ?></label>
                        <input type="text" id="desc-<?= (int)$r['room_id'] ?>" name="description" maxlength="1000"
                               form="<?= e($fid) ?>" value="<?= e($r['description']) ?>">
                    </td>
                    <td>
                        <a href="admin.php?tab=photos&amp;room_id=<?= (int)$r['room_id'] ?>"
                           aria-label="Manage photos of room <?= e($r['room_number']) ?> at <?= e($r['hotel_name']) ?>">
                            <?= (int)$r['photo_count'] === 0 ? 'Add photos' : e(plural((int)$r['photo_count'], 'photo', 'photos')) ?></a>
                    </td>
                    <td>
                        <form method="post" action="admin.php?tab=rooms" id="<?= e($fid) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_room">
                            <input type="hidden" name="room_id" value="<?= (int)$r['room_id'] ?>">
                            <button type="submit" class="button small">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

<?php elseif ($tab === 'photos'): ?>

    <?php if (!$photoRoom): ?>
        <p>That room was not found. <a href="admin.php?tab=rooms">Back to rooms</a></p>
    <?php elseif (!$photoEnabled): ?>
        <div class="message error" role="alert">
            Room pictures are not set up in the database yet. Import <code>database/upgrade_room_images.sql</code> and reload this page.
        </div>
    <?php else: ?>
        <p><a href="admin.php?tab=rooms">Back to rooms</a></p>
        <h2>Photos: <?= e($photoRoom['hotel_name']) ?>, <?= e($photoRoom['type_name']) ?>, room <?= e($photoRoom['room_number']) ?></h2>
        <p class="muted">The first picture is the cover shown in search results. Guests see all pictures on the room page.</p>

        <?php if (!gd_available()): ?>
            <div class="message error" role="status">
                The PHP image extension (GD) is not enabled, so pictures are stored exactly as uploaded and are not resized.
                Search pages will load faster with GD enabled (in XAMPP: remove the semicolon before <code>extension=gd</code> in php.ini).
            </div>
        <?php endif; ?>

        <details class="panel" <?= count($images) < MAX_ROOM_IMAGES ? 'open' : '' ?>>
            <summary>Upload pictures (<?= count($images) ?> of <?= MAX_ROOM_IMAGES ?> used)</summary>
            <form method="post" action="admin.php?tab=photos&amp;room_id=<?= (int)$photoRoom['room_id'] ?>" enctype="multipart/form-data" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload_images">
                <input type="hidden" name="room_id" value="<?= (int)$photoRoom['room_id'] ?>">
                <label for="images">Pictures</label>
                <input type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp" multiple required>
                <p class="help">JPEG, PNG or WebP, up to <?= MAX_IMAGE_BYTES / 1048576 ?> MB each and 16 megapixels. You can choose several at once.</p>
                <label for="alt_text">Short description <span class="optional">(optional, read aloud by screen readers)</span></label>
                <input type="text" id="alt_text" name="alt_text" maxlength="255" placeholder="For example: Double bed facing the balcony">
                <button type="submit" class="button">Upload</button>
            </form>
        </details>

        <?php if (!$images): ?>
            <p>This room has no pictures yet.</p>
        <?php else: ?>
            <ul class="photo-grid">
                <?php foreach ($images as $i => $img): ?>
                    <?php if (!image_path_ok($img['thumb_path'])) { continue; } ?>
                    <li class="photo-card">
                        <?php if ($i === 0): ?><span class="cover-tag">Cover picture</span><?php endif; ?>
                        <a href="<?= e($img['file_path']) ?>" target="_blank" rel="noopener">
                            <img src="<?= e($img['thumb_path']) ?>" alt="<?= e(trim((string)$img['alt_text']) !== '' ? $img['alt_text'] : 'Picture ' . ($i + 1)) ?>" loading="lazy">
                        </a>
                        <form method="post" action="admin.php?tab=photos&amp;room_id=<?= (int)$photoRoom['room_id'] ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_image">
                            <input type="hidden" name="room_id" value="<?= (int)$photoRoom['room_id'] ?>">
                            <input type="hidden" name="image_id" value="<?= (int)$img['image_id'] ?>">
                            <label for="alt-<?= (int)$img['image_id'] ?>">Description</label>
                            <input type="text" id="alt-<?= (int)$img['image_id'] ?>" name="alt_text" maxlength="255" value="<?= e($img['alt_text']) ?>">
                            <div class="row">
                                <label for="ord-<?= (int)$img['image_id'] ?>">Order</label>
                                <input type="number" id="ord-<?= (int)$img['image_id'] ?>" name="sort_order" step="1" value="<?= (int)$img['sort_order'] ?>">
                                <button type="submit" class="button small">Save</button>
                            </div>
                        </form>
                        <div class="row">
                            <?php if ($i > 0): ?>
                                <form method="post" action="admin.php?tab=photos&amp;room_id=<?= (int)$photoRoom['room_id'] ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="make_cover">
                                    <input type="hidden" name="room_id" value="<?= (int)$photoRoom['room_id'] ?>">
                                    <input type="hidden" name="image_id" value="<?= (int)$img['image_id'] ?>">
                                    <button type="submit" class="button small secondary">Make cover</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="admin.php?tab=photos&amp;room_id=<?= (int)$photoRoom['room_id'] ?>" class="inline-form"
                                  onsubmit="return confirm('Delete this picture?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_image">
                                <input type="hidden" name="room_id" value="<?= (int)$photoRoom['room_id'] ?>">
                                <input type="hidden" name="image_id" value="<?= (int)$img['image_id'] ?>">
                                <button type="submit" class="button small secondary">Delete</button>
                            </form>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="muted">Pictures are shown in order, lowest number first. Change the number and press Save to move a picture.</p>
        <?php endif; ?>
    <?php endif; ?>

<?php elseif ($tab === 'types'): ?>

    <details class="panel" open>
        <summary>Add a room type</summary>
        <form method="post" action="admin.php?tab=types" class="grid-form" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_type">
            <div class="field"><label for="t_name">Name</label>
                <input type="text" id="t_name" name="name" maxlength="100" required></div>
            <div class="field"><label for="t_price">Price per night (<?= e(CURRENCY) ?>)</label>
                <input type="number" id="t_price" name="base_price" min="0" step="any" required></div>
            <div class="field wide"><label for="t_desc">Description <span class="optional">(optional)</span></label>
                <input type="text" id="t_desc" name="description" maxlength="1000"></div>
            <button type="submit" class="button">Add room type</button>
        </form>
    </details>

    <p class="muted">A new price applies to future bookings only. Existing bookings keep the price they were booked at.</p>
    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th scope="col">Name</th><th scope="col">Description</th>
                <th scope="col">Price per night (<?= e(CURRENCY) ?>)</th><th scope="col"><span class="sr-only">Save</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($types as $t): ?>
                <?php $fid = 'type-' . (int)$t['room_type_id']; ?>
                <tr>
                    <td><label class="sr-only" for="tn-<?= (int)$t['room_type_id'] ?>">Name</label>
                        <input type="text" id="tn-<?= (int)$t['room_type_id'] ?>" name="name" maxlength="100" form="<?= e($fid) ?>" value="<?= e($t['name']) ?>"></td>
                    <td><label class="sr-only" for="td-<?= (int)$t['room_type_id'] ?>">Description</label>
                        <input type="text" id="td-<?= (int)$t['room_type_id'] ?>" name="description" maxlength="1000" form="<?= e($fid) ?>" value="<?= e($t['description']) ?>"></td>
                    <td><label class="sr-only" for="tp-<?= (int)$t['room_type_id'] ?>">Price per night</label>
                        <input type="number" id="tp-<?= (int)$t['room_type_id'] ?>" name="base_price" min="0" step="any" form="<?= e($fid) ?>"
                               value="<?= e((string)(float)$t['base_price']) ?>"></td>
                    <td>
                        <form method="post" action="admin.php?tab=types" id="<?= e($fid) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_type">
                            <input type="hidden" name="room_type_id" value="<?= (int)$t['room_type_id'] ?>">
                            <button type="submit" class="button small">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

<?php else: ?>

    <details class="panel" open>
        <summary>Add a hotel</summary>
        <form method="post" action="admin.php?tab=hotels" class="grid-form" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_hotel">
            <div class="field"><label for="h_name">Name</label>
                <input type="text" id="h_name" name="name" maxlength="150" required></div>
            <div class="field wide"><label for="h_addr">Address</label>
                <input type="text" id="h_addr" name="address" maxlength="255" required></div>
            <button type="submit" class="button">Add hotel</button>
        </form>
    </details>

    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th scope="col">Name</th><th scope="col">Address</th><th scope="col"><span class="sr-only">Save</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($hotels as $h): ?>
                <?php $fid = 'hotel-' . (int)$h['hotel_id']; ?>
                <tr>
                    <td><label class="sr-only" for="hn-<?= (int)$h['hotel_id'] ?>">Name</label>
                        <input type="text" id="hn-<?= (int)$h['hotel_id'] ?>" name="name" maxlength="150" form="<?= e($fid) ?>" value="<?= e($h['name']) ?>"></td>
                    <td><label class="sr-only" for="ha-<?= (int)$h['hotel_id'] ?>">Address</label>
                        <input type="text" id="ha-<?= (int)$h['hotel_id'] ?>" name="address" maxlength="255" form="<?= e($fid) ?>" value="<?= e($h['address']) ?>"></td>
                    <td>
                        <form method="post" action="admin.php?tab=hotels" id="<?= e($fid) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_hotel">
                            <input type="hidden" name="hotel_id" value="<?= (int)$h['hotel_id'] ?>">
                            <button type="submit" class="button small">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
