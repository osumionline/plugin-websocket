# Referencia de la API

Referencia de la API de 2.1.0, incluidas las extensiones incorporadas desde 2.0.0. Todas las clases de la API del plugin usan el namespace `Osumi\OsumiFramework\Plugins`. Los métodos de `OWebsocket` y `OWebsocketAction` son estáticos. Las conexiones, usuarios, suscripciones, timers y listeners son locales al proceso PHP CLI. No se comparten con otros procesos, ni siquiera con otro servidor WebSocket del mismo proyecto.

## Arranque y acciones

| Método de `OWebsocket` | Contrato |
|---|---|
| `loadActions(): void` | Carga una vez `Websocket/actions.php` dentro del directorio de aplicación de OFW. Lanza RuntimeException si no existe. |
| `start(): void` | Lee configuración, abre el servidor y ejecuta el loop compartido de ReactPHP; bloquea hasta detenerse. Puede lanzar si ya está activo, la configuración es inválida o no puede abrir el socket. |
| `isRunning(): bool` | Indica que existe un servidor activo, incluso durante su parada. |
| `stop(): bool` | Solicita una parada ordenada. Devuelve true solo si inicia la parada; false si no está activo o ya está parando. |

Registrar las acciones antes de start. No mezclar un registro directo de acciones con su segunda carga desde archivo. El reinicio conserva acciones, validador, autorizador, logger y listeners; no conserva conexiones, usuarios, canales ni timers de aplicación. Registrar de nuevo los timers y las fuentes de eventos después de una parada. `loadActions()` usa `require_once`: no es un sistema de recarga dinámica de acciones. La parada no interrumpe un callback síncrono que ya se esté ejecutando. Véase [configuration.md](configuration.md).

| Método de `OWebsocketAction` | Contrato |
|---|---|
| `register(string $action, string $component_class, bool $protected = false): void` | Registra nombre y clase; elimina espacios exteriores y lanza InvalidArgumentException si están vacíos o el nombre ya existe. `true` exige autenticación fresca antes del render. |
| `exists(string $action): bool` | Comprueba un nombre exacto. |
| `get(string $action): ?array` | Definición `action`, `component_class`, `protected`, o null. |
| `getAll(): array` | Mapa de definiciones registradas; inspección interna. |
| `clear(): void` | Vacía el registro. Útil en inicialización controlada y tests, no para recargar acciones en caliente. |

La acción debe ser un componente instanciable sin argumentos que implemente `render(ORequest): string`; normalmente se usa `OComponent` de OFW y su renderer heredado. El plugin crea una instancia por petición. Las acciones protegidas validan la credencial e identidad antes de ejecutar el componente, pero el componente sigue siendo responsable de permisos de negocio, validación de parámetros y operaciones persistentes. Los componentes no pueden devolver streams ni respuestas HTTP. La respuesta se envía al socket que originó la petición, no a todas las conexiones de su usuario. Consultar [message-format.md](message-format.md) para el envelope y los seis errores estándar.


## Correlación de errores nativos (S02)

