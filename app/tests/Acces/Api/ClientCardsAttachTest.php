<?php

declare(strict_types=1);

namespace App\Tests\Acces\Api;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\ModeAppairage;
use App\Acces\Enum\StatutProjectionDroit;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\TypeSupport;
use App\Audit\Entity\EntreeAudit;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\Securite\Entity\Permission;
use App\Securite\Entity\Role;
use App\Securite\Service\ContexteEtablissement;
use App\Tests\Acces\AccesApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * G-6 (CQ-0) : rattacher et détacher une carte depuis la fiche.
 *
 * ⚠ Le témoin positif (testRattacherUneCarteRepriseLaFaitApparaitreEtLaTrace) donne son sens aux
 * refus : sans lui, les 404 passeraient aussi si la route ne rattachait jamais rien.
 */
final class ClientCardsAttachTest extends AccesApiTestCase
{
    private const MESSAGE_404 = 'Carte introuvable.';

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(CrmFixtures::class)->load($this->em());
    }

    public function testRattacherUneCarteRepriseLaFaitApparaitreEtLaTrace(): void
    {
        $client = $this->newClient();
        $rightId = $this->newCard('REPRISE-1', SocleFixtures::ETAB_A_NOM);

        $response = $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'REPRISE-1']);
        self::assertSame(200, $response->getStatusCode());

        $cards = $this->get(SocleFixtures::ADMIN_EMAIL, $client)->toArray();
        self::assertSame(['REPRISE-1'], array_column($cards, 'supportNumber'), 'la carte est sur la fiche');
        self::assertSame($rightId, $cards[0]['rightId']);

        $audit = $this->audits('acces.carte.rattachee');
        self::assertCount(1, $audit);
        self::assertSame($rightId, $audit[0]->getCibleId());
        self::assertSame(['holder' => null], $audit[0]->getValeurAvant());
        self::assertSame(['holder' => (string) $client->getId()], $audit[0]->getValeurApres());
        self::assertSame($this->idEtablissement(SocleFixtures::ETAB_A_NOM), (string) $audit[0]->getEtablissement());
    }

    public function testTousLesRefusDePerimetreRendentLeMemeCorps404(): void
    {
        $client = $this->newClient();
        $this->newCard('REVOQUEE', SocleFixtures::ETAB_A_NOM, pairingActive: false);
        $this->newCard('HORS-GROUPE', CrmFixtures::ETAB_C_NOM);
        $this->newCard('CARTE-A', SocleFixtures::ETAB_A_NOM);

        $bodies = [];
        $bodies['inconnu'] = $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'N-EXISTE-PAS']);
        $bodies['sans appairage actif'] = $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'REVOQUEE']);
        $bodies['hors groupe'] = $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'HORS-GROUPE']);
        // L'agent CRM porte crm.modifier mais aucun droit acces.* sur A.
        $bodies['sans acces.*'] = $this->post(CrmFixtures::AGENT_EMAIL, $client, '/cartes', ['identifiant' => 'CARTE-A'], CrmFixtures::AGENT_MDP);
        // acces.lire sans acces.appairer : toujours refusé.
        $this->grantAgent(['lire']);
        $bodies['lire sans appairer'] = $this->post(CrmFixtures::AGENT_EMAIL, $client, '/cartes', ['identifiant' => 'CARTE-A'], CrmFixtures::AGENT_MDP);

        $reference = null;
        foreach ($bodies as $cas => $response) {
            self::assertSame(404, $response->getStatusCode(), $cas);
            $body = json_decode($response->getContent(false), true);
            unset($body['trace']);
            self::assertStringContainsString(self::MESSAGE_404, json_encode($body, JSON_UNESCAPED_UNICODE), $cas);
            $reference ??= $body;
            self::assertSame($reference, $body, $cas . ' : corps identique aux autres refus');
        }
        self::assertSame([], $this->get(SocleFixtures::ADMIN_EMAIL, $client)->toArray(), 'rien n\'a été rattaché');

        // Témoin : avec acces.appairer en plus, la même requête de l'agent passe.
        $this->grantAgent(['lire', 'appairer']);
        $ok = $this->post(CrmFixtures::AGENT_EMAIL, $client, '/cartes', ['identifiant' => 'CARTE-A'], CrmFixtures::AGENT_MDP);
        self::assertSame(200, $ok->getStatusCode());
    }

    public function testCarteDejaPorteeParUnAutreRend409PuisDetacherEtRattacher(): void
    {
        $first = $this->newClient();
        $second = $this->newClient();
        $rightId = $this->newCard('PORTEE', SocleFixtures::ETAB_A_NOM);

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $first, '/cartes', ['identifiant' => 'PORTEE'])->getStatusCode());

        $conflict = $this->post(SocleFixtures::ADMIN_EMAIL, $second, '/cartes', ['identifiant' => 'PORTEE']);
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame('Cette carte a déjà un porteur, détachez-la d\'abord.', json_decode($conflict->getContent(false), true)['detail']);
        self::assertSame($this->holderOf($rightId), (string) $first->getId(), 'le premier porteur est intact');

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $first, '/cartes/detacher', ['droit' => $rightId])->getStatusCode());
        self::assertNull($this->holderOf($rightId));
        self::assertSame([], $this->get(SocleFixtures::ADMIN_EMAIL, $first)->toArray());
        $detached = $this->audits('acces.carte.detachee');
        self::assertCount(1, $detached);
        self::assertSame(['holder' => (string) $first->getId()], $detached[0]->getValeurAvant());
        self::assertSame(['holder' => null], $detached[0]->getValeurApres());

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $second, '/cartes', ['identifiant' => 'PORTEE'])->getStatusCode());
        self::assertSame((string) $second->getId(), $this->holderOf($rightId));
    }

    public function testRattacherDeuxFoisAuMemeClientEst200SansSecondAudit(): void
    {
        $client = $this->newClient();
        $this->newCard('IDEMPOTENT', SocleFixtures::ETAB_A_NOM);

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'IDEMPOTENT'])->getStatusCode());
        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'IDEMPOTENT'])->getStatusCode());

        self::assertCount(1, $this->audits('acces.carte.rattachee'), 'témoin : le premier geste est tracé, le second non');
    }

    /**
     * SÉRIALISÉ : ce test ne simule pas une vraie course (deux requêtes l'une après l'autre). Le seul arbitre est l'UPDATE conditionnel `holder_id IS NULL` : deux clients qui se disputent la
     * carte, l'un gagne (200), l'autre reçoit 409 et la base garde le premier porteur.
     */
    public function testDeuxRattachementsSerialisesUnSeulGagne(): void
    {
        $a = $this->newClient();
        $b = $this->newClient();
        $rightId = $this->newCard('COURSE', SocleFixtures::ETAB_A_NOM);

        $statuses = [
            $this->post(SocleFixtures::ADMIN_EMAIL, $a, '/cartes', ['identifiant' => 'COURSE'])->getStatusCode(),
            $this->post(SocleFixtures::ADMIN_EMAIL, $b, '/cartes', ['identifiant' => 'COURSE'])->getStatusCode(),
        ];

        self::assertSame([200, 409], $statuses);
        self::assertSame((string) $a->getId(), $this->holderOf($rightId));
        self::assertCount(1, $this->audits('acces.carte.rattachee'));
    }

    public function testDetacherHorsPerimetreOuDUnAutreClientRend404(): void
    {
        $owner = $this->newClient();
        $other = $this->newClient();
        $rightId = $this->newCard('A-DETACHER', SocleFixtures::ETAB_A_NOM);
        $this->post(SocleFixtures::ADMIN_EMAIL, $owner, '/cartes', ['identifiant' => 'A-DETACHER']);

        // D'un autre client : jamais chargé par son seul id.
        $wrongClient = $this->post(SocleFixtures::ADMIN_EMAIL, $other, '/cartes/detacher', ['droit' => $rightId]);
        self::assertSame(404, $wrongClient->getStatusCode());
        // Hors périmètre acces.appairer : l'agent CRM n'a aucun acces.*.
        $outside = $this->post(CrmFixtures::AGENT_EMAIL, $owner, '/cartes/detacher', ['droit' => $rightId], CrmFixtures::AGENT_MDP);
        self::assertSame(404, $outside->getStatusCode());
        // Identifiant qui n'est pas un uuid, ou inconnu.
        self::assertSame(404, $this->post(SocleFixtures::ADMIN_EMAIL, $owner, '/cartes/detacher', ['droit' => 'pas-un-uuid'])->getStatusCode());
        self::assertSame(404, $this->post(SocleFixtures::ADMIN_EMAIL, $owner, '/cartes/detacher', ['droit' => '11111111-1111-4111-8111-111111111111'])->getStatusCode());

        self::assertSame((string) $owner->getId(), $this->holderOf($rightId), 'aucun refus n\'a détaché la carte');
        self::assertSame([], $this->audits('acces.carte.detachee'));

        // Témoin : le bon client, avec le droit, détache.
        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $owner, '/cartes/detacher', ['droit' => $rightId])->getStatusCode());
    }

    public function testUneFicheAnonymiseeOuFusionneeRefuseLeRattachementEn422(): void
    {
        $this->newCard('REFUSEE', SocleFixtures::ETAB_A_NOM);
        foreach ([\App\Crm\Enum\StatutClient::Anonymise, \App\Crm\Enum\StatutClient::Fusionne] as $status) {
            $client = $this->newClient();
            $client->setStatut($status);
            $this->em()->flush();

            $response = $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'REFUSEE']);

            self::assertSame(422, $response->getStatusCode(), $status->value);
            self::assertStringContainsString('anonymisée ou fusionnée', json_decode($response->getContent(false), true)['detail']);
        }
        // Témoin : une fiche active reçoit la même carte.
        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $this->newClient(), '/cartes', ['identifiant' => 'REFUSEE'])->getStatusCode());
    }

    public function testSansCrmModifierOnRecoitUn403(): void
    {
        $client = $this->newClient();
        $this->newCard('INTERDIT', SocleFixtures::ETAB_A_NOM);

        $response = $this->post(SocleFixtures::LECTEUR_EMAIL, $client, '/cartes', ['identifiant' => 'INTERDIT']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(403, $this->post(SocleFixtures::LECTEUR_EMAIL, $client, '/cartes/detacher', ['droit' => '11111111-1111-4111-8111-111111111111'])->getStatusCode());
    }

    public function testUnChampManquantRend422(): void
    {
        $client = $this->newClient();

        self::assertSame(422, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', [])->getStatusCode());
        self::assertSame(422, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes/detacher', [])->getStatusCode());
    }

    public function testRattacherEtDetacherNeFontBougerNiUpdatedAtNiLaVersionDuSnapshot(): void
    {
        $client = $this->newClient();
        $rightId = $this->newCard('SILENCE', SocleFixtures::ETAB_A_NOM, type: TypeDroitAcces::CarteQuota);
        $hex = bin2hex(\Symfony\Component\Uid\Uuid::fromString($rightId)->toBinary());
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE acces_droit_acces SET updated_at = '2020-01-01 00:00:00' WHERE id = UNHEX(:h)", ['h' => $hex]);
        $db->executeStatement("UPDATE acces_support SET updated_at = '2020-01-01 00:00:00' WHERE identifiant = 'SILENCE'");
        $read = static fn (): array => [
            (string) $db->fetchOne('SELECT updated_at FROM acces_droit_acces WHERE id = UNHEX(:h)', ['h' => $hex]),
            (string) $db->fetchOne("SELECT updated_at FROM acces_support WHERE identifiant = 'SILENCE'"),
            (int) $db->fetchOne("SELECT version_maj FROM acces_support WHERE identifiant = 'SILENCE'"),
        ];
        $before = $read();
        self::assertSame('2020-01-01 00:00:00', $before[0], 'garde : la date de départ est figée');

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes', ['identifiant' => 'SILENCE'])->getStatusCode());
        self::assertSame($before, $read(), 'rattacher ne fait rien avancer');
        self::assertSame($client->getId()->toRfc4122(), $this->holderOf($rightId), 'garde : le rattachement a bien eu lieu');

        self::assertSame(200, $this->post(SocleFixtures::ADMIN_EMAIL, $client, '/cartes/detacher', ['droit' => $rightId])->getStatusCode());
        self::assertSame($before, $read(), 'détacher non plus');
    }

    // ---------------------------------------------------------------- montage

    /** @param list<string> $actions actions acces.* données au rôle « Agent CRM » */
    private function grantAgent(array $actions): void
    {
        $em = $this->em();
        $role = $em->getRepository(Role::class)->findOneBy(['nom' => 'Agent CRM']);
        self::assertInstanceOf(Role::class, $role);
        foreach ($actions as $action) {
            $permission = $em->getRepository(Permission::class)->findOneBy(['module' => 'acces', 'action' => $action]);
            self::assertInstanceOf(Permission::class, $permission);
            $role->addPermission($permission);
        }
        $em->flush();
    }

    /** @return list<EntreeAudit> */
    private function audits(string $action): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => $action]);
    }

    private function holderOf(string $rightId): ?string
    {
        $hex = $this->em()->getConnection()->fetchOne(
            'SELECT LOWER(HEX(holder_id)) FROM acces_droit_acces WHERE id = UNHEX(:h)',
            ['h' => bin2hex(\Symfony\Component\Uid\Uuid::fromString($rightId)->toBinary())],
        );
        if (!\is_string($hex)) {
            return null;
        }

        return \Symfony\Component\Uid\Uuid::fromBinary(hex2bin($hex))->toRfc4122();
    }

    /** @param array<string, mixed> $json */
    private function post(string $email, CrmClient $client, string $suffix, array $json, string $password = 'aaa'): ResponseInterface
    {
        $http = static::createClient();
        $token = $this->jeton($http, $email, $password);

        return $http->request('POST', '/api/clients/' . $client->getId() . $suffix, [
            'auth_bearer' => $token,
            'headers' => [ContexteEtablissement::HEADER => $this->idEtablissement(SocleFixtures::ETAB_A_NOM)],
            'json' => $json,
        ]);
    }

    private function get(string $email, CrmClient $client): ResponseInterface
    {
        $http = static::createClient();
        $token = $this->jeton($http, $email, 'aaa');

        return $http->request('GET', '/api/clients/' . $client->getId() . '/cartes', [
            'auth_bearer' => $token,
            'headers' => [ContexteEtablissement::HEADER => $this->idEtablissement(SocleFixtures::ETAB_A_NOM)],
        ]);
    }

    private function newClient(): CrmClient
    {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        self::assertInstanceOf(Etablissement::class, $site);
        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($site->getRegion()?->getGroupe())
            ->setEtablissementCreation($site)->setNom('Porteur ' . bin2hex(random_bytes(3)));
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /** Une carte reprise : droit SANS porteur, support appairé. @return string l'identifiant du droit */
    private function newCard(
        string $number,
        string $establishmentName,
        bool $pairingActive = true,
        TypeDroitAcces $type = TypeDroitAcces::Abonnement,
    ): string {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);

        $right = (new DroitAcces())->setSourceType($type)->setEtablissement($site)->setCreditRestant(5)
            ->setFenetreFin(new \DateTimeImmutable('+30 days'))
            ->setProduitRef($this->entite(Produit::class, ['libelleRecherche' => OffreFixtures::PRODUIT_ENTREE])->getId());
        $right->setStatutProjection(StatutProjectionDroit::Valide);
        $support = (new Support())->setIdentifiant($number)->setType(TypeSupport::Rfid)->setEtablissement($site);
        $pairing = (new Appairage())->setSupport($support)->setDroit($right)->setMode(ModeAppairage::Caisse)
            ->setEtablissement($site)->setActif($pairingActive);
        $this->em()->persist($right);
        $this->em()->persist($support);
        $this->em()->persist($pairing);
        $this->em()->flush();

        return (string) $right->getId();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
