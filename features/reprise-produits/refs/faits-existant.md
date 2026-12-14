# Faits sur l'existant — reprise-produits (02/12/2026, origin/main 5b36f37d)

Relevé par l'agent `chercheur`, lecture seule.

- Cadre d'import : `RowImporterInterface` (validate pur / apply / countCreated / isReferenced / revert),
  registre par `type()`, idempotence `ImportedEntityRef UNIQUE(establishment, type, external_ref)`,
  tout-ou-rien (Rejected si une erreur), établissement estampillé serveur, droits `import.*`.
- `Produit` (`off_produit`) : `code` unique **global** ; `libelle` i18n ; `type` (référentiel `TypeProduit`,
  non écrivable) ; `statut` Brouillon|Publie|Archive ; `canaux` ; rattachement par M2M `etablissements`
  (vide = socle visible de tous, D92) ; pas de `importBatchRef` (migration à écrire).
- Publication : `PublicationGuard` exige libellé, ≥1 site, ≥1 canal, ≥1 prix (`GrilleTarifaire`, lot B),
  catégorie comptable, carte si facette carnet, formule si facette formule.
- Catégorie comptable : `Categorie` axe comptable, socle (8 libellés semés) + local (D51) ;
  `DefaultCategoryResolver` résout par libellé, ne crée jamais. D123 : la TVA de vente vient de la
  correspondance comptable de la catégorie.
- subscribers / card_credits référencent le produit par `code` lié à l'établissement du lot, et exigent
  des zones d'accès.
- Retour arrière : `ReverseReferenceChecker` voit les associations Doctrine (GrilleTarifaire, panier…)
  mais **pas** `LigneVente.produit` ni `DroitAcces.produitRef` (Uuid nus) → contrôle explicite requis.
- UI : `Imports.jsx`, ajout déclaratif (`TYPES`, `COLONNES`).
