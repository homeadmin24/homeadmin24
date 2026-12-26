<?php

namespace App\Form;

use App\Entity\Weg;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class AbrechnungGenerateType extends AbstractType
{
    public function __construct(
        private WegRepository $wegRepository,
        private WegMembershipAccess $wegAccess,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $wegIds = $this->wegAccess->readableWegIds();
        $builder
            ->add('weg', EntityType::class, [
                'class' => Weg::class,
                'choices' => [] === $wegIds ? [] : $this->wegRepository->findBy(['id' => $wegIds]),
                'choice_label' => 'bezeichnung',
                'placeholder' => 'WEG auswählen...',
                'attr' => [
                    'class' => 'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500',
                ],
                'label' => 'WEG',
                'required' => true,
            ])
            ->add('jahr', ChoiceType::class, [
                'choices' => [
                    '2025' => 2025,
                    '2024' => 2024,
                    '2023' => 2023,
                    '2022' => 2022,
                ],
                'attr' => [
                    'class' => 'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500',
                ],
                'label' => 'Abrechnungsjahr',
                'data' => date('Y'), // Default to current year
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => false, // Temporarily disable until CSRF system is fixed
            'allow_extra_fields' => true, // Allow dynamic einheiten fields from JavaScript
            'extra_fields_message' => 'This form should not contain extra fields: "{{ extra_fields }}".',
        ]);
    }
}
