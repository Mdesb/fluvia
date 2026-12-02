<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Import\Enum\CategoryLookupStatus;
use App\Import\Service\ProductImportLookup;
use App\Offre\Entity\Categorie;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\AxeCategorie;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Organisation\Entity\Region;
use App\Tests\SchemaDuHarnais;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * `ProductImportLookup` (G-3, G-5, G-6) sur DEUX établissements de DEUX groupes : rien de ce qui
 * appartient à l'autre ne doit être retenu, et rien ne doit fuiter par la réponse.
 */
final class ProductImportLookupTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ProductImportLookup $lookup;
    private Etablissement $estabA;
    private Etablissement $estabB;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine')->getManager();
        $this->em = $em;
        SchemaDuHarnais::reinitialiser($em);
        $container->get(SocleFixtures::class)->load($em);

        $this->estabA = $this->establishment(SocleFixtures::ETAB_A_NOM);

        // Établissement du second groupe.
        $group = (new Groupe())->setNom('Autre groupe');
        $region = (new Region())->setNom('Autre région')->setGroupe($group);
        $this->estabB = (new Etablissement())->setNom('Établissement du second groupe')->setRegion($region)->setActif(true);
        $em->persist($group);
        $em->persist($region);
        $em->persist($this->estabB);
        $em->flush();
        self::assertNotSame(
            $this->estabA->getRegion()?->getGroupe()?->getId()?->toRfc4122(),
            $this->estabB->getRegion()?->getGroupe()?->getId()?->toRfc4122(),
        );

        // Pas via le conteneur : tant que rien ne l'injecte, le service est retiré à la compilation.
        $this->lookup = new ProductImportLookup($em);
    }

    private function establishment(string $name): Etablissement
    {
        $establishment = $this->em->getRepository(Etablissement::class)->findOneBy(['nom' => $name]);
        self::assertInstanceOf(Etablissement::class, $establishment);

        return $establishment;
    }

    private function category(string $label, ?Etablissement $local, AxeCategorie $axis = AxeCategorie::Comptable): Categorie
    {
        $category = (new Categorie())->setAxe($axis)->setLibelle($label);
        if ($local !== null) {
            $category->rattacherA($local);
        }
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    private function newProduct(string $code, Etablissement $establishment): Produit
    {
        $type = (new TypeProduit())->setCode('t_' . $code)->setLibelle('Type');
        $this->em->persist($type);
        $product = (new Produit())->setCode($code)->setLibelle(['fr' => 'Produit'])->setType($type);
        $product->addEtablissement($establishment);
        $this->em->persist($product);
        $this->em->flush();

        return $product;
    }

    public function testFindTypeAndListTypeCodes(): void
    {
        $type = (new TypeProduit())->setCode('prestation_test')->setLibelle('Prestation');
        $this->em->persist($type);
        $this->em->flush();

        self::assertSame('prestation_test', $this->lookup->findType('prestation_test')?->getCode());
        self::assertNull($this->lookup->findType('inconnu'));
        self::assertContains('prestation_test', $this->lookup->listTypeCodes());
    }

    public function testBaseCategoryIsFoundFromAnyEstablishment(): void
    {
        $base = $this->category('Billetterie', null);

        foreach ([$this->estabA, $this->estabB] as $establishment) {
            $result = $this->lookup->findAccountingCategory('Billetterie', $establishment);
            self::assertSame(CategoryLookupStatus::Found, $result->status);
            self::assertSame($base->getId()->toRfc4122(), $result->category?->getId()->toRfc4122());
        }
    }

    public function testLocalCategoryIsFoundOnlyForItsOwnEstablishment(): void
    {
        $local = $this->category('Spécifique A', $this->estabA);

        $own = $this->lookup->findAccountingCategory('Spécifique A', $this->estabA);
        self::assertSame(CategoryLookupStatus::Found, $own->status);
        self::assertSame($local->getId()->toRfc4122(), $own->category?->getId()->toRfc4122());

        $other = $this->lookup->findAccountingCategory('Spécifique A', $this->estabB);
        self::assertSame(CategoryLookupStatus::NotFound, $other->status);
        self::assertNull($other->category);
    }

    public function testOtherEstablishmentLocalCategoryWithSameLabelIsNeverRetained(): void
    {
        // Une catégorie locale de A et une de B portent le même libellé : chacun ne voit que la sienne.
        $localA = $this->category('Commun', $this->estabA);
        $localB = $this->category('Commun', $this->estabB);

        $forA = $this->lookup->findAccountingCategory('Commun', $this->estabA);
        $forB = $this->lookup->findAccountingCategory('Commun', $this->estabB);

        self::assertSame(CategoryLookupStatus::Found, $forA->status);
        self::assertSame($localA->getId()->toRfc4122(), $forA->category?->getId()->toRfc4122());
        self::assertSame(CategoryLookupStatus::Found, $forB->status);
        self::assertSame($localB->getId()->toRfc4122(), $forB->category?->getId()->toRfc4122());
    }

    public function testBasePlusLocalWithSameLabelIsAmbiguous(): void
    {
        $this->category('Doublon', null);
        $this->category('Doublon', $this->estabA);

        $result = $this->lookup->findAccountingCategory('Doublon', $this->estabA);
        self::assertSame(CategoryLookupStatus::Ambiguous, $result->status);
        self::assertNull($result->category);

        // L'autre établissement ne voit que le socle : pas d'ambiguïté, et rien de la locale de A.
        $other = $this->lookup->findAccountingCategory('Doublon', $this->estabB);
        self::assertSame(CategoryLookupStatus::Found, $other->status);
        self::assertTrue($other->category?->estDuSocle());
    }

    public function testOtherAxesAreIgnored(): void
    {
        $this->category('Marketing seulement', null, AxeCategorie::Marketing);

        self::assertSame(
            CategoryLookupStatus::NotFound,
            $this->lookup->findAccountingCategory('Marketing seulement', $this->estabA)->status,
        );
    }

    public function testCodeTakenAcrossGroups(): void
    {
        $this->newProduct('CODE-B', $this->estabB);

        self::assertTrue($this->lookup->isCodeTaken('CODE-B'), 'Le code d\'un produit d\'un autre groupe est indisponible.');
        self::assertFalse($this->lookup->isCodeTaken('CODE-LIBRE'));
    }

    public function testKnownProductIsScopedToItsEstablishment(): void
    {
        $product = $this->newProduct('CODE-KP', $this->estabA);

        $refId = Uuid::v4();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO import_entity_ref (id, establishment_id, type, external_ref, target_id, import_batch_ref, created_at)'
            . ' VALUES (:id, :establishment, :type, :externalRef, :target, :batch, :createdAt)',
            [
                'id' => $refId->toBinary(),
                'establishment' => $this->estabA->getId()->toBinary(),
                'type' => 'products',
                'externalRef' => 'EXT-1',
                'target' => $product->getId()->toBinary(),
                'batch' => Uuid::v4()->toBinary(),
                'createdAt' => '2026-12-02 10:00:00',
            ],
        );
        $this->em->clear();

        $known = $this->lookup->findKnownProduct($this->estabA, 'EXT-1');
        self::assertNotNull($known);
        self::assertSame($refId->toRfc4122(), $known->refId->toRfc4122());
        self::assertSame($product->getId()->toRfc4122(), $known->product?->getId()->toRfc4122());
        self::assertFalse($known->outsideEstablishment);

        // Même externalRef, autre établissement (autre groupe) : inconnue.
        self::assertNull($this->lookup->findKnownProduct($this->estabB, 'EXT-1'));
        // Autre référence, même établissement : inconnue.
        self::assertNull($this->lookup->findKnownProduct($this->estabA, 'EXT-2'));
    }

    public function testKnownReferenceWithMissingProductKeepsTheReference(): void
    {
        $refId = Uuid::v4();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO import_entity_ref (id, establishment_id, type, external_ref, target_id, import_batch_ref, created_at)'
            . ' VALUES (:id, :establishment, :type, :externalRef, :target, :batch, :createdAt)',
            [
                'id' => $refId->toBinary(),
                'establishment' => $this->estabA->getId()->toBinary(),
                'type' => 'products',
                'externalRef' => 'EXT-GONE',
                'target' => Uuid::v4()->toBinary(),
                'batch' => Uuid::v4()->toBinary(),
                'createdAt' => '2026-12-02 10:00:00',
            ],
        );

        $known = $this->lookup->findKnownProduct($this->estabA, 'EXT-GONE');
        self::assertNotNull($known);
        self::assertNull($known->product);
        self::assertSame($refId->toRfc4122(), $known->refId->toRfc4122());
    }

    private function insertRef(Etablissement $establishment, string $type, string $externalRef, Produit $product): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO import_entity_ref (id, establishment_id, type, external_ref, target_id, import_batch_ref, created_at)'
            . ' VALUES (:id, :establishment, :type, :externalRef, :target, :batch, :createdAt)',
            [
                'id' => Uuid::v4()->toBinary(),
                'establishment' => $establishment->getId()->toBinary(),
                'type' => $type,
                'externalRef' => $externalRef,
                'target' => $product->getId()->toBinary(),
                'batch' => Uuid::v4()->toBinary(),
                'createdAt' => '2026-12-02 10:00:00',
            ],
        );
        $this->em->clear();
    }

    public function testProductOfAnotherEstablishmentBehindAValidReferenceIsNotReturned(): void
    {
        $product = $this->newProduct('CODE-OTHER', $this->estabB);
        $this->insertRef($this->estabA, 'products', 'EXT-X', $product);

        $known = $this->lookup->findKnownProduct($this->estabA, 'EXT-X');

        self::assertNotNull($known);
        self::assertNull($known->product);
        self::assertTrue($known->outsideEstablishment);
    }

    public function testProductAttachedToTwoEstablishmentsIsNotReturned(): void
    {
        $product = $this->newProduct('CODE-TWO', $this->estabA);
        $product->addEtablissement($this->estabB);
        $this->em->flush();
        $this->insertRef($this->estabA, 'products', 'EXT-TWO', $product);

        $known = $this->lookup->findKnownProduct($this->estabA, 'EXT-TWO');

        self::assertNotNull($known);
        self::assertNull($known->product);
        self::assertTrue($known->outsideEstablishment);
    }

    public function testProductWithoutAnyEstablishmentIsNotReturned(): void
    {
        $product = $this->newProduct('CODE-NONE', $this->estabA);
        $product->getEtablissements()->clear();
        $this->em->flush();
        $this->insertRef($this->estabA, 'products', 'EXT-NONE', $product);

        $known = $this->lookup->findKnownProduct($this->estabA, 'EXT-NONE');

        self::assertNotNull($known);
        self::assertNull($known->product);
        self::assertTrue($known->outsideEstablishment);
    }

    public function testSameExternalRefUnderAnotherTypeIsUnknown(): void
    {
        $product = $this->newProduct('CODE-CUST', $this->estabA);
        $this->insertRef($this->estabA, 'customers', 'EXT-C', $product);

        self::assertNull($this->lookup->findKnownProduct($this->estabA, 'EXT-C'));
    }
}
