<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\CategoriaDato;

/**
 * Categoría de dato que SUGIERE el nombre de una columna.
 *
 * Es solo una pista para quien completa el registro: el documento la marca
 * siempre como «sugerido: CONFIRMAR». La tabla es conservadora a propósito y
 * compara tokens completos (el nombre partido por `_`), nunca subcadenas: así
 * `trutas` no se lee como `rut` ni `licenciatura` como `licencia`.
 */
final class CategoriasSugeridas
{
    /** @var array<string, CategoriaDato>|null */
    private static ?array $porToken = null;

    public static function para(string $columna): ?CategoriaDato
    {
        $tabla = self::tabla();

        foreach (explode('_', mb_strtolower($columna)) as $token) {
            if (isset($tabla[$token])) {
                return $tabla[$token];
            }
        }

        return null;
    }

    /**
     * @return array<string, CategoriaDato>
     */
    private static function tabla(): array
    {
        if (self::$porToken !== null) {
            return self::$porToken;
        }

        $grupos = [
            [CategoriaDato::Identificacion, ['rut', 'run', 'dni', 'nombre', 'nombres', 'apellido', 'apellidos', 'pasaporte']],
            [CategoriaDato::Contacto, ['email', 'correo', 'telefono', 'celular', 'fono', 'direccion', 'domicilio']],
            [CategoriaDato::Discapacidad, ['discapacidad', 'credencial', 'pcd']],
            [CategoriaDato::Salud, ['diagnostico', 'salud', 'enfermedad', 'medicamento', 'licencia']],
            [CategoriaDato::Biometricos, ['huella', 'biometrico', 'biometria', 'facial']],
            [CategoriaDato::OrigenEtnico, ['etnia', 'etnico', 'indigena']],
            [CategoriaDato::Socioeconomico, ['socioeconomico', 'rsh', 'ingreso', 'ingresos', 'pension']],
            [CategoriaDato::Creencias, ['religion', 'creencia']],
            [CategoriaDato::Afiliacion, ['sindicato', 'afiliacion']],
        ];

        $tabla = [];
        foreach ($grupos as [$categoria, $tokens]) {
            foreach ($tokens as $token) {
                $tabla[$token] = $categoria;
            }
        }

        return self::$porToken = $tabla;
    }
}
