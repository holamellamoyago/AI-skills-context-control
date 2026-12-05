# Plan: plugin GLPI «Skill Sync»

Fecha de creación: 2026-12-04

## Objetivo y alcance

Plugin de GLPI 12 que sincroniza skills de Claude Code entre compañeros según su perfil, grupo y entidad.

- **Fase 1 (este plan):** repositorio Git externo, catálogo de skills, aprobación, asignación, endpoint «mis skills», CLI de sincronización y botón «Actualizar» en GLPI.
- **Fase 2:** estadísticas de uso (P11).
- **Fase 3 (fuera de este plan):** planes y chats. Se redactan aparte si la Fase 1 funciona. Los chats serían un producto aparte (tiempo real, historial, permisos).

### Qué no cambia

- No se toca el núcleo de GLPI ni otros plugins.
- Nada se ejecuta ni se instala en el equipo del usuario sin que él lance la sincronización.
- Sin soporte de GLPI 10 ni 11.

## Decisiones tomadas

- 2026-12-04 · Las skills viven en un **repo Git externo**. El plugin guarda en BD el catálogo, la versión (commit/tag) y el hash, no el contenido como fuente de verdad.
- 2026-12-04 · La asignación se configura por **perfil, grupo y entidad**, con una interfaz parecida a la pestaña «Autorizaciones» de un usuario (lista de asignaciones con perfil + entidad + recursiva).
- 2026-12-04 · El cliente es un **CLI que consulta la API** con token de usuario, más un **botón «Actualizar»** en la interfaz de GLPI.
- 2026-12-04 · Solo **GLPI 12**. Desarrollo en `~/podman/glpi12-xdebug/glpi/plugins/skillsync` (enlazado a este repo).
- 2026-12-04 · Nombre de trabajo del plugin: `skillsync` (renombrable en P3 antes de crear nada).

## Principios y límites

- **Una skill es código/instrucciones que se ejecutan en la máquina del compañero.** Solo se distribuye lo aprobado, y se aprueba un commit concreto (hash), no una rama.
- Un usuario con permiso de edición del repo no puede publicar a otros sin aprobación de alguien con el derecho «Aprobar skills».
- El cliente verifica el hash de cada skill descargada y rechaza si no coincide con el catálogo.
- El CLI solo escribe dentro de `~/.claude/skills/` (carpeta de skills sincronizadas) y nunca sobrescribe skills locales propias.
- Derechos de GLPI propios (`plugin_skillsync_repository`, `_skill`, `_assignment`, `_approve`), asignables por perfil.
- El token de acceso al repo (si es privado) se guarda cifrado con `GLPIKey`, nunca en claro ni en logs.
- Recomendaciones oficiales de Claude Code sobre planes y subagentes: **no consultadas** en esta redacción (los subagentes están prohibidos por CLAUDE.md). No presentar como verificadas.

## Estado

- [x] P1 · Revisar convenciones de plugins en GLPI 12 · modelo: sonnet · commit: `0da8d44`
- [x] P2 · Diseño de modelo de datos, derechos y API · modelo: opus · deps: P1 · commit: `8011e50`
- [x] P3 · Esqueleto del plugin e instalación de tablas · modelo: sonnet · deps: P2 · commit: `1327564`
- [x] P4 · Itemtypes Repositorio y Skill (catálogo) · modelo: sonnet · deps: P3 · commit: `ff64fbd`
- [x] P5 · Lector del repo Git y escaneo de skills · modelo: sonnet · deps: P4 · commit: `1f0916a`
- [x] P6 · Aprobación por versión y verificación de hash · modelo: opus · deps: P5 · commit: `d50fe18`
- [x] P7 · Asignaciones perfil/grupo/entidad (UI tipo Autorizaciones) · modelo: sonnet · deps: P4 · commit: `3cb7764`
- [x] P8 · Endpoint «mis skills» y tokens · modelo: sonnet · deps: P6, P7 · commit: `9f5d885`
- [x] P9 · CLI de sincronización · modelo: sonnet · deps: P8 · commit: `171a7c4`
- [x] P10 · Botón «Actualizar» y vista «Mis skills» en GLPI · modelo: sonnet · deps: P8 · commit: `4cfd468`
- [x] P11 · Estadísticas de uso (Fase 2) · modelo: sonnet · deps: P9 · commit: `7469d78`
- [x] P12 · Traducciones y documentación · modelo: haiku · deps: P10 · commit: `d503199`

