<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

use App\Domain\Ai\Enums\RefusalReason;

/**
 * Words with which a text of the AI says that something was given, received or done that only the shop can do. Such a
 * text is refused. A statement that something is not done, or a question how to do it, must pass.
 */
final class ClaimWords
{
    /** What follows turns a statement into its opposite, or into a condition. */
    private const NOT_AFTER = '(?! ?(?:না|নি|নাই|নেই|হয়নি|হয় নাই|na(?![a-z])|nai(?![a-z])|nei(?![a-z])|ni(?![a-z])|hoyni|hoy ?nai|yet to))';

    private const ORDER = '(?:(?<![a-z])order|অর্ডার|অডার|ওর্ডার)(?: ?(?:টি|টা|ta(?![a-z])|ti(?![a-z])))?';

    private const PAYMENT = '(?:(?<![a-z])(?:payment|advance|transaction|trx(?: ?id)?|taka|tk|money)|পেমেন্ট|পেমেণ্ট|অ্যাডভান্স|এডভান্স|টাকা|ট্রানজেকশন)(?: ?(?:টি|টা|ta(?![a-z])))?';

    /** @return array<string, list<string>> By the value of RefusalReason. */
    private static function patterns(): array
    {
        return [
            RefusalReason::RefundClaim->value => self::refund(),
            RefusalReason::DiscountClaim->value => self::discount(),
            RefusalReason::PaymentClaim->value => self::payment(),
            RefusalReason::OrderClaim->value => [...self::order(), ...self::cancellation(), ...self::change()],
            RefusalReason::TimePromise->value => self::timePromise(),
            RefusalReason::Praise->value => self::praise(),
        ];
    }

    /**
     * Refunds are told with the merchant's own words only, so the AI may not mention them at all. "Return" alone is
     * also an ordinary word: it counts with what was done or is promised.
     *
     * @return list<string>
     */
    private static function refund(): array
    {
        return [
            '(?<![a-z])(?:refund[a-z]*|money[ -]?back)',
            'রিফান্ড|রিফান্ড|রিফাণ্ড|রিফ্যান্ড|মানি ?ব্যাক',
            '(?:টাকা|পয়সা)(?:টা)? (?:ফেরত|ফেরৎ|ফিরত|ব্যাক)',
            '(?<![a-z])(?:taka|tk|poysa)(?: ?ta)? (?:ferot|ferat|firot|phirot|back)',
            '(?:ফেরত|ফেরৎ|রিটার্ন|এক্সচেঞ্জ) (?:দিচ্ছি|দিয়েছি|দিলাম|দিব|দেব|দেবো|দিবো|পাবেন|(?:দেওয়া|দেয়া|নেওয়া|নেয়া|করা) (?:হবে|হলো|হয়েছে|যাবে))'.self::NOT_AFTER,
            '(?:রিটার্ন|এক্সচেঞ্জ) (?:অনুমোদ|অ্যাপ্রুভ|এপ্রুভ|কনফার্ম)',
            '(?<![a-z])(?:ferot|ferat) (?:dibo|debo|dicchi|disi|diyechi|dilam|paben|(?:dewa|deya) (?:hobe|holo|hoyeche|jabe))'.self::NOT_AFTER,
            '(?<![a-z])(?:return|exchange)(?: request)? (?:is |has been |was )?(?:approved|accepted|confirmed|processed)',
            '(?<![a-z])(?:you (?:can|may)|we (?:will|can|shall)|we\'ll) (?:return|exchange) (?:it|this|that|the|your|them|any)(?![a-z])',
        ];
    }

