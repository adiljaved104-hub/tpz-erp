<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class WorkspaceCsvDownload
{
    public static function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[\x00-\x20]*[=+@-]/u', $value) ? "'".$value : $value;
    }

    /** Callers supply only their currently authorized, filtered page. */
    public static function make(string $filename, array $columns, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $rows): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            foreach ([$columns, ...$rows] as $row) {
                fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '');
            }
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
