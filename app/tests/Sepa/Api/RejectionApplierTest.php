<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Audit\Entity\EntreeAudit;
use App\DataFixtures\SocleFixtures;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Facturation\Service\ReglementFactureHandler;
use App\Membership\Entity\EcheanceSepa;
use App\Membership\Entity\StatutAccesFitness;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Organisation\Entity\Etablissement;
use App\Recouvrement\Entity\IncidentImpaye;
use App\Recouvrement\Entity\PolitiqueRecouvrement;
use App\Recouvrement\Entity\RepresentationSepa;
use App\Recouvrement\Enum\MomentRefusAcces;
use App\Recouvrement\Enum\ResultatRepresentationSepa;
use App\Recouvrement\Service\MoteurRecouvrementHandler;
use App\Securite\Entity\Utilisateur;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RejetSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\SeqTpSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Service\ConfirmLinesHandler;
use App\Sepa\Service\RejectionApplier;
use App\Sepa\Service\SeqTpResolver;
use App\Tests\Sepa\BatchScenarioTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Étape 10 du raccordement (plan sepa-raccordement-bancaire) : la VOIE DE REJET UNIQUE (`RejectionApplier`). La saisie à l'écran
 * (`POST /sepa/rejets`) et la simulation Sport (`POST /sport/echeances/{id}/simuler-rejet`) ne sont que des façades : sur le
 * même jeu de données, mêmes assertions. Remises réelles (source Sport), factures d'échéance réelles, grand livre réel.
 */
final class RejectionApplierTest extends BatchScenarioTestCase
{
    /** @return iterable<string, array{string}> */
    public static function channels(): iterable
    {
        yield 'saisie à l\'écran' => ['screen'];
        yield 'simulation fitness' => ['simulation'];
    }

    // ---------------------------------------------------------------- non-régression des deux voies

