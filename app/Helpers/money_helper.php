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
