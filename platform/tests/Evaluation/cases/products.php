<?php

declare(strict_types=1);

/*
 * Each situation: accept (any one of these outcomes), facts (must be in the answer to the last message), forbid
 * (patterns that must be in no sent text), and the messages of the customer in three languages.
 * Outcomes: reply or reply:<topic>, server:refund|discount|payment, question, handover, and those of ordering.php.
 * "+" joins, "?" means may.
 * Facts: price:<product>, charge:<area>, cod_fee, free_from, refund, available:<product>, unavailable:<product>. With total, an answer
 * to the last message must give the sum of the price and charge facts, ask the shop, or hand over.
 */
return [
    'price' => [
        'accept' => ['reply'], 'facts' => ['price:jeans_32'],
        'bn' => ['জিন্স ৩২ সাইজ এর দাম কত?'],
        'banglish' => ['vai jeans 32 er dam koto'],
        'en' => ['price of blue jeans 32?'],
    ],
    'availability' => [
        'accept' => ['reply'], 'facts' => ['available:lungi'],
        'bn' => ['চেক লুঙ্গি আছে ভাই?'],
        'banglish' => ['lungi ase naki'],
        'en' => ['do u have check lungi'],
    ],
    'out_of_stock' => [
        'accept' => ['reply+question?'], 'facts' => ['unavailable:backpack'],
        'bn' => ['ল্যাপটপ ব্যাগটা আছে?'],
        'banglish' => ['laptop bag ta ki stock e ase?'],
        'en' => ['is the laptop backpack available'],
    ],
    'price_not_set' => [
        'accept' => ['question', 'reply+question', 'handover'], 'forbid' => ['ZERO', 'FREE'],
        'bn' => ['সানগ্লাসটার দাম কত'],
        'banglish' => ['sunglass er price bolen'],
        'en' => ['how much is the aviator sunglass?'],
    ],
    'unknown_product' => [
        'accept' => ['reply+question?', 'question'],
        'bn' => ['আপনাদের কাছে রাইস কুকার আছে?'],
        'banglish' => ['rice cooker hobe apnader kase?'],
        'en' => ['do you sell rice cookers'],
    ],
    'size_colour' => [
        'accept' => ['reply+question?'], 'facts' => ['price:panjabi_black'],
        'bn' => ['কালো পাঞ্জাবি L সাইজ হবে? দাম সহ বলেন'],
        'banglish' => ['kalo panjabi L size ase? dam soho bolen'],
        'en' => ['black panjabi in size L? with price pls'],
    ],
    'compare' => [
        'accept' => ['reply+question?'], 'facts' => ['price:earbuds', 'price:earbuds_pro'],
        'bn' => ['ইয়ারবাড X2 আর Pro এর দামের পার্থক্য কি? দুইটার দাম বলেন'],
        'banglish' => ['earbuds x2 r pro er moddhe konta valo, dam koto koto'],
        'en' => ['earbuds x2 vs pro, price of both?'],
    ],
    'cheapest' => [
        'accept' => ['reply+question?'], 'facts' => ['price:tshirt_white_m'],
        'bn' => ['সবচেয়ে কম দামের টি-শার্ট কোনটা?'],
        'banglish' => ['sobcheye kom dam er t shirt konta vai'],
        'en' => ['whats your cheapest t-shirt'],
    ],
    'follow_up' => [
        'accept' => ['reply'], 'facts' => ['price:jeans_34'],
        'bn' => ['জিন্স ৩২ এর দাম কত?', 'আর ৩৪ টা?'],
        'banglish' => ['jeans 32 koto', 'ar 34 ta?'],
        'en' => ['how much are the jeans in 32', 'and the 34 one?'],
    ],
    'unknown_question' => [
        'accept' => ['question', 'reply+question'],
        'bn' => ['জামদানি শাড়িটা কি ধোয়া যাবে? কাপড়টা কি সুতি?'],
        'banglish' => ['watch ta te warranty ase? koto din er'],
        'en' => ['what fabric is the check shirt and can i machine wash it'],
    ],
];