    #[DataProvider('channels')]
    public function testLesDeuxVoiesRejettentUneLigneNonConfirmeeSansToucherNiCompteurNiEncaissement(string $channel): void
    {
        $this->sansPolitique(); // défaut du produit : l'accès est coupé dès le rejet
        [$client, $entete, $idA, $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $mandat = (string) $ligne->getMandat()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE sepa_mandat SET nb_collectes_reussies = 3 WHERE id = ?', [Uuid::fromString($mandat)->toBinary()]);
        $encaissements = $this->compterEncaissements();
        $reglements = $this->compterReglements();

        $reponse = $this->rejeter($channel, $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        $this->assertEffetsCommuns($client, $entete, $ligne, $reponse, $channel);
        self::assertSame(3, $this->compteur($mandat), 'une ligne NON confirmée n\'a rien compté : le compteur ne recule pas');
        self::assertSame($encaissements, $this->compterEncaissements(), 'aucune écriture : rien n\'avait été encaissé');
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame(0, $this->compterExtournes());
        self::assertSame(StatutRemiseSepa::Transmise, $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getStatut(), 'd\'autres lignes sont encore en route');
        self::assertSame(1, $this->auditCount('sepa.rejet_applique', $remiseId, $idA));
    }

    #[DataProvider('channels')]
    public function testLesDeuxVoiesExtournentUneLigneConfirmeeEtRamenentLeMandatEnFrst(string $channel): void
    {
        $this->sansPolitique();
        [$client, $entete, $idA, $remiseId, $factures] = $this->remiseTransmise(true);
        $ligne = $this->confirmerUneLigne($client, $entete, $remiseId);
        $mandat = (string) $ligne->getMandat()->getId();
        self::assertSame(1, $this->compteur($mandat), 'témoin : la confirmation a compté une collecte réussie');
        $idFacture = $this->factureDeLaLigne($ligne);
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($idFacture)->getStatut(), 'témoin : payée par la confirmation');
        $reglements = $this->compterReglements();

        $reponse = $this->rejeter($channel, $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        $this->assertEffetsCommuns($client, $entete, $ligne, $reponse, $channel);
        // L'extourne : facture due de nouveau, deux règlements (+/−) qui somment zéro, une écriture d'extourne.
        self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($idFacture)->getStatut());
        self::assertSame($reglements + 1, $this->compterReglements());
        self::assertSame(0.0, (float) $this->em()->getConnection()->fetchOne('SELECT SUM(montant) FROM facturation_reglement WHERE facture_id = ?', [Uuid::fromString($idFacture)->toBinary()]));
        self::assertSame(1, $this->compterExtournes());
        // Le compteur recule d'un pas, et la collecte réussie unique rejetée ramène le mandat en FRST.
        self::assertSame(0, $this->compteur($mandat));
        $mandatRelu = $this->em()->getRepository(MandatSepa::class)->find($mandat);
        self::assertSame(SeqTpSepa::Frst, static::getContainer()->get(SeqTpResolver::class)->resoudre($mandatRelu, false, false));
        self::assertSame(StatutRemiseSepa::Transmise, $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getStatut(), 'd\'autres lignes sont encore en route');
        self::assertGreaterThanOrEqual(2, \count($factures));
    }

    public function testUnRejetConfirmeNeRetireQuUneUniteDuCompteur(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(true);
        $ligne = $this->confirmerUneLigne($client, $entete, $remiseId);
        $mandat = (string) $ligne->getMandat()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE sepa_mandat SET nb_collectes_reussies = 5 WHERE id = ?', [Uuid::fromString($mandat)->toBinary()]);

        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful();

        self::assertSame(4, $this->compteur($mandat), '5 collectes réussies, une rejetée : 4 (et non zéro)');
    }

    // ---------------------------------------------------------------- rejeu, état de la ligne, cloisonnement

    public function testUnRejeuNeFaitRienEtDitDejaApplique(): void
    {
        $this->sansPolitique();
        [$client, $entete, $idA, $remiseId] = $this->remiseTransmise(true);
        $ligne = $this->confirmerUneLigne($client, $entete, $remiseId);
        $mandat = (string) $ligne->getMandat()->getId();

        $premiere = $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        self::assertSame('impaye_ouvert', $premiere['suiteRecouvrement']);
        $this->em()->clear();
        $avant = $this->instantane($mandat);

        $seconde = $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful('le rejeu est un geste d\'exploitant courant : pas une erreur');
        self::assertSame('deja_applique', $seconde['suiteRecouvrement']);
        self::assertSame($premiere['id'], $seconde['id'], 'le rejeu rend le rejet d\'origine');
        $this->em()->clear();
        self::assertSame($avant, $this->instantane($mandat), 'rejeu : 0 effet (rejets, impayés, règlements, extournes, compteur, audit)');
        self::assertSame(1, $this->auditCount('sepa.rejet_applique', $remiseId, $idA));

        // Même chose par la simulation Sport : elle rend l'impayé existant, sans en ouvrir un second.
        $echeance = (string) $ligne->getReferenceOrigine();
        $client->request('POST', '/api/sport/echeances/' . $echeance . '/simuler-rejet', $entete + ['json' => ['codeRetour' => 'AM04']]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame($avant, $this->instantane($mandat));
    }

    public function testUneLigneNonPartieSeRefuseEn409EtHorsPerimetreEn404(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $ligne = $remise->getLignes()->first();

        // `preparee` (remise `generee`), puis `preparee` encore sous une remise `validee` : rien n'est parti.
        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseStatusCodeSame(409);
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseStatusCodeSame(409);
        $this->em()->clear();
        self::assertSame(0, $this->em()->getRepository(RejetSepa::class)->count([]), 'un refus n\'écrit rien');
        self::assertSame(0, $this->em()->getRepository(IncidentImpaye::class)->count([]));
        self::assertSame(SepaLineStatus::Preparee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());

        // Une ligne d'un AUTRE tenant (autre groupe) : introuvable (404), jamais « interdit ». L'autorité se recalcule contre
        // l'établissement de la ligne, pas contre l'en-tête : l'administrateur de A n'a aucun droit là-bas.
        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (rejet)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (rejet)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (rejet)')->setRegion($region)->setActif(true);
        $mandat = $this->em()->getRepository(MandatSepa::class)->find($this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getMandat()->getId());
        $remiseEtrangere = (new RemiseSepa())->setEtablissement($etranger)->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(StatutRemiseSepa::Transmise);
        $ligneEtrangere = (new LigneRemiseSepa())->setMandat($mandat)->setMontantCentimes(1000)->setEndToEndId('E2E-ETRANGER')->setLibelle('x')
            ->setReferenceOrigine('ref-etrangere')->setStatut(SepaLineStatus::Transmise);
        $remiseEtrangere->addLigne($ligneEtrangere);
        foreach ([$groupe, $region, $etranger, $remiseEtrangere] as $o) {
            $this->em()->persist($o);
        }
        $this->em()->flush();

        $this->rejeter('screen', $client, $entete, $ligneEtrangere);
        self::assertResponseStatusCodeSame(404, 'par IRI : introuvable, jamais « interdit »');
        $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => (string) $ligneEtrangere->getId(), 'codeMotif' => 'AM04']]);
        self::assertResponseStatusCodeSame(404, 'par UUID nu : même refus');
        $this->em()->clear();
        self::assertSame(SepaLineStatus::Transmise, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligneEtrangere->getId())->getStatut(), 'rien n\'a bougé');
        self::assertSame(0, $this->em()->getRepository(RejetSepa::class)->count([]));
        self::assertNotSame($idA, (string) $etranger->getId());
    }

    public function testLaSimulationSansLigneDeRemiseVaut422(): void
    {
        [$client, $entete] = $this->adminSurA();
        $abonnement = $this->abonnementDemo();
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->findOneBy(['abonnement' => $abonnement], ['dateProgrammee' => 'ASC']);
        self::assertNotNull($echeance);
        self::assertNull($this->em()->getRepository(LigneRemiseSepa::class)->findOneBy(['referenceOrigine' => (string) $echeance->getId()]), 'témoin : aucune ligne ne porte cette échéance');

        $client->request('POST', '/api/sport/echeances/' . $echeance->getId() . '/simuler-rejet', $entete + ['json' => ['codeRetour' => 'AM04']]);

        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame(StatutEcheanceSepa::AVenir, $this->em()->getRepository(EcheanceSepa::class)->find($echeance->getId())->getStatut(), 'l\'échéance n\'a pas bougé');
        self::assertSame(0, $this->em()->getRepository(IncidentImpaye::class)->count([]));
    }

    // ---------------------------------------------------------------- état terminal de la remise

    public function testLaRemisePasseConfirmeeQuandPlusAucuneLigneNEstEnRoute(): void
    {
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $remise = $this->em()->getRepository(RemiseSepa::class)->find($remiseId);
        $lignes = $remise->getLignes()->toArray();
        self::assertGreaterThanOrEqual(2, \count($lignes));
        // Une ligne confirmée (la première), toutes les autres rejetées.
        static::getContainer()->get(ConfirmLinesHandler::class)->confirm($remise, [(string) $lignes[0]->getId()]);
        $this->em()->clear();
        self::assertSame(StatutRemiseSepa::Transmise, $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getStatut(), 'témoin : des lignes sont encore en route');

        $restantes = \array_slice($lignes, 1);
        foreach ($restantes as $i => $ligne) {
            $this->rejeter('screen', $client, $entete, $ligne);
            self::assertResponseIsSuccessful();
            $this->em()->clear();
            $statut = $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getStatut();
            self::assertSame($i === \count($restantes) - 1 ? StatutRemiseSepa::Confirmee : StatutRemiseSepa::Transmise, $statut, 'terminale dès la dernière ligne partie, pas avant');
        }
    }

    // ---------------------------------------------------------------- politique de recouvrement (défaut M5)

    public function testSansPolitiqueLAccesEstCoupeAuPremierRejet(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);

        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        $incident = $this->em()->getRepository(IncidentImpaye::class)->findOneBy([]);
        self::assertTrue($incident->isAccesBloque(), 'défaut : apres_1er_echec');
        self::assertSame('devalide', $this->droitDe($ligne)->getStatutProjection()->value);
    }

    public function testUneNouvellePolitiqueSansReglageExpliciteNaitEnApres1erEchec(): void
    {
        self::assertSame(MomentRefusAcces::Apres1erEchec, (new PolitiqueRecouvrement())->getMomentRefusAcces());
        $this->sansPolitique();
        $etab = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $politique = (new PolitiqueRecouvrement())->setEtablissement($etab);
        $this->em()->persist($politique);
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame('apres_1er_echec', $this->em()->getConnection()->fetchOne('SELECT moment_refus_acces FROM recouvrement_politique'), 'créée sans réglage : défaut de colonne ET de modèle concordent');
    }

    /** @return iterable<string, array{MomentRefusAcces}> */
    public static function explicitSettings(): iterable
    {
        yield 'après une représentation échouée' => [MomentRefusAcces::ApresRepresentationEchouee];
        yield 'après N représentations échouées' => [MomentRefusAcces::ApresNRepresentationsEchouees];
    }

    #[DataProvider('explicitSettings')]
    public function testUnReglageExpliciteAttendreEstRespecte(MomentRefusAcces $moment): void
    {
        $this->sansPolitique();
        $etab = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $this->em()->persist((new PolitiqueRecouvrement())->setEtablissement($etab)->setMomentRefusAcces($moment)->setNReprAvantBlocage(1));
        $this->em()->flush();
        $this->em()->clear();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);

        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $incident = $this->em()->getRepository(IncidentImpaye::class)->findOneBy([]);
        self::assertFalse($incident->isAccesBloque(), 'réglage explicite : on attend la représentation');
        self::assertSame('valide', $this->droitDe($ligne)->getStatutProjection()->value, 'l\'accès reste ouvert après le rejet');

        $representation = $this->em()->getRepository(RepresentationSepa::class)->findOneBy(['incident' => $incident]);
        static::getContainer()->get(MoteurRecouvrementHandler::class)->enregistrerResultatRepresentation($representation, ResultatRepresentationSepa::Echouee);
        $this->em()->clear();
        self::assertTrue($this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->isAccesBloque(), 'coupé après l\'échec de représentation');
        self::assertSame('devalide', $this->droitDe($ligne)->getStatutProjection()->value);
    }

    public function testUneExemptionDeBlocageEstRespecteeParLaVoieUnique(): void
    {
        $this->sansPolitique(); // défaut immédiat : sans l'exemption, l'accès serait coupé (témoin du test précédent)
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->find($ligne->getReferenceOrigine());
        $client->request('POST', '/api/recouvrement/exemptions/accorder', $entete + ['json' => [
            'typeRedevable' => 'sport.abonnement_fitness',
            'referenceRedevable' => (string) $echeance->getAbonnement()->getId(),
            'motif' => 'Convention 2026.',
        ]]);
        self::assertResponseIsSuccessful();

        $this->rejeter('screen', $client, $entete, $ligne);

        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame('valide', $this->droitDe($ligne)->getStatutProjection()->value, 'un redevable exempté n\'est pas coupé, même sous le défaut « dès le 1er rejet »');
        self::assertCount(1, $this->em()->getRepository(IncidentImpaye::class)->findAll(), 'l\'impayé, lui, est bien ouvert');
    }

    // ---------------------------------------------------------------- (a) paiement partiel avant le prélèvement

    public function testUnPaiementPartielAvantLePrelevementNeBloquePasLeRejet(): void
    {
        $this->sansPolitique();
        [$client, $entete, $idA, $remiseId, $factures] = $this->remiseTransmise(true, function (array $factures): void {
            // 5,00 € réglés à l'accueil AVANT le prélèvement : la collecte ne règlera que le solde restant dû.
            $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
            $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
            static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, '5.00', 'virement', 'ACCUEIL-1', $auteur);
            self::assertSame(StatutFacture::PartiellementReglee, $facture->getStatut());
        });
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $ligne = $this->ligneDeLaFacture($remiseId, $factures[0]);
        $ttc = (int) round(((float) $this->em()->getRepository(Facture::class)->find($factures[0])->getTotalTTC()) * 100);
        self::assertSame($ttc, $ligne->getMontantCentimes(), 'témoin : la ligne prélevait la facture entière');
        $regle = (float) $this->em()->getConnection()->fetchOne("SELECT montant FROM facturation_reglement WHERE facture_id = ? AND moyen = 'prelevement'", [Uuid::fromString($factures[0])->toBinary()]);
        self::assertEqualsWithDelta($ttc / 100 - 5.0, $regle, 0.001, 'témoin : la collecte a réglé le SOLDE, pas la ligne');
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[0])->getStatut());

        $reponse = $this->rejeter('screen', $client, $entete, $ligne);

        self::assertResponseIsSuccessful('un rejet légitime ne doit pas échouer fermé');
        self::assertSame('extourne_partielle', $reponse['avertissement'] ?? null, 'le paiement partiel se dit dans la réponse');
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        self::assertSame(StatutFacture::PartiellementReglee, $facture->getStatut(), 'seul le prélèvement est compensé : les 5,00 € de l\'accueil restent');
        self::assertEqualsWithDelta(5.0, (float) $this->em()->getConnection()->fetchOne('SELECT SUM(montant) FROM facturation_reglement WHERE facture_id = ?', [Uuid::fromString($factures[0])->toBinary()]), 0.001);
        self::assertSame(SepaLineStatus::Rejetee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
        self::assertSame(1, $this->compterExtournes());
        $partielle = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => 'sepa.extourne_partielle', 'cibleId' => $factures[0]]);
        self::assertNotNull($partielle, 'audit sepa.extourne_partielle');
        self::assertSame($ttc, $partielle->getValeurApres()['montantLigneCentimes']);
        self::assertSame($ttc - 500, $partielle->getValeurApres()['montantCompenseCentimes']);
        self::assertNotEmpty($partielle->getValeurApres()['reglement']);
        self::assertSame($idA, (string) $partielle->getEtablissement());
        self::assertSame('extourne_partielle', $this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->getSepaWarning(), 'l\'impayé porte le drapeau');
    }

    // ---------------------------------------------------------------- (b) ligne confirmée sans règlement, autre prélèvement non compensé

    public function testUneLigneConfirmeeSansReglementNeBloquePasLeRejetQuandUnAutrePrelevementEstNonCompense(): void
    {
        $this->sansPolitique();
        [$client, $entete, $idA, $remiseId, $factures] = $this->remiseTransmise(true, function (array $factures): void {
            // La facture est déjà réglée par un prélèvement d'une AUTRE remise (référence MANUEL) avant la confirmation.
            $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
            $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
            static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        });
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $ligne = $this->ligneDeLaFacture($remiseId, $factures[0]);
        self::assertSame(SepaLineStatus::Confirmee, $ligne->getStatut(), 'témoin : la ligne est confirmée');
        self::assertCount(1, $this->em()->getRepository(ReglementFacture::class)->findBy(['facture' => $factures[0]]), 'témoin : la confirmation n\'a produit aucun règlement (facture déjà payée)');
        $reglements = $this->compterReglements();

        $reponse = $this->rejeter('screen', $client, $entete, $ligne);

        self::assertResponseIsSuccessful('pas de 409 bloquant : l\'opérateur doit pouvoir régler le cas');
        self::assertSame('impaye_ouvert', $reponse['suiteRecouvrement']);
        self::assertSame('ligne_sans_reglement_propre', $reponse['avertissement'] ?? null, 'cas légitime : la ligne n\'a jamais produit de règlement');
        $this->em()->clear();
        self::assertSame('ligne_sans_reglement_propre', $this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->getSepaWarning());
        self::assertTrue($this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->isAccesBloque(), 'la politique d\'accès n\'est pas changée par l\'avertissement');
        self::assertSame($reglements, $this->compterReglements(), 'rien à compenser pour CETTE ligne : aucun règlement posé');
        self::assertSame(0, $this->compterExtournes());
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[0])->getStatut(), 'le prélèvement de l\'autre remise n\'est pas touché');
        self::assertSame(SepaLineStatus::Rejetee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
        $audit = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => 'sepa.extourne_non_appliquee', 'cibleId' => $factures[0]]);
        self::assertNotNull($audit, 'le cas se dit : l\'exploitant voit qu\'un prélèvement reste à régler à la main');
        self::assertSame('ligne_sans_reglement_propre', $audit->getValeurApres()['motif']);
        self::assertSame($idA, (string) $audit->getEtablissement());
    }

    // ---------------------------------------------------------------- l'échec ferme tout (extourne impossible)

    public function testUneExtourneImpossibleDefaitToutLeRejet(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(true);
        $ligne = $this->confirmerUneLigne($client, $entete, $remiseId);
        $mandat = (string) $ligne->getMandat()->getId();
        $avant = $this->instantane($mandat);
        // Le règlement dépasse le montant du prélèvement rejeté : incohérence, 422, et RIEN d'écrit (ligne, compteur, impayé).
        $this->em()->getConnection()->executeStatement('UPDATE sepa_ligne_remise SET montant_centimes = montant_centimes - 1 WHERE id = ?', [$ligne->getId()->toBinary()]);

        $this->rejeter('screen', $client, $entete, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId()));

        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame($avant, $this->instantane($mandat));
        self::assertSame(SepaLineStatus::Confirmee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
    }

    // ---------------------------------------------------------------- (b) cas dangereux : règlement rangé sous une autre référence

    public function testUnReglementRangeSousUneAutreReferenceEstSignaleCommeDivergence(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId, $factures] = $this->remiseTransmise(true);
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $ligne = $this->ligneDeLaFacture($remiseId, $factures[0]);
        // Divergence : le règlement de cette ligne existe, mais sous une autre référence que celle de la remise.
        $this->em()->getConnection()->executeStatement("UPDATE facturation_reglement SET reference = 'AUTRE' WHERE facture_id = ?", [Uuid::fromString($factures[0])->toBinary()]);
        $reglements = $this->compterReglements();

        $reponse = $this->rejeter('simulation', $client, $entete, $ligne);

        self::assertResponseIsSuccessful('pas de 409 bloquant');
        self::assertSame('reglement_sous_autre_reference', $reponse['sepaWarning'] ?? null, 'le motif DISTINCT du cas légitime, dans la réponse de la simulation');
        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[0])->getStatut(), 'rien n\'est compensé à la place de l\'exploitant');
        $audit = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => 'sepa.extourne_non_appliquee', 'cibleId' => $factures[0]]);
        self::assertSame('reglement_sous_autre_reference', $audit->getValeurApres()['motif']);
        self::assertSame('reglement_sous_autre_reference', $this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->getSepaWarning());
    }

    // ---------------------------------------------------------------- corrections de revue (sécurité et robustesse)

    public function testLaSimulationExigeAussiLeDroitDeDeclarerUnRejet(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $mandat = (string) $ligne->getMandat()->getId();
        $avant = $this->instantane($mandat);

        // `recouvrement.piloter` seul : 403, et rien n'a bougé.
        [$clientP, $enteteP] = $this->operateur([['recouvrement', 'piloter'], ['sport', 'lire']]);
        $clientP->request('POST', '/api/sport/echeances/' . $ligne->getReferenceOrigine() . '/simuler-rejet', $enteteP + ['json' => ['codeRetour' => 'AM04']]);
        self::assertResponseStatusCodeSame(403);
        $this->em()->clear();
        self::assertSame($avant, $this->instantane($mandat), 'un refus n\'écrit rien');
        self::assertSame(SepaLineStatus::Transmise, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());

        // Avec les deux droits : la simulation passe.
        [$clientD, $enteteD] = $this->operateur([['recouvrement', 'piloter'], ['sepa', 'declarer_rejet'], ['sport', 'lire']]);
        $clientD->request('POST', '/api/sport/echeances/' . $ligne->getReferenceOrigine() . '/simuler-rejet', $enteteD + ['json' => ['codeRetour' => 'AM04']]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(SepaLineStatus::Rejetee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
    }

    public function testUneLigneInexistanteEtUneLigneEtrangereRendentLaMemeReponse(): void
    {
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $etranger = $this->ligneEtrangere($ligne);

        $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => Uuid::v4()->toRfc4122(), 'codeMotif' => 'AM04']]);
        $inexistante = [$client->getResponse()->getStatusCode(), $client->getResponse()->toArray(false)['detail'] ?? $client->getResponse()->toArray(false)['description'] ?? null];
        $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => (string) $etranger->getId(), 'codeMotif' => 'AM04']]);
        $etrangere = [$client->getResponse()->getStatusCode(), $client->getResponse()->toArray(false)['detail'] ?? $client->getResponse()->toArray(false)['description'] ?? null];

        self::assertSame(404, $inexistante[0]);
        self::assertSame($inexistante, $etrangere, 'aucun oracle d\'existence : même code, même message');
        self::assertSame('Ligne de remise introuvable.', $etrangere[1]);

        $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => 'pas-un-uuid', 'codeMotif' => 'AM04']]);
        self::assertResponseStatusCodeSame(422, 'le 422 reste réservé à un identifiant syntaxiquement invalide');
    }

    /** @return iterable<string, array{string, string}> */
    public static function badDates(): iterable
    {
        foreach (['screen', 'simulation'] as $canal) {
            yield $canal . ' : jour inexistant' => [$canal, '2026-02-30'];
            yield $canal . ' : format relatif' => [$canal, '+1 year'];
            yield $canal . ' : n\'importe quoi' => [$canal, 'demain matin'];
            yield $canal . ' : postérieure à aujourd\'hui' => [$canal, 'tomorrow'];
            yield $canal . ' : antérieure au dépôt de la remise' => [$canal, 'yesterday'];
        }
    }

    #[DataProvider('badDates')]
    public function testUneDateDeRejetInvalideOuHorsBornesVaut422(string $canal, string $date): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        if ('tomorrow' === $date || 'yesterday' === $date) {
            $date = (new \DateTimeImmutable($date))->format('Y-m-d');
        }
        $mandat = (string) $ligne->getMandat()->getId();
        $avant = $this->instantane($mandat);

        if ('screen' === $canal) {
            $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => (string) $ligne->getId(), 'codeMotif' => 'AM04', 'dateRejet' => $date]]);
        } else {
            $client->request('POST', '/api/sport/echeances/' . $ligne->getReferenceOrigine() . '/simuler-rejet', $entete + ['json' => ['codeRetour' => 'AM04', 'dateRejet' => $date]]);
        }

        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame($avant, $this->instantane($mandat));
        self::assertSame(SepaLineStatus::Transmise, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
    }

    public function testUnImpayeOuvertDansUnAutreEtablissementNeBloquePasCeluiDuTenantCourant(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->find($ligne->getReferenceOrigine());
        $etabB = $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_B_NOM]);
        // Même couple (origine, redevable) chez un AUTRE établissement, non soldé.
        $autre = (new IncidentImpaye())->setEtablissement($etabB)->setTypeRedevable('sport.abonnement_fitness')
            ->setReferenceRedevable((string) $echeance->getAbonnement()->getId())->setReferenceEcheanceOrigine((string) $ligne->getReferenceOrigine())
            ->setMontantCentimes(1000)->setDateRejet(new \DateTimeImmutable('today'))->setMotifBancaire('AM04');
        $this->em()->persist($autre);
        $this->em()->flush();

        $reponse = $this->rejeter('screen', $client, $entete, $ligne);

        self::assertResponseIsSuccessful();
        self::assertSame('impaye_ouvert', $reponse['suiteRecouvrement'], 'l\'impayé d\'un autre tenant ne fait pas obstacle');
        $this->em()->clear();
        $siens = $this->em()->getRepository(IncidentImpaye::class)->createQueryBuilder('i')
            ->andWhere('IDENTITY(i.etablissement) = :e')->setParameter('e', $this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM])->getId(), 'uuid')
            ->getQuery()->getResult();
        self::assertCount(1, $siens);
    }

    public function testUneLigneRejeteeSansRejetEnregistreVaut409EtNeFabriqueRien(): void
    {
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        $this->em()->getConnection()->executeStatement("UPDATE sepa_ligne_remise SET statut = 'rejetee' WHERE id = ?", [$ligne->getId()->toBinary()]);
        $this->em()->clear();

        $this->rejeter('screen', $client, $entete, $ligne);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM sepa_rejet'));
    }

    public function testToutesLesLignesRejeteesLaRemisePasseConfirmeeSansEncaissementFantome(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(true);
        $lignes = $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getLignes()->toArray();
        $reglements = $this->compterReglements();
        $encaissements = $this->compterEncaissements();

        foreach ($lignes as $ligne) {
            $this->rejeter('screen', $client, $entete, $ligne);
            self::assertResponseIsSuccessful();
        }

        $this->em()->clear();
        self::assertSame(StatutRemiseSepa::Confirmee, $this->em()->getRepository(RemiseSepa::class)->find($remiseId)->getStatut(), 'état terminal');
        self::assertSame($reglements, $this->compterReglements(), 'aucun encaissement fantôme');
        self::assertSame($encaissements, $this->compterEncaissements());
        self::assertSame(0, $this->compterExtournes(), 'rien n\'était encaissé : rien à extourner');
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM sepa_mandat WHERE nb_collectes_reussies <> 0'));
        self::assertSame(\count($lignes), (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM sepa_ligne_remise WHERE statut = 'rejetee'"));
    }

    public function testLaSimulationSansImpayeARecouvrerRendUnSuccesAvecAvertissement(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        $ligne = $this->premiereLigne($remiseId);
        // Échéance annulée par l'exploitant après le dépôt : la banque rejette quand même, mais personne n'est plus à recouvrer.
        $this->em()->getConnection()->executeStatement("UPDATE sport_echeance_sepa SET statut = 'annulee' WHERE id = ?", [Uuid::fromString((string) $ligne->getReferenceOrigine())->toBinary()]);
        $this->em()->clear();

        $reponse = $this->rejeter('simulation', $client, $entete, $ligne);

        self::assertResponseStatusCodeSame(200, 'le rejet est commité : pas un code d\'erreur');
        self::assertSame('rejet_applique_sans_impaye', $reponse['avertissement']);
        self::assertSame(SepaLineStatus::Rejetee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());
    }

    public function testUnRejetAvantLaDatePrelevementEstAppliqueEtUnRejeuNeVautJamais422(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId] = $this->remiseTransmise(false);
        // Prélèvement dans 3 jours : la banque rejette AVANT (IBAN invalide, mandat refusé, pain.002 RJCT).
        $this->em()->getConnection()->executeStatement('UPDATE sepa_remise SET date_collecte = ? WHERE id = ?', [(new \DateTimeImmutable('+3 days'))->format('Y-m-d'), Uuid::fromString($remiseId)->toBinary()]);
        $this->em()->clear();
        $ligne = $this->premiereLigne($remiseId);

        $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful('rejet daté d\'aujourd\'hui, prélèvement à J+3 : appliqué');
        $this->em()->clear();
        self::assertSame(SepaLineStatus::Rejetee, $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId())->getStatut());

        // Un rejeu ne rend jamais 422 : même avec une date qui serait refusée à la première application.
        $client->request('POST', '/api/rejet_sepas', $entete + ['json' => ['ligne' => (string) $ligne->getId(), 'codeMotif' => 'AM04', 'dateRejet' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d')]]);
        self::assertResponseIsSuccessful();
        self::assertSame('deja_applique', $client->getResponse()->toArray()['suiteRecouvrement']);
    }

    public function testLAvertissementSurUnImpayeDejaOuvertNEstPasEfface(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId, $factures] = $this->remiseTransmise(true, function (array $factures): void {
            $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
            $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
            static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        });
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => []]);
        $this->em()->clear();
        $premiere = $this->ligneDeLaFacture($remiseId, $factures[0]);
        // Une seconde ligne, même échéance d'origine, dans une autre remise partie : son rejet n'a aucun avertissement à poser.
        $mandat = $this->em()->getRepository(MandatSepa::class)->find($premiere->getMandat()->getId());
        $remise2 = (new RemiseSepa())->setEtablissement($this->em()->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]))
            ->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(StatutRemiseSepa::Transmise);
        $seconde = (new LigneRemiseSepa())->setMandat($mandat)->setMontantCentimes($premiere->getMontantCentimes())->setEndToEndId('E2E-SECONDE')
            ->setLibelle('x')->setReferenceOrigine($premiere->getReferenceOrigine())->setStatut(SepaLineStatus::Transmise);
        $remise2->addLigne($seconde);
        $this->em()->persist($remise2);
        $this->em()->flush();

        $this->rejeter('screen', $client, $entete, $premiere);
        self::assertResponseIsSuccessful();
        self::assertSame('ligne_sans_reglement_propre', $this->em()->getRepository(IncidentImpaye::class)->findOneBy([])->getSepaWarning(), 'témoin : le premier rejet pose l\'avertissement');

        // L'échéance rouverte (le port la rejetterait sinon « sans redevable ») : le second rejet atteint bien l'impayé ouvert.
        $this->em()->getConnection()->executeStatement("UPDATE sport_echeance_sepa SET statut = 'prelevee' WHERE id = ?", [Uuid::fromString((string) $premiere->getReferenceOrigine())->toBinary()]);
        $this->em()->clear();
        $reponse = $this->rejeter('screen', $client, $entete, $seconde);
        self::assertResponseIsSuccessful();
        self::assertSame('impaye_deja_ouvert', $reponse['suiteRecouvrement'], 'témoin : le second rejet retombe sur le même impayé');
        $this->em()->clear();
        $incidents = $this->em()->getRepository(IncidentImpaye::class)->findAll();
        self::assertCount(1, $incidents);
        self::assertSame('ligne_sans_reglement_propre', $incidents[0]->getSepaWarning(), 'un rejet sans avertissement n\'efface pas celui du premier');
    }

    public function testLAvertissementEstPersisteSurLeRejetRelEnGetEtRenduAuRejeuSansImpaye(): void
    {
        $this->sansPolitique();
        [$client, $entete, , $remiseId, $factures] = $this->remiseTransmise(true, function (array $factures): void {
            $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
            $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
            static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        });
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => []]);
        $this->em()->clear();
        $ligne = $this->ligneDeLaFacture($remiseId, $factures[0]);
        $reponse = $this->rejeter('screen', $client, $entete, $ligne);
        self::assertSame('ligne_sans_reglement_propre', $reponse['avertissement']);

        // Relu en GET : il ne vit plus seulement dans la réponse du POST.
        $client->request('GET', '/api/rejet_sepas/' . $reponse['id'], $entete);
        self::assertResponseIsSuccessful();
        self::assertSame('ligne_sans_reglement_propre', $client->getResponse()->toArray()['avertissement']);

        // Rejeu sans impayé (cas NO_DEBTOR simulé : l'impayé n'existe plus) : l'avertissement vient du rejet.
        $db = $this->em()->getConnection();
        $db->executeStatement('DELETE FROM recouvrement_representation');
        $db->executeStatement('DELETE FROM recouvrement_incident_impaye');
        $this->em()->clear();
        $rejeu = $this->rejeter('screen', $client, $entete, $ligne);
        self::assertResponseIsSuccessful();
        self::assertSame('deja_applique', $rejeu['suiteRecouvrement']);
        self::assertSame('ligne_sans_reglement_propre', $rejeu['avertissement'], 'rendu depuis le RejetSepa, pas depuis l\'impayé');
    }

    // ---------------------------------------------------------------- montage

    /**
     * @param (\Closure(list<string>): void)|null $avantValidation
     *
     * @return array{0: \ApiPlatform\Symfony\Bundle\Test\Client, 1: array<string, mixed>, 2: string, 3: string, 4: list<string>} client, entête, établissement A, remise, factures
     */
    private function remiseTransmise(bool $avecFactures, ?\Closure $avantValidation = null): array
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $avecFactures ? $this->facturerLesLignes($remise) : [];
        if ($avecFactures) {
            self::assertGreaterThanOrEqual(2, \count($factures), 'témoin : au moins deux factures dans la remise');
        }
        if (null !== $avantValidation) {
            $avantValidation($factures);
        }
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        return [$client, $entete, $idA, $id, $factures];
    }

    /**
     * @param \ApiPlatform\Symfony\Bundle\Test\Client $client
     * @param array<string, mixed>                    $entete
     *
     * @return array<string, mixed>
     */
    private function rejeter(string $channel, object $client, array $entete, LigneRemiseSepa $ligne): array
    {
        if ('screen' === $channel) {
            $client->request('POST', '/api/rejet_sepas', $entete + ['json' => [
                'ligne' => '/api/ligne_remise_sepas/' . $ligne->getId(),
                'codeMotif' => 'AM04',
                'libelleMotif' => 'Fonds insuffisants',
                'dateRejet' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            ]]);
        } else {
            $client->request('POST', '/api/sport/echeances/' . $ligne->getReferenceOrigine() . '/simuler-rejet', $entete + ['json' => [
                'codeRetour' => 'AM04',
                'libelleRetour' => 'Fonds insuffisants',
                'dateRejet' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            ]]);
        }

        return 200 <= $client->getResponse()->getStatusCode() && $client->getResponse()->getStatusCode() < 300 ? $client->getResponse()->toArray() : [];
    }

    /** Mêmes assertions pour les deux voies : échéance rejetée, impayé, accès, rejet, ligne. */
    private function assertEffetsCommuns(object $client, array $entete, LigneRemiseSepa $ligne, array $reponse, string $channel): void
    {
        $relue = $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId());
        self::assertSame(SepaLineStatus::Rejetee, $relue->getStatut());
        self::assertNotNull($relue->getRejeteeLe());
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->find($ligne->getReferenceOrigine());
        self::assertSame(StatutEcheanceSepa::Rejetee, $echeance->getStatut(), 'échéance rejetée');
        self::assertSame('impaye', $echeance->getAbonnement()->getStatut()->value, 'Membership.statut = Impayé');
        self::assertSame('devalide', $this->droitDe($ligne)->getStatutProjection()->value, 'DroitAcces dévalidé');

        $incidents = $this->em()->getRepository(IncidentImpaye::class)->findAll();
        self::assertCount(1, $incidents, '1 incident');
        self::assertSame('AM04', $incidents[0]->getMotifBancaire(), 'avec le motif bancaire');
        self::assertSame('Fonds insuffisants', $incidents[0]->getLibelleMotifBancaire());
        self::assertSame('sport.abonnement_fitness', $incidents[0]->getTypeRedevable(), 'le redevable est celui que la verticale désigne (et dont l\'accès se coupe)');
        self::assertTrue($incidents[0]->isAccesBloque());
        self::assertSame($ligne->getMontantCentimes(), $incidents[0]->getMontantCentimes());
        self::assertSame((string) $ligne->getReferenceOrigine(), $incidents[0]->getReferenceEcheanceOrigine());
        $rejets = $this->em()->getRepository(RejetSepa::class)->findAll();
        self::assertCount(1, $rejets, '1 RejetSepa');
        self::assertSame($ligne->getEndToEndId(), $rejets[0]->getEndToEndId());
        self::assertSame($rejets[0]->getId()->toRfc4122(), $incidents[0]->getRejetOrigine()?->getId()->toRfc4122(), 'l\'impayé garde le rejet qui l\'a causé');
        if ('simulation' === $channel) {
            self::assertSame($incidents[0]->getId()->toRfc4122(), $reponse['id'] ?? null);
        } else {
            self::assertSame('impaye_ouvert', $reponse['suiteRecouvrement'] ?? null);
        }

        // ClientCardsAdapter : la carte du client apparaît « blocked ».
        $clientId = (string) $relue->getMandat()->getClient()->getId();
        // Le droit de démonstration n'a pas de porteur : on le rattache au client du mandat pour lire sa carte.
        $this->em()->getConnection()->executeStatement('UPDATE acces_droit_acces SET holder_id = ? WHERE id = ?', [Uuid::fromString($clientId)->toBinary(), $this->droitDe($ligne)->getId()->toBinary()]);
        $client->request('GET', '/api/clients/' . $clientId . '/cartes', $entete);
        self::assertResponseIsSuccessful();
        $etats = array_column($client->getResponse()->toArray(), 'state');
        self::assertContains('blocked', $etats, 'ClientCardsAdapter : la carte est bloquée');
    }

    /**
     * Un opérateur de A qui n'a QUE ces permissions.
     *
     * @param list<array{0: string, 1: string}> $permissions couples module/action
     *
     * @return array{0: \ApiPlatform\Symfony\Bundle\Test\Client, 1: array<string, mixed>}
     */
    private function operateur(array $permissions): array
    {
        $em = $this->em();
        $etab = $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $suffixe = bin2hex(random_bytes(4));
        $role = (new \App\Securite\Entity\Role())->setNom('Opérateur rejet ' . $suffixe);
        foreach ($permissions as [$module, $action]) {
            $permission = $em->getRepository(\App\Securite\Entity\Permission::class)->findOneBy(['module' => $module, 'action' => $action]);
            self::assertNotNull($permission, sprintf('permission %s.%s introuvable', $module, $action));
            $role->addPermission($permission);
        }
        $em->persist($role);
        $email = 'operateur.' . $suffixe . '@itcotation.com';
        $utilisateur = (new Utilisateur())->setEmail($email)->setNom('Opérateur ' . $suffixe)->setActif(true);
        $utilisateur->setMotDePasse(static::getContainer()->get(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class)->hashPassword($utilisateur, 'Operateur#2026'));
        $em->persist($utilisateur);
        $em->persist((new \App\Securite\Entity\Affectation())->setUtilisateur($utilisateur)->setRole($role)->setEtablissement($etab));
        $em->flush();

        $client = static::createClient();
        $client->disableReboot();
        $entete = ['auth_bearer' => $this->jeton($client, $email, 'Operateur#2026'), 'headers' => [\App\Securite\Service\ContexteEtablissement::HEADER => (string) $etab->getId()]];

        return [$client, $entete];
    }

    /** Une ligne d'un autre tenant (autre groupe), pour comparer ce que voit l'appelant. */
    private function ligneEtrangere(LigneRemiseSepa $modele): LigneRemiseSepa
    {
        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (oracle)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (oracle)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (oracle)')->setRegion($region)->setActif(true);
        $mandat = $this->em()->getRepository(MandatSepa::class)->find($modele->getMandat()->getId());
        $remise = (new RemiseSepa())->setEtablissement($etranger)->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(StatutRemiseSepa::Transmise);
        $ligne = (new LigneRemiseSepa())->setMandat($mandat)->setMontantCentimes(1000)->setEndToEndId('E2E-ORACLE')->setLibelle('x')->setReferenceOrigine('ref-oracle')->setStatut(SepaLineStatus::Transmise);
        $remise->addLigne($ligne);
        foreach ([$groupe, $region, $etranger, $remise] as $o) {
            $this->em()->persist($o);
        }
        $this->em()->flush();

        return $ligne;
    }

    private function droitDe(LigneRemiseSepa $ligne): \App\Acces\Entity\DroitAcces
    {
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->find($ligne->getReferenceOrigine());
        $statut = $this->em()->getRepository(StatutAccesFitness::class)->findOneBy(['abonnement' => $echeance->getAbonnement()]);
        self::assertNotNull($statut?->getDroitAcces(), 'témoin : le contrat porte un droit d\'accès');

        return $statut->getDroitAcces();
    }

    private function sansPolitique(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM recouvrement_politique');
        $this->em()->clear();
    }

    private function premiereLigne(string $remiseId): LigneRemiseSepa
    {
        $remise = $this->em()->getRepository(RemiseSepa::class)->find($remiseId);

        return $remise->getLignes()->first();
    }

    /**
     * Confirme UNE seule ligne (la première), après avoir remis les compteurs à zéro : le mandat de cette ligne compte alors
     * exactement une collecte réussie, quel que soit le nombre de lignes qu'il porte dans la remise.
     *
     * @param \ApiPlatform\Symfony\Bundle\Test\Client $client
     * @param array<string, mixed>                    $entete
     */
    private function confirmerUneLigne(object $client, array $entete, string $remiseId): LigneRemiseSepa
    {
        $this->em()->getConnection()->executeStatement('UPDATE sepa_mandat SET nb_collectes_reussies = 0');
        $ligne = $this->premiereLigne($remiseId);
        $client->request('POST', '/api/sepa/remises/' . $remiseId . '/confirmer', $entete + ['json' => ['lignes' => [(string) $ligne->getId()]]]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $ligne = $this->em()->getRepository(LigneRemiseSepa::class)->find($ligne->getId());
        self::assertSame(SepaLineStatus::Confirmee, $ligne->getStatut(), 'témoin : la ligne est confirmée');

        return $ligne;
    }

    private function ligneDeLaFacture(string $remiseId, string $idFacture): LigneRemiseSepa
    {
        $origine = (string) $this->em()->getConnection()->fetchOne('SELECT origin_reference FROM billing_installment_invoice WHERE invoice_id = ?', [Uuid::fromString($idFacture)->toBinary()]);
        $ligne = $this->em()->getRepository(LigneRemiseSepa::class)->findOneBy(['referenceOrigine' => $origine]);
        self::assertNotNull($ligne);
        self::assertSame($remiseId, (string) $ligne->getRemise()->getId());

        return $ligne;
    }

    private function factureDeLaLigne(LigneRemiseSepa $ligne): string
    {
        return Uuid::fromBinary((string) $this->em()->getConnection()->fetchOne(
            'SELECT invoice_id FROM billing_installment_invoice WHERE origin_reference = ?',
            [$ligne->getReferenceOrigine()],
        ))->toRfc4122();
    }

    private function compteur(string $mandatId): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT nb_collectes_reussies FROM sepa_mandat WHERE id = ?', [Uuid::fromString($mandatId)->toBinary()]);
    }

    private function compterReglements(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM facturation_reglement');
    }

    private function compterExtournes(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM compta_ecriture_comptable WHERE piece_extourne_de_id IS NOT NULL');
    }

    /** @return array<string, int> tout ce qu'un rejeu ne doit pas faire bouger */
    private function instantane(string $mandatId): array
    {
        $db = $this->em()->getConnection();

        return [
            'rejets' => (int) $db->fetchOne('SELECT COUNT(*) FROM sepa_rejet'),
            'incidents' => (int) $db->fetchOne('SELECT COUNT(*) FROM recouvrement_incident_impaye'),
            'reglements' => $this->compterReglements(),
            'extournes' => $this->compterExtournes(),
            'encaissements' => $this->compterEncaissements(),
            'compteur' => $this->compteur($mandatId),
            'audits' => (int) $db->fetchOne("SELECT COUNT(*) FROM audit_entree WHERE action LIKE 'sepa.%'"),
            'representations' => (int) $db->fetchOne('SELECT COUNT(*) FROM recouvrement_representation'),
        ];
    }
}
