<?php

declare(strict_types=1);

namespace App\Tests\Import\Api;

use App\DataFixtures\SocleFixtures;
use App\Organisation\Entity\Etablissement;
use Doctrine\DBAL\ParameterType;

/** Avertissements du rejeu (G-6, G-9) : une ligne sautée est signalée, le statut du lot ne change jamais. */
final class ProductReplayWarningsTest extends ProductImportTestCase
{
    public function testPublishedAndArchivedAreWarnedByLineAndTheBatchStaysValidated(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $this->forceStatus('Location casier', 'publie');
        $this->forceStatus('Entrée adulte', 'archive');

        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()), 'rejeu.csv');

        self::assertSame('validated', $lot['status']);
        $warnings = $this->intKeys($lot['warnings']);
        self::assertSame('ligne 5 : produit déjà publié, ligne ignorée.', $warnings[5] ?? null);
        self::assertSame('ligne 2 : produit archivé, ligne ignorée.', $warnings[2] ?? null);
        self::assertArrayNotHasKey(3, $warnings, 'TÉMOIN : un brouillon rejoué n\'est pas signalé');
        self::assertArrayNotHasKey(4, $warnings);
        self::assertSame(2, \count($warnings));
    }

    public function testWarningsAreRecomputedAtApplyAndTheStatusIsApplied(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        // Un octet de plus : un fichier identique à un lot appliqué ne s'applique pas (§0.9).
        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()) . "\n", 'rejeu.csv');
        self::assertEmpty($lot['warnings'] ?? null, 'à la validation, tout est encore en brouillon');

        // Entre la validation et l'application, un produit est publié.
        $this->forceStatus('Location casier', 'publie');
        $applied = $client->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $header)->toArray();

        self::assertSame('applied', $applied['status']);
        self::assertSame([5 => 'ligne 5 : produit déjà publié, ligne ignorée.'], $this->intKeys($applied['warnings']));
    }

    public function testOutsideEstablishmentMessageIsNeutralAndIdenticalWhateverIsElsewhere(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $b = $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_B_NOM]);

        // Ligne 4 : le produit est aussi rattaché à B. Ligne 5 : il n'est plus qu'à B.
        $this->product('Carte 10 entrées')->addEtablissement($b);
        $moved = $this->product('Location casier');
        $moved->addEtablissement($b);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement(
            'DELETE FROM off_produit_etablissement WHERE produit_id = ? AND etablissement_id = ?',
            [$moved->getId()->toBinary(), $this->entite(Etablissement::class, ['nom' => SocleFixtures::ETAB_A_NOM])->getId()->toBinary()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()), 'rejeu.csv');

        self::assertSame('validated', $lot['status']);
        $warnings = $this->intKeys($lot['warnings']);
        self::assertSame('ligne 4 : produit introuvable sur cet établissement, ligne ignorée.', $warnings[4] ?? null);
        self::assertSame('ligne 5 : produit introuvable sur cet établissement, ligne ignorée.', $warnings[5] ?? null);
        self::assertSame(2, \count($warnings), 'TÉMOIN : seules ces deux lignes sont signalées');
        foreach ($warnings as $message) {
            self::assertStringNotContainsString(SocleFixtures::ETAB_B_NOM, $message);
            self::assertStringNotContainsStringIgnoringCase('ailleurs', $message);
            self::assertStringNotContainsStringIgnoringCase('existe', $message);
        }
    }

    public function testVanishedProductIsRecreatedWithoutWarningWhileAPublishedOneIsWarned(): void
    {
        [$client, $header] = $this->adminSurA();
        $this->depositAndApply($client, $header, $this->csv($this->fourValidLines()));
        $gone = $this->product('Location casier');
        $this->em()->remove($gone);
        $this->em()->flush();
        $this->em()->clear();
        $this->forceStatus('Carte 10 entrées', 'publie');

        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()) . "\n", 'rejeu.csv');

        self::assertSame('validated', $lot['status']);
        $warnings = $this->intKeys($lot['warnings'] ?? []);
        self::assertSame([4 => 'ligne 4 : produit déjà publié, ligne ignorée.'], $warnings, 'TÉMOIN : le produit publié est signalé');
        self::assertNotEmpty($warnings, 'sinon l\'absence de la ligne 5 ne prouverait rien');
        self::assertArrayNotHasKey(5, $warnings, 'le produit disparu (ligne 5) est recréé, pas ignoré');
        $client->request('POST', '/api/imports/' . $lot['id'] . '/appliquer', $header);
        self::assertResponseIsSuccessful();
        self::assertSame(4, $this->countProducts(), 'le produit disparu a bien été recréé');
    }

    public function testImporterWithoutAnySkippedLineHasNoWarnings(): void
    {
        [$client, $header] = $this->adminSurA();
        $lot = $this->deposit($client, $header, $this->csv($this->fourValidLines()));

        self::assertSame('validated', $lot['status']);
        self::assertEmpty($lot['warnings'] ?? null);
    }

    private function forceStatus(string $label, string $status): void
    {
        $this->em()->getConnection()->executeStatement(
            'UPDATE off_produit SET statut = ? WHERE id = ?',
            [$status, $this->product($label)->getId()->toBinary()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /**
     * @param array<array-key, string> $warnings
     *
     * @return array<int, string>
     */
    private function intKeys(array $warnings): array
    {
        $result = [];
        foreach ($warnings as $line => $message) {
            $result[(int) $line] = $message;
        }

        return $result;
    }
}
