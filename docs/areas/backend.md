# Backend

Laravel 13. Skills de referencia: `laravel-conventions` y `testing-strategy`.

## Convenciones

- La lógica de negocio va en `app/Actions/*` y en Form Objects (`app/Livewire/Forms`). Todas las Actions son invocables (`__invoke`), sin estado, y se ejecutan llamando a la instancia directamente (`($this->action)(...)` o `app(Action::class)(...)`).
- Autorización: ninguna acción sin Policy (`app/Policies/*Policy.php`). Las rutas `/projects/{project}/*` usan middleware `can`, los componentes Livewire usan `$this->authorize()`, y los Form Objects/Actions usan `Gate::authorize()`. Las rutas anidadas usan `scopeBindings()` para que el hijo pertenezca al padre de la URL (404 si no).
- Storage siempre a través de los discos de Laravel, nunca con rutas absolutas.
- Tareas pesadas en Jobs encolados; el resultado se avisa con `DatabaseNotification`.
- Búsquedas `LIKE`: escapar comodines (`!`, `%`, `_`) mediante `App\Support\QueryHelper::escapeLike()` con `whereRaw("col LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])` compatible con SQLite y MySQL (commit `0cd9d7e`).
- Renderizado Markdown seguro: `App\Support\Markdown::toHtml(?string): HtmlString` centraliza `Str::markdown` con `html_input => 'strip'`, `allow_unsafe_links => false` y `max_nesting_level => 10` (usado por `Task` y `Decision`).

## Reglas de negocio vigentes

### Proyectos (`ProjectForm`)
- Requeridos: `name`, `description`, `icon`, `type`, `status`, `ownerId`.
- `ownerId` debe coincidir con `auth()->id()` (de lo contrario aborta con 403); el selector de dueño solo ofrece al usuario autenticado.
- `dueDate` y `archiveDate` se validan como fecha; `archiveDate` se guarda en `archived_at`.
- Creación de áreas por defecto: `ProjectForm::store()` invoca `App\Actions\Projects\CreateDefaultAreasAction` al crear el proyecto, generando 4 áreas base: Frontend (`blue`, pos 1), Backend (`green`, pos 2), Database (`amber`, pos 3) y Design (`purple`, pos 4). Una migración de datos garantiza estas áreas en proyectos preexistentes.
- Estadísticas de panel: `Project::dashboardStats(?User $user = null): array` calcula en el modelo `tasks_count` (excluyendo tareas con estado `Done`), `today_tasks_count` (tareas abiertas con `due_date` coincidente con `DateHelper::userToday($user)`) e `inbox_count` a través de la relación `hasMany` `inboxItems`, reemplazando consultas directas desacopladas en la vista.

### Áreas de proyecto (`Area`, `manage-areas`)
- Relación: `Project::areas()` (`hasMany`, ordenado por `position`).
- Búsqueda por clave: `Project::areaByKey(string $key): ?Area` busca por coincidencia insensible a mayúsculas sobre `slug` (`LOWER(slug) = LOWER($key)`), permitiendo resolver claves como `BACKEND`, `Backend` o `backend` (preparado para importadores de tareas y herramientas externas).
- Autorización: únicamente el dueño del proyecto puede gestionar áreas mediante `ProjectPolicy` (403 para usuarios no autorizados).
- Validación de gestión: `name` requerido (máx 50 caracteres), `slug` generado con `Str::slug($name)` con unicidad por proyecto (`Rule::unique('areas', 'slug')->where('project_id', $project->id)`), y `color` perteneciente a `Area::ALLOWED_COLORS` (`blue`, `green`, `amber`, `purple`, `red`, `cyan`, `pink`, `zinc`).
- Asignación y validación de áreas: `TaskForm`, `NotebookForm`, `ConvertInboxToTaskForm`, `ConvertInboxToNotebookForm` y el modal de cambio de área en `⚡show-notebooks` validan la pertenencia del `area_id` seleccionado con `Rule::exists('areas', 'id')->where('project_id', $project->id)`. Áreas de otros proyectos son rechazadas.
- Integridad al eliminar: al borrar un área, las tareas y notebooks asociados permanecen en el sistema con `area_id` seteado en `null` (`nullOnDelete`).