## Al terminar cada punto

Marcar `[x]` con el hash del commit y comprobar el criterio de hecho. Seguir solo con el siguiente punto si es del mismo modelo que la sesión, o Haiku (subagente) cuando la sesión es Sonnet/Opus, y no se han hecho 5 puntos en la sesión. Si no, parar con el mensaje «Escriba `/clear` y envíe este mensaje:», la línea `/model <modelo>` si cambia, y un bloque de código con el prompt (ruta del plan, siguiente punto, modelo, skill `plan-workflow`, reglas de CLAUDE.md, sin push salvo permiso de la rama).

## Puntos

### P1 · Revisar convenciones de plugins en GLPI 12
- **Modelo:** Sonnet 5.5 (lectura de código con criterio, sin diseño).
- **Archivos:** solo lectura en `~/podman/glpi12-xdebug/glpi/plugins/{news,handover,credit}` y en `src/` del núcleo de GLPI 12. Escribe el resumen en `docs/NOTAS_GLPI12.md`.
- **Pasos:** anotar estructura de un plugin (`setup.php`, `hook.php`, `src/`, `composer.json`, `locales/`), cómo se registran itemtypes y derechos, cómo se hace una pestaña de asignaciones de perfil/entidad (referencia: `Profile_User` y la pestaña Autorizaciones), cómo se expone API (REST legacy y API v2/high-level) y cómo se cifran secretos (`GLPIKey`).
- **Criterio de hecho:** `docs/NOTAS_GLPI12.md` existe y cita fichero y línea de cada convención.
- **Commit:** `docs: notes on GLPI 12 plugin conventions`

### P2 · Diseño de modelo de datos, derechos y API
- **Modelo:** Opus 5.5 (el diseño condiciona P3–P11).
- **Archivos:** `docs/DISENO.md` (nuevo).
- **Pasos:** definir tablas (propuesta inicial a validar):
  - `glpi_plugin_skillsync_repositories` (url, rama, tipo de auth, token cifrado, entidad, última sincronización).
  - `glpi_plugin_skillsync_skills` (repositorio, nombre, ruta, descripción leída del frontmatter).
  - `glpi_plugin_skillsync_skillversions` (skill, commit, hash SHA-256 del contenido, estado: pendiente/aprobada/rechazada/retirada, aprobador, fecha).
  - `glpi_plugin_skillsync_assignments` (skill, profiles_id, groups_id, entities_id, is_recursive, obligatoria/opcional).
  - `glpi_plugin_skillsync_installs` (users_id, skill, versión instalada, fecha; base de la Fase 2).
  Definir la regla de resolución («mis skills» = unión de asignaciones que coinciden con los perfiles, grupos y entidades activos del usuario, solo versión aprobada más reciente), el contrato del endpoint y del manifiesto que consume el CLI (nombre, versión, hash, URL de descarga).
- **Criterio de hecho:** el documento incluye DDL, regla de resolución con 3 ejemplos y el JSON del manifiesto.
- **Commit:** `docs: data model and API design for skillsync`

### P3 · Esqueleto del plugin e instalación de tablas
- **Modelo:** Sonnet 5.5 (aplicar P2 con piezas existentes).
- **Archivos:** raíz del repo: `setup.php`, `hook.php`, `composer.json`, `src/`, `skillsync.xml`; enlace simbólico desde `~/podman/glpi12-xdebug/glpi/plugins/skillsync`.
- **Pasos:** crear el plugin, install/uninstall con las tablas de P2, registro de derechos, menú. No ejecutar nada fuera de la consola de GLPI.
- **Criterio de hecho:** el plugin aparece en Configuración → Plugins, se instala y se desinstala limpiamente en el GLPI 12 local.
- **Commit:** `feat: plugin skeleton and database install`

