<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Task 3 : le strict minimum pour que les emails aient un lien à générer (route « app_ticket_show »).
 * La Task 4 remplace cette action par la vraie page, avec ses droits.
 */
final class TicketController extends AbstractController
{
    #[Route('/tickets/{id}', name: 'app_ticket_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(): Response
    {
        // Aucune page pour l'instant, donc rien à révéler : la même réponse pour tous les numéros.
        throw $this->createNotFoundException();
    }
}
