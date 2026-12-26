<?php

namespace App\Form;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Repository\RechnungRepository;
use App\Repository\WegRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

class DokumentType extends AbstractType
{
    public function __construct(
        private WegRepository $wegs,
        private RechnungRepository $rechnungen,
        private WegMembershipAccess $membershipAccess,
        private LegacyWegAccess $legacyAccess,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $wegIds = $this->membershipAccess->readableWegIds();
        $invoiceIds = $this->legacyAccess->readableSourceIds(LegacyWegSource::Rechnung);
        $builder
            ->add('weg', EntityType::class, [
                'class' => Weg::class,
                'choices' => [] === $wegIds ? [] : $this->wegs->findBy(['id' => $wegIds]),
                'choice_label' => 'bezeichnung',
                'label' => 'WEG',
                'placeholder' => 'WEG auswählen',
                'required' => true,
                'disabled' => $options['edit_mode'],
            ])
            ->add('kategorie', ChoiceType::class, [
                'label' => 'Kategorie',
                'choices' => [
                    'Rechnungen' => 'rechnungen',
                    'Kontoauszüge' => 'bank-statements',
                    'Verträge' => 'vertraege',
                    'Protokolle' => 'protokolle',
                    'Sonstiges' => 'uploads',
                ],
                'placeholder' => 'Kategorie wählen',
                'required' => false,
                'attr' => [
                    'class' => 'bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500',
                ],
            ])
            ->add('beschreibung', TextareaType::class, [
                'label' => 'Beschreibung',
                'required' => false,
                'attr' => [
                    'rows' => 3,
                    'class' => 'bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500',
                ],
            ])
            ->add('rechnung', EntityType::class, [
                'class' => Rechnung::class,
                'choices' => [] === $invoiceIds ? [] : $this->rechnungen->findBy(['id' => $invoiceIds]),
                'choice_label' => static function (Rechnung $rechnung): string {
                    return \sprintf('#%d - %s (%s)',
                        $rechnung->getId(),
                        $rechnung->getInformation(),
                        $rechnung->getDienstleister() ? $rechnung->getDienstleister()->getBezeichnung() : 'Kein Dienstleister'
                    );
                },
                'label' => 'Rechnung (optional)',
                'placeholder' => 'Rechnung auswählen',
                'required' => false,
                'attr' => [
                    'class' => 'bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500',
                ],
            ])
            ->add('dienstleister', EntityType::class, [
                'class' => Dienstleister::class,
                'choice_label' => 'bezeichnung',
                'label' => 'Dienstleister (optional)',
                'placeholder' => 'Dienstleister auswählen',
                'required' => false,
                'attr' => [
                    'class' => 'bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500',
                ],
            ]);

        if (!$options['edit_mode']) {
            $builder->add('datei', FileType::class, [
                'label' => 'Datei hochladen',
                'mapped' => false,
                'required' => true,
                'constraints' => [
                    new File(
                        maxSize: '10M',
                        mimeTypes: [
                            'application/pdf',
                            'application/msword',
                            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                            'application/vnd.ms-excel',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'text/csv',
                            'text/plain',
                            'image/jpeg',
                            'image/png',
                        ],
                        mimeTypesMessage: 'Bitte laden Sie eine gültige Datei hoch (PDF, Word, Excel, CSV, Bild oder Text)',
                        maxSizeMessage: 'Die Datei ist zu groß ({{ size }} {{ suffix }}). Maximal erlaubt sind {{ limit }} {{ suffix }}.',
                    ),
                ],
                'attr' => [
                    'class' => 'block w-full text-sm text-gray-900 border border-gray-300 rounded-lg cursor-pointer bg-gray-50 dark:text-gray-400 focus:outline-none dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400',
                ],
            ]);
        }
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $document = $event->getData();
            if (!$document instanceof Dokument || null === $document->getWeg() || null === $document->getRechnung()) {
                return;
            }
            try {
                $invoiceWeg = $this->legacyAccess->assertAllowed(LegacyWegSource::Rechnung, $document->getRechnung()->getId(), AccountingPermission::Read);
                if ($invoiceWeg->getId() !== $document->getWeg()->getId()) {
                    $event->getForm()->addError(new FormError('Rechnung gehört zu einer anderen WEG.'));
                }
            } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {
                $event->getForm()->addError(new FormError('Rechnung ist nicht für diese WEG freigegeben.'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Dokument::class,
            'edit_mode' => false,
        ]);
    }
}
