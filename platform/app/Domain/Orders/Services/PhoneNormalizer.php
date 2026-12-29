<?php

declare(strict_types=1);

namespace App\Domain\Orders\Services;

use App\Domain\Catalog\SearchText;
use App\Domain\Orders\Exceptions\OrderDomainException;

final class PhoneNormalizer
{
    /**
     * Normalizes BD and international E.164 phone numbers (P05), written with Latin or Bangla digits.
     */
    public function normalize(string $rawPhone): string
    {
        $stripped = preg_replace('/[\s\-\(\)\.]+/', '', trim(SearchText::latinDigits($rawPhone))) ?? '';

        if (preg_match('/^01[3-9]\d{8}$/', $stripped) === 1) {
            return '+88'.$stripped;
        }

        if (preg_match('/^8801[3-9]\d{8}$/', $stripped) === 1) {
            return '+'.$stripped;
        }

        if (preg_match('/^\+8801[3-9]\d{8}$/', $stripped) === 1) {
            return $stripped;
        }

        if (preg_match('/^\+[1-9]\d{7,14}$/', $stripped) === 1) {
            return $stripped;
        }

        throw new OrderDomainException('Invalid phone number format.', 422);
    }
}
