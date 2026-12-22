<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Exceptions\HmoRefused;

/** Reads the register CSV. The header-to-field mapping lives in `hmo.import.columns`; anything else in the file is refused, never guessed. */
final class HmoImportCsv
{
    /**
     * @return list<array{legal_name: string, trade_name: string, license_number: string}>
     */
    public function parse(string $contents): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        // Text only: a spreadsheet, PDF or other binary file has NUL bytes or is not UTF-8.
        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            throw $this->bad('not_csv', 'Upload a UTF-8 CSV file.');
        }

        $stream = fopen('php://temp', 'r+') ?: throw $this->bad('not_csv', 'The file could not be read.');
        fwrite($stream, $contents);
        rewind($stream);

        /** @var array<string, string> $columns field => header */
        $columns = (array) config('hmo.import.columns');
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), fgetcsv($stream, null, ',', '"', '') ?: []);
        if (! in_array($columns['legal_name'], $header, true) || array_diff($header, $columns) !== [] || count($header) !== count(array_unique($header))) {
            throw $this->bad('unknown_columns', 'The header must use the template columns: '.implode(', ', $columns).'.');
        }

        $rows = [];
        while (($line = fgetcsv($stream, null, ',', '"', '')) !== false) {
            if (trim(implode('', array_map('strval', $line))) === '') {
                continue;
            }
            if (count($line) !== count($header)) {
                throw $this->bad('wrong_column_count', 'Data row '.(count($rows) + 1).' does not have one value per column.');
            }
            $values = array_combine($header, $line);
            $value = fn (string $field) => trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) ($values[$columns[$field]] ?? '')));
            $rows[] = ['legal_name' => $value('legal_name'), 'trade_name' => $value('trade_name'), 'license_number' => $value('license_number')];
            if (count($rows) > (int) config('hmo.import.max_rows')) {
                throw $this->bad('too_many_rows', 'The file has more rows than one import allows.');
            }
        }
        fclose($stream);

        return $rows === [] ? throw $this->bad('empty_file', 'The file has no data rows.') : $rows;
    }

    private function bad(string $reason, string $message): HmoRefused
    {
        return HmoRefused::field('file', $reason, $message);
    }
}
