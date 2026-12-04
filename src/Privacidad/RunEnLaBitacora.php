<?php

namespace Muni\Shared\Privacidad;

use DomainException;

final class RunEnLaBitacora extends DomainException
{
    public function __construct(public readonly string $evento)
    {
        parent::__construct(
            "La bitácora no acepta un RUN: el evento «{$evento}» trae uno. Registrá el tipo de documento o un seudónimo, nunca el número.",
        );
    }
}
