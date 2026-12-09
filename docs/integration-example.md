# Integración de canales y eventos externos

Este ejemplo combina WS-08 y WS-10 en una aplicación genérica de salas. El plugin conserva el transporte, las conexiones y sus suscripciones locales al proceso CLI. La aplicación conserva el estado de negocio, las credenciales, los permisos y los eventos pendientes. No se prescribe un protocolo de juego ni una tabla de outbox concreta.

## Ejemplo reproducible sin servicios externos

Desde la raíz del repositorio, con las dependencias instaladas (PHP >= 8.5, OFW 9.12.1), ejecutar:

```bash
composer test
# O solo el escenario integrado:
vendor/bin/phpunit --filter testExternalProducerRevocationAndReconnectLifecycle
```

En Windows se puede utilizar `vendor\bin\phpunit`. La prueba arranca el servidor real en loopback y puerto efímero, con un directorio temporal privado y un watchdog. No necesita base de datos, Nginx, un broker ni acceso a Internet. El proceso de PHPUnit actúa como productor externo; `tests/Fixtures/Network/ExternalScenario.php` registra una fuente de eventos que lee un buzón simulado de una sola posición. El productor publica cada comando mediante escritura temporal y rename en el mismo directorio. Tras procesar el comando se retira el archivo y se envía una barrera pública de prueba sin contenido privado. Los clientes no disparan el envío ni la revocación mediante una acción WebSocket. La barrera permite comprobar ausencia de entregas y deduplicación sin esperas arbitrarias.

| Conexión | Usuario sintético | Credencial de prueba | Suscripciones iniciales |
|---|---|---|---|
| A | 7 | fixture-a | room:12, room:25 |
| B | 7 | fixture-a | room:12 |
| C | 7 | fixture-a2 | room:25 |
| D | 8 | fixture-b | room:12 |
| E | Anónimo | Ninguna | Ninguna |

Secuencia comprobada:

1. Cada socket se autentica y realiza las altas autorizadas que le corresponden. El productor publica `notify`: la fuente envía una notificación a la unión de las salas y otra al usuario 7. A recibe la de sala solo una vez, A/B/C reciben también la de cuenta, D solo la de sala y E ninguna de las dos.
2. El productor publica `revoke-first`: la fuente invalida primero la credencial sintética en el validador y luego invoca `revokeSession(7, 'fixture-a')`. A y B se cierran; C, D y E permanecen conectados. Se comprueba limpieza de pertenencias y orden de hooks.
3. Se abre F. La credencial revocada no permite iniciar sesión; la otra credencial de 7 sí. F no hereda suscripciones y, al publicar otro `notify`, recibe solo la notificación de cuenta. Tras una nueva alta autorizada vuelve a recibir las notificaciones de sala.
4. El productor publica `stop`. Se cierran las conexiones restantes y se verifica que la fuente de eventos, los registros y el event loop se liberan.

El buzón de archivo, las credenciales fijas, la acción de diagnóstico y las barreras son exclusivamente fixtures de tests. No son un sistema de autenticación, mecanismo de IPC ni outbox de producción. El escenario verifica reconexión y reconstrucción de suscripciones, no la recuperación del estado de negocio mediante una API REST real.

## Esquema de una aplicación real

### Arranque en el proceso CLI

En la tarea de arranque de OFW, registrar acciones, validador y autorizador antes de llamar a `start()`. Las referencias a servicios de los siguientes ejemplos son contratos ilustrativos que debe implementar la aplicación; no son APIs adicionales del plugin.

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

OWebsocket::setValidateMethod(
    static fn (string $token): ?array => $sessions->validate($token)
);
OWebsocket::setChannelAuthorizer(
    static fn (string $channel, int|string $id, array $claims): bool =>
        $permissions->canReadChannel($id, $channel, $claims)
);

