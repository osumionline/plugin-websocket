# Resultados detallados de distribución protegida

## API

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryResult;

$result = OWebsocket::sendToChannelDetailed('room:12', '{"event":"changed"}');
$result = OWebsocket::sendToChannelsDetailed(['room:12', 'room:25'], '{"event":"changed"}');
```

Ambos métodos retornan `OWebsocketDeliveryResult`, un objeto `final readonly` con propiedades públicas tipadas. Son alternativas a `sendToChannel()` y `sendToChannels()`, que conservan las firmas y el retorno entero. Utilizan el mismo motor, validador de credenciales, política, deduplicación por objeto, revisiones de asociación y marcas de pertenencia. No hay un modo de envío público a canales. Las reglas de [canales](channels.md) siguen siendo aplicables: la distribución a varios canales es una unión, no una intersección, y el payload debe ser apropiado para cualquier destinatario autorizado en cualquiera de ellos.

## Contadores

| Propiedad | Semántica |
|---|---|
| `candidates: int` | Sockets registrados únicos en el snapshot inicial de los canales seleccionados, incluidos anónimos o sin credencial. No cuenta usuarios ni pertenencias. |
| `authorized: int` | Destinatarios para los que se alcanzó la llamada de transporte tras validar credenciales y una pertenencia vigente autorizada: `accepted + transportFailures`. |
| `accepted: int` | Llamadas de transporte `send()` que finalizaron sin lanzar. |
| `denied: int` | Denegación ordinaria de credenciales (sin asociación/credencial, null, identidad distinta) o de política (false estricto) para una pertenencia original todavía vigente; sin fallo técnico no resuelto. |
| `skipped: int` | Se intentó procesar el candidato, pero cambió su asociación, socket, pertenencia o configuración, o empezó la parada antes de alcanzar el envío. No confundir con una denegación. |
| `authenticationFailures: int` | Candidatos cuya validación de credencial sufrió excepción o resultado fuera del contrato, u otro fallo técnico del validador. |
| `authorizationFailures: int` | Candidatos sin envío cuya evaluación de política tuvo al menos un fallo técnico (excepción, resultado no booleano u otro fallo de contrato) y no obtuvo una autorización utilizable. |
| `transportFailures: int` | Candidatos cuya llamada de transporte lanzó; se conserva el cierre y limpieza del socket. No garantiza que no se hayan enviado bytes. |
| `authorizationAttemptFailures: int` | Número de fallos técnicos de intentos individuales de autorización, incluso cuando otra pertenencia permite enviar al mismo candidato. No forma parte de la partición de destinatarios. |
| `unprocessed: int` | Candidatos capturados a los que no se llegó a procesar antes del aborto. |
| `aborted: bool` | El preflight no permitió empezar o el estado global del lote dejó de ser válido. |
| `abortReason: ?OWebsocketDeliveryAbortReason` | Enum respaldado por string con motivo estable, o null. |

Invariantes:

```text
candidates = accepted + denied + skipped + authenticationFailures
           + authorizationFailures + transportFailures + unprocessed
