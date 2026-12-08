<?php
require __DIR__ . '/config.php';

$user       = require_role('MANAGER', 'ADMIN');
$pageTitle  = 'Reports';
$wideLayout = true;   // wider page for tables
$pdo        = db();

const REPORT_VIEWS = [
    'occupancy' => 'Occupancy',
    'revenue'   => 'Revenue',
    'customers' => 'Customers',
];
// Stays that count as "occupied" (a pending booking is not yet confirmed, so it is left out).
const OCCUPIED_STATUSES = "'CONFIRMED', 'CHECKED_IN', 'CHECKED_OUT'";

$view = (string)($_GET['view'] ?? 'occupancy');
if (!array_key_exists($view, REPORT_VIEWS)) {
    $view = 'occupancy';
}

// ---- Which hotels may this person see? A manager can be tied to one hotel; otherwise all hotels.
$assignedHotel = $user['role'] === 'MANAGER' ? $user['hotel_id'] : null;
$hotels = [];
try {
    $hotels = $pdo->query('SELECT hotel_id, name FROM hotel ORDER BY name')->fetchAll();
} catch (PDOException $ex) {
}
$filterHotel = $assignedHotel === null ? (int)($_GET['hotel_id'] ?? 0) : 0;
$scopeHotel  = $assignedHotel ?? ($filterHotel > 0 ? $filterHotel : null);   // null = all hotels

// ---- Report period (default: this month)
$errors = [];
$defaultFrom = (new DateTimeImmutable('first day of this month'))->setTime(0, 0);
$defaultTo   = (new DateTimeImmutable('last day of this month'))->setTime(0, 0);
$from = parse_date(trim((string)($_GET['from'] ?? ''))) ?? $defaultFrom;
$to   = parse_date(trim((string)($_GET['to'] ?? ''))) ?? $defaultTo;
if ($to < $from) {
    $errors[] = 'The end date is before the start date, so this month is shown instead.';
    [$from, $to] = [$defaultFrom, $defaultTo];
} elseif ($from->diff($to)->days > 366) {
    $errors[] = 'Reports cover up to one year, so this month is shown instead.';
    [$from, $to] = [$defaultFrom, $defaultTo];
}
$days   = $from->diff($to)->days + 1;
$start  = $from->format('Y-m-d');
$end    = $to->format('Y-m-d');
$endEx  = $to->modify('+1 day')->format('Y-m-d');   // first day after the period

/** Limit a query on booking b to the chosen hotel. Returns [sql, params]. */
function booking_scope(?int $hotelId): array
{
    if ($hotelId === null) {
        return ['', []];
    }
    return [
        ' AND EXISTS (SELECT 1 FROM booking_room sbr JOIN room sr ON sr.room_id = sbr.room_id
                      WHERE sbr.booking_id = b.booking_id AND sr.hotel_id = ?)',
        [$hotelId],
    ];
}

