# Diseño de modelo de datos, derechos y API (`skillsync`)

Documento de diseño para el plugin **Skill Sync** sobre **GLPI 12.0.3**.  
Convenciones base verificadas en `/var/www/glpi/install/mysql/glpi-empty.sql` y `/var/www/glpi/src/` (ver [NOTAS_GLPI12.md](NOTAS_GLPI12.md)).

---

## 1. Modelo de datos (DDL)

Todas las tablas siguen las convenciones de GLPI 12:
- Motor `InnoDB`, charset `utf8mb4`, collation `utf8mb4_unicode_ci`, `ROW_FORMAT=DYNAMIC`.
- Claves primarias y foráneas `int unsigned NOT NULL DEFAULT '0'` (sin `FOREIGN KEY` a nivel SQL, igual que el núcleo de GLPI).
- Booleanos como `tinyint NOT NULL DEFAULT '0'` (o `'1'`).
- Fechas en `timestamp NULL DEFAULT NULL`.

### 1.1 `glpi_plugin_skillsync_repositories`

Repositorios Git externos que contienen las skills.

```sql
CREATE TABLE `glpi_plugin_skillsync_repositories` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `entities_id` int unsigned NOT NULL DEFAULT '0',
  `is_recursive` tinyint NOT NULL DEFAULT '0',
  `name` varchar(255) NOT NULL DEFAULT '',
  `url` varchar(512) NOT NULL DEFAULT '',
  `branch` varchar(255) NOT NULL DEFAULT 'main',
  `auth_type` varchar(32) NOT NULL DEFAULT 'none',
  `auth_secret` text DEFAULT NULL,
  `is_active` tinyint NOT NULL DEFAULT '1',
  `last_sync_at` timestamp NULL DEFAULT NULL,
  `last_commit` varchar(40) DEFAULT NULL,
  `last_error` text DEFAULT NULL,
  `date_creation` timestamp NULL DEFAULT NULL,
  `date_mod` timestamp NULL DEFAULT NULL,
  `is_deleted` tinyint NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `entities_id` (`entities_id`),
  KEY `is_active` (`is_active`),
  KEY `is_deleted` (`is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
```

Notas:
- `auth_type`: valores admitidos `'none'` (repo público), `'token'` (HTTPS con Deploy Token / PAT de solo lectura) o `'ssh_key'` (clave privada de despliegue de solo lectura). **Decisión P2:** se soportan ambos métodos (`token` y `ssh_key`), recomendando `'token'` sobre HTTPS por simplicidad en despliegues en contenedor.
- `auth_secret`: se cifra con `GLPIKey::encrypt()` antes de guardar en BD y se registra en `Hooks::SECURED_FIELDS` como `'glpi_plugin_skillsync_repositories.auth_secret'` para rotación automática con `bin/console security:change_key`. Nunca se devuelve en respuestas ni se escribe en logs.

### 1.2 `glpi_plugin_skillsync_skills`

Catálogo de skills detectadas en los repositorios (solo lectura desde la interfaz; se puebla y actualiza al escanear el repo).

```sql
CREATE TABLE `glpi_plugin_skillsync_skills` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `plugin_skillsync_repositories_id` int unsigned NOT NULL DEFAULT '0',
  `entities_id` int unsigned NOT NULL DEFAULT '0',
  `is_recursive` tinyint NOT NULL DEFAULT '0',
  `name` varchar(255) NOT NULL DEFAULT '',
  `slug` varchar(255) NOT NULL DEFAULT '',
  `path` varchar(512) NOT NULL DEFAULT '',
  `description` text DEFAULT NULL,
  `is_active` tinyint NOT NULL DEFAULT '1',
  `date_creation` timestamp NULL DEFAULT NULL,
  `date_mod` timestamp NULL DEFAULT NULL,
  `is_deleted` tinyint NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unicity_repo_path` (`plugin_skillsync_repositories_id`, `path`),
  KEY `entities_id` (`entities_id`),
  KEY `slug` (`slug`),
  KEY `is_active` (`is_active`),
  KEY `is_deleted` (`is_deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
