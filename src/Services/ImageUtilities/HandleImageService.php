<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\ImageUtilities;

use Exception;
use Imagick;
use ImagickException;
use Symfony\Component\Process\Process;

class HandleImageService
{
    /**
     * Density, resize and append arguments used when rasterising an uploaded
     * document into a preview thumbnail.
     */
    private const THUMBNAIL_DENSITY = '200';
    private const THUMBNAIL_RESIZE = '850';

    /**
     * Directory holding the ImageMagick configuration (policy.xml) that scopes
     * the coders, delegates and file access available during thumbnailing.
     */
    public function getImageMagickConfigPath(): string
    {
        return __DIR__ . '/Resources';
    }

    /**
     * Build the `convert` invocation that rasterises $sourcePath into a JPEG
     * thumbnail at $destinationPath. The process runs with MAGICK_CONFIGURE_PATH
     * pointed at the bundled configuration so ImageMagick loads the restrictive
     * policy rather than relying on whatever the host happens to ship.
     *
     * Arguments are passed as a list (no shell), so the paths need no manual
     * quoting.
     */
    public function buildThumbnailProcess(string $sourcePath, string $destinationPath): Process
    {
        return new Process(
            [
                'convert',
                '-density',
                self::THUMBNAIL_DENSITY,
                $sourcePath,
                '-append',
                '-resize',
                self::THUMBNAIL_RESIZE,
                $destinationPath,
            ],
            null,
            ['MAGICK_CONFIGURE_PATH' => $this->getImageMagickConfigPath()],
        );
    }

    /**
     * Rasterise an uploaded document into a JPEG preview thumbnail at
     * $destinationPath. Returns whether the destination file was produced.
     */
    public function generateDocumentThumbnail(string $sourcePath, string $destinationPath): bool
    {
        $process = $this->buildThumbnailProcess($sourcePath, $destinationPath);
        $process->run();

        return is_file($destinationPath);
    }

    /**
     * @param $imageContent
     * @param $pdfOutPath
     * @return false|string
     */
    public function convertImageToPdfUseImagick($imageContent, $pdfOutPath = ''): false|string
    {
        try {
            $imagick = new Imagick();
            $imageRaw = base64_decode((string) $imageContent); // Decode base64 image data (if needed)
            $imagick->readImageBlob($imageRaw); // Load image using Imagick from binary data
            $imagick->setFirstIterator(); // Set iterator to first page
            $imagick->setImageFormat('pdf');
            $pdfContent = $imagick->getImagesBlob();
        } catch (ImagickException $e) {
            // Handle Imagick-related exceptions
            error_log('Imagick error: ' . text($e->getMessage()));
            return false;
        } catch (\Throwable $e) {
            // Handle other exceptions
            error_log('Error: ' . text($e->getMessage()));
            return false;
        } finally {
            // Clean up Imagick resources
            if (isset($imagick)) {
                $imagick->clear();
                $imagick->destroy();
            }
        }

        if ($pdfOutPath) {
            // Write the PDF content to a file if $pdfOutPath is provided
            file_put_contents($pdfOutPath, $pdfContent);
            return true; // Return true if PDF is successfully written to file
        }
        // Return the PDF content as a string if $pdfOutPath is empty
        return $pdfContent;
    }

    /**
     * Resize Example:
     * $control = new HandleImageService();
     * $sourceImage = 'C:\xampp\htdocs\openemr\public\images\balloons-154949_960_720.png';
     * $resizedImage = $control->resizeImage($sourceImage, 200, 200);
     *
     * @param $sourceImage
     * @param $targetWidth
     * @param $targetHeight
     * @return string
     * @throws Exception
     */

    public function isImagickAvailable(): bool
    {
        return extension_loaded('imagick');
    }

    /**
     * @return bool
     */
    public function isGdAvailable(): bool
    {
        return extension_loaded('gd');
    }

    /**
     * @param $sourceImage
     * @param $targetWidth
     * @param $targetHeight
     * @param $doSavePath
     * @return string
     * @throws Exception
     */
    public function resizeImage($sourceImage, $targetWidth, $targetHeight, $doSavePath = false): string
    {
        // Get image type and size from the source image
        $imageInfo = getimagesize($sourceImage);
        $imageType = $imageInfo[2];

        // Load the source image based on its type
        $sourceImageResource = match ($imageType) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($sourceImage),
            IMAGETYPE_PNG => imagecreatefrompng($sourceImage),
            default => throw new Exception('Unsupported image type'),
        };

        // Calculate the aspect ratio of image
        $originalWidth = $imageInfo[0];
        $originalHeight = $imageInfo[1];
        $aspectRatio = $originalWidth / $originalHeight;

