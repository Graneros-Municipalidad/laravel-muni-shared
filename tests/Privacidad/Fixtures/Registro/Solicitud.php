<?php

namespace Muni\Shared\Tests\Privacidad\Fixtures\Registro;

use Illuminate\Database\Eloquent\Model;

/**
 * Modelo de prueba sin ninguna columna cifrada: «Cifrado en reposo de
 * columnas» no lo puede contar entre los modelos que cifran.
 */
class Solicitud extends Model
{
    protected $table = 'solicitudes_registro';

    protected $fillable = ['folio', 'correo'];
}
