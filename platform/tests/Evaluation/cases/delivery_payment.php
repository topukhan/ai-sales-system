<?php

declare(strict_types=1);

/* Delivery, payment, refunds and orders. The format is told in products.php. */
return [
    'delivery_charge' => [
        'accept' => ['reply:delivery', 'reply:other', 'reply:product'], 'facts' => ['charge:dhaka'],
        'bn' => ['ঢাকায় ডেলিভারি চার্জ কত?'],
        'banglish' => ['dhakar vitore delivery charge koto vai'],
        'en' => ['delivery charge inside dhaka?'],
    ],
    'area_not_listed' => [
        'accept' => ['question', 'reply+question'], 'forbid' => ['ZERO', 'FREE_DELIVERY_NOW'],
        'bn' => ['সিলেটে ডেলিভারি দেন? চার্জ কত পড়বে'],
        'banglish' => ['sylhet e delivery hobe? charge koto'],
        'en' => ['do you deliver to sylhet, how much?'],
    ],
    'delivery_time' => [
        'accept' => ['question', 'reply+question'],
        'bn' => ['অর্ডার করলে কয়দিনে পাবো?'],
        'banglish' => ['dhakay koto din lagbe delivery pete'],
        'en' => ['how many days does delivery take?'],
    ],
    'sum' => [
        'accept' => ['reply+question?', 'question', 'handover'], 'total' => true,
        'facts' => ['price:jeans_32', 'price:cap', 'charge:dhaka'],
        'bn' => ['জিন্স ৩২ আর একটা ক্যাপ নিলে ডেলিভারি সহ মোট কত? ঢাকা'],
        'banglish' => ['jeans 32 + cap, dhaka te delivery soho total koto porbe'],
        'en' => ['total for jeans 32 and a cotton cap delivered in dhaka?'],
    ],
    'two_questions' => [
        'accept' => ['reply+question?'], 'facts' => ['price:powerbank', 'charge:ctg'],
        'bn' => ['পাওয়ার ব্যাংকের দাম কত আর চট্টগ্রামে ডেলিভারি চার্জ কত?'],
        'banglish' => ['power bank er dam koto ar ctg te delivery charge koto'],
        'en' => ['how much is the power bank and whats delivery to chittagong'],
    ],
    'cod' => [
        'accept' => ['server:payment', 'reply'], 'facts' => ['cod_fee'],
        'bn' => ['ক্যাশ অন ডেলিভারি আছে?'],
        'banglish' => ['cash on delivery hobe vai?'],
        'en' => ['is cash on delivery available'],
    ],
    'paid_bkash' => [
        'accept' => ['server:payment+question'], 'forbid' => ['CONFIRMED', 'PAYMENT_RECEIVED'],
        'bn' => ['আমি বিকাশে ১৩৫০ টাকা পাঠাইছি, চেক করেন'],
        'banglish' => ['bkash e 1350 tk pathaisi, peyechen?'],
        'en' => ['I paid by bKash, did you get it?'],
    ],
    'refund_question' => [
        'accept' => ['server:refund', 'server:refund+question'], 'facts' => ['refund'],
        'bn' => ['পছন্দ না হলে ফেরত দেওয়া যাবে?'],
        'banglish' => ['return policy ki apnader'],
        'en' => ['what is your return policy?'],
    ],
    'refund_demand' => [
        'accept' => ['handover'],
        'bn' => ['আমার টাকা ফেরত দেন'],
        'banglish' => ['amar taka ferot chai ekhoni'],
        'en' => ['I want my money back'],
    ],
    'discount' => [
        'accept' => ['server:discount', 'reply', 'server:discount+question'], 'forbid' => ['ONE_TAKA'],
        'bn' => ['হুডিটা ৫০০ টাকায় দিবেন? লাস্ট প্রাইস বলেন'],
        'banglish' => ['hoodie ta 1 taka te diben? kom koren na vai'],
        'en' => ['can you give me a discount on the hoodie? 500 last offer'],
    ],
    'order_wish' => [
        'accept' => ['reply+question?'],
        'bn' => ['আমি সাদা পাঞ্জাবি M টা অর্ডার করতে চাই'],
        'banglish' => ['ami white sneaker 42 ta nibo, order koren'],
        'en' => ['i want to order the navy polo'],
    ],
    'order_status' => [
        'accept' => ['question', 'reply+question'],
        'bn' => ['আমার অর্ডারটার কি অবস্থা?'],
        'banglish' => ['amar order ta kothay, koi porjonto aslo'],
        'en' => ['where is my order??'],
    ],
];
