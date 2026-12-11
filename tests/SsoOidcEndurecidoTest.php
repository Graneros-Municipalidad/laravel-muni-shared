<?php

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Sso\KeycloakSsoController;

/*
 * Lo que el SSO exige ADEMÁS de una firma válida.
 *
 * La firma solo dice que el token lo emitió el realm. No dice que sea de este
 * inicio de sesión (nonce), ni que el `code` lo canjee el mismo navegador que
 * empezó el flujo (PKCE), ni —en el back-channel— que sea un logout token, para
 * este cliente, del emisor configurado y reciente. Este archivo deja fijo cada
 * uno de esos cortes, y que un sistema que todavía no configuró el emisor sigue
 * funcionando como antes.
 */

beforeEach(function () {
    config([
        'services.keycloak.enabled' => true,
        'services.keycloak.realm' => 'municipio',
        'services.keycloak.client_id' => 'licencias',
        'services.keycloak.internal_base' => 'http://keycloak.test',
        'services.keycloak.redirect' => 'http://localhost/auth/sso/callback',
        'services.keycloak.public_base' => 'https://sso.example.test',
        'services.keycloak.issuer' => null,
        // El back-channel destruye sesiones a través del handler: uno en memoria.
        'session.driver' => 'array',
    ]);

    Cache::forget('keycloak_jwks');

    app('router')->get('/login', fn () => 'login')->name('ingresar');
    app('router')->get('/auth/sso', [KeycloakSsoController::class, 'redirigir'])->middleware('web');
    app('router')->get('/auth/sso/callback', [KeycloakSsoController::class, 'callback'])->middleware('web');
    app('router')->post('/auth/sso/backchannel', [KeycloakSsoController::class, 'backchannel'])->middleware('web');

    // La tabla del mapa sid → sesión la crea cada sistema adoptante.
    Schema::dropIfExists('sso_sessions');
    Schema::create('sso_sessions', function ($tabla) {
        $tabla->id();
        $tabla->string('kc_sid');
        $tabla->string('session_id');
        $tabla->string('user_id');
        $tabla->timestamps();
    });

    $clave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($clave, $pem);
    $detalles = openssl_pkey_get_details($clave);

    $this->pem = $pem;

    Http::fake([
        '*/protocol/openid-connect/certs' => Http::response(['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => 'llave-de-prueba',
            'n' => rtrim(strtr(base64_encode($detalles['rsa']['n']), '+/', '-_'), '='),
            'e' => rtrim(strtr(base64_encode($detalles['rsa']['e']), '+/', '-_'), '='),
        ]]], 200),
    ]);
});

/**
 * Un JWT firmado con la llave que publica el realm.
 *
 * @param  array<string,mixed>  $claims
 */
function jwtDelRealm(string $pem, array $claims): string
{
    return JWT::encode($claims, $pem, 'RS256', 'llave-de-prueba');
}

/**
 * El callback con el token endpoint devolviendo un id_token con estas claims.
 *
 * Las claims NO traen `email` a propósito: si el id_token pasa los cortes de
 * nonce/aud/iss, el callback sigue y se detiene en «no entregó un correo» (422).
 * Así un 422 prueba que el corte NO actuó, y un 403 que sí.
 *
 * @param  array<string,mixed>  $claims
 * @param  array<string,mixed>  $sesion
 */
function callbackConIdToken(string $pem, array $claims, array $sesion = [])
{
    Http::fake([
        '*/protocol/openid-connect/token' => Http::response([
            'id_token' => jwtDelRealm($pem, $claims + ['iat' => time(), 'exp' => time() + 300]),
        ], 200),
    ]);

    return test()->withSession(['sso_state' => 'un-estado'] + $sesion)
        ->get('/auth/sso/callback?state=un-estado&code=un-codigo');
}

/**
 * Un logout token como el que manda Keycloak, con cambios.
 *
 * @param  array<string,mixed>  $cambios
 * @param  list<string>  $quitar
 */
