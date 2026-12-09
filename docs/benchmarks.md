# Benchmarks reproducibles (hito 6.1)

## Requisitos y aislamiento

Linux con `/proc`, Python 3.9 o posterior (solo biblioteca estándar), PHP CLI 8.5/8.6 con `pcntl`, dependencias de desarrollo instaladas con Composer. El servidor de prueba reutiliza el componente OFW Counter y el login sintético de los tests. No utiliza los datos de una aplicación, Plesk, Nginx, TLS, MariaDB ni Redis. No ejecutar como root. En un servidor compartido, empezar por pocos clientes y reservar los perfiles mayores para un momento de baja actividad. No se debe ejecutar `benchmarks/server.php` como servicio real.

El runner arranca un hijo PHP en `127.0.0.1` y puerto efímero, con un directorio temporal privado; no acepta un host ni un puerto remoto. Verifica el handshake y las respuestas JSON. Los clientes responden automáticamente a ping. El proceso hijo se detiene por SIGTERM y comprueba la limpieza de los registros y el retorno natural del loop; si no responde, se fuerza su cierre. Hay timeouts de red y watchdog de 600 s. No modifica la configuración de producción. Se eleva la cuota de conexiones solo para el benchmark y se desactiva el rate limiting de mensajes y tramas; se mantienen los restantes controles. El logger de prueba filtra la salida de depuración excepto la señal de disponibilidad (el modo debug permanece activo, con su coste de llamadas). Las credenciales y permisos son sintéticos, validados en memoria. No hay fuente externa activa.

## Primera ejecución (6.1)

Desde la raíz del repositorio:

```bash
composer test
python3 --version
php -v
php -m | grep pcntl
ulimit -n
mkdir -p benchmarks/results
python3 benchmarks/run.py --connections 0 --idle-seconds 10 --probe-ms 0 --output benchmarks/results/idle.json
python3 benchmarks/run.py --connections 10 --seconds 5 --idle-seconds 5 --output benchmarks/results/10.json
```

Si la versión PHP que ejecuta Composer se selecciona mediante alias o no coincide con `php` en PATH, añadir `--php /ruta/al/php` a ambos comandos. En Plesk Linux puede ser `/opt/plesk/php/8.6/bin/php` si existe. El runner no utiliza alias del shell. Elegir nombres nuevos para repetir un perfil; el programa nunca sobrescribe resultados. No publicar los resultados de la simulación local como medidas de Ratchet.

En 6.2 se ampliará a 1, 100 y 500 conexiones tras revisar la primera ejecución. Para 500 conexiones se necesita suficiente margen de descriptores de archivo en ambos procesos; consultar `ulimit -n` y la implementación del event loop. No elevar límites del sistema automáticamente. Repetir perfiles en condiciones comparables, anotando carga externa, hardware y configuración de PHP. No ejecutar varios benchmarks a la vez. Comparar resultados usando el mismo binario y las mismas versiones instaladas (el JSON registra versiones y commit; ejecutar en árbol limpio).

## Fases y métricas

- `idle_empty`: reposo antes de abrir clientes; para medir el reposo sin sonda de lag, `--connections 0 --probe-ms 0`. Sigue existiendo un watchdog de seguridad no periódico.
- `handshake_ms`, `login_ms`: latencia secuencial de conexión TCP + upgrade, y autenticación por separado; no miden una tormenta simultánea de conexiones.
- `idle_connected`: clientes autenticados sin acciones, tras una llamada de calentamiento por cliente.
- `counter` y `private-counter`: fases independientes, una petición pendiente como máximo por conexión, clientes concurrentes. El primero es público y el segundo valida credenciales en cada petición. Cada respuesta debe corresponder al número enviado y al usuario. Duración máxima por fase `--seconds` (0.1–60); puede terminar antes por `--max-requests-per-peer` (1–2000, por defecto 1000). Registrar el tiempo efectivo, no asumir que es igual a la duración solicitada. Se trata de carga cerrada (*closed loop*), no de una tasa de llegada fija.
- `channel_fanout_ms`: tiempo de envío desde una conexión autenticada hasta que todos los suscritos han recibido y decodificado una notificación numerada y el emisor ha recibido la respuesta con el número de entregas. Todos los clientes están suscritos a un canal. `--fanout-rounds` permite 1–100 repeticiones; por defecto 10. Con pocos datos p95/p99 son poco representativos.
- `recovery`: fase de reposo tras desconectar todos los clientes. RSS incluye memoria reservada por el asignador; que no vuelva al valor inicial no demuestra una fuga. Se comprueba también el estado lógico vacío al finalizar.
- `server.loop_lag_ms`: exceso de tiempo entre ticks consecutivos de un temporizador de diagnóstico (no deriva acumulada), global a toda la ejecución, sin la primera muestra. `--probe-ms 100` es el valor predeterminado; `0` lo desactiva. La propia sonda introduce actividad; comparar reposo con y sin ella solo si se indica explícitamente.

