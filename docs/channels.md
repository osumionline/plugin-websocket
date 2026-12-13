# Canales y suscripciones

## Alcance

Los canales son agrupaciones en memoria de conexiones WebSocket dentro de un único proceso. No representan usuarios, permisos, grupos persistentes ni entidades del dominio. Cada socket puede pertenecer a varios canales; dos sockets del mismo usuario pueden tener suscripciones distintas. Los canales se crean al añadir el primer miembro y se eliminan al retirar el último. Las suscripciones no sobreviven a la desconexión o al reinicio.

Los nombres son sensibles a mayúsculas y minúsculas, tienen entre 1 y 128 caracteres ASCII, comienzan con una letra y después admiten letras, números, punto, guion, guion bajo y dos puntos. Ejemplos: `room:12`, `account:45`. No se normalizan ni se interpretan comodines, espacios o jerarquías. Los nombres inválidos lanzan `InvalidArgumentException` con un mensaje genérico.

## API de pertenencia

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

// Dentro de un componente cuyo permiso de negocio ya ha comprobado la aplicación:
OWebsocket::joinChannel('room:12');
OWebsocket::joinChannel('account:45');
OWebsocket::getConnectionChannels(); // ['room:12', 'account:45']
OWebsocket::leaveChannel('room:12');
OWebsocket::removeConnectionFromAllChannels();
```

| Método | Resultado |
|---|---|
| `joinChannel(string $channel, int|string|null $connection_id = null): bool` | true si crea una suscripción nueva; false si no existe el socket, está repetida o el servidor se está deteniendo |
| `leaveChannel(string $channel, int|string|null $connection_id = null): bool` | true si retira una suscripción existente |
| `getChannelConnections(string $channel): array` | Lista de IDs de conexiones del canal en orden de alta; vacía si no existe |
| `getConnectionChannels(int|string|null $connection_id = null): array` | Lista de canales del socket en orden de alta; vacía si no existe el socket |
| `removeConnectionFromAllChannels(int|string|null $connection_id = null): int` | Número de suscripciones retiradas, cero si no existe el socket |

El parámetro opcional de conexión selecciona el contexto actual cuando es null; un ID explícito selecciona ese socket actualmente registrado sin cambiar el contexto de la llamada. En timers y hooks no hay contexto implícito, por lo que se requiere un ID explícito para estas operaciones. No utilizar un ID antiguo guardado como si fuera una identidad estable: el transporte puede reutilizar IDs. Las listas son snapshots para inspección interna, no permisos ni destinatarios seguros para enviar posteriormente.

## Ciclo de vida y seguridad

Se utiliza la identidad del objeto de conexión en los índices internos. Cada pertenencia es única, con índice inverso para que la limpieza no tenga que recorrer todos los canales. Un cierre tardío de un socket anterior no elimina las pertenencias de un socket nuevo con el mismo ID. El registro se limpia en todas las rutas de retirada lógica, incluidos cierres normales, errores, revocaciones, timeouts, parada y reinicio. Se retiran todas las pertenencias afectadas antes de entregar las notificaciones de retirada. Se limpian también al asociar por primera vez una identidad, cambiar de usuario o cambiar de token (aunque sea el mismo usuario); una actualización de metadata o reautenticación con la misma identidad y token no elimina las suscripciones. Un intento de login fallido no cambia la asociación previa. Una validación fallida posterior tampoco revoca automáticamente la pertenencia; no debe interpretarse como autorización vigente.

Las primitivas de registro del bloque 5.1 son operaciones de servidor de confianza; `joinChannel()` no valida tokens ni permisos y permite sockets anónimos. Usar `joinAuthorizedChannel()` para altas sujetas a la política. No se registra ninguna acción pública `join` o `leave`, ni se expone el listado de miembros a clientes. No usar nombres que contengan secretos. No usar `getChannelConnections()` junto con envíos públicos como sustituto de la autorización.

Los índices son locales, sin persistencia, SQL, polling ni timers nuevos. No hay un límite adicional de suscripciones: el código de aplicación debe acotar sus altas, especialmente si sus decisiones dependen de datos recibidos. `getDiagnostics()` incluye `channels` (canales no vacíos) y `channel_memberships` (suscripciones totales), sin nombres ni IDs. El formato de `getDebugInfo()` se conserva.


## Autorización y entrega protegida (5.2)

```php
OWebsocket::setChannelAuthorizer(static function (string $channel, int|string $id, array $claims): bool {
    // Synthetic example only: use application-specific permissions in production.
    return $channel === 'room:12' && $id === 7;
});
OWebsocket::joinAuthorizedChannel('room:12');
$count = OWebsocket::sendToChannel('room:12', '{"event":"changed"}');
$count = OWebsocket::sendToChannels(['room:12', 'account:45'], '{"event":"changed"}');
```

`setChannelAuthorizer(?callable $authorizer): void` instala una política síncrona común para altas autorizadas y entrega. Solo `true` estricto permite acceso. Recibe nombre de canal, ID validado y claims locales actualizados (sin los campos reservados id/token), sin contexto implícito. Debe ser rápida, observacional y no incluir secretos en los claims. La aplicación decide permisos de negocio, incluidos permisos de lectura, no el plugin. Un callback ausente, excepción, resultado distinto de true o sustitución de política deniega la operación; la excepción se registra con `channel_authorizer_failed` sin datos privados. Las llamadas protegidas recursivas desde el autorizador se rechazan. La política persiste entre ejecuciones del servidor, como el validador. `setChannelAuthorizer(null)` deshabilita las operaciones protegidas de canal, no elimina pertenencias.

`joinAuthorizedChannel(string $channel, int|string|null $connection_id = null): bool` valida credenciales y permisos antes de una nueva pertenencia. Devuelve false si falta conexión/política, hay duplicado, no se autoriza o el estado cambia durante los callbacks. No revalida un alta duplicada; no usar el retorno como prueba de autenticación. `joinChannel()` sigue siendo una primitiva de confianza sin autorización; tampoco permite saltarse las comprobaciones de envío. No hay una API de envío público a canales.

`sendToChannel(string $channel, string $json): int` y `sendToChannels(array $channels, string $json): int` funcionan también desde timers sin conexión actual. La segunda recibe una lista de strings, valida todos los nombres antes de ejecutar callbacks y deduplica canales. Ambas devuelven cantidad de llamadas de transporte exitosas, no acuses ni garantía de recepción. JSON inválido, lista vacía, falta de política/registro o parada retornan 0; lista/nombre inválidos lanzan InvalidArgumentException. Una política ausente no provoca llamadas al validador. Cada candidato se valida una vez por lote y se comprueba permiso en sus pertenencias seleccionadas hasta obtener un permiso válido. La unión entrega un único mensaje por socket, no por usuario: **el contenido debe ser apropiado para cualquier miembro autorizado de cualquiera de los canales seleccionados**, no para la intersección. No se evalúa permiso en canales ajenos al lote.

Se capturan objetos exactos, revisiones de asociación y marcas de pertenencia antes de los callbacks. Una baja seguida de alta es una pertenencia nueva y no hereda el envío pendiente. Se comprueba de nuevo la pertenencia exacta y la asociación después de validar/autorizar; las altas posteriores no se incluyen en el lote. Sustituir la política o el validador invalida el envío pendiente. El fallo de transporte retira el socket y no impide otras entregas. Credenciales o permisos denegados omiten ese destinatario, sin eliminar automáticamente su pertenencia ni cerrar su transporte. La aplicación puede retirar altas o revocar sesiones de forma explícita. No se almacena autorización entre envíos ni se introducen polling, SQL, temporizadores obligatorios o dependencias. Los callbacks síncronos no son transacciones: no pueden retirar datos ya encolados y el código de aplicación debe garantizar consistencia de permisos externos. El control es local al proceso.

## Resultados detallados y política contextual

Para distinguir una entrega vacía o denegada de un fallo técnico, utilizar `sendToChannelDetailed()` / `sendToChannelsDetailed()`; véase [resultados detallados](delivery-results.md). El retorno cuenta llamadas de transporte aceptadas, no acuses del cliente. El autorizador tradicional sigue recibiendo tres argumentos y la API histórica devuelve int.

La aplicación puede sustituirlo por `setContextualChannelAuthorizer()` y diferenciar permisos de alta y de envío. En esa modalidad los métodos de envío tradicionales sin contexto devuelven 0; el resultado detallado informa `context_required`. Preparar primero todos los consumidores de distribución y utilizar [el contexto explícito](contextual-authorization.md), no variables globales temporales.
