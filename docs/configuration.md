# Configuración del servidor

Todos los ajustes de transporte se leen del bloque `plugins.websocket` de la configuración de OFW al iniciar el servidor. Las opciones de política de transporte se validan antes de abrir el socket. Configurar de forma explícita los orígenes permitidos: los valores por defecto no admiten ningún cliente navegador.

## Valores predeterminados

| Opción | Predeterminado | Tipo / significado |
|---|---|---|
| `host` | `localhost` | String, host del routing HTTP |
| `bind_address` | `127.0.0.1` | Dirección IPv4/IPv6 literal de escucha |
| `port` | `8080` | Puerto 0–65535; 0 asigna uno efímero para pruebas |
| `path` | `/` | Ruta del endpoint |
| `debug` | `false` | Activar trazas de depuración |
| `handle_signals` | `true` | Manejar SIGTERM/SIGINT en CLI compatible |
| `allowed_origins` | `[]` | Lista de orígenes HTTP(S) permitidos |
| `allow_missing_origin` | `false` | Booleano; permite ausencia de cabecera Origin |
| `max_tcp_connections` | `512` | Entero no negativo; conexiones TCP reservadas |
| `max_connections` | `256` | Entero no negativo; conexiones WebSocket reservadas |
| `max_unauthenticated_connections` | `32` | Entero no negativo; pendientes de primera validación |
| `handshake_timeout` | `10` | Segundos hasta completar el upgrade |
| `authentication_timeout` | `30` | Segundos desde upgrade hasta primera validación |
| `heartbeat_interval` | `30` | Segundos hasta ping siguiente; 0 lo desactiva |
| `heartbeat_timeout` | `60` | Segundos para recibir el pong correspondiente; positivo |
| `max_message_bytes` | `65536` | Entero, entre 125 y `PHP_INT_MAX - 125` si no es 0 |
| `max_messages_per_second` | `20` | Entero no negativo, token bucket por conexión |
| `max_frames_per_second` | `100` | Entero no negativo, incluye controles |
| `max_frames_per_message` | `128` | Entero no negativo, fragmentación de datos |
| `max_json_depth` | `64` | Entero entre 3 y 512, no desactivable |

Usar tipos JSON nativos. Los límites de admisión y entrada requieren enteros no negativos (no strings numéricos ni booleanos). Los plazos de admisión y heartbeat admiten números finitos en segundos, incluso fraccionarios; los plazos de admisión admiten cero. El heartbeat también acepta strings numéricos por compatibilidad, aunque se recomienda configurar números JSON. El timeout de heartbeat debe ser positivo aunque el intervalo sea cero. Los ajustes de host, puerto, ruta y debug conservan parte de su interpretación histórica; no depender de coerciones de tipos. Una lista Origin inválida, una política de límites inválida o un bind/puerto inválido impiden el arranque. No hay recarga en caliente de estos ajustes.

## Ejemplo explícito

```json
{
  "plugins": {
    "websocket": {
      "host": "localhost",
      "bind_address": "127.0.0.1",
      "port": 8080,
      "path": "/ws",
      "debug": false,
      "handle_signals": true,
      "allowed_origins": ["https://app.example.test"],
      "allow_missing_origin": false,
      "max_tcp_connections": 512,
      "max_connections": 256,
      "max_unauthenticated_connections": 32,
      "handshake_timeout": 10,
      "authentication_timeout": 30,
      "heartbeat_interval": 30,
      "heartbeat_timeout": 60,
      "max_message_bytes": 65536,
      "max_messages_per_second": 20,
      "max_frames_per_second": 100,
      "max_frames_per_message": 128,
      "max_json_depth": 64
    }
  }
}
```

Sustituir el dominio ficticio por el real. El proxy debe reenviar upgrade y conexión WebSocket, conservar `Origin` y presentar un `Host` que coincida con el routing configurado. No exponer el puerto interno a Internet sin una necesidad explícita. Terminar TLS en el proxy y usar WSS en producción. Consultar [deployment.md](deployment.md) para Nginx y systemd y [migration.md](migration.md) para actualizar desde 1.0.1; este ejemplo no instala servicios.

## Admisión

Cero desactiva individualmente una cuota o plazo de admisión. Las cuotas son globales al proceso, no por IP o cuenta, y se liberan al cerrar el TCP físico. Una conexión en cierre puede seguir ocupando una plaza. El exceso de cuota TCP se rechaza antes del upgrade; el exceso de cuota de WebSocket o de pendientes de validación rechaza el upgrade con HTTP 503. Origin denegado devuelve HTTP 403. El timeout de handshake cierra el TCP; el de autenticación retira la conexión con motivo `authentication_timeout` y solicita su cierre. Los intentos fallidos no prolongan el plazo.

El contador de pendientes de validación es histórico: una primera llamada de validación satisfactoria libera esa cuota y cancela el plazo. No se reactiva automáticamente si la credencial expira más tarde. Una asociación confiable mediante `setUserData()` no es suficiente por sí misma. Las acciones protegidas y los envíos protegidos comprueban credenciales de nuevo; no existe polling de autenticación. Si una aplicación necesita clientes anónimos durante más tiempo, debe diseñar explícitamente su política y no desactivar todas las protecciones por comodidad.

## Heartbeat y parada

El heartbeat envía una trama ping y espera un pong coincidente antes de programar el siguiente ping. No ejecuta SQL. Si vence su plazo se retira la conexión (`heartbeat_timeout`); no se revoca su token. Los temporizadores dependen de que el event loop pueda progresar y no garantizan plazos bajo callbacks bloqueantes. La parada deja de aceptar conexiones, cancela trabajo del plugin, limpia registros, solicita cierre de transportes y concede hasta un segundo de drenaje antes del intento de cierre forzado. No garantiza recepción de mensajes pendientes.

## Entrada y capacidad

Los cuatro límites de entrada pueden desactivarse individualmente con cero; consultar [inbound-limits.md](inbound-limits.md) y [message-format.md](message-format.md). Los límites no acotan la memoria total, salida, suscripciones ni coste de la lógica de negocio. La tasa permite ráfagas (token bucket). Dimensionar con carga real, no extrapolar las cifras sintéticas de [benchmarks.md](benchmarks.md). Las fuentes externas y timers de aplicación son opcionales y se registran mediante la API, no mediante estas opciones. No hay intervalo de consulta de BD impuesto por el plugin.

## Extensiones opcionales (desde la rama posterior a 2.0.0)

No se añaden claves a Config.json. Configurar las políticas de confianza antes de `start()` mediante `setErrorCorrelation(?array $path, int $max_length = 64)`, `setStrictJson(bool $enabled, ?callable $validator = null)` y `setContextualChannelAuthorizer(?callable $authorizer)`. Correlación y validación estricta están desactivadas por defecto; el autorizador tradicional conserva su contrato. Estas políticas persisten entre arranques en el mismo proceso. El modo estricto y la extracción de correlación tienen presupuestos de análisis independientes del transporte: 65536 bytes, 32768 nodos, y la profundidad efectiva configurada. Consultar [formato de mensajes](message-format.md), [autorización contextual](contextual-authorization.md) y [migración](migration-from-2.0.0.md).