Las latencias están en milisegundos, percentiles por rango más próximo superior (*nearest rank*), `null` si no existen muestras. El throughput es el número de respuestas correctas dividido por el tiempo efectivo de la fase. CPU: tiempo de usuario + sistema del hijo PHP obtenido de `/proc/<pid>/stat`, expresado como porcentaje de un núcleo; en fases muy cortas la granularidad de ticks puede distorsionar el dato. RSS: muestras al principio y al final de las fases, no pico RSS. `php_peak_allocated_bytes` es memoria de asignación PHP, no RSS. No se incluye la CPU del generador en la CPU de servidor, pero ambos procesos compiten por la misma máquina; la latencia incluye red local, scheduling del cliente y servidor. Los tiempos tampoco incluyen una base de datos real, TLS ni lógica de negocio. No extrapolar directamente a capacidad de jugadores reales. La prueba falla si no recibe las respuestas esperadas, si el servidor registra errores propios o si no se limpia el estado lógico al parar; no guarda un JSON exitoso de una ejecución fallida.

## Alcance de 6.1

Solo infraestructura y smoke inicial. El benchmark no forma parte del workflow ni de `composer test`. La medición de memoria prolongada, capacidad sostenida, pruebas de múltiples ciclos y compatibilidad real con otras versiones del framework corresponden a los bloques siguientes. El código de producción no cambia.

## Resultados iniciales en Debian (6.2)

Mediciones publicadas en `benchmarks/results/idle.json` y `benchmarks/results/10.json`, commit `cd275f96026360f112a3973f0e66bd3df1023d31`. PHP 8.6.0 (`/opt/plesk/php/8.6/bin/php`), OFW 9.12.1, Ratchet 0.4.4, RFC6455 0.3.1, React Event Loop 1.6.0 y StreamSelectLoop, 2 CPU lógicas, `memory_limit=128M`, OPcache CLI desactivado. Los informes indican HEAD anterior y `git_dirty=true` porque se ejecutaron antes de confirmar los cambios; se conservan como smoke, no como baseline de árbol limpio.

| Métrica | 0 conexiones (sin sonda) | 10 conexiones (sonda 100 ms) |
| --- | ---: | ---: |
| CPU reposo inicial (% un núcleo) | 0.00 | 0.20 |
| RSS reposo inicial (MiB) | 32.57 | 32.60 |
| RSS conectado (MiB) | — | 34.10 |
| CPU reposo conectado (%) | — | 0.20 |
| CPU recuperación (%) | 0.00 | 0.00 |
| RSS tras recuperación (MiB) | 32.57 | 34.10 |
| Pico memoria asignada PHP (MiB) | 4 | 6 |
| Errores propios del plugin | 0 | 0 |

| Acciones con 10 conexiones | Públicas | Protegidas |
| --- | ---: | ---: |
| Respuestas correctas | 10000 | 10000 |
| Tiempo efectivo (s) | 0.610 | 0.621 |
| Respuestas/s | 16419 | 16131 |
| Latencia p50 (ms) | 0.544 | 0.582 |
| Latencia p95 (ms) | 0.920 | 0.873 |
| Latencia p99 (ms) | 1.219 | 1.108 |

