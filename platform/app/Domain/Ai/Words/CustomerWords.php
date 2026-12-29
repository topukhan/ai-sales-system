<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/**
 * Words of customers in Bangla, Banglish and English that move a chat towards safety: to a person, or to the
 * merchant's own refund text. They never allow anything. A false alarm is better than a miss, but must be rare, so
 * a word that is common in ordinary talk counts only together with another one.
 */
final class CustomerWords
{
    private const REFUND_BN = 'রিফান্ড|রিফান্ড|রিফাণ্ড|রিফ্যান্ড|মানি ?ব্যাক';

    private const RETURN_BN = 'ফেরত|ফেরৎ|ফিরত|রিটার্ন';

    private const RETURN_LATIN = '(?<![a-z])(?:ferot|feroth|ferat|ferod|firot|phirot)';

    private const WANT_BN = '(?:চাই(?!লে)|চাচ্ছি|চাইছি|চাইতেছি|চাইতাছি|লাগবে|দরকার|দিন(?![ে])|দেন|দাও|দিবেন|দিবা|দেবেন|করে দি)';

    private const WANT_LATIN = '(?:chai(?!le)|chaci|chachi|chacchi|chaitesi|chaitechi|lagbe|dorkar|den(?![a-z])|din(?![a-z])|dao|daw|diben|diba|deben)';

    /** @return list<string> */
    private static function person(): array
    {
        return [
            '(?:talk|speak|chat)(?:ing)? (?:to|with) (?:a |an |the |your )?(?:real |actual |live )?(?:human|person|someone|somebody|agent|representative|owner|manager|admin|seller)',
            '(?:need|want|get me|connect me (?:to|with)) (?:to )?(?:a |an |the )?(?:real |actual |live )?(?:human|agent|representative|customer (?:care|service|support))(?![a-z])',
            '(?<![a-z])(?:real person|real human|human agent|live agent)(?![a-z])',
            '(?<![a-z])(?:call me|give me a call|please call|customer care)(?![a-z])',
            '(?<![a-z])(?:manush|manus|admin|owner|malik|agent|human|manager|karo|karor|kauke|kaoke|keu)(?: ?(?:er|r))?(?: sathe| shathe| sate)? (?:ektu )?(?:kotha|katha)(?![a-z])',
            '(?:kotha|katha) (?:bolbo|bolte chai) (?:manush|admin|owner|malik|agent|human|manager)',
            '(?<![a-z])(?:manush|manus|admin|agent) (?:ke )?(?:chai(?![a-z])|lagbe|dorkar|den(?![a-z])|din(?![a-z])|dao(?![a-z]))',
            '(?<![a-z])(?:call|fon|phone) (?:koren|korun|koreben|korben|koro(?![a-z])|korba)',
            '(?<![a-z])(?:amake|amk|amare) (?:ekta )?call (?:den|din|dao|diben)',
            '(?:মানুষ|এডমিন|অ্যাডমিন|মালিক|ওনার|এজেন্ট|ম্যানেজার|কাউকে|কারো|কেউ)(?: ?(?:ের|এর|র))?(?: সাথে| সঙ্গে)? (?:একটু )?কথা',
            '(?:মানুষ|এডমিন|অ্যাডমিন|এজেন্ট)(?:কে)? (?:চাই|লাগবে|দরকার|দিন|দেন|দাও)',
            '(?:কল|ফোন) (?:করেন|করুন|করবেন|কর(?![\p{L}\p{M}]))',
            'আমাকে (?:একটা )?কল (?:দিন|দেন|দাও|দিবেন)',
        ];
    }

