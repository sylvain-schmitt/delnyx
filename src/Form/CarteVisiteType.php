<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\CarteVisite;
use App\Entity\Client;
use App\Repository\CarteVisiteRepository;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

class CarteVisiteType extends AbstractType
{
    public function __construct(private readonly CarteVisiteRepository $cartes) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('prenom', TextType::class, ['label' => 'Prénom'])
            ->add('nom', TextType::class, ['label' => 'Nom'])
            ->add('titre', TextType::class, [
                'label' => 'Métier ou fonction',
                'required' => false,
                'attr' => ['placeholder' => 'Ex. : Agent immobilier, Plombier chauffagiste…'],
            ])
            ->add('entreprise', TextType::class, ['label' => 'Entreprise', 'required' => false])
            ->add('accroche', TextType::class, [
                'label' => 'Ligne de présentation',
                'required' => false,
                'attr' => ['placeholder' => 'Ex. : Transactions et estimations · Lure et environs'],
                'help' => 'Affichée sous le nom, et reprise en note dans la fiche contact.',
            ])
            ->add('telephone', TelType::class, ['label' => 'Téléphone', 'required' => false, 'attr' => ['placeholder' => '06 12 34 56 78']])
            ->add('email', EmailType::class, ['label' => 'E-mail', 'required' => false])
            ->add('site', UrlType::class, [
                'label' => 'Site internet',
                'required' => false,
                'default_protocol' => 'https',
                'attr' => ['placeholder' => 'https://…'],
            ])
            ->add('rue', TextType::class, ['label' => 'Rue', 'required' => false])
            ->add('codePostal', TextType::class, ['label' => 'Code postal', 'required' => false])
            ->add('ville', TextType::class, ['label' => 'Ville', 'required' => false])
            ->add('googlePlaceId', TextType::class, [
                'label' => 'Identifiant de la fiche Google (Place ID)',
                'required' => false,
                'attr' => ['placeholder' => 'ChIJ…'],
                'help' => 'Ouvre directement le formulaire d\'avis. À trouver avec l\'outil « Place ID Finder » de Google. Vide = pas de bouton d\'avis.',
            ])
            ->add('fichierPhoto', FileType::class, [
                'label' => 'Photo ou logo',
                'mapped' => false,
                'required' => false,
                // Sans ce filtre, l'iPhone envoie ses photos en HEIC, illisible par GD ; avec, il les convertit en JPEG.
                'attr' => [
                    'accept' => 'image/jpeg,image/png',
                    // Réduite dans le navigateur avant l'envoi (assets/controllers/photo_reduite_controller.js)
                    'data-controller' => 'photo-reduite',
                    'data-action' => 'change->photo-reduite#reduire',
                ],
                'help' => 'JPEG ou PNG. Une photo de téléphone est réduite automatiquement avant l\'envoi. Recadrée en carré, au centre. Sans photo, les initiales s\'affichent.',
                'constraints' => [new File(
                    maxSize: '25M',
                    maxSizeMessage: 'Photo trop lourde ({{ size }} {{ suffix }}) : 25 Mo maximum.',
                    mimeTypes: ['image/jpeg', 'image/png'],
                    mimeTypesMessage: 'Envoyez une image JPEG ou PNG.',
                )],
            ])
            ->add('supprimerPhoto', CheckboxType::class, [
                'label' => 'Retirer la photo actuelle',
                'mapped' => false,
                'required' => false,
            ])
            ->add('couleurPrincipale', ColorType::class, ['label' => 'Couleur principale'])
            ->add('couleurSecondaire', ColorType::class, ['label' => 'Couleur secondaire'])
            ->add('active', CheckboxType::class, [
                'label' => 'Carte active',
                'required' => false,
                'help' => 'Désactivée, la carte affiche « Cette carte n\'est plus disponible » au lieu des coordonnées.',
            ])
            ->add('client', EntityType::class, [
                'label' => 'Client (facturation)',
                'class' => Client::class,
                'choice_label' => 'nomComplet',
                'required' => false,
                'placeholder' => 'Aucun',
                'query_builder' => static fn (EntityRepository $er) => $er->createQueryBuilder('c')->orderBy('c.nom', 'ASC'),
            ]);

        // L'adresse de la carte (/c/…) n'est PAS un champ : elle est tirée du prénom et du nom
        // à la création, puis FIGÉE — elle est écrite dans la puce et le QR imprimé. Le champ
        // visible a été retiré le 12/12 : Chrome y versait l'adresse postale (« adresse »).
        // Posée ici, AVANT la validation, pour que la règle « obligatoire » la trouve.
        $cartes = $this->cartes;
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event) use ($cartes): void {
            $carte = $event->getData();
            if ($carte instanceof CarteVisite && $carte->getId() === null && trim((string) $carte->getSlug()) === '') {
                $carte->setSlug($cartes->slugLibre($carte->getNomComplet()));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CarteVisite::class]);
    }
}
