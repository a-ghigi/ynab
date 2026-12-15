<?php

if (! function_exists('milli')) {
    /** Formats YNAB milliunits as "1.234,56". */
    function milli(int $milli): string
    {
        return number_format($milli / 1000, 2, ',', '.');
    }
}

if (! function_exists('date_it')) {
    function date_it(?string $ymd): string
    {
        if ($ymd === null || $ymd === '') {
            return '';
        }
        $d = DateTimeImmutable::createFromFormat('Y-m-d', substr($ymd, 0, 10));

        return $d ? $d->format('d/m/Y') : $ymd;
    }
}

if (! function_exists('plural')) {
    /** "1 movimento" or "3 movimenti": the count followed by the word that agrees with it. */
    function plural(int|string $n, string $one, string $many): string
    {
        return $n . ' ' . ((int) $n === 1 ? $one : $many);
    }
}

if (! function_exists('row_dates')) {
    /**
     * HTML for a statement row's date, plus the check date when it differs.
     * Accepts the row as array (stored runs) or as StatementRow.
     */
    function row_dates(array|object $row, string $checkLabel = 'ctrl'): string
    {
        $date  = is_array($row) ? $row['date'] : $row->date;
        $check = is_array($row) ? ($row['check_date'] ?? null) : $row->checkDate;

        $html = esc(date_it($date));
        if ($check !== null && $check !== $date) {
            $html .= '<br><span class="muted" title="Data per il controllo">' . esc($checkLabel) . ' ' . esc(date_it($check)) . '</span>';
        }

        return $html;
    }
}
