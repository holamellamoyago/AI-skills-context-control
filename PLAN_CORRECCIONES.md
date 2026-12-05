# Plan: corrección de errores del plugin Skill Sync (GLPI 12.0.3)

Fecha de creación: 2026-12-05

## Origen de este plan

Revisado el servidor GLPI en `http://localhost:10012` (contenedor Docker `glpi`,
imagen `glpi/glpi:latest`, GLPI `12.0.3`) y el log
`/var/glpi/logs/php-errors.log` (volumen `glpi_glpi_data`, 355 líneas hasta
2026-12-05 13:43).

Plugin activo en BD: `skillsync` v0.1.0, con 1 repositorio, 3 skills,
3 versiones y 5 instalaciones de prueba.

## Contexto de despliegue (importante)

- El código fuente vive en este repo: `C:\Users\Yago\AI-skills-context-control`.
- El contenedor `glpi` **no** monta el plugin: sirve una **copia** en
  `/var/www/glpi/plugins/skillsync`. Un `docker inspect` solo muestra el
  volumen `glpi_glpi_data` → `/var/glpi`.
- Consecuencia: editar el repo **no** cambia lo que ejecuta GLPI. Cada cambio
  necesita desplegarse (bind mount o copia) y limpiar caché.
- Caché de compilación Twig en `/var/glpi/files/_cache/12.0.3-*-production`.

## Hallazgos del log

Clasificación de los 17 errores/avisos del `php-errors.log`. Muchos ya están
resueltos o vienen de scripts de prueba sueltos en `/tmp`, no del plugin en
producción.

| # | Log | Error | Estado |
|---|-----|-------|--------|
| A | 22:05 | `Profile::$rightname must be string` | Resuelto (código ya tipado) |
| B | 22:14 | `Repository::$dohistory` static / redeclare | Resuelto |
| C | 22:15 | `Repository::$rightname must be string` | Resuelto |
| D | 22:15–13:43 | `Duplicate key 86 (Child entities)` en `Repository` | **VIVO** |
| E | 22:20 | `Error while running command findNamespace` | Ruido de consola |
| F | 22:24 | `Class "QuerySubQuery" not found` | Script de prueba `/tmp` |
| G | 22:32 | `Html::entities_deep()` indefinido en `SkillVersion` | Resuelto (ya no aparece) |
| H | 22:39 | `ASSERTION FAILED: Assignment tab` | Script de prueba `/tmp` |
| I | 22:40 | `glpiactiveentities_string` / `entities` undefined | Script de prueba sin sesión |
| J | 22:40 | `getContainer() on null` (TemplateRenderer) | Script de prueba fuera de request |
| K | 22:57 | `GitReader::scanRepository()` indefinido | Script de prueba `/tmp` |
| L | 22:58 | `syncRepository` recibe `int` | Script de prueba `/tmp` |
| M | 23:07 | `Plugin::getWebDir()` indefinido en `Menu` | Resuelto (URL reescrita) |
| N | 12:35 | `Session::loadCronSession()` indefinido | Script de prueba `/tmp` |
| O | 13:05 | SQL `Unknown column glpi_groups.is_deleted` (`Stats`) | Resuelto en commit posterior (`7469d78`) |
| P | 12:30–13:43 | `Duplicate key 86 (Child entities)` en `Skill` | **VIVO** |
| Q | 13:43 | `Html::entities_deep()` indefinido en `Skill` | **VIVO** |

**Errores reales que hay que corregir ahora**

1. **`Html::entities_deep()` no existe en GLPI 12.** Rompe con error fatal la
   ficha de skill y el formulario de repositorio. 7 usos: `src/Skill.php:115,122,129,134`
   y `src/Repository.php:260,277,284`. Sustituto oficial en GLPI 12:
   `htmlescape()` (helper global en `src/autoload/misc-functions.php:103`).
2. **Opción de búsqueda duplicada id `86` ("Child entities").** `CommonDBTM::rawSearchOptions()`
   ya añade la id 86 cuando la tabla tiene `is_recursive`
   (`src/CommonDBTM.php:4010`), y el plugin la vuelve a declarar en
   `src/Skill.php:206` y `src/Repository.php:360`. Hay que eliminar la copia
   del plugin.
3. **Verificar estadísticas por grupo** (`Stats::getInstallsByGroup`): el error
   SQL parece corregido, pero hay que confirmarlo contra la BD real (la tabla
   `glpi_groups` no tiene columna `is_deleted`).

