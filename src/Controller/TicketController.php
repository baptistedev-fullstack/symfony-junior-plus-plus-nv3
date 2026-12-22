<?php

namespace App\Controller;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Form\TicketType;
use App\Form\TransitionType;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Ticket\TicketDesk;
use App\Ticket\TicketStatus;
use App\Ticket\TicketText;
use App\Ticket\TicketWorkflow;
use App\Ticket\TransitionRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les pages des tickets. Une adresse que l'on n'a pas le droit de voir donne 404, comme une adresse qui n'existe pas.
 */
final class TicketController extends AbstractController
{
    /** La colonne « id » est un entier PostgreSQL sur 32 bits. */
    private const int MAX_ID = 2147483647;

    /** Le libellé du bouton de chaque action. */
    public const array ACTION_LABELS = [
        TicketWorkflow::TAKE => 'Prendre le ticket',
        TicketWorkflow::ASK => 'Poser une question',
        TicketWorkflow::ANSWER => 'Répondre',
        TicketWorkflow::RESUME => 'Reprendre sans réponse',
        TicketWorkflow::RESOLVE => 'Résoudre',
        TicketWorkflow::REOPEN => 'Rouvrir le ticket',
        TicketWorkflow::CLOSE => 'Clore le ticket',
        TicketWorkflow::CANCEL => 'Annuler la demande',
    ];

    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly TicketWorkflow $workflow,
    ) {
    }

    #[Route('/tickets', name: 'app_ticket_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Un paramètre envoyé en tableau (?etat[]=x) lève une BadRequestException, convertie en 400 par le noyau.
        $status = $this->statusFilter($request->query->get('etat'));
        $page = $this->pageNumber($request->query->get('page', '1'));

        $paginator = $this->tickets->findVisibleTo($this->member(), $status, $page);
        $pages = max(1, (int) ceil(\count($paginator) / TicketRepository::PER_PAGE));
        if ($page > $pages) {
            throw $this->createNotFoundException();
        }

        return $this->render('ticket/index.html.twig', [
            'tickets' => $paginator,
            'status' => $status,
            'statuses' => TicketStatus::cases(),
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    #[Route('/tickets/nouveau', name: 'app_ticket_new', methods: ['GET', 'POST'])]
    public function new(Request $request, TicketDesk $desk): Response
    {
        $form = $this->createForm(TicketType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{title: string, description: string} $data */
            $data = $form->getData();
            $ticket = $desk->open($data['title'], $data['description']);
            $this->addFlash('success', 'Votre demande a été enregistrée.');

            return $this->redirectToRoute('app_ticket_show', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
        }

        // Un formulaire refusé répond 422 : AbstractController::render() le déduit du formulaire.
        return $this->render('ticket/new.html.twig', ['form' => $form]);
    }

    #[Route('/tickets/{id}', name: 'app_ticket_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(string $id, TicketEventRepository $events): Response
    {
        $ticket = $this->visibleTicket($id);
        $actions = $this->actions($ticket);

        return $this->render('ticket/show.html.twig', [
            'ticket' => $ticket,
            'history' => $events->findHistory($ticket),
            'actions' => $actions,
            'form' => [] === $actions ? null : $this->createForm(TransitionType::class)->createView(),
            'comment_limit' => TicketText::limit(TicketDesk::COMMENT_MAX_LENGTH),
            'comment_max' => TicketDesk::COMMENT_MAX_LENGTH,
        ]);
    }

    /**
     * Ordre des contrôles : connexion (pare-feu), ticket visible, action connue, jeton CSRF, puis TicketDesk.
     * Un refus ferme l'EntityManager : on redirige tout de suite, sans rien relire ni afficher dans cette requête.
     */
    #[Route('/tickets/{id}/{transition}', name: 'app_ticket_transition', requirements: ['id' => '\d+', 'transition' => '[a-z_]+'], methods: ['POST'])]
    public function transition(string $id, string $transition, Request $request, TicketDesk $desk): Response
    {
        $ticket = $this->visibleTicket($id);
        if (!\array_key_exists($transition, self::ACTION_LABELS)) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(TransitionType::class)->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', 'Le formulaire a expiré ou n\'est pas valide : rechargez la page, puis recommencez.');

            return $this->back($ticket);
        }

        $comment = $form->get('comment')->getData();
        try {
            $desk->apply($ticket, $transition, \is_string($comment) ? $comment : null);
        } catch (TransitionRefused $refused) {
            $this->addFlash('error', $refused->getMessage());

            return $this->back($ticket);
        }
        $this->addFlash('success', \sprintf('Le ticket est maintenant « %s ».', $ticket->getStatus()->label()));

        return $this->back($ticket);
    }

    private function back(Ticket $ticket): Response
    {
        return $this->redirectToRoute('app_ticket_show', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
    }

    private function member(): Member
    {
        $member = $this->getUser();
        \assert($member instanceof Member);

        return $member;
    }

    private function visibleTicket(string $id): Ticket
    {
        // L'adresse n'accepte que des chiffres : reste à écarter 0 et ce qui dépasse la colonne, sans conversion qui déborde.
        if (\strlen($id) > 10 || (int) $id < 1 || (int) $id > self::MAX_ID) {
            throw $this->createNotFoundException();
        }

        return $this->tickets->findOneVisibleTo((int) $id, $this->member()) ?? throw $this->createNotFoundException();
    }

    private function statusFilter(mixed $value): ?TicketStatus
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return \is_string($value) ? (TicketStatus::tryFrom($value) ?? throw $this->createNotFoundException()) : throw $this->createNotFoundException();
    }

    private function pageNumber(mixed $value): int
    {
        // Chiffres seulement, sans zéro devant ni plus de six chiffres : le décalage SQL ne peut pas déborder.
        if (!\is_string($value) || 1 !== preg_match('/^[1-9][0-9]{0,5}$/D', $value)) {
            throw $this->createNotFoundException();
        }

        return (int) $value;
    }

    /**
     * Les boutons de la page : les transitions que le membre connecté peut faire maintenant, dans l'ordre du parcours.
     *
     * @return list<array{name: string, label: string, comment: bool, required: bool}>
     */
    private function actions(Ticket $ticket): array
    {
        $actions = [];
        foreach ($this->workflow->getEnabledTransitions($ticket) as $transition) {
            $name = $transition->getName();
            $actions[] = [
                'name' => $name,
                'label' => self::ACTION_LABELS[$name],
                // Prendre un ticket ne demande aucun commentaire : pas de zone de texte pour cette seule action.
                'comment' => TicketWorkflow::TAKE !== $name,
                'required' => \in_array($name, TicketDesk::COMMENT_REQUIRED, true),
            ];
        }

        return $actions;
    }
}
