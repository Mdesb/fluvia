<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Audit\Service\JournalAudit;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Exception\StaleBatchException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Exécute un geste sur une remise (valider, annuler, déposer) sous le MÊME verrou que la génération
 * (`SepaEstablishmentLock` : `SELECT … FOR UPDATE` natif, première requête de la transaction), dans une
 * transaction DBAL manuelle (pas `wrapInTransaction`, qui ferme l'EntityManager sur exception). La remise et
 * ses lignes sont RELUES après le verrou (REPEATABLE READ : voir `SepaEstablishmentLock`) : deux gestes
 * simultanés se suivent au lieu de se croiser. Après un échec, l'EntityManager est vidé : aucune mutation en
 * mémoire ne peut être flushée par la suite.
 * Écrit l'audit G-9 dans l'établissement de la remise (le geste réussi, ou le refus de revérification).
 */
final class BatchActionRunner
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly JournalAudit $journal,
        private readonly SepaEstablishmentLock $lock,
    ) {
    }

    /** @param \Closure(RemiseSepa): (bool|array<string, scalar>) $gesture rend vrai (ou un détail à verser à l'audit) quand quelque chose a changé ; faux : rejeu idempotent, pas d'audit */
    public function run(RemiseSepa $remise, string $auditAction, \Closure $gesture): RemiseSepa
    {
        $etablissement = $remise->getEtablissement();
        if (null === $etablissement) {
            throw new UnprocessableEntityHttpException('Remise sans établissement.');
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->lock->acquire($etablissement);
            $this->reload($remise);

            $resultat = $gesture($remise);
            if (false !== $resultat) {
                $entree = $this->journal->enregistrer($auditAction, 'RemiseSepa', (string) $remise->getId(), $etablissement->getId());
                if (\is_array($resultat)) {
                    $entree->setValeurApres($resultat);
                }
            }
            $this->em->flush();
            $connection->commit();
        } catch (StaleBatchException $e) {
            $this->rollBack();
            $this->em->clear();
            // Le refus se trace aussi (G-9) ; la transaction du geste est défaite, celle-ci est à part.
            $this->journal->enregistrer('sepa.remise_refusee_revalidation', 'RemiseSepa', (string) $remise->getId(), $etablissement->getId());
            $this->em->flush();

            throw $e;
        } catch (\Throwable $e) {
            $this->rollBack();
            $this->em->clear();

            throw $e;
        }

        // Date limite de dépôt dépassée : le geste est ACCEPTÉ (la banque peut encore traiter le fichier), mais dit.
        $limite = $remise->getEcheanceLimiteLe();
        if (null !== $limite && \in_array($remise->getStatut(), [StatutRemiseSepa::Validee, StatutRemiseSepa::Transmise], true)
            && new \DateTimeImmutable('today') > $limite) {
            $remise->setAvertissement(sprintf(
                'Date limite de dépôt dépassée (%s) : la banque peut ne pas traiter le fichier pour la date de prélèvement demandée (%s).',
                $limite->format('d/m/Y'),
                $remise->getDateCollecte()->format('d/m/Y'),
            ));
        }

        return $remise;
    }

    /**
     * Relit la remise et chaque ligne APRÈS le verrou (l'identity map peut porter un état antérieur : la remise a été
     * résolue avant la transaction), puis vérifie par lectures verrouillantes (dernière valeur validée, hors instantané)
     * que ce qu'on tient est bien l'état courant. Sinon : 409, rien n'est fait.
     */
    private function reload(RemiseSepa $remise): void
    {
        $this->em->refresh($remise);
        $lignes = $remise->getLignes()->toArray();
        foreach ($lignes as $ligne) {
            $this->em->refresh($ligne);
        }

        $connection = $this->em->getConnection();
        $statut = $connection->fetchOne('SELECT statut FROM sepa_remise WHERE id = ? FOR UPDATE', [$remise->getId()->toBinary()]);
        /** @var array<string, string> $enBase */
        $enBase = [];
        foreach ($connection->fetchAllAssociative('SELECT id, statut FROM sepa_ligne_remise WHERE remise_id = ? FOR UPDATE', [$remise->getId()->toBinary()]) as $row) {
            $enBase[bin2hex((string) $row['id'])] = (string) $row['statut'];
        }
        $enMemoire = [];
        /** @var LigneRemiseSepa $ligne */
        foreach ($lignes as $ligne) {
            $enMemoire[bin2hex($ligne->getId()->toBinary())] = $ligne->getStatut()->value;
        }
        ksort($enBase);
        ksort($enMemoire);
        if ($statut !== $remise->getStatut()->value || $enBase !== $enMemoire) {
            throw new ConflictHttpException('La remise a été modifiée en parallèle : rechargez-la avant de recommencer.');
        }
    }

    private function rollBack(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }
}
