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

## S06.2 y S06.3 (pendientes)

El runner de red histórico `benchmarks/run.py` y `benchmarks/server.php` todavía no se modifican en S06.1. En S06.2 se añadirá un perfil de extensiones opcional y comparación en copias aisladas, con dependencias idénticas, manteniendo el modo original. Repetir perfiles representativos de 0/1/10/100/500 conexiones, throughput, p50/p95/p99, fanout, lag, RSS/CPU y FD. No equiparar la fase de análisis ni el transporte contador a la red real. S06.3 repetirá ciclos de uso/reconexión con modo combinado, GC natural y comprobación de OFW 10 aislada; no prometer que una prueba acotada descarta toda fuga.