**Ruido a limpiar (no bloquea)**: los scripts `/tmp/verify_p5.php`,
`/tmp/verify_p6.php`, `/tmp/test_p7.php`, `/tmp/p8_seed.php` generan trazas en
los logs y no deben quedar en el servidor.

## Modelo recomendado

- **Recomendado por defecto:** `deepseek/deepseek-v4-pro`
  (razonamiento, SQL y verificación; pasos con riesgo).
- **Tareas mecánicas / verificables 1:1:** `deepseek/deepseek-v4.1-flash`.
- Si se quiere un único modelo para todo el plan: `deepseek/deepseek-v4-pro`.

## Reglas de sesión

- Al terminar cada punto: marcar `[x]` con el hash del commit y comprobar el
  criterio de hecho.
- Continuar solo si el punto es del mismo modelo que la sesión (o Flash para
  mecánicos) y no se han hecho 5 puntos en la sesión. Si no, parar y pedir
  `/clear` + `/model <modelo>` + el prompt del siguiente punto.
- Sin `push` hasta decidirlo con la rama. Nunca push a la rama base.
- No tocar el núcleo de GLPI ni otros plugins.

## Puntos

### [x] P0 · Preparar despliegue y verificación
- **Modelo:** `deepseek/deepseek-v4.1-flash`.
- **Archivos:** `scripts/deploy.ps1` (nuevo) o bind mount en
  `C:\Users\Yago\glpi-docker\docker-compose.yml`.
- **Pasos:** montar el repo en `/var/www/glpi/plugins/skillsync` (bind mount)
  **o** script que copie el plugin (excluyendo `.git`, `.idea`) con `docker cp`
  y borre `/var/glpi/files/_cache/*`. Dejar un comando único de despliegue.
- **Criterio de hecho:** un cambio de prueba en el host aparece en el contenedor
  tras ejecutar el despliegue y GLPI recarga sin error de caché.
- **Commit:** `chore: dev deploy script for skillsync plugin` → `339fcfd`
- **Estado:** Hecho. `scripts/deploy.ps1` copia el plugin (sin `.git`/`.idea`)
  con `docker cp`, restaura propietario `www-data` y limpia
  `/var/glpi/files/_cache/*`. Verificado: archivo de prueba aparece en el
  contenedor, `http://localhost:10012` responde 200, caché regenerada y
  `php-errors.log` sin líneas nuevas.

### [x] P1 · Sustituir `Html::entities_deep()` por `htmlescape()`
- **Modelo:** `deepseek/deepseek-v4.1-flash`.
- **Archivos:** `src/Skill.php`, `src/Repository.php`.
- **Pasos:** reemplazar los 7 usos por `htmlescape(...)` (mismo escapado a
  entidades HTML). No cambiar la lógica de `nl2br`.
- **Criterio de hecho:** `rg "entities_deep"` no devuelve nada; abrir
  «Mis skills» → ficha de una skill y el formulario de repositorio cargan sin
  fatal; el log deja de mostrar `Call to undefined method Html::entities_deep`.
- **Commit:** `fix: use htmlescape instead of removed Html::entities_deep` → `a1d87b6`
- **Estado:** Hecho. 7 usos sustituidos por `htmlescape()`. Desplegado y
  verificado en GLPI: skill list, repository list, ficha de skill (`id=23`) y
  formulario de repositorio (`id=15`) devuelven HTTP 200 sin fatal; el log ya no
  registra `entities_deep` (último 13:58, previo al fix). Las únicas entradas
  nuevas son los avisos `Duplicate key 86` (objetivo de P2).

### [x] P2 · Quitar opciones de búsqueda duplicadas (id 86)
- **Modelo:** `deepseek/deepseek-v4.1-flash`.
- **Archivos:** `src/Skill.php`, `src/Repository.php`.
- **Pasos:** eliminar del `rawSearchOptions()` el bloque `'id' => '86'`
  (`is_recursive`). La opción la aporta `CommonDBTM` automáticamente.
  Mantener `id 80` (entidad), `19` y `121` si no generan duplicado.
- **Criterio de hecho:** abrir la búsqueda de Skills y de Repositorios sin el
  aviso `Duplicate key 86 ... in search options`; el filtro «Child entities»
  sigue disponible.
- **Commit:** `fix: avoid duplicated child-entities search option` → `cccfefa`
- **Estado:** Hecho. Bloque `'id' => '86'` eliminado en ambos
  `rawSearchOptions()`; se conservan `80`, `19` y `121`. Desplegado y verificado
  vía `SearchOption::getOptionsForItemtype()` (misma ruta que usa el buscador):
  0 avisos `Duplicate key 86` en `Skill` y `Repository`, y `id 86 => Child
  entities` sigue disponible (aportado por `CommonDBTM`). `php-errors.log` sin
  entradas nuevas (último aviso 13:59:25, previo al fix).

