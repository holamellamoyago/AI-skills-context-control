# Notas sobre convenciones de plugins en GLPI 12

Fuente verificada: núcleo de **GLPI 12.0.3** en el contenedor `glpi` (`/var/www/glpi/src/`).  
*(Nota: `/var/www/glpi/plugins` no tiene plugins instalados en este entorno, por lo que todas las citas corresponden al código fuente del núcleo de GLPI 12.0.3.)*

---

## 1. Estructura de un plugin y ciclo de vida

- **Directorio y autoloader PSR-4:** GLPI busca plugins en los directorios devueltos por `Plugin::getPluginDirectories()` (`src/Plugin.php:323`). Al arrancar, `Plugin::registerPluginAutoloader()` registra automáticamente el namespace PSR-4 `GlpiPlugin\<PluginKey>\` apuntando a `<plugin_dir>/src/` (`src/Plugin.php:392-410`, concretamente `:402-406`).
- **Arranque e inicialización:**
  - `setup.php`: se carga con `loadPluginSetupFile()` (`src/Plugin.php:464`). Debe definir:
    - `plugin_version_<plugin_key>()` (`src/Plugin.php:1951-1959`): devuelve metadatos del plugin y `requirements` (`['glpi' => ['min' => ...]]`, o `minGlpiVersion`).
    - `plugin_init_<plugin_key>()` (`src/Plugin.php:471-474`): registra clases, hooks y rutas.
    - Opcionalmente `plugin_<plugin_key>_boot()` (`src/Plugin.php:363-366`) para código previo al init.
    - `plugin_<plugin_key>_check_prerequisites()` (`src/Plugin.php:1031`, `:1236-1246`) y `plugin_<plugin_key>_check_config()` (`src/Plugin.php:977`, `:1264-1265`).
  - `hook.php`: se carga cuando `$withhook = true` mediante `Plugin::includeHook()` (`src/Plugin.php:507-509`). Define `plugin_<plugin_key>_install(array $params)` (`src/Plugin.php:1259-1262`) y `plugin_<plugin_key>_uninstall()` (`src/Plugin.php:1152`).
- **Controladores web (Symfony Routing):** `Glpi\Routing\PluginRoutesLoader::load()` (`src/Glpi/Routing/PluginRoutesLoader.php:46-85`) escanea `<plugin_dir>/src/Controller/` (`:53`) cargando atributos `#[Route]` y prefijando las rutas con `/plugins/<plugin_key>/` (`:71-81`).
- **Localización (`locales/`):** `Plugin::loadLang()` (`src/Plugin.php:552-615`) busca ficheros `.mo` gettext en `<base_dir>/<plugin_key>/locales/` (`:584`), usando el idioma de sesión o `$CFG_GLPI["language"]` y haciendo fallback a `en_GB.mo` (`:585-599`).

---

## 2. Registro de itemtypes y derechos

- **Registro de itemtypes:** `Plugin::registerClass(string $itemtype, array $attrib = [])` (`src/Plugin.php:1695-1770`) valida con `isPluginItemType($itemtype)` (`:1700`) y añade la clase a las claves `*_types` de `$CFG_GLPI` (`:1718-1730`), registra pestañas estándar con `CommonGLPI::registerStandardTab()` vía `$attrib['addtabon']` (`:1742-1750`) y propaga entidades con `CommonDBTM::addForwardEntity()` vía `$attrib['forwardentityfrom']` (`:1753-1756`).
  - *Aviso de deprecación:* `linkuser_types`, `linkgroup_types`, `linkuser_tech_types` y `linkgroup_tech_types` están deprecados en favor de `assignable_types` (`src/Plugin.php:1706-1716`).
- **Derechos por perfil:**
  - `ProfileRight::addProfileRights(array $rights)` (`src/ProfileRight.php:157-171`) y `ProfileRight::deleteProfileRights(array $rights)` (`:193-199`) crean/eliminan derechos en `glpi_profilerights` e invalidan la caché `all_possible_rights` (`:162`, `:197`).
  - `ProfileRight::getProfileRights($profiles_id, array $rights)` (`:132-148`) y `ProfileRight::updateProfileRights($profiles_id, array $rights)` (`:278-306`) consultan y actualizan los bits de permiso por perfil.
  - En la interfaz de perfiles, `Profile::getRightsForForm()` (`src/Profile.php:902`) y el renderizado de matriz (`src/Profile.php:3710-3715`) sincronizan los derechos disponibles.

---

## 3. Pestaña de asignaciones perfil / entidad (referencia: `Profile_User`)

El patrón de la pestaña «Autorizaciones» en `src/Profile_User.php`:

