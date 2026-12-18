<?php

namespace App\Validation;

/**
 * Validation of an uploaded bank statement.
 *
 * Replaces the core ext_in rule, which also requires the MIME type guessed by PHP's fileinfo to
 * match the extension: some hosts' fileinfo sees a valid xlsx as application/octet-stream and the
 * upload was rejected. The extension comes from the file name; an xlsx must also be a ZIP archive.
 * The parser checks the content anyway.
 */
class StatementFileRules
{
    public const EXTENSIONS = ['csv', 'txt', 'xlsx'];

    /** ZIP local file header, the start of every xlsx. */
    private const ZIP_SIGNATURE = "PK\x03\x04";

    /**
     * statement_file[field]
     */
    public function statement_file(?string $blank, string $field): bool
    {
        $file = service('request')->getFile($field);
        if ($file === null || ! $file->isValid()) {
            return false;
        }

        return self::isStatement($file->getTempName(), $file->getClientExtension());
    }

    public static function isStatement(string $path, string $extension): bool
    {
        $extension = strtolower($extension);
        if (! in_array($extension, self::EXTENSIONS, true)) {
            return false;
        }

        return $extension !== 'xlsx' || @file_get_contents($path, false, null, 0, 4) === self::ZIP_SIGNATURE;
    }
}
