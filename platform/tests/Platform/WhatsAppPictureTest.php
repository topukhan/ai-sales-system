<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\ShopPolicy;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** WhatsApp names a picture by an ID. The address is asked for with the number's token, which only Meta's hosts see. */
class WhatsAppPictureTest extends ChatOrderTestCase
{
    /** One pixel. */
    private const PNG = '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489'
        .'0000000d4944415478da6364f8cf500f00038601805a347d6b0000000049454e44ae426082';

    private const NUMBER = '555000111';

    private const TOKEN = 'fake-token-wa';

    private const ADDRESS = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=7001';

    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        ShopPolicy::query()->update(['advance_rule' => 'required', 'advance_amount' => '200.00']);
        Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => self::NUMBER, 'encrypted_credentials' => self::TOKEN, 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $this->meta->knowsAccount('700800900', [self::NUMBER], self::TOKEN);
        $this->writes(['type' => 'text', 'text' => ['body' => 'I want to order']], [[$this->item(), ...$this->details()], [['quoteOrder']]]);
        $this->writes(['type' => 'text', 'text' => ['body' => 'yes']], [[['acceptQuote']]]);
    }

    public function test_the_picture_becomes_a_claim_on_the_order_and_is_never_paid(): void
    {
        $this->answers(self::address(), Http::response(hex2bin(self::PNG)));

        $this->sendsPicture();

        $order = Order::query()->sole();
        $claim = OrderPaymentSubmission::query()->sole();
        $this->assertSame([$order->id, 'submitted', 'stored'], [$claim->order_id, $claim->status, $claim->image_state]);
        Storage::disk('local')->assertExists($claim->image_path);
        $this->assertNotContains($order->fresh()->payment_status, ['paid', 'partially_paid']);
        $this->assertContains('customer: ', $this->lines());
        [$lookup, $download] = $this->asked();
        $this->assertStringContainsString('/7001?', $lookup->url());
        $this->assertStringContainsString('phone_number_id='.self::NUMBER, $lookup->url());
        $this->assertSame(self::ADDRESS, $download->url());
        $this->assertTrue($download->hasHeader('Authorization', 'Bearer '.self::TOKEN));
    }

    /** @return array<string, array{string}> */
    public static function foreignAddresses(): array
    {
        return [
            'another host' => ['https://evil.example.com/a.png'],
            'a look-alike' => ['https://evilfbsbx.com/a.png'],
            'a suffix of another' => ['https://fbsbx.com.example.com/a.png'],
            'a user in front' => ['https://lookaside.fbsbx.com@evil.example.com/a.png'],
            'not encrypted' => ['http://lookaside.fbsbx.com/a.png'],
            'another port' => ['https://lookaside.fbsbx.com:8443/a.png'],
            'nothing' => [''],
        ];
    }

    #[DataProvider('foreignAddresses')]
    public function test_the_token_goes_to_no_other_host(string $url): void
    {
        $this->answers(self::address($url), Http::response(hex2bin(self::PNG)));

        $this->sendsPicture();

        $this->assertSame(['unavailable', 1], [OrderPaymentSubmission::query()->sole()->image_state, count($this->asked())]);
    }

    public function test_an_expired_address_is_replaced_by_asking_again(): void
    {
        $this->answers(Http::sequence()->pushResponse(self::address())->pushResponse(self::address()),
            Http::sequence()->pushStatus(404)->push(hex2bin(self::PNG)));

        $this->sendsPicture();
        $this->assertSame('pending', OrderPaymentSubmission::query()->sole()->image_state);
        $this->timePasses();

        $this->assertSame(['stored', 4], [OrderPaymentSubmission::query()->sole()->image_state, count($this->asked())]);
    }

    /** @return array<string, array{int, string, array<string, string>}> */
    public static function unusable(): array
    {
        return [
            'too large' => [200, "\x89PNG\r\n\x1a\n".str_repeat('a', 5 * 1024 * 1024), []],
            'not a picture' => [200, '<html></html>', ['Content-Type' => 'image/png']],
            'a redirect' => [302, '', ['Location' => 'https://evil.example.com/a.png']],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('unusable')]
    public function test_an_unusable_picture_is_not_kept_and_not_asked_again(int $status, string $body, array $headers): void
    {
        $this->answers(self::address(), Http::response($body, $status, $headers));

        $this->sendsPicture();
        $this->timePasses();

        $this->assertSame(['unavailable', 2], [OrderPaymentSubmission::query()->sole()->image_state, count($this->asked())]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_an_id_that_meta_no_longer_knows_is_not_asked_again(): void
    {
        $this->answers(Http::response(['error' => ['code' => 100, 'error_subcode' => 33]], 400), Http::response(''));

        $this->sendsPicture();
        $this->timePasses();

        $this->assertSame(['unavailable', 1], [OrderPaymentSubmission::query()->sole()->image_state, count($this->asked())]);
    }

    public function test_an_id_that_is_no_number_never_becomes_a_path(): void
    {
        $this->answers(self::address(), Http::response(hex2bin(self::PNG)));

        $this->sendsPicture('../me');

        $this->assertSame(['unavailable', 0], [OrderPaymentSubmission::query()->sole()->image_state, count($this->asked())]);
    }

    private static function address(string $url = self::ADDRESS): PromiseInterface
    {
        return Http::response(['url' => $url, 'mime_type' => 'image/png', 'id' => '7001', 'messaging_product' => 'whatsapp']);
    }

    private function answers(mixed $lookup, mixed $download): void
    {
        Http::fake(['*127.0.0.1*/7001*' => $lookup, '*fbsbx*' => $download, '*example*' => $download]);
    }

    /** @return list<Request> What was asked about the picture. */
    private function asked(): array
    {
        return Http::recorded(static fn (Request $request): bool => preg_match('#/7001|/me\b|fbsbx|example#', $request->url()) === 1)
            ->map(static fn (array $pair): Request => $pair[0])->values()->all();
    }

    private function sendsPicture(string $mediaId = '7001'): void
    {
        $this->writes(['type' => 'image', 'image' => ['id' => $mediaId, 'mime_type' => 'image/png']]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  list<list<array{0: string, 1?: array<string, mixed>}>>  $rounds
     */
    private function writes(array $message, array $rounds = []): void
    {
        $this->travel(5)->seconds();
        $plan = array_map(static fn (array $calls): array => FakeGemini::calls(...$calls), $rounds);
        $this->gemini->plan(...$plan, ...[FakeGemini::reply(self::FILLER, 'other')]);
        $this->webhook('whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['id' => '700800900', 'changes' => [[
            'field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER],
                'messages' => [$message + ['id' => 'wamid.in'.++$this->written, 'from' => '8801700000001', 'timestamp' => (string) now()->getTimestamp()]]],
        ]]]]])->assertOk();
    }
}
