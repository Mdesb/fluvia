<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Audit\Entity\EntreeAudit;
use App\Compta\Entity\ProfilExploitant;
use App\Compta\Entity\TauxTva;
use App\DataFixtures\SocleFixtures;
use App\Facturation\Entity\Facture;
use App\Facturation\Entity\InstallmentInvoice;
use App\Facturation\Entity\ReglementFacture;
use App\Facturation\Enum\StatutFacture;
use App\Facturation\Service\InstallmentInvoicer;
use App\Facturation\Service\ReglementFactureHandler;
use App\Sepa\Event\EcheancesCollecteesEvent;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Organisation\Entity\Etablissement;
use App\Platform\Notification\NotificationOutcome;
use App\Securite\Entity\Utilisateur;
use App\Sepa\Dto\EcheanceSepaDue;
use App\Sepa\Dto\RejectionResult;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\LigneRemiseSepa;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\SeqTpSepa;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Sepa\Port\EcheanceSepaSource;
use App\Sepa\Service\ConfirmLinesHandler;
use App\Sepa\Service\GenerationRemiseHandler;
use App\Tests\Sepa\BatchScenarioTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Étape 7 du raccordement (plan sepa-raccordement-bancaire) : « Confirmer l'encaissement » est le SEUL geste qui écrit
 * l'argent (G-1). Remises réelles (source Sport), factures d'échéance réelles, grand livre réel.
 */