authorized = accepted + transportFailures
aborted = (abortReason != null)
```

Los contadores terminales son excluyentes. Si el mismo socket pertenece a dos canales y se deniega uno pero se autoriza el otro, no se cuenta como denegado. Si un callback falla en el primer canal y el segundo permite un envío, `accepted` cuenta una vez y `authorizationAttemptFailures` conserva el fallo previo, pero `authorizationFailures` no aumenta. Si ninguno permite el envío y hubo un fallo técnico, se contabiliza un fallo de autorización y no una denegación ordinaria. Una excepción capturada conserva su clasificación técnica aunque el callback también modifique el estado. Una decisión de permiso solo es válida para el snapshot vigente; una denegación cuyo canal fue retirado no se cuenta como denegación si no queda ninguna pertenencia original denegada vigente. Las altas posteriores al snapshot no se añaden al lote. Los anónimos nunca consultan el validador ni el autorizador. No se guarda permiso entre llamadas.

## Preflight y abortos

Se validan primero todos los nombres de canal y el tipo de lista: los argumentos inválidos siguen lanzando `InvalidArgumentException`. No se envía nada ni se invocan callbacks en ese caso. Para la API detallada, el orden del preflight es parada, reentrada desde validación/autorización o lote contextual activo, validez JSON, lista vacía, política ausente, validador ausente e incompatibilidad de contexto con la modalidad de política. Un lote rechazado antes de capturar el snapshot tiene todos los contadores a cero; esto **no** significa que el canal no tenga destinatarios. Una lista explícitamente vacía con JSON válido y sin parada/reentrada es un no-op exitoso, aun sin políticas instaladas. Para una selección no vacía, deben estar configurados el validador y autorizador; si están configurados y no hay miembros, el resultado es éxito vacío (sin aborto ni callbacks). JSON de salida conserva el contrato de `isValidJson()`; no se le aplica el análisis estricto de entrada.

| `abortReason` (valor string) | Motivo |
|---|---|
| `stopping` | Parada antes de iniciar o durante el lote. |
| `reentrant` | Se solicitó desde un callback de validación de credenciales o autorización de canal activo, o durante un lote contextual activo. |
| `invalid_json` | Payload de salida no válido. |
| `missing_authorizer` | Falta la política de canal. |
| `missing_validator` | Falta el validador de credenciales. |
| `context_required` | Política contextual sin contexto explícito en el envío. |
| `context_unsupported` | Contexto explícito con política tradicional. |
| `policy_changed` | Se sustituyó la política capturada. |
| `validator_changed` | Se reinstaló el validador capturado. |
| `registry_changed` | El registro de canales capturado dejó de ser el vigente. |

Durante el lote se comprueba la vigencia de las políticas y del registro; parada tiene prioridad sobre cambio de política, de validador y de registro. Cada instalación del validador crea un nuevo snapshot, incluso si se reutiliza el mismo callable. Se mantiene la comprobación al final, también si se invalida la política o se pide parar durante el último `send()`. Los envíos ya aceptados conservan su contador: no se deshacen. `aborted` puede ser true con `unprocessed = 0`. Un fallo individual de transporte, credencial o política no implica por sí mismo un aborto global: se continúa con las demás conexiones mientras el lote siga vigente. No se modifica la semántica pública de retornos bool/int/null de las operaciones existentes; reinstalar el mismo callback invalida ahora deliberadamente los snapshots previos por seguridad.

## Ejemplos e interpretación

| Caso | candidates | accepted | denied | authenticationFailures | authorizationFailures | transportFailures | aborted |
|---|---:|---:|---:|---:|---:|---:|---:|---|
| Canal vacío con políticas configuradas | 0 | 0 | 0 | 0 | 0 | 0 | false |
| Dos permisos denegados | 2 | 0 | 2 | 0 | 0 | 0 | false |
| Una credencial no evaluable | 1 | 0 | 0 | 1 | 0 | 0 | false |
| Fallo técnico de política | 1 | 0 | 0 | 0 | 1 | 0 | false |
| Tres candidatos, un fallo de send | 3 | 2 | 0 | 0 | 0 | 1 | false |
| Política ausente | 0 | 0 | 0 | 0 | 0 | 0 | true |

El resultado puede serializarse mediante `json_encode($result, JSON_THROW_ON_ERROR)` para diagnóstico interno. No contiene IDs de socket/usuario, nombres de canales, credenciales, claims, payload ni excepciones. El enum de aborto se serializa con su valor string. No es un mensaje de protocolo ni se envía automáticamente a los clientes. Aunque no contiene esos datos, los agregados también pueden ser información operativa sensible; la aplicación decide quién puede acceder a ellos.

`accepted` equivale al retorno antiguo para una llamada con las mismas condiciones iniciales (no ejecutar dos veces para compararlo sobre un estado que puede cambiar). No significa ACK, recepción ni ejecución en el cliente. No hay atomicidad entre autorización y red, deduplicación entre llamadas, persistencia, cola de reintentos, ni garantía de entrega. Una aplicación puede considerar el éxito vacío un resultado legítimo y tratar una excepción técnica de otro modo; decide sus propios criterios de recuperación y nunca debe repetir automáticamente un lote parcial suponiendo que las entregas previas no se produjeron. El contexto explícito opcional de autorización por envío se describe en [contextual-authorization.md](contextual-authorization.md). Los métodos detallados aceptan un tercer parámetro `?OWebsocketChannelContext $context = null`.

## Microbenchmark S04.2

`benchmarks/channel-delivery.php` utiliza el motor real de canales y un transporte sintético que solo cuenta invocaciones, sin conservar mensajes. Mide lotes a 10, 100 y 500 sockets, un canal y dos solapados (primero denegado, segundo autorizado). Cinco muestras por modalidad, warmup y orden alternado legacy/detailed, validación de todos los retornos y del número exacto de envíos por socket. Registra mediana en microsegundos por lote, muestras y pico incremental de memoria PHP; no mide red, TLS, SQL, event loop ni latencia de recepción. Comprueba limpieza del registro y ausencia de errores. Ejecutar en revisión limpia con Composer instalado:

```bash
mkdir -p benchmarks/results/extensions/S04.2
/opt/plesk/php/8.6/bin/php benchmarks/channel-delivery.php \
  > benchmarks/results/extensions/S04.2/channel-delivery.json
```

El script admite como argumento opcional la raíz de otra copia del plugin con su propio `vendor/autoload.php`. Si no existe la API detallada, mide solo legacy, permitiendo comparar con S04.1 o v2.0.0 sin modificar su código. No compartir un `vendor` cuyo autoloader apunte a otra revisión. Comparar con el mismo PHP, dependencias, configuración y carga de máquina. El hash de la fachada identifica el archivo medido; conservar también el commit de cada copia. Las comprobaciones del resultado dentro del benchmark también tienen coste. En S06 se repetirán los perfiles de red del runner existente para comprobar la regresión end-to-end.

Desde S05, si la instalación ofrece autorización contextual, el mismo script incluye una tercera modalidad; el contexto se construye fuera del tiempo medido y la política se instala antes de cada muestra. Véase [autorización contextual](contextual-authorization.md#rendimiento).
