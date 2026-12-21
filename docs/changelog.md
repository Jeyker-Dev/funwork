# Changelog

## 2026-12-21

- **Herramientas MCP para leer, proponer y actualizar decisiones (`KeystoneServer`, `GetDecisionTool`, `ProposeDecisionChangeTool`, `UpdateDecisionTool`, `DecisionChangeData`, `UpdateDecisionAction`, `McpPresenter`, `tests/Feature/Mcp/DecisionToolsTest.php`):**
  - Nueva herramienta de solo lectura `get_decision` que devuelve el detalle completo de un ADR (`decisionDetail`), incorporando `superseded_by_id` y el resumen `superseded_by` en `McpPresenter::decisionDetail()`.
  - Nueva herramienta de solo lectura `propose_decision_change` que previsualiza cambios parciales de texto, estado, fecha o reemplazo mediante `UpdateDecisionAction::preview()` (validando `DecisionPolicy::update` y las reglas de `Superseded`) sin escribir en base de datos, devolviendo `applied: false`, `requires_confirmation: true` y el diff por campo.
  - Nueva herramienta `update_decision` que aplica cambios parciales a un ADR mediante `UpdateDecisionAction` únicamente cuando recibe `confirmed: true` (tras confirmación explícita del usuario en el chat); sin `confirmed: true` rechaza la petición sin persistir cambios, y rechaza reemplazos faltantes, propios, inexistentes o de otro proyecto con `InvalidSupersedingDecisionException`.
- **Formulario de ADRs más cómodo con vista previa Markdown (`DecisionForm`, `components/projects/decisions/form-fields.blade.php`, `pages::projects.decisions.index`, `pages::projects.decisions.show`):**
  - El formulario compartido para crear y editar decisiones amplía los textareas de `Context`, `Decision` y `Consequences` a 8 filas y agrega un selector segmentado `Write` / `Preview` por sección reutilizando el patrón de `pages::projects.notebooks.pages.editor` (`App\Support\Markdown::toHtml()` vía `DecisionForm::previewHtml()`, sincronización con `$wire.$commit()` al pasar a `Preview`, estado vacío `"Nothing to preview"` y ancho ampliado en modales para tablet y escritorio).

## 2026-12-16

- **Sincronización de pasos del plan por bloque fijo en runs sin ACP `plan` (T10, `AgentKind::supportsAcpPlan()`, `AgentRunPlanBlock`, `SyncAgentRunPlanFromOutputAction`, `pages::projects.tasks.runs.show`):**
  - Los agentes que no emiten eventos ACP `plan` (`Antigravity` y `ClaudeCode`) reciben en el prompt del run (`AgentRun::formattedPrompt()`) los pasos actuales de la tarea y la instrucción de cerrar su respuesta con un bloque JSON ` ```keystone-plan`.
  - Al finalizar el run (`FinishAgentRunAction` en `Completed`) o quedar en espera del usuario (`MarkAgentRunWaitingAction`), `SyncAgentRunPlanFromOutputAction` valida el bloque todo o nada: si es válido aplica coincidencias y extras mediante `ApplyAgentRunPlanAction`; si falta o tiene formato inválido no modifica pasos ni extras y guarda un motivo corto en `agent_runs.plan_warning`, visible como aviso en la tarjeta **Plan** de la vista del run.
  - Los agentes con ACP `plan` (`OpenCode`, `Codex`) y cualquier run que ya haya recibido eventos ACP `plan` conservan sin cambios el flujo por eventos.

## 2026-11-30

- Eliminado el alias temporal `POST /mcp/funwork` (`mcp.funwork`); el servidor MCP solo responde en `POST /mcp/keystone` y la ruta antigua devuelve 404.

## 2026-11-28

- **Ask the Brain** (`AiConnection`, `AiProvider`, `AiConversation`, `AiMessage`, `GenerateAiReplyJob`, `settings.ai-connections`, `pages::projects.ask`, commits `a54802d`, `bc2645b`, `3ddaa11`, `8563e24`, `39ad9e8`):
  - Nueva tarjeta **AI connections** en `Settings → Integrations` para que cada usuario conecte sus propias API keys (OpenAI, Anthropic, Google Gemini, DeepSeek, OpenRouter, OpenCode o Custom compatible con OpenAI), marcando una conexión por defecto; las llaves se almacenan cifradas con el cast `encrypted`, se muestran enmascaradas (`••••` + últimos 4 caracteres) y nunca se devuelven al navegador ni a logs. OpenRouter limita las peticiones a modelos `:free` por defecto e incluye un interruptor por conexión (apagado por defecto) para habilitar fallback pago.
  - Nuevo puerto `App\Contracts\AiProvider` con adaptadores `OpenAiCompatibleProvider` y `AnthropicProvider` (`AiProviderResolver` + `FakeAiProvider` para tests) y mapeo explícito de errores `401`/`402`/`429`/timeout/`5xx` a excepciones de negocio con mensajes seguros para el usuario.
  - Nuevo chat **Ask** por proyecto (`/projects/{project}/ask/{conversation?}`, enlace en barra lateral con ícono `sparkles`) con historial guardado por usuario y proyecto, renombrado inline, borrado con confirmación, cajón lateral en mobile, preguntas de ejemplo en chats vacíos, formato Markdown con chips para referencias (`ADR-###`, tareas y títulos citados), copia al portapapeles, reintento ante fallos y respuestas en segundo plano (`GenerateAiReplyJob` + `wire:poll.2s` solo mientras hay una respuesta pendiente) fundamentadas en el contexto vivo del proyecto (`BuildProjectContextAction`).

## 2026-11-27

