<?php

declare(strict_types=1);

namespace App\Tests\Sepa\Api;

use App\Audit\Entity\EntreeAudit;
use App\DataFixtures\SocleFixtures;
use App\Membership\Entity\EcheanceSepa;
use App\Membership\Enum\StatutEcheanceSepa;
use App\Membership\Service\DemanderPauseHandler;
use App\Membership\Service\DemanderResiliationHandler;
use App\Membership\Service\GenererRemiseSepaHandler;
use App\Membership\Service\ScheduledDebitReductionHandler;
use App\Organisation\Entity\Etablissement;
use App\Organisation\Entity\Groupe;
use App\Organisation\Entity\Region;
use App\Platform\Notification\NotificationOutcome;
use App\Sepa\Entity\DebitPreNotification;
use App\Sepa\Entity\MandatSepa;
use App\Sepa\Entity\RemiseSepa;
use App\Sepa\Enum\PreNotificationReason;
use App\Sepa\Enum\SepaLineStatus;
use App\Sepa\Enum\StatutRemiseSepa;
use App\Tests\Sepa\BatchScenarioTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Étape 6 du raccordement (plan sepa-raccordement-bancaire) : valider, annuler, déclarer le dépôt, et la
 * revérification de chaque ligne avant envoi (§8). Remises réelles, par la source Sport.
 */
