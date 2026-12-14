<?php
/**
 * Product thumbnails
 * ------------------
 * Product cards show a small 480x360 JPEG copy of each product photo instead of the full photo,
 * so shop pages download far fewer bytes and load faster (especially on phones).
 *
 *   uploads/products/abc123.png  ->  uploads/products/thumbs/abc123.jpg
 *
 * Making a thumbnail needs PHP's GD extension (enabled on most hosts). If GD is missing,
 * nothing breaks: pages simply fall back to the full-size photo.
 */

if (!function_exists('ps_thumb_path')) {
    /** Where the thumbnail of an uploaded image lives (it may not exist yet). */
    function ps_thumb_path($image)
    {
        $info = pathinfo($image);
        return $info['dirname'] . '/thumbs/' . $info['filename'] . '.jpg';
    }
}

if (!function_exists('ps_make_thumbnail')) {
    /**
     * Create (or overwrite) the thumbnail for one uploaded image.
     * The photo is scaled and centre-cropped to exactly $width x $height (same 4:3 shape as the cards).
     *
     * @param string $src  Path of the uploaded image, relative to the project root, e.g. uploads/products/x.jpg
     * @return string|false Path of the thumbnail, or false when it could not be made
     */
    function ps_make_thumbnail($src, $width = 480, $height = 360, $quality = 80)
    {
        if (!extension_loaded('gd') || !is_file($src)) {
            return false;
        }
        $info = @getimagesize($src);
        if ($info === false) {
            return false;
        }

        switch ($info[2]) {
            case IMAGETYPE_JPEG:
                $img = @imagecreatefromjpeg($src);
                break;
            case IMAGETYPE_PNG:
                $img = @imagecreatefrompng($src);
                break;
            case IMAGETYPE_GIF:
                $img = @imagecreatefromgif($src);
                break;
            case IMAGETYPE_WEBP:
                $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false;
                break;
            case IMAGETYPE_BMP:
                $img = function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($src) : false;
                break;
            default:
                $img = false; // e.g. TIFF: GD cannot read it, the full photo is used instead
        }
        if (!$img) {
            return false;
        }

        $sw = imagesx($img);
        $sh = imagesy($img);
        // Use the largest centred area of the photo that has the card's 4:3 shape
        $scale = max($width / $sw, $height / $sh);
        $cw = (int) round($width / $scale);
        $ch = (int) round($height / $scale);
        $cx = (int) (($sw - $cw) / 2);
        $cy = (int) (($sh - $ch) / 2);

        $thumb = imagecreatetruecolor($width, $height);
        // White background, so transparent PNG/GIF areas do not turn black in the JPEG
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $img, 0, 0, $cx, $cy, $width, $height, $cw, $ch);
        imageinterlace($thumb, true); // progressive JPEG: shows a preview while it downloads

        $dst = ps_thumb_path($src);
        if (!is_dir(dirname($dst))) {
            @mkdir(dirname($dst), 0755, true);
        }
        $ok = imagejpeg($thumb, $dst, $quality);
        imagedestroy($img);
        imagedestroy($thumb);
        return $ok ? $dst : false;
    }
}

if (!function_exists('ps_delete_thumbnail')) {
    /** Remove the thumbnail that belongs to an image (used when the image itself is removed). */
    function ps_delete_thumbnail($image)
    {
        if (empty($image)) {
            return;
        }
        $thumbs_dir = realpath(__DIR__ . '/../uploads/products/thumbs');
        $real = realpath(__DIR__ . '/../' . ps_thumb_path($image));
        // Only ever delete a file that really sits inside uploads/products/thumbs
        if ($thumbs_dir !== false && $real !== false && is_file($real)
            && strpos($real, $thumbs_dir . DIRECTORY_SEPARATOR) === 0) {
            @unlink($real);
        }
    }
}
