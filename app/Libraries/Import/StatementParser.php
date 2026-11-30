<?php

namespace App\Libraries\Import;

use DateTimeImmutable;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Reads a CSV/XLSX statement and normalizes it according to an import profile.
 *
 * CSV is read natively (not through PhpSpreadsheet) so that values such as "1.234"
 * are never auto-converted to numbers before the profile's separators are applied.
 *
 * Column references in the profile can be: a header name (case-insensitive),
 * a spreadsheet letter ("A", "AB") or a 1-based column number ("3").
 */
class StatementParser
{
    private const DELIMITERS = ['semicolon' => ';', 'comma' => ',', 'tab' => "\t", 'pipe' => '|'];
    private const PREVIEW_ROWS = 15;

    /**
     * @param array<string, mixed> $profile row of import_profiles
     * @param string               $extension original file extension (csv, txt, xlsx)
     */
    public function parse(string $path, string $extension, array $profile): ParseResult
    {
        $table = $this->readTable($path, strtolower($extension), $profile);

        $skip = (int) ($profile['skip_rows'] ?? 0);
        $table = array_slice($table, $skip);
        $firstLine = $skip + 1;

        $headers    = [];
        $headerLine = null;
        if (! empty($profile['has_header']) && $table !== []) {
            // titles/blank rows above the header are skipped automatically
            $h          = $this->findHeaderRow($table, $profile);
            $headers    = array_map(fn ($v) => $this->clean($v), $table[$h]);
            $headerLine = $firstLine + $h;
            $table      = array_slice($table, $h + 1);
            $firstLine  = $headerLine + 1;
        }

        try {
            $cols = $this->resolveColumns($profile, $headers);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage() . $this->describeHeaders($headers, $headerLine), 0, $e);
        }

        $rows     = [];
        $warnings = [];
        $rawRows  = [];

        foreach ($table as $i => $raw) {
            $lineNo = $firstLine + $i;
            if ($this->isBlank($raw)) {
                continue;
            }
            if (count($rawRows) < self::PREVIEW_ROWS) {
                $rawRows[] = $raw;
            }

            try {
                $date = $this->parseDate($raw[$cols['date']] ?? null, (string) $profile['date_format']);
                $checkDate = null;
                if ($cols['check_date'] !== null && trim((string) ($raw[$cols['check_date']] ?? '')) !== '') {
                    $checkDate = $this->parseDate($raw[$cols['check_date']], (string) $profile['date_format']);
                }
                $amount = $this->parseRowAmount($raw, $cols, $profile);
            } catch (InvalidArgumentException $e) {
                $warnings[] = "Riga {$lineNo} ignorata: " . $e->getMessage();
                continue;
            }

            $payee = $cols['payee'] !== null ? $this->clean($raw[$cols['payee']] ?? '') : '';
            $memoParts = [];
            foreach ($cols['memo'] as $c) {
                $v = $this->clean($raw[$c] ?? '');
                if ($v !== '' && $v !== $payee) {
                    $memoParts[] = $v;
                }
            }
            // no fallback: without a payee column (or with an empty cell) the payee stays empty
            $memo = implode(' - ', $memoParts);

            $rows[] = new StatementRow(count($rows), $lineNo, $date, $amount, $payee, $memo, $checkDate);
        }

