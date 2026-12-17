<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Organisation\Entity\Etablissement;
use App\Sepa\Entity\ConfigCreancierSepa;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SeqTpSepa;
use App\Sepa\Enum\StatutMandatSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Port\EcheanceSepaSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Génère et transmet une remise SEPA pour un établissement à une date d'exécution donnée (plan §3) :
 * interroge le port `EcheanceSepaSource` fourni par la verticale appelante (Sport, Piscine…), résout
 * la `SeqTp` de chaque échéance (`SeqTpResolver`), construit la remise + ses lignes, génère le pain.008
 * (`Pain008Generator`, régime-aware via `ConfigCreancierSepa`).
 *
 * PRÉPARATION SEULE (plan sepa-raccordement-bancaire, étape 5) : la remise sort `generee` (XML prêt),
 * ses lignes `preparee`. Rien n'est transmis à la banque, aucune échéance ne change d'état, aucun
 * encaissement n'est écrit, aucun `EcheancesCollecteesEvent` n'est émis : la transmission est le geste
 * de l'exploitant (étape 6), la confirmation de l'encaissement vient après (étape 7).
 */
final class GenerationRemiseHandler
{
    /**
     * SEPA ne connait que l'euro — ce n'est pas un reglage, c'est la definition du dispositif.
     *
     * La constante existe pour que la comparaison ci-dessous se lise, pas pour qu'on la change.
     */
    private const DEVISE_SEPA = 'EUR';

