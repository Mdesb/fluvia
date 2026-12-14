<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use App\DataFixtures\SocleFixtures;
use App\Import\Entity\ImportBatch;
use App\Organisation\Entity\Etablissement;
use App\Securite\Entity\Affectation;
use App\Securite\Entity\Permission;
use App\Securite\Entity\Role;
use App\Securite\Entity\Utilisateur;
use App\Securite\Service\ContexteEtablissement;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** G-8 : un lot de produits exige `offre.creer` en plus de `import.*`, pour les quatre opérations. */
final class ProductImportPermissionsTest extends ProductImportTestCase
{
    private const ALL_IMPORT = ['import.read', 'import.create', 'import.apply', 'import.revert'];

    public function testWithoutOfferCreateEveryOperationIsForbiddenWithTheSameBodyAsAMissingImportRight(): void
    {
        // Lot produits créé par l'administrateur, pour avoir quelque chose à lire, appliquer, annuler.
        [$admin, $adminHeader] = $this->adminSurA();
        $validated = $this->deposit($admin, $adminHeader, $this->csv($this->fourValidLines()), 'valide.csv');
        $applied = $this->depositAndApply($admin, $adminHeader, $this->csv([$this->fourValidLines()[0]]), 'applique.csv');
        self::assertSame('validated', $validated['status']);

        [$client, $header] = $this->userWith([[SocleFixtures::ETAB_A_NOM, self::ALL_IMPORT]]);
        $before = $this->countTable('import_batch');

        // Référence : le refus d'un droit d'import manquant.
        [$noImport, $noImportHeader] = $this->userWith([[SocleFixtures::ETAB_A_NOM, ['import.read', 'offre.creer']]]);
        $reference = $noImport->request('POST', '/api/imports', $noImportHeader + ['json' => $this->payload('products')]);
        self::assertSame(403, $reference->getStatusCode());

        $validation = $client->request('POST', '/api/imports', $header + ['json' => $this->payload('products')]);
        self::assertSame(403, $validation->getStatusCode());
        self::assertSame($this->body($reference), $this->body($validation), 'même corps qu\'un droit d\'import manquant');
        self::assertSame($before, $this->countTable('import_batch'), 'aucun lot créé');

        $apply = $client->request('POST', '/api/imports/' . $validated['id'] . '/appliquer', $header);
        self::assertSame(403, $apply->getStatusCode());
        self::assertSame($this->body($reference), $this->body($apply));
        self::assertSame('validated', $this->batchEntity($validated['id'])->getStatus()->value, 'rien n\'est appliqué');
        self::assertSame(1, $this->countProducts(), 'seul le produit du lot appliqué par l\'administrateur existe');

        $revert = $client->request('POST', '/api/imports/' . $applied['id'] . '/annuler', $header);
        self::assertSame(403, $revert->getStatusCode());
        self::assertSame($this->body($reference), $this->body($revert));
        self::assertSame('applied', $this->batchEntity($applied['id'])->getStatus()->value);
        self::assertSame(1, $this->countProducts());
    }

    public function testWithoutImportRightOfferCreateIsNotEnough(): void
    {
        [$client, $header] = $this->userWith([[SocleFixtures::ETAB_A_NOM, ['offre.creer']]]);
        self::assertSame(403, $client->request('POST', '/api/imports', $header + ['json' => $this->payload('products')])->getStatusCode());
    }

    public function testOfferCreateGrantedOnAnotherEstablishmentOnlyIsForbidden(): void
    {
        [$client, $header] = $this->userWith([
            [SocleFixtures::ETAB_A_NOM, self::ALL_IMPORT],
            [SocleFixtures::ETAB_B_NOM, ['offre.creer']],
        ]);

        self::assertSame(403, $client->request('POST', '/api/imports', $header + ['json' => $this->payload('products')])->getStatusCode());
    }

    public function testBothRightsOnTheEstablishmentAreEnough(): void
    {
        // TÉMOIN positif des refus ci-dessus : le même appelant avec les deux droits passe.
        [$client, $header] = $this->userWith([[SocleFixtures::ETAB_A_NOM, [...self::ALL_IMPORT, 'offre.creer']]]);

        $batch = $this->deposit($client, $header, $this->csv($this->fourValidLines()));
        self::assertSame('validated', $batch['status']);
        self::assertSame(200, $client->request('GET', '/api/imports/' . $batch['id'], $header)->getStatusCode());
        $client->request('POST', '/api/imports/' . $batch['id'] . '/appliquer', $header);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/imports/' . $batch['id'] . '/annuler', $header);
        self::assertResponseIsSuccessful();
    }

