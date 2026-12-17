<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\CategoriaDato;

/**
 * Una columna de un modelo tal como la describe el registro: su nombre, si
 * tiene cifrado en reposo y la categoría que sugiere su nombre. Nunca lleva
 * el valor: el registro describe qué se trata, no a quién.
 */
final readonly class ColumnaDescrita
{
    public function __construct(
        public string $nombre,
        public bool $cifrada,
        public ?CategoriaDato $categoria,
    ) {}
}
