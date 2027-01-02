<?php

/**
 * library/classes/thumbnail/Thumbnail.class.php Make thumbnail file using PHP GD functions.
 *
 * version 1 - just for images.
 *
 * @package OpenEMR
 * @author  Amiel Elboim <amielel@matrix.co.il>
 * @link    https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Documents\Thumbnail;

class Thumbnail
{
    //max size of thumbnail
    const MAX_SIZE = 100;
    public $thumbnail_type = 'jpg';
    /**
     * Enable to set max size of thumbnail
     *
     * @param int $max_size
     */
    public function __construct($max_size = null)
    {
        //validate that GD extension was enabled
        if (!extension_loaded('gd')) {
            error_log('Thumbnail generator error: Missing GD extension');
            die('Abort. Thumbnail generator error : Missing GD extension');
        }

        $this->max_size = $max_size ?? self::MAX_SIZE;
    }

    /**
     * Check if system could make thumbnail for current file.
     *
     * @param string $file path to file
     * @return (boolean)
     */
    public function file_support_thumbnail($file): bool
    {

        $info = getimagesize($file);

        $type = $info['type'] ?? $info[2];
        // Check whether the server supports this file type
        return (imagetypes() & $type) !== 0;
    }

    /**
     * Create thumbnail (calculate by the size at $this->max_size)
     *
     * @param string|null $file path to file
     * @param string|null $content_file content of file (prevent to get content again)
     * @return resource|false resource of new file or false if failed.
     */
    public function create_thumbnail($file = null, $content_file = null)
    {
        $info = is_null($file) ? getimagesizefromstring($content_file) : getimagesize($file);

        if (!$info) {
            error_log("Can't open file " . errorLogEscape($file) . " for generate thumbnail");
            return false;
        }

        $width  = $info['width'] ?? $info[0];
        $height = $info['height'] ?? $info[1];

        // Calculate aspect ratio
        $wRatio = $this->max_size / $width;
        $hRatio = $this->max_size / $height;

        // Using imagecreatefromstring will automatically detect the file type
        $content_file ??= file_get_contents($file);
        $sourceImage = imagecreatefromstring($content_file);
        // Calculate a proportional width and height no larger than the max size.
        if (($width <= $this->max_size) && ($height <= $this->max_size)) {
            // Input is smaller than thumbnail, do nothing
            return $sourceImage;
        }

        if (($wRatio * $height) < $this->max_size) {
            // Image is horizontal
            $tHeight = ceil($wRatio * $height);
            $tWidth  = $this->max_size;
        } else {
            // Image is vertical
            $tWidth  = ceil($hRatio * $width);
            $tHeight = $this->max_size;
        }

        $thumb = imagecreatetruecolor($tWidth, $tHeight);

        if ($sourceImage === false) {
            // Could not load image
            return false;
        }

        // Copy resampled makes a smooth thumbnail
        imagecopyresampled($thumb, $sourceImage, 0, 0, 0, 0, $tWidth, $tHeight, $width, $height);
        imagedestroy($sourceImage);

        return $thumb;
    }

    /**
     * Save the image to a file. Type is determined from the extension.
     *
     * @param resource $resource_file file resource from create_thumbnail()
     * @param string $fileName file name (pull path with wanted name)
     * @param int $quality quality for 'jpeg' type
     * @return bool
     */
    public function image_to_file($resource_file, $fileName, $quality = 80): bool
    {
        if (!$resource_file || file_exists($fileName)) {
            return false;
        }

        return $this->create_file($resource_file, $fileName, $quality);
    }

    /**
     * Return content file. Type is determined from the extension.
     *
     * @param resource $resource_file file resource from create_thumbnail()
     * @return string content file
     */
    public function get_string_file($resource_file)
    {
        ob_start();
        $this->create_file($resource_file);
        $image_string = ob_get_contents();
        ob_end_clean();
        return $image_string;
    }

    /**
     * Create new file from resource file with GD functions.
     *
     * @param resource $image_resource file resource from create_thumbnail()
     * @param string|null $file_name file name for saving (full path with wanted name)
     * @param int $quality quality for 'jpeg' type
     * @return bool true on success, false on failure
     */
    private function create_file($image_resource, $file_name = null, $quality = 80): bool
    {
        return match ($this->thumbnail_type) {
            'gif' => imagegif($image_resource, $file_name),
            'jpg', 'jpeg' => imagejpeg($image_resource, $file_name, $quality),
            'png' => imagepng($image_resource, $file_name),
            'bmp' => imagewbmp($image_resource, $file_name),
            default => false
        };
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Thumbnail::class, 'Thumbnail');
