<?php

declare(strict_types=1);

namespace App\Membership\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Recouvrement\Entity\IncidentImpaye;
use App\Membership\Entity\EcheanceSepa;
use App\Sepa\Service\RejectionApplier;
use App\Vente\Service\LecteurCorps;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\CalculateurDroits;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /sport/echeances/{id}/simuler-rejet — simule le retour banque d'un rejet pour une échéance Sport (US-SPORT-05, CA-5,
 * CA-7), en attendant le retour bancaire réel. Corps :
 *   { "codeRetour": string, "libelleRetour"?: string, "dateRejet"?: "AAAA-MM-JJ" }.
 *
 * FAÇADE de `App\Sepa\Service\RejectionApplier` (plan sepa-raccordement-bancaire, étape 10) : Sport ne fait plus que retrouver
 * la ligne de remise qui a présenté son échéance (par `reference_origine`, bornée à l'établissement de l'abonnement) et
 * déléguer. Rien d'autre n'est écrit ici : échéance `rejetee`, impayé, accès, compteur et extourne sont ceux de la voie
 * unique, les mêmes que pour la saisie à l'écran. Une échéance qu'aucune remise n'a présentée n'a pas pu être rejetée par la
 * banque : 422.
 *
 * @implements ProcessorInterface<EcheanceSepa, IncidentImpaye|JsonResponse>
 */
final class SimulerRejetProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly LecteurCorps $lecteur,
        private readonly RejectionApplier $applier,
        private readonly Security $security,
        private readonly CalculateurDroits $calculateur,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): IncidentImpaye|JsonResponse
    {
        // ── ⚠ `assert()` ICI RENDAIT UN 500, ET LE CAS N'EST PAS THEORIQUE ────────────────────
        //
        // Quand l'echeance visee est hors du perimetre de l'etablissement actif, le fournisseur
        // d'API Platform rend `null` — le cloisonnement fait son travail — et ce `null` arrive
        // jusqu'ici. Un `assert()` le transforme en `AssertionError`, donc en **500 « Internal
        // Server Error »** : le logiciel s'accuse lui-meme d'etre casse alors qu'il vient
        // precisement de proteger la donnee d'un autre exploitant.
        //
        // Mesure du 02/09 : decouvert en ecrivant le test de cloisonnement de l'annulation, qui
        // attendait 403 ou 404 et a lu 500.
        //
        // 404 est aussi la bonne reponse du point de vue de la confidentialite : « introuvable »
        // ne dit pas si la ressource existe ailleurs, la ou « interdit » l'avouerait.
        if (!$data instanceof EcheanceSepa) {
            throw new NotFoundHttpException('Echeance introuvable dans le perimetre de l etablissement actif.');
        }

        $abonnement = $data->getAbonnement();
        $etablissement = $abonnement?->getEtablissement();
        if ($abonnement === null || $etablissement === null) {
            throw new UnprocessableEntityHttpException('Échéance sans abonnement/établissement rattaché.');
        }

        // ⚠ CE GESTE EST UN VRAI REJET BANCAIRE (extourne, impayé, accès coupé) : il exige le droit de déclarer un rejet SEPA,
        //   recalculé contre l'établissement de l'abonnement (la route exige déjà `recouvrement.piloter`).
        $utilisateur = $this->security->getUser();
        $codes = $utilisateur instanceof Utilisateur ? $this->calculateur->codesEffectifs($utilisateur, $etablissement->getId()) : [];
        if (!$this->calculateur->autorise($codes, 'sepa', 'declarer_rejet')) {
            throw new AccessDeniedHttpException('Droit « déclarer un rejet SEPA » requis.');
        }

        // Corps validé APRÈS le droit : un appelant sans droit ne apprend rien des règles de validation (403 avant 422).
        $corps = $this->lecteur->corps();
        $code = \is_string($corps['codeRetour'] ?? null) ? $corps['codeRetour'] : '';
        if (trim($code) === '') {
            throw new UnprocessableEntityHttpException('« codeRetour » est requis (code retour SEPA, ex. AM04).');
        }
        $libelle = isset($corps['libelleRetour']) && \is_string($corps['libelleRetour']) ? $corps['libelleRetour'] : null;
        $dateRejet = RejectionApplier::parseDate($corps['dateRejet'] ?? null);

        $ligne = $this->applier->findLineByOrigin($etablissement, (string) $data->getId());
        if (null === $ligne) {
            throw new UnprocessableEntityHttpException('Aucune ligne de remise SEPA ne porte cette échéance : elle n\'a jamais été présentée à la banque, elle ne peut pas être rejetée.');
        }

        $outcome = $this->applier->apply($ligne, $code, $libelle, $dateRejet);
        if (null === $outcome->incident) {
            // Le rejet EST appliqué (et commité) : pas un code d'erreur, un succès qui dit qu'aucun impayé n'est à recouvrer.
            return new JsonResponse([
                'avertissement' => 'rejet_applique_sans_impaye',
                'detail' => 'Rejet appliqué, mais aucun impayé n\'est à recouvrer pour cette échéance (elle n\'est plus due : annulée, gelée ou déjà rejetée).',
                'suite' => $outcome->followUp,
            ], 200);
        }

        return $outcome->incident;
    }
}
