<?php
require __DIR__ . '/config.php';

$user      = require_role('RECEPTIONIST', 'ADMIN');
$pageTitle  = 'Front desk';
$wideLayout = true;   // wider page for tables
$pdo       = db();
$today     = date('Y-m-d');

const VIEWS = [
    'arrivals' => 'Arrivals today',
    'inhouse'  => 'In the hotel',
    'upcoming' => 'Upcoming',
    'all'      => 'All bookings',
];

// A receptionist works for one hotel. An admin can see every hotel, or pick one.
$assignedHotel = $user['role'] === 'RECEPTIONIST' ? $user['hotel_id'] : null;
$hotels = [];
try {
    $hotels = $pdo->query('SELECT hotel_id, name FROM hotel ORDER BY name')->fetchAll();
} catch (PDOException $ex) {
}
$filterHotel = $user['role'] === 'ADMIN' ? (int)($_REQUEST['hotel_id'] ?? 0) : 0;
$scopeHotel  = $assignedHotel ?? ($filterHotel > 0 ? $filterHotel : null);   // null = all hotels

$view = (string)($_REQUEST['view'] ?? 'arrivals');
if (!array_key_exists($view, VIEWS)) {
    $view = 'arrivals';
}
$q = trim((string)($_REQUEST['q'] ?? ''));

if ($user['role'] === 'RECEPTIONIST' && $assignedHotel === null) {
    include __DIR__ . '/includes/header.php';
    echo '<section class="intro"><h1>Front desk</h1><div class="message error" role="alert">'
       . 'Your account is not assigned to a hotel yet. Ask an administrator to assign one.</div></section>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

/** Is this booking in a room of the hotel the staff member may manage? */
function booking_in_scope(PDO $pdo, int $bookingId, ?int $hotelId): bool
{
    if ($hotelId === null) {
        return true;
    }
    $stmt = $pdo->prepare(
        'SELECT 1 FROM booking_room br JOIN room r ON r.room_id = br.room_id
         WHERE br.booking_id = ? AND r.hotel_id = ? LIMIT 1'
    );
    $stmt->execute([$bookingId, $hotelId]);
    return $stmt->fetchColumn() !== false;
}

// ---------------------------------------------------------------- Actions (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    if (!csrf_valid()) {
        set_flash('error', 'Your session expired. Please try again.');
    } else {
        try {
            if ($action === 'extra_status') {
                $newStatus = (string)($_POST['status'] ?? '');
                $stmt = $pdo->prepare('SELECT booking_id FROM extra_request WHERE request_id = ?');
                $stmt->execute([$id]);
                $extraBooking = (int)$stmt->fetchColumn();
                $allowed = ['REQUESTED' => ['APPROVED', 'REJECTED'], 'APPROVED' => ['COMPLETED']];

                if ($extraBooking === 0 || !booking_in_scope($pdo, $extraBooking, $scopeHotel)) {
                    set_flash('error', 'That request was not found.');
                } else {
                    $upd = $pdo->prepare('UPDATE extra_request SET status = ? WHERE request_id = ? AND status = ?');
                    $done = false;
                    foreach ($allowed as $from => $targets) {
                        if (in_array($newStatus, $targets, true)) {
                            $upd->execute([$newStatus, $id, $from]);
                            $done = $upd->rowCount() === 1 || $done;
                        }
                    }
                    set_flash($done ? 'success' : 'error',
                        $done ? 'Extra request updated.' : 'That request cannot be changed to this status.');
                }
            } elseif (!booking_in_scope($pdo, $id, $scopeHotel)) {
                set_flash('error', 'That booking was not found at your hotel.');
            } elseif ($action === 'confirm_payment') {
                $pdo->beginTransaction();
                $p = $pdo->prepare(
                    "UPDATE payment SET status = 'PAID', paid_at = NOW()
                     WHERE booking_id = ? AND status = 'PENDING' ORDER BY payment_id DESC LIMIT 1"
                );
                $p->execute([$id]);
                $b = $pdo->prepare("UPDATE booking SET status = 'CONFIRMED' WHERE booking_id = ? AND status = 'PENDING'");
                $b->execute([$id]);
                if ($p->rowCount() === 1 && $b->rowCount() === 1) {
                    $pdo->commit();
                    set_flash('success', "Payment received. Booking #$id is confirmed.");
                } else {
                    $pdo->rollBack();
                    set_flash('error', 'Only a pending booking with a pending payment can be confirmed.');
                }
            } else {
                $rules = [
                    'check_in'  => ["UPDATE booking SET status = 'CHECKED_IN' WHERE booking_id = ? AND status = 'CONFIRMED' AND DATE(check_in) <= ?", [$id, $today], "Guest checked in for booking #$id.", 'Only a confirmed booking can be checked in, and not before its check-in date.'],
                    'check_out' => ["UPDATE booking SET status = 'CHECKED_OUT' WHERE booking_id = ? AND status = 'CHECKED_IN'", [$id], "Guest checked out for booking #$id.", 'Only a guest who is checked in can be checked out.'],
                    'cancel'    => ["UPDATE booking SET status = 'CANCELLED' WHERE booking_id = ? AND status IN ('PENDING', 'CONFIRMED')", [$id], "Booking #$id is cancelled.", 'Only a pending or confirmed booking can be cancelled.'],
                    'refund'    => ["UPDATE payment SET status = 'REFUNDED' WHERE booking_id = ? AND status = 'PAID' AND booking_id IN (SELECT booking_id FROM booking WHERE status = 'CANCELLED')", [$id], "Payment for booking #$id marked as refunded.", 'Only the payment of a cancelled booking can be refunded.'],
                ];
                if (!isset($rules[$action])) {
                    set_flash('error', 'Unknown action.');
                } else {
                    [$sql, $params, $okMessage, $failMessage] = $rules[$action];
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $ok = $stmt->rowCount() >= 1;
                    set_flash($ok ? 'success' : 'error', $ok ? $okMessage : $failMessage);
                }
            }
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Something went wrong. Please try again.');
        }
    }
    $back = http_build_query(['view' => $view, 'q' => $q, 'hotel_id' => $filterHotel]);
    header('Location: staff.php?' . $back);
    exit;
}

