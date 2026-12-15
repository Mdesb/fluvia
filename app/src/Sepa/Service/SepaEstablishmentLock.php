<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Organisation\Entity\Etablissement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Verrou par établissement des gestes de remise (génération, validation, annulation, dépôt) : un `SELECT … FOR UPDATE`
 * natif, paramétré, sur la configuration créancier de l'établissement.
 *
 * ⚠ DOIT ÊTRE LA PREMIÈRE REQUÊTE DE LA TRANSACTION. MariaDB tourne en REPEATABLE READ (mesuré : `@@transaction_isolation`
 * = REPEATABLE-READ, global et session) : l'instantané d'une transaction naît à sa première lecture cohérente. Lire la
 * configuration par l'ORM avant de verrouiller faisait relire, après l'attente du verrou, l'état d'AVANT le commit
 * du geste concurrent (annuler une remise déjà déposée, reprendre des échéances déjà portées). Une lecture verrouillante
 * rend, elle, la dernière valeur validée et n'établit pas l'instantané : les lectures suivantes sont postérieures au verrou.
 */
final class SepaEstablishmentLock
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** À appeler dans une transaction ouverte, avant toute autre lecture. */
    public function acquire(Etablissement $etablissement): string
    {
        $id = $this->em->getConnection()->fetchOne(
            'SELECT id FROM sepa_config_creancier WHERE etablissement_id = ? FOR UPDATE',
            [$etablissement->getId()->toBinary()],
        );
        if (false === $id) {
            throw new UnprocessableEntityHttpException('Aucune configuration créancier SEPA pour cet établissement.');
        }

        return (string) $id;
    }
}
