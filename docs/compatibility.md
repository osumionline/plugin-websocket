# Compatibilidad

La base publicada 2.0.0 y las extensiones de `main` mantienen los mismos requisitos. El resultado actual de S06.3 figura al final de esta guía; los apartados de 6.4 son históricos.

## Base publicada del framework

El plugin mantiene `php >=8.5`, `osumionline/framework ^9.12.1`, PHPUnit `^13.4` en desarrollo. CI ejecuta la suite completa en PHP 8.5 y 8.6 con OFW 9.12.1. No se anuncia compatibilidad con PHP/OFW anteriores. Ratchet 0.4.4 + RFC6455 0.3.1 sigue siendo la combinación comprobada; se conserva el baseline estrecho de la obsolescencia conocida de `Frame::__construct()`, sin ocultar otras incidencias.

## Comprobación experimental de OFW 10

El 9 de diciembre de 2026 la rama de desarrollo [`10.x-dev`](https://github.com/osumionline/framework/tree/10.x-dev) se ha inspeccionado en el commit [`f29369d1ab2c3032c2801755b9d95e1bf92ab67a`](https://github.com/osumionline/framework/commit/f29369d1ab2c3032c2801755b9d95e1bf92ab67a). Su `composer.json` todavía declara 9.12.1. `src/Web/ORequest.php` y `src/Core/OComponent.php` coinciden byte a byte con los del tag v9.12.1; `src/Core/OConfig.php` ha cambiado, pero conserva las firmas relevantes de constructor, configuración de plugins y log. Esta revisión estática no acredita compatibilidad funcional.

En Linux, con Git, tar, Bash, Python 3, Composer 2 y PHP 8.6 CLI, confirmar primero el parche en Git y ejecutar desde la raíz:

```bash
composer test
mkdir -p benchmarks/results/6.4
set -o pipefail
bash scripts/check-ofw10.sh 2>&1 | tee benchmarks/results/6.4/ofw10-compatibility.txt
```

El script archiva el HEAD del plugin en un directorio temporal, clona la rama de OFW, fija el commit indicado y utiliza un repositorio Composer de tipo `path` con `symlink: false` y una versión local explícita `10.0.0-dev`. Esta etiqueta sirve solo para resolver Composer en la copia temporal, no representa una versión publicada. Instala dependencias reales en la copia, verifica el hash de referencia registrado por Composer y ejecuta `composer test`. Muestra las versiones resueltas y elimina el directorio temporal al salir, tanto en éxito como en error. Requiere acceso a GitHub y Packagist. No cambia el framework, el repositorio de trabajo ni su vendor; Composer puede utilizar su caché habitual. Revisar la salida antes de publicar el log para evitar difundir datos locales innecesarios. No publicar ni subir el árbol temporal.

En la prueba histórica de 2.0.0, el script debía terminar con `OFW DEVELOPMENT COMPATIBILITY CHECK PASSED` y 240 tests (salvo skips de plataforma justificados). En caso de fallo no modificar las restricciones del plugin ni ocultar avisos. Repetir con un tag estable cuando se publique OFW 10, y solo entonces decidir si ampliar el requisito a `^9.12.1 || ^10.0` y añadir la matriz de CI correspondiente. Esta prueba no valida futuras modificaciones de la rama ni el futuro servidor WebSocket nativo de OFW. La prueba no altera las restricciones ni la versión del paquete. La decisión de publicar 2.0.0 se tomó por los cambios incompatibles deliberados.


## Resultado funcional de 6.4

[Informe de compatibilidad](../benchmarks/results/6.4/ofw10-compatibility.txt), obtenido con el plugin en `71b99ad960f273e9858e662cbc55d46666cb1bbb` y OFW en `f29369d1ab2c3032c2801755b9d95e1bf92ab67a`: PHP 8.6.0, PHPUnit 13.5.2, Ratchet 0.4.4, RFC6455 0.3.1. Composer resolvió el override local `10.0.0-dev` y el script confirmó la referencia exacta. Resultado: **240 tests, 1329 aserciones, 9.153 s**, una incidencia conocida ignorada por el baseline, marcador `OFW DEVELOPMENT COMPATIBILITY CHECK PASSED`. Se conserva `^9.12.1`; la compatibilidad con el futuro tag estable requiere repetir la suite y ampliar la matriz CI antes de anunciarla. Este resultado no es una publicación de OFW 10.

## Resultado funcional de S06.3

El [informe de compatibilidad actual](../benchmarks/results/extensions/S06.3/ofw10-compatibility.txt) verifica OFW `f29369d1ab2c3032c2801755b9d95e1bf92ab67a`, PHP 8.6.0 y PHPUnit 13.5.2: **322 tests, 2015 aserciones, 9.672 s, pico 32 MiB**, una incidencia conocida ignorada por el baseline, marcador `OFW DEVELOPMENT COMPATIBILITY CHECK PASSED`. La [CI 49088282831](https://github.com/osumionline/plugin-websocket/actions/runs/49088282831) supera la misma suite en PHP 8.5 y 8.6 con OFW 9.12.1. Las restricciones del paquete no cambian. Para repetir sobre el código actual, seguir los comandos de [S06.3](extension-benchmarks.md#s063--estabilidad-y-compatibilidad), que permiten seleccionar el PHP CLI y el PHAR explícitamente. No anunciar soporte Composer para OFW 10 estable hasta validarlo.
