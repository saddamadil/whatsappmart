<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\ContactExportController;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a CSV download with a UTF-8 BOM (Excel) and spreadsheet-formula neutralizing. */
final class Csv
{
    /** @param callable(callable(array): void): void $rows receives a writer to call once per row */
    public static function download(string $filename, array $header, callable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            DB::connection()->disableQueryLog();
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, escape: '');
            $rows(function (array $row) use ($out) {
                fputcsv($out, array_map([ContactExportController::class, 'safe'], $row), escape: '');
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
