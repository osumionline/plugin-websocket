# Comparación de rendimiento de las extensiones (S06)

## Condiciones

No ejecutar en paralelo con otros benchmarks ni en periodos de carga real importante. Usar Linux y el mismo PHP CLI de 64 bits (8.5/8.6), los mismos ajustes de PHP y dependencias. Registrar las condiciones de carga y hardware si cambian. Ejecutar desde la raíz después de confirmar el código candidato en Git. Los informes anteriores permanecen intactos. No aumentar límites del sistema automáticamente, cambiar GC de producción ni desactivar protecciones para aplicaciones reales. Los resultados son sintéticos, no capacidad garantizada de un juego o aplicación.

## S06.1: entrada estricta

```bash
mkdir -p benchmarks/results/extensions/S06.1
/opt/plesk/php/8.6/bin/php benchmarks/strict-json.php > benchmarks/results/extensions/S06.1/strict-json.json
```

Elegir otro nombre si ya existe un informe. Cinco muestras por modalidad, orden rotado. `legacy` mide el envelope habitual en la revisión actual; `strict_previous` mide el algoritmo de S03 (análisis + doble decodificación) en la misma revisión; `strict` mide análisis + reutilización del árbol + decodificación asociativa. `strict_previous_with_correlation` y `strict_with_correlation` añaden la recuperación de ID en errores de envelope. No son dos versiones completas del dispatcher: no incluyen autenticación, componentes, red ni callbacks. Los perfiles de NUL prueban el caso de compatibilidad del decoder nativo; los presupuestos y garantías permanecen iguales. Revisar resultados y memoria incremental junto a las muestras, no atribuir toda diferencia pequeña al código.

## S06.1: comparación del motor de canales

Requisitos adicionales: Git con tag local `v2.0.0`, Composer 2 como fichero PHP o PHAR legible, Python 3, Bash, tar y acceso a repositorios de dependencias. El script usa explícitamente el mismo binario PHP para Composer y benchmark. Si `composer` es un wrapper de shell, indicar en el tercer argumento la ruta de su PHAR/ejecutable PHP real. No pasar un wrapper de shell. Consultar `command -v composer` y la instalación de Plesk; no sustituir el PHP de sistema.

```bash
git fetch --tags
bash scripts/compare-channel-delivery.sh \
  benchmarks/results/extensions/S06.1/delivery \
  /opt/plesk/php/8.6/bin/php
```

El tercer argumento opcional es `/ruta/a/composer.phar` (adaptarlo a la instalación). Si falta el ejecutable `composer` en PATH, indicarlo expresamente. Trabajar como usuario normal, sin ignorar requisitos de plataforma o alertas de dependencias. La salida debe ser un directorio nuevo. No se modifican los archivos de trabajo ni vendor/lock locales: se archivan el tag exacto `89116250ed56def1b28b20a6ae66f0a523865573` y HEAD; se requiere metadata Composer idéntica y cambios tracked confirmados, los archivos no versionados se excluyen. Se resuelve una vez con OFW 9.12.1, y las dos instalaciones temporales usan el mismo lock. Las cachés de Composer pueden cambiar; no se ejecutan scripts ni plugins de Composer. La comparación falla si no puede resolver/instalar o verificar requisitos. No es una auditoría de seguridad de release.

Tres rondas de dos procesos separados (baseline/candidato, candidato/baseline, baseline/candidato). Ambos ejecutan el mismo `channel-delivery.php` del candidato contra su propio autoload. Se conservan 10/100/500 sockets, canales únicos y solapados, cinco muestras por modalidad, control de envíos exactos y limpieza; baseline solo legacy, candidato legacy/detailed/contextual. El contexto se construye antes de medir. El marcador `CHANNEL DELIVERY COMPARISON COMPLETED` solo aparece si seis informes y `summary.json` se validan. Si falla, conservar evidencia para diagnóstico y usar otro directorio al repetir; no publicar `.tmp` incompletos. No se guardan secretos ni los locks completos: summary contiene sus hashes, versiones/referencias de dependencias, SHA de revisiones, datos de entorno y mediana de las tres medianas por proceso. `legacy_time_delta_percent` positivo = más tiempo por lote (peor); no es un delta de throughput. Revisar dispersión y todos los informes originales. Objetivo de revisión de 5% no es una prueba estadística; repetir bajo carga comparable si se supera. No concluir mejora por medianas inferiores aisladas.

## S06.2: comparación del servidor por red

`benchmarks/run.py` y `benchmarks/server.php` mantienen el perfil histórico `legacy` por defecto. Sin `--comparison-input` se conserva el contenido de las peticiones y las fases históricas; el runner ha cambiado, por lo que la comparación de esta fase utiliza ambos archivos idénticos en ambas revisiones, no compara directamente los tiempos con los JSON históricos. Nuevas opciones:

