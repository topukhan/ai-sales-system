<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Messaging\MessagingSettings;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/** The picture of a claim is fetched from Meta only, safely, kept privately and shown to Owner and Admin. */
class ClaimImageTest extends ClaimTestCase
{
    /** One pixel. */
    private const PNG = '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489'
        .'0000000d4944415478da6364f8cf500f00038601805a347d6b0000000049454e44ae426082';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->placeOrder();
    }

    private function answers(PromiseInterface|callable $answer): void
    {
        Http::fake(['*fbcdn.net*' => $answer, '*fbsbx.com*' => $answer, '*example*' => $answer]);
    }

    private function fetches(): int
    {
        return Http::recorded(static fn (Request $request): bool => ! str_starts_with($request->url(), 'http://127.0.0.1'))->count();
    }

    public function test_the_picture_is_stored_privately_and_shown_to_owner_and_admin_only(): void
    {
        $this->answers(Http::response(hex2bin(self::PNG), 200, ['Content-Type' => 'text/html']));

        $this->sendsPicture();

        $claim = $this->claimRow();
        $this->assertSame(['stored', 1], [$claim->image_state, $this->fetches()]);
        Storage::disk('local')->assertExists($claim->image_path);
        $this->assertStringStartsWith("claims/{$this->a['tenant']->id}/{$this->a['shop']->id}/", $claim->image_path);
        // No token of the page goes to the host of the picture.
        Http::assertSent(static fn (Request $request): bool => ! str_contains($request->url(), 'fbcdn') || ! $request->hasHeader('Authorization'));

        $url = $this->claimsUrl("/{$claim->id}/picture");
        $seen = $this->asOwner()->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(hex2bin(self::PNG), $seen->streamedContent());
        $this->signIn($this->member($this->a['tenant']->id, 'admin', 'admin')->user, $this->a['tenant']->id)->get($url)->assertOk();
        $this->asStaff()->get($url)->assertForbidden();
        $listed = $this->getJson($this->claimsUrl())->assertOk()->assertJsonPath('data.0.picture', 'stored')->getContent();
        $this->assertStringNotContainsString('proof.png', $listed);
        $this->assertStringNotContainsString('claims/', str_replace('\/', '/', $listed));

        $other = $this->seedTenantFixture('other');
        $this->signIn($other['user'], $other['tenant']->id)->get($url)->assertNotFound();
        $this->get("/merchant/shops/{$other['shop']->id}/claims/{$claim->id}/picture")->assertNotFound();
    }

    /** @return array<string, array{string}> */
    public static function foreignAddresses(): array
    {
        return [
            'another host' => ['https://evil.example.com/a.png'],
            'a look-alike' => ['https://evilfbcdn.net/a.png'],
            'a suffix of another' => ['https://fbcdn.net.example.com/a.png'],
            'an IP address' => ['https://127.0.0.1/a.png'],
            'another port' => ['https://scontent.xx.fbcdn.net:8443/a.png'],
        ];
    }

    #[DataProvider('foreignAddresses')]
    public function test_nothing_is_asked_of_an_address_that_is_not_metas(string $url): void
    {
        $this->answers(Http::response(hex2bin(self::PNG)));

        $this->sendsPicture($url);

        $this->assertSame(['unavailable', 0], [$this->claimRow()->image_state, $this->fetches()]);
    }

    /** @return array<string, array{int, string, array<string, string>}> */
    public static function unusable(): array
    {
        return [
            'a redirect' => [302, '', ['Location' => 'https://evil.example.com/a.png']],
            'too large' => [200, "\x89PNG\r\n\x1a\n".str_repeat('a', 5 * 1024 * 1024), []],
            'no image' => [200, '<html></html>', ['Content-Type' => 'image/png']],
            'an expired address' => [403, 'URL signature expired', []],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('unusable')]
    public function test_an_unusable_answer_is_not_kept_and_not_asked_again(int $status, string $body, array $headers): void
    {
        $this->answers(Http::response($body, $status, $headers));

        $this->sendsPicture();
        $this->timePasses();

        $this->assertSame(['unavailable', null, 1], [$this->claimRow()->image_state, $this->claimRow()->image_path, $this->fetches()]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->asOwner()->getJson($this->claimsUrl())->assertJsonPath('data.0.picture_note', "Look in the channel's inbox.");
        $this->get($this->claimsUrl("/{$this->claimRow()->id}/picture"))->assertNotFound();
    }

    public function test_a_passing_failure_is_tried_again_by_the_scheduler(): void
    {
        $this->answers(Http::sequence()->pushStatus(503)->push(hex2bin(self::PNG)));

        $this->sendsPicture();
        $this->assertSame('pending', $this->claimRow()->image_state);
        $this->timePasses();

        $this->assertSame(['stored', 2], [$this->claimRow()->image_state, $this->fetches()]);
    }

    public function test_after_the_last_attempt_the_claim_says_to_look_in_the_inbox(): void
    {
        $this->answers(Http::response('', 500));

        $this->sendsPicture();
        $this->timePasses(20);

        $this->assertSame('unavailable', $this->claimRow()->image_state);
        $this->assertSame(app(MessagingSettings::class)->maxAttempts(), $this->fetches());
    }
}
