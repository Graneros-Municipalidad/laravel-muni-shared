<?php

namespace Muni\Shared\Tests\Privacidad\Fixtures\Registro;

use Illuminate\Database\Eloquent\Model;

/**
 * Un modelo que NO cifra nada.
 *
 * Está al lado de `Ciudadano` a propósito: la evidencia de la sección 8 tiene
 * que decir en cuántos modelos hay cifrado en reposo, no cuántos modelos hay
 * en el sistema. Con un solo modelo con cifrado, la diferencia no se ve.
 */
class Solicitud extends Model
{
    protected $table = 'solicitudes_registro';

    protected $fillable = ['motivo', 'estado'];
}
