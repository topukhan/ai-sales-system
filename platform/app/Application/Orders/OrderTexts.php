<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Conversations\CustomerLanguage;

/**
 * The texts about orders that the server writes to a customer, approved by the owner. "Our team", never the first
 * person for what the system did, and no promise about time. In the order Bangla, Banglish, English.
 */
final class OrderTexts
{
    public const QUOTE_FIRST_LINE = 'quote_first_line';

    public const FACTS_CHANGED = 'facts_changed';

    public const REPLACES = 'replaces';

    public const SECOND_ORDER = 'second_order';

    public const PRODUCTS = 'products';

    public const DELIVERY = 'delivery';

    public const COD_FEE = 'cod_fee';

    public const TOTAL = 'total';

    public const NOT_SET = 'not_set';

    public const ADVANCE_ASK = 'advance_ask';

    public const ADVANCE_REQUIRED = 'advance_required';

    public const PREPAID = 'prepaid';

    public const HOW_TO_PAY = 'how_to_pay';

    public const HOW_TO_PAY_NOT_SET = 'how_to_pay_not_set';

    public const ASK_FOR_YES = 'ask_for_yes';

    public const BUTTON_CONFIRM = 'button_confirm';

    public const BUTTON_CHANGE = 'button_change';

    public const ASK_CHANGE = 'ask_change';

    public const ORDER_RECEIVED = 'order_received';

    public const TOTAL_KNOWN = 'total_known';

    public const APPROVED = 'approved';

    public const CANCELLED = 'cancelled';

    public const STATUS_PENDING = 'status_pending';

    public const ASK_CANCEL = 'ask_cancel';

    public const BUTTON_CANCEL = 'button_cancel';

    public const BUTTON_KEEP = 'button_keep';

