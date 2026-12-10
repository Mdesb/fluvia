<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use Doctrine\DBAL\ParameterType;

/** Rapport après application (G-5, G-9, P-7) : code final de chaque ligne, résumé en clé 0, nul pour les autres types. */
final class ProductReportTest extends ProductImportTestCase
{
    public function testAppliedBatchReportsTheFinalCodeOfEveryLineAndASummary(): void
    {
        [$client, $header] = $this->adminSurA();
        $lines = $this->fourValidLines();
        $lines[0] = 'P-1;Entrée adulte;entree_unitaire;CODE-FOURNI;;guichet|en_ligne;;;;;';
        $lot = $this->deposit($client, $header, $this->csv($lines));
        self::assertNull($lot['report'] ?? null, 'avant application, pas de rapport');

        $applied = $client->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $header)->toArray();
        $report = $this->intKeys($applied['report']);

        self::assertSame('4 produit(s) créé(s), 0 mis à jour, 0 ignoré(s).', $report[0] ?? null);
        self::assertCount(5, $report, 'TÉMOIN : une ligne par produit plus le résumé');
        self::assertSame('ligne 2 : produit créé, code CODE-FOURNI.', $report[2] ?? null);
        foreach ([3 => 'Abonnement mensuel', 4 => 'Carte 10 entrées', 5 => 'Location casier'] as $line => $label) {
            $code = $this->product($label)->getCode();
            self::assertNotSame('', $code);
            self::assertSame(sprintf('ligne %d : produit créé, code %s.', $line, $code), $report[$line] ?? null, 'code généré repris tel quel');
        }

        $get = $client->request('GET', '/api/imports/' . $lot['id'], $header)->toArray();
        self::assertSame($report, $this->intKeys($get['report']), 'lisible aussi par GET');
    }

    public function testReplayCountsUpdatedAndSkippedLines(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $this->em()->getConnection()->executeStatement(
            'UPDATE off_produit SET statut = ? WHERE id = ?',
            ['publie', $this->product('Location casier')->getId()->toBinary()],
            [ParameterType::STRING, ParameterType::BINARY],
        );

        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()) . "\n", 'rejeu.csv');
        $applied = $client->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $header)->toArray();
        $report = $this->intKeys($applied['report']);

        self::assertSame('0 produit(s) créé(s), 3 mis à jour, 1 ignoré(s).', $report[0] ?? null);
        self::assertStringStartsWith('ligne 5 : ignorée', $report[5] ?? '', 'TÉMOIN : la ligne ignorée est nommée');
        self::assertSame(sprintf('ligne 2 : produit mis à jour, code %s.', $this->product('Entrée adulte')->getCode()), $report[2] ?? null);
    }

    public function testCollectionOmitsTheReportWhichStaysReadableOnTheItem(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));

        $item = $client->request('GET', '/api/imports/' . $lot['id'], $header)->toArray();
        self::assertArrayHasKey(0, $this->intKeys($item['report'] ?? []), 'TÉMOIN : l\'item porte le rapport');

        $members = $client->request('GET', '/api/imports', $header)->toArray()['member'] ?? [];
        $listed = array_values(array_filter($members, static fn (array $m): bool => ($m['id'] ?? null) === $lot['id']));
        self::assertCount(1, $listed, 'TÉMOIN : le lot figure dans la collection');
        self::assertSame('applied', $listed[0]['status'] ?? null);
        self::assertArrayNotHasKey('report', $listed[0], 'jusqu\'à 5000 lignes : hors de la collection, comme content');
    }

    public function testRevertClearsTheReport(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $before = $client->request('GET', '/api/imports/' . $lot['id'], $header)->toArray();
        self::assertNotEmpty($before['report'] ?? null, 'TÉMOIN : rapport présent avant annulation');

        $reverted = $client->request('POST', '/api/imports/' . $lot['id'] . '/annuler', $header)->toArray();
        self::assertSame('reverted', $reverted['status'] ?? null, 'TÉMOIN : le lot est bien annulé');
        self::assertNull($reverted['report'] ?? null, 'le rapport décrirait des produits supprimés');
        self::assertNull($this->batchEntity($lot['id'])->getReport(), 'effacé en base, pas seulement dans la réponse');
    }

    public function testOtherTypesKeepAnEmptyReport(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->deposerImport($client, $header, $this->csvClientsValides(2), 'customers', 'clients.csv');
        $applied = $client->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $header)->toArray();

        self::assertSame('applied', $applied['status'], 'TÉMOIN : le lot est bien appliqué');
        self::assertNull($applied['report'] ?? null);
    }

    /**
     * @param array<int|string, string> $report
     *
     * @return array<int, string>
     */
    private function intKeys(array $report): array
    {
        $result = [];
        foreach ($report as $line => $message) {
            $result[(int) $line] = $message;
        }

        return $result;
    }
}
