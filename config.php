<?php
declare(strict_types=1);

/*
 * Shared settings and helpers. Every page starts with:
 *   require __DIR__ . '/config.php';
 */

// ---- Database settings
// The site picks the right set by itself: your own computer (XAMPP) or the web hosting.
$siteHost = strtolower((string)($_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? ''));
if (in_array($siteHost, ['localhost', '127.0.0.1', '::1'], true)) {
    // XAMPP on your own computer
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', 'hotel_booking_system');
    define('DB_USER', 'root');
    define('DB_PASS', '');
} else {
    // InfinityFree hosting (Client Area > MySQL Databases)
    define('DB_HOST', 'sql305.infinityfree.com');
    define('DB_NAME', 'if0_43529042_hotelbooking');
    define('DB_USER', 'if0_43529042');
    define('DB_PASS', 'QoeIhcHZrQ9r0');
}
const DB_TIME_ZONE = '+07:00';          // keeps NOW() in MySQL equal to PHP time (Vietnam)

// ---- Site settings
const CURRENCY          = 'VND';        // shown after prices
const CURRENCY_DECIMALS = 0;
const CHECKIN_TIME      = '14:00:00';
const CHECKOUT_TIME     = '12:00:00';
const MAX_NIGHTS        = 30;

// ---- Pricing shown in the price breakdown (stored in booking.tax_amount / fee_amount)
const TAX_RATE         = 0.10;          // 10% tax
const SERVICE_FEE_RATE = 0.05;          // 5% service fee

// ---- Payment
// true  = DEMO MODE: card and e-wallet payments are marked PAID straight away (no money is taken).
// false = every payment stays PENDING until a receptionist confirms it. Replace with a real gateway later.
const DEMO_GATEWAY = true;
const PAYMENT_METHODS = [
    'CARD'          => 'Credit or debit card',
    'E_WALLET'      => 'E-wallet',
    'BANK_TRANSFER' => 'Bank transfer',
];

// ---- Extra options guests can ask for (stored in extra_request.request_type)
const EXTRA_OPTIONS = ['Extra bed', 'Baby crib', 'Early check-in', 'Late check-out'];

const ROLES = ['CUSTOMER', 'RECEPTIONIST', 'ADMIN', 'MANAGER'];

date_default_timezone_set('Asia/Ho_Chi_Minh');

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

/** One shared PDO connection (uses prepared statements everywhere). */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '" . DB_TIME_ZONE . "'");
    }
    return $pdo;
}

/** Escape text before printing it in HTML. */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------- CSRF

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

// ---------------------------------------------------------------- Messages shown at the top of a page

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

// ---------------------------------------------------------------- Users, roles and access

/** The logged-in user from the session, or null for a guest. */
function current_user(): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    return [
        'id'       => (int)$_SESSION['user_id'],
        'name'     => (string)$_SESSION['full_name'],
        'role'     => (string)$_SESSION['role'],
        'hotel_id' => isset($_SESSION['hotel_id']) ? (int)$_SESSION['hotel_id'] : null,
    ];
}

/** Redirect guests to the login page, and bring them back afterwards. */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        $path  = basename((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
        $query = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
        $_SESSION['next'] = $query === '' ? $path : $path . '?' . $query;
        header('Location: login.php');
        exit;
    }
    return $user;
}

/** Only a safe, relative page name may be used as the "next" address. */
function safe_next(?string $next): string
{
    if ($next !== null && preg_match('/^[a-z_]+\.php(\?[\w=&%.\-]*)?$/i', $next)) {
        return $next;
    }
    return 'index.php';
}

/** Show a "no access" page and stop. */
function forbidden(string $message = 'You do not have access to this page.'): void
{
    http_response_code(403);
    $pageTitle = 'No access';
    include __DIR__ . '/includes/header.php';
    echo '<section class="intro"><h1>No access</h1><p>' . e($message) . '</p>'
       . '<p><a href="index.php">Back to the main page</a></p></section>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

/**
 * Staff and admin pages: the role is re-read from the database on every request,
 * so a demoted account loses access straight away.
 */
function require_role(string ...$roles): array
{
    $user = require_login();
    $stmt = db()->prepare('SELECT full_name, role, hotel_id FROM user_account WHERE user_id = ?');
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }
    $_SESSION['full_name'] = $row['full_name'];
    $_SESSION['role']      = $row['role'];
    $_SESSION['hotel_id']  = $row['hotel_id'] === null ? null : (int)$row['hotel_id'];

    if (!in_array($row['role'], $roles, true)) {
        forbidden();
    }
    return current_user();
}

