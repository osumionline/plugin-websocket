# Guía de inicio

Esta guía describe el arranque compatible con 2.0.0, con PHP CLI >= 8.5 y OFW ^9.12.1. Para instalar desde Packagist, consultar el [README](../README.md). El plugin no arranca un servicio por sí solo: la aplicación debe ejecutar una tarea CLI de OFW en un proceso dedicado, con el core y su configuración inicializados.

## 1. Configuración de la aplicación

En `src/Config/Config.json`, dentro de `plugins`:

```json
{
  "plugins": {
    "websocket": {
      "host": "localhost",
      "bind_address": "127.0.0.1",
      "port": 8080,
      "path": "/ws",
      "allowed_origins": ["http://localhost:4200"],
      "allow_missing_origin": false,
      "debug": true
    }
  }
}
```

La página del ejemplo debe servirse desde `http://localhost:4200`, no desde `file://`. El Origin es el de la página, no la URL WebSocket. `host` es el nombre de host del routing HTTP; `bind_address` es la interfaz TCP de escucha. Consultar [configuration.md](configuration.md) y [origin-policy.md](origin-policy.md). Utilizar `debug: false` normalmente en producción.

## 2. Componentes y registro

En el directorio de aplicación que devuelve `$core->config->getDir('app')`, crear `Websocket/actions.php` y los componentes siguiendo el autoload habitual de OFW. Por ejemplo, con el namespace de aplicación `Osumi\OsumiFramework\App\Websocket\Modules`:

`PingComponent.php`:

```php
<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Websocket\Modules;

use Osumi\OsumiFramework\Core\OComponent;
use Osumi\OsumiFramework\Web\ORequest;

final class PingComponent extends OComponent {
    public string $status = 'ok';

    /**
     * Respond to a public ping action.
     * @param ORequest $request WebSocket request.
     * @return void
     */
    public function run(ORequest $request): void {
        $this->status = 'ok';
    }
}
```

`PingTemplate.json`, junto al componente:

```json
{"status":"{{status}}","message":"pong"}
```

`LoginComponent.php` (componente sencillo con renderer propio, como en las fixtures del plugin):

```php
<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Websocket\Modules;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

final class LoginComponent {
    /**
     * Authenticate the current connection using the configured validator.
     * @param ORequest $request WebSocket request.
     * @return string JSON login result.
     */
    public function render(ORequest $request): string {
        $token = $request->getParamString('token', '') ?? '';
        return OWebsocket::authenticate($token)
            ? '{"status":"ok"}'
            : '{"status":"error","error":"unauthorized"}';
    }
}
```

`WhoAmIComponent.php`:

```php
<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Websocket\Modules;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

final class WhoAmIComponent {
    /**
     * Return only the identity of the validated current session.
     * @param ORequest $request WebSocket request.
     * @return string JSON response.
     */
    public function render(ORequest $request): string {
        return json_encode([
            'status' => 'ok',
            'id' => OWebsocket::getUserData()['id'] ?? null,
        ], JSON_THROW_ON_ERROR);
    }
}
```

`Websocket/actions.php`:

```php
<?php declare(strict_types=1);

use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\App\Websocket\Modules\PingComponent;
use Osumi\OsumiFramework\App\Websocket\Modules\LoginComponent;
use Osumi\OsumiFramework\App\Websocket\Modules\WhoAmIComponent;

OWebsocketAction::register('ping', PingComponent::class);
OWebsocketAction::register('login', LoginComponent::class);
OWebsocketAction::register('who-am-i', WhoAmIComponent::class, true);
```

Se instancia el componente y se llama a `render(ORequest)` para cada petición. El método de la petición sintética es `WS`, las cabeceras están vacías y `data` se convierte en los parámetros. El resultado debe ser un string JSON válido, no una respuesta HTTP ni un stream. Las plantillas y los parámetros específicos deben ser validados por la aplicación. La acción protegida ya ha pasado una validación de credenciales antes del render; no es necesario repetirla para leer la identidad recién validada. Nunca devolver directamente todo `getUserData()`, porque la vista de la sesión actual contiene el token.

