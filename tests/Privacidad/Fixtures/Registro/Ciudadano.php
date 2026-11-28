<?php

namespace Muni\Shared\Tests\Privacidad\Fixtures\Registro;

use Illuminate\Database\Eloquent\Model;
use Muni\Shared\Casts\EncryptedSeguro;

class Ciudadano extends Model
{
    protected $table = 'ciudadanos_registro';

    protected $fillable = ['rut', 'nombre_completo', 'telefono', 'observaciones'];

    /** @var array<string, string> Casts que un test agrega para simular un modelo nuevo cifrado. */
    public static array $castsExtra = [];

    protected function casts(): array
    {
        return ['rut' => EncryptedSeguro::class, 'observaciones' => 'encrypted'] + self::$castsExtra;
    }
}
