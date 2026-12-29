<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

/**
 * Reads UTF-8 or UTF-16 text separated by commas, semicolons or tabs. Each row knows the line it starts on,
 * also after quoted fields with line breaks.
 */
final class CsvFile
{
    public const MAXIMUM_ROWS = 2000;

    private const MAXIMUM_COLUMNS = 50;

    private const UNREADABLE = 'This file is not text in UTF-8 or UTF-16. In Excel, choose "Save as" and then "CSV UTF-8".';

    private const BROKEN_QUOTES = 'The quotes on this line cannot be read. A quote may be opened and never closed.';

    /**
     * @return array{headers: list<string>, rows: list<array{line: int, cells: list<string>, problem: ?string}>}
     *
     * @throws CsvRejected
     */
    public static function read(string $bytes): array
    {
        $records = self::records(str_replace(["\r\n", "\r"], "\n", self::decode($bytes)));
        $header = array_shift($records);
        if ($header === null || $records === []) {
            throw new CsvRejected('The file needs a first row with column names and at least one product below it.');
        }
        if ($header['problem'] !== null || count($header['cells']) > self::MAXIMUM_COLUMNS) {
            throw new CsvRejected('The first row with the column names cannot be read.');
        }
        if (count($records) > self::MAXIMUM_ROWS) {
            throw new CsvRejected('A file may hold 2,000 products. Split it into smaller files.');
        }

        $width = count($header['cells']);

        return ['headers' => $header['cells'], 'rows' => array_map(static function (array $row) use ($width): array {
            // More cells than the header means that the row may have shifted, for example by a comma in a price.
            if ($row['problem'] === null && count($row['cells']) > $width) {
                $row['problem'] = 'This line has more columns than the first row. Put text with a separator in quotes.';
            }

            return ['line' => $row['line'], 'cells' => array_slice($row['cells'], 0, $width), 'problem' => $row['problem']];
        }, $records)];
    }

    private static function decode(string $bytes): string
    {
        $encoding = match (substr($bytes, 0, 2)) {
            "\xFF\xFE" => 'UTF-16LE',
            "\xFE\xFF" => 'UTF-16BE',
            default => 'UTF-8',
        };
        if ($encoding !== 'UTF-8') {
            $bytes = substr($bytes, 2);
        }
        if (! mb_check_encoding($bytes, $encoding)) {
            throw new CsvRejected(self::UNREADABLE);
        }
        $text = $encoding === 'UTF-8' ? $bytes : mb_convert_encoding($bytes, 'UTF-8', $encoding);
        if (str_contains($text, "\0")) {
            throw new CsvRejected(self::UNREADABLE);
        }

        return str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
    }

    /** The one of the three that the first line uses most, outside quotes. */
    private static function separator(string $text): string
    {
        $first = (string) strtok((string) preg_replace('/"[^"]*"/', '', $text), "\n");
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return list<array{line: int, cells: list<string>, problem: ?string}> Without empty lines. */
    private static function records(string $text): array
    {
        $separator = self::separator($text);
        // One field: quoted or not, then what ends it. A quoted field with anything else behind it does not match.
        // The space around quotes must not eat a separator, which in some files is a tab.
        $space = $separator === "\t" ? ' *+' : '[ \t]*+';
        $field = '/\G(?:'.$space.'"((?:[^"]++|"")*+)"'.$space.'|(?!'.$space.'")([^'.$separator.'\n]*+))('.$separator.'|\n|\z)/';
        $records = [];
        $cells = [];
        $problem = null;
        $line = $start = 1;
        $length = strlen($text);
        for ($at = 0; $at < $length;) {
            if (preg_match($field, $text, $match, 0, $at) !== 1) {
                [$match, $problem] = [self::restOfLine($text, $at), self::BROKEN_QUOTES];
            }
            $cells[] = trim(isset($match[2]) && $match[2] !== '' ? $match[2] : str_replace('""', '"', $match[1]));
            $at += strlen($match[0]);
            $line += substr_count($match[0], "\n");
            if ($match[3] === $separator && $at < $length) {
                continue;
            }
            if (implode('', $cells) !== '' || $problem !== null) {
                $records[] = ['line' => $start, 'cells' => $cells, 'problem' => $problem];
            }
            [$cells, $problem, $start] = [[], null, $line];
        }

        return $records;
    }

    /** @return array{string, string, string, string} In the shape of a matched field, so that reading goes on. */
    private static function restOfLine(string $text, int $at): array
    {
        $end = strpos($text, "\n", $at);
        $rest = $end === false ? substr($text, $at) : substr($text, $at, $end - $at + 1);

        return [$rest, '', '', $end === false ? '' : "\n"];
    }
}