        return new ParseResult($rows, $warnings, $headers, $rawRows);
    }

    /**
     * @return list<list<mixed>>
     */
    /**
     * Index of the header row: the first of the first 50 rows containing every column
     * referenced by name in the profile; without name references, the first non-blank row.
     * Falls back to the first row (the caller then reports the missing column).
     */
    private function findHeaderRow(array $table, array $profile): int
    {
        $names = [];
        foreach ($this->columnRefs($profile) as $ref) {
            if (! $this->isPositionalRef($ref)) {
                $names[] = $this->headerKey($ref);
            }
        }

        foreach (array_slice($table, 0, 50, true) as $i => $row) {
            if ($this->isBlank($row)) {
                continue;
            }
            if ($names === []) {
                return $i;
            }
            $cells = array_map(fn ($v) => $this->headerKey((string) $v), $row);
            if (array_diff($names, $cells) === []) {
                return $i;
            }
        }

        return 0;
    }

    /** @return list<string> all column references of the profile */
    private function columnRefs(array $profile): array
    {
        $refs = [$profile['col_date'] ?? '', $profile['col_check_date'] ?? '', $profile['col_payee'] ?? ''];
        if (($profile['amount_mode'] ?? 'single') === 'single') {
            $refs[] = $profile['col_amount'] ?? '';
        } else {
            $refs[] = $profile['col_debit'] ?? '';
            $refs[] = $profile['col_credit'] ?? '';
        }
        $refs = array_merge($refs, explode(',', (string) ($profile['col_memo'] ?? '')));

        return array_values(array_filter(array_map(static fn ($r) => trim((string) $r), $refs), static fn ($r) => $r !== ''));
    }

    /**
     * Comparison key for header names: case and whitespace (spaces, line breaks
     * inside the cell) are ignored, so "Data\nOperazione" matches "Data operazione".
     */
    private function headerKey(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', $name));
    }

    /** "B", "AB", "3": a position rather than a header name */
    private function isPositionalRef(string $ref): bool
    {
        return (bool) preg_match('/^(?:[A-Za-z]{1,2}|\d+)$/', $ref);
    }

    private function describeHeaders(array $headers, ?int $line): string
    {
        if ($line === null) {
            return '';
        }

        $parts = [];
        foreach ($headers as $i => $h) {
            if ($h !== '') {
                $parts[] = Coordinate::stringFromColumnIndex($i + 1) . ': ' . $h;
            }
        }

        return " (intestazione letta alla riga {$line}: " . ($parts === [] ? 'vuota' : implode(', ', $parts))
            . '. Se è la riga sbagliata, controlla "Righe da saltare all\'inizio")';
    }

    private function readTable(string $path, string $extension, array $profile): array
    {
        $type = $profile['file_type'] ?? 'auto';
        if ($type === 'auto' || $type === '') {
            $type = $extension === 'xlsx' ? 'xlsx' : 'csv';
        }

        return $type === 'xlsx' ? $this->readXlsx($path) : $this->readCsv($path, $profile);
    }

    private function readXlsx(string $path): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getActiveSheet();

            // raw values: numbers stay numbers, dates come as Excel serials
            return $sheet->toArray(null, true, false, false);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('File XLSX non leggibile: ' . $e->getMessage(), 0, $e);
        }
    }

    private function readCsv(string $path, array $profile): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new InvalidArgumentException('File CSV non leggibile');
        }

        $encoding = $profile['encoding'] ?? 'UTF-8';
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content  = substr($content, 3);
            $encoding = 'UTF-8';
        }
        if ($encoding !== 'UTF-8') {
            $content = mb_convert_encoding($content, 'UTF-8', $encoding);
        } elseif (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $delimiter = self::DELIMITERS[$profile['delimiter'] ?? 'auto'] ?? $this->detectDelimiter($content);
        $enclosure = ($profile['enclosure'] ?? '') !== '' ? $profile['enclosure'] : '"';

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $content);
        rewind($stream);

        $table = [];
        while (($row = fgetcsv($stream, null, $delimiter, $enclosure, '')) !== false) {
            $table[] = $row;
        }
        fclose($stream);

        return $table;
    }

    private function detectDelimiter(string $content): string
    {
        $sample = implode("\n", array_slice(preg_split('/\R/', $content), 0, 20));
        $best   = ';';
        $max    = 0;
        foreach ([';', ',', "\t", '|'] as $d) {
            $n = substr_count($sample, $d);
            if ($n > $max) {
                $max  = $n;
                $best = $d;
            }
        }

        return $best;
    }

    /**
     * @return array{date: int, amount: ?int, debit: ?int, credit: ?int, payee: ?int, check_date: ?int, memo: list<int>}
     */
    private function resolveColumns(array $profile, array $headers): array
    {
        $single = ($profile['amount_mode'] ?? 'single') === 'single';

        $cols = [
            'date'   => $this->columnIndex($profile['col_date'] ?? '', $headers, 'data', true),
            'amount' => $single ? $this->columnIndex($profile['col_amount'] ?? '', $headers, 'importo', true) : null,
            'debit'  => $single ? null : $this->columnIndex($profile['col_debit'] ?? '', $headers, 'dare/uscite', false),
            'credit' => $single ? null : $this->columnIndex($profile['col_credit'] ?? '', $headers, 'avere/entrate', false),
            'payee'  => $this->columnIndex($profile['col_payee'] ?? '', $headers, 'beneficiario', false),
            'check_date' => $this->columnIndex($profile['col_check_date'] ?? '', $headers, 'data per il controllo', false),
            'memo'   => [],
        ];

        if (! $single && $cols['debit'] === null && $cols['credit'] === null) {
            throw new InvalidArgumentException('Profilo: indicare almeno una colonna tra dare e avere');
        }

        foreach (array_filter(array_map('trim', explode(',', (string) ($profile['col_memo'] ?? '')))) as $ref) {
            $cols['memo'][] = $this->columnIndex($ref, $headers, 'note', true);
        }

        return $cols;
    }

    public function columnIndex(string $ref, array $headers, string $label, bool $required): ?int
    {
        $ref = trim($ref);
        if ($ref === '') {
            if ($required) {
                throw new InvalidArgumentException("Profilo: colonna '{$label}' non indicata");
            }

            return null;
        }

        foreach ($headers as $i => $h) {
            if ($this->headerKey($h) === $this->headerKey($ref)) {
                return $i;
            }
        }
        if (ctype_digit($ref) && (int) $ref > 0) {
            return (int) $ref - 1;
        }
        if (preg_match('/^[A-Za-z]{1,2}$/', $ref)) {
            $n = 0;
            foreach (str_split(strtoupper($ref)) as $ch) {
                $n = $n * 26 + (ord($ch) - 64);
            }

            return $n - 1;
        }

        // a common mistake: the whole header line pasted into a single-column field
        $parts = array_filter(array_map('trim', explode(',', $ref)));
        if (count($parts) > 1) {
            $keys  = array_map(fn ($h) => $this->headerKey((string) $h), $headers);
            $found = array_values(array_filter($parts, fn ($p) => in_array($this->headerKey($p), $keys, true)));
            if (count($found) > 1) {
                throw new InvalidArgumentException(
                    "Nel campo della colonna '{$label}' va indicata una sola colonna, non l'elenco delle intestazioni: "
                    . "scegli una tra " . implode(', ', array_map(static fn ($f) => "'{$f}'", $found)),
                );
            }
        }

        throw new InvalidArgumentException("Colonna '{$ref}' ({$label}) non trovata nell'intestazione del file");
    }

    private function parseDate(mixed $value, string $format): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            throw new InvalidArgumentException('data mancante');
        }

        // Excel serial date (xlsx)
        if (is_int($value) || is_float($value)) {
            if ($value < 1 || $value > 2958465) {
                throw new InvalidArgumentException("data non valida '{$value}'");
            }

            return ExcelDate::excelToDateTimeObject($value)->format('Y-m-d');
        }

        $value = $this->stripTextMarker((string) $value);
        foreach ([$value, strtok($value, ' T')] as $candidate) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $candidate);
            $errors = DateTimeImmutable::getLastErrors();
            if ($dt !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $dt->format('Y-m-d');
            }
        }

        throw new InvalidArgumentException("data '{$value}' non nel formato {$format}");
    }

    private function parseRowAmount(array $raw, array $cols, array $profile): int
    {
        $dec = (string) ($profile['decimal_sep'] ?? ',');
        $tho = (string) ($profile['thousands_sep'] ?? '');

        if (($profile['amount_mode'] ?? 'single') === 'single') {
            $amount = $this->parseAmount($raw[$cols['amount']] ?? null, $dec, $tho);
            if ($amount === null) {
                throw new InvalidArgumentException('importo mancante');
            }
        } else {
            $debit  = $cols['debit'] !== null ? $this->parseAmount($raw[$cols['debit']] ?? null, $dec, $tho) : null;
            $credit = $cols['credit'] !== null ? $this->parseAmount($raw[$cols['credit']] ?? null, $dec, $tho) : null;
            if ($debit === null && $credit === null) {
                throw new InvalidArgumentException('importo dare/avere mancante');
            }
            $amount = abs($credit ?? 0) - abs($debit ?? 0);
        }

        return ! empty($profile['invert_sign']) ? -$amount : $amount;
    }

    /**
     * Parses an amount into milliunits. Returns null for empty cells.
     */
    public function parseAmount(mixed $value, string $decimalSep = ',', string $thousandsSep = '.'): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (int) round($value * 1000);
        }

        $s = $this->stripTextMarker((string) $value);
        if ($s === '') {
            return null;
        }

        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {          // (12,50)
            $negative = true;
            $s        = $m[1];
        }
        if (str_ends_with($s, '-')) {                         // 12,50-
            $negative = ! $negative;
            $s        = substr($s, 0, -1);
        }

        // drop currency symbols/letters/spaces (incl. NBSP) but keep digits, signs and separators
        $s = preg_replace('/[^\d.,\'+-]/u', '', $s);
        if ($thousandsSep !== '') {
            $s = str_replace($thousandsSep, '', $s);
        }
        if ($decimalSep !== '.') {
            $s = str_replace($decimalSep, '.', $s);
        }

        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $s, $m)) {
            throw new InvalidArgumentException("importo non valido '" . trim((string) $value) . "'");
        }
        if ($m[1] === '-') {
            $negative = ! $negative;
        }

        // exact string arithmetic, rounding to 3 decimals (milliunits)
        $frac  = str_pad($m[3] ?? '', 4, '0');
        $milli = (int) $m[2] * 1000 + (int) substr($frac, 0, 3);
        if ((int) $frac[3] >= 5) {
            $milli++;
        }

        return $negative ? -$milli : $milli;
    }

    /**
     * Trims and removes the leading apostrophe that many exports put in front of
     * values starting with -, + or digits to force them as text in Excel ('-47,80).
     */
    private function stripTextMarker(string $value): string
    {
        $value = trim($value);

        return str_starts_with($value, "'") ? trim(substr($value, 1)) : $value;
    }

    private function isBlank(array $raw): bool
    {
        foreach ($raw as $v) {
            if ($v !== null && trim((string) $v) !== '') {
                return false;
            }
        }

        return true;
    }

    private function clean(mixed $v): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }
}