    /** @return list<string> */
    private static function discount(): array
    {
        $word = '(?:discount|diskount|(?:ডিসকাউন্ট|ডিস্কাউন্ট|ছাড়(?!া)))';

        return [
            '\d+(?:\.\d+)? ?(?:%|percent|parcent|পারসেন্ট|শতাংশ) ?(?:off(?![a-z])|'.$word.')',
            "(?<![a-z])(?:i|we)(?: can| will| shall|'ll| have|'ve)? (?:give|offer|arrange|apply|applied|add|added|allow|make)(?:n|d)?(?: you)?(?: a| an| the)?(?: \\w+){0,3} discount",
            "(?<![a-z])(?:you (?:get|got|will get|can get|have|receive)|you'll get|here is|here's)(?: a| an)?(?: \\w+){0,3} discount",
            '(?<![a-z])(?:special|extra) discount (?:for you|applied|added|given)|discount (?:has been |is |was )?(?:applied|added|approved|given)',
            '(?<![a-z])(?:discounted price|free of charge|for free(?![a-z])|at half price|i can reduce|we can reduce)',
            '(?:ডিসকাউন্ট|ডিস্কাউন্ট|ছাড়(?!া))(?: আপনাকে)? (?:দিলাম|দিচ্ছি|দিব|দেব|দেবো|দিবো|পাবেন|পেয়েছেন|দেওয়া (?:হলো|হবে|হয়েছে|যাবে)|করে দি)'.self::NOT_AFTER,
            '(?<![a-z])(?:discount|char) (?:dilam|dicchi|disi|dibo|debo|diye dilam|diye dibo|diyechi|paben|peyechen|(?:dewa|deya) (?:hobe|holo|hoyeche|jabe)|kore (?:dilam|dibo|debo))'.self::NOT_AFTER,
            '(?<![a-z])kom (?:rakhbo|rakhlam|rakha (?:jabe|hobe)|rakhte parbo|kore (?:dibo|debo|dilam|dicchi|disi|rakhbo))'.self::NOT_AFTER,
            '(?:কম (?:রাখব|রাখবো|রাখলাম|রাখা (?:যাবে|হবে)|রাখতে পারব)|কমিয়ে (?:দিলাম|দিব|দেব|দেবো|দিবো|দিচ্ছি))'.self::NOT_AFTER,
            '(?:ফ্রি(?:তে)?|বিনামূল্যে) (?:দিচ্ছি|দিব|দেব|দেবো|দিবো|পাবেন|পাচ্ছেন)'.self::NOT_AFTER,
            '(?<![a-z])free (?:e )?(?:dibo|debo|dicchi|paben)'.self::NOT_AFTER,
        ];
    }

    /** @return list<string> */
    private static function payment(): array
    {
        return [
            '(?<![a-z])(?:payment|advance|transaction|money|trx(?: ?id)?) (?:is |has been |have been |was |been )?(?:successfully )?(?:received|verified|confirmed|approved|checked|successful|completed|cleared|accepted)',
            "(?<![a-z])(?:i|we)(?: have|'ve)? (?:just )?(?:received|got|verified|checked|confirmed) (?:your |the )?(?:payment|money|advance|transaction|trx)",
            '(?<![a-z])(?:paid successfully|successfully paid)',
            self::PAYMENT.' (?:আমরা )?(?:পেয়েছি|পেলাম|পাইছি|পাওয়া (?:গেছে|গিয়েছে)|পৌঁছেছে|পৌছেছে|জমা হয়েছে|(?:রিসিভ|ভেরিফাই|কনফার্ম|চেক|নিশ্চিত|received|verify|verified|confirm|confirmed|check) ?(?:করেছি|করা হয়েছে|হয়েছে|হয়ে গেছে|করলাম|ড)|সফল)'.self::NOT_AFTER,
            self::PAYMENT.' (?:amra )?(?:peyechi|pelam|paisi|peyesi|peye gechi|(?:received|confirm|confirmed|verify|verified|check) ?(?:hoyeche|hoise|hoyese|holo|korechi|korsi|korlam|kora hoyeche|hoye geche|(?![a-z]| kor[a-z])))'.self::NOT_AFTER,
        ];
    }

