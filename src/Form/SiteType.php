<?php

namespace App\Form;

use App\Entity\Site;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire de creation d'un site : nom technique et domaine.
 */
class SiteType extends AbstractType
{
    /**
     * Declare les champs du formulaire.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du site',
                'help' => 'Lettres minuscules et chiffres, 3 à 30 caractères. Sert pour le dossier et la base de données.',
                'attr' => ['placeholder' => 'monsite', 'autocomplete' => 'off'],
            ])
            ->add('domain', TextType::class, [
                'label' => 'Domaine',
                'help' => 'Sans http:// ni www, le site répondra aussi sur www.',
                'attr' => ['placeholder' => 'monsite.fr', 'autocomplete' => 'off'],
            ]);
    }

    /**
     * Relie le formulaire a l'entite Site.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Site::class,
        ]);
    }
}