### Notebooks (`NotebookForm`)
- Requeridos: `project_id`, `created_by`. Al crear: toast, cierre del modal, reset del formulario y evento `notebook-created`.
- **Páginas de notebook (`⚡editor`, `App\Actions\Notebooks\*`):**
  - Creación correlativa: `App\Actions\Notebooks\CreateNotebookPageAction` calcula `order = max(order) + 1` (iniciando en 1 si no hay páginas) y asigna `created_by`.
  - Guardado y regla de página vacía: `App\Actions\Notebooks\SaveNotebookPageAction` persiste el contenido. Si título y cuerpo están vacíos y el notebook tiene más de una página, lanza `App\Exceptions\Notebooks\NotebookPageCannotBeEmptyException` (heredera de `App\Exceptions\BusinessRuleException`) para que la vista informe al usuario (`"Page cannot be empty. Delete explicitly if needed."`) sin silenciarla ni mutar UI directamente en la acción. Cuando es la única página del notebook, el vaciado sí está permitido.
  - Borrado y página de fallback: `App\Actions\Notebooks\DeleteNotebookPageAction` elimina la página dentro de una transacción `DB::transaction` y retorna la página de reemplazo (`NotebookPage::fallbackPageAfterDelete()`, priorizando la página anterior sobre la siguiente). La vista `⚡editor` autoriza la acción, delega a las acciones invocándolas directamente y registra excepciones inesperadas con contexto sin silenciarlas.

### Exportación de notebook (`project.notebooks.export`)
- `GET /projects/{project}/notebooks/{notebook}/export` (`NotebookExportController`, `scopeBindings()`, middleware `can:view,project` y `can:view,notebook`) descarga `{notebook-slug}.md`.
- El Markdown lo arma `App\Actions\Notebooks\BuildNotebookExportAction`. No autoriza: quien la llama verifica el acceso. Lo reutiliza la sincronización con Google Docs, para que el Doc y el `.md` tengan el mismo contenido.
- Contenido: título `# {notebook name}`, generado por Keystone el Y-m-d H:i UTC, descripción si existe, y cada página en orden (`order` luego `id`) como `## {title}` más su cuerpo. Una página sin título sale como "Página N". Si no tiene páginas, emite `_Sin páginas._`.

### Sincronización de notebook con Google Docs
- Cada usuario conecta su cuenta de Google en Settings → Integrations (`settings/integrations`). `GoogleAuthController` usa Socialite con el scope `drive.file` (solo los archivos que crea la app), `access_type=offline` y `prompt=consent` para recibir un refresh token. Si el usuario no concede Drive, la conexión se rechaza.
- `google.callback` vuelve a `session('google_return_to')` solo si es una ruta relativa del mismo sitio; si no, va a Integrations.
- `App\Services\Google\GoogleDriveClient` habla con Drive mediante el cliente `Http`, sin `google/apiclient`. Renueva el access token cuando vence o ante un 401 (un reintento). Crea el Doc subiendo Markdown con `mimeType` de Google Docs y lo actualiza con `PATCH ...?uploadType=media`, que reemplaza todo el contenido y conserva el ID.
- `App\Actions\Notebooks\SyncNotebookToGoogleDocAction` exige `NotebookPolicy::update` y arma el contenido con `BuildNotebookExportAction`. El nombre del documento creado es `"{notebook name} — {project name} (Keystone)"`. Si el Doc guardado no existe o está en la papelera, crea uno nuevo. Guarda `google_doc_id` y `google_doc_synced_at` en el notebook. Ante `GoogleAuthorizationException` (sin conexión o refresh token revocado) borra la cuenta y redirige al flujo de conexión guardando `google_return_to` apuntando al listado de notebooks (`project.notebooks`).
- **Sincronización automática con debounce (`SyncNotebookToGoogleDocJob`):**
  - **Disparadores:** eventos `saved` y `deleted` de `NotebookPage` (al crear, editar o borrar páginas) y `SyncDocsCommand` al detectar cambios (`created + updated + deleted > 0`). Registran `notebooks.content_changed_at = now()`.
  - **Regla:** solo aplica a notebooks con Google Doc existente (`google_doc_id` no nulo). Los notebooks que el usuario nunca sincronizó manualmente no se envían a Google.
  - **Debounce de 2 minutos:** el job es `ShouldQueue` y `ShouldBeUnique` (`uniqueId()` = notebook ID), despachado con `->delay(now()->addMinutes(2))`. Las ráfagas de edición quedan consolidadas en un único job.
  - **Ejecución y reintentos:** al correr recarga el notebook y omite la sync si fue eliminado, si `google_doc_id` es nulo, o si `google_doc_synced_at >= content_changed_at` (ya sincronizado). En caso contrario invoca `SyncNotebookToGoogleDocAction($notebook, $owner)`. Ante `GoogleAuthorizationException` no reintenta; ante fallos de conexión o HTTP reintenta hasta 3 veces con backoff (`[10, 30, 60]`). No bloquea la cola.
  - **Badge de cambios pendientes:** en la tarjeta del notebook (`⚡show-notebooks`), si existe `google_doc_id` y `content_changed_at > google_doc_synced_at` (o `google_doc_synced_at` es null), se visualiza `<flux:badge color="amber" size="sm">` con "Cambios sin sincronizar" junto a la última sincronización, desapareciendo al sincronizar.
