<?php

namespace App\Form;

use App\Entity\Weg;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

class ZahlungType extends BaseZahlungType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('weg', EntityType::class, [
                'class' => Weg::class,
                'choices' => $this->wegChoices(),
                'choice_label' => 'bezeichnung',
                'label' => 'WEG',
                'placeholder' => 'WEG auswählen',
                'required' => true,
                'mapped' => false,
                'data' => $options['assigned_weg'],
                'disabled' => null !== $options['assigned_weg'],
            ])
            ->add('datum', DateType::class, [
                'widget' => 'single_text',
                'label' => 'Datum',
                'required' => true,
                'attr' => [
                    'class' => 'datepicker',
                ],
            ])
            ->add('bezeichnung', TextType::class, [
                'label' => 'Bezeichnung',
                'required' => true,
                'attr' => [
                    'placeholder' => 'Beschreibung der Zahlung eingeben',
                ],
            ])
            ->add('betrag', NumberType::class, [
                'label' => 'Betrag (€)',
                'required' => true,
                'scale' => 2,
                'html5' => true,
                'attr' => [
                    'step' => '0.01',
                    'placeholder' => '0.00',
                    'data-zahlung-form-target' => 'betrag',
                ],
            ]);

        // Add common fields
        $this->addCommonFields($builder);

        // Add dynamic validation
        $this->addDynamicValidation($builder);
    }
}
