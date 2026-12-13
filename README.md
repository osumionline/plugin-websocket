# osumionline/plugin-websocket

Servidor WebSocket para [Osumi Framework](https://github.com/osumionline/framework), basado en Ratchet y ReactPHP. Ejecuta las acciones WebSocket mediante componentes del framework en un proceso PHP CLI independiente.

> Documentación de `main`: incluye las extensiones posteriores a 2.0.0, todavía pendientes de publicación. Para la versión publicada consulta [v2.0.0](https://github.com/osumionline/plugin-websocket/tree/v2.0.0). Si actualizas desde 1.0.1, aplica primero la [guía histórica de migración](docs/migration.md); para actualizar desde 2.0.0, consulta [la nueva guía](docs/migration-from-2.0.0.md).

## Características

- Acciones públicas y protegidas, con mensajes JSON y componentes OFW.
- Autenticación por conexión, múltiples sesiones por usuario y revocación selectiva.
- Envíos directos, broadcast y canales con autorización y deduplicación.
- Correlación opcional de errores del dispatcher y validación estricta del JSON original con vista tipada.
- Resultados detallados de distribución y autorización contextual por envío, optativos.
- Un único event loop, temporizadores, hooks de ciclo de vida y fuentes de eventos opcionales.
- Heartbeat ping/pong, control de Origin, cuotas de conexiones, límites de entrada y parada ordenada.
- Logging configurable, diagnóstico agregado y pruebas de integración con sockets reales.

## Requisitos

- PHP CLI 8.5 o superior; matriz comprobada en PHP 8.5 y 8.6.
- Osumi Framework `^9.12.1`, Composer 2.
- Para la gestión automática de SIGTERM/SIGINT, PHP CLI con `pcntl` en un sistema compatible.

La rama de desarrollo de OFW 10 ha superado la suite en PHP 8.6 en un commit concreto; aún no se declara soporte Composer para OFW 10 estable. Véase [compatibilidad](docs/compatibility.md).

## Instalación

En una aplicación OFW compatible, instalar la versión publicada de la serie 2.x desde Packagist:

```bash
composer require osumionline/plugin-websocket:^2.0
```

Las extensiones descritas en `main` requieren la revisión que las incorpora; instalar 2.0.0 no las habilita ni proporciona sus APIs. Consulta [migración desde 2.0.0](docs/migration-from-2.0.0.md) antes de habilitarlas. Para desarrollar el plugin, utilizar una copia del repositorio con `composer install`.

## Inicio rápido

En `src/Config/Config.json`, dentro de `plugins`, configurar el servidor y los orígenes reales de la página cliente:

```json
{
  "plugins": {
    "websocket": {
      "host": "localhost",
      "bind_address": "127.0.0.1",
      "port": 8080,
      "path": "/ws",
      "allowed_origins": ["http://localhost:4200"],
      "allow_missing_origin": false
    }
  }
}
```

En una tarea CLI de la aplicación con OFW inicializado, registrar acciones (los componentes son de la aplicación) y arrancar:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\App\Websocket\Modules\PingComponent;

OWebsocketAction::register('ping', PingComponent::class);
OWebsocket::start();
```

El cliente, servido desde el origen permitido en el ejemplo local, puede enviar:

```javascript
const ws = new WebSocket('ws://localhost:8080/ws');
ws.addEventListener('open', () => {
  ws.send(JSON.stringify({ action: 'ping', data: {} }));
});
ws.addEventListener('message', event => console.log(JSON.parse(event.data)));
```

`data` debe ser un objeto JSON incluso cuando esté vacío. Para el componente, autenticación, canales y arranque completo, véase la [guía de inicio](docs/getting-started.md). En producción utilizar `wss://` detrás de un proxy inverso configurado correctamente y conservar el Origin original. No utilizar el validador de demostración en una aplicación real.

## Documentación

| Documento | Contenido |
|---|---|
| [Inicio rápido](docs/getting-started.md) | Componentes, acciones y cliente de ejemplo |
| [Configuración](docs/configuration.md) | Opciones, valores predeterminados y límites |
| [Referencia API](docs/api.md) | Métodos, callbacks, retornos y ciclo de vida |
| [Formato de mensajes](docs/message-format.md) | Contrato JSON y errores |
| [Origin](docs/origin-policy.md) | Política de handshake y proxy |
| [Límites de entrada](docs/inbound-limits.md) | Tamaño, frecuencia y fragmentación |
| [Canales](docs/channels.md) | Suscripciones y envío protegido |
| [Resultados detallados](docs/delivery-results.md) | Contadores, abortos y recuperación |
| [Autorización contextual](docs/contextual-authorization.md) | Permisos por alta y por envío |
| [Ejemplo de extensiones](docs/extensions-example.md) | Correlación, JSON tipado y audiencias |
| [Eventos externos](docs/external-events.md) | Consumidores opcionales y persistencia de aplicación |
| [Ejemplo integrado](docs/integration-example.md) | Revocación externa, reconexión y recuperación |
| [Logging](docs/logging.md) | Logger y diagnóstico seguro |
| [Migración desde 1.0.1](docs/migration.md) | Cambios incompatibles, actualización y rollback |
| [Migración desde 2.0.0](docs/migration-from-2.0.0.md) | Activación progresiva y compatibilidad |
| [Despliegue](docs/deployment.md) | systemd, Nginx, Plesk y operación |
| [Compatibilidad](docs/compatibility.md) | Matriz probada y deuda de dependencias |
| [Benchmarks](docs/benchmarks.md) | Metodología y resultados históricos de 2.0.0 |
| [Benchmarks de extensiones](docs/extension-benchmarks.md) | Comparación con 2.0.0, estabilidad y limitaciones |
| [Changelog](CHANGELOG.md) | Cambios y limitaciones conocidas |
| [Preparación de publicación](docs/release-checklist.md) | Procedimiento histórico de 2.0.0 |
| [Plan de extensiones](docs/development-plan-extensions.md) | Decisiones, validaciones y siguiente publicación |
| [Plan de desarrollo](docs/development-plan.md) | Historial de decisiones y validaciones |

## Alcance

Las conexiones y suscripciones son locales al proceso WebSocket. El plugin no incorpora una base de datos, broker, autenticación persistente, replay ni confirmación de recepción por el navegador. La aplicación controla permisos de negocio, persistencia, recuperación de estado y revocación autoritativa. Los callbacks síncronos deben ser breves para no bloquear el event loop.

## Desarrollo

```bash
composer install
composer test
```

Los benchmarks son independientes de PHPUnit y utilizan un servidor aislado en loopback. Consulta la documentación antes de generar carga.

## Licencia

MIT
