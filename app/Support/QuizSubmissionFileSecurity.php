<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Defense-in-depth validation, payload inspection, re-encoding, and safe
 * download delivery for trainee quiz activity uploads.
 */
class QuizSubmissionFileSecurity
{
    public const MAX_FILE_BYTES = 20 * 1024 * 1024; // 20 MB

    public const MAX_IMAGE_DIMENSION = 10000;

    public const MAX_IMAGE_PIXELS = 40000000; // 40 MP decompression-bomb cap

    /** @var array<string, list<string>> */
    private const ALLOWED_MIME_MAP = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'gif' => ['image/gif'],
    ];

    /** @var list<string> */
    private const BLOCKED_SEGMENTS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'inc',
        'exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'dll', 'pif', 'reg', 'lnk',
        'sh', 'bash', 'zsh', 'csh', 'ksh', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'wsh',
        'js', 'mjs', 'cjs', 'jsx', 'ts', 'hta', 'jar', 'jsp', 'jspx', 'asp', 'aspx',
        'cgi', 'pl', 'py', 'rb', 'html', 'htm', 'xhtml', 'shtml', 'mht', 'mhtml',
        'svg', 'svgz', 'xml', 'xsl', 'xslt', 'swf', 'htaccess', 'htpasswd', 'ini', 'env', 'sql',
    ];

    public static function validationError(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return 'The uploaded file is incomplete or unreadable. Please try again.';
        }

        $originalName = (string) $file->getClientOriginalName();
        if (
            $originalName === ''
            || preg_match('/[\x00-\x1F\x7F]/', $originalName) === 1
            || str_contains($originalName, '..')
            || str_contains($originalName, '/')
            || str_contains($originalName, '\\')
        ) {
            return 'The filename contains unsafe characters. Rename the file and try again.';
        }

        $baseName = basename($originalName);
        if (str_starts_with($baseName, '.')) {
            return 'Hidden or dot-prefixed filenames are not allowed.';
        }

        $parts = explode('.', strtolower($baseName));
        if (count($parts) < 2) {
            return 'The file must have a valid PDF or image file extension.';
        }

        $extension = array_pop($parts);
        if (! array_key_exists($extension, self::ALLOWED_MIME_MAP)) {
            return 'Only PDF or image files (PDF, JPG, PNG, WEBP, GIF) are allowed.';
        }

        // Reject double-extension attacks such as shell.php.pdf or script.exe.jpg.
        foreach (array_slice($parts, 1) as $middleSegment) {
            if (in_array($middleSegment, self::BLOCKED_SEGMENTS, true)) {
                return 'Suspicious double file extensions are not allowed. Rename the file cleanly.';
            }
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath) || ! is_readable($realPath)) {
            return 'The uploaded file could not be verified on the server.';
        }

        $byteSize = filesize($realPath);
        if ($byteSize === false || $byteSize <= 0) {
            return 'The uploaded file is empty. Upload a real PDF or image.';
        }

        if ($byteSize > self::MAX_FILE_BYTES) {
            return 'The uploaded file exceeds the 20 MB maximum size.';
        }

        $detectedMime = self::detectRealMime($realPath);
        $allowedMimes = self::ALLOWED_MIME_MAP[$extension];
        if ($detectedMime === null || ! in_array($detectedMime, $allowedMimes, true)) {
            return "The file contents do not match a valid .{$extension} file.";
        }

        $contents = file_get_contents($realPath);
        if (! is_string($contents) || $contents === '') {
            return 'The uploaded file could not be read for safety inspection.';
        }

        if ($extension === 'pdf') {
            return self::validatePdfContents($contents);
        }

        return self::validateImageContents($realPath, $extension, $contents);
    }

    /**
     * Store a validated file on the private local disk using a random UUID
     * filename. Raster images are safely re-encoded via GD when supported to
     * strip metadata and trailing polyglot data.
     *
     * @return array{type: string, file_path: string, original_name: string, mime_type: string, file_size: int}
     */
    public static function store(UploadedFile $file, int $applicationId, int $quizId): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $safeExtension = $extension === 'jpeg' ? 'jpg' : $extension;
        if (! array_key_exists($safeExtension, self::ALLOWED_MIME_MAP)) {
            throw new \InvalidArgumentException('Unsupported quiz submission file type.');
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || ! is_file($realPath)) {
            throw new \RuntimeException('Uploaded file path is unavailable.');
        }

        $directory = "activity-submissions/{$applicationId}/{$quizId}";
        $storedPath = $directory.'/'.Str::uuid().'.'.$safeExtension;
        $verifiedMime = self::detectRealMime($realPath) ?? self::ALLOWED_MIME_MAP[$safeExtension][0];

        $reencoded = $safeExtension !== 'pdf'
            ? self::reencodeImage($realPath, $safeExtension)
            : null;

        if ($reencoded !== null) {
            Storage::disk('local')->put($storedPath, $reencoded);
            $storedSize = strlen($reencoded);
        } else {
            $rawBytes = file_get_contents($realPath);
            if (! is_string($rawBytes) || $rawBytes === '') {
                throw new \RuntimeException('Could not read uploaded file contents.');
            }
            Storage::disk('local')->put($storedPath, $rawBytes);
            $storedSize = strlen($rawBytes);
        }

        return [
            'type' => 'file',
            'file_path' => $storedPath,
            'original_name' => self::sanitizeOriginalName((string) $file->getClientOriginalName(), $safeExtension),
            'mime_type' => $verifiedMime,
            'file_size' => $storedSize,
        ];
    }

    /**
     * Serve a stored quiz submission file strictly as a sandboxed attachment.
     *
     * @param  array<string, mixed>  $fileMeta
     */
    public static function downloadResponse(array $fileMeta): BinaryFileResponse
    {
        $path = $fileMeta['file_path'] ?? null;
        abort_unless(
            is_string($path)
                && str_starts_with($path, 'activity-submissions/')
                && ! str_contains($path, '..')
                && ! str_contains($path, "\0")
                && Storage::disk('local')->exists($path),
            404
        );

        $filename = self::sanitizeOriginalName(
            (string) ($fileMeta['original_name'] ?? 'submission'),
            strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'bin'
        );
        $fallbackFilename = str($filename)->ascii()->replaceMatches('/[^A-Za-z0-9._-]/', '-')->toString();
        if ($fallbackFilename === '' || $fallbackFilename === '.' || $fallbackFilename === '..') {
            $fallbackFilename = 'submission.'.(strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'bin');
        }

        $diskPath = Storage::disk('local')->path($path);
        $mimeType = self::detectRealMime($diskPath)
            ?: (is_string($fileMeta['mime_type'] ?? null) ? $fileMeta['mime_type'] : 'application/octet-stream');

        return response()->file($diskPath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $filename,
                $fallbackFilename,
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    public static function sanitizeOriginalName(string $name, string $fallbackExtension): string
    {
        $clean = basename($name);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $clean) ?? '';
        $clean = trim($clean);
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return 'submission.'.$fallbackExtension;
        }

        if (mb_strlen($clean) > 180) {
            $ext = pathinfo($clean, PATHINFO_EXTENSION);
            $stem = pathinfo($clean, PATHINFO_FILENAME);
            $clean = mb_substr($stem, 0, 170).($ext !== '' ? '.'.$ext : '');
        }

        return $clean;
    }

    private static function detectRealMime(string $realPath): ?string
    {
        if (! class_exists(\finfo::class)) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($realPath);

        return is_string($mime) && $mime !== '' ? strtolower($mime) : null;
    }

    private static function validatePdfContents(string $contents): ?string
    {
        $head = ltrim(substr($contents, 0, 1024), "\xEF\xBB\xBF\r\n\t ");
        if (! str_starts_with($head, '%PDF-')) {
            return 'The uploaded PDF does not have a valid PDF file signature.';
        }

        if (self::containsEmbeddedCodePayload($contents)) {
            return 'The uploaded PDF was rejected because it contains embedded script or executable code.';
        }

        // Block active PDF operators capable of running scripts, launching
        // external commands, submitting forms, or embedding executable files.
        $dangerousPdfPatterns = [
            '/\/JavaScript\b/i',
            '/\/JS(?=[\s\(\[<\/])/i',
            '/\/Launch\b/i',
            '/\/RichMedia\b/i',
            '/\/XFA\b/i',
            '/\/SubmitForm\b/i',
            '/\/ImportData\b/i',
            '/\/GoToE\b/i',
            '/\/EmbeddedFile\b/i',
            '/javascript\s*:/i',
            '/vbscript\s*:/i',
            '/data\s*:\s*text\/html/i',
        ];

        // Decode PDF name hex escapes (e.g. /Java#53cript -> /JavaScript) so
        // obfuscated active operators cannot slip past pattern checks.
        $decodedContents = preg_replace_callback(
            '/#([0-9a-fA-F]{2})/',
            static fn (array $matches): string => chr((int) hexdec($matches[1])),
            $contents
        ) ?? $contents;

        foreach ($dangerousPdfPatterns as $pattern) {
            if (preg_match($pattern, $contents) === 1 || preg_match($pattern, $decodedContents) === 1) {
                return 'This PDF contains active scripts, embedded files, or launch actions and cannot be uploaded. Export a clean flat PDF and try again.';
            }
        }

        return null;
    }

    private static function validateImageContents(string $realPath, string $extension, string $contents): ?string
    {
        $head = substr($contents, 0, 16);
        $validMagic = match ($extension) {
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'webp' => strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP',
            default => false,
        };

        if (! $validMagic) {
            return "The uploaded image does not match a valid .{$extension} header.";
        }

        $info = @getimagesize($realPath);
        if (! is_array($info) || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0) {
            return 'The uploaded image is corrupted or unreadable.';
        }

        $expectedImageType = match ($extension) {
            'jpg', 'jpeg' => IMAGETYPE_JPEG,
            'png' => IMAGETYPE_PNG,
            'gif' => IMAGETYPE_GIF,
            'webp' => IMAGETYPE_WEBP,
            default => null,
        };

        if ($expectedImageType === null || ($info[2] ?? null) !== $expectedImageType) {
            return 'The uploaded image format does not match its file extension.';
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if (
            $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || ($width * $height) > self::MAX_IMAGE_PIXELS
        ) {
            return 'The uploaded image resolution is too large. Resize the image and try again.';
        }

        if (self::containsEmbeddedCodePayload($contents)) {
            return 'The uploaded image was rejected because it contains embedded script or executable code.';
        }

        return null;
    }

    private static function containsEmbeddedCodePayload(string $contents): bool
    {
        $patterns = [
            '/<\?php\b/i',
            '/<\?=/',
            '/<script\b/i',
            '/<\/script>/i',
            '/<!ENTITY\b/i',
            '/^#!\/(?:usr\/)?(?:s?bin|env)\//m',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function reencodeImage(string $realPath, string $extension): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        // Preserve animated GIFs rather than collapsing frames; they already
        // passed strict magic-byte, getimagesize, and payload inspection.
        if ($extension === 'gif') {
            $raw = file_get_contents($realPath);
            if (is_string($raw) && preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $raw) > 1) {
                return null;
            }
        }

        $image = match ($extension) {
            'jpg', 'jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($realPath) : false,
            'png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($realPath) : false,
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($realPath) : false,
            'gif' => function_exists('imagecreatefromgif') ? @imagecreatefromgif($realPath) : false,
            default => false,
        };

        if (! $image) {
            return null;
        }

        if (in_array($extension, ['png', 'webp'], true)) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        $ok = match ($extension) {
            'jpg', 'jpeg' => function_exists('imagejpeg') ? imagejpeg($image, null, 90) : false,
            'png' => function_exists('imagepng') ? imagepng($image, null, 6) : false,
            'webp' => function_exists('imagewebp') ? imagewebp($image, null, 88) : false,
            'gif' => function_exists('imagegif') ? imagegif($image) : false,
            default => false,
        };
        $encoded = ob_get_clean();
        imagedestroy($image);

        return ($ok && is_string($encoded) && $encoded !== '') ? $encoded : null;
    }
}
