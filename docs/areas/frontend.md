# Frontend

Livewire v4 SFC + Flux / Flux Pro + Alpine v3 + Tailwind. Skill de referencia: `laravel-conventions` (`references/livewire.md`).

## Convenciones

- Páginas en `resources/views/pages/**/⚡*.blade.php`; componentes por módulo en `resources/views/components/projects/**`.
- Crear componentes con `php artisan make:livewire`.
- Feedback con toasts de Flux; los modales se abren y cierran desde el componente.
- Comunicación entre componentes por eventos (`project-created`, `notebook-created`, `search-updated`).
- Colores y clases CSS por estado de tarea: se consumen exclusivamente a través de los métodos del enum `app/Enums/TaskStatus.php` (`dot()`, `columnBorder()`, `columnBg()`, `badge()`, `cardClasses()`, `text()`, `accent()`, `fluxColor()`). En `resources/css/app.css` se mantiene `@source '../../app/Enums';` para el escaneo de Tailwind CSS v4.

## Estado actual por módulo

### Proyectos
- El índice muestra un estado vacío con el CTA `create-project`, o la lista `show-projects`.
- `create-project` cambia su trigger según `$elementName` (`header` o la card de estado vacío).
- `show-projects` filtra por `$search` y reacciona a `search-updated` y a `project-created`.
- **Gestión de áreas (`⚡manage-areas`):** accesible desde el header del proyecto mediante un modal Flux (`manage-areas-modal`). Permite al dueño crear, renombrar, cambiar color (paleta fija de Flux), reordenar posiciones (subir/bajar) y eliminar áreas con modal de confirmación (`confirm-delete-area`).

### Dashboard (`projects.show`)
- Layout tipo bento con captura rápida, estadísticas, tareas urgentes y actividad reciente.

### Tareas
- Tablero por estados con drag & drop entre columnas, contador por columna, slider con filtros, paginación e indicador "ver más".
- **Filtro por área en el tablero (`⚡task-board`):** propiedad sincronizada en la URL (`#[Url] $area = 'all'`) que ofrece opciones "All", cada área del proyecto en orden y "No area". La selección filtra las tarjetas y sincroniza automáticamente los contadores (`⚡task-count`, `⚡task-more-indicator`), la lista (`⚡show-tasks`) y el slider de tareas ocultas (`⚡slider-filters`, `⚡slider-tasks`, `⚡slider-pagination`) mediante el prop `:area`.
- **Badges de área:** renderizado como `<flux:badge size="sm" :color="$area->color">` en las tarjetas de tareas (`card.blade.php`), en el flyout lateral (`⚡slider-tasks`), en el listado (`⚡show-tasks`) y en la página de detalle de tarea (`pages/projects/tasks/⚡show.blade.php`).
- **Eager loading sin N+1:** se incluye `Task::with('area')` en el tablero, slider y vistas de tareas, preservando intacto el presupuesto fijo de queries validado en `TaskBoardQueryCountTest`.
- Vistas full-page registradas bajo componentes Livewire `pages::projects.tasks.*` (`pages/projects/tasks/⚡index.blade.php` para `'project.tasks'` y `pages/projects/tasks/⚡show.blade.php` para `'show.task'`) usando el layout `layouts.app` con `:project`.
- Página de detalle de tarea (`pages::projects.tasks.show`): visualización con insignias consumiendo los métodos del enum `TaskStatus`, badge de área, prioridad, vencimiento y asignados; formulario de edición con selector de área persistido mediante `TaskForm::update` con botón explícito "Save changes" y borrado con modal de confirmación Flux y redirección a `project.tasks`.
- Historial: bugs de duplicación y de contadores al arrastrar entre columnas (ya corregidos). Es la zona más frágil: cualquier cambio necesita tests.

### Notebooks
- Estado vacío (`pages::projects.notebooks.index`): tarjeta centrada con dos opciones — **Write in Keystone** (`projects.notebooks.create-notebook` con un único botón `New notebook`) y **Connect a repository** (enlace a `project.settings#repositories`), más el enlace **How repository sync works**. Cuando existen notebooks se delega en `⚡show-notebooks`. Lista con filtros. Editor de páginas.
- **Vista previa Markdown en el editor (`pages::projects.notebooks.pages.editor`):** selector segmentado `Write` / `Preview` (estado de sesión en Alpine con `Write` por defecto y atajo `Ctrl/Cmd+Shift+P`). El modo `Write` conserva intacto el `<textarea>` con autoguardado de Markdown crudo en `content['body']`; el modo `Preview` renderiza en servidor mediante `previewHtml` (`App\Support\Markdown::toHtml()`) dentro de `.markdown-content` con scroll horizontal en bloques de código/tablas, o muestra `"Nothing to preview"` si el cuerpo está vacío.
- **Insignia y cambio de área:** badge `<flux:badge size="sm" :color="$notebook->area->color">` en la tarjeta de notebook (`⚡show-notebooks`), selector de área en creación (`⚡create-notebook`), y modal para "Change area" desde el menú contextual de cada notebook.