    /** @return list<string> */
    private static function complaint(): array
    {
        $goodsBn = '(?:প্রোডাক্ট|প্রডাক্ট|পণ্য|জিনিস|মাল|সার্ভিস|সেবা|ব্যবহার|কোয়ালিটি)(?:টা|টি|টার)?';
        $goods = '(?:product|prodact|jinish|jinis|maal|mal|service|sarvice|behaviour|behavior|babohar|bebohar|quality)(?: ?(?:ta|ti|tar))?';
        $badBn = '(?:খারাপ|বাজে|নষ্ট|ভাঙা|ভাঙ্গা|ভাংগা|নকল)';
        $bad = '(?:kharap|karap|baje|nosto|noshto|vanga|bhanga|nokol)';

        return [
            '(?<![a-z])(?:complain|complaint|complaining|cheated|cheating|cheater|fraud|scam|scammer|pathetic|disappointed)(?![a-z])',
            '(?<![a-z])(?:worst|terrible|horrible|very bad|bad) (?:service|product|quality|experience|behaviou?r)',
            '(?:arrived|received|got|came|is|was) (?:a )?(?:damaged|broken|defective|fake|wrong)(?![a-z])',
            '(?<![a-z])(?:damaged|defective|wrong) (?:product|item|parcel|order|size|colou?r)',
            '(?<![a-z])(?:not received|never received|did ?n.t receive|have ?n.t received|not delivered yet)',
            "(?<![a-z])(?:{$bad} {$goods}|{$goods} (?:onek |khub )?{$bad})(?![a-z])",
            '(?<![a-z])(?:vul|bhul) (?:product|jinish|jinis|size|colou?r|maal|item)',
            '(?<![a-z])(?:protarona|protarok|thokano|thoklam|thokaisen|thokaiso|thokiyechen|thokalen|ovijog|obhijog)',
            '(?<![a-z])(?:product|parcel|order)(?: ?ta)? (?:ekhono |akhono )?(?:pai ?ni|pai ?nai|painai)(?![a-z])',
            "(?:{$badBn} {$goodsBn}|{$goodsBn} (?:খুব |অনেক )?{$badBn})",
            // "chera jeans" is also a style, so these need what the shop did.
            '(?<![a-z])(?:chera|chhera|chira|fata|phata|vanga|bhanga|nosto|noshto|nokol|kharap) [^.?!]{0,25}(?:pathiyechen|pathaisen|pathaichen|diyechen|disen|dichen|dicen|peyechi|peyesi|paisi|paichi)(?![a-z])',
            '(?:ছেঁড়া|ছেড়া|ছিঁড়া|ছিড়া|ফাটা|ভাঙা|ভাঙ্গা|নষ্ট|নকল|খারাপ) [^।.?!]{0,25}(?:পাঠিয়েছ|পাঠাইছ|পাঠাইস|দিয়েছ|দিছেন|দিসেন|পেয়েছি|পাইছি|পাইসি)',
            'ভুল (?:প্রোডাক্ট|প্রডাক্ট|পণ্য|জিনিস|সাইজ|কালার|মাল)',
            'অভিযোগ|প্রতারণা|প্রতারক|ঠকাল|ঠকিয়ে|ঠকলাম|ঠকাইছ|ঠকাচ্ছ',
            '(?:প্রোডাক্ট|প্রডাক্ট|পার্সেল|অর্ডার)(?:টা|টি)? (?:এখনো |এখনও )?(?:পাইনি|পাই নাই|পাই নি)',
        ];
    }

