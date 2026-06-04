<?php

declare(strict_types=1);

require_once __DIR__ . '/uuid.php';

function womgo_uploads_base_dir(): string
{
    return dirname(__DIR__) . '/uploads';
}

function womgo_uploads_ensure_dir(string $absDir): void
{
    if (is_dir($absDir)) {
        return;
    }
    if (!mkdir($absDir, 0755, true) && !is_dir($absDir)) {
        throw new RuntimeException('Could not create upload directory.');
    }
}

function womgo_upload_safe_name(string $name): string
{
    $n = trim($name);
    if ($n === '') {
        return 'file';
    }
    // Remove path segments and control chars.
    $n = str_replace(["\0", "\r", "\n"], '', $n);
    $n = basename($n);
    // Replace odd characters with underscore.
    $n = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $n) ?? 'file';
    $n = trim($n);
    if ($n === '' || $n === '.' || $n === '..') {
        return 'file';
    }
    if (strlen($n) > 180) {
        $n = substr($n, -180);
    }
    return $n;
}

/**
 * Store an uploaded file under uploads/$subdir.
 *
 * @return array{rel_path:string, original_name:string, mime:?string, size:?int}
 */
function womgo_store_uploaded_file(array $file, string $subdir): array
{
    if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload failed.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Upload did not pass validation.');
    }

    $orig = womgo_upload_safe_name((string) ($file['name'] ?? 'file'));
    $size = isset($file['size']) ? (int) $file['size'] : null;
    if ($size !== null && $size < 0) {
        $size = null;
    }

    $mime = null;
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if (is_resource($fi) || $fi instanceof finfo) {
            $det = finfo_file($fi, $tmp);
            if (is_string($det) && $det !== '') {
                $mime = $det;
            }
            if (is_resource($fi)) {
                finfo_close($fi);
            }
        }
    }

    $base = womgo_uploads_base_dir();
    $subdir = trim($subdir, '/');
    $absDir = $base . ($subdir !== '' ? ('/' . $subdir) : '');
    womgo_uploads_ensure_dir($absDir);

    $ext = '';
    $dot = strrpos($orig, '.');
    if ($dot !== false && $dot > 0 && $dot < strlen($orig) - 1) {
        $ext = substr($orig, $dot);
        if (strlen($ext) > 16) {
            $ext = '';
        }
    }

    $stored = womgo_uuid_v4() . $ext;
    $absPath = $absDir . '/' . $stored;
    if (!move_uploaded_file($tmp, $absPath)) {
        throw new RuntimeException('Could not save uploaded file.');
    }
    @chmod($absPath, 0644);

    $rel = 'uploads/' . ($subdir !== '' ? ($subdir . '/') : '') . $stored;

    return [
        'rel_path' => $rel,
        'original_name' => $orig,
        'mime' => $mime,
        'size' => $size,
    ];
}

const WOMGO_TRIP_COVER_MAX_WIDTH = 1024;

/**
 * Store a trip cover image, scaled to at most WOMGO_TRIP_COVER_MAX_WIDTH px wide.
 *
 * @return array{rel_path:string, original_name:string, mime:?string, size:?int}
 */
function womgo_store_trip_cover_image(array $file): array
{
    $stored = womgo_store_uploaded_file($file, 'trip-images');
    $absPath = dirname(__DIR__) . '/' . $stored['rel_path'];
    $scaled = womgo_scale_image_file_to_max_width($absPath, WOMGO_TRIP_COVER_MAX_WIDTH);
    if ($scaled !== null) {
        if (array_key_exists('mime', $scaled)) {
            $stored['mime'] = $scaled['mime'];
        }
        if (array_key_exists('size', $scaled)) {
            $stored['size'] = $scaled['size'];
        }
    }

    return $stored;
}

/**
 * Scale an image file in place when wider than $maxWidth (GD). Returns new mime/size, or null if unchanged.
 *
 * @return array{mime:?string,size:?int}|null
 */