- Configuración: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` y `GOOGLE_REDIRECT_URI` (por defecto `/auth/google/callback`, relativo a `APP_URL`).
- Puesta en marcha en Google Cloud:
  1. Crear un proyecto y habilitar la **Google Drive API**.
  2. Configurar la pantalla de consentimiento OAuth (tipo External) con el scope `.../auth/drive.file`, que no es sensible y no requiere verificación de Google.
  3. **Publicar la app ("In production")**. En modo Testing, Google vence los refresh tokens a los 7 días.
     Para publicar, Branding pide la página principal (`https://funwork-app.duckdns.org`), la política de privacidad (`/privacy`, ruta pública `privacy`, vista `resources/views/privacy.blade.php`) y el dominio autorizado `funwork-app.duckdns.org`. `duckdns.org` está en la Public Suffix List, así que el subdominio cuenta como dominio raíz.
  4. Crear credenciales "OAuth client ID" (Web application) con la URI de redirección `https://<dominio>/auth/google/callback` (y `http://localhost:8000/auth/google/callback` para desarrollo).
  5. Cargar el client ID y el secret en el `.env` del VPS y volver a desplegar.

### Sincronización de documentación (`funwork:sync-docs` y conexiones de repositorio)
- `App\Actions\Notebooks\SyncDocsNotebookAction` recibe un mapa en memoria `array<string, string> $files` (`source_path => body`) y un argumento opcional `$preservedSourcePaths` (para conservar páginas existentes cuando algún archivo excede límites en descargas remotas), ordena las claves con `ksort(..., SORT_NATURAL | SORT_FLAG_CASE)`, hace upsert por `(notebook_id, source_path)` dentro de una transacción `DB::transaction`, conserva páginas manuales (`source_path` null) y poda las rutas ausentes.
- Comando `funwork:sync-docs {project : ID del proyecto} {--path= : carpeta de docs, por defecto base_path('docs')} {--area= : slug de área opcional}` (`App\Console\Commands\SyncDocsCommand`): lee el árbol local con `App\Actions\Notebooks\ReadDocsDirectoryAction` (excluyendo `archive/`) y delega en `SyncDocsNotebookAction`, manteniendo el mismo comportamiento e idempotencia.
- **Conexiones de repositorio GitHub (`RepositoryConnection`, `App\Actions\RepositoryConnections\*`, `App\Contracts\RepositoryDocsSource`):**
  - Un proyecto puede tener varias conexiones (una por `(project_id, area_id)` y como máximo una sin área). Sólo el dueño del proyecto puede listarlas, crearlas, editarlas, sincronizarlas manualmente o eliminarlas (`RepositoryConnectionPolicy`). Al eliminar una conexión se conservan el notebook y sus páginas.
  - `token` y `webhook_secret` usan el cast `encrypted` y `#[Hidden]`; `maskedToken()` expone únicamente `••••` + los últimos 4 caracteres. La validación de negocio vive en `ValidateRepositoryConnectionAction` y lanza subclases nombradas de `BusinessRuleException` (`InvalidRepositoryException`, `InvalidBranchException`, `InvalidDocsPathException`, `EmptyRepositoryTokenException`, `AreaDoesNotBelongToProjectException`, `DuplicateRepositoryConnectionException`). Al cambiar `repository`, `branch`, `docs_path` o `area_id` en `UpdateRepositoryConnectionAction`, se limpian `last_synced_sha` y `last_synced_at` y se encola `SyncRepositoryDocsJob`.
  - El puerto `App\Contracts\RepositoryDocsSource` (implementado por `App\Services\GitHub\GitHubTokenDocsSource`) obtiene el árbol recursivo completo del commit head (`MAX_FILES = 200`, `MAX_FILE_BYTES = 524_288`, omitiendo archivos que exceden el límite vía `skipped` y excluyendo `archive/`), traduciendo `401`/`403`/`404` en `RepositoryAccessDeniedException`, límites de tasa en `RepositoryRateLimitedException` y árboles truncados en `RepositoryTreeTruncatedException`.
  - **Webhook y job encolado (`GitHubRepositoryWebhookController`, `SyncRepositoryDocsJob`, `RepositoryConnectionBrokenNotification`):** `routes/webhooks.php` expone `POST /webhooks/github/repository-connections/{connection}` (`webhooks.github.repository-connections`), excluida de CSRF en `bootstrap/app.php`, sin sesión ni cookies (`SubstituteBindings` + `throttle:github-webhooks`). Verifica `X-Hub-Signature-256` en tiempo constante antes que nada (`401` si falla), responde `200` a `ping`, ignora conexiones `Broken`, ramas distintas o pushes que no tocan `docs_path`, y encola `SyncRepositoryDocsJob` (`202`). El job es `ShouldBeUniqueUntilProcessing` con middleware `WithoutOverlapping` por conexión, evita resincronizar el mismo SHA salvo si la conexión estaba `Broken`, nunca modifica ni borra páginas ante errores, marca `Broken` + notifica una sola vez al dueño en `401`/`403`/`404` (`database` + `WebPushChannel`), libera con retraso en rate limits y restaura `Active` limpiando `last_error` en cualquier sincronización exitosa.

