<?php

declare(strict_types=1);

namespace App\Tests\Unit\Setup;

use App\Setup\SiteBackupSecurityDefaultsGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class SiteBackupSecurityDefaultsGuardTest extends TestCase
{
    private const string AUTHENTICATED_REDIS_URL = 'redis://:authenticated@127.0.0.1:6379';

    public function testDevEnvironmentAllowsLocalDefaults(): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            'dev',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_SETUP_TOKEN,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_PANEL_PASSWORD_HASH,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_APP_SECRET,
        );
        $guard->assertProductionSecretsSafe();
        $this->addToAssertionCount(1);
    }

    public function testTestEnvironmentAllowsLocalDefaults(): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            'test',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_SETUP_TOKEN,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_PANEL_PASSWORD_HASH,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_APP_SECRET,
        );
        $guard->assertProductionSecretsSafe();
        $this->addToAssertionCount(1);
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsEmptySetupToken(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            '',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SITE_SETUP_TOKEN must be set');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsDocumentedLocalSetupToken(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_SETUP_TOKEN,
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('documented local default');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsDocumentedLocalPanelHash(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_PANEL_PASSWORD_HASH,
            'production-grade-app-secret-32',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SITE_BACKUP_PASSWORD_HASH');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsDocumentedAppSecret(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_APP_SECRET,
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET is still the documented local default');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsEmptyAppSecret(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            '   ',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET must be set outside local development');
        $guard->assertProductionSecretsSafe();
    }

    public function testSubscribesToRequestAndConsoleAtTheHighestPriority(): void
    {
        self::assertSame(
            [
                KernelEvents::REQUEST => ['onRequest', 1024],
                ConsoleEvents::COMMAND => ['onConsole', 1024],
            ],
            SiteBackupSecurityDefaultsGuard::getSubscribedEvents(),
        );
    }

    public function testSubRequestsAreNotChecked(): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard('prod', '', '', '');
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::SUB_REQUEST,
        );
        $guard->onRequest($event);
        $this->addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $guard->onRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        ));
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsShortAppSecret(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'tooshort',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET must be at least 16 characters');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalAcceptsRotatedSecrets(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
            self::AUTHENTICATED_REDIS_URL,
        );
        $guard->assertProductionSecretsSafe();
        $this->addToAssertionCount(1);
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalAcceptsRedisPasswordEnv(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
            'redis://127.0.0.1:6379',
            'redis-secret',
        );
        $guard->assertProductionSecretsSafe();
        $this->addToAssertionCount(1);
    }

    #[DataProvider('nonLocalEnvironmentsProvider')]
    public function testNonLocalRejectsUnauthenticatedRedis(string $environment): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            $environment,
            'unique-production-setup-token',
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
            'redis://127.0.0.1:6379',
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REDIS_PASSWORD');
        $guard->assertProductionSecretsSafe();
    }

    #[DataProvider('cacheBuildConsoleCommandsProvider')]
    public function testBuildAutoScriptConsoleCommandsSkipGuard(string $commandName): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            'prod',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_SETUP_TOKEN,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_PANEL_PASSWORD_HASH,
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_APP_SECRET,
        );
        $command = $this->createStub(Command::class);
        $command->method('getName')->willReturn($commandName);
        $event = new ConsoleCommandEvent(
            $command,
            $this->createStub(InputInterface::class),
            $this->createStub(OutputInterface::class),
        );
        $guard->onConsole($event);
        $this->addToAssertionCount(1);
    }

    public function testOtherConsoleCommandsStillEnforceGuard(): void
    {
        $guard = new SiteBackupSecurityDefaultsGuard(
            'prod',
            SiteBackupSecurityDefaultsGuard::LOCAL_DEV_SETUP_TOKEN,
            '$2y$12$notTheLocalDefaultHashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
            'production-grade-app-secret-32',
        );
        $command = $this->createStub(Command::class);
        $command->method('getName')->willReturn('doctrine:migrations:migrate');
        $event = new ConsoleCommandEvent(
            $command,
            $this->createStub(InputInterface::class),
            $this->createStub(OutputInterface::class),
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('documented local default');
        $guard->onConsole($event);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonLocalEnvironmentsProvider(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'staging' => ['staging'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cacheBuildConsoleCommandsProvider(): iterable
    {
        yield 'cache:clear' => ['cache:clear'];
        yield 'cache:warmup' => ['cache:warmup'];
        yield 'assets:install' => ['assets:install'];
    }
}