- Rebrand visual de nivel 1 a **Keystone** ("Every project, every agent, one context.") con paleta cobalto (`#2B59C3` en claro, `blue-400` en oscuro; `resources/css/app.css`, `DESIGN.md`, `resources/views/*`, `app/Data/Projects/HistoryEventData.php`, manteniendo intactos los colores semánticos de `TaskStatus` y `TaskPriority`).
- Renombre visible a Keystone en vistas, correos/push (`DailyDigestNotification`, `public/sw.js`), exportaciones y sincronización de notebooks (`BuildNotebookExportAction`, `SyncNotebookToGoogleDocAction`), `.env.example` (`APP_NAME=Keystone`) y documentación (`AGENTS.md`, `docs/`).
- Renombre del servidor MCP a `KeystoneServer` (`KeystoneTool`, `KickoffPrompt`, herramientas en `app/Mcp/Tools/*`) expuesto en `POST /mcp/keystone` (`mcp.keystone`), conservando `POST /mcp/funwork` (`mcp.funwork`) como alias temporal para configuraciones existentes.

## 2026-11-26

- Sincronización automática de documentación desde repositorios GitHub (`RepositoryConnection`, `GitHubTokenDocsSource`, `GitHubRepositoryWebhookController`, `SyncRepositoryDocsJob`, `projects.repository-connections`, `pages::projects.notebooks.index`):
  - Nueva tarjeta **Repositories** en Project Settings (`/projects/{project}/settings#repositories`) para conectar repositorios de GitHub (`owner/name`, rama, carpeta `docs/`, área opcional y personal access token cifrado mostrando solo los últimos 4 caracteres), con panel lateral de creación/edición, botón **Sync now**, guía en 3 pasos, URL y secreto de webhook copiables/regenerables y revocación con confirmación que conserva los notebooks existentes.
  - Nuevo endpoint webhook público sin estado (`POST /webhooks/github/repository-connections/{connection}` en `routes/webhooks.php`) con verificación HMAC SHA-256 (`X-Hub-Signature-256`), límite de tasa por conexión y exclusión CSRF; al recibir pushes hacia la rama configurada que afecten la carpeta de docs, encola `SyncRepositoryDocsJob` (`ShouldBeUniqueUntilProcessing` + `WithoutOverlapping`) obteniendo el árbol completo vía GitHub Git Trees API sin depender de GitHub Actions.
  - Manejo de fallos sin borrar ni alterar páginas existentes: respuestas `401`/`403`/`404` marcan la conexión como `Broken`, guardan un resumen seguro en `last_error`, notifican al dueño una sola vez (`RepositoryConnectionBrokenNotification` por base de datos y Web Push) y muestran un aviso con acceso directo a **Update token**.
  - Renovación del estado vacío de Notebooks (`pages::projects.notebooks.index`) con dos opciones: **Write in FunWork** y **Connect a repository**, enlazando a la sección Repositories de ajustes del proyecto.

## 2026-11-24

- Proxy de entrada compartido fuera de FunWork: el servicio `caddy` sale de `compose.prod.yml` y pasa a un stack propio en `~/proxy` del VPS, dueño de los puertos 80/443 y de los certificados (sigue usando el volumen `funwork_caddy_data`). La red `edge` ahora es externa: la crea el stack del proxy y FunWork solo se une. Cada dominio es un archivo en `~/proxy/sites/`, así que agregar o cambiar un sitio no requiere desplegar FunWork.

## 2026-11-21

- Rediseño del login y pantallas de autenticación (`layouts/auth/split.blade.php`, `pages/auth/login.blade.php`, `components/auth/board-preview.blade.php`, `components/app-logo-icon.blade.php`, `resources/css/app.css`, `DESIGN.md`, `docs/areas/design.md`):
  - Nuevo layout dividido con el formulario alineado a la izquierda, logo vectorial adaptable a modo claro y oscuro sin fondo gris, y vista previa animada del tablero (`Projects / Website relaunch`) a la derecha en escritorio (oculta en `< lg` y respetando `prefers-reduced-motion`).
  - Nuevo estilo global de botón primario (`[data-flux-button]`) con degradado `#ff6d00` → `#ff8a3d` (hover `#f45f00` → `#ff7a24`) y texto `#431407` semibold para cumplir contraste ≥4.5:1 en claro y oscuro, junto con alcance de `[data-current]` a ítems de barra lateral y listas de navegación para no resaltar el enlace del logo.

## 2026-11-18

- Digest diario — Web Push en navegador y service worker (`laravel-notification-channels/webpush`, `public/sw.js`, `PushSubscriptionController`, `pages::settings.notifications`):
  - Soporte para suscripciones Web Push por usuario (`POST`/`DELETE /settings/notifications/push-subscription`), canal condicional `WebPushChannel` con payload mínimo por conteos y limpieza automática de suscripciones expiradas (`404`/`410`).
  - Nuevo service worker `public/sw.js` y sección "Browser notifications" en `Settings → Notifications` con permiso bajo clic explícito, estados del navegador, botón de desactivación, nota para iOS Home Screen y ocultamiento automático si faltan llaves VAPID.

## 2026-11-17

- Digest diario — scheduler horario, notificación en base de datos, campana en cabecera y página de notificaciones (`SendDailyDigestCommand`, `SendUserDailyDigestJob`, `DailyDigestNotification`, `layout.notification-bell`, `pages::notifications.index`):
  - Registro horario de `funwork:send-daily-digest` (`{--user=} {--force}`) en `routes/console.php`, despachando `SendUserDailyDigestJob` según hora y fecha local del usuario y registrando `last_digest_sent_at` incluso cuando el digest se suprime por estar vacío.
  - Nueva `DailyDigestNotification` (`ShouldQueue`, canal `database`) con resumen y enlaces profundos a tareas e inbox, campana reactiva `<livewire:layout.notification-bell />` en cabeceras y página `/notifications` (`notifications.index`).
