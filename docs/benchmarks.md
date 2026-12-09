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
