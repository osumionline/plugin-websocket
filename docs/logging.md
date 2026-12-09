# Logging y diagnóstico

## Salida predeterminada

`debug: false` (default) omite las trazas normales de depuración. Los fallos del validador, de componentes, de transportes, del heartbeat, de temporizadores y listeners se registran igualmente mediante `error_log()`. `debug: true` activa además trazas de operación y rechazos de políticas; la salida de depuración predeterminada se escribe en la consola CLI. No se registra el contenido de mensajes entrantes o salientes, tokens, metadata de usuarios, IDs de usuarios o conexiones, cabeceras Origin ni detalles de excepciones. El arranque conserva el mensaje `Listening on: ...` con la dirección local real; el resto de datos de configuración sin validar y las rutas de archivos no se imprimen. Los errores que proceden de otras bibliotecas o de la propia aplicación no están controlados por este sink.

## Logger personalizado

Antes de llamar a `OWebsocket::start()`, puede registrarse un callback síncrono:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

OWebsocket::setLogger(static function (string $level, string $event, string $message): void {
    error_log(json_encode([
        'level' => $level,
        'event' => $event,
        'message' => $message,
    ], JSON_THROW_ON_ERROR));
});
```

El callback sustituye la salida predeterminada del plugin y recibe nivel (`debug` o `error`), código de evento y descripción segura. Los códigos de evento no son nombres de acción ni se construyen a partir de datos del cliente. El callback debe ser rápido, síncrono y solo de observación: no debe modificar el estado del servidor, registrar acciones, enviar mensajes, revocar sesiones o arrancar/detener el servidor. Se ejecuta sin contexto implícito de conexión y se restaura el contexto anterior únicamente si el socket exacto sigue registrado. No hay un mecanismo de sandbox para el código de aplicación. Los intentos de logging anidado se omiten para evitar recursión. Si el logger lanza un Throwable, se intenta registrar `Custom logger failed.` y el mensaje original ya saneado mediante el sink predeterminado; nunca se incluye el mensaje o traza del Throwable. No se acumulan logs ni se programan tareas para reintentarlos. No se garantiza entrega si también falla el sink predeterminado.

La configuración del logger permanece registrada entre reinicios dentro del proceso. `OWebsocket::setLogger(null)` restaura la salida predeterminada. Se utiliza un callable para no imponer dependencias de logging; puede adaptarse al logger que ya utilice la aplicación. La configuración `debug` se mantiene: los eventos de nivel debug no se generan si está desactivada, aunque haya logger personalizado. Las infracciones de política y errores de formato ordinarios se registran solo con debug para no inundar el registro por tráfico hostil. No se implementa muestreo ni rate limiting específico de errores de logging; el despliegue puede añadirlos en su sink y configurar rotación.

Ejemplos de códigos de evento:

| Nivel | Código | Significado |
|---|---|---|
| error | `validator_failed` | Excepción del validador |
| error | `component_failed` | Fallo al ejecutar el componente |
| error | `invalid_component_response` | Respuesta no válida |
| error | `transport_send_failed` | Fallo de envío |
| error | `timer_callback_failed` | Fallo de callback de timer |
| error | `lifecycle_listener_failed` | Fallo de listener |
| error | `heartbeat_failed` | Fallo de transporte o timer de heartbeat |
| debug | `upgrade_origin_denied` | Origin rechazado |
| debug | `upgrade_capacity_denied` | Cuota de upgrade agotada |
| debug | `tcp_admission_denied` | Admisión TCP denegada |
| debug | `admission_timeout` | Plazo de admisión agotado |
| debug | `inbound_limit_exceeded` | Límite de entrada excedido |
| debug | `message_rejected` | Envelope inválido |
| debug | `unknown_action` | Acción desconocida (sin incluir su nombre) |
| debug | `authorization_denied` | Acción protegida denegada |

## Diagnóstico agregado

`OWebsocket::getDiagnostics(): array` devuelve una fotografía local y síncrona de estos campos:

| Campo | Significado |
|---|---|
| `running` | Hay una ejecución de start() activa |
| `stopping` | La parada está solicitada o en curso |
| `connections` | Sockets WebSocket registrados lógicamente |
| `associated_connections` | Sockets registrados asociados a un usuario (no equivale a autenticación válida) |
| `users` | Usuarios asociados distintos |
| `actions` | Acciones registradas |
| `timers` | Temporizadores de aplicación registrados, pendientes o programados |
| `tcp_connections` | Cuota TCP ocupada en la ejecución actual |
| `upgraded_connections` | Cuota de WebSocket ocupada en admisión |
| `awaiting_first_validation` | Cuota de conexiones pendientes de primera validación |
| `channels` | Canales no vacíos registrados en el proceso |
| `channel_memberships` | Número total de suscripciones de conexiones a canales |

Los tres contadores de admisión (`tcp_connections`, `upgraded_connections`, `awaiting_first_validation`) describen las plazas reservadas por admisión y pueden incluir transportes que están cerrándose, a diferencia de los registros lógicos. Son cero sin servidor activo. El contador de timers no incluye heartbeat, admisión, shutdown ni timers de terceros. No se vuelve a validar ninguna sesión ni se consulta la BD para producir el diagnóstico. Los contadores de canales no incluyen sus nombres ni miembros. Los datos no incluyen identificadores, direcciones, tokens, nombres de acciones o metadata. No son métricas históricas de rendimiento ni se exportan automáticamente por HTTP o WebSocket.

`getDebugInfo()` conserva el formato anterior, con IDs de usuarios y conexiones y acciones registradas, aunque sin credenciales ni metadata. Debe limitarse a diagnóstico interno. Ninguno de estos métodos constituye un endpoint de administración por sí mismo; corresponde a la aplicación decidir qué información exponer y a quién.

## Tests

Los tests que heredan de WebsocketTestCase registran los mensajes del plugin en una colección de la propia prueba, restaurando el logger predeterminado durante tearDown. Las pruebas específicas del sink predeterminado y del fallback usan un archivo temporal aislado. No se desactiva `error_reporting`, no se modifica el baseline de PHPUnit y no se silencian globalmente las advertencias de PHP. Las integraciones de red conservan la salida del proceso hijo para su diagnóstico. Los mensajes de error deliberados que aparecían en Debian dejan de imprimirse en consola en las pruebas que usan el logger de captura.