El throughput protegido es un 1.76% inferior en esta ejecución; las fases se agotaron por número de peticiones en menos de un segundo, no por duración, y no incluyen SQL. El fanout a diez miembros obtuvo p50 0.310 ms y máximo 40.653 ms (10 rondas); repetir con 100 rondas antes de atribuir la cola a una causa. El lag global de la sonda fue p95 0.167 ms, p99 0.427 ms, máximo 0.813 ms (161 muestras). Los registros de conexiones, usuarios, canales, suscripciones y timers quedaron vacíos al parar ambos procesos. El RSS tras desconexión no vuelve a su valor inicial: por sí solo no demuestra fuga ni ausencia de fuga; revisar ciclos repetidos en 6.3.

## Perfiles de concurrencia (6.2)

No se modifica el runner para mantener la comparabilidad. Guardar este cambio documental en Git antes de medir. Ejecutar en un periodo de baja actividad, no como root, con suficiente RAM y descriptores disponibles; verificar `git status --short`, `ulimit -n`, `free -h`, `uptime`. Para el perfil de 500 se recomienda un límite de descriptores de al menos 1024 en el shell (heredado por los hijos); StreamSelectLoop tiene además restricciones de select() sobre el número/valor de los descriptores, no resueltas simplemente elevando ulimit. No elevar límites globales ni cambiar el event loop en esta ronda. Si el perfil de 100 falla, muestra presión de memoria/CPU o afecta servicios, no ejecutar el de 500. Los perfiles de 100 y 500 son pruebas sintéticas de saturación, no carga real esperada de jugadores.

```bash
mkdir -p benchmarks/results/6.2
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 0 --idle-seconds 30 --probe-ms 0 --output benchmarks/results/6.2/idle.json
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 1 --seconds 5 --idle-seconds 10 --max-requests-per-peer 2000 --fanout-rounds 100 --output benchmarks/results/6.2/1.json
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 10 --seconds 5 --idle-seconds 10 --max-requests-per-peer 2000 --fanout-rounds 100 --output benchmarks/results/6.2/10.json
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 100 --seconds 5 --idle-seconds 10 --max-requests-per-peer 2000 --fanout-rounds 100 --output benchmarks/results/6.2/100.json
```

Solo tras comprobar los perfiles anteriores y el margen de recursos:

```bash
python3 benchmarks/run.py --php /opt/plesk/php/8.6/bin/php --connections 500 --seconds 5 --idle-seconds 10 --max-requests-per-peer 2000 --fanout-rounds 100 --output benchmarks/results/6.2/500.json
```

Ejecutar uno a uno. La duración real de carga puede ser menor de cinco segundos, en especial con 1 y 10 conexiones. Si falla un perfil, conservar la salida del error y no sustituir un resultado exitoso previo; el runner exige nombres nuevos. No publicar métricas inventadas de una ejecución fallida. Revisar tiempos efectivos, latencia, throughput, fanout, lag, RSS y contadores de limpieza antes de decidir optimizaciones. Para repetir, utilizar un nombre nuevo (`100-r2.json`, por ejemplo). El objetivo de esta ronda es identificar el comportamiento bajo concurrencia y confirmar que no hay errores de transporte ni de autorización. No se fija una capacidad de producción ni un SLA de latencia con una sola ejecución. Las pruebas sostenidas y ciclos de memoria serán el siguiente bloque.

## Resultados de 6.2 y decisión de 6.3

Mediciones del commit `a52a226a32f701f78d08476b58d08a87b506cc4f` (árbol limpio), publicadas en `benchmarks/results/6.2/` en el commit `e78cdba2ce93070b05e02baf13f2dd452a143f70`. PHP 8.6.0 de Plesk, OFW 9.12.1, Ratchet 0.4.4, RFC6455 0.3.1, React Event Loop 1.6.0 (StreamSelectLoop), React Socket 1.17.0, dos CPU lógicas, límite PHP 128M y OPcache CLI desactivado.

