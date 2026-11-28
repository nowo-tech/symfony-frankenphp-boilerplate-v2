<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Tour;

use App\Identity\Entity\User;
use App\Identity\Tour\ProductTourPage;
use App\Identity\Tour\ProductTourStepsBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ProductTourStepsBuilderTest extends TestCase
{
    public function testDashboardTourHasWelcomeThenTwoAnchoredSteps(): void
    {
        $vars = $this->builder()->twigVars(ProductTourPage::Dashboard, new User(), new Request());

        self::assertSame('dashboard', $vars['productTourPage']);
        $steps = $vars['productTourSteps'];
        self::assertCount(3, $steps);
        self::assertArrayNotHasKey('element', $steps[0]);
        self::assertSame('[data-tour="user-menu"]', $steps[1]['element']);
        self::assertSame('[data-tour="admin-link"]', $steps[2]['element']);
        self::assertSame('t:tour.dashboard.welcome.title', $steps[0]['popover']['title']);
    }

    public function testAdminTourHasWelcomeThenUsersAndAppearanceSteps(): void
    {
        $vars = $this->builder()->twigVars(ProductTourPage::Admin, new User(), new Request());

        self::assertSame('admin', $vars['productTourPage']);
        $steps = $vars['productTourSteps'];
        self::assertCount(3, $steps);
        self::assertArrayNotHasKey('element', $steps[0]);
        self::assertSame('t:tour.admin.welcome.title', $steps[0]['popover']['title']);
        self::assertSame('t:tour.admin.welcome.body', $steps[0]['popover']['description']);
        self::assertSame('[data-testid="admin-users"]', $steps[1]['element']);
        self::assertSame('t:tour.admin.users.title', $steps[1]['popover']['title']);
        self::assertSame('[data-testid="admin-appearance"]', $steps[2]['element']);
        self::assertSame('t:tour.admin.appearance.body', $steps[2]['popover']['description']);
        foreach ($steps as $step) {
            self::assertSame('bottom', $step['popover']['side']);
            self::assertSame('start', $step['popover']['align']);
        }
    }

    public function testLabelsAreTranslated(): void
    {
        $labels = $this->builder()->twigVars(ProductTourPage::Admin, new User(), new Request())['productTourLabels'];

        self::assertSame(
            ['next', 'previous', 'done', 'close', 'progress'],
            array_keys($labels),
        );
        self::assertSame('t:tour.labels.next', $labels['next']);
    }

    public function testAutoStartDependsOnTheSeenFlagAndForceOnTheQuery(): void
    {
        $user = new User();
        $builder = $this->builder();

        $fresh = $builder->twigVars(ProductTourPage::Admin, $user, new Request());
        self::assertTrue($fresh['autoStartProductTour']);
        self::assertFalse($fresh['forceProductTour']);

        $user->markTourPageSeen('admin');
        $seen = $builder->twigVars(ProductTourPage::Admin, $user, new Request(['tour' => '1']));
        self::assertFalse($seen['autoStartProductTour']);
        self::assertTrue($seen['forceProductTour']);

        $other = $builder->twigVars(ProductTourPage::Dashboard, $user, new Request(['tour' => '0']));
        self::assertTrue($other['autoStartProductTour']);
        self::assertFalse($other['forceProductTour']);
    }

    private function builder(): ProductTourStepsBuilder
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => 't:'.$id);

        return new ProductTourStepsBuilder($translator);
    }
}
