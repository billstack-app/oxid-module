<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use OxidEsales\Eshop\Core\Registry;

/**
 * The master pictures of articles: out/pictures/master/product/<slot>/<file>, one folder for each
 * of the columns OXPIC1 to OXPIC12, shared by all articles.
 *
 * Files are only added. The module never deletes one and never calls OXID's delete helpers
 * (PictureHandler, UtilsPic::safePictureDelete): another article may use the same file.
 */
class PictureFolder
{
    /** Names Billstack gives its files; 128 characters fit OXPIC1 to OXPIC12 (VARCHAR(128)). */
    const UPLOAD_NAME = '/\A[A-Za-z0-9][A-Za-z0-9-]{0,123}\.jpg\z/';

    /**
     * @param mixed $name
     */
    public static function isUploadName($name): bool
    {
        return is_string($name) && preg_match(self::UPLOAD_NAME, $name) === 1;
    }

    /**
     * Width, height and size of a JPEG file, or null when there is none.
     *
     * @return array|null ['width' => int, 'height' => int, 'bytes' => int]
     */
    public static function jpeg(string $path)
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? @getimagesize($path) : false;
        if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        return ['width' => $size[0], 'height' => $size[1], 'bytes' => (int) filesize($path)];
    }

    public static function notWritable(): ApiException
    {
        return new ApiException(500, 'pictures_not_writable');
    }

    /**
     * Full path of a picture; like OXID itself, only the file name of a stored value counts.
     *
     * @throws ApiException
     */
    public function path(int $slot, string $file): string
    {
        $pictures = Registry::getConfig()->getPictureDir(false);
        if (!is_string($pictures) || $pictures === '') {
            throw self::notWritable();
        }

        return rtrim($pictures, '/') . '/master/product/' . $slot . '/' . basename($file);
    }

    public function has(int $slot, string $file): bool
    {
        return is_file($this->path($slot, $file));
    }

    public function isSame(int $slot, int $otherSlot, string $file): bool
    {
        $path = $this->path($slot, $file);
        $other = $this->path($otherSlot, $file);

        return filesize($path) === filesize($other) && md5_file($path) === md5_file($other);
    }

    /**
     * @throws ApiException
     */
    public function copy(int $fromSlot, int $toSlot, string $file)
    {
        $source = $this->path($fromSlot, $file);
        $this->add($toSlot, $file, function (string $path) use ($source) {
            if (!@copy($source, $path)) {
                throw self::notWritable();
            }
        });
    }

    /**
     * Has $write fill a temporary file next to the target and renames it afterwards, so the shop
     * never shows half a picture.
     *
     * @param callable $write gets the path of the temporary file
     *
     * @throws ApiException
     */
    public function add(int $slot, string $file, callable $write)
    {
        $target = $this->path($slot, $file);
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw self::notWritable();
        }

        $temporary = $folder . '/.billstack-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $write($temporary);
            // The mode OXID gives an uploaded picture; the web server has to read it.
            @chmod($temporary, 0644);
            if (!@rename($temporary, $target)) {
                throw self::notWritable();
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
