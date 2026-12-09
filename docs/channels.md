# Canales y suscripciones

## Alcance del bloque 5.1

Los canales son agrupaciones en memoria de conexiones WebSocket dentro de un único proceso. No representan usuarios, permisos, grupos persistentes ni entidades del dominio. Cada socket puede pertenecer a varios canales; dos sockets del mismo usuario pueden tener suscripciones distintas. Los canales se crean al añadir el primer miembro y se eliminan al retirar el último. Las suscripciones no sobreviven a la desconexión o al reinicio.

Los nombres son sensibles a mayúsculas y minúsculas, tienen entre 1 y 128 caracteres ASCII, comienzan con una letra y después admiten letras, números, punto, guion, guion bajo y dos puntos. Ejemplos: `room:12`, `account:45`. No se normalizan ni se interpretan comodines, espacios o jerarquías. Los nombres inválidos lanzan `InvalidArgumentException` con un mensaje genérico.

## API de pertenencia

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

// Dentro de un componente cuyo permiso de negocio ya ha comprobado la aplicación:
OWebsocket::joinChannel('room:12');
OWebsocket::joinChannel('account:45');
OWebsocket::getConnectionChannels(); // ['room:12', 'account:45']
OWebsocket::leaveChannel('room:12');
OWebsocket::removeConnectionFromAllChannels();
```

| Método | Resultado |
|---|---|
| `joinChannel(string $channel, int|string|null $connection_id = null): bool` | true si crea una suscripción nueva; false si no existe el socket, está repetida o el servidor se está deteniendo |
| `leaveChannel(string $channel, int|string|null $connection_id = null): bool` | true si retira una suscripción existente |
| `getChannelConnections(string $channel): array` | Lista de IDs de conexiones del canal en orden de alta; vacía si no existe |
| `getConnectionChannels(int|string|null $connection_id = null): array` | Lista de canales del socket en orden de alta; vacía si no existe el socket |
| `removeConnectionFromAllChannels(int|string|null $connection_id = null): int` | Número de suscripciones retiradas, cero si no existe el socket |

El parámetro opcional de conexión selecciona el contexto actual cuando es null; un ID explícito selecciona ese socket actualmente registrado sin cambiar el contexto de la llamada. En timers y hooks no hay contexto implícito, por lo que se requiere un ID explícito para estas operaciones. No utilizar un ID antiguo guardado como si fuera una identidad estable: el transporte puede reutilizar IDs. Las listas son snapshots para inspección interna, no permisos ni destinatarios seguros para enviar posteriormente.

## Ciclo de vida y seguridad

Se utiliza la identidad del objeto de conexión en los índices internos. Cada pertenencia es única, con índice inverso para que la limpieza no tenga que recorrer todos los canales. Un cierre tardío de un socket anterior no elimina las pertenencias de un socket nuevo con el mismo ID. El registro se limpia en todas las rutas de retirada lógica, incluidos cierres normales, errores, revocaciones, timeouts, parada y reinicio. Se retiran todas las pertenencias afectadas antes de entregar las notificaciones de retirada. Se limpian también al asociar por primera vez una identidad, cambiar de usuario o cambiar de token (aunque sea el mismo usuario); una actualización de metadata o reautenticación con la misma identidad y token no elimina las suscripciones. Un intento de login fallido no cambia la asociación previa. Una validación fallida posterior tampoco revoca automáticamente la pertenencia; no debe interpretarse como autorización vigente.

La aplicación debe comprobar los permisos antes de cada alta. Las operaciones de registro son primitivas de servidor de confianza; no validan tokens ni permisos y permiten sockets anónimos si la aplicación decide asociarlos. No se registra ninguna acción pública `join` o `leave`, ni se expone el listado de miembros a clientes. No usar nombres que contengan secretos. No hay envío a canales en este bloque; no usar `getChannelConnections()` junto con envíos públicos como sustituto de la autorización. El bloque 5.2 implementará la autorización y entrega protegida, con revalidación de credenciales, pertenencia y permisos de la aplicación, deduplicación y aislamiento de fallos.

Los índices son locales, sin persistencia, SQL, polling ni timers nuevos. No hay un límite adicional de suscripciones en este bloque: el código de aplicación debe acotar sus altas, especialmente si sus decisiones dependen de datos recibidos. `getDiagnostics()` incluye `channels` (canales no vacíos) y `channel_memberships` (suscripciones totales), sin nombres ni IDs. El formato de `getDebugInfo()` se conserva.
