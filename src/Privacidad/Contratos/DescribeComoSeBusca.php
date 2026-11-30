<?php

namespace Muni\Shared\Privacidad\Contratos;

/**
 * Lo que un buscador de titulares le dice al funcionario sobre cómo buscar.
 *
 * Es OPCIONAL y vive aparte de {@see BuscaTitulares} a propósito: agregar el
 * método a ese contrato haría que cada adoptante que ya lo implementa sin él
 * diera un error fatal al cargar su clase, o sea, el sistema entero caído por
 * un texto de ayuda. Un buscador que quiera explicar por qué datos busca
 * implementa las dos interfaces; el panel consulta esta con `instanceof` y, si
 * no está, muestra su propio texto por defecto.
 *
 * El texto se muestra bajo el selector de titular del formulario de recepción
 * ARCOP. Texto plano, corto y sin datos de ninguna persona: es igual para todos
 * los funcionarios del sistema.
 */
interface DescribeComoSeBusca
{
    /** Por qué datos busca este sistema al titular (p. ej. «Busca por RUT o por nombre.»). */
    public function comoSeBusca(): string;
}
