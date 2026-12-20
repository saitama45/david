<?php

namespace App\Support;

/**
 * What one save may upload: the limits of the web server and of PHP, which refuse a request
 * before the app sees it. nginx answers its own "413 Request Entity Too Large" page, and PHP
 * silently drops what it will not take, so a page that sends many photos in one save (a
 * wastage record: one or more evidence photos per line) checks these before it posts.
 *
 * nginx's limit is `client_max_body_size` in default.conf and PHP's are written by startup.sh
 * at boot (the image's own are 2 MB a file, 8 MB a request and 20 files a request). Keep both
 * in step with the constants here; tests/Unit/Support/UploadLimitsTest.php checks them.
 */
class UploadLimits
{
    /** `client_max_body_size` in default.conf, and `post_max_size` in startup.sh. */
    public const REQUEST_MAX_MB = 100;

    /** `upload_max_filesize` in startup.sh. The pages' own rules are lower (5 MB a photo). */
    public const FILE_MAX_MB = 20;

    /** `max_file_uploads` in startup.sh. */
    public const MAX_FILES = 300;

    /** Kept free in a request for the form's own fields and the multipart wrapping. */
    private const FORM_FIELDS_BYTES = 1024 * 1024;

    /**
     * The limits in effect on this server, for a page to check a save against.
     *
     * @return array{max_files: int, max_file_bytes: int, max_request_bytes: int}
     */
    public static function forPage(?int $pageFileMaxBytes = null): array
    {
        return self::from(
            ini_get('max_file_uploads') ?: null,
            ini_get('upload_max_filesize') ?: null,
            ini_get('post_max_size') ?: null,
            $pageFileMaxBytes,
        );
    }

    /**
     * @return array{max_files: int, max_file_bytes: int, max_request_bytes: int}
     */
    public static function from(?string $maxFiles, ?string $fileMax, ?string $postMax, ?int $pageFileMaxBytes = null): array
    {
        $webServer = self::REQUEST_MAX_MB * 1024 * 1024;

        // 0 or less means PHP sets no limit of its own.
        $files = (int) $maxFiles > 0 ? (int) $maxFiles : self::MAX_FILES;
        $file = self::bytes($fileMax) ?? $webServer;
        $request = min($webServer, self::bytes($postMax) ?? $webServer);

        if ($pageFileMaxBytes !== null) {
            $file = min($file, $pageFileMaxBytes);
        }

        return [
            'max_files' => $files,
            'max_file_bytes' => min($file, $request),
            'max_request_bytes' => max($request - self::FORM_FIELDS_BYTES, 0),
        ];
    }

    /** An ini size ("8M", "1G", "512K", "2097152") in bytes; null when it sets no limit. */
    public static function bytes(?string $value): ?int
    {
        $value = trim((string) $value);

        if ($value === '' || (float) $value <= 0) {
            return null;
        }

        $number = (float) $value;

        return (int) match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