// ---------------------------------------------------------------- Load bookings
$bookings = $rooms = $payments = $extras = $pendingExtras = [];
$loadError = null;

try {
    $where  = [];
    $params = [];

    if ($view === 'arrivals') {
        $where[] = "b.status IN ('PENDING', 'CONFIRMED') AND DATE(b.check_in) = ?";
        $params[] = $today;
    } elseif ($view === 'inhouse') {
        $where[] = "b.status = 'CHECKED_IN'";
    } elseif ($view === 'upcoming') {
        $where[] = "b.status IN ('PENDING', 'CONFIRMED') AND DATE(b.check_in) > ?";
        $params[] = $today;
    }

    if ($scopeHotel !== null) {
        $where[] = 'EXISTS (SELECT 1 FROM booking_room s JOIN room sr ON sr.room_id = s.room_id
                            WHERE s.booking_id = b.booking_id AND sr.hotel_id = ?)';
        $params[] = $scopeHotel;
    }

    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR b.booking_id = ?)';
        array_push($params, $like, $like, $like, (int)ltrim($q, '#'));
    }

    $sql = 'SELECT b.booking_id, b.check_in, b.check_out, b.status, b.total_amount,
                   u.full_name, u.email, u.phone
            FROM booking b
            JOIN user_account u ON u.user_id = b.customer_id'
         . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ($view === 'all' ? ' ORDER BY b.check_in DESC, b.booking_id DESC' : ' ORDER BY b.check_in, b.booking_id')
         . ' LIMIT 100';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();
    $ids = array_column($bookings, 'booking_id');

    $rooms = fetch_grouped($pdo,
        'SELECT br.booking_id, r.room_number, h.name AS hotel_name, rt.name AS type_name
         FROM booking_room br
         JOIN room r       ON r.room_id = br.room_id
         JOIN hotel h      ON h.hotel_id = r.hotel_id
         JOIN room_type rt ON rt.room_type_id = r.room_type_id
         WHERE br.booking_id IN ({IDS})', $ids, 'booking_id');
    $payments = fetch_grouped($pdo,
        'SELECT booking_id, method, status FROM payment
         WHERE booking_id IN ({IDS}) ORDER BY payment_id', $ids, 'booking_id');
    $extras = fetch_grouped($pdo,
        'SELECT booking_id, request_type, status FROM extra_request
         WHERE booking_id IN ({IDS}) ORDER BY request_id', $ids, 'booking_id');

    // Extra requests that still need a decision (or are approved and not yet done).
    $extraSql = "SELECT e.request_id, e.request_type, e.notes, e.status, b.booking_id,
                        u.full_name, h.name AS hotel_name, r.room_number
                 FROM extra_request e
                 JOIN booking b       ON b.booking_id = e.booking_id
                 JOIN user_account u  ON u.user_id = b.customer_id
                 JOIN booking_room br ON br.booking_id = b.booking_id
                 JOIN room r          ON r.room_id = br.room_id
                 JOIN hotel h         ON h.hotel_id = r.hotel_id
                 WHERE e.status IN ('REQUESTED', 'APPROVED')
                   AND b.status IN ('PENDING', 'CONFIRMED', 'CHECKED_IN')";
    $extraParams = [];
    if ($scopeHotel !== null) {
        $extraSql .= ' AND r.hotel_id = ?';
        $extraParams[] = $scopeHotel;
    }
    $extraSql .= ' ORDER BY b.check_in, e.request_id LIMIT 50';
    $stmt = $pdo->prepare($extraSql);
    $stmt->execute($extraParams);
    $pendingExtras = $stmt->fetchAll();
} catch (PDOException $ex) {
    $loadError = 'We cannot load bookings right now. Please try again later.';
}

/** A small POST form for one action button. */
function action_form(string $action, int $id, string $label, string $view, string $q, int $hotel,
                     string $class = '', string $confirm = '', string $status = ''): string
{
    $onsubmit = $confirm !== '' ? ' onsubmit="return confirm(\'' . e($confirm) . '\');"' : '';
    return '<form method="post" action="staff.php" class="inline-form"' . $onsubmit . '>'
        . csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . ($status !== '' ? '<input type="hidden" name="status" value="' . e($status) . '">' : '')
        . '<input type="hidden" name="view" value="' . e($view) . '">'
        . '<input type="hidden" name="q" value="' . e($q) . '">'
        . '<input type="hidden" name="hotel_id" value="' . $hotel . '">'
        . '<button type="submit" class="button small ' . e($class) . '">' . e($label) . '</button></form>';
}

include __DIR__ . '/includes/header.php';
?>
<section class="intro">
    <h1>Front desk</h1>
    <p class="muted">
        <?php if ($scopeHotel !== null): ?>
            <?php foreach ($hotels as $h) { if ((int)$h['hotel_id'] === $scopeHotel) { echo e($h['name']); } } ?>
        <?php else: ?>
            All hotels
        <?php endif; ?>
        &middot; <?= e((new DateTimeImmutable('today'))->format('l j F Y')) ?>
    </p>
</section>

<nav class="tabs" aria-label="Booking lists">
    <?php foreach (VIEWS as $key => $label): ?>
        <a href="staff.php?<?= e(http_build_query(['view' => $key, 'hotel_id' => $filterHotel])) ?>"
           <?= $key === $view ? 'aria-current="page" class="active"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<form method="get" action="staff.php" class="filter">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <div class="field">
        <label for="q">Find a guest or booking</label>
        <input type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, email, phone or booking number">
    </div>
    <?php if ($user['role'] === 'ADMIN'): ?>
        <div class="field">
            <label for="hotel_id">Hotel</label>
            <select id="hotel_id" name="hotel_id">
                <option value="0">All hotels</option>
                <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['hotel_id'] ?>" <?= $filterHotel === (int)$h['hotel_id'] ? 'selected' : '' ?>>
                        <?= e($h['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <button type="submit" class="button">Search</button>
</form>

<?php if ($loadError): ?>
    <div class="message error" role="alert"><?= e($loadError) ?></div>
<?php elseif (!$bookings): ?>
    <p>No bookings in this list.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Booking</th>
                    <th scope="col">Guest</th>
                    <th scope="col">Room</th>
                    <th scope="col">Stay</th>
                    <th scope="col">Status</th>
                    <th scope="col">Payment</th>
                    <th scope="col" class="num">Total</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($bookings as $b): ?>
                <?php
                $id        = (int)$b['booking_id'];
                $pay       = $payments[$id] ?? [];
                $payPending = array_filter($pay, fn($p) => $p['status'] === 'PENDING');
                $payPaid    = array_filter($pay, fn($p) => $p['status'] === 'PAID');
                $checkInDay = substr($b['check_in'], 0, 10);
                ?>
                <tr>
                    <td>#<?= $id ?></td>
                    <td>
                        <?= e($b['full_name']) ?><br>
                        <span class="muted"><?= e($b['email']) ?><?= $b['phone'] ? '<br>' . e($b['phone']) : '' ?></span>
                    </td>
                    <td>
                        <?php foreach ($rooms[$id] ?? [] as $r): ?>
                            <?= e($r['type_name']) ?>, room <?= e($r['room_number']) ?><br>
                            <span class="muted"><?= e($r['hotel_name']) ?></span><br>
                        <?php endforeach; ?>
                        <?php foreach ($extras[$id] ?? [] as $x): ?>
                            <span class="muted">+ <?= e($x['request_type']) ?> (<?= e(strtolower(status_label($x['status']))) ?>)</span><br>
                        <?php endforeach; ?>
                    </td>
                    <td class="nowrap"><?= e(fmt_date($b['check_in'])) ?> to<br><?= e(fmt_date($b['check_out'])) ?></td>
                    <td><?= status_badge($b['status']) ?></td>
                    <td>
                        <?php foreach ($pay as $p): ?>
                            <?= e(PAYMENT_METHODS[$p['method']] ?? $p['method']) ?><br><?= status_badge($p['status']) ?><br>
                        <?php endforeach; ?>
                    </td>
                    <td class="num"><?= e(money($b['total_amount'])) ?></td>
                    <td class="actions">
                        <?php if ($b['status'] === 'PENDING' && $payPending): ?>
                            <?= action_form('confirm_payment', $id, 'Confirm payment', $view, $q, $filterHotel) ?>
                        <?php endif; ?>
                        <?php if ($b['status'] === 'CONFIRMED' && $checkInDay <= $today): ?>
                            <?= action_form('check_in', $id, 'Check in', $view, $q, $filterHotel) ?>
                        <?php endif; ?>
                        <?php if ($b['status'] === 'CHECKED_IN'): ?>
                            <?= action_form('check_out', $id, 'Check out', $view, $q, $filterHotel) ?>
                        <?php endif; ?>
                        <?php if (in_array($b['status'], ['PENDING', 'CONFIRMED'], true)): ?>
                            <?= action_form('cancel', $id, 'Cancel', $view, $q, $filterHotel, 'secondary', "Cancel booking #$id?") ?>
                        <?php endif; ?>
                        <?php if ($b['status'] === 'CANCELLED' && $payPaid): ?>
                            <?= action_form('refund', $id, 'Mark refunded', $view, $q, $filterHotel, 'secondary', "Mark the payment for booking #$id as refunded?") ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (count($bookings) === 100): ?>
        <p class="muted">Showing the first 100 bookings. Use the search box to narrow the list.</p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($pendingExtras): ?>
    <section class="results">
        <h2>Extra requests</h2>
        <p class="muted">Requests from guests with an active booking.</p>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Booking</th>
                        <th scope="col">Guest</th>
                        <th scope="col">Room</th>
                        <th scope="col">Request</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pendingExtras as $x): ?>
                    <tr>
                        <td>#<?= (int)$x['booking_id'] ?></td>
                        <td><?= e($x['full_name']) ?></td>
                        <td><?= e($x['hotel_name']) ?>, room <?= e($x['room_number']) ?></td>
                        <td><?= e($x['request_type']) ?><?= $x['notes'] ? '<br><span class="muted">' . e($x['notes']) . '</span>' : '' ?></td>
                        <td><?= status_badge($x['status']) ?></td>
                        <td class="actions">
                            <?php if ($x['status'] === 'REQUESTED'): ?>
                                <?= action_form('extra_status', (int)$x['request_id'], 'Approve', $view, $q, $filterHotel, '', '', 'APPROVED') ?>
                                <?= action_form('extra_status', (int)$x['request_id'], 'Reject', $view, $q, $filterHotel, 'secondary', '', 'REJECTED') ?>
                            <?php else: ?>
                                <?= action_form('extra_status', (int)$x['request_id'], 'Mark done', $view, $q, $filterHotel, '', '', 'COMPLETED') ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
