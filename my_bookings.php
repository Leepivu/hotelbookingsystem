<?php
require __DIR__ . '/config.php';

$user = require_login();
if ($user['role'] !== 'CUSTOMER') {
    forbidden('This page shows the bookings of customer accounts.');
}

$pageTitle = 'My bookings';
$pdo = db();

// ---- Cancel a booking
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        set_flash('error', 'Your session expired. Please try again.');
    } else {
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        try {
            // Only the owner can cancel, only before check-in, and only PENDING or CONFIRMED bookings.
            $stmt = $pdo->prepare(
                "UPDATE booking SET status = 'CANCELLED'
                 WHERE booking_id = ? AND customer_id = ?
                   AND status IN ('PENDING', 'CONFIRMED') AND check_in > NOW()"
            );
            $stmt->execute([$bookingId, $user['id']]);
            if ($stmt->rowCount() === 1) {
                set_flash('success', "Booking #$bookingId is cancelled. If you had already paid, the hotel will refund you.");
            } else {
                set_flash('error', 'This booking cannot be cancelled.');
            }
        } catch (PDOException $ex) {
            set_flash('error', 'We could not cancel the booking right now. Please try again later.');
        }
    }
    header('Location: my_bookings.php');
    exit;
}

// ---- Load the bookings of this customer
$bookings = $rooms = $payments = $extras = [];
$loadError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT booking_id, check_in, check_out, status, total_amount, created_at
         FROM booking
         WHERE customer_id = ?
         ORDER BY created_at DESC, booking_id DESC'
    );
    $stmt->execute([$user['id']]);
    $bookings = $stmt->fetchAll();
    $ids = array_column($bookings, 'booking_id');

    $rooms = fetch_grouped($pdo,
        'SELECT br.booking_id, br.price, r.room_number, h.name AS hotel_name, rt.name AS type_name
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
} catch (PDOException $ex) {
    $loadError = 'We cannot load your bookings right now. Please try again later.';
}

$now = new DateTimeImmutable('now');

include __DIR__ . '/includes/header.php';
?>
<section class="intro">
    <h1>My bookings</h1>
    <p class="muted">Your reservations, newest first.</p>
</section>

<?php if ($loadError): ?>
    <div class="message error" role="alert"><?= e($loadError) ?></div>
<?php elseif (!$bookings): ?>
    <p>You have no bookings yet. <a href="index.php">Find a room</a></p>
<?php else: ?>
    <?php foreach ($bookings as $b): ?>
        <?php
        $id        = (int)$b['booking_id'];
        $canCancel = in_array($b['status'], ['PENDING', 'CONFIRMED'], true)
            && new DateTimeImmutable($b['check_in']) > $now;
        ?>
        <article class="panel booking">
            <div class="booking-head">
                <h2>Booking #<?= $id ?></h2>
                <?= status_badge($b['status']) ?>
            </div>
            <dl class="details">
                <?php foreach ($rooms[$id] ?? [] as $r): ?>
                    <dt>Room</dt>
                    <dd><?= e($r['hotel_name']) ?>: <?= e($r['type_name']) ?>, room <?= e($r['room_number']) ?></dd>
                <?php endforeach; ?>
                <dt>Stay</dt>
                <dd><?= e(fmt_date($b['check_in'])) ?> to <?= e(fmt_date($b['check_out'])) ?></dd>
                <dt>Total</dt>
                <dd><?= e(money($b['total_amount'])) ?></dd>
                <?php foreach ($payments[$id] ?? [] as $p): ?>
                    <dt>Payment</dt>
                    <dd><?= e(PAYMENT_METHODS[$p['method']] ?? $p['method']) ?>, <?= status_badge($p['status']) ?></dd>
                <?php endforeach; ?>
                <?php if (!empty($extras[$id])): ?>
                    <dt>Extras</dt>
                    <dd>
                        <?php foreach ($extras[$id] as $x): ?>
                            <?= e($x['request_type']) ?> (<?= e(strtolower(status_label($x['status']))) ?>)<br>
                        <?php endforeach; ?>
                    </dd>
                <?php endif; ?>
                <dt>Booked on</dt>
                <dd><?= e(fmt_date($b['created_at'])) ?></dd>
            </dl>

            <?php if ($canCancel): ?>
                <form method="post" action="my_bookings.php"
                      onsubmit="return confirm('Cancel booking #<?= $id ?>?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="booking_id" value="<?= $id ?>">
                    <button type="submit" class="button small secondary">Cancel booking</button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