// Register application login and protected subscription actions here.
// Read interval and batch size from application configuration.
if ($eventConsumerEnabled) {
    OWebsocket::addEventSource(
        $eventPollInterval,
        static fn (int $limit): array => $outbox->readPending($limit),
        static function (mixed $event) use ($dispatcher, $outbox): void {
            $dispatcher->dispatch($event);
            // Application policy: only acknowledge after the chosen dispatch
            // policy succeeds. This is not a client delivery acknowledgement.
            $outbox->markDispatched($event['id']);
        },
        $eventBatchSize
    );
}
OWebsocket::start();
```

Configure `allowed_origins` con los orígenes reales del frontend, conservar `allow_missing_origin: false` para clientes exclusivamente web y escuchar en loopback detrás del proxy inverso. Consultar [origin-policy.md](origin-policy.md) y [inbound-limits.md](inbound-limits.md). No registrar una acción que acepte altas arbitrarias sin autorización. Limitar el número de canales que puede solicitar cada cliente y validar sus parámetros. `joinAuthorizedChannel()` devuelve false tanto ante duplicado como ante denegación; una pertenencia previa no sustituye una comprobación de permisos.

### Distribución de eventos

El dispatcher de aplicación solo acepta eventos confiables y de tipo conocido; valida el esquema, traduce destinos de negocio a IDs/canales y construye el JSON. Por ejemplo, ante un cambio confirmado de sala, puede emitir:

```php
OWebsocket::sendToChannel('room:12', json_encode([
    'event' => 'room.updated',
    'eventId' => 'example-123',
    'roomId' => 12
], JSON_THROW_ON_ERROR));
```

`sendToChannels()` representa una unión de miembros autorizados; no usarla si el contenido requiere pertenecer simultáneamente a todos los canales. Un evento de cuenta puede usar `sendToUser()` con un ID resuelto por la aplicación. La llamada de transporte no es confirmación de recepción; los avisos no sustituyen el estado persistido. No incluir tokens ni metadatos sensibles en los eventos distribuidos.

Para revocaciones, primero invalidar la credencial en el almacenamiento autoritativo y confirmar la operación; después consumir el evento privado de revocación en el proceso CLI e invocar `revokeSession($userId, $token)` con la credencial exacta obtenida de forma segura. No introducir el token en logs, notificaciones ni eventos públicos. La revocación retira sockets locales, no invalida por sí misma credenciales. Si la aplicación usa un identificador de sesión distinto del token, el adaptador debe resolver la correspondencia; el plugin no la conoce. Revalidar credenciales en las entregas y acciones protegidas limita el acceso incluso si el aviso de revocación aún no se ha consumido. No asumir que una revocación se propaga automáticamente a otros procesos WebSocket.

### Reconexión y recuperación de estado

El cliente debe volver a autenticarse en cada conexión nueva y reconstruir las suscripciones autorizadas. Una estrategia de aplicación es instalar el manejador de eventos, autenticarse, suscribirse a los ámbitos relevantes y obtener una instantánea autoritativa por REST; reconciliar los avisos recibidos mientras se obtiene la instantánea mediante versiones o IDs de evento, y solicitar una nueva instantánea si se detecta un hueco. No depender de que una notificación WebSocket llegue exactamente una vez o de que los canales permanezcan tras una pérdida de conexión. El diseño de versiones, IDs, replay y sincronización corresponde a la aplicación. En caso de credenciales inválidas, obtener credenciales nuevas mediante su flujo normal, no reintentar indefinidamente el mismo token.

### Intervalos, parada y operación

Durante el desarrollo se puede no registrar el consumidor o configurar, por ejemplo, 300 segundos y un lote de 20. Son ejemplos, no valores predeterminados ni una recomendación para eventos urgentes. Un consumidor registrado consulta aunque no existan jugadores, salvo que su propia lógica decida omitir trabajo que pueda diferirse con seguridad. El intervalo largo añade latencia a las revocaciones proactivas y avisos. Ajustar tras medir el uso real. Las consultas síncronas deben ser rápidas y acotadas: bloquean el único event loop y pueden retrasar los timeouts.

Un outbox real debe escribir el evento en la misma transacción que el cambio de negocio, conservarlo frente a caídas y no mantener bloqueos de base de datos mientras se envía. Diseñar reclamaciones, reintentos, concurrencia, confirmación, caducidad y deduplicación. Ni el buzón simulado ni `addEventSource()` proporcionan estas garantías. Al detener el servidor se cancelan los timers y se limpian las conexiones y suscripciones; el estado duradero sigue siendo responsabilidad de la aplicación. Registrar de nuevo la fuente de eventos antes del siguiente `start()`.

Ver también [channels.md](channels.md), [external-events.md](external-events.md) y [logging.md](logging.md).
