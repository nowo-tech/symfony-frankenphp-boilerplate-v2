<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Encryption;

use App\Shared\Encryption\EnsureHaliteSecretsDirectoryListener;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class EnsureHaliteSecretsDirectoryListenerTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/halite-listener-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    public function testRequestCreatesTheSecretsDirectory(): void
    {
        $listener = new EnsureHaliteSecretsDirectoryListener($this->projectDir);

        $listener->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));

        self::assertDirectoryExists($this->projectDir.'/var/secrets');
    }

    public function testSubRequestsDoNothing(): void
    {
        $listener = new EnsureHaliteSecretsDirectoryListener($this->projectDir);

        $listener->onKernelRequest($this->requestEvent(HttpKernelInterface::SUB_REQUEST));

        self::assertDirectoryDoesNotExist($this->projectDir.'/var/secrets');
    }

    public function testConsoleCommandHardensKeyFilesToOwnerOnly(): void
    {
        $dir = $this->projectDir.'/var/secrets';
        mkdir($dir, 0770, true);
        file_put_contents($dir.'/.Halite.default.key', 'key');
        chmod($dir.'/.Halite.default.key', 0666);
        file_put_contents($dir.'/.Halite.private.key', 'key');
        chmod($dir.'/.Halite.private.key', 0600);
        file_put_contents($dir.'/unrelated.key', 'x');
        chmod($dir.'/unrelated.key', 0644);

        new EnsureHaliteSecretsDirectoryListener($this->projectDir)->onConsoleCommand();

        clearstatcache();
        self::assertSame(0600, fileperms($dir.'/.Halite.default.key') & 0777);
        self::assertSame(0600, fileperms($dir.'/.Halite.private.key') & 0777);
        self::assertSame(0644, fileperms($dir.'/unrelated.key') & 0777, 'Only Halite key files are touched.');
    }

    public function testEntriesThatAreNotFilesAreSkipped(): void
    {
        $dir = $this->projectDir.'/var/secrets';
        mkdir($dir.'/.Halite.folder.key', 0770, true);

        new EnsureHaliteSecretsDirectoryListener($this->projectDir)->onConsoleCommand();

        self::assertDirectoryExists($dir.'/.Halite.folder.key');
    }

    public function testFailureToCreateTheDirectoryIsReported(): void
    {
        // `var` is a regular file, so `var/secrets` can never be created.
        file_put_contents($this->projectDir.'/var', 'not a directory');
        $listener = new EnsureHaliteSecretsDirectoryListener($this->projectDir);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to create Halite secrets directory');
        $listener->onConsoleCommand();
    }

    private function requestEvent(int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), $type);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $full = $path.'/'.$entry;
            is_dir($full) && !is_link($full) ? $this->removeTree($full) : @unlink($full);
        }
        @rmdir($path);
    }
}
