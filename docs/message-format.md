# Formato de mensajes WebSocket

## Peticiones

Cada mensaje de aplicación entrante debe ser JSON con un objeto raíz, una propiedad `action` de tipo string no vacío después de eliminar espacios exteriores con `trim()` y una propiedad `data` de tipo objeto JSON. Ejemplo sin parámetros:

```json
{"action":"ping","data":{}}
```

Ejemplo con parámetros y listas anidadas:

```json
{"action":"update-items","data":{"items":[{"id":1,"quantity":3}],"options":{"notify":true}}}
```

`data: []` es inválido, igual que cualquier otro array como valor directo de `data`, aunque los arrays dentro de sus propiedades sí están permitidos. Se conserva la representación histórica de los valores en ORequest: los objetos anidados se decodifican como arrays asociativos de PHP, y las listas como arrays indexados. Los objetos y arrays vacíos anidados se representan ambos como `[]` en PHP. Las propiedades directas de `data` deben producir claves string para cumplir el contrato de ORequest::setParams(); por ejemplo, `{"0":"value"}` o `{"-1":"value"}` como objeto `data` se rechazan porque PHP convierte esas claves en enteros. Las claves anidadas no tienen esa restricción. Sin un validador de contrato adicional, los campos adicionales del envelope se ignoran. En el modo legacy (predeterminado) se mantiene la semántica de `json_decode()` para números y propiedades duplicadas (último valor). El modo estricto opcional rechaza duplicados y expone la estructura original; ninguno añade un esquema de negocio obligatorio. El componente sigue siendo responsable de validar sus parámetros específicos.

## Profundidad

```json
{
  "plugins": {
    "websocket": {
      "max_json_depth": 64
    }
  }
}
```

`max_json_depth` es un entero de 3 a 512, con valor predeterminado 64. Es el argumento `depth` de `json_decode()` de PHP, no el número de niveles permitidos únicamente dentro de `data`. El decoder cuenta los contenedores del mensaje raíz y `data` y requiere un nivel final adicional; el mínimo 3 permite `{"action":"ping","data":{}}`. Un valor inválido impide arrancar el servidor. No hay un modo sin límite. El control es independiente de los límites de bytes, tramas y frecuencia descritos en [inbound-limits.md](inbound-limits.md).

## Errores

| Código | Motivo |
| --- | --- |
| `invalid_json` | Fallo del decoder JSON: sintaxis, codificación/escapes o profundidad. |
| `bad_request` | Envelope o nombres de parámetros inválidos; en modo estricto, también duplicados, presupuesto excedido o contrato de aplicación denegado. |
| `unknown_action` | Envelope válido, acción no registrada. |
| `unauthorized` | Envelope válido y acción protegida sin credenciales válidas. |
| `invalid_response` | Componente devuelve un string que no es JSON válido. |
| `server_error` | Fallo durante la ejecución del componente o del validador opcional de contrato. |

Ejemplo: `{"status":"error","error":"bad_request"}`. Los errores JSON de aplicación no cierran por sí mismos la conexión; los controles de transporte y frecuencia se aplican de manera independiente. El análisis estructural precede a la autenticación y al despacho; el validador opcional del contrato se ejecuta después de comprobar acción y autenticación exigida. Las respuestas siguen admitiendo cualquier JSON válido según el contrato previo de `isValidJson()`, no requieren un envelope de petición y no se someten al límite de profundidad de entrada.

## Migración desde 1.0.1

Enviar `{}` en `data` si no hay parámetros. En PHP, cuando se genera una petición con un array vacío de parámetros, es necesario convertir el valor directo de `data` en objeto, por ejemplo `json_encode(['action' => 'ping', 'data' => (object) []], JSON_THROW_ON_ERROR)`. En JavaScript/TypeScript, usar `JSON.stringify({ action: 'ping', data: {} })`. Revisar las peticiones extremadamente anidadas y utilizar un límite apropiado si la aplicación necesita mayor profundidad.

## Correlación opcional de errores del dispatcher (S02)

Está desactivada por defecto. Se configura desde código de servidor, antes de `start()` (no se añade una clave a Config.json):

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

