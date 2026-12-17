<?php

declare(strict_types=1);

/**
 * Processus enfant des tests de concurrence (`BatchConcurrencyTest`) : démarre le noyau de test et exécute UN geste de
 * remise dans son propre processus, donc sur sa propre connexion MariaDB. Rend une ligne JSON sur la sortie standard.
 *
 *   php run-batch-action.php approve|cancel|deposit|confirm <idRemise>
 *   php run-batch-action.php reverse <idFacture> <référence du règlement> <idEtablissement> <centimes>   (extourne du règlement, facture chargée AVANT le verrou)
 *   php run-batch-action.php settle <idFacture>   (règlement manuel du solde, facture chargée AVANT le verrou)
 *   php run-batch-action.php generate <idEtablissement> <reference> <idMandat> <centimes>
 */

use App\Facturation\Entity\Facture;
use App\Facturation\Service\ReglementFactureHandler;
use App\Kernel;
use App\Organisation\Entity\Etablissement;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Port\EcheanceSepaSource;
use App\Sepa\Service\ApproveBatchHandler;
use App\Sepa\Service\CancelBatchHandler;
use App\Sepa\Service\ConfirmLinesHandler;
use App\Sepa\Service\DeclareBatchDepositHandler;
use App\Sepa\Service\GenerationRemiseHandler;
use Symfony\Component\Uid\Uuid;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$em = $container->get('doctrine')->getManager();

[, $op] = $argv;
try {
    if ('generate' === $op) {
        [, , $idEtab, $reference, $idMandat, $centimes] = $argv;
        $etablissement = $em->find(Etablissement::class, $idEtab);
        $source = new class($reference, Uuid::fromString($idMandat), (int) $centimes) implements EcheanceSepaSource {
            public function __construct(private readonly string $reference, private readonly Uuid $mandat, private readonly int $centimes)
            {
            }

            public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
            {
                return [new EcheanceSepaDue($this->reference, $this->mandat, $this->centimes, 'Concurrence', $dateExecution)];
            }

            public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerCollectees(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerRejetee(Etablissement $etablissement, string $referenceOrigine): RejectionResult
            {
                return RejectionResult::notMine();
            }

            public function currentState(Etablissement $etablissement, \DateTimeImmutable $collectionDate, array $referencesOrigine): array
            {
                return [];
            }
        };
        $remise = $container->get(GenerationRemiseHandler::class)->generer($etablissement, new \DateTimeImmutable('today'), $source);
    } elseif ('reverse' === $op) {
        // Comme le listener de rejet : la facture est chargée avant d'attendre quoi que ce soit (état périmé), aucune transaction.
        $facture = $em->find(Facture::class, $argv[2]);
        $auteur = $em->getRepository(\App\Securite\Entity\Utilisateur::class)->findOneBy(['email' => \App\DataFixtures\SocleFixtures::ADMIN_EMAIL]);
        $resultat = $container->get(\App\Facturation\Service\SettlementReversalHandler::class)->reverse($facture, Uuid::fromString($argv[4]), $argv[3], (int) $argv[5], $auteur);
        echo json_encode(['ok' => true, 'statut' => $facture->getStatut()->value, 'extourne' => null !== $resultat->negative, 'raison' => $resultat->skipReason]), "\n";

        return;
    } elseif ('settle' === $op) {
        // Comme `EnregistrerReglementProcessor` : la facture est chargée avant d'attendre quoi que ce soit (état périmé), aucune transaction.
        $facture = $em->find(Facture::class, $argv[2]);
        $auteur = $em->getRepository(\App\Securite\Entity\Utilisateur::class)->findOneBy(['email' => \App\DataFixtures\SocleFixtures::ADMIN_EMAIL]);
        $reglement = $container->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        echo json_encode(['ok' => true, 'statut' => $facture->getStatut()->value]), "\n";

        return;
    } else {
        // La remise est lue AVANT d'attendre le verrou, comme le fait le processeur : c'est l'état « périmé » à relire.
        $remise = $em->find(RemiseSepa::class, $argv[2]);
        $handler = match ($op) {
            'approve' => $container->get(ApproveBatchHandler::class)->approve(...),
            'cancel' => $container->get(CancelBatchHandler::class)->cancel(...),
            'deposit' => $container->get(DeclareBatchDepositHandler::class)->declareDeposit(...),
            'confirm' => $container->get(ConfirmLinesHandler::class)->confirm(...),
        };
        $remise = $handler($remise);
    }
    echo json_encode(['ok' => true, 'statut' => $remise->getStatut()->value, 'nbTxs' => $remise->getNbTxs()]), "\n";
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'class' => $e::class, 'message' => $e->getMessage(), 'code' => $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $e->getStatusCode() : null]), "\n";
}
