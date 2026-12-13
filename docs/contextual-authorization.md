# Autorización contextual de canales

## Finalidad y compatibilidad

La pertenencia a un canal no garantiza que todos sus mensajes sean adecuados para todos sus miembros. La aplicación puede instalar una política que distinga la autorización del alta (`Join`) de la autorización de un envío concreto (`Send`). El plugin no interpreta el contenido del contexto, no introduce esquemas de negocio ni decide cómo recuperar una distribución fallida.

La modalidad es optativa. Hay una sola política activa: `setChannelAuthorizer(?callable $authorizer)` conserva su firma y sus tres argumentos históricos; `setContextualChannelAuthorizer(?callable $authorizer)` la sustituye por una política de cinco argumentos. La última instalación prevalece y cada instalación crea una nueva identidad de política, incluso si se reutiliza el callable. Pasar null a cualquiera de los setters desactiva ambas modalidades. No se eliminan pertenencias. La política instalada persiste entre ejecuciones del servidor, como antes. No hay detección automática de firmas ni dos políticas encadenadas.

## Política y envío de ejemplo

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelContext;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation;

// Synthetic document-management example; replace with actual application rules.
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
    if ($operation === OWebsocketChannelOperation::Join) {
        return true;
    }
    return $context?->get('recipient') === $id
        && $context->get('kind') === 'document.changed';
});

// Within an authenticated component:
OWebsocket::joinAuthorizedChannel('documents:changes');

// Within application code or a timer, with no implicit current socket:
$result = OWebsocket::sendToChannelDetailed(
    'documents:changes',
    '{"event":"document.changed"}',
    new OWebsocketChannelContext(['kind' => 'document.changed', 'recipient' => 42])
);
```

El callback recibe el canal, el ID de usuario validado (no el ID del socket), los claims locales frescos sin los campos reservados id/token, la operación y el contexto. `Join` (`join`) recibe null; `Send` (`send`) recibe el contexto explícito. Solo true estricto autoriza; false es una denegación ordinaria y excepciones o retornos fuera del contrato son fallos técnicos, según [delivery-results.md](delivery-results.md). El callback no tiene contexto implícito de conexión y debe ser síncrono, breve y observacional. La aplicación comprueba todos los permisos necesarios, incluida la relación entre el contexto, el payload y la audiencia real. El ejemplo no constituye un modelo de permisos de producción.

## Contexto inmutable y acotado

`OWebsocketChannelContext` es `final readonly`. Su constructor recibe un mapa plano de valores escalares; copia los valores sin mantener referencias del mapa original. Admite strings, enteros, floats finitos, booleanos y null. Rechaza arrays, objetos, recursos y valores no finitos. El mapa vacío es válido y distinto de la ausencia de contexto; no implica autorización. Los límites son fijos en esta fase:

| Restricción | Valor |
|---|---|
| Campos | 32 |
| Nombre de campo | 1–64 bytes ASCII, `[A-Za-z][A-Za-z0-9._:-]*` |
| String | 1024 bytes por valor |
| Presupuesto de contenido | 4096 bytes (nombres + strings + 8 bytes por otro valor) |

No se trata de un límite de memoria RSS ni del tamaño de una serialización. Los argumentos inválidos lanzan `InvalidArgumentException` con un mensaje genérico, sin incorporar valores. Los strings son opacos y el plugin no normaliza ni interpreta su contenido. `has(string $key): bool` permite distinguir null explícito de ausencia; `get(string $key): string|int|float|bool|null` no convierte tipos y retorna null si falta; `getValues(): array` devuelve una copia lógica copy-on-write. `json_encode` del objeto no expone sus campos privados; el plugin no serializa ni registra el contexto. La aplicación no debe incluir secretos ni conservar/loguear estas referencias innecesariamente. No construir contextos a partir de datos cliente no verificados ni deserializar objetos no confiables.

## Preflight y aislamiento

`sendToChannelDetailed` y `sendToChannelsDetailed` admiten un tercer parámetro opcional `?OWebsocketChannelContext $context = null`. Las firmas de `sendToChannel` y `sendToChannels` de 2.0.0 no cambian. Para una selección no vacía, después de validar nombres, estado, JSON y configuración de políticas:

| Política | Contexto | Resultado |
|---|---|---|
| Tradicional | null | Comportamiento anterior, retorno int o detalle. |
| Tradicional | Contexto | Aborto `context_unsupported`; no se ignora silenciosamente. |
| Contextual | null | Aborto `context_required`; los métodos int retornan 0. |
| Contextual | Contexto | Revalidación de credencial, pertenencia y permiso contextual. |

La lista explícita vacía mantiene su semántica no-op con JSON válido y sin parada/reentrada. En los dos abortos contextuales no se captura ningún destinatario ni se invocan callbacks. No debe interpretarse el cero como canal vacío. Contextualizar es una decisión explícita de la aplicación: actualizar sus envíos a canales a la API detallada antes de activar la nueva política. No se afecta a otras primitivas de envío a usuario, directo o broadcast: esas APIs tienen sus propios contratos y no deben utilizarse como sustituto de la autorización de canal.

El motor de distribución es único. Un adaptador local por lote incorpora la operación y contexto para invocar la política capturada, conservando su identidad para todas las verificaciones de vigencia. No se guarda el contexto en campos estáticos, registros de conexiones, usuarios, canales, resultados, logs, ni JSON saliente. Solo hay una guardia booleana durante un lote contextual, liberada en finally; se rechaza una distribución de canales anidada incluso desde un callback de transporte o después de sustituir la política. Se mantienen las guardias existentes de validación y autorización también para envíos tradicionales. El objeto puede ser reutilizado por la aplicación para distintos lotes; el plugin no guarda una autorización entre llamadas. No puede impedir que un callback de aplicación retenga explícitamente una referencia.

Se conservan deduplicación por objeto de conexión, claims frescos, comprobaciones de revisión de asociación y marcas de pertenencia. Cambiar política o validador invalida el lote; parada, revocación y baja/alta no permiten reutilizar un permiso previo. La unión de canales no es intersección: basta una pertenencia vigente autorizada para enviar una vez, y el payload debe ser adecuado para todos los posibles destinatarios autorizados de cualquiera de esos canales. No hay transacción de base de datos/red, ACK, confirmación de recepción, persistencia, reintentos, ni garantía de entrega. Una aplicación decide su política de recuperación a partir de los agregados.

## Rendimiento

El [microbenchmark de distribución](delivery-results.md#microbenchmark-s042) incluye `contextual` cuando la instalación medida lo soporta: los mismos 10/100/500 sockets, canales únicos y solapados, cinco muestras por modalidad, exactitud de contadores y limpieza. El contexto sintético se construye fuera del intervalo medido y la instalación de políticas se realiza antes de cada muestra. El callback contextual consulta dos campos escalares; no incluye coste de BD, reglas reales o construcción del contexto. Las instalaciones anteriores se siguen midiendo con sus APIs disponibles. Comparar las revisiones ejecutando la misma versión del benchmark con un vendor propio por revisión.

```bash
mkdir -p benchmarks/results/extensions/S05
/opt/plesk/php/8.6/bin/php benchmarks/channel-delivery.php \
  > benchmarks/results/extensions/S05/channel-delivery.json
```

Las cifras no acreditan capacidad real, ni que todas las regresiones estén por debajo del objetivo del 5 %. La comparación completa de red y la evaluación de S06 están documentadas en [extension-benchmarks.md](extension-benchmarks.md). Las limitaciones identificadas han sido aceptadas para la publicación de 2.1.0.
