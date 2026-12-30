<?php

namespace App\Entity;

use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: '`order`')]
#[ORM\Index(name: 'IDX_ORDER_STATUS', columns: ['status'])]
class Order
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, unique: true)]
    private string $reference;

    #[ORM\ManyToOne(targetEntity: ParentProfile::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ?ParentProfile $parent = null;

    #[ORM\Column(length: 255, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::PENDING;

    #[ORM\Column]
    private int $totalMinor = 0;

    #[ORM\Column(length: 10)]
    private string $currency = 'TND';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    /**
     * @var Collection<int, OrderItem>
     */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'parentOrder', cascade: ['persist'], orphanRemoval: true)]
    private Collection $items;

    public function __construct()
    {
        $this->items = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->reference = 'ORD-'.strtoupper(bin2hex(random_bytes(4)));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getParent(): ?ParentProfile
    {
        return $this->parent;
    }

    public function setParent(ParentProfile $parent): static
    {
        $this->parent = $parent;

        return $this;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function getTotalMinor(): int
    {
        return $this->totalMinor;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(OrderItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setOrder($this);
            $this->currency = $item->getCurrency();
            $this->recalculateTotal();
        }

        return $this;
    }

    public function markPaid(): static
    {
        $this->transitionTo(OrderStatus::PAID);
        $this->paidAt = new \DateTimeImmutable();

        return $this;
    }

    public function markFailed(): static
    {
        $this->transitionTo(OrderStatus::FAILED);

        return $this;
    }

    public function getAmountFormatted(): string
    {
        $divisor = $this->currency === 'TND' ? 1000 : 100;

        return rtrim(rtrim(number_format($this->totalMinor / $divisor, 3, '.', ''), '0'), '.');
    }

    public function markRefunded(): static
    {
        $this->transitionTo(OrderStatus::REFUNDED);

        return $this;
    }

    public function isPaid(): bool
    {
        return $this->status === OrderStatus::PAID;
    }

    private function transitionTo(OrderStatus $target): void
    {
        if (!$this->status->canTransitionTo($target)) {
            throw new \LogicException(sprintf('Cannot move an order from %s to %s.', $this->status->value, $target->value));
        }

        $this->status = $target;
    }

    private function recalculateTotal(): void
    {
        $this->totalMinor = array_sum(array_map(
            static fn (OrderItem $item): int => $item->getPriceMinor(),
            $this->items->toArray(),
        ));
    }
}