## 3. Arranque desde una tarea CLI

Importar `Osumi\OsumiFramework\Plugins\OWebsocket` en la cabecera de la tarea de arranque. En el cuerpo de su método `run()`, usar:

```php
// Solo para una prueba local. En producción, sustituir por el servicio real.
$demoToken = getenv('WS_DEMO_TOKEN');
if (!is_string($demoToken) || trim($demoToken) === '') {
    throw new \RuntimeException('Set WS_DEMO_TOKEN for the local example.');
}
OWebsocket::setValidateMethod(
    static fn (string $token): ?array => hash_equals($demoToken, $token)
        ? ['id' => 7]
        : null
);
OWebsocket::loadActions();
OWebsocket::start();
```

Definir `WS_DEMO_TOKEN` en el entorno del proceso CLI, no en el repositorio. Este validador de demostración representa una única identidad y no debe utilizarse fuera de una prueba privada. Ejecutar la tarea con el mecanismo CLI habitual de la aplicación. `start()` bloquea hasta la parada; no invocarlo desde PHP-FPM ni desde un componente HTTP. Si se registra directamente con `OWebsocketAction::register()`, no cargar además el mismo archivo de acciones.

El servicio real debe comprobar caducidad, invalidación y pertenencia de las credenciales en el almacenamiento autoritativo. No se registra automáticamente una acción login o de suscripción. `authenticate()` no implica una sesión persistente y una autenticación fallida no elimina una asociación previa. Consultar [api.md](api.md).

## 4. Cliente de prueba

Servir la página desde el Origin permitido. En un navegador local, proporcionar el token de demostración mediante el flujo de prueba de la aplicación (no escribir credenciales reales en el código):

```javascript
function connect(demoToken) {
  const ws = new WebSocket('ws://localhost:8080/ws');
  ws.addEventListener('open', () => {
    ws.send(JSON.stringify({ action: 'login', data: { token: demoToken } }));
  });
  let loggedIn = false;
  ws.addEventListener('message', event => {
    const result = JSON.parse(event.data);
    if (!loggedIn) {
      if (result.status !== 'ok') { ws.close(); return; }
      loggedIn = true;
      ws.send(JSON.stringify({ action: 'who-am-i', data: {} }));
      return;
    }
    console.log(result);
  });
  return ws;
}
```

El ejemplo supone que login es la primera y única petición pendiente. En una aplicación con notificaciones asíncronas, definir identificadores o un protocolo para distinguir respuestas de eventos, y no asumir que cualquier mensaje siguiente corresponde a la última petición. La respuesta de `who-am-i` debe ser `{"status":"ok","id":7}`. `data: []` es inválido. El heartbeat de protocolo es manejado por el navegador automáticamente; no requiere una acción JSON ping para responder a una trama ping.

## 5. Siguientes pasos

Para añadir suscripciones, instalar `setChannelAuthorizer()` y registrar una acción protegida que llame a `joinAuthorizedChannel()`, validando además los parámetros y limitando las altas solicitadas por cada cliente. Véase [channels.md](channels.md). Usar `sendToChannel()` y `sendToUser()` desde el proceso CLI para notificaciones privadas. Si el evento nace en otro proceso, utilizar una fuente propia mediante [external-events.md](external-events.md); no llamar al método de envío en PHP-FPM esperando que llegue al servidor CLI.

Para un escenario con sockets reales sin infraestructura adicional, ejecutar `vendor/bin/phpunit --filter testExternalProducerRevocationAndReconnectLifecycle` desde el repositorio del plugin. Véase [integration-example.md](integration-example.md).

En la revisión posterior a 2.0.0, las extensiones son optativas: [correlación y validación estricta](message-format.md), [resultados detallados](delivery-results.md) y [autorización contextual](contextual-authorization.md). Consulta el [ejemplo combinado](extensions-example.md) y la [guía de actualización](migration-from-2.0.0.md).
