<?php

namespace App\Form;

use App\Ticket\TicketText;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Ouvrir un ticket : un titre d'une ligne (la taille de la colonne) et une description, bornée : de quoi décrire un
 * problème, pas de quoi déposer un journal d'erreurs. Les limites sont les constantes ci-dessous, et rien d'autre.
 *
 * @extends AbstractType<array{title: string, description: string}>
 */
final class TicketType extends AbstractType
{
    public const int TITLE_MAX_LENGTH = 120;
    public const int DESCRIPTION_MAX_LENGTH = 5000;

    private const string FORBIDDEN_CHARACTERS = 'Ce champ contient des caractères non autorisés.';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Titre',
                'attr' => ['maxlength' => self::TITLE_MAX_LENGTH, 'autocomplete' => 'off'],
                'constraints' => [new Assert\Sequentially([
                    self::encoding(),
                    new Assert\NotBlank(message: 'Le titre est obligatoire.', normalizer: TicketText::trim(...)),
                    new Assert\Regex(pattern: '/^\P{Cc}*\z/u', message: 'Le titre doit tenir sur une seule ligne.'),
                    new Assert\Length(max: self::TITLE_MAX_LENGTH, maxMessage: \sprintf('Le titre dépasse %s caractères.', TicketText::limit(self::TITLE_MAX_LENGTH))),
                ])],
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Description',
                'attr' => ['maxlength' => self::DESCRIPTION_MAX_LENGTH, 'rows' => 8],
                'constraints' => [new Assert\Sequentially([
                    self::encoding(),
                    new Assert\NotBlank(message: 'La description est obligatoire.', normalizer: TicketText::trim(...)),
                    new Assert\Length(max: self::DESCRIPTION_MAX_LENGTH, maxMessage: \sprintf('La description dépasse %s caractères.', TicketText::limit(self::DESCRIPTION_MAX_LENGTH))),
                ])],
            ])
            // Un navigateur envoie « \r\n » pour un retour à la ligne : un seul caractère pour l'utilisateur, un seul pour la limite.
            ->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $data = $event->getData();
                if (\is_array($data) && \is_string($data['description'] ?? null)) {
                    $data['description'] = str_replace(["\r\n", "\r"], "\n", $data['description']);
                    $event->setData($data);
                }
            });
    }

    /**
     * PostgreSQL n'enregistre ni l'octet NUL ni un texte qui n'est pas de l'UTF-8 : refus propre, avant la base.
     */
    private static function encoding(): Constraint
    {
        return new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context): void {
            if (\is_string($value) && !TicketText::isStorable($value)) {
                $context->buildViolation(self::FORBIDDEN_CHARACTERS)->addViolation();
            }
        });
    }
}
