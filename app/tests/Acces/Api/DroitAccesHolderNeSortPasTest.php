<?php

declare(strict_types=1);

namespace App\Tests\Acces\Api;

use App\Acces\DataFixtures\AccesFixtures;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Equipement;
use App\Acces\Enum\TypeDroitAcces;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Tests\Acces\AccesApiTestCase;
use App\Tests\Acces\SnapshotDeltaTrait;
use Symfony\Component\Uid\Uuid;

/**
 * G-9 (CQ-0) : le porteur d'un droit ne sort NULLE PART, et ne fait pas avancer la projection.
 *
 * ⚠ TROIS SORTIES, TROIS ASSERTIONS. Le porteur est une association Doctrine : le jour où quelqu'un lui
 * ajoute un `#[Groups]` « pour la fiche », elle sort au terminal et au partenaire sans qu'aucun autre
 * test ne rougisse. On cherche donc la CLÉ `holder` et l'IDENTIFIANT du client (sous ses deux formes)
 * dans le texte brut de chaque réponse, pas dans un champ attendu.
 *
 * ⚠ ET UN VERT PEUT L'ÊTRE POUR UNE MAUVAISE RAISON : chaque réponse est d'abord prouvée non vide
 * (le droit y figure), et `creditRestant` — lui — fait bien avancer la version (témoin positif).
 */
final class DroitAccesHolderNeSortPasTest extends AccesApiTestCase
{
    use SnapshotDeltaTrait;

    public function testLePorteurNeSortNiEnDroitReadNiAuTerminalNiChezLePartenaire(): void
    {
        [$droitId, [$identifiant]] = $this->createPairedRight(TypeDroitAcces::Abonnement);
        $clientId = $this->setHolder($droitId);
        $needles = [$clientId, bin2hex(Uuid::fromString($clientId)->toBinary())];

        // droit:read — la ressource et sa collection.
        [$http, $entete] = $this->adminSurA();
        $one = $http->request('GET', '/api/droit_acces/' . $droitId, $entete);
        self::assertSame(200, $one->getStatusCode());
        self::assertSame($droitId, $one->toArray()['id'], 'témoin : la réponse est bien celle du droit');
        $this->assertNoHolder((string) $one->getContent(), $needles, 'droit:read (item)');

        $list = $http->request('GET', '/api/droit_acces', $entete);
        self::assertContains($droitId, array_column($list->toArray()['member'] ?? $list->toArray()['hydra:member'] ?? [], 'id'), 'témoin : la collection porte le droit');
        $this->assertNoHolder((string) $list->getContent(), $needles, 'droit:read (collection)');

        // Snapshot terminal, complet.
        $snapshot = static::createClient()->request('GET', '/api/terminal/snapshot', $this->snapshotHeaders() + ['query' => ['taille' => 2000]]);
        self::assertSame(200, $snapshot->getStatusCode());
        self::assertContains($identifiant, array_column($snapshot->toArray()['entrees'], 'identifiant'), 'témoin : le support figure au snapshot');
        $this->assertNoHolder((string) $snapshot->getContent(), $needles, 'snapshot terminal');

        // Un passage de la carte, pour que « passages » prouve quelque chose (relecture, étape 2).
        $equipement = static::getContainer()->get('doctrine')->getManager()->getRepository(Equipement::class)->findOneBy(['libelle' => AccesFixtures::EQUIPEMENT_LIBELLE]);
        self::assertInstanceOf(Equipement::class, $equipement);
        $passage = $http->request('POST', '/api/acces/passages', $entete + ['json' => [
            'equipement' => '/api/equipements/' . $equipement->getId(),
            'identifiantSupport' => $identifiant,
        ]]);
        self::assertSame(200, $passage->getStatusCode(), 'témoin : le passage est enregistré');
        $this->assertNoHolder((string) $passage->getContent(), $needles, 'passage');

        // API partenaire : droits d'accès et passages.
        $secret = $this->partnerSecret();
        foreach (['access-rights', 'access-events'] as $resource) {
            $response = static::createClient()->request('GET', '/v1/' . $resource, ['headers' => ['Authorization' => 'Bearer ' . $secret]]);
            self::assertSame(200, $response->getStatusCode(), $resource);
            self::assertNotSame([], $response->toArray()['data'], 'témoin : le partenaire voit ' . $resource);
            $this->assertNoHolder((string) $response->getContent(), $needles, '/v1/' . $resource);
        }
    }

    public function testPoserLePorteurNeFaitBougerNiLaVersionNiUpdatedAt(): void
    {
        [$droitId, [$identifiant]] = $this->createPairedRight(TypeDroitAcces::Abonnement);
        $hex = bin2hex(Uuid::fromString($droitId)->toBinary());
        $cursor = $this->snapshotCursor();
        $this->freezeDates($hex, $identifiant);
        $before = $this->projection($hex, $identifiant);

        $this->setHolder($droitId);

        self::assertSame($before, $this->projection($hex, $identifiant), 'Poser un porteur ne fait avancer ni version_maj ni updated_at (droit, support).');
        self::assertSame('2020-01-01 00:00:00', $before['droitUpdatedAt'], 'garde : la date de départ est bien figée');
        self::assertNull($this->deltaEntry($cursor, $identifiant), 'Le support ne revient pas au delta : la borne n\'a rien à resynchroniser.');

        // Retirer le porteur ne bouge pas davantage.
        $em = $this->snapshotEm();
        $this->findRight($droitId)->setHolder(null);
        $em->flush();
        self::assertSame($before, $this->projection($hex, $identifiant), 'Retirer un porteur ne fait rien avancer non plus.');
    }

