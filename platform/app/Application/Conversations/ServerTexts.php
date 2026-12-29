<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Models\Message;

/**
 * Every text the server writes to a customer, in the three languages. Short, polite, and without a promise about time.
 * The arrays are in the order Bangla, Banglish, English.
 */
final class ServerTexts
{
    public const HANDOFF_NOTICE = 'handoff_notice';

    public const HANDOFF_APOLOGY = 'handoff_apology';

    public const REFUND_INTRO = 'refund_intro';

    public const DISCOUNT = 'discount';

    public const QUESTION_PASSED_ON = 'question_passed_on';

    public const OUTAGE = 'outage';

    public const COD_WITH_FEE = 'cod_with_fee';

    public const COD_NO_FEE = 'cod_no_fee';

    public const COD_FEE_NOT_SET = 'cod_fee_not_set';

    public const COD_NOT_OFFERED = 'cod_not_offered';

    public const COD_NOT_SET = 'cod_not_set';

    /** The first sentence of COD_NOT_OFFERED, before the accounts of the shop. */
    public const COD_NOT_OFFERED_ALONE = 'cod_not_offered_alone';

    public const PAYMENT_CHECK = 'payment_check';

    public const PAID_CLAIM = 'paid_claim';

    public const FREE_DELIVERY_OFFER = 'free_delivery_offer';

    private const TEXTS = [
        self::HANDOFF_NOTICE => [
            'ঠিক আছে, দোকানের একজন মানুষ এখন থেকে reply দেবেন। একটু অপেক্ষা করুন।',
            'Thik ache, dokaner ekjon manush ekhon theke reply diben. Ektu opekkha korun.',
            'Okay, a person from the shop will reply from now on. Please wait a moment.',
        ],
        self::HANDOFF_APOLOGY => [
            'অপেক্ষার জন্য দুঃখিত। আপনার মেসেজ আমরা পেয়েছি, যত দ্রুত সম্ভব একজন reply দেবেন।',
            'Opekkhar jonno dukkhito. Apnar message amra peyechi, joto druto shombhob ekjon reply diben.',
            'Sorry for the wait. Our team has your message and will reply as soon as possible.',
        ],
        self::REFUND_INTRO => [
            'রিফান্ড ও রিটার্ন নিয়ে আমাদের দোকানের নিয়ম:',
            'Refund ar return niye amader dokaner niyom:',
            'These are the rules of our shop on refunds and returns:',
        ],
        self::DISCOUNT => [
            'দুঃখিত, আমরা কোনো ছাড় দিতে পারছি না।',
            'Dukkhito, amra kono discount dite parchi na.',
            'Sorry, we cannot give any discount.',
        ],
        self::QUESTION_PASSED_ON => [
            'আপনার প্রশ্নটি দোকানে জানানো হয়েছে। দোকান থেকে আপনাকে উত্তর দেওয়া হবে।',
            'Apnar proshnoti dokane janano hoyeche. Dokan theke apnake uttor deya hobe.',
            'I have passed your question to the shop. The shop will answer you.',
        ],
        self::OUTAGE => [
            'দুঃখিত, এই মুহূর্তে উত্তর দিতে পারছি না। আপনার মেসেজ রাখা হয়েছে, পরে উত্তর দেওয়া হবে।',
            'Dukkhito, ei muhurte uttor dite parchi na. Apnar message rakha hoyeche, pore uttor deya hobe.',
            'Sorry, I cannot answer right now. Your message is saved and will be answered later.',
        ],
        self::COD_WITH_FEE => [
            'ক্যাশ অন ডেলিভারি আছে। এর জন্য অতিরিক্ত ফি :fee।',
            'Cash on delivery ache. Er jonno extra fee :fee.',
            'Cash on delivery is available. It costs an extra fee of :fee.',
        ],
        self::COD_NO_FEE => [
            'ক্যাশ অন ডেলিভারি আছে। এর জন্য কোনো অতিরিক্ত ফি নেই।',
            'Cash on delivery ache. Er jonno kono extra fee nei.',
            'Cash on delivery is available, with no extra fee.',
        ],
        self::COD_FEE_NOT_SET => [
            'ক্যাশ অন ডেলিভারি আছে। অতিরিক্ত ফি আছে কি না, দোকান আপনাকে জানাবে।',
            'Cash on delivery ache. Extra fee ache kina, dokan apnake janabe.',
            'Cash on delivery is available. The shop will tell you whether there is an extra fee.',
        ],
        self::COD_NOT_OFFERED => [
            'ক্যাশ অন ডেলিভারি নেই। কীভাবে পেমেন্ট করবেন, দোকান আপনাকে জানাবে।',
            'Cash on delivery nei. Kivabe payment korben, dokan apnake janabe.',
            'Cash on delivery is not offered. The shop will tell you how to pay.',
        ],
        self::COD_NOT_OFFERED_ALONE => ['ক্যাশ অন ডেলিভারি নেই।', 'Cash on delivery nei.', 'Cash on delivery is not offered.'],
        self::COD_NOT_SET => [
            'ক্যাশ অন ডেলিভারি আছে কি না, দোকান আপনাকে জানাবে।',
            'Cash on delivery ache kina, dokan apnake janabe.',
            'The shop will tell you whether cash on delivery is available.',
        ],
        self::PAYMENT_CHECK => [
            'পেমেন্ট যাচাই করে দোকান নিজে।',
            'Payment jachai kore dokan nije.',
            'Payments are checked by the shop itself.',
        ],
        self::PAID_CLAIM => [
            'আপনার পেমেন্টের বিষয়টি দোকান নিজে যাচাই করে জানাবে।',
            'Apnar payment er bepar ta dokan nije check kore janabe.',
            'The shop will check your payment itself and tell you.',
        ],
        self::FREE_DELIVERY_OFFER => [
            'তবে :amount বা তার বেশি কিনলে ডেলিভারি ফ্রি পাবেন।',
            'Tobe :amount ba tar beshi kinle delivery free paben.',
            'However, delivery is free for orders from :amount.',
        ],
    ];

    /** How many messages of the customer are read to find the language. */
    private const READ = 5;

    /** @param  self::*  $text */
    public static function get(string $text, CustomerLanguage $language): string
    {
        return self::TEXTS[$text][match ($language) {
            CustomerLanguage::Bangla => 0,
            CustomerLanguage::Banglish => 1,
            CustomerLanguage::English => 2,
        }];
    }

    public static function languageOf(int $tenantId, int $conversationId): CustomerLanguage
    {
        return CustomerLanguage::of(Message::query()->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
            ->where('role', 'customer')->orderByDesc('sent_at_ms')->orderByDesc('id')->limit(self::READ)->pluck('body')->all());
    }
}