| `--extension-profile` | Configuración del hijo sintético |
|---|---|
| `legacy` | Correlación y modo estricto desactivados, autorización y envío int tradicionales. |
| `correlation` | Correlación de errores en `data.requestId`, distribución tradicional. |
| `strict` | Análisis estricto, sin validador de contrato de aplicación, distribución tradicional. |
| `detailed` | Distribución detallada, autorizador tradicional. |
| `combined` | Correlación + JSON estricto + distribución detallada y política contextual. |

Los perfiles distintos de legacy activan automáticamente `--comparison-input`. Con esta opción todos los mensajes del cliente incluyen un ID sintético monotónico por conexión; las peticiones de éxito esperan la misma respuesta sin modificaciones, los errores de acción desconocida se comprueban exactamente (con `meta.requestId` solo si corresponde). Antes de medir, comprobar un documento con propiedad duplicada (rechazo estricto, sin correlación) y JSON ilegible. La fase adicional `dispatcher-error` mide peticiones de acción desconocida con identificador válido, no excepciones ni carga adversarial de documentos grandes. Mismo tráfico en las tres variantes de comparación; el contexto de la modalidad combinada se construye dentro del envío medido, con dos escalares, y se verifica el resultado agregado completo antes del acuse de fanout. Los clientes comprueban todas las notificaciones y el acuse; el plugin no garantiza recepción por devolver accepted. Sin BD, TLS, proxy, esquemas de negocio o validador de contrato. No medir con estas opciones el rendimiento de permisos de una aplicación real.

### Comparación aislada (tag exacto y HEAD)

```bash
git fetch --tags
bash scripts/compare-network.sh \
  benchmarks/results/extensions/S06.2/network \
  /opt/plesk/php/8.6/bin/php \
  /opt/psa/var/modules/composer/composer.phar
```

La última ruta es la instalación Plesk usada por el mantenedor; en otros entornos pasar la ruta real de Composer 2. Tanto este comparador como el de S06.1 comprueban que `--version` ejecutado con el PHP elegido devuelva `Composer version 2.*` antes de resolver dependencias; rechazan explícitamente wrappers de shell. También verifican que Composer genere el lock. No cambiar el PHP del sistema. Ambos archivan revisiones confirmadas, requieren metadata Composer idéntica, resuelven una vez OFW 9.12.1 e instalan el mismo lock en directorios temporales independientes. La comparación de red copia los mismos `run.py` y `server.php` del candidato al archivo temporal del tag y verifica igualdad de las tres fixtures Login/Counter/plantilla. Nunca altera el checkout, vendor o lock del usuario.

Cuarto argumento opcional `10`, `100` o `500` (predeterminado): máximo número de conexiones. Para una prueba previa usar 10 y otro directorio de salida, por ejemplo `network-smoke`. No ejecutar 500 si los perfiles menores muestran presión de recursos; se requiere al menos 1024 FD en el shell para el perfil 500, sin elevar límites globales. También aplican los límites del event loop y select(). Ejecutar en horario de baja carga, como usuario normal, sin benchmarks simultáneos; Ctrl+C para interrumpir. Cada corrida es un hijo PHP independiente con watchdog, cleanup y timeouts. Las cuotas de mensajes/tramas por segundo están desactivadas exclusivamente en este servidor sintético, como en la prueba anterior.

Comparación completa: 45 procesos hijos (tres rondas rotando baseline legacy, candidato legacy, candidato combined para cada uno de 0/1/10/100/500 peers). Perfil vacío: 5 s de reposo y 5 s de recuperación, sin sonda de lag. Perfiles conectados: reposo inicial/conectado/recuperación 3 s cada uno; fases pública, protegida y error, máximo 3 s o 2000 peticiones por peer y fase, 100 fanouts, sonda 100 ms. La fase puede alcanzar el límite de peticiones antes de consumir la duración; no asumir carga sostenida. Cada perfil registra p50/p95/p99/máximo, throughput, CPU del servidor, RSS, pico de memoria asignada PHP, FD de reposo/conexión/tras carga/recuperación y lag global (no por fase). No equiparar RSS retenido con fuga ni latencia de loopback con latencia de clientes remotos.

Se conservan los 45 JSON originales (27 con máximo 10, 36 con máximo 100) y `summary.json` con SHAs, huellas de runner/servidor/facade, hash del lock, versiones/referencias, entorno y mediana de tres valores por métrica. `legacy_regression_percent` positivo es peor: para throughput, `100 * (1 - candidato/base)`; para latencia, `100 * (candidato/base - 1)` si base > 0. No agregar percentiles de distintas corridas como si fueran una distribución única. El informe valida recuentos, entorno, hashes, parámetros, versiones instaladas, ausencia de errores, registros de conexiones/canales vacíos tras stop y FD recuperados al nivel inicial. El marcador `NETWORK COMPARISON COMPLETED` solo aparece si termina la validación. Los informes parciales no constituyen una comparación completa; si falla, conservar evidencia para diagnóstico y usar otro directorio al repetir. Revisar dispersión y todos los datos antes de aplicar el objetivo orientativo del 5%. La comparación no falla automáticamente por un delta de rendimiento; se investiga si se repite fuera del objetivo.

