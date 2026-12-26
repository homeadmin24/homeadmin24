<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WegWirtschaftsplanConfigRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WegWirtschaftsplanConfigRepository::class)]
#[ORM\Table(name: 'weg_wirtschaftsplan_config')]
#[ORM\UniqueConstraint(name: 'uniq_weg_wirtschaftsplan_year', columns: ['weg_id', 'year'])]
#[ORM\Index(name: 'IDX_B03_PLAN_WEG', columns: ['weg_id'])]
final class WegWirtschaftsplanConfig
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\Column]
    private int $year;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $data;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    /** @param array<string, mixed> $data */
    public function __construct(Weg $weg, int $year, array $data)
    {
        $this->weg = $weg;
        $this->setYear($year);
        $this->data = $data;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function setYear(int $year): self
    {
        if ($year < 1900 || $year > 9999) {
            throw new \InvalidArgumentException('Valid plan year required');
        }
        $this->year = $year;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): self
    {
        $this->data = $data;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