// ---------------------------------------------------------------- Text, dates, money

/** Number of characters in a string (works with accented names, no mbstring needed). */
function text_length(string $value): int
{
    $count = preg_match_all('/./su', $value);
    return $count === false ? strlen($value) : $count;
}

/** Parse a YYYY-MM-DD string. Returns null if it is not a real date. */
function parse_date(string $value): ?DateTimeImmutable
{
    $date   = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        return null;
    }
    return $date;
}

/** "20 Dec 2026" from a DATETIME value. */
function fmt_date(string $dateTime): string
{
    return (new DateTimeImmutable($dateTime))->format('j M Y');
}

/** Format a price, e.g. "1,100,000 VND". */
function money(string|float|int $amount): string
{
    return number_format((float)$amount, CURRENCY_DECIMALS, '.', ',') . ' ' . CURRENCY;
}

function plural(int $n, string $one, string $many): string
{
    return $n === 1 ? "1 $one" : "$n $many";
}

/**
 * Check the dates of a stay.
 * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable, 2: ?string} check-in, check-out, error message
 */
function check_stay_dates(string $in, string $out): array
{
    $today    = new DateTimeImmutable('today');
    $checkIn  = parse_date($in);
    $checkOut = parse_date($out);

    if ($checkIn === null || $checkOut === null) {
        return [null, null, 'Choose both a check-in date and a check-out date.'];
    }
    if ($checkIn < $today) {
        return [null, null, 'Check-in cannot be in the past.'];
    }
    if ($checkOut <= $checkIn) {
        return [null, null, 'Check-out must be after check-in.'];
    }
    if ($checkIn->diff($checkOut)->days > MAX_NIGHTS) {
        return [null, null, 'You can book stays of up to ' . MAX_NIGHTS . ' nights.'];
    }
    return [$checkIn, $checkOut, null];
}

/** The stay as full date-times, matching booking.check_in / booking.check_out. */
function stay_window(DateTimeImmutable $checkIn, DateTimeImmutable $checkOut): array
{
    return [
        $checkIn->format('Y-m-d') . ' ' . CHECKIN_TIME,
        $checkOut->format('Y-m-d') . ' ' . CHECKOUT_TIME,
    ];
}

/** Price breakdown for a stay. */
function price_stay(float $nightlyRate, int $nights): array
{
    $subtotal = round($nightlyRate * $nights, CURRENCY_DECIMALS);
    $tax      = round($subtotal * TAX_RATE, CURRENCY_DECIMALS);
    $fee      = round($subtotal * SERVICE_FEE_RATE, CURRENCY_DECIMALS);
    return ['subtotal' => $subtotal, 'tax' => $tax, 'fee' => $fee, 'total' => $subtotal + $tax + $fee];
}

// ---------------------------------------------------------------- Rooms and bookings

/** True when no active booking overlaps the stay for this room. */
function room_is_free(PDO $pdo, int $roomId, string $start, string $end): bool
{
    $stmt = $pdo->prepare(
        "SELECT 1
         FROM booking_room br
         JOIN booking b ON b.booking_id = br.booking_id
         WHERE br.room_id = ?
           AND b.status IN ('PENDING', 'CONFIRMED', 'CHECKED_IN')
           AND b.check_in < ?
           AND b.check_out > ?
         LIMIT 1"
    );
    $stmt->execute([$roomId, $end, $start]);
    return $stmt->fetchColumn() === false;
}

/**
 * Run one query for many ids and group the rows by a key column.
 * Used to load rooms, payments and extras for a list of bookings in one go.
 */
function fetch_grouped(PDO $pdo, string $sqlWithIdList, array $ids, string $groupKey): array
{
    if (!$ids) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt  = $pdo->prepare(str_replace('{IDS}', $marks, $sqlWithIdList));
    $stmt->execute(array_values($ids));
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[$row[$groupKey]][] = $row;
    }
    return $out;
}

/** CSS class and label for a status value. */
function status_label(string $status): string
{
    return ucfirst(strtolower(str_replace('_', ' ', $status)));
}

function status_badge(string $status): string
{
    return '<span class="badge badge-' . e(strtolower($status)) . '">' . e(status_label($status)) . '</span>';
}

// Room picture helpers
require __DIR__ . '/includes/images.php';