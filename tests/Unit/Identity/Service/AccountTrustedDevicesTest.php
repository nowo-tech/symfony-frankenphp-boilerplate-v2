<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Service;

use App\Identity\Dto\AccountTrustedDeviceRow;
use App\Identity\Entity\User;
use App\Identity\Service\AccountTrustedDevices;
use DateTimeImmutable;
use Nowo\DeviceIntelligence\AnalysisInput;
use Nowo\DeviceIntelligence\Device\DeviceId;
use Nowo\DeviceIntelligence\DeviceIntelligence;
use Nowo\DeviceIntelligence\Infrastructure\InMemoryDeviceRepository;
use Nowo\DeviceIntelligence\Infrastructure\InMemoryDeviceUserRepository;
use Nowo\DeviceIntelligence\Infrastructure\InMemoryObservationRepository;
use Nowo\DeviceIntelligence\Infrastructure\InMemoryTrustedDeviceRepository;
use Nowo\DeviceIntelligence\Signal\SignalBag;
use Nowo\DeviceIntelligence\Trust\TrustedDevice;
use Nowo\DeviceIntelligence\User\UserIdentifier;
use Nowo\DeviceIntelligenceBundle\Request\DeviceContext;
use PHPUnit\Framework\TestCase;

final class AccountTrustedDevicesTest extends TestCase
{
    public function testIdentifierIsTheUserIdentifier(): void
    {
        $service = new AccountTrustedDevices(new InMemoryTrustedDeviceRepository());

        self::assertSame('trust@example.com', $service->identifier($this->user())->value);
    }

    public function testCurrentDeviceIdIsNullWithoutContext(): void
    {
        $service = new AccountTrustedDevices(new InMemoryTrustedDeviceRepository());

        self::assertNull($service->currentDeviceId(null));
    }

    public function testListMarksTheCurrentDeviceAndFallsBackToTheDeviceIdAsLabel(): void
    {
        $now = new DateTimeImmutable('2026-11-01 10:00:00');
        $trusted = new InMemoryTrustedDeviceRepository();
        $engine = DeviceIntelligence::create(
            new InMemoryDeviceRepository(),
            new InMemoryObservationRepository(),
            new InMemoryDeviceUserRepository(),
            $trusted,
        );
        $context = new DeviceContext($engine->analyze(new AnalysisInput($now, SignalBag::empty(), '1.1.1.1')));
        $currentId = $context->device()->id;
        $otherId = DeviceId::generate($now);

        $user = $this->user();
        $identifier = new UserIdentifier($user->getUserIdentifier());
        $trusted->save(new TrustedDevice($currentId, $identifier, $now, null, null, ''));
        $trusted->save(new TrustedDevice($otherId, $identifier, $now, null, null, 'Work laptop'));

        $service = new AccountTrustedDevices($trusted);

        self::assertSame($currentId->value, $service->currentDeviceId($context));

        $rows = $service->listFor($user, $context);
        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(AccountTrustedDeviceRow::class, $rows);
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row->deviceId] = $row;
        }
        self::assertTrue($byId[$currentId->value]->current);
        self::assertSame($currentId->value, $byId[$currentId->value]->label);
        self::assertFalse($byId[$otherId->value]->current);
        self::assertSame('Work laptop', $byId[$otherId->value]->label);
        self::assertSame($now->getTimestamp(), $byId[$otherId->value]->trustedAt->getTimestamp());
    }

    public function testListIsEmptyWithoutGrantsAndWithoutContext(): void
    {
        $service = new AccountTrustedDevices(new InMemoryTrustedDeviceRepository());

        self::assertSame([], $service->listFor($this->user(), null));
    }

    private function user(): User
    {
        $user = new User();
        $user->setEmail('trust@example.com');

        return $user;
    }
}