    public function testCustomersDoNotAskForOfferCreate(): void
    {
        [$client, $header] = $this->userWith([[SocleFixtures::ETAB_A_NOM, self::ALL_IMPORT]]);

        $customers = $this->deposerImport($client, $header, $this->csvClientsValides(1));
        self::assertSame('validated', $customers['status']);
        $client->request('POST', '/api/imports/' . $customers['id'] . '/appliquer', $header);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/imports/' . $customers['id'] . '/annuler', $header);
        self::assertResponseIsSuccessful();
    }

    public function testProductBatchIsReadableOnlyWithOfferCreate(): void
    {
        [$admin, $adminHeader] = $this->adminSurA();
        $products = $this->deposit($admin, $adminHeader, $this->csv($this->fourValidLines()));
        $customers = $this->deposerImport($admin, $adminHeader, $this->csvClientsValides(1));

        [$without, $withoutHeader] = $this->userWith([[SocleFixtures::ETAB_A_NOM, self::ALL_IMPORT]]);
        [$with, $withHeader] = $this->userWith([[SocleFixtures::ETAB_A_NOM, [...self::ALL_IMPORT, 'offre.creer']]]);

        // Sans le droit : le lot produits est invisible (item et collection), le lot clients reste visible.
        self::assertSame(404, $without->request('GET', '/api/imports/' . $products['id'], $withoutHeader)->getStatusCode());
        self::assertSame(200, $without->request('GET', '/api/imports/' . $customers['id'], $withoutHeader)->getStatusCode(), 'TÉMOIN : un lot d\'un autre type reste lisible');
        $ids = $this->collectionIds($without, $withoutHeader);
        self::assertContains($customers['id'], $ids, 'TÉMOIN : la collection n\'est pas vide');
        self::assertNotContains($products['id'], $ids);

        // Avec le droit : visible.
        self::assertSame(200, $with->request('GET', '/api/imports/' . $products['id'], $withHeader)->getStatusCode());
        $ids = $this->collectionIds($with, $withHeader);
        self::assertContains($products['id'], $ids);
        self::assertContains($customers['id'], $ids);
    }

    public function testReadingAProductBatchOfAnotherEstablishmentNeedsOfferCreateThere(): void
    {
        // Le lot vit sur B, créé par l'administrateur.
        [$admin, $adminHeader] = $this->adminSurB();
        $products = $this->deposit($admin, $adminHeader, $this->csv($this->fourValidLines()));
        $customers = $this->deposerImport($admin, $adminHeader, $this->csvClientsValides(1));
        self::assertSame('validated', $products['status']);

        // import.read sur A et B, mais offre.creer sur A seulement ; l'en-tête vise B.
        [$client, $header] = $this->userWith([
            [SocleFixtures::ETAB_A_NOM, [...self::ALL_IMPORT, 'offre.creer']],
            [SocleFixtures::ETAB_B_NOM, ['import.read']],
        ], SocleFixtures::ETAB_B_NOM);

        self::assertSame(404, $client->request('GET', '/api/imports/' . $products['id'], $header)->getStatusCode());
        self::assertSame(200, $client->request('GET', '/api/imports/' . $customers['id'], $header)->getStatusCode(), 'TÉMOIN : le lot clients de B est lisible');
        $ids = $this->collectionIds($client, $header);
        self::assertContains($customers['id'], $ids, 'TÉMOIN : la collection de B n\'est pas vide');
        self::assertNotContains($products['id'], $ids);

        // Tous les droits sur A seulement, en-tête sur B : aucun droit d'import sur B, donc aucun lot.
        [$aOnly, $aOnlyHeader] = $this->userWith([[SocleFixtures::ETAB_A_NOM, [...self::ALL_IMPORT, 'offre.creer']]], SocleFixtures::ETAB_B_NOM);
        self::assertSame(404, $aOnly->request('GET', '/api/imports/' . $products['id'], $aOnlyHeader)->getStatusCode(), 'lot hors périmètre : introuvable');
        self::assertContains($aOnly->request('GET', '/api/imports', $aOnlyHeader)->getStatusCode(), [403, 404], 'aucune collection de B');

        // TÉMOIN positif : les droits sur B voient le lot de B.
        [$onB, $onBHeader] = $this->userWith([[SocleFixtures::ETAB_B_NOM, [...self::ALL_IMPORT, 'offre.creer']]]);
        self::assertSame(200, $onB->request('GET', '/api/imports/' . $products['id'], $onBHeader)->getStatusCode());
        self::assertContains($products['id'], $this->collectionIds($onB, $onBHeader));
    }

