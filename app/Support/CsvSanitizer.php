<?php

namespace App\Support;

/**
 * Escapes spreadsheet formula-injection triggers in exported CSV cells.
 */
class CsvSanitizer
{
    private const FORMULA_PREFIX_PATTERN = '/^[\x00-\x20]*[=+\-@\t\r]/u';

    /**
     * Sanitize a single scalar value before writing it into a CSV cell.
     */
    public static function sanitizeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $string = (string) $value;

        if ($string === '') {
            return '';
        }

        if (preg_match(self::FORMULA_PREFIX_PATTERN, $string) === 1) {
            return "'".$string;
        }

        return $string;
    }

    /**
     * Sanitize every cell in a CSV row sequentially.
     *
     * @param  array<int, mixed>  $row
     * @return list<string>
     */
    public static function sanitizeRow(array $row): array
    {
        $sanitized = [];

        foreach ($row as $cell) {
            $sanitized[] = self::sanitizeCell($cell);
        }

        return $sanitized;
    }
}
