<?php

namespace App\Support;

use FilesystemIterator;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Options as XlsxReaderOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Options as XlsxWriterOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Shared spreadsheet helpers: the formula-character check for text input, and private temp files for XLSX exports.
 */
class Spreadsheet
{
    /**
     * Determine whether a cell value starts with a disallowed spreadsheet formula character ('=' or '@') or control character.
     */
    public static function startsWithDisallowedFormulaCharacter(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (in_array($value[0], ["\t", "\r", "\n"], true)) {
            return true;
        }

        $trimmed = ltrim($value);

        return $trimmed !== '' && ($trimmed[0] === '=' || $trimmed[0] === '@');
    }

    /**
     * Get the private temporary directory used for generated spreadsheets.
     */
    public static function tempDirectory(): string
    {
        $configured = config('schools.temp_path');

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '\\/');
        }

        return storage_path('app/private/tmp');
    }

    /**
     * Ensure the private spreadsheet temp directory exists and return its path.
     *
     * @return non-empty-string
     */
    public static function ensureTempDirectory(): string
    {
        $directory = self::tempDirectory();

        if ($directory === '') {
            throw new RuntimeException('Temporary spreadsheet directory path cannot be empty.');
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        return $directory;
    }

    /**
     * Allocate a unique .xlsx temporary file path inside storage/app/private/tmp.
     */
    public static function allocateTempXlsxPath(string $prefix): string
    {
        $directory = self::ensureTempDirectory();

        return $directory.DIRECTORY_SEPARATOR."{$prefix}-".Str::ulid().'.xlsx';
    }

    /**
     * Open an OpenSpout XLSX writer whose internal scratch folder stays in storage/app/private/tmp.
     */
    public static function openXlsxWriter(string $filePath, ?string $sheetName = null): XlsxWriter
    {
        $writer = new XlsxWriter(new XlsxWriterOptions(tempFolder: self::ensureTempDirectory()));
        $writer->openToFile($filePath);

        if ($sheetName !== null) {
            $writer->getCurrentSheet()->setName($sheetName);
        }

        return $writer;
    }

    /**
     * Open an OpenSpout XLSX reader whose internal scratch folder stays in storage/app/private/tmp.
     */
    public static function openXlsxReader(string $filePath): XlsxReader
    {
        $reader = new XlsxReader(new XlsxReaderOptions(tempFolder: self::ensureTempDirectory()));
        $reader->open($filePath);

        return $reader;
    }

    /**
     * Delete leftover temporary spreadsheets and empty subdirectories inside storage/app/private/tmp older than the given age in seconds.
     */
    public static function pruneExpiredTempFiles(int $maxAgeSeconds = 3600): int
    {
        $directory = self::tempDirectory();

        if (! is_dir($directory)) {
            return 0;
        }

        $cutoff = time() - $maxAgeSeconds;
        $deleted = 0;

        /** @var array<string, int> $initialDirMtimes */
        $initialDirMtimes = [];

        $scanIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($scanIterator as $item) {
            if ($item->isDir()) {
                $mtime = filemtime($item->getPathname());

                if ($mtime !== false) {
                    $initialDirMtimes[$item->getPathname()] = $mtime;
                }
            }
        }

        $pruneIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($pruneIterator as $item) {
            if ($item->getFilename() === '.gitignore') {
                continue;
            }

            $path = $item->getPathname();

            if ($item->isDir()) {
                $mtime = $initialDirMtimes[$path] ?? filemtime($path);

                if ($mtime !== false && $mtime < $cutoff) {
                    $entries = @scandir($path);

                    if (is_array($entries) && count($entries) <= 2 && @rmdir($path)) {
                        $deleted++;
                    }
                }

                continue;
            }

            if ($item->isFile() || $item->isLink()) {
                $mtime = filemtime($path);

                if ($mtime !== false && $mtime < $cutoff && @unlink($path)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }
}