    public function testRightIsDecidedOnTheStoredTypeNotOnAnythingSent(): void
    {
        [$admin, $adminHeader] = $this->adminSurA();
        $products = $this->deposit($admin, $adminHeader, $this->csv($this->fourValidLines()));
        [$client, $header] = $this->userWith([[SocleFixtures::ETAB_A_NOM, self::ALL_IMPORT]]);

        // Un corps qui annonce un autre type ne change rien : le type du lot est celui qui est stocké.
        $response = $client->request('POST', '/api/imports/' . $products['id'] . '/appliquer', $header + ['json' => ['type' => 'customers']]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('validated', $this->batchEntity($products['id'])->getStatus()->value);
        self::assertInstanceOf(ImportBatch::class, $this->entite(ImportBatch::class, ['id' => $products['id']]));
    }

    /**
     * Corps de la réponse sans la trace (présente en environnement de test : elle porte la ligne de l'appelant).
     *
     * @return array<string, mixed>
     */
    private function body(\Symfony\Contracts\HttpClient\ResponseInterface $response): array
    {
        $body = $response->toArray(false);
        unset($body['trace']);

        return $body;
    }

    /** @return list<string> */
    private function collectionIds(Client $client, array $header): array
    {
        $response = $client->request('GET', '/api/imports', $header);
        self::assertSame(200, $response->getStatusCode());

        return array_map(static fn (array $item): string => (string) $item['id'], $response->toArray()['member']);
    }

    /** @return array<string, string> */
    private function payload(string $type): array
    {
        return ['type' => $type, 'fileName' => 'f.csv', 'mimeType' => 'text/csv', 'content' => base64_encode($this->csv($this->fourValidLines()))];
    }

    /**
     * Utilisateur affecté, par établissement, avec les droits `module.action` donnés ; l'en-tête vise le premier.
     *
     * @param list<array{0: string, 1: list<string>}> $grants
     *
     * @return array{0: Client, 1: array<string, mixed>}
     */
    private function userWith(array $grants, ?string $headerEstablishment = null): array
    {
        $em = $this->em();
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $suffix = bin2hex(random_bytes(4));

        $email = 'perm.' . $suffix . '@itcotation.com';
        $user = (new Utilisateur())->setEmail($email)->setNom('Perm ' . $suffix)->setActif(true);
        $user->setMotDePasse($hasher->hashPassword($user, 'Operateur#2026'));
        $em->persist($user);

        $first = null;
        foreach ($grants as $i => [$establishmentName, $codes]) {
            $establishment = $this->entite(Etablissement::class, ['nom' => $establishmentName]);
            $first ??= $establishment;
            $role = (new Role())->setNom('Perm ' . $suffix . ' ' . $i);
            foreach ($codes as $code) {
                [$module, $action] = explode('.', $code, 2);
                $permission = $em->getRepository(Permission::class)->findOneBy(['module' => $module, 'action' => $action])
                    ?? (new Permission())->setModule($module)->setAction($action);
                $em->persist($permission);
                $role->addPermission($permission);
            }
            $em->persist($role);
            $em->persist((new Affectation())->setUtilisateur($user)->setRole($role)->setEtablissement($establishment));
        }
        $em->flush();

        $client = static::createClient();
        $token = $this->jeton($client, $email, 'Operateur#2026');

        return [$client, ['auth_bearer' => $token, 'headers' => [ContexteEtablissement::HEADER => $headerEstablishment !== null ? $this->idEtablissement($headerEstablishment) : (string) $first->getId()]]];
    }
}