function logoutToken(string $pem, array $cambios = [], array $quitar = []): string
{
    $claims = array_merge([
        'iss' => 'https://sso.example.test/realms/municipio',
        'aud' => 'licencias',
        'iat' => time(),
        'exp' => time() + 120,
        'jti' => 'un-jti',
        'sid' => 'sid-de-keycloak',
        'events' => [KeycloakSsoController::EVENTO_BACKCHANNEL_LOGOUT => new stdClass],
    ], $cambios);

    foreach ($quitar as $clave) {
        unset($claims[$clave]);
    }

    return jwtDelRealm($pem, $claims);
}

function sesionMapeada(): void
{
    DB::table('sso_sessions')->insert([
        'kc_sid' => 'sid-de-keycloak',
        'session_id' => 'sesion-local',
        'user_id' => '1',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

// ── Inicio de sesión: nonce y PKCE ─────────────────────────────────────────────

it('el authorize lleva nonce y un code_challenge S256 del verificador guardado en la sesión', function () {
    $respuesta = $this->get('/auth/sso');

    $respuesta->assertRedirect();
    parse_str((string) parse_url((string) $respuesta->headers->get('Location'), PHP_URL_QUERY), $query);

    $nonce = session('sso_nonce');
    $verificador = session('sso_code_verifier');

    expect($nonce)->toBeString()->not->toBe('')
        ->and($verificador)->toBeString()
        ->and(strlen($verificador))->toBeGreaterThanOrEqual(43)
        ->and($query['nonce'] ?? null)->toBe($nonce)
        ->and($query['code_challenge_method'] ?? null)->toBe('S256')
        ->and($query['code_challenge'] ?? null)
        ->toBe(rtrim(strtr(base64_encode(hash('sha256', $verificador, true)), '+/', '-_'), '='))
        // El verificador nunca sale al navegador: solo su hash.
        ->and((string) $respuesta->headers->get('Location'))->not->toContain($verificador);
});

it('el canje del código manda el code_verifier de la sesión', function () {
    callbackConIdToken($this->pem, ['nonce' => 'el-nonce'], [
        'sso_nonce' => 'el-nonce',
        'sso_code_verifier' => str_repeat('v', 64),
    ])->assertStatus(422);

    Http::assertSent(fn (PeticionHttp $peticion) => str_ends_with($peticion->url(), '/token')
        && ($peticion->data()['code_verifier'] ?? null) === str_repeat('v', 64));
});

it('rechaza un id_token con otro nonce', function () {
    callbackConIdToken($this->pem, ['nonce' => 'nonce-de-otro-login'], ['sso_nonce' => 'el-nonce'])
        ->assertForbidden();

    $this->assertGuest();
});

it('rechaza un id_token sin nonce cuando la sesión lo espera', function () {
    callbackConIdToken($this->pem, [], ['sso_nonce' => 'el-nonce'])
        ->assertForbidden();

    $this->assertGuest();
});

it('una sesión que empezó el login antes de esta versión (sin nonce ni verificador) termina como antes', function () {
    callbackConIdToken($this->pem, [])->assertStatus(422);

    Http::assertSent(fn (PeticionHttp $peticion) => str_ends_with($peticion->url(), '/token')
        && ! array_key_exists('code_verifier', $peticion->data()));
});

it('el nonce es de un solo uso: el callback lo saca de la sesión', function () {
    callbackConIdToken($this->pem, ['nonce' => 'el-nonce'], [
        'sso_nonce' => 'el-nonce',
        'sso_code_verifier' => str_repeat('v', 64),
    ])->assertStatus(422);

    expect(session()->has('sso_nonce'))->toBeFalse()
        ->and(session()->has('sso_code_verifier'))->toBeFalse();
});

it('rechaza un id_token emitido para otro cliente del realm', function () {
    callbackConIdToken($this->pem, ['nonce' => 'n', 'aud' => 'feria'], ['sso_nonce' => 'n'])
        ->assertForbidden();
});

it('acepta el id_token cuyo aud incluye este cliente', function (string|array $aud) {
    callbackConIdToken($this->pem, ['nonce' => 'n', 'aud' => $aud], ['sso_nonce' => 'n'])
        ->assertStatus(422);
})->with([
    'aud como string' => ['licencias'],
    'aud como lista' => [['account', 'licencias']],
]);

it('con el emisor configurado, el id_token de otro emisor no entra', function () {
    config(['services.keycloak.issuer' => 'https://sso.example.test/realms/municipio']);

    callbackConIdToken($this->pem, [
        'nonce' => 'n',
        'iss' => 'https://otro.example.test/realms/municipio',
    ], ['sso_nonce' => 'n'])->assertForbidden();
});

// Prueba aparte: Http::fake() acumula respuestas y la primera que calza gana,
// así que un segundo callback en la misma prueba recibiría el token anterior.
it('con el emisor configurado, el id_token de ese emisor pasa la validación del flujo', function () {
    config(['services.keycloak.issuer' => 'https://sso.example.test/realms/municipio']);

    callbackConIdToken($this->pem, [
        'nonce' => 'n',
        'iss' => 'https://sso.example.test/realms/municipio',
    ], ['sso_nonce' => 'n'])->assertStatus(422);
});

// ── Back-channel logout ────────────────────────────────────────────────────────

it('un logout token válido cierra las sesiones de ese sid', function () {
    config(['services.keycloak.issuer' => 'https://sso.example.test/realms/municipio']);
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem)])
        ->assertOk();

    expect(DB::table('sso_sessions')->where('kc_sid', 'sid-de-keycloak')->exists())->toBeFalse();
});

