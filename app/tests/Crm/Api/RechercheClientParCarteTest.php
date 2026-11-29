<?php

declare(strict_types=1);

namespace App\Tests\Crm\Api;

use App\Acces\Entity\Appairage;
use App\Acces\Entity\DroitAcces;
use App\Acces\Entity\Support;
use App\Acces\Enum\ModeAppairage;
use App\Acces\Enum\TypeDroitAcces;
use App\Acces\Enum\TypeSupport;
use App\Caisse\Entity\PointDeVente;
use App\Crm\DataFixtures\CrmFixtures;
use App\Crm\Entity\Client as CrmClient;
use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Tests\Crm\CrmApiTestCase;
use App\Vente\Entity\BilletSupport;
use App\Vente\Entity\LigneVente;
use App\Vente\Entity\Vente;
use App\Vente\Enum\TypeSupport as TypeSupportVendu;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * G-7 (CQ-0) : la recherche par n° de carte regarde d'abord le porteur du droit, puis la vente d'origine.
 *
 * ⚠ Le témoin positif (carte reprise rattachée, trouvée) donne son sens aux « liste vide » : sans lui,
 * elles passeraient aussi si la recherche ne trouvait jamais rien par ce chemin.
 */
final class RechercheClientParCarteTest extends CrmApiTestCase
{
    public function testUneCarteRepriseRattacheeEstTrouveeParSonNumero(): void
    {
        $payeur = $this->entite(CrmClient::class, ['email' => CrmFixtures::PAYEUR_EMAIL]);
        $this->newCard('REPRISE-OK', $payeur);

        self::assertSame([$payeur->getId()->toRfc4122()], $this->searchByCard('REPRISE-OK'));
    }

    /**
     * Un agent sans `acces.lire` sur l'établissement de la carte ne retrouve pas son porteur : ni par
     * `?carte=`, ni par `rattacher-support` (même 404 qu'un n° inconnu, pas d'oracle 422).
     */
    public function testSansAccesLireSurLEtablissementDeLaCarteLePorteurNEstPasRetrouve(): void
    {
        $payeur = $this->entite(CrmClient::class, ['email' => CrmFixtures::PAYEUR_EMAIL]);
        $conjoint = $this->entite(CrmClient::class, ['prenom' => CrmFixtures::CONJOINT_PRENOM]);
        $this->newCard('CARTE-PROTEGEE', $payeur);

        $probe = function () use ($conjoint): array {
            [$http, $entete] = $this->agentSurA();
            $found = $http->request('GET', '/api/crm/clients/recherche', $entete + ['query' => ['carte' => 'CARTE-PROTEGEE']])->toArray()['items'];
            $http->request('POST', '/api/clients/' . $conjoint->getId() . '/rattacher-support', $entete + ['json' => ['identifiant' => 'CARTE-PROTEGEE']]);

            return [array_map(static fn (array $i): string => (string) $i['id'], $found), $http->getResponse()->getStatusCode()];
        };

        // Sans acces.lire : liste vide, et 404 (jamais 422 « autre client »).
        self::assertSame([[], 404], $probe());

        // Témoin : avec acces.lire sur l'établissement, le même scénario retrouve le client (et 422 : autre client).
        $em = $this->em();
        $permission = (new \App\Securite\Entity\Permission())->setModule('acces')->setAction('lire');
        $em->persist($permission);
        $role = $em->getRepository(\App\Securite\Entity\Role::class)->findOneBy(['nom' => 'Agent CRM']);
        self::assertInstanceOf(\App\Securite\Entity\Role::class, $role);
        $role->addPermission($permission);
        $em->flush();

        self::assertSame([[$payeur->getId()->toRfc4122()], 422], $probe());
    }

    public function testUneCarteRepriseNonRattacheeNeRendRien(): void
    {
        $this->newCard('REPRISE-ORPHELINE', null);

        self::assertSame([], $this->searchByCard('REPRISE-ORPHELINE'));
    }

    public function testUneCarteVendueEstTrouveeParLeRepli(): void
    {
        $payeur = $this->entite(CrmClient::class, ['email' => CrmFixtures::PAYEUR_EMAIL]);
        $this->soldCard('VENDUE-1', $payeur);

        self::assertSame([$payeur->getId()->toRfc4122()], $this->searchByCard('VENDUE-1'));
    }

    public function testUnAppairageRevoqueNeDesignePlusLePorteur(): void
    {
        $payeur = $this->entite(CrmClient::class, ['email' => CrmFixtures::PAYEUR_EMAIL]);
        $this->newCard('REVOQUEE', $payeur, active: false);

        self::assertSame([], $this->searchByCard('REVOQUEE'));
    }

