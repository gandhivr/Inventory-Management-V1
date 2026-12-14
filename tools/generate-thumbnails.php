<?php
/**
 * Create the small card thumbnails (uploads/products/thumbs/*.jpg) for every product image.
 *
 * Run from the project folder (needs PHP's GD extension):
 *     php tools/generate-thumbnails.php          (only images that have no thumbnail yet)
 *     php tools/generate-thumbnails.php --force  (re-create all thumbnails)
 *
 * New uploads get their thumbnail automatically; this tool is for images that already exist.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This tool can only be run from the command line.\n");
}

chdir(__DIR__ . '/..'); // image paths in the database are relative to the project root
require_once 'includes/thumbnail.php';

if (!extension_loaded('gd')) {
    exit("PHP's GD extension is not enabled, so thumbnails cannot be made.\n"
        . "Enable it in php.ini (remove the ; in front of extension=gd) and run this again.\n");
}

$force = in_array('--force', $argv, true);
$made = $skipped = $failed = 0;

foreach (glob('uploads/products/*.*') as $image) {
    if (!is_file($image)) {
        continue;
    }
    if (!$force && is_file(ps_thumb_path($image))) {
        $skipped++;
        continue;
    }
    if (ps_make_thumbnail($image)) {
        $made++;
    } else {
        $failed++;
        echo "  could not make a thumbnail for $image (unsupported or damaged file; the full image will be used)\n";
    }
}

echo "Thumbnails made: $made, already there: $skipped, failed: $failed\n";