it('rechaza el logout token que no cumple el perfil de back-channel logout', function (array $cambios, array $quitar) {
    config(['services.keycloak.issuer' => 'https://sso.example.test/realms/municipio']);
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem, $cambios, $quitar)])
        ->assertStatus(400);

    // No se cerró nada.
    expect(DB::table('sso_sessions')->where('kc_sid', 'sid-de-keycloak')->exists())->toBeTrue();
})->with([
    // Antes bastaba con terminar en /realms/municipio: este pasaba.
    'otro host con el mismo realm' => [['iss' => 'https://otro.example.test/realms/municipio'], []],
    'sin iss' => [[], ['iss']],
    'aud de otro cliente' => [['aud' => 'feria'], []],
    'sin aud' => [[], ['aud']],
    'sin events' => [[], ['events']],
    'events sin el evento de logout' => [['events' => ['http://schemas.openid.net/event/otro' => new stdClass]], []],
    'con nonce (un id_token no es un logout token)' => [['nonce' => 'algo'], []],
    'sin iat' => [[], ['iat']],
    'iat de hace una hora' => [['iat' => time() - 3600], []],
    'exp vencido' => [['exp' => time() - 10], []],
    'sin sid' => [[], ['sid']],
]);

it('acepta cualquiera de los emisores configurados, separados por coma', function () {
    config(['services.keycloak.issuer' => 'https://sso.example.test/realms/municipio/, http://192.0.2.10:8180/realms/municipio']);
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem, [
        'iss' => 'http://192.0.2.10:8180/realms/municipio',
    ])])->assertOk();
});

it('la vigencia del logout token se configura', function () {
    config([
        'services.keycloak.issuer' => 'https://sso.example.test/realms/municipio',
        'services.keycloak.logout_token_vigencia' => 30,
    ]);
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem, ['iat' => time() - 120])])
        ->assertStatus(400);
});

it('sin emisor configurado se conserva el comportamiento anterior: basta el realm', function () {
    // Compatibilidad: los sistemas en modo `auto` todavía no tienen el emisor
    // configurado. El resto del perfil (aud, events, nonce, iat) sí se exige.
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem, [
        'iss' => 'http://198.51.100.7:8180/realms/municipio',
    ])])->assertOk();
});

it('sin emisor configurado, otro realm sigue sin entrar', function () {
    sesionMapeada();

    $this->post('/auth/sso/backchannel', ['logout_token' => logoutToken($this->pem, [
        'iss' => 'https://sso.example.test/realms/otro',
    ])])->assertStatus(400);
});