| Conexiones | RSS reposo conectado (MiB) | CPU reposo (% núcleo) | Pública/s | Protegida/s | Protegida p95 (ms) | Fanout p95 (ms) |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 0 | 32.50 | 0.00 | — | — | — | — |
| 1 | 33.94 | 0.10 | 5383 | 5413 | 0.243 | 0.146 |
| 10 | 34.23 | 0.20 | 11458 | 8773 | 2.247 | 0.561 |
| 100 | 36.82 | 0.20 | 11839 | 13895 | 13.225 | 3.221 |
| 500 | 48.27 | 0.50 | 9500 | 10481 | 79.100 | 19.590 |

0 clientes: 30 s sin sonda; CPU sin ticks observados. Los otros perfiles incluyen sonda de 100 ms. El perfil de 500 mantiene p99 protegida de 91.994 ms, mediana fanout de 16.030 ms y 50 000 notificaciones comprobadas; RSS al finalizar la recuperación de 49.02 MiB, pico de memoria asignada PHP de 20 MiB. Todos los perfiles terminan sin errores del plugin ni registros residuales tras stop. Los máximos de fanout en 10 y 100 clientes rondan 40–42 ms; no se ha establecido la causa. No se ha medido una capacidad de jugadores reales ni una cota de latencia: validación sintética, red local, generador y servidor en la misma máquina, fases cortas y una sola ejecución por perfil. La memoria RSS retenida tras desconectar no demuestra fuga. No se decide optimización de producción con estas mediciones.

## Pruebas prolongadas (6.3)

Se añade un modo opcional al mismo runner (`--soak-cycles N`, por defecto 0 = perfiles anteriores). No reinicia el hijo PHP entre ciclos. Cada ciclo abre y autentica los clientes secuencialmente, verifica el diagnóstico agregado **antes** de suscribirse, suscribe todos los clientes a la sala sintética, comprueba los contadores otra vez y ejecuta rondas moderadas de acciones protegidas concurrentes (una por cliente) y fanout comprobado a todos. Tras el último intervalo se envía otra acción a cada cliente y se comprueba de nuevo el diagnóstico y la memoria PHP antes de desconectar. Se desconectan todos los clientes y se espera el intervalo de recuperación sin crear clientes de diagnóstico adicionales. El siguiente ciclo vuelve a verificar que no quedan miembros ni conexiones sobrantes de ciclos previos. Al final se verifica stop y limpieza como antes.

`--soak-seconds` es la duración conectada por ciclo (75 s por defecto, 0.1–240); `--soak-interval` es el intervalo mínimo entre inicios de rondas (5 s, 0.1–60); `--idle-seconds` es el reposo inicial y la recuperación por ciclo (0.1–60). No se acumulan rondas de recuperación si una ronda tarda más que su intervalo. `--seconds`, `--max-requests-per-peer` y `--fanout-rounds` no controlan el modo soak. Máximo 20 ciclos, 1–500 clientes, duración nominal total (reposo inicial + ciclos × (conectado + recuperación)) <= 480 s y timeout global del modo soak de 550 s menos el reposo inicial, antes del watchdog de 600 s del hijo. Los tiempos de conexión y ejecución pueden añadir tiempo al nominal. Si se alcanza un timeout, falla la prueba y se limpia el hijo.

Métricas nuevas, solo en `soak`: `baseline` y por ciclo `before_connect`, `samples`, `active_after` y `after_recovery` (RSS, tiempo monotónico, CPU acumulada y número de descriptores en `/proc/PID/fd`); `initial_php`, `joined_php` y `final_php` (diagnóstico y `memory_get_usage(false/true)` en la acción sintética), CPU/fases, `requests` y `fanout_ms` (estadísticas de latencia, `samples` es el número de peticiones/rondas), notificaciones comprobadas y pings recibidos por los clientes. Si la duración conectada es >=65 s se exige al menos un ping por cliente, y todas las acciones posteriores deben responder correctamente. No se confunde este contador con una confirmación individual de pong en el servidor. El intervalo de heartbeat del hijo sigue siendo 30 s, timeout 60 s. La recuperación no contiene una consulta al diagnóstico del servidor vacío: se observa RSS y FD, se comprueban los índices al siguiente ciclo y tras stop. Los FD y la evolución de memoria se registran para análisis, no se imponen umbrales arbitrarios de fallo. La sonda opcional de lag también reserva memoria para sus muestras; los valores no equivalen a máximos continuos de RSS.

