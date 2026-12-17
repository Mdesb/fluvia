<?php

declare(strict_types=1);

namespace App\Sepa\Service;

use App\Securite\Entity\Utilisateur;
use App\Securite\Service\CalculateurDroits;
use App\Sepa\Entity\RemiseSepa;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Cloisonnement des gestes sur une remise (D3, D8) : la remise est résolue depuis un UUID de l'URL, donc hors
 * des extensions Doctrine de lecture. L'autorité se recalcule contre l'établissement de la REMISE visée
 * (patron `DeclarerRejetSepaProcessor::assertLigneDansLePerimetre`), jamais contre `X-Etablissement`.
 * Échec fermé et 404 : « hors périmètre » ne se distingue pas d'« inexistant ».
 */
final class BatchActionScope
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly CalculateurDroits $calculateur,
    ) {
    }

    public function resolve(mixed $id, string $action): RemiseSepa
    {
        // API Platform rend l'identifiant d'URL en `Uuid`, un appel direct le passe en chaîne.
        $id = $id instanceof Uuid ? $id->toRfc4122() : $id;
        $remise = \is_string($id) && Uuid::isValid($id) ? $this->em->getRepository(RemiseSepa::class)->find($id) : null;
        $utilisateur = $this->security->getUser();
        $etablissement = $remise?->getEtablissement();

        $codes = $remise instanceof RemiseSepa && $utilisateur instanceof Utilisateur && $etablissement !== null
            ? $this->calculateur->codesEffectifs($utilisateur, $etablissement->getId())
            : [];

        if (!$remise instanceof RemiseSepa || !$this->calculateur->autorise($codes, 'sepa', $action)) {
            throw new NotFoundHttpException('Remise SEPA introuvable.');
        }

        return $remise;
    }
}
