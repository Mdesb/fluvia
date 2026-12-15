<?php

declare(strict_types=1);

namespace App\Sepa\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use App\Organisation\Entity\Etablissement;
use App\Sepa\Enum\SepaConnectorKind;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Raccordement bancaire et calendrier de remise d'un établissement (plan sepa-raccordement-bancaire
 * P8, P10). Une ligne par établissement ; l'absence de ligne vaut « fichiers » (voir
 * `ConnectorResolver`).
 *
 * ⚠ AUCUN SECRET ICI AU LOT 1, et aucune colonne n'en prépare la place : les clés Stripe et les
 * certificats EBICS viendront par colonnes nullables au lot concerné, hors de tout groupe de
 * sérialisation. Le connecteur lui-même n'est pas modifiable par l'API (lecture seule) : changer de
 * connecteur n'est pas exposé au lot 1. L'établissement n'est jamais écrivable : il vient de la ligne.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sepa_connector_config')]
#[ORM\UniqueConstraint(name: 'uniq_sepa_connector_etablissement', columns: ['etablissement_id'])]
#[ApiResource(
    shortName: 'SepaConnectorConfig',
    operations: [
        new GetCollection(security: "is_granted('PERM', 'sepa.lire')"),
        new Get(security: "is_granted('PERM', 'sepa.lire')"),
        new Patch(security: "is_granted('PERM', 'sepa.gerer')"),
    ],
    normalizationContext: ['groups' => ['sepa_connector:read']],
    denormalizationContext: ['groups' => ['sepa_connector:write']],
)]
class SepaConnectorConfig
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['sepa_connector:read'])]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Etablissement::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['sepa_connector:read'])]
    private Etablissement $etablissement;

    #[ORM\Column(length: 16, enumType: SepaConnectorKind::class, options: ['default' => 'files'])]
    #[Groups(['sepa_connector:read'])]
    private SepaConnectorKind $connector = SepaConnectorKind::Files;

    /** Jour du mois (1-28) du prélèvement ; null = pas de préparation automatique. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Assert\Range(min: 1, max: 28)]
    #[Groups(['sepa_connector:read', 'sepa_connector:write'])]
    private ?int $collectionDay = null;

    /** Combien de jours avant le prélèvement la remise est préparée. */
    #[ORM\Column(type: 'smallint', options: ['default' => 7])]
    #[Assert\Range(min: 1, max: 60)]
    #[Groups(['sepa_connector:read', 'sepa_connector:write'])]
    private int $preparationLeadDays = 7;

    /** Combien de jours avant le prélèvement la remise doit être déposée à la banque. */
    #[ORM\Column(type: 'smallint', options: ['default' => 2])]
    #[Assert\Range(min: 1, max: 30)]
    #[Groups(['sepa_connector:read', 'sepa_connector:write'])]
    private int $presentationDeadlineDays = 2;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Groups(['sepa_connector:read'])]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Etablissement $etablissement)
    {
        $this->id = Uuid::v4();
        $this->etablissement = $etablissement;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEtablissement(): Etablissement
    {
        return $this->etablissement;
    }

    public function getConnector(): SepaConnectorKind
    {
        return $this->connector;
    }

    public function getCollectionDay(): ?int
    {
        return $this->collectionDay;
    }

    public function setCollectionDay(?int $collectionDay): self
    {
        $this->collectionDay = $collectionDay;
        $this->touch();

        return $this;
    }

    public function getPreparationLeadDays(): int
    {
        return $this->preparationLeadDays;
    }

    public function setPreparationLeadDays(int $preparationLeadDays): self
    {
        $this->preparationLeadDays = $preparationLeadDays;
        $this->touch();

        return $this;
    }

    public function getPresentationDeadlineDays(): int
    {
        return $this->presentationDeadlineDays;
    }

    public function setPresentationDeadlineDays(int $presentationDeadlineDays): self
    {
        $this->presentationDeadlineDays = $presentationDeadlineDays;
        $this->touch();

        return $this;
    }

    /** Le dépôt à la banque ne peut pas être exigé plus tôt que la préparation de la remise. */
    #[Assert\Callback]
    public function validateCalendar(ExecutionContextInterface $context): void
    {
        if ($this->presentationDeadlineDays > $this->preparationLeadDays) {
            $context->buildViolation('Le délai de dépôt à la banque ne peut pas dépasser le délai de préparation de la remise.')
                ->atPath('presentationDeadlineDays')
                ->addViolation();
        }
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
