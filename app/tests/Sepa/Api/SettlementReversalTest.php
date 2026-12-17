<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Audit\Entity\EntreeAudit;
use App\Compta\Entity\EcritureComptable;
use App\Compta\Entity\LettrageEcriture;
use App\Compta\Entity\PeriodeComptable;
use App\DataFixtures\SocleFixtures;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Facturation\Nf525\ScellementFactureHandler;
use App\Facturation\Service\ReglementFactureHandler;
use App\Facturation\Service\SettlementReversalHandler;
use App\Organisation\Entity\Etablissement;
use App\Recouvrement\Entity\IncidentImpaye;
use App\Recouvrement\Enum\CanalResolutionImpaye;
use App\Recouvrement\Service\MoteurRecouvrementHandler;
use App\Recouvrement\Service\ResolutionImpayeHandler;
use App\Securite\Entity\Utilisateur;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Event\InstalmentDebitRejectedEvent;
use App\Tests\Sepa\BatchScenarioTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Étape 9 du raccordement (plan sepa-raccordement-bancaire) : le rejet d'un prélèvement DÉJÀ encaissé rouvre la facture par
 * un règlement négatif et une extourne de l'encaissement, sans toucher à la chaîne NF525 de la facture (U-3), et la
 * régularisation à l'accueil la solde et la lettre. L'émetteur de l'événement (`RejectionApplier`) vient à l'étape 10 : ici
 * le test dispatche lui-même `InstalmentDebitRejectedEvent`.
 */
