<?php

namespace App\Entity;

use App\Repository\OrderItemRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderItemRepository::class)]
class OrderItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Order $parentOrder = null;

    #[ORM\ManyToOne(targetEntity: Course::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ?Course $course = null;

    // Snapshot taken at purchase time: the course may change or be archived later.
    #[ORM\Column(length: 255)]
    private string $courseTitle = '';

    #[ORM\Column]
    private int $priceMinor = 0;

    #[ORM\Column(length: 10)]
    private string $currency = 'TND';

    public static function forCourse(Course $course): self
    {
        $item = new self();
        $item->course = $course;
        $item->courseTitle = (string) $course->getTitle();
        $item->priceMinor = (int) $course->getPriceMinor();
        $item->currency = (string) $course->getCurrency();

        return $item;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOrder(): ?Order
    {
        return $this->parentOrder;
    }

    public function setOrder(?Order $order): static
    {
        $this->parentOrder = $order;

        return $this;
    }

    public function getCourse(): ?Course
    {
        return $this->course;
    }

    public function getCourseTitle(): string
    {
        return $this->courseTitle;
    }

    public function getPriceMinor(): int
    {
        return $this->priceMinor;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }
}