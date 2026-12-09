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