final class ConfirmEncaissementTest extends BatchScenarioTestCase
{
    public function testAvantLaConfirmationAucuneEcritureApresUneEcritureParFactureEtUneSecondeConfirmationNeFaitRien(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        // Espion posé AVANT la génération : il voit toute émission de l'événement, génération, validation et dépôt compris.
        $emissions = 0;
        static::getContainer()->get('event_dispatcher')->addListener(EcheancesCollecteesEvent::class, static function () use (&$emissions): void {
            ++$emissions;
        });
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        self::assertSame(0, $emissions, 'la génération n\'émet pas l\'événement de collecte');
        $factures = $this->facturerLesLignes($remise);
        self::assertNotEmpty($factures, 'témoin : au moins une ligne porte une facture');

        $encaissementsAvant = $this->compterEncaissements();
        $reglementsAvant = $this->em()->getRepository(ReglementFacture::class)->count([]);
        $compteurs = [];
        foreach ($remise->getLignes() as $ligne) {
            $compteurs[(string) $ligne->getMandat()->getId()] = $ligne->getMandat()->getNbCollectesReussies();
        }
        $parMandat = array_count_values(array_map(static fn (LigneRemiseSepa $l): string => (string) $l->getMandat()->getId(), $remise->getLignes()->toArray()));

        $this->validerEtDeposer($client, $entete, $id);
        self::assertSame($encaissementsAvant, $this->compterEncaissements(), 'valider et déposer n\'écrivent aucun encaissement');
        self::assertSame($reglementsAvant, $this->em()->getRepository(ReglementFacture::class)->count([]));
        self::assertSame(0, $emissions, 'ni la validation ni le dépôt n\'émettent l\'événement de collecte');

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        self::assertSame('confirmee', $client->getResponse()->toArray()['statut']);
        self::assertSame(1, $emissions, 'la confirmation émet l\'événement une fois');

        $this->em()->clear();
        self::assertSame($encaissementsAvant + \count($factures), $this->compterEncaissements(), 'une écriture 512/411 par facture');
        self::assertSame($reglementsAvant + \count($factures), $this->em()->getRepository(ReglementFacture::class)->count([]));
        foreach ($factures as $idFacture) {
            $facture = $this->em()->getRepository(Facture::class)->find($idFacture);
            self::assertSame(StatutFacture::Payee, $facture->getStatut());
            self::assertSame('0.00', $facture->getSoldeDu());
            $reglements = $this->em()->getRepository(ReglementFacture::class)->findBy(['facture' => $idFacture]);
            self::assertCount(1, $reglements);
            self::assertNotNull($reglements[0]->getEcritureEncaissement(), 'écriture d\'encaissement');
            self::assertNotNull($reglements[0]->getReconciliationCode(), 'créance lettrée');
        }

        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        self::assertSame(StatutRemiseSepa::Confirmee, $relue->getStatut());
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Confirmee, $ligne->getStatut());
            self::assertNotNull($ligne->getConfirmeeLe());
        }
        foreach ($parMandat as $idMandat => $nb) {
            self::assertSame($compteurs[$idMandat] + $nb, $this->em()->getRepository(MandatSepa::class)->find($idMandat)->getNbCollectesReussies(), '+1 par ligne confirmée');
        }
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Transmise));
        self::assertSame($remise->getNbTxs(), $this->compter(StatutEcheanceSepa::Prelevee));
        self::assertSame(1, $this->auditCount('sepa.encaissement_confirme', $id, $idA));
        self::assertSame(0, $this->compterAudit('sepa.encaissement_non_solde'), 'témoin : aucune facture non soldée ici');

        // Confirmer deux fois : no-op (ni écriture, ni compteur, ni audit).
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame($encaissementsAvant + \count($factures), $this->compterEncaissements());
        self::assertSame($reglementsAvant + \count($factures), $this->em()->getRepository(ReglementFacture::class)->count([]));
        foreach ($parMandat as $idMandat => $nb) {
            self::assertSame($compteurs[$idMandat] + $nb, $this->em()->getRepository(MandatSepa::class)->find($idMandat)->getNbCollectesReussies());
        }
        self::assertSame(1, $this->auditCount('sepa.encaissement_confirme', $id, $idA));
        self::assertSame(1, $emissions, 'un rejeu n\'émet rien');
        $audit = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => 'sepa.encaissement_confirme', 'cibleId' => $id]);
        self::assertSame('totale', $audit->getValeurApres()['portee']);
        self::assertSame($remise->getLignes()->count(), $audit->getValeurApres()['lignesConfirmees']);
    }

    public function testConfirmerUneSelectionDeLignes(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        self::assertGreaterThanOrEqual(2, $remise->getLignes()->count());
        $idsLignes = array_map(static fn (LigneRemiseSepa $l): string => (string) $l->getId(), $remise->getLignes()->toArray());
        $premiere = $idsLignes[0];
        $this->validerEtDeposer($client, $entete, $id);

        // Corps invalides ou lignes étrangères : rien ne bouge.
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => []]]);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => ['pas-un-uuid']]]);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => [$premiere, '5f1f7bf6-0000-4000-8000-000000000000']]]);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Prelevee), 'une sélection refusée ne confirme rien, pas même la ligne valide');

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => array_fill(0, \count($idsLignes) + 1, $premiere)]]);
        self::assertResponseStatusCodeSame(400, 'plus de lignes demandées que la remise n\'en porte');

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => [$premiere]]]);
        self::assertResponseIsSuccessful();
        self::assertSame('transmise', $client->getResponse()->toArray()['statut'], 'des lignes restent transmises : la remise aussi');
        $this->em()->clear();
        $statuts = [];
        foreach ($this->em()->getRepository(RemiseSepa::class)->find($id)->getLignes() as $ligne) {
            $statuts[(string) $ligne->getId()] = $ligne->getStatut();
        }
        self::assertSame(SepaLineStatus::Confirmee, $statuts[$premiere]);
        self::assertSame(1, \count(array_filter($statuts, static fn (SepaLineStatus $s): bool => SepaLineStatus::Confirmee === $s)));
        self::assertSame(1, $this->compter(StatutEcheanceSepa::Prelevee), 'seule l\'échéance de la ligne confirmée est prélevée');

        // Rejeu de la même sélection : no-op.
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => [$premiere]]]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->compter(StatutEcheanceSepa::Prelevee));
        self::assertSame(1, $this->auditCount('sepa.encaissement_confirme', $id, $idA));
        $partiel = $this->em()->getRepository(EntreeAudit::class)->findOneBy(['action' => 'sepa.encaissement_confirme', 'cibleId' => $id]);
        self::assertSame('partielle', $partiel->getValeurApres()['portee']);
        self::assertSame(1, $partiel->getValeurApres()['lignesConfirmees']);

        // Le reste : la remise passe confirmée.
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        self::assertSame('confirmee', $client->getResponse()->toArray()['statut']);
        self::assertSame($remise->getNbTxs(), $this->compter(StatutEcheanceSepa::Prelevee));
        self::assertSame(2, $this->auditCount('sepa.encaissement_confirme', $id, $idA));

        // Une ligne d'une AUTRE remise ne se confirme pas par celle-ci.
        $etab = $this->em()->getRepository(Etablissement::class)->find($idA);
        $autre = $this->remiseUnique($etab, $this->em()->getRepository(MandatSepa::class)->findOneBy(['etablissement' => $etab]), 'autre-remise-1');
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => ['lignes' => [(string) $autre->getLignes()->first()->getId()]]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testLaSequenceDeduiteDeLaConfirmationFrstPuisRcurEtUneRemiseNonConfirmeeLaisseFrst(): void
    {
        $em = $this->em();
        $etab = $em->getRepository(Etablissement::class)->findOneBy(['nom' => SocleFixtures::ETAB_A_NOM]);
        $mandat = $em->getRepository(MandatSepa::class)->findOneBy(['etablissement' => $etab]);
        self::assertSame(0, $mandat->getNbCollectesReussies(), 'témoin : mandat jamais collecté');

        $premiere = $this->remiseUnique($etab, $mandat, 'seq-1');
        self::assertSame(SeqTpSepa::Frst, $premiere->getSeqTp(), 'première remise : FRST');
        $this->forcerTransmise($premiere);

        // Déposée mais non confirmée : la suivante reste FRST.
        $deuxieme = $this->remiseUnique($etab, $mandat, 'seq-2');
        self::assertSame(SeqTpSepa::Frst, $deuxieme->getSeqTp(), 'remise non confirmée : la suivante reste FRST');

        static::getContainer()->get(ConfirmLinesHandler::class)->confirm($premiere);
        $em->clear();
        self::assertSame(1, $em->getRepository(MandatSepa::class)->find($mandat->getId())->getNbCollectesReussies());

        $troisieme = $this->remiseUnique($em->getRepository(Etablissement::class)->find($etab->getId()), $em->getRepository(MandatSepa::class)->find($mandat->getId()), 'seq-3');
        self::assertSame(SeqTpSepa::Rcur, $troisieme->getSeqTp(), 'après confirmation : RCUR');
    }

    public function testHorsPerimetre404SansLeDroit403EtMauvaisEtat409(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $em = $this->em();

        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (confirmation)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (confirmation)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (confirmation)')->setRegion($region)->setActif(true);
        $remiseEtrangere = (new RemiseSepa())->setEtablissement($etranger)->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(StatutRemiseSepa::Transmise);
        foreach ([$groupe, $region, $etranger, $remiseEtrangere] as $o) {
            $em->persist($o);
        }
        $em->flush();
        $client->request('POST', '/api/sepa/remises/' . $remiseEtrangere->getId() . '/confirmer', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/api/sepa/remises/' . '5f1f7bf6-0000-4000-8000-000000000001' . '/confirmer', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(404);

        // Les états qui ne se confirment pas : 409, rien n'est écrit.
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $encaissements = $this->compterEncaissements();
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);

        $client->request('POST', '/api/sepa/remises/' . $id . '/annuler', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);

        $em->clear();
        self::assertSame($encaissements, $this->compterEncaissements());
        self::assertSame(StatutRemiseSepa::Annulee, $em->getRepository(RemiseSepa::class)->find($id)->getStatut());
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Prelevee));
        self::assertSame(StatutRemiseSepa::Transmise, $em->getRepository(RemiseSepa::class)->find($remiseEtrangere->getId())->getStatut(), 'la remise étrangère n\'a pas bougé');

        // Sans le droit : 403 (le lecteur ne porte que des lectures).
        $lecteur = static::createClient();
        $token = $this->jeton($lecteur, SocleFixtures::LECTEUR_EMAIL, SocleFixtures::LECTEUR_MDP);
        $lecteur->request('POST', '/api/sepa/remises/' . $remiseEtrangere->getId() . '/confirmer', ['auth_bearer' => $token, 'headers' => $entete['headers'], 'json' => []]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testUneFactureQuiNeSeSoldePasLaisseUneEntreeAuditDansLEtablissementDeLaFacture(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertNotEmpty($factures);
        $this->validerEtDeposer($client, $entete, $id);

        // Le moyen « prélèvement » disparaît : `ReglementFactureHandler` refuse avant d'écrire quoi que ce soit.
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE compta_moyen_paiement SET code = 'prelevement-absent' WHERE code = 'prelevement'");
        try {
            $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
            self::assertResponseIsSuccessful('le comportement ne change pas : la confirmation aboutit même si une facture ne se solde pas');
        } finally {
            $db->executeStatement("UPDATE compta_moyen_paiement SET code = 'prelevement' WHERE code = 'prelevement-absent'");
        }

        $this->em()->clear();
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde']);
        self::assertCount(\count($factures), $audits, 'une entrée par facture non soldée');
        $trouvees = [];
        foreach ($audits as $audit) {
            self::assertSame('Facture', $audit->getCibleType());
            self::assertSame($idA, (string) $audit->getEtablissement(), 'dans l\'établissement de la facture');
            $trouvees[] = $audit->getCibleId();
        }
        sort($trouvees);
        $attendues = $factures;
        sort($attendues);
        self::assertSame($attendues, $trouvees);
        foreach ($factures as $idFacture) {
            self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($idFacture)->getStatut(), 'facture non soldée, visible');
        }
        self::assertSame(StatutRemiseSepa::Confirmee, $this->em()->getRepository(RemiseSepa::class)->find($id)->getStatut());
    }

    /** Revue : un refus de l'écriture d'encaissement ne laisse AUCUN règlement orphelin (facture encore soldable). */
    public function testSansCompteDeTresorerieAucunReglementOrphelinEtLaFactureResteSoldable(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertNotEmpty($factures);
        $ttc = [];
        foreach ($factures as $f) {
            $ttc[$f] = $this->em()->getRepository(Facture::class)->find($f)->getTotalTTC();
        }
        $this->validerEtDeposer($client, $entete, $id);

        $db = $this->em()->getConnection();
        $mapping = $db->fetchAssociative('SELECT * FROM accounting_payment_method_treasury_account WHERE payment_method_id = (SELECT id FROM compta_moyen_paiement WHERE code = ?)', ['prelevement']);
        self::assertIsArray($mapping, 'témoin : le moyen prélèvement porte un compte de trésorerie');
        $reglementsAvant = $this->em()->getRepository(ReglementFacture::class)->count([]);
        $encaissementsAvant = $this->compterEncaissements();
        $db->executeStatement('DELETE FROM accounting_payment_method_treasury_account WHERE id = ?', [$mapping['id']]);
        try {
            $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
            self::assertResponseIsSuccessful();
            $this->em()->clear();
            self::assertSame($reglementsAvant, $this->em()->getRepository(ReglementFacture::class)->count([]), 'aucun règlement sans écriture');
            self::assertSame($encaissementsAvant, $this->compterEncaissements());
            foreach ($factures as $f) {
                $facture = $this->em()->getRepository(Facture::class)->find($f);
                self::assertSame(StatutFacture::EnAttentePaiement, $facture->getStatut());
                self::assertSame($ttc[$f], $facture->getSoldeDu(), 'solde intact');
            }
            foreach ($this->em()->getRepository(RemiseSepa::class)->find($id)->getLignes() as $ligne) {
                self::assertSame(SepaLineStatus::Confirmee, $ligne->getStatut(), 'la confirmation de la ligne aboutit');
            }
            $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde']);
            self::assertCount(\count($factures), $audits);
            self::assertSame('reglement_refuse', $audits[0]->getValeurApres()['motif']);
        } finally {
            $db->insert('accounting_payment_method_treasury_account', $mapping);
        }

        // Le compte rétabli, un règlement manuel solde la facture.
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $facture->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        $this->em()->clear();
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[0])->getStatut());
    }

    /** Revue : le listener ne solde que les factures de l'établissement de la remise ; l'autre est ignorée et tracée. */
    public function testUneReferenceDUnAutreEtablissementNeSoldePasSaFactureEtSeTrace(): void
    {
        [, , $idA] = $this->adminSurA();
        $remise = $this->remisePreparee();
        $factures = $this->facturerLesLignes($remise);
        self::assertNotEmpty($factures);
        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (cloisonnement listener)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (listener)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (listener)')->setRegion($region)->setActif(true);
        foreach ([$groupe, $region, $etranger] as $o) {
            $this->em()->persist($o);
        }
        $this->em()->flush();

        $references = array_values(array_filter(array_map(static fn (LigneRemiseSepa $l): ?string => $l->getReferenceOrigine(), $remise->getLignes()->toArray())));
        static::getContainer()->get('event_dispatcher')->dispatch(new EcheancesCollecteesEvent($references, 'REF-B', $etranger->getId()));
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(0, $this->em()->getRepository(ReglementFacture::class)->count(['facture' => $factures]), 'aucune facture de A soldée par un événement de B');
        foreach ($factures as $f) {
            self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        }
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde']);
        self::assertCount(\count($factures), $audits);
        foreach ($audits as $audit) {
            self::assertSame((string) $etranger->getId(), (string) $audit->getEtablissement(), 'tracé dans l\'établissement de l\'événement');
            self::assertSame('autre_etablissement', $audit->getValeurApres()['motif']);
        }
        self::assertNotSame($idA, (string) $etranger->getId());
    }

    /** Revue : une facture réglée à la main avant la confirmation n'est pas soldée deux fois, et le dit dans l'audit. */
    public function testUneFactureDejaRegleeNEstPasDoubleEtSeTrace(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertGreaterThanOrEqual(2, \count($factures));
        $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        $manuelle = $this->em()->getRepository(Facture::class)->find($factures[0]);
        static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($manuelle, $manuelle->getSoldeDu(), 'prelevement', 'MANUEL', $auteur);
        $this->validerEtDeposer($client, $entete, $id);

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertCount(1, $this->em()->getRepository(ReglementFacture::class)->findBy(['facture' => $factures[0]]), 'pas de second encaissement');
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde']);
        self::assertCount(1, $audits);
        self::assertSame($factures[0], $audits[0]->getCibleId());
        self::assertSame('facture_non_soldable_payee', $audits[0]->getValeurApres()['motif']);
        self::assertSame($idA, (string) $audits[0]->getEtablissement());
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[1])->getStatut(), 'les autres factures se soldent');
    }

    /** Revue : le chemin manuel est atomique — un lettrage qui échoue défait le règlement (rollback), la facture reste soldable. */
    public function testUnLettrageQuiEchoueDefaitLeReglementManuel(): void
    {
        $remise = $this->remisePreparee();
        $factures = $this->facturerLesLignes($remise);
        $this->prelettrerLaCreance($factures[0]);
        $reglementsAvant = $this->em()->getRepository(ReglementFacture::class)->count([]);
        $encaissementsAvant = $this->compterEncaissements();
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        $ttc = $facture->getTotalTTC();
        $auteur = $this->em()->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);

        try {
            static::getContainer()->get(ReglementFactureHandler::class)->enregistrer($facture, $ttc, 'prelevement', 'MANUEL', $auteur);
            self::fail('le lettrage d\'une créance déjà lettrée doit refuser');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
        }

        $this->em()->clear();
        self::assertSame($reglementsAvant, $this->em()->getRepository(ReglementFacture::class)->count([]), 'aucun règlement');
        self::assertSame($encaissementsAvant, $this->compterEncaissements(), 'aucune écriture ENC');
        $relue = $this->em()->getRepository(Facture::class)->find($factures[0]);
        self::assertSame(StatutFacture::EnAttentePaiement, $relue->getStatut());
        self::assertSame($ttc, $relue->getSoldeDu());
    }

    /**
     * Revue, contexte IMBRIQUÉ (confirmation SEPA) : l'appelant garde la main sur l'atomicité. Un lettrage qui échoue après le
     * flush ne laisse PAS une facture bloquée : règlement, écriture ET statut `payee` sont écrits ensemble (statut posé avant le
     * lettrage) ; seul le lettrage manque, et l'audit le dit.
     */
    public function testUnLettrageQuiEchoueSousLaConfirmationLaisseUneFactureCoherenteEtTracee(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        $this->prelettrerLaCreance($factures[0]);
        $this->validerEtDeposer($client, $entete, $id);

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $facture = $this->em()->getRepository(Facture::class)->find($factures[0]);
        self::assertSame(StatutFacture::Payee, $facture->getStatut(), 'pas de facture au solde nul restée « en attente »');
        self::assertCount(1, $this->em()->getRepository(ReglementFacture::class)->findBy(['facture' => $factures[0]]));
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde', 'cibleId' => $factures[0]]);
        self::assertCount(1, $audits);
        self::assertSame('reglement_refuse', $audits[0]->getValeurApres()['motif']);
        self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($factures[1])->getStatut(), 'les autres factures se soldent');
    }

    /** Revue : réservation du bon établissement mais FACTURE d'un autre : ignorée et tracée. */
    public function testUneFactureDUnAutreEtablissementSousUneReservationLocaleNEstPasSoldee(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        $groupe = (new \App\Organisation\Entity\Groupe())->setNom('Groupe étranger (facture)');
        $region = (new \App\Organisation\Entity\Region())->setNom('Région étrangère (facture)')->setGroupe($groupe);
        $etranger = (new Etablissement())->setNom('Tenant étranger (facture)')->setRegion($region)->setActif(true);
        foreach ([$groupe, $region, $etranger] as $o) {
            $this->em()->persist($o);
        }
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE facturation_facture SET etablissement_id = ? WHERE id = ?', [$etranger->getId()->toBinary(), Uuid::fromString($factures[0])->toBinary()]);
        $this->validerEtDeposer($client, $entete, $id);

        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(StatutFacture::EnAttentePaiement, $this->em()->getRepository(Facture::class)->find($factures[0])->getStatut());
        self::assertCount(0, $this->em()->getRepository(ReglementFacture::class)->findBy(['facture' => $factures[0]]));
        $audits = $this->em()->getRepository(EntreeAudit::class)->findBy(['action' => 'sepa.encaissement_non_solde']);
        self::assertCount(1, $audits);
        self::assertSame('autre_etablissement', $audits[0]->getValeurApres()['motif']);
        self::assertSame($idA, (string) $audits[0]->getEtablissement());
    }

    /**
     * Revue C1 : une erreur de base (deadlock simulé par une `Doctrine\DBAL\Exception` au 2e règlement) n'est PAS un refus métier : elle
     * remonte, le runner défait tout (rollback + clear) et la confirmation échoue en bloc ; sans la panne, elle se rejoue.
     * Rouge sans le correctif : le listener l'avalait, auditait `reglement_refuse` et la confirmation rendait 200.
     */
    public function testUneErreurDeBaseDansUnReglementFaitEchouerToutLaConfirmationQuiSeRejoue(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $factures = $this->facturerLesLignes($remise);
        self::assertGreaterThanOrEqual(2, \count($factures));
        $compteurs = [];
        foreach ($remise->getLignes() as $ligne) {
            $compteurs[(string) $ligne->getMandat()->getId()] = $ligne->getMandat()->getNbCollectesReussies();
        }
        $this->validerEtDeposer($client, $entete, $id);
        $db = $this->em()->getConnection();
        $reglementsAvant = (int) $db->fetchOne('SELECT COUNT(*) FROM facturation_reglement');
        $encaissementsAvant = $this->compterEncaissements();

        $panne = new class() {
            public int $appels = 0;

            public function prePersist(\Doctrine\ORM\Event\PrePersistEventArgs $args): void
            {
                if ($args->getObject() instanceof ReglementFacture && 2 === ++$this->appels) {
                    throw new class('Deadlock found when trying to get lock (simulé)') extends \RuntimeException implements \Doctrine\DBAL\Exception {
                    };
                }
            }
        };
        $this->em()->getEventManager()->addEventListener(\Doctrine\ORM\Events::prePersist, $panne);
        try {
            $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
            self::assertGreaterThanOrEqual(500, $client->getResponse()->getStatusCode(), 'jamais un 200 : la confirmation a échoué');
        } finally {
            $this->em()->getEventManager()->removeEventListener(\Doctrine\ORM\Events::prePersist, $panne);
        }
        self::assertSame(2, $panne->appels, 'témoin : la panne a bien frappé le second règlement');

        $db = $this->em()->getConnection();
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM sepa_ligne_remise WHERE remise_id = ? AND statut <> 'transmise'", [Uuid::fromString($id)->toBinary()]), 'aucune ligne confirmée');
        self::assertSame('transmise', $db->fetchOne('SELECT statut FROM sepa_remise WHERE id = ?', [Uuid::fromString($id)->toBinary()]));
        foreach ($compteurs as $idMandat => $avant) {
            self::assertSame($avant, (int) $db->fetchOne('SELECT nb_collectes_reussies FROM sepa_mandat WHERE id = ?', [Uuid::fromString($idMandat)->toBinary()]), 'compteur inchangé');
        }
        self::assertSame($reglementsAvant, (int) $db->fetchOne('SELECT COUNT(*) FROM facturation_reglement'), 'aucun règlement');
        self::assertSame($encaissementsAvant, $this->compterEncaissements(), 'aucune écriture ENC');
        self::assertSame(0, $this->compterAudit('sepa.encaissement_confirme'));
        self::assertSame(0, $this->compterAudit('sepa.encaissement_non_solde'), 'rien n\'est audité comme refus métier');

        // Sans la panne : la confirmation se rejoue normalement.
        $client->request('POST', '/api/sepa/remises/' . $id . '/confirmer', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        foreach ($factures as $f) {
            self::assertSame(StatutFacture::Payee, $this->em()->getRepository(Facture::class)->find($f)->getStatut());
        }
        self::assertSame(1, $this->auditCount('sepa.encaissement_confirme', $id, $idA));
    }

    private function prelettrerLaCreance(string $idFacture): void
    {
        $em = $this->em();
        $facture = $em->getRepository(Facture::class)->find($idFacture);
        $auteur = $em->getRepository(Utilisateur::class)->findOneBy(['email' => SocleFixtures::ADMIN_EMAIL]);
        $ligne = $facture->getLigneEcritureClient();
        self::assertNotNull($ligne, 'témoin : la facture porte sa ligne 411');
        $em->persist((new \App\Compta\Entity\LettrageEcriture())->setLigne($ligne)->setAuteur($auteur)
            ->setDateLettrage(new \DateTimeImmutable())->setReconciliationCode('PRELETTRE-TEST'));
        $em->flush();
    }

    // ------------------------------------------------------------------ montage

    /** @param array<string, mixed> $entete */
    private function validerEtDeposer(object $client, array $entete, string $id): void
    {
        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
    }

    private function compterAudit(string $action): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_entree WHERE action = ?', [$action]);
    }

    /** Une remise d'une seule ligne pour `$mandat`, préparée par la génération réelle sur une source de test. */
    private function remiseUnique(Etablissement $etab, MandatSepa $mandat, string $reference): RemiseSepa
    {
        $em = $this->em();
        $date = new \DateTimeImmutable('today');
        $em->persist((new DebitPreNotification())->setMandate($mandat)->setOriginReference($reference)->setAmountCents(1000)
            ->setAnnouncedDueDate($date)->setSentAt($date->modify('-20 days'))->setReason(PreNotificationReason::Schedule)->setOutcome(NotificationOutcome::Envoyee));
        $em->flush();
        $source = new class($reference, $mandat->getId()) implements EcheanceSepaSource {
            public function __construct(private readonly string $reference, private readonly \Symfony\Component\Uid\Uuid $mandat)
            {
            }

            public function echeancesDues(Etablissement $etablissement, \DateTimeImmutable $dateExecution): array
            {
                return [new EcheanceSepaDue($this->reference, $this->mandat, 1000, 'Séquence', $dateExecution)];
            }

            public function marquerTransmises(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerCollectees(Etablissement $etablissement, RemiseSepa $remise, array $referencesOrigine): void
            {
            }

            public function marquerRejetee(Etablissement $etablissement, string $referenceOrigine): RejectionResult
            {
                return RejectionResult::notMine();
            }

            public function currentState(Etablissement $etablissement, \DateTimeImmutable $collectionDate, array $referencesOrigine): array
            {
                return [];
            }
        };

        return static::getContainer()->get(GenerationRemiseHandler::class)->generer($etab, $date, $source);
    }

    private function forcerTransmise(RemiseSepa $remise): void
    {
        $remise->setStatut(StatutRemiseSepa::Transmise)->setTransmiseLe(new \DateTimeImmutable());
        foreach ($remise->getLignes() as $ligne) {
            $ligne->setStatut(SepaLineStatus::Transmise);
        }
        $this->em()->flush();
    }
}
