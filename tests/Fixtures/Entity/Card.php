<?php

declare(strict_types=1);

namespace ADT\DoctrineLoggable\Tests\Fixtures\Entity;

use ADT\DoctrineLoggable\Attributes as ADA;
use Doctrine\ORM\Mapping as ORM;

/**
 * The owning side of the OneToOne, Member holds the inverse side.
 */
#[ORM\Entity]
#[ADA\LoggableIdentification(fields: ['number'])]
class Card
{
	#[ORM\Id]
	#[ORM\Column]
	#[ORM\GeneratedValue]
	private ?int $id = null;

	#[ORM\Column]
	#[ADA\LoggableProperty]
	private string $number;

	#[ORM\OneToOne(targetEntity: Member::class, inversedBy: 'card')]
	private ?Member $member = null;

	public function __construct(string $number)
	{
		$this->number = $number;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setNumber(string $number): void
	{
		$this->number = $number;
	}

	public function setMember(?Member $member): void
	{
		$this->member = $member;
	}
}
