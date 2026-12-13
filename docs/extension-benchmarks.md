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

## S06.3

Véase el protocolo de estabilidad y compatibilidad al final de este documento.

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


## S06.3 — Estabilidad y compatibilidad

### Cierre de la recogida de datos de rendimiento

[Contraste S06.2-R](../benchmarks/results/extensions/S06.2/recheck/summary.json), cuatro rondas de 8 s, mismo lock y PHP 8.6.0/OFW 9.12.1. Deltas de medianas de throughput público/protegido: 10 peers +2.62/+0.15%; 500 peers +3.80/-7.61% (positivo = peor). P99 público/protegido: 10 +3.26/-2.76%; 500 -7.04/-10.53%. No reproducimos la regresión generalizada de S06.2 en esas medianas. Sin embargo, para 500 peers en público el delta de medianas de CPU servidor por petición es +6.91% (56.24→60.12 us) y cliente +6.31%; la mediana de los deltas emparejados de throughput/CPU servidor/CPU cliente es +7.86/+8.87/+9.95%. P99 del error dispatcher a 500 +13.09% (medianas), +18.00% emparejado; p99 fanout -10.09%. No se ha acreditado el umbral orientativo del 5% en todas las métricas. Variación en ambos procesos y entre rondas, dos CPU lógicas, no permiten atribuir causalidad al plugin; no ocultar la señal ni optimizar eliminando controles de seguridad. No cambiar producción en S06.3. La cuestión de rendimiento permanece abierta para la decisión de publicación (S08); si se exige acreditar el 5% en ese perfil, se requiere un contraste adicional controlado/aislado del dispatcher, no otra afirmación basada en estas medianas.

### Pruebas prolongadas con las cuatro extensiones

Se utiliza la instalación del candidato ya probada (PHP 8.6 CLI, OFW 9.12.1, Linux, pcntl, GC natural activo, al menos 1024 FD disponibles para el perfil 500), sin resolver ni cambiar dependencias locales. El script comprueba HEAD tracked limpio y hash de lock al principio/final, y no sobreescribe informes. Ejecutar como usuario normal, sin otros benchmarks en paralelo, sin alterar servicios ni límites globales. La sonda y los límites de transporte sintéticos conservan las condiciones documentadas de S06.2. No es una prueba de capacidad en producción ni una simulación de SQL/TLS o de lógica de negocio real.

```bash
nohup bash scripts/check-extension-stability.sh \
  benchmarks/results/extensions/S06.3/stability \
  /opt/plesk/php/8.6/bin/php \
  > ~/benchmark-S06.3.log 2>&1 < /dev/null &
```

Cinco procesos independientes, secuenciales, siempre `combined` con identificadores de petición:

| Perfil | Peers | Ciclos | Conectado/ciclo | Reposo | Sonda | GC explícito |
|---|---:|---:|---:|---:|---:|---|
| idle | 0 | 0 | — | 60 s antes y después | No | No |
| soak-100 | 100 | 5 | 75 s | 5 s | 100 ms | No |
| soak-500 | 500 | 3 | 75 s | 5 s | 100 ms | No |
| churn-natural | 10 | 20 | 10 s | 2 s | No | No |
| churn-explicit-gc | 10 | 20 | 10 s | 2 s | No | Sí, diagnóstico |

Actividad pautada cada 5 s, acciones protegidas por peer y fanout comprobado por los receptores. Cada ciclo comprueba la ausencia de pertenencias previas, suscripciones correctas, error correlacionado de cada peer al final y heartbeat en ciclos largos. Además, un solo peer comprueba por ciclo JSON pequeño duplicado/malformado y tres mensajes cercanos a 64 KiB (64061/64089/64060 bytes, 31990 elementos): documento válido con acción desconocida e ID correlacionado, duplicado tardío sin correlación, sintaxis incompleta sin correlación. Son peticiones fuera de los intervalos de latencia pautada; el siguiente counter verifica recuperación. El caso ancho añade picos de memoria deliberados; no equiparar estos resultados con la versión anterior del soak. No se repiten mensajes anchos en un bucle de saturación, ni se cambian límites de producción.

Se exige recuperar FD iniciales por ciclo y antes del siguiente, además de verificar todos los diagnósticos al final. El resumen verifica las cinco huellas y referencias de las ejecuciones, argumentos, lock, entorno y versiones instaladas que publica el servidor, exactitud de mensajes/contadores, estado sin errores, recuperación de FD, heartbeat, y presencia o ausencia de GC explícito. Se guardan RSS antes/conectado/recuperado, heap PHP conectado, GC (runs, roots, collected), latencias, lag y recuentos por ciclo, y diferencias último menos primero. Los 20 ciclos con recolección manual miden `gc_collect_cycles()` en el último snapshot **todavía conectado**, no después de cerrar todos los sockets; comparar heap antes/después en esa fase equivalente con GC natural. No añadir recolección forzada a producción. Un RSS mayor tras el pico puede ser memoria retenida por el allocator; el contraste ayuda a identificar ciclos recuperables, no demuestra ausencia de fugas. No se declara automáticamente aprobado por una cifra de memoria; revisar series y dispersión.

