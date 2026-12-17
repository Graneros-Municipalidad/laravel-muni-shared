<?php

namespace Muni\Shared\Privacidad\Registro;

/**
 * Un modelo Eloquent del sistema con su tabla y sus columnas descritas.
 */
final readonly class ModeloDescrito
{
    /**
     * @param  class-string  $clase
     * @param  list<ColumnaDescrita>  $columnas
     */
    public function __construct(
        public string $clase,
        public string $tabla,
        public array $columnas,
    ) {}

    public function nombreCorto(): string
    {
        $partes = explode('\\', $this->clase);

        return end($partes);
    }

    public function columnasCifradas(): int
    {
        return count(array_filter($this->columnas, fn (ColumnaDescrita $c): bool => $c->cifrada));
    }
}
