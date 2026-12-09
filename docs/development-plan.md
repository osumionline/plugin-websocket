# Osumi Framework — Plugin WebSocket 1.1.0

**Documento de continuidad y propuesta de desarrollo**  
**Fecha:** diciembre de 2026  
**Repositorio:** https://github.com/osumionline/plugin-websocket  
**Paquete Composer:** `osumionline/plugin-websocket`  
**Versión de partida:** 1.0.1 declarada en el composer.json de main.  
**Versión objetivo propuesta:** 1.1.0.

## 1. Contexto y objetivo

Void Universe es un juego web multijugador persistente en diseño técnico. Tendrá dos frontends Angular (Void y VoidAdmin), un backend ApiVoid basado en Osumi Framework y MariaDB. Comenzará con OFW 9.12.1 y migrará a OFW 10 cuando esté disponible y validado. OFW 10 tiene previsto incorporar WebSockets nativos en una etapa posterior (actualmente prevista para 10.3). No se debe retrasar Void Universe por ello.

El objetivo de esta versión del plugin es ofrecer una infraestructura WebSocket reutilizable, segura, comprobable y extensible para aplicaciones OFW existentes. Void Universe será un consumidor, no una dependencia ni una razón para introducir reglas de juego en la librería. La experiencia obtenida podrá orientar el futuro soporte nativo.

Repositorios de referencia (no modificar durante el desarrollo del plugin):

- https://github.com/igorosabel/Void
- https://github.com/igorosabel/ApiVoid
- https://github.com/igorosabel/VoidAdmin
- https://github.com/osumionline/framework

## 2. Estado actual verificado

La revisión estática previa consultó el README, composer.json y las clases principales del repositorio. El árbol consultado contiene README.md, LICENSE, composer.json y src/OWebsocket.php, src/OWebsocketAction.php y src/OWebsocketError.php. No contiene tests en dicho árbol. Volver a consultar main, tags, releases y Packagist antes de empezar; 1.0.1 es la versión declarada, no una verificación de la última publicación efectiva.

Dependencias declaradas:

```json
{
  "php": ">=8.2",
  "cboden/ratchet": "^0.4.4",
  "osumionline/framework": "^9.0"
}
```

El autoload actual asigna `Osumi\\OsumiFramework\\Plugins\\` a `src/`. Se debe verificar la coherencia de namespaces del código y los ejemplos del README (se observó que los ejemplos utilizan un segmento OWebsocket adicional frente al namespace de OWebsocketAction.php).

Capacidades existentes:

- Arranque de Ratchet desde una task CLI OFW y configuración host, port, path y debug.
- Registro de acciones mediante OWebsocketAction; acciones públicas y protegidas.
- Mensajes JSON con action y data; construcción de ORequest y ejecución de componentes OFW.
- Validador de token configurable, asociación de usuario a conexión y varias conexiones por usuario.
- send, sendToUser, broadcast, broadcastAuthenticated, clearUserData y getDebugInfo.
- Errores estandarizados y registro interno de conexiones.

Hallazgos confirmados por lectura del código:

1. start() construye Ratchet App y ejecuta run() internamente, sin exponer un mecanismo público para registrar temporizadores.
2. Los callbacks onOpen, onMessage, onClose y onError están dentro de un handler anónimo; la aplicación no dispone de hooks públicos de ciclo de vida.
3. La ruta utiliza `['*']` como lista de orígenes.
4. El log de depuración incluye el mensaje entrante completo.
5. getDebugInfo() incorpora el mapa completo de usuarios; dado que la autenticación usa tokens almacenados en esos datos, debe verificarse y eliminarse toda exposición de secretos.
6. isAuthenticated() valida el token al comprobar acciones protegidas. No garantiza por sí solo revocación proactiva de conexiones inactivas ni autorización de envíos salientes.
7. Los registros de conexiones son estáticos y locales al proceso CLI. Una petición PHP-FPM no puede usar sendToUser para enviar a conexiones que residen en otro proceso.

No se han realizado pruebas de ejecución, carga ni compatibilidad efectiva. Investigar además gestión de estado de OFW en procesos persistentes, errores, limpieza de contexto y uso de conexiones de base de datos de larga duración. No asumir defectos adicionales sin reproducirlos.

## 3. Principios y alcance

- Mantener la API pública existente en la medida posible. Por decisión del usuario en el bloque 1.2, PHP >=8.5 y OFW ^9.12.1 son los mínimos; no mantener compatibilidad con versiones anteriores.
- Mantener Ratchet como punto de partida, revisando versiones, mantenimiento, vulnerabilidades y compatibilidad real de sus dependencias transitivas antes de decidir cambios.
- No implementar RFC 6455 manualmente ni reemplazar el framework.
- Mantener los componentes HTTP/WebSocket ligeros; el negocio permanece en servicios de la aplicación.
- No imponer MariaDB, Redis, un esquema de usuarios, JWT ni un proveedor de autenticación.
- Preservar el carácter independiente del paquete Composer y su licencia MIT.
- Diseñar con pocas abstracciones, nombres descriptivos en inglés, tipado estricto y PHPDoc completo en todos los métodos, incluidos privados y tests cuando proceda.
- No utilizar el plugin como fuente de verdad de estados de negocio ni prometer entrega exactamente una vez.

Los nombres de APIs y valores siguientes son propuestas a validar, no contratos ya aprobados. Si una corrección de seguridad exige romper compatibilidad, discutir y documentar el impacto y la versión adecuada antes de publicarla.

## 4. Requisitos funcionales de la versión

### WS-01. Event loop y temporizadores — imprescindible

Permitir que la aplicación registre callbacks antes de arrancar y durante la ejecución, usando el mismo event loop que el servidor. Considerar inyección de LoopInterface o una API pequeña de temporizadores que no acople al consumidor a Ratchet. Soportar temporizadores únicos y periódicos, cancelación mediante identificador o handle y parada controlada. Validar intervalos positivos y definir el comportamiento de excepciones y reentradas. No crear un segundo loop ni usar sleep/usleep para esperar.

Criterios: un temporizador puede enviar a un usuario aunque no lleguen mensajes entrantes; cancelar impide nuevas ejecuciones; excepciones de callbacks se registran sin tumbar el servidor salvo fallos fatales; los timers se liberan al parar. Los callbacks síncronos de SQL o disco bloquean el loop: deben ser breves y acotados, sin prometer asincronía inexistente.

### WS-02. Ciclo de vida y contexto — imprescindible

Exponer hooks genéricos de conexión abierta, autenticación/asociación, cierre, error y cierre de sesión/revocación. Definir firmas, orden y datos disponibles. Distinguir conexión física de usuario autenticado; onOpen no equivale a login. Al abrir dos pestañas, un usuario está presente una sola vez a efectos de la aplicación, que puede calcular transiciones primera/última conexión.

Garantizar limpieza idempotente en cierre y error, incluso cuando el cierre provoca otro callback. Limpiar el identificador de conexión actual al salir de cada handler (try/finally); los callbacks periódicos no deben heredar el contexto de una petición anterior. Evitar exponer objetos internos mutables o tokens en eventos. Los hooks de aplicación no deben impedir liberar recursos si lanzan excepciones.

### WS-03. Heartbeat y detección de conexiones perdidas — imprescindible

Evaluar el keepalive WebSocket que ofrece Ratchet y sus dependencias; utilizar ping/pong de protocolo cuando sea posible. Diferenciarlo de una acción de aplicación llamada ping. Configurar intervalo y tiempo de expiración; documentar valores iniciales y relación con timeout de Nginx. Como orientación para pruebas, 30 s de heartbeat y una tolerancia configurable de 60–90 s, ajustables antes de fijar defaults.

Detectar desconexiones abruptas (red móvil, suspensión, cierre sin handshake), eliminar registros y ejecutar hooks una sola vez. No confundir socket vivo con jugador activo, conectado a efectos PvP o presente en una ubicación. Esa política corresponde a ApiVoid. La reconexión automática, backoff con jitter y resincronización se implementan en el cliente consumidor, no en el servidor PHP.

### WS-04. Autenticación, caducidad y revocación — imprescindible

Conservar el callback validador existente y el mecanismo de acciones protegidas. Revisar asociación/desasociación, cambios de identidad en una misma conexión, sesiones múltiples y tokens distintos de un mismo usuario. No permitir que autenticar una segunda sesión sobrescriba silenciosamente la credencial de otra; valorar almacenar autenticación por conexión y mantener índice usuario -> conexiones, conservando las APIs públicas compatibles.

Permitir validación periódica configurable o un mecanismo extensible de expiración y revocación. Verificar que un usuario revocado no sigue recibiendo datos protegidos sin enviar mensajes. Distinguir revocar una conexión, una sesión y todas las conexiones de un usuario. Definir política ante errores del validador (fallar de forma segura para datos protegidos, sin filtrar detalles). Mantener validación de acciones y autorización de canales en el servidor. No imponer formato JWT ni transportar tokens en URLs; documentar autenticación inicial sobre WSS y evitar persistir secretos innecesariamente.

### WS-05. Orígenes y exposición de red — imprescindible

Añadir configuración explícita de orígenes permitidos; verificar cómo Ratchet interpreta host, Origin y proxy inverso. Validar esquema/host/puerto según el mecanismo utilizado y comprobar casos reales de navegador. Definir una política explícita para clientes sin Origin (no aceptar implícitamente cualquier origen). Probar lista permitida y rechazo. El control de origen no sustituye autenticación ni autorización.

No introducir un cambio silencioso en instalaciones existentes: decidir si el wildcard heredado se mantiene con advertencia de configuración insegura durante 1.x o si se requiere configuración explícita y una versión mayor. Recomendar allowlist de producción y bind en loopback cuando exista proxy TLS; no fijar dominios de Void Universe en el plugin.

### WS-06. Límites y protección frente a abuso — imprescindible

Límites configurables de tamaño de mensaje, frecuencia por conexión y usuario, conexiones totales y, si resulta útil, conexiones por usuario y tiempo máximo sin autenticación. Considerar límites de cola saliente y consumidores lentos. Defaults y estrategia de rate limiting se decidirán tras medir; punto de partida para ensayos: 64 KiB por mensaje y 20 mensajes/s con ráfaga configurable, no parámetros de producción aprobados.

Verificar dónde se puede imponer un límite real de tamaño durante el ensamblado de frames y mensajes fragmentados: rechazar después de construir un mensaje grande no evita por sí solo consumo de memoria. Usar capacidades reales de Ratchet, documentar limitaciones y no prometer protecciones inexistentes. Validar estructura JSON, profundidad, tipos de action/data, y errores de protocolo según las responsabilidades de Ratchet. Proteger también acciones públicas. Documentar códigos y comportamiento ante rechazo o cierre; no revelar excepciones internas al cliente.

