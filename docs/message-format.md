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
