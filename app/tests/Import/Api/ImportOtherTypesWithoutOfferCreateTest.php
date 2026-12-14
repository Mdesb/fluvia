<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\Acces\DataFixtures\AccesFixtures;
use App\Acces\Entity\EspaceAcces;
use App\Acces\Entity\ProductAccessZone;
use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use App\Offre\DataFixtures\OffreFixtures;
use App\Offre\Entity\Produit;
use App\Tests\Import\ImportApiTestCase;
use App\Vente\DataFixtures\VenteFixtures;

/** G-8 : `subscribers` et `card_credits` ne demandent pas `offre.creer` (témoin positif : un lot valide passe). */
final class ImportOtherTypesWithoutOfferCreateTest extends ImportApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([OffreFixtures::class, VenteFixtures::class, AccesFixtures::class] as $class) {
            static::getContainer()->get($class)->load($this->em());
        }
        self::ensureKernelShutdown();
    }

    public function testValidSubscribersAndCardCreditsBatchesAreValidatedWithoutOfferCreate(): void
    {
        [$client, $header] = $this->operateurImportSur(SocleFixtures::ETAB_A_NOM, ['read', 'create', 'apply', 'revert']);
        $this->declareZone(OffreFixtures::PRODUIT_GOLD);
        $this->declareZone(OffreFixtures::PRODUIT_CARTE);
        $end = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $subscribers = $this->send($client, $header, 'subscribers', "externalRef;supportIdentifiant;produit;dateFin\nOLD-S1;REPRISE-S1;" . $this->code(OffreFixtures::PRODUIT_GOLD) . ";$end\n");
        self::assertSame('validated', $subscribers['status'], json_encode($subscribers['errors'] ?? $subscribers));

        $credits = $this->send($client, $header, 'card_credits', "externalRef;supportIdentifiant;produit;creditRestant\nOLD-C1;REPRISE-C1;" . $this->code(OffreFixtures::PRODUIT_CARTE) . ";4\n", '4');
        self::assertSame('validated', $credits['status'], json_encode($credits['errors'] ?? $credits));
    }

    /** @return array<string, mixed> */
    private function send($client, array $header, string $type, string $csv, ?string $total = null): array
    {
        $body = ['type' => $type, 'fileName' => 'reprise.csv', 'mimeType' => 'text/csv', 'content' => base64_encode($csv)];
        if ($total !== null) {
            $body['expectedTotal'] = $total;
        }

        return $client->request('POST', '/api/imports', $header + ['json' => $body])->toArray(false);
    }

    private function declareZone(string $label): void
    {
        $product = $this->entite(Produit::class, ['libelleRecherche' => $label]);
        $space = $this->entite(EspaceAcces::class, ['libelle' => AccesFixtures::ESPACE_LIBELLE]);
        $establishment = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM]);
        $this->em()->persist((new ProductAccessZone($product->getId(), $space))->setEstablishment($establishment));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function code(string $label): string
    {
        return $this->entite(Produit::class, ['libelleRecherche' => $label])->getCode();
    }
}
