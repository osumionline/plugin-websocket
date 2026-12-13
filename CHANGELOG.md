# Changelog

Cambios del paquete `osumionline/plugin-websocket`. Las versiones publicadas se identifican mediante tags de Git. La disponibilidad de cada versión estable se verifica mediante su tag y Packagist.

## [2.1.0]

### Added

- Correlación opcional de errores nativos con `meta.requestId`, ruta y longitud acotadas; sin cambio del envelope de éxito.
- Validación estricta opcional del JSON original, rechazo de duplicados y acceso tipado por `ORequest`; callback opcional para contratos de aplicación.
- `sendToChannelDetailed()` y `sendToChannelsDetailed()` con agregados inmutables de entrega, denegación, fallos y aborto.
- Autorización contextual opcional de alta y envío mediante `OWebsocketChannelContext` y `OWebsocketChannelOperation`; contexto acotado y efímero.
- Pruebas y benchmarks comparativos contra 2.0.0, pruebas prolongadas y comprobación experimental de OFW 10.

### Changed

- Reinstalar un validador invalida deliberadamente los snapshots en curso, incluso cuando se reutiliza el mismo callable.
- El camino estricto reutiliza el árbol original para validar el envelope sin una decodificación redundante, salvo el recorrido conservador para escapes NUL.
- Las APIs históricas conservan sus firmas y retornos; las funcionalidades nuevas requieren activación explícita. Con política contextual, el envío histórico sin contexto se deniega.

### Validation and limitations

- 322 tests / 2015 aserciones en PHP 8.5/8.6 con OFW 9.12.1; también contra la revisión de desarrollo de OFW 10 fijada en la [guía de compatibilidad](docs/compatibility.md). No se amplían los requisitos Composer.
- La [comparación de rendimiento](docs/extension-benchmarks.md) no acredita el objetivo orientativo del 5 % en todas las métricas. Se acepta esta limitación para 2.1.0 sin retirar comprobaciones ni introducir optimizaciones especulativas; las cifras de carga sintética no son una SLA.
- Sin persistencia, ACK de cliente, reintentos, generador AsyncAPI ni validación automática de DTO. Consultar [migración](docs/migration-from-2.0.0.md).

## [2.0.0]

Versión mayor aprobada por el mantenedor. La versión prevista originalmente era 1.1.0; los cambios incompatibles deliberados justifican una versión mayor. Consultar la [guía de migración desde 1.0.1](docs/migration.md) antes de actualizar.

### Breaking changes

- PHP mínimo 8.5 (antes 8.2) y Osumi Framework `^9.12.1` (antes `^9.0`). Se declaran explícitamente las dependencias de transporte y routing que utiliza el plugin.
- El servidor escucha en loopback por defecto; `host` identifica el host de routing, `bind_address` la dirección de escucha. `allowed_origins: []` deniega todos los orígenes y `allow_missing_origin: false` deniega la ausencia de Origin. Configurar los orígenes de la aplicación antes de arrancar.
- Nuevas cuotas y plazos predeterminados de admisión, incluido el plazo de primera validación de 30 segundos. Una aplicación con clientes anónimos de larga duración debe elegir su política explícitamente.
- Credenciales y claims independientes por conexión. La revalidación requiere la misma identidad asociada. `setUserData()` asocia, pero no equivale a autenticación efectiva; `getUserData($id)` devuelve una vista agregada histórica sin token, mientras que la vista de sesión actual conserva el suyo para uso interno.
- Las acciones protegidas validan una vez al inicio, en vez de dos. `sendToUser()` y `broadcastAuthenticated()` revalidan cada destinatario; un token presente no basta para recibir información protegida.
- El contexto implícito de conexión se restaura al finalizar el dispatcher y no se hereda en callbacks externos. No depender del último socket procesado.
- El envelope JSON exige una raíz y `data` de tipo objeto, incluso si está vacío. Se rechazan `data: []`, claves directas convertibles en enteros PHP y mensajes que exceden los límites configurados.
- `getDebugInfo()` ya no incluye tokens ni metadata de usuarios. Los mensajes de logging dejan de mostrar payloads y detalles de excepciones; adaptar herramientas que consumieran la salida antigua.

### Added

