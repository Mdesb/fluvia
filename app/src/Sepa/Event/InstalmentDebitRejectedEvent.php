<?php

declare(strict_types=1);

namespace App\Sepa\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Émis quand une échéance dont l'encaissement a DÉJÀ été confirmé est rejetée par la banque (plan
 * sepa-raccordement-bancaire, U-3 / P7 : le rejet d'une ligne confirmée contre-passe l'encaissement, il ne fabrique pas d'avoir).
 * Une ligne rejetée AVANT confirmation n'émet rien : aucune écriture n'existe, il n'y a rien à extourner.
 *
 * Le module Facturation s'y branche (D2 : événement, jamais d'appel direct) pour poser le règlement négatif et l'extourne.
 * Primitives seulement : `App\Sepa` ne connaît ni la facture ni la comptabilité.
 *
 * ⚠ L'ÉTABLISSEMENT EST PORTÉ PAR L'ÉVÉNEMENT. Les références d'origine sont globalement uniques mais opaques : sans
 * établissement, l'abonné ne pourrait pas refuser la pièce d'un autre tenant (même leçon que `EcheancesCollecteesEvent`).
 *
 * ⚠ `transmissionReference` est la MÊME valeur que celle de la confirmation (`EcheancesCollecteesEvent::$referenceTransmission`,
 * soit la référence de transmission de la remise, à défaut son `messageId`) : c'est elle qui retrouve le règlement à compenser.
 * L'émetteur (`RejectionApplier`, étape 10 du plan) doit la calculer comme `ConfirmLinesHandler`.
 *
 * ⚠ `amountCents` EST CONTRÔLÉ : l'abonné refuse (422, sans rien écrire) un règlement à compenser SUPÉRIEUR à ce montant ; un règlement
 * inférieur (paiement partiel avant le prélèvement : la collecte règle le solde dû) est compensé en entier. `date` est INFORMATIVE : l'extourne est datée du jour du geste (D45), jamais de la date bancaire.
 *
 * ⚠ L'ÉVÉNEMENT SE VALIDE LUI-MÊME : références non vides de 64 caractères au plus (largeur des colonnes), `endToEndId` nul ou de
 * 35 caractères au plus dans le jeu SEPA. Rien de non validé n'entre dans un libellé scellé. Sinon `\InvalidArgumentException`.
 */
final class InstalmentDebitRejectedEvent
{
    /** Ce que l'abonné a constaté et que l'émetteur doit rendre VISIBLE (ex. `reglement_sous_autre_reference`). */
    private ?string $reversalNote = null;

    /** Jeu de caractères SEPA des identifiants de bout en bout (35 au plus). */
    public const END_TO_END_PATTERN = "/^[A-Za-z0-9+?\\/:().,' -]{1,35}\$/D";

    public function __construct(
        public readonly string $originReference,
        public readonly string $transmissionReference,
        public readonly string $endToEndId,
        public readonly int $amountCents,
        public readonly \DateTimeImmutable $date,
        public readonly Uuid $establishmentId,
    ) {
        foreach (['originReference' => $originReference, 'transmissionReference' => $transmissionReference] as $name => $value) {
            if ('' === $value || mb_strlen($value) > 64) {
                throw new \InvalidArgumentException(sprintf('« %s » doit compter de 1 à 64 caractères.', $name));
            }
        }
        if (1 !== preg_match(self::END_TO_END_PATTERN, $endToEndId)) {
            throw new \InvalidArgumentException('« endToEndId » doit compter de 1 à 35 caractères du jeu SEPA.');
        }
        if ($amountCents <= 0) {
            throw new \InvalidArgumentException('« amountCents » doit être strictement positif.');
        }
    }

    /** Appelé par l'abonné : l'extourne n'a pas été faite comme prévu ; l'émetteur le remonte à l'exploitant. */
    public function reportNote(string $note): void
    {
        $this->reversalNote = $note;
    }

    public function reversalNote(): ?string
    {
        return $this->reversalNote;
    }
}
