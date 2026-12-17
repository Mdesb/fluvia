<?php

declare(strict_types=1);

namespace App\Sepa\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\RejetSepa;
use App\Sepa\Service\RejectionApplier;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\CalculateurDroits;
use App\Vente\Service\LecteurCorps;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * POST /sepa/rejets : saisie à l'écran d'un retour bancaire de rejet. Corps :
 *   { "ligne": iri|uuid, "codeMotif": string, "libelleMotif"?: string, "dateRejet"?: "AAAA-MM-JJ" }.
 *
 * FAÇADE de `RejectionApplier` (plan sepa-raccordement-bancaire, étape 10) : ce processeur ne porte plus aucune règle de rejet.
 * Il résout la ligne, contrôle le périmètre de l'appelant (404), valide le corps (422) et délègue. Le même service sert la
 * simulation Sport et, plus tard, l'import des fichiers de retour : une seule voie, un seul comportement.
 *
 * Rejouer le même rejet est un geste d'exploitant courant (on rafraîchit, on recommence) : le rejeu ne fait rien et rend le
 * rejet d'origine avec `suiteRecouvrement = deja_applique`.
 *
 * @implements ProcessorInterface<mixed, RejetSepa>
 */
final class DeclarerRejetSepaProcessor implements ProcessorInterface
{
    private const NOT_FOUND = 'Ligne de remise introuvable.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LecteurCorps $lecteur,
        private readonly Security $security,
        private readonly CalculateurDroits $calculateur,
        private readonly RejectionApplier $applier,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RejetSepa
    {
        $corps = $this->lecteur->corps();

        $ligne = $this->resoudreLigne($corps['ligne'] ?? null);

        $this->assertLigneDansLePerimetre($ligne);

        $codeMotif = \is_string($corps['codeMotif'] ?? null) ? trim($corps['codeMotif']) : '';
        if ($codeMotif === '') {
            throw new UnprocessableEntityHttpException('« codeMotif » est requis (code retour SEPA, ex. AM04).');
        }
        $libelle = isset($corps['libelleMotif']) && \is_string($corps['libelleMotif']) ? $corps['libelleMotif'] : null;
        $dateRejet = RejectionApplier::parseDate($corps['dateRejet'] ?? null);

        return $this->applier->apply($ligne, $codeMotif, $libelle, $dateRejet)->rejection;
    }

    /**
     * Cloisonnement du retour SEPA (D3, D8).
     *
     * La ligne de remise est résolue depuis un UUID fourni dans le corps de la requête : elle échappe
     * donc par construction aux extensions Doctrine, qui ne s'exécutent que sur les opérations de
     * **lecture** d'API Platform. L'autorité se recalcule ici contre l'établissement de la **remise
     * visée**, jamais contre l'en-tête `X-Etablissement` fourni par le client.
     *
     * Sans ce contrôle, un utilisateur habilité sur un établissement peut déclarer un rejet sur le
     * prélèvement d'un autre — un chemin argent, avec un effet comptable direct.
     */
    private function assertLigneDansLePerimetre(LigneRemiseSepa $ligne): void
    {
        $utilisateur = $this->security->getUser();
        $etablissement = $ligne->getRemise()?->getEtablissement();

        $codes = $utilisateur instanceof Utilisateur && $etablissement !== null
            ? $this->calculateur->codesEffectifs($utilisateur, $etablissement->getId())
            : [];

        // Échec fermé, et 404 : distinguer « hors périmètre » de « inexistant » renseignerait déjà
        // l'appelant sur les remises d'un autre établissement.
        if (!$this->calculateur->autorise($codes, 'sepa', 'declarer_rejet')) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }
    }

    private function resoudreLigne(mixed $valeur): LigneRemiseSepa
    {
        if (!\is_string($valeur) || trim($valeur) === '') {
            throw new UnprocessableEntityHttpException('« ligne » est requise et doit référencer une ligne de remise SEPA.');
        }
        $id = str_contains($valeur, '/') ? substr($valeur, (int) strrpos($valeur, '/') + 1) : $valeur;
        if (!Uuid::isValid($id)) {
            throw new UnprocessableEntityHttpException('« ligne » doit être un identifiant de ligne de remise SEPA valide.');
        }
        // ⚠ UNE LIGNE INEXISTANTE ET UNE LIGNE D'UN AUTRE TENANT RENDENT LA MÊME RÉPONSE (404, même message) : sinon l'écart
        //   entre 422 et 404 révélerait quels identifiants existent chez les autres.
        $ligne = $this->em->getRepository(LigneRemiseSepa::class)->find($id);
        if (!$ligne instanceof LigneRemiseSepa) {
            throw new NotFoundHttpException(self::NOT_FOUND);
        }

        return $ligne;
    }
}
