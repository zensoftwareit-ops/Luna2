<?php

declare(strict_types=1);

namespace Luna\Service;

use RuntimeException;

/** Returns the very bytes that passed validation, never a path for a second read. */
final class FiscalEvidenceFile
{
    public static function read(string $base, string $archive, string $relativePath, string $expectedHash): array
    {
        $root = realpath($base . '/' . $archive);
        $path = realpath($base . '/' . ltrim($relativePath, '/'));
        if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)
            || !is_file($path) || !preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash)) {
            throw new RuntimeException('Il file non supera il controllo di integrità.');
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || !hash_equals($expectedHash, hash('sha256', $bytes))) {
            throw new RuntimeException('Il file non supera il controllo di integrità.');
        }
        return [$path, $bytes];
    }
}