- Digest diario — dominio, agregador y preferencias de usuario (`BuildDailyDigestAction`, `DailyDigestData`, `pages::settings.notifications`):
  - Nueva migración en `users` (`digest_enabled`, `digest_hour`, `last_digest_sent_at`), scopes compartidos de vencimiento en `Task` reutilizados por el dashboard del proyecto y nuevo agregador `BuildDailyDigestAction` por proyectos activos y zona horaria del usuario.
  - Nueva página `Settings → Notifications` (`/settings/notifications`) para activar el resumen matutino y elegir la hora de entrega preferida.
- Módulo **Decisions** de FunWork como única fuente de verdad para ADRs (`docs/README.md`, `docs/01-architecture.md`, `docs/roadmap.md`, `AGENTS.md`, `docs/archive/decisions/`):
  - Migración de los ADRs en Markdown al módulo Decisions del proyecto FunWork (archivados como solo lectura en `docs/archive/decisions/`).
  - Actualización de la documentación y guías de agentes para consultar (`list_decisions`) y registrar (`log_decision`) ADRs directamente en FunWork.
  - Corrección en `docs/areas/backend.md` sobre `NotebookPageCannotBeEmptyException` (heredera de `App\Exceptions\BusinessRuleException`).

## 2026-11-16

- Herramientas MCP `log_decision` y `list_decisions` (`FunWorkServer`, `LogDecisionTool`, `ListDecisionsTool`, `McpPresenter`, `tests/Feature/Mcp/DecisionToolsTest.php`):
  - Nueva herramienta `log_decision` para registrar decisiones (ADRs) desde agentes validando `Proposed`, `Accepted` o `Rejected` (sin `Superseded`), asignando `decided_at` al día actual cuando es `Accepted` o `Rejected` y `null` cuando es `Proposed`, delegando numeración correlativa y autorización en `CreateDecisionAction`.
  - Nueva herramienta de solo lectura `list_decisions` para listar los ADRs de un proyecto ordenados por `number` con filtro opcional por estado y autorización `DecisionPolicy::viewAny`.
  - Incorporación de `McpPresenter::decisionSummary()` y `McpPresenter::decisionDetail()` y registro en `FunWorkServer`.
- Consolidación del despliegue a producción en `git ship` (`scripts/deploy.sh`) y limpieza de workflows en `.github/workflows/`:
  - Eliminación de los workflows redundantes de despliegue y sincronización de documentación en GitHub Actions para dejar `git ship` como único camino de deploy al VPS.
  - Restricción de CI (`lint.yml` y `tests.yml`) a `push` y `pull_request` sobre `master`, retirando las ramas obsoletas.
  - Actualización de `docs/01-architecture.md` y `docs/roadmap.md` para reflejar el flujo único de despliegue y CI en `master`.
- Vista previa Markdown en el editor de páginas de notebooks (`pages::projects.notebooks.pages.editor`, `tests/Feature/NotebookPageEditorTest.php`):
  - Selector segmentado `Write` / `Preview` junto al título de la página (por defecto `Write`, recordado en la sesión con Alpine) y atajo de teclado `Ctrl/Cmd+Shift+P` activo solo mientras la página del editor está abierta.
  - Renderizado en servidor mediante la propiedad computada `previewHtml` usando `App\Support\Markdown::toHtml()` dentro de `.markdown-content` (con scroll horizontal para bloques de código y tablas, y mensaje atenuado `"Nothing to preview"` cuando el cuerpo está vacío), sincronizando cambios pendientes al pasar a `Preview` y preservando intacto el autoguardado en Markdown crudo dentro de `content['body']`.

## 2026-11-13

- Módulo Brain / Decisiones — creación, edición y transiciones de estado (`DecisionForm`, `pages::projects.decisions.index`, `pages::projects.decisions.show`):
  - Nuevo Form Object compartido `App\Livewire\Forms\DecisionForm` y parcial reutilizable `<x-projects.decisions.form-fields>` para crear decisiones desde modal en el listado y editarlas desde modal en la vista de detalle.
  - Validación de campos requeridos, selección condicional de decisión reemplazante cuando el estado es `Superseded` (mismo proyecto, sin auto-reemplazo), manejo de `BusinessRuleException` en los componentes y pruebas en Pest.
- Módulo Brain / Decisiones — listado, vista de detalle y navegación (`pages::projects.decisions.index`, `pages::projects.decisions.show`, `routes/web.php`, `sidebar.blade.php`):
  - Nueva página de listado `/projects/{project}/decisions` (`project.decisions`) con código correlativo (`ADR-001`), título, badge de estado, fecha `decided_at` y filtro reactivo por estado (`DecisionStatus`).
  - Nueva página de detalle `/projects/{project}/decisions/{decision}` (`project.decisions.show`) con `scopeBindings()`, renderizado seguro de Markdown (`.markdown-content`) para Context, Decision y Consequences, y enlace a la decisión reemplazante cuando está `Superseded`.
  - Enlace "Decisions" agregado al sidebar de proyecto junto a Notebooks.