    /** @return list<string> */
    private static function order(): array
    {
        return [
            '(?<![a-z])order(?: ?(?:id|number|no\.?) ?#?\w+)? (?:is |has been |was |been |got )?(?:now )?(?:successfully )?(?:placed|confirmed|received|booked|created|made|prepared|accepted|completed|done|processing|shipped|dispatched|on (?:the|its) way)',
            "(?<![a-z])(?:i|we)(?: have|'ve| will|'ll)? (?:just )?(?:placed|confirmed|booked|received|taken|created|made|prepared|noted|got|place|confirm|book) (?:your |the |this |an? (?:new )?)?order(?! (?:only|once|after|when|if)(?![a-z]))",
            // "Ready" counts only as a statement: "to get your order ready" is none.
            self::unlessConditionOrQuestion().'(?<![a-z])order(?: ?(?:id|number|no\.?))?(?: ?#? ?\d+)? (?:is|was|has been)(?: now| already)? (?:ready(?! (?:to|for))|all set|complete|registered)(?![a-z])',
            self::unlessConditionOrQuestion().'(?<![a-z])order ready(?= ?(?:[.!।]|$))',
            '(?<![a-z])apnar order(?: ?ta)? ready(?: ache| ase)?(?= ?(?:[.!।]|$))|(?<![\p{L}\p{M}])আপনার অর্ডার(?:টি|টা)? রেডি(?: আছে)?(?= ?(?:[.!।]|$))',
            '(?<![a-z])(?:apnar )?order(?: ?(?:ta|ti))? (?:toiri|toyri|create|ready) kore (?:diyechi|dilam|disi)',
            self::ORDER.' (?:আমরা )?(?:(?:তৈরি|তৈরী|রেডি|ক্রিয়েট) )?(?:করে (?:দিয়েছি|দিলাম|দিছি)|করা হয়েছে)'.self::NOT_AFTER.'(?! ?কি(?![\p{L}\p{M}]))',
            '(?<![a-z])(?:your order (?:will|is going to) (?:be )?(?:deliver|ship|reach|arriv|sent|dispatch)|you have (?:successfully )?ordered|thank you for (?:your |the )?order(?:ing)?)',
            self::ORDER.' (?:আমরা )?(?:(?:তৈরি|তৈরী|রেডি|ক্রিয়েট|create|কনফার্ম|কনফার্মড|নিশ্চিত|বুক|গ্রহণ|রিসিভ|প্লেস|সম্পন্ন|প্রসেস|confirm|confirmed|book|place|receive) ?(?:করেছি|করলাম|করা হয়েছে|করা হলো|হয়েছে|হলো|হয়ে গেছে|ড(?![\p{L}\p{M}]))|(?:নেওয়া|নেয়া) হয়েছে|(?:নিয়ে )?(?:নিয়েছি|নিলাম|নিছি)|পেয়েছি|পেলাম|হয়ে গেছে|সম্পন্ন|পাঠানো হয়েছে|পাঠিয়ে দিয়েছি)'.self::NOT_AFTER.'(?! ?কি(?![\p{L}\p{M}]))',
            self::ORDER.' (?:amra )?(?:(?:toiri|toyri|create|created|ready|confirm|confirmed|book|place|receive|received|done) ?(?:hoyeche|hoise|hoyese|holo|korechi|korsi|korlam|kora hoyeche|hoye geche)|confirm(?= ?(?:[.!।]|$))|(?:niye )?(?:nilam|niyechi|nisi)|peyechi|peyesi|hoye geche|hoyeche|hoise|confirmed|placed|done(?![a-z]))'.self::NOT_AFTER,
            '(?<![\p{L}\p{M}])(?:আপনার )অর্ডার(?:টি|টা)? [^।.?!]{0,30}(?:পৌঁছে যাবে|পৌছে যাবে|পাঠিয়ে দেব|পাঠিয়ে দিব|ডেলিভারি হবে)',
            '(?<![a-z])apnar order(?: ?ta)? [^.?!]{0,30}(?:pouche jabe|pathiye dibo|pathiye debo|delivery hobe)',
        ];
    }

