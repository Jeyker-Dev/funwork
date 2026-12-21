# Roadmap

> Origen: auditoría y análisis del 2026-10-31. El backlog y el sprint actual se gestionan en la aplicación Keystone (proyecto "Keystone"), donde los agentes leen y crean tareas a través del servidor MCP de Keystone; este documento explica el porqué y el orden.

## Principios

- **Tareas y ADRs en Keystone, documentación viva en el repo.** El backlog, el sprint actual, el estado de las tareas y los ADRs viven en la base de datos de Keystone (proyecto "Keystone", módulo Decisions en la barra lateral → Decisions), y los agentes los consultan y registran mediante el servidor MCP (`list_decisions` / `log_decision` para ADRs). Visión, arquitectura y áreas quedan en `docs/`, versionados con el código. Ver [ADR-002 archivado](archive/decisions/ADR-002-funwork-as-workflow-hub.md) (`ADR-012` en Keystone).
- **Cada módulo produce datos estructurados y exportables a Markdown.** Ese export es el contexto para NotebookLM hoy y el dataset de los modelos por módulo en el futuro.
- **Seguridad antes que features.** Las Policies son además la base del multiusuario futuro.

## Fase 0 — Seguridad (urgente)

Estado al iniciar la fase (auditoría 2026-10-31): no hay Policies (`app/Policies` no existe), ninguna ruta `/projects/{project}/*` verifica el dueño (`routes/web.php:16-35`) y el registro público está abierto (`config/fortify.php:147`). Cualquier usuario verificado puede leer, editar o borrar proyectos ajenos. Los ítems del inbox se cargan con `findOrFail` sin filtrar por usuario.

Avance: **100% completada y cerrada** — registro cerrado (`0d4c87b`), Policies hechas (`45df993`), scoped bindings hechos (`718bffa`), inbox filtrado por `user_id` (`7479a35`), asignación de tareas limitada al usuario actual (`0e5baee`), suite de Pest en verde (`2b29862`), tests de aislamiento (`368c132`) y autorización 404 de ítems/carpetas ajenos en `MoveSelectionAction` y `DownloadFilesZipAction` sin `skip` en `PoliciesTest` (commit `7d91ec7`).

- Cerrar el registro público mientras no exista el multiusuario.
- Policies para `Project`, `Task`, `Notebook`, `NotebookPage`, `Folder`, `ProjectFile` e `InboxItem`.
- Scoped bindings en las rutas anidadas (notebook ∈ project, page ∈ notebook, file ∈ project).
- Inbox: todas las consultas filtradas por `user_id`.
- Asignación de tareas y selector de dueño: limitados al usuario actual.
- Tests de aislamiento: el usuario B recibe 403/404 en todo lo del usuario A.

## Fase 1 — Integridad de lo existente

Avance: **Sprint 1 de Fase 1 cerrado** — enums de tareas validados, filtro del dashboard corregido, mapa de colores unificado, página de detalle de tarea y rutas de tareas migradas a `Route::livewire`. Quedan tareas pendientes en el backlog de la fase.

- Enums `TaskStatus` (Todo/Doing/Done) y `TaskPriority`, validados en `TaskForm` y `ReorderTasks`. Corregir el filtro `'completed'` del dashboard (`pages/projects/⚡show.blade.php:33,38-39`).
- Usar `users.timezone` en vencimientos y en "hoy".
- Página de detalle de tarea (hoy la vista está vacía) y rutas de tareas con `Route::livewire`.
- Descarga de carpetas en ZIP: completado manteniendo la descarga síncrona mediante `DownloadFilesZipAction` (recursiva, contemplando el disco de cada archivo y compatible con S3), removiendo el job asíncrono no despachado y sus notificaciones como código muerto.
- Mover las consultas y reglas de las vistas SFC a Actions o Forms. Unificar el mapa de colores de estado (hoy está repetido en 5 componentes).
- ~~Tablero: eager loading de asignados, menos queries por columna.~~ Descartada: sin N+1 real; se reemplaza por un test que fija la cantidad de queries.
- Deploy: correr `migrate --force` antes de servir la nueva versión y hacer backup de la base de datos antes de migrar.
- Escapar los comodines de `LIKE` en la búsqueda de archivos.

## Fase 2 — Áreas y flujo NotebookLM

Avance en curso: Áreas por proyecto implementadas (gestión CRUD con modal Flux, 4 áreas base por defecto, asignación a tareas, notebooks e inbox, badges y filtro sincronizado en el tablero de tareas). Espejo de `docs/` y exportación/sincronización con Google Docs por notebook completados. Importador de tareas desde NotebookLM completado con modal Flux de dos pasos y creación en lote.