`setErrorCorrelation(?array $path, int $max_length = 64): void` habilita opcionalmente la extracción de un identificador de petición desde una ruta exacta de propiedades de objetos JSON (lista de 1 a 8 strings). Null desactiva. Política persistente entre arranques, capturada por despacho; no se retiene ningún ID entre llamadas. Los límites de longitud son 1..128 bytes y se admite únicamente un identificador ASCII acotado. Una política inválida lanza InvalidArgumentException sin sustituir la anterior. Seleccionar solo un campo dedicado no secreto. El error nativo añade `meta.requestId` únicamente si el JSON original permite recuperarlo sin ambigüedad y dentro de presupuesto; el camino satisfactorio y los errores sin ID no cambian. Véanse el formato exacto, límites y reglas de compatibilidad en [message-format.md](message-format.md#correlación-opcional-de-errores-del-dispatcher-s02). La vista tipada pública se describe en el apartado de JSON original.

## Identidad y autenticación

| Método de `OWebsocket` | Contrato |
|---|---|
| `setValidateMethod(callable $validate_method): void` | Instala el validador de credenciales. |
| `validateToken(string $token): ?array` | Ejecuta el validador sin asociar el resultado a un socket. Devuelve identidad y claims o null. |
| `authenticate(string $token): bool` | Valida y asocia la conexión actual. Emite UserAuthenticated si procede. Un intento fallido no elimina una asociación previa. |
| `isAuthenticated(): bool` | Revalida ahora la credencial e identidad asociadas a la conexión actual. Actualiza claims locales si tiene éxito. |
| `hasUserData(): bool` | Comprueba si hay una asociación, no si sigue siendo válida. |
| `setUserData(int\|string $id, string $token, array $data = []): void` | Asociación confiable desde código de servidor, sin validar credenciales; no equivale a login. Preferir authenticate para login. |
| `getUserData(int\|string\|null $id = null): ?array` | Sin ID, identidad, token y claims de la sesión actual. Con ID, vista compartida del usuario sin token. Null si no existe. |
| `getCurrentConnectionId(): int\|string\|null` | Identificador local de la conexión del contexto actual, o null. No es una identidad persistente. |

El validador esperado tiene firma `function (string $token): ?array`. Devuelve null si no es válido y, si lo es, un array con `id` entero o string no vacío y claims opcionales. Los tokens son opacos; no se recortan para compararlos, pero se rechazan los vacíos o formados solo por espacios. No se deben incluir secretos adicionales en los claims. La clave `token` devuelta por el validador se elimina; el plugin usa la credencial original. El validador se ejecuta sin contexto implícito, las excepciones se registran sin su detalle y la validación falla de forma cerrada.

Cada socket tiene su propio token, incluso si comparte usuario. `isAuthenticated()` no adopta silenciosamente otra identidad si el token devuelve un ID diferente. `hasUserData()` y `getUserData($id)` nunca son pruebas de autorización: la vista por usuario puede contener metadata histórica de varias sesiones. Dentro de una acción protegida, se puede leer el ID y los claims de la sesión recién validada mediante `getUserData()`; no devolver ni registrar el array completo porque contiene el token. No hay caché de validación ni un proceso que revalide continuamente; los envíos protegidos y acciones protegidas hacen sus comprobaciones cuando se solicitan. Un fallo de validación posterior por sí solo no cierra el socket ni borra sus asociaciones.

## Revocación

| Método de `OWebsocket` | Contrato |
|---|---|
| `revokeConnection(int\|string $connection_id): bool` | Retira un socket actualmente registrado (también anónimo) y solicita cierre; true si lo retiró. |
| `revokeSession(int\|string $id, string $token): int` | Retira las conexiones de ese usuario con esa credencial exacta. |
| `revokeUser(int\|string $id): int` | Retira todas las conexiones de un usuario. |
| `clearUserData(int\|string\|null $id = null): void` | Fachada histórica: revoca todas las conexiones del usuario explícito o del asociado al contexto actual. |

Los números devueltos cuentan conexiones retiradas lógicamente, no confirmaciones TCP. Una revocación local no invalida tokens en la base de datos ni impide nuevas autenticaciones. Primero invalidar la credencial en el almacenamiento autoritativo si debe impedirse su reutilización; después notificar al proceso WebSocket y revocar. La operación retira suscripciones antes de los hooks. No usar `clearUserData()` como logout de un único dispositivo si se desea preservar otras sesiones.

## Envío

| Método de `OWebsocket` | Destinatarios y retorno |
|---|---|
| `send(string $json): void` | Socket del contexto actual, sin comprobación adicional de autenticación. |
| `sendAuthenticated(string $json): bool` | Socket actual con validación fresca; true si se aceptó la llamada de envío. |
| `sendToUser(int\|string $id, string $json): void` | Sockets del usuario que pasan individualmente una validación fresca. |
| `broadcast(string $json): void` | Todos los sockets registrados, incluidos anónimos. Solo información pública. |
| `broadcastAuthenticated(string $json): void` | Sockets que pasan individualmente una validación fresca. |
| `sendToChannel(string $channel, string $json): int` | Miembros que pasan credenciales y permisos de canal. |
| `sendToChannels(array $channels, string $json): int` | Unión de canales, una entrega por conexión autorizada. |
| `sendToChannelDetailed(string $channel, string $json, ?OWebsocketChannelContext $context = null): OWebsocketDeliveryResult` | Mismo envío protegido con resultado agregado. |
| `sendToChannelsDetailed(array $channels, string $json, ?OWebsocketChannelContext $context = null): OWebsocketDeliveryResult` | Unión protegida con contadores por socket y motivo de aborto. |
| `isValidJson(string $json): bool` | Comprueba JSON válido con el decoder general de PHP; no valida el envelope de petición. |

Las operaciones requieren JSON válido. Si el destino no existe, no pasa las comprobaciones o el servidor está parando, no se realiza su envío. Los retornos bool/int indican aceptación de llamada por el transporte, no recepción del navegador; los métodos void no devuelven un contador. El fallo de transporte retira el socket afectado y no debe bloquear a otros destinatarios. Los métodos directos y broadcast públicos no sustituyen autorización de la aplicación. La respuesta de una acción protegida se basa en la validación al inicio del despacho y comprueba que la asociación original siga vigente antes de enviarla; no vuelve a validar el token automáticamente al final del render. La aplicación debe mantener la consistencia de permisos y transacciones que requiera cada acción.

Los métodos detallados devuelven un resultado inmutable de una llamada, sin IDs, canales, credenciales ni cuerpo. Distinguen ausencia de destinatarios, denegaciones, snapshots obsoletos, fallos técnicos, aceptación del transporte e interrupción del lote. No modifican las firmas ni el retorno de los métodos tradicionales. Consultar [resultados de distribución](delivery-results.md) para invariantes, precedencia, ejemplos y límites.

## Canales

| Método de `OWebsocket` | Contrato |
|---|---|
| `setChannelAuthorizer(?callable $authorizer): void` | Política tradicional de alta y entrega, sustituye la contextual. Null desactiva ambas. |
| `setContextualChannelAuthorizer(?callable $authorizer): void` | Política alternativa con operación y contexto explícito; requiere contexto en los envíos. Null desactiva ambas. |
| `joinChannel(string $channel, int\|string\|null $connection_id = null): bool` | Alta de confianza, incluso anónima. True si crea una pertenencia nueva. |
| `joinAuthorizedChannel(string $channel, int\|string\|null $connection_id = null): bool` | Alta con credenciales y política; false si falta permiso, conexión, política o ya existe. |
| `leaveChannel(string $channel, int\|string\|null $connection_id = null): bool` | True si retira una pertenencia. |
| `getChannelConnections(string $channel): array` | Lista de IDs de miembros, no prueba de autorización. |
| `getConnectionChannels(int\|string\|null $connection_id = null): array` | Lista de canales del socket seleccionado. |
| `removeConnectionFromAllChannels(int\|string\|null $connection_id = null): int` | Número de pertenencias eliminadas. No cierra el socket. |

El autorizador tradicional tiene firma `function (string $channel, int|string $id, array $claims): bool`. Recibe claims actuales sin los campos reservados id/token y sin contexto implícito. Solo true estricto autoriza; ausencia o excepción deniega. La autorización se comprueba de nuevo en el envío incluso si el alta fue de confianza. No se añaden acciones de cliente automáticamente. Los nombres deben cumplir `[A-Za-z][A-Za-z0-9._:-]{0,127}`; la lista múltiple debe ser una lista de strings. Los nombres/listas inválidos lanzan InvalidArgumentException. La pertenencia se elimina ante desconexión, primera asociación, cambio de usuario o token. El envío múltiple es unión, no intersección. Véase [channels.md](channels.md) para detalles de snapshots, permisos y limpieza. Los métodos de pertenencia usan contexto actual si el ID es null; desde un timer o hook seleccionar explícitamente una conexión válida, teniendo presente que los IDs pueden reutilizarse.

La modalidad opcional contextual recibe además `OWebsocketChannelOperation $operation` y `?OWebsocketChannelContext $context`. Un alta recibe `Join` y null; un envío recibe `Send` y un contexto explícito. No se ignora contexto con política tradicional ni se permite envío sin contexto con política contextual. Véase [autorización contextual](contextual-authorization.md) para firmas, presupuestos, guardias y ejemplos.

## Temporizadores y eventos externos

| Método de `OWebsocket` | Contrato |
|---|---|
| `addTimer(float $interval, callable $callback): int` | Una ejecución después del intervalo. |
| `addPeriodicTimer(float $interval, callable $callback): int` | Ejecución repetida, primera después del intervalo. |
| `addEventSource(float $interval, callable $poll, callable $consume, int $max_events = 100): int` | Fuente opcional con lote acotado y un timer periódico. |
| `hasTimer(int $id): bool` | True si existe un timer pendiente o programado. |
| `cancelTimer(int $id): bool` | True si retira un timer existente. |

Los intervalos deben ser positivos y finitos, en segundos; se admiten fracciones. Registrar antes de start deja los timers pendientes hasta asociar el loop; no se crea un segundo loop. Una ejecución única se retira antes de llamar a su callback. Una excepción se registra y no cancela por sí sola el timer periódico. El registro durante la parada se rechaza. Los callbacks `function (): void` se ejecutan sin conexión implícita; no almacenar un socket o manipular el contexto para simular una conexión. Las fuentes esperan `poll(int $limit): array` (lista de longitud <= límite) y `consume(mixed $event): void`; `max_events` debe ser positivo. Un lote inválido se rechaza completo, una excepción aborta el lote, y cancelación/parada evita procesar los elementos restantes. La aplicación implementa lectura, confirmación y reintentos. Véase [external-events.md](external-events.md).

## Hooks de ciclo de vida

`on(OWebsocketLifecycleEvent $event, callable $listener): int` registra un listener para una transición y devuelve su identificador. `off(int $id): bool` retira un listener existente. El callback recibe `OWebsocketLifecycleNotification`, una instantánea readonly, sin objeto de transporte, token ni claims.

| Caso del enum `OWebsocketLifecycleEvent` | Valor | Significado |
|---|---|---|
| `ConnectionOpened` | `connection_opened` | WebSocket registrado, inicialmente anónimo |
| `UserAssociated` | `user_associated` | Nueva asociación de identidad |
| `UserAuthenticated` | `user_authenticated` | Autenticación explícita satisfactoria en authenticate, no cada revalidación |
| `UserDisassociated` | `user_disassociated` | Asociación retirada |
| `ConnectionClosed` | `connection_closed` | Registro lógico retirado, no confirmación TCP |
| `ConnectionError` | `connection_error` | Retirada por error de transporte |
| `SessionRevoked` | `session_revoked` | Resumen de revocación de una credencial con conexiones retiradas |
| `UserRevoked` | `user_revoked` | Resumen de revocación de usuario con conexiones retiradas |

Propiedades de la notificación: `event` (enum), `connection_id` (`int|string|null`), `user_id` (`int|string|null`), `user_connection_count` (`?int`) y `reason` (`string`). El ID de conexión es null en eventos agregados. El contador expresa asociaciones después de la transición, no sesiones autenticadas ni un estado vivo. Los motivos de retirada incluyen `transport_closed`, `transport_error`, `manual_remove`, `server_stop`, `identity_changed`, `connection_revoked`, `session_revoked`, `user_revoked`, `user_clear`, `heartbeat_timeout`, `authentication_timeout` y los cuatro motivos de [inbound-limits.md](inbound-limits.md).

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification;

$listener = OWebsocket::on(
    OWebsocketLifecycleEvent::ConnectionClosed,
    static function (OWebsocketLifecycleNotification $event): void {
        // Observe an already committed transition; do not log private IDs.
        error_log('WebSocket connection closed: ' . $event->reason);
    }
);
// OWebsocket::off($listener); // Remove when no longer needed.
```

Los listeners se ejecutan síncronamente sin contexto implícito. Las transiciones se confirman antes de entregar las notificaciones; en revocaciones múltiples se retira el lote completo antes de notificar. Las notificaciones se entregan en orden FIFO; las reentrantes se encolan tras las pendientes. Un listener añadido durante la entrega puede recibir el siguiente evento, uno retirado deja de participar. Las excepciones de listeners se aíslan y registran. Los hooks son observación, no confirmación de persistencia ni mecanismo de autorización. No usar su instantánea como si fuese el estado actual al iniciar operaciones posteriores.

## Logging y diagnóstico

| Método de `OWebsocket` | Contrato |
|---|---|
| `setLogger(?callable $logger): void` | Instala `function (string $level, string $event, string $message): void` o restaura el sink predeterminado con null. |
| `getDiagnostics(): array` | Contadores agregados sin tokens, IDs, nombres de canales ni claims. |
| `getDebugInfo(): string` | JSON de diagnóstico detallado con IDs y acciones, sin tokens ni claims. Uso interno restringido. |

El logger recibe códigos estables y mensajes saneados; se ejecuta sin contexto implícito y no debe modificar el estado. Las trazas debug requieren `debug: true`; los errores se registran también con debug desactivado. No se garantiza entrega si fallan los sinks. Véase [logging.md](logging.md) para campos y eventos.

## Métodos de bajo nivel

Por compatibilidad y por necesidades del transporte, algunas funciones son públicas pero no son una API habitual de aplicación. `addConnection`, `setCurrentConnectionId`, `withConnectionContext`, `isRegisteredConnection`, `removeConnection`, `removeConnectionObject`, `closeConnectionObject`, `timeoutConnectionObject`, `authenticationTimeoutConnectionObject`, `rejectInboundConnection`, `handleMessage`, `createRequest` y `debug` se emplean por el transporte, dispatcher o tests. No registrar manualmente conexiones Ratchet desde un componente ni cambiar el contexto para enviar datos a otros usuarios. En particular, `removeConnection()` retira el registro del contexto actual sin cerrar necesariamente el transporte: usar `revokeConnection()` para expulsar un socket. `createRequest(array $data): ORequest` construye la petición sintética WS; no es una ruta HTTP. Las demás clases de servidor, admisión, buffers, heartbeat, logging y registros son detalles de implementación, no una API de extensión estable. Las extensiones deben utilizar la fachada, hooks, callbacks y timers documentados.

## JSON original y validación estricta opcional (S03)

| Método de `OWebsocket` | Contrato |
|---|---|
| `setStrictJson(bool $enabled, ?callable $validator = null): void` | Desactivado por defecto. Habilita análisis estructural original, con presupuestos finitos. El validador opcional recibe `(string $action, OWebsocketJsonValue $root): bool`. Configurarlo desde código de confianza; pasar un validador con `false` lanza InvalidArgumentException sin alterar la política. Persiste entre ejecuciones del servidor, como el validador de tokens. |
| `getOriginalJson(ORequest $request): ?OWebsocketJsonValue` | Raíz tipada inmutable del JSON original para el objeto exacto recibido durante el render del componente. Null en modo legacy, para otra petición o una vez terminado el render (también si lanza). |

`OWebsocketJsonValue` expone `type: OWebsocketJsonType` y los siguientes métodos. No construir nodos manualmente: su constructor es interno. Los valores entregados por el analizador son inmutables; no modificar ORequest ni convertir los números de la vista implícitamente.

| Método | Contrato |
|---|---|
| `getProperty(string $name): ?OWebsocketJsonValue` | Propiedad de objeto por nombre exacto decodificado, incluso si es numérico. PHP null si no existe o no es objeto. |
| `getPropertyNames(): ?array` | Lista de nombres string en orden original, null si no es objeto. |
| `getItems(): ?array` | Lista de nodos inmutables, null si no es array. |
| `getString(): ?string` | Cadena JSON decodificada, sin coerción. |
| `getNumber(): ?string` | Lexema numérico original exacto, no una cadena JSON ni un float convertido. |
| `getBoolean(): ?bool` | Booleano JSON original, incluso false. |

El enum `OWebsocketJsonType` tiene `Object`, `Array`, `String`, `Number`, `Boolean`, `Null`. Un null JSON es un nodo de tipo `Null`, diferente de la ausencia (PHP null). Cada getter devuelve null si no corresponde al tipo solicitado. Los nombres se comparan después de decodificar escapes, no se normaliza Unicode. La vista conserva tipos, números y estructura, no el espaciado original ni la grafía escapada de strings.

El callback de contrato es síncrono, observacional y sin contexto implícito de conexión; no sustituye al validador de tokens, ni concede permisos de negocio. Se invoca únicamente para acciones registradas con envelope válido y, si son protegidas, después de autenticar. Solo true permite continuar; false retorna `bad_request`; excepción, retorno no booleano o invocación recursiva del validador retorna `server_error`. Las excepciones se registran saneadas. No mutar política, acciones o conexiones desde callbacks. Las comprobaciones de identidad/revisión y parada evitan despachar una petición tras sustituir su asociación durante la validación. Cada despacho captura su política al entrar.

La vista está asociada a un ORequest exacto, no al último mensaje ni al ID de socket. El plugin retira su referencia al salir del render, también ante excepciones y renders anidados. La aplicación no debe retenerla, serializarla, registrar sus valores ni utilizarla como autoridad de identidad. Si el código de aplicación guarda una referencia, el plugin no puede revocarla. Los parámetros históricos de ORequest no cambian: para comprobar precisión/tipos se debe utilizar la vista tipada. Véase [formato y ejemplos](message-format.md).
