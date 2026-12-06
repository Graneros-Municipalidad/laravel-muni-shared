<?php

declare(strict_types=1);

namespace Muni\Shared\Privacidad;

/**
 * Qué cuenta como delegado de protección de datos DESIGNADO.
 *
 * Lo designa la Municipalidad por decreto. Mientras ese decreto no exista,
 * `PRIVACIDAD_DELEGADO` queda vacía (o alguien escribe «por designar») y los
 * documentos que salen del módulo —la copia al titular y el RAT— dicen
 * «por designar» en vez de un campo en blanco. El diagnóstico y la advertencia
 * del RAT siguen contándolo como pendiente: la leyenda no resuelve la
 * obligación.
 */
final class DelegadoDeProteccion
{
    public const POR_DESIGNAR = 'por designar';

    /**
     * El nombre del delegado, recortado, o null si está pendiente: ausente,
     * vacío, en blanco, no es texto, o dice «por designar» (sin distinguir
     * mayúsculas).
     */
    public static function designado(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $limpio = trim($valor);

        if ($limpio === '' || mb_strtolower($limpio) === self::POR_DESIGNAR) {
            return null;
        }

        return $limpio;
    }

    /** Lo que va impreso en un documento: el nombre, o «por designar». */
    public static function paraDocumento(mixed $valor): string
    {
        return self::designado($valor) ?? self::POR_DESIGNAR;
    }
}
