# Migración desde 1.0.1

Esta guía describe la actualización del plugin a la versión 2.0.0. Se compara el código con el [tag v1.0.1](https://github.com/osumionline/plugin-websocket/tree/v1.0.1) (commit `48864613c0f3cd12f7a1da45e50f75825b199b1a`). Aunque se conservan las firmas de los métodos originales, existen cambios incompatibles de plataforma, configuración y comportamiento. No actualizar automáticamente una instalación existente sin revisar estos puntos.

Para actualizar una instalación ya en 2.0.0 a las extensiones posteriores, consultar [migración desde 2.0.0](migration-from-2.0.0.md). Esta guía histórica conserva los pasos de la versión mayor.

## 1. Requisitos y preparación

| Requisito | 1.0.1 | 2.0.0 |
|---|---|---|
| PHP | >= 8.2 | >= 8.5 |
| Osumi Framework | ^9.0 | ^9.12.1 |
| Ratchet | ^0.4.4 | ^0.4.4 |
| Dependencias directas adicionales | — | RFC6455 ^0.3.1, React Event Loop ^1.2, React Socket ^1.9, Symfony Routing ^6.4 |

PHP 8.5 y 8.6 están cubiertos por CI con OFW 9.12.1. No se declara todavía compatibilidad Composer con OFW 10 estable; consultar [compatibility.md](compatibility.md). Para señales de parada en Linux se necesita `pcntl` en PHP CLI. No se exige instalar una extensión de event loop distinta ni un broker.

Antes de actualizar:

1. Conservar una revisión desplegable de la aplicación, configuración y `composer.lock`, y hacer las copias de seguridad necesarias de sus datos. Trabajar en staging, con credenciales distintas de producción.
2. Comprobar `php -v`, `composer --version`, `composer show osumionline/framework` y `composer check-platform-reqs`. En Plesk, comprobar el ejecutable CLI real; el PHP de FPM y los alias de shell no determinan el de un servicio systemd.
3. Actualizar primero PHP y OFW según sus propias guías, revisando los cambios de sus versiones. Cuando `v2.0.0` esté disponible en Packagist, ejecutar `composer require osumionline/plugin-websocket:^2.0` en staging y revisar el diff de `composer.lock`. No usar `--ignore-platform-reqs` ni modificar `vendor/` para forzar la instalación.
4. Aplicar los cambios de esta guía y ejecutar tests de aplicación y de integración. Desplegar únicamente el conjunto validado, con una parada y arranque del proceso CLI; el proceso existente no recarga clases ni configuración al modificar los archivos.

## 2. Configuración de red y admisión

El servidor antiguo delegaba el routing a `Ratchet\App` con Origin wildcard. Ahora `host` es el nombre esperado por el routing y `bind_address` determina explícitamente la escucha TCP (loopback por defecto). `allowed_origins: []` deniega todos los orígenes y `allow_missing_origin: false` deniega su ausencia. Sin configuración nueva, los navegadores que antes conectaban recibirán un rechazo.

Ejemplo de configuración anterior:

```json
{"host":"localhost","port":8080,"path":"/ws"}
```

Configuración de sustitución (dentro de `plugins.websocket`):

```json
{
  "host": "localhost",
  "bind_address": "127.0.0.1",
  "port": 8080,
  "path": "/ws",
  "allowed_origins": ["https://app.example.test"],
  "allow_missing_origin": false,
  "debug": false,
  "handle_signals": true
}
```

Usar el Origin de la página cliente (esquema, host y puerto), no la URL WSS. Mantener el puerto interno fuera de Internet y terminar TLS en el proxy. Si se usa el wildcard `['*']`, será una decisión explícita y solo acepta orígenes HTTP(S) válidos, no `null`, cabeceras malformadas o ausentes. No sustituir el Origin recibido por uno autorizado en el proxy. Los clientes no navegador sin Origin necesitan una política explícita; Origin nunca sustituye la autenticación.

Los nuevos valores por defecto limitan a 512 TCP, 256 WebSocket y 32 pendientes de primera validación. El handshake tiene 10 s y la primera validación 30 s. Un cliente anónimo que antes permanecía conectado indefinidamente debe autenticarse a tiempo o ajustarse conscientemente a una política de anonimato de la aplicación. Tras una primera validación exitosa no se reactiva automáticamente el plazo. El heartbeat utiliza ping/pong (30 s de intervalo, 60 s de plazo de respuesta); los navegadores gestionan los pong de protocolo. Los clientes propios deben hacerlo también.

La entrada tiene límites por defecto de 64 KiB por mensaje, 20 mensajes/s, 100 tramas/s, 128 fragmentos por mensaje y profundidad JSON 64. Son políticas por conexión y proceso según el caso, no cuotas por IP. Las violaciones de tamaño/frecuencia pueden cerrar el socket. Ajustar límites mediante pruebas de carga representativas, no desactivar protecciones indiscriminadamente. Véanse [configuration.md](configuration.md), [origin-policy.md](origin-policy.md) e [inbound-limits.md](inbound-limits.md).

## 3. Autenticación por conexión

Antes el token y los metadatos de un usuario estaban compartidos por todas sus conexiones: otra asociación podía sustituir el token que usaban las anteriores. Ahora cada socket conserva su propia credencial y claims. La identidad devuelta por el validador debe coincidir con la identidad asociada para revalidar. Los cambios de identidad requieren una autenticación explícita. Los metadatos actualizados por validación sustituyen los claims locales anteriores; no confiar en permisos históricos.

El patrón anterior de login podía ser `validateToken($token)` seguido de `setUserData(...)`. Para el nuevo login, preferir una sola operación:

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

// Dentro de un componente de login registrado como acción pública.
$token = $request->getParamString('token', '') ?? '';
return OWebsocket::authenticate($token)
    ? '{"status":"ok"}'
    : '{"status":"error","error":"unauthorized"}';
```

El validador configurado con `setValidateMethod()` conserva la firma `function (string $token): ?array`. Debe devolver null si no autoriza, o un array con `id` entero o string no vacío y los claims de esa sesión. No necesita devolver el token. Se ejecuta sin contexto implícito de conexión; no consultar `getUserData()` para determinar qué token se está validando, ni mutar la conexión desde el validador. Las excepciones se tratan como denegación. Una acción protegida comprueba credenciales una vez al inicio, en vez de las dos validaciones antiguas; revisar cualquier efecto lateral que dependiera de ellas.

`setUserData()` sigue disponible como asociación de confianza, pero no acredita por sí sola una validación exitosa ni cancela el plazo de autenticación. `hasUserData()` indica asociación, no autenticación. Una llamada fallida a `authenticate()` no elimina automáticamente una asociación anterior; si el cliente debe cerrar sesión, aplicar revocación explícita. No usar `getUserData()` como prueba de permiso sin una validación vigente.

`getUserData()` sin argumentos devuelve los datos de la conexión actual, incluido su token, para uso interno. `getUserData($id)` con ID explícito devuelve una vista agregada histórica **sin token**; incluso si se trata del mismo usuario, no es la vista de sesión. Actualizar cualquier código que dependa de obtener el token mediante un ID de usuario. No enviar a clientes ni registrar indiscriminadamente el resultado de ninguno de estos métodos.

## 4. Revocación y envíos

`clearUserData()` conserva su alcance de usuario completo: elimina todas sus asociaciones y solicita el cierre de sus sockets locales. Para cerrar solo el dispositivo actual, obtener su ID con `getCurrentConnectionId()` y usar `revokeConnection($id)` si no es null. Para todos los dispositivos que comparten una credencial, `revokeSession($userId, $token)`; para todos los sockets de una cuenta, `revokeUser($userId)`. Si se quiere impedir reconexión con una credencial revocada, invalidarla primero en el almacenamiento autoritativo de la aplicación; cerrar un socket no invalida un token por sí mismo.

| Método | Comportamiento que revisar |
|---|---|
| `send()` | Sigue siendo público; no usar para información sensible sin control de acceso. |
| `sendToUser()` | Ahora revalida cada destinatario; no envía a asociaciones con token inválido. |
| `broadcast()` | Incluye anónimos; solo información pública. |
| `broadcastAuthenticated()` | Ahora requiere validación efectiva por socket, no solo token no vacío. |
| `sendAuthenticated()` | Nueva alternativa de envío a la conexión actual con validación fresca. |
| `sendToChannel()` / `sendToChannels()` | Nuevos envíos protegidos, requieren política de canal y credenciales vigentes. |

Los callbacks de timer, logger, validación y ciclo de vida no tienen un socket actual implícito. El contexto del dispatcher se restaura al terminar. No depender del último ID procesado para emitir mensajes fuera de un componente. No manipular manualmente `setCurrentConnectionId()` para enviar a otros sockets. Usar envíos dirigidos y, para expulsar una conexión, `revokeConnection()` en vez de `removeConnection()` (retirada lógica). Los envíos no confirman recepción por el navegador. Véanse [api.md](api.md) y [channels.md](channels.md).

## 5. Contrato JSON, componentes y diagnóstico

- La raíz y `data` deben ser objetos JSON; ahora `data: []` se rechaza incluso vacío. En PHP usar `(object) []` para construir datos vacíos; en JS, `{}`. Las listas anidadas en `data` siguen siendo válidas, pero las claves directas que se convierten en índices enteros de PHP no están admitidas por `ORequest`. Respetar profundidad y límites de entrada. Consultar [message-format.md](message-format.md).
- Se mantiene `OWebsocketAction::register()` y el contrato de un renderer que devuelve un string JSON válido. La petición `ORequest` es sintética (`WS`), no una petición HTTP autenticada por los middlewares REST. No asumir que las cabeceras o cookies de HTTP están presentes. Los namespaces reales siguen siendo `Osumi\OsumiFramework\Plugins\OWebsocket` y `Osumi\OsumiFramework\Plugins\OWebsocketAction`; los imports con un nivel `OWebsocket` adicional eran errores de la documentación antigua, no un cambio de namespace.
- `getDebugInfo()` ya no expone tokens ni metadatos de usuarios. Revisar cualquier panel que dependiera del mapa antiguo. Preferir `getDiagnostics()` para contadores agregados; proteger ambos mediante autorización de aplicación. Los logs ahora contienen eventos saneados y no payloads ni excepciones originales; adaptar parsers de mensajes de consola al callback `setLogger()` si se necesita observabilidad estructurada. Véase [logging.md](logging.md).

## 6. Comprobaciones antes de cambiar producción

Probar conexiones desde todos los orígenes reales, rechazo de orígenes ajenos y ausentes, login y acciones protegidas, dos sesiones independientes de una cuenta, expiración y revocación selectiva, mensajes inválidos, cuotas, heartbeat, notificaciones y reconexión con recuperación de estado. Confirmar que no se filtran tokens y que los contadores regresan a su valor esperado al desconectar. Comprobar también parada y reinicio del servicio y que la versión anterior es recuperable.

Para revertir, detener el nuevo proceso, restaurar la revisión de aplicación/configuración/lock compatible con la versión anterior y reinstalar sus dependencias en un directorio de despliegue coherente. Restaurar los ajustes de proxy solo si es necesario y comprobar el handshake antes de reabrir tráfico. No mantener dos procesos escuchando el mismo puerto. No revertir datos de negocio automáticamente: coordinar cualquier migración de base de datos de la aplicación con su estrategia de rollback. Los clientes deben volver a conectarse y autenticarse después de un reinicio.

Véase [deployment.md](deployment.md) para una configuración de servicio independiente con systemd y Nginx.