        // Preserve aspect ratio
        $newDimensions = $this->calculateNewDimensions($targetWidth, $targetHeight, $aspectRatio);
        $newWidth = $newDimensions['width'];
        $newHeight = $newDimensions['height'];

        // Create a new empty image with the target dimensions
        $targetImage = imagecreatetruecolor($newWidth, $newHeight);

        // Preserve transparency for PNG images
        $this->preserveTransparency($targetImage, $imageType);

        // Resize the source image to the target dimensions
        imagecopyresampled($targetImage, $sourceImageResource, 0, 0, 0, 0, $newWidth, $newHeight, $originalWidth, $originalHeight);

        // Output processing
        if ($doSavePath) {
            $outputImage = $this->saveImageToFile($sourceImage, $targetImage, $imageType);
        } else {
            $outputImage = $this->getImageAsBase64($targetImage, $imageType);
        }

        // Free up memory
        imagedestroy($targetImage);
        imagedestroy($sourceImageResource);

        return $outputImage;
    }

    /**
     * @param $targetWidth
     * @param $targetHeight
     * @param $aspectRatio
     * @return array|float[]|int[]
     */
    private function calculateNewDimensions($targetWidth, $targetHeight, $aspectRatio): array
    {
        if ($targetWidth / $targetHeight > $aspectRatio) {
            $newWidth = $targetHeight * $aspectRatio;
            $newHeight = $targetHeight;
        } else {
            $newWidth = $targetWidth;
            $newHeight = $targetWidth / $aspectRatio;
        }
        return ['width' => $newWidth, 'height' => $newHeight];
    }

    /**
     * @param $targetImage
     * @param $imageType
     * @return void
     */
    private function preserveTransparency($targetImage, $imageType)
    {
        if ($imageType == IMAGETYPE_PNG) {
            imagealphablending($targetImage, false);
            imagesavealpha($targetImage, true);
            $transparent = imagecolorallocatealpha($targetImage, 255, 255, 255, 127);
            imagefilledrectangle($targetImage, 0, 0, imagesx($targetImage), imagesy($targetImage), $transparent);
        }
    }

    /**
     * @param $sourceImage
     * @param $targetImage
     * @param $imageType
     * @return string
     */
    private function saveImageToFile($sourceImage, $targetImage, $imageType): string
    {
        $base = pathinfo((string) $sourceImage, PATHINFO_FILENAME);
        $outputImage = $base . '_resized' . ($imageType == IMAGETYPE_PNG ? '.png' : '.jpg');

        match ($imageType) {
            IMAGETYPE_JPEG => imagejpeg($targetImage, $outputImage, 90),
            IMAGETYPE_PNG => imagepng($targetImage, $outputImage),
            default => $outputImage,
        };
        return $outputImage;
    }

    /**
     * @param $targetImage
     * @param $imageType
     * @return string
     */
    private function getImageAsBase64($targetImage, $imageType): string
    {
        ob_start();
        switch ($imageType) {
            case IMAGETYPE_JPEG:
                imagejpeg($targetImage, null, 90); // 90 is the quality level
                break;
            case IMAGETYPE_PNG:
                imagepng($targetImage);
                break;
        }
        $imageData = ob_get_contents();
        ob_end_clean();
        return 'data:image/' . ($imageType == IMAGETYPE_PNG ? 'png' : 'jpeg') . ';base64,' . base64_encode($imageData);
    }


    /**
     * @param                    $imageData
     * @param string             $pdfPath
     * @param string             $useExt
     * @return false|string
     * @throws Exception
     */
    public function convertImageToPdf($imageData, $pdfPath = '', $useExt = 'imagick'): false|string
    {
        $content = '';

        $imageContent = is_file($imageData) ? file_get_contents($imageData) : $imageData;
        // Check for extension availability
        $usingImagick =  $this->isImagickAvailable() && $useExt === 'imagick';
        $usingGd =  $this->isGdAvailable() && $useExt === 'gd' && !$usingImagick;

        if (!$usingImagick && !$usingGd) {
            return false; // todo Could provide an alternative method but JS will pick this up
        }

        try {
            if ($usingImagick) {
                $content = $this->convertImageToPdfUseImagick($imageContent, $pdfPath);
            } elseif ($usingGd) {
                // Implement GD conversion or provide a message if not yet implemented
                $content = false; // Placeholder for actual GD implementation
                error_log('GD based conversion not implemented.');
            }
        } catch (\Throwable $e) {
            error_log('Error converting image to PDF using ' . ($usingImagick ? 'Imagick' : 'GD') . ': ' . text($e->getMessage()));
            return false;
        }

        return $content;
    }
}
