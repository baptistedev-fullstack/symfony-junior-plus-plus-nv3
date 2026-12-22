<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Le commentaire qui accompagne une action sur un ticket, et le jeton CSRF qui la protège.
 *
 * Aucune contrainte sur le commentaire : TicketDesk le contrôle, après l'état et le droit (le refus le plus utile d'abord).
 * Le bouton choisi donne la transition, par l'adresse où le formulaire est envoyé (voir « formaction » dans la page).
 *
 * @extends AbstractType<array{comment: ?string}>
 */
final class TransitionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('comment', TextareaType::class, [
            'label' => 'Commentaire',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_token_id' => 'transition',
            // Un jeton faux ou absent est une erreur de formulaire, que le contrôleur traduit en message.
            'csrf_message' => 'Le formulaire a expiré : rechargez la page, puis recommencez.',
        ]);
    }
}
