<?php

namespace App\Form;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dienstleister;
use App\Entity\Kostenkonto;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\RechnungRepository;
use App\Repository\WegEinheitRepository;
use App\Repository\WegRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

abstract class BaseZahlungType extends AbstractType
{
    public function __construct(
        private WegMembershipAccess $wegAccess,
        private LegacyWegAccess $legacyAccess,
        private WegRepository $wegRepository,
        private WegEinheitRepository $einheitRepository,
        private RechnungRepository $rechnungRepository,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Zahlung::class,
            'assigned_weg' => null,
            'csrf_protection' => true,
            'attr' => [
                'novalidate' => 'novalidate', // Enable client-side validation
            ],
        ]);
    }

    /**
     * Add common fields shared between all zahlung forms.
     */
    protected function addCommonFields(FormBuilderInterface $builder): void
    {
        $builder
            ->add('hauptkategorie', EntityType::class, [
                'class' => Zahlungskategorie::class,
                'choice_label' => 'name',
                'label' => 'Hauptkategorie',
                'required' => true,
                'placeholder' => '-- Hauptkategorie auswählen --',
                'attr' => [
                    'data-zahlung-form-target' => 'hauptkategorie',
                ],
                'query_builder' => static function (EntityRepository $er) {
                    return $er->createQueryBuilder('zk')
                        ->where('zk.isActive = true')
                        ->orderBy('zk.sortOrder', 'ASC')
                        ->addOrderBy('zk.name', 'ASC');
                },
                'choice_attr' => static function (Zahlungskategorie $kategorie) {
                    return [
                        'data-is-positive' => $kategorie->isIstPositiverBetrag() ? '1' : '0',
                        'data-allows-zero-amount' => $kategorie->isAllowsZeroAmount() ? '1' : '0',
                        'data-field-config' => json_encode($kategorie->getFieldConfig() ?? []),
                        'data-validation-rules' => json_encode($kategorie->getValidationRules() ?? []),
                        'data-help-text' => $kategorie->getHelpText() ?? '',
                        'data-kostenkonto-filter' => json_encode($kategorie->getFieldConfig()['kostenkonto_filter'] ?? []),
                    ];
                },
            ])
            ->add('kostenkonto', EntityType::class, [
                'class' => Kostenkonto::class,
                'choice_label' => static function (Kostenkonto $kostenkonto) {
                    return $kostenkonto->getNummer() . ' - ' . $kostenkonto->getBezeichnung();
                },
                'choice_attr' => static function (Kostenkonto $kostenkonto) {
                    return [
                        'data-kostenkonto-nummer' => $kostenkonto->getNummer(), // Add nummer as data attribute
                    ];
                },
                'label' => 'Kostenkonto',
                'required' => false,
                'placeholder' => '-- Kostenkonto auswählen --',
                'attr' => [
                    'data-zahlung-form-target' => 'kostenkonto',
                ],
                'query_builder' => static function (EntityRepository $er) {
                    return $er->createQueryBuilder('k')
                        ->where('k.isActive = true')
                        ->orderBy('k.nummer', 'ASC');
                },
            ])
            ->add('eigentuemer', EntityType::class, [
                'class' => WegEinheit::class,
                'choices' => $this->unitChoices(),
                'choice_label' => static function (WegEinheit $wegEinheit) {
                    return $wegEinheit->getBezeichnung() . ' - ' . $wegEinheit->getMiteigentuemer();
                },
                'label' => 'Eigentümer',
                'required' => false,
                'placeholder' => '-- Eigentümer auswählen --',
                'attr' => [
                    'data-zahlung-form-target' => 'eigentuemer',
                ],
            ])
            ->add('dienstleister', EntityType::class, [
                'class' => Dienstleister::class,
                'choice_label' => 'bezeichnung',
                'label' => 'Dienstleister',
                'required' => false,
                'placeholder' => '-- Dienstleister auswählen --',
                'attr' => [
                    'data-zahlung-form-target' => 'dienstleister',
                ],
                'query_builder' => static function (EntityRepository $er) {
                    return $er->createQueryBuilder('d')
                        ->orderBy('d.bezeichnung', 'ASC');
                },
            ])
            ->add('zahlungTyp', ChoiceType::class, [
                'label' => 'Zahlungsart',
                'required' => false,
                'choices' => [
                    'Sonstiges' => 'sonstiges',
                    'Rechnung' => 'rechnung',
                    'Gebühr' => 'gebuehr',
                    'Portokosten' => 'portokosten',
                    'Rücklage' => 'ruecklage',
                    'Rücklage Zuführung' => 'ruecklage_zufuehrung',
                    'Rücklage Auflösung' => 'ruecklage_aufloesung',
                ],
                'placeholder' => 'Sonstiges',
            ])
            ->add('bankkontoTyp', ChoiceType::class, [
                'label' => 'Konto-Typ',
                'required' => false,
                'choices' => [
                    'Hausgeld' => 'hausgeld',
                    'Rücklage' => 'ruecklage',
                ],
                'placeholder' => 'Hausgeld',
            ])
            ->add('rechnung', EntityType::class, [
                'class' => Rechnung::class,
                'choices' => $this->invoiceChoices(),
                'choice_label' => static function (Rechnung $rechnung) {
                    return $rechnung->getInformation() .
                        ($rechnung->getRechnungsnummer() ? ' (' . $rechnung->getRechnungsnummer() . ')' : '') .
                        ' - ' . $rechnung->getBetragMitSteuern() . ' €';
                },
                'label' => 'Rechnung',
                'required' => false,
                'placeholder' => '-- Rechnung auswählen --',
                'attr' => [
                    'data-zahlung-form-target' => 'rechnung',
                ],
            ])
            ->add('gesamtMwSt', NumberType::class, [
                'label' => 'Gesamt MwSt. (€)',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'attr' => [
                    'step' => '0.01',
                    'placeholder' => '0.00',
                    'data-zahlung-form-target' => 'mehrwertsteuer',
                ],
            ])
            ->add('hndAnteil', NumberType::class, [
                'label' => 'HND-Anteil',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'attr' => [
                    'step' => '0.01',
                    'placeholder' => '0.00',
                    'data-zahlung-form-target' => 'hndAnteil',
                ],
            ])
            ->add('abrechnungsjahrZuordnung', IntegerType::class, [
                'label' => 'Abrechnungsjahr',
                'required' => false,
                'attr' => [
                    'min' => 2020,
                    'max' => 2030,
                    'placeholder' => 'z.B. 2024',
                ],
            ])
            ->add('isSimulation', CheckboxType::class, [
                'label' => 'Simulation (Test-Zahlung)',
                'required' => false,
                'help' => 'Markieren Sie diese Option, um diese Zahlung als Simulation zu kennzeichnen. Simulationen werden in separaten Berichten angezeigt.',
                'attr' => [
                    'class' => 'form-check-input',
                ],
            ]);
    }

    /**
     * Add dynamic validation based on hauptkategorie selection
     * Field visibility is now handled by JavaScript using database configuration.
     */
    protected function addDynamicValidation(FormBuilderInterface $builder): void
    {
        $allowedInvoices = $this->invoiceChoices();
        // Add form event listener to handle rechnung field based on dienstleister
        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($allowedInvoices) {
            $zahlung = $event->getData();
            $form = $event->getForm();

            // If editing and has a dienstleister, filter rechnungen
            if ($zahlung && $zahlung->getDienstleister()) {
                $dienstleister = $zahlung->getDienstleister();

                $form->add('rechnung', EntityType::class, [
                    'class' => Rechnung::class,
                    'choices' => array_values(array_filter($allowedInvoices, static fn (Rechnung $rechnung): bool => $rechnung->getDienstleister()?->getId() === $dienstleister->getId())),
                    'choice_label' => static function (Rechnung $rechnung) {
                        return $rechnung->getInformation() .
                            ($rechnung->getRechnungsnummer() ? ' (' . $rechnung->getRechnungsnummer() . ')' : '') .
                            ' - ' . $rechnung->getBetragMitSteuern() . ' €';
                    },
                    'label' => 'Rechnung',
                    'required' => false,
                    'placeholder' => '-- Rechnung auswählen --',
                    'attr' => [
                        'data-zahlung-form-target' => 'rechnung',
                    ],
                ]);
            }
        });

        // Handle form submission
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($allowedInvoices) {
            $data = $event->getData();
            $form = $event->getForm();

            // If dienstleister is selected, update rechnung field with filtered choices
            if (!empty($data['dienstleister'])) {
                $form->add('rechnung', EntityType::class, [
                    'class' => Rechnung::class,
                    'choices' => array_values(array_filter($allowedInvoices, static fn (Rechnung $rechnung): bool => $rechnung->getDienstleister()?->getId() === (int) $data['dienstleister'])),
                    'choice_label' => static function (Rechnung $rechnung) {
                        return $rechnung->getInformation() .
                            ($rechnung->getRechnungsnummer() ? ' (' . $rechnung->getRechnungsnummer() . ')' : '') .
                            ' - ' . $rechnung->getBetragMitSteuern() . ' €';
                    },
                    'label' => 'Rechnung',
                    'required' => false,
                    'placeholder' => '-- Rechnung auswählen --',
                    'attr' => [
                        'data-zahlung-form-target' => 'rechnung',
                    ],
                ]);
            }
        });
    }

    /** @return list<Weg> */
    protected function wegChoices(): array
    {
        $wegIds = $this->wegAccess->readableWegIds();

        return [] === $wegIds ? [] : $this->wegRepository->findBy(['id' => $wegIds]);
    }

    /** @return list<WegEinheit> */
    private function unitChoices(): array
    {
        $wegs = $this->wegChoices();
        if ([] === $wegs) {
            return [];
        }

        return $this->einheitRepository->findBy(['weg' => $wegs], ['nummer' => 'ASC']);
    }

    /** @return list<Rechnung> */
    private function invoiceChoices(): array
    {
        $invoiceIds = $this->legacyAccess->readableSourceIds(LegacyWegSource::Rechnung);

        return [] === $invoiceIds ? [] : $this->rechnungRepository->findBy(['id' => $invoiceIds], ['id' => 'DESC']);
    }
}