    /** Témoin positif : la même mesure voit une vraie modification projetée. */
    public function testTemoinCreditRestantFaitAvancerLaVersion(): void
    {
        [$droitId, [$identifiant]] = $this->createPairedRight(TypeDroitAcces::CarteQuota, 1, 5);
        $hex = bin2hex(Uuid::fromString($droitId)->toBinary());
        $cursor = $this->snapshotCursor();
        $this->freezeDates($hex, $identifiant);
        $before = $this->projection($hex, $identifiant);

        $em = $this->snapshotEm();
        $this->findRight($droitId)->setCreditRestant(4);
        $em->flush();

        $after = $this->projection($hex, $identifiant);
        self::assertGreaterThan($before['version'], $after['version'], 'témoin : creditRestant fait avancer la version.');
        self::assertGreaterThan('2020-01-01 00:00:00', $after['droitUpdatedAt'], 'témoin : updated_at du droit avance.');
        self::assertGreaterThan('2020-01-01 00:00:00', $after['supportUpdatedAt'], 'témoin : updated_at du support avance.');
        self::assertNotNull($this->deltaEntry($cursor, $identifiant), 'témoin : le support revient au delta.');
    }

    // ---------------------------------------------------------------- montage

    /** Pose un client du groupe A comme porteur, par l'ORM. @return string l'identifiant du client */
    private function setHolder(string $droitId): string
    {
        $em = $this->snapshotEm();
        static::getContainer()->get(CrmFixtures::class)->load($em);
        $client = $em->getRepository(CrmClient::class)->findOneBy(['email' => CrmFixtures::PAYEUR_EMAIL]);
        self::assertInstanceOf(CrmClient::class, $client);

        $this->findRight($droitId)->setHolder($client);
        $em->flush();
        self::assertSame((string) $client->getId(), (string) $this->findRight($droitId)->getHolder()?->getId(), 'garde : le porteur est bien posé');

        return (string) $client->getId();
    }

    private function freezeDates(string $hexDroit, string $identifiant): void
    {
        $db = $this->snapshotEm()->getConnection();
        $db->executeStatement("UPDATE acces_droit_acces SET updated_at = '2020-01-01 00:00:00' WHERE id = UNHEX(:h)", ['h' => $hexDroit]);
        $db->executeStatement("UPDATE acces_support SET updated_at = '2020-01-01 00:00:00' WHERE identifiant = :i", ['i' => $identifiant]);
    }

    /** @return array{version: int, droitUpdatedAt: string, supportUpdatedAt: string} lu EN BASE, jamais sur l'objet */
    private function projection(string $hexDroit, string $identifiant): array
    {
        $db = $this->snapshotEm()->getConnection();

        return [
            'version' => (int) $db->fetchOne('SELECT version_maj FROM acces_support WHERE identifiant = :i', ['i' => $identifiant]),
            'droitUpdatedAt' => (string) $db->fetchOne('SELECT updated_at FROM acces_droit_acces WHERE id = UNHEX(:h)', ['h' => $hexDroit]),
            'supportUpdatedAt' => (string) $db->fetchOne('SELECT updated_at FROM acces_support WHERE identifiant = :i', ['i' => $identifiant]),
        ];
    }

    /** @param list<string> $needles */
    private function assertNoHolder(string $raw, array $needles, string $where): void
    {
        self::assertStringNotContainsString('holder', $raw, $where . ' : la clé « holder » ne doit pas sortir.');
        foreach ($needles as $needle) {
            self::assertStringNotContainsString($needle, $raw, $where . ' : l\'identifiant du client ne doit pas sortir.');
        }
    }

    /** Une clé d'application partenaire avec `access:read` sur A, émise PAR L'API comme dans `AccessReadApiTest`. */
    private function partnerSecret(): string
    {
        $idA = $this->idEtablissement(\App\DataFixtures\SocleFixtures::ETAB_A_NOM);
        $_ENV['EDITOR_TENANT_ID'] = $idA;
        $_SERVER['EDITOR_TENANT_ID'] = $idA;

        [$http, $entete] = $this->adminSurA();
        $application = $http->request('POST', '/api/editor/partner-applications', $entete + [
            'json' => ['name' => 'Partenaire G9', 'contactEmail' => 'integration@example.test'],
        ])->toArray();
        $issued = $http->request('POST', '/api/editor/partner-applications/' . $application['id'] . '/credentials', $entete + ['json' => new \stdClass()])->toArray();
        $http->request('POST', '/api/partner-accesses/' . $application['id'] . '/grant', $entete + ['json' => ['scopes' => ['access:read']]]);
        self::assertResponseIsSuccessful();

        return (string) $issued['issuedSecret'];
    }
}
