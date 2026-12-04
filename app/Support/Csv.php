<?php

namespace App\Support;

/** CSV downloads that open correctly, and safely, in Excel. */
final class Csv
{
    /** The output stream, starting with the byte-order mark Excel needs to read Arabic as UTF-8. */
    public static function open()
    {
        $handle = fopen('php://output', 'w');
        fwrite($handle, "\xEF\xBB\xBF");

        return $handle;
    }

    /** A text cell starting with = + - @ or a tab/CR is a formula to Excel: students type names and transfer IDs. */
    public static function row($handle, array $cells): void
    {
        fputcsv($handle, array_map(
            fn (mixed $cell) => is_string($cell) && $cell !== '' && ! is_numeric($cell) && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell,
            $cells,
        ), ',', '"', '\\');
    }
}