### WS-07. Logs y diagnóstico seguro — imprescindible

No registrar mensajes completos por defecto, ni tokens, credenciales, cookies o datos de usuario sensibles. Preferir metadata: acción, conexión, identificador correlativo, resultado, duración y código de error. Redactar secretos incluso con debug habilitado. Revisar getDebugInfo() para devolver métricas y estado sanitizado, no el mapa bruto de usuarios. Mantener acceso a diagnóstico bajo autorización de la aplicación. Evitar que el debug genere una cantidad ilimitada de logs. Documentar integración con logs OFW o callback configurable, sin imponer infraestructura externa.

### WS-08. Grupos y canales — deseable de alta utilidad

Proporcionar asociación servidor -> conexión a grupos genéricos y envío a grupos. Posibles operaciones a discutir: joinChannel, leaveChannel, sendToChannel, getChannelConnections, removeConnectionFromAllChannels. Definir qué métodos operan sobre conexión explícita y cuáles sobre contexto actual. Una conexión puede estar en varios canales y un usuario en varias conexiones; no duplicar envíos involuntariamente cuando se seleccionan múltiples destinatarios.

La aplicación decide autorización y altas/bajas; no ofrecer una acción pública que permita al navegador unirse a un canal arbitrario. Limpiar canales en desconexión, revocación o cambio de identidad. Definir comportamiento de canal vacío, suscripción repetida, envío a usuario ausente y fallos de envío. No persistir grupos de negocio en el plugin ni revelar sus miembros sin permiso.

Ejemplos genéricos de prueba: room:12, account:45. Los canales system, planet, combat y trade de Void Universe serán responsabilidad de ApiVoid.

### WS-09. Parada controlada y robustez del proceso — imprescindible

Permitir detener nuevas conexiones, cancelar temporizadores, cerrar sockets limpiamente y finalizar el event loop. Evaluar SIGTERM/SIGINT cuando PCNTL esté disponible y documentar alternativas y requisitos de plataforma. Parada acotada; las operaciones de negocio deben sobrevivir fuera del proceso. Definir start/stop repetidos y reset de estado para tests; no borrar registros de acciones sin intención explícita. Evitar que un fallo en un destinatario interrumpa todo un broadcast. Verificar uso de memoria, referencias estáticas, componentes por petición y recursos abiertos durante ejecución prolongada.

Documentar ejecución mediante systemd, usuario de servicio no privilegiado, reinicio, logs y proxy Nginx con Upgrade/Connection, HTTP/1.1 y timeout adecuado. No modificar Plesk ni desplegar nada durante este trabajo.

### WS-10. Extensibilidad y distribución desde otros procesos — imprescindible como capacidad, no como broker

El plugin debe permitir que un callback periódico o un adaptador de aplicación consuma eventos externos y utilice el envío por usuario/canal sin conexión entrante activa. No implementar un broker obligatorio ni hacer que sendToUser parezca funcionar desde PHP-FPM. Documentar explícitamente el alcance local al proceso.

Proporcionar un ejemplo de integración genérico con una fuente de eventos simulada o inyectable. Una futura integración Redis, socket Unix o cola SQL podrá construirse sobre los hooks y timers sin cambiar las acciones existentes. Si se propone una interfaz de fuente externa, justificarla y mantenerla mínima; no es obligatorio crear un sistema de plugins dentro del plugin.

## 5. Integración prevista en ApiVoid (fuera de alcance de la librería)

- REST/HTTPS para consultas y comandos autorizados de juego; WSS para avisos, presencia, combate, comercio directo y comunicaciones. No transmitir coordenadas cada frame; los clientes animan a partir de estado y fechas del servidor.
- PHP-FPM y tasks CLI registran cambios persistentes y eventos. El servidor Ratchet vive en un proceso CLI independiente.
- Propuesta inicial: transactional outbox en MariaDB, con escritura del evento en la misma transacción de negocio; el servidor WebSocket consulta lotes acotados con un timer de 250–500 ms como punto de partida sujeto a medición.
- El consumidor reclama/procesa eventos sin mantener bloqueos de BD mientras envía; decidir reintentos, retención, orden, identificadores, deduplicación, concurrencia, caída tras envío y reconexión en T07. Marcar distribuido no significa recibido. Los datos persistentes de notificaciones son distintos de la cola de transporte. No introducir Redis inicialmente.
- El frontend se resincroniza mediante REST al reconectar o detectar un hueco. Los eventos son avisos de cambios confirmados, nunca la única copia del estado.
- Separar contrato propio de publicación de eventos y adaptador de transporte. Los servicios escriben al outbox; un dispatcher consume y usa el adaptador WebSocket. El adaptador inicial usa este plugin y el futuro podrá usar OFW 10 nativo. Evitar que los servicios invoquen directamente OWebsocket.
- Nginx sirve `https://apivoid.osumi.es/api/...` y `wss://apivoid.osumi.es/ws`; el puerto interno (ejemplo 8080) se elegirá durante despliegue. El proceso se supervisa mediante systemd.
- Presencia, reglas PvP/Nul, autenticación de jugadores, moderación, grupos de juego y motor de acciones se diseñarán en Void Universe, no aquí.

No fijar aún el protocolo de eventos del juego, el esquema de outbox, el intervalo final, la política de presencia ni la estrategia de escalado multiproceso. T07 y T06 concretarán estos detalles.

## 6. Compatibilidad con OFW 9 y OFW 10

OFW 9.12.1 es la referencia inicial de ApiVoid y la versión mínima acordada para el plugin actualizado. Se declara ^9.12.1 y PHP >=8.5. La versión 1.0.1 publicada declaraba ^9.0 y PHP >=8.2; el aumento de mínimos es una incompatibilidad de plataforma que debe documentarse en la guía de migración y revisarse al decidir el versionado de la release. No afirmar compatibilidad con versiones futuras sin verificar.

OFW 10 se está desarrollando con objetivo de compatibilidad hacia atrás y PHP >=8.6. Su soporte nativo WebSocket está previsto para una fase posterior. La restricción ^9.12.1 impide resolver OFW 10 aunque el código sea compatible. Solo ampliar a `^9.12.1 || ^10.0` (o rangos efectivamente probados) cuando una versión de OFW 10 esté disponible y la matriz de pruebas pase. Si aún no está publicada, no bloquear 1.1.0: registrar una revisión posterior de compatibilidad. Comprobar especialmente ORequest, OComponent, OTask, configuración, autoload y vida útil de objetos. La actualización del framework y la posterior sustitución del transporte son dos cambios distintos.

La librería no tiene que anticipar una API nativa de OFW 10.3 todavía no definida. Documentar las decisiones reutilizables para ese futuro desarrollo.

## 7. Plan de ejecución por hitos

| Hito | Trabajo | Criterio de cierre |
|---|---|---|
| 0 | Auditar main, publicación, APIs, dependencias, compatibilidad y namespaces; acordar alcance y versión | Inventario real y plan consensuado; sin cambios de código prematuros |
| 1 | Añadir infraestructura de tests y caracterizar comportamiento 1.0.1 | Suite de regresión ejecutable; baseline conocida |
| 2 | Refactor mínimo del servidor, loop, timers, lifecycle y parada | WS-01, WS-02 y WS-09 comprobados |
| 3 | Autenticación, sesiones, heartbeat | WS-03 y WS-04 comprobados, incluidas múltiples conexiones y revocación |
| 4 | Orígenes, límites, logs y diagnóstico | WS-05 a WS-07 comprobados; decisiones de compatibilidad explícitas |
| 5 | Canales y extensibilidad para eventos externos | WS-08 y WS-10 comprobados, ejemplo sin mensajes entrantes |
| 6 | Integración, pruebas prolongadas, rendimiento y compatibilidad | Resultados reproducibles y limitaciones documentadas |
| 7 | README, docs, changelog, migración y release | Paquete probado, publicación autorizada por el usuario |

Reordenar hitos si la auditoría demuestra dependencias distintas, explicando los cambios. Cada hito se revisa con el usuario antes de avanzar. No crear commits o publicar en nombre del usuario.

## 8. Estrategia de pruebas

Usar PHPUnit ^13.4 con PHP 8.5 y 8.6. Utilizar dependencias de desarrollo y una matriz CI coherente. Tests unitarios con reloj/loop/conexiones simulados cuando resulte adecuado, y tests de integración con un proceso Ratchet real en puerto local libre. No depender de esperas largas ni de servicios públicos. Definir timeouts acotados y limpieza garantizada de procesos.

| Área | Casos mínimos |
|---|---|
| Regresión | Acciones públicas/protegidas, JSON válido/inválido, errores, ORequest, render de componentes, API pública 1.0.1 |
| Timers | Único, periódico, cancelar, excepciones, envío sin mensaje entrante, no heredar conexión actual |
| Conexiones | Alta/baja, cierre abrupto, cierre tras error, limpieza idempotente, varias conexiones del usuario |
| Autenticación | Token válido/inválido/expirado, sesiones distintas, revocación sin tráfico entrante, cambio de identidad, acceso protegido |
| Canales | Alta repetida, baja, múltiples canales, aislamiento, revocación y desconexión, envío fuera de contexto |
| Seguridad | Origin permitido/rechazado/ausente, límites y fragmentación, ráfagas, mensajes grandes, timeout no autenticado, debug sin secretos |
| Robustez | Fallos de callback, validador y envío, parada, reinicio, no fuga entre peticiones, consumidores lentos |
| Integración OFW | Arranque task, carga acciones, config, DTO/ORequest y componentes, compatibilidad de dependencias |
| Distribución externa | Evento de fuente simulada consumido por timer y entregado al usuario correcto; ningún envío a usuario revocado |

Pruebas de carga: establecer baseline antes de optimizar. Como escenario inicial de ensayo (no SLA), 10, 100 y 500 conexiones concurrentes, varias conexiones por cuenta, mensajes pequeños, broadcasts y churn de conexiones; medir latencia p50/p95/p99, CPU, RSS, conexiones, lag del event loop, errores y crecimiento de memoria tras desconectar. Hacer prueba prolongada y ciclos de parada/reinicio. Registrar PHP, OFW, Ratchet, ReactPHP, SO, límites de descriptores y hardware. Verificar restricciones del backend de loop disponible; no afirmar capacidad de miles de conexiones sin medición.

## 9. Documentación y publicación

Mantener README introductorio y documentación detallada en docs/ si el volumen lo justifica. Documentar instalación, configuración con defaults y seguridad, referencia de APIs, ejemplos de autenticación y canales, temporizadores, lifecycle, errores, integración externa, Nginx/systemd, limitaciones y guía de actualización desde 1.0.1. Corregir namespaces y bloques Markdown tras comprobarlos. Añadir CHANGELOG y texto de release. No incluir tokens reales en ejemplos.

