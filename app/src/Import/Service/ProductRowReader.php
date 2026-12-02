<?php

declare(strict_types=1);

namespace App\Import\Service;

use App\Import\Dto\ParsedImportRow;
use App\Import\Dto\ProductRowData;
use App\Offre\Enum\Canal;
use App\Offre\Enum\PeriodiciteFormule;

/**
 * Lecture et contrôle syntaxique d'une ligne `products` (G-2). Pur : aucune base, aucune écriture.
 * Les clés de colonnes arrivent normalisées (minuscules, sans espaces) par `CsvImportParser`.
 * Aucune colonne « établissement » n'est jamais lue (D41).
 */
final class ProductRowReader
{
    /** Bornes = largeurs de colonnes (`off_produit.code` 64, `off_type_produit.code` 48, `off_categorie.libelle` 120, `import_entity_ref.external_ref` 190). */
    private const MAX_LENGTHS = ['externalref' => 190, 'code' => 64, 'categoriecomptable' => 120, 'type' => 48, 'libelle' => 255, 'description' => 2000];
    private const MAX_VALIDITY_DAYS = 36500;
    private const MAX_ENTRIES = 100000;
    private const FORMULA_PREFIXES = ['=', '+', '@', "\t", "\r", "\n"];

    /** @var list<Canal> */
    private const ALLOWED_CHANNELS = [Canal::Guichet, Canal::EnLigne, Canal::Borne];

    /** @return ProductRowData|string les valeurs typées, ou un message « ligne N : … » */
    public function read(ParsedImportRow $row): ProductRowData|string
    {
        $line = $row->lineNumber;
        $fail = static fn (string $message): string => sprintf('ligne %d : %s', $line, $message);
        $col = static fn (string $key): string => trim($row->columns[$key] ?? '');

        $short = static fn (string $value): string => mb_strlen($value) > 80 ? mb_substr($value, 0, 80) . '…' : $value;

        $externalRef = $col('externalref');
        if ($externalRef === '') {
            return $fail('externalRef est obligatoire.');
        }
        $label = $col('libelle');
        if ($label === '') {
            return $fail('libelle est obligatoire.');
        }
        $typeCode = $col('type');
        if ($typeCode === '') {
            return $fail('type est obligatoire.');
        }

        foreach (self::MAX_LENGTHS as $key => $max) {
            if (mb_strlen($col($key)) > $max) {
                return $fail(sprintf('%s est trop long (%d caractères au plus).', $key === 'categoriecomptable' ? 'categorieComptable' : ($key === 'externalref' ? 'externalRef' : $key), $max));
            }
        }

        // Injection de formule dans un tableur : libellé et description ne commencent pas par = + @ (le « - » reste permis).
        // Le contrôle porte sur la valeur brute : un blanc de tête (tabulation, retour chariot) est refusé aussi.
        foreach (['externalref' => 'externalRef', 'libelle' => 'libellé', 'description' => 'description'] as $key => $name) {
            $raw = ltrim($row->columns[$key] ?? '', ' ');
            if ($raw !== '' && \in_array($raw[0], self::FORMULA_PREFIXES, true)) {
                return $fail(sprintf('%s ne peut commencer par = + @', $name));
            }
        }

        $channels = [];
        $rawChannels = $col('canaux');
        if ($rawChannels !== '') {
            foreach (explode('|', $rawChannels) as $item) {
                $channel = Canal::tryFrom(strtolower(trim($item)));
                if ($channel === null || !\in_array($channel, self::ALLOWED_CHANNELS, true)) {
                    return $fail(sprintf(
                        'canaux : « %s » n\'est pas un canal reconnu (valeurs : %s, séparées par « | »).',
                        $short(trim($item)),
                        implode(', ', array_map(static fn (Canal $c): string => $c->value, self::ALLOWED_CHANNELS)),
                    ));
                }
                if (!\in_array($channel, $channels, true)) {
                    $channels[] = $channel;
                }
            }
        }

        $numbers = [];
        foreach (['entreespayees' => 'entreesPayees', 'entreescreditees' => 'entreesCreditees', 'validitejours' => 'validiteJours'] as $key => $name) {
            $raw = $col($key);
            if ($raw === '') {
                $numbers[$key] = null;

                continue;
            }
            if (!ctype_digit($raw) || \strlen($raw) > 10 || (int) $raw < 1) {
                return $fail(sprintf('%s doit être un nombre entier strictement positif (reçu « %s »).', $name, $short($raw)));
            }
            $max = $key === 'validitejours' ? self::MAX_VALIDITY_DAYS : self::MAX_ENTRIES;
            if ((int) $raw > $max) {
                return $fail(sprintf('%s ne peut pas dépasser %d.', $name, $max));
            }
            $numbers[$key] = (int) $raw;
        }
        $paid = $numbers['entreespayees'];
        $credited = $numbers['entreescreditees'];
        $validity = $numbers['validitejours'];

        if ($paid === null && $credited !== null) {
            return $fail('entreesCreditees est renseignée sans entreesPayees.');
        }
        if ($paid === null && $validity !== null) {
            return $fail('validiteJours est renseignée sans entreesPayees.');
        }
        if ($paid !== null) {
            // `credited` vide reste `null` : une création lui donne `paid`, un rejeu garde la valeur existante.
            if ($credited !== null && $credited < $paid) {
                return $fail('entreesCreditees ne peut pas être inférieure à entreesPayees.');
            }
        }

        $periodicity = null;
        $rawPeriodicity = $col('periodicite');
        if ($rawPeriodicity !== '') {
            $periodicity = PeriodiciteFormule::tryFrom(strtolower($rawPeriodicity));
            if ($periodicity === null || $periodicity === PeriodiciteFormule::Personnalise) {
                return $fail(sprintf('periodicite doit valoir « mensuel » ou « annuel » (reçu « %s »).', $short($rawPeriodicity)));
            }
        }

        $code = $col('code');
        if ($code !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $code) !== 1) {
            return $fail('code produit invalide (lettres, chiffres, point, tiret, souligné)');
        }
        $category = $col('categoriecomptable');
        $description = $col('description');

        return new ProductRowData(
            $line,
            $externalRef,
            $label,
            $typeCode,
            $code === '' ? null : $code,
            $category === '' ? null : $category,
            $channels,
            $description === '' ? null : $description,
            $paid,
            $credited,
            $validity,
            $periodicity,
        );
    }
}