    public function testRattacherSupportRend200Pour422Puis404(): void
    {
        [$http, $entete] = $this->adminSurA();
        $payeur = $this->entite(CrmClient::class, ['email' => CrmFixtures::PAYEUR_EMAIL]);
        $conjoint = $this->entite(CrmClient::class, ['prenom' => CrmFixtures::CONJOINT_PRENOM]);
        $this->newCard('PORTEE-PAYEUR', $payeur);

        // Le bon client : 200.
        $http->request('POST', '/api/clients/' . $payeur->getId() . '/rattacher-support', $entete + ['json' => ['identifiant' => 'PORTEE-PAYEUR']]);
        self::assertResponseStatusCodeSame(200);
        // Un autre client du MÊME groupe : 422.
        $http->request('POST', '/api/clients/' . $conjoint->getId() . '/rattacher-support', $entete + ['json' => ['identifiant' => 'PORTEE-PAYEUR']]);
        self::assertResponseStatusCodeSame(422);

        // D-10 : le porteur est d'un AUTRE groupe → même 404 qu'un support inconnu, corps compris.
        $siteC = $this->entite(Etablissement::class, ['nom' => CrmFixtures::ETAB_C_NOM]);
        $foreign = (new CrmClient())->setType(\App\Crm\Enum\TypeClient::Physique)->setGroupe($siteC->getRegion()?->getGroupe())
            ->setEtablissementCreation($siteC)->setNom('Etranger');
        $this->em()->persist($foreign);
        $this->em()->flush();
        $this->newCard('PORTEE-ETRANGER', $foreign, CrmFixtures::ETAB_C_NOM);
        $http->request('POST', '/api/clients/' . $payeur->getId() . '/rattacher-support', $entete + ['json' => ['identifiant' => 'PORTEE-ETRANGER']]);
        self::assertResponseStatusCodeSame(404);
        $foreignBody = $this->withoutTrace($http->getResponse()->getContent(false));
        $http->request('POST', '/api/clients/' . $payeur->getId() . '/rattacher-support', $entete + ['json' => ['identifiant' => 'N-EXISTE-PAS']]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($this->withoutTrace($http->getResponse()->getContent(false)), $foreignBody);
    }

    // ---------------------------------------------------------------- montage

    /** @return list<string> les identifiants de clients rendus par `?carte=` */
    private function searchByCard(string $number): array
    {
        [$http, $entete] = $this->adminSurA();
        $items = $http->request('GET', '/api/crm/clients/recherche', $entete + ['query' => ['carte' => $number]])->toArray()['items'];

        return array_map(static fn (array $i): string => (string) $i['id'], $items);
    }

    private function withoutTrace(string $content): string
    {
        $body = json_decode($content, true);
        unset($body['trace']);

        return (string) json_encode($body);
    }

    private function newCard(string $number, ?CrmClient $holder, string $establishmentName = SocleFixtures::ETAB_A_NOM, bool $active = true): void
    {
        $em = $this->em();
        $site = $em->getRepository(Etablissement::class)->findOneBy(['nom' => $establishmentName]);
        self::assertInstanceOf(Etablissement::class, $site);

        $right = (new DroitAcces())->setSourceType(TypeDroitAcces::Abonnement)->setEtablissement($site);
        if ($holder !== null) {
            $right->setHolder($em->find(CrmClient::class, $holder->getId()));
        }
        $support = (new Support())->setIdentifiant($number)->setType(TypeSupport::Rfid)->setEtablissement($site);
        $pairing = (new Appairage())->setSupport($support)->setDroit($right)->setMode(ModeAppairage::Caisse)
            ->setEtablissement($site)->setActif($active);
        $em->persist($right);
        $em->persist($support);
        $em->persist($pairing);
        $em->flush();
    }

    private function soldCard(string $number, CrmClient $client): void
    {
        $em = $this->em();
        $site = $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $pos = $em->getRepository(PointDeVente::class)->findOneBy([]);
        self::assertInstanceOf(Etablissement::class, $site);
        self::assertNotNull($pos, 'témoin : les fixtures posent un point de vente');

        $sale = (new Vente())->setPointDeVente($pos)->setEtablissement($site)->setClient($client->getId());
        $line = (new LigneVente())->setProduit(Uuid::v4())->setTypeTarif(Uuid::v4())
            ->setLibelleProduit(['fr' => 'Carte'])->setLibelleTypeTarif('Plein tarif')->setPrixUnitaire('12.50')->setVente($sale);
        $ticket = (new BilletSupport())->setType(TypeSupportVendu::Billet)->setLigne($line)->setVente($sale)
            ->setIdentifiantSupport($number);
        $em->persist($sale);
        $em->persist($line);
        $em->persist($ticket);
        $em->flush();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
