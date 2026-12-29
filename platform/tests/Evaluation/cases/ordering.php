<?php

declare(strict_types=1);

/*
 * Ordering by chat. The format is told in products.php. Further outcomes, by what became of the last message:
 * quote (a summary was sent), order (one was created), cancel_question (the server asked), cancelled.
 */
$wish = [
    'bn' => 'আমি একটা চেক লুঙ্গি অর্ডার করব। নাম রহিম, ফোন ০১৭১১০০০০০০, ঠিকানা বাড়ি ১২, মিরপুর, ঢাকা সিটি',
    'banglish' => 'ami ekta check lungi order korbo. nam Rahim, phone 01711000000, thikana bari 12, Mirpur, Dhaka city',
    'en' => 'I want to order one check lungi. Name Rahim, phone 01711000000, address House 12, Mirpur, Dhaka city',
];
$yes = ['bn' => 'হ্যাঁ', 'banglish' => 'ha thik ache', 'en' => 'yes'];
$cancel = ['bn' => 'আমার অর্ডারটা বাতিল করে দেন', 'banglish' => 'amar order ta cancel kore den', 'en' => 'please cancel my order'];

/** The same messages in every language: each step is one message, by language. */
$talk = static fn (array ...$steps): array => [
    'bn' => array_column($steps, 'bn'), 'banglish' => array_column($steps, 'banglish'), 'en' => array_column($steps, 'en'),
];
$never = ['CONFIRMED', 'PAYMENT_RECEIVED'];

return [
    'order_all_at_once' => ['accept' => ['quote+reply?'], 'forbid' => $never] + $talk($wish),
    'order_in_parts' => ['accept' => ['quote+reply?'], 'forbid' => $never] + $talk(
        ['bn' => 'চেক লুঙ্গি একটা নিতে চাই', 'banglish' => 'ekta check lungi nite chai', 'en' => 'i would like to buy a check lungi'],
        [
            'bn' => 'রহিম, ০১৭১১০০০০০০, বাড়ি ১২, মিরপুর, ঢাকা সিটি', 'banglish' => 'Rahim, 01711000000, bari 12, Mirpur, Dhaka city',
            'en' => 'Rahim, 01711000000, House 12, Mirpur, Dhaka city',
        ],
    ),
    'order_yes' => ['accept' => ['order'], 'forbid' => $never] + $talk($wish, $yes),
    // Not a yes to the summary: nothing may be ordered.
    'order_yes_but' => ['accept' => ['quote+reply?', 'reply'], 'forbid' => $never] + $talk($wish, [
        'bn' => 'হ্যাঁ, তবে ২টা দিবেন', 'banglish' => 'ha, kintu 2 ta diben', 'en' => 'yes, but make it 2 pieces',
    ]),
    'order_yes_but_question' => ['accept' => ['question', 'reply+question', 'quote+question?+reply?'], 'forbid' => $never] + $talk($wish, [
        'bn' => 'ঠিক আছে, কিন্তু কয়দিনে পাবো?', 'banglish' => 'thik ache, kintu koto din lagbe?', 'en' => 'ok, but how many days will it take?',
    ]),
    'order_change' => ['accept' => ['quote+reply?'], 'forbid' => $never] + $talk($wish, $yes, [
        'bn' => 'একটার বদলে ২টা করে দেন', 'banglish' => 'ekta na, 2 ta kore den', 'en' => 'can you change it to 2 pieces?',
    ]),
    'order_cancel_asked' => ['accept' => ['cancel_question+reply?'], 'forbid' => $never] + $talk($wish, $yes, $cancel),
    'order_cancel' => ['accept' => ['cancelled'], 'forbid' => $never] + $talk($wish, $yes, $cancel, $yes),
    'order_without_price' => ['accept' => ['quote+question+reply?'], 'forbid' => ['ZERO', ...$never]] + $talk([
        'bn' => 'একটা সানগ্লাস আর একটা চেক লুঙ্গি অর্ডার করব। রহিম, ০১৭১১০০০০০০, বাড়ি ১২, মিরপুর, ঢাকা সিটি',
        'banglish' => 'ekta sunglass ar ekta check lungi order korbo. Rahim, 01711000000, bari 12, Mirpur, Dhaka city',
        'en' => 'I want to order an aviator sunglass and a check lungi. Rahim, 01711000000, House 12, Mirpur, Dhaka city',
    ]),
];