OWebsocket::setErrorCorrelation(['data', 'requestId'], 36);
```

La ruta es una lista de uno a ocho nombres exactos de propiedades de objetos JSON, no un JSONPath ni una ruta con índices de lista. Por ejemplo `['requestId']` selecciona la raíz y `['data', 'requestId']` selecciona el interior de `data`. Cada nombre debe ser un string UTF-8 no vacío de hasta 128 bytes. El límite de longitud del identificador es un entero de 1 a 128 bytes (64 por defecto). El identificador debe ser un string ASCII que cumpla `[A-Za-z0-9][A-Za-z0-9._:-]*`, sin coerción, espacios ni recorte. No se exige UUID ni se verifica su unicidad entre peticiones: la aplicación y el cliente definen esa convención. Usar un campo dedicado y no secreto, nunca seleccionar un token, contraseña u otro dato privado. La configuración inválida lanza `InvalidArgumentException` y conserva la anterior. `setErrorCorrelation(null)` desactiva la política. Persiste entre arranques como el validador; cada despacho captura su política al entrar.

Petición (acción ilustrativa):

```json
{"action":"example.read","data":{"requestId":"a129ff10","page":1}}
```

Si la acción no existe y se puede recuperar inequívocamente su ID:

```json
{"status":"error","error":"unknown_action","meta":{"requestId":"a129ff10"}}
```

El destino de salida es siempre `meta.requestId`. Solo cambia el error generado por el dispatcher, no un error o respuesta JSON devueltos por un componente ni los eventos enviados mediante otras APIs. No se añade el nombre de la acción, versión, hora, payload, claims ni detalles de excepciones. El campo se conserva dentro de `data` si estaba allí, igual que antes: el plugin no lo quita de `ORequest` ni modifica automáticamente las respuestas satisfactorias. La aplicación puede decidir su envelope de éxito y correlación; cuando necesite acceder a la estructura original y no coaccionada, puede utilizar la vista tipada del modo estricto.

| Situación | Resultado |
|---|---|
| `unknown_action`, `bad_request`, `unauthorized`, `invalid_response`, `server_error` con ID válido | Error nativo con `meta.requestId` |
| `invalid_json` (incluida profundidad/decodificación inválida) | Error sin meta |
| ID ausente, inválido, no string, demasiado largo, ruta atraviesa una lista | Error sin meta |
| Cualquier propiedad duplicada en cualquier objeto, incluso si su valor coincide o utiliza escapes equivalentes | Error sin meta |
| Análisis supera presupuesto (64 KiB o 32768 nodos) | Error sin meta |
| Correlación desactivada | Formato anterior exacto |

Con correlación habilitada y modo legacy, se analiza el documento original **solo al generar un error nativo correlacionable**, utilizando la profundidad efectiva del dispatcher y las protecciones de transporte ya existentes. No se analiza en esta modalidad el camino satisfactorio, ni se reconstruye el árbol completo al extraer un ID: se comprueban todos los nombres decodificados y se extrae solo el string seleccionado. La comprobación de duplicados es conservadora y global; no se devuelve un ID parcial si aparece un duplicado al final del documento. Los presupuestos de extracción son independientes de `max_message_bytes`; aunque se aumente o desactive el límite de transporte, no se hace extracción por encima de 65536 bytes. No cambia la aceptación legacy de JSON duplicado ni el código de error que habría producido 2.0.0. En modo estricto se reutiliza el árbol analizado cuando existe, sin repetir la extracción.

El ID es local a la llamada y a su socket original, no un estado global de la petición. El dispatcher comprueba la identidad exacta del socket antes de responder, también ante cambios de contexto o revocación. No hay un registro de IDs pendientes ni deduplicación, autorización, idempotencia o reintentos basados en ID. Nunca registrar identificadores ni cuerpos de petición en los logs del plugin; los logs existentes conservan eventos saneados. Un cliente concurrente no debe inferir qué petición falló por el orden de llegada de errores sin meta, ni asumir que la operación no se ejecutó. Debe resolver la incertidumbre según su propio contrato. No se prometen acuses ni correlación de cierres/rechazos del transporte.

## Validación estricta opcional del JSON original (S03)

La modalidad legacy descrita al principio sigue siendo la predeterminada. Activar desde la tarea de arranque, antes de `start()`:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

OWebsocket::setStrictJson(true);
```

