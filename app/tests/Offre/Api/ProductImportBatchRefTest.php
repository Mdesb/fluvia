<?php

declare(strict_types=1);

namespace App\Tests\Offre\Api;

use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Securite\Service\ContexteEtablissement;
use App\Tests\Offre\OffreApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reprise produits, étape 1 : `Produit.importBatchRef` se persiste (avec et sans valeur) et n'est
 * jamais rendue par l'API Offre.
 */
final class ProductImportBatchRefTest extends OffreApiTestCase
{
    public function testImportBatchRefIsPersistedWithAndWithoutValue(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $type = $this->entite(\App\Offre\Entity\TypeProduit::class, ['code' => OffreFixtures::TYPE_ENTREE]);
        $batchId = Uuid::v4();

        $with = (new Produit())->setCode('IMP-WITH')->setLibelle(['fr' => 'Avec lot'])->setType($type);
        $with->setImportBatchRef($batchId);
        $without = (new Produit())->setCode('IMP-WITHOUT')->setLibelle(['fr' => 'Sans lot'])->setType($type);
        $em->persist($with);
        $em->persist($without);
        $em->flush();
        $em->clear();

        $reloadedWith = $em->getRepository(Produit::class)->findOneBy(['code' => 'IMP-WITH']);
        $reloadedWithout = $em->getRepository(Produit::class)->findOneBy(['code' => 'IMP-WITHOUT']);

        self::assertNotNull($reloadedWith);
        self::assertNotNull($reloadedWith->getImportBatchRef());
        self::assertTrue($batchId->equals($reloadedWith->getImportBatchRef()));
        self::assertNull($reloadedWithout?->getImportBatchRef());
    }

    public function testImportBatchRefIsNotExposedByTheApi(): void
    {
        [$client, $token, $idA] = $this->adminSurA();
        $entete = ['auth_bearer' => $token, 'headers' => [ContexteEtablissement::HEADER => $idA]];
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $type = $this->entite(\App\Offre\Entity\TypeProduit::class, ['code' => OffreFixtures::TYPE_ENTREE]);
        $etab = $this->entite(\App\Organisation\Entity\Etablissement::class, ['id' => Uuid::fromString($idA)]);

        $batchId = Uuid::v4();
        $produit = (new Produit())->setCode('IMP-API')->setLibelle(['fr' => 'Lot visible ?'])->setType($type);
        $produit->addEtablissement($etab);
        $produit->setImportBatchRef($batchId);
        $em->persist($produit);
        $em->flush();

        $reponse = $client->request('GET', '/api/produits/' . $produit->getId(), $entete);
        self::assertResponseIsSuccessful();
        $corps = $reponse->getContent();
        // Témoin positif : la réponse décrit bien ce produit, sinon les absences ne prouveraient rien.
        self::assertStringContainsString('IMP-API', $corps);
        self::assertStringNotContainsString('importBatchRef', $corps);
        self::assertStringNotContainsString((string) $batchId, $corps);
        self::assertStringNotContainsString('import_batch_ref', $corps);
    }
}
