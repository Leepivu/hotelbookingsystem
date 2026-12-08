<?php
require __DIR__ . '/config.php';

/** Thrown inside the transaction when the room is no longer free. */
class RoomTakenException extends RuntimeException
{
}

$user = require_login();
if ($user['role'] !== 'CUSTOMER') {
    forbidden('Bookings are made from customer accounts.');
}

$pageTitle = 'Book a room';
$source    = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$roomId    = (int)($source['room_id'] ?? 0);
$errors    = [];

[$checkIn, $checkOut, $dateError] = check_stay_dates(
    trim((string)($source['check_in'] ?? '')),
    trim((string)($source['check_out'] ?? ''))
);

$room = null;
$pageError = null;   // shown instead of the form when the booking cannot go ahead

try {
    $pdo  = db();
    $stmt = $pdo->prepare(
        "SELECT r.room_id, r.room_number, r.status, r.description AS room_note,
                h.hotel_id, h.name AS hotel_name, h.address,
                rt.name AS type_name, rt.description AS type_description, rt.base_price,
                " . cover_columns(has_room_images($pdo)) . "
         FROM room r
         JOIN hotel h      ON h.hotel_id = r.hotel_id
         JOIN room_type rt ON rt.room_type_id = r.room_type_id
         WHERE r.room_id = ?"
    );
    $stmt->execute([$roomId]);
    $room = $stmt->fetch() ?: null;
} catch (PDOException $ex) {
    $pageError = 'We cannot load this room right now. Please try again later.';
}

if ($pageError === null) {
    if ($room === null || $room['status'] !== 'AVAILABLE') {
        $pageError = 'This room is not available for booking.';
    } elseif ($dateError !== null) {
        $pageError = $dateError;
    } else {
        [$start, $end] = stay_window($checkIn, $checkOut);
        $nights = $checkIn->diff($checkOut)->days;
        $price  = price_stay((float)$room['base_price'], $nights);

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !room_is_free($pdo, $roomId, $start, $end)) {
            $pageError = 'Sorry, this room is no longer free on these dates. Please search again.';
        }
    }
}

// ---- Submit the booking
$chosenExtras = [];
$notes        = '';
$method       = '';

