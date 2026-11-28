<?php

declare(strict_types=1);

namespace App\Tests\Support\Form;

use App\Shared\Form\FormKitAbstractType;
use Override;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Test-only form that exercises the choice and chrome helpers of {@see FormKitAbstractType}.
 */
final class SampleChoiceFormType extends FormKitAbstractType
{
    #[Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function (): void {
            $this->addChoiceWithFormPlaceholder('countryCode', ['choices' => ['Spain' => 'es', 'France' => 'fr']]);
            $this->addChoiceWithFormPlaceholder('language', [
                'choices' => ['English' => 'en'],
                'placeholder' => 'sample.custom.empty',
                'translation_domain' => 'messages',
            ]);
            $this->addChoiceWithFormPlaceholder('level', ['choices' => ['One' => 1], 'placeholder' => false]);
        });
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'sample_form';
    }

    /**
     * @return array{label: false, help: false, placeholder: false, translation_domain: false}
     */
    public function chrome(): array
    {
        return $this->twigOwnedChromeOptions();
    }
}
