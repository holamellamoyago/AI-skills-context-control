# Skill Sync (`skillsync`)

Plugin de **GLPI 12** para sincronizar skills de Claude Code entre compañeros según su perfil, grupo y entidad.

## Requisitos

- **GLPI:** 12.0.0 – 12.99.99
- **PHP:** >= 8.2
- **Git** disponible en el servidor donde corre GLPI (para clonar y actualizar los repositorios de skills)
- **CLI (equipo del usuario):** Python 3.9+ (sin dependencias externas; solo biblioteca estándar)

---

## Despliegue de desarrollo (Docker)

El contenedor de GLPI **no** monta el repositorio: sirve una copia del plugin en
`/var/www/glpi/plugins/skillsync`. Por eso, editar los ficheros del repo **no**
cambia lo que ejecuta GLPI. Tras cada cambio hay que desplegar y limpiar la caché.

En este repo el despliegue se hace con un único comando (Windows/PowerShell):

```powershell
.\scripts\deploy.ps1
```

`scripts/deploy.ps1` realiza, por defecto sobre el contenedor `glpi`:

1. Copia el plugin a un directorio temporal excluyendo `.git` y `.idea`.
2. Reemplaza `/var/www/glpi/plugins/skillsync` en el contenedor con `docker cp`.
3. Restaura el propietario `www-data:www-data`.
4. Vacía `/var/glpi/files/_cache/*` para forzar la regeneración de la caché Twig.

Parámetros opcionales: `-Container`, `-PluginDir` y `-CacheDir`.

Tras desplegar, recarga `http://localhost:10012` (la caché se regenera sola).
Esta configuración es **solo para desarrollo**; en producción usa la instalación
normal descrita abajo.

---

## 1. Instalación

1. Copia o enlaza el directorio del plugin como `skillsync` dentro de la carpeta `plugins/` de tu instalación de GLPI 12:

   ```bash
   ln -s /ruta/a/AI-skills-context-control /var/www/glpi/plugins/skillsync
   ```

2. Si modificas los ficheros de traducción (`locales/*.po`), compila los `.mo` correspondientes:

   ```bash
   msgfmt locales/es_ES.po -o locales/es_ES.mo
   msgfmt locales/en_GB.po -o locales/en_GB.mo
   msgfmt locales/gl_ES.po -o locales/gl_ES.mo
   ```

   Idiomas incluidos: español (`es_ES`), inglés (`en_GB`) y gallego (`gl_ES`).

3. En la interfaz web de GLPI, ve a **Configuración → Plugins**, instala **Skill Sync** y habilítalo.
   - Durante la instalación se crean las tablas `glpi_plugin_skillsync_*` y se conceden los 4 derechos del plugin al perfil **Super-Admin**.
   - Puedes ajustar los derechos por perfil en **Administración → Perfiles → Skill Sync**:
     - `plugin_skillsync_repository`: gestionar repositorios Git y credenciales.
     - `plugin_skillsync_skill`: consultar el catálogo de skills y lanzar el escaneo manual.
     - `plugin_skillsync_assignment`: configurar asignaciones por perfil, grupo y entidad.
     - `plugin_skillsync_approve`: revisar diffs y aprobar, rechazar o retirar versiones.

---

## 2. Configuración del repositorio

Las skills viven en un repositorio Git externo (cada skill en una carpeta que contenga su fichero `SKILL.md` con frontmatter YAML).

1. En GLPI, ve a **Herramientas → Skill Sync → Repositorios** y crea un nuevo repositorio:
   - **Nombre** y **Entidad** (con opción recursiva).
   - **URL del repositorio** y **Rama** (por defecto `main`).
   - **Tipo de autenticación**:
     - `None (public repository)`: repositorio público sin credenciales.
     - `HTTPS Token (PAT / Deploy Token)`: token de solo lectura por HTTPS.
     - `SSH Private Key`: clave privada de despliegue de solo lectura.
   - **Token de acceso / secreto**: se cifra automáticamente con `GLPIKey` antes de guardarse en base de datos y queda registrado en `Hooks::SECURED_FIELDS` para soportar rotación con `php bin/console security:change_key`.

2. **Escaneo de skills**:
   - **Automático:** la acción automática `CronTask` (`skillsync`) escanea periódicamente los repositorios activos.
   - **Manual:** desde **Herramientas → Skill Sync → Mis skills**, los usuarios con derecho de actualización sobre skills (`plugin_skillsync_skill`) disponen del botón **Actualizar** para forzar el escaneo inmediato.