- **Áreas como dato:** completado — áreas configurables por proyecto (`frontend`, `backend`, `database`, `design` por defecto con colores de badges Flux), etiquetas en tareas y notebooks, modal de gestión para el dueño y filtro reactivo por área en el tablero.
- **Importador de tareas:** completado — importador en lote pegando la salida de NotebookLM en formato `- [ ] [AREA] Título — criterio — depende de: X` con vista previa, validación de errores y advertencias, resolución de áreas, asignación al usuario actual y creación transaccional.
- **Project pack:** exportar a Markdown los notebooks, las tareas y las decisiones del proyecto para subirlo a NotebookLM. Las páginas ya son JSON `{title, body}` en texto plano.
- **Espejo de `docs/` (adelantado, sprint del 2026-11-04):** el repo sigue siendo la fuente de verdad; el despliegue mediante `git ship` (`scripts/deploy.sh`) ejecuta `funwork:sync-docs` en el VPS por SSH y copia `docs/` al notebook "Docs" del proyecto Keystone como único camino de deploy (la CI con `lint.yml` y `tests.yml` corre en `master` y PRs). Así el Project pack incluye los docs y NotebookLM se refresca con "Sync" en Google Docs.

## Fase 3 — Keystone como servidor MCP para Antigravity

Avance: **completada** — API tokens personales (SHA-256) en Settings → Integrations y servidor MCP (`KeystoneServer` con `laravel/mcp` en `POST /mcp/keystone`) implementados con las 11 herramientas (`list_projects`, `list_tasks`, `get_task`, `update_task_status`, `update_task_description`, `add_task`, `add_inbox_item`, `list_inbox_items`, `read_notebook`, `list_decisions`, `log_decision`).

- API tokens + servidor MCP (`laravel/mcp`): completado.
- Herramientas MCP: `list_projects`, `list_tasks`, `get_task`, `update_task_status`, `update_task_description`, `add_task`, `add_inbox_item`, `list_inbox_items`, `read_notebook`, `list_decisions`, `get_decision`, `log_decision`, `propose_decision_change` y `update_decision`: completado.
- Antigravity se configura en `~/.gemini/config/mcp_config.json`. Los agentes leen y crean tareas a través del servidor MCP de Keystone y actualizan su estado al terminarlas; `docs/tasks/*.md` ha sido retirado y el backlog/sprint vive en la aplicación.

## Fase 4 — Brain, notebooks y diseño

- Módulo **Brain / Decisiones**: completado — ADRs por proyecto con numeración correlativa (`ADR-001`), estados (`Proposed`, `Accepted`, `Rejected`, `Superseded`), renderizado seguro de Markdown, aislamiento por propietario y herramientas MCP `list_decisions` / `get_decision` / `log_decision` / `propose_decision_change` / `update_decision` (el futuro "NotebookLM interno" queda como siguiente paso).
- **Ask the Brain** (Brain nivel 3, v1): completado — chat por proyecto con conversaciones guardadas, BYOK cifrado por usuario en `Settings → Integrations`, puerto `AiProvider` (`OpenAiCompatibleProvider` + `AnthropicProvider`), OpenRouter `:free` por defecto, respuestas en segundo plano y contexto vivo del proyecto vía `BuildProjectContextAction` (quedan para etapas posteriores companion local `#16`, tareas propuestas desde respuestas y streaming).
- Editor Markdown para las páginas de los notebooks: completado — vista previa server-rendered (`Write` / `Preview`) con `App\Support\Markdown::toHtml()` manteniendo Markdown crudo en `content['body']`.
- Módulo **Diseño**: links de Stitch y `DESIGN.md` por pantalla.
- Captura rápida global (atajo de teclado → inbox de cualquier proyecto).
- Digest diario con el scheduler: completado — vencimientos, tareas del día, próximos 3 días e inbox; campana in-app, `/notifications` y Web Push en Settings → Notifications.

## Fase 5 — Visión a largo plazo

- Multiusuario y clientes: `project_members` con roles sobre las Policies de la fase 0, y chat por proyecto.
- Módulos según `projects.type`: proyectos de música y de estudio.
- Un modelo de IA por módulo (Design, Database, Brain…), entrenado o con contexto a partir de los exports de cada módulo.

## Referencias externas

- Antigravity + MCP: <https://codelabs.developers.google.com/google-workspace-mcp-antigravity>
- NotebookLM Enterprise API (no hay API para cuentas personales): <https://docs.cloud.google.com/gemini/enterprise/notebooklm-enterprise/docs/api-notebooks-sources>
- Stitch MCP (comunidad, sin servidor oficial confirmado): <https://glama.ai/mcp/servers/mattferry/stitch-mcp-server/tree>
