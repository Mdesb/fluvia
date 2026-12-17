<?php

declare(strict_types=1);

namespace App\Facturation\EventListener;

use App\Facturation\Entity\Facture;
use App\Facturation\Entity\InstallmentInvoice;
use App\Recouvrement\Event\IncidentImpayeDetecteEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Relie l'incident d'impayé à la facture d'échéance qu'il vient rouvrir (plan sepa-raccordement-bancaire, étape 9).
 *
 * `IncidentImpaye::$factureOrigineRef` n'était renseigné par personne : à la régularisation à l'accueil,
 * `SettleInvoiceOnIncidentResolvedListener` retombait donc toujours sur `encaisserSansPiece` et ne soldait aucune facture.
 * C'est ICI (Facturation) qu'on résout la pièce, par la référence d'échéance d'origine : D2, `App\Recouvrement` ne connaît
 * pas Facturation.
 *
 * Cloisonnement : la réservation ET la facture doivent être de l'établissement de l'incident, sinon rien n'est relié. Un incident déjà relié ne
 * change pas. Ne lève rien : un incident sans facture est un cas normal (échéance non encore facturée).
 */
#[AsEventListener]
final class LinkIncidentToInvoiceListener
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(IncidentImpayeDetecteEvent $event): void
    {
        $incident = $event->incident;
        $origin = $incident->getReferenceEcheanceOrigine();
        if (null === $origin || '' === $origin || null !== $incident->getFactureOrigineRef()) {
            return;
        }

        $reservation = $this->em->getRepository(InstallmentInvoice::class)->findOneBy(['originReference' => $origin]);
        $invoiceId = $reservation?->getInvoiceId();
        $establishmentId = $incident->getEtablissement()?->getId();
        if (null === $invoiceId || null === $establishmentId || true !== $reservation->getEtablissement()?->getId()->equals($establishmentId)) {
            return;
        }

        $invoice = $this->em->getRepository(Facture::class)->find($invoiceId);
        if (!$invoice instanceof Facture || true !== $invoice->getEtablissement()?->getId()->equals($establishmentId)) {
            return;
        }

        $incident->setFactureOrigineRef($invoice->getId());
        // Flush nécessaire : `MoteurRecouvrementHandler::detecterRejet` ne flushe plus après ce dispatch quand l'accès n'est pas
        // coupé tout de suite, et ses appelants non plus ; sans lui le lien serait perdu (test : régularisation à l'accueil).
        $this->em->flush();
    }
}