### Archivos y carpetas
- Crear carpeta: el nombre es obligatorio y se valida.
- Borrado: prohibido si el archivo está en uso o en un proceso activo; en ese caso se devuelve un error explicativo.
- ZIP de carpetas y selección: se descarga de forma síncrona mediante `DownloadFilesZipAction`, empaquetando recursivamente las carpetas y leyendo cada archivo desde su propio disco (S3 o local). Si falta algún archivo solicitado, se aborta de forma segura y se devuelve un error de validación.
- Mover: no se permite mover al mismo directorio ni dentro de sí mismo o de una subcarpeta (la "paradoja Inception"). Si el nombre ya existe en el destino, se renombra solo: `name (1)`, `name (2)`…
- Renombrar: el nombre debe ser único entre archivos y carpetas del mismo directorio; la extensión se preserva; requiere permiso `update`.
- Búsqueda global: `LIKE` sobre `name` escapando comodines con `App\Support\QueryHelper::escapeLike` (`ESCAPE '!'`) e ignora `currentFolderId` mientras haya una búsqueda activa (commit `0cd9d7e`).

### Tareas
- Varios asignados por tarea (pivot `task_user`); el selector solo ofrece al usuario autenticado y `TaskForm` valida `assignedUserIds.*` contra `auth()->id()`.
- Estados y prioridades usan obligatoriamente los Backed Enums `App\Enums\TaskStatus` (`Todo`, `Doing`, `Done`) y `App\Enums\TaskPriority` (`Low`, `Medium`, `High`), casteados en `Task`, validados con `Rule::enum` en `TaskForm` y `ConvertInboxToTaskForm`, y verificados con `TaskStatus::tryFrom` antes de la transacción en `ReorderTasksAction` (`App\Actions\Tasks\ReorderTasksAction`). El dashboard aún filtra por `'completed'` (pendiente de unificar con `TaskStatus::Done`).
- Vencimientos y fecha local: `tasks.due_date` es `dateTime` (almacenado como `'Y-m-d 00:00:00'`) y se compara siempre por fecha (`whereDate`), nunca contra `now()`. La fecha local del usuario se calcula como `now(auth()->user()->timezone ?? config('app.timezone'))->toDateString()` centralizada en `App\Support\DateHelper::userToday()` y en `$user->localDate()`. Regla de vencimiento: una tarea se considera vencida ("Overdue") si su fecha es anterior al día local del usuario (`due_date < localToday`), y "de hoy" ("Due today") si coincide con el día local del usuario (`due_date == localToday`) (commit `ba699d3`).

