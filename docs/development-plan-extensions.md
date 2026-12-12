# Plugin WebSocket — Evolución de contratos y distribución

**Inicio:** 12/12/2026. **Base:** v2.0.0, `main` en `da4ee6375197f8a3a8f92ca45707166d6f826017`. Versión candidata orientativa 2.1.0, no comprometida; decidir en S08. El campo `version` permanece en 2.0.0 durante el desarrollo. El historial de la versión anterior permanece cerrado en [development-plan.md](development-plan.md).

## S00 — Auditoría y plan aprobado

Origen: [TDD v0.30.0 de Void Universe](https://github.com/igorosabel/Void/tree/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical), commit `b8c422b3de484c14924cfc016424203cc8918bb5`, bloque T10 cerrado. Referencias de requisitos (revisadas íntegramente en S00): [sugerencias WS](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/plugin-websocket-suggestions.md), [tiempo real](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/realtime.md), [distribución](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/realtime/07-outbox-distribution.md), [plan de librerías cliente](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/asyncapi-to-angular-development-plan.md). Complementos: [protocolo](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/realtime/02-message-protocol.md), [canales](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/realtime/05-channels.md) y [OFW-S13](https://github.com/igorosabel/Void/blob/b8c422b3de484c14924cfc016424203cc8918bb5/docs/technical/ofw-suggestions.md).

El mantenedor aprueba el plan S00–S08. Se abordan WS-S01–04; WS-S05 (generación AsyncAPI) queda aplazada, no bloquea la elaboración manual de contratos. No introducir modelos, reglas de juego, Outbox, SQL, dependencias cliente ni semántica de negocio. No modificar OFW, Void, ApiVoid ni otros repositorios durante esta fase. Mantener las firmas públicas existentes, incluidos nombres de parámetros y retornos, configuración y formato de errores predeterminados, callbacks de tres argumentos y comportamiento de seguridad. Preferir capacidades opt-in; no imponer un envelope de éxito. Si una incompatibilidad resulta necesaria, acordarla y evaluar versión mayor antes de publicar.

### Base verificada

- Tag [v2.0.0](https://github.com/osumionline/plugin-websocket/releases/tag/v2.0.0) publicado 09/12/2026, SHA `89116250ed56def1b28b20a6ae66f0a523865573`; `main` difiere solo en seis líneas documentales de cierre. Última CI [48394087318](https://github.com/osumionline/plugin-websocket/actions/runs/48394087318) correcta: 240 tests (186 unitarios, 54 integración), 1329 aserciones, PHPUnit 13.5.2 en PHP 8.5.13 y 8.6.0 con OFW 9.12.1. OFW 10.x-dev sigue en `f29369d1ab2c3032c2801755b9d95e1bf92ab67a`, validado previamente con la misma suite en PHP 8.6. No ampliar Composer hasta probar tag estable.
- PHP >=8.5, OFW ^9.12.1, Ratchet ^0.4.4, RFC6455 ^0.3.1, React Event Loop ^1.2, React Socket ^1.9, Symfony Routing ^6.4, PHPUnit ^13.4. Baseline estrecho de la obsolescencia conocida de RFC6455; no ampliar para ocultar regresiones. No nuevas dependencias por defecto.
- [Benchmarks históricos](benchmarks.md) y resultados 6.2–6.4: CPU vacío sin sonda 0% observado, RSS vacío 32.50 MiB, 500 conexiones 48.27 MiB, 10481 acciones protegidas/s, p99 91.994 ms, fanout p50 16.030 ms, actividad moderada 1.474% de un núcleo. Medición sintética local, no capacidad real ni SLA; recuperación de referencias cíclicas demostrada en 6.4, sin timer de GC. No reinterpretar como medición de esta fase.

### Estado de requisitos

| ID | Base 2.0.0 | Pendiente |
|---|---|---|
| WS-S01 | Seis errores nativos, dispatcher centralizado | Correlación opcional inequívoca; `data.requestId` debe poder configurarse, no solo raíz; no reflejar valores arbitrarios |
| WS-S02 | Límites de transporte, sintaxis/profundidad, raíz y data objeto, ORequest asociativo | Duplicados y estructura original tipada, validación opt-in antes de coerción, coordinación OFW-S13 |
| WS-S03 | Envío protegido, snapshot, deduplicación, retorno int | Distinguir vacío/denegación/fallo técnico/cambio de estado/aborto mediante resultado agregado |
| WS-S04 | Autorizador `(channel, userId, claims)` | Contexto explícito efímero por envío, distinguir alta/envío, no fallback inseguro |
| WS-S05 | Registro de acciones | Automatización AsyncAPI posterior, sin implementación ahora |

### Bloques aprobados

| Bloque | Dependencias | Entrega y aceptación |
|---|---|---|
| S00 | — | Auditoría, plan, baseline histórico y protocolo de comparación |
| S01 | S00 | Analizador interno común, pruebas de tipos/duplicados/límites y microbenchmark; dispatcher intacto |
| S02 | S01 | Correlación opt-in de seis errores, IDs ausentes/inválidos/ambiguos, exactitud de socket, pruebas unitarias y de red; definir contrato/configuración |
| S03 | S01, S02 por secuencia | Validación estricta opt-in y acceso tipado acotado, campos desconocidos según política de aplicación, no cambiar ORequest, regresiones/adversarial y documentación |
| S04.1 | S00 | Resultados internos tipados de validación, autorización y transporte sin alterar los retornos anteriores; comprobar callbacks y cambios de estado |
| S04.2 | S04.1 | Operaciones detalladas y agregados inmutables, invariantes de contadores, motor único, pruebas de unión/snapshot/fallos parciales |
| S05 | S04.2 | Política contextual explícita, alta vs entrega, aislamiento, ausencia de contexto y no reentrada; pruebas junto a S04 |
| S06 | S02–S05 | Integración real combinada, compatibilidad PHP 8.5/8.6, OFW 9.12.1/última 9 compatible y 10-dev fijada; benchmarks comparativos y soak |
| S07 | S06 | README y docs API/configuración/mensajes/canales/benchmarks, ejemplo genérico reproducible y migración desde 2.0.0 |
| S08 | S07 | Decisión versión (2.1.0 si compatible, mayor si no), changelog, audit, candidato, CI, GitHub y Packagist, verificación posterior y cierre |

Los nombres y firmas nuevas son candidatos hasta concretar cada bloque. En S02 no se modifica automáticamente el JSON satisfactorio del componente. JSON ilegible o identificador ambiguo: no inventar correlación. Los IDs no son credenciales ni claves de idempotencia; el consumidor controla unicidad entre pendientes. En S03 no imponer esquemas de negocio ni DTO nuevos. En S04 distinguir excepciones de denegación, ausencia de política/validador, mutaciones del lote y errores técnicos; no incluir identidades, secretos, payload ni trazas en resultados ordinarios; retorno no prueba recepción. En canales solapados distinguir resultado final por socket de fallos por evaluación. En S05 evitar estado global de contexto, introspección de aridad o fallback a política menos restrictiva; conservar firma del autorizador actual. No prometer atomicidad BD/red ni reintentos, ACK o persistencia del plugin.

### Metodología y mediciones

Cada bloque: patch incremental contra HEAD confirmado por el mantenedor, código PHP explícitamente tipado y PHPDoc en inglés, tests unitarios/integración cuando se afecte transporte, documentación y revisión de commits/CI. No publicar ni modificar el repositorio remoto desde el asistente. Para rendimiento, comparar revisiones exactas en el mismo Debian, mismo PHP, dependencias, configuración y recursos; guardar SHA y versiones. Repetir al menos tres veces perfiles relevantes y comparar medianas/dispersión; no interpretar diferencias de ruido como regresión. Perfiles 0,1,10,100,500 (solo si recursos suficientes), modo legacy, correlación, estricto, adversarial acotado, distribución detallada/contextual, combinado y soak. Objetivos orientativos: <5% regresión throughput y latencia habitual en legacy; sin regresión relevante fanout tradicional; sin actividad periódica nueva en reposo, sin crecimiento sostenido de memoria ni FD. No son un SLA ni umbral estadístico absoluto. Medir overhead opt-in antes de acordar presupuestos; mantener protección de transporte y no desactivar globalmente límites. La base histórica de 2.0.0 es suficiente para arrancar S01 porque no se conecta al dispatcher; repetir comparaciones A/B desde tag/base y candidato con el mismo runner y dependencias en S06, antes de concluir ausencia de regresiones. No cambiar el runner antiguo aquí.

## S01 — Infraestructura común de análisis JSON

**Estado:** implementación interna preparada, pendiente de aplicación, PHPUnit/CI y mediciones en Debian. No cambia `OWebsocketMessageEnvelope::parse()`, `OWebsocket::handleMessage()`, ORequest, configuración, errores de red ni Composer. Los nuevos tipos están marcados `@internal`; no constituyen API estable. No se conectan al servidor todavía, por lo que la ruta de producción existente no los ejecuta. Pruebas de red de las nuevas capacidades a partir de S02/S03.

### Decisiones de diseño

- `OWebsocketJsonAnalyzer::analyze(string $message, int $depth = 64, int $max_bytes = 65536, int $max_nodes = 32768): OWebsocketJsonValue|OWebsocketJsonAnalysisError`: comprobar bytes primero, `json_validate()` nativo (PHP >=8.3) con profundidad 3..512, después recorrido de tokens ya validados. No reimplementar la gramática completa, no regex para analizar JSON. Decodificar cadenas/nombres individualmente con `json_decode()` para mantener reglas nativas de escapes, Unicode y UTF-8. Recorrido lineal acotado por longitud/nodos/profundidad, no un límite absoluto de RSS ni tiempo; valores de configuración positivos, proporcionados por código de confianza. Los presupuestos son internos del analizador, no nuevas opciones de producción ni cambios de los límites existentes. En S02/S03 decidir su coordinación cuando `max_message_bytes` se aumente o desactive. No realizar análisis adicional antes de las protecciones de transporte.
- `OWebsocketJsonType`: Object, Array, String, Number, Boolean, Null. `OWebsocketJsonValue` final readonly, hijos inmutables y listas copy-on-write. `getProperty()`, `getPropertyNames()`, `getItems()`, `getString()`, `getNumber()`, `getBoolean()`. Distinguir ausencia (`null` PHP) de nodo JSON Null y objetos/listas vacíos; nombres de propiedades numéricas, vacías y con escapes se mantienen como strings, usando prefijo interno inyectivo para evitar coerción de claves. Comparar nombres decodificados exactamente, sin normalización Unicode ni case folding. No exponer mapas internos al consumidor. Las cadenas se decodifican; no preservar su spelling de escapes. Los números mantienen lexema exacto (incluye -0, exponentes, decimales y valores no representables como int/float o seguros en JS); no convertirlos ni afirmar que son seguros para ORequest o para el dominio. La capa de negocio debe decidir rangos/precisión. El envelope histórico sigue rechazando parámetros directos incompatibles con ORequest y puede rechazar nombres que el parser sintáctico acepta (p.ej. propiedad que empieza por NUL al decodificar objetos PHP).
- `OWebsocketJsonAnalysisError`: InvalidJson, DuplicateProperty, LimitExceeded, internos y sin datos privados. No se añaden códigos de dispatcher todavía. Si hay duplicado en cualquier objeto, aunque los valores sean iguales, se rechaza la representación completa; no se devuelve un árbol parcial. Prioridad: presupuesto bytes, sintaxis/profundidad nativa, después primer fallo de duplicado o nodos durante recorrido. No hay normalización de nombres escapados más allá de la decodificación JSON. Para S02 se propone omitir correlación si no puede verificarse inequívocamente (conservador ante duplicados en cualquier parte); concretar reglas de errores/mode legacy antes de integrar. Valorar un modo de extracción más ligero usando el mismo recorrido si el árbol completo es innecesario para correlación. No usar `JSON_BIGINT_AS_STRING` como sustituto de preservar tipo Number.
- Estado de recorrido por llamada, sin caches, timers, callbacks, dependencia externa, registros estáticos o persistencia. El resultado contiene datos de la petición: no imprimir, serializar como diagnóstico ni conservar tras despacho. Readonly no es un sandbox contra código de aplicación que decida retener la referencia. El constructor del nodo es para el analizador; no es fábrica pública de árboles arbitrarios.

### Pruebas y benchmark

`tests/Unit/OWebsocketJsonAnalyzerTest.php`: 14 tests nuevos, casos de tipos y estructuras, números exactos, claves numéricas y NUL, duplicados anidados/escapados/surrogates, nombres distintos, UTF-8/escapes/sintaxis, profundidad hasta 512, límites bytes/nodos e independencia de resultados. Suite esperada: 254 tests (200 unitarios, 54 integración). Ejecutar `composer test`, opcional `vendor/bin/phpunit --filter OWebsocketJsonAnalyzerTest`. Los tests anteriores quedan intactos.

`benchmarks/json-analysis.php` es un microbenchmark independiente, CLI PHP, sin Composer ni conexiones, sin datos reales. Compara coste de `json_validate` nativo frente al análisis tipado completo; **no son operaciones equivalentes**, no medir así regresión del dispatcher 2.0.0. Ocho casos: petición pequeña, estructuras/números, profundidad, array ancho cercano a 64 KiB, escapes densos, duplicado tardío, sintaxis inválida tardía y exceso de presupuesto. Cinco muestras por caso, número de operaciones fijo y chequeo del resultado por llamada. Reporta mediana de microsegundos por llamada, muestras individuales y pico incremental de memoria PHP usada (no RSS, no p95/p99 de red). GC explícito fuera de cada muestra solo como parte del método experimental, no del plugin. No exponer el benchmark mediante una ruta web.

Desde raíz del repositorio y con PHP CLI compatible, tras confirmar los cambios en Git:

```bash
mkdir -p benchmarks/results/extensions/S01
php benchmarks/json-analysis.php > benchmarks/results/extensions/S01/json-analysis.json
```

En Plesk usar el binario `/opt/plesk/php/8.6/bin/php` si corresponde. Comprobar código de salida y JSON antes de subir. No son necesarias pruebas de 500 sockets para este bloque aislado; guardar resultados históricos. La comparación integral y de modos opt-in corresponde a S06, aunque podemos medir cambios de coste en cada bloque. El análisis de arrays grandes tiene mayor coste que las peticiones pequeñas: no habilitarlo por defecto, medir antes de fijar estrategia de correlación/strict y límites de producción.

### Validación local de S01

Sintaxis de los seis PHP nuevos comprobada con PHP 8.4.24; ejecución directa de los 14 métodos de prueba mediante un harness local mínimo de aserciones compatible con sus llamadas (177 aserciones), no equivale a PHPUnit ni a la suite completa. Contraste adicional local de 2000 documentos generados de forma determinista (1500 árboles tipados, 250 duplicados, 250 sintaxis inválida). Microbenchmark completo ejecutado localmente, sin adoptar sus tiempos como baseline de Debian. No hay Composer ni PHP 8.5/8.6 en este entorno; pendiente validación real por el mantenedor y CI. Todos los archivos del patch son nuevos, sin colisión con los paths de la revisión base. No se toca producción existente ni se escribe en remoto.
