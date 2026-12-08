-- OPTIONAL demo accounts for testing and demonstrations. Run after sample_data.sql.
-- Every account uses the password:  Password123!
-- Delete these accounts before the system is used for real.
USE hotel_booking_system;

INSERT INTO user_account (hotel_id, full_name, email, password_hash, role, phone) VALUES
(NULL, 'Demo Admin',                  'admin@example.com',     '$2y$10$7QfptwBTI11.xpsTDboNuOuU/W0PLfN8HjmkWbHheAJxvC7mgAFpK', 'ADMIN',        NULL),
(1,    'Demo Receptionist (Hanoi)',   'reception@example.com', '$2y$10$7QfptwBTI11.xpsTDboNuOuU/W0PLfN8HjmkWbHheAJxvC7mgAFpK', 'RECEPTIONIST', '0901000001'),
(NULL, 'Demo Manager',                'manager@example.com',   '$2y$10$7QfptwBTI11.xpsTDboNuOuU/W0PLfN8HjmkWbHheAJxvC7mgAFpK', 'MANAGER',      NULL),
(NULL, 'Demo Customer',               'customer@example.com',  '$2y$10$7QfptwBTI11.xpsTDboNuOuU/W0PLfN8HjmkWbHheAJxvC7mgAFpK', 'CUSTOMER',     '0901000002');

-- Make an account you registered yourself into an admin instead:
-- UPDATE user_account SET role = 'ADMIN' WHERE email = 'you@example.com';
