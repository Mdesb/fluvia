<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Support;

use App\Membership\Entity\EcheanceSepa;
use App\Organisation\Entity\Etablissement;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Enum\SeqTpSepa;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Montage commun des tests qui rejettent une échéance Sport : depuis l'étape 10 (plan sepa-raccordement-bancaire), un rejet
 * ne s'applique qu'à une ligne de remise partie à la banque. Ce montage fabrique, pour l'échéance voulue, la remise
 * `transmise` (ou `confirmee`) et la ligne qui l'a présentée : le fait que le test suppose déjà vrai, écrit une fois.
 */
trait PresentsInstalments
{
    /**
     * Idempotent : une ligne déjà posée pour cette échéance est rendue telle quelle.
     */
    protected function presentToBank(EcheanceSepa $echeance, SepaLineStatus $status = SepaLineStatus::Transmise, ?string $transmissionReference = null): LigneRemiseSepa
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $reference = (string) $echeance->getId();
        $existing = $em->getRepository(LigneRemiseSepa::class)->findOneBy(['referenceOrigine' => $reference]);
        if ($existing instanceof LigneRemiseSepa) {
            return $existing;
        }

        $abonnement = $echeance->getAbonnement();
        $mandat = $abonnement?->getMandatSepa();
        self::assertNotNull($mandat, 'témoin : l\'échéance doit porter un mandat pour être présentée');

        // Le test a pu vider l'EntityManager entre deux appels : on repart des identifiants, jamais d'objets détachés.
        $etablissement = $em->getRepository(Etablissement::class)->find($abonnement->getEtablissement()->getId());
        $mandat = $em->getRepository(MandatSepa::class)->find($mandat->getId());
        $remise = (new RemiseSepa())
            ->setEtablissement($etablissement)
            ->setMessageId('MSG-' . substr(bin2hex(random_bytes(8)), 0, 16))
            ->setDateCollecte(new \DateTimeImmutable('today'))
            ->setSeqTp(SeqTpSepa::Frst)
            ->setNbTxs(1)
            ->setCtrlSumCentimes($echeance->getMontantCentimes())
            ->setReferenceTransmission($transmissionReference)
            ->setStatut(SepaLineStatus::Confirmee === $status ? StatutRemiseSepa::Confirmee : StatutRemiseSepa::Transmise);
        $ligne = (new LigneRemiseSepa())
            ->setMandat($mandat)
            ->setSeqTp(SeqTpSepa::Frst)
            ->setMontantCentimes($echeance->getMontantCentimes())
            ->setEndToEndId('E2E-' . substr(bin2hex(random_bytes(8)), 0, 16))
            ->setLibelle('Présentation de test')
            ->setReferenceOrigine($reference)
            ->setStatut($status);
        $remise->addLigne($ligne);
        $em->persist($remise);
        $em->flush();

        return $ligne;
    }
}