    /** Délai de dépôt à la banque quand l'établissement n'a pas de ligne `sepa_connector_config` (= défaut de la colonne). */
    private const DEFAULT_PRESENTATION_DEADLINE_DAYS = 2;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SeqTpResolver $seqTpResolver,
        private readonly Pain008Generator $generator,
        private readonly DebitPreNotifier $preNotifier,
        private readonly ConnectorResolver $connectorResolver,
        private readonly SepaEstablishmentLock $lock,
    ) {
    }

    public function generer(Etablissement $etablissement, \DateTimeImmutable $dateExecution, EcheanceSepaSource $source): RemiseSepa
    {
        // ⚠ SEPA EST UN DISPOSITIF EN EUROS. UNE REMISE DANS UNE AUTRE DEVISE N'EXISTE PAS.
        //
        // `Pain008Generator` ecrit `Ccy="EUR"` sans condition — et c'est JUSTE : le prelevement SEPA
        // ne connait que l'euro. Ce qui serait faux, c'est de laisser passer un etablissement qui
        // compte dans une autre unite : ses montants partiraient tels quels, ETIQUETES EUR, et la
        // banque prelverait ce nombre-la en euros, sur de vrais comptes.
        //
        // Ce cas n'etait pas atteignable hier. Il l'est depuis que l'etablissement porte une devise :
        // une capacite neuve ouvre une porte que rien ne gardait.
        //
        // ⚠ EN PREMIER, AVANT MEME DE CHERCHER LA CONFIGURATION CREANCIER. Ma premiere version etait
        // posee apres, et surtout APRES UN `throw` : elle vivait donc dans la branche « pas de
        // config » et ne s'executait que quand la fonction avait deja renonce. Le code compilait, les
        // 68 tests SEPA restaient verts, et le controle n'existait que dans son commentaire.
        //
        // C'est le test que j'ai ecrit ENSUITE qui l'a dit — pas la relecture.
        if ($etablissement->getDevise() !== self::DEVISE_SEPA) {
            throw new UnprocessableEntityHttpException(sprintf(
                'Le prelevement SEPA n existe qu en euros : cet etablissement compte en %s. '
                . 'Generer la remise etiquetterait ses montants EUR et prelverait le mauvais montant.',
                $etablissement->getDevise(),
            ));
        }


        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $remise = $this->prepare($etablissement, $dateExecution, $source);
            $connection->commit();

            return $remise;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /** Corps de la préparation, dans la transaction ouverte par `generer()` (verrou compris). */
    private function prepare(Etablissement $etablissement, \DateTimeImmutable $dateExecution, EcheanceSepaSource $source): RemiseSepa
    {
        // ⚠ VERROU PAR ÉTABLISSEMENT, PRIS EN PREMIER, AVANT TOUTE LECTURE (même motif que les gestes de remise,
        // voir `SepaEstablishmentLock`) : deux `generer()` simultanés (double clic, deux onglets) liraient tous deux
        // « aucune ligne ouverte » et créeraient deux remises avec les mêmes échéances (double prélèvement). Le verrou
        // est un `SELECT … FOR UPDATE` natif posé AVANT la première lecture cohérente : sous REPEATABLE READ,
        // lire d'abord la configuration par l'ORM aurait figé un instantané antérieur à l'attente, et `withoutOpenLines()`
        // n'aurait pas vu les lignes que la génération concurrente vient de valider.
        $configId = $this->lock->acquire($etablissement);
        $config = $this->em->getRepository(ConfigCreancierSepa::class)->find($configId);
        if (!$config instanceof ConfigCreancierSepa) {
            throw new UnprocessableEntityHttpException('Aucune configuration créancier SEPA (« ConfigCreancierSepa ») pour cet établissement.');
        }

        // ⚠ P2 : UNE ÉCHÉANCE DÉJÀ PORTÉE PAR UNE LIGNE DE REMISE NON ANNULÉE N'EST JAMAIS RE-PROPOSÉE.
        //
        // Depuis que la génération ne transmet plus, l'échéance reste `a_venir` (Sport) / `a_facturer`
        // (no-show) / sans `collectedAt` (repli carte) tant que la remise n'est pas confirmée : sans
        // cette garde, chaque génération reprendrait les mêmes échéances et les prélèverait deux fois.
        // La clé est (mandat, référence) : `originReference` n'est unique que par mandat (deux mandats d'un
        // même établissement peuvent partager une référence, cf. CardFallback).
        // La ligne de remise est le seul témoin commun aux trois verticales. Une ligne REJETÉE compte
        // aussi : Réservation et CardFallback ne portent aucun état de rejet, seule la ligne empêche
        // la re-présentation (pas de représentation automatique). Seule une ligne `annulee` libère.
        $dues = $this->withoutOpenLines($etablissement, $source->echeancesDues($etablissement, $dateExecution));
        if ($dues === []) {
            throw new UnprocessableEntityHttpException('Aucune échéance due pour cette date.');
        }

        $remise = new RemiseSepa();
        $remise->setEtablissement($etablissement)
            ->setDateCreation(new \DateTimeImmutable())
            ->setDateCollecte($dateExecution)
            ->setStatut(StatutRemiseSepa::Brouillon)
            ->setEcheanceLimiteLe($dateExecution->modify(sprintf(
                '-%d days',
                $this->connectorResolver->configFor($etablissement)?->getPresentationDeadlineDays()
                    ?? self::DEFAULT_PRESENTATION_DEADLINE_DAYS,
            )));
        // ⚠ RIEN N'EST PERSISTÉ AVANT LA FIN : l'identifiant est un UUID posé à la construction, donc ni le
        // `messageId` ni les `EndToEndId` n'ont besoin d'un flush. Un refus (remise vide, mandat absent, XML
        // en échec) ne laisse alors ni brouillon orphelin ni ligne flushable par un autre appel.
        $remise->setMessageId('REMISE-' . strtoupper(substr(hash('sha256', (string) $remise->getId()), 0, 20)));

        $seqTpVus = [];
        $nbExclues = 0;
        /** @var array<string, true> $motifsExclusion */
        $motifsExclusion = [];
        $totalCentimes = 0;
        $index = 0;
        foreach ($dues as $due) {
            $mandat = $this->em->getRepository(MandatSepa::class)->find($due->mandatId);
            if (!$mandat instanceof MandatSepa) {
                // Défensif : une échéance dont le mandat n'existe plus n'est pas incluse dans la remise.
                continue;
            }

            // ⚠ CE FILTRE N'EST PAS PRÉVENTIF : IL CORRIGE UN PRÉLÈVEMENT SUR MANDAT RÉVOQUÉ.
            //
            // `DemanderResiliationHandler` passe le mandat à `Revoque` quand un adhérent résilie et
            // qu'aucun autre abonnement ne s'y appuie. Rien n'annule ses échéances restantes : les
            // sorties de `StatutEcheanceSepa::AVenir` sont `Prelevee`, `Rejetee`, `Gelee` et
            // `Annulee` — et cette dernière n'est posée que par un geste MANUEL
            // (`POST /sport/echeances/{id}/annuler`, `CancelScheduledDebitProcessor`), jamais par la
            // résiliation. Le seul écouteur sur `Resiliation` est l'audit. Or
            // `SportEcheanceSepaSource` JOINT le mandat (`->join('a.mandatSepa', 'm')`) pour en tirer
            // l'identifiant, sans jamais filtrer dessus. L'adhérent qui résiliait était donc prélevé
            // sur un mandat révoqué, à la remise suivante.
            //
            // Ne pas retirer ces lignes comme du code mort : l'état est atteint tous les jours par la
            // résiliation. `CardDebitFallback` gardait déjà la bascule carte, et
            // `ReservationEcheanceSepaSource` filtre `['statut' => Actif]` — le chemin principal était
            // le seul à ne rien regarder.
            //
            // L'exclusion est comptée et nommée comme celle du préavis, plutôt que de faire échouer
            // toute la remise : les échéances en règle partent, et ce qui est retenu s'explique.
            if (StatutMandatSepa::Actif !== $mandat->getStatut()) {
                ++$nbExclues;
                $motifsExclusion[sprintf('mandat non actif (%s)', $mandat->getStatut()->value)] = true;
                continue;
            }

            // PAY-2 — on ne prélève pas quelqu'un qu'on n'a pas prévenu. L'échéance non couverte sort
            // de la remise au lieu de la faire échouer : celles qui sont en règle partent, et ce qui
            // est retenu est compté et expliqué plus bas. Un tout-ou-rien retiendrait aussi les
            // échéances régulières, sans rien apprendre à personne.
            $raison = $this->preNotifier->reasonNotCovered(
                $mandat,
                $due->referenceOrigine,
                $due->montantCentimes,
                $dateExecution,
            );
            if (null !== $raison) {
                ++$nbExclues;
                $motifsExclusion[$raison] = true;
                continue;
            }

            $seqTp = $this->seqTpResolver->resoudre($mandat, $due->derniereEcheanceEngagement, $due->paiementUnique);
            $seqTpVus[$seqTp->value] = true;

            $ligne = new LigneRemiseSepa();
            $ligne->setMandat($mandat)
                ->setStatut(SepaLineStatus::Preparee)
                ->setSeqTp($seqTp)
                ->setMontantCentimes($due->montantCentimes)
                ->setEndToEndId($this->genererEndToEndId($remise, ++$index))
                ->setLibelle($due->libelle)
                ->setReferenceOrigine($due->referenceOrigine);
            $remise->addLigne($ligne);

            $totalCentimes += $due->montantCentimes;
            // ⚠ `sequenceCourante` n'est PAS posée ici : préparer n'est pas présenter. Elle le sera au dépôt
            // (étape 6). Le FRST/RCUR de la remise vient de `nbCollectesReussies` (`SeqTpResolver`), pas d'elle.
        }

        $remise->setNbExclues($nbExclues)
            ->setMotifExclusion([] === $motifsExclusion ? null : implode(' ; ', array_keys($motifsExclusion)));

        if ($remise->getLignes()->isEmpty()) {
            // Une remise vide parce que TOUT a été exclu n'est pas une remise vide faute d'échéances.
            // Les confondre ferait chercher un défaut de mandat là où il manque un préavis.
            if ($nbExclues > 0) {
                throw new UnprocessableEntityHttpException(sprintf(
                    // ⚠ CE MESSAGE NE NOMME PLUS UNE SEULE CAUSE. Il disait « écartée(s) faute de
                    // préavis » quand le défaut de préavis était la seule exclusion possible ; depuis
                    // le filtre sur le statut du mandat, il y en a deux, et affirmer la première
                    // enverrait chercher un préavis manquant là où un mandat est révoqué. Les motifs
                    // réels sont déjà collectés — le message les rend, il ne les devine pas.
                    'Aucun prélèvement n\'est autorisé : %d échéance(s) due(s) sur %d écartée(s). Motif(s) : %s. '
                    .'Un prélèvement suppose deux choses : un mandat actif, et un préavis parti — le '
                    .'débiteur doit connaître le montant et la date. Tant que l\'une manque, rien ne '
                    .'peut être collecté.',
                    $nbExclues,
                    \count($dues),
                    implode(' ; ', array_keys($motifsExclusion)),
                ));
            }

            throw new UnprocessableEntityHttpException('Aucune échéance due ne référence un mandat SEPA existant.');
        }

        $remise->setNbTxs($remise->getLignes()->count())
            ->setCtrlSumCentimes($totalCentimes)
            ->setSeqTp(\count($seqTpVus) === 1 ? SeqTpSepa::from((string) array_key_first($seqTpVus)) : null)
            ->setStatut(StatutRemiseSepa::Generee);

        $remise->setContenuXml($this->generator->generer($remise, $config));
        $this->em->persist($remise); // cascade `persist` sur les lignes
        $this->em->flush();

        // ⚠ LE COMPTEUR DE COLLECTES NE BOUGE PAS ICI, ET RIEN D'AUTRE NON PLUS. Ni transmission
        // (étape 6), ni `marquerCollectees` ni `EcheancesCollecteesEvent` (étape 7, à la confirmation) :
        // préparer un pain.008 n'est ni l'envoyer ni l'encaisser. Le compteur FRST/RCUR est incrémenté
        // à la confirmation et décrémenté au rejet d'une ligne confirmée (plan P4) ; tant que rien ne
        // confirme, tout part en FRST, le sens sûr (un FRST présenté à tort passe, un RCUR à tort est rejeté).
        //
        // Les lignes (`reference_origine`) sont la seule trace de ce que la remise porte (garde P2).

        return $remise;
    }

    /**
     * @param list<\App\Sepa\Dto\EcheanceSepaDue> $dues
     *
     * @return list<\App\Sepa\Dto\EcheanceSepaDue>
     */
    private function withoutOpenLines(Etablissement $etablissement, array $dues): array
    {
        if ($dues === []) {
            return [];
        }

        $references = array_values(array_unique(array_map(static fn ($due): string => $due->referenceOrigine, $dues)));
        /** @var array<string, true> $taken */
        $taken = [];
        foreach (array_chunk($references, 500) as $chunk) {
            $found = $this->em->createQueryBuilder()
                ->select('DISTINCT l.referenceOrigine AS ref', 'IDENTITY(l.mandat) AS mandate')
                ->from(LigneRemiseSepa::class, 'l')
                ->join('l.remise', 'r')
                ->where('r.etablissement = :etablissement')
                ->andWhere('l.statut <> :cancelled')
                ->andWhere('l.referenceOrigine IN (:references)')
                ->setParameter('etablissement', $etablissement->getId(), 'uuid')
                ->setParameter('cancelled', SepaLineStatus::Annulee->value)
                ->setParameter('references', $chunk)
                ->getQuery()
                ->getScalarResult();
            foreach ($found as $row) {
                $taken[bin2hex((string) $row['mandate']) . '|' . (string) $row['ref']] = true;
            }
        }

        return array_values(array_filter($dues, static fn ($due): bool => !isset($taken[bin2hex($due->mandatId->toBinary()) . '|' . $due->referenceOrigine])));
    }

    private function genererEndToEndId(RemiseSepa $remise, int $index): string
    {
        return strtoupper(substr(hash('sha256', (string) $remise->getId() . $index), 0, 16));
    }
}
