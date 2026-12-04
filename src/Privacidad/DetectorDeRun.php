<?php

namespace Muni\Shared\Privacidad;

final class DetectorDeRun
{
    private const PATRON = '/(?<![\d.])(\d{1,2}\.\d{3}\.\d{3}-[\dkK]|\d{7,8}-[\dkK])(?!\d)/';

    /**
     * Busca RUN en los datos antes de que entren a la bitácora: es append-only
     * y se conserva años, así que un dato personal escrito ahí no se puede
     * corregir después.
     *
     * @param  array<string, mixed>  $datos
     */
    public static function contiene(array $datos): bool
    {
        foreach ($datos as $clave => $valor) {
            if (in_array(strtolower((string) $clave), [
                'run',
                'rut',
                'run_hash',
                'numero_documento',
                'cedula',
            ], true) && $valor !== null && $valor !== '') {
                return true;
            }

            if (is_string($valor) && preg_match(self::PATRON, $valor) === 1) {
                return true;
            }

            if (is_array($valor) && self::contiene($valor)) {
                return true;
            }
        }

        return false;
    }

    public static function enmascarar(string $texto): string
    {
        return preg_replace(self::PATRON, '[RUN]', $texto) ?? $texto;
    }
}