Antes de publicar: composer validate, instalación limpia, auditoría de dependencias (composer audit), lint, suite de tests y matriz CI, comprobación del paquete generado y ejemplos ejecutables. Revisar qué rango de PHP/OFW es realmente compatible. Actualizar metadata/versionado de forma consistente con tags y Packagist. El usuario ejecuta pruebas en su entorno, sube cambios, crea tag/release y publica o comprueba sincronización en Packagist. No afirmar publicación antes de confirmación.

## 10. Definición de terminado

- Requisitos imprescindibles implementados y cubiertos por pruebas; alcance final de canales acordado.
- Compatibilidad OFW 9 verificada y cambios incompatibles declarados; OFW 10 verificado si está disponible o pendiente explícitamente.
- No exposición conocida de credenciales en logs/diagnóstico, controles de origen y límites documentados, revocación y limpieza probadas.
- Timers, hooks y envío externo utilizables sin lógica de Void Universe.
- Ejemplos, documentación, changelog, guía de migración y resultados de pruebas revisados.
- Versión publicada por el usuario y verificada. Informar a la conversación de Void Universe de versión, API definitiva, requisitos, restricciones y resultados de carga, para actualizar T07.

## 11. Instrucción para retomar en una conversación independiente

Utilizar este documento como punto de partida, no como sustituto del código actual. Acceder al repositorio `osumionline/plugin-websocket`, revisar su estado real y comenzar por el hito 0. Presentar los hallazgos, las posibles incompatibilidades y el plan de cambios antes de escribir código. Trabajar incrementalmente, entregando archivos o parches completos cuando corresponda. El usuario ejecutará los tests y subirá los cambios; el asistente revisará los resultados y el repositorio. No realizar commits remotos ni publicar automáticamente. No modificar OFW ni los repositorios Void durante este trabajo. Mantener este documento actualizado con decisiones, avances y pendientes para permitir continuidad entre conversaciones.

---

## 12. Seguimiento del desarrollo — 9 de diciembre de 2026

### Hito 0 — Auditoría cerrada y propuesta aceptada

