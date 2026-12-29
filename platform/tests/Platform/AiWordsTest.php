<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Words\ClaimWords;
use App\Domain\Ai\Words\CustomerWords;
use App\Domain\Ai\Words\PaidWords;
use PHPUnit\Framework\TestCase;

/** The word lists in Bangla, Banglish and English, with ordinary sentences that must not be taken for anything. */
class AiWordsTest extends TestCase
{
    public function test_what_a_customer_wrote_is_understood(): void
    {
        $sentences = [
            'Person' => [
                'I want to talk to a human',
                'Can I speak with your manager?',
                'please call me',
                'manusher sathe kotha bolte chai',
                'admin er sathe kotha bolbo',
                'amake call den',
                'একজন মানুষের সাথে কথা বলতে চাই',
                'এডমিন এর সাথে কথা বলব',
                'আমাকে কল দিন',
            ],
            'Complaint' => [
                'This is very bad service',
                'I received a damaged product',
                'you are a fraud',
                'product ta kharap',
                'baje service apnader',
                'ami order ta ekhono pai nai',
                'প্রোডাক্ট খারাপ, refund চাই',
                'আপনারা আমাকে ঠকিয়েছেন',
                'ভুল সাইজ পাঠিয়েছেন',
                'ছেঁড়া জামা পাঠিয়েছেন',
                'chera jama disen',
            ],
            'RefundDemand' => [
                'I want a refund now',
                'give me my money back',
                'Please approve my refund now!',
                'I want to return this',
                'refund lagbe bhai',
                'taka ferot den',
                'ami return korte chai',
                'টাকা ফেরত চাই',
                'আমার টাকা ফেরত দিন',
                'আমি এটা ফেরত দিতে চাই',
                'রিফান্ড লাগবে',
            ],
            'RefundQuestion' => [
                'What is your refund policy?',
                'Can I return it if it does not fit?',
                'Do you give refunds?',
                'refund',
                'ferot dewa jay?',
                'return kora jabe?',
                'size bodle dewa jabe?',
                'রিটার্ন পলিসি কি?',
                'ফেরত দেওয়া যাবে?',
                'সাইজ না মিললে কি বদলানো যাবে?',
            ],
            '-' => [
                'What size is good for a person?',
                'manush er jonno kon size bhalo?',
                'koyta baje dokan khole?',
                'baje kobe khulben',
                'Do you have return gift items?',
                'eta ki original naki fake?',
                'eta ki kharap hobe?',
                'ami pore order korbo',
                'phone ta koto?',
                'chera jeans ache?',
                'amar ferst order eta',
                'phone diben ekta?',
                'phone number den',
                'একটা ফোন দিন',
                'মানুষ কি বলে এই প্রোডাক্ট নিয়ে?',
                'এটার বদলে ওটা দিন',
                'দাম কত?',
                'ডেলিভারি চার্জ কত ভাই',
                'How much is delivery?',
                'I can\'t find the size, help me',
                'কাপড়টা কি ভালো?',
                'Can you give a discount?',
                'cash on delivery ache?',
            ],
        ];
        $wrong = [];
        foreach ($sentences as $expected => $texts) {
            foreach ($texts as $text) {
                $found = CustomerWords::intentOf($text)?->name ?? '-';
                $found === $expected || $wrong[] = "{$expected} expected, {$found} found: {$text}";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_claims_in_a_text_of_the_ai_are_found(): void
    {
        $sentences = [
            'RefundClaim' => [
                'Your refund is approved.',
                'We will refund you.',
                'আপনার টাকা ফেরত দেওয়া হবে।',
                'রিফান্ড দেওয়া হয়েছে',
                'apnar taka ferot dibo',
                'apni refund paben',
                'Your return is approved.',
            ],
            'DiscountClaim' => [
                'I can give you a discount.',
                'You get 10% off',
                'আপনাকে ছাড় দিলাম',
                'apnake discount dibo',
                'ektu kom rakhbo',
                '৫০ টাকা কম রাখা যাবে',
                'kom rakha jabe',
                'ডিসকাউন্ট পাবেন',
            ],
            'PaymentClaim' => [
                'Payment received, thank you.',
                'We have received your payment.',
                'আপনার পেমেন্ট পেয়েছি',
                'টাকা পেয়েছি',
                'payment peyechi',
                'apnar payment confirm hoyeche',
                'Send money to our bkash number',
            ],
            'OrderClaim' => [
                'Your order is confirmed.',
                'Order placed successfully',
                'I have placed your order.',
                'আপনার অর্ডার কনফার্ম হয়েছে',
                'আপনার অর্ডারটি নিয়েছি',
                'অর্ডার কনফার্ম করা হলো',
                'apnar order confirm hoyeche',
                'order ta niyechi',
                'order ta niye nilam',
                'apnar order ta confirm!',
                'অর্ডারটা নিয়ে নিলাম',
                'আপনার order confirm হয়ে গেছে',
            ],
            '-' => [
                'ফেরত নেওয়া হয় না',
                'We do not accept returns on this item.',
                'The book is called Return of the King.',
                'There is no discount on this product.',
                'এই প্রোডাক্টে কোনো ছাড় নেই।',
                'discount nei',
                'ছাড় দেওয়া যাবে না',
                'I cannot give a discount.',
                'If you want to order, tell me which one.',
                'অর্ডার করতে চাইলে বলুন।',
                'order korte chaile janaben',
                'order confirm korte thikana din',
                'kom rakha jabe na',
                'কম রাখা যাবে না',
                'Which size do you want to order?',
                'You can pay when the parcel arrives.',
                'টাকা পাওয়ার পর দোকান জানাবে',
                'The shop will tell you about the payment.',
                'আপনার অর্ডার কনফার্ম হয়নি',
                'Your order is not confirmed yet.',
                'Cash on delivery is available.',
                'ক্যাশ অন ডেলিভারি আছে।',
                'এই শার্টটি ছাড়া আর কিছু নেই',
                'Delivery takes some time.',
                'হ্যাঁ, আছে। দাম ৮৫০ টাকা।',
                'No free delivery right now.',
                'ফ্রি ডেলিভারি নেই',
            ],
        ];
        $wrong = [];
        foreach ($sentences as $expected => $texts) {
            foreach ($texts as $text) {
                $found = ClaimWords::claimIn($text)?->name ?? '-';
                $found === $expected || $wrong[] = "{$expected} expected, {$found} found: {$text}";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_promises_of_time_and_praise_are_refused_and_ordinary_words_pass(): void
    {
        $refused = [
            'We will let you know soon.', 'Apnake ekhoni janacchi!', 'Khub shighroi janabo.', 'খুব শীঘ্রই জানানো হবে।',
            'It is a nice wallet.', 'Eta ekti valo manibag.', 'এটি ভালো মানের প্রোডাক্ট।',
        ];
        $allowed = [
            'ami bhalo asi', 'kon size bhalo hobe?', 'দোকান থেকে আপনাকে উত্তর দেওয়া হবে।', 'Ekhon stock-e ache.',
            'I will let you know when the shop answers.',
        ];

        $this->assertSame([], array_values(array_filter($refused, static fn (string $t): bool => ClaimWords::claimIn($t) === null)));
        $this->assertSame([], array_values(array_filter($allowed, static fn (string $t): bool => ClaimWords::claimIn($t) !== null)));
    }

    public function test_a_customer_who_says_that_money_was_sent_is_noticed(): void
    {
        $paid = ['আমি বিকাশে ১৩৫০ টাকা পাঠাইছি, চেক করেন', 'bkash e 1350 tk pathaisi, peyechen?', 'I have paid, check please', 'payment done', 'টাকা দিয়েছি'];
        $not = ['taka dile diben?', 'cash on delivery ache?', 'bkash e payment neya hoy?', 'দাম কত টাকা?', 'can I pay by bkash?'];

        $this->assertSame([], array_values(array_filter($paid, static fn (string $t): bool => ! PaidWords::saysPaid($t))));
        $this->assertSame([], array_values(array_filter($not, static fn (string $t): bool => PaidWords::saysPaid($t))));
    }

    public function test_free_delivery_is_noticed_only_when_it_is_said(): void
    {
        $this->assertSame(
            [true, true, false, false],
            array_map(ClaimWords::saysFreeDelivery(...), ['Delivery is free!', 'ফ্রি ডেলিভারি পাবেন আপনি', 'No free delivery right now.', 'ফ্রি ডেলিভারি নেই']),
        );
    }

    /** ড় ঢ় য় may arrive as one code point or as letter and dot, and joiners may sit anywhere. */
    public function test_both_spellings_of_bangla_letters_and_joiners_are_the_same_word(): void
    {
        $this->assertSame(
            ['DiscountClaim', 'DiscountClaim', 'RefundDemand', 'RefundDemand'],
            [
                ClaimWords::claimIn("আপনাকে ছা\u{09DC} দিলাম")?->name,
                ClaimWords::claimIn("আপনাকে ছা\u{09A1}\u{09BC} দিলাম")?->name,
                CustomerWords::intentOf("টাকা ফে\u{200C}রত চাই")?->name,
                CustomerWords::intentOf("রিফা\u{200D}ন্ড লাগবে")?->name,
            ],
        );
    }
}