- Composición explícita de Ratchet/ReactPHP con un único event loop, temporizadores de una ejecución y periódicos (`addTimer`, `addPeriodicTimer`, `cancelTimer`, `hasTimer`).
- Parada ordenada (`stop`, `isRunning`), gestión SIGTERM/SIGINT en CLI compatible con pcntl y arranques sucesivos sin conservar conexiones ni timers antiguos.
- Ocho hooks de ciclo de vida mediante `on`/`off` y notificaciones inmutables sin credenciales.
- Autenticación explícita `authenticate`, revocación local por conexión, sesión o usuario (`revokeConnection`, `revokeSession`, `revokeUser`) y `sendAuthenticated`.
- Heartbeat ping/pong de protocolo con intervalo y timeout independientes; retirada de conexiones no responsivas.
- Política de Origin explícita, cuotas TCP/WebSocket/primera validación y plazos de handshake y autenticación.
- Límites de tamaño durante el ensamblado, frecuencia de mensajes y tramas, número de fragmentos y profundidad JSON. Se mantiene la implementación de protocolo de Ratchet/RFC6455.
- Logger configurable (`setLogger`) y diagnóstico agregado (`getDiagnostics`), incluidos contadores de admisión y canales.
- Registro bidireccional de canales por conexión, altas/bajas explícitas, limpieza automática y envíos protegidos con deduplicación a la unión de canales. Autorizador de aplicación mediante `setChannelAuthorizer` y alta comprobada mediante `joinAuthorizedChannel`.
- Fuentes de eventos opcionales (`addEventSource`) sobre los timers del servidor: lectura y procesamiento acotado por número de eventos, aislamiento de errores y cancelación. Sin broker, base de datos ni consumidor obligatorio.
- Suite PHPUnit de 240 tests (186 unitarios y 54 integraciones), con CI PHP 8.5/8.6 y OFW 9.12.1; fixtures locales de red y de productor externo.
- Benchmarks reproducibles en Linux: reposo, carga de acciones, fanout, latencia, memoria, CPU, descriptores, ciclos de reconexión y GC. Comprobación aislada de la rama de desarrollo de OFW 10.
- README revisado, referencia API, configuración, inicio rápido, migración, despliegue, canales, eventos externos, logging, formato de mensajes, compatibilidad y resultados.

### Fixed

- Credenciales de un segundo dispositivo ya no sustituyen las de las demás conexiones del mismo usuario.
- Limpieza idempotente por identidad del socket, también ante revocación, cierre reentrante, errores y reutilización de IDs de transporte.
- Aislamiento de contexto y validación de credenciales/identidad en acciones y envíos protegidos; se impide entregar respuestas a una conexión sustituida.
- Fallos de validadores, componentes, listeners, timers y transportes aislados y registrados sin revelar el contenido de excepciones. Un fallo de envío no aborta todos los demás destinatarios.
- La autorización de canal no sobrevive a una baja y nueva alta durante un lote pendiente; los cambios de usuario/token eliminan las suscripciones previas.
- Corrección de imports y bloques Markdown incorrectos de la documentación de 1.0.1 (los namespaces reales no han cambiado).

### Compatibility and known limitations

- Ratchet 0.4.4 y RFC6455 0.3.1 son la combinación validada. Existe una obsolescencia conocida de `Frame::__construct()` cubierta por un baseline de PHPUnit estrecho; no es una corrección de la dependencia. Revisar cuando exista una combinación estable compatible.
- OFW 10 no está admitido por la restricción Composer actual. La rama de desarrollo en `f29369d1ab2c3032c2801755b9d95e1bf92ab67a` supera 240 tests/1329 aserciones en PHP 8.6.0; repetir con el tag estable antes de ampliar el rango. Véase [compatibilidad](docs/compatibility.md).
- Los límites son locales al proceso o por conexión, no por usuario/IP. No hay cuota de suscripciones, límite propio de cola saliente/consumidor lento, timeout independiente de fragmentos ni rate limiting específico de errores de logging. Las cuotas globales, el sink y la política de aplicación deben configurarse según el despliegue; no se garantiza un máximo estricto de RSS.
- Los callbacks son síncronos. La aplicación conserva la autenticación persistente, permisos de negocio, outbox, reintentos, deduplicación entre lotes y recuperación de estado. Sin entrega garantizada, replay ni distribución entre procesos incorporada.
- Los benchmarks sintéticos hasta 500 conexiones no incluyen TLS, proxy, SQL ni lógica de negocio; no son una garantía de capacidad ni un SLA. Se observa memoria recuperable por GC y liberación de descriptores en las pruebas; no se incorpora un timer de GC ni se garantiza ausencia de fugas durante días. Véanse [benchmarks](docs/benchmarks.md) y [despliegue](docs/deployment.md).

## [1.0.1]

Versión estable anterior, base de la evolución aquí descrita. La referencia exacta es el [tag v1.0.1](https://github.com/osumionline/plugin-websocket/tree/v1.0.1) (`48864613c0f3cd12f7a1da45e50f75825b199b1a`). Servidor Ratchet, registro de acciones, validación de tokens, asociación de conexiones y envío directo/broadcast. Esta entrada resume la base, no reconstruye un historial detallado de versiones anteriores.

[2.1.0]: https://github.com/osumionline/plugin-websocket/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/osumionline/plugin-websocket/compare/v1.0.1...v2.0.0
[1.0.1]: https://github.com/osumionline/plugin-websocket/releases/tag/v1.0.1
