<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Sms;

use App\Shared\Sms\Exception\SmsSendException;
use App\Shared\Sms\Provider\SmsBridgeProvider;
use App\Shared\Sms\SmsOutboundMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SmsBridgeProviderRequestTest extends TestCase
{
    private const string SID = 'ACbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testNotConfiguredWithoutBaseUrl(): void
    {
        $provider = new SmsBridgeProvider(new MockHttpClient(), '', 'smscli_token', self::SID);

        self::assertFalse($provider->isConfigured());
    }

    public function testSendRefusesWhenNotConfigured(): void
    {
        $provider = new SmsBridgeProvider(new MockHttpClient(), 'https://bridge.example', '', '');

        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('not configured');
        $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }

    public function testSendRefusesAnEmptyBody(): void
    {
        $provider = new SmsBridgeProvider(new MockHttpClient(), 'https://bridge.example', 'smscli_token', self::SID);

        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('body is required');
        $provider->send(new SmsOutboundMessage('+34600111222', "  \n "));
    }

    public function testTwilioFormCarriesEveryOptionalField(): void
    {
        $captured = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options;

            return new MockResponse('{"sid":"SM1","status":"sent"}', ['http_code' => 201]);
        });
        $provider = new SmsBridgeProvider($http, 'https://bridge.example/', 'smscli_token', self::SID, '+34600000001', 'device-default');

        $result = $provider->send(new SmsOutboundMessage(
            '+34 600 111 222',
            ' Hi ',
            '+34 600 000 009',
            'device-explicit',
            'client-1',
            'https://app.example/sms/status',
        ));

        self::assertSame('SM1', $result->providerMessageId);
        self::assertSame('sent', $result->status);
        self::assertSame('To=%2B34600111222&Body=Hi&From=%2B34600000009&DeviceId=device-explicit&ClientMessageId=client-1&StatusCallback=https%3A%2F%2Fapp.example%2Fsms%2Fstatus', $captured['body']);
    }

    public function testTwilioFallsBackToTheConfiguredFromAndDevice(): void
    {
        $captured = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options;

            return new MockResponse('{"sid":"SM2"}', ['http_code' => 201]);
        });
        $provider = new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', self::SID, '+34600000001', 'device-default');

        $result = $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));

        self::assertSame('queued', $result->status);
        self::assertStringContainsString('From=%2B34600000001', $captured['body']);
        self::assertStringContainsString('DeviceId=device-default', $captured['body']);
        self::assertStringNotContainsString('ClientMessageId', $captured['body']);
        self::assertStringNotContainsString('StatusCallback', $captured['body']);
    }

    public function testTwilioRejectionReportsTheBridgeMessage(): void
    {
        $http = new MockHttpClient(new MockResponse('{"message":"number blocked"}', ['http_code' => 400]));
        $provider = new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', self::SID);

        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('HTTP 400): number blocked');
        $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }

    public function testTwilioTransportFailureIsWrapped(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'connection refused']));
        $provider = new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', self::SID);

        try {
            $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));
            self::fail('A transport failure must surface as SmsSendException.');
        } catch (SmsSendException $e) {
            self::assertStringContainsString('transport error', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        }
    }

    public function testNativeJsonCarriesEveryOptionalField(): void
    {
        $captured = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['url' => $url, 'options' => $options];

            return new MockResponse('{"id":"abc","status":"queued"}', ['http_code' => 202]);
        });
        $provider = new SmsBridgeProvider($http, 'https://bridge.example/', 'smscli_token', '', '', '', 'native');

        $result = $provider->send(new SmsOutboundMessage('+34600111222', 'Hello', '+34 600 000 009', 'device-1', 'client-9'));

        self::assertSame('abc', $result->providerMessageId);
        self::assertSame('https://bridge.example/api/v1/sms', $captured['url']);
        self::assertJsonStringEqualsJsonString(
            '{"to":"+34600111222","body":"Hello","from":"+34600000009","deviceId":"device-1","clientMessageId":"client-9"}',
            $captured['options']['body'],
        );
    }

    public function testNativeRejectionReportsTheBridgeError(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"quota exceeded"}', ['http_code' => 429]));
        $provider = new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', '', '', '', 'native');

        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('HTTP 429): quota exceeded');
        $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }

    public function testNativeTransportFailureIsWrapped(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'timeout']));
        $provider = new SmsBridgeProvider($http, 'https://bridge.example', 'smscli_token', '', '', '', 'native');

        $this->expectException(SmsSendException::class);
        $this->expectExceptionMessage('transport error');
        $provider->send(new SmsOutboundMessage('+34600111222', 'Hello'));
    }
}