- Módulo Brain / Decisiones — dominio y helper compartido de Markdown (`App\Support\Markdown`, `Decision`, `DecisionStatus`, `DecisionPolicy`, `CreateDecisionAction`, `UpdateDecisionAction`):
  - Extracción del renderizado seguro de Markdown desde `Task` hacia `App\Support\Markdown::toHtml()` (`html_input => 'strip'`, `allow_unsafe_links => false`, `max_nesting_level => 10`), manteniendo intacto el comportamiento de `Task::description_html`.
  - Creación de la tabla `decisions` con clave única `(project_id, number)`, modelo `Decision`, enum `DecisionStatus`, factory con estados, `DecisionPolicy` (solo dueño, sin borrado) y acciones invocables para crear decisiones con numeración secuencial por proyecto bajo `lockForUpdate()` y actualizarlas validando la regla `Superseded`.

## 2026-11-12

- Proxy de entrada independiente en producción: Caddy deja de vivir dentro del contenedor de FunWork y pasa a ser el servicio `caddy` de `compose.prod.yml`, dueño de los puertos 80/443 y de los certificados (se reutiliza el volumen `caddy_data`). `app` sirve HTTP en el puerto 8000 dentro de las redes `funwork` y `edge`, y Laravel confía en los encabezados del proxy. Así otros servicios del VPS, como la API de las apps móviles, pueden compartir los puertos 80/443.

- Cobertura de pruebas de comportamiento para búsqueda global y panel de proyecto (`ProjectFinderTest`, `ShowProjectsTest`, `ShowDashboardTest`):
  - En `⚡project-finder` y `⚡show-projects`, se agregaron pruebas de aislamiento por propietario (los proyectos de otros usuarios nunca aparecen en el listado ni al buscar), exclusión efectiva del proyecto actual cuando su nombre coincide con la búsqueda, límite de 3 resultados en el selector del header, enlaces a `projects.show` y omisión de fecha de vencimiento cuando `due_at` es nulo.
  - En el panel de proyecto (`⚡show.blade.php`), se agregaron pruebas de saludo con el nombre visible del usuario, renderizado de métricas con respaldo al total de tareas abiertas cuando no hay tareas para hoy, exclusión de tareas futuras o sin fecha en "Urgent Tasks" (orden ascendente por vencimiento y límite de 5), estados vacíos de tareas urgentes y actividad reciente, enlace "View All" hacia tareas y límite de 5 elementos en actividad reciente.
  - Se verificó que `resources/views/dashboard.blade.php` (placeholder del starter kit) no tiene ruta registrada en `routes/web.php`, aunque `route('dashboard')` sigue referenciada en `resources/views/welcome.blade.php` y `resources/views/pages/settings/⚡profile.blade.php`.

- Alineación de Actions con la convención invocable (`app/Actions/*`, `laravel-conventions`):
  - Todas las clases en `app/Actions` (salvo `app/Actions/Fortify`, que responde a contratos del paquete) exponen únicamente `__invoke()`, eliminando `execute()` y la duplicidad de APIs. Se actualizaron todos los puntos de llamada (vistas Livewire SFC, controladores, Jobs, herramientas MCP, otras Actions y tests) para invocar la acción directamente (`($this->action)(...)` o `app(Action::class)(...)`).
  - Reubicación de `ReorderTasks` a `App\Actions\Tasks\ReorderTasksAction` (`app/Actions/Tasks/ReorderTasksAction.php`), actualizando sus componentes Livewire consumidores (`⚡show-tasks`, `⚡task-board`) y sus tests asociados.
  - Eliminación de la clase base abstracta prematura `BusinessRuleException`; `NotebookPageCannotBeEmptyException` pasa a extender `DomainException` directamente manteniendo su mensaje de dominio.
  - Remoción de la verificación innecesaria de `$notebook &&` en `SaveNotebookPageAction`, asumiendo el contrato de integridad donde una página siempre pertenece a un notebook.

- Extracción de lógica de negocio de vistas SFC Livewire a Actions y métodos de modelo (`CreateNotebookPageAction`, `SaveNotebookPageAction`, `DeleteNotebookPageAction`, `Project::dashboardStats()`):
  - En el editor de páginas de notebooks (`⚡editor.blade.php`), la creación de la siguiente página incrementando correlativamente el orden delega a `CreateNotebookPageAction`; la regla que prohíbe páginas vacías salvo que sea la única del cuaderno se extrae a `SaveNotebookPageAction` lanzando la excepción de dominio `NotebookPageCannotBeEmptyException` (heredando de `BusinessRuleException`), la cual es atrapada por el componente para notificar al usuario sin alterar el estado en la acción; la resolución de la página de reemplazo tras borrar se traslada a `DeleteNotebookPageAction` y `NotebookPage::fallbackPageAfterDelete()`; y las excepciones inesperadas durante el guardado se registran en logs con contexto (`page_id`, excepción) sin silenciarse.
  - En el panel del proyecto (`⚡show.blade.php`), el cálculo de métricas de tareas e inbox delega a `$project->dashboardStats()`, utilizando la relación `inboxItems` en lugar de invocar `InboxItem::where` desacoplado del modelo y respetando la zona horaria del usuario para tareas vencidas o del día.
  - Cobertura con pruebas en Pest para cada acción y método (`CreateNotebookPageActionTest`, `SaveNotebookPageActionTest`, `DeleteNotebookPageActionTest`, `ProjectStatsTest`, y casos de borrado y errores inesperados en `NotebookPageEditorTest`).

