# Ejemplo integrado de las extensiones WebSocket

Este ejemplo combina correlación nativa, JSON estricto, resultado detallado y autorización contextual en una aplicación genérica. Complementa [inicio rápido](getting-started.md) y [el ejemplo de productor externo](integration-example.md). No es un servidor autónomo ni una política completa de documentos: se presupone una tarea OFW CLI inicializada, un login de la aplicación y su validador real de credenciales. Los ejemplos son código de aplicación, no nuevos métodos del plugin.

## 1. Políticas de arranque

Tras configurar el validador de tokens, registrar las políticas antes de `start()`. En este escenario, los claims frescos del validador incluyen `reader: true` para los usuarios que pueden suscribirse a avisos. Nunca aceptar esos claims desde el cuerpo de una petición cliente. La aplicación debe configurar sus reglas reales de lectura; el criterio sintético solo ilustra una audiencia individual.

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelContext;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonValue;

OWebsocket::setErrorCorrelation(['data', 'requestId'], 36);
OWebsocket::setStrictJson(true, static function (
    string $action,
    OWebsocketJsonValue $root
): bool {
    if (!in_array($action, ['example.subscribe', 'example.inspect'], true)) {
        return true; // Other action contracts belong to the application.
    }
    $data = $root->getProperty('data');
    $id = $data?->getProperty('requestId')?->getString();
    if ($id === null || strlen($id) > 36
        || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/', $id) !== 1
        || array_diff($root->getPropertyNames() ?? [], ['action', 'data']) !== []) {
        return false;
    }
    if ($action === 'example.subscribe') {
        return array_diff($data->getPropertyNames() ?? [], ['requestId']) === [];
    }
    return array_diff(
        $data->getPropertyNames() ?? [],
        ['requestId', 'revision', 'enabled']
    ) === []
        && preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $data->getProperty('revision')?->getString() ?? '') === 1
        && $data->getProperty('enabled')?->getBoolean() !== null;
});
OWebsocket::setContextualChannelAuthorizer(static function (
    string $channel,
    int|string $id,
    array $claims,
    OWebsocketChannelOperation $operation,
    ?OWebsocketChannelContext $context
): bool {
    if ($channel !== 'documents:changes' || ($claims['reader'] ?? false) !== true) {
        return false;
    }
    return $operation === OWebsocketChannelOperation::Join
        || ($context !== null && $context->get('kind') === 'document.changed'
            && $context->get('recipient') === $id);
});

// Register the example classes defined in section 2 alongside existing actions.
OWebsocketAction::register('example.subscribe', ExampleSubscribeComponent::class, true);
OWebsocketAction::register('example.inspect', ExampleInspectComponent::class, true);
// Register application timers/sources before starting the server as usual.
// OWebsocket::start();
```

El callback estricto valida los tipos y los nombres permitidos, no autentica ni realiza operaciones persistentes. Para la revisión de ejemplo se define una cadena decimal de hasta 20 dígitos, no un rango de BIGINT concreto. Si el contrato de negocio exige un rango, debe comprobarlo además. Los dos callbacks son síncronos y no disponen de contexto implícito de socket. El resto de acciones de la aplicación conserva sus propios validadores de parámetros; el rechazo estructural global sigue afectando a todas las acciones.

## 2. Componentes de ejemplo

Colocar las clases en archivos autoloaded por la aplicación o declararlas antes de registrar las acciones. Los componentes ilustran la interfaz `render(ORequest): string`; se puede trasladar la misma lógica a componentes OFW con sus templates. Usar los namespaces de la aplicación si se separan los archivos, y registrar las clases correspondientes.

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

final class ExampleSubscribeComponent {
    public function render(ORequest $request): string {
        $id = OWebsocket::getOriginalJson($request)
            ?->getProperty('data')?->getProperty('requestId')?->getString();
        if ($id === null) {
            throw new LogicException('Expected validated request ID.');
        }
        $joined = OWebsocket::joinAuthorizedChannel('documents:changes');
        return json_encode([
            'type' => 'response',
            'status' => $joined ? 'ok' : 'error',
            'data' => ['joined' => $joined],
            'meta' => ['requestId' => $id],
        ], JSON_THROW_ON_ERROR);
    }
}

final class ExampleInspectComponent {
    public function render(ORequest $request): string {
        $data = OWebsocket::getOriginalJson($request)?->getProperty('data');
        $id = $data?->getProperty('requestId')?->getString();
        $revision = $data?->getProperty('revision')?->getString();
        $enabled = $data?->getProperty('enabled')?->getBoolean();
        if ($id === null || $revision === null || $enabled === null) {
            throw new LogicException('Expected validated input.');
        }
        // Echo the validated values only; no document access or mutation.
        return json_encode([
            'type' => 'response',
            'status' => 'ok',
            'data' => ['revision' => $revision, 'enabled' => $enabled],
            'meta' => ['requestId' => $id],
        ], JSON_THROW_ON_ERROR);
    }
}
```

La vista se consulta durante el render con su petición exacta y no se conserva después. El componente `subscribe` intenta crear una pertenencia nueva; false también puede significar alta repetida. La aplicación debe decidir si quiere una operación idempotente y comprobar los permisos necesarios, sin interpretar ese booleano como autenticación. `inspect` muestra que `false` es un valor válido y que una cadena decimal grande no tiene que convertirse a un entero o float.

## 3. Mensajes de ejemplo

Después de un login válido y para una conexión con los claims adecuados:

```json
{"action":"example.subscribe","data":{"requestId":"req-1"}}
```

