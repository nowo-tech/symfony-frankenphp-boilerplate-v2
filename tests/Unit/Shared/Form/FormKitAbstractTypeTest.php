<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Form;

use App\Tests\Support\Form\SampleChoiceFormType;
use Nowo\FormKitBundle\Form\FormOptionsMerger;
use Nowo\FormKitBundle\Form\FormTypeMap;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;

final class FormKitAbstractTypeTest extends KernelTestCase
{
    public function testChoiceDefaultsItsEmptyOptionToTheBlockPrefixCatalogueKey(): void
    {
        $form = $this->sampleForm()->get('countryCode');
        $config = $form->getConfig();

        self::assertSame('sample_form.country_code.placeholder', $config->getOption('placeholder'));
        self::assertSame('form', $config->getOption('translation_domain'));
        self::assertArrayNotHasKey('placeholder', $config->getOption('attr'), 'FormKit moves the root placeholder to attr; the choice must not keep a copy.');
        self::assertSame(['Spain' => 'es', 'France' => 'fr'], $config->getOption('choices'));
    }

    public function testChoiceKeepsACustomEmptyOptionKeyAndDomain(): void
    {
        $config = $this->sampleForm()->get('language')->getConfig();

        self::assertSame('sample.custom.empty', $config->getOption('placeholder'));
        self::assertSame('messages', $config->getOption('translation_domain'));
    }

    public function testChoiceWithoutEmptyOptionWhenPlaceholderIsFalse(): void
    {
        $config = $this->sampleForm()->get('level')->getConfig();

        self::assertNull($config->getOption('placeholder'), 'ChoiceType normalises placeholder false to no empty option.');
    }

    public function testTwigOwnedChromeOptionsSilenceLabelHelpPlaceholderAndTranslation(): void
    {
        $type = $this->sampleType();

        self::assertSame(
            ['label' => false, 'help' => false, 'placeholder' => false, 'translation_domain' => false],
            $type->chrome(),
        );
    }

    /**
     * @return FormInterface<mixed>
     */
    private function sampleForm(): FormInterface
    {
        $type = $this->sampleType();

        return Forms::createFormFactoryBuilder()
            ->addType($type)
            ->getFormFactory()
            ->create($type::class);
    }

    private function sampleType(): SampleChoiceFormType
    {
        self::bootKernel();
        $container = self::getContainer();

        return new SampleChoiceFormType($container->get(FormOptionsMerger::class), $container->get(FormTypeMap::class));
    }
}
