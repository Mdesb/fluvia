<?php

declare(strict_types=1);

namespace App\Import\Service;

use App\Import\Dto\ProductRowData;
use App\Offre\Entity\CarteMultiEntrees;
use App\Offre\Entity\Categorie;
use App\Offre\Entity\Formule;
use App\Offre\Entity\Produit;
use App\Offre\Entity\TypeProduit;
use App\Offre\Enum\AxeCategorie;
use App\Offre\Service\SearchLabelProjector;
use App\Organisation\Entity\Etablissement;
use Symfony\Component\Uid\Uuid;

/**
 * Construit ou met à jour un `Produit` depuis une ligne lue (`ProductRowData`) — la partie « écriture »
 * de la reprise des produits, sortie de `ProductRowImporter` pour que celui-ci reste lisible.
 *
 * Ce que ce service ne fait **jamais** : publier (le statut reste celui par défaut, `Brouillon`),
 * rattacher à autre chose que l'établissement du lot (D41, D92), appliquer la catégorie par défaut du
 * type (G-3 : « vide → sans catégorie »), ni lire une colonne « établissement » du fichier.
 * Aucune écriture en base : l'appelant persiste (le flush est celui de la transaction du lot).
 */
final class ProductAssembler
{
    public function __construct(private readonly SearchLabelProjector $searchLabelProjector)
    {
    }

    public function create(
        ProductRowData $data,
        TypeProduit $type,
        string $code,
        ?Categorie $category,
        Etablissement $establishment,
        Uuid $batchId,
    ): Produit {
        $product = new Produit();
        $product->setType($type);
        $product->setCode($code);
        $product->setImportBatchRef($batchId);
        // Le seul rattachement : l'établissement du lot, jamais le socle ni une colonne du fichier.
        $product->addEtablissement($establishment);

        $this->fill($product, $data, $category);

        return $product;
    }

    /**
     * Rejeu d'un brouillon connu : ni le type, ni le code, ni `importBatchRef` ne bougent. Une colonne
     * facultative vide laisse la valeur en place (ce que l'exploitant a complété à l'écran reste).
     */
    public function update(Produit $product, ProductRowData $data, ?Categorie $category): void
    {
        $this->fill($product, $data, $category);
        $product->toucherModifieLe();
    }

    private function fill(Produit $product, ProductRowData $data, ?Categorie $category): void
    {
        $label = $product->getLibelle();
        $label['fr'] = $data->label;
        $product->setLibelle($label);
        $product->setLibelleRecherche($this->searchLabelProjector->project($label));

        if ($data->channels !== []) {
            $product->setCanaux(array_map(static fn ($channel): string => $channel->value, $data->channels));
        }
        if ($data->description !== null) {
            $description = $product->getDescription() ?? [];
            $description['fr'] = $data->description;
            $product->setDescription($description);
        }

        if ($category !== null) {
            $current = $product->getCategorieParAxe(AxeCategorie::Comptable);
            if ($current !== null && !$current->getId()->equals($category->getId())) {
                $product->removeCategorie($current);
            }
            $product->addCategorie($category);
        }

        $type = $product->getType();
        if ($type === null) {
            return;
        }

        // Les contrôles de facette sont faits à la validation ; ici on ne construit que ce que le type accepte.
        if ($data->hasCardData() && $type->aFacette(TypeProduit::FACETTE_CARNET)) {
            $existing = $product->getCarte();
            $card = $existing ?? new CarteMultiEntrees();
            $paid = (int) $data->paidEntries;
            $card->setNbPaye($paid);
            // Créditées vides : création → égales aux payées ; rejeu → valeur existante, relevée aux payées
            // si elle passerait dessous (règle de `CarteCoherenteValidator`).
            $credited = $data->creditedEntries ?? ($existing !== null ? max($existing->getNbCredite(), $paid) : $paid);
            $card->setNbCredite($credited);
            if ($data->validityDays !== null) {
                // `dateinterval` : stocké en ISO 8601, relu tel quel par CardExpiryCalculator (P-6).
                $card->setValiditeDuree(new \DateInterval('P' . $data->validityDays . 'D'));
            }
            $product->setCarte($card);
        }

        if ($data->periodicity !== null && $type->aFacette(TypeProduit::FACETTE_FORMULE)) {
            $formula = $product->getFormule() ?? new Formule();
            $formula->setPeriodicite($data->periodicity);
            $product->setFormule($formula);
        }
    }
}
