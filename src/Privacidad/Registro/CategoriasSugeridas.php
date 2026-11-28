<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\CategoriaDato;

/**
 * Qué categoría de dato se le sugiere a una columna, por su nombre.
 *
 * Es una SUGERENCIA, nunca una declaración: el nombre de una columna no dice
 * qué contiene, y el documento que la presenta como cierto sería tan falso
 * como el que no la menciona. Por eso toda categoría deducida sale marcada
 * como «sugerido: CONFIRMAR» y la que el responsable firme es la que vale.
 *
 * La tabla es fija y conservadora: cubre los nombres de columna que aparecen
 * en el ecosistema municipal. Lo que no está, queda sin categoría sugerida —
 * que es una respuesta honesta, no un vacío_.
 *
 * La coincidencia es por token completo y nunca por subcadena: `rut` marca
 * una columna de identificación, `trutas` no (es un domicilio, no un
 * identificador). Y se busca el PRIMER token que calza, en el orden en que
 * aparecen, para que `nombre_completo` sea identificación y no «otra cosa».
 */
final class CategoriasSugeridas
{
    /**
     * Categoría => nombres de columna que la sugieren.
     *
     * Los nombres van en minúscula y sin tildes: se comparan contra tokens
     * en minúscula, y una tilde que se escapa mal convertiría una columna en
     * una categoría perdida.
     *
     * @var array<string, list<string>>
     */
    private const TABLA = [
        'identificacion' => ['rut', 'run', 'dni', 'nombre', 'nombres', 'apellido', 'apellidos', 'pasaporte'],
        'contacto' => ['email', 'correo', 'telefono', 'celular', 'fono', 'direccion', 'domicilio'],
        'discapacidad' => ['discapacidad', 'credencial', 'pcd'],
        'salud' => ['diagnostico', 'salud', 'enfermedad', 'medicamento', 'licencia'],
        'biometricos' => ['huella', 'biometrico', 'biometria', 'facial'],
        'origen_etnico' => ['etnia', 'etnico', 'indigena'],
        'socioeconomico' => ['socioeconomico', 'rsh', 'ingreso', 'ingresos', 'pension'],
        'creencias' => ['religion', 'creencia'],
        'afiliacion' => ['sindicato', 'afiliacion'],
    ];

    /**
     * La categoría que el nombre de la columna sugiere, o null si no sugiere
     * ninguna.
     */
    public static function para(string $columna): ?CategoriaDato
    {
        foreach (explode('_', mb_strtolower($columna)) as $token) {
            foreach (self::TABLA as $categoria => $nombres) {
                if (in_array($token, $nombres, true)) {
                    return CategoriaDato::tryFrom($categoria);
                }
            }
        }

        return null;
    }
}
