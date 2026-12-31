<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\RecordJob;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Infrastructure\Meta\MetaAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/** Rules about sending that no single request shows. */
class SendingRulesTest extends PlatformTestCase
{
    /** @return array<string, array{string, list<string>}> What only these files may contain. */
    public static function onlyHere(): array
    {
        $deliveries = 'Application/Deliveries/';

        return [
            'writing a message' => ['/\bMessage::(query\(\)->)?(create|insert|forceCreate|firstOrCreate|updateOrCreate)|new Message\b|->messages\(\)->(create|save)|table\(.messages.\)/', [$deliveries.'Outbox.php', 'Application/Channels/Inbound/CustomerConversations.php']],
            'writing a delivery' => ['/\bMessageDelivery::(query\(\)->)?(create|insert|forceCreate|firstOrCreate|updateOrCreate)|new MessageDelivery\b|->delivery\(\)->(create|save)|table\(.message_deliveries.\)/', [$deliveries.'Outbox.php']],
            'sending' => ['/\bChannelSender\b/', ['Domain/Channels/Contracts/ChannelSender.php', 'Infrastructure/Meta/MessengerSender.php', 'Infrastructure/Meta/WhatsAppSender.php', 'Domain/Channels/Sending/ChannelSenders.php', 'Providers/AppServiceProvider.php']],
            'requests to Meta' => ['/\bMetaGraph\b/', ['Infrastructure/Meta/MetaGraph.php', 'Infrastructure/Meta/MessengerSender.php', 'Infrastructure/Meta/WhatsAppSender.php', 'Infrastructure/Meta/MetaPages.php', 'Infrastructure/Meta/WhatsAppNumbers.php', 'Infrastructure/Meta/MetaAttachment.php']],
            'any HTTP request' => ['/\bHttp::|GuzzleHttp|curl_|fsockopen|stream_socket_client/', ['Infrastructure/Meta/MetaGraph.php', 'Infrastructure/Ai/HttpGeminiAiGateway.php', 'Infrastructure/Catalog/HttpExternalProductSourceAdapter.php', 'Infrastructure/Meta/MetaAttachment.php']],
            'the address of Meta' => ['/graph\.facebook\.com/', ['Infrastructure/Meta/MetaAddress.php']],
            'the older client' => ['/App\\\\Messenger\\\\/', ['Providers/AppServiceProvider.php']],
        ];
    }

    /** @param  list<string>  $allowed */
    #[DataProvider('onlyHere')]
    public function test_only_the_outbox_writes_to_customers_and_only_one_class_sends(string $pattern, array $allowed): void
    {
        $found = [];
        $folders = array_map(app_path(...), ['Application', 'Domain', 'Infrastructure', 'Http/Controllers/Merchant', 'Http/Middleware', 'Console/Messaging', 'Providers']);
        foreach (Finder::create()->files()->name('*.php')->in($folders) as $file) {
            if (preg_match($pattern, $file->getContents()) === 1) {
                $found[] = substr($file->getPathname(), strlen(app_path()) + 1);
            }
        }

        // Every allowed file is still needed, so the list cannot hide anything.
        $this->assertEqualsCanonicalizing($allowed, $found);
    }

    /** The request ends before the job, the job before the claim, and the claim before anybody else may think it is dead. */
    public function test_the_longest_request_ends_before_the_job_and_the_job_before_the_claim(): void
    {
        config()->set('messaging.meta_timeout_seconds', 30);
        $job = (new ReflectionClass(RecordJob::class))->getDefaultProperties()['timeout'];

        $this->assertLessThan($job, app(MessagingSettings::class)->metaTimeoutSeconds() + 10);
        $this->assertLessThan(MessageDelivery::CLAIM_SECONDS, $job);
        foreach (['database', 'redis'] as $queue) {
            $this->assertLessThan((int) config("queue.connections.{$queue}.retry_after"), $job);
        }
        // More than allowed counts as wrong.
        config()->set('messaging.meta_timeout_seconds', 31);
        $this->assertSame(10, app(MessagingSettings::class)->metaTimeoutSeconds());
    }

    /** @return array<string, array{string, string, string}> Where the application runs, the setting, and the address in use. */
    public static function addresses(): array
    {
        $real = 'https://graph.facebook.com';

        return [
            'nothing set' => ['production', '', $real],
            'in production' => ['production', 'http://127.0.0.1:9000', $real],
            'on a server for trials' => ['staging', 'http://127.0.0.1:9000', $real],
            'another computer' => ['local', 'http://example.test:9000', $real],
            'a name that only begins like it' => ['local', 'http://127.0.0.1:9000@example.test', $real],
            'more than an address' => ['local', "http://127.0.0.1:9000\n", 'http://127.0.0.1:9000'],
            'on a developer\'s computer' => ['local', 'http://127.0.0.1:9000', 'http://127.0.0.1:9000'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_tokens_go_to_meta_unless_a_developer_uses_a_server_on_the_same_computer(string $environment, string $setting, string $address): void
    {
        config()->set('meta.test_url', $setting);
        $this->app['env'] = $environment;

        $this->assertSame($address, MetaAddress::base());
        $this->assertSame($setting === '', MetaAddress::problems() === []);
    }

    /** What may follow a state. Everything that is not here is refused. */
    public function test_a_state_never_moves_backwards(): void
    {
        $evidence = ['sent', 'delivered', 'read'];
        $allowed = [
            'pending' => ['sending', 'skipped', ...$evidence],
            'failed_retryable' => ['sending', 'skipped', ...$evidence],
            'sending' => ['pending', 'failed_retryable', 'unknown', 'failed_permanent', ...$evidence],
            'unknown' => $evidence,
            'failed_permanent' => $evidence,
            'skipped' => $evidence,
            'sent' => ['delivered', 'read'],
            'delivered' => ['read'],
            'read' => [],
        ];

        foreach (DeliveryState::cases() as $from) {
            $next = array_filter(DeliveryState::cases(), $from->mayBecome(...));
            $this->assertEqualsCanonicalizing($allowed[$from->value], array_column($next, 'value'), $from->value);
        }
    }
}
