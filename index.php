<?php
require __DIR__ . '/config.php';

$pageTitle = 'Find a room';
$user      = current_user();
$errors    = [];
$hotels    = [];
$byHotel   = null;   // null = no search yet
$roomCount = 0;
$nights    = 0;
$checkIn   = null;
$checkOut  = null;
$today     = new DateTimeImmutable('today');

$input = [
    'check_in'  => trim((string)($_GET['check_in'] ?? '')),
    'check_out' => trim((string)($_GET['check_out'] ?? '')),
    'hotel_id'  => (int)($_GET['hotel_id'] ?? 0),
];
$searched = isset($_GET['check_in']) || isset($_GET['check_out']);

try {
    $hotels = db()->query('SELECT hotel_id, name FROM hotel ORDER BY name')->fetchAll();

    if ($searched) {
        [$checkIn, $checkOut, $dateError] = check_stay_dates($input['check_in'], $input['check_out']);

        if ($dateError !== null) {
            $errors[] = $dateError;
        } else {
            $nights = $checkIn->diff($checkOut)->days;
            [$stayStart, $stayEnd] = stay_window($checkIn, $checkOut);

            // A room is free when it is in service (room.status) and has no active
            // booking (via booking_room) that overlaps the requested dates.
            $sql = "SELECT r.room_id, r.room_number, r.description AS room_note,
                           h.hotel_id, h.name AS hotel_name, h.address,
                           rt.name AS type_name, rt.description AS type_description, rt.base_price,
                           " . cover_columns(has_room_images(db())) . "
                    FROM room r
                    JOIN hotel h      ON h.hotel_id = r.hotel_id
                    JOIN room_type rt ON rt.room_type_id = r.room_type_id
                    WHERE r.status = 'AVAILABLE'";
            $params = [];

            if ($input['hotel_id'] > 0) {
                $sql .= ' AND r.hotel_id = ?';
                $params[] = $input['hotel_id'];
            }

            $sql .= " AND NOT EXISTS (
                          SELECT 1
                          FROM booking_room br
                          JOIN booking b ON b.booking_id = br.booking_id
                          WHERE br.room_id = r.room_id
                            AND b.status IN ('PENDING', 'CONFIRMED', 'CHECKED_IN')
                            AND b.check_in < ?
                            AND b.check_out > ?
                      )
                      ORDER BY h.name, rt.base_price, r.room_number";
            $params[] = $stayEnd;
            $params[] = $stayStart;

            $stmt = db()->prepare($sql);
            $stmt->execute($params);

            $byHotel = [];
            foreach ($stmt->fetchAll() as $row) {
                $byHotel[$row['hotel_id']]['name']    = $row['hotel_name'];
                $byHotel[$row['hotel_id']]['address'] = $row['address'];
                $byHotel[$row['hotel_id']]['rooms'][] = $row;
                $roomCount++;
            }
        }
    }
} catch (PDOException $ex) {
    $errors[] = 'We cannot load rooms right now. Please try again later.';
}

include __DIR__ . '/includes/header.php';
?>
<section class="intro">
    <h1>Find a room</h1>
    <p class="muted">Pick your dates to see which rooms are free.</p>
</section>

<form method="get" action="index.php" class="search" novalidate>
    <div class="field">
        <label for="check_in">Check-in</label>
        <input type="date" id="check_in" name="check_in" min="<?= e($today->format('Y-m-d')) ?>"
               value="<?= e($input['check_in']) ?>" required>
    </div>
    <div class="field">
        <label for="check_out">Check-out</label>
        <input type="date" id="check_out" name="check_out" min="<?= e($today->format('Y-m-d')) ?>"
               value="<?= e($input['check_out']) ?>" required>
    </div>
    <div class="field">
        <label for="hotel_id">Hotel</label>
        <select id="hotel_id" name="hotel_id">
            <option value="0">All hotels</option>
            <?php foreach ($hotels as $hotel): ?>
                <option value="<?= (int)$hotel['hotel_id'] ?>"
                    <?= $input['hotel_id'] === (int)$hotel['hotel_id'] ? 'selected' : '' ?>>
                    <?= e($hotel['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="button">Search rooms</button>
</form>

<?php if ($errors): ?>
    <div class="message error" role="alert">
        <ul>
            <?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($byHotel !== null): ?>
    <section class="results" aria-live="polite">
        <h2>
            <?= $roomCount === 1 ? '1 room' : $roomCount . ' rooms' ?> available
        </h2>
        <p class="muted">
            <?= e($checkIn->format('j M Y')) ?> to <?= e($checkOut->format('j M Y')) ?>,
            <?= $nights === 1 ? '1 night' : $nights . ' nights' ?>
        </p>

        <?php if ($roomCount === 0): ?>
            <p>No rooms are free on these dates. Try different dates or another hotel.</p>
        <?php endif; ?>

        <?php foreach ($byHotel as $hotelGroup): ?>
            <div class="hotel-group">
                <h3><?= e($hotelGroup['name']) ?></h3>
                <p class="muted"><?= e($hotelGroup['address']) ?></p>

                <ul class="room-list">
                    <?php foreach ($hotelGroup['rooms'] as $room): ?>
                        <?php
                        $detailUrl = 'room.php?' . http_build_query([
                            'room_id' => (int)$room['room_id'],
                            'check_in' => $checkIn->format('Y-m-d'),
                            'check_out' => $checkOut->format('Y-m-d'),
                        ]);
                        $roomLabel = $room['type_name'] . ', room ' . $room['room_number'];
                        ?>
                        <li class="room">
                            <a class="thumb-link" href="<?= e($detailUrl) ?>" tabindex="-1" aria-hidden="true">
                                <?= thumb_html($room['cover_thumb'], $room['cover_alt'], $roomLabel) ?>
                            </a>
                            <div class="room-info">
                                <h4><a href="<?= e($detailUrl) ?>"><?= e($roomLabel) ?></a></h4>
                                <?php if (!empty($room['type_description'])): ?>
                                    <p><?= e($room['type_description']) ?></p>
                                <?php endif; ?>
                                <?php if (!empty($room['room_note'])): ?>
                                    <p class="muted"><?= e($room['room_note']) ?></p>
                                <?php endif; ?>
                                <p class="muted small-note">
                                    <a href="<?= e($detailUrl) ?>">View details<?= (int)$room['photo_count'] > 0 ? ' and ' . e(plural((int)$room['photo_count'], 'photo', 'photos')) : '' ?></a>
                                </p>
                            </div>
                            <div class="room-price">
                                <p class="price"><?= e(money($room['base_price'])) ?> <span>per night</span></p>
                                <p class="total">
                                    <?= e(money((float)$room['base_price'] * $nights)) ?> for
                                    <?= $nights === 1 ? '1 night' : $nights . ' nights' ?>, before tax and fees
                                </p>
                                <?php if ($user && $user['role'] === 'CUSTOMER'): ?>
                                    <a class="button small"
                                       href="book.php?room_id=<?= (int)$room['room_id'] ?>&amp;check_in=<?= e($checkIn->format('Y-m-d')) ?>&amp;check_out=<?= e($checkOut->format('Y-m-d')) ?>">Book this room</a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>

        <?php if (!$user && $roomCount > 0): ?>
            <p class="notice">
                <a href="login.php">Log in</a> or <a href="register.php">create an account</a> to book a room.
            </p>
        <?php elseif ($user && $user['role'] !== 'CUSTOMER' && $roomCount > 0): ?>
            <p class="notice">Bookings are made from customer accounts.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