- Refactorización de herramientas MCP con clase base abstracta y presentador (`FunWorkTool`, `McpPresenter`, `app/Mcp/Tools/*`): unificación del flujo de ejecución mediante el patrón Template Method en `FunWorkTool::handle()` (resolución de usuario autenticado y traducción centralizada de `AuthorizationException` y `ModelNotFoundException`, dejando propagar errores inesperados sin atraparlos). Las 8 herramientas implementan `execute()`, utilizan `findOrFail()` y `Gate::authorize()` directamente sin bloques try/catch repetidos, y delegan la serialización de recursos a `McpPresenter` (incorporando `inboxItem()` y unificando las respuestas de `update_task_status` y `update_task_description` con la estructura completa de `taskDetail`).
- Carga diferida (lazy-mount) del slider de tareas ocultas (`<x-projects.tasks.slider>`): los componentes Livewire internos (`⚡slider-filters`, `⚡slider-tasks`, `⚡slider-pagination`) se configuran con el atributo `lazy` para evitar su montaje y consultas a la base de datos durante la carga inicial del tablero (`⚡task-board`) y del indicador (`⚡task-more-indicator`), cargándose únicamente cuando el modal flyout es abierto por el usuario. Se mantiene la reactividad completa de filtros y paginación una vez abierto, con pruebas en Pest que verifican la ausencia de consultas y marcado en la carga inicial y el renderizado directo.
- Escape de comodines LIKE en la búsqueda de proyectos (⚡project-finder, ⚡show-projects): los caracteres especiales (`%` y `_`) ingresados por el usuario se tratan como texto literal en lugar de comodines de coincidencia total, evitando que la búsqueda devuelva todos los proyectos al ingresar `%` o coincidencias espurias con `_`.

## 2026-11-11

- Descarga síncrona de carpetas en ZIP y eliminación de código asíncrono muerto (`pages::projects.files.index`, `folder-card`, `DownloadFilesZipAction`): consolidación de la descarga de carpetas como operación síncrona mediante `DownloadFilesZipAction` (recursiva, contemplando el disco de cada archivo y compatible con S3). Se renombra `downloadFolderAsync` a `downloadFolder` en el componente y tarjeta de carpetas, se remueven mensajes que sugerían procesamiento en segundo plano y se eliminan el job muerto `CreateFolderZipJob`, sus notificaciones y tests.
- Herramienta MCP `update_task_description` (`FunWorkServer`, `app/Mcp/Tools/UpdateTaskDescriptionTool.php`, `app/Data/Mcp/UpdateTaskDescriptionData.php`): nueva herramienta que permite a agentes externos reemplazar la descripción (brief técnico en Markdown) de una tarea existente sin duplicarla. Valida autenticación, existencia de la tarea, autorización vía `TaskPolicy::update`, longitud máxima del campo (`65535` caracteres) y devuelve la misma estructura JSON que `update_task_status`.
- Retiro de `docs/tasks/` y migración del backlog y sprint a FunWork (`docs/README.md`, `docs/roadmap.md`): eliminación de `docs/tasks/backlog.md` y `docs/tasks/sprint-actual.md`. El backlog y el sprint actual pasan a gestionarse directamente en la aplicación FunWork (proyecto "FunWork"), donde los agentes consultan, crean y actualizan tareas a través del servidor MCP (`FunWorkServer`). Actualización de la documentación del proyecto y roadmap para reflejar el nuevo ciclo de trabajo.
- Renderizado de descripciones de tareas en Markdown y extractos acotados en tarjetas (`app/Models/Task.php`, `⚡show.blade.php`, `⚡show-tasks.blade.php`, `⚡task-board.blade.php`, `resources/css/app.css`): soporte de CommonMark seguro mediante los accessors `description_html` (con `html_input => 'strip'`, `allow_unsafe_links => false` y `max_nesting_level => 10`) y `description_excerpt` (texto plano squished de ~2 líneas con `line-clamp-2` en tarjetas de lista y tablero). La página de detalle formatea código monoespaciado y diagramas ASCII con scroll horizontal (`overflow-x-auto`), tablas, listas y títulos en modo claro/oscuro mediante `.markdown-content`, mientras que el textarea de edición preserva el Markdown crudo. Tests de Pest cubriendo renderizado, XSS (scripts, enlaces javascript y atributos) y componentes Livewire.

## 2026-11-10

- Deploy manual seguro en `scripts/deploy.sh` (backup previo a migración y migración previa a levantar la app): nuevo orden en el bloque remoto por SSH que aborta ante cualquier fallo antes de afectar los contenedores en ejecución (`set -euo pipefail`):
  1. Construcción de `funwork:<sha>` y exportación de `APP_IMAGE="funwork:<sha>"`.
  2. Preflight de base de datos: levanta MySQL (`up -d mysql`) y reintenta con `mysqladmin ping` hasta que esté listo.
  3. Backup transaccional en `~/funwork/backups/backup_YYYYMMDD_HHMMSS_<sha>.sql.gz` vía `mysqldump` comprimido con gzip directo a archivo temporal `.tmp`, renombrando solo en éxito y conservando únicamente los 10 backups más recientes coincidentes con `backup_*.sql.gz`.
  4. Migración en un contenedor one-off descartable (`run --rm --no-deps -T app php artisan migrate --force </dev/null`) con la nueva imagen.
  5. Recreación del stack solo tras migrar (`up -d --remove-orphans`) y remoción de la migración post-up.
  6. Sincronización de `docs/` y limpieza de imágenes Docker conservando la versión activa, `latest` y la imagen previa para que el rollback funcione (una única versión previa).
  Documentación del nuevo flujo, comandos de restauración manual de base de datos y rollback de versión en `docs/01-architecture.md`.

## 2026-11-09

- Tokens personales de API y servidor MCP (`POST /mcp/funwork`, `FunWorkServer`, `pages::settings.integrations`): tarjeta "API Tokens (MCP)" en Settings → Integrations para crear tokens con prefijo `fw_` (mostrados en texto plano una única vez y guardados como hash SHA-256 en `api_tokens`), listarlos con fecha de último uso y revocarlos; autenticación Bearer mediante `AuthenticateMcpWithApiToken` y exposición de 7 herramientas MCP (`list_projects`, `list_tasks`, `get_task`, `update_task_status`, `add_task`, `add_inbox_item`, `read_notebook`) autorizadas con las Policies vigentes. Ver [ADR-003](decisions/ADR-003-mcp-server-and-api-tokens.md).

