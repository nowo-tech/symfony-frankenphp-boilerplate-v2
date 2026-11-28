<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\EventSubscriber;

use App\Identity\AuthKit\MailerGatedAuthKitRouteSubscriber;
use App\Identity\EventSubscriber\GuestSessionLocaleSubscriber;
use App\Identity\EventSubscriber\UserPreferredLocaleSubscriber;
use App\Setup\PlatformCatalogsSetupRedirectSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The request listeners depend on running in a fixed order (Symfony's LocaleListener 16, LocaleAwareListener 15,
 * firewall 8, SiteBackup setup ~30): a priority change silently breaks locale routing or the setup redirect.
 */
final class RequestSubscriberPriorityTest extends TestCase
{
    public function testGuestLocaleRunsBeforeTheUserPreferenceThenMailerGateThenCatalogSetup(): void
    {
        $guest = $this->requestPriority(GuestSessionLocaleSubscriber::getSubscribedEvents(), 'onKernelRequest');
        $user = $this->requestPriority(UserPreferredLocaleSubscriber::getSubscribedEvents(), 'onKernelRequest');
        $mailer = $this->requestPriority(MailerGatedAuthKitRouteSubscriber::getSubscribedEvents(), 'onKernelRequest');
        $catalogs = $this->requestPriority(PlatformCatalogsSetupRedirectSubscriber::getSubscribedEvents(), 'onKernelRequest');

        self::assertSame([8, 7, 6, 4], [$guest, $user, $mailer, $catalogs]);
        self::assertGreaterThan($user, $guest);
        self::assertGreaterThan($mailer, $user);
        self::assertGreaterThan($catalogs, $mailer);
    }

    /**
     * @param array<string, mixed> $events
     */
    private function requestPriority(array $events, string $method): int
    {
        self::assertSame([KernelEvents::REQUEST], array_keys($events));
        $listener = $events[KernelEvents::REQUEST];
        // Either ['method', priority] or [['method', priority]].
        $listener = \is_array($listener[0] ?? null) ? $listener[0] : $listener;
        self::assertSame($method, $listener[0]);

        return (int) $listener[1];
    }
}