### Aislar una modalidad en la instalación actual

```bash
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 100 \
  --seconds 3 --idle-seconds 3 --max-requests-per-peer 2000 --fanout-rounds 100 \
  --extension-profile combined --output /tmp/combined-100.json
```

Usar `--extension-profile correlation`, `strict`, `detailed` o `legacy --comparison-input` para localizar una diferencia observada. No sustituir la comparación aislada con dependencias fijadas por esta prueba. El modo soak admite las mismas opciones y verifica un error por peer y ciclo (fuera de las latencias de acciones), preparando S06.3. La colección explícita de GC sigue siendo solo un experimento diagnóstico.

### Pruebas del runner

```bash
PYTHONDONTWRITEBYTECODE=1 python3 benchmarks/test-network-comparison.py
```

Nueve tests de Python (dobles de cliente e informes sintéticos), independientes de PHPUnit. Comprueban serialización histórica y con ID, correlación, preflight JSON, deltas, rechazo de errores, descriptores no recuperados, huella incorrecta, fanout incorrecto y entorno diferente. No sustituyen la ejecución de Ratchet/OFW por red. El script de resumen solo trabaja sobre informes ya generados.

## S06.3 (pendiente)

Repetir ciclos de uso/reconexión con modo combinado, GC natural y comprobación de OFW 10 aislada; considerar carga adversarial acotada adicional según resultados. No prometer que una prueba acotada descarta toda fuga. No añadir GC forzado de producción ni cambiar presupuestos sin evidencia.

## S06.2-R — Repetición focalizada del camino legacy

Los 45 informes de S06.2 son válidos funcionalmente, pero no se supera el objetivo orientativo del 5% en todos los perfiles. Antes de S06.3 ejecutar un contraste específico sin cambiar producción. No repetir los perfiles 0/1/100 ni la variante combined en esta prueba; conservar íntegramente S06.2.

```bash
nohup bash scripts/compare-network.sh \
  benchmarks/results/extensions/S06.2/recheck \
  /opt/plesk/php/8.6/bin/php \
  /opt/psa/var/modules/composer/composer.phar 500 recheck \
  > ~/benchmark-S06.2-recheck.log 2>&1 < /dev/null &
```

Quinto argumento `recheck` (requiere cuarto argumento 500): solo 10 y 500 peers, baseline legacy y candidato legacy, cuatro rondas alternando AB/BA/AB/BA por tamaño, 16 procesos independientes y summary.json. Fases pública/protegida/error de 8 s, máximo 40000 peticiones por peer en 10 y 2000 en 500; el runner admite hasta 40000 por peer con presupuesto total máximo de un millón de peticiones por fase. El resumen rechaza fases que alcancen el cap en algún peer o duren menos de 7.9 s. Se mantienen los 100 fanouts, sonda, reposos, mismo tráfico, verificación de respuestas y limpieza, referencias y lock compartido. El modo `standard` conserva los parámetros y variantes de S06.2. Ejecutar sin otros benchmarks en paralelo; no alterar prioridades, servicios, afinidad ni límites globales del servidor. Comprobar salida y marcador de fin en el log. Los 16 informes y summary deben estar presentes para considerar el contraste completo.

Además del throughput y latencias, el runner registra `load_elapsed_s` (intervalo de throughput), `peers_at_request_cap`, `server_cpu_us_per_request` (delta de utime+stime de /proc, dividido por peticiones completadas), `client_cpu_us_per_request` (tiempo CPU del proceso Python durante la fase, incluye validación y cálculo de estadísticas), y carga media global del host antes/después. El campo histórico `elapsed_s` incluye el intervalo de muestreo externo, no necesariamente el mismo intervalo que throughput. La CPU del servidor es una aproximación con resolución de ticks, incluye actividad de transporte/timers y no aísla las instrucciones PHP; tampoco la carga media identifica qué otros procesos compiten por CPU. El resumen recheck incluye medianas por variante y medianas de deltas emparejados por ronda (`paired_legacy_regression_percent`, positivo = peor). Revisar dispersión y CPU por petición junto a throughput/p99; no inferir causalidad automática ni ocultar diferencias que superen 5%. Si persiste aumento de coste CPU, localizar y medir camino de dispatcher/auth antes de release. Si no, documentar incertidumbre y contrastar estabilidad en S06.3.

Pruebas del runner: 14 métodos Python, incluidos CPU por petición, intervalos y rechazo de recheck corto, cap y CPU inválida. PHPUnit sigue con 322 tests; no se cambia código del plugin.