### Importador de tareas desde NotebookLM (`ParseTaskImportAction`, `ImportTasksAction`, `projects.tasks.import-tasks`)
- Formato de línea Markdown: `- [ ] [AREA] Title — acceptance criterion — depende de: X`
  - Prefijo opcional: `- [ ]` o `- [x]`. El prefijo `- [x]` importa con estado `Done`; cualquier otra variante o la ausencia de prefijo importa como `Todo`.
  - Separadores admitidos: raya em `—`, raya en `–` o doble guión con espacios ` -- `.
  - La cláusula `depende de: X` (o `depends on: X`) es opcional; el valor `depende de: -` indica que no hay dependencia.
  - Se omiten silenciosamente líneas en blanco y se eliminan espacios sobrantes.
  - La etiqueta `[AREA]` es opcional y se resuelve mediante `Project::areaByKey()`.
- Validaciones por línea:
  - Errores (la línea no se importa): título ausente, criterio de aceptación ausente, o título mayor a 255 caracteres.
  - Advertencias (la línea sí se importa): etiqueta de área no encontrada (`"Area 'QA' not found — will be imported without area"` asignando `area_id = null`), o título ya existente en el proyecto de manera insensible a mayúsculas.
  - Máximo de 50 líneas no vacías por importación (error de validación sobre el textarea).
- Mapeo y persistencia:
  - `title` ← Title.
  - `description` ← criterio; si existe dependencia, se añade `\n\nDepende de: X`.
  - `status` ← `TaskStatus::Todo` o `TaskStatus::Done`; `priority` ← `TaskPriority::Low`.
  - `area_id` ← ID del área resuelta o `null`.
  - `position` ← `max(position) + 1` para ese proyecto y estado, incrementado correlativamente para cada tarea importada.
  - Asignación: el usuario autenticado se sincroniza en la tabla pivot `task_user`.
  - Ejecución atómica en `DB::transaction` y doble capa de autorización (`Gate::authorize('create', [Task::class, $project])` en la acción y `$this->authorize()` en el componente Livewire).

### Inbox
- Los ítems se convierten a otros elementos mediante modales.

### Decisiones (ADRs, `Decision`, `App\Actions\Decisions\*`)
- Modelo `Decision` con estado respaldado en el enum `App\Enums\DecisionStatus` (`Proposed`, `Accepted`, `Rejected`, `Superseded`), fecha opcional `decided_at`, secciones Markdown (`context`, `decision`, `consequences`) renderizadas con `App\Support\Markdown::toHtml()`, y referencia opcional `superseded_by_id` (con `nullOnDelete`).
- Numeración correlativa por proyecto (`UNIQUE(project_id, number)`): `CreateDecisionAction` asigna `number = max(number) + 1` dentro de `DB::transaction` con `lockForUpdate()`.
- Regla de reemplazo (`Superseded`): cuando `status` es `Superseded`, `superseded_by_id` es obligatorio, debe pertenecer al mismo proyecto y no puede apuntar a la misma decisión (`InvalidSupersedingDecisionException`). Al cambiar a otro estado, `superseded_by_id` se limpia a `null`.
- Autorización (`DecisionPolicy`): solo el dueño del proyecto puede listar (`viewAny`), crear (`create`), ver (`view`) y editar (`update`) decisiones. No existe borrado de decisiones (una decisión se reemplaza, nunca se elimina).

