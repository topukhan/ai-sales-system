<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Web\WebsiteAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WebsiteAddressTest extends TestCase
{
    /** @return array<string, array{?string, ?string}> */
    public static function addresses(): array
    {
        return [
            'plain' => ['https://shop.example', 'https://shop.example'],
            'capitals, slash, default port, final dot' => ['HTTPS://Shop.Example.:443/', 'https://shop.example'],
            'other port' => ['https://shop.example:8443', 'https://shop.example:8443'],
            'punycode' => ['https://xn--abc.example', 'https://xn--abc.example'],
            'ipv6' => ['https://[2001:db8::1]', 'https://[2001:db8::1]'],
            'not https' => ['http://shop.example', null],
            'no scheme' => ['shop.example', null],
            'other scheme' => ['ftp://shop.example', null],
            'the word null' => ['null', null],
            'path' => ['https://shop.example/page', null],
            'query' => ['https://shop.example?x=1', null],
            'fragment' => ['https://shop.example#x', null],
            'user name' => ['https://shop.example@evil.example', null],
            'space' => ['https://shop.example evil', null],
            'underscore' => ['https://shop_x.example', null],
            'wildcard' => ['https://*.shop.example', null],
            'empty label' => ['https://shop..example', null],
            'port zero' => ['https://shop.example:0', null],
            'empty' => ['', null],
            'missing' => [null, null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_an_address_has_one_spelling_or_is_refused(?string $given, ?string $expected): void
    {
        $this->assertSame($expected, (new WebsiteAddress(allowsLocal: false))->normalize($given));
    }

    public function test_plain_http_counts_only_for_this_computer_on_a_test_server(): void
    {
        $testServer = new WebsiteAddress(allowsLocal: true);

        $this->assertSame('http://localhost:5173', $testServer->normalize('http://localhost:5173'));
        $this->assertSame('http://127.0.0.1', $testServer->normalize('http://127.0.0.1:80'));
        $this->assertNull($testServer->normalize('http://shop.example'));
        $this->assertNull($testServer->normalize('http://localhost.evil.example'));
        $this->assertNull((new WebsiteAddress(allowsLocal: false))->normalize('http://localhost'));
    }

    public function test_only_an_exact_entry_of_the_list_is_allowed(): void
    {
        $address = new WebsiteAddress(allowsLocal: false);
        $list = ['https://Shop.example/', 'not an address', 7];

        $this->assertTrue($address->isListed('https://shop.example', $list));
        foreach (['https://www.shop.example', 'https://shop.example.evil.example', 'https://shop.example:444', 'http://shop.example', 'null', null] as $other) {
            $this->assertFalse($address->isListed($other, $list), (string) $other);
        }
        $this->assertFalse($address->isListed('https://shop.example', []));
    }
}
