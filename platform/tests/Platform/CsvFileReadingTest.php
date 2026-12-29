<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;

/** What is read from a file: encodings, separators, lines, prices and bad rows. */
class CsvFileReadingTest extends CsvImportTestCase
{
    public function test_bangla_headers_are_guessed(): void
    {
        $this->upload("কোড,নাম,দাম,বিবরণ\nA-1,শাড়ি,১২০০,সুতি\n")->assertCreated()
            ->assertJsonPath('columns', ['sku' => 0, 'name' => 1, 'price' => 2, 'description' => 3, 'availability' => null, 'is_active' => null]);
    }

    public function test_a_number_of_pieces_says_whether_there_is_stock(): void
    {
        $result = $this->import("code,name,price,Stock\nA,A,10,0\nB,B,10,12\nC,C,10,০\nD,D,10,৫\nE,E,10,10.0\nF,F,10,-1\nG,G,10,2.5\n");

        $this->assertSame([7, 8], array_column($result['bad'], 'line'));
        $this->assertEquals(
            ['A' => 'out_of_stock', 'B' => 'in_stock', 'C' => 'out_of_stock', 'D' => 'in_stock', 'E' => 'in_stock'],
            array_column($this->products(), 'availability', 'sku'),
        );
    }

    public function test_bad_rows_are_listed_with_their_line_and_the_good_ones_are_saved_and_nothing_is_deleted(): void
    {
        $this->import("code,name,price\nOLD-1,Old,10\n");
        $file = "code,name,price,availability,active\n"
            .",No code,10,,\n"             // 2
            ."GOOD-1,Good,10,,\n"          // 3
            ."DUP-1,First,10,,\n"          // 4
            ."dup-1,Second,20,,\n"         // 5
            ."X-1,Bad price,abc,,\n"       // 6
            ."X-2,Shifted,1,200,,\n"       // 7: a comma inside the price
            ."X-3,Unknown,10,soon,\n"      // 8
            ."X-4,Odd,10,,maybe\n"         // 9
            ."X-5,,10,,\n"                 // 10
            ."X-6,No price,,,\n"           // 11
            ."\n,,,,\n"
            ."GOOD-2,Also good,20,low_stock,no\n"; // 14

        $result = $this->import($file);

        $this->assertSame(2, $result['created']);
        $bad = array_column($result['bad'], 'reason', 'line');
        ksort($bad);
        $this->assertSame([2, 4, 5, 6, 7, 8, 9, 10, 11], array_keys($bad));
        $this->assertSame('The code is missing.', $bad[2]);
        $this->assertSame('This code is on lines 4, 5. Keep one of them.', $bad[4]);
        $this->assertStringContainsString('price', $bad[6]);
        $this->assertStringContainsString('more columns', $bad[7]);
        $this->assertStringContainsString('availability', strtolower($bad[8]));
        $products = $this->products();
        $this->assertEqualsCanonicalizing(['OLD-1', 'GOOD-1', 'GOOD-2'], array_keys($products));
        $this->assertSame([false, 'low_stock', true], [$products['GOOD-2']['is_active'], $products['GOOD-2']['availability'], $products['OLD-1']['is_active']]);
    }

    public function test_line_numbers_count_the_lines_inside_quoted_fields(): void
    {
        $result = $this->import("code,name,price,description\r\nA-1,One,10,\"first\r\nsecond, with \"\"quotes\"\"\r\nthird\"\r\nB-1,Two,oops,x\r\n");

        $this->assertSame([1, [5]], [$result['created'], array_column($result['bad'], 'line')]);
        $this->assertSame("first\nsecond, with \"quotes\"\nthird", $this->products()['A-1']['description']);
    }

    public function test_a_quote_that_is_never_closed_is_a_bad_row(): void
    {
        $result = $this->import("code,name,price\nA-1,One,10\nB-1,\"Two,20\nC-1,Three,30\n");

        // Reading goes on with the next line.
        $this->assertSame([2, [3]], [$result['created'], array_column($result['bad'], 'line')]);
    }

