<?php

declare(strict_types=1);

namespace App\Crm\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Crm\Entity\Client;
use Doctrine\ORM\EntityManagerInterface;
use App\Vente\Port\RechercheSupportInterface;
use App\Vente\Service\LecteurCorps;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /clients/{id}/rattacher-support (CA-1, §2.3 plan-crm.md) : vérifie qu'un n° de support/carte
 * émis par M2 est bien rattaché à cette fiche client (recherche par n° de carte).
 * Corps : { "identifiant": "…" }.
 *
 * @implements ProcessorInterface<Client, JsonResponse>
 */
final class RattacherSupportProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly LecteurCorps $lecteur,
        private readonly RechercheSupportInterface $rechercheSupport,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        \assert($data instanceof Client);

        $identifiant = \is_string($this->lecteur->corps()['identifiant'] ?? null) ? (string) $this->lecteur->corps()['identifiant'] : '';
        if ($identifiant === '') {
            throw new UnprocessableEntityHttpException('Le champ « identifiant » (n° de support) est requis.');
        }

        $clientTrouve = $this->rechercheSupport->clientPourSupport($identifiant);
        if ($clientTrouve === null) {
            throw new NotFoundHttpException('Aucun client rattaché à ce n° de support.');
        }
        // D-10 : un client trouvé hors du groupe de la fiche est indiscernable d'un support inconnu
        // (un 422 « autre client » servait de sonde entre groupes).
        if ((string) $clientTrouve !== (string) $data->getId()) {
            if (!$this->sameGroup($clientTrouve, $data)) {
                throw new NotFoundHttpException('Aucun client rattaché à ce n° de support.');
            }
            throw new UnprocessableEntityHttpException('Ce n° de support est rattaché à un autre client.');
        }

        return new JsonResponse(['client' => (string) $data->getId(), 'identifiant' => $identifiant, 'rattache' => true]);
    }

    /** Le client trouvé est-il du groupe de la fiche ? Le groupe est dans la requête : rien ne se charge hors périmètre. */
    private function sameGroup(Uuid $foundId, Client $client): bool
    {
        $group = $client->getGroupe();
        if ($group === null) {
            return false;
        }

        return $this->em->createQuery(
            'SELECT COUNT(c.id) FROM ' . Client::class . ' c WHERE c.id = :id AND IDENTITY(c.groupe) = :groupe',
        )
            ->setParameter('id', $foundId, 'uuid')
            ->setParameter('groupe', $group->getId(), 'uuid')
            ->getSingleScalarResult() > 0;
    }
}
