<?php

declare(strict_types=1);

namespace App\Facturation\EventListener;

use App\Audit\Service\JournalAudit;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\InstallmentInvoice;
use App\Facturation\Service\SettlementReversalHandler;
use App\Securite\Entity\Utilisateur;
use App\Securite\Enum\StatutUtilisateur;
use App\Sepa\Event\InstalmentDebitRejectedEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Un prélèvement déjà encaissé puis rejeté par la banque : la facture d'échéance redevient due, l'encaissement est
 * extourné (plan sepa-raccordement-bancaire, étape 9 ; U-3 : extourne + règlement négatif, jamais d'avoir).
 *
 * Pendant exact de {@see SettleInstallmentInvoiceOnCollecteListener}, avec UNE différence voulue :
 *
 * ⚠ AUCUN `catch`. Le listener de collecte avale les refus métier d'UNE facture pour ne pas bloquer les autres d'une
 * remise ; ici, avaler une exception du reverser (période close, compte de trésorerie manquant) laisserait un rejet
 * consommé SANS extourne : la trésorerie resterait surévaluée sans que rien ne le dise. L'exception remonte à
 * l'émetteur (`RejectionApplier`), dont la transaction est défaite : le rejet reste à rejouer, rien n'est appliqué à moitié.
 *
 * Cloisonnement : on ne touche que la facture de l'établissement porté par l'événement. Une pièce d'un autre établissement
 * est ignorée et tracée dans l'établissement de l'événement, sans l'exposer.
 */
#[AsEventListener]
final class ReverseInstalmentSettlementOnDebitRejectedListener
{
    /** Même compte système que la collecte : la trace dit QUI a agi. */
    private const UNKNOWN_REFERENCE = 'reference_inconnue';

    private const SYSTEM_EMAIL = 'systeme+sepa-encaissement@fluvia.local';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettlementReversalHandler $reversals,
        private readonly JournalAudit $audit,
    ) {
    }

    public function __invoke(InstalmentDebitRejectedEvent $event): void
    {
        $reservation = $this->em->getRepository(InstallmentInvoice::class)->findOneBy(['originReference' => $event->originReference]);
        $invoiceId = $reservation?->getInvoiceId();
        if (null === $invoiceId) {
            // Échéance sans facture émise : rien à extourner côté Facturation.
            return;
        }

        // ⚠ UN SEUL MOTIF NEUTRE pour « introuvable » et « autre établissement » : deux motifs seraient un oracle
        //    d'existence inter-établissements pour qui lit l'audit.
        if (true !== $reservation->getEtablissement()?->getId()->equals($event->establishmentId)) {
            $this->notApplied($event, self::UNKNOWN_REFERENCE, 'ReferenceOrigine', $event->originReference);

            return;
        }
        $invoice = $this->em->getRepository(Facture::class)->find($invoiceId);
        if (!$invoice instanceof Facture || true !== $invoice->getEtablissement()?->getId()->equals($event->establishmentId)) {
            $this->notApplied($event, self::UNKNOWN_REFERENCE, 'ReferenceOrigine', $event->originReference);

            return;
        }

        // Le compte système n'est résolu (et créé) que s'il y a un règlement à compenser.
        $result = $this->reversals->reverse(
            $invoice,
            $event->establishmentId,
            $event->transmissionReference,
            $event->amountCents,
            fn (): Utilisateur => $this->systemUser(),
            $event->endToEndId,
        );
        if (null !== $result->skipReason) {
            // Rien n'a été compensé : ça se dit (jamais un rejet consommé en silence).
            $this->notApplied($event, $result->skipReason, 'Facture', (string) $invoice->getId());
        } elseif ($result->reusedExistingReversal) {
            $this->notApplied($event, 'extourne_existante', 'Facture', (string) $invoice->getId(), 'sepa.extourne_reprise');
        }
    }

    /** Trace dans l'établissement de l'événement. Ne flushe pas : l'émetteur (transaction du rejet) le fait. */
    private function notApplied(InstalmentDebitRejectedEvent $event, string $reason, string $targetType, string $targetId, string $action = 'sepa.extourne_non_appliquee'): void
    {
        $entry = $this->audit->enregistrer($action, $targetType, mb_substr($targetId, 0, 64), $event->establishmentId);
        $entry->setValeurApres(['motif' => $reason]);
    }

    private function systemUser(): Utilisateur
    {
        $existing = $this->em->getRepository(Utilisateur::class)->findOneBy(['email' => self::SYSTEM_EMAIL]);
        if ($existing instanceof Utilisateur) {
            return $existing;
        }

        $user = (new Utilisateur())
            ->setEmail(self::SYSTEM_EMAIL)
            ->setNom('Système (encaissement des échéances SEPA)')
            ->setStatut(StatutUtilisateur::Actif)
            ->setMotDePasse(bin2hex(random_bytes(32)))
            ->setRolesSecurite(['ROLE_SYSTEME']);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