Cada carpeta con `SKILL.md` detectada crea o actualiza su entrada en el catálogo (`Skills`) y registra una versión en estado **Pendiente** (`pending`) por cada nuevo commit o cambio de contenido, calculando su `content_hash` SHA-256.

---

## 3. Flujo de aprobación y asignación

Por seguridad, **solo se distribuyen versiones aprobadas** de un commit concreto:

1. **Revisión y aprobación (pestaña de versiones de cada Skill):**
   - Quien tenga el derecho `plugin_skillsync_approve` abre la versión `pending` para ver el **diff** respecto a la última versión aprobada (o el contenido completo si es la primera).
   - Antes de aprobar, el sistema recalcula el `content_hash` en disco para verificar que los ficheros no se hayan alterado tras el escaneo.
   - Acciones disponibles:
     - **Aprobar** (`approved`): habilita la versión para su distribución.
     - **Rechazar** (`rejected`): descarta la versión candidata.
     - **Retirar** (`retired`): deja de distribuirse; en la siguiente sincronización del CLI se eliminará de `~/.claude/skills/synced/`.

2. **Asignación a usuarios (pestaña *Asignaciones* de cada Skill):**
   - Cada asignación combina **Perfil** (o todos), **Grupo** (o todos), **Entidad** (con opción **Recursiva**) y si es **Obligatoria** u **Opcional**.
   - El manifiesto de un usuario incluye la unión de skills cuyas asignaciones coincidan con sus autorizaciones de perfil/entidad y sus grupos, tomando siempre la **versión aprobada más reciente**.

3. **Vista «Mis skills» y estadísticas:**
   - En **Herramientas → Skill Sync → Mis skills**, cada usuario ve sus skills asignadas, su versión instalada frente a la disponible y un botón para copiar el comando de sincronización.
   - El plugin incluye tarjetas de estadísticas de uso en los dashboards de GLPI (instalaciones totales, usuarios activos, instalaciones por skill, grupo y versión) sin registrar nunca contenido de sesiones.

---

## 4. Uso del CLI

El cliente [`cli/skillsync`](cli/skillsync) es un script único en Python 3 (sin dependencias externas). Consulta también [`cli/README.md`](cli/README.md).

### Requisitos del usuario

- Obtener un **API token** en GLPI (**Preferencias → Claves de acceso remoto / API token**).
- En Linux / macOS, dar permisos de ejecución (opcionalmente enlazarlo en `PATH`):

  ```bash
  chmod +x cli/skillsync
  ln -s "$(pwd)/cli/skillsync" ~/.local/bin/skillsync
  ```

- En Windows:

  ```powershell
  python cli/skillsync --help
  ```

### Comandos principales

1. **Iniciar sesión (`login`):** valida el token contra `GET /plugins/skillsync/api/my-skills` y guarda la configuración en `~/.claude/skills/synced/.skillsync-config.json`.

   ```bash
   skillsync login --url https://tu-glpi.ejemplo.com --token <API_TOKEN>
   ```

2. **Consultar estado (`status`):** compara el manifiesto remoto con las skills sincronizadas en local (`SYNCED`, `NEW`, `UPDATE_AVAILABLE`, `RETIRED`, `UNMANAGED_EXISTS`).

   ```bash
   skillsync status
   ```

3. **Simular sincronización (`sync --dry-run`):** muestra los cambios previstos sin escribir ni borrar ficheros y sin notificar instalaciones a GLPI.

   ```bash
   skillsync sync --dry-run
   ```

4. **Sincronizar (`sync`):** descarga las skills aprobadas asignadas en `~/.claude/skills/synced/<slug>/`, verifica el `sha256` de cada fichero y el `content_hash` global, elimina únicamente las skills retiradas del catálogo y registra la instalación en `POST /plugins/skillsync/api/installs`.

   ```bash
   skillsync sync
   ```

### Garantías de seguridad del CLI

- Solo escribe dentro de `~/.claude/skills/synced/` (o la ruta indicada con `--dir` / `SKILLSYNC_DIR`). Nunca modifica skills locales propias en `~/.claude/skills/`.
- No sobrescribe carpetas existentes no gestionadas por `skillsync`.
- Rechaza rutas con traversal (`..`, rutas absolutas o barras invertidas) y cualquier descarga cuyo hash no coincida con el catálogo aprobado.
