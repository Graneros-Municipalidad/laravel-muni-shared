<?php

namespace Muni\Shared\Privacidad\Registro;

/**
 * Un modelo de Eloquent, tal como el generador del registro lo ve.
 *
 * La clase es el FQCN y la tabla la que declara el modelo: los dos aparecen en
 * el documento porque son las dos cosas que un titular —y una fiscalización—
 * necesitan para saber a qué tratamiento se están mirando.
 */
final readonly class ModeloDescrito
{
    /**
     * @param  list<ColumnaDescrita>  $columnas
     */
    public function __construct(
        public string $clase,
        public string $tabla,
        public array $columnas,
    ) {}
}
