# Hotel booking website

Customer pages (register, log in, search, book, my bookings), a front desk page for receptionists, a reports page for managers and an admin page.
PHP 8.0 or newer with MySQL or MariaDB. Tested with PHP 8.3 and MariaDB 10.11.

## Pages

| Page | Who can open it | What it does |
|---|---|---|
| `index.php` | Everyone | Search free rooms by dates and hotel, with a thumbnail for each room |
| `room.php` | Everyone | One room: picture gallery, details, price for the chosen dates and a Book button |
| `register.php`, `login.php`, `logout.php` | Everyone | Create an account, log in, log out |
| `book.php` | CUSTOMER | Price breakdown (subtotal, tax, service fee, total), extras, payment method, then saves the booking |
| `my_bookings.php` | CUSTOMER | Booking history and self-service cancellation before check-in |
| `staff.php` (Front desk) | RECEPTIONIST, ADMIN | Arrivals, in-house guests, upcoming and all bookings: confirm payment, check in, check out, cancel, mark refunded, approve extras |
| `reports.php` | MANAGER, ADMIN | Occupancy, revenue and customer reports for a chosen period and hotel |
| `admin.php` | ADMIN | Create accounts, edit name, email, phone, role and hotel of any account, manage hotels, room types and rooms, and upload room pictures |

A receptionist or manager with a hotel in `user_account.hotel_id` only sees that hotel. Admins, and managers without a hotel, see all hotels.

## Files

`config.php` (settings and helpers), `includes/` (header and footer), `assets/style.css`, `database/schema.sql` (your schema, unchanged), `database/sample_data.sql` (2 hotels, 3 room types, 8 rooms), `database/demo_users.sql` (optional demo accounts), `database/upgrade_room_images.sql` (adds the room_image table), `database/sample_images.sql` (optional placeholder pictures), `includes/images.php` (picture handling), `uploads/rooms/` (the picture files).

## Run it with XAMPP

1. Copy the `hotel_booking_site` folder into `C:\xampp\htdocs\`.
2. Start Apache and MySQL in the XAMPP control panel.
3. In phpMyAdmin import, in this order: `database/schema.sql`, `database/sample_data.sql`, `database/demo_users.sql`, `database/upgrade_room_images.sql`, `database/sample_images.sql`.
4. If your MySQL root user has a password, edit `DB_USER` and `DB_PASS` in `config.php`.
5. Open http://localhost/hotel_booking_site/

## Demo accounts (from demo_users.sql)

All use the password `Password123!`. Delete them before real use.

| Email | Role |
|---|---|
| customer@example.com | CUSTOMER |
| reception@example.com | RECEPTIONIST (Sunrise Hotel Hanoi) |
| manager@example.com | MANAGER |
| admin@example.com | ADMIN |

To make an account you registered yourself an admin: `UPDATE user_account SET role = 'ADMIN' WHERE email = 'you@example.com';`

## A good demo path

1. Customer: search 20 to 22 December 2026, press Book this room, pick Bank transfer and an extra, confirm.
2. Receptionist: open Front desk, All bookings, press Confirm payment, then approve the extra request.
3. Customer: open My bookings and see the booking is Confirmed.
4. Manager (manager@example.com): open Reports and choose the period that holds your bookings. Occupancy, revenue and customer figures appear.
5. Admin: change a user's name or email in the Users tab, create a receptionist for the Da Nang hotel, then set a room to Maintenance and search again. It disappears from the results.

## Room pictures

Pictures need one new table, `room_image`. Import `database/upgrade_room_images.sql` once. It only adds the table and changes nothing that already exists. The picture files are stored in `uploads/rooms/<room number id>/` and the table stores their paths, plus a short description and a sort order. The lowest sort order is the cover picture shown in search results.

- **Upload:** Admin, Rooms tab, press Add photos (or the number of photos) on a room. You can upload several at once, write a short description for screen readers, change the order, make a picture the cover, or delete it. A room can have up to 10 pictures.
- **What is accepted:** JPEG, PNG or WebP, up to 8 MB and 16 megapixels each. The file type is read from the file itself, not its name.
- **What happens to an upload:** it is saved again as a JPEG, one version at most 1600 pixels wide for the room page and a 480 pixel thumbnail for search results. This also removes hidden data such as camera location, fixes phone photos that are rotated, and makes sure the file really is a picture.
- **Needs the PHP GD extension** (on in XAMPP by default). Without it pictures are still stored, but exactly as uploaded and not resized, and the admin page shows a note.
- **If an upload fails** on a big picture, raise `upload_max_filesize` and `post_max_size` in php.ini (XAMPP already allows 40 MB).
- **Placeholders:** `sample_images.sql` links three simple drawings to each of the seven bookable sample rooms so you can see the pages working. They are marked "Sample picture". Replace them with real photos.
- The site still works if you have not imported the upgrade: rooms simply show "No photo yet".

## What each report shows

- **Occupancy:** room-nights sold divided by room-nights available, per hotel and per room type. A night counts as sold when the booking is confirmed, checked in or checked out.
- **Revenue:** money marked as paid in the period (by month, hotel and payment method), money refunded, and money still waiting for payment.
- **Customers:** length of stay, how far ahead guests book, payment method, extras requested, and how many guests booked more than once. Age, gender and nationality are not in the current schema, so there is no breakdown by them.

## How it works

- **Free room:** `room.status` is AVAILABLE and no booking in status PENDING, CONFIRMED or CHECKED_IN overlaps the dates (checked through `booking_room`). Cancelled and checked-out bookings do not block a room. Check-in is 14:00 and check-out 12:00 (`config.php`).
- **No double booking:** `book.php` locks the room row inside a transaction and checks availability again before saving, so two guests cannot book the same room at once. Tested with simultaneous requests.
- **Saved rows:** a booking creates one row each in `booking` (with subtotal, tax_amount, fee_amount, total_amount), `booking_room` (price = the nightly rate at booking time), `payment`, and `extra_request` for each extra chosen.
- **Booking status flow:** PENDING, then CONFIRMED, CHECKED_IN, CHECKED_OUT. A booking can be CANCELLED while PENDING or CONFIRMED. Payment status: PENDING, PAID, REFUNDED.

## Payments are a demo

`DEMO_GATEWAY` in `config.php` is `true`. Card and e-wallet payments are marked PAID straight away with a reference starting `DEMO-`, and no money is taken. Bank transfers stay PENDING until a receptionist presses Confirm payment. Set `DEMO_GATEWAY` to `false` to keep every payment PENDING. A real gateway would replace the block marked `$paidNow` in `book.php`.

Tax (10%) and service fee (5%) are set in `config.php`.

## Security notes

Passwords use `password_hash`. Every query is a prepared statement. Every form has a CSRF token. Staff and admin pages re-read the user's role from the database on each request, so a demoted account loses access immediately. For a real site, add HTTPS, a login attempt limit and email checks.
