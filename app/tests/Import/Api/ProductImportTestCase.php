<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Entity\ImportBatch;
use App\Offre\Entity\Categorie;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\AxeCategorie;
use App\Organisation\Entity\Etablissement;
use App\Securite\Entity\Permission;
use App\Securite\Entity\Role;
use App\Tests\Import\ImportApiTestCase;

/** Base commune des tests de la reprise des produits : types, catégories, CSV, application d'un lot. */
abstract class ProductImportTestCase extends ImportApiTestCase
{
    protected const HEADER = 'externalRef;libelle;type;code;categorieComptable;canaux;description;entreesPayees;entreesCreditees;validiteJours;periodicite';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'entree_unitaire' => [TypeProduit::FACETTE_BILLET],
            'abonnement' => [TypeProduit::FACETTE_FORMULE],
            'carte' => [TypeProduit::FACETTE_CARNET],
            'prestation' => [],
        ] as $code => $facets) {
            $this->em()->persist((new TypeProduit())->setCode($code)->setLibelle($code)->setFacettes($facets));
        }
        $this->em()->flush();

        // G-8 : un lot de produits exige `offre.creer` en plus de `import.*` ; l'administrateur du socle l'a ici.
        $this->grantOfferCreate($this->entite(Role::class, ['nom' => 'Administrateur groupe']));
    }

    /** `offre.creer` (créée au besoin) ajoutée au rôle ; le rôle est persisté et vidé du cache. */
    protected function grantOfferCreate(Role $role): void
    {
        $permission = $this->em()->getRepository(Permission::class)->findOneBy(['module' => 'offre', 'action' => 'creer'])
            ?? (new Permission())->setModule('offre')->setAction('creer');
        $this->em()->persist($permission);
        $role->addPermission($permission);
        $this->em()->flush();
    }

    protected function category(string $label, ?string $establishmentName): Categorie
    {
        $category = (new Categorie())->setAxe(AxeCategorie::Comptable)->setLibelle($label);
        if ($establishmentName !== null) {
            $category->rattacherA($this->entite(Etablissement::class, ['nom' => $establishmentName]));
        }
        $this->em()->persist($category);
        $this->em()->flush();

        return $category;
    }

    /** @param list<string> $lines lignes de données (sans l'en-tête) */
    protected function csv(array $lines, string $header = self::HEADER): string
    {
        return $header . "\n" . implode("\n", $lines) . "\n";
    }

    /** @return list<string> */
    protected function fourValidLines(): array
    {
        return [
            'P-1;Entrée adulte;entree_unitaire;;;guichet|en_ligne;;;;;',
            'P-2;Abonnement mensuel;abonnement;;;en_ligne;;;;;mensuel',
            'P-3;Carte 10 entrées;carte;;;guichet;;10;11;365;',
            'P-4;Location casier;prestation;;;borne;;;;;',
        ];
    }

    /**
     * @param array<string, mixed> $header
     *
     * @return array<string, mixed>
     */
    protected function deposit($client, array $header, string $csv, string $fileName = 'produits.csv'): array
    {
        return $this->deposerImport($client, $header, $csv, 'products', $fileName);
    }

    /**
     * @param array<string, mixed> $header
     *
     * @return array<string, mixed>
     */
    protected function depositAndApply($client, array $header, string $csv, string $fileName = 'produits.csv'): array
    {
        $batch = $this->deposit($client, $header, $csv, $fileName);
        self::assertSame('validated', $batch['status'], json_encode($batch['errors'] ?? null, JSON_UNESCAPED_UNICODE) ?: '');
        $client->request('POST', '/api/imports/' . $batch['id'] . '/appliquer', $header);
        self::assertResponseIsSuccessful();

        return $batch;
    }

    protected function product(string $label): Produit
    {
        foreach ($this->em()->getRepository(Produit::class)->findAll() as $product) {
            if (($product->getLibelle()['fr'] ?? null) === $label) {
                $this->em()->refresh($product);

                return $product;
            }
        }
        self::fail('Produit introuvable : ' . $label);
    }

    protected function countProducts(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM off_produit');
    }

    protected function countTable(string $table): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    protected function batchEntity(string $id): ImportBatch
    {
        $this->em()->clear();

        return $this->entite(ImportBatch::class, ['id' => $id]);
    }

    protected function otherEstablishmentName(): string
    {
        return SocleFixtures::ETAB_B_NOM;
    }
}