final class RemiseGestureTest extends BatchScenarioTestCase
{
    public function testSansValidationRienNePasseTransmise(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();

        $client->request('POST', '/api/sepa/remises/' . $remise->getId() . '/declarer-depot', $entete + ['json' => []]);

        self::assertResponseStatusCodeSame(409);
        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($remise->getId());
        self::assertSame(StatutRemiseSepa::Generee, $relue->getStatut());
        self::assertNull($relue->getTransmiseLe());
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Preparee, $ligne->getStatut());
        }
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Transmise), 'aucune échéance transmise sans validation');
    }

    public function testValiderDeuxFoisEstIdempotentEtLePain008SeTelechargeAvantEtApres(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();

        $client->request('GET', '/sepa/remises/' . $id . '/pain008', $entete);
        self::assertResponseIsSuccessful();
        $xmlAvant = $client->getResponse()->getContent();

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $premiere = $client->getResponse()->toArray();
        self::assertSame('validee', $premiere['statut']);
        self::assertNotNull($premiere['valideeLe']);

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        self::assertSame($premiere['valideeLe'], $client->getResponse()->toArray()['valideeLe'], 'rejeu : rien n\'est réécrit');

        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        self::assertNotNull($relue->getValideePar(), 'valideePar posé');
        self::assertSame(SocleFixtures::ADMIN_EMAIL, $relue->getValideePar()->getEmail());
        self::assertSame(1, $this->auditCount('sepa.remise_validee', $id, $idA), 'un seul audit (le rejeu n\'en écrit pas), dans l\'établissement de la remise');

        $client->request('GET', '/sepa/remises/' . $id . '/pain008', $entete);
        self::assertResponseIsSuccessful();
        self::assertSame($xmlAvant, $client->getResponse()->getContent(), 'pain.008 identique après validation');
    }

    public function testLeDepotTransmetLesLignesLesEcheancesEtPoseLaSequenceSansToucherLeCompteur(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $nbLignes = $remise->getLignes()->count();
        self::assertGreaterThan(0, $nbLignes);

        $mandats = [];
        foreach ($remise->getLignes() as $ligne) {
            $mandat = $ligne->getMandat();
            self::assertNull($mandat->getSequenceCourante(), 'témoin : jamais présenté avant le dépôt');
            $mandats[(string) $mandat->getId()] = $mandat->getNbCollectesReussies();
        }

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        foreach ($this->em()->getRepository(MandatSepa::class)->findAll() as $m) {
            self::assertNull($m->getSequenceCourante(), 'valider ne présente rien : sequenceCourante reste vide');
        }

        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        self::assertSame('transmise', $client->getResponse()->toArray()['statut']);
        // Rejeu : idempotent.
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        self::assertSame(StatutRemiseSepa::Transmise, $relue->getStatut());
        self::assertNotNull($relue->getTransmiseLe());
        self::assertCount($nbLignes, $relue->getLignes());
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Transmise, $ligne->getStatut());
            $seqTps = [];
            foreach ($relue->getLignes() as $autre) {
                if ($autre->getMandat()->getId()->equals($ligne->getMandat()->getId())) {
                    $seqTps[] = $autre->getSeqTp();
                }
            }
            self::assertContains($ligne->getMandat()->getSequenceCourante(), $seqTps, 'sequenceCourante posée AU dépôt, depuis une ligne du mandat');
            self::assertSame($mandats[(string) $ligne->getMandat()->getId()], $ligne->getMandat()->getNbCollectesReussies(), 'le dépôt n\'incrémente pas nbCollectesReussies');
        }
        self::assertSame($nbLignes, $this->compter(StatutEcheanceSepa::Transmise));
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Prelevee), 'rien n\'est encaissé au dépôt');
        self::assertSame(1, $this->auditCount('sepa.remise_deposee', $id, $idA));

        $client->request('GET', '/sepa/remises/' . $id . '/pain008', $entete);
        self::assertResponseIsSuccessful();
    }

    public function testAnnulerLiberePourUneNouvelleGenerationEtNeVautPlusApresLeDepot(): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $nb = $remise->getNbTxs();

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/annuler', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $id . '/annuler', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        self::assertSame(StatutRemiseSepa::Annulee, $relue->getStatut());
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Annulee, $ligne->getStatut(), 'toutes les lignes sont annulées');
        }
        self::assertSame(1, $this->auditCount('sepa.remise_annulee', $id, $idA));

        $etab = $this->em()->getRepository(Etablissement::class)->find($idA);
        $nouvelle = static::getContainer()->get(GenererRemiseSepaHandler::class)->generer($etab, new \DateTimeImmutable('today'));
        self::assertSame($nb, $nouvelle->getNbTxs(), 'les échéances libérées reprennent dans la remise suivante');

        // Une remise déposée ne s'annule plus.
        $nid = (string) $nouvelle->getId();
        $client->request('POST', '/api/sepa/remises/' . $nid . '/valider', $entete + ['json' => []]);
        $client->request('POST', '/api/sepa/remises/' . $nid . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $nid . '/annuler', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testHorsPerimetreVaut404EtSansLeDroit403(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $etranger = $this->etablissementEtranger();
        $remise = (new RemiseSepa())->setEtablissement($etranger)->setDateCollecte(new \DateTimeImmutable('today'))->setStatut(StatutRemiseSepa::Generee);
        $this->em()->persist($remise);
        $this->em()->flush();

        foreach (['valider', 'annuler', 'declarer-depot'] as $geste) {
            $client->request('POST', '/api/sepa/remises/' . $remise->getId() . '/' . $geste, $entete + ['json' => []]);
            self::assertResponseStatusCodeSame(404, $geste . ' : la remise d\'un autre tenant est introuvable');
        }
        $this->em()->clear();
        self::assertSame(StatutRemiseSepa::Generee, $this->em()->getRepository(RemiseSepa::class)->find($remise->getId())->getStatut());

        // Sans le droit (lecteur : lecture seule) : 403.
        $remiseA = $this->remisePreparee();
        $lecteur = static::createClient();
        $token = $this->jeton($lecteur, SocleFixtures::LECTEUR_EMAIL, SocleFixtures::LECTEUR_MDP);
        $lecteur->request('POST', '/api/sepa/remises/' . $remiseA->getId() . '/valider', [
            'auth_bearer' => $token,
            'headers' => $entete['headers'],
            'json' => [],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string, string}> geste, moment (« valider » ou « deposer » : où la revérification refuse), motif attendu (regex)
     */
    public static function gestes(): iterable
    {
        $motifs = [
            // La résiliation révoque le mandat ET annule les échéances à venir : l'un ou l'autre motif est juste.
            'resiliation' => 'mandat non actif|« annulee »',
            'pause' => '« gelee »',
            'reduction' => 'montant modifié',
            'hausse' => 'montant modifié',
            'annulation' => '« annulee »',
            'report' => 'reportée après la date de prélèvement',
        ];
        foreach ($motifs as $geste => $motif) {
            yield $geste . ' puis valider' => [$geste, 'valider', $motif];
            yield $geste . ' après validation puis déposer' => [$geste, 'deposer', $motif];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gestes')]
    public function testUnGesteEntreLaPreparationEtLEnvoiEstRefuseEn409AvecLaListe(string $geste, string $moment, string $motifAttendu): void
    {
        [$client, $entete, $idA] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        $ligneVisee = $remise->getLignes()->first();
        $idEcheance = $ligneVisee->getReferenceOrigine();
        $idLigne = (string) $ligneVisee->getId();
        self::assertNotNull($this->em()->getRepository(EcheanceSepa::class)->find($idEcheance));

        if ('deposer' === $moment) {
            $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
            self::assertResponseIsSuccessful();
        }

        $this->appliquer($geste, $idEcheance, $client, $entete);
        $statutAvant = 'deposer' === $moment ? StatutRemiseSepa::Validee : StatutRemiseSepa::Generee;

        $client->request('POST', '/api/sepa/remises/' . $id . '/' . ('deposer' === $moment ? 'declarer-depot' : 'valider'), $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);
        $corps = $client->getResponse()->toArray(false);
        $ids = array_column($corps['lines'], 'ligne');
        self::assertContains($idLigne, $ids, 'la ligne changée est nommée');
        foreach ($corps['lines'] as $l) {
            if ($l['ligne'] === $idLigne) {
                self::assertMatchesRegularExpression('/' . $motifAttendu . '/u', $l['motif'], 'le motif distingue la cause');
            }
        }

        // Rien n'a été modifié, et le refus est tracé.
        $this->em()->clear();
        $relue = $this->em()->getRepository(RemiseSepa::class)->find($id);
        self::assertSame($statutAvant, $relue->getStatut());
        foreach ($relue->getLignes() as $ligne) {
            self::assertSame(SepaLineStatus::Preparee, $ligne->getStatut());
        }
        self::assertNull($relue->getTransmiseLe());
        self::assertSame(0, $this->compter(StatutEcheanceSepa::Transmise));
        self::assertSame(1, $this->auditCount('sepa.remise_refusee_revalidation', $id, $idA));
    }

    public function testUneDateLimiteDejaPasseeEstAccepteeAvecAvertissement(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $remise->setEcheanceLimiteLe(new \DateTimeImmutable('-3 days'));
        $this->em()->flush();

        $client->request('POST', '/api/sepa/remises/' . $remise->getId() . '/valider', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $corps = $client->getResponse()->toArray();
        self::assertSame('validee', $corps['statut']);
        self::assertStringContainsString('Date limite de dépôt dépassée', (string) $corps['avertissement']);
    }

    public function testValiderOuDeposerUneRemiseAnnuleeOuTransmiseEstRefuse(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();

        // Annulée : ni valider, ni déposer.
        $client->request('POST', '/api/sepa/remises/' . $id . '/annuler', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        foreach (['valider', 'declarer-depot'] as $geste) {
            $client->request('POST', '/api/sepa/remises/' . $id . '/' . $geste, $entete + ['json' => []]);
            self::assertResponseStatusCodeSame(409, $geste . ' sur une remise annulée');
        }

        // Transmise : valider est refusé (on ne revient pas en arrière), déposer est un rejeu inoffensif.
        $autre = $this->remisePreparee();
        $idAutre = (string) $autre->getId();
        $client->request('POST', '/api/sepa/remises/' . $idAutre . '/valider', $entete + ['json' => []]);
        $client->request('POST', '/api/sepa/remises/' . $idAutre . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/api/sepa/remises/' . $idAutre . '/valider', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409, 'valider une remise transmise');
        $client->request('POST', '/api/sepa/remises/' . $idAutre . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
    }

    /** C1 : une remise dont aucune ligne n'est à envoyer ne se valide ni ne se dépose. */
    public function testUneRemiseSansLigneAEnvoyerEstRefusee(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();
        foreach ($remise->getLignes() as $ligne) {
            $ligne->setStatut(SepaLineStatus::Rejetee);
        }
        $this->em()->flush();

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('aucune ligne', $client->getResponse()->toArray(false)['lines'][0]['motif']);
        $this->em()->getConnection()->executeStatement("UPDATE sepa_remise SET statut = 'validee' WHERE id = ?", [$remise->getId()->toBinary()]);
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testLeDepotApresLaDateLimiteEstAccepteAvecAvertissement(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $remise->setEcheanceLimiteLe(new \DateTimeImmutable('-3 days'));
        $this->em()->flush();

        $client->request('POST', '/api/sepa/remises/' . $remise->getId() . '/valider', $entete + ['json' => []]);
        $client->request('POST', '/api/sepa/remises/' . $remise->getId() . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();
        $corps = $client->getResponse()->toArray();
        self::assertSame('transmise', $corps['statut']);
        self::assertStringContainsString('Date limite de dépôt dépassée', (string) $corps['avertissement']);
    }

    /** `sequenceCourante` : la plus avancée des lignes d'un mandat (FNAL > RCUR > FRST), jamais OOFF, quel que soit l'ordre. */
    public function testLaSequenceCouranteEstLaPlusAvanceeDesLignesDuMandatEtJamaisOoff(): void
    {
        [$client, $entete] = $this->adminSurA();
        $client->disableReboot();
        $remise = $this->remisePreparee();
        $id = (string) $remise->getId();

        /** @var array<string, list<\App\Sepa\Entity\LigneRemiseSepa>> $parMandat */
        $parMandat = [];
        foreach ($remise->getLignes() as $ligne) {
            $parMandat[(string) $ligne->getMandat()->getId()][] = $ligne;
        }
        $multiples = array_values(array_filter($parMandat, static fn (array $l): bool => \count($l) >= 2));
        self::assertNotEmpty($multiples, 'témoin : un mandat porte au moins deux lignes dans la remise de démonstration');
        // Mandat à lignes mélangées (une RCUR, les autres FRST) ; un autre mandat n'a que des OOFF.
        $melange = $multiples[0];
        foreach ($melange as $i => $l) {
            $l->setSeqTp(0 === $i ? \App\Sepa\Enum\SeqTpSepa::Rcur : \App\Sepa\Enum\SeqTpSepa::Frst);
        }
        $idMelange = (string) $melange[0]->getMandat()->getId();
        $idOoff = null;
        foreach ($parMandat as $idMandat => $lignes) {
            if ($idMandat !== $idMelange) {
                foreach ($lignes as $l) {
                    $l->setSeqTp(\App\Sepa\Enum\SeqTpSepa::Ooff);
                }
                $idOoff = $idMandat;
                break;
            }
        }
        $this->em()->flush();

        $client->request('POST', '/api/sepa/remises/' . $id . '/valider', $entete + ['json' => []]);
        $client->request('POST', '/api/sepa/remises/' . $id . '/declarer-depot', $entete + ['json' => []]);
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        $mandats = $this->em()->getRepository(MandatSepa::class);
        self::assertSame(\App\Sepa\Enum\SeqTpSepa::Rcur, $mandats->find($idMelange)->getSequenceCourante(), 'RCUR l\'emporte sur FRST, quel que soit l\'ordre des lignes');
        if (null !== $idOoff) {
            self::assertNull($mandats->find($idOoff)->getSequenceCourante(), 'un prélèvement isolé (OOFF) ne pose pas de séquence');
        }
    }

    // ------------------------------------------------------------------ montage

    private function appliquer(string $geste, string $idEcheance, $client, array $entete): void
    {
        // Une requête précédente a réinitialisé le gestionnaire : on relit l'échéance sur le gestionnaire courant.
        $echeance = $this->em()->getRepository(EcheanceSepa::class)->find($idEcheance);
        $abonnement = $echeance->getAbonnement();
        switch ($geste) {
            case 'resiliation':
                $h = static::getContainer()->get(DemanderResiliationHandler::class);
                $resiliation = $h->demander($abonnement, $abonnement->getDateFinEngagement()->modify('+1 day'), 'Test', false, null);
                $h->executerEffet($resiliation);
                break;
            case 'pause':
                static::getContainer()->get(DemanderPauseHandler::class)->demander(
                    $abonnement,
                    $echeance->getDateProgrammee(),
                    $echeance->getDateProgrammee()->modify('+40 days'),
                    'Test',
                );
                break;
            case 'reduction':
                static::getContainer()->get(ScheduledDebitReductionHandler::class)->reduce($echeance, 100, 'Geste commercial', null);
                break;
            case 'hausse':
                $echeance->setMontantCentimes($echeance->getMontantCentimes() + 500);
                break;
            case 'report':
                $echeance->setDateProgrammee(new \DateTimeImmutable('today +10 days'));
                break;
            case 'annulation':
                $client->request('POST', '/api/sport/echeances/' . $echeance->getId() . '/annuler', $entete + ['json' => ['motif' => 'Test']]);
                self::assertResponseIsSuccessful();
                break;
        }
        $this->em()->flush();
    }

    private function etablissementEtranger(): Etablissement
    {
        $em = $this->em();
        $groupe = (new Groupe())->setNom('Groupe étranger (gestes de remise)');
        $region = (new Region())->setNom('Région étrangère')->setGroupe($groupe);
        $etab = (new Etablissement())->setNom('Tenant étranger (gestes de remise)')->setRegion($region)->setActif(true);
        $em->persist($groupe);
        $em->persist($region);
        $em->persist($etab);
        $em->flush();

        return $etab;
    }

}
