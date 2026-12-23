<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;

/** Nur der Knopf: Der Wechsel selbst laeuft per POST mit CSRF-Token. */
class ConfirmEmailType extends AbstractType
{
}
