<?php
// image-helpers.php - Shared image-loading helpers for the PDF and Excel
// exports. Both need a logo turned into embeddable JPEG bytes (PDF via
// /Filter /DCTDecode, Excel via an xl/media/*.jpeg drawing part) - pulled
// out here once instead of duplicating the same GD normalization in both
// export-pdf.php and export-excel.php.

// Normalizes any logo format (PNG/JPEG/GIF/WEBP) to an in-memory JPEG via
// GD (already installed for this app's own image-compression feature).
// Transparency gets flattened onto white, since JPEG has no alpha channel.
// Returns ['data' => raw jpeg bytes, 'w' => px, 'h' => px] or null.
function load_logo_as_jpeg(string $absPath): ?array {
    $info = @getimagesize($absPath);
    if (!$info) return null;
    [$w, $h, $type] = $info;
    $img = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($absPath),
        IMAGETYPE_PNG => @imagecreatefrompng($absPath),
        IMAGETYPE_GIF => @imagecreatefromgif($absPath),
        IMAGETYPE_WEBP => @imagecreatefromwebp($absPath),
        default => false,
    };
    if (!$img) return null;

    $flat = imagecreatetruecolor($w, $h);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $img, 0, 0, 0, 0, $w, $h);
    imagedestroy($img);

    ob_start();
    imagejpeg($flat, null, 85);
    $data = ob_get_clean();
    imagedestroy($flat);

    return ['data' => $data, 'w' => $w, 'h' => $h];
}
