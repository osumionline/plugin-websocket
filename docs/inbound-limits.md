# Límites de mensajes entrantes

Desde el bloque 4.3, el servidor valida los siguientes ajustes dentro de `plugins.websocket`:

```json
{
  "max_message_bytes": 65536,
  "max_messages_per_second": 20,
  "max_frames_per_second": 100,
  "max_frames_per_message": 128
}
```

Todos son enteros. Cero desactiva el control indicado; el tamaño no nulo debe ser al menos 125 bytes. No desactives los controles en producción sin una protección equivalente. El límite de bytes mide el payload de datos, no caracteres ni el consumo total de memoria. El máximo de frames por mensaje incluye su primer frame y todas las continuaciones, aunque estén vacías. Los frames de control intercalados no se cuentan como datos, pero consumen el presupuesto de tasa de frames.

Los límites de frecuencia son independientes por conexión: utilizan token buckets con reposición continua y ráfaga máxima igual a la capacidad de un segundo de tasa. Por ejemplo, a 20 mensajes/s una conexión nueva puede consumir inmediatamente 20 tokens y recupera un token cada 50 ms de inactividad. No se trata de un límite estricto para cualquier ventana deslizante de un segundo. Las solicitudes incorrectas también consumen presupuesto. No se revalida autenticación ni se hacen consultas SQL por este control.

Si se supera el límite, se retira la conexión antes de notificar su cierre, sin afectar a otras sesiones:

| reason | Código WebSocket |
| --- | --- |
| `message_too_large` | 1009 |
| `message_rate_limit` | 1008 |
| `frame_rate_limit` | 1008 |
| `message_fragment_limit` | 1008 |

La aplicación puede consultar `reason` en `ConnectionClosed` y `UserDisassociated`. El servidor intenta enviar la trama de cierre, concede hasta un segundo al transporte y después intenta cerrarlo forzosamente. No se revoca el token. Los clientes deben reducir la frecuencia o tamaño de los envíos; reconectar continuamente no es una política de recuperación adecuada.

## Alcance y límites

La política utiliza el `MessageBuffer` de RFC6455 mediante el `ConnContext` de Ratchet 0.4.4. El límite nativo comprueba la longitud declarada durante la recepción; en RFC6455 0.3.1 algunas longitudes extendidas necesitan también un pequeño prefijo de cuerpo antes de la comprobación. El límite agregado nativo incluye 125 bytes de margen para admitir controles intercalados, y el límite de datos exacto se comprueba antes de añadir cada frame al mensaje. No se modifica el protocolo ni `vendor/`.

Estos límites no garantizan una cota exacta de memoria, CPU o latencia; no se aplican a mensajes salientes, no limitan clientes por IP/usuario y no imponen un plazo específico de finalización a mensajes fragmentados. El heartbeat y los límites de admisión complementan estas medidas. En un despliegue con proxy inverso, aplica además controles de conexión y recursos en el proxy y el sistema operativo. Dimensiona la política con las mediciones de carga y el tamaño real de los mensajes de la aplicación.