`tail -f ~/benchmark-S06.3.log` para consultar la salida; no cancelar ni lanzar otra instancia si el runner sigue activo. El marcador `EXTENSION STABILITY CHECK COMPLETED` se emite únicamente después de validar los cinco JSON y `summary.json`. Si se interrumpe, conservar el directorio parcial y repetir con ruta nueva. No subir informes incompletos como evidencia de éxito.

### OFW 10 (referencia de desarrollo aislada)

Tras completar las pruebas de estabilidad, repetir la suite completa en OFW 10 contra `f29369d1ab2c3032c2801755b9d95e1bf92ab67a`, la misma revisión de desarrollo probada en 2.0.0 y HEAD de `10.x-dev` al revisar S06.3. El script histórico `check-ofw10.sh` admite ahora PHP CLI y PHAR explícitos, comprueba Composer 2 para evitar el wrapper de Plesk, instala en archivos temporales sin scripts/plugins, verifica requisitos de plataforma y la referencia instalada; ejecuta PHPUnit con el CLI indicado (el script `test` de Composer es `phpunit`). La versión 10.0.0-dev se aplica solo al repositorio path temporal, sin ampliar la restricción real de Composer. La comprobación no es soporte de una futura versión estable. Esperados 322 tests, conservar la baseline existente sin suprimir incidencias nuevas.

```bash
set -o pipefail
bash scripts/check-ofw10.sh \
  /opt/plesk/php/8.6/bin/php \
  /opt/psa/var/modules/composer/composer.phar \
  2>&1 | tee benchmarks/results/extensions/S06.3/ofw10-compatibility.txt
```

Comprobar el marcador `OFW DEVELOPMENT COMPATIBILITY CHECK PASSED` y resultado de PHPUnit antes de subir el log. La suite habitual ya pasa en OFW 9.12.1 (PHP 8.5/8.6); no cambiar composer.json ni baseline en este bloque. Ejecutar las 14 pruebas Python de comparación y las 11 nuevas de estabilidad (`PYTHONDONTWRITEBYTECODE=1 python3 benchmarks/test-extension-stability.py`) antes de los benchmarks. Los tests del arnés usan dobles e informes sintéticos; no sustituyen los procesos reales.

### Resultados de S06.3

[Informe agregado](../benchmarks/results/extensions/S06.3/stability/summary.json), revisión `64515d507ab50384b4c05f56d94be9fba8e5a89c`. PHP 8.6.0, OFW 9.12.1, dos CPU lógicas, 128M de límite PHP. 48 ciclos, 2400 sesiones acumuladas, 33200 respuestas de acciones, 30800 notificaciones, 2400 respuestas de error dispatcher, 240 verificaciones de contrato y 4000 pings; recuperación de cinco FD por ciclo.

| Perfil | RSS inicial/final (MiB) | Pico PHP (MiB) |
|---|---:|---:|
| Reposo | 32.13 / 32.13 | 4 |
| Soak 100 | 32.13 / 42.83 | 14 |
| Soak 500 | 32.13 / 57.13 | 30 |
| Churn natural | 31.99 / 39.91 | 12 |
| Churn con GC explícito | 31.93 / 38.30 | 10 |

Reposo 0% CPU medido. Soak 500: memoria PHP usada al final de los ciclos conectados 20026640/20071696/20104464 bytes, con GC natural; RSS tras desconexión 54792192/59854848/59908096 bytes. Churn natural: 5078112→7401744 bytes de PHP usado, GC runs constante 3, 4819 raíces al final. El experimento explícito recoge 5130 elementos cíclicos; PHP utilizado después de GC 5079288 bytes en todos los ciclos. Es evidencia de referencias recuperables y memoria reutilizada, no prueba de ausencia de fugas en servicio indefinido. No introducir GC periódico en producción. Los máximos de lag observados (198.84 ms con 100 y 41.60 ms con 500) y las latencias de fanout no son garantías de tiempo real. Los perfiles de estabilidad incluyen JSON ancho y tráfico diferente de 2.0.0, por lo que sus picos no son una comparación pareada.

[OFW 10 experimental](../benchmarks/results/extensions/S06.3/ofw10-compatibility.txt): 322 tests/2015 aserciones, referencia exacta verificada, misma incidencia conocida del baseline. La señal de CPU/throughput público a 500 conexiones documentada en S06.2-R se acepta como limitación conocida para 2.1.0 en [S08.1](development-plan-extensions.md#s081--preparación-de-la-candidata-210). No declarar cumplimiento generalizado del 5 %.