### P4 · Itemtypes Repositorio y Skill
- **Modelo:** Sonnet 5.5.
- **Archivos:** `src/Repository.php`, `src/Skill.php`, `front/*.php`, `locales/`.
- **Pasos:** CRUD de repositorios (con token cifrado) y listado de skills (solo lectura, rellenado por el escaneo de P5), con derechos propios.
- **Criterio de hecho:** se crea un repositorio desde la interfaz y el token no aparece en claro en BD.
- **Commit:** `feat: repository and skill itemtypes`

### P5 · Lector del repo Git y escaneo
- **Modelo:** Sonnet 5.5.
- **Archivos:** `src/GitReader.php`, acción automática `src/CronTask.php`.
- **Pasos:** clonar/actualizar en una carpeta de datos del plugin (`GLPI_VAR_DIR`), detectar carpetas con `SKILL.md`, leer su frontmatter, calcular el hash y crear versiones «pendientes». Ejecutar git con argumentos escapados, sin shell.
- **Criterio de hecho:** con un repo de prueba de 2 skills, el escaneo crea 2 skills y 2 versiones pendientes; un segundo escaneo sin cambios no duplica.
- **Commit:** `feat: git reader and skill scan`

### P6 · Aprobación por versión y verificación de hash
- **Modelo:** Opus 5.5 (seguridad: un fallo distribuye código no revisado).
- **Archivos:** `src/SkillVersion.php`, `front/skillversion.form.php`.
- **Pasos:** vista del diff respecto a la versión aprobada anterior, acciones aprobar/rechazar/retirar con derecho `_approve`, y recomputar el hash al servir cada fichero (si el repo cambió de contenido para el mismo commit, bloquear).
- **Criterio de hecho:** una versión pendiente no aparece en ningún manifiesto; solo una persona con `_approve` puede aprobarla; alterar el contenido en disco la bloquea.
- **Commit:** `feat: version approval and hash verification`

### P7 · Asignaciones perfil/grupo/entidad
- **Modelo:** Sonnet 5.5.
- **Archivos:** `src/Assignment.php`, pestaña en `Skill`.
- **Pasos:** pestaña «Asignaciones» en cada skill, con el mismo patrón visual que Autorizaciones (perfil, entidad, recursiva) más un selector de grupo; marcar obligatoria u opcional.
- **Criterio de hecho:** se pueden crear y borrar asignaciones, y la regla de resolución de P2 devuelve lo esperado para 3 usuarios de prueba.
- **Commit:** `feat: skill assignments by profile, group and entity`

### P8 · Endpoint «mis skills» y tokens
- **Modelo:** Sonnet 5.5.
- **Archivos:** `src/Api/`, `front/api.php` (según lo decidido en P1/P2).
- **Pasos:** endpoint autenticado con el token de API del usuario que devuelve el manifiesto y sirve los ficheros de una skill aprobada; registrar el acceso en `installs`.
- **Criterio de hecho:** `curl` con token de usuario A devuelve solo sus skills; sin token devuelve 401; una skill no asignada devuelve 403.
- **Commit:** `feat: my-skills manifest endpoint`

### P9 · CLI de sincronización
- **Modelo:** Sonnet 5.5.
- **Archivos:** `cli/skillsync` (script único, sin dependencias externas) y `cli/README.md`.
- **Pasos:** comandos `login`, `status`, `sync`, `sync --dry-run`. Descarga a `~/.claude/skills/synced/`, verifica hash, no toca skills locales, borra solo lo retirado del catálogo, guarda el estado local.
- **Criterio de hecho:** `sync --dry-run` lista cambios sin escribir; `sync` deja las skills asignadas y rechaza una con hash alterado.
- **Commit:** `feat: sync CLI`

### P10 · Botón «Actualizar» y vista «Mis skills»
- **Modelo:** Sonnet 5.5.
- **Archivos:** `front/myskills.php`, plantillas Twig en `templates/`.
- **Pasos:** página «Mis skills» con versión instalada y disponible, botón «Actualizar» que fuerza el escaneo del repo (para quien tenga derecho) y botón «Copiar comando de sincronización» para el usuario.
- **Criterio de hecho:** la página lista las skills del usuario y el botón de escaneo crea versiones pendientes nuevas.
- **Commit:** `feat: my skills page and refresh button`