```

Notas:
- `name` y `description` se extraen del frontmatter YAML de `SKILL.md`.
- `slug`: nombre de carpeta normalizado (`[a-z0-9_-]+`) usado por el CLI para escribir en `~/.claude/skills/synced/<slug>/`.
- `is_active = 0` cuando la carpeta deja de existir en la rama configurada del repo.

### 1.3 `glpi_plugin_skillsync_skillversions`

Versiones inmutables asociadas a un commit y a un hash de contenido. Solo las versiones en estado `'approved'` pueden distribuirse.

```sql
CREATE TABLE `glpi_plugin_skillsync_skillversions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `plugin_skillsync_skills_id` int unsigned NOT NULL DEFAULT '0',
  `commit_hash` varchar(40) NOT NULL DEFAULT '',
  `version_label` varchar(64) DEFAULT NULL,
  `content_hash` char(64) NOT NULL DEFAULT '',
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `users_id_approver` int unsigned NOT NULL DEFAULT '0',
  `approved_at` timestamp NULL DEFAULT NULL,
  `approval_comment` text DEFAULT NULL,
  `date_creation` timestamp NULL DEFAULT NULL,
  `date_mod` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unicity_skill_commit_hash` (`plugin_skillsync_skills_id`, `commit_hash`, `content_hash`),
  KEY `status` (`status`),
  KEY `approved_at` (`approved_at`),
  KEY `users_id_approver` (`users_id_approver`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
```

Notas:
- `status`: `'pending'` | `'approved'` | `'rejected'` | `'retired'`.
- `content_hash`: SHA-256 determinista del árbol de ficheros de la carpeta de la skill:
  - Se listan todos los ficheros regulares dentro de `path` (excluyendo `.git` y enlaces simbólicos), ordenados lexicográficamente por su ruta relativa con `/` como separador.
  - Por cada fichero se alimenta el hash con `<ruta_relativa>\0<tamaño_bytes>\0<contenido>\n`.
  - Si el contenido en disco cambia para un mismo `commit_hash`, el hash no coincidirá y el endpoint bloqueará la descarga.

### 1.4 `glpi_plugin_skillsync_assignments`

Reglas de asignación de una skill por perfil, grupo y entidad (patrón visual análogo a la pestaña «Autorizaciones» de `Profile_User`).

```sql
CREATE TABLE `glpi_plugin_skillsync_assignments` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `plugin_skillsync_skills_id` int unsigned NOT NULL DEFAULT '0',
  `profiles_id` int unsigned NOT NULL DEFAULT '0',
  `groups_id` int unsigned NOT NULL DEFAULT '0',
  `entities_id` int unsigned NOT NULL DEFAULT '0',
  `is_recursive` tinyint NOT NULL DEFAULT '0',
  `is_mandatory` tinyint NOT NULL DEFAULT '0',
  `date_creation` timestamp NULL DEFAULT NULL,
  `date_mod` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unicity_assignment` (`plugin_skillsync_skills_id`, `profiles_id`, `groups_id`, `entities_id`, `is_recursive`),
  KEY `profiles_id` (`profiles_id`),
  KEY `groups_id` (`groups_id`),
  KEY `entities_id` (`entities_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
```

Notas:
- `profiles_id = 0` significa «cualquier perfil»; `groups_id = 0` significa «cualquier grupo».
- `is_mandatory`: `1` = obligatoria, `0` = opcional.

### 1.5 `glpi_plugin_skillsync_installs`

Registro de sincronizaciones/instalaciones por usuario (base de estadísticas de la Fase 2).

```sql
CREATE TABLE `glpi_plugin_skillsync_installs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `users_id` int unsigned NOT NULL DEFAULT '0',
  `plugin_skillsync_skills_id` int unsigned NOT NULL DEFAULT '0',
  `plugin_skillsync_skillversions_id` int unsigned NOT NULL DEFAULT '0',
  `commit_hash` varchar(40) NOT NULL DEFAULT '',
  `content_hash` char(64) NOT NULL DEFAULT '',
  `source` varchar(32) NOT NULL DEFAULT 'cli',
  `installed_at` timestamp NULL DEFAULT NULL,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unicity_user_skill` (`users_id`, `plugin_skillsync_skills_id`),
  KEY `plugin_skillsync_skillversions_id` (`plugin_skillsync_skillversions_id`),
  KEY `installed_at` (`installed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
```

---

## 2. Regla de resolución de «mis skills»

### 2.1 Definición formal

Dado un usuario activo `U` (`glpi_users.is_active = 1 AND is_deleted = 0`):

1. **Autorizaciones de perfil y entidad de `U` (`glpi_profiles_users`):**
   - Cada fila `(p, e, r)` de `glpi_profiles_users` con `users_id = U.id` define un par `(p, E_row)` donde:
     - Si `r = 0`: `E_row = { e }`.
     - Si `r = 1`: `E_row = { e } ∪ descendientes(e)` (`getSonsOf('glpi_entities', e)`).
2. **Grupos de `U` (`glpi_groups_users`):**
   - `G_U = { groups_id | users_id = U.id }`.
3. **Coincidencia de una asignación `A` (`glpi_plugin_skillsync_assignments`):**
   - Sea `E_A` el ámbito de entidad de `A`:
     - Si `A.is_recursive = 0`: `E_A = { A.entities_id }`.
     - Si `A.is_recursive = 1`: `E_A = { A.entities_id } ∪ descendientes(A.entities_id)`.
   - `A` coincide con `U` **si y solo si** existe al menos una autorización `(p, E_row)` de `U` que cumpla simultáneamente:
     1. **Perfil:** `A.profiles_id = 0` OR `A.profiles_id = p`.
     2. **Grupo:** `A.groups_id = 0` OR `A.groups_id ∈ G_U`.
     3. **Entidad:** `E_A ∩ E_row ≠ ∅`.
4. **Unión, obligatoriedad y selección de versión:**
   - Se agrupan las asignaciones coincidentes por `skill_id` (solo skills con `skills.is_active = 1 AND skills.is_deleted = 0` y repositorio `repositories.is_active = 1 AND repositories.is_deleted = 0`).
   - Si varias asignaciones coinciden para la misma skill, se combinan con `mandatory = MAX(A.is_mandatory)` (basta que una asignación coincidente sea obligatoria para que la skill lo sea).
   - Para cada skill resultante, se selecciona **la versión aprobada más reciente**:
     `status = 'approved' ORDER BY approved_at DESC, id DESC LIMIT 1`.
   - Si la skill no tiene ninguna versión en estado `'approved'`, **se excluye** del resultado.

### 2.2 Tres ejemplos concretos

Jerarquía de entidades de ejemplo: `Root (0)` → `España (1)` → `Madrid (2)` y `Root (0)` → `Francia (3)`.

#### Ejemplo 1: Herencia recursiva y fusión de obligatoriedad
- **Usuario `ana`:**
  - `glpi_profiles_users`: `(profiles_id=Technician(6), entities_id=Madrid(2), is_recursive=0)`.
  - `glpi_groups_users`: `∅`.
- **Skill `glpi-debug`:**
  - Versión `v1` (`approved`, `approved_at=2026-12-01`).
  - Asignación `A1`: `(profiles_id=0, groups_id=0, entities_id=Root(0), is_recursive=1, is_mandatory=0)`.
  - Asignación `A2`: `(profiles_id=Technician(6), groups_id=0, entities_id=Madrid(2), is_recursive=0, is_mandatory=1)`.
- **Resolución:**
  - `A1` coincide porque `E_A1 = {0, 1, 2, 3}` interseca con `E_row = {2}`.
  - `A2` coincide porque perfil `6 = 6` y `E_A2 = {2}` interseca con `{2}`.
  - **Resultado:** `glpi-debug` (`v1`) aparece en «mis skills» de `ana` con `mandatory: true` (`MAX(0, 1) = 1`).

#### Ejemplo 2: Conjunción de perfil + grupo en una misma asignación
- **Usuario `bruno`:**
  - `glpi_profiles_users`: `(profiles_id=Self-Service(1), entities_id=España(1), is_recursive=1)`.
  - `glpi_groups_users`: `{ Backend(10) }`.
- **Usuario `carla`:**
  - `glpi_profiles_users`: `(profiles_id=Developer(7), entities_id=España(1), is_recursive=0)`.
  - `glpi_groups_users`: `{ Backend(10) }`.
- **Skill `php-strict`:**
  - Versión `v2` (`approved`).
  - Asignación `A1`: `(profiles_id=Developer(7), groups_id=Backend(10), entities_id=Root(0), is_recursive=1, is_mandatory=1)`.
- **Resolución:**
  - Para `bruno`: cumple grupo (`10 ∈ {10}`) y entidad (`{0,1,2,3} ∩ {1,2} ≠ ∅`), pero **falla perfil** (`1 ≠ 7`) → **no recibe** `php-strict`.
  - Para `carla`: cumple perfil (`7 = 7`), grupo (`10 ∈ {10}`) y entidad (`{0,1,2,3} ∩ {1} ≠ ∅`) → **recibe** `php-strict` (`v2`, `mandatory: true`).

#### Ejemplo 3: Versiones pendientes, aprobadas y retiradas
- **Usuario `carla`** (mismos permisos que en el Ejemplo 2) tiene asignadas las skills `sql-audit` y `legacy-helper`:
  - `sql-audit` tiene dos versiones:
    - `v1` (`commit=aaa111`, `status='approved'`, `approved_at=2026-12-01 10:00:00`)
    - `v2` (`commit=bbb222`, `status='pending'`, `approved_at=NULL`)
  - `legacy-helper` tiene una única versión:
    - `v1` (`commit=ccc333`, `status='retired'`, `approved_at=2026-11-20 09:00:00`)
- **Resolución:**
  - `sql-audit` devuelve **`v1`** (la versión `pending` `v2` nunca se expone hasta que alguien con derecho de aprobación la apruebe).
  - `legacy-helper` **desaparece** del manifiesto al no tener ninguna versión `approved`; cuando el CLI ejecute `sync`, eliminará `legacy-helper` de `~/.claude/skills/synced/`.

---

## 3. Diseño de derechos en GLPI 12

Los derechos se registran con `ProfileRight::addProfileRights()` en `install()` y se eliminan con `ProfileRight::deleteProfileRights()` en `uninstall()`. Cada itemtype expone `getRights()` con bits estándar de GLPI (`READ = 1`, `UPDATE = 2`, `CREATE = 4`, `DELETE = 8`, `PURGE = 16`, `ALLSTANDARDRIGHT = 31`).

| Derecho (`name` en `glpi_profilerights`) | Bits habilitados | Propósito |
|---|---|---|
| `plugin_skillsync_repository` | `ALLSTANDARDRIGHT` (31) | Ver, crear, editar, borrar y purgar repositorios Git y sus credenciales. |
| `plugin_skillsync_skill` | `READ \| UPDATE \| PURGE` (19) | Ver el catálogo de skills (`READ`), lanzar escaneo/botón «Actualizar» (`UPDATE`) y purgar obsoletas (`PURGE`). |
| `plugin_skillsync_assignment` | `ALLSTANDARDRIGHT` (31) | Ver, crear, modificar y eliminar asignaciones perfil/grupo/entidad. |
| `plugin_skillsync_approve` | `READ \| UPDATE` (3) | Ver diffs e historial de versiones (`READ`) y aprobar, rechazar o retirar versiones (`UPDATE`). |

**Separación de responsabilidades:**
- Tener `plugin_skillsync_repository` o `plugin_skillsync_skill: UPDATE` permite configurar repos y escanear commits (creando versiones `pending`), pero **no** permite aprobarlas ni distribuirlas si no se tiene `plugin_skillsync_approve: UPDATE`.
- En la instalación inicial, se conceden los 4 derechos al perfil `Super-Admin`. El resto de perfiles no reciben permisos administrativos por defecto.
- Cualquier usuario activo (`is_active = 1`) puede acceder a su vista «Mis skills» y al endpoint `/my-skills` autenticado con su propio `api_token` para descargar las skills que tenga asignadas.

---

## 4. Contrato del endpoint y JSON del manifiesto

### 4.1 Mecanismo de exposición y autenticación

**Decisión P2:** se expone un controlador Symfony propio en `src/Controller/ApiController.php` bajo el prefijo `/plugins/skillsync/api/...` (cargado automáticamente por `Glpi\Routing\PluginRoutesLoader`), anotado con `#[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]` para realizar autenticación stateless por token:

- **Cabecera requerida:** `Authorization: Bearer <api_token>`
- **Validación:** se resuelve el usuario mediante `User::getFromDBbyToken($token, 'api_token')` (token nativo de `glpi_users`, almacenado cifrado con `GLPIKey`), comprobando `is_active = 1` y `is_deleted = 0`.
- **Caducidad del token (pregunta abierta de P2):** por defecto sigue el comportamiento del núcleo de GLPI (`api_token` no caduca automáticamente hasta regenerarlo en Preferencias). Se añade una configuración opcional del plugin (`api_token_ttl_days`, por defecto `0` = sin caducidad) que, si es `> 0`, compara `glpi_users.api_token_date + TTL` y devuelve `401` si ha expirado.

*Motivo de descartar API HL y REST legacy:* la API HL de GLPI 12 requiere OAuth2 completo (excesivo para un CLI con token personal), y la API REST legacy obliga a abrir/cerrar sesión (`initSession`/`killSession` con `App-Token` + `Session-Token`).

### 4.2 Endpoints

| Método y ruta | Descripción | Códigos de estado |
|---|---|---|
| `GET /plugins/skillsync/api/my-skills` | Devuelve el manifiesto JSON de skills asignadas al usuario autenticado (solo versión `approved` más reciente). | `200 OK`, `401 Unauthorized` |
| `GET /plugins/skillsync/api/skills/{skillId}/download` | Descarga los ficheros de la versión `approved` más reciente de `{skillId}` tras recomputar el SHA-256 en disco. | `200 OK`, `401 Unauthorized`, `403 Forbidden` (no asignada), `404 Not Found` (sin versión aprobada), `409 Conflict` (fallo de verificación de hash en disco) |
| `POST /plugins/skillsync/api/installs` | Registra/actualiza en `glpi_plugin_skillsync_installs` la versión instalada por el CLI para el usuario autenticado. | `200 OK`, `400 Bad Request`, `401 Unauthorized`, `403 Forbidden` |

### 4.3 JSON del manifiesto (`GET /plugins/skillsync/api/my-skills`)

```json
{
  "schema_version": 1,
  "generated_at": "2026-12-04T22:55:00+00:00",
  "user": {
    "id": 42,
    "name": "carla"
  },
  "skills": [
    {
      "id": 7,
      "name": "PHP Strict",
      "slug": "php-strict",
      "description": "Reglas de tipado estricto y análisis estático para PHP 8.3+.",
      "mandatory": true,
      "version": {
        "id": 19,
        "label": "v2",
        "commit_hash": "9f4c2a1e8d7b6c5a4f3e2d1c0b9a8f7e6d5c4b3a",
        "content_hash": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
        "approved_at": "2026-12-04T18:30:00+00:00"
      },
      "download_url": "/plugins/skillsync/api/skills/7/download?version_id=19"
    }
  ]
}
```

### 4.4 JSON de descarga (`GET /plugins/skillsync/api/skills/{skillId}/download`)

El servidor recomputa el `content_hash` de la carpeta en `GLPI_VAR_DIR` antes de responder. Si coincide con `skillversions.content_hash`, devuelve los ficheros en base64 junto al hash individual de cada archivo para verificación doble en el CLI (sin depender de `tar`/`unzip` externos):

```json
{
  "skill_id": 7,
  "slug": "php-strict",
  "version_id": 19,
  "commit_hash": "9f4c2a1e8d7b6c5a4f3e2d1c0b9a8f7e6d5c4b3a",
  "content_hash": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
  "files": [
    {
      "path": "SKILL.md",
      "sha256": "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad",
      "content_base64": "LS0tCm5hbWU6IFBIUCBTdHJpY3QKLS0tCg=="
    }
  ]
}
```
