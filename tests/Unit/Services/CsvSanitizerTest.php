<?php

use App\Support\CsvSanitizer;

test('csv sanitizer prefixes formula injection triggers with a single quote', function (string $input, string $expected) {
    expect(CsvSanitizer::sanitizeCell($input))->toBe($expected);
})->with([
    'equals formula' => ['=SUM(A1:A10)', "'=SUM(A1:A10)"],
    'plus formula' => ['+cmd|"/C calc"!A0', "'+cmd|\"/C calc\"!A0"],
    'minus formula string' => ['-1+1', "'-1+1"],
    'at symbol formula' => ['@SUM(1+1)', "'@SUM(1+1)"],
    'leading tab' => ["\t=1+1", "'\t=1+1"],
    'leading carriage return' => ["\r=1+1", "'\r=1+1"],
    'leading space before equals' => [' =CMD', "' =CMD"],
    'leading spaces before plus' => ['   +1+1', "'   +1+1"],
    'leading newline before equals' => ["\n=SUM(A1)", "'\n=SUM(A1)"],
    'leading control char before at' => ["\x00@SUM(1)", "'\x00@SUM(1)"],
    'leading spaces before tab' => ["  \t=1", "'  \t=1"],
]);

test('csv sanitizer leaves safe strings, emails, and non-negative numeric or boolean values intact', function () {
    expect(CsvSanitizer::sanitizeCell('reader@example.com'))->toBe('reader@example.com')
        ->and(CsvSanitizer::sanitizeCell('Book Title: A + B = C'))->toBe('Book Title: A + B = C')
        ->and(CsvSanitizer::sanitizeCell('Delivered cleanly'))->toBe('Delivered cleanly')
        ->and(CsvSanitizer::sanitizeCell(''))->toBe('')
        ->and(CsvSanitizer::sanitizeCell(null))->toBe('')
        ->and(CsvSanitizer::sanitizeCell(0))->toBe('0')
        ->and(CsvSanitizer::sanitizeCell(42))->toBe('42')
        ->and(CsvSanitizer::sanitizeCell(87.5))->toBe('87.5')
        ->and(CsvSanitizer::sanitizeCell(true))->toBe('true')
        ->and(CsvSanitizer::sanitizeCell(false))->toBe('false');
});

test('csv sanitizer sanitizes an entire row array cleanly', function () {
    $sanitized = CsvSanitizer::sanitizeRow([
        '2026-12-16',
        '=HYPERLINK("http://evil.test","Click")',
        'safe@example.com',
        125,
        null,
        ' -2+3',
    ]);

    expect($sanitized)->toBe([
        '2026-12-16',
        "'=HYPERLINK(\"http://evil.test\",\"Click\")",
        'safe@example.com',
        '125',
        '',
        "' -2+3",
    ]);
});