if ($pageError === null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $chosenExtras = array_values(array_intersect(EXTRA_OPTIONS, (array)($_POST['extras'] ?? [])));
        $notes        = trim((string)($_POST['notes'] ?? ''));
        $method       = (string)($_POST['method'] ?? '');

        if (!array_key_exists($method, PAYMENT_METHODS)) {
            $errors[] = 'Choose a payment method.';
        }
        if (text_length($notes) > 500) {
            $errors[] = 'Notes can be up to 500 characters.';
        }
    }

    if (!$errors) {
        try {
            // READ COMMITTED + a lock on the room row: two guests cannot book the same room at once.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();

            $lock = $pdo->prepare('SELECT status FROM room WHERE room_id = ? FOR UPDATE');
            $lock->execute([$roomId]);
            if ($lock->fetchColumn() !== 'AVAILABLE' || !room_is_free($pdo, $roomId, $start, $end)) {
                throw new RoomTakenException();
            }

            $paidNow = DEMO_GATEWAY && in_array($method, ['CARD', 'E_WALLET'], true);

            $pdo->prepare(
                'INSERT INTO booking (customer_id, check_in, check_out, status, subtotal, tax_amount, fee_amount, total_amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $user['id'], $start, $end, $paidNow ? 'CONFIRMED' : 'PENDING',
                $price['subtotal'], $price['tax'], $price['fee'], $price['total'],
            ]);
            $bookingId = (int)$pdo->lastInsertId();

            // price = nightly rate at the time of booking
            $pdo->prepare('INSERT INTO booking_room (booking_id, room_id, price) VALUES (?, ?, ?)')
                ->execute([$bookingId, $roomId, $room['base_price']]);

            $pdo->prepare(
                'INSERT INTO payment (booking_id, method, gateway_reference, amount, status, paid_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $bookingId, $method,
                $paidNow ? 'DEMO-' . strtoupper(bin2hex(random_bytes(4))) : null,
                $price['total'],
                $paidNow ? 'PAID' : 'PENDING',
                $paidNow ? date('Y-m-d H:i:s') : null,
            ]);

            $extraStmt = $pdo->prepare('INSERT INTO extra_request (booking_id, request_type, notes) VALUES (?, ?, ?)');
            foreach ($chosenExtras as $extra) {
                $extraStmt->execute([$bookingId, $extra, $notes !== '' ? $notes : null]);
            }
            if (!$chosenExtras && $notes !== '') {
                $extraStmt->execute([$bookingId, 'Other request', $notes]);
            }

            $pdo->commit();

            if ($paidNow) {
                set_flash('success', "Booking #$bookingId is confirmed and paid (demo payment).");
            } elseif ($method === 'BANK_TRANSFER') {
                set_flash('success', "Booking #$bookingId is saved. Transfer " . money($price['total'])
                    . " using the reference HB-$bookingId. The hotel confirms the booking when the payment arrives.");
            } else {
                set_flash('success', "Booking #$bookingId is saved. The hotel confirms it when the payment is received.");
            }
            header('Location: my_bookings.php');
            exit;
        } catch (RoomTakenException $ex) {
            $pdo->rollBack();
            $pageError = 'Sorry, someone just booked this room. Please search again.';
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'We could not save your booking. Please try again.';
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<?php if ($pageError !== null): ?>
    <section class="intro">
        <h1>Book a room</h1>
        <div class="message error" role="alert"><?= e($pageError) ?></div>
        <p><a href="index.php">Back to room search</a></p>
    </section>
<?php else: ?>
    <section class="intro">
        <h1>Confirm your booking</h1>
        <p class="muted">Check the details and the price, then choose how you want to pay.</p>
    </section>

    <?php if ($errors): ?>
        <div class="message error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="panel booking-summary">
        <a class="thumb-link" href="room.php?room_id=<?= (int)$roomId ?>&amp;check_in=<?= e($checkIn->format('Y-m-d')) ?>&amp;check_out=<?= e($checkOut->format('Y-m-d')) ?>"
           tabindex="-1" aria-hidden="true">
            <?= thumb_html($room['cover_thumb'], $room['cover_alt'], $room['type_name'] . ', room ' . $room['room_number']) ?>
        </a>
        <div>
        <h2><?= e($room['hotel_name']) ?></h2>
        <p class="muted"><?= e($room['address']) ?></p>
        <dl class="details">
            <dt>Room</dt>
            <dd><?= e($room['type_name']) ?>, room <?= e($room['room_number']) ?></dd>
            <?php if (!empty($room['type_description'])): ?>
                <dt>Description</dt>
                <dd><?= e($room['type_description']) ?></dd>
            <?php endif; ?>
            <dt>Check-in</dt>
            <dd><?= e($checkIn->format('D j M Y')) ?>, from <?= e(substr(CHECKIN_TIME, 0, 5)) ?></dd>
            <dt>Check-out</dt>
            <dd><?= e($checkOut->format('D j M Y')) ?>, until <?= e(substr(CHECKOUT_TIME, 0, 5)) ?></dd>
            <dt>Length of stay</dt>
            <dd><?= e(plural($nights, 'night', 'nights')) ?></dd>
        </dl>
        <p class="small-note"><a href="room.php?room_id=<?= (int)$roomId ?>&amp;check_in=<?= e($checkIn->format('Y-m-d')) ?>&amp;check_out=<?= e($checkOut->format('Y-m-d')) ?>">View room details and pictures</a></p>
        </div>
    </div>

    <form method="post" action="book.php" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="room_id" value="<?= (int)$roomId ?>">
        <input type="hidden" name="check_in" value="<?= e($checkIn->format('Y-m-d')) ?>">
        <input type="hidden" name="check_out" value="<?= e($checkOut->format('Y-m-d')) ?>">

        <div class="panel">
            <h2>Price</h2>
            <table class="table price-table">
                <tbody>
                    <tr>
                        <td><?= e(money($room['base_price'])) ?> x <?= e(plural($nights, 'night', 'nights')) ?></td>
                        <td class="num"><?= e(money($price['subtotal'])) ?></td>
                    </tr>
                    <tr>
                        <td>Tax (<?= e((string)round(TAX_RATE * 100)) ?>%)</td>
                        <td class="num"><?= e(money($price['tax'])) ?></td>
                    </tr>
                    <tr>
                        <td>Service fee (<?= e((string)round(SERVICE_FEE_RATE * 100)) ?>%)</td>
                        <td class="num"><?= e(money($price['fee'])) ?></td>
                    </tr>
                    <tr class="total-row">
                        <th scope="row">Total to pay</th>
                        <td class="num"><?= e(money($price['total'])) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <fieldset class="panel">
            <legend>Extras (optional)</legend>
            <?php foreach (EXTRA_OPTIONS as $i => $option): ?>
                <label class="choice" for="extra<?= $i ?>">
                    <input type="checkbox" id="extra<?= $i ?>" name="extras[]" value="<?= e($option) ?>"
                        <?= in_array($option, $chosenExtras, true) ? 'checked' : '' ?>>
                    <?= e($option) ?>
                </label>
            <?php endforeach; ?>
            <p class="help">The hotel confirms extras after you book. They are not added to the price above.</p>

            <label for="notes">Notes for the hotel <span class="optional">(optional)</span></label>
            <textarea id="notes" name="notes" rows="3" maxlength="500"><?= e($notes) ?></textarea>
        </fieldset>

        <fieldset class="panel">
            <legend>Payment method</legend>
            <?php foreach (PAYMENT_METHODS as $value => $label): ?>
                <label class="choice" for="method_<?= e($value) ?>">
                    <input type="radio" id="method_<?= e($value) ?>" name="method" value="<?= e($value) ?>"
                        <?= $method === $value ? 'checked' : '' ?> required>
                    <?= e($label) ?>
                </label>
            <?php endforeach; ?>
            <?php if (DEMO_GATEWAY): ?>
                <p class="help">Demo mode: card and e-wallet payments are marked as paid and no money is taken.
                    Bank transfers stay pending until the hotel confirms them.</p>
            <?php else: ?>
                <p class="help">The hotel confirms your booking when the payment is received.</p>
            <?php endif; ?>
        </fieldset>

        <button type="submit" class="button">Confirm booking</button>
        <a class="cancel-link" href="index.php?check_in=<?= e($checkIn->format('Y-m-d')) ?>&amp;check_out=<?= e($checkOut->format('Y-m-d')) ?>&amp;hotel_id=<?= (int)$room['hotel_id'] ?>">Back to search</a>
    </form>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
