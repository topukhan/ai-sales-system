<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeGemini;

/** A chat with a question that the AI passed to the shop. */
abstract class AiQuestionTestCase extends AiTestCase
{
    protected const PASSED_ON = 'I have passed your question to the shop. The shop will answer you.';

    protected const QUESTION = 'Is it washable?';

    /** The customer asks, and the model answers the known part and asks the shop for the rest. */
    protected function asksTheShop(string $question = self::QUESTION, int $number = 1, string $known = 'It is in stock.'): void
    {
        $this->gemini->plan(FakeGemini::calls(['askMerchant', ['question' => $question]]), FakeGemini::reply($known, 'product'));
        $this->customerSays($question, $number);
    }

    protected function chatId(): int
    {
        return (int) Conversation::query()->orderBy('id')->value('id');
    }

    protected function questionId(int $at = 0): int
    {
        return (int) MerchantQuestion::query()->orderBy('id')->skip($at)->value('id');
    }

    protected function answerPath(?int $question = null): string
    {
        $question ??= $this->questionId();

        return "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatId()}/questions/{$question}/answer";
    }

    protected function answers(string $text, ?int $question = null): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson($this->answerPath($question), ['answer' => $text]);
    }
}
