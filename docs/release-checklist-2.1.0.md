# Preparación de la publicación 2.1.0

Decisión aprobada en S08.1: publicar 2.1.0 con WS-S01–WS-S04, sin WS-S05 (generador AsyncAPI). Consultar [changelog](../CHANGELOG.md), [migración](migration-from-2.0.0.md), [compatibilidad](compatibility.md) y [resultados](extension-benchmarks.md). Las extensiones son optativas; el endurecimiento de invalidación de snapshots al reinstalar el validador se documenta expresamente. No se acredita el objetivo orientativo del 5 % en todas las métricas; el mantenedor acepta la limitación. No se amplían los requisitos Composer ni se promete entrega garantizada, ausencia de fugas o soporte de OFW 10 estable.

## S08.2 — Candidata

Confirmar S08.1 en Git, trabajar desde un HEAD limpio y comprobar que el tag v2.1.0 no existe. Ejecutar en Linux con PHP CLI >= 8.5, Composer 2, Git y acceso a los repositorios de dependencias. En Plesk, seleccionar PHP y el PHAR real, no el wrapper shell:

```bash
set -o pipefail
bash scripts/check-release.sh candidate \
  /opt/plesk/php/8.6/bin/php \
  /opt/psa/var/modules/composer/composer.phar \
  2>&1 | tee ~/plugin-websocket-2.1.0-candidate.log
```

El script archiva HEAD en un directorio temporal, comprueba nombre/versión, valida Composer, resuelve y audita dependencias, comprueba requisitos de plataforma, ejecuta lint y PHPUnit con el CLI seleccionado, y vuelve a instalar desde el lock sin dependencias de desarrollo en un vendor limpio. No ejecuta plugins/scripts de Composer y no modifica vendor ni lock del repositorio. Revisa las versiones resueltas y la salida completa: se esperan 322 tests y 2015 aserciones, sin incidencias nuevas respecto al baseline conocido. El marcador `RELEASE CANDIDATE CHECK PASSED` debe aparecer y el comando debe salir con código cero. Verificar además la matriz CI PHP 8.5/8.6 con OFW 9.12.1 en el mismo SHA. Revisar el archivo de distribución y los metadatos de los informes; no subir logs con datos sensibles. No ignorar fallos de auditoría o plataforma.

## S08.3 — Publicación

Solo después de validar la candidata, crear el tag `v2.1.0` sobre el SHA comprobado y publicar GitHub Release con notas y enlace de migración. El mantenedor realiza estas operaciones. No mover un tag ya publicado. Comprobar la sincronización en [Packagist](https://packagist.org/packages/osumionline/plugin-websocket). Una release de GitHub no demuestra por sí sola disponibilidad en Composer.

## S08.4 — Instalación publicada y cierre

Con el tag local actualizado y el SHA de candidata previamente verificado:

```bash
set -o pipefail
bash scripts/check-release.sh published <SHA_CANDIDATA> \
  /opt/plesk/php/8.6/bin/php \
  /opt/psa/var/modules/composer/composer.phar \
  2>&1 | tee ~/plugin-websocket-2.1.0-published.log
```

Sustituir `<SHA_CANDIDATA>` por el SHA completo verificado en S08.2. El script instala exactamente 2.1.0 en un consumidor temporal desde los repositorios normales de Composer, comprueba requisitos y auditoría sin dev, referencia instalada, versión y autoload. Debe terminar con `PUBLISHED RELEASE CHECK PASSED` y código cero. No usar un repositorio path/VCS local para simular una publicación. Si falla, diagnosticar sin modificar el tag publicado.

Registrar en el [plan](development-plan-extensions.md) la fecha efectiva, tag, SHA, enlaces de release y Packagist, resultados de candidata/CI/instalación y limitaciones. Comunicar el contrato definitivo a Void Universe. La lista histórica de 2.0.0 se conserva en [release-checklist.md](release-checklist.md).