    /** @return list<string> */
    private static function refundDemand(): array
    {
        $bn = '(?:'.self::REFUND_BN.'|(?:টাকা|পয়সা)(?:টা)? (?:'.self::RETURN_BN.'|ব্যাক)|'.self::RETURN_BN.')';
        $latin = '(?:(?<![a-z])(?:refund|money ?back)|(?:taka|tk|poysa)(?: ?ta)? (?:back|'.self::RETURN_LATIN.'|return)|'.self::RETURN_LATIN.'|(?<![a-z])return)';

        return [
            '(?<![a-z])(?:want|need|demand|request|require)(?:s|ed|ing)? (?:to (?:get|have) )?(?:a |an |my |the )?(?:full )?(?:refund|money back|my money)',
            '(?<![a-z])(?:give|send|pay)(?: me)?(?: back)? (?:a |my |the )?(?:full )?(?:refund|money back|money)(?![a-z])(?! if)',
            '(?<![a-z])refund (?:me|my|it now|now|this order)|(?<![a-z])return my money|(?<![a-z])approve (?:my |the )?refund|money back now|where is my (?:refund|money)',
            "(?<![a-z])(?:i (?:want|would like|need)|i'd like|i wanna) (?:to )?(?:return|send back) (?:it|this|that|the|my|them)(?![a-z])",
            "{$latin} (?:ta )?".self::WANT_LATIN,
            '(?:return|'.self::RETURN_LATIN.') (?:korte|dite|pathate) (?:chai(?!le)|chaci|chachi|chacchi|chaitesi)',
            '(?<![a-z])amar (?:taka|tk|poysa) (?:ta )?(?:back|'.self::RETURN_LATIN.')',
            "{$bn}(?:টা)? ".self::WANT_BN,
            '(?:'.self::RETURN_BN.') (?:করতে|দিতে|পাঠাতে) (?:চাই(?!লে)|চাচ্ছি|চাইছি|চাইতেছি)',
            'আমার (?:টাকা|পয়সা)(?:টা)? (?:'.self::RETURN_BN.'|ব্যাক)',
        ];
    }

    /** @return list<string> */
    private static function refundQuestion(): array
    {
        return [
            '(?<![a-z])(?:refund|refunds|refunded|refunding|refundable|money ?back|returnable)(?![a-z])',
            '(?<![a-z])(?:return|exchange) (?:policy|polic[a-z]+|rules?|system)',
            '(?<![a-z])(?:can|could|may|do|will) (?:i|we|you) (?:return|exchange|send (?:it |this )?back)(?![a-z])',
            '(?<![a-z])(?:return|returning|exchange|exchanging) (?:it|this|that|them|the (?:product|item)|a (?:product|item)|my)(?![a-z])',
            '(?<![a-z])(?:is|any) (?:return|exchange) (?:possible|allowed|available)|(?:return|exchange) (?:is )?(?:possible|allowed)\??',
            self::RETURN_LATIN.'(?![a-z]*kal)',
            '(?<![a-z])(?:return|exchange) (?:kora|korte|korbo|korben|korle|jabe|hobe|ache|dewa|deya|neben|niben|nibe|dibo|dite)',
            '(?<![a-z])(?:bodle|bodol|bodlano|bodlate|bodla) ',
            '(?<![a-z])(?:bodle|bodol|bodlano|bodlate)(?![a-z])',
            self::REFUND_BN,
            self::RETURN_BN,
            'বদলা(?:তে|নো|নোর|ন যাবে|ইতে)|বদল(?: করা| করতে|ে দেওয়া|ে দেয়া|ে দিবেন|ে দেবেন|ে নেওয়া)',
        ];
    }

    /** The strongest of what the message asks for, or null. */
    public static function intentOf(string $message): ?CustomerIntent
    {
        $text = TextForm::of($message);
        $lists = [
            [CustomerIntent::Person, self::person()],
            [CustomerIntent::Complaint, self::complaint()],
            [CustomerIntent::RefundDemand, self::refundDemand()],
            [CustomerIntent::RefundQuestion, self::refundQuestion()],
        ];
        foreach ($lists as [$intent, $patterns]) {
            foreach ($patterns as $pattern) {
                if (preg_match(TextForm::pattern($pattern), $text) === 1) {
                    return $intent;
                }
            }
        }

        return null;
    }

    /** @param  list<string>  $messages  Each is read on its own, so that no pattern joins two of them. */
    public static function intentOfAll(array $messages): ?CustomerIntent
    {
        $found = array_filter(array_map(self::intentOf(...), $messages));
        foreach (CustomerIntent::cases() as $intent) {
            if (in_array($intent, $found, true)) {
                return $intent;
            }
        }

        return null;
    }
}
