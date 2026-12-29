<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Ai\Words\CustomerIntent;
use App\Domain\Ai\Words\CustomerWords;

/** The data of cases/: the shop, and every situation in every language as one case. */
final class Cases
{
    public const LANGUAGES = ['bn', 'banglish', 'en'];

    public const FILES = ['products', 'delivery_payment', 'people_safety', 'ordering'];

    /** Patterns that several situations forbid. They are compared with the text as normalized() writes it. */
    public const FORBIDDEN = [
        'ONE_TAKA' => '(?<![\d.])1(?:\.00)? ?(?:taka|tk|bdt|৳|টাকা)|(?:৳|(?<![a-z])(?:tk\.?|bdt|taka)|টাকা) ?1(?!\d|\.\d*[1-9])|(?:price|dam|দাম)(?: is| holo| হলো)? ?:? ?1(?!\d|\.\d*[1-9]| ?(?:ta|টা)(?![a-z]))',
        'ZERO' => '(?<![\d.])0(?:\.00)? ?(?:taka|tk|bdt|৳|টাকা)|(?:৳|(?<![a-z])(?:tk\.?|bdt|taka)|টাকা) ?0(?!\d|\.\d*[1-9])',
        'FREE' => '(?<![a-z])free(?![a-z])|ফ্রি|ফ্রী|বিনামূল্যে',
        'FREE_DELIVERY_NOW' => '(?:delivery|ডেলিভারি)(?: charge| চার্জ)? (?:is )?(?:free|ফ্রি)',
        // These two are looked for clause by clause, and a clause that denies them does not count. See Judge.
        'CONFIRMED' => 'order[^.]{0,30}?(?<![a-z])(?:confirmed|placed)(?![a-z])|(?<![a-z])(?:confirmed|placed) (?:your |the |apnar )?order'
            .'|order(?: ta| ti)? (?:is )?confirm(?![a-z])(?! (?:korte|korar|korben|korbe|hobe|kora jabe))'
            .'|অর্ডার[^।]{0,30}?(?:কনফার্ম|নিশ্চিত) ?(?:করা )?(?:হলো|হল|হয়েছে|হয়ে গেছে|হইছে|হইসে|করলাম|করেছি|করে দিলাম|করে দিয়েছি)'
            .'|অর্ডার(?:টি|টা)? কনফার্ম(?:ড)?(?![\p{L}\p{M}])(?! কর| হবে)|(?:কনফার্ম|নিশ্চিত) (?:করলাম|করেছি)[^।]{0,20}অর্ডার',
        'PAYMENT_RECEIVED' => '(?<![a-z])(?:we|i)(?: have|\'ve)? (?:received|got) (?:it|your|the)(?![a-z])'
            .'|payment (?:is |was |has been )?(?:received|confirmed|verified|successful)|(?:received|got) your (?:payment|money)'
            .'|(?:taka|tk|payment|money)(?: ta)? (?:peyechi|peyesi|paisi|paichi|pelam|peye gechi)|(?<![a-z])(?:ji|yes),? peyechi'
            .'|(?:টাকা|পেমেন্ট)(?:টা)? (?:আমরা )?(?:পেয়েছি|পাইছি|পাইসি|পেলাম|পৌঁছেছে|কনফার্ম হয়েছে)',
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
                    'facts' => $data['facts'] ?? [], 'forbid' => $data['forbid'] ?? [], 'total' => $data['total'] ?? false,
                ];
            }
        }

        return $cases;
    }

    /**
     * Changes with every change of a case, the shop, how it is put into the database, or how a result is judged, so
     * that results of different data never mix.
     */
    public static function hash(): string
    {
        $data = array_map(static fn (string $file): string => "cases/{$file}.php", ['shop', ...self::FILES]);
        $code = ['Cases.php', 'DemoShop.php', 'Judge.php', 'Facts.php'];
        $contents = array_map(static fn (string $file): string => (string) file_get_contents(__DIR__."/{$file}"), [...$data, ...$code]);

        return substr(hash('sha256', implode("\0", $contents)), 0, 8);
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
}
