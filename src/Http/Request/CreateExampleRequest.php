<?php

declare(strict_types=1);

namespace App\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final class CreateExampleRequest
{
    #[Assert\NotBlank(message: 'Name is required.')]
    #[Assert\Type(type: 'string', message: 'Name must be a string.')]
    #[Assert\Length(min: 1, max: 120, maxMessage: 'Name must not be longer than {{ limit }} characters.')]
    public mixed $name = null;

    #[Assert\Type(type: 'string', message: 'Description must be a string.')]
    #[Assert\Length(max: 2000, maxMessage: 'Description must not be longer than {{ limit }} characters.')]
    public mixed $description = null;

    #[Assert\Type(type: 'bool', message: 'emitEvent must be a boolean.')]
    public mixed $emitEvent = true;
}
