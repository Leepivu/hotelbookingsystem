-- Sample (placeholder) pictures for the 7 bookable sample rooms. Run after upgrade_room_images.sql and sample_data.sql.
-- They are simple drawings. Replace them with real photos from Admin > Rooms > Photos.
USE hotel_booking_system;

INSERT INTO room_image (room_id, file_path, thumb_path, alt_text, sort_order) VALUES
(1, 'uploads/rooms/1/sample-1.jpg', 'uploads/rooms/1/sample-1_thumb.jpg', 'Standard room 101, sample picture: bedroom', 1),
(1, 'uploads/rooms/1/sample-2.jpg', 'uploads/rooms/1/sample-2_thumb.jpg', 'Standard room 101, sample picture: desk and wardrobe', 2),
(1, 'uploads/rooms/1/sample-3.jpg', 'uploads/rooms/1/sample-3_thumb.jpg', 'Standard room 101, sample picture: bathroom', 3),
(2, 'uploads/rooms/2/sample-1.jpg', 'uploads/rooms/2/sample-1_thumb.jpg', 'Standard room 102, sample picture: bedroom', 1),
(2, 'uploads/rooms/2/sample-2.jpg', 'uploads/rooms/2/sample-2_thumb.jpg', 'Standard room 102, sample picture: desk and wardrobe', 2),
(2, 'uploads/rooms/2/sample-3.jpg', 'uploads/rooms/2/sample-3_thumb.jpg', 'Standard room 102, sample picture: bathroom', 3),
(3, 'uploads/rooms/3/sample-1.jpg', 'uploads/rooms/3/sample-1_thumb.jpg', 'Deluxe room 201, sample picture: bedroom', 1),
(3, 'uploads/rooms/3/sample-2.jpg', 'uploads/rooms/3/sample-2_thumb.jpg', 'Deluxe room 201, sample picture: desk and wardrobe', 2),
(3, 'uploads/rooms/3/sample-3.jpg', 'uploads/rooms/3/sample-3_thumb.jpg', 'Deluxe room 201, sample picture: bathroom', 3),
(4, 'uploads/rooms/4/sample-1.jpg', 'uploads/rooms/4/sample-1_thumb.jpg', 'Deluxe room 202, sample picture: bedroom', 1),
(4, 'uploads/rooms/4/sample-2.jpg', 'uploads/rooms/4/sample-2_thumb.jpg', 'Deluxe room 202, sample picture: desk and wardrobe', 2),
(4, 'uploads/rooms/4/sample-3.jpg', 'uploads/rooms/4/sample-3_thumb.jpg', 'Deluxe room 202, sample picture: bathroom', 3),
(5, 'uploads/rooms/5/sample-1.jpg', 'uploads/rooms/5/sample-1_thumb.jpg', 'Family suite room 301, sample picture: bedroom', 1),
(5, 'uploads/rooms/5/sample-2.jpg', 'uploads/rooms/5/sample-2_thumb.jpg', 'Family suite room 301, sample picture: desk and wardrobe', 2),
(5, 'uploads/rooms/5/sample-3.jpg', 'uploads/rooms/5/sample-3_thumb.jpg', 'Family suite room 301, sample picture: bathroom', 3),
(6, 'uploads/rooms/6/sample-1.jpg', 'uploads/rooms/6/sample-1_thumb.jpg', 'Standard room 101, sample picture: bedroom', 1),
(6, 'uploads/rooms/6/sample-2.jpg', 'uploads/rooms/6/sample-2_thumb.jpg', 'Standard room 101, sample picture: desk and wardrobe', 2),
(6, 'uploads/rooms/6/sample-3.jpg', 'uploads/rooms/6/sample-3_thumb.jpg', 'Standard room 101, sample picture: bathroom', 3),
(7, 'uploads/rooms/7/sample-1.jpg', 'uploads/rooms/7/sample-1_thumb.jpg', 'Deluxe room 201, sample picture: bedroom', 1),
(7, 'uploads/rooms/7/sample-2.jpg', 'uploads/rooms/7/sample-2_thumb.jpg', 'Deluxe room 201, sample picture: desk and wardrobe', 2),
(7, 'uploads/rooms/7/sample-3.jpg', 'uploads/rooms/7/sample-3_thumb.jpg', 'Deluxe room 201, sample picture: bathroom', 3);
