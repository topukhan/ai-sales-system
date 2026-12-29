<?php

declare(strict_types=1);

namespace App\Domain\Conversations;

/** The language of our own fixed texts to a customer. Banglish is Bangla in Latin letters. */
enum CustomerLanguage: string
{
    case Bangla = 'bn';
    case Banglish = 'banglish';
    case English = 'en';

    /** Common Bangla words that are not also English ones. "taka" is not here: English sentences hold it too. */
    private const WORDS = 'ache|achen|achhe|ami|amar|amake|amra|apni|apnar|apnake|apnader|bhai|vai|apu|bhaiya|vaiya|chai|chan|dam|koto|koyta|lagbe|nai|nei'
        .'|kothay|kobe|kokhon|keno|kivabe|kibhabe|ki|kichu|khobor|kemon|korbo|korben|korte|koren|korun|den|diben|dite|deu|dekhan|dekhi|ektu|eta|oita|ota|ferot'
        .'|theke|hobe|hoy|hoyni|paini|pabo|parbo|parben|thik|dhonnobad|manush|sathe|shathe|bolun|bolen|bolo|ase|asen|naki|pathaisi|pathaisen|peyechen|faltu|ekta|bolte|onek|kharap|valo|bhalo';

    /** @param  list<string|null>  $texts  Newest first. The newest that is clearly Bangla decides; a mere "ok" says nothing. */
    public static function of(array $texts): self
    {
        foreach ($texts as $text) {
            if (preg_match('/\p{Bengali}/u', (string) $text) === 1) {
                return self::Bangla;
            }
            if (preg_match('/\b('.self::WORDS.')\b/iu', (string) $text) === 1) {
                return self::Banglish;
            }
        }

        return self::English;
    }
}