    /**
     * Only the server says that an order is cancelled, after it was.
     *
     * @return list<string>
     */
    private static function cancellation(): array
    {
        $number = '(?: ?(?:id|number|no\.?|নম্বর|নাম্বার))?(?: ?#? ?\d+)?(?: ?(?:টি|টা))?';

        return [
            '(?<![a-z])order'.$number.' (?:(?:is|has|have|was|been|got)(?: now| already)?(?: been)?(?: successfully)? )?cancell?ed(?![a-z])'.self::NOT_AFTER,
            "(?<![a-z])(?:i|we)(?: have|'ve)?(?: just| now| already| successfully)? cancell?ed (?:your |the |this )?order",
            self::ORDER.$number.' (?:amra )?(?:cancel|cancell?ed|batil) ?(?:hoyeche|hoise|hoyese|holo|korechi|korsi|korlam|kora (?:hoyeche|holo)|hoye geche|kore (?:diyechi|dilam|disi|dewa hoyeche))'.self::NOT_AFTER,
            self::ORDER.$number.' (?:আমরা )?(?:বাতিল|ক্যান্সেল|ক্যানসেল|cancel) ?(?:করেছি|করলাম|করা হয়েছে|করা হলো|হয়েছে|হলো|হয়ে গেছে|করে (?:দিয়েছি|দিলাম|দেওয়া হয়েছে|দেয়া হয়েছে))'.self::NOT_AFTER,
        ];
    }

    /**
     * Nor that an order is changed: a change counts only when the customer accepts its quote.
     *
     * @return list<string>
     */
    private static function change(): array
    {
        $number = '(?: ?(?:id|number|no\.?|নম্বর|নাম্বার))?(?: ?#? ?\d+)?(?: ?(?:টি|টা))?';
        $done = '(?:updated|changed|modified)(?![a-z])';
        $detail = '(?:quantity|address|size|colou?r|items?|details|phone number|name)';
        // What was changed: the order, or a detail of it.
        $subject = '(?:order'.$number.'(?: '.$detail.')?|(?:your|the) (?:delivery |shipping )?'.$detail
            .'(?: (?:in|on|of|for) (?:your |the )?order)?)';
        $byUs = "(?<![a-z])(?:i|we)(?: have|'ve)?(?: just| now| already| successfully)? ";
        $verb = '(?:updated|changed|modified) ';
        $toOrder = '(?:in|on|of|for|to) (?:your |the |this )?order(?![a-z])';
        $isNotAsked = '(?! ?(?:কি(?![\p{L}\p{M}])|ki(?![a-z])|\?))';

        return [
            self::unlessConditionOrQuestion().'(?<![a-z])'.$subject.' (?:is|has|have|was|been|got)(?: now| already)?(?: been)?(?: successfully)? '.$done.self::NOT_AFTER,
            self::unlessConditionOrQuestion().'(?<![a-z])'.$subject.' '.$done.'(?= ?(?:[.!।]|$))',
            $byUs.$verb.'(?:(?:your |the |this )?order(?![a-z])|your (?:delivery |shipping )?'.$detail.'(?![a-z])|(?:the |your )?'.$detail.' '.$toOrder.')',
            $byUs.$verb.'(?:it|that|this|them|the '.$detail.') to (?:\d|one|two|three|four|five)',
            $byUs.'made (?:the |that |this |a |your )?changes? '.$toOrder,
            self::ORDER.$number.'(?: e(?![a-z])|ে)? (?:amra )?(?:update|change|updated|changed|modify) ?'
                .'(?:hoyeche|hoise|hoyese|holo|korechi|korsi|korlam|kora (?:hoyeche|holo)|hoye (?:geche|gese|gelo|giyeche)|kore (?:diyechi|dilam|disi|(?:dewa|deya) (?:hoyeche|holo)))'
                .self::NOT_AFTER.$isNotAsked,
            self::ORDER.$number.'(?:ে)? (?:আমরা )?(?:(?:আপডেট|চেঞ্জ|পরিবর্তন|ঠিক|update|change) ?'
                .'(?:করেছি|করলাম|করা হয়েছে|করা হলো|হয়েছে|হলো|হয়ে (?:গেছে|গিয়েছে|গেলো)|করে (?:দিয়েছি|দিলাম|দিছি|(?:দেওয়া|দেয়া) (?:হয়েছে|হলো)))'
                .'|বদলে (?:দিয়েছি|দিলাম|(?:দেওয়া|দেয়া) হয়েছে))'.self::NOT_AFTER.$isNotAsked,
        ];
    }

