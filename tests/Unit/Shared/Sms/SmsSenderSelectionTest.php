<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Sms;

use App\Shared\Sms\Command\SmsSendCommand;
use App\Shared\Sms\ConfiguredSmsSender;
use App\Shared\Sms\Exception\SmsSendException;
use App\Shared\Sms\NullSmsSender;
use App\Shared\Sms\Provider\SmsBridgeProvider;
use App\Shared\Sms\Provider\SmsProviderId;
use App\Shared\Sms\SmsOutboundMessage;
use App\Shared\Sms\SmsSenderInterface;
use App\Shared\Sms\SmsSendResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SmsSenderSelectionTest extends TestCase
{
    public function testNullSenderIsDisabled(): void
    {
        $sender = new NullSmsSender();

        self::assertFalse($sender->isConfigured());
        self::assertSame('null', $sender->getProviderId());
        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('disabled');
        $sender->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }

    public function testProviderIdFromEnvNormalisesAndDefaultsToNull(): void
    {
        self::assertSame(SmsProviderId::Null, SmsProviderId::fromEnv(''));
        self::assertSame(SmsProviderId::Null, SmsProviderId::fromEnv(' None '));
        self::assertSame(SmsProviderId::Null, SmsProviderId::fromEnv('DISABLED'));
        self::assertSame(SmsProviderId::Null, SmsProviderId::fromEnv('carrier-pigeon'));
        self::assertSame(SmsProviderId::SmsBridge, SmsProviderId::fromEnv(' SMS_Bridge '));
    }

    public function testConfiguredSenderUsesTheNullDelegateByDefault(): void
    {
        $sender = $this->configured('null');

        self::assertSame('null', $sender->getProviderId());
        self::assertFalse($sender->isConfigured());
    }

    public function testConfiguredSenderRefusesAnIncompleteBridge(): void
    {
        $sender = new ConfiguredSmsSender(
            new SmsBridgeProvider(new MockHttpClient(), '', ''),
            new NullSmsSender(),
            'sms_bridge',
        );

        self::assertSame('sms_bridge', $sender->getProviderId());
        self::assertFalse($sender->isConfigured());
        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('selected but not fully configured');
        $sender->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }

    public function testConfiguredSenderDelegatesToAReadyBridge(): void
    {
        $http = new MockHttpClient(new MockResponse('{"id":"m-1","status":"queued"}', ['http_code' => 202]));
        $sender = new ConfiguredSmsSender(
            new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', '', '', '', 'native'),
            new NullSmsSender(),
            'sms_bridge',
        );

        self::assertTrue($sender->isConfigured());
        self::assertSame('m-1', $sender->send(new SmsOutboundMessage('+34600111222', 'Hello'))->providerMessageId);
    }

    public function testCommandFailsWhenTheProviderIsNotConfigured(): void
    {
        $tester = new CommandTester(new SmsSendCommand(new NullSmsSender()));

        $status = $tester->execute(['to' => '+34600111222', 'body' => 'Hello']);

        self::assertSame(1, $status);
        self::assertStringContainsString('not configured', $tester->getDisplay());
        self::assertStringContainsString('configured=no', $tester->getDisplay());
    }

    public function testCommandSendsWithOverridesAndReportsTheResult(): void
    {
        $sender = new class implements SmsSenderInterface {
            public ?SmsOutboundMessage $sent = null;

            public function send(SmsOutboundMessage $message): SmsSendResult
            {
                $this->sent = $message;

                return new SmsSendResult('fake', 'msg-7', 'queued');
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function getProviderId(): string
            {
                return 'fake';
            }
        };
        $tester = new CommandTester(new SmsSendCommand($sender));

        $status = $tester->execute([
            'to' => '+34600111222',
            'body' => 'Hello',
            '--from' => '+34600000009',
            '--device-id' => 'dev-1',
        ]);

        self::assertSame(0, $status);
        self::assertStringContainsString('id=msg-7 status=queued', $tester->getDisplay());
        self::assertSame('+34600000009', $sender->sent?->fromE164);
        self::assertSame('dev-1', $sender->sent->deviceId);
        self::assertSame('+34600111222', $sender->sent->toE164);

        $tester->execute(['to' => '+34600111222', 'body' => 'Again']);
        self::assertNull($sender->sent->fromE164);
        self::assertNull($sender->sent->deviceId);
    }

    private function configured(string $provider): ConfiguredSmsSender
    {
        return new ConfiguredSmsSender(
            new SmsBridgeProvider(new MockHttpClient(), '', ''),
            new NullSmsSender(),
            $provider,
        );
    }
}