function womgo_scale_image_file_to_max_width(string $absPath, int $maxWidth): ?array
{
    if ($maxWidth < 1 || !is_file($absPath) || !function_exists('imagecreatefromjpeg')) {
        return null;
    }

    $info = @getimagesize($absPath);
    if ($info === false) {
        return null;
    }

    $width = (int) $info[0];
    $height = (int) $info[1];
    if ($width <= $maxWidth || $width < 1 || $height < 1) {
        return null;
    }

    $type = (int) $info[2];
    $src = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($absPath),
        IMAGETYPE_PNG => @imagecreatefrompng($absPath),
        IMAGETYPE_GIF => @imagecreatefromgif($absPath),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($absPath) : false,
        default => false,
    };
    if ($src === false) {
        return null;
    }

    $newWidth = $maxWidth;
    $newHeight = (int) round($height * ($maxWidth / $width));
    $dst = imagecreatetruecolor($newWidth, $newHeight);
    if ($dst === false) {
        imagedestroy($src);

        return null;
    }

    if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($dst, 0, 0, $newWidth, $newHeight, $transparent);
        }
    }

    if (!imagecopyresampled($dst, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height)) {
        imagedestroy($src);
        imagedestroy($dst);

        return null;
    }
    imagedestroy($src);

    $saved = match ($type) {
        IMAGETYPE_JPEG => imagejpeg($dst, $absPath, 85),
        IMAGETYPE_PNG => imagepng($dst, $absPath, 6),
        IMAGETYPE_GIF => imagegif($dst, $absPath),
        IMAGETYPE_WEBP => function_exists('imagewebp') ? imagewebp($dst, $absPath, 85) : false,
        default => false,
    };
    imagedestroy($dst);

    if (!$saved) {
        return null;
    }

    @chmod($absPath, 0644);

    $mime = match ($type) {
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_GIF => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
        default => null,
    };
    $fileSize = filesize($absPath);

    return [
        'mime' => $mime,
        'size' => $fileSize !== false ? (int) $fileSize : null,
    ];
}

function womgo_unlink_upload_rel_path(string $relPath): void
{
    $relPath = ltrim($relPath, '/');
    if (!str_starts_with($relPath, 'uploads/')) {
        return;
    }
    $abs = dirname(__DIR__) . '/' . $relPath;
    if (is_file($abs)) {
        @unlink($abs);
    }
}

/**
 * Compute a new display name for an attachment when a user renames it.
 * Sanitizes the requested name and preserves the original file extension so
 * downloads / inline previews keep working. Returns null if the request is
 * empty or unchanged.
 */
function womgo_attachment_renamed_display_name(string $currentName, string $requestedName): ?string
{
    $requested = trim($requestedName);
    if ($requested === '') {
        return null;
    }

    // Strip any path segments / control chars and odd characters.
    $clean = womgo_upload_safe_name($requested);

    // Preserve the original extension if the new name dropped it.
    $origExt = '';
    $dot = strrpos($currentName, '.');
    if ($dot !== false && $dot > 0 && $dot < strlen($currentName) - 1) {
        $origExt = strtolower(substr($currentName, $dot));
    }
    if ($origExt !== '') {
        $cleanLower = strtolower($clean);
        if (substr($cleanLower, -strlen($origExt)) !== $origExt) {
            $clean .= $origExt;
        }
    }

    if ($clean === $currentName) {
        return null;
    }

    return mb_substr($clean, 0, 255);
}

function womgo_guess_mime_from_filename(?string $filename): ?string
{
    $name = strtolower(trim((string) $filename));
    if ($name === '') {
        return null;
    }
    $dot = strrpos($name, '.');
    if ($dot === false || $dot >= strlen($name) - 1) {
        return null;
    }
    $ext = substr($name, $dot + 1);

    return match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'html', 'htm' => 'text/html',
        'csv' => 'text/csv',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        default => null,
    };
}

function womgo_attachment_resolved_mime(?string $mime, ?string $filename = null): string
{
    $mime = strtolower(trim((string) $mime));
    if ($mime === '' || $mime === 'application/octet-stream') {
        $guessed = womgo_guess_mime_from_filename($filename);
        if ($guessed !== null) {
            return $guessed;
        }

        return '';
    }

    return $mime;
}

/**
 * How an attachment should open in the browser UI.
 *
 * @return 'image'|'browser'|'download'
 */
function womgo_attachment_view_kind(?string $mime, ?string $filename = null): string
{
    $mime = womgo_attachment_resolved_mime($mime, $filename);
    if ($mime !== '' && str_starts_with($mime, 'image/')) {
        return 'image';
    }
    if ($mime === 'application/pdf'
        || str_starts_with($mime, 'text/')
        || str_starts_with($mime, 'video/')
        || str_starts_with($mime, 'audio/')) {
        return 'browser';
    }

    return 'download';
}

/**
 * @return array{kind:'image'|'browser'|'download',inline:bool,target_blank:bool}
 */
function womgo_attachment_view_meta(?string $mime, ?string $filename = null): array
{
    $kind = womgo_attachment_view_kind($mime, $filename);

    return [
        'kind' => $kind,
        'inline' => $kind !== 'download',
        'target_blank' => $kind === 'browser',
    ];
}