## 2026-11-08

- Importador de tareas desde NotebookLM en el tablero de tareas (`projects.tasks.import-tasks`, `⚡task-board`): modal Flux accesible desde el botón "Import" en la barra de filtros del tablero para crear tareas en lote a partir del formato Markdown de NotebookLM (`- [ ] [AREA] Título — criterio — depende de: X`). Flujo en dos pasos con validación y vista previa en tabla (inspección de área, título, criterio, dependencia y advertencias de duplicados o áreas desconocidas), importación transaccional de líneas válidas con asignación automática al usuario actual y cálculo de posición por estado.

## 2026-11-06

- Áreas por proyecto configurables (`Area`, `manage-areas`): cuatro áreas por defecto (Frontend, Backend, Database, Design) con paleta de badges Flux, asignación opcional en tareas, notebooks e inbox, badges en tarjetas y detalle, modal de gestión CRUD y reordenamiento para el dueño, y filtro reactivo por área en el tablero de tareas sin consultas N+1.
- Ajuste de zona horaria en el perfil de usuario (`⚡profile`): selector buscable de `DateTimeZone::listIdentifiers()` con detección y preselección automática de la zona horaria del navegador mediante Alpine e `Intl.DateTimeFormat` cuando el valor almacenado es UTC.
- Sincronización automática a Google Docs con debounce de 2 minutos (`SyncNotebookToGoogleDocJob`): encolado único por notebook ante modificaciones de páginas (`NotebookPage`) o reflejo de docs (`funwork:sync-docs`), actualizando `notebooks.content_changed_at` y limitándose a notebooks con Doc existente.
- Badge "Cambios sin sincronizar" en tarjetas de notebook (`⚡show-notebooks`): indicador visual en ámbar junto a la última sincronización cuando un notebook con Google Doc tiene cambios posteriores a su sincronización, desapareciendo al sincronizar.
- Página pública `/privacy` (ruta `privacy`) con la política de privacidad que exige la pantalla de consentimiento de Google para publicar la app: datos que guarda FunWork, uso del scope `drive.file` solo para los Docs que crea la app, tokens cifrados, Limited Use y cómo desconectar Google. Con la app publicada, el refresh token ya no vence a los 7 días.

## 2026-11-06

- Reemplazo de "Project pack" por exportación y sincronización con Google Docs por notebook: descarga `.md` por notebook (`GET /projects/{project}/notebooks/{notebook}/export`, `NotebookExportController`) y sincronización individual a su propio Google Doc desde el menú contextual de cada tarjeta de notebook (`⚡show-notebooks`). Migración de `google_doc_id` y `google_doc_synced_at` de `projects` a `notebooks`. Se eliminan las acciones y botones globales de Project pack. Ver ADR-004.

## 2026-11-05

- Visión a largo plazo: FunWork como hub de contexto con módulos de IA (Cerebro, Código, Diseño de UI y Diseño de base de datos), principios (app local no es modelo local, el servidor nunca usa la suscripción de un usuario, puertos y adaptadores, BYOK o agentes locales) y orden de construcción (MCP, `AiProvider` con BYOK, companion local). Nueva Fase 5 en el backlog.
- Sincronizar el Project pack con Google Docs: cada usuario conecta Google en Settings → Integrations (OAuth con Socialite, scope `drive.file`, tokens cifrados en `google_accounts`). El botón "Sincronizar con Google Docs" de la página del proyecto crea el Doc en su Drive la primera vez y después reemplaza su contenido sin cambiar el ID, así en NotebookLM alcanza con "Sync". Ver ADR-003 (commit bcbc03b).
- Export "Project pack": botón "Descargar Project pack" en la página del proyecto (`GET /projects/{project}/pack`, solo el dueño). Descarga un `.md` con las tareas agrupadas por estado (prioridad, vencimiento y asignados) y los notebooks no archivados con sus páginas en orden, listo para subir a NotebookLM como una sola fuente. Las decisiones entran por las páginas del notebook "Docs" (`docs/decisions/`) (commit c02c650).
- Deploy manual con `scripts/deploy.sh`: tests y lint en local, y por SSH build de la imagen en el VPS, `up`, `migrate` y `funwork:sync-docs`, sin GitHub Actions ni GHCR. La cuenta de GitHub quedó bloqueada por un pago de US$1,29 que no se pudo cobrar. `compose.prod.yml` pasa a usar por defecto la imagen local `funwork:latest` (`deploy.yml` sigue pasando `APP_IMAGE`, así que no le afecta). Se agrega `.deploy.env` a `.gitignore` (commit 49897e6).
- Fix en `scripts/deploy.sh`: el bloque remoto se ejecuta dentro de una función `main`. Antes `docker compose exec` leía el resto del script desde stdin (`bash -s`), así que después de `migrate` el deploy terminaba sin error y sin sincronizar los docs ni limpiar las imágenes viejas (commit 81f027d).
- Fix en `scripts/deploy.sh`: la limpieza de `/tmp/funwork-docs` dentro del contenedor corre como root. `docker compose cp` deja los archivos con el uid del host y `appuser` no los podía borrar, así que el deploy fallaba después de sincronizar y el siguiente se cortaba antes de la sync (commit 012c135).

## 2026-11-04

