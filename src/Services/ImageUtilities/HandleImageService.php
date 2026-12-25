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
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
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
     * Wall-clock budget for a single thumbnail conversion, in seconds. Kept a
     * little above the time limit set in the bundled ImageMagick configuration
     * so that ImageMagick's own limit trips first and this acts as a backstop
     * rather than cutting conversions the configuration would otherwise allow.
     */
    private const THUMBNAIL_TIMEOUT_SECONDS = 150;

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
            null,
            self::THUMBNAIL_TIMEOUT_SECONDS,
        );
    }

    /**
     * Rasterise an uploaded document into a JPEG preview thumbnail at
     * $destinationPath. Returns whether the destination file was produced.
     *
     * Runtime process failures (the binary cannot start, the deadline is
     * exceeded, or the process is signalled) are swallowed and reported as a
     * failed conversion, so callers fall back to their existing "no thumbnail
     * produced" handling — including their own temporary-file cleanup — exactly
     * as they did when this was a plain shell call. A conversion that is stopped
     * part way through, or that exits unsuccessfully, can leave a truncated
     * destination behind; it is removed before returning so callers never pick
     * up and cache a half-written preview. Success is taken from the process
     * exit status, not merely from the presence of an output file.
     *
     * The conversion needs proc_open; when the host has disabled it the Process
     * constructor would raise a LogicException before the run, so that case is
     * checked up front and reported as a failed conversion too, keeping the
     * caller's fallback and cleanup on every path.
     */
    public function generateDocumentThumbnail(string $sourcePath, string $destinationPath): bool
    {
        if (!$this->isProcessExecutionAvailable()) {
            return false;
        }

        $process = $this->buildThumbnailProcess($sourcePath, $destinationPath);
        try {
            $process->run();
        } catch (ProcessRuntimeException) {
            if (is_file($destinationPath)) {
                unlink($destinationPath);
            }
            return false;
        }

        if (!$process->isSuccessful()) {
            if (is_file($destinationPath)) {
                unlink($destinationPath);
            }
            return false;
        }

        return is_file($destinationPath);
    }

    /**
     * Rasterise an uploaded document into a JPEG preview published at
     * $destinationPath. Returns whether $destinationPath now holds a freshly
     * produced preview.
     *
     * The conversion runs against a private working file in the destination's
     * own directory and is moved into place only once it has been produced in
     * full. Because the working file is a sibling of the destination it lands
     * on the same filesystem, so the publish is an atomic rename. The
     * destination itself is never removed here: a conversion that fails cleans
     * up only its own working file, so a preview already published at the same
     * path by another request is left intact rather than being taken for a
     * leftover of this attempt.
     */
    public function publishDocumentThumbnail(string $sourcePath, string $destinationPath): bool
    {
        $workingBase = tempnam(dirname($destinationPath), 'oer');
        if ($workingBase === false) {
            return false;
        }
        $workingPath = $workingBase . '.jpg';

        try {
            if (!$this->generateDocumentThumbnail($sourcePath, $workingPath)) {
                return false;
            }

            return rename($workingPath, $destinationPath);
        } finally {
            if (is_file($workingBase)) {
                unlink($workingBase);
            }
            if (is_file($workingPath)) {
                unlink($workingPath);
            }
        }
    }

    /**
     * Write $bytes and publish them at $destinationPath atomically. Returns
     * whether $destinationPath now holds the complete payload.
     *
     * The bytes are written to a private sibling file in the destination's own
     * directory and renamed into place only once the whole payload has been
     * written, so a concurrent reader never observes a short or half-written
     * file. If the staging file cannot be created, the write is short, or the
     * rename fails, the staging file is removed and false is returned — the
     * destination is never written in place and any file already published
     * there by another request is left intact.
     */
    public function publishBytesAtomically(string $destinationPath, string $bytes): bool
    {
        $stagingPath = tempnam(dirname($destinationPath), 'oer');
        if ($stagingPath === false) {
            return false;
        }

        $written = $this->writeFile($stagingPath, $bytes);
        if ($written === strlen($bytes) && rename($stagingPath, $destinationPath)) {
            return true;
        }

        if (is_file($stagingPath)) {
            unlink($stagingPath);
        }
        return false;
    }

    /**
     * Write $bytes to $path, returning the number of bytes written or false.
     * Broken out so tests can drive a short write (as a full disk would cause)
     * without depending on the filesystem.
     */
    protected function writeFile(string $path, string $bytes): int|false
    {
        return file_put_contents($path, $bytes);
    }

    /**
     * Whether this PHP installation can launch an external process. Symfony's
     * Process relies on proc_open; broken out so callers can report a failed
     * conversion rather than letting construction throw, and so tests can drive
     * the unavailable case.
     */
    protected function isProcessExecutionAvailable(): bool
    {
        return function_exists('proc_open');
    }

    public function convertImageToPdfUseImagick($imageContent, $pdfOutPath = ''): false|string
    {
        try {
            $imagick = new Imagick();
            $imageRaw = \OpenEMR\Common\Utils\LenientBase64::decode((string) $imageContent); // Decode base64 image data (if needed)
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
     * @return string
     * @throws Exception
     */

    public function isImagickAvailable(): bool
    {
        return extension_loaded('imagick');
    }

    public function isGdAvailable(): bool
    {
        return extension_loaded('gd');
    }

    /**
     * @throws Exception
     */
    public function resizeImage($sourceImage, int|float $targetWidth, int|float $targetHeight, $doSavePath = false): string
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
        if ($targetImage === false) {
            throw new Exception('Unable to create the resized image');
        }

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
     * @return array{width: float|int, height: float|int}
     */
    private function calculateNewDimensions(int|float $targetWidth, int|float $targetHeight, int|float $aspectRatio): array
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
     * @return void
     */
    private function preserveTransparency(\GdImage $targetImage, int $imageType): void
    {
        if ($imageType == IMAGETYPE_PNG) {
            imagealphablending($targetImage, false);
            imagesavealpha($targetImage, true);
            $transparent = imagecolorallocatealpha($targetImage, 255, 255, 255, 127);
            imagefilledrectangle($targetImage, 0, 0, imagesx($targetImage), imagesy($targetImage), $transparent);
        }
    }

    private function saveImageToFile($sourceImage, \GdImage $targetImage, int $imageType): string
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

    private function getImageAsBase64(\GdImage $targetImage, int $imageType): string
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
     * @param string             $pdfPath
     * @param string             $useExt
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
