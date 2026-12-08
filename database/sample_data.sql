-- Sample data for testing the main page. Run this after schema.sql.
USE hotel_booking_system;

INSERT INTO hotel (name, address) VALUES
('Sunrise Hotel Hanoi',   '12 Trang Tien Street, Hoan Kiem, Hanoi'),
('Sunrise Hotel Da Nang', '45 Vo Nguyen Giap Street, Son Tra, Da Nang');

INSERT INTO room_type (name, description, base_price) VALUES
('Standard',     'Queen bed, city view, 22 m2',          700000),
('Deluxe',       'King bed, private balcony, 30 m2',    1100000),
('Family suite', 'Two beds and a living area, 45 m2',   1800000);

-- hotel_id and room_type_id follow the order of the inserts above.
INSERT INTO room (hotel_id, room_type_id, room_number, status, description) VALUES
(1, 1, '101', 'AVAILABLE',   'Quiet side of the building'),
(1, 1, '102', 'AVAILABLE',   NULL),
(1, 2, '201', 'AVAILABLE',   'Corner room'),
(1, 2, '202', 'AVAILABLE',   NULL),
(1, 3, '301', 'AVAILABLE',   NULL),
(2, 1, '101', 'AVAILABLE',   NULL),
(2, 2, '201', 'AVAILABLE',   'Sea view'),
(2, 3, '301', 'MAINTENANCE', 'Closed for renovation, will not appear in searches');

-- OPTIONAL: to test that booked rooms disappear from the results, register an
-- account first (it will get user_id = 1), then run these two statements.
-- Room 101 at Sunrise Hotel Hanoi (room_id = 1) is then taken for 20-23 Dec 2026.
--
-- INSERT INTO booking (customer_id, check_in, check_out, status, subtotal, total_amount)
-- VALUES (1, '2026-12-20 14:00:00', '2026-12-23 12:00:00', 'CONFIRMED', 2100000, 2100000);
-- INSERT INTO booking_room (booking_id, room_id, price) VALUES (LAST_INSERT_ID(), 1, 700000);
