# Memoria de actividades

Memoria anual de actividades de la asociación para la plataforma GuildForge. Genera un borrador por ejercicio con lo que registra la web (eventos, partidas, sesiones de campaña y torneos, con sus asistentes socios y no socios), que la junta repasa y completa. De él salen una edición para entidades externas (ayuntamiento, registro de asociaciones, subvenciones) y otra para socios, en una vista imprimible y en una hoja de cálculo con una fila por actividad para copiar en los formularios oficiales.

En desarrollo: el trabajo se sigue en las issues de este repositorio. Por ahora se crean, editan y borran memorias; generar el borrador, repasarlo, imprimirlo y descargarlo llegan en las siguientes.

## Memorias

En el panel, *Asociación → Memorias de actividades*, quien tiene el permiso «Gestionar las memorias de actividades» crea una memoria por ejercicio:

- **Periodo**: primer y último día, ambos incluidos. Por defecto, el año natural en curso en la zona horaria del sitio; se puede cambiar para asociaciones con otro ejercicio. Son fechas de calendario, no instantes.
- **Ejercicio**: un texto corto que se rellena con los años del periodo («2026», «2026-2027») mientras nadie escriba otro.
- Dos memorias no pueden compartir ningún día. Se comprueba al guardar con un cerrojo, así que dos altas a la vez tampoco se solapan.
- **Estados**: borrador, generando y cerrada. Solo se edita un borrador, y no se borra una memoria mientras se genera.
- Borrar una memoria, también cerrada, pide confirmación con casilla obligatoria. Se borran de una en una.
- La búsqueda del panel encuentra las memorias por su ejercicio.

El módulo no guarda datos personales: ni quién creó una memoria.

## Permisos

| Permiso | Para qué |
|---|---|
| `activity-report.manage` | Ver, crear, editar y borrar las memorias. Sin él no aparece ni la entrada del menú |

Ningún rol lo tiene por defecto: la administración lo concede en el editor de roles.

## Requisitos

- GuildForge core `^3.116`
- PHP >= 8.5, Laravel >= 13, Filament 5

El core rechaza el módulo si no se cumplen (`module.json` → `requires`). No depende de otros módulos ni añade páginas públicas.

## Desarrollo

Con el módulo en `src/modules/activity-report` del core, desde `src/`:

```bash
vendor/bin/phpunit -c modules/activity-report/phpunit.xml
sh scripts/check-module-quality.sh all activity-report
```

`OverlapRaceTest` comprueba el cerrojo con dos conexiones reales y solo corre en PostgreSQL.
