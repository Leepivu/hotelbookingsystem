-- Adds room pictures to the database. Run this once, after schema.sql.
-- It only ADDS a new table. No existing table or column is changed.
-- The picture files live in the uploads/rooms folder; this table stores their paths.
USE hotel_booking_system;

CREATE TABLE IF NOT EXISTS room_image (
    image_id    INT AUTO_INCREMENT PRIMARY KEY,
    room_id     INT NOT NULL,
    file_path   VARCHAR(255) NOT NULL,   -- picture shown on the room page, e.g. uploads/rooms/5/ab12cd34ef56ab78.jpg
    thumb_path  VARCHAR(255) NOT NULL,   -- small version shown in search results
    alt_text    VARCHAR(255) NULL,       -- short description for screen readers
    sort_order  INT NOT NULL DEFAULT 0,  -- lowest number = cover picture, shown first
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_id) REFERENCES room(room_id) ON DELETE CASCADE
);

CREATE INDEX idx_room_image_room ON room_image(room_id, sort_order);