### Ask the Brain (`AiConnection`, `AiProvider`, `AiConversation`, `GenerateAiReplyJob`)
- **Conexiones por usuario (`App\Actions\AiConnections\*`, `AiConnectionPolicy`, `config/ai.php`):** cada usuario gestiona sus conexiones (`AiProvider` presets: `OpenAi`, `Anthropic`, `Gemini`, `DeepSeek`, `OpenRouter`, `OpenCode`, `Custom`). `Custom` requiere `base_url` HTTPS; los demás usan la URL configurada. `allow_paid_models` solo aplica a `OpenRouter` (falso por defecto); un único `is_default` por usuario; `api_key` cifrado (`encrypted`), oculto y visible solo enmascarado (`••••` + últimos 4 caracteres).
- **Puerto y adaptadores (`App\Contracts\AiProvider`, `App\Services\AiProviders\*`):** `AiProviderResolver` selecciona `AnthropicProvider` (`POST /v1/messages`, `x-api-key`, `anthropic-version`, `system` en nivel superior) para Anthropic y `OpenAiCompatibleProvider` (`POST /chat/completions`) para el resto, usando solo el HTTP client de Laravel y `FakeAiProvider` para tests. En OpenRouter envía la lista `:free` en `models` (añadiendo fallbacks pagos solo si `allow_paid_models` es true). Los errores `401`, `402`, `429`, `5xx` y timeout se mapean a excepciones de negocio (`AiKeyRejectedException`, `AiOutOfCreditException`, `AiRateLimitedException`, `AiProviderUnavailableException`) sin exponer llaves, cabeceras ni cuerpos en el mensaje.
- **Conversaciones, límite y ejecución en cola (`App\Actions\AiConversations\*`, `GenerateAiReplyJob`, `AiConversationPolicy`):** acceso limitado al dueño de la conversación mientras mantenga acceso de vista al proyecto (`ProjectPolicy::view`). `SendAiMessageAction` exige contenido no vacío hasta `MAX_CONTENT_LENGTH = 4000`, impide enviar si hay una respuesta `Pending`, aplica el `RateLimiter` `ai-messages` (`MAX_MESSAGES_PER_HOUR = 30`), titula conversaciones nuevas desde la primera pregunta y despacha `GenerateAiReplyJob` (`ShouldBeUnique`, `tries = 1`, `timeout = 90`, `failed()` marca la respuesta pendiente como `Failed` con mensaje genérico seguro). `BuildAiChatMessagesAction` reconstruye en cada respuesta el contexto vivo con `BuildProjectContextAction` (`MAX_CONTEXT_CHARS = 24000`, `MAX_HISTORY_CHARS = 12000`).

### Cuenta y digest matutino
- Registro público desactivado (Fortify) hasta que exista el multiusuario (Fase 5); los usuarios nuevos se crean a mano.
- Avatares en S3 con URLs temporales firmadas (el bucket es privado y no se usan ACL públicas).
- **Scopes compartidos de vencimiento en `Task`:** `Task::open()`, `Task::overdue($localToday)`, `Task::dueToday($localToday)`, `Task::urgent($localToday)` y `Task::dueSoon($localToday, $days = 3)` centralizan el cálculo de tareas abiertas por fecha local (`DateHelper::userToday()` / `$user->localDate()`), reutilizados tanto por `Project::dashboardStats()` y el panel del proyecto como por el digest diario.
- **Agregador del digest (`BuildDailyDigestAction`, `DailyDigestData`):** compila únicamente proyectos activos del usuario (`$user->projects()->whereNull('archived_at')`), excluyendo tareas `Done`, segmentado en vencidas, para hoy, próximos 3 días e ítems de inbox sin procesar. Si las cuatro secciones están vacías, `DailyDigestData::isEmpty()` permite suprimir el envío.
- **Programación horaria y despacho (`SendDailyDigestCommand`, `SendUserDailyDigestJob`, `DailyDigestNotification`):** `routes/console.php` ejecuta `funwork:send-daily-digest` cada hora (`->hourly()`). El comando evalúa `now($user->timezone)` contra `digest_hour` y evita duplicados verificando `last_digest_sent_at` en la fecha local del usuario (`--user=` y `--force` permiten pruebas manuales omitiendo hora y guardia diaria), actualizando `last_digest_sent_at` incluso cuando `SendUserDailyDigestJob` suprime un digest vacío. `DailyDigestNotification` persiste en el canal `database` con enlaces profundos a `show.task`, `project.inbox` y `notifications.index`, y añade `WebPushChannel` solo cuando el usuario tiene suscripciones activas (`User::pushSubscriptions()`).
- **Web Push (`laravel-notification-channels/webpush`):** `User` usa `HasPushSubscriptions`; `POST /settings/notifications/push-subscription` (`StorePushSubscriptionRequest` + `App\Actions\Notifications\SavePushSubscriptionAction`) registra/actualiza suscripciones en `push_subscriptions`, y `DELETE /settings/notifications/push-subscription` (`DeletePushSubscriptionRequest`) elimina por `endpoint` limitado al usuario autenticado. `toWebPush()` envía un payload mínimo sin detalles privados de tareas (`title: "Keystone Daily Digest"`, resumen por conteos, `icon: "/apple-touch-icon.png"`, `data.url: route('notifications.index')`). El canal elimina automáticamente suscripciones expiradas (`404` / `410` vía `ReportHandler`). En producción, generar llaves VAPID una sola vez con `php artisan webpush:vapid --show` y copiar `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` y `VAPID_SUBJECT` al `.env` del VPS (`~/funwork/.env`).