Respuesta de aplicación al crear la pertenencia:

```json
{"type":"response","status":"ok","data":{"joined":true},"meta":{"requestId":"req-1"}}
```

```json
{"action":"example.inspect","data":{"requestId":"req-2","revision":"9223372036854775808","enabled":false}}
```

Respuesta de aplicación:

```json
{"type":"response","status":"ok","data":{"revision":"9223372036854775808","enabled":false},"meta":{"requestId":"req-2"}}
```

El plugin no genera estas respuestas de éxito; las construye el componente. Si se envía la revisión como número en lugar de cadena o `enabled` como string, el contrato de ejemplo retorna `bad_request`:

```json
{"action":"example.inspect","data":{"requestId":"req-3","revision":9223372036854775808,"enabled":"false"}}
```

Error del dispatcher (con autenticación válida):

```json
{"status":"error","error":"bad_request","meta":{"requestId":"req-3"}}
```

Una propiedad duplicada provoca `bad_request` sin meta, incluso si ambos valores coinciden. JSON malformado produce `invalid_json` sin meta. Una acción no registrada y un ID inequívoco producen `unknown_action` correlacionado. Un cliente sin sesión válida para una acción protegida recibe `unauthorized` si el envelope y el análisis estructural son válidos.

## 4. Distribuir un acontecimiento de aplicación

Este código se ejecuta dentro del proceso WebSocket desde un servicio, timer o consumidor de una fuente de eventos, no desde PHP-FPM. El destinatario y documento deben proceder de un acontecimiento autorizado y validado por la aplicación, no de parámetros sin verificar del navegador. La función es ilustrativa: la comprobación real del permiso sobre el documento, y su consistencia con el contexto/payload, pertenece a la aplicación. Aquí se distribuye solo una señal de cambio, no contenido del documento.

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelContext;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryResult;

function distributeExampleEvent(int|string $recipient, string $documentId): OWebsocketDeliveryResult {
    $payload = json_encode([
        'type' => 'event',
        'event' => 'document.changed',
        'data' => ['documentId' => $documentId],
    ], JSON_THROW_ON_ERROR);
    $context = new OWebsocketChannelContext([
        'kind' => 'document.changed',
        'recipient' => $recipient,
    ]);
    return OWebsocket::sendToChannelDetailed('documents:changes', $payload, $context);
}
```

Si hay tres conexiones suscritas y válidas de tres usuarios con IDs enteros 42, 43 y 44, una llamada `distributeExampleEvent(42, '1050')` debe producir `candidates = 3`, `authorized = 1`, `accepted = 1`, `denied = 2`, suponiendo que el transporte no lance y no haya cambios de estado. Una llamada posterior para el usuario 43 seleccionará su conexión sin cambiar suscripciones. El ID debe coincidir estrictamente en tipo y valor con el devuelto por el validador. Dos sockets válidos del usuario 42 son dos candidatos y pueden recibir cada uno una notificación; el recuento no es de usuarios únicos.

## 5. Interpretar el resultado y gestionar el cliente

El consumidor puede separar los fallos de entrega de una audiencia vacía o denegada. Por ejemplo, este criterio conservador identifica incidencias que requieren la política de recuperación de la aplicación, no una orden de reintento:

```php
$needsReview = $result->aborted
    || $result->unprocessed > 0
    || $result->skipped > 0
    || $result->authenticationFailures > 0
    || $result->authorizationFailures > 0
    || $result->transportFailures > 0
    || $result->authorizationAttemptFailures > 0;
```

`$result` es el resultado de una sola llamada a `distributeExampleEvent()`. El fallo de un intento individual puede coexistir con un envío válido por otro canal. La aplicación debe distinguir su política de observación y recuperación de la confirmación de transporte. Un resultado sin incidencias puede tener cero destinatarios; nunca demuestra que un navegador haya recibido el evento. Si se usa outbox, el criterio de confirmación y recuperación de lotes parciales es del consumidor, no del plugin. Ver [resultados detallados](delivery-results.md) y [eventos externos](external-events.md).

En el navegador, mantener un conjunto acotado de peticiones pendientes por ID y separar los mensajes de aplicación `type: response`, `type: event` y los errores nativos `status: error` sin `type`. Este envelope es solo el contrato de ejemplo. Una respuesta o error correlacionable resuelve exclusivamente su ID pendiente; no resolver otra petición por orden de llegada. Un error sin meta, timeout o cierre deja incierto el resultado de operaciones pendientes; recuperarlas mediante el estado autoritativo de la aplicación y no repetir mutaciones automáticamente. Ignorar respuestas de IDs desconocidos o antiguos. Al reconectar, volver a autenticar, reconstruir suscripciones y recuperar estado. No interpretar `document.changed` como permiso de lectura definitivo: consultar la aplicación con sus controles de acceso.

## 6. Comprobación reproducible

La suite del plugin incluye pruebas de integración con sockets reales de correlación, validación estricta, resultados detallados y autorización contextual. Desde el repositorio de la revisión correspondiente, con las dependencias instaladas:

```bash
composer test
```

Los [benchmarks de extensiones](extension-benchmarks.md) ejercitan también las cuatro modalidades juntas. Los fragmentos anteriores ilustran cómo consumir las APIs en una aplicación OFW; no son las fixtures del benchmark ni una prueba automática de la política de negocio de una aplicación. Para adoptar las extensiones en una instalación existente, seguir [migración desde 2.0.0](migration-from-2.0.0.md).