function run(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function pct(float $value): string
{
    return number_format($value, 1) . '%';
}

/** A small horizontal bar (the number is always printed next to it). */
function bar(float $percent): string
{
    $width = max(0, min(100, (int)round($percent)));
    return '<span class="meter" aria-hidden="true"><span style="width:' . $width . '%"></span></span>';
}

[$scopeSql, $scopeParams] = booking_scope($scopeHotel);
$loadError = null;
$data = [];

try {
    if ($view === 'occupancy') {
        // Occupied room-nights inside the period, per hotel and room type.
        $sql = "SELECT r.hotel_id, r.room_type_id,
                       SUM(GREATEST(0, DATEDIFF(LEAST(DATE(b.check_out), ?), GREATEST(DATE(b.check_in), ?)))) AS nights
                FROM booking_room br
                JOIN room r    ON r.room_id = br.room_id
                JOIN booking b ON b.booking_id = br.booking_id
                WHERE b.status IN (" . OCCUPIED_STATUSES . ")
                  AND DATE(b.check_in) < ? AND DATE(b.check_out) > ?"
             . ($scopeHotel !== null ? ' AND r.hotel_id = ?' : '')
             . ' GROUP BY r.hotel_id, r.room_type_id';
        $params = [$endEx, $start, $endEx, $start];
        if ($scopeHotel !== null) {
            $params[] = $scopeHotel;
        }
        $nightRows = run($pdo, $sql, $params);

        // Rooms in service (status AVAILABLE) per hotel and room type.
        $roomSql = "SELECT hotel_id, room_type_id, COUNT(*) AS rooms FROM room WHERE status = 'AVAILABLE'"
                 . ($scopeHotel !== null ? ' AND hotel_id = ?' : '')
                 . ' GROUP BY hotel_id, room_type_id';
        $roomRows = run($pdo, $roomSql, $scopeHotel !== null ? [$scopeHotel] : []);

        $typeNames = array_column($pdo->query('SELECT room_type_id, name FROM room_type')->fetchAll(), 'name', 'room_type_id');
        $hotelNames = array_column($hotels, 'name', 'hotel_id');

        $byHotel = $byType = [];
        $totalRooms = $totalNights = 0;
        foreach ($roomRows as $r) {
            $h = (int)$r['hotel_id']; $t = (int)$r['room_type_id'];
            $byHotel[$h]['rooms'] = ($byHotel[$h]['rooms'] ?? 0) + (int)$r['rooms'];
            $byType[$t]['rooms']  = ($byType[$t]['rooms'] ?? 0) + (int)$r['rooms'];
            $totalRooms += (int)$r['rooms'];
        }
        foreach ($nightRows as $r) {
            $h = (int)$r['hotel_id']; $t = (int)$r['room_type_id'];
            $byHotel[$h]['nights'] = ($byHotel[$h]['nights'] ?? 0) + (int)$r['nights'];
            $byType[$t]['nights']  = ($byType[$t]['nights'] ?? 0) + (int)$r['nights'];
            $totalNights += (int)$r['nights'];
        }
        $data = compact('byHotel', 'byType', 'totalRooms', 'totalNights', 'typeNames', 'hotelNames');

    } elseif ($view === 'revenue') {
        $range = [$start, $end];
        $paidWhere = "p.status = ? AND DATE(p.paid_at) BETWEEN ? AND ?" . $scopeSql;

        $sum = function (string $status) use ($pdo, $paidWhere, $range, $scopeParams): array {
            return run($pdo,
                "SELECT COALESCE(SUM(p.amount), 0) AS amount, COUNT(*) AS n
                 FROM payment p JOIN booking b ON b.booking_id = p.booking_id WHERE $paidWhere",
                array_merge([$status], $range, $scopeParams))[0];
        };
        $paid     = $sum('PAID');
        $refunded = $sum('REFUNDED');
        $awaiting = run($pdo,
            "SELECT COALESCE(SUM(p.amount), 0) AS amount, COUNT(*) AS n
             FROM payment p JOIN booking b ON b.booking_id = p.booking_id
             WHERE p.status = 'PENDING' AND b.status <> 'CANCELLED'" . $scopeSql,
            $scopeParams)[0];

        // Revenue trend by month (payments received in the period).
        $months = run($pdo,
            "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS ym, COUNT(*) AS n,
                    SUM(p.amount) AS total, SUM(b.subtotal) AS room_charges
             FROM payment p JOIN booking b ON b.booking_id = p.booking_id
             WHERE $paidWhere GROUP BY ym ORDER BY ym",
            array_merge(['PAID'], $range, $scopeParams));

        // Each booking is counted under one hotel (the hotel of its first room).
        $perHotel = run($pdo,
            "SELECT h.name, COUNT(*) AS n, SUM(p.amount) AS total
             FROM payment p
             JOIN booking b ON b.booking_id = p.booking_id
             JOIN (SELECT br.booking_id, MIN(r.hotel_id) AS hotel_id
                   FROM booking_room br JOIN room r ON r.room_id = br.room_id
                   GROUP BY br.booking_id) bh ON bh.booking_id = b.booking_id
             JOIN hotel h ON h.hotel_id = bh.hotel_id
             WHERE $paidWhere GROUP BY h.hotel_id, h.name ORDER BY total DESC",
            array_merge(['PAID'], $range, $scopeParams));

        $perMethod = run($pdo,
            "SELECT p.method, COUNT(*) AS n, SUM(p.amount) AS total
             FROM payment p JOIN booking b ON b.booking_id = p.booking_id
             WHERE $paidWhere GROUP BY p.method ORDER BY total DESC",
            array_merge(['PAID'], $range, $scopeParams));

        $data = compact('paid', 'refunded', 'awaiting', 'months', 'perHotel', 'perMethod');

    } else {
        // Customers: bookings whose check-in falls in the period (cancelled ones are left out).
        $inPeriod = "b.status <> 'CANCELLED' AND DATE(b.check_in) BETWEEN ? AND ?" . $scopeSql;
        $p = array_merge([$start, $end], $scopeParams);

        $accounts = run($pdo, "SELECT COUNT(*) AS total, SUM(DATE(created_at) BETWEEN ? AND ?) AS new_accounts
                               FROM user_account WHERE role = 'CUSTOMER'", [$start, $end])[0];

        $guests = run($pdo,
            "SELECT COUNT(*) AS guests, COALESCE(SUM(c.n > 1), 0) AS repeaters
             FROM (SELECT b.customer_id,
                          (SELECT COUNT(*) FROM booking x WHERE x.customer_id = b.customer_id AND x.status <> 'CANCELLED') AS n
                   FROM booking b WHERE $inPeriod GROUP BY b.customer_id) c", $p)[0];

        $bookingCount = (int)run($pdo, "SELECT COUNT(*) AS n FROM booking b WHERE $inPeriod", $p)[0]['n'];

        $stay = run($pdo,
            "SELECT CASE WHEN n = 1 THEN '1 night' WHEN n = 2 THEN '2 nights'
                         WHEN n <= 4 THEN '3 to 4 nights' ELSE '5 or more nights' END AS label, COUNT(*) AS n
             FROM (SELECT DATEDIFF(DATE(b.check_out), DATE(b.check_in)) AS n FROM booking b WHERE $inPeriod) t
             GROUP BY label", $p);

        $lead = run($pdo,
            "SELECT CASE WHEN n <= 1 THEN 'Same day or next day' WHEN n <= 7 THEN '2 to 7 days'
                         WHEN n <= 30 THEN '8 to 30 days' ELSE 'More than 30 days' END AS label, COUNT(*) AS n
             FROM (SELECT DATEDIFF(DATE(b.check_in), DATE(b.created_at)) AS n FROM booking b WHERE $inPeriod) t
             GROUP BY label", $p);

        $methods = run($pdo,
            "SELECT p.method AS label, COUNT(*) AS n FROM payment p JOIN booking b ON b.booking_id = p.booking_id
             WHERE $inPeriod GROUP BY p.method ORDER BY n DESC", $p);

        $extras = run($pdo,
            "SELECT e.request_type AS label, COUNT(*) AS n FROM extra_request e JOIN booking b ON b.booking_id = e.booking_id
             WHERE $inPeriod GROUP BY e.request_type ORDER BY n DESC", $p);

        $data = compact('accounts', 'guests', 'bookingCount', 'stay', 'lead', 'methods', 'extras');
    }
} catch (PDOException $ex) {
    $loadError = 'We cannot load this report right now. Please try again later.';
}

/** Table of label / count / share, used by the customer report. */
function share_table(string $heading, array $rows, array $order = [], bool $methodLabels = false): string
{
    if ($order) {
        usort($rows, fn($a, $b) => array_search($a['label'], $order, true) <=> array_search($b['label'], $order, true));
    }
    $total = array_sum(array_column($rows, 'n'));
    $html = '<h3>' . e($heading) . '</h3>';
    if (!$rows) {
        return $html . '<p class="muted">No data in this period.</p>';
    }
    $html .= '<div class="table-wrap"><table class="table"><thead><tr><th scope="col">' . e($heading)
           . '</th><th scope="col" class="num">Bookings</th><th scope="col">Share</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $share = $total > 0 ? $r['n'] / $total * 100 : 0;
        $label = $methodLabels ? (PAYMENT_METHODS[$r['label']] ?? $r['label']) : $r['label'];
        $html .= '<tr><td>' . e($label) . '</td><td class="num">' . (int)$r['n'] . '</td><td>'
               . bar($share) . ' ' . e(pct($share)) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

$query = fn(array $extra = []) => http_build_query(array_merge(
    ['view' => $view, 'from' => $start, 'to' => $end, 'hotel_id' => $filterHotel], $extra));

include __DIR__ . '/includes/header.php';
?>
<section class="intro">
    <h1>Reports</h1>
    <p class="muted">
        <?php if ($scopeHotel !== null): ?>
            <?php foreach ($hotels as $h) { if ((int)$h['hotel_id'] === $scopeHotel) { echo e($h['name']); } } ?>
        <?php else: ?>
            All hotels
        <?php endif; ?>
        &middot; <?= e($from->format('j M Y')) ?> to <?= e($to->format('j M Y')) ?> (<?= e(plural($days, 'day', 'days')) ?>)
    </p>
</section>

<nav class="tabs" aria-label="Reports">
    <?php foreach (REPORT_VIEWS as $key => $label): ?>
        <a href="reports.php?<?= e($query(['view' => $key])) ?>" <?= $key === $view ? 'aria-current="page" class="active"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<form method="get" action="reports.php" class="filter">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <div class="field"><label for="from">From</label>
        <input type="date" id="from" name="from" value="<?= e($start) ?>" required></div>
    <div class="field"><label for="to">To</label>
        <input type="date" id="to" name="to" value="<?= e($end) ?>" required></div>
    <?php if ($assignedHotel === null): ?>
        <div class="field"><label for="hotel_id">Hotel</label>
            <select id="hotel_id" name="hotel_id">
                <option value="0">All hotels</option>
                <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['hotel_id'] ?>" <?= $filterHotel === (int)$h['hotel_id'] ? 'selected' : '' ?>><?= e($h['name']) ?></option>
                <?php endforeach; ?>
            </select></div>
    <?php endif; ?>
    <button type="submit" class="button">Show report</button>
</form>

<?php foreach ($errors as $error): ?>
    <div class="message error" role="alert"><?= e($error) ?></div>
<?php endforeach; ?>

<?php if ($loadError): ?>
    <div class="message error" role="alert"><?= e($loadError) ?></div>

<?php elseif ($view === 'occupancy'): ?>
    <?php
    extract($data);
    $capacity = $totalRooms * $days;
    $overall  = $capacity > 0 ? min(100, $totalNights / $capacity * 100) : 0;
    ?>
    <div class="stats">
        <div><p class="stat"><?= e(pct($overall)) ?></p><p class="muted">Occupancy rate</p></div>
        <div><p class="stat"><?= (int)$totalNights ?></p><p class="muted">Room-nights sold</p></div>
        <div><p class="stat"><?= (int)$capacity ?></p><p class="muted">Room-nights available (<?= (int)$totalRooms ?> rooms x <?= (int)$days ?> days)</p></div>
    </div>

    <h2>By hotel</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th scope="col">Hotel</th><th scope="col" class="num">Rooms in service</th>
            <th scope="col" class="num">Room-nights sold</th><th scope="col">Occupancy</th></tr></thead>
        <tbody>
        <?php foreach ($byHotel as $hid => $row): ?>
            <?php $cap = ($row['rooms'] ?? 0) * $days; $rate = $cap > 0 ? min(100, ($row['nights'] ?? 0) / $cap * 100) : 0; ?>
            <tr><td><?= e($hotelNames[$hid] ?? 'Hotel') ?></td>
                <td class="num"><?= (int)($row['rooms'] ?? 0) ?></td>
                <td class="num"><?= (int)($row['nights'] ?? 0) ?></td>
                <td><?= bar($rate) ?> <?= e(pct($rate)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>

    <h2>By room type</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th scope="col">Room type</th><th scope="col" class="num">Rooms in service</th>
            <th scope="col" class="num">Room-nights sold</th><th scope="col">Occupancy</th></tr></thead>
        <tbody>
        <?php foreach ($byType as $tid => $row): ?>
            <?php $cap = ($row['rooms'] ?? 0) * $days; $rate = $cap > 0 ? min(100, ($row['nights'] ?? 0) / $cap * 100) : 0; ?>
            <tr><td><?= e($typeNames[$tid] ?? 'Room type') ?></td>
                <td class="num"><?= (int)($row['rooms'] ?? 0) ?></td>
                <td class="num"><?= (int)($row['nights'] ?? 0) ?></td>
                <td><?= bar($rate) ?> <?= e(pct($rate)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="muted">A night counts as sold when the booking is confirmed, checked in or checked out. Pending and cancelled bookings are left out.
        Rooms in service are the rooms with status Available today.</p>

<?php elseif ($view === 'revenue'): ?>
    <?php extract($data); ?>
    <div class="stats">
        <div><p class="stat"><?= e(money($paid['amount'])) ?></p><p class="muted">Received (<?= e(plural((int)$paid['n'], 'payment', 'payments')) ?>)</p></div>
        <div><p class="stat"><?= e(money($refunded['amount'])) ?></p><p class="muted">Refunded (<?= e(plural((int)$refunded['n'], 'payment', 'payments')) ?>)</p></div>
        <div><p class="stat"><?= e(money($awaiting['amount'])) ?></p><p class="muted">Waiting for payment, all dates (<?= e(plural((int)$awaiting['n'], 'booking', 'bookings')) ?>)</p></div>
    </div>

    <h2>Revenue by month</h2>
    <?php if (!$months): ?>
        <p class="muted">No payments were received in this period.</p>
    <?php else: ?>
        <?php $maxMonth = max(array_map(fn($m) => (float)$m['total'], $months)); ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th scope="col">Month</th><th scope="col" class="num">Payments</th>
                <th scope="col" class="num">Room charges</th><th scope="col" class="num">Total received</th><th scope="col"></th></tr></thead>
            <tbody>
            <?php foreach ($months as $m): ?>
                <tr><td><?= e((new DateTimeImmutable($m['ym'] . '-01'))->format('F Y')) ?></td>
                    <td class="num"><?= (int)$m['n'] ?></td>
                    <td class="num"><?= e(money($m['room_charges'])) ?></td>
                    <td class="num"><?= e(money($m['total'])) ?></td>
                    <td><?= bar($maxMonth > 0 ? (float)$m['total'] / $maxMonth * 100 : 0) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>

    <h2>By hotel</h2>
    <?php if (!$perHotel): ?><p class="muted">No payments in this period.</p><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th scope="col">Hotel</th><th scope="col" class="num">Payments</th><th scope="col" class="num">Total received</th></tr></thead>
        <tbody>
        <?php foreach ($perHotel as $r): ?>
            <tr><td><?= e($r['name']) ?></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(money($r['total'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <h2>By payment method</h2>
    <?php if (!$perMethod): ?><p class="muted">No payments in this period.</p><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th scope="col">Method</th><th scope="col" class="num">Payments</th><th scope="col" class="num">Total received</th></tr></thead>
        <tbody>
        <?php foreach ($perMethod as $r): ?>
            <tr><td><?= e(PAYMENT_METHODS[$r['method']] ?? $r['method']) ?></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(money($r['total'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <p class="muted">Money is counted in the month it was marked as paid. Room charges are before tax and service fee.
        A booking is listed under the hotel of its first room.</p>

<?php else: ?>
    <?php extract($data); ?>
    <div class="stats">
        <div><p class="stat"><?= (int)$bookingCount ?></p><p class="muted">Bookings with check-in in this period</p></div>
        <div><p class="stat"><?= (int)$guests['guests'] ?></p><p class="muted">Guests who booked</p></div>
        <div><p class="stat"><?= (int)$guests['repeaters'] ?></p><p class="muted">Of them, booked more than once (all time)</p></div>
        <div><p class="stat"><?= (int)($accounts['new_accounts'] ?? 0) ?></p><p class="muted">New customer accounts (<?= (int)$accounts['total'] ?> in total)</p></div>
    </div>

    <?= share_table('Length of stay', $stay, ['1 night', '2 nights', '3 to 4 nights', '5 or more nights']) ?>
    <?= share_table('Booked how far ahead', $lead, ['Same day or next day', '2 to 7 days', '8 to 30 days', 'More than 30 days']) ?>
    <?= share_table('Payment method', $methods, [], true) ?>
    <?= share_table('Extras requested', $extras) ?>

    <p class="muted">Cancelled bookings are left out. Age, gender and nationality are not stored in the current database,
        so this report describes how guests book rather than who they are.</p>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
