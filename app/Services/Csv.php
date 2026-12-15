<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streamed CSV download: UTF-8 with a BOM (Excel), comma separated, fields quoted when needed. */
class Csv
{
    /** @param callable(callable(array): void): void $body receives the row writer */
    public static function download(string $filename, callable $body): StreamedResponse
    {
        return response()->streamDownload(function () use ($body) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $body(fn (array $row) => fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', ''));
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Text that a spreadsheet would run as a formula gets a leading quote; numbers (even negative, even as numeric strings) stay as they are. */
    public static function cell(mixed $v): mixed
    {
        return is_string($v) && ! is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }
}