### Archivos
- Grid de carpetas y archivos con **menú contextual por ítem** (Download, Move, Delete, Copy Link). Una acción individual reemplaza la selección múltiple por `[$id]`.
- **Lightbox:** imágenes y SVG seguros de menos de 15 MB; PDF nativo solo en desktop; en mobile, archivos de más de 15 MB o tipos no soportados muestran un fallback de descarga. Navegación anterior/siguiente en el cliente con Alpine, focus trap y cierre con ESC.
- **Búsqueda global** con `wire:model.live.debounce`; durante la búsqueda las cards muestran un breadcrumb truncado con tooltip; al limpiarla se vuelve a la carpeta original.
- **Renombrar:** el input aparece enfocado y la extensión se muestra como sufijo no editable.

### Notificaciones (`layout.notification-bell`, `pages::notifications.index`)
- **Campana en cabecera (`components/layout/⚡notification-bell.blade.php`):** integrada junto al menú de usuario en los encabezados de proyecto (desktop y mobile) y del listado de proyectos. Muestra un `<flux:badge color="red">` cuando existen notificaciones sin leer, lista las 5 más recientes en `<flux:dropdown>`, permite marcar individualmente o todas como leídas y enlaza a `notifications.index`. Se actualiza sin recargar la página mediante el evento Livewire `notification-received`, despachado desde `resources/js/app.js` al recibir el mensaje `funwork:notification-received` del service worker (`public/sw.js`) tras un Web Push.
- **Página de notificaciones (`pages::notifications.index`, ruta `/notifications`):** lista paginada de notificaciones en base de datos con secciones de tareas vencidas, para hoy, próximos 3 días e inbox, enlazando directamente a `show.task` y `project.inbox`.

### Ajustes (`settings/integrations`, `settings/notifications`)
- Tarjetas **AI connections** (`components/settings/⚡ai-connections.blade.php`), Google Docs y **API Tokens (MCP)** (`pages::settings.integrations`): gestión CRUD de conexiones por proveedor con selector de modelos y fallback libre, campo `Base URL` solo para `Custom`, interruptor `Allow paid models when free models fail` solo para `OpenRouter`, avisos de suscripciones vs API y privacidad, y limpieza inmediata de `apiKey` del estado Livewire; además de conexión con Google Docs y emisión/revocación de tokens MCP.

### Ask the Brain (`pages::projects.ask`)
- Página de chat del proyecto en `/projects/{project}/ask/{conversation?}` accesible desde **Ask** (ícono `sparkles`) al final del grupo de navegación del proyecto en la barra lateral (`sidebar.blade.php`).
- Columna de historial en escritorio y flyout drawer (`ask-history-drawer`) en `< lg` compartiendo `components/projects/ask/history-panel.blade.php` (nuevo chat, listado más reciente primero, renombrado inline y confirmación de borrado).
- Hilo con burbujas de usuario, respuestas renderizadas con `App\Support\AiReplyFormatter` (`Markdown::toHtml()` + pills `[data-source-chip]` para `ADR-###`, tareas `#123` y títulos citados fuera de código/enlaces), modelo que respondió, copia al portapapeles en Alpine, indicador de carga con `wire:poll.2s` activo solo mientras hay una respuesta pendiente, callout rojo con `Retry` en la última respuesta fallida, 3 preguntas de ejemplo en estado vacío, aviso hacia `Settings → Integrations` si faltan conexiones y compositor con Enter para enviar / Shift+Enter para salto de línea (`4000` caracteres máx.).
- **Notificaciones (`pages::settings.notifications`, ruta `notifications.edit`):** interruptor `Enable morning digest` (`digest_enabled`), selector horario por hora entera `00:00`–`23:00` (`digest_hour`) evaluado en la zona horaria del perfil del usuario, y sección **Browser notifications** (oculta cuando falta `VAPID_PUBLIC_KEY`). La sección registra `/sw.js` (`public/sw.js`), solicita permiso exclusivamente al hacer clic en `Enable push on this browser`, muestra los estados no soportado, bloqueado (con guía de reactivación), activo (`Disable` desuscribe y llama `DELETE`) y desactivado, e incluye una nota indicando que en iOS Safari solo funciona si Keystone se instala en la pantalla de inicio.
- **Repositorios del proyecto (`pages::projects.settings`, `projects.repository-connections`):** tarjeta **Repositories** (`#repositories`) antes de Danger zone con listado de conexiones, badges de rama/carpeta/área, estado `Active`/`Broken`, última sincronización, aviso inline `last_error` con **Update token**, guía colapsable en 3 pasos y flyout Connect/Edit que mantiene el token personal fuera del HTML y del snapshot de Livewire y revela el secreto del webhook sólo bajo demanda.

## Deuda técnica / pendientes

- [x] Migrar `/projects/{project}/tasks` y `/projects/{project}/tasks/{task}` a `Route::livewire` bajo `pages::projects.tasks.*`.
- [x] Borrar tarea desde la página de detalle (modal de confirmación, `TaskPolicy::delete`, redirección al tablero).
