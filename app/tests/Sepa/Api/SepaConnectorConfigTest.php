<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Sepa\Entity\SepaConnectorConfig;
use App\Sepa\Enum\SepaConnectorKind;
use App\Sepa\Service\ConnectorResolver;
use App\Tests\Sepa\SepaApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Raccordement bancaire par établissement (plan sepa-raccordement-bancaire, étape 2) : défaut
 * « fichiers », deux réglages qui ne se lisent pas l'un l'autre (resolver ET API), lecture et
 * écriture par ID d'un autre établissement = 404.
 */
final class SepaConnectorConfigTest extends SepaApiTestCase
{
    public function testSansLigneLeConnecteurEstFichiers(): void
    {
        self::bootKernel();
        $etabA = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);

        $resolver = new ConnectorResolver($this->em());
        self::assertSame(SepaConnectorKind::Files, $resolver->kindFor($etabA));
        self::assertTrue($resolver->kindFor($etabA)->isManualDeposit());
        self::assertNull($resolver->configFor($etabA));
    }

    public function testLeResolverLitLeReglageDeSonEtablissementSeulement(): void
    {
        [$idA, $idB] = $this->deuxReglages();
        self::bootKernel();
        $em = $this->em();
        $resolver = new ConnectorResolver($this->em());

        $configA = $resolver->configFor($em->find(Etablissement::class, $idA));
        $configB = $resolver->configFor($em->find(Etablissement::class, $idB));
        self::assertSame(5, $configA?->getCollectionDay());
        self::assertSame(20, $configB?->getCollectionDay());
        self::assertSame(3, $configB?->getPreparationLeadDays());
    }

    public function testLaCollectionNeRendQueLeReglageDeLEtablissementActif(): void
    {
        [$idA, $idB] = $this->deuxReglages();
        [$client, $entete] = $this->adminSurA();

        $reponse = $client->request('GET', '/api/sepa_connector_configs', $entete)->toArray();
        $jours = array_map(static fn (array $r): mixed => $r['collectionDay'], $reponse['member'] ?? $reponse['hydra:member'] ?? []);
        self::assertSame([5], $jours, 'seul le réglage de A est visible, avec A actif (témoin positif : il y est)');
        self::assertNotNull($idB);
        self::assertNotNull($idA);
    }

    public function testLireLeReglageDUnAutreEtablissementParIdVaut404(): void
    {
        [$idA, $idB] = $this->deuxReglages();
        [$client, $entete] = $this->adminSurA();

        $client->request('GET', '/api/sepa_connector_configs/' . $this->idConfig($idA), $entete);
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/sepa_connector_configs/' . $this->idConfig($idB), $entete);
        self::assertResponseStatusCodeSame(404);
    }

    public function testEcrireLeReglageDUnAutreEtablissementParIdVaut404EtNeChangeRien(): void
    {
        [$idA, $idB] = $this->deuxReglages();
        [$client, $entete] = $this->adminSurA();

        $client->request('PATCH', '/api/sepa_connector_configs/' . $this->idConfig($idB), $this->patch($entete) + [
            'json' => ['collectionDay' => 28],
        ]);
        self::assertResponseStatusCodeSame(404);
        $this->em()->clear();
        self::assertSame(20, $this->em()->find(SepaConnectorConfig::class, $this->idConfig($idB))?->getCollectionDay());

        // Témoin positif : le même geste sur son propre établissement passe.
        $client->request('PATCH', '/api/sepa_connector_configs/' . $this->idConfig($idA), $this->patch($entete) + [
            'json' => ['collectionDay' => 12],
        ]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(12, $this->em()->find(SepaConnectorConfig::class, $this->idConfig($idA))?->getCollectionDay());
    }

    public function testLEtablissementEtLeConnecteurNeSontPasEcrivablesEtRienNeSecretFuite(): void
    {
        [$idA, $idB] = $this->deuxReglages();
        [$client, $entete] = $this->adminSurA();

        $reponse = $client->request('PATCH', '/api/sepa_connector_configs/' . $this->idConfig($idA), $this->patch($entete) + [
            'json' => ['etablissement' => '/api/etablissements/' . $idB, 'connector' => 'files', 'collectionDay' => 9],
        ])->toArray();
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $config = $this->em()->find(SepaConnectorConfig::class, $this->idConfig($idA));
        self::assertSame(9, $config?->getCollectionDay());
        self::assertSame($idA, (string) $config?->getEtablissement()->getId(), 'l\'établissement ne se déplace pas par l\'API');
        self::assertEqualsCanonicalizing(
            ['@context', '@id', '@type', 'id', 'etablissement', 'connector', 'collectionDay', 'preparationLeadDays', 'presentationDeadlineDays', 'updatedAt'],
            array_keys($reponse),
            'la réponse ne porte que les champs prévus (aucun secret)',
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: int}> */
    public static function corpsInvalides(): iterable
    {
        yield 'jour 0' => [['collectionDay' => 0], 422];
        yield 'jour 29' => [['collectionDay' => 29], 422];
        yield 'préparation 0' => [['preparationLeadDays' => 0], 422];
        yield 'dépôt > préparation' => [['preparationLeadDays' => 3, 'presentationDeadlineDays' => 5], 422];
        yield 'préparation null' => [['preparationLeadDays' => null], 400];
        yield 'dépôt null' => [['presentationDeadlineDays' => null], 400];
    }

    /**
     * `null` sur un champ non nullable est refusé par le désérialiseur (400, type) avant la validation (422).
     *
     * @param array<string, mixed> $corps
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('corpsInvalides')]
    public function testUnCalendrierInvalideEstRefuseEtNeChangeRien(array $corps, int $statut): void
    {
        [$idA] = $this->deuxReglages();
        [$client, $entete] = $this->adminSurA();

        $client->request('PATCH', '/api/sepa_connector_configs/' . $this->idConfig($idA), $this->patch($entete) + ['json' => $corps]);
        self::assertResponseStatusCodeSame($statut);
        $this->em()->clear();
        $config = $this->em()->find(SepaConnectorConfig::class, $this->idConfig($idA));
        self::assertSame(5, $config?->getCollectionDay());
        self::assertSame(7, $config?->getPreparationLeadDays());
        self::assertSame(2, $config?->getPresentationDeadlineDays());
    }

    /** @return array{0: string, 1: string} ids des établissements A et B, chacun avec son réglage */
    private function deuxReglages(): array
    {
        self::bootKernel();
        $em = $this->em();
        $etabA = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);
        $etabB = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]);
        $em->persist((new SepaConnectorConfig($etabA))->setCollectionDay(5));
        $em->persist((new SepaConnectorConfig($etabB))->setCollectionDay(20)->setPreparationLeadDays(3));
        $em->flush();
        $ids = [(string) $etabA->getId(), (string) $etabB->getId()];
        self::ensureKernelShutdown();

        return $ids;
    }

    /**
     * @param array<string, mixed> $entete
     *
     * @return array<string, mixed>
     */
    private function patch(array $entete): array
    {
        $entete['headers']['Content-Type'] = 'application/merge-patch+json';

        return $entete;
    }

    private function idConfig(string $idEtablissement): string
    {
        self::bootKernel();
        $config = $this->em()->getRepository(SepaConnectorConfig::class)->findOneBy(['etablissement' => $idEtablissement]);
        self::assertNotNull($config);

        return (string) $config->getId();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
