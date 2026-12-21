# AGENTS

Guía para agentes (humano o IA) que trabajen en este repositorio.

## Stack

- Laravel 13 (starter kit de Livewire), PHP ^8.4.1, Fortify.
- Livewire v4 (Single File Components nativos), Flux / Flux Pro, Alpine v3, TailwindCSS, Vite.
- Tests: Pest (`./vendor/bin/pest`). Lint: Pint (`composer lint`).

## Comandos

```bash
composer install
cp .env.example .env
php artisan key:generate
pnpm install
pnpm run dev
php artisan serve
composer lint
./vendor/bin/pest
```

## Reglas del proyecto

- No modificar el `.env` real; los cambios de variables van en `.env.example`.
- Los componentes Livewire se crean siempre con `php artisan make:livewire`, nunca a mano.
- No existe `livewire/volt`: no importar `Livewire\Volt\Volt`. En tests usar `Livewire::test()` y `Livewire::actingAs()`.
- Flux Pro es una dependencia privada; en CI necesita credenciales:

```bash
composer config http-basic.composer.fluxui.dev "${FLUX_USERNAME}" "${FLUX_LICENSE_KEY}"
```

## Commits y tamaño de cambios

- Commits en Conventional Commits con título y cuerpo separados por una línea en blanco. Sin líneas `Co-Authored-By` ni atribución de IA.
- Cada commit es una unidad de trabajo revisable de unas 400 líneas añadidas o modificadas (adiciones más borrados), con sus tests y docs junto al comportamiento.
- Un cambio con riesgo alto (datos, seguridad, contratos públicos, concurrencia, delivery o entorno) va en su propio commit.
- Si una feature supera ese tamaño, se parte en commits antes de seguir. Cuando el tamaño no se pueda partir sin romper el comportamiento, se explica en el cuerpo del commit.
- Push, creación de PR y merge son decisiones del usuario.

## Documentación

`docs/` es la fuente de verdad (ver `docs/README.md`) y se mantiene según la skill `project-docs`. Las features grandes abren `odd/tasks/<feature>.md`. `docs/archive/` (OpenSpec/SDD y ADRs históricos) es solo lectura.
Los ADRs viven en el módulo Decisions de Keystone (barra lateral del proyecto → Decisions; `list_decisions` / `log_decision` vía MCP), no en archivos Markdown dentro de `docs/`; esto prevalece sobre la skill `project-docs` para este proyecto.

Regla de ADR en el momento de la decisión: cuando el usuario confirme en el chat una decisión que afecte arquitectura, seguridad, datos o contratos públicos, registra el ADR con `log_decision` en el mismo turno, haya pasado o no por ODD. No esperes a que la decisión llegue a un log de tarea. Si no está claro si aplica, pregunta antes de registrar.

## Skills

Las convenciones generales vienen de las skills instaladas en `.agents/skills/` (`clean-code`, `testing-strategy`, `error-handling`, `project-docs`, `laravel-conventions`), que se actualizan con `npx skills update`. No repetir sus reglas en este archivo.
