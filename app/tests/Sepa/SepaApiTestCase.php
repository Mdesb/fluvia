<?php

declare(strict_types=1);

namespace App\Tests\Sepa;

use App\Tests\SchemaDuHarnais;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Compta\DataFixtures\ComptaFixtures;
use App\Crm\DataFixtures\CrmFixtures;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Organisation\Entity\Etablissement;
use App\Securite\Service\ContexteEtablissement;
use App\Sepa\DataFixtures\SepaFixtures;
use App\Sepa\Entity\MandatSepa;
use App\Tests\DdlHorsMapping;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Base des tests d'API du module SEPA partagé : schéma recréé et fixtures socle + offre + compta
 * (`ProfilExploitant` régie sur l'établissement A) + CRM + SEPA rechargées avant chaque test.
 */
abstract class SepaApiTestCase extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    protected function setUp(): void
    {
        parent::setUp();

        $container = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine')->getManager();

        // Le schéma est construit UNE FOIS par processus, puis vidé entre les tests. Le faire
        // détruire et reconstruire par chaque `setUp()` coûtait ~10 s par test — six heures sur
        // la suite complète, et donc une suite que personne ne lançait.
        SchemaDuHarnais::reinitialiser($em);

        DdlHorsMapping::appliquer($em);

        foreach ([SocleFixtures::class, OffreFixtures::class, ComptaFixtures::class, CrmFixtures::class, SepaFixtures::class] as $classe) {
            $fixture = $container->get($classe);
            $fixture->load($em);
        }

        self::ensureKernelShutdown();
    }

    /**
     * Fait « partir » une ligne de la remise de démonstration (étape 10 : un rejet ne s'applique qu'à une ligne transmise ou
     * confirmée) : la ligne prend le statut voulu, sa remise `transmise` (ou `confirmee`).
     */
    protected function partirALaBanque(\App\Sepa\Entity\LigneRemiseSepa $ligne, \App\Sepa\Enum\SepaLineStatus $statut = \App\Sepa\Enum\SepaLineStatus::Transmise): \App\Sepa\Entity\LigneRemiseSepa
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $ligne->setStatut($statut);
        $ligne->getRemise()?->setStatut(\App\Sepa\Enum\SepaLineStatus::Confirmee === $statut ? \App\Sepa\Enum\StatutRemiseSepa::Confirmee : \App\Sepa\Enum\StatutRemiseSepa::Transmise);
        $em->flush();

        return $ligne;
    }

    protected function jeton(Client $client, string $email, string $motDePasse): string
    {
        return $client->request('POST', '/auth', [
            'json' => ['email' => $email, 'motDePasse' => $motDePasse],
        ])->toArray()['token'];
    }

    /** @return array{0: Client, 1: array<string, mixed>} client, entête auth+étab */
    protected function adminSur(string $idEtablissement): array
    {
        $client = static::createClient();
        $token = $this->jeton($client, SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP);
        $entete = ['auth_bearer' => $token, 'headers' => [ContexteEtablissement::HEADER => $idEtablissement]];

        return [$client, $entete];
    }

    /** @return array{0: Client, 1: array<string, mixed>, 2: string} client, entête auth+étab, id établissement A (régie) */
    protected function adminSurA(): array
    {
        $idA = $this->idEtablissement(SocleFixtures::ETAB_A_NOM);
        [$client, $entete] = $this->adminSur($idA);

        return [$client, $entete, $idA];
    }

    /** @return array{0: Client, 1: array<string, mixed>, 2: string} client, entête auth+étab, id établissement B (privé) */
    protected function adminSurB(): array
    {
        $idB = $this->idEtablissement(SocleFixtures::ETAB_B_NOM);
        [$client, $entete] = $this->adminSur($idB);

        return [$client, $entete, $idB];
    }

    protected function idEtablissement(string $nom): string
    {
        return (string) $this->entite(Etablissement::class, ['nom' => $nom])->getId();
    }

    protected function idMandatDemo(string $rum): string
    {
        return (string) $this->entite(MandatSepa::class, ['rum' => $rum])->getId();
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $classe
     * @param array<string, mixed> $criteres
     *
     * @return T
     */
    protected function entite(string $classe, array $criteres): object
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $entite = $em->getRepository($classe)->findOneBy($criteres);
        self::assertNotNull($entite, sprintf('%s introuvable (%s).', $classe, json_encode($criteres)));

        return $entite;
    }
}