### [x] P3 · Verificar estadísticas por grupo
- **Modelo:** `deepseek/deepseek-v4-pro`.
- **Archivos:** `src/Stats.php` (solo si falla).
- **Pasos:** ejecutar `Stats::getInstallsByGroup()` contra la BD real
  (`glpi_groups` no tiene `is_deleted`); abrir el dashboard de GLPI con las
  tarjetas de Skill Sync. Confirmar que la versión actual (posterior a
  `7469d78`) ya no referencia `glpi_groups.is_deleted`. Si reaparece, corregir
  el `LEFT JOIN`/`WHERE`.
- **Criterio de hecho:** el dashboard renderiza «instalaciones por grupo» sin
  error SQL y sin entradas nuevas en `php-errors.log`.
- **Commit:** `fix: verify group statistics query` (solo si hay cambio)
- **Estado:** Hecho. `glpi_groups` no tiene columna `is_deleted` (confirmado en
  la BD). `src/Stats.php` ya no la referencia: el `LEFT JOIN` a
  `glpi_groups_users`/`glpi_groups` no añade filtro `is_deleted`; solo se filtra
  por `is_deleted` en skills/users. Verificado:
  - `Stats::getInstallsByGroup()` devuelve datos reales (No group 2,
    Engineering 2, Support 1); el resto de tarjetas también responde.
  - Dashboard `plugin_skillsync_usage` renderizado vía `POST /Dashboard/Cards`
    autenticado como `glpi` (Super-Admin): HTTP 200, sin «Error rendering card»
    ni «empty card», datos de grupo presentes en el gráfico.
  - `php-errors.log`: último error SQL de `Stats` es de 13:05 (previo al fix);
    no hay entradas nuevas tras 13:59:25 durante la verificación.
  - Datos de prueba del dashboard temporal (id 5) eliminados.
  Sin cambios en `src/Stats.php`; no se requiere commit.

### [x] P4 · Comprobar declaraciones de propiedades y ciclo install/uninstall
- **Modelo:** `deepseek/deepseek-v4-pro`.
- **Archivos:** `src/Profile.php`, `src/Repository.php`, `src/Skill.php`,
  `setup.php`, `hook.php` (revisión; cambios solo si falla).
- **Pasos:** contrastar `$rightname`/`$dohistory` con las clases padre de GLPI
  12; desinstalar, instalar y activar el plugin desde Configuración → Plugins
  en el GLPI local. Revisar que los derechos y tablas se recrean.
- **Criterio de hecho:** install/uninstall limpio, sin errores de compilación
  ni avisos de propiedades; derechos `plugin_skillsync_*` presentes.
- **Commit:** `fix: verify property declarations and install cycle` (si hay cambio)
- **Estado:** Hecho, sin cambios de código. Contraste con las clases padre de
  GLPI 12:
  - `$rightname`: el plugin declara `public static string $rightname = …`
    (Profile → `'profile'`, Repository/Skill/Assignment/SkillVersion →
    `Profile::RIGHT_*`). La base `CommonGLPI` declara
    `public static string $rightname = '';` (CommonGLPI.php:109) y el `Profile`
    núcleo `public static string $rightname = 'profile';` (Profile.php:110).
    Tipos y visibilidad coinciden.
  - `$dohistory`: el plugin declara `public bool $dohistory = true;`. La base
    `CommonDBTM` declara `public bool $dohistory = false;` (CommonDBTM.php:108).
    Tipo coincidente.
  Ciclo ejecutado con la CLI equivalente a Configuración → Plugins
  (`plugin:deactivate` → `plugin:uninstall` → `plugin:install` →
  `plugin:activate`, mismos hooks `plugin_skillsync_install/uninstall`):
  - Tras uninstall: 0 tablas `glpi_plugin_skillsync_*` y 0 derechos; estado
    `NOTINSTALLED` (2).
  - Tras install+activate: 5 tablas recreadas, 4 derechos
    (`plugin_skillsync_repository`, `plugin_skillsync_skill`,
    `plugin_skillsync_assignment`, `plugin_skillsync_approve`), cron
    `ScanRepositories` registrado, estado `ACTIVATED` (1). Super-Admin con
    defaults (repository=31, skill=19, assignment=31, approve=3).
  - `php-errors.log` sin entradas nuevas (sigue en 494 líneas). Sin commit.

