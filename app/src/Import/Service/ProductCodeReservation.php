<?php

declare(strict_types=1);

namespace App\Import\Service;

/**
 * Codes produit déjà pris dans un lot en cours d'application : ceux que le fichier fournit, puis ceux
 * déjà tirés. `GenerateurCodeProduit` ne voit que la base, pas les produits non encore écrits : sans cette
 * réserve, deux lignes d'un même lot pourraient recevoir le même code généré, ou un code généré pourrait
 * égaler un code fourni plus bas dans le fichier.
 *
 * La comparaison se fait sur {@see self::key()} (sans casse ni accents).
 */
final class ProductCodeReservation
{
    private const MAX_ATTEMPTS = 100;

    /** @var array<string, true> */
    private array $reserved = [];

    /** @param list<string> $fileCodes */
    public function __construct(array $fileCodes = [])
    {
        foreach ($fileCodes as $code) {
            $this->reserved[self::key($code)] = true;
        }
    }

    /** Clé de comparaison : minuscules, sans accents (NFD puis retrait des marques combinantes). */
    public static function key(string $value): string
    {
        $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
        $stripped = preg_replace('/\p{Mn}+/u', '', \is_string($decomposed) ? $decomposed : $value);

        return mb_strtolower(\is_string($stripped) ? $stripped : $value);
    }

    /**
     * @param \Closure():string $generate
     */
    public function allocate(\Closure $generate): string
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; ++$attempt) {
            $code = $generate();
            if (!isset($this->reserved[self::key($code)])) {
                $this->reserved[self::key($code)] = true;

                return $code;
            }
        }

        throw new \RuntimeException('Impossible de générer un code produit libre.');
    }
}
