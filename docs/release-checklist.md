# Preparación de la publicación

Este documento conserva el procedimiento histórico de publicación de 2.0.0. Para 2.1.0, consultar el [nuevo procedimiento](release-checklist-2.1.0.md) y el [plan de extensiones](development-plan-extensions.md) (S08). Los comandos históricos corresponden al script del tag v2.0.0, no al de la rama actual.

## Decisión de versión

El mantenedor aprueba **2.0.0** en lugar de la 1.1.0 inicialmente prevista. Los requisitos mínimos y la política de red/seguridad cambian el contrato de instalación y ejecución. Una dependencia `^1.0` no debería incorporar inadvertidamente estas incompatibilidades. Véanse [CHANGELOG](../CHANGELOG.md) y [migración](migration.md). El bloque 7.4 fija `version` en Composer a 2.0.0. El mantenedor creará el tag `v2.0.0` y la release después de verificar la revisión candidata. No se declara publicada hasta comprobar Packagist.

## Revisión del alcance antes de publicar

| Requisito original | Resultado y límites |
|---|---|
| WS-01 | Timers y loop único; callbacks síncronos, cancelación y parada probadas. |
| WS-02 | Hooks y limpieza por identidad; contexto aislado y notificaciones sin token. |
| WS-03 | Ping/pong de protocolo, plazos configurables y pruebas de red. |
| WS-04 | Credenciales por conexión, revalidación protegida, revocación local y fuente externa opcional; persistencia a cargo de la aplicación. |
| WS-05 | Allowlist Origin y política explícita para su ausencia, bind local y pruebas de handshake; proxy de ejemplo, no despliegue real probado. |
| WS-06 | Cuotas globales y por conexión, tamaño durante ensamblado, frecuencia/fragmentos y JSON estricto. Sin cuota por usuario/IP, backpressure propio o plazo independiente para fragmentos incompletos; no se garantiza un límite absoluto de memoria. |
| WS-07 | Logging saneado, debug optativo, sink configurable, diagnóstico sin tokens. Sin limitador específico de volumen de logs; configurar rate limiting/rotación en el sink/despliegue. |
| WS-08 | Canales por conexión, autorización y deduplicación; sin cuota propia de membresías. |
| WS-09 | Parada/reinicio y aislamiento de fallos; pruebas con 500 conexiones y ciclos de memoria/FD. Un callback bloqueante puede retrasar la parada; sin prueba de días ni consumidores lentos bajo presión de salida. |
| WS-10 | Fuente externa genérica, simulación entre procesos, intervalos configurables. Sin broker, outbox, confirmación persistente ni transporte entre procesos. |

Revisar las limitaciones de WS-06 y WS-07 conscientemente: son alcance pendiente, no protecciones implementadas. Antes de exponer un servidor a Internet, decidir si el despliegue y la aplicación pueden asumirlas o si se necesita un bloque adicional de endurecimiento. No anunciar capacidad ilimitada ni protección completa frente a abuso. No bloquear la publicación por OFW 10 estable si aún no está disponible; mantener la restricción actual y revisar cuando se publique. No añadir GC periódico basándose en los benchmarks actuales.

## Validación de la revisión candidata

La revisión candidata fija 2.0.0 en Composer, README, changelog y guías. El changelog se titula `[2.0.0]` sin anticipar una fecha: registrar la fecha efectiva al comprobar la publicación (sin modificar el tag). Confirmar los cambios, ejecutar desde una revisión limpia y no ignorar requisitos de plataforma ni avisos de seguridad.

En Linux, con Bash, Git, Composer 2 y PHP CLI >=8.5, ejecutar `bash scripts/check-release.sh candidate` desde el repositorio. Usa un archivo de HEAD en un directorio temporal, valida el campo de versión explícitamente, resuelve dependencias, audita, ejecuta lint y PHPUnit, y verifica instalación sin dependencias de desarrollo y autoload. No modifica el vendor ni el lock locales. Revisar cualquier fallo antes de etiquetar.

Comprobaciones recomendadas en una copia de revisión, con PHP CLI compatible, Composer 2 y acceso a los repositorios de dependencias:

```bash
composer validate --strict --no-check-lock --no-check-version
composer update --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer audit
find src tests benchmarks -type f -name '*.php' -print0 | xargs -0 -n1 php -l
composer test
```

`--no-check-version` evita únicamente el aviso genérico de Composer sobre mantener el campo `version` en una librería; el script comprueba explícitamente que es 2.0.0 y después exige la coincidencia del tag. La suite esperada sigue siendo 240 tests. Revisar skips justificados por plataforma y el baseline de la obsolescencia conocida, no ampliarlo para ocultar regresiones. El `composer update` debe hacerse en una copia aislada si se quiere conservar intacto el vendor local. Auditar dependencias resueltas en ese momento; un informe anterior sin avisos no sustituye esta comprobación. Verificar además la matriz CI del commit candidato en PHP 8.5/8.6 con OFW 9.12.1.

Comprobar el archivo fuente que recibiría un consumidor (no asumir que el archivo generado por Composer equivale al dist de GitHub):

```bash
package_dir=$(mktemp -d)
git archive --format=tar HEAD | tar -xf - -C "$package_dir"
(
  cd "$package_dir" || exit 1
  composer validate --strict --no-check-lock --no-check-version &&
  composer install --no-dev --prefer-dist --no-interaction &&
  composer check-platform-reqs --no-dev &&
  composer audit --no-dev &&
  php -r 'require "vendor/autoload.php"; if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class)) exit(1); echo "Autoload OK\n";'
)
```

Revisar el código de salida, inspeccionar los archivos archivados y eliminar el directorio temporal al acabar (`rm -rf -- "$package_dir"` solo si contiene la ruta temporal recién creada). No incluir vendor, lock de una instalación local, caches ni secretos. Los informes de benchmark se conservan como evidencia del repositorio; revisar sus rutas/metadatos antes de publicar. Si se decide excluir archivos del paquete, validar expresamente tanto el archivo de distribución real como la documentación que se referencia.

## Publicación (solo tras validar la candidata)

1. Confirmar versión 2.0.0, tag coherente con `composer.json` y changelog. No modificar tags ya publicados.
2. Subir el commit candidato y comprobar CI en ese SHA. No etiquetar otro commit.
3. Crear el tag y GitHub Release desde ese commit con notas de incompatibilidad y enlace a migración. El mantenedor realiza esta operación.
4. Comprobar la sincronización de Packagist y una instalación limpia de la versión etiquetada en una aplicación compatible de pruebas. Tras publicar, ejecutar `git fetch --tags` y `bash scripts/check-release.sh published "$(git rev-parse v2.0.0^{commit})"`; el script instala la versión exacta 2.0.0 desde los repositorios habituales de Composer (sin repositorio local añadido) y comprueba la referencia instalada y autoload. Si falla, detener el cierre y diagnosticar; no alterar el tag publicado para corregirlo.
5. Registrar fecha, versión, tag, SHA, enlace de release, comprobación Composer/Packagist y limitaciones pendientes en [el plan de desarrollo](development-plan.md). Comunicar la versión y contratos definitivos al proyecto consumidor Void Universe, sin modificarlo desde este repositorio.

No se considera cerrado el hito 7 hasta verificar la publicación real.
