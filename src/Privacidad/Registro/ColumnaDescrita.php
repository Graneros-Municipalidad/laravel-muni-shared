<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\CategoriaDato;

/**
 * Una columna, tal como el generador del registro la ve.
 *
 * No guarda valores ni de dónde vinieron los datos: solo lo que el documento
 * puede decir sin leer una fila —el nombre de la columna, si está cifrada en
 * reposo y qué categoría se le sugiere—.
 */
final readonly class ColumnaDescrita
{
    public function __construct(
        public string $nombre,
        public bool $cifrada,
        public ?CategoriaDato $categoria,
    ) {}
}