### API tokens y servidor MCP (`laravel/mcp`, `KeystoneServer`)
- **Emisión y almacenamiento (`CreateApiTokenAction`, `ApiToken`):**
  - El usuario gestiona sus tokens en Settings → Integrations (`settings/integrations`).
  - Cada token se genera con prefijo `fw_` + 40 caracteres aleatorios (`ApiToken::TOKEN_PREFIX . Str::random(40)`), se muestra en texto plano una única vez al crearlo y se persiste en `api_tokens.token` únicamente como hash SHA-256 (`ApiToken::hashToken()`).
  - La revocación elimina el registro de `api_tokens` (filtrando por `user_id = auth()->id()`) e invalida el acceso de inmediato.
- **Transporte y autenticación HTTP (`POST /mcp/keystone`, `AuthenticateMcpWithApiToken`):**
  - El servidor es exclusivamente HTTP; no se habilita transporte local (`stdio`) porque este no transporta tokens de API y dejaría las herramientas desautenticadas.
  - La ruta en `routes/ai.php` aplica limitación de tasa `throttle:60,1` antes de la autenticación, respondiendo `429 Too Many Requests` a partir de la petición 61 en un minuto.
  - Extrae el header `Authorization: Bearer <token>`, calcula su hash SHA-256, verifica que el token exista y no esté vencido (`expires_at`), actualiza `last_used_at` (con debounce a un máximo de una actualización por minuto mediante `ApiToken::TOUCH_INTERVAL_MINUTES`) e inyecta el usuario en `Auth::setUser($user)` y `$request->setUserResolver(...)` de forma segura para Laravel Octane (sin estado estático entre requests). Si falta o es inválido, responde `401 Unauthorized`.
