<?php

declare(strict_types=1);

namespace App\Sepa\Port;

use App\Organisation\Entity\Etablissement;
use App\Sepa\Dto\DueState;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\RemiseSepa;

/**
 * Port fourni PAR une verticale (Sport, Piscine…) AU module SEPA partagé (plan §3/§5) : chaque
 * verticale possède son propre échéancier métier (ex. `App\Membership\Entity\EcheanceSepa`) que le module
 * SEPA ne connaît pas. `App\Sepa\Service\GenerationRemiseHandler` reçoit une implémentation de ce port
 * en paramètre (jamais injectée globalement : plusieurs verticales peuvent coexister).
 */
interface EcheanceSepaSource
{
    /** @return list<EcheanceSepaDue> Échéances dues pour l'établissement à la date d'exécution donnée. */
    public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array;

    /**
     * L'exploitant a déposé la remise : ces échéances sont en route vers la banque, sans être
     * encaissées. Chaque source ne touche QUE les échéances de `$etablissement` : une référence qui
     * n'est pas la sienne, ou qui est celle d'un autre établissement, est ignorée. Transition
     * monotone : une échéance déjà plus avancée ne recule pas.
     *
     * Contrat commun aux trois méthodes d'écriture : aucune source ne flushe, l'appelant le fait.
     *
     * @param list<string> $referencesOrigine
     */
    public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void;

    /**
     * Marque les échéances d'origine (identifiées par `EcheanceSepaDue::$referenceOrigine`) comme
     * collectées dans la remise donnée. C'est la CONFIRMATION de l'encaissement : rien de ce qui ne
     * vaut qu'une fois l'argent vu ne se pose avant. Même périmètre et même monotonie que
     * `marquerTransmises()`.
     *
     * @param list<string> $referencesOrigine
     */
    public function marquerCollectees(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void;

    /**
     * Le prélèvement de cette échéance est rejeté. Rend « pas ma référence » (pour cet
     * établissement), « la mienne, sans redevable » ou « la mienne, et son redevable ».
     *
     * ⚠ Seule Sport porte un état de rejet (`rejetee`), donc seule Sport rend `withoutDebtor()` à un
     * rejeu. Réservation et CardFallback n'en portent aucun : le redevable est tout ce qu'elles
     * rendent, et rejouer le même rejet le rend de nouveau. L'idempotence est alors tenue par la
     * ligne de remise (voie de rejet unique, étape 10 du plan), pas par ces sources.
     */
    public function marquerRejetee(Etablissement $etablissement, string $referenceOrigine): RejectionResult;

    /**
     * État courant des échéances désignées, bornées à `$etablissement`, pour la date de prélèvement
     * `$collectionDate` de la remise. LECTURE SEULE. Une référence que la source ne reconnaît pas pour cet
     * établissement n'apparaît pas dans le résultat ; une même référence peut y figurer plusieurs fois
     * (deux mandats d'un même établissement qui la partagent). Sert à la revérification avant envoi
     * (plan §8) : l'appelant compare montant, mandat et `stillDue` à sa ligne.
     *
     * @param list<string> $referencesOrigine
     *
     * @return list<DueState>
     */
    public function currentState(Etablissement $etablissement, \DateTimeImmutable $collectionDate, array $referencesOrigine): array;
}