- **Declaración de la pestaña:** `getTabNameForItem(CommonGLPI $item, $withtemplate = 0)` (`src/Profile_User.php:1051-1120`) comprueba permisos, calcula el contador si `$_SESSION['glpishow_count_on_tabs']` está activo y devuelve `self::createTabEntry(...)` (`:1079`, `:1104`, `:1112-1116`).
- **Renderizado del contenido:** `displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)` (`src/Profile_User.php:1123-1140`) despacha según `get_class($item)` a métodos estáticos como `self::showForUser($item)` (`:1136`).
- **Formulario y tabla de asignaciones:** `Profile_User::showForUser(User $user)` (`src/Profile_User.php:162-240+`) verifica `$user->can($ID, READ)` y entidades accesibles (`:165-174`), muestra el formulario de alta mediante plantilla Twig (`TemplateRenderer::getInstance()->display('pages/admin/add_profile_authorization.html.twig', ...)` en `:179-182`) y pagina/ordena los resultados devueltos por `self::getListForItem()` (`:185-199`), formateando entidad, perfil y los indicadores `(D)`/`(R)` de dinámico y recursivo (`:207-240`).

---

## 4. Exposición de API (REST legacy y API v2 / High-Level)

### API v2 / High-Level (`Glpi\Api\HL`)
- El enrutador `Glpi\Api\HL\Router::getInstance()` (`src/Glpi/Api/HL/Router.php:247-309`) registra controladores de plugins mediante el hook `Hooks::API_CONTROLLERS` (`src/Glpi/Plugin/Hooks.php:1134`, `Router.php:275-281`), exigiendo subclases de `AbstractController`.
- También permite registrar middlewares mediante `Hooks::API_MIDDLEWARE` (`src/Glpi/Plugin/Hooks.php:1143`, `Router.php:303-309`).
- La autenticación de la API HL se basa en **OAuth2** (`OAuthRequestMiddleware` en `Router.php:292` y `handleAuth()` en `:696-707`, `:792-795`).

### API REST legacy (`Glpi\Api\API` / `APIRest`)
- La API REST legacy autentica mediante `initSession()` (`src/Glpi/Api/API.php:280-317`) aceptando `login`/`password` o `user_token` (token personal de usuario, si `enable_api_login_external_token` está activo en `:289`, `:299`).
- Nota para `skillsync`: si el CLI usa el `api_token` de usuario directamente (estilo bearer o cabecera `Session-Token` / `Authorization`), debemos decidir en P2 si exponemos un controlador Symfony en `src/Controller/` (con validación propia del `api_token` de `glpi_users`), un controlador HL OAuth2, o integración con REST legacy.

---

## 5. Cifrado de secretos (`GLPIKey`)

- `GLPIKey` (`src/GLPIKey.php:51-103`) gestiona la clave en `GLPI_CONFIG_DIR . '/glpicrypt.key'` (`:101`) usando libsodium (`sodium_crypto_aead_xchacha20poly1305_ietf_encrypt` / `_decrypt`, `:45-46`).
- **Cifrado y descifrado directo:**
  - `GLPIKey::encrypt(string $string, ?string $key = null): string` (`src/GLPIKey.php:439-459`): genera un nonce aleatorio y devuelve `base64_encode($nonce . $encrypted)`. Si falla la lectura de la clave, devuelve `''` para no guardar texto en claro (`:445-449`).
  - `GLPIKey::decrypt(?string $string, ?string $key = null): ?string` (`src/GLPIKey.php:470-505+`): decodifica base64, extrae el nonce y descifra.
- **Rotación automática de claves en plugins:**
  - `HookManager::registerSecureFields(array $fields)` (`src/Glpi/Plugin/HookManager.php:143-148`) y `HookManager::registerSecureConfigs(array $configs)` (`:155-160`) rellenan `$PLUGIN_HOOKS[Hooks::SECURED_FIELDS]` y `$PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]` (`src/Glpi/Plugin/Hooks.php:784`, `:791`).
  - `GLPIKey::getFields()` (`src/GLPIKey.php:282-294`) y `GLPIKey::migrateFieldsInDb()` (`:340-380`) leen esos hooks para re-cifrar automáticamente los campos de plugins (formato `'tabla.columna'`) cuando el administrador ejecuta `php bin/console security:change_key`.

---

## 6. Acciones automáticas (`CronTask`)

- `CronTask` (`src/CronTask.php`) identifica tareas de plugins mediante `isPluginItemType($this->fields['itemtype'])` (`:189`, `:756`) e invoca `[$this->fields['itemtype'], 'cronInfo']` (`:810-812`, `:827`) para obtener la descripción y parámetros de la tarea programada.