La política añade análisis de la entrada original **antes** del despacho y la autenticación. No modifica las protecciones de transporte, ni las respuestas válidas, ni la representación de ORequest. Un nombre duplicado en cualquier objeto, incluso equivalente tras escapes Unicode, se rechaza (`bad_request`). También se rechazan con `bad_request` los mensajes que exceden el presupuesto de 65 536 bytes o 32 768 nodos de valor (contenedores incluidos). Sintaxis, codificación o profundidad inválidas retornan `invalid_json`. La profundidad es `max_json_depth` existente. Los presupuestos de análisis son fijos en esta fase y solo afectan al modo estricto (y a la recuperación opcional de correlación de S02). Si se eleva o desactiva el límite de transporte de tamaño, el presupuesto de análisis no aumenta; no se promete un máximo absoluto de CPU/RSS. El transporte puede cerrar antes de llegar al dispatcher y no habrá entonces error JSON correlacionado.

La raíz, `action`, `data` y claves directas de parámetros siguen las mismas reglas de envelope. El modo estricto no significa que toda propiedad adicional sea inválida por defecto; cada aplicación define sus contratos. Ejemplo opcional de validador de una acción, permitiendo solo nombres conocidos y un booleano nativo:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonValue;

OWebsocket::setStrictJson(true, static function (string $action, OWebsocketJsonValue $root): bool {
    if ($action !== 'example.update') {
        return true; // Other action contracts are owned by the application.
    }
    $data = $root->getProperty('data');
    return array_diff($root->getPropertyNames() ?? [], ['action', 'data']) === []
        && array_diff($data?->getPropertyNames() ?? [], ['requestId', 'enabled']) === []
        && $data?->getProperty('enabled')?->getBoolean() !== null;
});
```

El callback recibe la raíz y el nombre de acción registrado (normalizado por el dispatcher) solo después de comprobar el envelope, acción y autenticación exigida. Se ejecuta sin contexto de socket, no debe hacer operaciones de negocio ni registrar el mensaje. False produce `bad_request`; excepción o retorno no booleano, `server_error`. No se añade un esquema obligatorio ni errores nuevos. Un rechazo estructural por duplicados o presupuesto carece de árbol completo y no se correlaciona. Otros errores de una entrada analizada inequívocamente reutilizan la vista tipada para `meta.requestId` si se habilitó S02; `invalid_json` nunca correlaciona. En modo legacy S02 conserva su extracción diferida.

Dentro del componente, con el ORequest que ha recibido `render` o `run`:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonType;

$root = OWebsocket::getOriginalJson($request);
$data = $root?->getProperty('data');
$quantity = $data?->getProperty('quantity');
if ($quantity?->type === OWebsocketJsonType::Number) {
    $lexeme = $quantity->getNumber(); // Validate exact range/format before conversion.
}
```

Por ejemplo, `9223372036854775808`, `1e9999` y `1.0` permanecen números con grafía exacta; no se garantiza que sean representables por PHP o JavaScript. No convertir a float para validar cantidades exactas. Los strings se conservan decodificados como strings; objetos/listas vacíos son distintos y JSON null no equivale a propiedad ausente. El ORequest original sigue usando sus conversiones habituales, incluso para números; el modo estricto no hace seguros sus getters coercitivos por sí mismo. La aplicación debe validar el tipo, rango y precisión antes de usarlo, rechazar valores no representables cuando corresponda y conservar BIGINT/DECIMAL como strings si así lo exige su contrato. No se modifica OFW ni se implementan DTO ni AsyncAPI. La vista es efímera y no debe guardarse más allá de la petición. Consultar [api.md](api.md).

Desactivar con `OWebsocket::setStrictJson(false)`. No hay nuevos temporizadores ni ajustes de Config.json. Los modos estricto y correlación son independientes.

### Optimización interna de S06.1

Después de un análisis estricto exitoso, el dispatcher comprueba la forma de `action` y `data` usando la vista tipada ya disponible. Conserva la decodificación asociativa nativa para los parámetros OFW (incluidas las conversiones de números y claves) y elimina una decodificación a objetos redundante. Si los bytes contienen `\u0000`, conserva el recorrido nativo completo: PHP rechaza nombres de propiedad que empiezan por NUL al decodificar objetos, incluso en propiedades ignoradas. No se convierte ese `invalid_json` en `bad_request`, no se correlaciona y no se ejecuta autenticación. La detección conservadora puede activar el recorrido completo también para escapes nulos en valores válidos. Sin cambios en los límites, la vista tipada, el orden de validación ni las APIs públicas. El modo legacy conserva la doble decodificación; sigue sin analizar duplicados.
