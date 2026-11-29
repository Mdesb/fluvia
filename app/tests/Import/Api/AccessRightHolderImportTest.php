<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\Acces\DataFixtures\AccesFixtures;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\EspaceAcces;
use App\Acces\Entity\ProductAccessZone;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\StatutClient;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Import\Entity\ImportedEntityRef;
use App\Import\Enum\ImportType;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Tests\Import\ImportApiTestCase;
use App\Vente\DataFixtures\VenteFixtures;

/**
 * #364 (CQ-0, G-2) — la reprise d'une carte peut la rattacher à la fiche client de son porteur, par la
 * colonne facultative `clientExternalRef`.
 *
 * Deux groupes portent ici la MÊME référence « CLI-1 » : le test qui compte est celui où l'import du
 * groupe A rattache le client de A, jamais celui de B, et où une référence connue de B seul se lit
 * comme une référence inconnue — même message, aucune fuite d'existence.
 */
final class AccessRightHolderImportTest extends ImportApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $container = static::getContainer();
        $em = $this->em();
        foreach ([OffreFixtures::class, VenteFixtures::class, AccesFixtures::class, CrmFixtures::class] as $classe) {
            $container->get($classe)->load($em);
        }
        self::ensureKernelShutdown();
    }

    public function testThreeRowsGiveThreeCardsOnlyOneAttachedAndOneWarning(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $holderA = $this->client(SocleFixtures::ETAB_A_NOM, 'CLI-1');
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $csv = "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\n"
            . "OLD-1;HOLD-1;$code;$fin;CLI-1\n"      // 2 : client trouvé
            . "OLD-2;HOLD-2;$code;$fin;\n"           // 3 : cellule vide
            . "OLD-3;HOLD-3;$code;$fin;CLI-ABSENT\n"; // 4 : client introuvable
        $lot = $this->deposit($http, $entete, $csv);

        self::assertSame('validated', $lot['status'], json_encode($lot['errors'] ?? null));
        self::assertNull($lot['errors'] ?? null);
        self::assertSame([4 => 'ligne 4 : client CLI-ABSENT introuvable ou ambigu dans le groupe, carte reprise au porteur'], $this->intKeys($lot['warnings']), 'seule la ligne 4 est signalée, et l\'avertissement ne change pas le statut');

        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        self::assertSame((string) $holderA->getId(), (string) $this->right('OLD-1')->getHolder()?->getId());
        self::assertNull($this->right('OLD-2')->getHolder(), 'cellule vide : la carte reste au porteur');
        self::assertNull($this->right('OLD-3')->getHolder(), 'référence introuvable : la carte est reprise quand même, sans porteur');
        self::assertSame(3, $this->em()->getRepository(DroitAcces::class)->count(['importBatchRef' => $this->batchId($lot)]), 'les trois cartes existent');
    }

    /**
     * Le parcours réel de la reprise : un lot `customers`, puis un lot de cartes qui le désigne. Un
     * client repris n'a pas `Client.externalRef` (sa clé vit dans `ImportedEntityRef`) : sans la
     * seconde lecture, la carte tombait en « introuvable ».
     */
    public function testACardLinksToACustomerTakenOverByACustomersBatch(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $clients = $http->request('POST', '/api/imports', $entete + ['json' => [
            'type' => 'customers', 'fileName' => 'clients.csv', 'mimeType' => 'text/csv',
            'content' => base64_encode("externalRef;type;nom\nREP-77;physique;Dupont\n"),
        ]])->toArray(false);
        self::assertSame('validated', $clients['status'], json_encode($clients['errors'] ?? null));
        $http->request('POST', '/api/imports/' . $clients['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $ref = $this->entite(ImportedEntityRef::class, ['externalRef' => 'REP-77']);
        $taken = $this->em()->find(CrmClient::class, $ref->getTargetId());
        self::assertInstanceOf(CrmClient::class, $taken);
        self::assertNull($taken->getExternalRef(), 'témoin : le client repris n\'a pas de Client.externalRef');

        $lot = $this->deposit($http, $entete, "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\nOLD-77;HOLD-77;$code;$fin;REP-77\n");
        self::assertSame('validated', $lot['status'], json_encode($lot['errors'] ?? null));
        self::assertNull($lot['warnings'] ?? null, 'le client repris est trouvé : aucun avertissement');
        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        self::assertSame((string) $taken->getId(), (string) $this->right('OLD-77')->getHolder()?->getId());
    }

    /**
     * La clé d'un client repris vit dans `ImportedEntityRef`, PAR ÉTABLISSEMENT : un client repris par
     * le site B est trouvé depuis un lot de A (même groupe) ; une clé que deux sites du groupe donnent
     * à deux clients différents est ambiguë — ni l'un ni l'autre, et l'avertissement.
     */
    public function testATakenOverKeyIsFoundAcrossTheGroupAndAnAmbiguousOneLinksNobody(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');
        $siteA = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);
        $siteB = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]);
        $batch = \Symfony\Component\Uid\Uuid::v7();

        $fromB = $this->client(SocleFixtures::ETAB_B_NOM, 'tmp-b')->setExternalRef(null);
        $dupA = $this->client(SocleFixtures::ETAB_A_NOM, 'tmp-da')->setExternalRef(null);
        $dupB = $this->client(SocleFixtures::ETAB_B_NOM, 'tmp-db')->setExternalRef(null);
        foreach ([[$siteB, 'FROM-B', $fromB], [$siteA, 'DUP-1', $dupA], [$siteB, 'DUP-1', $dupB]] as [$site, $key, $target]) {
            $this->em()->persist(new ImportedEntityRef($site, ImportType::Customers, $key, $target->getId(), $batch));
        }
        $this->em()->flush();

        $lot = $this->deposit($http, $entete, "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\n"
            . "OLD-B;HOLD-B;$code;$fin;from-b\n"   // 2 : repris par B, casse différente
            . "OLD-D;HOLD-D;$code;$fin;DUP-1\n");  // 3 : ambiguë
        self::assertSame('validated', $lot['status'], json_encode($lot['errors'] ?? null));
        self::assertSame([3 => 'ligne 3 : client DUP-1 introuvable ou ambigu dans le groupe, carte reprise au porteur'], $this->intKeys($lot['warnings']));
        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        self::assertSame((string) $fromB->getId(), (string) $this->right('OLD-B')->getHolder()?->getId(), 'témoin : un client repris par un autre site du groupe est trouvé');
        self::assertNull($this->right('OLD-D')->getHolder(), 'une clé ambiguë ne rattache personne');
    }

    public function testTheSameReferenceInAnotherGroupNeverLinksAndSaysNothingMore(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $holderA = $this->client(SocleFixtures::ETAB_A_NOM, 'CLI-1');
        $holderB = $this->client(CrmFixtures::ETAB_C_NOM, 'CLI-1');
        $this->client(CrmFixtures::ETAB_C_NOM, 'ONLY-B');
        self::assertNotSame((string) $holderA->getId(), (string) $holderB->getId());
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $csv = "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\n"
            . "OLD-1;HOLD-1;$code;$fin;CLI-1\n"
            . "OLD-2;HOLD-2;$code;$fin;ONLY-B\n"
            . "OLD-3;HOLD-3;$code;$fin;NOWHERE\n";
        $lot = $this->deposit($http, $entete, $csv);
        self::assertSame('validated', $lot['status'], json_encode($lot['errors'] ?? null));

        // Même message pour une référence connue d'un autre groupe et pour une référence connue de personne.
        $warnings = $this->intKeys($lot['warnings']);
        self::assertNotEmpty($warnings, 'sinon l\'absence de la ligne 2 ne prouverait rien');
        self::assertSame('ligne 3 : client ONLY-B introuvable ou ambigu dans le groupe, carte reprise au porteur', $warnings[3]);
        self::assertSame('ligne 4 : client NOWHERE introuvable ou ambigu dans le groupe, carte reprise au porteur', $warnings[4]);
        self::assertArrayNotHasKey(2, $warnings, 'TÉMOIN : la référence du groupe du lot est bien résolue');

        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame((string) $holderA->getId(), (string) $this->right('OLD-1')->getHolder()?->getId(), 'la carte suit le client du groupe A, pas celui de B');
        self::assertNull($this->right('OLD-2')->getHolder(), 'un client d\'un autre groupe ne porte jamais la carte');
    }

    public function testAnAnonymisedClientIsTreatedAsUnknown(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $this->client(SocleFixtures::ETAB_A_NOM, 'CLI-OK');
        $this->client(SocleFixtures::ETAB_A_NOM, 'CLI-ANON', StatutClient::Anonymise);
        $this->client(SocleFixtures::ETAB_A_NOM, 'CLI-MERGED', StatutClient::Fusionne);
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $csv = "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\n"
            . "OLD-1;HOLD-1;$code;$fin;CLI-OK\n"
            . "OLD-2;HOLD-2;$code;$fin;CLI-ANON\n"
            . "OLD-3;HOLD-3;$code;$fin;CLI-MERGED\n";
        $lot = $this->deposit($http, $entete, $csv);
        self::assertSame('validated', $lot['status']);
        self::assertSame([3, 4], array_keys($this->intKeys($lot['warnings'])), 'anonymisé et fusionné sont introuvables ; le client actif ne l\'est pas');

        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        $this->em()->clear();
        self::assertNotNull($this->right('OLD-1')->getHolder());
        self::assertNull($this->right('OLD-2')->getHolder());
        self::assertNull($this->right('OLD-3')->getHolder());
    }

    public function testTheColumnIsOptional(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $lot = $this->deposit($http, $entete, "externalRef;supportIdentifiant;produit;dateFin\nOLD-1;HOLD-1;$code;$fin\n");
        self::assertSame('validated', $lot['status'], json_encode($lot['errors'] ?? null));
        self::assertEmpty($lot['warnings'] ?? null, 'sans la colonne, aucun avertissement');

        $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertNull($this->right('OLD-1')->getHolder());
    }

    public function testTheWarningStaysReadableOnTheAppliedBatchAndIsRecomputedAtApply(): void
    {
        [$http, $entete] = $this->adminSurA();
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $code = $this->productCode(OffreFixtures::PRODUIT_GOLD);
        $fin = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $lot = $this->deposit($http, $entete, "externalRef;supportIdentifiant;produit;dateFin;clientExternalRef\nOLD-1;HOLD-1;$code;$fin;LATE\nOLD-2;HOLD-2;$code;$fin;GONE\n");
        self::assertSame('validated', $lot['status']);
        self::assertCount(2, $lot['warnings']);

        // Entre validation et application : « LATE » apparaît dans le groupe.
        $late = $this->client(SocleFixtures::ETAB_A_NOM, 'LATE');

        $appliqué = $http->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $entete)->toArray();
        self::assertSame('applied', $appliqué['status']);
        self::assertSame([3 => 'ligne 3 : client GONE introuvable ou ambigu dans le groupe, carte reprise au porteur'], $this->intKeys($appliqué['warnings']), 'recalculé à l\'application : « LATE » est maintenant rattaché');

        $relu = $http->request('GET', '/api/imports/' . $lot['id'], $entete)->toArray();
        self::assertSame($appliqué['warnings'], $relu['warnings'], 'l\'avertissement se relit sur le lot appliqué');
        $this->em()->clear();
        self::assertSame((string) $late->getId(), (string) $this->right('OLD-1')->getHolder()?->getId());
    }

    /** @return array<int,string> */
    private function intKeys(mixed $warnings): array
    {
        self::assertIsArray($warnings);
        $out = [];
        foreach ($warnings as $line => $message) {
            $out[(int) $line] = $message;
        }
        ksort($out);

        return $out;
    }

    /** @param array<string, mixed> $lot */
    private function batchId(array $lot): \Symfony\Component\Uid\Uuid
    {
        return \Symfony\Component\Uid\Uuid::fromString($lot['id']);
    }

    /** @param array<string, mixed> $entete @return array<string, mixed> */
    private function deposit(\ApiPlatform\Symfony\Bundle\Test\Client $http, array $entete, string $csv): array
    {
        return $http->request('POST', '/api/imports', $entete + ['json' => [
            'type' => 'subscribers', 'fileName' => 'reprise.csv', 'mimeType' => 'text/csv', 'content' => base64_encode($csv),
        ]])->toArray(false);
    }

    private function right(string $externalRef): DroitAcces
    {
        return $this->entite(DroitAcces::class, ['externalRef' => $externalRef]);
    }

    private function client(string $establishmentName, string $externalRef, StatutClient $status = StatutClient::Actif): CrmClient
    {
        $site = $this->entite(Etablissement::class, ['nom' => $establishmentName]);
        $group = $site->getRegion()?->getGroupe();
        self::assertInstanceOf(Groupe::class, $group);
        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($group)->setEtablissementCreation($site)
            ->setNom('Porteur ' . $externalRef)->setExternalRef($externalRef)->setStatut($status);
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    private function declareZone(string $productLabel): void
    {
        $produit = $this->entite(Produit::class, ['libelleRecherche' => $productLabel]);
        $espace = $this->entite(EspaceAcces::class, ['libelle' => AccesFixtures::ESPACE_LIBELLE]);
        $etab = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);
        $this->em()->persist((new ProductAccessZone($produit->getId(), $espace))->setEstablishment($etab));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function productCode(string $productLabel): string
    {
        return $this->entite(Produit::class, ['libelleRecherche' => $productLabel])->getCode();
    }
}
