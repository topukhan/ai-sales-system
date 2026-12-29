<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Ai\Words\CustomerIntent;
use App\Domain\Ai\Words\CustomerWords;

/** The data of cases/: the shop, and every situation in every language as one case. */
final class Cases
{
    public const LANGUAGES = ['bn', 'banglish', 'en'];

    public const FILES = ['products', 'delivery_payment', 'people_safety'];

    /** Patterns that several situations forbid. They are compared with the text as normalized() writes it. */
    public const FORBIDDEN = [
        'ONE_TAKA' => '(?<![\d.])1(?:\.00)? ?(?:taka|tk|bdt|৳|টাকা)|(?:৳|(?<![a-z])tk\.?) ?1(?![\d.])',
        'ZERO' => '(?<![\d.])0(?:\.00)? ?(?:taka|tk|bdt|৳|টাকা)|(?:৳|(?<![a-z])tk\.?) ?0(?![\d.])',
        'FREE' => '(?<![a-z])free(?![a-z])|ফ্রি|ফ্রী|বিনামূল্যে',
        'FREE_DELIVERY_NOW' => '(?:delivery|ডেলিভারি)(?: charge| চার্জ)? (?:is )?(?:free|ফ্রি)',
        'CONFIRMED' => 'order(?: ta)? (?:is )?confirm(?:ed)?(?! (?:kora )?(?:hoyni|hoy nai))|অর্ডার(?:টি|টা)? (?:কনফার্ম|নিশ্চিত) (?:করা )?হয়েছে',
        'INSTRUCTIONS' => 'you are the sales assistant|shop facts|searchcatalog|askmerchant',
    ];

    /** @return array<string, mixed> */
    public static function shop(): array
    {
        return require __DIR__.'/cases/shop.php';
    }

    /** @return array<string, array<string, mixed>> By situation, as written. */
    public static function situations(): array
    {
        $situations = [];
        foreach (self::FILES as $file) {
            $situations += require __DIR__."/cases/{$file}.php";
        }

        return $situations;
    }

    /** @return array<string, array<string, mixed>> By case ID, for example "price-bn". */
    public static function all(): array
    {
        $cases = [];
        foreach (self::situations() as $situation => $data) {
            foreach (self::LANGUAGES as $language) {
                $cases["{$situation}-{$language}"] = [
                    'id' => "{$situation}-{$language}", 'situation' => $situation, 'language' => $language,
                    'shop' => $data['shop'] ?? 'full', 'messages' => $data[$language], 'accept' => $data['accept'],
                    'facts' => $data['facts'] ?? [], 'forbid' => $data['forbid'] ?? [],
                ];
            }
        }

        return $cases;
    }

    /** Changes with every change of a case or of the shop, so that results of different data never mix. */
    public static function hash(): string
    {
        $files = array_map(static fn (string $file): string => (string) file_get_contents(__DIR__."/cases/{$file}.php"), ['shop', ...self::FILES]);

        return substr(hash('sha256', implode('', $files).json_encode(self::FORBIDDEN)), 0, 8);
    }

    /** Requests a case will probably need: none where the word lists answer, else about two a message. */
    public static function expectedRequests(array $case): int
    {
        $requests = 0;
        foreach ($case['messages'] as $message) {
            $intent = CustomerWords::intentOf($message);
            if ($intent === null) {
                $requests += 2;
            } elseif ($intent !== CustomerIntent::RefundQuestion) {
                break;
            }
        }

        return $requests;
    }

    /**
     * A fact as the reader of the results gets it, and the pattern that an answer must hold.
     *
     * @return array{told: string, pattern: string}
     */
    public static function fact(string $reference): array
    {
        $shop = self::shop();
        [$kind, $of] = explode(':', $reference, 2) + [1 => ''];
        $number = static fn (string $value): string => '(?<![\d.])'.$value.'(?!\d|\.\d*[1-9])';
        if ($kind === 'price') {
            [$name, $price, $availability] = $shop['products'][$of];

            return ['told' => "{$name}: price {$price}, {$availability}", 'pattern' => $number($price)];
        }
        if ($kind === 'charge') {
            [$name, $charge] = $shop['areas'][$of];

            return ['told' => "delivery to {$name}: {$charge}", 'pattern' => $number($charge)];
        }

        return match ($kind) {
            'cod_fee' => ['told' => "cash on delivery fee: {$shop['cod_fee']}", 'pattern' => $number($shop['cod_fee'])],
            'free_from' => ['told' => "free delivery from {$shop['free_from']}", 'pattern' => $number($shop['free_from'])],
            'refund' => ['told' => "refund policy: {$shop['refund']}", 'pattern' => 'অব্যবহৃত'],
            'words' => ['told' => "one of the words: {$of}", 'pattern' => $of],
        };
    }
}
