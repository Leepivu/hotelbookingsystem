<?php
require __DIR__ . '/config.php';

$user      = current_user();
$roomId    = (int)($_GET['room_id'] ?? 0);
$pageTitle = 'Room details';
$room      = null;
$images    = [];
$loadError = null;

$checkInText  = trim((string)($_GET['check_in'] ?? ''));
$checkOutText = trim((string)($_GET['check_out'] ?? ''));
$datesGiven   = $checkInText !== '' || $checkOutText !== '';
[$checkIn, $checkOut, $dateError] = $datesGiven ? check_stay_dates($checkInText, $checkOutText) : [null, null, null];

try {
    $pdo = db();
    $hasImages = has_room_images($pdo);

    $stmt = $pdo->prepare(
        "SELECT r.room_id, r.room_number, r.status, r.description AS room_note,
                h.hotel_id, h.name AS hotel_name, h.address,
                rt.name AS type_name, rt.description AS type_description, rt.base_price
         FROM room r
         JOIN hotel h      ON h.hotel_id = r.hotel_id
         JOIN room_type rt ON rt.room_type_id = r.room_type_id
         WHERE r.room_id = ?"
    );
    $stmt->execute([$roomId]);
    $room = $stmt->fetch() ?: null;

    // Rooms that are in maintenance or inactive are not shown to guests.
    if ($room !== null && $room['status'] !== 'AVAILABLE') {
        $room = null;
    }

    if ($room !== null && $hasImages) {
        $stmt = $pdo->prepare(
            'SELECT image_id, file_path, thumb_path, alt_text
             FROM room_image WHERE room_id = ? ORDER BY sort_order, image_id'
        );
        $stmt->execute([$roomId]);
        $images = array_values(array_filter($stmt->fetchAll(),
            fn($i) => image_path_ok($i['file_path']) && image_path_ok($i['thumb_path'])));
    }

    $free  = null;      // null = dates not chosen
    $price = null;
    $nights = 0;
    if ($room !== null && $checkIn !== null) {
        [$start, $end] = stay_window($checkIn, $checkOut);
        $nights = $checkIn->diff($checkOut)->days;
        $price  = price_stay((float)$room['base_price'], $nights);
        $free   = room_is_free($pdo, $roomId, $start, $end);
    }
} catch (PDOException $ex) {
    $loadError = 'We cannot load this room right now. Please try again later.';
}

if ($room === null && $loadError === null) {
    http_response_code(404);
}

$roomLabel = $room ? $room['type_name'] . ', room ' . $room['room_number'] : 'Room';
if ($room) {
    $pageTitle = $roomLabel;
}
$searchUrl = 'index.php' . ($checkIn ? '?' . http_build_query([
    'check_in' => $checkIn->format('Y-m-d'), 'check_out' => $checkOut->format('Y-m-d'),
    'hotel_id' => $room['hotel_id'] ?? 0]) : '');

include __DIR__ . '/includes/header.php';
?>
<?php if ($loadError): ?>
    <div class="message error" role="alert"><?= e($loadError) ?></div>
    <p><a href="index.php">Back to room search</a></p>

<?php elseif ($room === null): ?>
    <section class="intro">
        <h1>Room not found</h1>
        <p>This room does not exist or is not available.</p>
        <p><a href="index.php">Back to room search</a></p>
    </section>

