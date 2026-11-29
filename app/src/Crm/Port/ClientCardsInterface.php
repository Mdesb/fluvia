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

    /**
     * Rattache à ce client la carte portant ce n° (support → appairage actif → droit). Rend
     * l'identifiant du droit. Une carte déjà portée par CE client est un succès sans second audit.
     *
     * Même `NotFoundHttpException` « Carte introuvable. » pour un n° inconnu, une carte sans appairage
     * actif, hors du groupe du client, ou d'un établissement où l'appelant n'a pas `acces.appairer`
     * et `acces.lire` ; `ConflictHttpException` seulement une fois ce périmètre franchi.
     * Persiste l'audit sans flusher : l'appelant flushe.
     */
    public function attach(Client $client, string $identifier, Utilisateur $user): string;

    /**
     * Détache le droit de CE client (jamais chargé par son seul id). 404 « Carte introuvable. » si le
     * droit n'est pas porté par ce client, ou hors du périmètre `acces.appairer` de l'appelant.
     * Persiste l'audit sans flusher : l'appelant flushe.
     */
    public function detach(Client $client, string $rightId, Utilisateur $user): void;

    /**
     * Toutes les cartes dont ce client est porteur, SANS filtre par établissement : c'est le droit
     * d'accès de la personne (export RGPD, D-11). Chaque carte : supportNumber, product, establishment
     * (libellé), validFrom, validUntil (ISO 8601 ou null), state. Aucun identifiant interne de droit.
     *
     * @return list<array{supportNumber: ?string, product: ?string, establishment: ?string, validFrom: ?string, validUntil: ?string, state: string}>
     */
    public function exportFor(Client $client): array;
}
