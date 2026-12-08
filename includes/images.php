<?php
declare(strict_types=1);

/*
 * Room pictures. The files live in uploads/rooms/<room_id>/ and the table
 * room_image stores their paths. Loaded by config.php.
 */

const MAX_ROOM_IMAGES  = 10;                 // pictures per room
const MAX_IMAGE_BYTES  = 8 * 1024 * 1024;    // 8 MB per upload
const MAX_IMAGE_PIXELS = 16000000;           // 16 megapixels (keeps PHP memory use safe)
const IMAGE_LARGE_PX   = 1600;               // longest side of the picture shown on the room page
const IMAGE_THUMB_PX   = 480;                // longest side of the thumbnail shown in search results

/** The site folder (the folder that holds config.php). */
function site_dir(): string
{
    return dirname(__DIR__);
}

/** True when the room_image table exists (database/upgrade_room_images.sql has been run). */
function has_room_images(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        $has = $pdo->query("SHOW TABLES LIKE 'room_image'")->fetchColumn() !== false;
    }
    return $has;
}

function gd_available(): bool
{
    return function_exists('imagecreatetruecolor') && function_exists('imagejpeg');
}

/** Only paths that look exactly like our own upload paths are ever printed or deleted. */
function image_path_ok(?string $path): bool
{
    return $path !== null && preg_match('~^uploads/rooms/\d+/[A-Za-z0-9_-]{3,80}\.(jpg|png|webp)$~', $path) === 1;
}

/**
 * Extra columns for a room query (the room table must be aliased as r):
 * the cover thumbnail, its alt text and the number of pictures.
 */
function cover_columns(bool $enabled): string
{
    if (!$enabled) {
        return 'NULL AS cover_thumb, NULL AS cover_alt, 0 AS photo_count';
    }
    $first = 'SELECT ri.%s FROM room_image ri WHERE ri.room_id = r.room_id ORDER BY ri.sort_order, ri.image_id LIMIT 1';
    return '(' . sprintf($first, 'thumb_path') . ') AS cover_thumb, '
         . '(' . sprintf($first, 'alt_text') . ') AS cover_alt, '
         . '(SELECT COUNT(*) FROM room_image ri WHERE ri.room_id = r.room_id) AS photo_count';
}

/** A thumbnail <img>, or a grey "no photo" box when the room has no picture yet. */
function thumb_html(?string $path, ?string $alt, string $fallbackAlt): string
{
    if (image_path_ok($path)) {
        $text = trim((string)$alt) !== '' ? (string)$alt : $fallbackAlt;
        return '<img class="thumb" src="' . e($path) . '" alt="' . e($text) . '" width="180" height="120" loading="lazy">';
    }
    return '<span class="thumb thumb-empty" role="img" aria-label="No photo yet">No photo yet</span>';
}

/** Scaled copy of an image whose longest side is at most $maxSide pixels. */
function resized_copy(GdImage $src, int $maxSide): GdImage
{
    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min(1.0, $maxSide / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));

    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent PNGs get a white background
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $dst;
}

/** Phone photos carry a rotation flag; apply it so the picture is the right way up. */
function fix_orientation(GdImage $img, string $file): GdImage
{
    if (!function_exists('exif_read_data')) {
        return $img;
    }
    $exif  = @exif_read_data($file);
    $angle = match ((int)($exif['Orientation'] ?? 1)) {
        3 => 180,
        6 => -90,
        8 => 90,
        default => 0,
    };
    if ($angle !== 0) {
        $rotated = imagerotate($img, $angle, 0);
        if ($rotated !== false) {
            return $rotated;
        }
    }
    return $img;
}

/**
 * Check and store one uploaded picture.
 * @param array $file one entry of $_FILES (already split per file)
 * @return array{0: ?array{file: string, thumb: string}, 1: ?string} paths on success, or an error message
 */
function save_room_image(array $file, int $roomId): array
{
    $name = (string)($file['name'] ?? 'file');

    switch ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            return [null, null];   // nothing chosen, not an error
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return [null, "$name is larger than this server allows. Try a smaller picture."];
        default:
            return [null, "$name could not be uploaded. Please try again."];
    }
    if (!is_uploaded_file((string)$file['tmp_name'])) {
        return [null, "$name was not uploaded correctly."];
    }
    if ((int)$file['size'] > MAX_IMAGE_BYTES) {
        return [null, "$name is larger than " . (MAX_IMAGE_BYTES / 1048576) . ' MB.'];
    }

    // The real file type is read from the file itself, not from its name.
    $info = @getimagesize((string)$file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if ($info === false || !isset($types[$info[2]])) {
        return [null, "$name is not a JPEG, PNG or WebP picture."];
    }
    [$width, $height] = $info;
    if ($width < 200 || $height < 150) {
        return [null, "$name is too small. Use a picture at least 200 x 150 pixels."];
    }
    if ($width * $height > MAX_IMAGE_PIXELS) {
        return [null, "$name is too large. The limit is 16 megapixels."];
    }

    $folder = site_dir() . '/uploads/rooms/' . $roomId;
    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
        return [null, 'The uploads folder cannot be created. Check the folder permissions.'];
    }

    $base   = bin2hex(random_bytes(8));
    $webDir = 'uploads/rooms/' . $roomId . '/';

    if (gd_available()) {
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg((string)$file['tmp_name']),
            IMAGETYPE_PNG  => @imagecreatefrompng((string)$file['tmp_name']),
            default        => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp((string)$file['tmp_name']) : false,
        };
        if ($src === false) {
            return [null, "$name could not be read as a picture."];
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $src = fix_orientation($src, (string)$file['tmp_name']);
        }
        // Saving a fresh JPEG also removes hidden data (location, camera details) from the original.
        $large = resized_copy($src, IMAGE_LARGE_PX);
        $thumb = resized_copy($src, IMAGE_THUMB_PX);
        $ok = imagejpeg($large, "$folder/$base.jpg", 85) && imagejpeg($thumb, "{$folder}/{$base}_thumb.jpg", 82);
        if (!$ok) {
            return [null, "$name could not be saved. Check the folder permissions."];
        }
        return [['file' => $webDir . $base . '.jpg', 'thumb' => $webDir . $base . '_thumb.jpg'], null];
    }

    // No GD extension: keep the original file (it was still checked above) and use it as its own thumbnail.
    $ext = $types[$info[2]];
    if (!move_uploaded_file((string)$file['tmp_name'], "$folder/$base.$ext")) {
        return [null, "$name could not be saved. Check the folder permissions."];
    }
    return [['file' => $webDir . $base . '.' . $ext, 'thumb' => $webDir . $base . '.' . $ext], null];
}

/** Delete picture files from disk (only paths that match our own pattern). */
function delete_image_files(string ...$paths): void
{
    foreach (array_unique($paths) as $path) {
        if (image_path_ok($path)) {
            @unlink(site_dir() . '/' . $path);
        }
    }
}
