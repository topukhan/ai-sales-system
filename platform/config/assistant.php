<?php

declare(strict_types=1);

use App\Application\Ai\Tools\AskMerchant;
use App\Application\Ai\Tools\GetProductDetails;
use App\Application\Ai\Tools\RequestHumanHandoff;
use App\Application\Ai\Tools\SearchCatalog;
use App\Infrastructure\Ai\HttpGeminiAiGateway;

/* The AI of version 2. Both lists are written by hand: nothing is found and switched on by itself. */
return [
    // The AI providers a merchant can choose. The key of a shop goes only to the gateway named here.
    'providers' => [
        'gemini' => ['gateway' => HttpGeminiAiGateway::class, 'label' => 'Google Gemini', 'model' => 'gemini-3.5-flash-lite'],
    ],

    // What the AI may do, per profile.
    'profiles' => [
        'sales' => ['tools' => [SearchCatalog::class, GetProductDetails::class, AskMerchant::class, RequestHumanHandoff::class]],
    ],

    // A server on this computer that stands in for Gemini. See GeminiAddress.
    'gemini_test_url' => env('GEMINI_TEST_URL'),
];
