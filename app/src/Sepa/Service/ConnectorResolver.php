<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Organisation\Entity\Etablissement;
use App\Sepa\Entity\SepaConnectorConfig;
use App\Sepa\Enum\SepaConnectorKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Quel raccordement bancaire sert un établissement (plan sepa-raccordement-bancaire P8). Sans ligne
 * de configuration, c'est « fichiers » : l'exploitant dépose lui-même le pain.008.
 */
final class ConnectorResolver
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function kindFor(Etablissement $etablissement): SepaConnectorKind
    {
        return $this->configFor($etablissement)?->getConnector() ?? SepaConnectorKind::Files;
    }

    public function configFor(Etablissement $etablissement): ?SepaConnectorConfig
    {
        $config = $this->em->getRepository(SepaConnectorConfig::class)
            ->findOneBy(['etablissement' => $etablissement]);

        return $config instanceof SepaConnectorConfig ? $config : null;
    }
}
