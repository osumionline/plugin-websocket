# Actualización desde 2.0.0

Esta guía describe las extensiones WS-S01–WS-S04 de la revisión posterior al [tag v2.0.0](https://github.com/osumionline/plugin-websocket/tree/v2.0.0), commit `89116250ed56def1b28b20a6ae66f0a523865573`. En la rama de desarrollo no se ha fijado aún la versión de publicación. Para instalaciones 1.0.1, consultar primero [la migración a 2.0.0](migration.md); esta guía no sustituye los cambios de seguridad de la versión mayor.

## 1. Actualizar sin habilitar las extensiones

Conservar PHP CLI >= 8.5, OFW `^9.12.1`, Composer 2 y los ajustes de transporte de la instalación existente. Las restricciones del paquete no cambian. OFW 10 solo dispone de una comprobación experimental contra una revisión concreta, no de soporte declarado para un tag estable; véase [compatibilidad](compatibility.md).

Guardar la revisión de la aplicación, su `composer.json`, `composer.lock`, configuración y procedimiento de despliegue. Probar primero la versión que incorpora las extensiones en staging; revisar el diff del lock y ejecutar las comprobaciones de plataforma y auditoría con el PHP CLI real del servicio. No usar `--ignore-platform-reqs`, editar vendor ni actualizar una instalación en uso sin preparar rollback.

| Contrato | Después de actualizar sin activar extensiones |
|---|---|
| `action` y `data` | Mismo envelope y mismos parámetros OFW |
| Errores nativos | Mismos seis códigos y formato, sin `meta.requestId` |
| `sendToChannel()` / `sendToChannels()` | Mismas firmas y retorno int |
| Autorizador tradicional | Mismos tres argumentos y requisito de true estricto |
| Config.json | Sin nuevas claves obligatorias |
| Recursos y despliegue | Mismo proceso CLI, sin nuevos timers obligatorios |

Hay un endurecimiento deliberado: reinstalar `setValidateMethod()` invalida los snapshots de operaciones protegidas en curso, incluso cuando se reutiliza el mismo callable. Esto evita que un permiso anterior sobreviva a una reinstalación. Los callbacks deben ser observacionales; instalar las políticas durante el arranque controlado, no como efecto lateral de validar o enviar. No asumir que un lote permanece autorizado después de sustituir su configuración.

## 2. Activar la correlación

Primero actualizar el cliente para que tolere la propiedad opcional `meta.requestId` en errores nativos y distinga respuestas de eventos. Utilizar identificadores de petición no secretos, únicos dentro del conjunto pendiente del cliente, y una política de timeout y recuperación. El servidor no garantiza unicidad ni deduplica peticiones. No usar un token, contraseña o dato de negocio como ruta de correlación.

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

OWebsocket::setErrorCorrelation(['data', 'requestId'], 36);
```

La aplicación sigue siendo responsable de incluir el ID en sus respuestas propias si su contrato lo requiere. No suponer que un error sin meta pertenece a la última petición: un documento inválido, un ID ambiguo o una protección de transporte pueden impedir la correlación. Una desconexión o timeout no prueban que una operación de negocio no se ejecutó. No repetir automáticamente escrituras.

Probar acciones desconocidas y protegidas, errores de componente, IDs incorrectos, duplicados y JSON malformado. Desactivar mediante `OWebsocket::setErrorCorrelation(null)`. Véase [formato de mensajes](message-format.md).

## 3. Activar el JSON estricto

Inventariar las peticiones existentes: duplicados en cualquier objeto pasan a rechazarse; el análisis completo está limitado a 65536 bytes y 32768 nodos, aunque el transporte admita más. La profundidad efectiva sigue siendo `max_json_depth`. Un documento que supere los límites de transporte puede provocar cierre antes del dispatcher.

```php
OWebsocket::setStrictJson(true);
```

Verificar especialmente booleanos, null frente a ausencia, objetos frente a listas vacías, claves numéricas y números grandes. El árbol original es inmutable y solo está asociado al objeto `ORequest` exacto durante el render. No sustituye sus conversiones habituales. Usar `getOriginalJson($request)` y los getters tipados para validar el contrato antes de convertir. No retener la vista ni guardarla en logs. Si la aplicación exige rechazar propiedades desconocidas o imponer rangos, proporcionar un validador de contrato a `setStrictJson(true, $validator)` o comprobar los campos en los componentes. El plugin no incorpora un esquema de DTO o AsyncAPI.

Probar también un usuario sin credenciales: el análisis estructural precede a la autenticación, pero el validador de contrato de una acción protegida no se ejecuta hasta autenticarla. Probar recuperación tras rechazo y medir la entrada ancha con la carga esperada: el análisis estricto construye un árbol adicional y puede bloquear el event loop durante milisegundos. Desactivar mediante `OWebsocket::setStrictJson(false)` si se vuelve al contrato anterior, junto con los cambios de aplicación que dependían de la vista. No desactivar la validación para aceptar datos que la aplicación ahora presupone estrictos.

## 4. Adoptar la distribución detallada

Conservar inicialmente el autorizador tradicional. Sustituir en los consumidores de acontecimientos las llamadas de canal por `sendToChannelDetailed()` / `sendToChannelsDetailed()` y adaptar el tratamiento de retornos. No ejecutar el envío antiguo y el nuevo para comparar: ambas llamadas podrían producir notificaciones duplicadas.

El resultado diferencia un lote vacío, permisos denegados, cambios de snapshot, fallos técnicos, envíos aceptados y aborto global. Ver [invariantes y motivos](delivery-results.md). Revisar todos los contadores relevantes, no solo `accepted` ni `aborted`. Un fallo individual puede coexistir con envíos aceptados; `authorizationAttemptFailures` puede ser positivo aunque el candidato haya recibido por otra pertenencia. Un cero con `abortReason` no equivale a audiencia vacía.

La aplicación debe decidir su política de recuperación. El resultado no es un ACK de navegador y no garantiza que un fallo de transporte no haya transmitido bytes. Mantener la persistencia, la idempotencia de negocio y la sincronización de estado del cliente fuera del plugin. No exponer estos agregados como respuesta pública sin revisar su sensibilidad.

## 5. Adoptar la política contextual (opcional)

Preparar la nueva política y todos los caminos de envío a canales antes de activarla. Hay una sola política activa. Una vez instalada con `setContextualChannelAuthorizer($authorizer)`, las llamadas de canal sin contexto se deniegan; las APIs históricas retornan 0 y las detalladas indican `context_required` (para un lote no vacío que supere las comprobaciones previas). La política tradicional no admite un contexto explícito (`context_unsupported`). No sustituir un envío protegido por `send`, broadcast o envío a usuario para eludir este requisito.

- Alta: `Join` con contexto null.
- Distribución: `Send` con un `OWebsocketChannelContext` construido a partir del acontecimiento validado por la aplicación.
- Revalidar identidad, pertenencia y permiso sobre la audiencia real; el contexto no concede permiso por sí mismo.
- El mapa admite hasta 32 campos escalares, nombres hasta 64 bytes, strings hasta 1024 y presupuesto de contenido de 4096 bytes; no incluir credenciales, objetos ni payload completo.

Probar dos sockets del mismo usuario, permisos revocados, canales solapados, contexto ausente, errores técnicos y parada parcial. Ver [autorización contextual](contextual-authorization.md) y [ejemplo de extensiones](extensions-example.md). Cambiar de modalidad en un despliegue coordinado, no a mitad de una distribución. Para volver a la modalidad anterior reinstalar el autorizador tradicional de la aplicación y retirar el argumento contextual de los consumidores, conservando reglas de seguridad equivalentes. Pasar null deshabilita ambas políticas, no restaura la anterior automáticamente.

## 6. Validación y despliegue

- Ejecutar la suite de la aplicación en staging con las extensiones desactivadas y con la configuración que se pretende utilizar. Verificar los orígenes, credenciales, límites, heartbeat, logging, sesiones y revocaciones de 2.0.0.
- Probar los seis errores, la correlación opcional, datos no coaccionados y reconexión con recuperación de estado. Los errores sin ID y el cierre del transporte siguen siendo posibles.
- Probar distribuciones vacías, parciales y abortadas; confirmar que los consumidores no reintentan ciegamente acontecimientos que ya pueden haber llegado.
- Medir CPU, RSS, FD, lag y latencias con datos y dependencias representativos. Los [benchmarks del plugin](extension-benchmarks.md) son sintéticos: no prueban capacidad de producción ni el umbral del 5 % en todas las métricas. Mantener límites y cuotas apropiados; no añadir GC forzado por defecto.
- Detener ordenadamente y reiniciar el proceso PHP CLI con la nueva aplicación y vendor, siguiendo [despliegue](deployment.md). Los objetos y suscripciones no sobreviven al reinicio; el cliente debe autenticarse y volver a suscribirse, y la aplicación recuperar su estado autoritativo.
- Ante una regresión, deshabilitar la extensión de forma coordinada si se puede conservar el contrato y la seguridad; si no, restaurar la revisión de aplicación, configuración y lock anteriores, reinstalar sus dependencias y reiniciar el proceso. No mantener código que dependa de APIs de extensiones sobre 2.0.0. No asumir que se han deshecho los efectos de negocio o las entregas previas al rollback.

No se introduce almacenamiento, replay, ACK, broker, generación AsyncAPI, transacciones de autorización/red ni garantía de entrega. Las cuatro extensiones pueden adoptarse progresivamente; no es necesario habilitarlas todas en una aplicación existente.
