# Preparación de la publicación

## Decisión pendiente de versión

Se propone **2.0.0** en lugar de la 1.1.0 inicialmente prevista. Los requisitos mínimos y la política de red/seguridad cambian el contrato de instalación y ejecución. Una dependencia `^1.0` no debería incorporar inadvertidamente estas incompatibilidades. Véanse [CHANGELOG](../CHANGELOG.md) y [migración](migration.md). La decisión y publicación corresponden al mantenedor. En el bloque 7.3 no se cambia `composer.json`, no se crea tag y no se publica.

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

El bloque 7.4 deberá fijar la versión aprobada, actualizar README/changelog/guía de migración y el campo `version` de Composer de forma coherente. No fechar la publicación antes de realizarla. Confirmar los cambios, ejecutar desde una revisión limpia y no ignorar requisitos de plataforma ni avisos de seguridad.

Comprobaciones recomendadas en una copia de revisión, con PHP CLI compatible, Composer 2 y acceso a los repositorios de dependencias:

```bash
composer validate --strict --no-check-lock
composer update --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer audit
find src tests benchmarks -type f -name '*.php' -print0 | xargs -0 -n1 php -l
composer test
```

La suite esperada sigue siendo 240 tests. Revisar skips justificados por plataforma y el baseline de la obsolescencia conocida, no ampliarlo para ocultar regresiones. El `composer update` debe hacerse en una copia aislada si se quiere conservar intacto el vendor local. Auditar dependencias resueltas en ese momento; un informe anterior sin avisos no sustituye esta comprobación. Verificar además la matriz CI del commit candidato en PHP 8.5/8.6 con OFW 9.12.1.

Comprobar el archivo fuente que recibiría un consumidor (no asumir que el archivo generado por Composer equivale al dist de GitHub):

```bash
package_dir=$(mktemp -d)
git archive --format=tar HEAD | tar -xf - -C "$package_dir"
(
  cd "$package_dir" || exit 1
  composer validate --strict --no-check-lock &&
  composer install --no-dev --prefer-dist --no-interaction &&
  composer check-platform-reqs --no-dev &&
  composer audit --no-dev &&
  php -r 'require "vendor/autoload.php"; if (!class_exists(\Osumi\OsumiFramework\Plugins\OWebsocket::class)) exit(1); echo "Autoload OK\n";'
)
```

Revisar el código de salida, inspeccionar los archivos archivados y eliminar el directorio temporal al acabar (`rm -rf -- "$package_dir"` solo si contiene la ruta temporal recién creada). No incluir vendor, lock de una instalación local, caches ni secretos. Los informes de benchmark se conservan como evidencia del repositorio; revisar sus rutas/metadatos antes de publicar. Si se decide excluir archivos del paquete, validar expresamente tanto el archivo de distribución real como la documentación que se referencia.

## Publicación (solo tras aprobación)

1. Confirmar versión elegida, tag coherente con `composer.json` y changelog fechado con la fecha real. No modificar tags ya publicados.
2. Subir el commit candidato y comprobar CI en ese SHA. No etiquetar otro commit.
3. Crear el tag y GitHub Release desde ese commit con notas de incompatibilidad y enlace a migración. El mantenedor realiza esta operación.
4. Comprobar la sincronización de Packagist y una instalación limpia de la versión etiquetada en una aplicación compatible de pruebas. Si falla, detener el cierre y diagnosticar; no alterar el tag publicado para corregirlo.
5. Registrar fecha, versión, tag, SHA, enlace de release, comprobación Composer/Packagist y limitaciones pendientes en [el plan de desarrollo](development-plan.md). Comunicar la versión y contratos definitivos al proyecto consumidor Void Universe, sin modificarlo desde este repositorio.

No se considera cerrado el hito 7 hasta verificar la publicación real.