Desde la raíz, tras confirmar los cambios de 6.3, ejecutar en orden y en un momento de baja actividad (no simultáneamente). No cambiar configuraciones del servidor ni aumentar límites de sistema automáticamente:

```bash
mkdir -p benchmarks/results/6.3
python3 benchmarks/run.py --connections 0 --idle-seconds 60 --probe-ms 0 --output benchmarks/results/6.3/idle.json
python3 benchmarks/run.py --connections 10 --soak-cycles 5 --soak-seconds 75 --idle-seconds 10 --probe-ms 0 --output benchmarks/results/6.3/10-soak.json
python3 benchmarks/run.py --connections 100 --soak-cycles 5 --soak-seconds 75 --idle-seconds 10 --probe-ms 0 --output benchmarks/results/6.3/100-soak.json
# Solo si todo lo anterior pasa, hay recursos y ulimit -n >= 1024:
python3 benchmarks/run.py --connections 500 --soak-cycles 3 --soak-seconds 75 --idle-seconds 10 --probe-ms 0 --output benchmarks/results/6.3/500-soak.json
```

La sonda se desactiva aquí para no confundir crecimiento de sus muestras con retención de memoria del servidor. Son ciclos de varios minutos, no una prueba de días de funcionamiento ni un benchmark de saturación sostenida. Los límites de mensajes por segundo siguen desactivados solo en el hijo sintético. Se conserva el resto de la infraestructura y los 240 tests. Revisar tendencia tras calentamiento, FD tras recuperación, memoria PHP usada a igual número de clientes y limpieza lógica; no exigir retorno de RSS al valor inicial. Pendiente ejecución real en Debian.

## Resultados de estabilidad (6.3) y diagnóstico GC (6.4)

Los cuatro perfiles en `benchmarks/results/6.3/` corresponden al commit limpio `ef619db6f5041f5423f94b4e14d08ba97d64782b`, PHP 8.6.0, OFW 9.12.1, Ratchet 0.4.4, dos CPU lógicas, sin sonda de lag. Se completaron 13 ciclos, 2050 sesiones de prueba acumuladas, 32800 peticiones protegidas, 30750 notificaciones y 4100 pings (dos por cliente y ciclo), sin errores del plugin. Los FD regresan siempre al valor inicial (5); los contadores de parada quedan vacíos. Reposo vacío sin sonda: CPU 0% observado durante dos ventanas de 60 s, RSS 32.64 MiB sin variación.

| Clientes | CPU conectados media (% de un núcleo) | RSS recuperación primer/último ciclo (MiB) | PHP usado al final de fase conectada (MiB, por ciclo) | FD activos / recuperación |
|---:|---:|---:|---|---:|
| 10 | 0.027 | 34.16 / 34.54 | 4.376, 4.479, 4.583, 4.686, 4.797 | 15 / 5 |
| 100 | 0.240 | 36.96 / 39.21 | 7.016, 8.086, 9.123, 7.065, 8.094 | 105 / 5 |
| 500 | 1.474 | 49.19 / 49.57 | 18.582, 18.629, 18.629 | 505 / 5 |

No se observa fuga de FD ni de registros lógicos. La memoria utilizada tiene crecimiento gradual en 10 y descenso en el cuarto ciclo de 100; en 500 se estabiliza entre ciclos 2 y 3. Es compatible con recolección de referencias cíclicas, pero no basta para atribuir la causa ni descartar una fuga. No hay motivo para forzar GC en producción todavía. Las muestras PHP se toman con todos los clientes conectados, no en reposo vacío; las de recuperación solo son RSS y FD. Los picos aislados de fanout ~41–43 ms no tienen causa confirmada. Las pruebas no incluyen SQL, TLS ni lógica de negocio.