- Base: `main`, commit `48864613c0f3cd12f7a1da45e50f75825b199b1a`, etiqueta `v1.0.1`; release GitHub del 6 de abril de 2026. Packagist también muestra 1.0.1 (https://packagist.org/packages/osumionline/plugin-websocket).
- Se mantiene la versión objetivo 1.1.0, sujeta a que los cambios incompatibles necesarios sean discutidos antes de publicarla.
- Mantener la fachada estática pública `OWebsocket` y extraer responsabilidades internas según sea necesario. Mantener Ratchet de partida; valorar composición directa de sus componentes para evitar el servidor Flash auxiliar de `App`, distinguir bind de host HTTP y controlar el loop.
- Los diez requisitos WS-01 a WS-10 quedan incluidos en el alcance propuesto, también los canales. No incluir lógica de juego ni worker/intervalo de consultas obligatorio. La propuesta inicial era mantener PHP >=8.2 y OFW ^9.0; queda sustituida por la decisión posterior del bloque 1.2 (PHP >=8.5, OFW ^9.12.1). OFW 10 pendiente de verificación.
- Hallazgos adicionales de revisión estática: doble validación por acción protegida; validador fuera del try/catch de componentes; posible reasociación de identidad a partir de la validación; llamada a método privado `debug()` desde handler anónimo; `data: []` admitido; argumentos del constructor de ORequest distintos en 9.0.0 y 9.12.1; `render()` en 9.12.1 puede devolver OStreamResponse. Ratchet App activa keepalive de 30 s, sin tolerancia independiente en su API. OriginCheck usa principalmente el host, no una comparación de origen completo. Estos hallazgos requieren pruebas donde corresponda.

### Hito 1 — Infraestructura y caracterización (en curso)

| Bloque | Estado |
|---|---|
| 1.1 Composer, PHPUnit, CI y pruebas unitarias | Cerrado: tests locales confirmados por el usuario y CI verde |
| 1.2 Integración con OFW real | Corrección entregada; pendiente de repetir pruebas y CI |
| 1.3 Integración Ratchet real y reproducción de errores | Pendiente |

**Bloque 1.1:** no se cambia `src/` ni se incrementa la versión. Composer declara PHPUnit `^11.5 || ^12.5 || ^13.0`, autoload-dev de tests y scripts `test` (excluye grupo legacy) y `test:legacy` (solo legacy). La matriz CI fija OFW 9.0.0 en PHP 8.2/8.3/8.4 y 9.12.1 en PHP 8.5/8.6, usando Composer para resolver las demás dependencias. Se excluye composer.lock del repositorio de esta librería para resolver cada combinación desde cero. El plugin Composer de migraciones `osumionline/plugin-updater` se desactiva en el proyecto raíz del plugin WebSocket: los tests no deben migrar ninguna aplicación; esto no modifica el comportamiento de Composer en las aplicaciones consumidoras.

Pruebas: registro de acciones, conexiones y envíos, JSON, autenticación, errores y despacho mediante un ORequest real de la dependencia instalada y componentes mínimos sin plantilla. Se utiliza una conexión en memoria que no simula el protocolo, ni invoca callbacks al cerrar. Reset temporal de propiedades estáticas vía reflexión, sin tocar producción; sustituir por reset soportado al refactorizar. Las pruebas que dependen de la forma actual de asociación serán revisadas al cambiar la política de autenticación.

El grupo `legacy` documenta cinco defectos de 1.0.1 (token compartido, broadcast tras revocación, doble validación, diagnóstico con secreto, array vacío). Son tests temporales con datos ficticios: cuando se corrija cada defecto, sustituir la expectativa insegura por la nueva expectativa segura y mover el caso al grupo de regresión. El éxito de estos tests **no** significa que la implementación sea segura. Ejecutar ambos grupos hasta que desaparezcan todos los casos legacy; retirar el script y el paso CI legacy entonces.

Ejecución inicial desde la raíz:

```bash
composer validate
composer update
composer test
composer test:legacy
composer audit
```

La auditoría se debe revisar sin desactivar bloqueos de seguridad. Registrar versiones resueltas y resultados de cada entorno. `composer validate` puede avisar sobre el campo `version` heredado; se conserva por ahora. No hay publicación nueva en este bloque.

**Validación de la entrega:** lint de los archivos PHP añadidos superado en PHP 8.4.24. No ha sido posible instalar dependencias ni ejecutar PHPUnit en el entorno de preparación (no hay Composer ni acceso a red). CI, ejecución real y auditoría de dependencias pendientes. No se han hecho commits remotos. Próximo paso: usuario ejecuta ambos grupos, comprueba CI y comunica resultados; después avanzar al bloque 1.2.



### Bloque 1.1 — Cierre

El usuario confirma que todas las pruebas y tests han pasado. Cambios subidos en `main`, commit `3a2cd98042f3bbf94cad4c3325cfea40f26bb865`; ejecución de GitHub Actions concluida con éxito: https://github.com/osumionline/plugin-websocket/actions/runs/48269317025. No se dispone del detalle de `composer audit` en la conversación; no afirmar ausencia de avisos de seguridad sin esa salida.

### Bloque 1.2 — Integración con OFW real

Se añade la suite `Integration` al XML de PHPUnit, manteniendo los scripts y la matriz del bloque anterior. Once casos nuevos (diez de regresión y uno legacy): lectura del Config.json real mediante OConfig, ausencia de configuración, carga de acciones desde la ruta de aplicación, carga repetida, archivo ausente, renderizado nativo de plantilla JSON, aislamiento de componentes y peticiones sucesivas, identidad en dos conexiones distintas, rechazo anónimo y recuperación tras excepción. Se caracteriza además el fallo de despacho de componentes convencionales en versiones sin renderizador nativo.

Hallazgo confirmado por código fuente: OComponent de OFW v9.0.0 no implementa `render()`, mientras que v9.12.1 sí. El plugin 1.0.1 exige este método. El rango Composer ^9.0 no demuestra compatibilidad funcional de todas las versiones, aunque los tests unitarios con dobles pasen. Los cuatro casos que requieren ejecución de un componente nativo se omiten cuando el método no existe; el caso legacy comprueba `server_error` en esas versiones y se omite si existe el método. Antes de publicar 1.1.0 determinar la versión mínima funcional y decidir si restringir Composer o implementar compatibilidad con el API antiguo. No introducir cambios de producción todavía.

Fuentes: https://github.com/osumionline/framework/blob/v9.0.0/src/Core/OComponent.php y https://github.com/osumionline/framework/blob/v9.12.1/src/Core/OComponent.php. Ambas versiones de OConfig permiten leer la sección plugins del JSON y resolver el directorio app.

La aplicación de prueba se crea en una ruta temporal única por test; usa OConfig, OComponent y ORequest reales, plantillas JSON y un contenedor global mínimo (no se inicia OCore ni el bootstrap completo). Se restaura el global y se elimina el directorio temporal al finalizar. La ruta única evita interferencias de require_once entre casos; no se presupone que clear() seguido de loadActions() permita recargar el mismo archivo en producción. La lectura privada de configuración se prueba mediante reflexión temporal, sin arranque de red. Las conexiones siguen siendo dobles en memoria; no se prueba aislamiento del contexto en callbacks de transporte, ni base de datos, ni fugas prolongadas. Estas pruebas quedan para los hitos correspondientes.

Suite acumulada: 49 casos definidos, 43 de regresión y 6 legacy. En OFW 9.12.1 se esperan 43 regresiones ejecutadas, 5 legacy ejecutados y 1 omitido; en OFW 9.0.0, 39 regresiones ejecutadas, 4 omitidas y 6 legacy ejecutados. Estos son resultados esperados, no resultados medidos. PHP lint superado en los nuevos archivos; no se ha ejecutado PHPUnit en el entorno de preparación. Usuario ejecuta ambos grupos, sube cambios y revisa CI antes de continuar al bloque 1.3. No se ha modificado src/ ni Composer ni se ha publicado una versión nueva.

### Bloque 1.2 — Corrección y nuevos mínimos

El usuario comunica 43 tests de regresión, 99 aserciones y cuatro fallos (testRendersRealComponent, testDoesNotReuseComponentOrRequest, testProtectedComponentUsesCurrentIdentity y testRecoversAfterRealComponentException); legacy superado según su informe. Las cuatro respuestas esperadas de éxito se convierten en server_error. La revisión de OFW v9.12.1 identifica una causa común concreta: OComponent inicializa OLog, cuyo campo string log_file_name recibe OConfig::getLog('name'), que devuelve null si no se configura. La aplicación temporal omitía log.name, mientras que el bootstrap normal de la aplicación puede suministrarlo. Se añade log.name = websocket-fixture a la configuración de prueba. No se altera producción ni se afirma que no existan otros fallos hasta repetir la ejecución. Se añaden dos pruebas directas del renderizador y del componente que lanza una excepción para hacer visibles los errores reales de inicialización y comprobar que el fixture roto llega a run().

Decisión explícita del usuario: PHP >=8.5, OFW ^9.12.1, sin compatibilidad con versiones anteriores. PHPUnit ^13.4, CI PHP 8.5 y 8.6 con OFW 9.12.1. Se elimina el test legacy de versiones sin render() y los cuatro skips condicionales correspondientes. Se mantienen los cinco legacy que caracterizan defectos propios del plugin. Suite esperada: 45 regresiones y 5 legacy, sin skips previstos. El aumento de requisitos debe figurar en CHANGELOG/migración; revisar la numeración de la release antes de publicar. Sin cambios en src/ ni incremento de versión durante este bloque. composer audit sigue pendiente de salida detallada.

Validación local de la entrega: lint PHP, estructura de Composer/CI y ZIP; ejecución funcional pendiente en el entorno del usuario (PHP 8.4 disponible aquí, sin Composer). Próximo paso: composer update, composer test, composer test:legacy, composer audit, subir y revisar CI; después bloque 1.3.

### Bloque 1.2 — Cierre

El usuario confirma que todas las pruebas y tests han pasado después de corregir la configuración del log y establecer los nuevos mínimos. Cambios en `main`, commit `543ad0d0bbc6e820128ec3c6c53dc859223252a9`; GitHub Actions concluido con éxito: https://github.com/osumionline/plugin-websocket/actions/runs/48271757569. Base de trabajo: PHP >=8.5, OFW ^9.12.1, PHPUnit ^13.4. No se dispone aún de la salida detallada de composer audit.

### Bloque 1.3 — Transporte Ratchet real y caracterización del arranque

Se añade `tests/Integration/OWebsocketRatchetTest.php` y fixtures en `tests/Fixtures/Network/`. Se mantiene sin cambios `src/`, Composer, XML y CI (la suite Integration ya se descubre automáticamente). Seis regresiones: handshake real y renderizado de componente OFW; mensajes inválidos y recuperación; login sintético y acciones protegidas; aislamiento entre dos sockets con usuarios diferentes; ping/pong de protocolo iniciado por el cliente; detección de EOF TCP y eliminación de conexión. No son pruebas de heartbeat iniciado por servidor ni de desconexión silenciosa sin EOF.

Debido al error existente del handler anónimo, las seis pruebas usan un adaptador **exclusivo de tests**, que conecta `Ratchet\Server\IoServer`, `Ratchet\Http\HttpServer`, `Ratchet\WebSocket\WsServer` y el dispatcher público existente. El adaptador usa try/finally y no ejecuta `OWebsocket::start()`. Por tanto, ni el aislamiento del contexto en este adaptador ni el cierre demuestran que los callbacks de producción estén corregidos. Se migrarán al servidor de producción en hito 2, retirando el adaptador cuando sea posible. El servidor de prueba escucha solo en 127.0.0.1, con puerto efímero asignado por el sistema. Cliente de test mínimo y acotado (solo handshake y frames pequeños no fragmentados); no constituye una implementación de WebSocket para producción. No se añaden dependencias de cliente ni servicios externos.

Séptima prueba, grupo `legacy`: invoca el `OWebsocket::start()` original en un proceso PHP independiente con debug=false; inicia handshake y exige salida de error con la excepción exacta de acceso a `OWebsocket::debug()` privado, no cualquier caída. Ratchet App v0.4.4 abre además el puerto fijo 8843 para Flash; se comprueba que esté disponible antes de lanzar este caso, y se omite únicamente ese caso si ya está ocupado. No ejecutar el legacy simultáneamente en varios procesos del mismo host; el puerto principal del legacy se selecciona previamente y se libera antes del arranque, con pequeña posibilidad de carrera. No ejecutar contra servidores de producción. En hito 2 sustituir este caso por handshake/dispatch satisfactorio del servidor de producción sin puerto Flash, y convertirlo en regresión.

Subprocesos mediante proc_open con PHP_BINARY (sin shell), directorios temporales propios, límites de espera y limpieza en tearDown. Se requiere que proc_open, proc_get_status, proc_terminate y streams TCP locales estén disponibles en el entorno de pruebas. El servidor de despacho de prueba tiene watchdog de 15 segundos; el proceso del arranque legacy se termina desde el padre en caso de fallo. Logs de fixtures contienen solo datos sintéticos. Ningún cambio en ejecución de aplicaciones consumidoras.

Suite acumulada esperada: 51 regresiones y 6 legacy (57 definidos; posible skip del único legacy de red si TCP 8843 está ocupado). Ejecutar `composer test`, `composer test:legacy` y opcionalmente `vendor/bin/phpunit --filter OWebsocketRatchetTest` (Windows: `vendor\bin\phpunit --filter OWebsocketRatchetTest`). Sin composer update. Lint superado con PHP 8.4.24; no se ha ejecutado PHPUnit ni Ratchet real aquí por falta de dependencias y PHP >=8.5. La validación funcional, CI y auditoría siguen pendientes de ejecución por el usuario. No se han hecho commits remotos ni publicado nada. Al cerrar el bloque 1.3, comenzar hito 2 por un arranque de servidor con loop explícito y handler de producción, preservando la fachada pública; sustituir el caso legacy de arranque y reutilizar el cliente de prueba. A continuación introducir timers, hooks y parada controlada de forma incremental.

### Hito 1 — Cierre definitivo

El usuario confirma que todos los tests del bloque 1.3 han pasado y se han subido los cambios (commit a608edddf5e451bb37cf287d479a01a6c694a265, CI https://github.com/osumionline/plugin-websocket/actions/runs/48273122229). Se actualiza actions/checkout de v4 a v7 para usar Node.js 24 sin el aviso de Node.js 20. Último commit de hito 1: 2fdcd28ac86217ad43b289a1ee94cd99cfba41cc; CI https://github.com/osumionline/plugin-websocket/actions/runs/48279783622 concluido con éxito; usuario confirma que desaparecen los avisos. Base: 51 regresiones y 6 legacy definidos, 57 en total. No consta salida detallada de composer audit.

### Hito 2 — Plan de ejecución

2.1: composición de servidor y handler; 2.2: contexto y limpieza de conexiones, incluidos callbacks anidados; 2.3: API de loop/timers; 2.4: hooks públicos; 2.5: parada controlada, reinicio y cierre. Mantener la fachada estática. Los hitos posteriores mantienen el alcance original.

### Bloque 2.1 — Arranque de producción

Se sustituye Ratchet App por OWebsocketServer (SocketServer + IoServer + HttpServer + Router/Route + WsServer), todo sobre un mismo LoopInterface obtenido mediante Loop::get(). Se conserva start(): void, registro de acciones, dispatcher y demás API existente. Se declara como dependencia directa react/event-loop ^1.2, react/socket ^1.9 y symfony/routing ^6.4 porque se usan sus APIs de forma directa; Ratchet ^0.4.4 se mantiene. No se crea el servidor de políticas Flash ni se reserva el puerto 8843. Se mantiene el keepalive de Ratchet de 30 s; su configuración, cancelación y tolerancia siguen pendientes. El socket de escucha se libera al regresar del loop, pero aún no se garantiza parada/reinicio integral ni cancelación de todos los timers. No se invoca un segundo loop.

Configuración: host conserva su significado real de host HTTP de la ruta, no de bind; se añade bind_address (IP literal IPv4/IPv6, por defecto 127.0.0.1). El puerto 0 permite asignación efímera por el SO (tests); producción usa puerto explícito. Se preserva la restricción GET, ruta y host HTTP de Ratchet App. El wildcard de orígenes existente sigue en efecto; Host no es Origin. El control de origen completo queda en hito 4. No se abre ninguna interfaz adicional por defecto. El handler OWebsocketHandler evita acceder a debug privado y deja de registrar el payload entrante íntegro; los otros logs y getDebugInfo se sanitizarán en hito 4. onMessage limpia el contexto en finally; onClose retira la conexión e intenta conservar un contexto distinto activo; onError solicita cierre y garantiza una llamada de limpieza. La revisión completa de reentradas, limpieza, errores y recursos corresponde al bloque 2.2. No se cambia todavía la autenticación por usuario, ni los restantes cinco legacy.

Se elimina DispatchHandler exclusivo de tests. Todos los tests de red pasan por start() de producción; fixture con debug activado para obtener del mensaje Listening on el puerto efímero y watchdog de 15 s en el loop compartido (no es API de readiness pública). El cliente permite variar Host/path en el handshake. El legacy de arranque se sustituye por una regresión que arranca simultáneamente dos procesos con puertos efímeros y comprueba su independencia; se añaden regresiones de rechazo HTTP 404 ante host y ruta incorrectos, y pruebas unitarias básicas del handler. No se usan puertos fijos ni se exige un servicio externo. Estos ensayos no demuestran todavía escalado multiproceso de eventos, heartbeat configurable, Origin seguro o parada controlada. Para aplicar el parche, ejecutar git apply --check y git apply en la raíz sobre el commit de partida, composer update, composer test, composer test:legacy y composer audit. Pendiente ejecución con PHP 8.5/8.6 y dependencias reales; no se publica ninguna versión ni se realizan commits remotos.

Suite esperada: 57 regresiones (51 anteriores + 1 legacy reconvertido + 2 pruebas de ruta + 3 unitarias del handler), 5 legacy; 62 definidos. Pruebas unitarias nuevas: contexto tras mensaje inválido, cierre repetido preservando contexto ajeno, cierre por error con limpieza. Validación de entrega: parche contrastado con el prefijo exacto del archivo de producción y las versiones de los fixtures/documentos de main; comprobación de sintaxis de archivos nuevos/modificados disponibles y estructura JSON. PHPUnit y servidor Ratchet real pendientes por falta de dependencias y PHP >=8.5 en el entorno de preparación.

### Bloque 2.1 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `bffd655c9793923aa4e89c175c3eaa9425f84469`, CI https://github.com/osumionline/plugin-websocket/actions/runs/48285907011 concluido con éxito. Base: 57 regresiones y 5 legacy. Sigue sin constar la salida detallada de composer audit.

### Bloque 2.2 — Contexto y ciclo de vida de conexiones

Se mantiene la fachada estática y la semántica pública de removeConnection() (retirada del registro actual, sin solicitar cierre de transporte) y clearUserData() (cierre de todas las conexiones del usuario, o del usuario actual si no se proporciona ID). Se centraliza la retirada del registro de conexión y del índice de usuario en removeConnectionObject()/detachUserConnection(). Los nuevos métodos públicos marcados @internal son puntos de colaboración del handler, no la futura API de hooks. Se comprueba identidad del objeto de Ratchet, además del resourceId, para ignorar mensajes, cierres y errores tardíos de sockets ya retirados cuyos identificadores puedan haberse reutilizado. Alta repetida del mismo objeto es idempotente; un objeto diferente que intenta ocupar un identificador aún registrado produce RuntimeException. No se modifica la política de autenticación ni la credencial compartida por usuario (hito 3). Se conserva el identificador original del índice cuando PHP convierte una cadena numérica canónica a la misma clave entera; no se introduce una equivalencia general de cadenas numéricas (p. ej. '01' no equivale a 1).

El handler ejecuta los mensajes con withConnectionContext(): captura el objeto previo, selecciona el socket emisor y en finally restaura el contexto anterior solo si ese objeto sigue registrado; si ha desaparecido, queda null aunque el identificador haya sido reutilizado. Fuera de una acción de transporte normal no queda contexto. Los callbacks son síncronos; esta API no garantiza aislamiento con Fibers o callbacks asíncronos suspendidos. Los métodos heredados de selección manual siguen disponibles. onClose elimina explícitamente el objeto sin alterar el contexto de otra conexión. onError retira antes de solicitar close(), evitando dobles cierres por callbacks reentrantes. clearUserData() toma una instantánea de los sockets del usuario, retira todos sus registros antes de cerrar cualquiera, y después solicita el cierre de cada uno. Si un cierre lanza Throwable se aísla el fallo para que no impida limpiar los demás; se emite un mensaje genérico en debug, no se afirma que el socket haya cerrado físicamente si la operación falla. El sistema de logs definitivo, los hooks, el aislamiento de fallos de envío y la parada completa quedan en sus bloques correspondientes. No se introducen nuevos temporizadores ni servicios externos.

Se amplía MemoryConnection con un callback de cierre síncrono opcional, sin modificar su comportamiento por defecto. Nueve regresiones nuevas: despacho anidado, excepción anidada, contexto anterior cerrado/reemplazado, callbacks tardíos ante reutilización de ID, alta repetida, colisión de ID vivo, error reentrante, cierre masivo con excepción y callbacks síncronos, alias de claves numéricas en el índice. Las aserciones de un callback de cierre que podría ser capturado por producción se realizan fuera de él a partir de observaciones. Se mantienen los cinco legacy y las pruebas de red anteriores. Total esperado: 66 regresiones + 5 legacy = 71 tests. Sin cambios de dependencias, CI ni versión. Aplicar parche sobre commit de partida, ejecutar composer test y composer test:legacy. Lint PHP 8.4 disponible; validación funcional con PHP 8.5/8.6, PHPUnit y Ratchet pendiente en el entorno del usuario. Siguiente bloque tras validación y revisión de CI: 2.3, API de temporizadores y event loop compartido.

### Bloque 2.2 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `1097034e24cebefe0cadd316dff8a5b928c2a1f5`, CI https://github.com/osumionline/plugin-websocket/actions/runs/48288812347 concluido con éxito. Base: 66 regresiones y 5 legacy. Sigue sin constar la salida detallada de composer audit.

### Bloque 2.3 — Event loop y temporizadores de aplicación

Se implementa WS-01 mediante una API pequeña, independiente de los tipos de Ratchet/ReactPHP para el consumidor: `OWebsocket::addTimer(float $interval, callable $callback): int`, `addPeriodicTimer(float $interval, callable $callback): int`, `cancelTimer(int $id): bool` y `hasTimer(int $id): bool`. Intervalos en segundos, admiten fracciones, deben ser finitos y estrictamente positivos; 0, negativos, INF y NAN se rechazan con InvalidArgumentException. El callback es síncrono, sin argumentos obligatorios; el valor de retorno no controla el timer. Los identificadores son enteros opacos, válidos dentro del proceso, nunca se reutilizan dentro del registro. La cancelación de un ID inexistente o ya finalizado devuelve false; no interrumpe un callback que ya se ejecuta. Un timer único deja de estar registrado antes de llamar a su callback; uno periódico permanece hasta que se cancele (también puede cancelarse a sí mismo). No se garantiza una frecuencia exacta ni se recuperan ticks perdidos; se sigue la planificación de ReactPHP.

El registro interno OWebsocketTimerRegistry se crea de manera perezosa, no crea ni ejecuta ningún event loop. Antes de start() conserva las entradas pendientes, incluida la posibilidad de cancelarlas. start() obtiene Loop::get() una vez, adjunta el registro y usa ese mismo LoopInterface para OWebsocketServer; los intervalos pendientes comienzan a contar en ese momento, no en la llamada previa a addTimer(). Una vez activo, nuevos registros se programan inmediatamente en ese loop. Se rechaza un segundo start() mientras el registro está activo. No se debe llamar a start() desde un loop ya ejecutado externamente. No se expone el loop directamente en la API de temporizadores. En finally al retornar o fallar el arranque tras adjuntar el registro, se cancelan y eliminan todos los timers de aplicación y se libera la referencia al loop; los IDs antiguos no se reutilizan. Si falla la configuración antes de adjuntar, los timers siguen pendientes; si falla la programación al adjuntar o el bind posterior, se limpian. Registrar de nuevo después de retornar queda pendiente para otro arranque. La parada pública, el cierre completo de conexiones y la cancelación del keepalive interno de Ratchet quedan pendientes (bloques 2.5 y 3); la limpieza de este bloque no cancela timers ajenos registrados directamente en ReactPHP ni garantiza todavía reinicios seguros del servidor.

Cada callback se inicia con contexto de conexión null. En finally solo se restaura un contexto anterior si sigue existiendo el mismo objeto registrado; no se restaura un socket sustituido. Para enviar desde un timer utilizar destinatarios explícitos, p. ej. sendToUser(), o los broadcasts existentes; send() no tiene destinatario implícito. La autorización de envíos y revocación sigue pendiente en hito 3; no se pretende que estos métodos sean seguros para datos protegidos hasta entonces. Los Throwable capturables se aíslan, sin tumbar el loop, y se registra un error genérico con ID del timer mediante error_log incluso con debug false, sin mensaje de excepción, payload ni traza. Un periódico que falla sigue programado; el consumidor puede cancelarlo si lo desea. No se atrapan fallos no recuperables del proceso. Un callback síncrono de SQL/disco bloquea todo el loop: mantenerlo breve, acotado y con intervalos elegidos por la aplicación. No se introduce ningún polling, acceso a BD, worker obligatorio ni intervalo de aplicación por defecto. Se conserva temporalmente el keepalive de protocolo de Ratchet de 30 s, independiente de estos timers.

Se añaden 11 regresiones de temporizadores con StreamSelectLoop real y watchdog acotado: registro/cancelación pendiente, único, periódico autocancelable, cancelación programada, registro anidado, aislamiento de Throwable con log sin secretos, contexto independiente y envío explícito, no restaurar socket sustituido, limpieza y no reutilización de IDs, intervalos inválidos y rechazo de segundo loop. Se amplía la prueba de red con dos casos: timer registrado antes de start() y push dirigido tras una acción real sin nueva petición del cliente (el otro usuario no recibe el evento); limpieza de timers de aplicación cuando retorna start(), deteniendo ReactPHP directamente solo desde el fixture. Se amplía LocalClient para recibir un JSON sin enviar petición, y se añade TimerProbeComponent exclusivo de tests. No hay nuevas dependencias, cambios CI ni incremento de versión. Suite esperada: 79 regresiones (66 + 11 + 2), 5 legacy, total 84. La ejecución efectiva de PHPUnit y Ratchet en PHP 8.5/8.6 queda pendiente del usuario. Siguiente bloque tras validación y CI: 2.4, hooks de ciclo de vida.

### Bloque 2.3 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `ee87ce0344c90358b624a70890f2144418f81c84`, CI https://github.com/osumionline/plugin-websocket/actions/runs/48293831361 concluido con éxito. Base: 79 regresiones y 5 legacy (84 casos). Sigue sin constar la salida detallada de `composer audit`.

### Bloque 2.4 — Hooks públicos de ciclo de vida (WS-02)

Se añade una API de observación genérica, síncrona y opt-in: `OWebsocket::on(OWebsocketLifecycleEvent $event, callable $listener): int` y `OWebsocket::off(int $id): bool`. Cada registro recibe un ID opaco distinto dentro del proceso; no se reutiliza al retirar un listener. `off()` devuelve false si no existe; no interrumpe el callback que ya se ejecuta. Los listeners permanecen registrados hasta retirarlos; no se eliminan por retornar start(), al ser configuración de aplicación reutilizable. Se pueden registrar antes o durante start(); no se reproducen eventos pasados. `OWebsocketLifecycleEvent` es un enum string y `OWebsocketLifecycleNotification` una clase final readonly. Cada notificación contiene exclusivamente `event`, `connection_id` (int|string|null), `user_id` (int|string|null), `user_connection_count` (?int) y `reason` (string). No se incluyen tokens, datos de usuario, mensajes de excepciones, trazas, payloads, ni objetos mutables del transporte. La identidad de conexión solo es válida dentro del proceso y puede reutilizarse tras retirar el objeto; el número de conexiones es una instantánea del índice de asociaciones después de esa transición, no de sesiones validadas ni del estado futuro. `null` representa un socket sin identidad o un evento global sin socket, según el campo.

| Evento | Motivo / semántica |
|---|---|
| `ConnectionOpened` (`connection_opened`) | `open`: alta del socket después del upgrade, identidad y contador null. Una apertura repetida del mismo objeto no emite otro evento. |
| `UserAssociated` (`user_associated`) | `association` al asociar por primera vez; `identity_changed` al cambiar de usuario. Contador del nuevo usuario tras el alta. No se repite al actualizar el token o datos del mismo usuario, ni al revalidar una acción protegida sin cambiar identidad. |
| `UserDisassociated` (`user_disassociated`) | Retirada de una asociación por `identity_changed`, `transport_closed`, `transport_error`, `manual_remove` o `user_clear`; usuario anterior y contador tras la retirada. |
| `ConnectionClosed` (`connection_closed`) | Retirada lógica del socket del registro por los cuatro motivos de cierre anteriores (no `identity_changed`). Incluye la identidad anterior y contador tras retirada, o null si era anónimo. No certifica que el cierre TCP haya concluido; removeConnection() históricamente solo retira el registro. |
| `ConnectionError` (`connection_error`) | `transport_error`: error Ratchet sobre un objeto aún registrado, después de retirar registros y antes de emitir sus eventos de desasociación/cierre. No es un evento de error de componente o validador; no propaga la excepción de transporte. |
| `UserRevoked` (`user_revoked`) | `user_clear`: una vez por clearUserData() efectiva, después de registrar las retiradas de todas las conexiones, con connection_id null y contador 0. Solo informa de retirada local de todas las asociaciones; no revoca credenciales en una BD ni garantiza que no se vuelvan a utilizar. El mecanismo real de revocación por sesión/conexión, autenticación y revalidación llegará en hito 3. |

Se publican instantáneas de transiciones ya confirmadas en memoria; los callbacks no tienen veto sobre ellas. En cambio de identidad se confirman ambos índices antes de notificar: desasociación anterior y después asociación nueva. En cierre por error, orden error -> desasociación si existe -> cierre lógico. En cierre normal, desasociación si existe -> cierre lógico. En clearUserData() se retiran todos los sockets primero, se captura una secuencia desasociación/cierre por socket y luego revocación local; se garantiza solicitar el cierre físico de todos los objetos incluso si un listener o close() falla. El contador de cada evento refleja la transición capturada: puede ser 1 aunque, al entregarse el evento de un lote de clearUserData(), el estado consultado ya sea 0. Los callbacks tardíos y repetidos no duplican eventos; se conserva comprobación de identidad del objeto. Los cierres provocados por callbacks reentrantes se encolan detrás de todo el lote pendiente, sin interrumpir listeners del evento actual; en ese caso el cierre físico puede ocurrir antes de que se entreguen las notificaciones encoladas. No se garantiza el estado actual de un socket a partir de una instantánea pasada. No se emiten eventos de presencia del juego ni se confunde onOpen con login.

`OWebsocketLifecycleRegistry` entrega en orden de registro por tipo; añade transiciones reentrantes al final de la cola FIFO. Un listener añadido durante la entrega puede recibir la siguiente notificación, no la que se está entregando; uno eliminado antes de su turno no se ejecuta. Cada listener se ejecuta con contexto null, restaurando el objeto anterior solo si sigue registrado, mediante un helper compartido con los temporizadores. Las excepciones Throwable capturables se aíslan por listener y se registra de forma segura el ID de listener y nombre de evento, incluso con debug desactivado; una excepción no detiene otros callbacks ni impide cierre. No se exponen detalles sensibles. Los listeners deben ser breves y síncronos, evitar reentrancia cíclica y no bloquear el loop. No son un bus externo ni un mecanismo de autorización; para operaciones explícitas se usan los IDs de la notificación. Para presencia futura de ApiVoid, observar UserAssociated con count 1 y UserDisassociated con count 0, aplicando la política y validación propias. El evento de asociación refleja la API de confianza setUserData(), que por ahora no valida por sí sola el token; no se afirma autenticación efectiva. Se añade una comprobación al despacho protegido después de setUserData(): si un listener elimina/sustituye el socket, se abandona la acción, y si altera identidad o token de la asociación antes del despacho, se devuelve unauthorized. Esta protección de reentrancia no reemplaza el rediseño de autenticación de hito 3.

Se añaden 13 pruebas unitarias: apertura/cierre idempotentes, varias conexiones y primeros/últimos cambios de asociación, cambio de identidad y estado confirmado, error reentrante, clearUserData() en lote y revocación local, altas/bajas de listeners, aislamiento de errores y logs, orden reentrante, restauración de contexto sin reutilizar sockets, payload readonly sin secretos, retirada manual, y dos casos de cancelación de despacho protegido tras cambios inducidos por listeners. Se añade una integración con dos sockets TCP reales del mismo usuario y retirada abrupta de uno, verificando orden, identidad, contadores y contexto de todas las notificaciones. El fixture de red registra los listeners antes de start(), y el reset de tests limpia también el registro de hooks. Suite esperada: 93 regresiones (79 + 13 + 1) y 5 legacy, total 98. Sin cambios en dependencias, CI ni versión. Se comprueba sintaxis PHP 8.4 y se ejecutan los 13 casos unitarios nuevos junto con 50 previos mediante harness local de aserciones y dobles de Ratchet/ORequest; no equivale a PHPUnit ni al servidor real. Se verifica el parche contra blobs exactos de los cinco archivos existentes del commit de partida. Validación real en PHP 8.5/8.6 con PHPUnit y Ratchet pendiente del usuario. Siguiente paso: bloque 2.5, parada controlada y reinicio; integrar entonces las retiradas por shutdown en los hooks y completar el ciclo de vida del servidor.

### Bloque 2.4 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `e97a4175d22f13a54364aa22dad131e0d57ada5f`; GitHub Actions https://github.com/osumionline/plugin-websocket/actions/runs/48301485167 concluido con éxito. Base: 93 regresiones y 5 legacy (98 casos). Sigue sin constar la salida detallada de `composer audit`.

### Bloque 2.5 — Parada controlada y reinicio (WS-09, cierre de hito 2)

Se añade `OWebsocket::stop(): bool`, que devuelve true únicamente al iniciar una parada de un servidor activo; devuelve false antes del arranque, durante una parada ya solicitada o después de retornar start(). `isRunning(): bool` indica si start() posee un transporte activo, incluyendo la fase de parada hasta que finalice su limpieza. La llamada stop() no interrumpe el callback síncrono que la origina y no garantiza que la respuesta de una acción que solicita directamente stop() pueda enviarse, porque las conexiones se retiran en esa llamada. Si se necesita confirmar una acción antes de parar, programar la parada desde un timer posterior. El segundo start() simultáneo sigue prohibido, también durante el shutdown. Se rechazan nuevas altas de temporizadores de aplicación durante el shutdown y se cierran las conexiones que intenten darse de alta en ese estado sin añadirlas al registro.

Secuencia de parada: marcar stopping, cerrar socket de escucha, cancelar el keepalive interno y todos los timers de aplicación, retirar en un lote todas las conexiones y asociaciones del registro y limpiar el contexto, emitir las notificaciones de retirada con reason `server_stop`, solicitar close() a cada WebSocket (Ratchet genera la trama de cierre normal 1000), y finalizar las escrituras de los transportes TCP restantes. El servidor mantiene un inventario de todos los peers TCP desde la aceptación, incluidos aquellos que todavía no han completado el handshake. Si se vacía el inventario se detiene el loop; si no, un temporizador interno de 1 segundo fuerza el cierre de los peers restantes y detiene el loop. Este margen es una decisión provisional de implementación, no una confirmación de entrega ni una espera por un close frame de respuesta. Los hooks son síncronos y pueden bloquear el inicio/ejecución del margen; no se garantiza un plazo total de parada si un callback bloquea el loop. `ConnectionClosed` sigue significando retirada lógica del registro, no una certificación de cierre TCP. Se emite `UserDisassociated` por cada asociación retirada, con su contador posterior, y `ConnectionClosed` por socket. No se emite `UserRevoked` por shutdown: no se invalida ninguna credencial. No se cambia todavía el modelo de autenticación ni la política de presencia del juego.

Ratchet v0.4.4 no devuelve el TimerInterface en `WsServer::enableKeepAlive()`. Se añade un adaptador interno `OWebsocketKeepAliveLoop` que implementa LoopInterface y delega sobre el mismo loop, reteniendo únicamente las referencias de los timers registrados mediante él. Se entrega exclusivamente a enableKeepAlive(); al parar, cancela sus timers sin tocar los de otros consumidores del loop. Se conserva el comportamiento de ping/pong y el intervalo de 30 s de Ratchet; el heartbeat configurable y su política de timeout corresponden al hito 3. No se recurre a reflexión sobre campos privados de Ratchet ni se implementan tramas RFC6455 propias en producción.

El finally de start() asegura la retirada de registros, timers y recursos del servidor incluso si se detiene el loop externamente o se produce un error de arranque/ejecución después de adjuntar el registro de timers. En estas salidas de emergencia no se garantiza el vaciado de escrituras: se fuerza la liberación de los peers restantes. Se cancelan las señales propias y el timer de gracia pendiente. No se cancelan trabajos de terceros registrados directamente en ReactPHP; el uso soportado continúa siendo start() como propietario de la ejecución del loop, no desde un loop externo ya en ejecución. Al reiniciar dentro del mismo proceso se mantienen el registro de acciones, listeners de ciclo de vida y función de validación; las conexiones, asociaciones, contexto y timers de aplicación de la ejecución anterior no se mantienen. Se deben registrar nuevos timers para la nueva ejecución, y sus IDs siguen siendo monotónicos en el registro. No se promete reinicio de servicios externos ni supervivencia de estado de aplicación.

Configuración opcional `handle_signals` (por defecto true): cuando PHP CLI y el event loop permiten señales POSIX (pcntl, SIGINT, SIGTERM), se instalan listeners que llaman a stop(). En Windows o plataformas sin soporte no se instalan; stop() sigue disponible. El consumidor que ya gestione señales puede configurar false. El plugin usa las facilidades de señales del loop y retira únicamente sus listeners al parar; no gestiona ni restaura handlers POSIX instalados fuera de ReactPHP. SIGKILL, caída del proceso, fallo de hardware y callbacks bloqueantes no permiten garantizar una parada ordenada. El futuro despliegue bajo systemd deberá conceder tiempo suficiente antes de forzar la terminación; no se despliega ningún servicio desde este plugin.

Se añaden 6 regresiones: 2 unitarias (stop inactivo conserva timers pendientes; el adaptador cancela únicamente timers propios) y 4 integraciones (cierre normal 1000 de sockets autenticados/anónimos y cierre de TCP sin upgrade, con eventos y estado limpio; reinicio en el mismo proceso con acciones/listeners/validador persistentes; fallo de arranque y recuperación — puerto ocupado en POSIX, puerto inválido en Windows para evitar las diferencias de reutilización de sockets —; parada por SIGTERM, omitida si no hay pcntl/soporte POSIX). Se refuerza el test de retorno de start() por parada directa del loop y se comprueba que, después de cancelar el watchdog externo del fixture, una ejecución del loop retorna naturalmente por no quedar trabajo del servidor (un keepalive o listener de señal filtrado impediría finalizar en el plazo del test). La infraestructura de red mantiene límites de espera y termina los procesos de prueba si fallan. Suite esperada: 99 regresiones y 5 legacy (104 casos definidos); en Windows 98 regresiones ejecutadas y 1 omitida por señales, y en Linux con pcntl 99 ejecutadas. Sin cambios en dependencias, CI ni versión. Se verifica sintaxis PHP 8.4 y se ejecutan 65 casos unitarios con dobles de dependencias/aserciones y dos ciclos simulados de start()/stop(); no equivalen a PHPUnit ni al servidor real. Se contrastan los blobs de partida de los 9 archivos existentes modificados con el commit e97a417. La validación funcional con PHP 8.5/8.6, ReactPHP y Ratchet instalados sigue pendiente en el entorno del usuario. Siguiente paso tras confirmación y CI: cerrar hito 2, revisar requisitos de hito 3 (autenticación por conexión, revocación y heartbeat) y descomponer su implementación en bloques pequeños.

### Bloque 2.5 — Cierre de hito 2

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `476f7de1191aca4d5a860bdfafd27484746d75c7`; CI https://github.com/osumionline/plugin-websocket/actions/runs/48303913393 concluido con éxito. Base: 99 regresiones y 5 legacy (104 casos definidos, con el skip de señales donde no haya soporte). Hito 2 cerrado. Sigue sin constar la salida detallada de `composer audit`.

### Hito 3 — Descomposición

| Bloque | Objetivo |
|---|---|
| 3.1 | Credenciales y datos de sesión independientes por conexión |
| 3.2 | Validación de credenciales, autenticación efectiva y acciones protegidas |
| 3.3 | Revocación por conexión, sesión y usuario |
| 3.4 | Autorización de mensajes salientes |
| 3.5 | Heartbeat configurable y detección de conexiones perdidas |

### Bloque 3.1 — Credenciales independientes por conexión (WS-04)

Se mueve el campo token al registro de la conexión, junto a su identidad y sus propios datos de sesión. El índice por usuario mantiene el ID, las conexiones asociadas y, por compatibilidad, la vista de metadata compartida que ya existía; no almacena un token de sesión propio. La nueva conexión comienza anónima (token null, data vacía), y se eliminan sus credenciales y datos al retirar el registro por cualquier vía existente, incluida parada controlada. El cierre de una conexión no modifica las credenciales de las restantes. Se conserva el índice por usuario y la política de hooks del bloque 2.4: asociar al mismo usuario con un token nuevo no es otra asociación física, ni cambia el contador. No se emite aún un evento de autenticación efectiva.

`setUserData()` sigue siendo una operación de confianza de la aplicación; no valida el token automáticamente. La firma permanece igual. Se eliminan las claves reservadas `id` y `token` de los datos adicionales. Los datos locales de la conexión se fusionan solo cuando la identidad y el token coinciden con los anteriores; al cambiar alguno se reemplazan por los nuevos. No se trasladan datos de una conexión a otra. `getUserData()` sin ID devuelve la identidad, token y datos locales de la conexión actual (null para anónima/ausente). `getUserData($id)` con ID explícito mantiene la vista compartida de metadata del usuario, pero elimina la clave de credencial `token`: no hay una credencial única por usuario y elegir una sesión arbitrariamente sería incorrecto. Este cambio de contrato debe aparecer en la guía de migración. La vista explícita continúa fusionando datos de las asociaciones como en 1.0.1; puede contener valores históricos y no debe usarse para autorización, ni como fuente de datos de una sesión. Los datos adicionales son suministrados por código de confianza y el consumidor no debe guardar secretos innecesarios allí. No se exponen credenciales por una nueva API de consulta global.

Las acciones protegidas y `isAuthenticated()` consultan ahora el token de su propia conexión. Se conserva temporalmente la lógica de validación anterior, incluida la doble validación, cambio de identidad a partir del resultado y el tratamiento de excepciones del validador: se revisarán en 3.2. En `broadcastAuthenticated()` la comprobación provisional de token no vacío pasa a ser individual por conexión; no equivale aún a revalidación ni protege de una credencial revocada. `sendToUser()` y `broadcast()` mantienen su semántica; no utilizar el conjunto de APIs para entregar datos protegidos hasta completar 3.4. No se introduce polling ni acceso a BD. La revocación por sesión, semántica de autenticación validada, expiración y política de fallos siguen pendientes.

Adelanto de WS-07: `getDebugInfo()` deja de devolver el mapa bruto de usuarios y devuelve únicamente IDs e índices de conexiones (la vista de conexiones ya era sanitizada), sin token ni metadata arbitraria. Se retiran los dos tests legacy de sobreescritura de token y exposición de token, reemplazándolos por expectativas seguras en la suite normal; siguen los tres legacy de doble validación, broadcast sin revalidación y array vacío aceptado. La revisión general de logs, excepciones y diagnóstico continúa prevista para hito 4.

Pruebas: 9 unitarias (tokens independientes, consulta explícita sin clave token, metadata aislada y fusión de la misma sesión, sustitución de credenciales e identidad, desconexión de una sesión, reutilización de ID, acciones protegidas con dos tokens del mismo usuario, elegibilidad individual de broadcast y diagnóstico sin secretos) y 1 integración con dos sockets del mismo usuario y tokens distintos, usando un componente de prueba que solo devuelve un marcador sintético de sesión. Suite esperada: 109 regresiones (99 + 10) y 3 legacy (5 - 2), 112 definidos; en Windows se mantiene el skip de SIGTERM. No se cambia Composer, CI ni versión. Se verifica sintaxis de los 35 PHP disponibles, se ejecutan 72 casos con dobles locales de dependencias/aserciones (9 nuevos y 63 previos), además de dos ciclos simulados de start()/stop(); no equivale a PHPUnit ni al servidor real. Se contrastan los blobs originales de los cinco archivos existentes modificados con el commit 476f7de y se prepara un parche Git. Validación funcional real pendiente del usuario. Siguiente paso tras CI: bloque 3.2, validación de credenciales y acciones protegidas.

### Bloque 3.1 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `f5ccfbf0a6c2ed4481bfcadae392243a01fe8d9f`; CI https://github.com/osumionline/plugin-websocket/actions/runs/48305593460 concluido con éxito. Base: 109 regresiones y 3 legacy, 112 definidos (skip de señales en Windows). Sin salida detallada de composer audit.

### Bloque 3.2 — Validación de credenciales y acciones protegidas (WS-04)

Se elimina la doble validación: el dispatcher de una acción protegida ejecuta una única comprobación del token de su socket, cada vez que llega una acción protegida, sin cache entre acciones ni polling. Una llamada adicional explícita de la aplicación a isAuthenticated() o validateToken() es otra comprobación. hasUserData() conserva el significado de asociación local; isAuthenticated() comprueba la validez actual, no solo la existencia de una asociación. Un resultado negativo no elimina por sí solo la asociación ni cierra el socket; la revocación proactiva se aborda en 3.3. No se entrega contenido protegido tras un fallo de validación. Se conserva unauthorized para fallos, resultados inválidos o identidad discordante, sin revelar la causa al cliente. Si el socket original ya no existe, no se envía el error a su sustituto.

Contrato del validador: callback síncrono `function (string $token): ?array`, recibe el token opaco (sin normalizar su contenido) y retorna un array con `id` entero o string no vacío/no compuesto solo de espacios; se rechazan otros tipos, `null`, IDs booleanos, flotantes, arrays u objetos, tokens vacíos o compuestos solo de whitespace, ausencia de validador y llamadas recursivas al validador. El resultado `token` no es una credencial autorizada y se descarta. El callback corre sin contexto implícito de conexión y se restaura solamente el socket exacto anterior si sigue registrado. Es un cambio documentado: obtener la identidad a partir del token, no de getUserData() dentro del validador. Si lanza Throwable se captura, retorna null y registra un mensaje genérico por error_log independiente de debug, sin incluir tokens, mensajes de excepción ni trazas. No se garantiza recuperación frente a fallos fatales del proceso. Si se sustituye el callback durante la validación se rechaza el resultado anterior.

El resultado debe corresponder al usuario ya asociado durante una acción protegida: se aceptan los aliases canónicos de PHP (7 y '7'), pero no '07' para 7. Nunca se cambia automáticamente de identidad. Se comprueba la identidad del objeto de socket y una revisión local de asociación (incrementada en cada asociación explícita), que permite invalidar cambios reentrantes aunque se vuelva a los valores originales. Después de validar con éxito, isAuthenticated() y el dispatcher sustituyen los datos locales de sesión por la metadata devuelta por el validador, excluyendo claves reservadas; evita que permisos eliminados sobrevivan por fusión. Es un cambio de contrato: el validador debe devolver todos los datos de sesión que necesita una acción protegida; la vista compartida de getUserData($id) conserva la fusión histórica, no se utiliza para autorizar. setUserData() continúa con su semántica de asociación de confianza y fusión para la misma identidad/credencial. La comprobación de identidad y token no sustituye a la autorización de cada operación de negocio.

Se añade `OWebsocket::authenticate(string $token): bool`, vía recomendada de login desde una acción pública: valida una vez, verifica el mismo socket y revisión, asocia la identidad devuelta con metadata autoritativa y comprueba la asociación después de los hooks. Un token rechazado no cambia por sí solo una asociación existente; false no es una orden de logout. Un login explícito exitoso genera un evento `OWebsocketLifecycleEvent::UserAuthenticated` (`user_authenticated`, reason `authentication`), sin credenciales y con contexto null; setUserData() y las comprobaciones periódicas/por acción no generan ese evento. UserAssociated/UserDisassociated mantienen sus significados y orden. El evento es la instantánea de una autenticación confirmada en ese momento; un listener puede revocar o cambiar la asociación y provocar que authenticate() retorne false. Los eventos en callbacks reentrantes conservan la cola del bloque 2.4; no son promesas de validez futura. En el fixture de login se utiliza la API nueva y se adaptan los tests de asociación de 2.4 que antes dependían de que la revalidación cambiara de identidad: ahora comprueban que un login explícito no acepta una asociación modificada por sus hooks.

Pruebas: 13 unitarias nuevas (validación única, entradas inválidas, Throwable y log genérico, identidad discordante, alias de ID, reemplazo de permisos obsoletos, validez no cacheada, contexto del validador, cambios de credenciales ABA, socket sustituido, reentrancia/cambio de validador, login y evento, revocación por listener de autenticación), 1 prueba de red nueva de recuperación después de fallo del validador durante login. Se actualizan las expectativas de hooks de red y reinicio; se retira el test legacy de doble validación, reemplazado por regresión. Suite esperada: 123 regresiones (109 + 14), 2 legacy, 125 definidos. Sin cambio de dependencias, CI ni versión. Se verifica lint de archivos PHP disponibles, se ejecutan 84 casos con dobles locales de dependencias/aserciones y dos ciclos simulados de arranque/parada; no equivale a PHPUnit ni al servidor real. El consumidor ejecutará ambos grupos y CI. Sigue pendiente revocación local individual y por sesión/usuario (3.3), autorización de envíos (3.4), heartbeat (3.5) y revisión general de seguridad (4). No utilizar las APIs actuales de envío para datos protegidos hasta terminar 3.4. No se añade BD ni consultas periódicas. No se publica ninguna versión.

### Bloque 3.2 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `a7ed78c369616999cbefe570053738555d3a0681`, CI https://github.com/osumionline/plugin-websocket/actions/runs/48307497547 concluido con éxito. Base: 123 regresiones y 2 legacy, 125 tests definidos (SIGTERM puede omitirse sin pcntl).

### Bloque 3.3 — Revocación selectiva de conexiones, sesiones y usuarios

WS-04: se añaden `OWebsocket::revokeConnection(int|string $connection_id): bool`, `revokeSession(int|string $id, string $token): int` y `revokeUser(int|string $id): int`. La primera actúa sobre un socket registrado en este proceso, anónimo o asociado; el ID puede reutilizarse y no sirve como identificador durable de sesión. La segunda selecciona todas las conexiones actualmente asociadas al usuario indicado con el mismo token exacto, sin consultar al validador, sin transformar el token y sin afectar a otros usuarios o a tokens distintos del mismo usuario. Un selector vacío o solo espacios no revoca nada; esas asociaciones pueden retirarse por conexión o usuario. La tercera retira todas las conexiones asociadas al usuario. Los IDs conservan las equivalencias del índice PHP anterior. Una selección inexistente devuelve false o 0 y no emite eventos. Los resultados cuentan registros retirados y solicitudes de cierre, no confirmaciones de cierre TCP. No se añade acceso a BD, caché de validación, barrido de sesiones, bloqueo permanente ni blacklist. La invalidación de tokens, expiraciones y sesiones persistentes debe realizarla la aplicación en su almacén autorizado antes de solicitar el cierre local; el validador debe rechazar posteriormente la credencial. En particular una conexión aún anónima en proceso de login no forma parte del conjunto de sockets de una sesión y un token todavía válido puede volver a autenticarse. Para revocación entre procesos, una fuente externa deberá propagar la orden a cada proceso WebSocket; en ApiVoid se podrá usar el worker/outbox previsto en WS-10. No se incluye una acción WebSocket administrativa de producción; el consumidor debe autorizar cualquier llamada de administración.

Se centraliza la selección y retirada en `collectUserConnections`, `revokeUserConnections` y `revokeConnections`. Se retiran todas las conexiones seleccionadas antes de ejecutar hooks o cerrar transportes, manteniendo el índice de usuarios y el contexto de otra conexión. Solo se cierran los objetos exactos retirados; se ignoran callbacks tardíos y repetidos, y se aíslan errores de cierre. Se conservan el orden y snapshots de transición del registro de lifecycle, sin incluir token ni metadata. Por cada socket se emite UserDisassociated si procede y ConnectionClosed, con motivo `connection_revoked`, `session_revoked` o `user_revoked`; una revocación de sesión no vacía añade un evento agregado nuevo `SessionRevoked` con connection_id null, user_id y número de conexiones del usuario restantes. Una revocación de usuario no vacía añade UserRevoked. `clearUserData()` reutiliza la revocación por usuario, conserva firma void, selección implícita de usuario y motivo histórico `user_clear`. No se emiten ConnectionError o UserRevoked para cierres selectivos de una sesión. Los hooks siguen siendo síncronos y sus snapshots no reflejan mutaciones posteriores. Si la revocación ocurre durante la validación, la comprobación de objeto y revisión del bloque 3.2 impide autorizar el socket retirado.

Se mantiene la política de 3.2 ante fallo del validador: denegación de acción sin cierre automático, porque el resultado null puede representar una credencial inválida o un fallo temporal. Los envíos protegidos aún no revalidan credenciales; se resolverá en 3.4. Las revocaciones explícitas sí impiden inmediatamente la entrega a sockets retirados, ya que ya no están en los índices. Los mensajes previamente encolados en el transporte no se pueden retirar de forma retroactiva. No se altera el heartbeat ni la infraestructura de parada.

Pruebas: diez regresiones unitarias nuevas para revocación individual y anónima, selección de sesión exacta y acotada al usuario, selectores inexistentes, commit completo antes de hooks y cierres reentrantes con excepciones, revocación de usuario, callback tardío frente a reemplazo, revocación durante validación, ausencia de blacklist implícita y compatibilidad clearUserData. Una integración de red usa cuatro sockets (dos con el mismo token, otro del mismo usuario con token distinto y un administrador sintético) para comprobar cierres 1000, preservación de la sesión no afectada y eventos agregados. El probe está únicamente en tests, con destinos fijos y comprobación de identidad administrativa. Suite esperada: 134 regresiones (123 + 11), 2 legacy, 136 definidos; se mantiene el skip de SIGTERM en Windows/sin pcntl. No se modifican Composer, CI ni versión. Se verifica sintaxis de los 38 archivos PHP disponibles y se ejecutan 94 casos aislados con dobles locales (10 nuevos y 84 anteriores), más dos ciclos simulados de start/stop; la ejecución completa de PHPUnit, Ratchet y PHP 8.5/8.6 queda pendiente del usuario. Siguiente paso: 3.4, autorización de mensajes salientes y eliminación del legacy de broadcast sin revalidación.

### Bloque 3.3 — Cierre

El usuario confirma que todos los tests han pasado y ha subido los cambios. Commit `8f9b5d84b1c4d9713ced093f2aeb76dc7dde417c`, CI https://github.com/osumionline/plugin-websocket/actions/runs/48309502641 concluido con éxito. Base: 134 regresiones y 2 legacy, 136 tests definidos (SIGTERM puede omitirse sin pcntl).

### Bloque 3.4 — Autorización de mensajes salientes

WS-04: `sendToUser(int|string $id, string $json): void` y `broadcastAuthenticated(string $json): void` pasan a ser envíos protegidos, con validación fresca por conexión receptora, identidad coincidente y rechazo por defecto ante ausencia/fallo del validador. Esto cambia deliberadamente la elegibilidad anterior: una asociación hecha con `setUserData()` no basta. Se añade `sendAuthenticated(string $json): bool` para un envío protegido al socket actual, con idéntica validación y resultado true si se autorizó y la llamada de transporte terminó sin lanzar; no es confirmación de recepción ni garantía de entrega. `send()` y `broadcast()` mantienen su naturaleza no autenticada para respuestas públicas, login, errores y anuncios públicos: el consumidor no debe usarlos para información privada. No se añade autorización de negocio, permisos por evento ni aislamiento entre canales todavía; corresponden a la aplicación y al futuro hito 5. No se modifica la firma de los cuatro métodos existentes ni se añade ninguna acción pública para controlar estos envíos.

Se extrae `validateConnection()` para compartir la misma política de validación entre acciones y envíos sin seleccionar implícitamente al destinatario. Antes de validar se comprueba identidad del objeto de socket y revisión de asociación; después se vuelven a comprobar, además de la identidad devuelta por el validador. El resultado actualiza los datos locales de sesión (reemplazo autoritativo) y la vista compartida histórica como en 3.2, sin emitir hooks de login. Los callbacks del validador y del transporte se ejecutan sin contexto implícito; se restaura exclusivamente el objeto anterior si continúa registrado. En una operación múltiple se captura el conjunto de sockets exactos y sus revisiones antes de invocar código de aplicación, y se valida cada candidato justo antes de su envío. Los sockets nuevos, retirados, reemplazados o reasociados durante la operación no heredan la autorización del conjunto original. No se valida un JSON incorrecto, un destinatario ausente, una asociación sin credencial o un token vacío/solo whitespace. Un fallo de validador, resultado inválido o identidad diferente impide ese envío pero no cierra automáticamente la conexión; se sigue con los demás candidatos. No hay caché por usuario, sesión, lote o tiempo; una llamada a un envío protegido puede efectuar tantas validaciones como conexiones elegibles. Evitar broadcasts privados indiscriminados; el futuro diseño de canales y destinatarios acotará el trabajo. No se añade acceso a BD, polling ni configuración de intervalos.

Se centraliza la entrega de JSON ya comprobado en `deliver()`: no se envía en fase de parada ni a un objeto que ya no esté registrado. Un Throwable durante el envío se registra genéricamente mediante error_log sin payload ni mensaje de excepción, y el socket exacto se retira con el motivo transport_error y se solicita su cierre; los demás destinatarios continúan. El broadcast público también usa snapshot de objetos exactos para evitar enviar a reemplazos durante una entrega reentrante. No se garantiza entrega remota, no hay reintentos, ni se pueden retirar bytes previamente encolados. La revisión general de logs, límites de buffers y backpressure sigue pendiente en hito 4/6 según corresponda.

El dispatcher conserva la validación única del bloque 3.2 en una acción protegida síncrona normal: la respuesta se entrega al objeto original solo si conserva el contexto, su revisión de asociación y el callback validador original. Si un componente cierra, reemplaza o reasocia el socket, o cambia el validador, se descarta la respuesta protegida en lugar de reutilizar la autorización anterior. La respuesta pública también queda limitada al objeto y contexto originales, pero permite que un login público establezca la identidad. Los mensajes de error de validación siguen siendo genéricos; las excepciones de componentes dejan de incluir el mensaje de excepción en el log de ese punto. No se realiza una segunda consulta al validador al finalizar el componente; no se garantiza detectar en ese instante una invalidación externa que no haya cambiado la asociación local durante la acción. Para un envío adicional protegido explícito se usa sendAuthenticated/sendToUser/broadcastAuthenticated, que sí revalidan. No se autoriza automáticamente una acción pública por el hecho de que su respuesta esté destinada a un usuario asociado.

Pruebas: 13 regresiones unitarias nuevas para destinatarios individuales, validez fresca y ausencia de caché, ausencia de validador, rechazo de JSON y credenciales vacías, fallos y discrepancias de identidad, API sendAuthenticated, revocación y sustitución de sockets durante la validación, revisiones modificadas en el lote, aislamiento de errores del transporte y logs, broadcast público frente a sockets obsoletos y protección de respuestas tras mutaciones. Se añade un caso de integración con cuatro clientes: dos sesiones del mismo usuario, administrador y anónimo; un probe exclusivo de tests invalida una credencial sintética y programa un envío dirigido, un broadcast protegido y un marcador público ordenado. Los clientes denegados solo deben recibir el marcador público, sin ser cerrados por el fallo de autenticación. Se adaptan las pruebas existentes de envío positivo para configurar validadores explícitos, sin relajar las aserciones; se amplía MemoryConnection con un callback de envío. Se retira el legacy de broadcast sin comprobar revocación, sustituido por expectativas seguras. Suite esperada: 148 regresiones (134 + 14) y 1 legacy (2 - 1), total 149 definidos; se mantiene el skip de SIGTERM sin pcntl. Sin cambios en dependencias, CI ni versión. Se comprueba el lint de los 41 PHP disponibles y se ejecutan 117 casos unitarios con dobles locales de dependencias, event loop y aserciones, más dos ciclos simulados de start/stop. La validación completa con PHP 8.5/8.6, PHPUnit y Ratchet/ReactPHP reales corresponde al usuario. Siguiente paso: 3.5, heartbeat configurable y detección de conexiones perdidas.