    /** @return array<string, array{string}> */
    public static function encodings(): array
    {
        return ['UTF-8' => ['UTF-8'], 'UTF-8 with mark' => ['BOM'], 'UTF-16 little end' => ['UTF-16LE'], 'UTF-16 big end' => ['UTF-16BE']];
    }

    #[DataProvider('encodings')]
    public function test_utf8_and_utf16_are_read_with_every_separator(string $encoding): void
    {
        foreach ([',', ';', "\t"] as $number => $separator) {
            $text = implode($separator, ['code', 'name', 'price'])."\n".implode($separator, ["S-{$number}", 'শাড়ি', '১২০০'])."\n";
            $content = match ($encoding) {
                'BOM' => "\u{FEFF}{$text}",
                'UTF-16LE' => "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'),
                'UTF-16BE' => "\xFE\xFF".mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'),
                default => $text,
            };

            $this->assertSame(1, $this->import($content)['created']);
            $this->assertSame(['শাড়ি', '1200.00'], [$this->products()["S-{$number}"]['name'], $this->products()["S-{$number}"]['price']]);
        }
    }

    /** A tab is a space too, but here it ends a cell. */
    public function test_an_empty_cell_before_a_quoted_one_stays_a_cell_of_its_own(): void
    {
        foreach ([',', ';', "\t"] as $number => $separator) {
            $file = implode($separator, ['code', 'description', 'name', 'price'])."\n".implode($separator, ["T-{$number}", '', '"Saree"', ' "10" '])."\n";

            $this->assertSame(1, $this->import($file)['created'], $separator);
            $this->assertSame(['Saree', null], [$this->products()["T-{$number}"]['name'], $this->products()["T-{$number}"]['description']]);
        }
    }

    public function test_other_encodings_and_files_that_are_not_text_are_refused(): void
    {
        $before = $this->databaseChecksum();

        foreach (["code,name,price\nA,Caf\xE9,1\n", "PK\x03\x04\x00\x00binary", "c\x00o\x00d\x00e\x00"] as $content) {
            $this->upload($content)->assertStatus(422)->assertJsonValidationErrors('file');
        }
        $this->upload('')->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload("code,name,price\n")->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame($before, $this->databaseChecksum());
    }

    /** @return array<string, array{string, ?string}> What the merchant wrote, and what is saved. Null: a bad row. */
    public static function prices(): array
    {
        return [
            'plain' => ['850', '850.00'], 'two decimals' => ['850.55', '850.55'], 'taka sign' => ['৳850', '850.00'],
            'taka sign after and space' => ['850 ৳', '850.00'], 'Bangla digits' => ['১২৫০.৫০', '1250.50'],
            'thousands' => ['"1,250"', '1250.00'], 'lakh' => ['"1,00,000"', '100000.00'], 'millions' => ['"1,000,000.00"', '1000000.00'],
            'Bangla with sign and separator' => ['"৳ ১,২৫০"', '1250.00'], 'zero' => ['0', '0.00'],
            'decimal comma' => ['"12,50"', null], 'point as thousands' => ['1.250.00', null], 'letters' => ['850 tk', null],
            'negative' => ['-5', null], 'a range' => ['800-900', null], 'broken groups' => ['"1,2,500"', null],
            'three decimals' => ['1.005', null], 'two signs' => ['৳৳5', null], 'too high' => ['1000000.01', null], 'exponent' => ['1e3', null],
        ];
    }

    #[DataProvider('prices')]
    public function test_prices_are_understood_or_the_row_is_bad(string $written, ?string $saved): void
    {
        $result = $this->import("code,name,price\nP-1,Thing,{$written}\n");

        $this->assertSame($saved === null ? 0 : 1, $result['created']);
        $this->assertSame($saved, $this->products()['P-1']['price'] ?? null);
        $this->assertCount($saved === null ? 1 : 0, $result['bad']);
    }

    public function test_a_file_over_one_megabyte_or_two_thousand_rows_is_refused(): void
    {
        $rows = static fn (int $count): string => "code,name,price\n".implode('', array_map(static fn (int $n): string => "C{$n},N,1\n", range(1, $count)));

        $this->upload($rows(2001))->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload("code,name,price\nA,".str_repeat('x', 1_048_576).",1\n")->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload($rows(2000))->assertCreated();
    }
}