- CI: se quita PHP 8.3 de la matriz de `tests.yml` y `composer.json` pasa a `"php": "^8.4.1"`. El `composer.lock` usa Symfony 8 (PHP >= 8.4.1) desde `d6c9f05`, así que el job `ci (8.3)` fallaba al instalar dependencias en cada push. Producción ya corre PHP 8.4 (FrankenPHP).
- Workflow `.github/workflows/sync-docs.yml`: en cada push a `develop` o `master` que toca `docs/**` (o a mano con `workflow_dispatch`) copia `docs/` al VPS por SSH, lo pasa al contenedor `app` y ejecuta `funwork:sync-docs` con el ID del secret `FUNWORK_DOCS_PROJECT_ID`; comparte el grupo de concurrencia `deploy-production` con el deploy (commit `e2a5f96`).
- Comando `funwork:sync-docs {project}` (`App\Console\Commands\SyncDocsCommand`): espejado de `docs/` (excluyendo `archive/`) en el notebook "Docs" del proyecto (obtenido/creado con `firstOrCreate`), upsert por `(notebook_id, source_path)` con orden alfabético y contenido `['title' => source_path, 'body' => file_get_contents]`, eliminación de páginas obsoletas con `source_path` no nulo y preservación de páginas manuales (`source_path` nulo); nueva migración para la columna `source_path` nullable con índice único compuesto en `notebook_pages`; cobertura con tests en `tests/Feature/Console/SyncDocsCommandTest.php` (commit `1d782a3`).
- Sprint 2 de la Fase 1 cerrado. Se adelanta el flujo NotebookLM de la Fase 2: espejo de `docs/` en el notebook "Docs" del proyecto FunWork (comando `funwork:sync-docs` + workflow de GitHub por SSH, sin API tokens), Export "Project pack" y sync con Google Docs.

## 2026-11-03

- Vencimientos según zona horaria del usuario (`App\Support\DateHelper::userToday`): cálculo de fecha local `now(auth()->user()->timezone ?? config('app.timezone'))->toDateString()` centralizado en helper reutilizable y método `$user->localDate()`; consultas de `urgentTasks` (`whereDate('due_date', '<=', $localToday)`) y `today_tasks_count` (`whereDate('due_date', $localToday)`) en `resources/views/pages/projects/⚡show.blade.php`; corrección del widget de urgentes (`resources/views/components/projects/dashboard/urgent-tasks.blade.php`) mostrando `$task->title` (antes `$task->name`) y etiquetas "Overdue" si la fecha es anterior al día local y "Due today" si es igual; cobertura con tests unitarios en `tests/Unit/Support/DateHelperTest.php` y de feature en `tests/Feature/Livewire/Pages/Projects/ShowDashboardTest.php` (commit `ba699d3`).

- Test de queries del tablero (`tests/Feature/Livewire/Projects/Tasks/TaskBoardQueryCountTest.php`): se fija que la cantidad de consultas no crece al aumentar la cantidad de tareas (4 vs 20 tareas por columna) ni con usuarios asignados (2 asignados por tarea); medición registrada de 6 queries fijas cuando no hay tareas ocultas (`hiddenCount = 0`) y 24 queries fijas cuando se monta el flyout de tareas ocultas (`hiddenCount > 0`), validando además la visualización de las 3 tareas visibles por columna (commit `6fee098`).
- Backlog: se descarta la tarea de eager loading del tablero (el tablero no muestra asignados y ya hace queries fijas) y se reemplaza por un test que fija la cantidad de queries.
- Escapar los comodines de `LIKE` en la búsqueda de archivos y carpetas (`pages::projects.files.index`): creación del helper reutilizable `App\Support\QueryHelper::escapeLike` para escapar `!`, `%` y `_` (usando `!` como carácter de escape y `whereRaw("name LIKE ? ESCAPE '!'", ...)` compatible con SQLite y MySQL); cobertura con tests unitarios en `tests/Unit/Support/QueryHelperTest.php` y pruebas en `tests/Feature/Livewire/Projects/Files/IndexTest.php` para `%`, `_` (archivos y carpetas), regresión de texto normal y `!` (commit `0cd9d7e`).
- Borrado de tareas desde la página de detalle (`pages::projects.tasks.show`): botón "Delete task" con modal de confirmación Flux (`<flux:modal>` y `<flux:modal.trigger>`), método `delete()` con autorización `TaskPolicy::delete`, eliminación en cascada de asignaciones y redirección con `navigate` a `project.tasks`; cobertura de tests en `tests/Feature/Livewire/Projects/Tasks/ShowTaskTest.php` (commit `5981fda`).

## 2026-11-02

