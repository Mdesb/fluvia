<?php

declare(strict_types=1);

namespace App\Crm\Port;

use App\Crm\Dto\ClientCardView;
use App\Crm\Entity\Client;
use App\Securite\Entity\Utilisateur;

/**
 * Frontière Crm → Accès (D2) : les cartes d'un client. Crm ne touche jamais `DroitAcces` ;
 * l'implémentation vit dans Accès (`App\Acces\Adapter\ClientCardsAdapter`).
 */
interface ClientCardsInterface
{
    /**
     * Les cartes du client que l'appelant a le droit de voir : celles dont l'établissement lui
     * ouvre `acces.lire`. Les autres sont absentes, sans trace ni compteur.
     *
     * @return list<ClientCardView>
     */
    public function list(Client $client, Utilisateur $user): array;
}