### [x] P5 · Pruebas de regresión y limpieza de ruido
- **Modelo:** `deepseek/deepseek-v4.1-flash`.
- **Archivos:** `/tmp/verify_*.php`, `/tmp/test_*.php`, `/tmp/p8_seed.php`
  (borrar en el contenedor); `docs/` si conviene dejar el checklist.
- **Pasos:** recorrer «Mis skills», ficha de skill, repositorio, búsqueda,
  dashboard, página «Mis skills» y el botón «Actualizar»; confirmar que el
  `access-errors.log` de `myskills.php` corresponde solo a usuarios sin
  derecho `UPDATE` (comportamiento esperado). Vaciar los scripts de prueba de
  `/tmp` y revisar que el log no reciba errores nuevos del plugin.
- **Criterio de hecho:** checklist en verde y `php-errors.log` sin entradas
  nuevas de `skillsync` salvo las esperadas por permisos.
- **Commit:** `test: regression checklist and log cleanup` → `3ab0404`.
- **Estado:** Hecho, sin cambios de código ni despliegue. Datos de prueba
  sembrados temporalmente (repo `p5-test-repo`, 2 skills, 2 versiones
  aprobadas, asignaciones a Technician/Super-Admin e instalaciones) y
  eliminados al final (tablas del plugin a 0 y dashboard temporal borrado).
  Checklist:
  - [x] «Mis skills» super-admin: HTTP 200, muestra Skill Beta, botón
    «Refresh» y estado «Up to date».
  - [x] «Mis skills» técnico: HTTP 200, muestra Skill Alpha y «Update
    available» (sin botón Refresh por falta de UPDATE).
  - [x] Ficha de skill (`skill.form.php?id=1`): HTTP 200, sin
    `entities_deep` ni fatal.
  - [x] Lista/búsqueda de skills (`skill.php`): HTTP 200, sin aviso
    `Duplicate key 86`; «Child entities» sigue disponible.
  - [x] Repositorio: lista, formulario (`repository.form.php?id=2`) y alta
    (`repository.form.php`) HTTP 200.
  - [x] Dashboard: `POST /Dashboard/Cards` HTTP 200 con las 5 tarjetas y datos
    reales (2 instalaciones, 2 usuarios, desglose por skill/grupo/versión).
  - [x] Botón «Actualizar»: super-admin `POST refresh_repos=1` → 302 y mensaje
    «Scanned 1 repository(ies); 0 new pending version(s) created.»; técnico sin
    UPDATE → 403.
  - [x] `access-errors.log`: solo entradas de `myskills.php` para usuarios sin
    UPDATE (user 3 y user 4), ambas con «missing the 2 (UPDATE) right».
  - [x] `/tmp` limpio (solo `pear`): eliminados `p8_seed.php`, `test_p7.php`,
    `test_skillsync_p6_*`, scripts `p5_*` y clones temporales.
  - [x] `php-errors.log`: 494 líneas, 0 entradas nuevas tras 13:59:25; sin
    errores nuevos de `skillsync`.

### [x] P6 · Commit final y actualización de documentación
- **Modelo:** `deepseek/deepseek-v4.1-flash`.
- **Archivos:** `PLAN_CORRECCIONES.md`, `README.md`/`docs/` si aplica.
- **Pasos:** marcar los puntos con su hash; anotar el modelo de despliegue
  (bind mount o script) en el README; dejar constancia de que no se hace push.
- **Criterio de hecho:** plan con todos los `[x]` y README con el comando de
  despliegue.
- **Commit:** `docs: fixes plan status and deploy instructions` (hash pendiente)
- **Estado:** Hecho. Todos los puntos P0–P6 marcados con `[x]` y su hash.
  `README.md` documenta el despliegue de desarrollo con `scripts/deploy.ps1`
  (copiar plugin sin `.git`/`.idea` con `docker cp`, `chown www-data` y limpiar
  la caché Twig). **No se hace `push`**: los commits quedan solo en la rama
  local `feat/skillsync` hasta decidirlo con la rama; nunca se hace `push` a la
  rama base.

## Verificación rápida (referencia)

- Copiar el log y revisarlo:
  `docker cp glpi:/var/glpi/logs/php-errors.log .`
- Comprobar que no quedan usos:
  `rg "entities_deep|Duplicate key"`.
- Ver estado del plugin:
  `docker exec glpi-db mysql -uglpi -pglpi glpi -e "SELECT state,version FROM glpi_plugins WHERE directory='skillsync';"`

## Cierre

- Sin push hasta decidirlo con la rama; nunca push a la rama base.
- Los errores B–C, G, M y O parecen ya resueltos por commits posteriores; se
  verifican en P4/P3 y no requieren reescritura.
