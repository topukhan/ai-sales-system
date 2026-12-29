<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\MerchantQuestion;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;
use Tests\Support\ScriptedGateway;

/** A question the AI cannot answer goes to the shop, and the answer back to the customer. */
class AiQuestionTest extends AiQuestionTestCase
{
    /** @return array<string, array{string, string, string}> Question, what is known, the sentence of the server. */
    public static function languages(): array
    {
        return [
            'bn' => ['এটা কি ধোয়া যাবে?', 'এটা স্টকে আছে।', 'আপনার প্রশ্নটি আমাদের টিমকে জানানো হয়েছে। টিম থেকে আপনাকে উত্তর দেওয়া হবে।'],
            'banglish' => ['eta ki dhoa jabe?', 'Eta stock e ache.', 'Apnar proshnoti amader team ke janano hoyeche. Team theke apnake uttor deya hobe.'],
            'en' => [self::QUESTION, 'It is in stock.', self::PASSED_ON],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_customer_gets_what_is_known_and_hears_once_that_the_shop_will_answer(string $question, string $known, string $sentence): void
    {
        $this->asksTheShop($question, 1, $known);

        $this->assertSame(["{$known}\n\n{$sentence}"], $this->meta->texts());
        $this->assertSame(['ai', 'waiting_merchant', 'question_open'], $this->summary());
        $this->assertSame([1, 1], [$this->inbox()['data'][0]['open_questions'], $this->chat()['conversation']['open_questions']]);
        $this->assertSame([[$question, 'open']], array_map(static fn (array $q): array => [$q['question'], $q['state']], $this->chat()['questions']));
        $this->assertSame(0, HandoffEpisode::query()->count());

        // The same words again: one question, and the sentence is not said again.
        $this->gemini->plan(FakeGemini::calls(['askMerchant', ['question' => $question]]), FakeGemini::reply($known, 'product'));
        $this->customerSays($question, 2);

        $this->assertSame(["{$known}\n\n{$sentence}", $known], $this->meta->texts());
        $this->assertSame(1, MerchantQuestion::query()->count());
        $this->assertStringContainsString('questions_waiting_for_the_shop', $this->gemini->requests()[2]['raw']);
        $this->assertStringContainsString($question, $this->gemini->requests()[2]['body']['systemInstruction']['parts'][0]['text']);
    }

    public function test_two_similar_questions_stay_two(): void
    {
        $this->asksTheShop('Is the red one washable?');
        $this->asksTheShop('Is the blue one washable?', 2);

        $this->assertSame(2, MerchantQuestion::query()->count());
        $this->assertSame(2, $this->chat()['conversation']['open_questions']);
    }

    public function test_a_question_without_anything_known_brings_the_sentence_alone(): void
    {
        $this->gemini->plan(FakeGemini::calls(['askMerchant', ['question' => self::QUESTION]]), FakeGemini::reply('It costs 1 taka.', 'product') + ['repeat' => true]);

        $this->customerSays(self::QUESTION);

        $this->assertSame([self::PASSED_ON], $this->meta->texts());
        $this->assertSame([self::QUESTION], MerchantQuestion::query()->pluck('question')->all());
    }

    public function test_the_answer_reaches_the_customer_and_the_chat_stays_with_the_ai(): void
    {
        $this->asksTheShop();

        $this->answers('Yes, wash it cold. It dries in 3 hours.')->assertOk()->assertJsonPath('state', 'answered')
            ->assertJsonPath('answered_by', 'Owner msg')->assertJsonPath('delivery', 'Sent');

        $this->assertSame('Yes, wash it cold. It dries in 3 hours.', $this->meta->texts()[1]);
        $this->assertSame(['ai', 'waiting_customer', null], $this->summary());
        $this->assertSame('merchant', $this->chat()['messages'][2]['role']);
        $this->assertSame(0, HandoffEpisode::query()->count());
        $this->assertCount(1, $this->audit('conversation.question_answered'));

        // The AI knows it now, and may say the number of the shop's answer.
        $this->gemini->plan(FakeGemini::reply('It dries in 3 hours.', 'product'));
        $this->customerSays('How long does it dry?', 2);

        $this->assertSame('It dries in 3 hours.', $this->meta->texts()[2]);
        $this->assertStringContainsString('wash it cold', $this->gemini->requests()[2]['body']['systemInstruction']['parts'][0]['text']);
    }

    /** Known in this chat only. */
    public function test_the_answer_is_not_known_in_another_chat(): void
    {
        $this->asksTheShop();
        $this->answers('Only for this customer: wash it cold.')->assertOk();

        $this->messenger(self::says('bob', 'mid.bob', 'Is it washable?'))->assertOk();

        $prompt = $this->gemini->requests()[2]['body']['systemInstruction']['parts'][0]['text'];
        $this->assertStringNotContainsString('wash it cold', $prompt);
        $this->assertStringNotContainsString('Only for this customer', $this->gemini->requests()[2]['raw']);
    }

    public function test_the_same_request_again_sends_nothing_and_another_answer_is_refused(): void
    {
        $this->asksTheShop();
        $this->answers('Yes.')->assertOk();
        $this->answers('Yes.')->assertOk();
        $other = $this->member($this->a['tenant']->id, 'second', 'staff');

        $this->signIn($other->user, $this->a['tenant']->id)->postJson($this->answerPath(), ['answer' => 'No.'])
            ->assertStatus(422)->assertJsonPath('error', 'Owner msg has already answered this question. Your answer was not sent.');
        $this->answers('No.')->assertStatus(422);

        $this->assertSame(['It is in stock.'."\n\n".self::PASSED_ON, 'Yes.'], $this->meta->texts());
        $this->assertSame('Yes.', MerchantQuestion::query()->sole()->answer);
    }

    public function test_an_answer_needs_words_and_belongs_to_its_chat(): void
    {
        $this->asksTheShop();
        $question = $this->questionId();
        $this->answers('   ')->assertUnprocessable();
        $this->messenger(self::says('bob', 'mid.bob', 'Hello'))->assertOk();
        $bob = (int) Conversation::query()->latest('id')->value('id');

        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$bob}/questions/{$question}/answer", ['answer' => 'Yes.'])
            ->assertNotFound();

        $this->assertSame('open', MerchantQuestion::query()->sole()->state);
    }

    /** @return array<string, array{string, string}> What happened before the answer, and what the merchant is told. */
    public static function notSent(): array
    {
        return [
            'closed' => ['closed', 'Not sent: the chat was closed'],
            'taken over' => ['taken over', 'Not sent: a person took over the chat'],
            'taken over and given back' => ['given back', 'Not sent: a person took over the chat'],
            '24 hours' => ['late', 'Not sent: the customer last wrote more than 24 hours ago'],
            'channel off' => ['off', 'Not sent: the channel is switched off'],
        ];
    }

    #[DataProvider('notSent')]
    public function test_an_answer_that_may_not_be_sent_is_saved_and_the_merchant_sees_why(string $case, string $label): void
    {
        $this->asksTheShop();
        match ($case) {
            'closed' => $this->setChat('closed'),
            'taken over' => $this->setChat('human'),
            'given back' => [$this->setChat('human'), $this->setChat('ai')],
            'late' => $this->travel(25)->hours(),
            'off' => $this->a['channel']->update(['status' => 'inactive']),
        };

        $shown = $this->answers('Yes.')->assertOk()->json('delivery');

        $this->assertSame($label, $shown);
        $this->assertCount(1, $this->meta->texts());
        $this->assertSame(['answered', 'Yes.'], array_values(MerchantQuestion::query()->sole()->only(['state', 'answer'])));
        $this->assertSame($label, $this->chat()['questions'][0]['delivery']);
    }

    /** Automatic replies are the AI's switch. What a person writes goes out. */
    public function test_with_automatic_replies_off_the_answer_of_a_person_is_still_sent(): void
    {
        $this->asksTheShop();
        config()->set('messaging.auto_reply', 'off');

        $this->answers('Yes.')->assertOk()->assertJsonPath('delivery', 'Sent');

        $this->assertSame('Yes.', $this->meta->texts()[1]);
    }

    /** The answer is not a takeover: the reply that is being written for another question still goes out. */
    public function test_an_answer_does_not_throw_away_a_reply_that_is_being_prepared(): void
    {
        config()->set('queue.default', 'database');
        $turns = 0;
        ScriptedGateway::install(function () use (&$turns): AiAnswer {
            return match (++$turns) {
                1 => AiAnswer::calls([new ToolCall('askMerchant', ['question' => self::QUESTION])]),
                2 => AiAnswer::reply(['topic' => 'product', 'text' => 'It is in stock.']),
                default => [$this->answers('Yes, wash it cold.')->assertOk(), AiAnswer::reply(['topic' => 'product', 'text' => 'We have it in blue.'])][1],
            };
        });
        $this->saveKey(provider: ScriptedGateway::NAME);
        $this->customerSays(self::QUESTION);
        $this->work();

        $this->customerSays('Any blue one?', 2);
        $this->work();
        $this->work();

        $this->assertSame(['It is in stock.'."\n\n".self::PASSED_ON, 'Yes, wash it cold.', 'We have it in blue.'], $this->meta->texts());
        $this->assertSame(['ai', 'open', null], $this->summary());
    }

    public function test_an_answer_ends_no_wait_of_a_handover(): void
    {
        $this->asksTheShop();
        $this->customerSays('This is very bad service', 2);
        $episode = HandoffEpisode::query()->sole();

        $this->answers('Yes.')->assertOk()->assertJsonPath('delivery', 'Not sent: a person took over the chat');

        $this->assertSame($episode->only(['first_human_reply_at', 'resolved_at']), $episode->fresh()->only(['first_human_reply_at', 'resolved_at']));
        $this->assertSame(['human', 'waiting_merchant', null], $this->summary());
    }

    /** The sentence that the shop will answer was never sent, so the next reply says it. */
    public function test_a_sentence_that_never_left_is_said_with_the_next_reply(): void
    {
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::calls(['askMerchant', ['question' => self::QUESTION]]), FakeGemini::reply('It is in stock.', 'product'));
        $this->meta->plan(FakeMeta::refuse(613));
        $this->customerSays(self::QUESTION);
        $this->work();
        $this->assertSame(['failed_retryable'], $this->states());

        $this->gemini->plan(FakeGemini::reply('We have it in blue.', 'product'));
        $this->customerSays('Any blue one?', 2);
        $this->work();
        $this->timePasses();
        $this->work();

        $texts = $this->meta->texts();
        $this->assertSame('We have it in blue.'."\n\n".self::PASSED_ON, end($texts));
        $this->assertSame(1, MerchantQuestion::query()->count());
    }
}