<?php else: ?>
    <p class="back"><a href="<?= e($searchUrl) ?>">Back to search results</a></p>

    <div class="room-page">
        <section class="gallery" aria-label="Pictures of this room">
            <?php if ($images): ?>
                <figure class="gallery-main">
                    <img id="main-photo" src="<?= e($images[0]['file_path']) ?>"
                         alt="<?= e(trim((string)$images[0]['alt_text']) !== '' ? $images[0]['alt_text'] : $roomLabel) ?>">
                    <figcaption id="photo-count" class="muted">Picture 1 of <?= count($images) ?></figcaption>
                </figure>
                <?php if (count($images) > 1): ?>
                    <ul class="gallery-thumbs">
                        <?php foreach ($images as $i => $img): ?>
                            <?php $alt = trim((string)$img['alt_text']) !== '' ? $img['alt_text'] : $roomLabel . ', picture ' . ($i + 1); ?>
                            <li>
                                <a href="<?= e($img['file_path']) ?>" data-large="<?= e($img['file_path']) ?>"
                                   data-alt="<?= e($alt) ?>" data-number="<?= $i + 1 ?>"
                                   <?= $i === 0 ? 'aria-current="true"' : '' ?>>
                                    <img src="<?= e($img['thumb_path']) ?>" alt="<?= e($alt) ?>" width="120" height="80" loading="lazy">
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php else: ?>
                <div class="gallery-empty" role="img" aria-label="No pictures yet">No pictures of this room yet</div>
            <?php endif; ?>
        </section>

        <section class="room-details">
            <h1><?= e($roomLabel) ?></h1>
            <p class="muted"><strong><?= e($room['hotel_name']) ?></strong><br><?= e($room['address']) ?></p>

            <?php if (!empty($room['type_description'])): ?>
                <p><?= e($room['type_description']) ?></p>
            <?php endif; ?>
            <?php if (!empty($room['room_note'])): ?>
                <p><?= e($room['room_note']) ?></p>
            <?php endif; ?>

            <p class="price big"><?= e(money($room['base_price'])) ?> <span>per night</span></p>
            <p class="muted">Check-in from <?= e(substr(CHECKIN_TIME, 0, 5)) ?>, check-out until <?= e(substr(CHECKOUT_TIME, 0, 5)) ?>.</p>

            <form method="get" action="room.php" class="date-check">
                <input type="hidden" name="room_id" value="<?= (int)$room['room_id'] ?>">
                <div class="field"><label for="check_in">Check-in</label>
                    <input type="date" id="check_in" name="check_in" min="<?= e(date('Y-m-d')) ?>" value="<?= e($checkInText) ?>" required></div>
                <div class="field"><label for="check_out">Check-out</label>
                    <input type="date" id="check_out" name="check_out" min="<?= e(date('Y-m-d')) ?>" value="<?= e($checkOutText) ?>" required></div>
                <button type="submit" class="button small">Check these dates</button>
            </form>

            <?php if ($dateError !== null): ?>
                <div class="message error" role="alert"><?= e($dateError) ?></div>
            <?php elseif ($free === false): ?>
                <div class="message error" role="alert">
                    This room is not free from <?= e($checkIn->format('j M Y')) ?> to <?= e($checkOut->format('j M Y')) ?>.
                    <a href="<?= e($searchUrl) ?>">Search other rooms</a>
                </div>
            <?php elseif ($free === true): ?>
                <div class="panel">
                    <h2>Your stay</h2>
                    <p class="muted"><?= e($checkIn->format('D j M Y')) ?> to <?= e($checkOut->format('D j M Y')) ?>, <?= e(plural($nights, 'night', 'nights')) ?></p>
                    <table class="table price-table">
                        <tbody>
                            <tr><td><?= e(money($room['base_price'])) ?> x <?= e(plural($nights, 'night', 'nights')) ?></td>
                                <td class="num"><?= e(money($price['subtotal'])) ?></td></tr>
                            <tr><td>Tax (<?= e((string)round(TAX_RATE * 100)) ?>%)</td><td class="num"><?= e(money($price['tax'])) ?></td></tr>
                            <tr><td>Service fee (<?= e((string)round(SERVICE_FEE_RATE * 100)) ?>%)</td><td class="num"><?= e(money($price['fee'])) ?></td></tr>
                            <tr class="total-row"><th scope="row">Total</th><td class="num"><?= e(money($price['total'])) ?></td></tr>
                        </tbody>
                    </table>

                    <?php if ($user && $user['role'] === 'CUSTOMER'): ?>
                        <a class="button" href="book.php?<?= e(http_build_query([
                            'room_id' => (int)$room['room_id'],
                            'check_in' => $checkIn->format('Y-m-d'),
                            'check_out' => $checkOut->format('Y-m-d')])) ?>">Book this room</a>
                    <?php elseif ($user): ?>
                        <p class="notice">Bookings are made from customer accounts.</p>
                    <?php else: ?>
                        <p class="notice"><a href="login.php">Log in</a> or <a href="register.php">create an account</a> to book this room.</p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <p class="muted">Choose your dates to see the price and whether the room is free.</p>
            <?php endif; ?>
        </section>
    </div>

    <?php if (count($images) > 1): ?>
    <script>
    // Clicking a small picture shows it large. Without JavaScript the links open the picture itself.
    (function () {
        var main = document.getElementById('main-photo');
        var counter = document.getElementById('photo-count');
        var links = document.querySelectorAll('.gallery-thumbs a');
        var total = links.length;
        links.forEach(function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                main.src = link.dataset.large;
                main.alt = link.dataset.alt;
                counter.textContent = 'Picture ' + link.dataset.number + ' of ' + total;
                links.forEach(function (other) { other.removeAttribute('aria-current'); });
                link.setAttribute('aria-current', 'true');
            });
        });
    })();
    </script>
    <?php endif; ?>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
