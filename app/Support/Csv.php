<?php

namespace App\Support;

class Csv
{
    /** Quoting separates CSV cells. An apostrophe prevents spreadsheet formulas in attendee-entered values. */
    public static function spreadsheetText(?string $value): string
    {
        $value ??= '';

        return preg_match('/^(?:[\t\r\n]|[\p{Z}\p{Cc}\p{Cf}]*[=+\-@＝＋－＠])/u', $value) === 1 ? "'".$value : $value;
    }
}
