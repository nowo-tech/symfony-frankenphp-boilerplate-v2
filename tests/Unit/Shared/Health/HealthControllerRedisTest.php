<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Health;

use App\Shared\Health\HealthController;
use App\Shared\Health\MessengerQueueHealth;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Readiness probe against a throw-away fake Redis (a child PHP process speaking just AUTH and PING).
 */
final class HealthControllerRedisTest extends TestCase
{
    private ?Process $process = null;

    private string $logFile = '';

    protected function tearDown(): void
    {
        if ($this->process?->isRunning()) {
            $this->process->stop(1);
        }
        $this->process = null;
        if ('' !== $this->logFile) {
            @unlink($this->logFile);
        }
    }

    public function testReadyIsOkWhenRedisAnswersPong(): void
    {
        $port = $this->startFakeRedis('+PONG', null);

        $payload = $this->ready('redis://127.0.0.1:'.$port.'/0', Response::HTTP_OK);

        self::assertSame('ok', $payload['status']);
        self::assertTrue($payload['checks']['redis']);
        self::assertTrue($payload['checks']['database']);
        self::assertNull($payload['checks']['messenger_async_pending'], 'A failing schema manager reports the queue as unknown, not as an outage.');
    }

    public function testReadyAuthenticatesWithUserAndPassword(): void
    {
        $port = $this->startFakeRedis('+PONG', '+OK');

        $payload = $this->ready('redis://app:p%40ss@127.0.0.1:'.$port, Response::HTTP_OK);

        self::assertTrue($payload['checks']['redis']);
        self::assertSame(['AUTH app p@ss', 'PING'], $this->receivedCommands());
    }

    public function testReadyAuthenticatesWithPasswordOnly(): void
    {
        $port = $this->startFakeRedis('+PONG', '+OK');

        $this->ready('redis://:secret@127.0.0.1:'.$port, Response::HTTP_OK);

        self::assertSame(['AUTH secret', 'PING'], $this->receivedCommands());
    }

    public function testReadyFailsWhenRedisRejectsTheAuth(): void
    {
        $port = $this->startFakeRedis('+PONG', '-ERR invalid password');

        $payload = $this->ready('redis://:wrong@127.0.0.1:'.$port, Response::HTTP_SERVICE_UNAVAILABLE);

        self::assertSame('error', $payload['status']);
        self::assertFalse($payload['checks']['redis']);
        self::assertSame('unavailable', $payload['error']);
    }

    public function testReadyFailsWhenRedisAnswersPingWithAnError(): void
    {
        $port = $this->startFakeRedis('-LOADING', null);

        $payload = $this->ready('redis://127.0.0.1:'.$port, Response::HTTP_SERVICE_UNAVAILABLE);

        self::assertFalse($payload['checks']['redis']);
    }

    public function testReadyFailsWhenTheRedisUrlHasNoHost(): void
    {
        $payload = $this->ready('not a url', Response::HTTP_SERVICE_UNAVAILABLE);

        self::assertFalse($payload['checks']['redis']);
        self::assertTrue($payload['checks']['database']);
    }

    public function testReadyFailsWhenRedisIsUnreachable(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($listener);
        $port = (int) substr((string) stream_socket_get_name($listener, false), \strlen('127.0.0.1:'));
        fclose($listener);

        $payload = $this->ready('redis://127.0.0.1:'.$port, Response::HTTP_SERVICE_UNAVAILABLE);

        self::assertFalse($payload['checks']['redis']);
    }

    /**
     * @return array<string, mixed>
     */
    private function ready(string $redisUrl, int $expectedStatus): array
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willThrowException(new RuntimeException('no schema manager'));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $response = new HealthController($em, new MessengerQueueHealth($em), new NullLogger(), $redisUrl)->ready();

        self::assertSame($expectedStatus, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * Starts a child process that accepts one connection, answers AUTH (when configured) and PING, then logs the
     * commands it saw to a temp file. Returns the TCP port it listens on.
     */
    private function startFakeRedis(string $pingReply, ?string $authReply): int
    {
        $log = tempnam(sys_get_temp_dir(), 'fake-redis');
        self::assertNotFalse($log);
        $this->logFile = $log;
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            fwrite(STDOUT, substr((string) stream_socket_get_name($server, false), 10)."\n");
            fflush(STDOUT);
            $conn = stream_socket_accept($server, 10);
            $log = [];
            while ($conn && ($line = fgets($conn))) {
                $line = trim($line);
                $log[] = $line;
                file_put_contents($argv[1], implode("\n", $log));
                if (str_starts_with($line, 'AUTH')) {
                    fwrite($conn, $argv[3]."\r\n");
                } elseif ('PING' === $line) {
                    fwrite($conn, $argv[2]."\r\n");
                    break;
                }
            }
            PHP;
        $this->process = new Process([\PHP_BINARY, '-r', $script, $log, $pingReply, $authReply ?? '+OK']);
        $this->process->setTimeout(15);
        $this->process->start();
        // The child prints its port as the first output line once it listens.
        $this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $port = (int) trim($this->process->getOutput());
        self::assertGreaterThan(0, $port, 'The fake Redis did not report a port.');

        return $port;
    }

    /**
     * @return list<string>
     */
    private function receivedCommands(): array
    {
        // The child leaves after PING (or when the client hangs up), so waiting for it means the log is complete.
        $this->process?->wait();
        $raw = (string) file_get_contents($this->logFile);

        return '' === $raw ? [] : explode("\n", $raw);
    }
}