final class SettlementReversalTest extends BatchScenarioTestCase
{
    public function testRejetApresConfirmationRouvreLaFactureSansToucherSonEmpreinte(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $avant = $this->em()->getRepository(Facture::class)->find($f);
        $empreinte = $avant->getEmpreinte();
        $signature = $avant->getSignature();
        $ttc = $avant->getTotalTTC();
        self::assertNotSame('', $empreinte, 'témoin : la facture est scellée');
        self::assertSame(StatutFacture::Payee, $avant->getStatut(), 'témoin : payée par le prélèvement confirmé');
        self::assertSame([], $this->anomaliesDeChaine(), 'témoin : la chaîne est entière avant le rejet');
        $encaissements = $this->compterEncaissements();

        $this->rejeter($f, $reference, $idA);

        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        self::assertSame(StatutFacture::EnAttentePaiement, $facture->getStatut());
        self::assertSame($ttc, $facture->getSoldeDu(), 'le solde dû redevient le TTC');
        $reglements = $this->reglementsDe($f);
        self::assertCount(2, $reglements);
        [$positif, $negatif] = $reglements;
        self::assertSame($ttc, $positif->getMontant());
        self::assertSame('-' . $ttc, $negatif->getMontant());
        self::assertSame('0.00', $facture->getMontantRegle(), 'les deux règlements somment à zéro');
        self::assertSame('prelevement', $negatif->getMoyen());
        self::assertSame($positif->getEcritureEncaissement()->getId()->toRfc4122(), $negatif->getEcritureEncaissement()->getPieceExtourneDe()?->getId()->toRfc4122(), 'extourne liée à l\'encaissement d\'origine');
        self::assertSame('EXT', $negatif->getEcritureEncaissement()->getJournal()->getCode());
        self::assertTrue($negatif->getEcritureEncaissement()->estScellee());
        self::assertSame($encaissements, $this->compterEncaissements(), 'aucun nouvel encaissement : une extourne');

        // Empreinte NF525 de la facture : inchangée, et la chaîne reste vérifiable.
        self::assertSame($empreinte, $facture->getEmpreinte());
        self::assertSame($signature, $facture->getSignature());
        self::assertSame([], $this->anomaliesDeChaine());
        // Les autres factures de la remise ne bougent pas.
        foreach (array_slice($factures, 1) as $autre) {
            self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($autre)->getStatut());
            self::assertCount(1, $this->reglementsDe($autre));
        }
    }

    public function testRegularisationALAccueilSoldeLaFactureEtLaLettreSans409(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $origine = $this->origineDe($f);
        $this->rejeter($f, $reference, $idA);

        // Le rejet ouvre l'impayé : l'incident est relié à la facture (étape 9), sans quoi rien ne se solderait.
        $this->em()->clear();
        $etab = $this->em()->getRepository(Etablissement::class)->find($idA);
        $centimes = (int) round(((float) $this->em()->getRepository(Facture::class)->find($f)->getTotalTTC()) * 100);
        $incident = static::getContainer()->get(MoteurRecouvrementHandler::class)->detecterRejet(
            $etab, 'crm.client', Uuid::v4()->toRfc4122(), $centimes, new \DateTimeImmutable('today'), 'AM04', 'Provision insuffisante', $origine,
        );
        $this->em()->clear();
        $incident = $this->em()->getRepository(IncidentImpaye::class)->find($incident->getId());
        self::assertSame($f, (string) $incident->getFactureOrigineRef(), 'l\'incident est relié à la facture d\'échéance');

        $encaissements = $this->compterEncaissements();
        $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        static::getContainer()->get(ResolutionImpayeHandler::class)->resoudre($incident, CanalResolutionImpaye::Virement, 'virement', new \DateTimeImmutable('today'), 'VIR-ACCUEIL', $auteur);

        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        self::assertSame(StatutFacture::Payee, $facture->getStatut());
        self::assertSame('0.00', $facture->getSoldeDu());
        $reglements = $this->reglementsDe($f);
        self::assertCount(3, $reglements, 'prélèvement, son règlement négatif, puis le règlement de l\'accueil');
        self::assertSame($facture->getTotalTTC(), $facture->getMontantRegle());
        self::assertSame($encaissements + 1, $this->compterEncaissements(), 'un seul nouvel encaissement (pas d\'encaissement sans pièce)');

        // Les trois règlements se distinguent par leur rôle (la date, à la seconde, ne les ordonne pas toujours).
        [$origine0, $negatif, $accueil] = $this->parRole($reglements);
        $codeNouveau = $accueil->getReconciliationCode();
        self::assertNotNull($codeNouveau, 'le règlement de l\'accueil est lettré');
        self::assertSame($codeNouveau, $negatif->getReconciliationCode(), 'l\'extourne est lettrée avec lui');
        self::assertNotSame($codeNouveau, $origine0->getReconciliationCode(), 'le premier lettrage (facture + encaissement d\'origine) est conservé');
        self::assertNotNull($origine0->getReconciliationCode());
        $lignes = [$facture->getLigneEcritureClient()];
        foreach ($reglements as $r) {
            foreach ($r->getEcritureEncaissement()->getLignes() as $l) {
                if ($l->getCompte()?->getId()->equals($facture->getLigneEcritureClient()->getCompte()->getId())) {
                    $lignes[] = $l;
                }
            }
        }
        self::assertCount(4, $lignes);
        foreach ($lignes as $ligne) {
            self::assertNotNull($this->em()->getRepository(LettrageEcriture::class)->findOneBy(['ligne' => $ligne->getId()]), 'toute ligne 411 de la facture est lettrée');
        }
        self::assertSame([], $this->anomaliesDeChaine());
    }

    /**
     * Étape 10, point (b) : une référence qui ne retrouve aucun règlement alors que la facture porte un prélèvement non compensé
     * d'une AUTRE remise ne bloque plus en 409 (échec fermé en boucle d'un rejet légitime). Rien n'est écrit, et le cas se DIT.
     */
    public function testUneAutreReferenceNonCompenseeNeBloquePasLeRejetEtSeTrace(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        [$f, $g] = $factures;
        $reglements = $this->compterReglements();
        $extournes = $this->compterExtournes();

        $this->rejeter($f, 'AUTRE-REMISE', $idA); // ne lève pas
        // Même traitement quand le règlement n'a AUCUNE référence.
        $this->em()->getConnection()->executeStatement('UPDATE facturation_reglement SET reference = NULL WHERE facture_id = ?', [Uuid::fromString($g)->toBinary()]);
        $this->em()->clear();
        $this->rejeter($g, $reference, $idA);

        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements(), 'rien à compenser pour cette référence : aucun règlement posé');
        self::assertSame($extournes, $this->compterExtournes());
        foreach ([$f, $g] as $x) {
            self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($x)->getStatut());
            $audit = $this->auditCible('sepa.extourne_non_appliquee', $x);
            self::assertNotNull($audit, 'le rejet consommé sans extourne se voit dans l\'audit');
            self::assertSame('reglement_sous_autre_reference', $audit['motif'], 'sans audit de confirmation de cette référence : le cas dangereux, pas le légitime');
        }
    }

    public function testUnMontantDeRejetDifferentDuReglementEstRefuseEn422(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $reglements = $this->compterReglements();
        $extournes = $this->compterExtournes();

        try {
            $this->rejeter($f, $reference, $idA, $this->ttcCentimes($f) - 1);
            self::fail('montant différent : 422');
        } catch (UnprocessableEntityHttpException) {
        }

        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame($extournes, $this->compterExtournes());
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
    }

    public function testUnEncaissementDejaExtourneHorsSepaRecoitSonReglementNegatifSansSecondeExtourne(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        [$factures, $reference] = $this->remiseConfirmee();
        $f = $factures[0];
        $encaissement = (string) Uuid::fromBinary($this->em()->getConnection()->fetchOne('SELECT ecriture_encaissement_id FROM facturation_reglement WHERE facture_id = ?', [Uuid::fromString($f)->toBinary()]));
        $extournesAvant = $this->compterExtournes();
        $client->request('POST', '/api/compta/ecritures/' . $encaissement . '/extourne', $entete);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame($extournesAvant + 1, $this->compterExtournes(), 'témoin : une extourne HTTP, sans règlement négatif');
        self::assertCount(1, $this->reglementsDe($f));

        $this->rejeter($f, $reference, $idA);

        $this->em()->clear();
        self::assertSame($extournesAvant + 1, $this->compterExtournes(), 'aucune seconde extourne au grand livre');
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        self::assertSame(StatutFacture::EnAttentePaiement, $facture->getStatut());
        self::assertSame($facture->getTotalTTC(), $facture->getSoldeDu());
        [$positif, $negatif] = $this->reglementsDe($f);
        self::assertSame($positif->getEcritureEncaissement()->getId()->toRfc4122(), $negatif->getEcritureEncaissement()->getPieceExtourneDe()->getId()->toRfc4122(), 'rattaché à l\'extourne existante');
        self::assertSame(['motif' => 'extourne_existante'], $this->auditCible('sepa.extourne_reprise', $f));
        // Rejoué : compensé, rien de plus.
        $this->rejeter($f, $reference, $idA);
        $this->em()->clear();
        self::assertCount(2, $this->reglementsDe($f));
        self::assertSame($extournesAvant + 1, $this->compterExtournes());
    }

    public function testLeHandlerRefuseUneFactureDUnAutreEtablissementAvantToutVerrouEtNeResoutPasLAuteurSansRegle(): void
    {
        [$factures, $reference] = $this->remiseConfirmee();
        $f = $factures[0];
        $etranger = $this->etablissementEtranger();
        $handler = static::getContainer()->get(SettlementReversalHandler::class);
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        $auteur = static fn (): Utilisateur => self::fail('l\'auteur ne se résout que pour un règlement à compenser');
        $reglements = $this->compterReglements();

        try {
            $handler->reverse($facture, $etranger->getId(), $reference, $this->ttcCentimes($f), $auteur);
            self::fail('établissement attendu différent : 409');
        } catch (ConflictHttpException) {
        }
        self::assertSame($reglements, $this->compterReglements());

        // Rien à compenser (référence déjà compensée) : l'auteur n'est pas résolu.
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        $idA = (string) $facture->getEtablissement()->getId();
        $systeme = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        self::assertNotNull($handler->reverse($facture, Uuid::fromString($idA), $reference, $this->ttcCentimes($f), $systeme)->negative);
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        $rejeu = $handler->reverse($facture, Uuid::fromString($idA), $reference, $this->ttcCentimes($f), $auteur);
        self::assertSame('deja_compense', $rejeu->skipReason);
    }

    public function testLEvenementRefuseCeQuiNEntrePasDansUnLibelleScelle(): void
    {
        $etab = Uuid::v4();
        $date = new \DateTimeImmutable('today');
        new InstalmentDebitRejectedEvent('ORIG', 'REF', "E2E-1 /:().,'+?-", 100, $date, $etab); // témoin : le jeu SEPA passe
        $invalides = [
            ['', 'REF', 'E2E-1'],
            [str_repeat('a', 65), 'REF', 'E2E-1'],
            ['ORIG', '', 'E2E-1'],
            ['ORIG', str_repeat('a', 65), 'E2E-1'],
            ['ORIG', 'REF', ''],
            ['ORIG', 'REF', str_repeat('E', 36)],
            ['ORIG', 'REF', "E2E\n<script>"],
            ['ORIG', 'REF', 'E2E_1'],
        ];
        foreach ($invalides as [$origine, $transmission, $e2e]) {
            try {
                new InstalmentDebitRejectedEvent($origine, $transmission, $e2e, 100, $date, $etab);
                self::fail('événement invalide accepté : ' . json_encode([$origine, $transmission, $e2e]));
            } catch (\InvalidArgumentException) {
            }
        }
        try {
            new InstalmentDebitRejectedEvent('ORIG', 'REF', 'E2E-1', 0, $date, $etab);
            self::fail('montant nul accepté');
        } catch (\InvalidArgumentException) {
        }
        // Le handler tient la même ligne pour un identifiant qui lui serait passé directement.
        [$factures, $reference] = $this->remiseConfirmee();
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        $this->expectException(\InvalidArgumentException::class);
        static::getContainer()->get(SettlementReversalHandler::class)->reverse($facture, $facture->getEtablissement()->getId(), $reference, 100, static fn (): Utilisateur => self::fail(), "x\ny");
    }

    public function testDeuxIncidentsSurLaMemeFactureEtUnMontantAuDessusDuSoldeNeFontPasEchouerLaResolution(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        [$f, $g] = $factures;
        $this->rejeter($f, $reference, $idA);
        $this->rejeter($g, $reference, $idA);
        $ttc = $this->ttcCentimes($f);

        // (1) Deux incidents sur la même échéance (représentation) : le second trouve la facture déjà soldée.
        $premier = $this->ouvrirIncident($f, $idA, $ttc);
        $second = $this->ouvrirIncident($f, $idA, $ttc);
        $encaissements = $this->compterEncaissements();
        $this->resoudre($premier, 'VIR-1');
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        self::assertSame($encaissements + 1, $this->compterEncaissements());
        $reglements = $this->compterReglements();
        $second = $this->em()->getRepository(IncidentImpaye::class)->find($second->getId());
        $this->resoudre($second, 'VIR-2'); // ne lève pas : 409 sans la garde
        self::assertSame($reglements, $this->compterReglements(), 'aucun règlement de plus sur la facture soldée');
        self::assertSame($encaissements + 2, $this->compterEncaissements(), 'l\'argent entre quand même au grand livre');
        // (c) Le repli est tracé, avec la facture : l'exploitant voit l'argent entré hors facture (double comptage si elle est réglée ensuite).
        $trace = $this->auditCible('sepa.encaissement_sans_piece', $f);
        self::assertNotNull($trace, 'le repli sur « encaisser sans pièce » se dit');
        self::assertSame('facture_non_soldable', $trace['motif']);
        self::assertSame($second->getId()->toRfc4122(), $trace['incident']);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_entree WHERE action = 'sepa.encaissement_sans_piece'"), 'le règlement normal du premier incident ne laisse aucune trace de repli');

        // (2) Montant de l'incident supérieur au solde dû (frais de rejet) : 422 sans la garde.
        $gros = $this->ouvrirIncident($g, $idA, $ttc + 500);
        $reglements = $this->compterReglements();
        $this->resoudre($gros, 'VIR-3');
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($g)->getStatut(), 'facture inchangée');
        self::assertSame($encaissements + 3, $this->compterEncaissements());
        self::assertNotNull($this->auditCible('sepa.encaissement_sans_piece', $g), 'même trace pour un montant au-dessus du solde');
    }

    public function testDeuxCyclesRejetRegularisationEtUneFactureAvecPlusieursReglements(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        [$f] = $factures;
        $ttc = $this->ttcCentimes($f);

        // Cycle 1 : rejet puis nouveau prélèvement (référence 2) ; cycle 2 : rejet puis régularisation à l'accueil.
        $this->rejeter($f, $reference, $idA);
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'REMISE-2', $this->admin());
        $this->em()->clear();
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        $this->rejeter($f, 'REMISE-2', $idA);
        $this->resoudre($this->ouvrirIncident($f, $idA, $ttc), 'VIR-ACCUEIL');

        $facture = $this->em()->getRepository(Facture::class)->find($f);
        self::assertSame(StatutFacture::Payee, $facture->getStatut());
        self::assertSame('0.00', $facture->getSoldeDu());
        self::assertCount(5, $this->reglementsDe($f), 'prélèvement, négatif, prélèvement 2, négatif, accueil');
        $client = $facture->getLigneEcritureClient()->getCompte()->getId();
        $lignes = [$facture->getLigneEcritureClient()];
        foreach ($this->reglementsDe($f) as $r) {
            foreach ($r->getEcritureEncaissement()->getLignes() as $l) {
                if ($l->getCompte()?->getId()->equals($client)) {
                    $lignes[] = $l;
                }
            }
        }
        self::assertCount(6, $lignes);
        $solde = 0;
        foreach ($lignes as $l) {
            $solde += $l->getDebitCentimes() - $l->getCreditCentimes();
            self::assertNotNull($this->em()->getRepository(LettrageEcriture::class)->findOneBy(['ligne' => $l->getId()]), 'toute ligne 411 est lettrée');
        }
        self::assertSame(0, $solde, 'la somme des lignes 411 de la facture est nulle');
        self::assertSame([], $this->anomaliesDeChaine());
    }

    public function testUneFactureRegleeEnPlusieursReglementsNeCompenseQueLePrelevementRejete(): void
    {
        [, , $idA] = $this->adminSurA();
        $remise = $this->remisePreparee();
        $f = $this->facturerLesLignes($remise)[0];
        $ttc = $this->ttcCentimes($f);
        $moitie = intdiv($ttc, 2);
        $handler = static::getContainer()->get(ReglementFactureHandler::class);
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        $handler->enregistrer($facture, number_format($moitie / 100, 2, '.', ''), 'virement', 'VIR-PARTIEL', $this->admin());
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        $reste = $ttc - $moitie;
        $handler->enregistrer($facture, number_format($reste / 100, 2, '.', ''), 'prelevement', 'REMISE-X', $this->admin());
        $this->em()->clear();
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());

        $this->rejeter($f, 'REMISE-X', $idA, $reste);

        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($f);
        self::assertSame(StatutFacture::PartiellementReglee, $facture->getStatut());
        self::assertSame(number_format($moitie / 100, 2, '.', ''), $facture->getMontantRegle(), 'seul le virement partiel reste réglé');
        $reglements = $this->reglementsDe($f);
        self::assertCount(3, $reglements);
        $negatifs = array_filter($reglements, static fn (ReglementFacture $r): bool => str_starts_with($r->getMontant(), '-'));
        self::assertCount(1, $negatifs);
        self::assertSame('prelevement', array_values($negatifs)[0]->getMoyen());
    }

    public function testRejetDUneLigneNonConfirmeeNEcritRienEtLaFactureNeBougePas(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertNotEmpty($factures);
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        $reference = (string) ($relue->getReferenceTransmission() ?? $relue->getMessageId());
        $reglements = $this->compterReglements();
        $encaissements = $this->compterEncaissements();
        $extournes = $this->compterExtournes();

        $this->rejeter($factures[0], $reference, $idA);

        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame($encaissements, $this->compterEncaissements());
        self::assertSame($extournes, $this->compterExtournes());
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        self::assertSame(StatutFacture::EnAttentePaiement, $facture->getStatut());
        self::assertSame($facture->getTotalTTC(), $facture->getSoldeDu());
        self::assertCount(0, $this->reglementsDe($factures[0]));
        self::assertSame(['motif' => 'aucun_reglement_a_compenser'], $this->auditCible('sepa.extourne_non_appliquee', $factures[0]), 'rien à compenser, et ça se dit');
    }

    public function testUnRejetRejoueNePoseQuUneExtourne(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $this->rejeter($f, $reference, $idA);
        $extournes = $this->compterExtournes();
        $reglements = $this->compterReglements();

        $this->rejeter($f, $reference, $idA);

        $this->em()->clear();
        self::assertSame($extournes, $this->compterExtournes(), 'pas de seconde extourne');
        self::assertSame($reglements, $this->compterReglements(), 'pas de second règlement négatif');
        self::assertCount(2, $this->reglementsDe($f));
        self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        self::assertSame(['motif' => 'deja_compense'], $this->auditCible('sepa.extourne_non_appliquee', $f), 'le rejeu se dit');
    }

    public function testUnePeriodeCloseFaitRemonterLExceptionEtNEcritRien(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $reglements = $this->compterReglements();
        $extournes = $this->compterExtournes();
        $db = $this->em()->getConnection();
        $periodes = $this->em()->getClassMetadata(PeriodeComptable::class)->getTableName();
        $db->executeStatement(sprintf("UPDATE %s SET statut = 'cloturee'", $periodes));
        try {
            $this->rejeter($f, $reference, $idA);
            self::fail('une période close doit faire remonter l\'exception : un rejet sans extourne surévalue la trésorerie');
        } catch (ConflictHttpException) {
        } finally {
            $db->executeStatement(sprintf("UPDATE %s SET statut = 'ouverte'", $periodes));
        }

        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements(), 'aucun règlement négatif');
        self::assertSame($extournes, $this->compterExtournes(), 'aucune extourne');
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut(), 'facture inchangée');
    }

    public function testUnRejetPortantUnAutreEtablissementOuUneFactureOuUneReservationDUnAutreEtablissementNAAucunEffet(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        self::assertGreaterThanOrEqual(2, \count($factures));
        $etranger = $this->etablissementEtranger();
        $reglements = $this->compterReglements();
        $extournes = $this->compterExtournes();

        // (a) L'événement porte l'établissement B, la pièce est celle de A.
        $this->rejeter($factures[0], $reference, (string) $etranger->getId());
        // (b) L'événement porte A, mais la facture a été rattachée à B.
        $this->em()->getConnection()->executeStatement('UPDATE facturation_facture SET etablissement_id = ? WHERE id = ?', [$etranger->getId()->toBinary(), Uuid::fromString($factures[1])->toBinary()]);
        $this->em()->clear(); // la facture est relue avec son nouvel établissement
        $this->rejeter($factures[1], $reference, $idA);

        // (c) L'événement porte A et la facture est de A, mais la réservation d'origine est celle de B.
        $this->em()->getConnection()->executeStatement('UPDATE billing_installment_invoice SET etablissement_id = ? WHERE invoice_id = ?', [$etranger->getId()->toBinary(), Uuid::fromString($factures[0])->toBinary()]);
        $this->em()->clear();
        $this->rejeter($factures[0], $reference, $idA);

        $this->em()->clear();
        self::assertSame($reglements, $this->compterReglements());
        self::assertSame($extournes, $this->compterExtournes());
        foreach ([$factures[0], $factures[1]] as $f) {
            self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        }
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.extourne_non_appliquee']);
        self::assertCount(3, $audits);
        $etablissements = array_map(static fn (EntreeAudit $a): string => (string) $a->getEtablissement(), $audits);
        sort($etablissements);
        $attendus = [$idA, $idA, (string) $etranger->getId()];
        sort($attendus);
        self::assertSame($attendus, $etablissements, 'tracé dans l\'établissement de l\'événement');
        foreach ($audits as $audit) {
            self::assertSame('reference_inconnue', $audit->getValeurApres()['motif']);
        }
    }

    public function testUnIncidentDUnAutreEtablissementNEstPasRelieALaFactureDeA(): void
    {
        [$factures] = $this->remiseConfirmee();
        $etranger = $this->etablissementEtranger();
        $incident = static::getContainer()->get(MoteurRecouvrementHandler::class)->detecterRejet(
            $etranger, 'crm.client', Uuid::v4()->toRfc4122(), $this->ttcCentimes($factures[0]), new \DateTimeImmutable('today'), 'AM04', null, $this->origineDe($factures[0]),
        );

        $this->em()->clear();
        self::assertNull($this->em()->getRepository(IncidentImpaye::class)->find($incident->getId())->getFactureOrigineRef(), 'la facture de A n\'est pas reliée à un incident de B');
    }

    public function testUneReservationDUnAutreEtablissementNeRelieAucunIncident(): void
    {
        [$factures, , $idA] = $this->remiseConfirmee();
        $etranger = $this->etablissementEtranger();
        $this->em()->getConnection()->executeStatement('UPDATE billing_installment_invoice SET etablissement_id = ? WHERE invoice_id = ?', [$etranger->getId()->toBinary(), Uuid::fromString($factures[0])->toBinary()]);
        $this->em()->clear();
        $etab = $this->em()->getRepository(Etablissement::class)->find($idA);
        $incident = static::getContainer()->get(MoteurRecouvrementHandler::class)->detecterRejet(
            $etab, 'crm.client', Uuid::v4()->toRfc4122(), $this->ttcCentimes($factures[0]), new \DateTimeImmutable('today'), 'AM04', null, $this->origineDe($factures[0]),
        );
        $this->em()->clear();
        self::assertNull($this->em()->getRepository(IncidentImpaye::class)->find($incident->getId())->getFactureOrigineRef(), 'réservation d\'un autre établissement : rien n\'est relié');
    }

    /**
     * Concurrence : le geste prend le verrou de la facture en première lecture. Une extourne concurrente commitée pendant
     * l'attente est vue (pas d'instantané périmé) : aucune seconde extourne. Le processus enfant s'arrête sur le verrou ;
     * rouge si le handler ne verrouille pas la facture (l'enfant ne bloque plus).
     */
    public function testUneExtourneConcurrenteDejaCommitteeNEstPasDoublee(): void
    {
        [$factures, $reference, $idA] = $this->remiseConfirmee();
        $f = $factures[0];
        $idFacture = Uuid::fromString($f)->toBinary();
        $db = $this->em()->getConnection();
        $encaissement = $db->fetchOne('SELECT ecriture_encaissement_id FROM facturation_reglement WHERE facture_id = ?', [$idFacture]);
        $ttc = $db->fetchOne('SELECT total_ttc FROM facturation_facture WHERE id = ?', [$idFacture]);

        $resultat = $this->gesteConcurrent(['reverse', $f, $reference, $idA, (string) $this->ttcCentimes($f)], function (Connection $a) use ($idFacture, $encaissement, $ttc): void {
            // « L'autre rejet » commit : une extourne de l'encaissement, son règlement négatif et le statut.
            $extourne = Uuid::v4()->toBinary();
            $a->executeStatement(
                'INSERT INTO compta_ecriture_comptable (id, date_ecriture, libelle, statut, numero_sequence, empreinte, signature, cree_le, profil_exploitant_id, journal_id, periode_id, piece_extourne_de_id)'
                . " SELECT ?, date_ecriture, libelle, statut, numero_sequence + 1000000, 'x', 'x', cree_le, profil_exploitant_id, journal_id, periode_id, id FROM compta_ecriture_comptable WHERE id = ?",
                [$extourne, $encaissement],
            );
            $a->executeStatement(
                'INSERT INTO facturation_reglement (id, facture_id, montant, moyen, reference, date_reglement, ecriture_encaissement_id) VALUES (?, ?, ?, ?, ?, NOW(), ?)',
                [Uuid::v4()->toBinary(), $idFacture, '-' . $ttc, 'prelevement', 'Rejet SEPA CONCURRENT', $extourne],
            );
            $a->executeStatement("UPDATE facturation_facture SET statut = 'en_attente_paiement' WHERE id = ?", [$idFacture]);
        }, null, ['SELECT id FROM facturation_facture WHERE id = ? FOR UPDATE', [$idFacture]]);

        self::assertTrue($resultat['ok'], json_encode($resultat));
        self::assertFalse($resultat['extourne'], 'le geste voit l\'extourne commitée et ne pose rien');
        self::assertSame('deja_compense', $resultat['raison']);
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM facturation_reglement WHERE facture_id = ?', [$idFacture]), 'positif + négatif de l\'autre, rien de plus');
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM compta_ecriture_comptable WHERE piece_extourne_de_id = ?', [$encaissement]), 'une seule extourne de l\'encaissement');
    }

    // ------------------------------------------------------------------ montage

    /**
     * Une remise réelle, facturée, validée, déposée puis confirmée par l'API (G-1) : les factures sont payées et lettrées.
     *
     * @return array{0: list<string>, 1: string, 2: string} identifiants des factures, référence des règlements, établissement A
     */
    private function remiseConfirmee(): array
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertGreaterThanOrEqual(2, \count($factures), 'témoin : au moins deux factures dans la remise');
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        foreach ($factures as $f) {
            self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut(), 'témoin : payée par la confirmation');
        }

        return [$factures, (string) ($relue->getReferenceTransmission() ?? $relue->getMessageId()), $idA];
    }

    /** Dispatche le rejet comme le fera `RejectionApplier` (étape 10), puis flushe ce que le listener a pu tracer. */
    private function rejeter(string $idFacture, string $reference, string $idEtablissement, ?int $centimes = null, string $endToEndId = 'E2E-TEST-1'): void
    {
        $centimes ??= $this->ttcCentimes($idFacture);
        $event = new InstalmentDebitRejectedEvent($this->origineDe($idFacture), $reference, $endToEndId, $centimes, new \DateTimeImmutable('today'), Uuid::fromString($idEtablissement));
        static::getContainer()->get('event_dispatcher')->dispatch($event);
        $this->em()->flush();
    }

    private function admin(): Utilisateur
    {
        return $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
    }

    private function ttcCentimes(string $idFacture): int
    {
        return (int) round(((float) $this->em()->getConnection()->fetchOne('SELECT total_ttc FROM facturation_facture WHERE id = ?', [Uuid::fromString($idFacture)->toBinary()])) * 100);
    }

    private function auditCible(string $action, string $cibleId): ?array
    {
        $e = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => $action, 'cibleId' => $cibleId]);

        return null === $e ? null : (array) $e->getValeurApres();
    }

    /** Ouvre un impayé relié (par le listener) à la facture, comme le fait un rejet. */
    private function ouvrirIncident(string $idFacture, string $idEtablissement, int $centimes): IncidentImpaye
    {
        $this->em()->clear();
        $etab = $this->em()->getRepository(Etablissement::class)->find($idEtablissement);
        $incident = static::getContainer()->get(MoteurRecouvrementHandler::class)->detecterRejet(
            $etab, 'crm.client', Uuid::v4()->toRfc4122(), $centimes, new \DateTimeImmutable('today'), 'AM04', null, $this->origineDe($idFacture),
        );
        $this->em()->clear();
        $incident = $this->em()->getRepository(IncidentImpaye::class)->find($incident->getId());
        self::assertSame($idFacture, (string) $incident->getFactureOrigineRef(), 'témoin : l\'incident est relié à la facture');

        return $incident;
    }

    private function resoudre(IncidentImpaye $incident, string $reference): void
    {
        $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        static::getContainer()->get(ResolutionImpayeHandler::class)->resoudre($incident, CanalResolutionImpaye::Virement, 'virement', new \DateTimeImmutable('today'), $reference, $auteur);
        $this->em()->clear();
    }

    private function origineDe(string $idFacture): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT origin_reference FROM billing_installment_invoice WHERE invoice_id = ?', [Uuid::fromString($idFacture)->toBinary()]);
    }

    /** @return list<ReglementFacture> */
    private function reglementsDe(string $idFacture): array
    {
        return $this->em()->getRepository(ReglementFacture::class)->createQueryBuilder('r')
            ->andWhere('IDENTITY(r.facture) = :f')->setParameter('f', Uuid::fromString($idFacture), 'uuid')
            ->orderBy('r.dateReglement', 'ASC')->addOrderBy('r.montant', 'DESC')
            ->getQuery()->getResult();
    }

    /**
     * @param list<ReglementFacture> $reglements
     *
     * @return array{0: ReglementFacture, 1: ReglementFacture, 2: ReglementFacture} prélèvement d'origine, règlement négatif, règlement de l'accueil
     */
    private function parRole(array $reglements): array
    {
        $negatif = null;
        $positifs = [];
        foreach ($reglements as $r) {
            if (str_starts_with($r->getMontant(), '-')) {
                $negatif = $r;
            } else {
                $positifs[] = $r;
            }
        }
        self::assertNotNull($negatif);
        self::assertCount(2, $positifs);
        $origine = $negatif->getEcritureEncaissement()->getPieceExtourneDe()->getId();
        [$a, $b] = $positifs;

        return $a->getEcritureEncaissement()->getId()->equals($origine) ? [$a, $negatif, $b] : [$b, $negatif, $a];
    }

    private function compterReglements(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM facturation_reglement');
    }

    private function compterExtournes(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM compta_ecriture_comptable WHERE piece_extourne_de_id IS NOT NULL');
    }

    /** @return list<array<string, mixed>> */
    private function anomaliesDeChaine(): array
    {
        $factures = $this->em()->getRepository(Facture::class)->createQueryBuilder('f')
            ->andWhere('f.numeroSequence > 0')->orderBy('f.numeroSequence', 'ASC')
            ->getQuery()->getResult();
        self::assertNotEmpty($factures, 'témoin : la chaîne contient des factures scellées');

        $rapport = static::getContainer()->get(ScellementFactureHandler::class)->verifieChaine($factures);
        self::assertTrue($rapport['intacte'], 'la chaîne des factures est entière');

        return $rapport['anomalies'];
    }

    private function etablissementEtranger(): Etablissement
    {
        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (extourne)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (extourne)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (extourne)')->setRegion($region)->setActif(true);
        foreach ([$groupe, $region, $etranger] as $o) {
            $this->em()->persist($o);
        }
        $this->em()->flush();

        return $etranger;
    }
}