    private const TEXTS = [
        self::QUOTE_FIRST_LINE => ['আপনার অর্ডারের হিসাব:', 'Apnar order er hisab:', 'Your order:'],
        self::FACTS_CHANGED => [
            'কিছু তথ্য বদলেছে। নতুন হিসাবটি দেখে নিন:',
            'Kichu tottho bodleche. Notun hisab ta dekhe nin:',
            'Something has changed. Please check the new summary:',
        ],
        self::REPLACES => [
            'এটি আপনার অর্ডার #:order এর বদলে হবে।',
            'Eta apnar order #:order er bodole hobe.',
            'This will replace your order #:order.',
        ],
        self::SECOND_ORDER => [
            'এটি একটি আলাদা নতুন অর্ডার। অর্ডার #:order আগের মতোই থাকবে।',
            'Eta alada notun order. Order #:order ager motoi thakbe.',
            'This is a separate new order. Order #:order stays as it is.',
        ],
        self::PRODUCTS => ['পণ্যের দাম', 'Ponner dam', 'Products'],
        self::DELIVERY => ['ডেলিভারি', 'Delivery', 'Delivery'],
        self::COD_FEE => ['ক্যাশ অন ডেলিভারি ফি', 'Cash on delivery fee', 'Cash-on-delivery fee'],
        self::TOTAL => ['মোট', 'Mot', 'Total'],
        self::NOT_SET => [
            'এখনো ঠিক হয়নি, আমাদের টিম আপনাকে জানাবে',
            'ekhono thik hoyni, amader team apnake janabe',
            'not set yet, our team will tell you',
        ],
        self::ADVANCE_ASK => [
            'চাইলে :amount অগ্রিম দিতে পারেন।',
            'Chaile :amount advance dite paren.',
            'You may pay :amount in advance if you like.',
        ],
        self::ADVANCE_REQUIRED => [
            'আমাদের টিম :amount অগ্রিম চায়।',
            'Amader team :amount advance chay.',
            'Our team asks for :amount in advance.',
        ],
        self::PREPAID => [
            'ডেলিভারির আগে পুরো টাকা দিতে হবে।',
            'Delivery er age puro taka dite hobe.',
            'The full amount is paid before delivery.',
        ],
        self::HOW_TO_PAY => ['পেমেন্ট করার নিয়ম:', 'Payment korar niyom:', 'How to pay:'],
        self::HOW_TO_PAY_NOT_SET => [
            'কীভাবে পেমেন্ট করবেন, আমাদের টিম আপনাকে জানাবে।',
            'Kivabe payment korben, amader team apnake janabe.',
            'Our team will tell you how to pay.',
        ],
        self::ASK_FOR_YES => [
            'সব ঠিক থাকলে "নিশ্চিত করছি" চাপুন বা "হ্যাঁ" লিখুন। কিছু বদলাতে চাইলে লিখে জানান।',
            'Shob thik thakle "Confirm korchi" chapun ba "ha" likhun. Kichu bodlate chaile likhe janan.',
            'If everything is right, press "Confirm" or write "yes". To change something, write what.',
        ],
        // Messenger shows at most 20 characters of a button.
        self::BUTTON_CONFIRM => ['নিশ্চিত করছি', 'Confirm korchi', 'Confirm'],
        self::BUTTON_CHANGE => ['বদলাতে চাই', 'Bodlate chai', 'Change'],
        self::ASK_CHANGE => ['কী বদলাতে চান, লিখুন।', 'Ki bodlate chan, likhun.', 'What would you like to change?'],
        self::ORDER_RECEIVED => [
            'আপনার অর্ডার নেওয়া হয়েছে, ধন্যবাদ। অর্ডার নম্বর #:order। আমাদের টিম দেখে নিশ্চিত করবে।',
            'Apnar order neoya hoyeche, dhonnobad. Order number #:order. Amader team dekhe confirm korbe.',
            'Your order has been taken, thank you. Order number #:order. Our team will check and confirm it.',
        ],
        self::TOTAL_KNOWN => [
            'অর্ডার #:order: ডেলিভারি :delivery, মোট :total।',
            'Order #:order: delivery :delivery, mot :total.',
            'Order #:order: delivery :delivery, total :total.',
        ],
        self::APPROVED => [
            'আমাদের টিম আপনার অর্ডার #:order নিশ্চিত করেছে।',
            'Amader team apnar order #:order confirm koreche.',
            'Our team has confirmed your order #:order.',
        ],
        self::CANCELLED => [
            'আপনার অর্ডার #:order বাতিল হয়েছে।',
            'Apnar order #:order cancel hoyeche.',
            'Your order #:order has been cancelled.',
        ],
        self::STATUS_PENDING => [
            'অর্ডার #:order আমাদের টিম এখনো নিশ্চিত করেনি।',
            'Order #:order amader team ekhono confirm koreni.',
            'Our team has not confirmed order #:order yet.',
        ],
        self::ASK_CANCEL => ['অর্ডার #:order বাতিল করবেন?', 'Order #:order cancel korben?', 'Do you want to cancel order #:order?'],
        self::BUTTON_CANCEL => ['হ্যাঁ, বাতিল', 'Ha, cancel', 'Yes, cancel'],
        self::BUTTON_KEEP => ['না, থাক', 'Na, thak', 'No, keep it'],
    ];

    /**
     * @param  self::*  $text
     * @param  array<string, string>  $values  Such as [':order' => '12'].
     */
    public static function get(string $text, CustomerLanguage $language, array $values = []): string
    {
        return strtr(self::TEXTS[$text][match ($language) {
            CustomerLanguage::Bangla => 0,
            CustomerLanguage::Banglish => 1,
            CustomerLanguage::English => 2,
        }], $values);
    }

    /** An amount as customers read it everywhere: "1200 টাকা", "1200 taka", "1200 BDT". */
    public static function money(string $amount, string $currency, CustomerLanguage $language): string
    {
        $amount = (string) preg_replace('/\.00$/', '', $amount);
        if ($currency !== 'BDT') {
            return "{$amount} {$currency}";
        }

        return $amount.' '.match ($language) {
            CustomerLanguage::Bangla => 'টাকা',
            CustomerLanguage::Banglish => 'taka',
            CustomerLanguage::English => 'BDT',
        };
    }
}