El modo soak ahora incluye `gc_enabled` y `gc_status` en cada snapshot PHP. Con `--soak-gc` se solicita adicionalmente una única recolección explícita en el snapshot final de cada ciclo, **antes** de desconectar a los clientes. Registra `gc_collected_cycles` (valor devuelto por PHP), `php_used_after_gc_bytes`, `php_allocated_after_gc_bytes` y `gc_status_after`; las mediciones previas siguen disponibles. Esto puede recuperar ciclos de conexiones anteriores; no mide memoria PHP después de desconectar a todos los clientes, y no demuestra qué clase retiene referencias. Los snapshots tienen un pequeño coste de asignación propio. No se toca el GC automático ni se instala un temporizador de GC. No usar la ejecución con GC explícito como medición de latencia normal.

Para distinguir acumulación entre ciclos de retención no recolectable, comparar dos procesos nuevos con el mismo perfil (20 ciclos cortos, no requieren heartbeat; los perfiles largos ya verificaron el heartbeat). Ejecutar después de confirmar el parche en Git:

```bash
mkdir -p benchmarks/results/6.4
python3 benchmarks/run.py --connections 10 --soak-cycles 20 --soak-seconds 10 --soak-interval 5 --idle-seconds 2 --probe-ms 0 --output benchmarks/results/6.4/10-natural-gc.json
python3 benchmarks/run.py --connections 10 --soak-cycles 20 --soak-seconds 10 --soak-interval 5 --idle-seconds 2 --probe-ms 0 --soak-gc --output benchmarks/results/6.4/10-explicit-gc.json
```

Comparar `final_php.php_used_bytes`, `gc_status.runs`, `gc_status.roots`, `gc_status.collected`, RSS y FD ciclo a ciclo; en el perfil explícito, también `php_used_after_gc_bytes` y los ciclos recogidos. Si el suelo después de recolectar sigue creciendo en condiciones comparables, investigar antes de publicar; si se estabiliza, documentar la evidencia sin garantizar ausencia de fugas de larga duración. El diagnóstico explícito es únicamente para el benchmark aislado. No se añade ninguna consulta ni tarea periódica de producción.


## Resultados finales del contraste GC (6.4)

Los dos perfiles de 20 ciclos con 10 clientes se ejecutaron con PHP 8.6.0/OFW 9.12.1 en el commit limpio `71b99ad960f273e9858e662cbc55d46666cb1bbb`; datos en [benchmarks/results/6.4](../benchmarks/results/6.4/). Ambos terminaron sin errores, con FD 5 después de cada recuperación y diagnóstico vacío al parar.

| Métrica | Natural | Explícito |
|---|---:|---:|
| Memoria PHP utilizada final (bytes, después de GC si procede) | 6680056 | 4595480 |
| RSS final tras recuperación (bytes) | 37638144 | 35786752 |
| Pico de asignación PHP (MiB) | 8 | 6 |
| Ejecuciones GC al último snapshot (después de GC si procede) | 0 | 20 |
| Elementos cíclicos recogidos acumulados | 0 | 5130 |
| Raíces GC al último snapshot | 4939 | 5 |

El perfil natural acumula aproximadamente 2 MiB de memoria utilizada entre los ciclos 1 y 20, sin llegar al umbral de GC 10001. El explícito conserva exactamente 4595480 bytes usados tras cada recogida, y el RSS permanece estable en los 20 ciclos. La primera llamada no recoge ciclos; las 19 siguientes devuelven 270 cada una. La caída es evidencia de referencias cíclicas recolectables, no identificación de las clases responsables ni prueba de ausencia de fugas en producción prolongada. La memoria PHP se mide todavía con los clientes conectados; RSS y FD, también después de desconectarlos. No se añadirá un temporizador de GC por defecto ni se desactivará el GC de PHP. Monitorizar RSS, uso PHP y FD en despliegues reales, investigar si el suelo de memoria tras recolección aumenta persistentemente y repetir con cargas reales cuando corresponda.
