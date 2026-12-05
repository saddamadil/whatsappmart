<?php

namespace App\Services\Contacts;

use DateTimeInterface;
use Generator;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Streams CSV/XLSX rows one at a time (constant memory, safe for 100k+ rows).
 * Row 1 is the header row; data rows are numbered from 1, so data row N is line N+1 in the file.
 */
class SpreadsheetReader
{
    /** @return Generator<int, array{0: int, 1: list<string>}> [data row number, cells as strings] */
    public function rows(string $path, string $type, int $afterRow = 0): Generator
    {
        $reader = $this->open($path, $type);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $n = -1;
                foreach ($sheet->getRowIterator() as $row) {
                    $n++;
                    if ($n === 0 || $n <= $afterRow) {
                        continue;
                    }
                    $cells = array_map([$this, 'cell'], $row->toArray());
                    if (implode('', $cells) === '') {
                        continue; // blank line
                    }
                    yield [$n, $cells];
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
    }

    /** @return list<string> */
    public function headers(string $path, string $type): array
    {
        $reader = $this->open($path, $type);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    return array_map(fn ($c) => trim($this->cell($c)), $row->toArray());
                }
            }

            return [];
        } finally {
            $reader->close();
        }
    }

    public function count(string $path, string $type): int
    {
        $n = 0;
        foreach ($this->rows($path, $type) as $_) {
            $n++;
        }

        return $n;
    }

    private function open(string $path, string $type): CsvReader|XlsxReader
    {
        // Empty rows are kept by the reader (and skipped by us) so row numbers match the spreadsheet.
        if ($type === 'xlsx') {
            $options = new XlsxOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new XlsxReader($options);
        } else {
            $options = new CsvOptions;
            $options->FIELD_DELIMITER = $this->sniffDelimiter($path);
            $options->ENCODING = $this->sniffEncoding($path);
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new CsvReader($options);
        }
        $reader->open($path);

        return $reader;
    }

    private function cell(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '0',
            // Excel stores phone numbers typed without "+" as numbers: keep every digit.
            is_float($value) && floor($value) == $value && abs($value) < 1e17 => sprintf('%.0f', $value),
            default => trim((string) $value),
        };
    }

    private function sniffDelimiter(string $path): string
    {
        $line = (string) fgets($handle = fopen($path, 'r'));
        fclose($handle);
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t"), '|' => substr_count($line, '|')];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    private function sniffEncoding(string $path): string
    {
        $sample = (string) file_get_contents($path, false, null, 0, 65536);

        return mb_check_encoding($sample, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
    }
}