### P11 · Estadísticas de uso (Fase 2)
- **Modelo:** Sonnet 5.5.
- **Archivos:** `src/Stats.php`, gráficos de dashboard de GLPI.
- **Pasos:** tarjetas por skill (instalaciones, usuarios activos) y por grupo, a partir de `installs`. El CLI envía solo skill, versión y fecha, nunca contenido de sesiones.
- **Criterio de hecho:** el dashboard muestra instalaciones por skill con datos de prueba.
- **Commit:** `feat: usage statistics`

### P12 · Traducciones y documentación
- **Modelo:** Haiku 5.5 (documentación mecánica).
- **Archivos:** `locales/*.po`, `README.md`.
- **Pasos:** textos en español, inglés y gallego, README con instalación, configuración del repo, flujo de aprobación y uso del CLI.
- **Criterio de hecho:** los `.po` compilan y el README cubre los 4 apartados.
- **Commit:** `docs: translations and README`

## Publicación en el directorio de GLPI y modelo de negocio

Investigado el 2026-12-04. Es una idea a valorar, no una decisión tomada.

**Costes de publicar en el directorio (plugins.glpi-project.org)**
- Publicar es gratuito hasta donde sé: sin tasa de alta ni cuota anual. No he consultado las condiciones oficiales actuales de 2026.
- Requisitos: repositorio público (GitHub o GitLab), archivo `LICENSE` con licencia libre compatible con GPL v2+, `setup.php` con la licencia declarada, `SkillSync.xml` y `SkillSync.png` para el directorio, y nombre de carpeta alfanumérico.
- Costes reales: tiempo de desarrollo y mantenimiento (compatibilidad con nuevas versiones de GLPI), y opcionalmente dominio o web propios.

**Idea: open core (funciones gratuitas + premium con redirección a la web propia)**
- Todo lo que se publique en el plugin del directorio será GPL v2+. Si el código premium va dentro, cualquiera puede activarlo.
- Opciones para lo premium: que viva en un servidor propio (API con licencia) o en un segundo plugin distribuido aparte.
- Los botones o pestañas «Premium» que redirigen a la web son triviales de hacer. Mejor discretos y claros, sin botones que parezcan funciones rotas.
- El cobro (pasarela de pago, licencias, IVA, soporte) se monta fuera de GLPI y tiene costes propios.
- Una distribución de pago o de código cerrado no encaja en el directorio libre. Habría que distribuirla por cuenta propia o con un acuerdo comercial con Teclib' (GLPI Network).

**Lo que no está confirmado**
- No hay una norma publicada que permita o prohíba enlaces comerciales o publicidad dentro de un plugin listado.
- Tampoco he visto una lista de licencias aceptadas, aparte del ejemplo GPLv3 de la documentación.
- Fuentes: [guía de plugins de GLPI](https://glpi-developer-documentation.readthedocs.io/en/latest/plugins/guidelines.html) y [repositorio del directorio](https://www.github.com/glpi-project/plugins).
- Siguiente paso sugerido: abrir una issue en el repositorio del directorio o escribir a Teclib' preguntando si se admiten enlaces comerciales y qué licencias se aceptan.

## Preguntas abiertas

- Modelo de negocio: ¿solo código abierto, o open core con funciones premium? Decidir antes de P3, porque condiciona la arquitectura (qué va en el plugin y qué en un servidor aparte).
- Autenticación del repo: ¿token de despliegue de solo lectura o clave SSH? (se decide en P2).
- Si hace falta soporte para varias ramas/repos por entidad (hoy, un repo puede asignarse a una entidad).
- Fecha de caducidad del token de usuario del CLI.

## Cierre

- Sin push hasta decidirlo con la rama. Cuando se cree, se pedirá permiso.
- Nunca push a la rama base.
- Pendientes: decidir hosting del repo del plugin y de las skills, y revisar la Fase 3 (planes y chats) por separado.
