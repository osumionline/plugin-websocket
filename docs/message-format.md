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

`data: []` es inválido, igual que cualquier otro array como valor directo de `data`, aunque los arrays dentro de sus propiedades sí están permitidos. Se conserva la representación histórica de los valores en ORequest: los objetos anidados se decodifican como arrays asociativos de PHP, y las listas como arrays indexados. Los objetos y arrays vacíos anidados se representan ambos como `[]` en PHP. Las propiedades directas de `data` deben producir claves string para cumplir el contrato de ORequest::setParams(); por ejemplo, `{"0":"value"}` o `{"-1":"value"}` como objeto `data` se rechazan porque PHP convierte esas claves en enteros. Las claves anidadas no tienen esa restricción. Los campos adicionales del envelope se ignoran. Se mantiene la semántica de `json_decode()` para números y propiedades duplicadas (último valor); no se añade una validación de esquema de negocio ni de unicidad de claves. El componente sigue siendo responsable de validar sus parámetros específicos.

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
| `bad_request` | JSON decodificable que no cumple el contrato del envelope o de nombres de parámetros. |
| `unknown_action` | Envelope válido, acción no registrada. |
| `unauthorized` | Envelope válido y acción protegida sin credenciales válidas. |
| `invalid_response` | Componente devuelve un string que no es JSON válido. |
| `server_error` | Fallo durante la ejecución del componente. |

Ejemplo: `{"status":"error","error":"bad_request"}`. Los errores JSON de aplicación no cierran por sí mismos la conexión; los controles de transporte y frecuencia se aplican de manera independiente. Los mensajes se validan antes de la autenticación y del despacho. Las respuestas siguen admitiendo cualquier JSON válido según el contrato previo de `isValidJson()`, no requieren un envelope de petición y no se someten al nuevo límite de profundidad de entrada.

## Migración desde 1.0.1

Enviar `{}` en `data` si no hay parámetros. En PHP, cuando se genera una petición con un array vacío de parámetros, es necesario convertir el valor directo de `data` en objeto, por ejemplo `json_encode(['action' => 'ping', 'data' => (object) []], JSON_THROW_ON_ERROR)`. En JavaScript/TypeScript, usar `JSON.stringify({ action: 'ping', data: {} })`. Revisar las peticiones extremadamente anidadas y utilizar un límite apropiado si la aplicación necesita mayor profundidad.

## Correlación opcional de errores del dispatcher (S02)

Disponible en la rama de desarrollo posterior a 2.0.0. Está desactivada por defecto. Se configura desde código de servidor, antes de `start()` (no se añade una clave a Config.json):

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

El destino de salida es siempre `meta.requestId`. Solo cambia el error generado por el dispatcher, no un error o respuesta JSON devueltos por un componente ni los eventos enviados mediante otras APIs. No se añade el nombre de la acción, versión, hora, payload, claims ni detalles de excepciones. El campo se conserva dentro de `data` si estaba allí, igual que antes: el plugin no lo quita de `ORequest` ni modifica automáticamente las respuestas satisfactorias. La aplicación puede decidir su envelope de éxito y correlación; cuando necesite acceder a la estructura original y no coaccionada, utilizará la futura API de S03.

| Situación | Resultado |
|---|---|
| `unknown_action`, `bad_request`, `unauthorized`, `invalid_response`, `server_error` con ID válido | Error nativo con `meta.requestId` |
| `invalid_json` (incluida profundidad/decodificación inválida) | Error sin meta |
| ID ausente, inválido, no string, demasiado largo, ruta atraviesa una lista | Error sin meta |
| Cualquier propiedad duplicada en cualquier objeto, incluso si su valor coincide o utiliza escapes equivalentes | Error sin meta |
| Análisis supera presupuesto (64 KiB o 32768 nodos) | Error sin meta |
| Correlación desactivada | Formato anterior exacto |

Se analiza el documento original **solo al generar un error nativo correlacionable**, utilizando la profundidad efectiva del dispatcher y las protecciones de transporte ya existentes. No se analiza en esta modalidad el camino satisfactorio, ni se reconstruye el árbol completo al extraer un ID: se comprueban todos los nombres decodificados y se extrae solo el string seleccionado. La comprobación de duplicados es conservadora y global; no se devuelve un ID parcial si aparece un duplicado al final del documento. Los presupuestos de extracción son independientes de `max_message_bytes`; aunque se aumente o desactive el límite de transporte, no se hace extracción por encima de 65536 bytes. No cambia la aceptación legacy de JSON duplicado ni el código de error que habría producido 2.0.0. El modo estricto es un bloque separado.

El ID es local a la llamada y a su socket original, no un estado global de la petición. El dispatcher comprueba la identidad exacta del socket antes de responder, también ante cambios de contexto o revocación. No hay un registro de IDs pendientes ni deduplicación, autorización, idempotencia o reintentos basados en ID. Nunca registrar identificadores ni cuerpos de petición en los logs del plugin; los logs existentes conservan eventos saneados. Un cliente concurrente no debe inferir qué petición falló por el orden de llegada de errores sin meta, ni asumir que la operación no se ejecutó. Debe resolver la incertidumbre según su propio contrato. No se prometen acuses ni correlación de cierres/rechazos del transporte.
