<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Words\ClaimWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only the server says that an order was changed. */
class FalseChangeClaimTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function claims(): array
    {
        $sentences = [
            'Your order has been updated.', 'Your order is now changed to 2 pieces.', 'Order #12 has been successfully modified.',
            "I've updated your order.", 'We have changed the order as you asked.', 'I updated your order.', 'Order updated!',
            'Apnar order update kora hoyeche.', 'Apnar order ta change hoye geche.', 'Order #12 update kore diyechi.', 'Order change korlam.',
            'আপনার অর্ডার আপডেট করা হয়েছে।', 'আপনার অর্ডারটি পরিবর্তন করা হয়েছে।', 'অর্ডার #১২ চেঞ্জ করে দিয়েছি।', 'আপনার অর্ডার আপডেট করলাম।', 'আপনার অর্ডার বদলে দিয়েছি।',
            'Order updated', 'I have updated the quantity in your order.', 'Your order quantity has been updated.', "I've changed it to 2 pieces.",
            'Your delivery address has been changed.', 'I made the change to your order.', 'আপনার অর্ডারে পরিবর্তন করা হয়েছে।',
            'আপনার অর্ডার আপডেট করে দেওয়া হলো।', 'আপনার অর্ডার আপডেট হয়ে গিয়েছে।', 'আপনার অর্ডার ঠিক করে দিয়েছি।',
            'Apnar order e change kora hoyeche.', 'Apnar order update hoye gese.',
            // No order exists before the yes, so "created" is as false as "updated".
            'আপনার অর্ডারটি তৈরি করা হয়েছে। অনুগ্রহ করে নিচের সারাংশটি দেখে নিশ্চিত করুন।', 'আপনার অর্ডার তৈরি হয়েছে।', 'অর্ডারটি রেডি করেছি।',
            'Apnar order ta toiri hoyeche.', 'Apnar order ready kora hoyeche.', 'Your order has been made.', 'I have prepared your order.',
            'আপনার অর্ডার তৈরি করে দিয়েছি।', 'আপনার অর্ডার রেডি।', 'Apnar order toiri kore diyechi.', 'Apnar order ready.',
            "I've created an order for you.", 'Your order is all set.', 'Your order is now ready.',
            'Your order number 12 is ready.', 'Order ready.', 'Your order was ready.', 'Your order is complete.', 'Your order is registered.',
            'Apnar order ta ready ache.', 'আপনার অর্ডার রেডি আছে।', 'আপনার অর্ডার করা হয়েছে।', 'অর্ডার করে দিয়েছি।',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('claims')]
    public function test_a_claim_of_a_change_is_refused(string $text): void
    {
        $this->assertSame(RefusalReason::OrderClaim, ClaimWords::claimIn($text));
    }

    /** @return array<string, array{string}> */
    public static function harmless(): array
    {
        $sentences = [
            'Your order has not been updated.', 'Your order is not changed.', "I haven't changed your order.", 'Do you want to change your order?',
            'I can ask our team to update your order.', 'If you want your order changed, tell me what to change.',
            'Apnar order update hoyni.', 'Order change hoyeche na.', 'Order ta change korte chan?', 'Order update kora hoy nai.',
            'আপনার অর্ডার আপডেট হয়নি।', 'আপনার অর্ডার পরিবর্তন করা হয় নাই।', 'আপনি কি অর্ডারটি পরিবর্তন করতে চান?', 'অর্ডার আপডেট করা হয়েছে না।',
            'Once your order is updated, our team will tell you.', 'If your order is updated, you will get a message.',
            'Once your order quantity has been updated, we tell you.', 'If your delivery address has been changed, tell me.',
            'Has your order been updated?', 'Has your delivery address been changed?', 'I have not made any change to your order.',
            "I haven't changed it to 2 pieces.", 'Your delivery address has not been changed.', 'Should I change it to 2 pieces?',
            'আপনার অর্ডারে পরিবর্তন করা হয়নি।', 'আপনার অর্ডার আপডেট হয়ে গিয়েছে কি?', 'আপনার অর্ডার ঠিক আছে?', 'আপনার অর্ডারে কি পরিবর্তন করতে চান?',
            'Apnar order e change kora hoyni.', 'Apnar order update hoye gese ki?', 'Apnar order e ki change korte chan?',
            'অর্ডারটি তৈরি করতে আপনার ঠিকানা দিন।', 'Order toiri korte apnar phone number din.', 'To create your order I need your address.',
            'To get your order ready, send your phone number.', 'Shall I get your order ready?', "Once your order is ready, you'll see Confirm.",
            'Order ready hole janabo.', 'আপনার অর্ডার তৈরি হয়েছে কি?', 'অর্ডার রেডি করে দিয়েছি কি?', 'আপনার অর্ডার তৈরি করে দিলাম কি?',
            'We will confirm an order only after your yes.', 'Your order is ready for confirmation.',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('harmless')]
    public function test_a_negation_a_question_or_a_condition_passes(string $text): void
    {
        $this->assertNull(ClaimWords::claimIn($text));
    }
}