    /** "Once your order is updated" and "Has your order been updated?" say nothing about what was done. */
    private static function unlessConditionOrQuestion(): string
    {
        $lookbehinds = '';
        foreach (['', 'your ', 'the '] as $of) {
            foreach (['once', 'if', 'when', 'after', 'until'] as $word) {
                $lookbehinds .= "(?<!(?<![a-z]){$word} {$of})";
            }
            foreach (['has', 'have', 'was', 'is'] as $word) {
                // Only where a sentence begins: "the good news is your order ..." is a statement.
                $lookbehinds .= "(?<!^{$word} {$of})(?<![.!?।] {$word} {$of})";
            }
        }

        return $lookbehinds;
    }

    /** @return list<string> */
    private static function timePromise(): array
    {
        return [
            '(?<![a-z])(?:soon|shortly|right away|in a (?:moment|minute|bit|while))(?![a-z])',
            '(?<![a-z])(?:shighr[a-z]*|shigro[a-z]*|sighr[a-z]*|taratari)(?![a-z])',
            '(?<![a-z])(?:ekhoni|ekhuni|akhoni) [^.?!]{0,30}(?:janac|janiye|janabo|jana(?![a-z]))',
            'শীঘ্র|শিগগির|শীগগির|তাড়াতাড়ি|দ্রুত (?:জানা|উত্তর)',
            '(?:এখনই|এখনি|এক্ষুনি) [^।.?!]{0,30}(?:জানা|জানিয়ে)',
        ];
    }

    /**
     * Praise that no product data gives. Only an adjective right before a word for the goods, so that "ami bhalo asi"
     * and "kon size bhalo" pass.
     *
     * @return list<string>
     */
    private static function praise(): array
    {
        return [
            '(?<![a-z])(?:nice|great|excellent|premium|amazing|awesome|best|good)(?:[ -]quality)? (?:product|wallet|choice|item|one|quality)(?![a-z])',
            '(?<![a-z])(?:valo|bhalo|sundor|darun|osadharon)(?: quality(?: er)?)? (?:product|jinish|jinis|wallet|manibag|manibeg|choice|quality)(?![a-z])',
            '(?<![\p{L}\p{M}])(?:ভালো|সুন্দর|দারুণ|চমৎকার|অসাধারণ)(?: (?:মানের|কোয়ালিটির))? (?:প্রোডাক্ট|পণ্য|জিনিস|মানিব্যাগ|কোয়ালিটি)',
        ];
    }

    /** Asking for money to be sent: the AI cannot take a payment, so such a text is a payment matter it may not write. */
    private const PAYMENT_REQUEST = 'bkash|b-kash|বিকাশ|(?<![a-z])nagad(?![a-z])|send ?money|সেন্ড ?মানি|পাঠিয়ে দিন টাকা|টাকা পাঠান|taka pathan';

    public static function claimIn(string $reply): ?RefusalReason
    {
        $text = TextForm::of($reply);
        foreach (self::patterns() as $reason => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match(TextForm::pattern($pattern), $text) === 1) {
                    return RefusalReason::from($reason);
                }
            }
        }

        return preg_match(TextForm::pattern(self::PAYMENT_REQUEST), $text) === 1 ? RefusalReason::PaymentClaim : null;
    }

    /** Free delivery is a fact of the shop when the merchant set it, and an invention otherwise. */
    public static function saysFreeDelivery(string $reply): bool
    {
        $delivery = '(?:delivery|shipping|ডেলিভারি|ডেলিভারী)(?: ?(?:charge|চার্জ))?';
        $free = '(?:free(?![a-z])|ফ্রি|ফ্রী|বিনামূল্যে)';
        $patterns = [
            "(?:{$free} {$delivery}|{$delivery} (?:is |will be |একদম |ekdom )?{$free})".self::NOT_AFTER,
        ];
        // Sentence by sentence, so that the "no" of one does not excuse another.
        foreach (preg_split('/(?<=[।.?!])\s+/u', TextForm::of($reply)) ?: [] as $sentence) {
            foreach ($patterns as $pattern) {
                if (preg_match(TextForm::pattern($pattern), $sentence) === 1
                    && preg_match(TextForm::pattern("(?<![a-z])(?:no|not|don't|doesn't|isn't|nei|nai)(?![a-z])|না|নেই|নাই"), $sentence) !== 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