- Backlog: nueva tarea en Fase 2 para sincronizar el "Project pack" con un Google Doc y refrescar la fuente de NotebookLM con "Sync".
- Migración de rutas de tareas a `Route::livewire` (índice `'project.tasks'` y detalle `'show.task'` con `scopeBindings` y `can`), creación de componentes Livewire SFC nativos `pages::projects.tasks.index` (renderizando `task-board` con layout `app`) y `pages::projects.tasks.show` (visualización con métodos de color de `TaskStatus`, metadatos y edición con botón explícito "Save changes"), extensión de `TaskForm` con `setTask` y `update` (autorizado con `TaskPolicy` y reutilizando reglas de validación), eliminación de vistas obsoletas en `resources/views/app/projects/tasks/` y cobertura de pruebas en `tests/Feature/Livewire/Projects/Tasks/ShowTaskTest.php` (commit `bc10ad8`).
- Centralización del mapa de colores y clases CSS por estado de tarea en métodos del Backed Enum `TaskStatus` (`app/Enums/TaskStatus.php`: `dot`, `columnBorder`, `columnBg`, `badge`, `cardClasses`, `text`, `accent`, `fluxColor`), inclusión de la directiva `@source '../../app/Enums';` en `resources/css/app.css` para el escaneo de Tailwind CSS v4, refactorización de `⚡task-board`, `⚡create-task`, `⚡task-more-indicator` y `⚡slider-tasks` sin cambios visuales, y cobertura de pruebas unitarias y de componentes en Pest (commit `0b76c24`).
- Filtrado del dashboard de proyecto (`resources/views/pages/projects/⚡show.blade.php`) usando `TaskStatus::Done->value` en lugar del literal `'completed'`, excluyendo las tareas finalizadas de `urgentTasks` y de las métricas `tasks_count` y `today_tasks_count`, con prueba en `tests/Feature/Livewire/Pages/Projects/ShowDashboardTest.php` (commit `1a42a81`).
- Creación de los Backed Enums `TaskStatus` (`Todo`, `Doing`, `Done`) y `TaskPriority` (`Low`, `Medium`, `High`) con casts en `Task`, validación con `Rule::enum` en `TaskForm` y `ConvertInboxToTaskForm`, validación previa a la transacción con `TaskStatus::tryFrom` en `ReorderTasks`, migración para normalizar valores en minúscula y defaults del esquema, reemplazo de literales en componentes de tareas y cobertura de tests en Pest (commit `bb637b5`).
- Validación de pertenencia al proyecto (`abort_unless(..., 404)`) en `MoveSelectionAction` (incluyendo `targetFolderId` antes de mutar y cada ítem de `selectedIds`) y en `DownloadFilesZipAction` (todos los `selectedIds`: archivos individuales, múltiples y carpetas); se quitan los 3 `skip` en `tests/Feature/Authorization/PoliciesTest.php` y se suman tests para destino ajeno y descarga ZIP propia en disco local (commit `7d91ec7`).

## 2026-11-01

- Extensión de pruebas de aislamiento en `tests/Feature/Authorization/PoliciesTest.php` para mover archivos y carpetas ajenos (`projects.files.move-items-modal::move`) y descargar carpetas ajenas en ZIP (`pages::projects.files.index::downloadFolderAsync`); los 3 escenarios quedan marcados con `skip` por hallazgos abiertos donde las acciones ignoran silenciosamente ítems de otro proyecto y devuelven 200 (o fallan con `FileNotFoundException` en el ZIP vacío) en lugar de responder 403/404 (commit `368c132`).
- Ajuste de los 5 tests que fallaban en `master` (`ProfileUpdateTest` ×2 con `username` explícito, `UploadFileFormTest` y `Projects/Files/IndexTest` usando `config('filesystems.default')`, y `ShowProjectsTest` verificando `$user->display_name`), dejando la suite de Pest en verde (commit `2b29862`).
- Validación server-side de `assignedUserIds.*` contra `auth()->id()` en `TaskForm`, remoción de `User::all()` en `components/projects/tasks/⚡create-task.blade.php` para que el selector solo exponga al usuario autenticado, y pruebas en Pest para la asignación de tareas y el selector/validación de dueño de proyecto (`CreateTaskTest.php` y `CreateProjectTest.php`).
- Los modales del inbox (borrar, convertir a tarea y a notebook) buscan el ítem filtrando por `user_id` y responden 404 si es ajeno, en vez de 403, para no revelar que el ID existe. Test: `tests/Feature/Authorization/PoliciesTest.php`.

## 2026-10-31

- Scoped bindings (`scopeBindings()`) en las rutas anidadas de tareas y páginas de notebook (`routes/web.php`): una tarea, notebook o página de otro proyecto o notebook en la URL devuelve 404. La vista previa de archivos ya devolvía 404 desde el controlador. Test: `tests/Feature/Authorization/ScopedBindingsTest.php`.
- Policies de autorización (`app/Policies/*Policy.php`) para `Project`, `Task`, `Notebook`, `NotebookPage`, `Folder`, `ProjectFile` e `InboxItem`, aplicadas en rutas (`routes/web.php`), controlador de vista previa, páginas y componentes Livewire, Form Objects y Actions. Test: `tests/Feature/Authorization/PoliciesTest.php`.
- Registro público desactivado (`config/fortify.php`) hasta que existan las Policies. Test: `tests/Feature/Auth/RegistrationDisabledTest.php`.
- Auditoría del proyecto y roadmap por fases (`roadmap.md`), backlog cargado por fase y [ADR-002](decisions/ADR-002-funwork-as-workflow-hub.md): FunWork como hub del flujo. Se corrigió la documentación que afirmaba que existían Policies.
- Despliegue en producción con Docker: Laravel Octane sobre FrankenPHP (HTTPS automático), `Dockerfile` multi-stage, `compose.prod.yml` (app, queue, scheduler, MySQL) y `deploy.yml` que construye la imagen en GitHub Actions y la publica en GHCR.

## 2026-10-30

- Migración de la documentación a `docs/` (dos capas) y del flujo SDD a ODD. `openspec/` y `sdd/` quedan archivados en `docs/archive/`. Ver [ADR-001](decisions/ADR-001-docs-and-odd-workflow.md).

## Historial previo (resumen de git)

- **2026-08:** búsqueda global de archivos y carpetas; avatares en S3 con URLs firmadas.
- **2026-07:** menú contextual por ítem, lightbox de previsualización, renombrado con modal, mover archivos, tests de notebooks, archivos y proyectos.
- **Anteriores:** dashboard del proyecto, módulo inbox, tablero de tareas con drag & drop y varios asignados.
- **2026-03-21:** commit inicial (starter kit Laravel Livewire).
