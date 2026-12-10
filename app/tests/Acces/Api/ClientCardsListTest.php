<?php

declare(strict_types=1);

namespace App\Tests\Acces\Api;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\ModeAppairage;
use App\Acces\Enum\StatutSupport;
use App\Acces\Enum\StatutProjectionDroit;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\TypeSupport;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\Crm\Enum\TypeClient;
use App\DataFixtures\SocleFixtures;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Organisation\Entity\Etablissement;
use App\Securite\Service\ContexteEtablissement;
use App\Tests\Acces\AccesApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * G-5 (CQ-0) : les cartes d'un client, cloisonnées par établissement.
 *
 * Utilisateurs : l'administrateur est affecté à A et B (`*.lire` partout), le lecteur à A seulement.
 * ⚠ Le témoin positif (deux cartes pour l'admin) est ce qui donne son sens à « le lecteur n'en voit
 * qu'une » : sans lui, le filtrage passerait aussi si la liste était toujours vide.
 */
final class ClientCardsListTest extends AccesApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(CrmFixtures::class)->load($this->em());
    }

    public function testAccesLireSurAEtBMontreLesDeuxCartesAvecLeurEtablissement(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-A', 5);
        $this->newCard($client, SocleFixtures::ETAB_B_NOM, 'CARTE-B', 7);

        $cards = $this->listAs(SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP, $client)->toArray();

        self::assertCount(2, $cards);
        $byNumber = array_column($cards, null, 'supportNumber');
        self::assertSame(SocleFixtures::ETAB_A_NOM, $byNumber['CARTE-A']['establishment']['name']);
        self::assertSame(SocleFixtures::ETAB_B_NOM, $byNumber['CARTE-B']['establishment']['name']);
        self::assertSame($this->idEtablissement(SocleFixtures::ETAB_B_NOM), $byNumber['CARTE-B']['establishment']['id']);
        self::assertSame(7, $byNumber['CARTE-B']['creditRemaining']);
        self::assertNotEmpty($byNumber['CARTE-A']['productLabel'], 'Le libellé du produit est résolu.');
        self::assertSame('active', $byNumber['CARTE-A']['state']);
        // Aucune donnée du client dans la carte.
        self::assertArrayNotHasKey('client', $byNumber['CARTE-A']);
        self::assertArrayNotHasKey('holder', $byNumber['CARTE-A']);
    }

    public function testAccesLireSurASeulementCacheLaCarteDeBSansCompteur(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-A', 5);
        $this->newCard($client, SocleFixtures::ETAB_B_NOM, 'CARTE-B', 7);

        $response = $this->listAs(SocleFixtures::LECTEUR_EMAIL, SocleFixtures::LECTEUR_MDP, $client);
        $raw = $response->getContent();
        $cards = $response->toArray();

        self::assertCount(1, $cards);
        self::assertSame('CARTE-A', $cards[0]['supportNumber']);
        self::assertStringNotContainsString('CARTE-B', $raw);
        self::assertStringNotContainsString(SocleFixtures::ETAB_B_NOM, $raw);
        // La réponse est une liste nue : ni total, ni compteur.
        self::assertTrue(array_is_list($cards));
    }

    public function testSansCrmLireOnRecoitUn403(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-A', 5);

        $http = static::createClient();
        $token = $this->jeton($http, SocleFixtures::ASSISTANCE_EDITEUR_EMAIL, SocleFixtures::ASSISTANCE_EDITEUR_MDP);
        $http->request('GET', '/api/clients/' . $client->getId() . '/cartes', [
            'auth_bearer' => $token,
            'headers' => [ContexteEtablissement::HEADER => $this->idEtablissement(SocleFixtures::ETAB_A_NOM)],
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testUnClientDUnAutreGroupeRend404(): void
    {
        $stranger = $this->newClient(CrmFixtures::ETAB_C_NOM);
        $this->newCard($stranger, CrmFixtures::ETAB_C_NOM, 'CARTE-C', 5);

        $http = static::createClient();
        $token = $this->jeton($http, SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP);
        $http->request('GET', '/api/clients/' . $stranger->getId() . '/cartes', [
            'auth_bearer' => $token,
            'headers' => [ContexteEtablissement::HEADER => $this->idEtablissement(SocleFixtures::ETAB_A_NOM)],
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testLesTroisEtats(): void
    {
        $client = $this->newClient();
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-ACTIVE', 1, new \DateTimeImmutable('+30 days'));
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-EXPIREE', 1, new \DateTimeImmutable('-2 days'));
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'CARTE-BLOQUEE', 1, new \DateTimeImmutable('-2 days'), true);

        $cards = $this->listAs(SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP, $client)->toArray();
        $states = array_column($cards, 'state', 'supportNumber');

        self::assertSame('active', $states['CARTE-ACTIVE']);
        self::assertSame('expired', $states['CARTE-EXPIREE']);
        // Bloquée ET échue : le blocage l'emporte.
        self::assertSame('blocked', $states['CARTE-BLOQUEE']);
    }

    public function testUneCarteAEntreesVideEstEchueEtUnDroitDevalideEstBloque(): void
    {
        $client = $this->newClient();
        $future = new \DateTimeImmutable('+30 days');
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'QUOTA-VIDE', 0, $future, false, TypeDroitAcces::CarteQuota);
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'QUOTA-PLEIN', 3, $future, false, TypeDroitAcces::CarteQuota);
        $this->newCard($client, SocleFixtures::ETAB_A_NOM, 'DEVALIDE', 1, $future, false, TypeDroitAcces::Abonnement, StatutProjectionDroit::Devalide);

        $states = array_column($this->listAs(SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP, $client)->toArray(), 'state', 'supportNumber');

        self::assertSame('expired', $states['QUOTA-VIDE'], 'une carte à entrées sans crédit n\'ouvre plus rien');
        self::assertSame('active', $states['QUOTA-PLEIN'], 'témoin : la même carte avec crédit est active');
        self::assertSame('blocked', $states['DEVALIDE']);
    }

    public function testUneListeVideEstUn200(): void
    {
        $client = $this->newClient();

        $response = $this->listAs(SocleFixtures::ADMIN_EMAIL, SocleFixtures::ADMIN_MDP, $client);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $response->toArray());
    }

    private function listAs(string $email, string $password, CrmClient $client): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $http = static::createClient();
        $token = $this->jeton($http, $email, $password);
        $response = $http->request('GET', '/api/clients/' . $client->getId() . '/cartes', [
            'auth_bearer' => $token,
            'headers' => [ContexteEtablissement::HEADER => $this->idEtablissement(SocleFixtures::ETAB_A_NOM)],
        ]);
        self::assertResponseStatusCodeSame(200);

        return $response;
    }

    private function newClient(string $establishmentName = SocleFixtures::ETAB_A_NOM): CrmClient
    {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);
        $client = (new CrmClient())->setType(TypeClient::Physique)->setGroupe($site->getRegion()?->getGroupe())
            ->setEtablissementCreation($site)->setNom('Porteur ' . bin2hex(random_bytes(3)));
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    private function newCard(
        CrmClient $client,
        string $establishmentName,
        string $number,
        int $credit,
        ?\DateTimeImmutable $end = null,
        bool $blocked = false,
        TypeDroitAcces $type = TypeDroitAcces::Abonnement,
        ?StatutProjectionDroit $status = null,
    ): void {
        $site = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);
        $holder = $this->em()->find(CrmClient::class, $client->getId());

        $right = (new DroitAcces())->setSourceType($type)->setEtablissement($site)
            ->setCreditRestant($credit)->setFenetreFin($end)
            ->setProduitRef($this->entite(Produit::class, ['libelleRecherche' => OffreFixtures::PRODUIT_ENTREE])->getId());
        $right->setHolder($holder);
        if ($status !== null) {
            $right->setStatutProjection($status);
        }
        $support = (new Support())->setIdentifiant($number)->setType(TypeSupport::Rfid)->setEtablissement($site)
            ->setStatut($blocked ? StatutSupport::Bloque : StatutSupport::Actif);
        $pairing = (new Appairage())->setSupport($support)->setDroit($right)->setMode(ModeAppairage::Caisse)
            ->setEtablissement($site);
        $this->em()->persist($right);
        $this->em()->persist($support);
        $this->em()->persist($pairing);
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
