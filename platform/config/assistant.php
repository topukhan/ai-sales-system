<?php

declare(strict_types=1);

use App\Application\Ai\Tools\AcceptQuote;
use App\Application\Ai\Tools\AskMerchant;
use App\Application\Ai\Tools\CancelPendingOrder;
use App\Application\Ai\Tools\DropOrderChange;
use App\Application\Ai\Tools\GetProductDetails;
use App\Application\Ai\Tools\QuoteOrder;
use App\Application\Ai\Tools\RequestHumanHandoff;
use App\Application\Ai\Tools\SearchCatalog;
use App\Application\Ai\Tools\SetOrderDetail;
use App\Application\Ai\Tools\SetOrderItem;
use App\Application\Ai\Tools\StartOrderChange;
use App\Application\Ai\Tools\SubmitPaymentProof;
use App\Infrastructure\Ai\HttpGeminiAiGateway;

/* The AI of version 2. Both lists are written by hand: nothing is found and switched on by itself. */
return [
    // The AI providers a merchant can choose. The key of a shop goes only to the gateway named here.
    'providers' => [
        'gemini' => ['gateway' => HttpGeminiAiGateway::class, 'label' => 'Google Gemini', 'model' => 'gemini-3.5-flash-lite'],
    ],

    // What the AI may do, per profile.
    'profiles' => [
        'sales' => ['tools' => [
            SearchCatalog::class, GetProductDetails::class, AskMerchant::class, RequestHumanHandoff::class,
            SetOrderItem::class, SetOrderDetail::class, QuoteOrder::class, AcceptQuote::class,
            StartOrderChange::class, DropOrderChange::class, CancelPendingOrder::class, SubmitPaymentProof::class,
        ]],
    ],

    // A server on this computer that stands in for Gemini. See GeminiAddress.
    'gemini_test_url' => env('GEMINI_TEST_URL'),
];