- **Herramientas expuestas en `KeystoneServer` (`app/Mcp/Tools/*`):**
  - `list_projects`: lista los proyectos del usuario autenticado (`$user->projects()`, excluyendo archivados por defecto salvo `include_archived = true`) junto con sus áreas configuradas. Autoriza `ProjectPolicy::viewAny`.
  - `list_tasks`: lista las tareas de un proyecto (`project_id`), con filtros opcionales por `status` (`TaskStatus`) y `area` (slug resuelto con `Project::areaByKey()` o `"none"` para tareas sin área). Autoriza `ProjectPolicy::view`.
  - `get_task`: devuelve el detalle completo de una tarea (`task_id`). Autoriza `TaskPolicy::view`.
  - `update_task_status`: actualiza el estado de una tarea (`task_id`, `status` validado con `Rule::enum(TaskStatus::class)`), devolviendo el detalle completo de la tarea (`taskDetail`). Autoriza `TaskPolicy::update`.
  - `update_task_description`: reemplaza la descripción en Markdown (brief técnico) de una tarea existente (`task_id`, `description` validada hasta `Task::MAX_DESCRIPTION_LENGTH = 65535`), devolviendo el detalle completo de la tarea (`taskDetail`). Autoriza `TaskPolicy::update`.
  - `add_task`: crea una tarea en un proyecto (`project_id`, `title`, `description`, `area` opcional resuelta por `areaByKey()`, `status`, `priority`, `due_date`), calcula `position = max(position) + 1` para ese estado y sincroniza al usuario autenticado en `task_user` dentro de `DB::transaction`. Autoriza `TaskPolicy::create`.
  - `add_inbox_item`: captura un ítem en el inbox del proyecto (`project_id`, `content` máx 1000 caracteres). Autoriza `InboxItemPolicy::create`.
  - `list_inbox_items`: lista los ítems no eliminados del inbox del proyecto (`project_id`) del usuario autenticado ordenados del más reciente al más antiguo. Autoriza `ProjectPolicy::view`.
  - `read_notebook`: exporta un notebook a Markdown reutilizando `BuildNotebookExportAction` (por `notebook_id`, o por `project_id` + `name`). Autoriza `NotebookPolicy::view`.
  - `list_decisions`: lista las decisiones (ADRs) de un proyecto (`project_id`) ordenadas por `number`, con filtro opcional por `status` (`DecisionStatus`). Autoriza `DecisionPolicy::viewAny`.
  - `get_decision`: devuelve el detalle completo de un ADR (`decision_id`), incluyendo `context`, `decision`, `consequences`, `decided_at`, `superseded_by_id` y el resumen `superseded_by`. Autoriza `DecisionPolicy::view`.
  - `log_decision`: registra una nueva decisión (ADR) en un proyecto (`project_id`, `title`, `context`, `decision`, `consequences`, `status` opcional entre `Proposed`, `Accepted` y `Rejected` con default `Proposed`, y `decided_at` opcional que toma hoy para `Accepted`/`Rejected` y `null` para `Proposed`) reutilizando `CreateDecisionAction`. Autoriza `DecisionPolicy::create` y devuelve `decisionDetail`.
  - `propose_decision_change`: herramienta de solo lectura que previsualiza cambios parciales (`decision_id`, `title`, `status`, `context`, `decision`, `consequences`, `decided_at`, `superseded_by_id`) mediante `UpdateDecisionAction::preview()` sin escribir en base de datos, validando autorización y reglas de `Superseded` y devolviendo `applied: false`, `requires_confirmation: true`, `changes`, `current` y `proposed`.
  - `update_decision`: aplica cambios parciales a un ADR existente mediante `UpdateDecisionAction` solo cuando `confirmed: true` es enviado explícitamente; sin `confirmed: true` rechaza la operación sin escribir en base de datos. Autoriza `DecisionPolicy::update` y devuelve `decisionDetail`.
- **Clase base de herramientas (`KeystoneTool`) y presentador (`McpPresenter`):**
  - Todas las herramientas en `app/Mcp/Tools/*` extienden `App\Mcp\Tools\KeystoneTool` aplicando el patrón Template Method: el método final `handle(Request $request): Response` valida la autenticación del usuario (`'Unauthenticated.'` si no existe) e invoca `execute(Request $request, User $user): Response`.
  - Centralización de excepciones en `handle()`: traduce `AuthorizationException` al mensaje de autorización configurado en la herramienta (`$authorizationMessage`) y `ModelNotFoundException` a `"<Model> not found."` (`Project not found.`, `Task not found.`, `Notebook not found.`, `Decision not found.`), permitiendo que las herramientas usen `findOrFail()` y `Gate::authorize()` directamente sin bloques `try/catch`. Cualquier error inesperado (como `RuntimeException`) no es atrapado por la herramienta y se propaga para ser registrado sin ser silenciado.
  - Serialización unificada con `McpPresenter` (`app/Mcp/Support/McpPresenter.php`): ninguna herramienta construye arrays de recursos a mano. Todas delegan la estructura de salida al presentador (`project`, `taskSummary`, `taskDetail`, `inboxItem`, `area`, `decisionSummary`, `decisionDetail`), garantizando consistencia en las respuestas. Las herramientas `update_task_status` y `update_task_description` devuelven la estructura completa de `taskDetail` idéntica a `get_task` y `add_task`, y `get_decision`, `log_decision` y `update_decision` devuelven `decisionDetail` (incluyendo `superseded_by_id` y `superseded_by`).

